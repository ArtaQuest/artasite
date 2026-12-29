<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Profile-picture Happy Score storage, REST endpoints, stale-score invalidation,
 * account-purge cleanup, and REST payload enrichment (issue #364).
 *
 * Privacy contract:
 *   - Stores ONLY the continuous float score strictly in (0, 100) (4 decimal places),
 *     status ("scored"|"no_face"|"unscored"|"opted_out"), short model id string,
 *     avatar URL the score was computed from, and unix timestamp.
 *   - NEVER stores face crops, bounding boxes, landmarks, embeddings, or biometric templates.
 *   - The server NEVER runs face detection or expression classification; scoring happens client-side.
 */
final class HappyScore {

	const TABLE          = 'aq_happy_scores';
	const TABLE_VERSION  = '2';
	const VER_OPTION     = 'aq_happy_scores_table_version';
	const SCORE_DECIMALS = 4;

	const STATUS_SCORED    = 'scored';
	const STATUS_NO_FACE   = 'no_face';
	const STATUS_UNSCORED  = 'unscored';
	const STATUS_OPTED_OUT = 'opted_out';

	const META_SCORE   = 'aq_happy_score';
	const META_STATUS  = 'aq_happy_status';
	const META_MODEL   = 'aq_happy_model';
	const META_AVATAR  = 'aq_happy_avatar';
	const META_UPDATED = 'aq_happy_updated';

	const DEFAULT_LIMIT   = 50;
	const MAX_LIMIT       = 100;
	const THROTTLE_LIMIT  = 30;
	const THROTTLE_WINDOW = 3600;
	const MODEL_MAX_LEN   = 80;

	/** @var array<int,array{happy_score:float|null,happy_status:string}> per-request memo by uid */
	private static $user_cache = [];

	/** @var array<string,int> per-request memo from slug to uid (0 = miss) */
	private static $slug_cache = [];

	/** @var bool whether ensure_table() has already verified the table in this request */
	private static $table_ready = false;

	/** Register REST enrichment, avatar-change invalidation, and user-deletion hooks. */
	public static function hooks() {
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'rest_post_dispatch', [ self::class, 'enrich_rest_response' ], 21, 3 );
		}
		if ( function_exists( 'add_action' ) ) {
			add_action( 'updated_user_meta', [ self::class, 'on_avatar_meta_change' ], 10, 4 );
			add_action( 'added_user_meta', [ self::class, 'on_avatar_meta_change' ], 10, 4 );
			add_action( 'deleted_user_meta', [ self::class, 'on_avatar_meta_change' ], 10, 4 );
			add_action( 'deleted_user', [ self::class, 'purge_user' ], 10, 1 );
		}
	}

	/** Reset per-request caches (used by unit tests and after writes). */
	public static function reset_cache( $uid = 0 ) {
		$uid = (int) $uid;
		if ( $uid > 0 ) {
			unset( self::$user_cache[ $uid ] );
			return;
		}
		self::$user_cache  = [];
		self::$slug_cache  = [];
		self::$table_ready = false;
	}

	/**
	 * Validate and normalize a continuous float score strictly in (0, 100) to 4 decimal places.
	 * Returns float in [0.0001, 99.9999] or null if invalid / out of range.
	 */
	public static function normalize_score( $raw ) {
		if ( ! is_int( $raw ) && ! is_float( $raw ) ) {
			return null;
		}
		$val = (float) $raw;
		if ( ! is_finite( $val ) || $val <= 0.0 || $val >= 100.0 ) {
			return null;
		}
		$rounded = round( $val, self::SCORE_DECIMALS );
		if ( ! is_finite( $rounded ) || $rounded <= 0.0 || $rounded >= 100.0 ) {
			return null;
		}
		return $rounded;
	}

	/** Format a validated float score as a fixed 4-decimal dot-separated string (never scientific notation). */
	public static function format_score( $score ) {
		return number_format( (float) $score, self::SCORE_DECIMALS, '.', '' );
	}

	/** Self-install the indexed aq_happy_scores table (portable across MySQL and SQLite). */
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
			score DECIMAL(6,4) NOT NULL DEFAULT 0.0000,
			status VARCHAR(16) NOT NULL DEFAULT 'unscored',
			updated INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (user_id),
			KEY score_user (score, user_id),
			KEY status_score_user (status, score, user_id)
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

	/** True when $uid is an existing human member (excludes bots, system accounts, and deleted users). */
	public static function is_person( $uid ) {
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
		return (bool) get_userdata( $uid );
	}

	/** Canonical current avatar URL for $uid (96px, matching GET /me). */
	public static function current_avatar( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! class_exists( '\\AQ\\Verify' ) || ! method_exists( '\\AQ\\Verify', 'avatar_url' ) ) {
			return '';
		}
		return trim( (string) Verify::avatar_url( $uid, 96 ) );
	}

	/** True when $avatar matches the member's current 96px or 320px avatar URL. */
	public static function avatar_matches( $uid, $avatar ) {
		$uid    = (int) $uid;
		$avatar = trim( (string) $avatar );
		if ( $uid <= 0 || '' === $avatar ) {
			return false;
		}
		$cur96 = self::current_avatar( $uid );
		if ( '' !== $cur96 && hash_equals( $cur96, $avatar ) ) {
			return true;
		}
		if ( class_exists( '\\AQ\\Verify' ) && method_exists( '\\AQ\\Verify', 'avatar_url' ) ) {
			$cur320 = trim( (string) Verify::avatar_url( $uid, 320 ) );
			if ( '' !== $cur320 && hash_equals( $cur320, $avatar ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve public { happy_score, happy_status } for $uid.
	 *
	 * - Non-person / bot / deleted users -> { happy_score: null, happy_status: 'unscored' }.
	 * - Opted-out users -> { happy_score: null, happy_status: 'opted_out' }.
	 * - Stale avatar (stored happy_avatar != current avatar) -> { happy_score: null, happy_status: 'unscored' }.
	 * - Scored users -> { happy_score: float in (0, 100) (4 decimals), happy_status: 'scored' }.
	 * - No-face users -> { happy_score: null, happy_status: 'no_face' }.
	 */
	public static function for_user( $uid, $viewer_id = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return [ 'happy_score' => null, 'happy_status' => self::STATUS_UNSCORED ];
		}
		if ( isset( self::$user_cache[ $uid ] ) ) {
			return self::$user_cache[ $uid ];
		}
		if ( ! self::is_person( $uid ) ) {
			return self::$user_cache[ $uid ] = [ 'happy_score' => null, 'happy_status' => self::STATUS_UNSCORED ];
		}
		$status = (string) get_user_meta( $uid, self::META_STATUS, true );
		if ( self::STATUS_OPTED_OUT === $status ) {
			return self::$user_cache[ $uid ] = [ 'happy_score' => null, 'happy_status' => self::STATUS_OPTED_OUT ];
		}
		if ( self::STATUS_SCORED === $status || self::STATUS_NO_FACE === $status ) {
			$stored_avatar = trim( (string) get_user_meta( $uid, self::META_AVATAR, true ) );
			if ( '' === $stored_avatar || ! self::avatar_matches( $uid, $stored_avatar ) ) {
				return self::$user_cache[ $uid ] = [ 'happy_score' => null, 'happy_status' => self::STATUS_UNSCORED ];
			}
			if ( self::STATUS_NO_FACE === $status ) {
				return self::$user_cache[ $uid ] = [ 'happy_score' => null, 'happy_status' => self::STATUS_NO_FACE ];
			}
			$raw = get_user_meta( $uid, self::META_SCORE, true );
			if ( '' === $raw || null === $raw || false === $raw || ! is_numeric( $raw ) ) {
				return self::$user_cache[ $uid ] = [ 'happy_score' => null, 'happy_status' => self::STATUS_UNSCORED ];
			}
			$score = self::normalize_score( (float) $raw );
			if ( null === $score ) {
				return self::$user_cache[ $uid ] = [ 'happy_score' => null, 'happy_status' => self::STATUS_UNSCORED ];
			}
			return self::$user_cache[ $uid ] = [ 'happy_score' => $score, 'happy_status' => self::STATUS_SCORED ];
		}
		return self::$user_cache[ $uid ] = [ 'happy_score' => null, 'happy_status' => self::STATUS_UNSCORED ];
	}

	/**
	 * POST /wp-json/aq/v1/profile/happy (auth: user)
	 *
	 * Accepts either:
	 *   - { opt_out: true|false }
	 *   - { score: float strictly in (0, 100) (4 decimals)|null, status: "scored"|"no_face", model: string, avatar: string }
	 */
	public static function update( $req ) {
		$uid = Rest::uid();
		if ( ! $uid ) {
			return Rest::err( 'unauthorized', 'Sign in required.', 401 );
		}
		if ( Rest::throttle( 'happy_score', self::THROTTLE_LIMIT, self::THROTTLE_WINDOW ) ) {
			return Rest::err( 'rate_limited', 'Too many requests. Please try again later.', 429 );
		}
		if ( ! self::is_person( $uid ) ) {
			return Rest::err( 'not_person', 'Only member accounts can store a happy score.', 400 );
		}

		self::ensure_table();
		$now = Data::now();

		$opt_out = $req->get_param( 'opt_out' );
		if ( null !== $opt_out ) {
			if ( ! is_bool( $opt_out ) ) {
				return Rest::err( 'bad_opt_out', 'opt_out must be a boolean.', 400 );
			}
			if ( $opt_out ) {
				delete_user_meta( $uid, self::META_SCORE );
				delete_user_meta( $uid, self::META_MODEL );
				delete_user_meta( $uid, self::META_AVATAR );
				update_user_meta( $uid, self::META_STATUS, self::STATUS_OPTED_OUT );
				update_user_meta( $uid, self::META_UPDATED, $now );
				Data::upsert( self::TABLE, [ 'user_id' => $uid ], [
					'score'   => '0.0000',
					'status'  => self::STATUS_OPTED_OUT,
					'updated' => $now,
				] );
				self::reset_cache( $uid );
				return [
					'ok'           => true,
					'happy_score'  => null,
					'happy_status' => self::STATUS_OPTED_OUT,
					'opt_out'      => true,
				];
			}
			// opt_out === false: opt back in. If currently opted out, reset to unscored.
			if ( self::STATUS_OPTED_OUT === (string) get_user_meta( $uid, self::META_STATUS, true ) ) {
				delete_user_meta( $uid, self::META_SCORE );
				delete_user_meta( $uid, self::META_MODEL );
				delete_user_meta( $uid, self::META_AVATAR );
				update_user_meta( $uid, self::META_STATUS, self::STATUS_UNSCORED );
				update_user_meta( $uid, self::META_UPDATED, $now );
				Data::upsert( self::TABLE, [ 'user_id' => $uid ], [
					'score'   => '0.0000',
					'status'  => self::STATUS_UNSCORED,
					'updated' => $now,
				] );
			}
			self::reset_cache( $uid );
			$state = self::for_user( $uid );
			return [
				'ok'           => true,
				'happy_score'  => $state['happy_score'],
				'happy_status' => $state['happy_status'],
				'opt_out'      => false,
			];
		}

		// Refuse score writes while the member is opted out.
		if ( self::STATUS_OPTED_OUT === (string) get_user_meta( $uid, self::META_STATUS, true ) ) {
			return Rest::err( 'opted_out', 'Opt back in before saving a happy score.', 409 );
		}

		$status = $req->get_param( 'status' );
		if ( ! is_string( $status ) || ! in_array( $status, [ self::STATUS_SCORED, self::STATUS_NO_FACE ], true ) ) {
			return Rest::err( 'bad_status', 'status must be "scored" or "no_face".', 400 );
		}

		$score_raw = $req->get_param( 'score' );
		$score     = null;
		if ( self::STATUS_SCORED === $status ) {
			$score = self::normalize_score( $score_raw );
			if ( null === $score ) {
				return Rest::err( 'bad_score', 'score must be a finite number strictly between 0 and 100 (0.0001 to 99.9999) when status is "scored".', 400 );
			}
		} else {
			if ( null !== $score_raw ) {
				return Rest::err( 'bad_score', 'score must be null when status is "no_face".', 400 );
			}
		}

		$model_raw = $req->get_param( 'model' );
		if ( ! is_string( $model_raw ) ) {
			return Rest::err( 'bad_model', 'model must be a short model identifier string.', 400 );
		}
		$model = trim( $model_raw );
		if ( '' === $model || strlen( $model ) > self::MODEL_MAX_LEN || ! preg_match( '/^[A-Za-z0-9._+:\/-]{1,80}$/', $model ) ) {
			return Rest::err( 'bad_model', 'model must be 1-80 safe identifier characters.', 400 );
		}

		$avatar_raw = $req->get_param( 'avatar' );
		if ( ! is_string( $avatar_raw ) ) {
			return Rest::err( 'avatar_mismatch', 'avatar must be a URL string matching your current avatar.', 400 );
		}
		$avatar           = trim( $avatar_raw );
		$canonical_avatar = self::current_avatar( $uid );
		if ( '' === $canonical_avatar || ! self::avatar_matches( $uid, $avatar ) ) {
			return Rest::err( 'avatar_mismatch', 'avatar does not match your current profile avatar URL.', 400 );
		}

		$score_str = null !== $score ? self::format_score( $score ) : '0.0000';
		if ( self::STATUS_SCORED === $status ) {
			update_user_meta( $uid, self::META_SCORE, $score_str );
		} else {
			delete_user_meta( $uid, self::META_SCORE );
		}
		update_user_meta( $uid, self::META_STATUS, $status );
		update_user_meta( $uid, self::META_MODEL, $model );
		update_user_meta( $uid, self::META_AVATAR, $canonical_avatar );
		update_user_meta( $uid, self::META_UPDATED, $now );

		Data::upsert( self::TABLE, [ 'user_id' => $uid ], [
			'score'   => $score_str,
			'status'  => $status,
			'updated' => $now,
		] );

		self::reset_cache( $uid );
		return [
			'ok'            => true,
			'happy_score'   => $score,
			'happy_status'  => $status,
			'happy_model'   => $model,
			'happy_avatar'  => $canonical_avatar,
			'happy_updated' => $now,
		];
	}

	/**
	 * GET /wp-json/aq/v1/happy/leaderboard?limit=50 (auth: public)
	 *
	 * Returns { items: [ { rank, id, name, slug, avatar, happy_score, happy_status } ] }
	 * ordered by full float happy_score DESC, user_id ASC. Default limit 50, max 100.
	 * Includes only existing person users with status "scored", not opted out, with contiguous ranks.
	 */
	public static function leaderboard( $req ) {
		self::ensure_table();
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

		// Over-fetch so skipped deleted/bot/stale rows still allow filling up to $limit contiguous ranks.
		$fetch = min( 500, $limit + 50 );
		$rows  = Data::all(
			'SELECT user_id, score, status, updated FROM ' . Data::t( self::TABLE )
			. " WHERE status = 'scored' AND score > 0 AND score < 100 ORDER BY score DESC, user_id ASC LIMIT %d",
			[ $fetch ]
		);

		$items = [];
		foreach ( $rows as $r ) {
			$uid = (int) $r['user_id'];
			$u   = get_userdata( $uid );
			if ( ! $u || ! self::is_person( $uid ) ) {
				continue;
			}
			$state = self::for_user( $uid );
			if ( self::STATUS_SCORED !== $state['happy_status'] || null === $state['happy_score'] ) {
				continue;
			}
			$items[] = [
				'rank'         => count( $items ) + 1,
				'id'           => $uid,
				'name'         => (string) $u->display_name,
				'slug'         => (string) $u->user_nicename,
				'avatar'       => Verify::avatar_url( $uid, 96 ),
				'happy_score'  => $state['happy_score'],
				'happy_status' => $state['happy_status'],
			];
			if ( count( $items ) >= $limit ) {
				break;
			}
		}

		return [ 'items' => $items ];
	}

	/**
	 * Mark a member's stored happy score stale when their avatar changes.
	 * Preserves opted_out so changing a photo never silently opts a member back in.
	 */
	public static function mark_stale( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return;
		}
		$status = (string) get_user_meta( $uid, self::META_STATUS, true );
		delete_user_meta( $uid, self::META_SCORE );
		delete_user_meta( $uid, self::META_AVATAR );

		if ( self::STATUS_OPTED_OUT === $status ) {
			self::reset_cache( $uid );
			return;
		}

		$now = Data::now();
		update_user_meta( $uid, self::META_STATUS, self::STATUS_UNSCORED );
		update_user_meta( $uid, self::META_UPDATED, $now );

		self::ensure_table();
		Data::upsert( self::TABLE, [ 'user_id' => $uid ], [
			'score'   => '0.0000',
			'status'  => self::STATUS_UNSCORED,
			'updated' => $now,
		] );
		self::reset_cache( $uid );
	}

	/** WordPress usermeta hook: mark score stale whenever aq_avatar_url or aq_typology_pic changes. */
	public static function on_avatar_meta_change( $meta_id, $object_id, $meta_key, $meta_value = null ) {
		if ( 'aq_avatar_url' === $meta_key || 'aq_typology_pic' === $meta_key ) {
			self::mark_stale( (int) $object_id );
		}
	}

	/** Remove all happy-score user meta and indexed table row on account deletion/purge. */
	public static function purge_user( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return;
		}
		foreach ( [ self::META_SCORE, self::META_STATUS, self::META_MODEL, self::META_AVATAR, self::META_UPDATED ] as $key ) {
			delete_user_meta( $uid, $key );
		}
		global $wpdb;
		if ( is_object( $wpdb ) ) {
			$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			$wpdb->delete( Data::t( self::TABLE ), [ 'user_id' => $uid ] );
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}
		}
		self::reset_cache( $uid );
	}

	// ── REST payload enrichment ──────────────────────────────────────────────

	/** Resolve a user id by explicit id (when $by_id is true) or by slug. */
	private static function resolve_uid( array $card, $by_id = true ) {
		if ( $by_id && isset( $card['id'] ) && (int) $card['id'] > 0 ) {
			return (int) $card['id'];
		}
		$slug = isset( $card['slug'] ) ? trim( (string) $card['slug'] ) : '';
		if ( '' === $slug ) {
			return 0;
		}
		$key = strtolower( $slug );
		if ( array_key_exists( $key, self::$slug_cache ) ) {
			return self::$slug_cache[ $key ];
		}
		$u = function_exists( 'get_user_by' ) ? get_user_by( 'slug', $slug ) : null;
		if ( ! is_object( $u ) && function_exists( 'get_user_by' ) ) {
			$u = get_user_by( 'login', $slug );
		}
		return self::$slug_cache[ $key ] = ( is_object( $u ) && isset( $u->ID ) ) ? (int) $u->ID : 0;
	}

	/** Attach happy_score and happy_status next to avatar on a person card. */
	public static function enrich_card( $card, $by_id = true ) {
		if ( ! is_array( $card ) || ! array_key_exists( 'avatar', $card ) ) {
			return $card;
		}
		if ( array_key_exists( 'happy_score', $card ) && array_key_exists( 'happy_status', $card ) ) {
			return $card;
		}
		if ( ! empty( $card['bot'] ) ) {
			$card['happy_score']  = null;
			$card['happy_status'] = self::STATUS_UNSCORED;
			return $card;
		}
		$uid   = self::resolve_uid( $card, $by_id );
		$state = $uid > 0 ? self::for_user( $uid ) : [ 'happy_score' => null, 'happy_status' => self::STATUS_UNSCORED ];
		$card['happy_score']  = $state['happy_score'];
		$card['happy_status'] = $state['happy_status'];
		return $card;
	}

	/** Enrich a notebook card/payload's author object. */
	private static function enrich_notebook( $nb ) {
		if ( ! is_array( $nb ) ) {
			return $nb;
		}
		if ( isset( $nb['author'] ) && is_array( $nb['author'] ) ) {
			$nb['author'] = self::enrich_card( $nb['author'], true );
		}
		return $nb;
	}

	/** Enrich a notebook comment (author object) or flat comment card (slug + avatar) and its nested replies. */
	private static function enrich_comment( $c, $depth = 0 ) {
		if ( ! is_array( $c ) ) {
			return $c;
		}
		if ( isset( $c['author'] ) && is_array( $c['author'] ) ) {
			$c['author'] = self::enrich_card( $c['author'], true );
		} elseif ( array_key_exists( 'avatar', $c ) ) {
			$c = self::enrich_card( $c, false );
		}
		if ( $depth < 3 ) {
			foreach ( [ 'replies', 'children' ] as $rk ) {
				if ( isset( $c[ $rk ] ) && is_array( $c[ $rk ] ) ) {
					$c[ $rk ] = array_map(
						static function ( $rep ) use ( $depth ) {
							return self::enrich_comment( $rep, $depth + 1 );
						},
						$c[ $rk ]
					);
				}
			}
		}
		return $c;
	}

	/** Enrich a feed post (author, attached notebook, library work authors, repost, parent). */
	private static function enrich_post( $post, $depth = 0 ) {
		if ( ! is_array( $post ) ) {
			return $post;
		}
		if ( isset( $post['author'] ) && is_array( $post['author'] ) ) {
			$post['author'] = self::enrich_card( $post['author'], true );
		}
		if ( isset( $post['nb'] ) && is_array( $post['nb'] ) ) {
			$post['nb'] = self::enrich_notebook( $post['nb'] );
		}
		if ( isset( $post['media'] ) && is_array( $post['media'] ) ) {
			foreach ( $post['media'] as $i => $m ) {
				if ( is_array( $m ) && isset( $m['work']['author'] ) && is_array( $m['work']['author'] ) ) {
					$post['media'][ $i ]['work']['author'] = self::enrich_card( $m['work']['author'], true );
				}
			}
		}
		if ( $depth < 2 ) {
			foreach ( [ 'repost', 'parent' ] as $pk ) {
				if ( isset( $post[ $pk ] ) && is_array( $post[ $pk ] ) ) {
					$post[ $pk ] = self::enrich_post( $post[ $pk ], $depth + 1 );
				}
			}
		}
		return $post;
	}

	/** Enrich a challenge object's creator and board authors. */
	private static function enrich_challenge( $ch ) {
		if ( ! is_array( $ch ) ) {
			return $ch;
		}
		if ( isset( $ch['creator'] ) && is_array( $ch['creator'] ) ) {
			$ch['creator'] = self::enrich_card( $ch['creator'], true );
		}
		if ( isset( $ch['board'] ) && is_array( $ch['board'] ) ) {
			foreach ( $ch['board'] as $i => $entry ) {
				if ( is_array( $entry ) && isset( $entry['author'] ) && is_array( $entry['author'] ) ) {
					$ch['board'][ $i ]['author'] = self::enrich_card( $entry['author'], true );
				}
			}
		}
		return $ch;
	}

	/** Enrich matching /aq/v1/* REST responses with happy_score and happy_status beside person avatars. */
	public static function enrich_rest_response( $response, $server, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $response;
		}
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) {
			return $response;
		}
		if ( method_exists( $response, 'get_status' ) && (int) $response->get_status() >= 400 ) {
			return $response;
		}
		$route  = (string) $request->get_route();
		$prefix = '/' . trim( class_exists( '\\AQ\\Rest' ) ? Rest::NS : 'aq/v1', '/' ) . '/';
		if ( 0 !== strpos( $route, $prefix ) ) {
			return $response;
		}
		$sub  = substr( $route, strlen( $prefix ) );
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$changed = false;

		if ( 'me' === $sub ) {
			if ( isset( $data['user'] ) && is_array( $data['user'] ) ) {
				$data['user'] = self::enrich_card( $data['user'], true );
				$me_uid       = self::resolve_uid( $data['user'], true );
				$me_status    = (string) ( $data['user']['happy_status'] ?? self::STATUS_UNSCORED );
				$me_avatar    = ( $me_uid > 0 && ( self::STATUS_SCORED === $me_status || self::STATUS_NO_FACE === $me_status ) )
					? trim( (string) get_user_meta( $me_uid, self::META_AVATAR, true ) )
					: '';
				$data['user']['happy_avatar'] = '' !== $me_avatar ? $me_avatar : null;
				$changed                      = true;
			}
		} elseif ( 'profile' === $sub || 'chat/peer' === $sub ) {
			if ( array_key_exists( 'avatar', $data ) ) {
				$data    = self::enrich_card( $data, true );
				$changed = true;
			}
		} elseif ( preg_match( '#^votes/[a-z]+/\d+$#', $sub ) ) {
			foreach ( [ 'up', 'down' ] as $vk ) {
				if ( isset( $data[ $vk ] ) && is_array( $data[ $vk ] ) ) {
					$data[ $vk ] = array_map(
						static function ( $row ) {
							return self::enrich_card( $row, false );
						},
						$data[ $vk ]
					);
					$changed = true;
				}
			}
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map(
					static function ( $row ) {
						return self::enrich_card( $row, true );
					},
					$data['items']
				);
				$changed = true;
			}
		} elseif (
			'profile/follows' === $sub
			|| 'leaderboard' === $sub
			|| 'suggest/follow' === $sub
			|| 'members' === $sub
			|| 'chat/members' === $sub
			|| preg_match( '#^courses/\d+/rankings$#', $sub )
		) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map(
					static function ( $row ) {
						return self::enrich_card( $row, true );
					},
					$data['items']
				);
				$changed = true;
			}
		} elseif ( 'feed' === $sub ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				foreach ( $data['items'] as $i => $item ) {
					if ( is_array( $item ) && isset( $item['actor'] ) && is_array( $item['actor'] ) ) {
						$data['items'][ $i ]['actor'] = self::enrich_card( $item['actor'], false );
					}
				}
				$changed = true;
			}
		} elseif ( 'threads' === $sub || preg_match( '#^threads/\d+(?:/comments)?$#', $sub ) ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map(
					static function ( $row ) {
						return self::enrich_card( $row, false );
					},
					$data['items']
				);
				$changed = true;
			}
			if ( isset( $data['thread'] ) && is_array( $data['thread'] ) ) {
				$data['thread'] = self::enrich_card( $data['thread'], false );
				$changed        = true;
			}
			if ( isset( $data['comments'] ) && is_array( $data['comments'] ) ) {
				$data['comments'] = array_map( [ self::class, 'enrich_comment' ], $data['comments'] );
				$changed          = true;
			}
			if ( isset( $data['card'] ) && is_array( $data['card'] ) ) {
				$data['card'] = self::enrich_comment( $data['card'] );
				$changed      = true;
			}
			if ( array_key_exists( 'avatar', $data ) ) {
				$data    = self::enrich_card( $data, false );
				$changed = true;
			}
		} elseif ( preg_match( '#^sections/\d+/thread$#', $sub ) || 'section/comment' === $sub ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_comment' ], $data['items'] );
				$changed       = true;
			}
			if ( isset( $data['card'] ) && is_array( $data['card'] ) ) {
				$data['card'] = self::enrich_comment( $data['card'] );
				$changed      = true;
			}
		} elseif ( 'posts' === $sub || 0 === strpos( $sub, 'posts/' ) || 'arta/replies' === $sub ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_post' ], $data['items'] );
				$changed       = true;
			} elseif ( isset( $data['author'] ) && is_array( $data['author'] ) ) {
				$data    = self::enrich_post( $data );
				$changed = true;
			}
		} elseif ( preg_match( '#^notebooks/\d+/comments$#', $sub ) ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_comment' ], $data['items'] );
				$changed       = true;
			} elseif ( isset( $data['author'] ) && is_array( $data['author'] ) ) {
				$data    = self::enrich_comment( $data );
				$changed = true;
			}
		} elseif ( 'notebooks' === $sub || 0 === strpos( $sub, 'notebooks/' ) || 'my/notebooks' === $sub || preg_match( '#^author/[^/]+/notebooks$#', $sub ) ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_notebook' ], $data['items'] );
				$changed       = true;
			} elseif ( isset( $data['author'] ) && is_array( $data['author'] ) ) {
				$data    = self::enrich_notebook( $data );
				$changed = true;
			}
		} elseif ( 'challenges' === $sub || 0 === strpos( $sub, 'challenges/' ) ) {
			if ( isset( $data['board'] ) && is_array( $data['board'] ) ) {
				$data    = self::enrich_challenge( $data );
				$changed = true;
			}
			foreach ( [ 'current', 'past', 'items' ] as $k ) {
				if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
					$data[ $k ] = array_map( [ self::class, 'enrich_challenge' ], $data[ $k ] );
					$changed    = true;
				}
			}
		} elseif ( 'search' === $sub ) {
			foreach ( [ 'notebooks', 'works' ] as $k ) {
				if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
					$data[ $k ] = array_map( [ self::class, 'enrich_notebook' ], $data[ $k ] );
					$changed    = true;
				}
			}
			if ( isset( $data['posts'] ) && is_array( $data['posts'] ) ) {
				$data['posts'] = array_map( [ self::class, 'enrich_post' ], $data['posts'] );
				$changed       = true;
			}
			if ( isset( $data['threads'] ) && is_array( $data['threads'] ) ) {
				$data['threads'] = array_map(
					static function ( $row ) {
						return self::enrich_card( $row, false );
					},
					$data['threads']
				);
				$changed = true;
			}
			foreach ( [ 'members', 'people' ] as $k ) {
				if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
					$data[ $k ] = array_map(
						static function ( $row ) {
							return self::enrich_card( $row, true );
						},
						$data[ $k ]
					);
					$changed = true;
				}
			}
		}

		if ( $changed ) {
			$response->set_data( $data );
		}
		return $response;
	}
}
