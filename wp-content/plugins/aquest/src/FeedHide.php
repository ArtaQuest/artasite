<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Admin feed-visibility controls for aq_posts (issue #335).
 *
 * Lets an administrator (manage_options, browser cookie session only — never an API token)
 * hide a post from the main feed (`GET /posts`) without deleting the post or its thread,
 * and unhide it later. Direct post links (`GET /posts/{id}`), replies, and author records
 * remain intact.
 *
 * Capability gating follows the repository convention (`! Api::via_token() && current_user_can( 'manage_options' )`)
 * rather than hardcoding a username string: `@artaceo` holds `manage_options` as the site administrator.
 */
final class FeedHide {

	/** SQL predicate for visible top-level posts on the main feed. */
	const VISIBLE_WHERE = 'parent_id = 0 AND hidden = 0';

	/** Option key + version for the non-destructive aq_posts.hidden column migration. */
	const SCHEMA_OPTION  = 'aq_feed_hide_schema';
	const SCHEMA_VERSION = '1';

	/** Scoped flag active only while dispatching GET /aq/v1/posts. */
	private static $filtering_feed = false;

	/** Wire schema migration, REST route, feed SQL filtering, and hidden-flag annotation. */
	public static function hooks() {
		if ( ! function_exists( 'add_action' ) || ! function_exists( 'add_filter' ) ) {
			return;
		}
		add_action( 'plugins_loaded', [ self::class, 'ensure_column' ], 20 );
		add_action( 'rest_api_init', [ self::class, 'register_rest' ], 100 );
		add_filter( 'rest_request_before_callbacks', [ self::class, 'before_feed_request' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'after_feed_request' ], 10, 3 );
		add_filter( 'rest_post_dispatch', [ self::class, 'annotate_hidden' ], 10, 3 );
	}

	/** Check whether `aq_posts.hidden` exists in the current database. */
	private static function has_hidden_column( $wpdb, $table ) {
		$cols = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'hidden'", ARRAY_A );
		return is_array( $cols ) && count( $cols ) > 0;
	}

	/**
	 * Non-destructively ensure `aq_posts.hidden` (DEFAULT 0) and its composite index exist.
	 * Existing rows default to 0 (visible). Compatible with both MySQL and SQLite emulation,
	 * and only caches SCHEMA_OPTION after re-verifying the `hidden` column actually exists.
	 */
	public static function ensure_column() {
		if ( function_exists( 'get_option' ) && get_option( self::SCHEMA_OPTION ) === self::SCHEMA_VERSION ) {
			return;
		}
		if ( class_exists( '\\AQ\\Notebook' ) && method_exists( '\\AQ\\Notebook', 'ensure_tables' ) ) {
			Notebook::ensure_tables();
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		$table = Data::t( 'aq_posts' );
		$has   = self::has_hidden_column( $wpdb, $table );
		if ( ! $has ) {
			$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN hidden TINYINT UNSIGNED NOT NULL DEFAULT 0" );
			$has = self::has_hidden_column( $wpdb, $table );
			if ( $has ) {
				// Standard SQL `CREATE INDEX` works on both MySQL and SQLite (unlike MySQL-only `ALTER TABLE ... ADD INDEX`).
				$wpdb->query( "CREATE INDEX feed_vis ON {$table} (parent_id, hidden, id)" );
			}
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}
		}
		if ( $has && function_exists( 'update_option' ) ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, true );
		}
	}

	/** True when the current request is a non-token administrator session. */
	public static function can_hide() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return false;
		}
		if ( Rest::uid() <= 0 ) {
			return false;
		}
		if ( class_exists( '\\AQ\\Api' ) && Api::via_token() ) {
			return false;
		}
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	/**
	 * Strict admin-only auth check returning null when allowed, or a 401/403 response.
	 *  - signed-out user           -> 401
	 *  - API token or non-admin    -> 403
	 *  - signed-in admin (session) -> null
	 */
	public static function auth_error() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || Rest::uid() <= 0 ) {
			return Rest::err( 'auth', 'Please sign in.', 401 );
		}
		if ( ( class_exists( '\\AQ\\Api' ) && Api::via_token() ) || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Admin access required.', 403 );
		}
		return null;
	}

	/** Normalise a post row's hidden flag to a strict boolean. */
	public static function is_hidden( $row ) {
		return is_array( $row ) && (int) ( $row['hidden'] ?? 0 ) === 1;
	}

	/**
	 * Parse the desired hidden state from a REST request.
	 *
	 * Accepts `{ hidden: 0 | 1 | false | true | "0" | "1" | "false" | "true" }`
	 * or `{ action: "hide" | "unhide" }` (defaulting to hide when neither is provided).
	 * Returns 0 or 1 on success, or a 400 WP_REST_Response on invalid input.
	 */
	public static function parse_hidden_param( $req ) {
		$raw = Rest::p( $req, 'hidden', null );
		if ( null === $raw ) {
			$action = sanitize_key( (string) Rest::p( $req, 'action', 'hide' ) );
			if ( 'hide' === $action ) {
				return 1;
			}
			if ( 'unhide' === $action ) {
				return 0;
			}
			return Rest::err( 'bad_input', 'Specify hidden (0 or 1) or action (hide or unhide).', 400 );
		}
		if ( is_bool( $raw ) ) {
			return $raw ? 1 : 0;
		}
		if ( is_int( $raw ) && ( 0 === $raw || 1 === $raw ) ) {
			return $raw;
		}
		if ( is_string( $raw ) ) {
			$s = strtolower( trim( $raw ) );
			if ( '1' === $s || 'true' === $s ) {
				return 1;
			}
			if ( '0' === $s || 'false' === $s ) {
				return 0;
			}
		}
		return Rest::err( 'bad_input', 'Specify hidden (0 or 1).', 400 );
	}

	/** Activate scoped SQL filtering during GET /aq/v1/posts (covers new, top, kind, calm_min, following). */
	public static function before_feed_request( $response, $handler, $request ) {
		if ( is_object( $request ) && method_exists( $request, 'get_method' ) && method_exists( $request, 'get_route' ) ) {
			$route = (string) $request->get_route();
			$feed  = '/' . trim( Rest::NS, '/' ) . '/posts';
			if ( 'GET' === strtoupper( (string) $request->get_method() ) && $route === $feed ) {
				self::ensure_column();
				self::$filtering_feed = true;
				if ( function_exists( 'add_filter' ) ) {
					add_filter( 'query', [ self::class, 'filter_feed_query' ] );
				}
			}
		}
		return $response;
	}

	/** Deactivate scoped SQL filtering as soon as GET /aq/v1/posts finishes. */
	public static function after_feed_request( $response, $handler, $request ) {
		self::stop_feed_filter();
		return $response;
	}

	/** Helper to clear the scoped feed query filter. */
	private static function stop_feed_filter() {
		if ( self::$filtering_feed ) {
			self::$filtering_feed = false;
			if ( function_exists( 'remove_filter' ) ) {
				remove_filter( 'query', [ self::class, 'filter_feed_query' ] );
			}
		}
	}

	/**
	 * Rewrite main-feed SELECT queries on aq_posts (`WHERE parent_id = 0` or Data::page()'s
	 * parenthesized `WHERE (parent_id = 0...)`) to exclude hidden rows (`parent_id = 0 AND hidden = 0`).
	 * Only checks for `hidden` inside the WHERE clause (Data::page() projects `hidden` in SELECT).
	 * Leaves direct post reads (`WHERE id = %d`) and reply queries (`WHERE parent_id = %d` where %d > 0)
	 * completely untouched.
	 */
	public static function filter_feed_query( $sql ) {
		if ( ! self::$filtering_feed || ! is_string( $sql ) ) {
			return $sql;
		}
		if ( false === stripos( $sql, 'aq_posts' ) ) {
			return $sql;
		}
		if ( ! preg_match( '/^\s*SELECT\b/i', $sql ) ) {
			return $sql;
		}
		if ( preg_match( '/\bWHERE\b[\s\S]*\bhidden\b/i', $sql ) ) {
			return $sql;
		}
		$out = preg_replace(
			'/\bWHERE\s*(\(\s*)?parent_id\s*=\s*0(?=\s|\)|$)/i',
			'WHERE $1' . self::VISIBLE_WHERE,
			$sql,
			1
		);
		return is_string( $out ) ? $out : $sql;
	}

	/**
	 * Expose `hidden: bool` on GET /posts, GET /posts/{id}, and GET /posts/{id}/replies responses
	 * via a single batched lookup, without adding any moderation/capability flags.
	 */
	public static function annotate_hidden( $response, $server, $request ) {
		self::stop_feed_filter();
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_method' ) || ! method_exists( $request, 'get_route' ) ) {
			return $response;
		}
		if ( 'GET' !== strtoupper( (string) $request->get_method() ) ) {
			return $response;
		}
		$route = (string) $request->get_route();
		$base  = '/' . trim( Rest::NS, '/' ) . '/posts';
		if ( $route !== $base && 0 !== strpos( $route, $base . '/' ) ) {
			return $response;
		}
		if ( ! ( $response instanceof \WP_REST_Response ) || 200 !== (int) $response->get_status() ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		$ids     = [];
		$collect = static function ( $item ) use ( &$ids ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
				return;
			}
			$id = (int) $item['id'];
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
			if ( isset( $item['repost'] ) && is_array( $item['repost'] ) && isset( $item['repost']['id'] ) ) {
				$rid = (int) $item['repost']['id'];
				if ( $rid > 0 ) {
					$ids[ $rid ] = $rid;
				}
			}
		};
		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			foreach ( $data['items'] as $it ) {
				$collect( $it );
			}
		} elseif ( isset( $data['id'] ) ) {
			$collect( $data );
			if ( isset( $data['parent'] ) && is_array( $data['parent'] ) ) {
				$collect( $data['parent'] );
			}
		}
		if ( ! $ids ) {
			return $response;
		}
		self::ensure_column();
		$id_list = array_values( $ids );
		$ph      = implode( ',', array_fill( 0, count( $id_list ), '%d' ) );
		$rows    = Data::all( 'SELECT id, hidden FROM ' . Data::t( 'aq_posts' ) . " WHERE id IN ({$ph})", $id_list );
		$map     = [];
		foreach ( (array) $rows as $r ) {
			$map[ (int) $r['id'] ] = ( (int) ( $r['hidden'] ?? 0 ) === 1 );
		}
		$apply = static function ( $item ) use ( $map ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
				return $item;
			}
			$id             = (int) $item['id'];
			$item['hidden'] = (bool) ( $map[ $id ] ?? false );
			if ( isset( $item['repost'] ) && is_array( $item['repost'] ) && isset( $item['repost']['id'] ) ) {
				$rid                      = (int) $item['repost']['id'];
				$item['repost']['hidden'] = (bool) ( $map[ $rid ] ?? false );
			}
			return $item;
		};
		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$data['items'] = array_map( $apply, $data['items'] );
		} elseif ( isset( $data['id'] ) ) {
			$data = $apply( $data );
			if ( isset( $data['parent'] ) && is_array( $data['parent'] ) ) {
				$data['parent'] = $apply( $data['parent'] );
			}
		}
		$response->set_data( $data );
		return $response;
	}

	/** Register POST /wp-json/aq/v1/posts/(?P<id>[0-9]+)/hide with strict admin auth. */
	public static function register_rest() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		register_rest_route(
			Rest::NS,
			'/posts/(?P<id>[0-9]+)/hide',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'post_hide' ],
				'permission_callback' => static function () {
					return self::can_hide();
				},
			],
			true
		);
	}

	/**
	 * POST posts/{id}/hide { hidden: 0|1 } (or { action: "hide"|"unhide" }).
	 *
	 * Reversibly hides or unhides a top-level post from the main feed while leaving direct post
	 * links, replies, and author records intact. Replies (`parent_id > 0`) are not listed on the
	 * main feed and are rejected with 400.
	 */
	public static function post_hide( $req ) {
		$denied = self::auth_error();
		if ( null !== $denied ) {
			return $denied;
		}
		self::ensure_column();
		$id = Rest::pint( $req, 'id', 0 );
		if ( $id <= 0 ) {
			return Rest::err( 'not_found', 'No such post', 404 );
		}
		$p = Data::one( 'SELECT * FROM ' . Data::t( 'aq_posts' ) . ' WHERE id = %d', [ $id ] );
		if ( ! $p ) {
			return Rest::err( 'not_found', 'No such post', 404 );
		}
		if ( (int) ( $p['parent_id'] ?? 0 ) > 0 ) {
			return Rest::err( 'bad_input', 'Replies cannot be hidden from the main feed.', 400 );
		}
		$hidden = self::parse_hidden_param( $req );
		if ( ! is_int( $hidden ) ) {
			return $hidden;
		}
		Data::update( 'aq_posts', [ 'hidden' => $hidden ], [ 'id' => (int) $p['id'] ] );
		$updated = Data::one( 'SELECT * FROM ' . Data::t( 'aq_posts' ) . ' WHERE id = %d', [ (int) $p['id'] ] );
		$row     = $updated ?: array_merge( $p, [ 'hidden' => $hidden ] );
		if ( class_exists( '\\AQ\\Notebook' ) && method_exists( '\\AQ\\Notebook', 'post_public' ) ) {
			$out = Notebook::post_public( (int) $p['id'] );
			if ( is_array( $out ) ) {
				$out['ok']     = true;
				$out['hidden'] = self::is_hidden( $row );
				return $out;
			}
		}
		return [
			'ok'     => true,
			'id'     => (int) $row['id'],
			'hidden' => self::is_hidden( $row ),
		];
	}
}
