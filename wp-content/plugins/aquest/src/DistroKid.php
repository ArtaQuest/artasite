<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * DistroKid browser-automation distribution queue & worker API (#378).
 *
 * DistroKid has no public upload API, so AI music releases published on artaquest.com
 * enqueue one idempotent `distrokid` job in `aq_distrokid_jobs` alongside the unified
 * auto-publish outbox (#353). An external Playwright worker pulls queued jobs via
 * authenticated worker endpoints (`X-AQ-Worker` checked against `BOT_WORKER_TOKEN`),
 * submits the release to DistroKid, and posts back the DistroKid album UUID,
 * HyperFollow URL, `needs_verification` pause state, or scrubbed error status.
 *
 * Invariants:
 *   - Non-AI content and audiobooks (`subkind === 'audiobook'`) are NEVER enqueued.
 *   - UNIQUE KEY on `track_id` ensures repeated publishes/edits never duplicate jobs.
 *   - Unpublishing/deleting a track marks any non-published job `unpublished`.
 *   - `needs_verification` (2FA / email code / CAPTCHA) pauses cleanly and is NEVER
 *     auto-reclaimed by the worker until an operator explicitly resumes/retries it.
 *   - Raw DistroKid credentials never touch the repo or database.
 */
final class DistroKid {

	const TABLE                     = 'aq_distrokid_jobs';
	const TABLE_VERSION             = '1';
	const VERSION_OPTION            = 'aq_distrokid_jobs_version';
	const LEASE_SECONDS             = 1800; // 30 minutes before a silent processing lease is reclaimed

	const STATUS_PENDING            = 'pending';
	const STATUS_PROCESSING         = 'processing';
	const STATUS_NEEDS_VERIFICATION = 'needs_verification';
	const STATUS_PUBLISHED          = 'published';
	const STATUS_FAILED             = 'failed';
	const STATUS_UNPUBLISHED        = 'unpublished';

	const WORKER_STATUSES = [
		self::STATUS_PROCESSING,
		self::STATUS_NEEDS_VERIFICATION,
		self::STATUS_PUBLISHED,
		self::STATUS_FAILED,
	];

	const ALLOWED_HOSTS = [
		'distrokid.com',
		'www.distrokid.com',
		'hyperfollow.com',
		'www.hyperfollow.com',
	];

	/** Test seam: callable( int $user_id ) => array{name?:string,slug?:string}. */
	public static $author_loader = null;

	/** Self-installed storage — isolated from Schema::VERSION. */
	public static function ensure_table() {
		if ( function_exists( 'get_option' ) && get_option( self::VERSION_OPTION ) === self::TABLE_VERSION ) {
			return;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$t       = Data::t( self::TABLE );
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$sql     = "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			track_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			outbox_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			creator_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(24) NOT NULL DEFAULT 'pending',
			worker_id VARCHAR(80) NOT NULL DEFAULT '',
			claim_token VARCHAR(64) NOT NULL DEFAULT '',
			claimed_at INT UNSIGNED NOT NULL DEFAULT 0,
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			release_json LONGTEXT NULL,
			album_uuid VARCHAR(120) NOT NULL DEFAULT '',
			hyperfollow_url VARCHAR(600) NOT NULL DEFAULT '',
			distrokid_url VARCHAR(600) NOT NULL DEFAULT '',
			verification_note VARCHAR(500) NOT NULL DEFAULT '',
			error_code VARCHAR(64) NOT NULL DEFAULT '',
			error_message VARCHAR(500) NOT NULL DEFAULT '',
			published_at INT UNSIGNED NOT NULL DEFAULT 0,
			created INT UNSIGNED NOT NULL DEFAULT 0,
			updated INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_track (track_id),
			KEY status_id (status, id),
			KEY creator (creator_id, id)
		) {$charset};";
		if ( function_exists( 'dbDelta' ) ) {
			dbDelta( $sql );
		} else {
			$wpdb->query( $sql );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::VERSION_OPTION, self::TABLE_VERSION, true );
		}
	}

	/** Register the DistroKid worker + Studio/Admin REST endpoints under /wp-json/aq/v1/. */
	public static function register_rest() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		$ns = class_exists( 'AQ\\Rest' ) ? Rest::NS : 'aq/v1';

		register_rest_route( $ns, '/autopublish/distrokid/claim', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_claim' ],
			'permission_callback' => [ self::class, 'worker_ok' ],
		] );

		register_rest_route( $ns, '/autopublish/distrokid/status', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_status' ],
			'permission_callback' => [ self::class, 'worker_ok' ],
		] );

		register_rest_route( $ns, '/autopublish/distrokid/jobs', [
			'methods'             => 'GET',
			'callback'            => [ self::class, 'rest_list' ],
			'permission_callback' => [ self::class, 'user_ok' ],
		] );

		register_rest_route( $ns, '/autopublish/distrokid/jobs/(?P<id>[0-9]+)/retry', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_retry' ],
			'permission_callback' => [ self::class, 'admin_ok' ],
		] );
	}

	/** Worker auth: constant-time check of X-AQ-Worker against BOT_WORKER_TOKEN in AQ Security vault. */
	public static function worker_ok() {
		$want = trim( (string) Secrets::get( 'BOT_WORKER_TOKEN' ) );
		if ( $want === '' ) {
			return false;
		}
		$got = isset( $_SERVER['HTTP_X_AQ_WORKER'] ) ? (string) $_SERVER['HTTP_X_AQ_WORKER'] : '';
		return $got !== '' && hash_equals( $want, $got );
	}

	/** Signed-in member auth for viewing own DistroKid release jobs (admins see all); cookie session only. */
	public static function user_ok() {
		if ( class_exists( 'AQ\\Api' ) && method_exists( 'AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return false;
		}
		return function_exists( 'is_user_logged_in' ) && is_user_logged_in();
	}

	/** Operator-only auth for resuming paused 2FA or retrying failed DistroKid jobs. */
	public static function admin_ok() {
		if ( class_exists( 'AQ\\Api' ) && Api::via_token() ) {
			return false;
		}
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	/** Build the structured DistroKid release payload from a track row + author profile + overrides. */
	public static function build_release_payload( array $track, array $author = [], array $overrides = [] ) {
		$meta = [];
		if ( isset( $overrides['meta_json'] ) ) {
			if ( is_array( $overrides['meta_json'] ) ) {
				$meta = $overrides['meta_json'];
			} elseif ( is_string( $overrides['meta_json'] ) && trim( $overrides['meta_json'] ) !== '' ) {
				$dec = Data::dec( $overrides['meta_json'] );
				if ( is_array( $dec ) ) {
					$meta = $dec;
				}
			}
		} elseif ( isset( $overrides['meta'] ) && is_array( $overrides['meta'] ) ) {
			$meta = $overrides['meta'];
		}

		$track_id    = (int) ( $track['id'] ?? $overrides['track_id'] ?? 0 );
		$title       = self::clip_text( (string) ( $overrides['title'] ?? $track['title'] ?? '' ), 255 );
		$artist_name = self::first_non_empty(
			[
				$overrides['artist_name'] ?? '',
				$meta['artist_name'] ?? '',
				$track['artist_name'] ?? '',
				$author['name'] ?? '',
				$author['display_name'] ?? '',
			],
			120,
			'ArtaQuest'
		);
		$artist_slug = self::clip_text( (string) ( $overrides['artist_slug'] ?? $author['slug'] ?? '' ), 100 );
		$audio_url   = self::clean_url( (string) ( $overrides['audio_url'] ?? $track['audio_url'] ?? '' ) );
		$audio_mime  = self::clip_text( (string) ( $overrides['audio_mime'] ?? $track['audio_mime'] ?? 'audio/mpeg' ), 40 );
		if ( $audio_mime === '' ) {
			$audio_mime = 'audio/mpeg';
		}
		$cover_url = self::clean_url( (string) ( $overrides['cover_url'] ?? $track['cover'] ?? '' ) );
		$credits   = self::first_non_empty(
			[
				$overrides['songwriter_credits'] ?? '',
				$meta['songwriter_credits'] ?? '',
			],
			255,
			$artist_name . ' (AI-assisted via ArtaSound)'
		);
		$language = self::first_non_empty(
			[
				$overrides['language'] ?? '',
				$meta['language'] ?? '',
				$track['language'] ?? '',
			],
			64,
			'English'
		);
		$explicit = array_key_exists( 'explicit', $overrides )
			? AutoPublishOutbox::is_truthy_flag( $overrides['explicit'] )
			: false;
		$genre = self::first_non_empty(
			[
				$overrides['genre'] ?? '',
				$meta['genre'] ?? '',
				$track['genre'] ?? '',
			],
			64,
			'Electronic'
		);
		$ai_model   = self::clip_text( (string) ( $overrides['ai_model'] ?? $track['ai_model'] ?? 'artasound' ), 120 );
		$public_url = self::clean_url(
			(string) ( $overrides['public_url'] ?? ( $track_id > 0 ? AutoPublishOutbox::public_url( '/listen/' . $track_id . '/' ) : '' ) )
		);
		$lyrics = self::clip_text( (string) ( $overrides['lyrics'] ?? $track['lyrics'] ?? '' ), 4000 );

		return [
			'target'             => 'distrokid',
			'track_id'           => $track_id,
			'title'              => $title,
			'artist_name'        => $artist_name,
			'artist_slug'        => $artist_slug,
			'audio_url'          => $audio_url,
			'audio_mime'         => $audio_mime,
			'cover_url'          => $cover_url,
			'songwriter_credits' => $credits,
			'language'           => $language,
			'explicit'           => $explicit,
			'genre'              => $genre,
			'ai_generated'       => true,
			'ai_model'           => $ai_model,
			'public_url'         => $public_url,
			'lyrics'             => $lyrics,
		];
	}

	/**
	 * Idempotently enqueue (or refresh metadata for) a DistroKid release job when an
	 * AI music track is recorded in AutoPublishOutbox. Never throws.
	 */
	public static function enqueue_from_outbox( $track_id, $creator_id, array $meta = [], $outbox_id = 0 ) {
		try {
			$track_id   = (int) $track_id;
			$creator_id = (int) $creator_id;
			$outbox_id  = (int) $outbox_id;
			if ( $track_id <= 0 || $creator_id <= 0 ) {
				return false;
			}
			if ( ! array_key_exists( 'ai_generated', $meta ) || ! AutoPublishOutbox::is_truthy_flag( $meta['ai_generated'] ) ) {
				return false;
			}
			if ( strtolower( (string) ( $meta['subkind'] ?? '' ) ) === 'audiobook' ) {
				return false;
			}

			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
				return false;
			}

			$track = self::load_track_row( $track_id );
			if ( is_array( $track ) && strtolower( (string) ( $track['kind'] ?? 'music' ) ) === 'audiobook' ) {
				return false;
			}
			if ( ! is_array( $track ) ) {
				$track = [ 'id' => $track_id ];
			}

			self::ensure_table();

			if ( $outbox_id > 0 ) {
				$needs_meta = false;
				foreach ( [ 'artist_name', 'language', 'genre' ] as $mk ) {
					if ( ! isset( $meta[ $mk ] ) || ! is_scalar( $meta[ $mk ] ) || self::clip_text( (string) $meta[ $mk ], 120 ) === '' ) {
						$needs_meta = true;
						break;
					}
				}
				if ( $needs_meta ) {
					$outbox_meta = self::load_outbox_meta( $outbox_id );
					foreach ( [ 'artist_name', 'language', 'genre' ] as $mk ) {
						$has_val = isset( $meta[ $mk ] ) && is_scalar( $meta[ $mk ] ) && self::clip_text( (string) $meta[ $mk ], 120 ) !== '';
						if ( ! $has_val && isset( $outbox_meta[ $mk ] ) && is_scalar( $outbox_meta[ $mk ] ) ) {
							$v = self::clip_text( (string) $outbox_meta[ $mk ], 120 );
							if ( $v !== '' ) {
								$meta[ $mk ] = $v;
							}
						}
					}
				}
			}

			$author  = self::load_author( $creator_id );
			$payload = self::build_release_payload( $track, $author, $meta );
			$json    = self::encode_json( $payload );
			$now     = Data::now();
			$t       = Data::t( self::TABLE );

			$existing = Data::one(
				"SELECT id, status FROM {$t} WHERE track_id = %d LIMIT 1",
				[ $track_id ]
			);

			if ( $existing ) {
				$upd = [
					'outbox_id'    => $outbox_id > 0 ? $outbox_id : (int) ( $existing['outbox_id'] ?? 0 ),
					'creator_id'   => $creator_id,
					'release_json' => $json,
					'updated'      => $now,
				];
				if ( (string) ( $existing['status'] ?? '' ) === self::STATUS_UNPUBLISHED ) {
					$upd['status']            = self::STATUS_PENDING;
					$upd['claim_token']       = '';
					$upd['error_code']        = '';
					$upd['error_message']     = '';
					$upd['verification_note'] = '';
				}
				return false !== $wpdb->update( $t, $upd, [ 'id' => (int) $existing['id'] ] );
			}

			$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			$ok   = $wpdb->insert(
				$t,
				[
					'track_id'          => $track_id,
					'outbox_id'         => $outbox_id,
					'creator_id'        => $creator_id,
					'status'            => self::STATUS_PENDING,
					'worker_id'         => '',
					'claim_token'       => '',
					'claimed_at'        => 0,
					'attempts'          => 0,
					'release_json'      => $json,
					'album_uuid'        => '',
					'hyperfollow_url'   => '',
					'distrokid_url'     => '',
					'verification_note' => '',
					'error_code'        => '',
					'error_message'     => '',
					'published_at'      => 0,
					'created'           => $now,
					'updated'           => $now,
				]
			);
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}
			if ( ! $ok ) {
				$race = Data::one( "SELECT id FROM {$t} WHERE track_id = %d LIMIT 1", [ $track_id ] );
				return (bool) $race;
			}
			return true;
		} catch ( \Throwable $e ) {
			error_log( 'AQ DistroKid::enqueue_from_outbox error: ' . $e->getMessage() );
			return false;
		}
	}

	/** Mark any non-published DistroKid job for a track as unpublished so the worker skips it. */
	public static function mark_unpublished_for_track( $track_id ) {
		try {
			$track_id = (int) $track_id;
			if ( $track_id <= 0 ) {
				return false;
			}
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
				return false;
			}
			self::ensure_table();
			$t   = Data::t( self::TABLE );
			$row = Data::one( "SELECT id, status FROM {$t} WHERE track_id = %d LIMIT 1", [ $track_id ] );
			if ( ! $row || (string) ( $row['status'] ?? '' ) === self::STATUS_PUBLISHED ) {
				return false;
			}
			$ok = $wpdb->update(
				$t,
				[
					'status'      => self::STATUS_UNPUBLISHED,
					'claim_token' => '',
					'updated'     => Data::now(),
				],
				[ 'id' => (int) $row['id'] ]
			);
			return false !== $ok;
		} catch ( \Throwable $e ) {
			error_log( 'AQ DistroKid::mark_unpublished_for_track error: ' . $e->getMessage() );
			return false;
		}
	}

	/** Fetch a single DistroKid job row by track_id, or null. */
	public static function get_by_track( $track_id ) {
		$track_id = (int) $track_id;
		if ( $track_id <= 0 ) {
			return null;
		}
		self::ensure_table();
		return Data::one(
			'SELECT * FROM ' . Data::t( self::TABLE ) . ' WHERE track_id = %d LIMIT 1',
			[ $track_id ]
		);
	}

	/**
	 * POST /wp-json/aq/v1/autopublish/distrokid/claim (auth: worker)
	 *
	 * Reclaims expired `processing` leases (> LEASE_SECONDS), then atomically claims the
	 * oldest `pending` job, minting a single-use `claim_token`. Never reclaims `needs_verification`.
	 */
	public static function rest_claim( $req ) {
		self::ensure_table();
		global $wpdb;
		$t         = Data::t( self::TABLE );
		$now       = Data::now();
		$worker_id = self::clip_text( (string) Rest::p( $req, 'worker_id', 'distrokid-worker' ), 80 );
		if ( $worker_id === '' ) {
			$worker_id = 'distrokid-worker';
		}

		// Reclaim only stale `processing` leases — NEVER `needs_verification`, `failed`, or `published`.
		$cutoff = $now - self::LEASE_SECONDS;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET status = %s, claim_token = '', claimed_at = 0, updated = %d WHERE status = %s AND claimed_at > 0 AND claimed_at < %d",
				self::STATUS_PENDING,
				$now,
				self::STATUS_PROCESSING,
				$cutoff
			)
		);

		$row = Data::one(
			"SELECT * FROM {$t} WHERE status = %s ORDER BY id ASC LIMIT 1",
			[ self::STATUS_PENDING ]
		);
		if ( ! $row ) {
			return [ 'ok' => true, 'job' => null ];
		}

		$token    = bin2hex( random_bytes( 16 ) );
		$attempts = (int) ( $row['attempts'] ?? 0 ) + 1;
		$claimed  = $wpdb->update(
			$t,
			[
				'status'      => self::STATUS_PROCESSING,
				'worker_id'   => $worker_id,
				'claim_token' => $token,
				'claimed_at'  => $now,
				'attempts'    => $attempts,
				'updated'     => $now,
			],
			[
				'id'     => (int) $row['id'],
				'status' => self::STATUS_PENDING,
			]
		);

		if ( ! $claimed ) {
			return [ 'ok' => true, 'job' => null ];
		}

		$fresh = Data::one( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", [ (int) $row['id'] ] );
		return [ 'ok' => true, 'job' => self::format_worker_job( $fresh ) ];
	}

	/**
	 * POST /wp-json/aq/v1/autopublish/distrokid/status (auth: worker)
	 *
	 * Updates a claimed job to `processing`, `needs_verification`, `published`, or `failed`.
	 * Requires matching `claim_token` (constant-time) and atomic CAS UPDATE so stale workers
	 * cannot clobber a reclaimed or unpublished job.
	 */
	public static function rest_status( $req ) {
		self::ensure_table();
		global $wpdb;
		$t           = Data::t( self::TABLE );
		$job_id      = Rest::pint( $req, 'job_id', 0 );
		$claim_token = trim( (string) Rest::p( $req, 'claim_token', '' ) );
		$status      = strtolower( trim( (string) Rest::p( $req, 'status', '' ) ) );

		if ( $job_id <= 0 ) {
			return Rest::err( 'invalid_job', 'Missing or invalid job_id', 400 );
		}
		if ( ! in_array( $status, self::WORKER_STATUSES, true ) ) {
			return Rest::err( 'invalid_status', 'Status must be processing, needs_verification, published, or failed', 400 );
		}

		$row = Data::one( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", [ $job_id ] );
		if ( ! $row ) {
			return Rest::err( 'not_found', 'DistroKid job not found', 404 );
		}

		$stored_token = (string) ( $row['claim_token'] ?? '' );
		if (
			(string) ( $row['status'] ?? '' ) !== self::STATUS_PROCESSING
			|| $stored_token === ''
			|| $claim_token === ''
			|| ! hash_equals( $stored_token, $claim_token )
		) {
			return Rest::err( 'claim_mismatch', 'Job is not actively claimed with this claim_token', 409 );
		}

		$now = Data::now();
		$upd = [ 'updated' => $now ];

		if ( $status === self::STATUS_PROCESSING ) {
			$upd['claimed_at'] = $now;
			$note              = Rest::p( $req, 'verification_note', null );
			if ( null !== $note ) {
				$upd['verification_note'] = self::scrub_text( (string) $note, 500 );
			}
		} elseif ( $status === self::STATUS_NEEDS_VERIFICATION ) {
			$note = trim( (string) Rest::p( $req, 'verification_note', '' ) );
			if ( $note === '' ) {
				$note = 'DistroKid requires 2FA or email verification — complete verification and resume in Studio.';
			}
			$upd['status']            = self::STATUS_NEEDS_VERIFICATION;
			$upd['claim_token']       = '';
			$upd['verification_note'] = self::scrub_text( $note, 500 );
			$upd['error_code']        = 'needs_verification';
			$upd['error_message']     = '';
		} elseif ( $status === self::STATUS_PUBLISHED ) {
			$album_uuid = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) Rest::p( $req, 'album_uuid', '' ) );
			$album_uuid = substr( (string) $album_uuid, 0, 120 );

			$raw_hf = trim( (string) Rest::p( $req, 'hyperfollow_url', '' ) );
			$raw_dk = trim( (string) Rest::p( $req, 'distrokid_url', '' ) );
			$hf_url = self::validate_distrokid_url( $raw_hf );
			$dk_url = self::validate_distrokid_url( $raw_dk );

			if ( $raw_hf !== '' && $hf_url === '' ) {
				return Rest::err( 'invalid_url', 'hyperfollow_url must be an https:// distrokid.com or hyperfollow.com URL', 400 );
			}
			if ( $raw_dk !== '' && $dk_url === '' ) {
				return Rest::err( 'invalid_url', 'distrokid_url must be an https:// distrokid.com or hyperfollow.com URL', 400 );
			}
			if ( ! self::has_confirmed_release( $album_uuid, $hf_url, $dk_url ) ) {
				return Rest::err( 'unconfirmed_publish', 'Published status requires album_uuid, hyperfollow_url, or a confirmed DistroKid release URL', 400 );
			}

			$upd['status']            = self::STATUS_PUBLISHED;
			$upd['claim_token']       = '';
			$upd['album_uuid']        = $album_uuid;
			$upd['hyperfollow_url']   = $hf_url;
			$upd['distrokid_url']     = $dk_url;
			$upd['published_at']      = $now;
			$upd['verification_note'] = '';
			$upd['error_code']        = '';
			$upd['error_message']     = '';
		} else {
			$err_code = preg_replace( '/[^a-zA-Z0-9_.-]/', '', (string) Rest::p( $req, 'error_code', 'worker_error' ) );
			$err_code = substr( $err_code !== '' ? $err_code : 'worker_error', 0, 64 );
			$err_msg  = self::scrub_text( (string) Rest::p( $req, 'error_message', 'Submission failed' ), 500 );

			$upd['status']        = self::STATUS_FAILED;
			$upd['claim_token']   = '';
			$upd['error_code']    = $err_code;
			$upd['error_message'] = $err_msg;
		}

		// Atomic CAS UPDATE: prevents a stale worker from overwriting a concurrently reclaimed or unpublished row.
		$affected = $wpdb->update(
			$t,
			$upd,
			[
				'id'          => $job_id,
				'status'      => self::STATUS_PROCESSING,
				'claim_token' => $stored_token,
			]
		);
		if ( false === $affected || ( (int) $affected === 0 && $status !== self::STATUS_PROCESSING ) ) {
			return Rest::err( 'claim_mismatch', 'Job is no longer actively claimed with this claim_token', 409 );
		}

		$fresh = Data::one( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", [ $job_id ] );
		if (
			$status === self::STATUS_PROCESSING
			&& ( (int) $affected === 0 )
			&& ( ! is_array( $fresh ) || (string) ( $fresh['status'] ?? '' ) !== self::STATUS_PROCESSING || ! hash_equals( $stored_token, (string) ( $fresh['claim_token'] ?? '' ) ) )
		) {
			return Rest::err( 'claim_mismatch', 'Job is no longer actively claimed with this claim_token', 409 );
		}

		return [ 'ok' => true, 'job' => self::format_public_job( $fresh ) ];
	}

	/**
	 * GET /wp-json/aq/v1/autopublish/distrokid/jobs (auth: user; admins see all + counts)
	 */
	public static function rest_list( $req ) {
		self::ensure_table();
		$t        = Data::t( self::TABLE );
		$is_admin = self::admin_ok();
		$uid      = Rest::uid();
		$track_id = Rest::pint( $req, 'track_id', 0 );

		$where = [];
		$args  = [];
		if ( ! $is_admin ) {
			$where[] = 'creator_id = %d';
			$args[]  = $uid;
		}
		if ( $track_id > 0 ) {
			$where[] = 'track_id = %d';
			$args[]  = $track_id;
		}
		$sql = "SELECT * FROM {$t}";
		if ( ! empty( $where ) ) {
			$sql .= ' WHERE ' . implode( ' AND ', $where );
		}
		$sql .= ' ORDER BY id DESC LIMIT 100';

		$rows  = Data::all( $sql, $args );
		$items = array_map( [ self::class, 'format_public_job' ], $rows );

		$out = [
			'ok'       => true,
			'is_admin' => $is_admin,
			'items'    => $items,
		];

		if ( $is_admin ) {
			$counts = [
				self::STATUS_PENDING            => 0,
				self::STATUS_PROCESSING         => 0,
				self::STATUS_NEEDS_VERIFICATION => 0,
				self::STATUS_PUBLISHED          => 0,
				self::STATUS_FAILED             => 0,
				self::STATUS_UNPUBLISHED        => 0,
			];
			foreach ( Data::all( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status" ) as $c ) {
				$st = (string) ( $c['status'] ?? '' );
				if ( array_key_exists( $st, $counts ) ) {
					$counts[ $st ] = (int) $c['n'];
				}
			}
			$out['counts']            = $counts;
			$out['worker_configured'] = trim( (string) Secrets::get( 'BOT_WORKER_TOKEN' ) ) !== '';
		}

		$res = new \WP_REST_Response( $out, 200 );
		$res->header( 'Cache-Control', 'private, no-store' );
		return $res;
	}

	/**
	 * POST /wp-json/aq/v1/autopublish/distrokid/jobs/{id}/retry (auth: admin)
	 *
	 * Resumes a `needs_verification` job (after operator completes 2FA) or retries a `failed` job.
	 */
	public static function rest_retry( $req ) {
		self::ensure_table();
		global $wpdb;
		$t      = Data::t( self::TABLE );
		$job_id = Rest::pint( $req, 'id', 0 );
		if ( $job_id <= 0 ) {
			return Rest::err( 'invalid_job', 'Invalid job ID', 400 );
		}
		$row = Data::one( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", [ $job_id ] );
		if ( ! $row ) {
			return Rest::err( 'not_found', 'DistroKid job not found', 404 );
		}
		$st = (string) ( $row['status'] ?? '' );
		if ( ! in_array( $st, [ self::STATUS_NEEDS_VERIFICATION, self::STATUS_FAILED ], true ) ) {
			return Rest::err( 'not_retryable', 'Only needs_verification or failed jobs can be re-queued', 409 );
		}
		$wpdb->update(
			$t,
			[
				'status'            => self::STATUS_PENDING,
				'claim_token'       => '',
				'claimed_at'        => 0,
				'verification_note' => '',
				'error_code'        => '',
				'error_message'     => '',
				'updated'           => Data::now(),
			],
			[ 'id' => $job_id ]
		);
		$fresh = Data::one( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", [ $job_id ] );
		return [ 'ok' => true, 'job' => self::format_public_job( $fresh ) ];
	}

	/** Validate that a DistroKid/HyperFollow URL uses https and an allowlisted DistroKid host. */
	public static function validate_distrokid_url( $url ) {
		$u = trim( (string) $url );
		if ( $u === '' ) {
			return '';
		}
		$parts = parse_url( $u );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( $scheme !== 'https' || ! in_array( $host, self::ALLOWED_HOSTS, true ) ) {
			return '';
		}
		return self::clean_url( $u );
	}

	/**
	 * Verify that a `published` status payload carries a concrete release confirmation:
	 * non-empty album_uuid, non-empty validated hyperfollow_url, or a validated distrokid_url
	 * whose path is not the unsubmitted `/new/` or `/signin/` page.
	 */
	public static function has_confirmed_release( $album_uuid, $hf_url, $dk_url ) {
		if ( trim( (string) $album_uuid ) !== '' || trim( (string) $hf_url ) !== '' ) {
			return true;
		}
		$dk = trim( (string) $dk_url );
		if ( $dk === '' ) {
			return false;
		}
		$path = (string) ( parse_url( $dk, PHP_URL_PATH ) ?? '/' );
		return ! preg_match( '#^/(new|signin)(/|$)#i', $path );
	}

	/** Scrub credential-like patterns from worker messages before persisting. */
	public static function scrub_text( $text, $max = 500 ) {
		$s = self::clip_text( (string) $text, $max * 2 );
		$s = preg_replace( '/(Bearer\s+)[A-Za-z0-9._~+\/=-]{8,}/i', '$1[REDACTED]', $s );
		$s = preg_replace( '/(password|passwd|token|secret)(\s*[:=]\s*)([^\s,&;"\']+)/i', '$1$2[REDACTED]', (string) $s );
		return self::clip_text( (string) $s, $max );
	}

	// ── Internal helpers ───────────────────────────────────────────────────────

	private static function format_public_job( array $row ) {
		$release = Data::dec( (string) ( $row['release_json'] ?? '' ) );
		if ( ! is_array( $release ) ) {
			$release = [];
		}
		return [
			'id'                => (int) ( $row['id'] ?? 0 ),
			'track_id'          => (int) ( $row['track_id'] ?? 0 ),
			'outbox_id'         => (int) ( $row['outbox_id'] ?? 0 ),
			'creator_id'        => (int) ( $row['creator_id'] ?? 0 ),
			'target'            => 'distrokid',
			'status'            => (string) ( $row['status'] ?? self::STATUS_PENDING ),
			'attempts'          => (int) ( $row['attempts'] ?? 0 ),
			'title'             => (string) ( $release['title'] ?? '' ),
			'artist_name'       => (string) ( $release['artist_name'] ?? '' ),
			'language'          => (string) ( $release['language'] ?? '' ),
			'genre'             => (string) ( $release['genre'] ?? '' ),
			'public_url'        => (string) ( $release['public_url'] ?? '' ),
			'album_uuid'        => (string) ( $row['album_uuid'] ?? '' ),
			'hyperfollow_url'   => (string) ( $row['hyperfollow_url'] ?? '' ),
			'distrokid_url'     => (string) ( $row['distrokid_url'] ?? '' ),
			'verification_note' => (string) ( $row['verification_note'] ?? '' ),
			'error_code'        => (string) ( $row['error_code'] ?? '' ),
			'error_message'     => (string) ( $row['error_message'] ?? '' ),
			'published_at'      => (int) ( $row['published_at'] ?? 0 ),
			'created'           => (int) ( $row['created'] ?? 0 ),
			'updated'           => (int) ( $row['updated'] ?? 0 ),
		];
	}

	private static function format_worker_job( array $row ) {
		$release = Data::dec( (string) ( $row['release_json'] ?? '' ) );
		if ( ! is_array( $release ) ) {
			$release = [];
		}
		return [
			'id'          => (int) ( $row['id'] ?? 0 ),
			'track_id'    => (int) ( $row['track_id'] ?? 0 ),
			'outbox_id'   => (int) ( $row['outbox_id'] ?? 0 ),
			'creator_id'  => (int) ( $row['creator_id'] ?? 0 ),
			'target'      => 'distrokid',
			'status'      => (string) ( $row['status'] ?? self::STATUS_PROCESSING ),
			'claim_token' => (string) ( $row['claim_token'] ?? '' ),
			'worker_id'   => (string) ( $row['worker_id'] ?? '' ),
			'attempts'    => (int) ( $row['attempts'] ?? 0 ),
			'release'     => $release,
			'created'     => (int) ( $row['created'] ?? 0 ),
			'updated'     => (int) ( $row['updated'] ?? 0 ),
		];
	}

	private static function load_track_row( $track_id ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$row  = Data::one( 'SELECT * FROM ' . Data::t( 'aq_tracks' ) . ' WHERE id = %d LIMIT 1', [ (int) $track_id ] );
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
		return is_array( $row ) ? $row : null;
	}

	private static function load_outbox_meta( $outbox_id ) {
		$outbox_id = (int) $outbox_id;
		if ( $outbox_id <= 0 ) {
			return [];
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return [];
		}
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$raw  = Data::col(
			'SELECT meta_json FROM ' . Data::t( AutoPublishOutbox::TABLE ) . ' WHERE id = %d LIMIT 1',
			[ $outbox_id ]
		);
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
		if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
			return [];
		}
		$dec = Data::dec( $raw );
		return is_array( $dec ) ? $dec : [];
	}

	private static function load_author( $creator_id ) {
		if ( is_callable( self::$author_loader ) ) {
			$res = call_user_func( self::$author_loader, (int) $creator_id );
			return is_array( $res ) ? $res : [];
		}
		if ( function_exists( 'get_userdata' ) ) {
			$u = get_userdata( (int) $creator_id );
			if ( is_object( $u ) ) {
				return [
					'name' => (string) ( $u->display_name ?? '' ),
					'slug' => (string) ( $u->user_nicename ?? '' ),
				];
			}
		}
		return [];
	}

	private static function first_non_empty( array $candidates, $max, $fallback ) {
		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}
			$clipped = self::clip_text( (string) $candidate, $max );
			if ( $clipped !== '' ) {
				return $clipped;
			}
		}
		return $fallback;
	}

	private static function clip_text( $text, $max ) {
		$s = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $text ) : trim( strip_tags( (string) $text ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, $max );
		}
		return substr( $s, 0, $max );
	}

	private static function clean_url( $url ) {
		$u = trim( (string) $url );
		if ( $u === '' ) {
			return '';
		}
		if ( function_exists( 'esc_url_raw' ) ) {
			$u = esc_url_raw( $u );
		}
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $u, 0, 600 );
		}
		return substr( $u, 0, 600 );
	}

	private static function encode_json( array $data ) {
		if ( function_exists( 'wp_json_encode' ) ) {
			$enc = wp_json_encode( $data );
			return is_string( $enc ) ? $enc : '{}';
		}
		$enc = json_encode( $data );
		return is_string( $enc ) ? $enc : '{}';
	}
}
