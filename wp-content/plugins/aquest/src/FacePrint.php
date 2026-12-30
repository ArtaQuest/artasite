<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Facial fingerprint storage, similar-profile search, opt-out lifecycle,
 * stale-avatar invalidation, account-purge cleanup, and admin duplicate-signal
 * review API (issue #370).
 *
 * Privacy contract:
 *   - Stores ONLY the 128-d unit-normalized embedding of the member's already-public
 *     profile avatar (packed as 512 bytes of little-endian IEEE 754 float32s).
 *   - NEVER stores government ID photos or selfie embeddings.
 *   - NEVER exposes raw embedding vectors via any public, user, or admin endpoint,
 *     and withholds aq_face_prints from /db, /schema, and /offline exports.
 *   - Respects opt-out immediately by deleting the stored row and setting
 *     aq_face_print_opt_out = 1.
 */
final class FacePrint {

	const TABLE         = 'aq_face_prints';
	const TABLE_VERSION = '1';
	const VER_OPTION    = 'aq_face_prints_table_version';

	const META_OPT_OUT = 'aq_face_print_opt_out';

	const AVATAR_META_KEYS = [
		'aq_avatar_url',
		'aq_typology_pic',
		'aq_season',
		'aq_birthday',
		'_aq_birthday',
	];

	const DIM                     = 128;
	const BYTES                   = 512; // 128 * 4 bytes (little-endian float32)
	const MODEL_MAX_LEN           = 64;
	const DEFAULT_LIMIT           = 12;
	const MAX_LIMIT               = 30;
	const DUP_THRESHOLD           = 0.363; // OpenCV SFace cosine similarity threshold
	const DUP_LIMIT               = 50;
	const DUP_MAX_LIMIT           = 200;
	const DUP_MAX_SCAN            = 500;   // bounds O(N^2) pairwise scan in admin_duplicates()
	const MAX_SCAN_ROWS           = 5000;
	const THROTTLE_LIMIT          = 30;
	const THROTTLE_WINDOW         = 3600;
	const SIMILAR_THROTTLE_LIMIT  = 60;
	const SIMILAR_THROTTLE_WINDOW = 60;

	/** @var bool whether ensure_table() has already verified the table in this request */
	private static $table_ready = false;

	/** @var int|null optional test seam overriding DUP_MAX_SCAN */
	public static $dup_max_scan = null;

	/** Register avatar-change invalidation, user-deletion cleanup, and DB-explorer privacy filters. */
	public static function hooks() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'updated_user_meta', [ self::class, 'on_avatar_meta_change' ], 10, 4 );
			add_action( 'added_user_meta', [ self::class, 'on_avatar_meta_change' ], 10, 4 );
			add_action( 'deleted_user_meta', [ self::class, 'on_avatar_meta_change' ], 10, 4 );
			add_action( 'deleted_user', [ self::class, 'purge_user' ], 10, 1 );
		}
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'rest_pre_dispatch', [ self::class, 'block_public_table_read' ], 10, 3 );
			add_filter( 'rest_post_dispatch', [ self::class, 'hide_from_public_catalogs' ], 20, 3 );
		}
	}

	/** Reset per-request state (used by unit tests). */
	public static function reset_cache() {
		self::$table_ready  = false;
		self::$dup_max_scan = null;
	}

	/** Self-install the aq_face_prints table (portable across MySQL and SQLite). */
	public static function ensure_table() {
		if ( self::$table_ready ) {
			return;
		}
		if ( function_exists( 'get_option' ) && get_option( self::VER_OPTION ) === self::TABLE_VERSION ) {
			self::$table_ready = true;
			return;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return;
		}
		$table   = Data::t( self::TABLE );
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? (string) $wpdb->get_charset_collate() : '';
		$sql     = "CREATE TABLE {$table} (
			user_id BIGINT UNSIGNED NOT NULL,
			embedding VARBINARY(512) NOT NULL,
			model VARCHAR(64) NOT NULL DEFAULT '',
			avatar TEXT NOT NULL,
			updated DATETIME NOT NULL,
			PRIMARY KEY  (user_id),
			KEY updated (updated)
		) {$charset};";

		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( function_exists( 'dbDelta' ) ) {
			dbDelta( $sql );
		} else {
			$wpdb->query( $sql );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::VER_OPTION, self::TABLE_VERSION, true );
		}
		self::$table_ready = true;
	}

	/** Batch-prime WP user and usermeta object caches for a list of candidate user IDs. */
	private static function prime_user_caches( array $user_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static function ( $id ) {
			return $id > 0;
		} ) ) );
		if ( empty( $ids ) ) {
			return;
		}
		if ( function_exists( 'cache_users' ) ) {
			cache_users( $ids );
		}
		if ( function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'user', $ids );
		}
	}

	/** True when $uid is an existing, non-suspended human member (excludes bots and deleted accounts). */
	public static function is_person( $uid, $user = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return false;
		}
		if ( class_exists( '\\AQ\\Arta' ) && method_exists( '\\AQ\\Arta', 'is_arta' ) && Arta::is_arta( $uid ) ) {
			return false;
		}
		$is_bot = get_user_meta( $uid, '_aq_is_bot', true );
		if ( ! empty( $is_bot ) && '0' !== (string) $is_bot ) {
			return false;
		}
		$u = is_object( $user ) ? $user : get_userdata( $uid );
		if ( ! $u ) {
			return false;
		}
		if ( self::is_suspended( $uid, $u ) ) {
			return false;
		}
		return true;
	}

	/** True when the account is marked suspended. */
	public static function is_suspended( $uid, $user = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return true;
		}
		foreach ( [ 'aq_suspended', '_aq_suspended' ] as $mk ) {
			$v = get_user_meta( $uid, $mk, true );
			if ( ! empty( $v ) && '0' !== (string) $v && 'false' !== strtolower( (string) $v ) ) {
				return true;
			}
		}
		if ( is_object( $user ) && isset( $user->user_status ) && (int) $user->user_status !== 0 ) {
			return true;
		}
		return false;
	}

	/** True when the member has opted out of facial fingerprinting. */
	public static function is_opted_out( $uid ) {
		$v = get_user_meta( (int) $uid, self::META_OPT_OUT, true );
		return ! empty( $v ) && '0' !== (string) $v;
	}

	/** Canonical current avatar URL for $uid (96px, matching GET /me and GET /profile). */
	public static function current_avatar( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! class_exists( '\\AQ\\Verify' ) || ! method_exists( '\\AQ\\Verify', 'avatar_url' ) ) {
			return '';
		}
		return trim( (string) Verify::avatar_url( $uid, 96 ) );
	}

	/**
	 * Validate a raw embedding array (exact length 128, all finite int/float, non-zero L2 norm)
	 * and return a unit-normalized float[128], or null if invalid.
	 */
	public static function normalize_embedding( $raw ) {
		if ( ! is_array( $raw ) || count( $raw ) !== self::DIM ) {
			return null;
		}
		$vals   = [];
		$sum_sq = 0.0;
		for ( $i = 0; $i < self::DIM; $i++ ) {
			if ( ! array_key_exists( $i, $raw ) ) {
				return null;
			}
			$v = $raw[ $i ];
			if ( ! is_int( $v ) && ! is_float( $v ) ) {
				return null;
			}
			$f = (float) $v;
			if ( ! is_finite( $f ) ) {
				return null;
			}
			$vals[]  = $f;
			$sum_sq += $f * $f;
		}
		$norm = sqrt( $sum_sq );
		if ( ! is_finite( $norm ) || $norm <= 1e-12 ) {
			return null;
		}
		$unit = [];
		for ( $i = 0; $i < self::DIM; $i++ ) {
			$u = $vals[ $i ] / $norm;
			if ( ! is_finite( $u ) ) {
				return null;
			}
			$unit[] = $u;
		}
		return $unit;
	}

	/** Pack a 128-element float vector into 512 bytes of little-endian IEEE 754 float32s. */
	public static function pack_embedding( array $vec ) {
		if ( count( $vec ) !== self::DIM ) {
			return '';
		}
		$bin = pack( 'g*', ...$vec );
		return ( is_string( $bin ) && strlen( $bin ) === self::BYTES ) ? $bin : '';
	}

	/** Unpack stored embedding (512-byte little-endian float32 blob, or legacy JSON array) -> float[128]|null. */
	public static function unpack_embedding( $raw ) {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		if ( strlen( $raw ) === self::BYTES ) {
			$u = unpack( 'g*', $raw );
			if ( ! is_array( $u ) || count( $u ) !== self::DIM ) {
				return null;
			}
			$vec = array_values( $u );
			for ( $i = 0; $i < self::DIM; $i++ ) {
				if ( ! is_finite( (float) $vec[ $i ] ) ) {
					return null;
				}
			}
			return $vec;
		}
		if ( '' !== $raw && '[' === $raw[0] ) {
			$decoded = json_decode( $raw, true );
			return self::normalize_embedding( $decoded );
		}
		return null;
	}

	/** Cosine similarity between two 128-d vectors, clamped to [-1.0, 1.0]. */
	public static function cosine_similarity( array $a, array $b ) {
		if ( count( $a ) !== self::DIM || count( $b ) !== self::DIM ) {
			return 0.0;
		}
		$dot = 0.0;
		$na  = 0.0;
		$nb  = 0.0;
		for ( $i = 0; $i < self::DIM; $i++ ) {
			$av   = (float) $a[ $i ];
			$bv   = (float) $b[ $i ];
			$dot += $av * $bv;
			$na  += $av * $av;
			$nb  += $bv * $bv;
		}
		if ( $na <= 0.0 || $nb <= 0.0 ) {
			return 0.0;
		}
		$sim = $dot / sqrt( $na * $nb );
		if ( ! is_finite( $sim ) ) {
			return 0.0;
		}
		if ( $sim > 1.0 ) {
			return 1.0;
		}
		if ( $sim < -1.0 ) {
			return -1.0;
		}
		return $sim;
	}

	/** Read happy_score and happy_status (delegates to HappyScore::for_user when loaded; standalone fallback matches #364). */
	private static function happy_for_user( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return [ 'happy_score' => null, 'happy_status' => 'unscored' ];
		}
		if ( class_exists( '\\AQ\\HappyScore' ) && method_exists( '\\AQ\\HappyScore', 'for_user' ) ) {
			return HappyScore::for_user( $uid );
		}
		$status = (string) get_user_meta( $uid, 'aq_happy_status', true );
		if ( 'opted_out' === $status ) {
			return [ 'happy_score' => null, 'happy_status' => 'opted_out' ];
		}
		if ( 'scored' === $status || 'no_face' === $status ) {
			$stored_avatar  = trim( (string) get_user_meta( $uid, 'aq_happy_avatar', true ) );
			$current_avatar = self::current_avatar( $uid );
			if ( '' === $stored_avatar || '' === $current_avatar || ! hash_equals( $current_avatar, $stored_avatar ) ) {
				return [ 'happy_score' => null, 'happy_status' => 'unscored' ];
			}
			if ( 'no_face' === $status ) {
				return [ 'happy_score' => null, 'happy_status' => 'no_face' ];
			}
			$raw = get_user_meta( $uid, 'aq_happy_score', true );
			if ( '' !== $raw && null !== $raw && false !== $raw && is_numeric( $raw ) ) {
				$val = (float) $raw;
				if ( is_finite( $val ) && $val > 0.0 && $val < 100.0 ) {
					$score = round( $val, 4 );
					if ( is_finite( $score ) && $score > 0.0 && $score < 100.0 ) {
						return [ 'happy_score' => $score, 'happy_status' => 'scored' ];
					}
				}
			}
		}
		return [ 'happy_score' => null, 'happy_status' => 'unscored' ];
	}

	/** Delete a member's stored fingerprint row (quietly if the table does not exist yet). */
	private static function delete_row( $uid ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return;
		}
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$wpdb->delete( Data::t( self::TABLE ), [ 'user_id' => (int) $uid ] );
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	/**
	 * POST /wp-json/aq/v1/profile/face-print (auth: user)
	 *
	 * Accepts either:
	 *   - { opt_out: true|false }
	 *   - { embedding: number[128], model: string, avatar: string }
	 */
	public static function update( $req ) {
		$uid = Rest::uid();
		if ( ! $uid ) {
			return Rest::err( 'unauthorized', 'Sign in required.', 401 );
		}
		if ( Rest::throttle( 'face_print', self::THROTTLE_LIMIT, self::THROTTLE_WINDOW ) ) {
			return Rest::err( 'rate_limited', 'Too many requests. Please try again later.', 429 );
		}
		if ( ! self::is_person( $uid ) ) {
			return Rest::err( 'not_person', 'Only active member accounts can store a facial fingerprint.', 400 );
		}

		self::ensure_table();

		$opt_out = $req->get_param( 'opt_out' );
		if ( null !== $opt_out ) {
			if ( ! is_bool( $opt_out ) ) {
				return Rest::err( 'bad_opt_out', 'opt_out must be a boolean.', 400 );
			}
			if ( $opt_out ) {
				self::delete_row( $uid );
				update_user_meta( $uid, self::META_OPT_OUT, '1' );
				return [
					'ok'      => true,
					'opt_out' => true,
				];
			}
			delete_user_meta( $uid, self::META_OPT_OUT );
			return [
				'ok'      => true,
				'opt_out' => false,
			];
		}

		if ( self::is_opted_out( $uid ) ) {
			return Rest::err( 'opted_out', 'Opt back in before saving a facial fingerprint.', 409 );
		}

		$unit = self::normalize_embedding( $req->get_param( 'embedding' ) );
		if ( null === $unit ) {
			return Rest::err( 'bad_embedding', 'embedding must be an array of 128 finite numbers with non-zero norm.', 400 );
		}

		$model_raw = $req->get_param( 'model' );
		if ( ! is_string( $model_raw ) ) {
			return Rest::err( 'bad_model', 'model must be a short safe identifier string.', 400 );
		}
		$model = trim( $model_raw );
		if ( '' === $model || strlen( $model ) > self::MODEL_MAX_LEN || ! preg_match( '/^[A-Za-z0-9._+:\/-]{1,64}$/', $model ) ) {
			return Rest::err( 'bad_model', 'model must be 1-64 safe identifier characters.', 400 );
		}

		$avatar_raw = $req->get_param( 'avatar' );
		if ( ! is_string( $avatar_raw ) ) {
			return Rest::err( 'avatar_mismatch', 'avatar must match your current profile avatar URL.', 400 );
		}
		$avatar         = trim( $avatar_raw );
		$current_avatar = self::current_avatar( $uid );
		if ( '' === $avatar || '' === $current_avatar || ! hash_equals( $current_avatar, $avatar ) ) {
			return Rest::err( 'avatar_mismatch', 'avatar does not match your current profile avatar URL.', 400 );
		}

		$packed = self::pack_embedding( $unit );
		if ( '' === $packed ) {
			return Rest::err( 'bad_embedding', 'Could not encode facial fingerprint.', 400 );
		}

		$updated = gmdate( 'Y-m-d H:i:s', Data::now() );
		Data::upsert( self::TABLE, [ 'user_id' => $uid ], [
			'embedding' => $packed,
			'model'     => $model,
			'avatar'    => $avatar,
			'updated'   => $updated,
		] );

		return [
			'ok'      => true,
			'model'   => $model,
			'avatar'  => $avatar,
			'updated' => $updated,
			'opt_out' => false,
		];
	}

	/**
	 * DELETE /wp-json/aq/v1/profile/face-print (auth: user)
	 *
	 * Deletes caller's stored embedding and sets aq_face_print_opt_out = 1.
	 */
	public static function delete( $req ) {
		$uid = Rest::uid();
		if ( ! $uid ) {
			return Rest::err( 'unauthorized', 'Sign in required.', 401 );
		}
		if ( Rest::throttle( 'face_print', self::THROTTLE_LIMIT, self::THROTTLE_WINDOW ) ) {
			return Rest::err( 'rate_limited', 'Too many requests. Please try again later.', 429 );
		}
		self::ensure_table();
		self::delete_row( $uid );
		update_user_meta( $uid, self::META_OPT_OUT, '1' );
		return [
			'ok'      => true,
			'opt_out' => true,
		];
	}

	/**
	 * GET /wp-json/aq/v1/profile/similar?slug=<slug>&limit=12 (auth: public)
	 *
	 * Default limit 12, max 30. Returns { items: [...], status: 'ok'|'unavailable' }.
	 * Rate-limited via Rest::throttle and batch-primes user/usermeta caches to avoid N+1 DB DoS.
	 * Never returns raw embeddings.
	 */
	public static function similar( $req ) {
		if ( Rest::throttle( 'face_similar', self::SIMILAR_THROTTLE_LIMIT, self::SIMILAR_THROTTLE_WINDOW ) ) {
			return Rest::err( 'rate_limited', 'Too many requests. Please try again later.', 429 );
		}
		self::ensure_table();
		$slug = trim( (string) ( $req ? $req->get_param( 'slug' ) : '' ) );
		if ( '' === $slug ) {
			return [ 'items' => [], 'status' => 'unavailable' ];
		}

		$raw_limit = $req ? $req->get_param( 'limit' ) : null;
		$limit     = ( null === $raw_limit || '' === $raw_limit )
			? self::DEFAULT_LIMIT
			: (int) $raw_limit;
		if ( $limit < 1 ) {
			$limit = self::DEFAULT_LIMIT;
		}
		if ( $limit > self::MAX_LIMIT ) {
			$limit = self::MAX_LIMIT;
		}

		$target_user = function_exists( 'get_user_by' ) ? get_user_by( 'slug', $slug ) : false;
		if ( ! is_object( $target_user ) && function_exists( 'get_user_by' ) ) {
			$target_user = get_user_by( 'login', $slug );
		}
		if ( ! is_object( $target_user ) || empty( $target_user->ID ) ) {
			return [ 'items' => [], 'status' => 'unavailable' ];
		}
		$target_uid = (int) $target_user->ID;
		if ( ! self::is_person( $target_uid, $target_user ) || self::is_opted_out( $target_uid ) ) {
			return [ 'items' => [], 'status' => 'unavailable' ];
		}

		$target_row = Data::one(
			'SELECT user_id, embedding, avatar FROM ' . Data::t( self::TABLE ) . ' WHERE user_id = %d',
			[ $target_uid ]
		);
		if ( ! is_array( $target_row ) ) {
			return [ 'items' => [], 'status' => 'unavailable' ];
		}

		$target_current = self::current_avatar( $target_uid );
		$target_stored  = trim( (string) ( $target_row['avatar'] ?? '' ) );
		if ( '' === $target_current || '' === $target_stored || ! hash_equals( $target_current, $target_stored ) ) {
			return [ 'items' => [], 'status' => 'unavailable' ];
		}

		$target_vec = self::unpack_embedding( $target_row['embedding'] ?? '' );
		if ( null === $target_vec ) {
			return [ 'items' => [], 'status' => 'unavailable' ];
		}

		$rows = Data::all(
			'SELECT user_id, embedding, avatar FROM ' . Data::t( self::TABLE )
			. ' WHERE user_id != %d ORDER BY user_id ASC LIMIT %d',
			[ $target_uid, self::MAX_SCAN_ROWS ]
		);

		$cand_ids = [];
		foreach ( $rows as $r ) {
			$cid = (int) ( $r['user_id'] ?? 0 );
			if ( $cid > 0 && $cid !== $target_uid ) {
				$cand_ids[] = $cid;
			}
		}
		self::prime_user_caches( $cand_ids );

		$scored = [];
		foreach ( $rows as $r ) {
			$cid = (int) ( $r['user_id'] ?? 0 );
			if ( $cid <= 0 || $cid === $target_uid ) {
				continue;
			}
			$u = get_userdata( $cid );
			if ( ! $u || ! self::is_person( $cid, $u ) || self::is_opted_out( $cid ) ) {
				continue;
			}
			$cand_current = self::current_avatar( $cid );
			$cand_stored  = trim( (string) ( $r['avatar'] ?? '' ) );
			if ( '' === $cand_current || '' === $cand_stored || ! hash_equals( $cand_current, $cand_stored ) ) {
				continue;
			}
			$cand_vec = self::unpack_embedding( $r['embedding'] ?? '' );
			if ( null === $cand_vec ) {
				continue;
			}
			$sim      = self::cosine_similarity( $target_vec, $cand_vec );
			$scored[] = [
				'id'         => $cid,
				'user'       => $u,
				'avatar'     => $cand_current,
				'similarity' => round( $sim, 6 ),
			];
		}

		usort( $scored, static function ( $a, $b ) {
			if ( $b['similarity'] !== $a['similarity'] ) {
				return $b['similarity'] <=> $a['similarity'];
			}
			return $a['id'] <=> $b['id'];
		} );

		$items = [];
		foreach ( array_slice( $scored, 0, $limit ) as $entry ) {
			$cid     = $entry['id'];
			$u       = $entry['user'];
			$happy   = self::happy_for_user( $cid );
			$items[] = [
				'id'           => $cid,
				'name'         => (string) $u->display_name,
				'slug'         => (string) $u->user_nicename,
				'avatar'       => $entry['avatar'],
				'happy_score'  => $happy['happy_score'],
				'happy_status' => $happy['happy_status'],
				'similarity'   => $entry['similarity'],
			];
		}

		return [
			'items'  => $items,
			'status' => 'ok',
		];
	}

	/**
	 * GET /wp-json/aq/v1/admin/face-duplicates?threshold=0.363 (auth: admin)
	 *
	 * Moderator review signal listing member pairs whose current profile avatars
	 * exceed the cosine similarity threshold. Bounded to DUP_MAX_SCAN rows to prevent
	 * O(N^2) PHP execution timeouts; returns `scanned` and `truncated` metadata.
	 * Advisory only — never auto-bans. Never returns raw embeddings.
	 */
	public static function admin_duplicates( $req ) {
		$via_token = class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token();
		if ( $via_token || ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Administrator access required.', 403 );
		}

		$raw_thresh = $req ? $req->get_param( 'threshold' ) : null;
		if ( null === $raw_thresh || '' === $raw_thresh ) {
			$threshold = self::DUP_THRESHOLD;
		} else {
			if ( ! is_numeric( $raw_thresh ) ) {
				return Rest::err( 'bad_threshold', 'threshold must be a number in (0, 1].', 400 );
			}
			$threshold = (float) $raw_thresh;
			if ( ! is_finite( $threshold ) || $threshold <= 0.0 || $threshold > 1.0 ) {
				return Rest::err( 'bad_threshold', 'threshold must be a number in (0, 1].', 400 );
			}
		}

		$raw_limit = $req ? $req->get_param( 'limit' ) : null;
		$limit     = ( null === $raw_limit || '' === $raw_limit )
			? self::DUP_LIMIT
			: (int) $raw_limit;
		if ( $limit < 1 ) {
			$limit = self::DUP_LIMIT;
		}
		if ( $limit > self::DUP_MAX_LIMIT ) {
			$limit = self::DUP_MAX_LIMIT;
		}

		$cap = ( null !== self::$dup_max_scan && (int) self::$dup_max_scan > 0 )
			? (int) self::$dup_max_scan
			: self::DUP_MAX_SCAN;

		self::ensure_table();
		$rows = Data::all(
			'SELECT user_id, embedding, avatar FROM ' . Data::t( self::TABLE )
			. ' ORDER BY user_id ASC LIMIT %d',
			[ $cap + 1 ]
		);

		$truncated = count( $rows ) > $cap;
		if ( $truncated ) {
			$rows = array_slice( $rows, 0, $cap );
		}

		$cand_ids = [];
		foreach ( $rows as $r ) {
			$uid = (int) ( $r['user_id'] ?? 0 );
			if ( $uid > 0 ) {
				$cand_ids[] = $uid;
			}
		}
		self::prime_user_caches( $cand_ids );

		$valid = [];
		foreach ( $rows as $r ) {
			$uid = (int) ( $r['user_id'] ?? 0 );
			if ( $uid <= 0 ) {
				continue;
			}
			$u = get_userdata( $uid );
			if ( ! $u || ! self::is_person( $uid, $u ) || self::is_opted_out( $uid ) ) {
				continue;
			}
			$current = self::current_avatar( $uid );
			$stored  = trim( (string) ( $r['avatar'] ?? '' ) );
			if ( '' === $current || '' === $stored || ! hash_equals( $current, $stored ) ) {
				continue;
			}
			$vec = self::unpack_embedding( $r['embedding'] ?? '' );
			if ( null === $vec ) {
				continue;
			}
			$valid[] = [
				'id'     => $uid,
				'name'   => (string) $u->display_name,
				'slug'   => (string) $u->user_nicename,
				'avatar' => $current,
				'vec'    => $vec,
			];
		}

		$pairs = [];
		$count = count( $valid );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$sim = self::cosine_similarity( $valid[ $i ]['vec'], $valid[ $j ]['vec'] );
				if ( $sim >= $threshold ) {
					$pairs[] = [
						'user_a'     => [
							'id'     => $valid[ $i ]['id'],
							'name'   => $valid[ $i ]['name'],
							'slug'   => $valid[ $i ]['slug'],
							'avatar' => $valid[ $i ]['avatar'],
						],
						'user_b'     => [
							'id'     => $valid[ $j ]['id'],
							'name'   => $valid[ $j ]['name'],
							'slug'   => $valid[ $j ]['slug'],
							'avatar' => $valid[ $j ]['avatar'],
						],
						'similarity' => round( $sim, 6 ),
					];
				}
			}
		}

		usort( $pairs, static function ( $a, $b ) {
			if ( $b['similarity'] !== $a['similarity'] ) {
				return $b['similarity'] <=> $a['similarity'];
			}
			if ( $a['user_a']['id'] !== $b['user_a']['id'] ) {
				return $a['user_a']['id'] <=> $b['user_a']['id'];
			}
			return $a['user_b']['id'] <=> $b['user_b']['id'];
		} );

		return [
			'threshold' => $threshold,
			'scanned'   => $count,
			'truncated' => $truncated,
			'pairs'     => array_slice( $pairs, 0, $limit ),
		];
	}

	/**
	 * Invalidate a member's stored fingerprint when their avatar changes or is cleared.
	 * Preserves aq_face_print_opt_out so changing a photo never opts a member back in.
	 */
	public static function invalidate_user( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return;
		}
		self::delete_row( $uid );
	}

	/** WordPress usermeta hook: delete stored fingerprint whenever avatar-affecting user meta changes. */
	public static function on_avatar_meta_change( $meta_id, $object_id, $meta_key, $meta_value = null ) {
		if ( in_array( (string) $meta_key, self::AVATAR_META_KEYS, true ) ) {
			self::invalidate_user( (int) $object_id );
		}
	}

	/** Remove the aq_face_prints row and all aq_face_print_* user meta on account deletion/purge. */
	public static function purge_user( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return;
		}
		self::delete_row( $uid );
		delete_user_meta( $uid, self::META_OPT_OUT );
		$all = get_user_meta( $uid );
		if ( is_array( $all ) ) {
			foreach ( array_keys( $all ) as $key ) {
				if ( 0 === strpos( (string) $key, 'aq_face_print_' ) ) {
					delete_user_meta( $uid, (string) $key );
				}
			}
		}
	}

	// ── Public DB / offline export privacy guards ────────────────────────────

	/** True when a table identifier refers to aq_face_prints (with or without $wpdb->prefix). */
	private static function is_face_print_table( $name ) {
		$s = strtolower( trim( (string) $name ) );
		if ( '' === $s ) {
			return false;
		}
		if ( self::TABLE === $s ) {
			return true;
		}
		$suffix = '_' . self::TABLE;
		return strlen( $s ) >= strlen( $suffix ) && substr( $s, -strlen( $suffix ) ) === $suffix;
	}

	/** Block direct reads of aq_face_prints through /aq/v1/db or /aq/v1/offline/db/{table}. */
	public static function block_public_table_read( $result, $server, $request ) {
		if ( null !== $result || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $result;
		}
		$route  = (string) $request->get_route();
		$prefix = '/' . trim( class_exists( '\\AQ\\Rest' ) ? Rest::NS : 'aq/v1', '/' ) . '/';
		if ( 0 !== strpos( $route, $prefix ) ) {
			return $result;
		}
		$sub = substr( $route, strlen( $prefix ) );
		if ( 'db' === $sub && method_exists( $request, 'get_param' ) ) {
			if ( self::is_face_print_table( $request->get_param( 'table' ) ) ) {
				return Rest::err( 'bad_table', 'Unknown table', 404 );
			}
		} elseif ( 0 === strpos( $sub, 'offline/db/' ) ) {
			$tbl = substr( $sub, strlen( 'offline/db/' ) );
			if ( self::is_face_print_table( $tbl ) ) {
				return Rest::err( 'bad_table', 'Unknown table', 404 );
			}
		}
		return $result;
	}

	/** Hide aq_face_prints from /aq/v1/db, /aq/v1/schema, and /aq/v1/offline/manifest catalogs. */
	public static function hide_from_public_catalogs( $response, $server, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $response;
		}
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) {
			return $response;
		}
		$route  = (string) $request->get_route();
		$prefix = '/' . trim( class_exists( '\\AQ\\Rest' ) ? Rest::NS : 'aq/v1', '/' ) . '/';
		if ( 0 !== strpos( $route, $prefix ) ) {
			return $response;
		}
		$sub = substr( $route, strlen( $prefix ) );
		if ( ! in_array( $sub, [ 'db', 'schema', 'offline/manifest' ], true ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['tables'] ) || ! is_array( $data['tables'] ) ) {
			return $response;
		}
		$filtered = array_values( array_filter( $data['tables'], static function ( $entry ) {
			if ( ! is_array( $entry ) ) {
				return true;
			}
			$name = (string) ( $entry['name'] ?? ( $entry['table'] ?? '' ) );
			return ! self::is_face_print_table( $name );
		} ) );
		if ( count( $filtered ) !== count( $data['tables'] ) ) {
			$data['tables'] = $filtered;
			$response->set_data( $data );
		}
		return $response;
	}
}
