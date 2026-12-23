<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Live founder byline payload for /about/ (issue #275).
 *
 * Resolves the founder WordPress account at runtime by user_nicename / user_login
 * (option `aq_founder_slug`, defaulting to `artaceo`), caches a minimal public-only
 * payload in a transient, and invalidates it whenever the founder's profile or
 * avatar changes. Never exposes email, login, or any private user field.
 */
final class Founder {

	const DEFAULT_SLUG = 'artaceo';
	const SLUG_OPTION  = 'aq_founder_slug';
	const CACHE_KEY    = 'aq_founder_byline_v1';
	const CACHE_TTL    = 3600;
	const MISS_TTL     = 60;
	const AVATAR_SIZE  = 96; // 2x the 48 px byline avatar

	/** User-meta keys that affect the displayed avatar or name. */
	const META_KEYS = [
		'aq_avatar_url',
		'aq_typology_pic',
		'aq_season',
		'aq_birthday',
		'_aq_birthday',
		'aq_full_name',
		'aq_name_ltr',
		'aq_name_rtl',
	];

	/** Register REST route and cache-invalidation hooks. */
	public static function hooks() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ], 99 );
		add_action( 'profile_update', [ __CLASS__, 'on_profile_update' ], 20, 2 );
		add_action( 'added_user_meta', [ __CLASS__, 'on_meta' ], 10, 3 );
		add_action( 'updated_user_meta', [ __CLASS__, 'on_meta' ], 10, 3 );
		add_action( 'deleted_user_meta', [ __CLASS__, 'on_meta' ], 10, 3 );
		add_action( 'deleted_user', [ __CLASS__, 'on_user_deleted' ], 10, 1 );
		add_action( 'user_register', [ __CLASS__, 'on_user_registered' ], 10, 1 );
		add_action( 'update_option_' . self::SLUG_OPTION, [ __CLASS__, 'invalidate' ], 10, 0 );
		add_action( 'add_option_' . self::SLUG_OPTION, [ __CLASS__, 'invalidate' ], 10, 0 );
		add_action( 'delete_option_' . self::SLUG_OPTION, [ __CLASS__, 'invalidate' ], 10, 0 );
	}

	/** Register GET /wp-json/aq/v1/about/founder (public, read-only). */
	public static function register_route() {
		register_rest_route( 'aq/v1', '/about/founder', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'rest_get' ],
			'permission_callback' => '__return_true',
		] );
	}

	/** Configured founder slug (option `aq_founder_slug`, defaulting to `artaceo`). */
	public static function slug() {
		$raw = function_exists( 'get_option' ) ? get_option( self::SLUG_OPTION, self::DEFAULT_SLUG ) : self::DEFAULT_SLUG;
		$s   = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' !== $s && function_exists( 'sanitize_title' ) ) {
			$s = sanitize_title( $s );
		} else {
			$s = strtolower( $s );
		}
		return '' !== $s ? $s : self::DEFAULT_SLUG;
	}

	/** Resolve the founder user by user_nicename (slug) first, then user_login. */
	public static function resolve_user( $slug = null ) {
		$target = null === $slug ? self::slug() : trim( (string) $slug );
		if ( '' === $target || ! function_exists( 'get_user_by' ) ) {
			return null;
		}
		$u = get_user_by( 'slug', $target );
		if ( ! $u ) {
			$u = get_user_by( 'login', $target );
		}
		return ( is_object( $u ) && ! empty( $u->ID ) ) ? $u : null;
	}

	/** Build the uncached public-only payload (no email, login, or private fields). */
	public static function build_payload( $slug = null ) {
		$u = self::resolve_user( $slug );
		if ( ! $u ) {
			return [
				'found'    => false,
				'name'     => '',
				'name_ltr' => '',
				'name_rtl' => '',
				'avatar'   => '',
				'url'      => '',
			];
		}
		$uid      = (int) $u->ID;
		$nicename = trim( (string) ( $u->user_nicename ?? '' ) );
		$display  = trim( (string) ( $u->display_name ?? '' ) );
		$name     = '' !== $display ? $display : $nicename;
		$names    = class_exists( '\\AQ\\ProfileNames' )
			? ProfileNames::pair( $uid, $u )
			: [ 'name_ltr' => $name, 'name_rtl' => '' ];
		$avatar   = class_exists( '\\AQ\\Verify' ) ? (string) Verify::avatar_url( $uid, self::AVATAR_SIZE ) : '';
		$url      = '' !== $nicename ? '/u/' . rawurlencode( $nicename ) . '/' : '';
		return [
			'found'    => true,
			'name'     => $name,
			'name_ltr' => $names['name_ltr'],
			'name_rtl' => $names['name_rtl'],
			'avatar'   => $avatar,
			'url'      => $url,
		];
	}

	/** Cached public founder payload. */
	public static function payload() {
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( self::CACHE_KEY );
			if (
				is_array( $cached )
				&& array_key_exists( 'found', $cached )
				&& array_key_exists( 'name_ltr', $cached )
				&& array_key_exists( 'name_rtl', $cached )
			) {
				return $cached;
			}
		}
		$data = self::build_payload();
		if ( function_exists( 'set_transient' ) ) {
			// A missing founder is cached briefly so a newly created account shows up fast.
			set_transient( self::CACHE_KEY, $data, empty( $data['found'] ) ? self::MISS_TTL : self::CACHE_TTL );
		}
		return $data;
	}

	/** REST callback for GET /wp-json/aq/v1/about/founder. */
	public static function rest_get( $req = null ) {
		$data = self::payload();
		if ( ! class_exists( '\\WP_REST_Response' ) ) {
			return $data;
		}
		$res = new \WP_REST_Response( $data, 200 );
		$authed = function_exists( 'get_current_user_id' ) && (int) get_current_user_id() > 0;
		$res->header(
			'Cache-Control',
			$authed
				? 'private, no-store'
				: 'public, max-age=30, s-maxage=300, stale-while-revalidate=600'
		);
		return $res;
	}

	/** Clear the cached founder payload. */
	public static function invalidate() {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::CACHE_KEY );
		}
	}

	/** Whether $uid (or its prior user record) matches the configured founder slug. */
	private static function is_founder_uid( $uid, $old_user_data = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) { return false; }
		$target = strtolower( self::slug() );
		$u = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
		if ( is_object( $u ) ) {
			if ( strtolower( (string) ( $u->user_nicename ?? '' ) ) === $target ) { return true; }
			if ( strtolower( (string) ( $u->user_login ?? '' ) ) === $target ) { return true; }
		}
		if ( is_object( $old_user_data ) ) {
			if ( strtolower( (string) ( $old_user_data->user_nicename ?? '' ) ) === $target ) { return true; }
			if ( strtolower( (string) ( $old_user_data->user_login ?? '' ) ) === $target ) { return true; }
		}
		return false;
	}

	public static function on_profile_update( $uid, $old_user_data = null ) {
		if ( self::is_founder_uid( (int) $uid, $old_user_data ) ) {
			self::invalidate();
		}
	}

	public static function on_meta( $meta_id, $uid, $key ) {
		if ( in_array( (string) $key, self::META_KEYS, true ) && self::is_founder_uid( (int) $uid ) ) {
			self::invalidate();
		}
	}

	/** A new account may be the founder (e.g. artaceo recreated): drop the cached payload. */
	public static function on_user_registered( $uid ) {
		if ( self::is_founder_uid( (int) $uid ) ) {
			self::invalidate();
		}
	}

	public static function on_user_deleted( $uid ) {
		self::invalidate();
	}
}
