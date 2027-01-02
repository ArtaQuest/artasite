<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Unified public-content auto-publish outbox (#353).
 *
 * Whenever publicly published content goes live — studio works (AI or human), notebooks,
 * lyric videos, and discussion threads — one idempotent outbox entry is recorded in
 * `aq_autopublish_outbox` for the downstream distribution queue (#354).
 *
 * Invariants:
 *   - UNIQUE KEY on (`kind`, `item_id`) guarantees repeated publishes, metadata edits, or
 *     re-saves never create duplicate rows.
 *   - Per-item opt-out (`autopublish_opt_out` / `skip_autopublish`) and per-type opt-out
 *     (`aq_autopublish_opt_out_kinds`) skip enqueueing without affecting the site publish.
 *   - AI labelling metadata is preserved when the item is AI-generated.
 *   - Unpublishing, deleting, or demoting an item marks its outbox row `unpublished` so the
 *     distribution queue skips it.
 *   - Notebook publication hooks ONLY the actual `pending` -> `published` transition inside
 *     `Notebook::author_confirm()` (never `Notebook::publish()`, which only requests
 *     confirmation), leaving the author-confirmation gate and DB triggers untouched.
 *   - Outbox failures are caught and logged — they NEVER break the user's publish flow.
 *   - Zero external platform calls live here.
 */
final class AutoPublishOutbox {

	const TABLE              = 'aq_autopublish_outbox';
	const TABLE_VERSION      = '1';
	const VERSION_OPTION     = 'aq_autopublish_outbox_version';
	const COLS_OPTION        = 'aq_autopublish_studio_cols_v1';
	const STATUS_PENDING     = 'pending';
	const STATUS_UNPUBLISHED = 'unpublished';

	const KINDS = [
		'track',
		'film',
		'animation',
		'illustration',
		'book',
		'notebook',
		'lyric_video',
		'discussion',
	];

	const OPT_OUT_KINDS_OPTION = 'aq_autopublish_opt_out_kinds';

	/**
	 * Studio tables managed by this outbox.
	 * `default_ai` is 1 for studios whose output is always AI-generated, and 0 for
	 * `aq_notebooks` where human-authored Kaggle notebooks are possible.
	 */
	const STUDIO_TABLES = [
		'aq_tracks' => [
			'kind'       => 'track',
			'studio'     => 'artasound',
			'default_ai' => 1,
		],
		'aq_films' => [
			'kind'       => 'film',
			'studio'     => 'artafilm',
			'default_ai' => 1,
		],
		'aq_animations' => [
			'kind'       => 'animation',
			'studio'     => 'artamotion',
			'default_ai' => 1,
		],
		'aq_illustrations' => [
			'kind'       => 'illustration',
			'studio'     => 'artaillustration',
			'default_ai' => 1,
		],
		'aq_documents' => [
			'kind'       => 'book',
			'studio'     => 'artapublishing',
			'default_ai' => 1,
		],
		'aq_notebooks' => [
			'kind'       => 'notebook',
			'studio'     => 'notebook',
			'default_ai' => 0,
		],
	];

	/** Local media path keys preserved in `meta_json` across updates (#416, #450). */
	const MEDIA_PATH_KEYS = [
		'video_path',
		'short_video_path',
		'audio_path',
		'thumb_path',
	];

	/** Local media MIME keys preserved in `meta_json` across updates (#416, #450). */
	const MEDIA_MIME_KEYS = [
		'video_mime',
		'short_video_mime',
		'audio_mime',
		'thumb_mime',
	];

	/** Release metadata text keys preserved in `meta_json` across updates (#416, #450, #451). */
	const RELEASE_TEXT_KEYS = [
		'artist_name',
		'language',
		'genre',
		'publish_at',
		'bpm',
		'musical_key',
	];

	/** Test seam: when true (or callable returning true), simulates an outbox DB failure. */
	public static $force_fail = false;

	/** Guard against recursive `query` filter invocation. */
	private static $in_query_hook = false;

	/** Wire schema migration, REST hooks (LyricVideo, Notebook AI metadata, deletes), and DB delete hook. */
	public static function hooks() {
		if ( ! function_exists( 'add_action' ) || ! function_exists( 'add_filter' ) ) {
			return;
		}
		add_action( 'plugins_loaded', [ self::class, 'ensure_studio_columns' ], 25 );
		add_filter( 'rest_post_dispatch', [ self::class, 'on_rest_post_dispatch' ], 20, 3 );
		add_filter( 'query', [ self::class, 'on_wpdb_query' ], 20 );
	}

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
			kind VARCHAR(32) NOT NULL DEFAULT '',
			item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			creator_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			ai_generated TINYINT(1) NOT NULL DEFAULT 0,
			studio VARCHAR(48) NOT NULL DEFAULT '',
			ai_model VARCHAR(120) NOT NULL DEFAULT '',
			public_url VARCHAR(600) NOT NULL DEFAULT '',
			meta_json LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			created INT UNSIGNED NOT NULL DEFAULT 0,
			updated INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY kind_item (kind, item_id),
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

	/**
	 * Non-destructively ensure `ai_generated` and `ai_model` columns exist on every installed
	 * studio table. Compatible with both MySQL and SQLite emulation; skips tables that have not
	 * been installed yet and records each migrated table in COLS_OPTION.
	 */
	public static function ensure_studio_columns() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		$done = function_exists( 'get_option' ) ? get_option( self::COLS_OPTION, [] ) : [];
		if ( ! is_array( $done ) ) {
			$done = [];
		}
		$changed = false;
		foreach ( self::STUDIO_TABLES as $table_key => $cfg ) {
			if ( ! empty( $done[ $table_key ] ) ) {
				continue;
			}
			if ( self::ensure_columns_for( $table_key, (int) $cfg['default_ai'] ) ) {
				$done[ $table_key ] = 1;
				$changed            = true;
			}
		}
		if ( $changed && function_exists( 'update_option' ) ) {
			update_option( self::COLS_OPTION, $done, true );
		}
	}

	/** Ensure `ai_generated` and `ai_model` exist on one studio table if that table exists. */
	public static function ensure_columns_for( $table_key, $default_ai = 0 ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( self::STUDIO_TABLES[ $table_key ] ) ) {
			return false;
		}
		$table = Data::t( $table_key );
		$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$cols  = $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A );
		if ( ! is_array( $cols ) || empty( $cols ) ) {
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}
			return false;
		}
		$have = [];
		foreach ( $cols as $c ) {
			$f = strtolower( (string) ( $c['Field'] ?? $c['name'] ?? '' ) );
			if ( $f !== '' ) {
				$have[ $f ] = true;
			}
		}
		$def = $default_ai ? 1 : 0;
		if ( empty( $have['ai_generated'] ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN ai_generated TINYINT(1) NOT NULL DEFAULT {$def}" );
		}
		if ( empty( $have['ai_model'] ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN ai_model VARCHAR(120) NOT NULL DEFAULT ''" );
		}
		// Re-verify both columns exist before reporting migrated.
		$cols2 = $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A );
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
		$have2 = [];
		if ( is_array( $cols2 ) ) {
			foreach ( $cols2 as $c ) {
				$f = strtolower( (string) ( $c['Field'] ?? $c['name'] ?? '' ) );
				if ( $f !== '' ) {
					$have2[ $f ] = true;
				}
			}
		}
		return ! empty( $have2['ai_generated'] ) && ! empty( $have2['ai_model'] );
	}

	/** Set `ai_generated` and optional `ai_model` on a studio content row. */
	public static function set_ai_metadata( $kind, $item_id, $ai_generated, $ai_model = '' ) {
		$kind    = self::clean_kind( $kind );
		$item_id = (int) $item_id;
		if ( $kind === '' || $item_id <= 0 ) {
			return false;
		}
		$table_key = self::table_for_kind( $kind );
		if ( $table_key === '' ) {
			return false;
		}
		$cfg = self::STUDIO_TABLES[ $table_key ];
		if ( ! self::ensure_columns_for( $table_key, (int) $cfg['default_ai'] ) ) {
			return false;
		}
		global $wpdb;
		$upd = [ 'ai_generated' => self::is_truthy_flag( $ai_generated ) ? 1 : 0 ];
		if ( $ai_model !== '' ) {
			$upd['ai_model'] = self::clip_text( (string) $ai_model, 120 );
		}
		return false !== $wpdb->update( Data::t( $table_key ), $upd, [ 'id' => $item_id ] );
	}

	/** Parse a boolean/int/string AI flag consistently across REST params and DB columns. */
	public static function is_truthy_flag( $val ) {
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) || is_float( $val ) ) {
			return (int) $val !== 0;
		}
		$s = strtolower( trim( (string) $val ) );
		return in_array( $s, [ '1', 'true', 'yes', 'on' ], true );
	}

	/** Build an absolute public artaquest.com URL from a relative path. */
	public static function public_url( $path ) {
		$p = '/' . ltrim( (string) $path, '/' );
		if ( function_exists( 'home_url' ) ) {
			return (string) home_url( $p );
		}
		return 'https://artaquest.com' . $p;
	}

	/**
	 * Record an idempotent outbox entry when AI-generated content becomes public.
	 *
	 * Never throws and never breaks the caller's publish flow.
	 *
	 * @param string $kind       Content kind (track|film|animation|illustration|book|notebook|lyric_video).
	 * @param int    $item_id    Positive content ID.
	 * @param int    $creator_id Creator's WordPress user ID.
	 * @param array  $meta       Must include truthy `ai_generated`; optional `studio`, `ai_model`, `public_url`, `title`,
	 *                           `video_path`, `video_mime`, `short_video_path`, `short_video_mime`, `audio_path`,
	 *                           `audio_mime`, `thumb_path`, `thumb_mime`, `artist_name`, `language`, `genre`,
	 *                           `publish_at`, `caption`, `notebook_id`, etc.
	 * @return bool True if an outbox entry was written/updated, false if skipped (non-AI/invalid) or failed.
	 */
	public static function record( $kind, $item_id, $creator_id, array $meta = [] ) {
		try {
			self::maybe_force_fail( 'record' );

			$kind       = self::clean_kind( $kind );
			$item_id    = (int) $item_id;
			$creator_id = (int) $creator_id;
			if ( $kind === '' || $item_id <= 0 || $creator_id <= 0 ) {
				return false;
			}

			if ( self::is_opted_out( $kind, $meta ) ) {
				return false;
			}

			$ai_generated = array_key_exists( 'ai_generated', $meta ) && self::is_truthy_flag( $meta['ai_generated'] );

			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
				return false;
			}

			self::ensure_table();

			$studio     = self::clip_text( (string) ( $meta['studio'] ?? $kind ), 48 );
			$ai_model   = self::clip_text( (string) ( $meta['ai_model'] ?? '' ), 120 );
			$public_url = self::clean_url( (string) ( $meta['public_url'] ?? '' ) );
			$now        = Data::now();

			$t        = Data::t( self::TABLE );
			$existing = Data::one(
				"SELECT id, status, created, meta_json FROM {$t} WHERE kind = %s AND item_id = %d LIMIT 1",
				[ $kind, $item_id ]
			);
			$prev_meta = [];
			if ( is_array( $existing ) && ! empty( $existing['meta_json'] ) ) {
				$dec = Data::dec( (string) $existing['meta_json'] );
				if ( is_array( $dec ) ) {
					$prev_meta = $dec;
				}
			}

			$payload = [
				'ai_generated' => $ai_generated,
				'studio'       => $studio,
				'ai_model'     => $ai_model,
			];
			if ( ! empty( $meta['lang'] ) ) {
				$payload['lang'] = self::clip_text( (string) $meta['lang'], 12 );
			}
			if ( ! empty( $meta['captions_i18n'] ) && is_array( $meta['captions_i18n'] ) ) {
				$payload['captions_i18n'] = $meta['captions_i18n'];
			}
			if ( ! empty( $meta['titles_i18n'] ) && is_array( $meta['titles_i18n'] ) ) {
				$payload['titles_i18n'] = $meta['titles_i18n'];
			}
			foreach ( [ 'title', 'slug', 'subkind' ] as $k ) {
				if ( isset( $meta[ $k ] ) && (string) $meta[ $k ] !== '' ) {
					$payload[ $k ] = self::clip_text( (string) $meta[ $k ], 500 );
				}
			}
			$max_caption = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::MAX_CAPTION_STORE : 20000;
			$max_lyrics  = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::MAX_LYRICS_STORE : 20000;
			if ( isset( $meta['caption'] ) && (string) $meta['caption'] !== '' ) {
				$payload['caption'] = self::clip_textarea( (string) $meta['caption'], $max_caption );
			} elseif ( isset( $prev_meta['caption'] ) && (string) $prev_meta['caption'] !== '' ) {
				$payload['caption'] = self::clip_textarea( (string) $prev_meta['caption'], $max_caption );
			}
			if ( array_key_exists( 'lyrics', $meta ) ) {
				$ly = self::clip_textarea( (string) $meta['lyrics'], $max_lyrics );
				if ( $ly !== '' ) {
					$payload['lyrics'] = $ly;
				}
			} elseif ( isset( $prev_meta['lyrics'] ) && (string) $prev_meta['lyrics'] !== '' ) {
				$payload['lyrics'] = self::clip_textarea( (string) $prev_meta['lyrics'], $max_lyrics );
			}
			if ( array_key_exists( 'lore', $meta ) || array_key_exists( 'sources', $meta ) ) {
				$lr = self::clip_textarea( (string) ( $meta['lore'] ?? $meta['sources'] ?? '' ), 1000 );
				if ( $lr !== '' ) {
					$payload['lore'] = $lr;
				}
			} elseif ( isset( $prev_meta['lore'] ) && (string) $prev_meta['lore'] !== '' ) {
				$payload['lore'] = self::clip_textarea( (string) $prev_meta['lore'], 1000 );
			}
			$raw_tags = array_key_exists( 'tags', $meta ) ? $meta['tags'] : ( $prev_meta['tags'] ?? [] );
			if ( ! empty( $raw_tags ) ) {
				$norm_tags = class_exists( '\\AQ\\ReleaseCopy' )
					? ReleaseCopy::normalize_tags( $raw_tags )
					: ( is_array( $raw_tags ) ? array_values( array_filter( array_map( 'strval', $raw_tags ) ) ) : [] );
				if ( ! empty( $norm_tags ) ) {
					$payload['tags'] = $norm_tags;
				}
			}
			$raw_ov = array_key_exists( 'platform_overrides', $meta ) ? $meta['platform_overrides'] : ( $prev_meta['platform_overrides'] ?? [] );
			if ( ! empty( $raw_ov ) ) {
				$norm_ov = class_exists( '\\AQ\\ReleaseCopy' )
					? ReleaseCopy::normalize_platform_overrides( $raw_ov )
					: ( is_array( $raw_ov ) ? $raw_ov : [] );
				if ( ! empty( $norm_ov ) ) {
					$payload['platform_overrides'] = $norm_ov;
				}
			}
			// Preserve local media paths, MIME types, and release metadata (#416, #450); carry forward
			// prior values on updates when the caller omits them (e.g. generic status-change hooks).
			foreach ( self::MEDIA_PATH_KEYS as $k ) {
				$val = array_key_exists( $k, $meta ) ? self::clean_path( (string) $meta[ $k ] ) : ( isset( $prev_meta[ $k ] ) ? self::clean_path( (string) $prev_meta[ $k ] ) : '' );
				if ( $val !== '' ) {
					$payload[ $k ] = $val;
				}
			}
			foreach ( self::MEDIA_MIME_KEYS as $k ) {
				$val = array_key_exists( $k, $meta ) ? self::clean_mime( (string) $meta[ $k ] ) : ( isset( $prev_meta[ $k ] ) ? self::clean_mime( (string) $prev_meta[ $k ] ) : '' );
				if ( $val !== '' ) {
					$payload[ $k ] = $val;
				}
			}
			foreach ( self::RELEASE_TEXT_KEYS as $k ) {
				$val = array_key_exists( $k, $meta ) ? self::clip_text( (string) $meta[ $k ], 160 ) : ( isset( $prev_meta[ $k ] ) ? self::clip_text( (string) $prev_meta[ $k ], 160 ) : '' );
				if ( $val !== '' ) {
					$payload[ $k ] = $val;
				}
			}
			$nb_id = array_key_exists( 'notebook_id', $meta ) ? (int) $meta['notebook_id'] : (int) ( $prev_meta['notebook_id'] ?? 0 );
			if ( $nb_id > 0 ) {
				$payload['notebook_id'] = $nb_id;
			}
			if ( isset( $meta['platforms'] ) && is_array( $meta['platforms'] ) ) {
				$payload['platforms'] = array_values( array_unique( array_filter( array_map( 'strval', $meta['platforms'] ) ) ) );
			}
			if ( isset( $meta['video_sha256'] ) && is_string( $meta['video_sha256'] ) && $meta['video_sha256'] !== '' ) {
				$payload['video_sha256'] = substr( preg_replace( '/[^a-f0-9]/i', '', $meta['video_sha256'] ), 0, 64 );
			}
			// AI music releases (excluding audiobooks) target DistroKid distribution (#378).
			$is_music_track = ( $kind === 'track' && $ai_generated && strtolower( trim( (string) ( $meta['subkind'] ?? '' ) ) ) !== 'audiobook' );
			if ( $is_music_track ) {
				$payload['targets'] = [ 'distrokid' ];
			}

			$dk_meta   = array_merge( $payload, $meta );
			$meta_json = self::encode_json( $payload );

			if ( $existing ) {
				$upd = [
					'creator_id'   => $creator_id,
					'ai_generated' => $ai_generated ? 1 : 0,
					'studio'       => $studio,
					'ai_model'     => $ai_model,
					'public_url'   => $public_url,
					'meta_json'    => $meta_json,
					'updated'      => $now,
				];
				// Re-publishing a previously unpublished item restores it to pending;
				// repeated publishes of a live/already-queued item preserve its status.
				if ( (string) ( $existing['status'] ?? '' ) === self::STATUS_UNPUBLISHED ) {
					$upd['status'] = self::STATUS_PENDING;
				}
				$ok = $wpdb->update( $t, $upd, [ 'id' => (int) $existing['id'] ] );
				if ( false !== $ok && $is_music_track && class_exists( 'AQ\\DistroKid' ) ) {
					DistroKid::enqueue_from_outbox( $item_id, $creator_id, $dk_meta, (int) $existing['id'] );
				}
				return false !== $ok;
			}

			$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			$ok   = $wpdb->insert(
				$t,
				[
					'kind'         => $kind,
					'item_id'      => $item_id,
					'creator_id'   => $creator_id,
					'ai_generated' => $ai_generated ? 1 : 0,
					'studio'       => $studio,
					'ai_model'     => $ai_model,
					'public_url'   => $public_url,
					'meta_json'    => $meta_json,
					'status'       => self::STATUS_PENDING,
					'created'      => $now,
					'updated'      => $now,
				]
			);
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}

			if ( ! $ok ) {
				// Concurrent publish race on UNIQUE (kind, item_id): treat as idempotent hit.
				$race = Data::one(
					"SELECT id FROM {$t} WHERE kind = %s AND item_id = %d LIMIT 1",
					[ $kind, $item_id ]
				);
				if ( $race ) {
					if ( $is_music_track && class_exists( 'AQ\\DistroKid' ) ) {
						DistroKid::enqueue_from_outbox( $item_id, $creator_id, $dk_meta, (int) $race['id'] );
					}
					return true;
				}
				error_log( sprintf( 'AQ AutoPublishOutbox::record insert failed for %s:%d', $kind, $item_id ) );
				return false;
			}

			$outbox_id = isset( $wpdb->insert_id ) ? (int) $wpdb->insert_id : 0;
			if ( $is_music_track && class_exists( 'AQ\\DistroKid' ) ) {
				DistroKid::enqueue_from_outbox( $item_id, $creator_id, $dk_meta, $outbox_id );
			}

			return true;
		} catch ( \Throwable $e ) {
			error_log( 'AQ AutoPublishOutbox::record error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Mark an outbox item as unpublished so the distribution queue will not distribute it.
	 *
	 * Never throws and never breaks the caller's remove/unpublish flow.
	 *
	 * @param string $kind    Content kind.
	 * @param int    $item_id Positive content ID.
	 * @param string $reason  Short machine reason (e.g. 'removed', 'demoted').
	 * @return bool True if an existing row was marked unpublished, false otherwise.
	 */
	public static function mark_unpublished( $kind, $item_id, $reason = 'removed' ) {
		try {
			self::maybe_force_fail( 'mark_unpublished' );

			$kind    = self::clean_kind( $kind );
			$item_id = (int) $item_id;
			if ( $kind === '' || $item_id <= 0 ) {
				return false;
			}

			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
				return false;
			}

			if ( $kind === 'track' && class_exists( 'AQ\\DistroKid' ) ) {
				DistroKid::mark_unpublished_for_track( $item_id );
			}

			self::ensure_table();
			$t   = Data::t( self::TABLE );
			$row = Data::one(
				"SELECT id, meta_json FROM {$t} WHERE kind = %s AND item_id = %d LIMIT 1",
				[ $kind, $item_id ]
			);
			if ( ! $row ) {
				return false;
			}

			$now  = Data::now();
			$meta = Data::dec( (string) ( $row['meta_json'] ?? '' ) );
			if ( ! is_array( $meta ) ) {
				$meta = [];
			}
			$meta['unpublished_reason'] = self::clip_text( (string) $reason, 64 );
			$meta['unpublished_at']     = $now;

			$ok = $wpdb->update(
				$t,
				[
					'status'    => self::STATUS_UNPUBLISHED,
					'meta_json' => self::encode_json( $meta ),
					'updated'   => $now,
				],
				[ 'id' => (int) $row['id'] ]
			);
			return false !== $ok;
		} catch ( \Throwable $e ) {
			error_log( 'AQ AutoPublishOutbox::mark_unpublished error: ' . $e->getMessage() );
			return false;
		}
	}

	/** Fetch a single outbox row by (kind, item_id), or null. */
	public static function get( $kind, $item_id ) {
		$kind    = self::clean_kind( $kind );
		$item_id = (int) $item_id;
		if ( $kind === '' || $item_id <= 0 ) {
			return null;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		self::ensure_table();
		return Data::one(
			'SELECT * FROM ' . Data::t( self::TABLE ) . ' WHERE kind = %s AND item_id = %d LIMIT 1',
			[ $kind, $item_id ]
		);
	}

	/**
	 * Observer called by Data::update() after a studio table row changes status.
	 *
	 * Captures every studio publish (`status => 'published'`) and unpublish/tombstone/demotion
	 * (`status => 'removed' | 'deleted'`, or `'draft'` when `$where['status'] === 'published'`)
	 * without modifying individual studio publish flows, charges, or DB triggers.
	 *
	 * Never throws and never alters the caller's return value.
	 */
	public static function on_data_update( $table_key, array $data, array $where, $affected ) {
		try {
			if ( ! isset( self::STUDIO_TABLES[ $table_key ] ) ) {
				return;
			}
			if ( ! isset( $data['status'] ) || ! isset( $where['id'] ) ) {
				return;
			}
			$id = (int) $where['id'];
			if ( $id <= 0 ) {
				return;
			}
			$cfg    = self::STUDIO_TABLES[ $table_key ];
			$kind   = $cfg['kind'];
			$status = (string) $data['status'];

			// Unpublish / takedown / tombstone / integrity demotion.
			if ( in_array( $status, [ 'removed', 'deleted' ], true ) ) {
				self::mark_unpublished( $kind, $id, $status === 'deleted' ? 'deleted' : 'removed' );
				return;
			}
			if ( $status === 'draft' && (string) ( $where['status'] ?? '' ) === 'published' && (int) $affected > 0 ) {
				self::mark_unpublished( $kind, $id, 'demoted' );
				return;
			}

			if ( $status !== 'published' ) {
				return;
			}

			// For notebooks, require an actual row flip (affected > 0) from pending -> published
			// inside Notebook::author_confirm(); a refused DB trigger or no-op must never enqueue.
			if ( $table_key === 'aq_notebooks' ) {
				if ( (int) $affected <= 0 || (string) ( $where['status'] ?? '' ) !== 'pending' ) {
					return;
				}
			}

			$row = Data::one( 'SELECT * FROM ' . Data::t( $table_key ) . ' WHERE id = %d LIMIT 1', [ $id ] );
			if ( ! $row || (string) ( $row['status'] ?? '' ) !== 'published' ) {
				return;
			}

			$ai_generated = array_key_exists( 'ai_generated', $row )
				? ( (int) $row['ai_generated'] === 1 )
				: ( (int) $cfg['default_ai'] === 1 );

			$creator_id = (int) ( $row['author_id'] ?? 0 );
			if ( $creator_id <= 0 ) {
				return;
			}

			$ai_model = trim( (string) ( $row['ai_model'] ?? '' ) );
			if ( $ai_generated && $ai_model === '' && ! empty( $row['engine'] ) ) {
				$ai_model = trim( (string) $row['engine'] );
			}
			if ( $ai_generated && $ai_model === '' ) {
				$ai_model = $cfg['studio'];
			}

			$meta = [
				'ai_generated' => $ai_generated,
				'studio'       => $cfg['studio'],
				'ai_model'     => $ai_model,
				'public_url'   => self::studio_public_url( $kind, $row ),
				'title'        => (string) ( $row['title'] ?? '' ),
				'slug'         => (string) ( $row['slug'] ?? '' ),
				'caption'      => (string) ( $row['summary'] ?? $row['abstract'] ?? '' ),
			];
			if ( ! empty( $row['kind'] ) ) {
				$meta['subkind'] = (string) $row['kind'];
			}
			if ( ! empty( $row['language'] ) ) {
				$meta['language'] = (string) $row['language'];
			} elseif ( ! empty( $row['lang'] ) ) {
				$meta['lang'] = (string) $row['lang'];
			}
			if ( ! empty( $row['autopublish_opt_out'] ) ) {
				$meta['autopublish_opt_out'] = true;
			}

			self::record( $kind, $id, $creator_id, $meta );
		} catch ( \Throwable $e ) {
			error_log( 'AQ AutoPublishOutbox::on_data_update error: ' . $e->getMessage() );
		}
	}

	/**
	 * Record a Lyric Video Producer publish (`POST /aq/v1/studio/lyric-video/publish`) into the outbox.
	 * Uses an explicit positive `item_id`/`track_id` when supplied, or a deterministic 31-bit positive
	 * ID derived from the rendered video bytes / title so repeated publishes stay idempotent.
	 */
	public static function record_lyric_video( $req, array $response_data = [] ) {
		try {
			$ai_param     = is_object( $req ) && method_exists( $req, 'get_param' ) ? $req->get_param( 'ai_generated' ) : null;
			$ai_generated = null === $ai_param ? true : self::is_truthy_flag( $ai_param );
			$skip         = is_object( $req ) && method_exists( $req, 'get_param' )
				? ( $req->get_param( 'skip_autopublish' ) ?? $req->get_param( 'autopublish_opt_out' ) )
				: null;
			if ( null !== $skip && self::is_truthy_flag( $skip ) ) {
				return false;
			}

			$title = trim( (string) ( $response_data['title'] ?? ( is_object( $req ) && method_exists( $req, 'get_param' ) ? $req->get_param( 'title' ) : '' ) ) );
			if ( $title === '' ) {
				return false;
			}

			$item_id = 0;
			if ( is_object( $req ) && method_exists( $req, 'get_param' ) ) {
				$raw_id = $req->get_param( 'item_id' );
				if ( null === $raw_id || (int) $raw_id <= 0 ) {
					$raw_id = $req->get_param( 'track_id' );
				}
				$item_id = max( 0, (int) $raw_id );
			}

			$video_sha = self::lyric_video_fingerprint( $req, $title );
			if ( $item_id <= 0 ) {
				$num     = (int) hexdec( substr( $video_sha, 0, 8 ) ) & 0x7FFFFFFF;
				$item_id = $num > 0 ? $num : 1;
			}

			$creator_id = 0;
			if ( function_exists( 'get_current_user_id' ) ) {
				$creator_id = (int) get_current_user_id();
			}
			if ( $creator_id <= 0 && is_object( $req ) && method_exists( $req, 'get_param' ) ) {
				$creator_id = max( 0, (int) $req->get_param( 'creator_id' ) );
			}
			if ( $creator_id <= 0 ) {
				$creator_id = 1;
			}

			$ai_model = is_object( $req ) && method_exists( $req, 'get_param' )
				? trim( (string) $req->get_param( 'ai_model' ) )
				: '';
			if ( $ai_model === '' ) {
				$ai_model = 'lyric-video-producer';
			}

			$caption = is_object( $req ) && method_exists( $req, 'get_param' )
				? trim( (string) $req->get_param( 'caption' ) )
				: '';

			$platforms = [];
			if ( isset( $response_data['results'] ) && is_array( $response_data['results'] ) ) {
				$platforms = array_keys( $response_data['results'] );
			}

			$public_url = self::public_url( '/studio/lyric-video/' );
			if ( is_object( $req ) && method_exists( $req, 'get_param' ) ) {
				$custom_url = trim( (string) $req->get_param( 'public_url' ) );
				if ( $custom_url !== '' ) {
					$public_url = $custom_url;
				}
			}

			return self::record(
				'lyric_video',
				$item_id,
				$creator_id,
				[
					'ai_generated' => $ai_generated,
					'studio'       => 'lyric_video',
					'ai_model'     => $ai_model,
					'public_url'   => $public_url,
					'title'        => $title,
					'caption'      => $caption,
					'platforms'    => $platforms,
					'video_sha256' => $video_sha,
				]
			);
		} catch ( \Throwable $e ) {
			error_log( 'AQ AutoPublishOutbox::record_lyric_video error: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * `rest_post_dispatch` hook:
	 *  1. Records Lyric Video Producer publishes (`POST /aq/v1/studio/lyric-video/publish`).
	 *  2. Persists optional `ai_generated` / `ai_model` on Notebook import/save routes.
	 *  3. Marks outbox rows `unpublished` on studio delete endpoints as a belt-and-suspenders guard.
	 */
	public static function on_rest_post_dispatch( $response, $server, $request ) {
		try {
			if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || ! method_exists( $request, 'get_method' ) ) {
				return $response;
			}
			if ( strtoupper( (string) $request->get_method() ) !== 'POST' ) {
				return $response;
			}
			$status = is_object( $response ) && method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 200;
			if ( $status < 200 || $status >= 300 ) {
				return $response;
			}
			$route = (string) $request->get_route();
			$data  = is_object( $response ) && method_exists( $response, 'get_data' ) ? $response->get_data() : null;

			// 1. Lyric Video Producer official publish.
			if ( $route === '/aq/v1/studio/lyric-video/publish' && is_array( $data ) && ! empty( $data['ok'] ) ) {
				self::record_lyric_video( $request, $data );
				return $response;
			}

			// 2. Notebook import / save: persist optional ai_generated & ai_model flags without touching ipynb.
			if ( ( $route === '/aq/v1/studio/kernels' || preg_match( '#^/aq/v1/studio/notebooks/(\d+)/save$#', $route, $nm ) ) && is_array( $data ) ) {
				$nb_id = isset( $nm[1] ) ? (int) $nm[1] : (int) ( $data['id'] ?? 0 );
				if ( $nb_id > 0 && method_exists( $request, 'get_param' ) ) {
					$ai_param = $request->get_param( 'ai_generated' );
					$ai_model = trim( (string) ( $request->get_param( 'ai_model' ) ?? '' ) );
					if ( null !== $ai_param || $ai_model !== '' ) {
						$flag = null !== $ai_param ? self::is_truthy_flag( $ai_param ) : true;
						self::set_ai_metadata( 'notebook', $nb_id, $flag, $ai_model );
						$data['ai_generated'] = $flag;
						if ( $ai_model !== '' ) {
							$data['ai_model'] = $ai_model;
						}
						if ( method_exists( $response, 'set_data' ) ) {
							$response->set_data( $data );
						}
					}
				}
				return $response;
			}

			// 3. Studio delete endpoints (covers hard-delete studios even if query filter is bypassed).
			$delete_routes = [
				'#^/aq/v1/music/tracks/(\d+)/delete$#'      => 'track',
				'#^/aq/v1/films/(\d+)/delete$#'             => 'film',
				'#^/aq/v1/animations/(\d+)/delete$#'        => 'animation',
				'#^/aq/v1/illustrations/(\d+)/delete$#'     => 'illustration',
				'#^/aq/v1/library/documents/(\d+)/delete$#' => 'book',
				'#^/aq/v1/studio/notebooks/(\d+)/delete$#'  => 'notebook',
				'#^/aq/v1/threads/(\d+)/delete$#'           => 'discussion',
			];
			foreach ( $delete_routes as $pat => $kind ) {
				if ( preg_match( $pat, $route, $dm ) ) {
					self::mark_unpublished( $kind, (int) $dm[1], 'removed' );
					break;
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'AQ AutoPublishOutbox::on_rest_post_dispatch error: ' . $e->getMessage() );
		}
		return $response;
	}

	/**
	 * `query` filter hook: captures hard-deletes (`$wpdb->delete` on studio tables such as
	 * Film::remove, Illustration::remove, Library::purge_doc, Notebook::purge_work) so their
	 * outbox rows are marked `unpublished` even outside REST requests (e.g. Account::purge or CLI).
	 */
	public static function on_wpdb_query( $sql ) {
		if ( self::$in_query_hook || ! is_string( $sql ) || stripos( $sql, 'DELETE' ) === false ) {
			return $sql;
		}
		try {
			if ( preg_match( '/^\s*DELETE\s+FROM\s+`?([A-Za-z0-9_]+)`?\s+WHERE\s+`?id`?\s*=\s*\'?(\d+)\'?\s*;?\s*$/i', $sql, $m ) ) {
				$table = $m[1];
				$id    = (int) $m[2];
				if ( $id > 0 ) {
					foreach ( self::STUDIO_TABLES as $table_key => $cfg ) {
						if ( Data::t( $table_key ) === $table ) {
							self::$in_query_hook = true;
							try {
								self::mark_unpublished( $cfg['kind'], $id, 'removed' );
							} finally {
								self::$in_query_hook = false;
							}
							break;
						}
					}
				}
			}
		} catch ( \Throwable $e ) {
			self::$in_query_hook = false;
			error_log( 'AQ AutoPublishOutbox::on_wpdb_query error: ' . $e->getMessage() );
		}
		return $sql;
	}

	// ── Internal helpers ───────────────────────────────────────────────────────

	private static function studio_public_url( $kind, array $row ) {
		$id   = (int) ( $row['id'] ?? 0 );
		$slug = trim( (string) ( $row['slug'] ?? '' ) );
		switch ( $kind ) {
			case 'track':
				return self::public_url( '/listen/' . $id . '/' );
			case 'film':
				return self::public_url( '/film/' . $id . '/' );
			case 'animation':
				return self::public_url( '/animations/' . $id . '/' );
			case 'illustration':
				return self::public_url( '/illustration/' . $id . '/' );
			case 'book':
				return self::public_url( '/read/' . $id . '/' );
			case 'notebook':
				return self::public_url( '/nb/' . $id . '/' . ( $slug !== '' ? rawurlencode( $slug ) . '/' : '' ) );
			case 'discussion':
				return self::public_url( '/discussions/?thread=' . $id );
			default:
				return self::public_url( '/' );
		}
	}

	private static function lyric_video_fingerprint( $req, $title ) {
		if ( is_object( $req ) && method_exists( $req, 'get_file_params' ) ) {
			$files = (array) $req->get_file_params();
			$tmp   = (string) ( $files['video']['tmp_name'] ?? '' );
			if ( $tmp !== '' && is_readable( $tmp ) ) {
				$h = @hash_file( 'sha256', $tmp );
				if ( is_string( $h ) && $h !== '' ) {
					return $h;
				}
			}
		}
		if ( is_object( $req ) && method_exists( $req, 'get_param' ) ) {
			$b64 = trim( (string) ( $req->get_param( 'video_base64' ) ?? '' ) );
			if ( $b64 !== '' ) {
				return hash( 'sha256', $b64 );
			}
		}
		return hash( 'sha256', 'lyric_video:' . $title );
	}

	/** Whether this item or content kind is opted out of social auto-publish. */
	public static function is_opted_out( $kind, array $meta = [] ) {
		if ( self::is_truthy_flag( $meta['autopublish_opt_out'] ?? false ) || self::is_truthy_flag( $meta['skip_autopublish'] ?? false ) ) {
			return true;
		}
		$kind = self::clean_kind( $kind );
		if ( $kind === '' ) {
			return true;
		}
		$disabled = self::opt_out_kinds();
		return in_array( $kind, $disabled, true );
	}

	/** @return string[] */
	public static function opt_out_kinds() {
		$raw = function_exists( 'get_option' ) ? get_option( self::OPT_OUT_KINDS_OPTION, [] ) : [];
		if ( is_string( $raw ) && $raw !== '' ) {
			$raw = preg_split( '/[\s,]+/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $k ) {
			$ck = self::clean_kind( $k );
			if ( $ck !== '' ) {
				$out[] = $ck;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** POST /admin/autopublish/opt-out — admin-only per-type opt-out list. */
	public static function rest_admin_opt_out( $req ) {
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return Rest::err( 'forbidden', 'Admin browser session required (API tokens are not permitted).', 403 );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Administrator privileges required.', 403 );
		}
		$raw = $req ? Rest::p( $req, 'kinds', [] ) : [];
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,]+/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return Rest::err( 'invalid_kinds', 'Parameter "kinds" must be an array of content kinds.', 400 );
		}
		$kinds = [];
		foreach ( $raw as $k ) {
			$ck = self::clean_kind( $k );
			if ( $ck !== '' ) {
				$kinds[] = $ck;
			}
		}
		$kinds = array_values( array_unique( $kinds ) );
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPT_OUT_KINDS_OPTION, $kinds, false );
		}
		return [
			'ok'    => true,
			'kinds' => $kinds,
		];
	}

	/** Record a newly published discussion thread. */
	public static function record_discussion( $thread_id, $author_id, array $row = [], $skip = false ) {
		if ( $skip ) {
			return false;
		}
		$thread_id = (int) $thread_id;
		$author_id = (int) $author_id;
		if ( $thread_id <= 0 || $author_id <= 0 ) {
			return false;
		}
		if ( empty( $row ) ) {
			$row = Data::one( 'SELECT * FROM ' . Data::t( 'aq_threads' ) . ' WHERE id = %d LIMIT 1', [ $thread_id ] );
		}
		if ( ! is_array( $row ) ) {
			return false;
		}
		$status = strtolower( (string) ( $row['status'] ?? 'publish' ) );
		if ( $status !== '' && $status !== 'publish' && $status !== 'published' ) {
			return false;
		}
		$raw_body = (string) ( $row['body'] ?? '' );
		$body     = trim( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $raw_body ) : strip_tags( $raw_body ) );
		return self::record(
			'discussion',
			$thread_id,
			$author_id,
			[
				'ai_generated' => false,
				'studio'       => 'discussions',
				'public_url'   => self::studio_public_url( 'discussion', $row ),
				'title'        => (string) ( $row['title'] ?? '' ),
				'caption'      => $body,
				'lang'         => (string) ( $row['lang'] ?? 'en' ),
				'language'     => (string) ( $row['lang'] ?? 'en' ),
			]
		);
	}

	private static function table_for_kind( $kind ) {
		foreach ( self::STUDIO_TABLES as $table_key => $cfg ) {
			if ( $cfg['kind'] === $kind ) {
				return $table_key;
			}
		}
		return '';
	}

	private static function maybe_force_fail( $op ) {
		if ( is_callable( self::$force_fail ) ) {
			if ( call_user_func( self::$force_fail, $op ) ) {
				throw new \RuntimeException( 'Forced outbox failure (' . $op . ')' );
			}
			return;
		}
		if ( self::$force_fail ) {
			throw new \RuntimeException( 'Forced outbox failure (' . $op . ')' );
		}
	}

	private static function clean_kind( $kind ) {
		$k = strtolower( preg_replace( '/[^a-z0-9_]/i', '', (string) $kind ) );
		return in_array( $k, self::KINDS, true ) ? $k : '';
	}

	private static function clip_text( $text, $max ) {
		$s = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $text ) : trim( strip_tags( (string) $text ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, $max );
		}
		return substr( $s, 0, $max );
	}

	private static function clip_textarea( $text, $max ) {
		$s = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( (string) $text ) : trim( strip_tags( (string) $text ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, $max );
		}
		return substr( $s, 0, $max );
	}

	private static function clean_path( $path ) {
		$p = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $path ) );
		if ( $p === '' ) {
			return '';
		}
		return substr( $p, 0, 600 );
	}

	private static function clean_mime( $mime ) {
		$m = strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9.+\/-]/', '', (string) $mime ) ) );
		if ( $m === '' || strpos( $m, '/' ) === false ) {
			return '';
		}
		return substr( $m, 0, 120 );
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
