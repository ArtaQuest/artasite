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
	 * Reversibly hides or unhides a post from the main feed while leaving direct post links,
	 * replies, and author records intact.
	 */
	public static function post_hide( $req ) {
		$denied = self::auth_error();
		if ( null !== $denied ) {
			return $denied;
		}
		if ( class_exists( '\\AQ\\Notebook' ) && method_exists( '\\AQ\\Notebook', 'ensure_tables' ) ) {
			Notebook::ensure_tables();
		}
		$id = Rest::pint( $req, 'id', 0 );
		if ( $id <= 0 ) {
			return Rest::err( 'not_found', 'No such post', 404 );
		}
		$p = Data::one( 'SELECT * FROM ' . Data::t( 'aq_posts' ) . ' WHERE id = %d', [ $id ] );
		if ( ! $p ) {
			return Rest::err( 'not_found', 'No such post', 404 );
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
