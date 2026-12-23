<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Per-member LTR and RTL profile names (issue #338).
 *
 * Each profile stores at most two names — one for LTR languages (`aq_name_ltr`) and one for
 * RTL languages (`aq_name_rtl`, matching `I18n::RTL`). Names are never machine-translated:
 *   - On LTR languages, render `name_ltr`.
 *   - On RTL languages, render `name_rtl`, or fall back to `name_ltr` unchanged if empty.
 *   - When `aq_name_ltr` has not been saved, fall back to `aq_full_name`, then `display_name`,
 *     then `user_nicename` — except for the founder account resolved by `Founder::slug()`
 *     (default `@artaceo`), which seeds `Arash Ashrafnejad` as its LTR default without manual
 *     database edits (and never invents an RTL spelling).
 */
final class ProfileNames {

	const LTR_META    = 'aq_name_ltr';
	const RTL_META    = 'aq_name_rtl';
	const MAX_LEN     = 80;
	const FOUNDER_LTR = 'Arash Ashrafnejad';

	/** Mirror of I18n::RTL so standalone callers and tests never drift. */
	const RTL_LANGS = [ 'ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ckb', 'dv', 'ug', 'yi' ];

	/** Sanitise and length-cap a profile name (plain single-line text, <= MAX_LEN chars). */
	public static function clean( $raw ) {
		if ( ! is_scalar( $raw ) || is_bool( $raw ) ) {
			return '';
		}
		$s = function_exists( 'sanitize_text_field' )
			? sanitize_text_field( (string) $raw )
			: trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $raw ) ) );
		$s = trim( $s );
		if ( '' === $s ) {
			return '';
		}
		$s = function_exists( 'mb_substr' )
			? mb_substr( $s, 0, self::MAX_LEN, 'UTF-8' )
			: substr( $s, 0, self::MAX_LEN );
		return trim( $s );
	}

	/** Whether $uid matches the founder account resolved by Founder::slug(). */
	public static function is_founder_uid( $uid, $user = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return false;
		}
		$target = class_exists( '\\AQ\\Founder' ) ? strtolower( Founder::slug() ) : 'artaceo';
		$u      = is_object( $user ) ? $user : ( function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null );
		if ( ! is_object( $u ) ) {
			return false;
		}
		return strtolower( (string) ( $u->user_nicename ?? '' ) ) === $target
			|| strtolower( (string) ( $u->user_login ?? '' ) ) === $target;
	}

	/** Resolve the member's LTR name with founder seed and legacy fallbacks. */
	public static function ltr( $uid, $user = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return '';
		}
		$saved = self::clean( get_user_meta( $uid, self::LTR_META, true ) );
		if ( '' !== $saved ) {
			return $saved;
		}
		$u = is_object( $user ) ? $user : ( function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null );
		if ( self::is_founder_uid( $uid, $u ) ) {
			return self::FOUNDER_LTR;
		}
		$full = self::clean( get_user_meta( $uid, 'aq_full_name', true ) );
		if ( '' !== $full ) {
			return $full;
		}
		if ( is_object( $u ) ) {
			$disp = self::clean( $u->display_name ?? '' );
			if ( '' !== $disp ) {
				return $disp;
			}
			$slug = self::clean( $u->user_nicename ?? '' );
			if ( '' !== $slug ) {
				return $slug;
			}
		}
		return '';
	}

	/** Resolve the member's RTL name ('' when unset — never invents a spelling). */
	public static function rtl( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return '';
		}
		return self::clean( get_user_meta( $uid, self::RTL_META, true ) );
	}

	/** Both public name fields for REST payloads: ['name_ltr' => string, 'name_rtl' => string]. */
	public static function pair( $uid, $user = null ) {
		return [
			'name_ltr' => self::ltr( $uid, $user ),
			'name_rtl' => self::rtl( $uid ),
		];
	}

	/** Whether a language code (or BCP-47 tag such as fa-IR / ar_EG) is in the RTL set. */
	public static function is_rtl_lang( $lang ) {
		if ( ! is_scalar( $lang ) || is_bool( $lang ) ) {
			return false;
		}
		$s     = strtolower( trim( (string) $lang ) );
		$parts = preg_split( '/[-_]/', $s );
		$base  = is_array( $parts ) ? (string) ( $parts[0] ?? '' ) : $s;
		return '' !== $base && in_array( $base, self::RTL_LANGS, true );
	}

	/** Pick the untranslated name for a given language code (RTL falls back to LTR when empty). */
	public static function for_lang( $uid, $lang = 'en', $user = null ) {
		if ( self::is_rtl_lang( $lang ) ) {
			$rtl = self::rtl( $uid );
			if ( '' !== $rtl ) {
				return $rtl;
			}
		}
		return self::ltr( $uid, $user );
	}

	/** Only the member themselves or an administrator (manage_options) may edit their names. */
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

	/**
	 * Validate incoming LTR/RTL name parameters before any profile write occurs.
	 *
	 * Returns:
	 *   - null when both parameters were omitted (leave existing meta untouched),
	 *   - ['ltr' => string|null, 'rtl' => string|null] when valid ('' clears that key),
	 *   - WP_Error when a non-null input is non-scalar (e.g. JSON array/object/bool).
	 */
	public static function prepare_update( $ltr_in = null, $rtl_in = null ) {
		if ( null === $ltr_in && null === $rtl_in ) {
			return null;
		}
		if ( null !== $ltr_in && ( ! is_scalar( $ltr_in ) || is_bool( $ltr_in ) ) ) {
			return class_exists( '\\AQ\\Rest' )
				? Rest::err( 'bad_profile_name', 'LTR profile name must be plain text.', 400 )
				: new \WP_Error( 'bad_profile_name', 'LTR profile name must be plain text.', [ 'status' => 400 ] );
		}
		if ( null !== $rtl_in && ( ! is_scalar( $rtl_in ) || is_bool( $rtl_in ) ) ) {
			return class_exists( '\\AQ\\Rest' )
				? Rest::err( 'bad_profile_name', 'RTL profile name must be plain text.', 400 )
				: new \WP_Error( 'bad_profile_name', 'RTL profile name must be plain text.', [ 'status' => 400 ] );
		}
		return [
			'ltr' => null !== $ltr_in ? self::clean( $ltr_in ) : null,
			'rtl' => null !== $rtl_in ? self::clean( $rtl_in ) : null,
		];
	}

	/**
	 * Persist optional LTR and/or RTL name updates for $uid.
	 *
	 * Omitting a parameter (null) leaves that meta key untouched; passing '' clears it so
	 * fallback rules apply again. When $actor_uid is provided, enforces self-or-admin auth.
	 */
	public static function save( $uid, $ltr_in = null, $rtl_in = null, $actor_uid = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return class_exists( '\\AQ\\Rest' )
				? Rest::err( 'bad_user', 'Invalid user.', 400 )
				: new \WP_Error( 'bad_user', 'Invalid user.', [ 'status' => 400 ] );
		}
		if ( null !== $actor_uid && ! self::can_edit( $actor_uid, $uid ) ) {
			return class_exists( '\\AQ\\Rest' )
				? Rest::err( 'forbidden', 'You can only edit your own profile names.', 403 )
				: new \WP_Error( 'forbidden', 'You can only edit your own profile names.', [ 'status' => 403 ] );
		}
		$prep = self::prepare_update( $ltr_in, $rtl_in );
		if ( $prep instanceof \WP_Error ) {
			return $prep;
		}
		if ( is_array( $prep ) && null !== $prep['ltr'] ) {
			if ( '' !== $prep['ltr'] ) {
				update_user_meta( $uid, self::LTR_META, $prep['ltr'] );
			} else {
				delete_user_meta( $uid, self::LTR_META );
			}
		}
		if ( is_array( $prep ) && null !== $prep['rtl'] ) {
			if ( '' !== $prep['rtl'] ) {
				update_user_meta( $uid, self::RTL_META, $prep['rtl'] );
			} else {
				delete_user_meta( $uid, self::RTL_META );
			}
		}
		return self::pair( $uid );
	}
}
