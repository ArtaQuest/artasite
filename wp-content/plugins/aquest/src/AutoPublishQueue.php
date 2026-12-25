<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Idempotent auto-publish distribution queue worker (#354).
 *
 * Reads pending AI-generated items from the outbox (`aq_autopublish_outbox`, #353),
 * fans each item out into per-(kind, item_id, platform) jobs in `aq_autopublish_jobs`,
 * claims due jobs atomically with lease expiration + reclaim, checkpoints platform post IDs
 * immediately after upload (preventing double-posting across crashes/reclaims), and dispatches
 * through a single pluggable dispatcher backed by AQ\LyricVideoPublisher (so #355 adapters plug in).
 *
 * Security & operational invariants:
 *   - Admin kill switch (`aq_autopublish_enabled`) defaults OFF until the owner turns it on.
 *   - Admin REST endpoints enforce cookie-session `manage_options` (rejects anonymous, non-admin,
 *     and delegated AQ\Api tokens).
 *   - Every stored error string is scrubbed via `LyricVideoPublisher::scrub_secrets()`.
 *   - Non-video items on video-only platforms are marked `skipped` with an explicit reason; never
 *     fakes success.
 */
final class AutoPublishQueue {

	const TABLE          = 'aq_autopublish_jobs';
	const OUTBOX_TABLE   = 'aq_autopublish_outbox';
	const SCHEMA_OPT     = 'aq_autopublish_jobs_v1';
	const ENABLED_OPT    = 'aq_autopublish_enabled';
	const MAX_ATTEMPTS   = 5;
	const LEASE_S        = 900;  // 15-minute worker lease
	const BASE_BACKOFF_S = 60;   // 1m, 2m, 4m, 8m... capped at MAX_BACKOFF_S
	const MAX_BACKOFF_S  = 3600;
	const BATCH_LIMIT    = 5;
	const MAX_ERROR_LEN  = 500;

	const STATUSES = [
		'queued',
		'running',
		'retry',
		'published',
		'failed',
		'dead',
		'not_connected',
		'skipped',
	];

	const DEFAULT_PLATFORMS = [
		'youtube',
		'shorts',
		'instagram',
		'facebook',
		'x',
		'bsky',
		'tiktok',
		'soundcloud',
		'linkedin',
	];

	const VIDEO_PLATFORMS = [
		'youtube',
		'shorts',
		'instagram',
		'facebook',
		'x',
		'bsky',
		'tiktok',
	];

	const VIDEO_KINDS = [
		'lyric_video',
		'film',
		'animation',
	];

	const AUDIO_KINDS = [
		'track',
	];

	const IMAGE_KINDS = [
		'illustration',
	];

	const TEXT_KINDS = [
		'book',
		'notebook',
	];

	const CANCELLED_OUTBOX_STATUSES = [
		'unpublished',
		'removed',
		'cancelled',
		'canceled',
		'deleted',
	];

	/** Test seams (all null in production). */
	public static $clock_fn            = null;
	public static $secrets_fn          = null;
	public static $outbox_reader       = null;
	public static $outbox_updater      = null;
	public static $dispatch_fn         = null;
	public static $media_loader_fn     = null;
	public static $after_checkpoint_fn = null;

	/** Pluggable per-platform adapters registered by #355 or tests: platform => callable. */
	private static $adapters = [];

	/** Fallback option storage when WordPress option helpers are absent (CLI tests). */
	private static $mem_enabled = false;

	/** Wire REST routes on plugins_loaded. */
	public static function boot() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'rest_api_init', [ self::class, 'register_routes' ], 100 );
		}
	}

	/** Current unix timestamp (respects test seam). */
	public static function now() {
		if ( is_callable( self::$clock_fn ) ) {
			return (int) call_user_func( self::$clock_fn );
		}
		return class_exists( 'AQ\\Data' ) ? Data::now() : time();
	}

	/** Clamp attempts into 1..MAX_ATTEMPTS. */
	public static function clamp_attempts( $attempts ) {
		$n = (int) $attempts;
		if ( $n < 1 ) {
			return 1;
		}
		if ( $n > self::MAX_ATTEMPTS ) {
			return self::MAX_ATTEMPTS;
		}
		return $n;
	}

	/** Exponential backoff in seconds: 60, 120, 240, 480... capped at 3600. */
	public static function backoff_seconds( $attempts ) {
		$n = self::clamp_attempts( $attempts );
		return min( self::MAX_BACKOFF_S, self::BASE_BACKOFF_S * ( 1 << ( $n - 1 ) ) );
	}

	/** Kill switch state (defaults OFF until explicitly enabled by an admin). */
	public static function is_enabled() {
		if ( function_exists( 'get_option' ) ) {
			$val = get_option( self::ENABLED_OPT, '0' );
			return $val === '1' || $val === 1 || $val === true;
		}
		return (bool) self::$mem_enabled;
	}

	/** Set the admin kill switch (stored as non-autoloaded option '1'/'0'). */
	public static function set_enabled( $enabled ) {
		$flag = (bool) $enabled;
		if ( function_exists( 'update_option' ) ) {
			update_option( self::ENABLED_OPT, $flag ? '1' : '0', false );
		} else {
			self::$mem_enabled = $flag;
		}
		return $flag;
	}

	/** Register a custom platform adapter (used by #355 for TikTok, SoundCloud, LinkedIn, etc.). */
	public static function register_adapter( $platform, callable $handler ) {
		$key = self::clean_key( $platform );
		if ( $key !== '' ) {
			self::$adapters[ $key ] = $handler;
		}
	}

	/** Check whether a custom adapter is registered for a platform. */
	public static function has_adapter( $platform ) {
		$key = self::clean_key( $platform );
		return $key !== '' && isset( self::$adapters[ $key ] );
	}

	/** Clear registered adapters (for test isolation). */
	public static function reset_adapters() {
		self::$adapters = [];
	}

	/** Effective list of target platforms (filterable so #355 can extend cleanly). */
	public static function target_platforms() {
		$platforms = array_values( array_unique( array_merge( self::DEFAULT_PLATFORMS, array_keys( self::$adapters ) ) ) );
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'aq_autopublish_platforms', $platforms );
			if ( is_array( $filtered ) && ! empty( $filtered ) ) {
				$platforms = array_values( array_unique( array_filter( array_map( [ self::class, 'clean_key' ], $filtered ) ) ) );
			}
		}
		return $platforms;
	}

	/** Idempotent job table creation (same pattern as CastPostQueue). */
	public static function ensure_table() {
		if ( function_exists( 'get_option' ) && get_option( self::SCHEMA_OPT ) ) {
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
		$sql     = "CREATE TABLE IF NOT EXISTS {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			outbox_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			kind VARCHAR(32) NOT NULL DEFAULT '',
			item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			creator_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			platform VARCHAR(32) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'queued',
			attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			lease_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
			claim_token VARCHAR(64) NOT NULL DEFAULT '',
			payload_json LONGTEXT NOT NULL,
			platform_post_id VARCHAR(191) NOT NULL DEFAULT '',
			published_url VARCHAR(512) NOT NULL DEFAULT '',
			result_json LONGTEXT NULL,
			last_error TEXT NULL,
			published_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			UNIQUE KEY uq_kind_item_platform (kind, item_id, platform),
			KEY idx_status_next (status, next_attempt_at),
			KEY idx_outbox_id (outbox_id)
		) {$charset};";
		if ( function_exists( 'dbDelta' ) ) {
			dbDelta( $sql );
		} else {
			$wpdb->query( $sql );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::SCHEMA_OPT, 1, false );
		}
	}

	/**
	 * Idempotently enqueue one job per (kind, item_id, platform).
	 * Never creates a duplicate and never overwrites published/running/dead/not_connected/skipped rows.
	 */
	public static function enqueue_job( $kind, $item_id, $platform, array $meta = [] ) {
		self::ensure_table();
		global $wpdb;

		$kind       = self::clean_key( $kind );
		$platform   = self::clean_key( $platform );
		$item_id    = (int) $item_id;
		$outbox_id  = (int) ( $meta['outbox_id'] ?? 0 );
		$creator_id = (int) ( $meta['creator_id'] ?? 0 );

		if ( $kind === '' || $item_id <= 0 || $platform === '' ) {
			return new \WP_Error( 'bad_job_key', 'Invalid kind, item_id, or platform.', [ 'status' => 400 ] );
		}

		$t        = Data::t( self::TABLE );
		$now      = self::now();
		$payload  = self::encode_json( self::sanitize_payload( $kind, $item_id, $creator_id, $meta ) );
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE kind = %s AND item_id = %d AND platform = %s LIMIT 1",
				$kind,
				$item_id,
				$platform
			),
			ARRAY_A
		);

		if ( $existing ) {
			if ( in_array( $existing['status'], [ 'queued', 'retry' ], true ) ) {
				$wpdb->update(
					$t,
					[
						'outbox_id'    => $outbox_id ?: (int) $existing['outbox_id'],
						'creator_id'   => $creator_id ?: (int) $existing['creator_id'],
						'payload_json' => $payload,
						'updated_at'   => $now,
					],
					[ 'id' => (int) $existing['id'] ]
				);
			}
			return [
				'ok'      => true,
				'job_id'  => (int) $existing['id'],
				'status'  => (string) $existing['status'],
				'deduped' => true,
			];
		}

		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$ok   = $wpdb->insert(
			$t,
			[
				'outbox_id'        => $outbox_id,
				'kind'             => $kind,
				'item_id'          => $item_id,
				'creator_id'       => $creator_id,
				'platform'         => $platform,
				'status'           => 'queued',
				'attempts'         => 0,
				'next_attempt_at'  => $now,
				'lease_until'      => 0,
				'claim_token'      => '',
				'payload_json'     => $payload,
				'platform_post_id' => '',
				'published_url'    => '',
				'result_json'      => '',
				'last_error'       => '',
				'published_at'     => 0,
				'created_at'       => $now,
				'updated_at'       => $now,
			]
		);
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}

		if ( ! $ok ) {
			$race = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, status FROM {$t} WHERE kind = %s AND item_id = %d AND platform = %s LIMIT 1",
					$kind,
					$item_id,
					$platform
				),
				ARRAY_A
			);
			if ( $race ) {
				return [
					'ok'      => true,
					'job_id'  => (int) $race['id'],
					'status'  => (string) $race['status'],
					'deduped' => true,
				];
			}
			return new \WP_Error( 'enqueue_failed', 'Failed to insert auto-publish job.', [ 'status' => 500 ] );
		}

		return [
			'ok'      => true,
			'job_id'  => (int) $wpdb->insert_id,
			'status'  => 'queued',
			'deduped' => false,
		];
	}

	/**
	 * Expand one outbox row into per-platform jobs (idempotently).
	 * Refuses non-AI items and cancels pending jobs if the outbox row was unpublished/removed.
	 */
	public static function enqueue_outbox_item( array $row, array $platforms = [] ) {
		$kind       = self::clean_key( $row['kind'] ?? '' );
		$item_id    = (int) ( $row['item_id'] ?? 0 );
		$creator_id = (int) ( $row['creator_id'] ?? 0 );
		$outbox_id  = (int) ( $row['id'] ?? $row['outbox_id'] ?? 0 );
		$status     = self::clean_key( $row['status'] ?? 'pending' );

		if ( $kind === '' || $item_id <= 0 ) {
			return [ 'ok' => false, 'reason' => 'invalid_outbox_row', 'jobs' => [] ];
		}

		if ( array_key_exists( 'ai_generated', $row ) && ! (bool) $row['ai_generated'] ) {
			return [ 'ok' => true, 'skipped_non_ai' => true, 'jobs' => [] ];
		}

		if ( in_array( $status, self::CANCELLED_OUTBOX_STATUSES, true ) ) {
			$cancelled = self::cancel_item( $kind, $item_id, 'outbox_' . $status );
			return [ 'ok' => true, 'cancelled' => $cancelled, 'jobs' => [] ];
		}

		$meta = [];
		if ( isset( $row['meta_json'] ) && is_string( $row['meta_json'] ) && $row['meta_json'] !== '' ) {
			$dec = json_decode( $row['meta_json'], true );
			if ( is_array( $dec ) ) {
				$meta = $dec;
			}
		} elseif ( isset( $row['meta'] ) && is_array( $row['meta'] ) ) {
			$meta = $row['meta'];
		}

		$meta = array_merge(
			$meta,
			[
				'outbox_id'  => $outbox_id,
				'creator_id' => $creator_id,
				'url'        => (string) ( $row['public_url'] ?? $row['url'] ?? $meta['url'] ?? '' ),
				'title'      => (string) ( $row['title'] ?? $meta['title'] ?? '' ),
				'caption'    => (string) ( $row['caption'] ?? $meta['caption'] ?? '' ),
			]
		);

		$targets = ! empty( $platforms ) ? $platforms : self::target_platforms();
		$jobs    = [];
		foreach ( $targets as $platform ) {
			$res = self::enqueue_job( $kind, $item_id, $platform, $meta );
			if ( ! is_wp_error( $res ) ) {
				$jobs[ $platform ] = $res;
			}
		}

		return [ 'ok' => true, 'jobs' => $jobs ];
	}

	/** Cancel queued/retry jobs for an unpublished or removed item (never touches published rows). */
	public static function cancel_item( $kind, $item_id, $reason = 'unpublished' ) {
		self::ensure_table();
		global $wpdb;
		$kind    = self::clean_key( $kind );
		$item_id = (int) $item_id;
		if ( $kind === '' || $item_id <= 0 ) {
			return 0;
		}
		$t   = Data::t( self::TABLE );
		$now = self::now();
		$msg = self::clip_error( $reason );
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET status = 'skipped', next_attempt_at = 0, lease_until = 0, claim_token = '', last_error = %s, updated_at = %d
				 WHERE kind = %s AND item_id = %d AND status IN ('queued', 'retry')",
				$msg,
				$now,
				$kind,
				$item_id
			)
		);
	}

	/**
	 * Read pending outbox rows and expand them into per-platform jobs.
	 * Safe when `aq_autopublish_outbox` (#353) is not yet installed.
	 */
	public static function expand_outbox( $limit = 20 ) {
		$limit = max( 1, min( 100, (int) $limit ) );
		$rows  = self::read_pending_outbox( $limit );
		$count = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$res = self::enqueue_outbox_item( $row );
			if ( ! empty( $res['ok'] ) ) {
				$count++;
				$oid = (int) ( $row['id'] ?? $row['outbox_id'] ?? 0 );
				if ( $oid > 0 ) {
					self::mark_outbox_expanded( $oid );
				}
			}
		}
		return $count;
	}

	/**
	 * Atomically claim the next due job (or reclaim an expired lease) and increment attempts.
	 * Respects the kill switch: returns null when `aq_autopublish_enabled` is OFF.
	 */
	public static function claim_next( $now = null ) {
		if ( ! self::is_enabled() ) {
			return null;
		}
		self::ensure_table();
		global $wpdb;
		$t     = Data::t( self::TABLE );
		$now   = null !== $now ? (int) $now : self::now();
		$lease = $now + self::LEASE_S;

		for ( $try = 0; $try < 3; $try++ ) {
			$cand = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id FROM {$t}
					 WHERE attempts < %d
					   AND ((status IN ('queued', 'retry') AND next_attempt_at <= %d)
					     OR (status = 'running' AND lease_until > 0 AND lease_until < %d))
					 ORDER BY id ASC
					 LIMIT 1",
					self::MAX_ATTEMPTS,
					$now,
					$now
				),
				ARRAY_A
			);
			if ( ! $cand ) {
				return null;
			}

			$token   = bin2hex( random_bytes( 24 ) );
			$updated = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$t}
					 SET status = 'running',
					     attempts = attempts + 1,
					     claim_token = %s,
					     lease_until = %d,
					     updated_at = %d
					 WHERE id = %d
					   AND attempts < %d
					   AND ((status IN ('queued', 'retry') AND next_attempt_at <= %d)
					     OR (status = 'running' AND lease_until > 0 AND lease_until < %d))",
					$token,
					$lease,
					$now,
					(int) $cand['id'],
					self::MAX_ATTEMPTS,
					$now,
					$now
				)
			);

			if ( $updated <= 0 ) {
				continue;
			}

			$job = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", (int) $cand['id'] ),
				ARRAY_A
			);
			if ( ! $job || ! hash_equals( (string) $job['claim_token'], $token ) ) {
				continue;
			}

			$job['id']         = (int) $job['id'];
			$job['outbox_id']  = (int) $job['outbox_id'];
			$job['item_id']    = (int) $job['item_id'];
			$job['creator_id'] = (int) $job['creator_id'];
			$job['attempts']   = (int) $job['attempts'];
			$job['payload']    = json_decode( (string) $job['payload_json'], true ) ?: [];
			return $job;
		}

		return null;
	}

	/**
	 * Checkpoint platform_post_id + published_url immediately after a successful upload
	 * so a crash or reclaimed lease can never upload the same item twice.
	 */
	public static function checkpoint( $job_id, $claim_token, $platform_post_id, $published_url = '' ) {
		self::ensure_table();
		global $wpdb;
		$t       = Data::t( self::TABLE );
		$now     = self::now();
		$post_id = self::clean_post_id( $platform_post_id );
		$url     = self::clean_https_url( $published_url );

		$updated = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET platform_post_id = %s,
				     published_url = %s,
				     lease_until = %d,
				     updated_at = %d
				 WHERE id = %d AND status = 'running' AND claim_token = %s",
				$post_id,
				$url,
				$now + self::LEASE_S,
				$now,
				(int) $job_id,
				(string) $claim_token
			)
		);
		return $updated > 0;
	}

	/** Finalize a running job as `published`. */
	public static function complete_job( $job_id, $claim_token, $platform_post_id, $published_url = '', array $result = [] ) {
		self::ensure_table();
		global $wpdb;
		$t       = Data::t( self::TABLE );
		$now     = self::now();
		$post_id = self::clean_post_id( $platform_post_id );
		$url     = self::clean_https_url( $published_url );

		$updated = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET status = 'published',
				     claim_token = '',
				     lease_until = 0,
				     platform_post_id = %s,
				     published_url = %s,
				     result_json = %s,
				     last_error = '',
				     published_at = %d,
				     updated_at = %d
				 WHERE id = %d AND status = 'running' AND claim_token = %s",
				$post_id,
				$url,
				self::encode_json( $result ),
				$now,
				$now,
				(int) $job_id,
				(string) $claim_token
			)
		);
		return $updated > 0;
	}

	/** Mark a running job with a non-retried terminal status (`not_connected` or `skipped`). */
	public static function mark_terminal( $job_id, $claim_token, $status, $reason, array $secrets = [], array $result = [] ) {
		self::ensure_table();
		global $wpdb;
		if ( ! in_array( $status, [ 'not_connected', 'skipped' ], true ) ) {
			$status = 'skipped';
		}
		$t   = Data::t( self::TABLE );
		$now = self::now();
		$err = self::scrub_and_clip( $reason, $secrets );

		$updated = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET status = %s,
				     next_attempt_at = 0,
				     lease_until = 0,
				     claim_token = '',
				     result_json = %s,
				     last_error = %s,
				     updated_at = %d
				 WHERE id = %d AND status = 'running' AND claim_token = %s",
				$status,
				self::encode_json( $result ),
				$err,
				$now,
				(int) $job_id,
				(string) $claim_token
			)
		);
		return $updated > 0;
	}

	/**
	 * Record a failure on a running job and schedule exponential backoff (`retry`) or `dead`.
	 * Scrubs all secret values before storing `last_error`.
	 */
	public static function fail_job( $job_id, $claim_token, $attempts, $error, array $secrets = [], array $result = [] ) {
		self::ensure_table();
		global $wpdb;
		$t        = Data::t( self::TABLE );
		$now      = self::now();
		$attempts = self::clamp_attempts( $attempts );
		$dead     = $attempts >= self::MAX_ATTEMPTS;
		$status   = $dead ? 'dead' : 'retry';
		$next_at  = $dead ? 0 : ( $now + self::backoff_seconds( $attempts ) );
		$err      = self::scrub_and_clip( $error, $secrets );

		$updated = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET status = %s,
				     next_attempt_at = %d,
				     lease_until = 0,
				     claim_token = '',
				     result_json = %s,
				     last_error = %s,
				     updated_at = %d
				 WHERE id = %d AND status = 'running' AND claim_token = %s",
				$status,
				$next_at,
				self::encode_json( $result ),
				$err,
				$now,
				(int) $job_id,
				(string) $claim_token
			)
		);
		return [
			'ok'              => $updated > 0,
			'status'          => $status,
			'attempts'        => $attempts,
			'next_attempt_at' => $next_at,
			'last_error'      => $err,
		];
	}

	/**
	 * Map an outbox item's payload to the media array expected by publishers.
	 * Returns [ 'media' => array, 'skip' => bool, 'reason' => string ].
	 */
	public static function map_media_for_platform( $kind, $platform, array $payload ) {
		$kind     = self::clean_key( $kind );
		$platform = self::clean_key( $platform );

		if ( is_callable( self::$media_loader_fn ) ) {
			$loaded = call_user_func( self::$media_loader_fn, $payload, $platform );
			if ( is_array( $loaded ) ) {
				$payload = array_merge( $payload, $loaded );
			}
		}

		$item_id = (int) ( $payload['item_id'] ?? 0 );
		$title   = (string) ( $payload['title'] ?? '' );
		$url     = self::clean_https_url( $payload['url'] ?? '' );
		$caption = (string) ( $payload['caption'] ?? '' );
		if ( $caption === '' ) {
			$caption = trim( $title . ( $url !== '' ? "\n" . $url : '' ) );
		} elseif ( $url !== '' && strpos( $caption, $url ) === false ) {
			$caption = trim( $caption . "\n" . $url );
		}

		$privacy = (string) ( $payload['privacy'] ?? 'public' );
		if ( ! in_array( $privacy, [ 'public', 'unlisted', 'private' ], true ) ) {
			$privacy = 'public';
		}

		$media = [
			'kind'        => $kind,
			'item_id'     => $item_id,
			'creator_id'  => (int) ( $payload['creator_id'] ?? 0 ),
			'title'       => $title,
			'caption'     => $caption,
			'url'         => $url,
			'privacy'     => $privacy,
			'video_bytes' => (string) ( $payload['video_bytes'] ?? '' ),
			'video_mime'  => (string) ( $payload['video_mime'] ?? 'video/mp4' ),
			'video_name'  => basename( (string) ( $payload['video_name'] ?? "{$kind}-{$item_id}.mp4" ) ),
			'video_url'   => self::clean_https_url( $payload['video_url'] ?? '' ),
			'audio_bytes' => (string) ( $payload['audio_bytes'] ?? '' ),
			'audio_mime'  => (string) ( $payload['audio_mime'] ?? 'audio/mpeg' ),
			'audio_url'   => self::clean_https_url( $payload['audio_url'] ?? '' ),
			'image_bytes' => (string) ( $payload['image_bytes'] ?? '' ),
			'image_mime'  => (string) ( $payload['image_mime'] ?? 'image/png' ),
			'image_url'   => self::clean_https_url( $payload['image_url'] ?? '' ),
			'thumb_bytes' => (string) ( $payload['thumb_bytes'] ?? '' ),
			'thumb_mime'  => (string) ( $payload['thumb_mime'] ?? '' ),
		];

		// Load local video/thumb file bytes if a readable path was supplied and bytes are empty.
		if ( $media['video_bytes'] === '' && ! empty( $payload['video_path'] ) && is_string( $payload['video_path'] ) ) {
			$bytes = self::read_local_media_file( $payload['video_path'], 104857600 );
			if ( $bytes !== '' ) {
				$media['video_bytes'] = $bytes;
			}
		}
		if ( $media['thumb_bytes'] === '' && ! empty( $payload['thumb_path'] ) && is_string( $payload['thumb_path'] ) ) {
			$bytes = self::read_local_media_file( $payload['thumb_path'], 4194304 );
			if ( $bytes !== '' ) {
				$media['thumb_bytes'] = $bytes;
			}
		}

		// Video-only platforms (when no custom adapter overrides) require real video bytes.
		if ( in_array( $platform, self::VIDEO_PLATFORMS, true ) && ! self::has_adapter( $platform ) && ! is_callable( self::$dispatch_fn ) ) {
			if ( $media['video_bytes'] === '' ) {
				$reason = in_array( $kind, self::VIDEO_KINDS, true )
					? "Missing rendered video bytes for {$kind} on {$platform}."
					: "Platform '{$platform}' requires video media; kind '{$kind}' has no video asset.";
				return [ 'media' => $media, 'skip' => true, 'reason' => $reason ];
			}
		}

		// SoundCloud requires audio media unless a custom adapter handles otherwise.
		if ( $platform === 'soundcloud' && ! self::has_adapter( $platform ) && ! is_callable( self::$dispatch_fn ) ) {
			if ( ! in_array( $kind, self::AUDIO_KINDS, true ) && $media['audio_bytes'] === '' ) {
				return [
					'media'  => $media,
					'skip'   => true,
					'reason' => "Platform 'soundcloud' requires audio media; kind '{$kind}' has no audio asset.",
				];
			}
		}

		return [ 'media' => $media, 'skip' => false, 'reason' => '' ];
	}

	/**
	 * Single pluggable platform dispatcher.
	 * Reuses AQ\LyricVideoPublisher by default; #355 adapters plug in via register_adapter()
	 * or the `aq_autopublish_dispatch` filter.
	 */
	public static function dispatch_platform( $platform, array $media, callable $get_secret, array $job = [] ) {
		$platform = self::clean_key( $platform );

		if ( is_callable( self::$dispatch_fn ) ) {
			$res = call_user_func( self::$dispatch_fn, $platform, $media, $get_secret, $job );
			return is_array( $res ) ? $res : [ 'status' => 'failed', 'error' => 'Invalid dispatcher response.' ];
		}

		if ( isset( self::$adapters[ $platform ] ) ) {
			$res = call_user_func( self::$adapters[ $platform ], $platform, $media, $get_secret, $job );
			return is_array( $res ) ? $res : [ 'status' => 'failed', 'error' => 'Invalid adapter response.' ];
		}

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'aq_autopublish_dispatch', null, $platform, $media, $get_secret, $job );
			if ( is_array( $filtered ) ) {
				return $filtered;
			}
		}

		if ( ! LyricVideoPublisher::is_api_platform( $platform ) ) {
			return [
				'status' => 'skipped',
				'reason' => "Platform '{$platform}' adapter is not connected yet (local export required).",
			];
		}

		if ( ! LyricVideoPublisher::is_configured( $platform, $get_secret ) ) {
			$missing = [];
			foreach ( LyricVideoPublisher::required_secrets( $platform ) as $name ) {
				if ( trim( (string) $get_secret( $name ) ) === '' ) {
					$missing[] = $name;
				}
			}
			return [
				'status'  => 'not_connected',
				'missing' => $missing,
				'error'   => 'Not connected: missing ' . implode( ', ', $missing ) . ' in AQ Security vault.',
			];
		}

		return LyricVideoPublisher::publish( $platform, $media, $get_secret );
	}

	/**
	 * Execute one already-claimed job.
	 * If a previous attempt already checkpointed `platform_post_id`, completes without re-uploading.
	 */
	public static function process_job( array $job ) {
		$job_id   = (int) ( $job['id'] ?? 0 );
		$token    = (string) ( $job['claim_token'] ?? '' );
		$platform = self::clean_key( $job['platform'] ?? '' );
		$kind     = self::clean_key( $job['kind'] ?? '' );
		$attempts = (int) ( $job['attempts'] ?? 1 );
		$payload  = is_array( $job['payload'] ?? null )
			? $job['payload']
			: ( json_decode( (string) ( $job['payload_json'] ?? '' ), true ) ?: [] );

		if ( $job_id <= 0 || $token === '' || $platform === '' ) {
			return [ 'ok' => false, 'status' => 'invalid_job' ];
		}

		// Anti-double-upload guard: if a crashed worker already checkpointed the remote post ID,
		// finalize directly without calling the platform publisher a second time.
		$existing_post_id = self::clean_post_id( $job['platform_post_id'] ?? '' );
		if ( $existing_post_id !== '' ) {
			$existing_url = self::clean_https_url( $job['published_url'] ?? '' );
			$done         = self::complete_job(
				$job_id,
				$token,
				$existing_post_id,
				$existing_url,
				[ 'status' => 'published', 'reused_checkpoint' => true, 'id' => $existing_post_id, 'url' => $existing_url ]
			);
			return [
				'ok'                => $done,
				'job_id'            => $job_id,
				'platform'          => $platform,
				'status'            => $done ? 'published' : 'lease_lost',
				'reused_checkpoint' => true,
				'platform_post_id'  => $existing_post_id,
				'published_url'     => $existing_url,
			];
		}

		$get_secret       = self::secret_resolver();
		$platform_secrets = self::collect_platform_secrets( $platform, $get_secret );

		// Map media & validate platform compatibility (never fake success on non-video items).
		$mapped = self::map_media_for_platform( $kind, $platform, $payload );
		if ( ! empty( $mapped['skip'] ) ) {
			self::mark_terminal( $job_id, $token, 'skipped', (string) $mapped['reason'], $platform_secrets, [
				'status' => 'skipped',
				'reason' => (string) $mapped['reason'],
			] );
			return [
				'ok'       => true,
				'job_id'   => $job_id,
				'platform' => $platform,
				'status'   => 'skipped',
				'reason'   => (string) $mapped['reason'],
			];
		}

		try {
			$res = self::dispatch_platform( $platform, $mapped['media'], $get_secret, $job );
		} catch ( \Throwable $e ) {
			$res = [ 'status' => 'failed', 'error' => $e->getMessage() ];
		}

		$status = self::clean_key( $res['status'] ?? 'failed' );

		if ( $status === 'published' ) {
			$post_id = self::clean_post_id( $res['id'] ?? $res['post_id'] ?? '' );
			$url     = self::clean_https_url( $res['url'] ?? '' );
			if ( $post_id === '' && $url !== '' ) {
				$post_id = 'url:' . substr( hash( 'sha256', $url ), 0, 24 );
			}
			if ( $post_id === '' ) {
				$fail = self::fail_job(
					$job_id,
					$token,
					$attempts,
					'Publisher returned published without a platform post id or URL.',
					$platform_secrets,
					$res
				);
				return array_merge( [ 'job_id' => $job_id, 'platform' => $platform ], $fail );
			}

			// 1. Checkpoint immediately after upload so a crash/reclaim cannot upload twice.
			$cp = self::checkpoint( $job_id, $token, $post_id, $url );
			if ( ! $cp ) {
				return [ 'ok' => false, 'job_id' => $job_id, 'platform' => $platform, 'status' => 'lease_lost' ];
			}

			// Optional test hook to simulate a crash right after checkpointing.
			if ( is_callable( self::$after_checkpoint_fn ) ) {
				$cont = call_user_func( self::$after_checkpoint_fn, $job, $post_id, $url );
				if ( false === $cont ) {
					return [
						'ok'               => false,
						'job_id'           => $job_id,
						'platform'         => $platform,
						'status'           => 'checkpointed_aborted',
						'platform_post_id' => $post_id,
						'published_url'    => $url,
					];
				}
			}

			// 2. Finalize as published.
			$done = self::complete_job( $job_id, $token, $post_id, $url, [
				'status'  => 'published',
				'id'      => $post_id,
				'url'     => $url,
				'message' => self::scrub_and_clip( (string) ( $res['message'] ?? '' ), $platform_secrets ),
			] );
			return [
				'ok'               => $done,
				'job_id'           => $job_id,
				'platform'         => $platform,
				'status'           => $done ? 'published' : 'lease_lost',
				'platform_post_id' => $post_id,
				'published_url'    => $url,
			];
		}

		if ( $status === 'not_connected' ) {
			$err = (string) ( $res['error'] ?? $res['message'] ?? "Platform '{$platform}' is not connected." );
			self::mark_terminal( $job_id, $token, 'not_connected', $err, $platform_secrets, [
				'status'  => 'not_connected',
				'missing' => is_array( $res['missing'] ?? null ) ? $res['missing'] : [],
			] );
			return [
				'ok'       => true,
				'job_id'   => $job_id,
				'platform' => $platform,
				'status'   => 'not_connected',
				'error'    => self::scrub_and_clip( $err, $platform_secrets ),
			];
		}

		if ( in_array( $status, [ 'skipped', 'local_export_required' ], true ) ) {
			$reason = (string) ( $res['reason'] ?? $res['message'] ?? $res['error'] ?? "Skipped on '{$platform}'." );
			self::mark_terminal( $job_id, $token, 'skipped', $reason, $platform_secrets, [
				'status' => 'skipped',
				'reason' => self::scrub_and_clip( $reason, $platform_secrets ),
			] );
			return [
				'ok'       => true,
				'job_id'   => $job_id,
				'platform' => $platform,
				'status'   => 'skipped',
				'reason'   => self::scrub_and_clip( $reason, $platform_secrets ),
			];
		}

		$err  = (string) ( $res['error'] ?? $res['message'] ?? 'Unknown platform publish error.' );
		$fail = self::fail_job( $job_id, $token, $attempts, $err, $platform_secrets, [
			'status' => 'failed',
			'error'  => self::scrub_and_clip( $err, $platform_secrets ),
		] );
		return array_merge( [ 'job_id' => $job_id, 'platform' => $platform ], $fail );
	}

	/**
	 * WP-Cron tick entry point (wrapped by Cron::guard in aquest.php).
	 * Halts immediately when the admin kill switch is OFF.
	 */
	public static function tick( $batch_limit = self::BATCH_LIMIT ) {
		if ( ! self::is_enabled() ) {
			return [
				'ok'        => true,
				'enabled'   => false,
				'expanded'  => 0,
				'processed' => 0,
				'results'   => [],
			];
		}

		self::ensure_table();
		$expanded = self::expand_outbox();
		$limit    = max( 1, min( 50, (int) $batch_limit ) );
		$results  = [];

		for ( $i = 0; $i < $limit; $i++ ) {
			// Re-check kill switch between jobs so toggling OFF stops mid-batch too.
			if ( ! self::is_enabled() ) {
				break;
			}
			$job = self::claim_next();
			if ( ! $job ) {
				break;
			}
			$results[] = self::process_job( $job );
		}

		return [
			'ok'        => true,
			'enabled'   => self::is_enabled(),
			'expanded'  => $expanded,
			'processed' => count( $results ),
			'results'   => $results,
		];
	}

	/** Summary of queue status counts, platform configuration, and recent jobs (admin-only). */
	public static function status_summary( $recent_limit = 25 ) {
		self::ensure_table();
		global $wpdb;

		$counts = [];
		foreach ( self::STATUSES as $st ) {
			$counts[ $st ] = 0;
		}
		$recent = [];

		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$t    = Data::t( self::TABLE );
			$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$t} GROUP BY status", ARRAY_A ) ?: [];
			foreach ( $rows as $r ) {
				$st = (string) ( $r['status'] ?? '' );
				if ( isset( $counts[ $st ] ) ) {
					$counts[ $st ] = (int) $r['cnt'];
				}
			}

			$lim   = max( 1, min( 100, (int) $recent_limit ) );
			$jrows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, outbox_id, kind, item_id, creator_id, platform, status, attempts, next_attempt_at, platform_post_id, published_url, last_error, published_at, created_at, updated_at
					 FROM {$t}
					 ORDER BY id DESC
					 LIMIT %d",
					$lim
				),
				ARRAY_A
			) ?: [];
			foreach ( $jrows as $jr ) {
				$recent[] = [
					'id'               => (int) $jr['id'],
					'outbox_id'        => (int) $jr['outbox_id'],
					'kind'             => (string) $jr['kind'],
					'item_id'          => (int) $jr['item_id'],
					'creator_id'       => (int) $jr['creator_id'],
					'platform'         => (string) $jr['platform'],
					'status'           => (string) $jr['status'],
					'attempts'         => (int) $jr['attempts'],
					'next_attempt_at'  => (int) $jr['next_attempt_at'],
					'platform_post_id' => (string) $jr['platform_post_id'],
					'published_url'    => (string) $jr['published_url'],
					'last_error'       => (string) ( $jr['last_error'] ?? '' ),
					'published_at'     => (int) $jr['published_at'],
					'created_at'       => (int) $jr['created_at'],
					'updated_at'       => (int) $jr['updated_at'],
				];
			}
		}

		$get_secret = self::secret_resolver();
		$platforms  = [];
		foreach ( self::target_platforms() as $pf ) {
			$has_custom  = self::has_adapter( $pf );
			$is_api      = $has_custom || LyricVideoPublisher::is_api_platform( $pf );
			$configured  = $has_custom ? true : ( $is_api && LyricVideoPublisher::is_configured( $pf, $get_secret ) );
			$platforms[] = [
				'platform'   => $pf,
				'api'        => $is_api,
				'configured' => $configured,
			];
		}

		return [
			'ok'        => true,
			'enabled'   => self::is_enabled(),
			'counts'    => $counts,
			'platforms' => $platforms,
			'recent'    => $recent,
		];
	}

	// ── Admin-only REST API (cookie-session manage_options, no API tokens) ───

	public static function register_routes() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		$ns = class_exists( 'AQ\\Rest' ) ? Rest::NS : 'aq/v1';
		register_rest_route( $ns, '/studio/autopublish/status', [
			'methods'             => 'GET',
			'callback'            => [ self::class, 'rest_status' ],
			'permission_callback' => [ self::class, 'admin_permission' ],
		] );
		register_rest_route( $ns, '/studio/autopublish/toggle', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_toggle' ],
			'permission_callback' => [ self::class, 'admin_permission' ],
		] );
	}

	/** Strict admin-only gate: signed-in cookie session with manage_options; rejects delegated API tokens. */
	public static function admin_permission() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return new \WP_Error( 'unauthorized', 'Sign in as an administrator.', [ 'status' => 401 ] );
		}
		if ( class_exists( 'AQ\\Api' ) && Api::via_token() ) {
			return new \WP_Error( 'token_forbidden', 'API tokens cannot access auto-publish controls.', [ 'status' => 403 ] );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'forbidden', 'Administrator access required.', [ 'status' => 403 ] );
		}
		return true;
	}

	/** GET /wp-json/aq/v1/studio/autopublish/status */
	public static function rest_status( $req = null ) {
		$gate = self::admin_permission();
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$limit = ( is_object( $req ) && method_exists( $req, 'get_param' ) ) ? (int) ( $req->get_param( 'limit' ) ?? 25 ) : 25;
		return new \WP_REST_Response( self::status_summary( $limit ), 200 );
	}

	/** POST /wp-json/aq/v1/studio/autopublish/toggle  { "enabled": true|false } */
	public static function rest_toggle( $req ) {
		$gate = self::admin_permission();
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$body = ( is_object( $req ) && method_exists( $req, 'get_json_params' ) ) ? ( $req->get_json_params() ?: [] ) : [];
		if ( ! array_key_exists( 'enabled', $body ) && is_object( $req ) && method_exists( $req, 'get_param' ) ) {
			$p = $req->get_param( 'enabled' );
			if ( null !== $p ) {
				$body['enabled'] = $p;
			}
		}
		if ( ! array_key_exists( 'enabled', $body ) ) {
			return new \WP_Error( 'missing_enabled', 'Provide boolean "enabled".', [ 'status' => 400 ] );
		}
		$raw     = $body['enabled'];
		$enabled = is_bool( $raw ) ? $raw : in_array( strtolower( trim( (string) $raw ) ), [ '1', 'true', 'on', 'yes' ], true );
		self::set_enabled( $enabled );
		return new \WP_REST_Response( [
			'ok'      => true,
			'enabled' => self::is_enabled(),
		], 200 );
	}

	// ── Internal helpers ─────────────────────────────────────────────────────

	private static function read_pending_outbox( $limit ) {
		if ( is_callable( self::$outbox_reader ) ) {
			$rows = call_user_func( self::$outbox_reader, $limit );
			return is_array( $rows ) ? $rows : [];
		}
		if ( class_exists( 'AQ\\AutoPublishOutbox' ) && method_exists( 'AQ\\AutoPublishOutbox', 'pending' ) ) {
			$rows = call_user_func( [ 'AQ\\AutoPublishOutbox', 'pending' ], $limit );
			return is_array( $rows ) ? $rows : [];
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return [];
		}
		$t    = Data::t( self::OUTBOX_TABLE );
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE status = 'pending' ORDER BY id ASC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
		return is_array( $rows ) ? $rows : [];
	}

	private static function mark_outbox_expanded( $outbox_id ) {
		if ( is_callable( self::$outbox_updater ) ) {
			call_user_func( self::$outbox_updater, (int) $outbox_id, 'queued' );
			return;
		}
		if ( class_exists( 'AQ\\AutoPublishOutbox' ) && method_exists( 'AQ\\AutoPublishOutbox', 'mark_queued' ) ) {
			call_user_func( [ 'AQ\\AutoPublishOutbox', 'mark_queued' ], (int) $outbox_id );
		}
	}

	private static function secret_resolver() {
		if ( is_callable( self::$secrets_fn ) ) {
			return self::$secrets_fn;
		}
		return static function ( $name ) {
			if ( class_exists( 'AQ\\Secrets' ) ) {
				return (string) Secrets::get( $name );
			}
			$v = getenv( $name );
			return is_string( $v ) ? $v : '';
		};
	}

	private static function collect_platform_secrets( $platform, callable $get_secret ) {
		$vals = [];
		foreach ( LyricVideoPublisher::required_secrets( $platform ) as $name ) {
			$v = trim( (string) $get_secret( $name ) );
			if ( $v !== '' ) {
				$vals[] = $v;
			}
		}
		return $vals;
	}

	private static function sanitize_payload( $kind, $item_id, $creator_id, array $meta ) {
		$safe = [
			'kind'       => $kind,
			'item_id'    => (int) $item_id,
			'creator_id' => (int) $creator_id,
			'title'      => self::clip_utf8( self::clean_text( (string) ( $meta['title'] ?? '' ) ), 200 ),
			'caption'    => self::clip_utf8( self::clean_text( (string) ( $meta['caption'] ?? '' ) ), 5000 ),
			'url'        => self::clean_https_url( $meta['url'] ?? '' ),
			'privacy'    => in_array( (string) ( $meta['privacy'] ?? 'public' ), [ 'public', 'unlisted', 'private' ], true )
				? (string) ( $meta['privacy'] ?? 'public' )
				: 'public',
		];
		foreach ( [ 'video_path', 'video_mime', 'video_name', 'audio_path', 'audio_mime', 'image_path', 'image_mime', 'thumb_path', 'thumb_mime' ] as $k ) {
			if ( isset( $meta[ $k ] ) && is_string( $meta[ $k ] ) && $meta[ $k ] !== '' ) {
				$safe[ $k ] = $meta[ $k ];
			}
		}
		foreach ( [ 'video_url', 'audio_url', 'image_url' ] as $uk ) {
			if ( isset( $meta[ $uk ] ) && is_string( $meta[ $uk ] ) ) {
				$clean_u = self::clean_https_url( $meta[ $uk ] );
				if ( $clean_u !== '' ) {
					$safe[ $uk ] = $clean_u;
				}
			}
		}
		return $safe;
	}

	private static function read_local_media_file( $path, $max_bytes ) {
		$p = (string) $path;
		if ( $p === '' || strpos( $p, "\0" ) !== false || ! is_file( $p ) || ! is_readable( $p ) ) {
			return '';
		}
		$sz = @filesize( $p );
		if ( false === $sz || $sz <= 0 || $sz > $max_bytes ) {
			return '';
		}
		$data = @file_get_contents( $p );
		return is_string( $data ) ? $data : '';
	}

	private static function clean_key( $v ) {
		return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $v ) );
	}

	private static function clean_post_id( $v ) {
		$s = trim( preg_replace( '/[\r\n\t\x00-\x1f]/', '', (string) $v ) );
		return self::clip_utf8( $s, 191 );
	}

	private static function clean_https_url( $url ) {
		$u = trim( (string) $url );
		if ( $u === '' || stripos( $u, 'https://' ) !== 0 || (string) parse_url( $u, PHP_URL_HOST ) === '' ) {
			return '';
		}
		return self::clip_utf8( $u, 512 );
	}

	private static function clean_text( $s ) {
		return trim( strip_tags( (string) $s ) );
	}

	private static function scrub_and_clip( $msg, array $secrets ) {
		$out = LyricVideoPublisher::scrub_secrets( (string) $msg, $secrets );
		// Defense-in-depth: also redact Bearer headers or query token parameters if present.
		$out = preg_replace( '/(Bearer\s+)[A-Za-z0-9._\-~+\/=]{8,}/i', '$1[REDACTED]', $out );
		$out = preg_replace( '/([?&](?:access_token|token|key|sig|secret|password)=)[^&\s]+/i', '$1[REDACTED]', $out );
		return self::clip_error( $out );
	}

	private static function clip_error( $s ) {
		$clean = trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
		return self::clip_utf8( $clean, self::MAX_ERROR_LEN );
	}

	private static function clip_utf8( $s, $max ) {
		$s = (string) $s;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, (int) $max, 'UTF-8' );
		}
		return substr( $s, 0, (int) $max );
	}

	private static function encode_json( $v ) {
		$enc = function_exists( 'wp_json_encode' ) ? wp_json_encode( $v ) : json_encode( $v );
		return is_string( $enc ) ? $enc : '{}';
	}
}
