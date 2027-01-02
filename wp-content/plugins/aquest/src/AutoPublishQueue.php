<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Idempotent AI auto-publish distribution queue worker (#354, #450).
 *
 * Consumes `pending` rows from `aq_autopublish_outbox` (#353), expands them into per-platform
 * jobs in `aq_autopublish_jobs` (UNIQUE on `kind, item_id, platform`), honors optional scheduled
 * `publish_at` timestamps (transitioning scheduled tracks to `published`/`live` when due),
 * atomically claims due jobs with lease expiration/reclamation, checkpoints `platform_post_id`
 * immediately after upload so retries/reclaims never double-post, and dispatches exclusively
 * through `AQ\LyricVideoPublisher`.
 *
 * Safety invariants:
 *   - Admin kill switch (`aq_autopublish_enabled`) defaults to OFF (`false`) until enabled.
 *   - Missing credentials mark a job `not_connected` (never retried forever; other platforms proceed).
 *   - Unsupported kind/platform media combinations or missing media mark a job `skipped`
 *     with an explicit reason — never fakes success.
 *   - Local media reads are strictly confined to the WordPress uploads directory via `realpath()`
 *     and bounded by a byte cap (512 MiB); files >16 MiB stream from disk via `video_path`/`audio_path`.
 *   - All persisted `last_error` messages are scrubbed through `LyricVideoPublisher::scrub_secrets()`.
 *   - Admin REST endpoints enforce cookie-session `manage_options` (rejecting API tokens); creator
 *     status endpoint returns only the caller's own items.
 */
final class AutoPublishQueue {

	const TABLE               = 'aq_autopublish_jobs';
	const TABLE_VERSION       = '1';
	const VERSION_OPTION      = 'aq_autopublish_jobs_version';
	const ENABLED_OPTION      = 'aq_autopublish_enabled';
	const CRON_HOOK           = 'aq_autopublish_tick';

	const MAX_ATTEMPTS        = 5;
	const LEASE_SECONDS       = 600;
	const BASE_BACKOFF_S      = 60;
	const MAX_BACKOFF_S       = 3600;
	const DEFAULT_BATCH_SIZE  = 10;
	const MAX_BATCH_SIZE      = 50;
	const MAX_MEDIA_BYTES     = 536870912; // 512 MiB cap for local video/audio files
	const INLINE_MEDIA_BYTES  = 16777216;  // 16 MiB inline read threshold; larger files stream via path
	const MAX_THUMB_BYTES     = 10485760;  // 10 MiB cap for local thumbnail reads

	const STATUS_QUEUED        = 'queued';
	const STATUS_RUNNING       = 'running';
	const STATUS_RETRY         = 'retry';
	const STATUS_PUBLISHED     = 'published';
	const STATUS_FAILED        = 'failed';
	const STATUS_DEAD          = 'dead';
	const STATUS_NOT_CONNECTED = 'not_connected';
	const STATUS_SKIPPED       = 'skipped';

	const ALL_STATUSES = [
		self::STATUS_QUEUED,
		self::STATUS_RUNNING,
		self::STATUS_RETRY,
		self::STATUS_PUBLISHED,
		self::STATUS_FAILED,
		self::STATUS_DEAD,
		self::STATUS_NOT_CONNECTED,
		self::STATUS_SKIPPED,
	];

	/** Official ArtaQuest server-side API platforms supported by LyricVideoPublisher. */
	const TARGET_PLATFORMS = [
		'youtube',
		'shorts',
		'instagram',
		'facebook',
		'x',
		'bsky',
		'tiktok',
		'soundcloud',
		'linkedin',
		'threads',
	];

	/** Video-upload platforms in LyricVideoPublisher. */
	const VIDEO_PLATFORMS = [
		'youtube',
		'shorts',
		'instagram',
		'facebook',
		'x',
		'bsky',
		'tiktok',
		'linkedin',
		'threads',
	];

	/** Platforms that can publish a text/link post when no video asset exists. */
	const TEXT_PLATFORMS = [
		'facebook',
		'x',
		'bsky',
		'linkedin',
		'threads',
	];

	/** Audio-upload platforms in LyricVideoPublisher. */
	const AUDIO_PLATFORMS = [
		'soundcloud',
	];

	/** Studio kinds that natively produce video assets. */
	const VIDEO_KINDS = [
		'film',
		'animation',
		'lyric_video',
	];

	/** Studio kinds that natively produce audio assets. */
	const AUDIO_KINDS = [
		'track',
	];

	/**
	 * Test seam: optional callable( string $platform, array $media, callable $get_secret ): array.
	 * Defaults to `LyricVideoPublisher::publish` when null.
	 */
	public static $dispatcher = null;

	/**
	 * Test seam: optional callable( string $name ): string.
	 * Defaults to `Secrets::get` when null.
	 */
	public static $secret_resolver = null;

	/**
	 * Test seam: optional callable( array $outbox_row, string $platform ): array.
	 * Defaults to `self::resolve_media` when null.
	 */
	public static $media_resolver = null;

	/**
	 * Test seam: optional callable(): int returning current Unix timestamp.
	 * Defaults to `time()` when null.
	 */
	public static $now_fn = null;

	/**
	 * Test seam: optional callable( int $job_id, string $platform_post_id, string $published_url ): void
	 * invoked immediately after `checkpoint_post()` and before finalization (for crash-recovery tests).
	 */
	public static $after_checkpoint = null;

	/**
	 * Test seam: optional string overriding `wp_upload_dir()['basedir']` for local media containment checks.
	 */
	public static $uploads_dir = null;

	/**
	 * Test seam: optional string overriding `wp_upload_dir()['baseurl']` for URL-to-local-path fallback.
	 */
	public static $uploads_url = null;

	/** Current Unix timestamp (supports deterministic tests via `$now_fn`). */
	public static function now() {
		return is_callable( self::$now_fn ) ? (int) call_user_func( self::$now_fn ) : time();
	}

	/** Reset all test seams. */
	public static function reset_seams() {
		self::$dispatcher       = null;
		self::$secret_resolver  = null;
		self::$media_resolver   = null;
		self::$now_fn           = null;
		self::$after_checkpoint = null;
		self::$uploads_dir      = null;
		self::$uploads_url      = null;
	}

	/** Self-installed job table — isolated from Schema::VERSION. */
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
			outbox_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			kind VARCHAR(32) NOT NULL DEFAULT '',
			item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			creator_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			platform VARCHAR(32) NOT NULL DEFAULT '',
			status VARCHAR(24) NOT NULL DEFAULT 'queued',
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			lease_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
			claim_token VARCHAR(64) NOT NULL DEFAULT '',
			platform_post_id VARCHAR(191) NOT NULL DEFAULT '',
			published_url VARCHAR(512) NOT NULL DEFAULT '',
			last_error TEXT NULL,
			created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			published_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY kind_item_platform (kind, item_id, platform),
			KEY status_next (status, next_attempt_at),
			KEY status_lease (status, lease_until),
			KEY creator_status (creator_id, status)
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

	/** Admin kill switch: default OFF (`false`) until an operator explicitly turns it on. */
	public static function is_enabled() {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		$raw = get_option( self::ENABLED_OPTION, '0' );
		if ( is_bool( $raw ) ) {
			return $raw;
		}
		return in_array( strtolower( trim( (string) $raw ) ), [ '1', 'true', 'yes', 'on' ], true );
	}

	/** Toggle the admin kill switch (`aq_autopublish_enabled`). */
	public static function set_enabled( $enabled ) {
		$on = (bool) $enabled;
		if ( function_exists( 'update_option' ) ) {
			update_option( self::ENABLED_OPTION, $on ? '1' : '0', false );
		}
		return $on;
	}

	/** Exponential backoff in seconds: 60, 120, 240, 480 ... capped at MAX_BACKOFF_S (3600). */
	public static function backoff_seconds( $attempts ) {
		$a = max( 1, (int) $attempts );
		$s = self::BASE_BACKOFF_S * ( 1 << min( 10, $a - 1 ) );
		return min( self::MAX_BACKOFF_S, $s );
	}

	/** Parse optional scheduled `publish_at` ISO-8601 timestamp from an outbox row's `meta_json`. */
	public static function parse_outbox_publish_at( array $outbox_row ) {
		$raw_m = (string) ( $outbox_row['meta_json'] ?? '' );
		if ( $raw_m === '' ) {
			return 0;
		}
		$meta = Data::dec( $raw_m );
		if ( ! is_array( $meta ) || empty( $meta['publish_at'] ) ) {
			return 0;
		}
		$ts = strtotime( trim( (string) $meta['publish_at'] ) );
		return ( $ts !== false && $ts > 0 ) ? (int) $ts : 0;
	}

	/** Secret resolver used for platform checks and dispatching. */
	private static function secret_getter() {
		if ( is_callable( self::$secret_resolver ) ) {
			return self::$secret_resolver;
		}
		return static function ( $name ) {
			if ( class_exists( '\\AQ\\Secrets' ) && method_exists( '\\AQ\\Secrets', 'get' ) ) {
				return (string) Secrets::get( (string) $name );
			}
			return '';
		};
	}

	/** Collect non-empty secret values for a platform so error strings can be scrubbed. */
	private static function collect_platform_secrets( $platform, callable $get_secret ) {
		$names = LyricVideoPublisher::required_secrets( (string) $platform );
		if ( $platform === 'x' ) {
			$names = array_unique( array_merge( $names, [ 'X_PUBLISH_CLIENT_SECRET', 'X_PUBLISH_ACCESS_TOKEN' ] ) );
		}
		if ( $platform === 'threads' ) {
			$names = array_unique( array_merge( $names, [ 'THREADS_ACCESS_TOKEN', 'THREADS_USER_ID' ] ) );
		}
		$vals = [];
		foreach ( $names as $n ) {
			$v = trim( (string) $get_secret( $n ) );
			if ( $v !== '' ) {
				$vals[] = $v;
			}
		}
		return $vals;
	}

	/** Scrub any platform secret values from an error string before persisting. */
	public static function scrub_error( $message, $platform, callable $get_secret = null ) {
		$msg = trim( (string) $message );
		if ( $msg === '' ) {
			return '';
		}
		$getter  = $get_secret ?: self::secret_getter();
		$secrets = self::collect_platform_secrets( (string) $platform, $getter );
		$clean   = LyricVideoPublisher::scrub_secrets( $msg, $secrets );
		if ( strlen( $clean ) > 1000 ) {
			$clean = substr( $clean, 0, 997 ) . '...';
		}
		return $clean;
	}

	/**
	 * Transition due scheduled `aq_tracks` rows (`status='draft'`, `track_state='scheduled'`)
	 * whose outbox `publish_at <= now` to `status='published'`, `track_state='live'`.
	 */
	public static function publish_due_scheduled_tracks() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		AutoPublishOutbox::ensure_table();
		$outbox_t = Data::t( AutoPublishOutbox::TABLE );
		$tracks_t = Data::t( 'aq_tracks' );
		$now      = self::now();

		$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$count = 0;
		try {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.item_id, o.meta_json FROM {$outbox_t} o
					 INNER JOIN {$tracks_t} t
					    ON t.id = o.item_id AND t.status = %s AND t.track_state = %s
					 WHERE o.kind = %s AND o.status = %s AND o.meta_json LIKE %s
					 ORDER BY o.id ASC LIMIT 200",
					'draft',
					'scheduled',
					'track',
					AutoPublishOutbox::STATUS_PENDING,
					'%publish_at%'
				),
				ARRAY_A
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$item_id = (int) ( $row['item_id'] ?? 0 );
					if ( $item_id <= 0 ) {
						continue;
					}
					$pub_ts = self::parse_outbox_publish_at( $row );
					if ( $pub_ts <= 0 || $pub_ts > $now ) {
						continue;
					}
					$rc = $wpdb->query(
						$wpdb->prepare(
							"UPDATE {$tracks_t}
							 SET status = %s, track_state = %s, updated = %d
							 WHERE id = %d AND status = %s AND track_state = %s",
							'published',
							'live',
							$now,
							$item_id,
							'draft',
							'scheduled'
						)
					);
					if ( is_int( $rc ) && $rc > 0 ) {
						$count += $rc;
					}
				}
			}
		} catch ( \Throwable $e ) {
			// aq_tracks may be absent in isolated queue-only fixtures or pre-schema installs.
			$count = 0;
		} finally {
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}
		}
		return $count;
	}

	/**
	 * Expand one pending AI outbox item into per-platform queued jobs (idempotent).
	 * Honors optional `publish_at` in outbox `meta_json` by setting `next_attempt_at = max(now, publish_at)`.
	 * Returns the list of target platforms present for `(kind, item_id)` after expansion.
	 */
	public static function expand_item( $kind, $item_id, array $platforms = null ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return [];
		}
		self::ensure_table();
		AutoPublishOutbox::ensure_table();

		$outbox = AutoPublishOutbox::get( (string) $kind, (int) $item_id );
		if ( ! is_array( $outbox ) || ( (string) ( $outbox['status'] ?? '' ) ) !== AutoPublishOutbox::STATUS_PENDING ) {
			return [];
		}

		$targets = $platforms !== null
			? array_values( array_intersect( self::TARGET_PLATFORMS, $platforms ) )
			: self::TARGET_PLATFORMS;
		if ( empty( $targets ) ) {
			return [];
		}

		$jobs_t     = Data::t( self::TABLE );
		$now        = self::now();
		$pub_ts     = self::parse_outbox_publish_at( $outbox );
		$next_at    = $pub_ts > $now ? $pub_ts : $now;
		$outbox_id  = (int) ( $outbox['id'] ?? 0 );
		$creator_id = (int) ( $outbox['creator_id'] ?? 0 );
		$k          = (string) ( $outbox['kind'] ?? '' );
		$iid        = (int) ( $outbox['item_id'] ?? 0 );

		foreach ( $targets as $platform ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$jobs_t}
					 (outbox_id, kind, item_id, creator_id, platform, status, attempts, next_attempt_at, lease_until, claim_token, platform_post_id, published_url, last_error, created_at, updated_at, published_at)
					 VALUES (%d, %s, %d, %d, %s, %s, 0, %d, 0, '', '', '', '', %d, %d, 0)",
					$outbox_id,
					$k,
					$iid,
					$creator_id,
					$platform,
					self::STATUS_QUEUED,
					$next_at,
					$now,
					$now
				)
			);
		}

		if ( $pub_ts > $now ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$jobs_t}
					 SET next_attempt_at = %d, updated_at = %d
					 WHERE kind = %s AND item_id = %d AND status = %s AND attempts = 0",
					$next_at,
					$now,
					$k,
					$iid,
					self::STATUS_QUEUED
				)
			);
		}

		return $targets;
	}

	/**
	 * Expand `pending` rows from `aq_autopublish_outbox` into per-platform queued jobs
	 * (idempotent via UNIQUE(kind, item_id, platform)), and skip still-queued/retry jobs
	 * whose outbox row has been marked `unpublished`.
	 *
	 * Filters pending outbox rows to those still missing at least one target platform job so
	 * items beyond `$limit` are never starved by older already-expanded outbox rows.
	 */
	public static function expand_outbox( $limit = 50, array $platforms = null ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return [ 'outbox_seen' => 0, 'jobs_created' => 0, 'unpublished_skipped' => 0 ];
		}
		self::ensure_table();
		AutoPublishOutbox::ensure_table();

		$outbox_t = Data::t( AutoPublishOutbox::TABLE );
		$jobs_t   = Data::t( self::TABLE );
		$now      = self::now();
		$lim      = max( 1, min( 200, (int) $limit ) );
		$targets  = $platforms !== null ? array_values( array_intersect( self::TARGET_PLATFORMS, $platforms ) ) : self::TARGET_PLATFORMS;

		// 1. Skip queued/retry jobs whose source outbox row was unpublished (never touch published rows).
		$unpub_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT kind, item_id FROM {$outbox_t} WHERE status = %s ORDER BY id DESC LIMIT %d",
				AutoPublishOutbox::STATUS_UNPUBLISHED,
				$lim
			),
			ARRAY_A
		);
		$unpub_skipped = 0;
		if ( is_array( $unpub_rows ) ) {
			foreach ( $unpub_rows as $ur ) {
				$rc = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$jobs_t}
						 SET status = %s,
						     last_error = %s,
						     lease_until = 0,
						     claim_token = '',
						     updated_at = %d
						 WHERE kind = %s
						   AND item_id = %d
						   AND status IN ('queued', 'retry')",
						self::STATUS_SKIPPED,
						'Source item was unpublished before dispatch.',
						$now,
						(string) ( $ur['kind'] ?? '' ),
						(int) ( $ur['item_id'] ?? 0 )
					)
				);
				if ( is_int( $rc ) && $rc > 0 ) {
					$unpub_skipped += $rc;
				}
			}
		}

		// 2. Materialize per-platform jobs for pending AI outbox rows still missing target jobs (never duplicate or starve).
		$pending = [];
		if ( ! empty( $targets ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $targets ), '%s' ) );
			$pending_args = array_merge(
				[ AutoPublishOutbox::STATUS_PENDING ],
				$targets,
				[ count( $targets ), $lim ]
			);
			$pending = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.id, o.kind, o.item_id, o.creator_id, o.ai_generated, o.studio, o.ai_model, o.public_url, o.meta_json, o.status
					 FROM {$outbox_t} o
					 WHERE o.status = %s
					   AND (
					     SELECT COUNT(*)
					     FROM {$jobs_t} j
					     WHERE j.kind = o.kind
					       AND j.item_id = o.item_id
					       AND j.platform IN ({$placeholders})
					   ) < %d
					 ORDER BY o.id ASC
					 LIMIT %d",
					$pending_args
				),
				ARRAY_A
			);
			if ( ! is_array( $pending ) ) {
				$pending = [];
			}
		}

		$created = 0;
		foreach ( $pending as $row ) {
			$outbox_id  = (int) ( $row['id'] ?? 0 );
			$kind       = (string) ( $row['kind'] ?? '' );
			$item_id    = (int) ( $row['item_id'] ?? 0 );
			$creator_id = (int) ( $row['creator_id'] ?? 0 );
			if ( $kind === '' || $item_id <= 0 ) {
				continue;
			}
			$pub_ts  = self::parse_outbox_publish_at( $row );
			$next_at = $pub_ts > $now ? $pub_ts : $now;
			foreach ( $targets as $platform ) {
				$rc = $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$jobs_t}
						 (outbox_id, kind, item_id, creator_id, platform, status, attempts, next_attempt_at, lease_until, claim_token, platform_post_id, published_url, last_error, created_at, updated_at, published_at)
						 VALUES (%d, %s, %d, %d, %s, %s, 0, %d, 0, '', '', '', '', %d, %d, 0)",
						$outbox_id,
						$kind,
						$item_id,
						$creator_id,
						$platform,
						self::STATUS_QUEUED,
						$next_at,
						$now,
						$now
					)
				);
				if ( is_int( $rc ) && $rc > 0 ) {
					$created += $rc;
				}
			}
		}

		return [
			'outbox_seen'         => count( $pending ),
			'jobs_created'        => $created,
			'unpublished_skipped' => $unpub_skipped,
		];
	}

	/**
	 * Atomically claim up to `$limit` due jobs (queued/retry with next_attempt_at <= now,
	 * or running with expired lease_until < now). Sweeps expired `running` jobs at
	 * `attempts >= MAX_ATTEMPTS` without a checkpoint to `dead`, while still allowing
	 * expired `running` jobs WITH a checkpointed `platform_post_id` to be reclaimed and
	 * finalized without re-uploading. Returns [] immediately when kill switch is OFF.
	 */
	public static function claim_next( $limit = self::DEFAULT_BATCH_SIZE, $worker_id = '' ) {
		if ( ! self::is_enabled() ) {
			return [];
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return [];
		}
		self::ensure_table();

		$jobs_t = Data::t( self::TABLE );
		$now    = self::now();
		$lim    = max( 1, min( self::MAX_BATCH_SIZE, (int) $limit ) );
		$scan   = min( 200, $lim * 4 );

		// Sweep expired `running` jobs that exhausted MAX_ATTEMPTS without checkpointing a post ID.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$jobs_t}
				 SET status = %s,
				     lease_until = 0,
				     claim_token = '',
				     next_attempt_at = 0,
				     last_error = CASE WHEN last_error = '' OR last_error IS NULL THEN %s ELSE last_error END,
				     updated_at = %d
				 WHERE status = 'running'
				   AND lease_until > 0
				   AND lease_until < %d
				   AND attempts >= %d
				   AND platform_post_id = ''",
				self::STATUS_DEAD,
				'Worker lease expired after max attempts.',
				$now,
				$now,
				self::MAX_ATTEMPTS
			)
		);

		$candidates = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id FROM {$jobs_t}
				 WHERE (
				   (status IN ('queued', 'retry') AND attempts < %d AND next_attempt_at <= %d)
				   OR (status = 'running' AND lease_until > 0 AND lease_until < %d AND (attempts < %d OR platform_post_id <> ''))
				 )
				 ORDER BY next_attempt_at ASC, id ASC
				 LIMIT %d",
				self::MAX_ATTEMPTS,
				$now,
				$now,
				self::MAX_ATTEMPTS,
				$scan
			),
			ARRAY_A
		);
		if ( ! is_array( $candidates ) || empty( $candidates ) ) {
			return [];
		}

		$claimed = [];
		$prefix  = $worker_id !== '' ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $worker_id ) . '_' : 'w_';
		foreach ( $candidates as $cand ) {
			if ( count( $claimed ) >= $lim ) {
				break;
			}
			$id = (int) ( $cand['id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$token = substr( $prefix . bin2hex( random_bytes( 12 ) ), 0, 64 );
			$lease = $now + self::LEASE_SECONDS;
			$rc    = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$jobs_t}
					 SET status = %s,
					     attempts = CASE WHEN platform_post_id = '' THEN attempts + 1 ELSE attempts END,
					     lease_until = %d,
					     claim_token = %s,
					     updated_at = %d
					 WHERE id = %d
					   AND (
					     (status IN ('queued', 'retry') AND attempts < %d AND next_attempt_at <= %d)
					     OR (status = 'running' AND lease_until > 0 AND lease_until < %d AND (attempts < %d OR platform_post_id <> ''))
					   )",
					self::STATUS_RUNNING,
					$lease,
					$token,
					$now,
					$id,
					self::MAX_ATTEMPTS,
					$now,
					$now,
					self::MAX_ATTEMPTS
				)
			);
			if ( is_int( $rc ) && $rc === 1 ) {
				$row = self::get_job( $id );
				if ( is_array( $row ) && ( (string) ( $row['claim_token'] ?? '' ) ) === $token ) {
					$claimed[] = $row;
				}
			}
		}

		return $claimed;
	}

	/** Fetch one job row by ID. */
	public static function get_job( $job_id ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		$jobs_t = Data::t( self::TABLE );
		$row    = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$jobs_t} WHERE id = %d LIMIT 1", (int) $job_id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/** Fetch one job row by unique key (kind, item_id, platform). */
	public static function get_job_by_key( $kind, $item_id, $platform ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		$jobs_t = Data::t( self::TABLE );
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$jobs_t} WHERE kind = %s AND item_id = %d AND platform = %s LIMIT 1",
				(string) $kind,
				(int) $item_id,
				(string) $platform
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Checkpoint `platform_post_id` (and `published_url`) immediately after an upload succeeds,
	 * while the job is still `running`. If the worker crashes before finalization and another
	 * worker reclaims the expired lease, `process_job()` sees the checkpoint and finalizes
	 * without re-uploading.
	 */
	public static function checkpoint_post( $job_id, $claim_token, $platform_post_id, $published_url = '' ) {
		global $wpdb;
		$post_id = trim( (string) $platform_post_id );
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || $post_id === '' ) {
			return false;
		}
		$jobs_t = Data::t( self::TABLE );
		$now    = self::now();
		$rc     = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$jobs_t}
				 SET platform_post_id = %s,
				     published_url = %s,
				     updated_at = %d
				 WHERE id = %d
				   AND claim_token = %s
				   AND status = %s",
				substr( $post_id, 0, 191 ),
				substr( trim( (string) $published_url ), 0, 512 ),
				$now,
				(int) $job_id,
				(string) $claim_token,
				self::STATUS_RUNNING
			)
		);
		return is_int( $rc ) && $rc === 1;
	}

	/**
	 * Validate media compatibility for (kind, platform, media).
	 * Returns null when ready to dispatch, or a clear skip reason string when unsupported/missing.
	 */
	public static function media_skip_reason( $kind, $platform, array $media ) {
		$kind     = (string) $kind;
		$platform = (string) $platform;
		if ( ! LyricVideoPublisher::is_api_platform( $platform ) ) {
			return "Platform '{$platform}' does not support server-side API publishing.";
		}

		$is_audio_pf = in_array( $platform, self::AUDIO_PLATFORMS, true );
		if ( $is_audio_pf ) {
			$audio      = (string) ( $media['audio_bytes'] ?? '' );
			$audio_path = trim( (string) ( $media['audio_path'] ?? '' ) );
			$audio_size = (int) ( $media['audio_size'] ?? 0 );
			if ( $audio !== '' || ( $audio_path !== '' && $audio_size > 0 ) ) {
				return null;
			}
			if ( ! in_array( $kind, self::AUDIO_KINDS, true ) ) {
				return "Platform '{$platform}' requires audio media; kind '{$kind}' is not audio.";
			}
			return "No audio bytes available for {$kind} upload to '{$platform}'.";
		}

		if ( $platform === 'shorts' && ! empty( $media['short_video_missing'] ) ) {
			return "Platform 'shorts' requires a dedicated vertical short_video asset; skipped to avoid uploading a landscape video as a YouTube Short.";
		}

		// Video platforms upload a file when present. Text-capable platforms (Facebook, X, Bluesky,
		// LinkedIn, Threads) can publish a caption/link post when the item has no video.
		$video      = (string) ( $media['video_bytes'] ?? '' );
		$video_path = trim( (string) ( $media['video_path'] ?? '' ) );
		$video_size = (int) ( $media['video_size'] ?? 0 );
		$video_url  = trim( (string) ( $media['video_url'] ?? '' ) );
		if ( $video !== '' || ( $video_path !== '' && $video_size > 0 ) || ( $platform === 'threads' && $video_url !== '' ) ) {
			return null;
		}
		if ( in_array( $platform, self::TEXT_PLATFORMS, true ) ) {
			$caption = trim( (string) ( $media['caption'] ?? '' ) );
			$title   = trim( (string) ( $media['title'] ?? '' ) );
			$url     = trim( (string) ( $media['url'] ?? '' ) );
			if ( $caption !== '' || $title !== '' || $url !== '' ) {
				return null;
			}
			return "No caption, title, or URL available for {$kind} post to '{$platform}'.";
		}
		if ( ! in_array( $kind, self::VIDEO_KINDS, true ) ) {
			return "Platform '{$platform}' requires video media; kind '{$kind}' has no video asset.";
		}
		return "No video bytes available for {$kind} upload to '{$platform}'.";
	}

	/**
	 * Map a WordPress uploads URL (absolute `baseurl` or root-relative uploads path) to a local
	 * filesystem path under the uploads directory. Returns '' if the URL does not match uploads.
	 * Callers must still pass the result through `validate_safe_upload_path()` / `read_safe_upload_bytes()`.
	 */
	public static function upload_url_to_path( $url ) {
		$url = trim( (string) $url );
		if ( $url === '' ) {
			return '';
		}
		$basedir = is_string( self::$uploads_dir ) && self::$uploads_dir !== '' ? self::$uploads_dir : '';
		$baseurl = is_string( self::$uploads_url ) && self::$uploads_url !== '' ? self::$uploads_url : '';
		if ( ( $basedir === '' || $baseurl === '' ) && function_exists( 'wp_upload_dir' ) ) {
			$u = wp_upload_dir();
			if ( is_array( $u ) ) {
				if ( $basedir === '' ) {
					$basedir = (string) ( $u['basedir'] ?? '' );
				}
				if ( $baseurl === '' ) {
					$baseurl = (string) ( $u['baseurl'] ?? '' );
				}
			}
		}
		if ( $basedir === '' || $baseurl === '' ) {
			return '';
		}

		$base_prefix = rtrim( $baseurl, '/' ) . '/';
		$rel         = '';
		if ( strpos( $url, $base_prefix ) === 0 ) {
			$rel = substr( $url, strlen( $base_prefix ) );
		} else {
			$base_path = (string) parse_url( $baseurl, PHP_URL_PATH );
			$url_path  = (string) parse_url( $url, PHP_URL_PATH );
			if ( $base_path !== '' && $url_path !== '' ) {
				$path_prefix = rtrim( $base_path, '/' ) . '/';
				if ( strpos( $url_path, $path_prefix ) === 0 ) {
					// If an absolute URL was supplied, require matching host when both specify a host.
					$base_host = strtolower( (string) parse_url( $baseurl, PHP_URL_HOST ) );
					$url_host  = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
					if ( $url_host === '' || $base_host === '' || $url_host === $base_host ) {
						$rel = substr( $url_path, strlen( $path_prefix ) );
					}
				}
			}
		}
		if ( $rel === '' ) {
			return '';
		}
		$rel = (string) parse_url( $rel, PHP_URL_PATH );
		$rel = rawurldecode( ltrim( $rel, '/\\' ) );
		if ( $rel === '' || strpos( $rel, "\0" ) !== false ) {
			return '';
		}
		return rtrim( $basedir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . str_replace( [ '/', '\\' ], DIRECTORY_SEPARATOR, $rel );
	}

	/** Public https URL for a validated uploads path, or '' when the path is outside uploads. */
	public static function upload_path_to_url( $path ) {
		$info = self::validate_safe_upload_path( $path, self::MAX_MEDIA_BYTES );
		if ( $info === null ) {
			return '';
		}
		$basedir = is_string( self::$uploads_dir ) && self::$uploads_dir !== '' ? self::$uploads_dir : '';
		$baseurl = is_string( self::$uploads_url ) && self::$uploads_url !== '' ? self::$uploads_url : '';
		if ( ( $basedir === '' || $baseurl === '' ) && function_exists( 'wp_upload_dir' ) ) {
			$u = wp_upload_dir();
			if ( is_array( $u ) ) {
				if ( $basedir === '' ) {
					$basedir = (string) ( $u['basedir'] ?? '' );
				}
				if ( $baseurl === '' ) {
					$baseurl = (string) ( $u['baseurl'] ?? '' );
				}
			}
		}
		$real_base = $basedir !== '' ? realpath( $basedir ) : false;
		if ( $real_base === false ) {
			return '';
		}
		$prefix = rtrim( $real_base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		if ( strpos( $info['path'], $prefix ) !== 0 ) {
			return '';
		}
		$rel = str_replace( DIRECTORY_SEPARATOR, '/', substr( $info['path'], strlen( $prefix ) ) );
		$url = rtrim( $baseurl, '/' ) . '/' . ltrim( $rel, '/' );
		return ( stripos( $url, 'https://' ) === 0 ) ? $url : '';
	}

	/** Best-effort MIME inference from a local media path extension. */
	private static function infer_mime_from_path( $path, $fallback ) {
		$ext = strtolower( (string) pathinfo( (string) $path, PATHINFO_EXTENSION ) );
		$map = [
			'mp4'  => 'video/mp4',
			'mov'  => 'video/quicktime',
			'webm' => 'video/webm',
			'wav'  => 'audio/wav',
			'mp3'  => 'audio/mpeg',
			'm4a'  => 'audio/mp4',
			'flac' => 'audio/flac',
			'ogg'  => 'audio/ogg',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
		];
		return $map[ $ext ] ?? $fallback;
	}

	/**
	 * Validate that `$path` resolves inside the WordPress uploads directory and does not exceed `$max_bytes`.
	 * Rejects path traversal, symlinks outside uploads, unreadable files, and oversized files.
	 *
	 * @return array{path:string,size:int}|null
	 */
	public static function validate_safe_upload_path( $path, $max_bytes = self::MAX_MEDIA_BYTES ) {
		$path = trim( (string) $path );
		if ( $path === '' ) {
			return null;
		}
		$base = is_string( self::$uploads_dir ) && self::$uploads_dir !== '' ? self::$uploads_dir : '';
		if ( $base === '' && function_exists( 'wp_upload_dir' ) ) {
			$u    = wp_upload_dir();
			$base = is_array( $u ) ? (string) ( $u['basedir'] ?? '' ) : '';
		}
		if ( $base === '' ) {
			return null;
		}
		$real_base = realpath( $base );
		$real_file = realpath( $path );
		if ( $real_base === false || $real_file === false ) {
			return null;
		}
		$prefix = rtrim( $real_base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		if ( strpos( $real_file, $prefix ) !== 0 ) {
			return null;
		}
		if ( ! is_file( $real_file ) || ! is_readable( $real_file ) ) {
			return null;
		}
		$size = @filesize( $real_file );
		if ( $size === false || $size <= 0 || $size > (int) $max_bytes ) {
			return null;
		}
		return [
			'path' => $real_file,
			'size' => (int) $size,
		];
	}

	/**
	 * Safely read local media bytes only if `$path` resolves inside the WordPress uploads directory
	 * and does not exceed `$max_bytes`. Rejects path traversal, symlinks outside uploads, and oversized files.
	 */
	public static function read_safe_upload_bytes( $path, $max_bytes = self::MAX_MEDIA_BYTES ) {
		$info = self::validate_safe_upload_path( $path, $max_bytes );
		if ( $info === null ) {
			return null;
		}
		$bytes = @file_get_contents( $info['path'] );
		return ( is_string( $bytes ) && $bytes !== '' ) ? $bytes : null;
	}

	/**
	 * Default production media resolver: builds a LyricVideoPublisher `$media` payload from
	 * the outbox row's metadata and local upload file paths (if present inside wp_upload_dir),
	 * routing `short_video_path` to `shorts` (skipping `shorts` on landscape-only tracks) and
	 * preferring `short_video_path` on `tiktok`/`instagram`, falling back to mapping
	 * `aq_tracks.audio_url` and `aq_tracks.cover` URLs to local uploads paths (#416, #450).
	 * Files larger than `INLINE_MEDIA_BYTES` (16 MiB) are passed via `video_path`/`audio_path`
	 * so `LyricVideoPublisher` streams them in chunks without PHP memory exhaustion.
	 */
	public static function resolve_media( array $outbox_row, $platform ) {
		$meta  = [];
		$raw_m = (string) ( $outbox_row['meta_json'] ?? '' );
		if ( $raw_m !== '' ) {
			$dec = Data::dec( $raw_m );
			if ( is_array( $dec ) ) {
				$meta = $dec;
			}
		}
		$title      = trim( (string) ( $meta['title'] ?? '' ) );
		$summary    = trim( (string) ( $meta['summary'] ?? $meta['abstract'] ?? '' ) );
		$public_url = trim( (string) ( $outbox_row['public_url'] ?? '' ) );
		$caption    = trim( (string) ( $meta['caption'] ?? '' ) );
		if ( $caption === '' ) {
			$parts   = array_filter( [ $title, $summary, $public_url ], static fn( $s ) => $s !== '' );
			$caption = implode( "\n\n", $parts );
		} elseif ( $public_url !== '' && strpos( $caption, $public_url ) === false ) {
			$caption .= "\n\n" . $public_url;
		}

		$media = [
			'title'        => $title !== '' ? $title : ( ucfirst( (string) ( $outbox_row['kind'] ?? 'item' ) ) . ' #' . (int) ( $outbox_row['item_id'] ?? 0 ) ),
			'caption'      => $caption,
			'url'          => $public_url,
			'privacy'      => 'public',
			'creator_id'   => (int) ( $outbox_row['creator_id'] ?? 0 ),
			'author_id'    => (int) ( $outbox_row['creator_id'] ?? 0 ),
			'kind'         => (string) ( $outbox_row['kind'] ?? '' ),
			'ai_generated' => ! empty( $outbox_row['ai_generated'] ),
		];
		foreach ( [ 'artist_name', 'language', 'lang', 'genre', 'lyrics', 'lore', 'sources', 'bpm', 'musical_key' ] as $rk ) {
			$rv = trim( (string) ( $meta[ $rk ] ?? '' ) );
			if ( $rv !== '' ) {
				$media[ $rk ] = $rv;
			}
		}
		if ( ! empty( $meta['tags'] ) && is_array( $meta['tags'] ) ) {
			$media['tags'] = $meta['tags'];
		}
		if ( ! empty( $meta['platform_overrides'] ) && is_array( $meta['platform_overrides'] ) ) {
			$media['platform_overrides'] = $meta['platform_overrides'];
		}
		if ( ! empty( $meta['notebook_id'] ) && (int) $meta['notebook_id'] > 0 ) {
			$media['notebook_id'] = (int) $meta['notebook_id'];
		}
		if ( ! empty( $meta['captions_i18n'] ) && is_array( $meta['captions_i18n'] ) ) {
			$media['captions_i18n'] = $meta['captions_i18n'];
		}
		if ( ! empty( $meta['titles_i18n'] ) && is_array( $meta['titles_i18n'] ) ) {
			$media['titles_i18n'] = $meta['titles_i18n'];
		}

		$video_path       = trim( (string) ( $meta['video_path'] ?? '' ) );
		$video_mime       = trim( (string) ( $meta['video_mime'] ?? '' ) );
		$short_video_path = trim( (string) ( $meta['short_video_path'] ?? '' ) );
		$short_video_mime = trim( (string) ( $meta['short_video_mime'] ?? '' ) );
		$audio_path       = trim( (string) ( $meta['audio_path'] ?? '' ) );
		$audio_mime       = trim( (string) ( $meta['audio_mime'] ?? '' ) );
		$thumb_path       = trim( (string) ( $meta['thumb_path'] ?? '' ) );
		$thumb_mime       = trim( (string) ( $meta['thumb_mime'] ?? '' ) );

		// Fallback for `track` items: map `aq_tracks.audio_url` / `cover` URLs to local uploads paths (#416).
		$kind    = (string) ( $outbox_row['kind'] ?? '' );
		$item_id = (int) ( $outbox_row['item_id'] ?? 0 );
		if ( $kind === 'track' && $item_id > 0 && ( $audio_path === '' || $thumb_path === '' ) ) {
			global $wpdb;
			if ( isset( $wpdb ) && is_object( $wpdb ) ) {
				$prev      = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
				$track_row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT audio_url, audio_mime, cover FROM ' . Data::t( 'aq_tracks' ) . ' WHERE id = %d LIMIT 1',
						$item_id
					),
					ARRAY_A
				);
				if ( method_exists( $wpdb, 'suppress_errors' ) ) {
					$wpdb->suppress_errors( $prev );
				}
				if ( is_array( $track_row ) ) {
					if ( $audio_path === '' && ! empty( $track_row['audio_url'] ) ) {
						$audio_path = self::upload_url_to_path( (string) $track_row['audio_url'] );
						if ( $audio_mime === '' && ! empty( $track_row['audio_mime'] ) ) {
							$audio_mime = trim( (string) $track_row['audio_mime'] );
						}
					}
					if ( $thumb_path === '' && ! empty( $track_row['cover'] ) ) {
						$thumb_path = self::upload_url_to_path( (string) $track_row['cover'] );
					}
				}
			}
		}

		// Route vertical short_video for Shorts (required on tracks) and prefer it on TikTok/Instagram (#450).
		$pf                  = (string) $platform;
		$selected_video_path = $video_path;
		$selected_video_mime = $video_mime;
		if ( $pf === 'shorts' ) {
			if ( $short_video_path !== '' ) {
				$selected_video_path = $short_video_path;
				$selected_video_mime = $short_video_mime;
			} elseif ( $kind === 'track' && $video_path !== '' ) {
				$media['short_video_missing'] = true;
				$selected_video_path          = '';
				$selected_video_mime          = '';
			}
		} elseif ( in_array( $pf, [ 'tiktok', 'instagram', 'threads' ], true ) && $short_video_path !== '' ) {
			if ( self::validate_safe_upload_path( $short_video_path, self::MAX_MEDIA_BYTES ) !== null ) {
				$selected_video_path = $short_video_path;
				$selected_video_mime = $short_video_mime;
			}
		} elseif ( $selected_video_path === '' && $short_video_path !== '' ) {
			if ( self::validate_safe_upload_path( $short_video_path, self::MAX_MEDIA_BYTES ) !== null ) {
				$selected_video_path = $short_video_path;
				$selected_video_mime = $short_video_mime;
			}
		}

		// Validate local media paths inside uploads dir and within 512 MiB cap (never SSRF or arbitrary local read).
		$vinfo = self::validate_safe_upload_path( $selected_video_path, self::MAX_MEDIA_BYTES );
		if ( $vinfo !== null ) {
			$media['video_path'] = $vinfo['path'];
			$media['video_size'] = $vinfo['size'];
			$media['video_mime'] = $selected_video_mime !== '' ? $selected_video_mime : self::infer_mime_from_path( $vinfo['path'], 'video/mp4' );
			$media['video_name'] = basename( $vinfo['path'] );
			if ( $vinfo['size'] <= self::INLINE_MEDIA_BYTES ) {
				$vbytes = @file_get_contents( $vinfo['path'] );
				if ( is_string( $vbytes ) && $vbytes !== '' ) {
					$media['video_bytes'] = $vbytes;
				}
			}
			$public_video = self::upload_path_to_url( $vinfo['path'] );
			if ( $public_video !== '' ) {
				$media['video_url'] = $public_video;
			}
		}

		if ( class_exists( '\\AQ\\ReleaseCopy' ) ) {
			$copy = ReleaseCopy::build_share_caption( (string) $platform, $media, '' );
			if ( is_array( $copy ) ) {
				if ( ! empty( $copy['title'] ) ) {
					$media['title'] = (string) $copy['title'];
				}
				if ( isset( $copy['text'] ) && (string) $copy['text'] !== '' ) {
					$media['caption'] = (string) $copy['text'];
				}
			}
		}

		$ainfo = self::validate_safe_upload_path( $audio_path, self::MAX_MEDIA_BYTES );
		if ( $ainfo !== null ) {
			$media['audio_path'] = $ainfo['path'];
			$media['audio_size'] = $ainfo['size'];
			$media['audio_mime'] = $audio_mime !== '' ? $audio_mime : self::infer_mime_from_path( $ainfo['path'], 'audio/mpeg' );
			$media['audio_name'] = basename( $ainfo['path'] );
			if ( $ainfo['size'] <= self::INLINE_MEDIA_BYTES ) {
				$abytes = @file_get_contents( $ainfo['path'] );
				if ( is_string( $abytes ) && $abytes !== '' ) {
					$media['audio_bytes'] = $abytes;
				}
			}
		}

		$thumb_bytes = self::read_safe_upload_bytes( $thumb_path, self::MAX_THUMB_BYTES );
		if ( $thumb_bytes !== null ) {
			$media['thumb_bytes'] = $thumb_bytes;
			$media['thumb_mime']  = $thumb_mime !== '' ? $thumb_mime : self::infer_mime_from_path( $thumb_path, 'image/png' );
		}

		return $media;
	}

	/** Single platform dispatcher calling LyricVideoPublisher::publish (or test seam). */
	private static function dispatch_platform( $platform, array $media, callable $get_secret ) {
		if ( is_callable( self::$dispatcher ) ) {
			return (array) call_user_func( self::$dispatcher, (string) $platform, $media, $get_secret );
		}
		return LyricVideoPublisher::publish( (string) $platform, $media, $get_secret );
	}

	/** Process a single claimed job row. */
	public static function process_job( array $job ) {
		global $wpdb;
		$job_id      = (int) ( $job['id'] ?? 0 );
		$kind        = (string) ( $job['kind'] ?? '' );
		$item_id     = (int) ( $job['item_id'] ?? 0 );
		$platform    = (string) ( $job['platform'] ?? '' );
		$claim_token = (string) ( $job['claim_token'] ?? '' );
		$attempts    = (int) ( $job['attempts'] ?? 1 );
		$now         = self::now();
		$jobs_t      = Data::t( self::TABLE );
		$get_secret  = self::secret_getter();

		// 1. Checkpoint guard: if platform_post_id was already recorded on a prior attempt before a crash,
		//    finalize immediately without ever calling the platform upload again.
		$existing_post_id = trim( (string) ( $job['platform_post_id'] ?? '' ) );
		if ( $existing_post_id !== '' ) {
			$existing_url = trim( (string) ( $job['published_url'] ?? '' ) );
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$jobs_t}
					 SET status = %s,
					     published_at = CASE WHEN published_at > 0 THEN published_at ELSE %d END,
					     lease_until = 0,
					     claim_token = '',
					     last_error = '',
					     updated_at = %d
					 WHERE id = %d AND claim_token = %s",
					self::STATUS_PUBLISHED,
					$now,
					$now,
					$job_id,
					$claim_token
				)
			);
			return [
				'job_id'                    => $job_id,
				'platform'                  => $platform,
				'status'                    => self::STATUS_PUBLISHED,
				'platform_post_id'          => $existing_post_id,
				'published_url'             => $existing_url,
				'finalized_from_checkpoint' => true,
			];
		}

		// 2. Verify outbox row is still pending.
		$outbox = AutoPublishOutbox::get( $kind, $item_id );
		if ( ! is_array( $outbox ) || ( (string) ( $outbox['status'] ?? '' ) ) !== AutoPublishOutbox::STATUS_PENDING ) {
			return self::finish_terminal( $job_id, $claim_token, $platform, self::STATUS_SKIPPED, 'Source item is no longer pending in outbox.' );
		}

		// 3. Check platform API support.
		if ( ! LyricVideoPublisher::is_api_platform( $platform ) ) {
			return self::finish_terminal( $job_id, $claim_token, $platform, self::STATUS_SKIPPED, "Platform '{$platform}' is not a server-side API platform." );
		}

		// 4. Check platform credentials before resolving heavy media or dispatching.
		if ( ! LyricVideoPublisher::is_configured( $platform, $get_secret ) ) {
			$req = LyricVideoPublisher::required_secrets( $platform );
			$msg = 'Not connected: missing ' . implode( ', ', $req ) . ' in AQ Security vault.';
			return self::finish_terminal( $job_id, $claim_token, $platform, self::STATUS_NOT_CONNECTED, $msg );
		}

		// 5. Resolve media and enforce per-platform media mapping (never fake success).
		$media = is_callable( self::$media_resolver )
			? (array) call_user_func( self::$media_resolver, $outbox, $platform )
			: self::resolve_media( $outbox, $platform );

		$skip_reason = self::media_skip_reason( $kind, $platform, $media );
		if ( $skip_reason !== null ) {
			return self::finish_terminal( $job_id, $claim_token, $platform, self::STATUS_SKIPPED, $skip_reason );
		}

		// 6. Dispatch through the single publisher entrypoint.
		try {
			$res = self::dispatch_platform( $platform, $media, $get_secret );
		} catch ( \Throwable $e ) {
			$res = [ 'status' => 'failed', 'error' => $e->getMessage() ];
		}

		$res_status = (string) ( $res['status'] ?? 'failed' );
		if ( $res_status === 'published' ) {
			$post_id = trim( (string) ( $res['id'] ?? $res['post_id'] ?? '' ) );
			$pub_url = trim( (string) ( $res['url'] ?? '' ) );
			if ( $post_id === '' && $pub_url === '' ) {
				return self::handle_failure( $job_id, $claim_token, $platform, $attempts, 'Publisher returned published without a post id or URL.', $get_secret );
			}
			// Checkpoint platform_post_id BEFORE finalization.
			if ( $post_id !== '' ) {
				self::checkpoint_post( $job_id, $claim_token, $post_id, $pub_url );
			}
			if ( is_callable( self::$after_checkpoint ) ) {
				call_user_func( self::$after_checkpoint, $job_id, $post_id, $pub_url );
			}
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$jobs_t}
					 SET status = %s,
					     platform_post_id = %s,
					     published_url = %s,
					     published_at = %d,
					     lease_until = 0,
					     claim_token = '',
					     last_error = '',
					     updated_at = %d
					 WHERE id = %d AND claim_token = %s",
					self::STATUS_PUBLISHED,
					substr( $post_id, 0, 191 ),
					substr( $pub_url, 0, 512 ),
					$now,
					$now,
					$job_id,
					$claim_token
				)
			);
			return [
				'job_id'           => $job_id,
				'platform'         => $platform,
				'status'           => self::STATUS_PUBLISHED,
				'platform_post_id' => $post_id,
				'published_url'    => $pub_url,
			];
		}

		if ( $res_status === 'not_connected' ) {
			$err = self::scrub_error( (string) ( $res['error'] ?? 'Not connected.' ), $platform, $get_secret );
			return self::finish_terminal( $job_id, $claim_token, $platform, self::STATUS_NOT_CONNECTED, $err );
		}

		if ( $res_status === 'local_export_required' || $res_status === 'skipped' ) {
			$err = self::scrub_error( (string) ( $res['error'] ?? $res['message'] ?? 'Skipped.' ), $platform, $get_secret );
			return self::finish_terminal( $job_id, $claim_token, $platform, self::STATUS_SKIPPED, $err );
		}

		$err = (string) ( $res['error'] ?? 'Platform publish failed.' );
		return self::handle_failure( $job_id, $claim_token, $platform, $attempts, $err, $get_secret );
	}

	/** Mark a job with a terminal non-retry status (`not_connected`, `skipped`). */
	private static function finish_terminal( $job_id, $claim_token, $platform, $status, $message ) {
		global $wpdb;
		$jobs_t = Data::t( self::TABLE );
		$now    = self::now();
		$clean  = self::scrub_error( $message, $platform );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$jobs_t}
				 SET status = %s,
				     last_error = %s,
				     next_attempt_at = 0,
				     lease_until = 0,
				     claim_token = '',
				     updated_at = %d
				 WHERE id = %d AND claim_token = %s",
				(string) $status,
				$clean,
				$now,
				(int) $job_id,
				(string) $claim_token
			)
		);
		return [
			'job_id'   => (int) $job_id,
			'platform' => (string) $platform,
			'status'   => (string) $status,
			'error'    => $clean,
		];
	}

	/** Apply exponential backoff retry or dead-letter transition after a failure. */
	private static function handle_failure( $job_id, $claim_token, $platform, $attempts, $raw_error, callable $get_secret ) {
		global $wpdb;
		$jobs_t = Data::t( self::TABLE );
		$now    = self::now();
		$clean  = self::scrub_error( $raw_error, $platform, $get_secret );
		$att    = max( 1, (int) $attempts );

		if ( $att >= self::MAX_ATTEMPTS ) {
			$status = self::STATUS_DEAD;
			$next   = 0;
		} else {
			$status = self::STATUS_RETRY;
			$next   = $now + self::backoff_seconds( $att );
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$jobs_t}
				 SET status = %s,
				     last_error = %s,
				     next_attempt_at = %d,
				     lease_until = 0,
				     claim_token = '',
				     updated_at = %d
				 WHERE id = %d AND claim_token = %s",
				$status,
				$clean,
				$next,
				$now,
				(int) $job_id,
				(string) $claim_token
			)
		);

		return [
			'job_id'          => (int) $job_id,
			'platform'        => (string) $platform,
			'status'          => $status,
			'attempts'        => $att,
			'next_attempt_at' => $next,
			'error'           => $clean,
		];
	}

	/**
	 * WP-Cron / relay tick handler (registered via `aq_cron_on( 'aq_autopublish_tick', ... )`
	 * and also invoked from `CastRelay::rest_tick()`).
	 * Respects the admin kill switch: when OFF, claims and dispatches zero jobs.
	 */
	public static function tick( $batch_size = self::DEFAULT_BATCH_SIZE, array $platforms = null ) {
		self::ensure_table();
		if ( ! self::is_enabled() ) {
			return [
				'enabled'             => false,
				'scheduled_published' => 0,
				'expanded'            => 0,
				'claimed'             => 0,
				'processed'           => 0,
				'results'             => [],
			];
		}

		$scheduled_published = self::publish_due_scheduled_tracks();
		$exp                 = self::expand_outbox( 50, $platforms );
		$claimed             = self::claim_next( (int) $batch_size );
		$results             = [];
		foreach ( $claimed as $job ) {
			$results[] = self::process_job( $job );
		}

		return [
			'enabled'             => true,
			'scheduled_published' => $scheduled_published,
			'outbox_seen'         => (int) ( $exp['outbox_seen'] ?? 0 ),
			'expanded'            => (int) ( $exp['jobs_created'] ?? 0 ),
			'unpublished_skipped' => (int) ( $exp['unpublished_skipped'] ?? 0 ),
			'claimed'             => count( $claimed ),
			'processed'           => count( $results ),
			'results'             => $results,
		];
	}

	// ── REST API Handlers ──────────────────────────────────────────────────────

	/** Defense-in-depth admin session gate (rejects non-admin and API-token callers with 403). */
	private static function require_admin_session() {
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return Rest::err( 'forbidden', 'Admin browser session required (API tokens are not permitted).', 403 );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Administrator privileges required.', 403 );
		}
		return null;
	}

	/** GET /wp-json/aq/v1/admin/autopublish/status — admin-only queue overview + platform connection state (names only). */
	public static function rest_admin_status( $req ) {
		$denied = self::require_admin_session();
		if ( $denied !== null ) {
			return $denied;
		}
		global $wpdb;
		self::ensure_table();
		AutoPublishOutbox::ensure_table();

		$jobs_t   = Data::t( self::TABLE );
		$outbox_t = Data::t( AutoPublishOutbox::TABLE );
		$counts   = array_fill_keys( self::ALL_STATUSES, 0 );
		$total    = 0;

		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$jobs_t} GROUP BY status", ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$st = (string) ( $r['status'] ?? '' );
				$n  = (int) ( $r['n'] ?? 0 );
				if ( array_key_exists( $st, $counts ) ) {
					$counts[ $st ] = $n;
				}
				$total += $n;
			}
		}
		$counts['total'] = $total;

		$outbox_counts = [ 'pending' => 0, 'unpublished' => 0, 'total' => 0 ];
		$orows         = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$outbox_t} GROUP BY status", ARRAY_A );
		if ( is_array( $orows ) ) {
			foreach ( $orows as $r ) {
				$st = (string) ( $r['status'] ?? '' );
				$n  = (int) ( $r['n'] ?? 0 );
				if ( array_key_exists( $st, $outbox_counts ) ) {
					$outbox_counts[ $st ] = $n;
				}
				$outbox_counts['total'] += $n;
			}
		}

		// Platform connection state — names & booleans only, NEVER secret values.
		$get_secret = self::secret_getter();
		$platforms  = [];
		foreach ( self::TARGET_PLATFORMS as $pf ) {
			$platforms[] = [
				'platform'         => $pf,
				'connected'        => LyricVideoPublisher::is_configured( $pf, $get_secret ),
				'required_secrets' => LyricVideoPublisher::required_secrets( $pf ),
			];
		}

		$limit         = max( 1, min( 100, (int) ( $req ? Rest::pint( $req, 'limit', 25 ) : 25 ) ) );
		$status_filter = $req ? trim( (string) Rest::p( $req, 'status', '' ) ) : '';
		if ( $status_filter !== '' && in_array( $status_filter, self::ALL_STATUSES, true ) ) {
			$recent = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, outbox_id, kind, item_id, creator_id, platform, status, attempts, next_attempt_at, lease_until, platform_post_id, published_url, last_error, created_at, updated_at, published_at
					 FROM {$jobs_t}
					 WHERE status = %s
					 ORDER BY updated_at DESC, id DESC
					 LIMIT %d",
					$status_filter,
					$limit
				),
				ARRAY_A
			);
		} else {
			$recent = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, outbox_id, kind, item_id, creator_id, platform, status, attempts, next_attempt_at, lease_until, platform_post_id, published_url, last_error, created_at, updated_at, published_at
					 FROM {$jobs_t}
					 ORDER BY updated_at DESC, id DESC
					 LIMIT %d",
					$limit
				),
				ARRAY_A
			);
		}

		return [
			'enabled'     => self::is_enabled(),
			'counts'      => $counts,
			'outbox'      => $outbox_counts,
			'platforms'   => $platforms,
			'recent_jobs' => is_array( $recent ) ? $recent : [],
		];
	}

	/** POST /wp-json/aq/v1/admin/autopublish/toggle — admin-only kill switch toggle (`{ enabled: bool }`). */
	public static function rest_admin_toggle( $req ) {
		$denied = self::require_admin_session();
		if ( $denied !== null ) {
			return $denied;
		}
		$raw = $req ? $req->get_param( 'enabled' ) : null;
		if ( $raw === null ) {
			return Rest::err( 'missing_enabled', 'Parameter "enabled" (boolean) is required.', 400 );
		}
		if ( is_bool( $raw ) ) {
			$val = $raw;
		} elseif ( $raw === 1 || $raw === '1' || $raw === 'true' ) {
			$val = true;
		} elseif ( $raw === 0 || $raw === '0' || $raw === 'false' ) {
			$val = false;
		} else {
			return Rest::err( 'invalid_enabled', 'Parameter "enabled" must be a boolean.', 400 );
		}

		$enabled = self::set_enabled( $val );
		return [
			'ok'      => true,
			'enabled' => $enabled,
		];
	}

	/** POST /wp-json/aq/v1/admin/autopublish/retry — admin-only re-queue of a dead/failed/not_connected/skipped job. */
	public static function rest_admin_retry( $req ) {
		$denied = self::require_admin_session();
		if ( $denied !== null ) {
			return $denied;
		}
		global $wpdb;
		self::ensure_table();
		$job_id = $req ? Rest::pint( $req, 'id', 0 ) : 0;
		if ( $job_id <= 0 ) {
			return Rest::err( 'invalid_id', 'A positive job "id" is required.', 400 );
		}
		$job = self::get_job( $job_id );
		if ( ! is_array( $job ) ) {
			return Rest::err( 'not_found', 'Auto-publish job not found.', 404 );
		}
		$status = (string) ( $job['status'] ?? '' );
		if ( $status === self::STATUS_PUBLISHED || trim( (string) ( $job['platform_post_id'] ?? '' ) ) !== '' ) {
			return Rest::err( 'already_published', 'Published or checkpointed jobs cannot be retried.', 409 );
		}
		if ( $status === self::STATUS_RUNNING ) {
			return Rest::err( 'job_running', 'Currently running jobs cannot be retried.', 409 );
		}
		$now    = self::now();
		$jobs_t = Data::t( self::TABLE );
		$rc     = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$jobs_t}
				 SET status = %s,
				     attempts = 0,
				     next_attempt_at = %d,
				     lease_until = 0,
				     claim_token = '',
				     last_error = '',
				     updated_at = %d
				 WHERE id = %d
				   AND status NOT IN ('published', 'running')
				   AND platform_post_id = ''",
				self::STATUS_QUEUED,
				$now,
				$now,
				$job_id
			)
		);
		if ( ! is_int( $rc ) || $rc !== 1 ) {
			return Rest::err( 'retry_conflict', 'Job state changed concurrently and cannot be retried.', 409 );
		}
		$updated = self::get_job( $job_id );
		if ( is_array( $updated ) ) {
			unset( $updated['claim_token'] );
		}
		return [
			'ok'  => true,
			'job' => $updated,
		];
	}

	/**
	 * GET /wp-json/aq/v1/studio/autopublish/status — creator-scoped status view for #357 Studio UI.
	 * Returns ONLY outbox items and jobs owned by `get_current_user_id()`.
	 */
	public static function rest_creator_status( $req ) {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 ) {
			return Rest::err( 'unauthorized', 'Sign in to view your auto-publish status.', 401 );
		}
		global $wpdb;
		self::ensure_table();
		AutoPublishOutbox::ensure_table();

		$outbox_t = Data::t( AutoPublishOutbox::TABLE );
		$jobs_t   = Data::t( self::TABLE );
		$kind     = $req ? trim( (string) Rest::p( $req, 'kind', '' ) ) : '';
		$item_id  = $req ? Rest::pint( $req, 'item_id', 0 ) : 0;
		$limit    = max( 1, min( 100, (int) ( $req ? Rest::pint( $req, 'limit', 50 ) : 50 ) ) );

		if ( $kind !== '' && $item_id > 0 ) {
			$outbox_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, kind, item_id, creator_id, studio, ai_model, public_url, status, created, updated
					 FROM {$outbox_t}
					 WHERE creator_id = %d AND kind = %s AND item_id = %d
					 ORDER BY id DESC
					 LIMIT %d",
					$uid,
					$kind,
					$item_id,
					$limit
				),
				ARRAY_A
			);
			$job_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, kind, item_id, platform, status, attempts, next_attempt_at, platform_post_id, published_url, last_error, updated_at, published_at
					 FROM {$jobs_t}
					 WHERE creator_id = %d AND kind = %s AND item_id = %d
					 ORDER BY id ASC",
					$uid,
					$kind,
					$item_id
				),
				ARRAY_A
			);
		} else {
			$outbox_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, kind, item_id, creator_id, studio, ai_model, public_url, status, created, updated
					 FROM {$outbox_t}
					 WHERE creator_id = %d
					 ORDER BY id DESC
					 LIMIT %d",
					$uid,
					$limit
				),
				ARRAY_A
			);
			$job_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, kind, item_id, platform, status, attempts, next_attempt_at, platform_post_id, published_url, last_error, updated_at, published_at
					 FROM {$jobs_t}
					 WHERE creator_id = %d
					 ORDER BY id ASC",
					$uid
				),
				ARRAY_A
			);
		}

		$by_key          = [];
		$counts          = array_fill_keys( self::ALL_STATUSES, 0 );
		$counts['total'] = 0;
		if ( is_array( $job_rows ) ) {
			foreach ( $job_rows as $j ) {
				$k             = (string) ( $j['kind'] ?? '' ) . ':' . (int) ( $j['item_id'] ?? 0 );
				$by_key[ $k ][] = $j;
				$st            = (string) ( $j['status'] ?? '' );
				if ( array_key_exists( $st, $counts ) ) {
					$counts[ $st ]++;
				}
				$counts['total']++;
			}
		}

		$items = [];
		if ( is_array( $outbox_rows ) ) {
			foreach ( $outbox_rows as $o ) {
				$k         = (string) ( $o['kind'] ?? '' ) . ':' . (int) ( $o['item_id'] ?? 0 );
				$o['jobs'] = $by_key[ $k ] ?? [];
				$items[]   = $o;
			}
		}

		return [
			'enabled' => self::is_enabled(),
			'counts'  => $counts,
			'items'   => $items,
		];
	}
}
