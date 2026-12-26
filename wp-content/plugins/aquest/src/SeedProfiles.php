<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Unclaimed Instagram-seeded profiles — admin bulk onboarding, status helpers, and takedown (#383).
 *
 * User meta written on seeded profiles:
 *   - aq_claim_status : 'unclaimed' | 'claimed' (absent on regular accounts is treated as 'claimed')
 *   - aq_ig_handle    : exact lowercase Instagram handle (may contain '.' and '_')
 *   - aq_ig_id        : numeric Instagram user id string
 *   - aq_seed_source  : cohort tag, e.g. 'bilkentig'
 *   - aq_ig_followers : int
 *   - aq_ig_following : int
 *   - aq_ig_posts     : int
 *
 * Seeded profiles NEVER receive _aq_is_bot and leave birthday empty until the real owner claims
 * the profile and submits their date of birth.
 */
final class SeedProfiles {

	const MAX_BATCH      = 500;
	const BIO_MAX        = 600;
	const DEFAULT_SOURCE = 'bilkentig';

	/** Defense-in-depth in-handler admin-session guard (never allow API tokens). */
	private static function require_admin_session() {
		$via_token = class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token();
		if ( $via_token || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Admin session required.', 403 );
		}
		return null;
	}

	/** Canonical claim status for any user: 'unclaimed' | 'claimed' (absent = 'claimed'). */
	public static function claim_status( $uid ) {
		$v = (string) get_user_meta( (int) $uid, 'aq_claim_status', true );
		return $v === 'unclaimed' ? 'unclaimed' : 'claimed';
	}

	public static function is_unclaimed( $uid ) {
		return self::claim_status( $uid ) === 'unclaimed';
	}

	/** True after IG ownership is verified (OAuth or bio code) while the owner still owes DOB. */
	public static function is_pending_dob( $uid ) {
		return self::is_unclaimed( $uid ) && (bool) get_user_meta( (int) $uid, 'aq_claim_owner_verified', true );
	}

	/** Stored lowercase Instagram handle, or null when unset. */
	public static function ig_handle( $uid ) {
		$h = strtolower( trim( (string) get_user_meta( (int) $uid, 'aq_ig_handle', true ) ) );
		return $h !== '' ? $h : null;
	}

	/** Canonical Instagram profile URL derived from aq_ig_handle, or null when unset. */
	public static function ig_url( $uid ) {
		$h = self::ig_handle( $uid );
		return $h !== null ? 'https://www.instagram.com/' . rawurlencode( $h ) . '/' : null;
	}

	/**
	 * Finalize an ownership-verified claim once the user has a valid date of birth on record.
	 * Called from Verify::set_identity() and InstagramAuth::claim_complete().
	 */
	public static function finalize_claim_if_ready( $uid ) {
		$uid = (int) $uid;
		if ( ! self::is_pending_dob( $uid ) ) { return false; }
		if ( ! class_exists( '\\AQ\\Verify' ) || ! Verify::has_birthday( $uid ) ) { return false; }
		update_user_meta( $uid, 'aq_claim_status', 'claimed' );
		delete_user_meta( $uid, 'aq_claim_pending_dob' );
		update_user_meta( $uid, 'aq_claimed_at', class_exists( '\\AQ\\Data' ) ? Data::now() : time() );
		return true;
	}

	/** Look up a user by numeric aq_ig_id meta. */
	public static function find_by_ig_id( $ig_id ) {
		$ig_id = trim( (string) $ig_id );
		if ( $ig_id === '' ) { return null; }
		if ( function_exists( 'get_users' ) ) {
			$found = get_users( [
				'meta_key'   => 'aq_ig_id',
				'meta_value' => $ig_id,
				'number'     => 1,
			] );
			if ( is_array( $found ) && ! empty( $found[0] ) ) {
				return $found[0];
			}
		}
		return null;
	}

	/** Look up a user by exact lowercase aq_ig_handle meta, falling back to user_nicename. */
	public static function find_by_ig_handle( $handle ) {
		$handle = strtolower( ltrim( trim( (string) $handle ), '@' ) );
		if ( $handle === '' ) { return null; }
		if ( function_exists( 'get_users' ) ) {
			$found = get_users( [
				'meta_key'   => 'aq_ig_handle',
				'meta_value' => $handle,
				'number'     => 1,
			] );
			if ( is_array( $found ) && ! empty( $found[0] ) ) {
				return $found[0];
			}
		}
		$u = get_user_by( 'slug', $handle );
		return $u ?: null;
	}

	/**
	 * Display name helper: trim + sanitize + cap at 60 chars; if empty or punctuation-only
	 * (e.g. "." or "---"), fall back to the IG handle so profiles never render blank.
	 */
	public static function normalize_display_name( $raw, $fallback_handle ) {
		$clean = trim( sanitize_text_field( (string) $raw ) );
		if ( $clean !== '' ) {
			$clean = function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, 60 ) : substr( $clean, 0, 60 );
			$clean = trim( $clean );
		}
		$stripped = preg_replace( '/[\p{P}\p{S}\p{Z}\s]+/u', '', $clean );
		if ( $clean === '' || $stripped === '' ) {
			return (string) $fallback_handle;
		}
		return $clean;
	}

	/**
	 * POST /admin/seed-profiles (admin session only)
	 * Body: { profiles: [ { ig_id, ig_handle, name?, bio?, followers?, following?, posts?, image?, seed_source? } ], dry_run?: bool, seed_source?: string }
	 */
	public static function seed_rest( $req ) {
		if ( $denied = self::require_admin_session() ) { return $denied; }
		$profiles = Rest::p( $req, 'profiles', null );
		if ( ! is_array( $profiles ) ) {
			return Rest::err( 'bad_input', 'Provide a `profiles` array.', 400 );
		}
		if ( count( $profiles ) > self::MAX_BATCH ) {
			return Rest::err( 'batch_too_large', 'At most ' . self::MAX_BATCH . ' profiles per request.', 400 );
		}
		$dry_run        = (bool) Rest::p( $req, 'dry_run', false );
		$default_source = sanitize_key( (string) Rest::p( $req, 'seed_source', self::DEFAULT_SOURCE ) ) ?: self::DEFAULT_SOURCE;

		$counts  = [ 'created' => 0, 'exists' => 0, 'conflict' => 0, 'invalid' => 0 ];
		$results = [];

		foreach ( $profiles as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$counts['invalid']++;
				$results[] = [ 'index' => $idx, 'ig_id' => '', 'ig_handle' => '', 'status' => 'invalid', 'reason' => 'not_an_object' ];
				continue;
			}
			$res = self::upsert_one( $item, $dry_run, $default_source );
			$st  = $res['status'];
			if ( isset( $counts[ $st ] ) ) { $counts[ $st ]++; }
			$results[] = $res;
		}

		return [
			'ok'      => true,
			'dry_run' => $dry_run,
			'counts'  => $counts,
			'results' => $results,
		];
	}

	/**
	 * Process one profile record idempotently on aq_ig_id.
	 *
	 * @return array{ig_id: string, ig_handle: string, status: string, user_id?: int, reason?: string}
	 */
	public static function upsert_one( array $item, $dry_run = false, $default_source = self::DEFAULT_SOURCE ) {
		$ig_id  = trim( (string) ( $item['ig_id'] ?? '' ) );
		$handle = strtolower( ltrim( trim( (string) ( $item['ig_handle'] ?? '' ) ), '@' ) );

		if ( ! preg_match( '/^[0-9]{1,32}$/', $ig_id ) ) {
			return [ 'ig_id' => $ig_id, 'ig_handle' => $handle, 'status' => 'invalid', 'reason' => 'invalid_ig_id' ];
		}
		// Match Auth::username_problem(), Auth::set_exact_nicename(), and aquest.php sanitize_title filter.
		if ( ! preg_match( '/^[a-z0-9_][a-z0-9._-]{1,28}[a-z0-9_]$/', $handle ) || strpos( $handle, '..' ) !== false ) {
			return [ 'ig_id' => $ig_id, 'ig_handle' => $handle, 'status' => 'invalid', 'reason' => 'invalid_handle' ];
		}
		if ( in_array( $handle, Auth::RESERVED_USERNAMES, true ) || ( class_exists( '\\AQ\\Arta' ) && Arta::is_reserved( str_replace( [ '.', '_' ], '-', $handle ) ) ) ) {
			return [ 'ig_id' => $ig_id, 'ig_handle' => $handle, 'status' => 'invalid', 'reason' => 'reserved_handle' ];
		}

		// 1. Idempotency check on aq_ig_id.
		$by_ig = self::find_by_ig_id( $ig_id );
		if ( $by_ig ) {
			$existing_handle = self::ig_handle( $by_ig->ID ) ?? strtolower( (string) $by_ig->user_nicename );
			if ( $existing_handle === $handle ) {
				return [
					'ig_id'     => $ig_id,
					'ig_handle' => $handle,
					'status'    => 'exists',
					'user_id'   => (int) $by_ig->ID,
				];
			}
			return [
				'ig_id'     => $ig_id,
				'ig_handle' => $handle,
				'status'    => 'conflict',
				'user_id'   => (int) $by_ig->ID,
				'reason'    => 'ig_id_handle_mismatch',
			];
		}

		// 2. Collision check on slug / login / aq_ig_handle.
		$by_slug   = get_user_by( 'slug', $handle );
		$by_login  = function_exists( 'username_exists' ) ? username_exists( $handle ) : false;
		$by_handle = self::find_by_ig_handle( $handle );
		if ( $by_slug || $by_login || $by_handle ) {
			$cid = $by_slug ? (int) $by_slug->ID : ( $by_handle ? (int) $by_handle->ID : (int) $by_login );
			return [
				'ig_id'     => $ig_id,
				'ig_handle' => $handle,
				'status'    => 'conflict',
				'user_id'   => $cid,
				'reason'    => 'handle_taken',
			];
		}

		// Validate optional avatar data URL before mutating anything.
		$img = null;
		$raw_image = (string) ( $item['image'] ?? '' );
		if ( $raw_image !== '' ) {
			$img = Verify::parse_image( $raw_image );
			if ( $img === null ) {
				return [ 'ig_id' => $ig_id, 'ig_handle' => $handle, 'status' => 'invalid', 'reason' => 'invalid_image' ];
			}
		}

		if ( $dry_run ) {
			return [ 'ig_id' => $ig_id, 'ig_handle' => $handle, 'status' => 'created' ];
		}

		$display = self::normalize_display_name( $item['name'] ?? '', $handle );
		$bio_raw = trim( sanitize_textarea_field( (string) ( $item['bio'] ?? '' ) ) );
		$bio     = function_exists( 'mb_substr' ) ? mb_substr( $bio_raw, 0, self::BIO_MAX ) : substr( $bio_raw, 0, self::BIO_MAX );
		$source  = sanitize_key( (string) ( $item['seed_source'] ?? $default_source ) ) ?: $default_source;

		$uid = wp_insert_user( [
			'user_login'    => $handle,
			'user_nicename' => $handle,
			'user_email'    => '',
			'user_pass'     => wp_generate_password( 32, true, true ),
			'display_name'  => $display,
			'role'          => 'subscriber',
		] );
		if ( is_wp_error( $uid ) ) {
			return [
				'ig_id'     => $ig_id,
				'ig_handle' => $handle,
				'status'    => 'invalid',
				'reason'    => (string) $uid->get_error_code(),
			];
		}
		$uid = (int) $uid;

		// Preserve exact lowercase IG handle with '.' and '_' (WP's sanitize_title strips dots).
		Auth::set_exact_nicename( $uid, $handle );

		update_user_meta( $uid, 'aq_claim_status', 'unclaimed' );
		update_user_meta( $uid, 'aq_ig_handle', $handle );
		update_user_meta( $uid, 'aq_ig_id', $ig_id );
		update_user_meta( $uid, 'aq_seed_source', $source );
		update_user_meta( $uid, 'aq_ig_followers', max( 0, (int) ( $item['followers'] ?? 0 ) ) );
		update_user_meta( $uid, 'aq_ig_following', max( 0, (int) ( $item['following'] ?? 0 ) ) );
		update_user_meta( $uid, 'aq_ig_posts', max( 0, (int) ( $item['posts'] ?? 0 ) ) );
		update_user_meta( $uid, 'aq_links', wp_json_encode( [ 'instagram' => $handle ] ) );
		if ( $bio !== '' ) {
			update_user_meta( $uid, 'description', $bio );
		}

		if ( $img !== null ) {
			Verify::set_avatar( $uid, $img['bytes'], $img['mime'] );
		}

		return [
			'ig_id'     => $ig_id,
			'ig_handle' => $handle,
			'status'    => 'created',
			'user_id'   => $uid,
		];
	}

	/**
	 * POST /profile/claim/remove (admin session only) — takedown an unclaimed profile.
	 * Accepts { handle? | user_id? | ig_id? }. Refuses if the profile is already claimed.
	 */
	public static function remove_rest( $req ) {
		if ( $denied = self::require_admin_session() ) { return $denied; }
		$uid_in = (int) Rest::p( $req, 'user_id', 0 );
		$handle = strtolower( ltrim( trim( (string) Rest::p( $req, 'handle', '' ) ), '@' ) );
		$ig_id  = trim( (string) Rest::p( $req, 'ig_id', '' ) );

		$u = null;
		if ( $uid_in > 0 ) {
			$u = get_userdata( $uid_in );
		} elseif ( $ig_id !== '' ) {
			$u = self::find_by_ig_id( $ig_id );
		} elseif ( $handle !== '' ) {
			$u = self::find_by_ig_handle( $handle );
		} else {
			return Rest::err( 'bad_input', 'Provide handle, user_id, or ig_id.', 400 );
		}

		if ( ! $u ) {
			return Rest::err( 'not_found', 'Profile not found.', 404 );
		}
		$uid = (int) $u->ID;
		if ( ! self::is_unclaimed( $uid ) ) {
			return Rest::err( 'already_claimed', 'Claimed accounts cannot be removed via unclaimed takedown.', 409 );
		}

		$arch = DriveArchive::archive_user( $uid, [ 'reason' => 'admin_takedown' ] );
		if ( is_wp_error( $arch ) || ! is_array( $arch ) || empty( $arch['ok'] ) ) {
			return Rest::err( 'archive_failed', 'Could not archive profile before removal.', 503 );
		}

		$slug = (string) $u->user_nicename;
		Account::purge_user( $uid );

		return [
			'ok'       => true,
			'removed'  => true,
			'user_id'  => $uid,
			'slug'     => $slug,
			'archived' => ! empty( $arch['archived'] ),
		];
	}
}
