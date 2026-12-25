<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Unified AI auto-publish outbox (#353).
 *
 * Whenever AI-generated content becomes public in any ArtaQuest studio (ArtaSound, ArtaFilm,
 * ArtaMotion, ArtaIllustration, ArtaPublishing, Notebook Studio, Lyric Video Producer), the
 * studio records one idempotent outbox entry in `aq_autopublish_outbox` for the downstream
 * distribution queue (#354).
 *
 * Invariants:
 *   - Non-AI content (`ai_generated` false/0) is NEVER enqueued.
 *   - UNIQUE KEY on (`kind`, `item_id`) guarantees repeated publishes, metadata edits, or
 *     re-saves never create duplicate rows.
 *   - Unpublishing, deleting, or demoting an item marks its outbox row `unpublished` so the
 *     distribution queue skips it.
 *   - Outbox failures are caught and logged — they NEVER break the user's publish flow.
 *   - Zero external platform calls live here.
 */
final class AutoPublishOutbox {

	const TABLE              = 'aq_autopublish_outbox';
	const TABLE_VERSION      = '1';
	const VERSION_OPTION     = 'aq_autopublish_outbox_version';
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
	];

	/** Test seam: when true (or callable throwing/returning true), simulates an outbox DB failure. */
	public static $force_fail = false;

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
	 * @param array  $meta       Must include truthy `ai_generated`; optional `studio`, `ai_model`, `public_url`, `title`, etc.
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

			// Non-AI content must never be enqueued.
			if ( ! array_key_exists( 'ai_generated', $meta ) || ! self::is_truthy_flag( $meta['ai_generated'] ) ) {
				return false;
			}

			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
				return false;
			}

			self::ensure_table();

			$studio     = self::clip_text( (string) ( $meta['studio'] ?? $kind ), 48 );
			$ai_model   = self::clip_text( (string) ( $meta['ai_model'] ?? '' ), 120 );
			$public_url = self::clean_url( (string) ( $meta['public_url'] ?? '' ) );
			$now        = Data::now();

			$payload = [
				'ai_generated' => true,
				'studio'       => $studio,
				'ai_model'     => $ai_model,
			];
			foreach ( [ 'title', 'slug', 'subkind', 'caption' ] as $k ) {
				if ( isset( $meta[ $k ] ) && (string) $meta[ $k ] !== '' ) {
					$payload[ $k ] = self::clip_text( (string) $meta[ $k ], 500 );
				}
			}
			if ( isset( $meta['platforms'] ) && is_array( $meta['platforms'] ) ) {
				$payload['platforms'] = array_values( array_unique( array_filter( array_map( 'strval', $meta['platforms'] ) ) ) );
			}
			if ( isset( $meta['video_sha256'] ) && is_string( $meta['video_sha256'] ) && $meta['video_sha256'] !== '' ) {
				$payload['video_sha256'] = substr( preg_replace( '/[^a-f0-9]/i', '', $meta['video_sha256'] ), 0, 64 );
			}

			$meta_json = self::encode_json( $payload );
			$t         = Data::t( self::TABLE );
			$existing  = Data::one(
				"SELECT id, status, created FROM {$t} WHERE kind = %s AND item_id = %d LIMIT 1",
				[ $kind, $item_id ]
			);

			if ( $existing ) {
				$upd = [
					'creator_id'   => $creator_id,
					'ai_generated' => 1,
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
				return false !== $ok;
			}

			$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			$ok   = $wpdb->insert(
				$t,
				[
					'kind'         => $kind,
					'item_id'      => $item_id,
					'creator_id'   => $creator_id,
					'ai_generated' => 1,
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
					return true;
				}
				error_log( sprintf( 'AQ AutoPublishOutbox::record insert failed for %s:%d', $kind, $item_id ) );
				return false;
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

	// ── Internal helpers ───────────────────────────────────────────────────────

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
