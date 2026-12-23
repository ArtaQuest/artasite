<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Per-member profile ad button (issue #336).
 *
 * Stores an optional label (`aq_ad_label`) and destination URL (`aq_ad_url`) in user meta.
 * The founder account resolved by `Founder::slug()` (default `@artaceo`) defaults to
 * "Dating Coach" linking to Superprof when no meta has been saved yet, while remaining
 * editable or clearable by the founder or an administrator.
 */
final class ProfileAd {

	const LABEL_META    = 'aq_ad_label';
	const URL_META      = 'aq_ad_url';
	const LABEL_MAX     = 40;
	const URL_MAX       = 500;
	const FOUNDER_LABEL = 'Dating Coach';
	const FOUNDER_URL   = 'https://www.superprof.ca/social-network-founder-and-ceo-teaches-you-influence-maximization-and-online-dating.html';

	/** Only the member themselves or an administrator (manage_options) may edit a member's ad button. */
	public static function can_edit( $actor_uid, $target_uid ) {
		$actor_uid  = (int) $actor_uid;
		$target_uid = (int) $target_uid;
		if ( $actor_uid <= 0 || $target_uid <= 0 ) {
			return false;
		}
		if ( $actor_uid === $target_uid ) {
			return true;
		}
		return function_exists( 'user_can' ) && user_can( $actor_uid, 'manage_options' );
	}

	/** Sanitise and length-cap an ad button label (plain text, single line, <= LABEL_MAX chars). */
	public static function clean_label( $raw ) {
		if ( ! is_scalar( $raw ) || is_bool( $raw ) ) {
			return '';
		}
		$s = function_exists( 'sanitize_text_field' )
			? sanitize_text_field( (string) $raw )
			: trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $raw ) ) );
		$s = trim( $s );
		if ( '' === $s ) {
			return '';
		}
		$s = function_exists( 'mb_substr' )
			? mb_substr( $s, 0, self::LABEL_MAX, 'UTF-8' )
			: substr( $s, 0, self::LABEL_MAX );
		return trim( $s );
	}

	/**
	 * Validate and sanitise an ad button URL.
	 *
	 * Returns '' when empty (clear), the sanitised http(s) URL when valid, or false when invalid.
	 * Only http:// and https:// schemes with a non-empty host are accepted.
	 */
	public static function clean_url( $raw ) {
		if ( ! is_scalar( $raw ) || is_bool( $raw ) ) {
			return false;
		}
		$s = trim( (string) $raw );
		if ( '' === $s ) {
			return '';
		}
		if ( strlen( $s ) > self::URL_MAX || preg_match( '/[\x00-\x20\x7f]/', $s ) ) {
			return false;
		}
		if ( ! preg_match( '#^https?://#i', $s ) ) {
			return false;
		}
		$parts  = function_exists( 'wp_parse_url' ) ? wp_parse_url( $s ) : parse_url( $s );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? trim( (string) ( $parts['host'] ?? '' ) ) : '';
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host ) {
			return false;
		}
		$clean = function_exists( 'esc_url_raw' ) ? esc_url_raw( $s, [ 'http', 'https' ] ) : $s;
		if ( '' === $clean || strlen( $clean ) > self::URL_MAX || ! preg_match( '#^https?://#i', $clean ) ) {
			return false;
		}
		$cparts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $clean ) : parse_url( $clean );
		$chost  = is_array( $cparts ) ? trim( (string) ( $cparts['host'] ?? '' ) ) : '';
		if ( '' === $chost ) {
			return false;
		}
		return $clean;
	}

	/** Whether $uid matches the founder account resolved by Founder::slug(). */
	public static function is_founder_uid( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return false;
		}
		$target = class_exists( '\\AQ\\Founder' ) ? strtolower( Founder::slug() ) : 'artaceo';
		$u      = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
		if ( ! is_object( $u ) ) {
			return false;
		}
		return strtolower( (string) ( $u->user_nicename ?? '' ) ) === $target
			|| strtolower( (string) ( $u->user_login ?? '' ) ) === $target;
	}

	/** True when the member has explicitly saved (or cleared) either ad meta key. */
	private static function has_saved_meta( $uid ) {
		if ( function_exists( 'metadata_exists' ) ) {
			return metadata_exists( 'user', $uid, self::LABEL_META )
				|| metadata_exists( 'user', $uid, self::URL_META );
		}
		$l = get_user_meta( $uid, self::LABEL_META, false );
		$u = get_user_meta( $uid, self::URL_META, false );
		return ( is_array( $l ) && count( $l ) > 0 ) || ( is_array( $u ) && count( $u ) > 0 );
	}

	/**
	 * Resolve the public ad button for $uid: ['label' => string, 'url' => string].
	 *
	 * Both values are non-empty only when a valid pair exists; otherwise both are ''.
	 * Re-validates on read so malformed DB values can never render a dangerous link.
	 */
	public static function get( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return [ 'label' => '', 'url' => '' ];
		}
		if ( ! self::has_saved_meta( $uid ) ) {
			if ( self::is_founder_uid( $uid ) ) {
				return [
					'label' => self::FOUNDER_LABEL,
					'url'   => self::FOUNDER_URL,
				];
			}
			return [ 'label' => '', 'url' => '' ];
		}
		$label = self::clean_label( get_user_meta( $uid, self::LABEL_META, true ) );
		$url   = self::clean_url( get_user_meta( $uid, self::URL_META, true ) );
		if ( '' === $label || false === $url || '' === $url ) {
			return [ 'label' => '', 'url' => '' ];
		}
		return [
			'label' => $label,
			'url'   => $url,
		];
	}

	/**
	 * Validate an incoming ad button update before any profile write occurs.
	 *
	 * Returns:
	 *   - null when both $label_in and $url_in were omitted (leave existing meta untouched),
	 *   - ['label' => string, 'url' => string] when valid (including both '' to clear),
	 *   - WP_Error (via Rest::err) when the URL is invalid or only one field is non-empty.
	 */
	public static function prepare_update( $uid, $label_in, $url_in ) {
		if ( null === $label_in && null === $url_in ) {
			return null;
		}
		$cur   = self::get( (int) $uid );
		$label = null !== $label_in ? self::clean_label( $label_in ) : $cur['label'];
		if ( null !== $url_in ) {
			$url = self::clean_url( $url_in );
			if ( false === $url ) {
				return Rest::err( 'bad_ad_url', 'Ad button URL must be a valid http:// or https:// link.' );
			}
		} else {
			$url = $cur['url'];
		}
		if ( ( '' === $label ) !== ( '' === $url ) ) {
			return Rest::err( 'incomplete_ad', 'Enter both an ad button label and URL, or leave both blank to hide the button.' );
		}
		return [
			'label' => $label,
			'url'   => $url,
		];
	}

	/** Persist a validated ad button pair (storing '' preserves explicit clearing for the founder). */
	public static function save( $uid, array $ad ) {
		$uid = (int) $uid;
		update_user_meta( $uid, self::LABEL_META, (string) ( $ad['label'] ?? '' ) );
		update_user_meta( $uid, self::URL_META, (string) ( $ad['url'] ?? '' ) );
	}
}
