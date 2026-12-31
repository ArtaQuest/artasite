<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Instagram OAuth claim & sign-in, bio-code fallback, and post-login follower recommendations (#383).
 *
 * Meta API scope note (personal vs. professional accounts):
 *   Instagram's official OAuth / Graph API (`instagram_business_basic`) requires a Professional
 *   (Creator or Business) Instagram account and does not expose arbitrary follower lists for
 *   personal accounts. Because many campus/community users have personal accounts, this module
 *   supports:
 *     1. Instagram OAuth (`GET /auth/instagram/start` -> `GET /auth/instagram/callback`) for
 *        one-click ownership verification and sign-in.
 *     2. Bio-code fallback (`POST /profile/claim/bio-start` + `POST /profile/claim/bio-verify`)
 *        that verifies ownership of any public Instagram account (personal or professional) by
 *        checking a short-lived hashed verification code placed temporarily in the IG bio.
 *     3. Post-login follower import & recommendations (`POST /follow/import-instagram`,
 *        `GET /follow/recommendations?source=instagram`) combining matched IG connections,
 *        mutual ArtaQuest follows, and same-cohort seeded profiles.
 *
 * Required DOB rule:
 *   After IG ownership is proven (OAuth or bio-code), the user is signed into their profile with
 *   `aq_claim_owner_verified = 1` and `aq_claim_pending_dob = 1`, while `aq_claim_status` stays
 *   `unclaimed` until a valid date of birth is submitted via `POST /identity` (Verify::set_identity)
 *   or `POST /profile/claim/complete`. Before setting DOB, the user can still immediately delete
 *   their account via `DELETE /account` or `POST /account/delete` (KVKK compliance).
 */
final class InstagramAuth {

	const STATE_TTL    = 600; // 10 minutes
	const BIO_CODE_TTL = 900; // 15 minutes
	const AUTH_URL     = 'https://www.instagram.com/oauth/authorize';
	const TOKEN_URL    = 'https://api.instagram.com/oauth/access_token';
	const ME_URL       = 'https://graph.instagram.com/me';
	const SCOPE        = 'instagram_business_basic';

	/** Optional test hooks (injectable in offline PHP unit tests). */
	public static $http                = null;
	public static $bio_fetcher         = null;
	public static $connections_fetcher = null;

	public static function is_configured() {
		return trim( (string) Secrets::get( 'INSTAGRAM_APP_ID' ) ) !== ''
			&& trim( (string) Secrets::get( 'INSTAGRAM_APP_SECRET' ) ) !== '';
	}

	public static function callback_url() {
		return home_url( '/wp-json/' . Rest::NS . '/auth/instagram/callback' );
	}

	/** GET /auth/instagram/start[?claim=<handle>&redirect=<path>] */
	public static function start( $req ) {
		$claim    = strtolower( ltrim( trim( (string) Rest::p( $req, 'claim', '' ) ), '@' ) );
		$redirect = self::safe_path( (string) Rest::p( $req, 'redirect', '' ) );

		if ( ! self::is_configured() ) {
			if ( Rest::p( $req, 'mode', '' ) === 'json' ) {
				return Rest::err( 'instagram_unavailable', 'Instagram sign-in is not configured.', 503 );
			}
			return self::redirect_response( self::claim_target_url( $claim, $redirect, [ 'claim_error' => 'unavailable' ] ) );
		}

		$state = self::random_hex( 16 );
		set_transient( self::state_key( $state ), [
			'claim'    => $claim,
			'redirect' => $redirect,
			'created'  => time(),
		], self::STATE_TTL );

		$url = self::AUTH_URL . '?' . http_build_query( [
			'client_id'     => trim( (string) Secrets::get( 'INSTAGRAM_APP_ID' ) ),
			'redirect_uri'  => self::callback_url(),
			'response_type' => 'code',
			'scope'         => self::SCOPE,
			'state'         => $state,
		] );

		return self::redirect_response( $url );
	}

	/** GET /auth/instagram/callback?code=...&state=... */
	public static function callback( $req ) {
		$state = preg_replace( '/[^a-f0-9]/i', '', (string) Rest::p( $req, 'state', '' ) );
		$saved = $state !== '' ? get_transient( self::state_key( $state ) ) : false;
		if ( $state !== '' ) {
			delete_transient( self::state_key( $state ) ); // single-use CSRF state
		}

		$claim    = is_array( $saved ) ? (string) ( $saved['claim'] ?? '' ) : '';
		$redirect = is_array( $saved ) ? (string) ( $saved['redirect'] ?? '' ) : '';

		$error = (string) Rest::p( $req, 'error', '' );
		if ( $error !== '' ) {
			return self::redirect_response( self::claim_target_url( $claim, $redirect, [ 'claim_error' => 'cancelled' ] ) );
		}

		$code = trim( (string) Rest::p( $req, 'code', '' ) );
		if ( ! is_array( $saved ) || $code === '' ) {
			return self::redirect_response( self::claim_target_url( $claim, $redirect, [ 'claim_error' => 'invalid_state' ] ) );
		}

		if ( ! self::is_configured() ) {
			return self::redirect_response( self::claim_target_url( $claim, $redirect, [ 'claim_error' => 'unavailable' ] ) );
		}

		$token_data = self::exchange_code( $code );
		if ( is_wp_error( $token_data ) ) {
			return self::redirect_response( self::claim_target_url( $claim, $redirect, [ 'claim_error' => 'unavailable' ] ) );
		}

		$access_token = (string) ( $token_data['access_token'] ?? '' );
		$profile      = self::fetch_ig_me( $access_token );
		if ( is_wp_error( $profile ) || empty( $profile['username'] ) ) {
			return self::redirect_response( self::claim_target_url( $claim, $redirect, [ 'claim_error' => 'unavailable' ] ) );
		}

		$ig_username = strtolower( ltrim( trim( (string) $profile['username'] ), '@' ) );
		$ig_id       = trim( (string) ( $profile['id'] ?? ( $token_data['user_id'] ?? '' ) ) );
		$ig_name     = trim( (string) ( $profile['name'] ?? '' ) );

		$outcome = self::resolve_oauth_login( $ig_id, $ig_username, $ig_name, $claim, $access_token );
		if ( ! empty( $outcome['error'] ) ) {
			return self::redirect_response( self::claim_target_url( $claim, $redirect, [ 'claim_error' => $outcome['error'] ] ) );
		}

		$slug = (string) ( $outcome['slug'] ?? '' );
		if ( ! empty( $outcome['claimed_flow'] ) && $slug !== '' ) {
			return self::redirect_response( home_url( '/u/' . rawurlencode( $slug ) . '/?claim=success' ) );
		}
		$dest = $redirect !== '' ? $redirect : ( $slug !== '' ? '/u/' . rawurlencode( $slug ) . '/' : '/' );
		return self::redirect_response( home_url( $dest ) );
	}

	/**
	 * Core OAuth login & claim resolution (separated from HTTP redirect for clean unit testing).
	 *
	 * @return array{ok: bool, user_id?: int, slug?: string, claimed_flow?: bool, claim_status?: string, error?: string}
	 */
	public static function resolve_oauth_login( $ig_id, $ig_username, $ig_name, $claim_target, $access_token = '' ) {
		$ig_username  = strtolower( ltrim( trim( (string) $ig_username ), '@' ) );
		$claim_target = strtolower( ltrim( trim( (string) $claim_target ), '@' ) );

		if ( $ig_username === '' ) {
			return [ 'ok' => false, 'error' => 'unavailable' ];
		}

		// Case 1: Explicit claim target requested (?claim=<handle>).
		if ( $claim_target !== '' ) {
			if ( $ig_username !== $claim_target ) {
				return [ 'ok' => false, 'error' => 'mismatch' ];
			}
			$target = SeedProfiles::find_by_ig_handle( $claim_target );
			if ( ! $target ) {
				return [ 'ok' => false, 'error' => 'not_found' ];
			}
			if ( ! SeedProfiles::is_unclaimed( $target->ID ) ) {
				return [ 'ok' => false, 'error' => 'already_claimed' ];
			}
			return self::begin_verified_claim( (int) $target->ID, $ig_id, $ig_username, 'instagram_oauth', $access_token );
		}

		// Case 2: General "Continue with Instagram" — match unclaimed profile by handle or IG ID first.
		$unclaimed = SeedProfiles::find_by_ig_handle( $ig_username );
		if ( ! $unclaimed && $ig_id !== '' ) {
			$unclaimed = SeedProfiles::find_by_ig_id( $ig_id );
		}
		if ( $unclaimed && SeedProfiles::is_unclaimed( $unclaimed->ID ) ) {
			return self::begin_verified_claim( (int) $unclaimed->ID, $ig_id, $ig_username, 'instagram_oauth', $access_token );
		}

		// Case 3: Returning claimed Instagram user matched by aq_ig_id.
		if ( $ig_id !== '' ) {
			$existing = SeedProfiles::find_by_ig_id( $ig_id );
			if ( $existing && ! SeedProfiles::is_unclaimed( $existing->ID ) ) {
				self::sign_in_user( (int) $existing->ID );
				self::sync_connections_best_effort( (int) $existing->ID, $access_token );
				return [
					'ok'           => true,
					'user_id'      => (int) $existing->ID,
					'slug'         => (string) $existing->user_nicename,
					'claimed_flow' => false,
					'claim_status' => 'claimed',
				];
			}
		}

		// Case 4: No matching profile — create a normal new account.
		$handle_problem = Auth::handle_problem( $ig_username, 0 );
		$slug = $handle_problem === null ? $ig_username : Verify::unique_handle( $ig_username );
		$login = function_exists( 'username_exists' ) && username_exists( $slug )
			? 'ig_' . ( $ig_id !== '' ? $ig_id : self::random_hex( 6 ) )
			: $slug;
		$display = SeedProfiles::normalize_display_name( $ig_name, $ig_username );

		$uid = wp_insert_user( [
			'user_login'    => $login,
			'user_nicename' => $slug,
			'user_email'    => '',
			'user_pass'     => wp_generate_password( 32, true, true ),
			'display_name'  => $display,
			'role'          => 'subscriber',
		] );
		if ( is_wp_error( $uid ) ) {
			return [ 'ok' => false, 'error' => 'unavailable' ];
		}
		$uid = (int) $uid;
		Auth::set_exact_nicename( $uid, $slug );

		update_user_meta( $uid, 'aq_claim_status', 'claimed' );
		update_user_meta( $uid, 'aq_ig_handle', $ig_username );
		if ( $ig_id !== '' ) { update_user_meta( $uid, 'aq_ig_id', $ig_id ); }
		update_user_meta( $uid, 'aq_links', wp_json_encode( [ 'instagram' => $ig_username ] ) );

		self::sign_in_user( $uid );
		self::sync_connections_best_effort( $uid, $access_token );

		return [
			'ok'           => true,
			'user_id'      => $uid,
			'slug'         => $slug,
			'claimed_flow' => false,
			'claim_status' => 'claimed',
		];
	}

	/**
	 * Mark ownership verified on an unclaimed profile, sign the owner in, and require DOB
	 * before flipping aq_claim_status from 'unclaimed' to 'claimed'.
	 */
	private static function begin_verified_claim( $uid, $ig_id, $ig_username, $via, $access_token = '' ) {
		$uid = (int) $uid;
		update_user_meta( $uid, 'aq_claim_owner_verified', 1 );
		update_user_meta( $uid, 'aq_claim_verified_via', $via );
		update_user_meta( $uid, 'aq_claim_verified_at', time() );
		if ( $ig_id !== '' && (string) get_user_meta( $uid, 'aq_ig_id', true ) === '' ) {
			update_user_meta( $uid, 'aq_ig_id', $ig_id );
		}
		if ( $ig_username !== '' && (string) get_user_meta( $uid, 'aq_ig_handle', true ) === '' ) {
			update_user_meta( $uid, 'aq_ig_handle', $ig_username );
		}

		if ( class_exists( '\\AQ\\Verify' ) && Verify::has_birthday( $uid ) ) {
			SeedProfiles::finalize_claim_if_ready( $uid );
		} else {
			update_user_meta( $uid, 'aq_claim_pending_dob', 1 );
		}

		self::sign_in_user( $uid );
		self::sync_connections_best_effort( $uid, $access_token );

		$u = get_userdata( $uid );
		return [
			'ok'                => true,
			'user_id'           => $uid,
			'slug'              => $u ? (string) $u->user_nicename : $ig_username,
			'claimed_flow'      => true,
			'claim_status'      => SeedProfiles::claim_status( $uid ),
			'claim_pending_dob' => SeedProfiles::is_pending_dob( $uid ),
			'needs_dob'         => ! Verify::has_birthday( $uid ),
		];
	}

	/**
	 * POST /profile/claim/complete { birthday, full_name?, display_name? }
	 * Exempt from birthday_required; delegates to Verify::set_identity() which validates DOB
	 * and finalizes aq_claim_status = 'claimed'.
	 */
	public static function claim_complete( $req ) {
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$res = Verify::set_identity( $req );
		if ( is_wp_error( $res ) || ( is_array( $res ) && ! empty( $res['error'] ) ) || $res instanceof \WP_REST_Response ) {
			return $res;
		}
		SeedProfiles::finalize_claim_if_ready( $uid );
		$res['claim_status']      = SeedProfiles::claim_status( $uid );
		$res['claim_pending_dob'] = SeedProfiles::is_pending_dob( $uid );
		return $res;
	}

	// ── Bio-code fallback (works for personal Instagram accounts without Business/Creator) ───────

	/** POST /profile/claim/bio-start { handle } — mint a short-lived code to place in the IG bio. */
	public static function bio_start( $req ) {
		if ( Rest::throttle( 'ig_bio_start', 10, 3600 ) ) {
			return Rest::err( 'rate_limited', 'Too many claim attempts. Try again later.', 429 );
		}
		$handle = strtolower( ltrim( trim( (string) Rest::p( $req, 'handle', '' ) ), '@' ) );
		if ( $handle === '' ) {
			return Rest::err( 'bad_input', 'Provide an Instagram handle.', 400 );
		}
		$u = SeedProfiles::find_by_ig_handle( $handle );
		if ( ! $u ) {
			return Rest::err( 'not_found', 'Profile not found.', 404 );
		}
		if ( ! SeedProfiles::is_unclaimed( $u->ID ) ) {
			return Rest::err( 'already_claimed', 'This profile has already been claimed.', 409 );
		}

		$code = 'AQ-' . strtoupper( self::random_hex( 4 ) );
		set_transient( self::bio_key( $handle ), wp_hash( $code ), self::BIO_CODE_TTL );

		return [
			'ok'           => true,
			'handle'       => $handle,
			'code'         => $code,
			'expires_in'   => self::BIO_CODE_TTL,
			'instructions' => 'Add ' . $code . ' to your Instagram bio, then click Verify. You can remove it right after.',
		];
	}

	/** POST /profile/claim/bio-verify { handle } — fetch public IG bio, verify code, sign in. */
	public static function bio_verify( $req ) {
		if ( Rest::throttle( 'ig_bio_verify', 20, 3600 ) ) {
			return Rest::err( 'rate_limited', 'Too many verification attempts. Try again later.', 429 );
		}
		$handle = strtolower( ltrim( trim( (string) Rest::p( $req, 'handle', '' ) ), '@' ) );
		if ( $handle === '' ) {
			return Rest::err( 'bad_input', 'Provide an Instagram handle.', 400 );
		}
		$u = SeedProfiles::find_by_ig_handle( $handle );
		if ( ! $u ) {
			return Rest::err( 'not_found', 'Profile not found.', 404 );
		}
		if ( ! SeedProfiles::is_unclaimed( $u->ID ) ) {
			return Rest::err( 'already_claimed', 'This profile has already been claimed.', 409 );
		}

		$stored = (string) get_transient( self::bio_key( $handle ) );
		if ( $stored === '' ) {
			return Rest::err( 'code_expired', 'No active verification code for this handle. Request a new code.', 400 );
		}

		$bio = self::fetch_public_bio( $handle );
		if ( is_wp_error( $bio ) ) {
			return Rest::err( 'bio_fetch_failed', 'Could not read that Instagram bio right now. Make sure the account is public and try again.', 502 );
		}

		$matched = false;
		if ( preg_match_all( '/\bAQ-[A-F0-9]{8}\b/i', (string) $bio, $m ) ) {
			foreach ( $m[0] as $cand ) {
				if ( hash_equals( $stored, wp_hash( strtoupper( $cand ) ) ) ) {
					$matched = true;
					break;
				}
			}
		}
		if ( ! $matched ) {
			return Rest::err( 'code_not_found', 'Verification code not found in your Instagram bio yet.', 400 );
		}

		delete_transient( self::bio_key( $handle ) ); // single-use
		return self::begin_verified_claim( (int) $u->ID, '', $handle, 'bio_code', '' );
	}

	// ── Post-login follower import & recommendations ─────────────────────────────────────────────

	/**
	 * POST /follow/import-instagram { handles?: string[] }
	 * Matches Instagram connections against existing ArtaQuest profiles (by aq_ig_handle / aq_ig_id)
	 * and saves matched user IDs in aq_ig_imported_follows for recommendation ranking.
	 */
	public static function import_instagram( $req ) {
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$handles = Rest::p( $req, 'handles', [] );
		if ( ! is_array( $handles ) ) { $handles = []; }
		$matched_ids = self::match_and_store_connections( $uid, $handles );
		return [
			'ok'      => true,
			'matched' => count( $matched_ids ),
			'ids'     => $matched_ids,
		];
	}

	/**
	 * GET /follow/recommendations?source=instagram&limit=20
	 * Returns matched IG connections already on ArtaQuest, plus mutual connections and
	 * same-cohort (aq_seed_source) people to follow — excluding self, bots, and already-followed.
	 */
	public static function recommendations( $req ) {
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$source = sanitize_key( (string) Rest::p( $req, 'source', 'instagram' ) ) ?: 'instagram';
		$limit  = max( 1, min( 50, (int) Rest::p( $req, 'limit', 20 ) ) );

		$already = self::following_ids( $uid );
		$skip    = array_fill_keys( array_merge( [ $uid ], $already ), true );

		$candidates = []; // uid => [ 'source' => string, 'mutual_count' => int ]

		// 1. Matched Instagram connections stored on login/import.
		$imported = get_user_meta( $uid, 'aq_ig_imported_follows', true );
		if ( is_string( $imported ) && $imported !== '' ) {
			$imported = json_decode( $imported, true );
		}
		if ( is_array( $imported ) ) {
			foreach ( $imported as $cid ) {
				$cid = (int) $cid;
				if ( $cid > 0 && empty( $skip[ $cid ] ) && ! isset( $candidates[ $cid ] ) ) {
					$candidates[ $cid ] = [ 'source' => 'instagram_connection', 'mutual_count' => 0 ];
				}
			}
		}

		// 2. Mutual connections (2nd-degree follows in aq_follows).
		$mutuals = self::mutual_follow_counts( $uid, $already );
		foreach ( $mutuals as $cid => $mc ) {
			$cid = (int) $cid;
			if ( $cid <= 0 || ! empty( $skip[ $cid ] ) ) { continue; }
			if ( isset( $candidates[ $cid ] ) ) {
				$candidates[ $cid ]['mutual_count'] = $mc;
			} else {
				$candidates[ $cid ] = [ 'source' => 'mutual', 'mutual_count' => $mc ];
			}
		}

		// 3. Same aq_seed_source cohort (e.g. bilkentig).
		$my_cohort = (string) get_user_meta( $uid, 'aq_seed_source', true );
		if ( $my_cohort !== '' && function_exists( 'get_users' ) ) {
			$cohort_users = get_users( [
				'meta_key'   => 'aq_seed_source',
				'meta_value' => $my_cohort,
				'number'     => $limit * 3,
			] );
			foreach ( (array) $cohort_users as $cu ) {
				$cid = (int) $cu->ID;
				if ( $cid > 0 && empty( $skip[ $cid ] ) && ! isset( $candidates[ $cid ] ) ) {
					$candidates[ $cid ] = [ 'source' => 'instagram_cohort', 'mutual_count' => 0 ];
				}
			}
		}

		$items = [];
		foreach ( $candidates as $cid => $meta ) {
			if ( count( $items ) >= $limit ) { break; }
			$u = get_userdata( $cid );
			if ( ! $u || get_user_meta( $cid, '_aq_is_bot', true ) ) { continue; }
			$items[] = [
				'id'           => $cid,
				'name'         => (string) $u->display_name,
				'slug'         => (string) $u->user_nicename,
				'avatar'       => Verify::avatar_url( $cid, 96 ),
				'verified'     => Verify::has_badge( $cid ),
				'mutual_count' => (int) $meta['mutual_count'],
				'source'       => (string) $meta['source'],
				'ig_handle'    => SeedProfiles::ig_handle( $cid ),
				'claim_status' => SeedProfiles::claim_status( $cid ),
			];
		}

		return [
			'ok'     => true,
			'source' => $source,
			'items'  => $items,
		];
	}

	// ── Internals ────────────────────────────────────────────────────────────────────────────────

	private static function sync_connections_best_effort( $uid, $access_token ) {
		if ( ! is_callable( self::$connections_fetcher ) ) { return; }
		try {
			$handles = call_user_func( self::$connections_fetcher, $uid, $access_token );
			if ( is_array( $handles ) && $handles ) {
				self::match_and_store_connections( $uid, $handles );
			}
		} catch ( \Throwable $e ) {
			// Best-effort only; never block sign-in.
		}
	}

	public static function match_and_store_connections( $uid, array $handles ) {
		$uid     = (int) $uid;
		$matched = [];
		foreach ( array_slice( $handles, 0, 500 ) as $raw ) {
			$h = strtolower( ltrim( trim( (string) $raw ), '@' ) );
			if ( $h === '' ) { continue; }
			$u = SeedProfiles::find_by_ig_handle( $h );
			if ( $u && (int) $u->ID !== $uid && ! get_user_meta( $u->ID, '_aq_is_bot', true ) ) {
				$matched[ (int) $u->ID ] = true;
			}
		}
		$existing = get_user_meta( $uid, 'aq_ig_imported_follows', true );
		if ( is_string( $existing ) && $existing !== '' ) {
			$existing = json_decode( $existing, true );
		}
		if ( is_array( $existing ) ) {
			foreach ( $existing as $eid ) {
				$eid = (int) $eid;
				if ( $eid > 0 && $eid !== $uid ) { $matched[ $eid ] = true; }
			}
		}
		$ids = array_values( array_map( 'intval', array_keys( $matched ) ) );
		update_user_meta( $uid, 'aq_ig_imported_follows', wp_json_encode( $ids ) );
		return $ids;
	}

	private static function following_ids( $uid ) {
		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) || ! class_exists( '\\AQ\\Data' ) ) {
			return [];
		}
		try {
			$ft = Data::t( 'aq_follows' );
			return array_values( array_map( 'intval', (array) $GLOBALS['wpdb']->get_col(
				$GLOBALS['wpdb']->prepare( "SELECT target_id FROM $ft WHERE follower_id = %d", (int) $uid )
			) ) );
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	private static function mutual_follow_counts( $uid, array $following ) {
		if ( ! $following || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) || ! class_exists( '\\AQ\\Data' ) ) {
			return [];
		}
		try {
			$ft = Data::t( 'aq_follows' );
			$in = implode( ',', array_fill( 0, count( $following ), '%d' ) );
			$rows = (array) $GLOBALS['wpdb']->get_results(
				$GLOBALS['wpdb']->prepare(
					"SELECT target_id, COUNT(*) AS cnt FROM $ft WHERE follower_id IN ($in) AND target_id <> %d GROUP BY target_id ORDER BY cnt DESC LIMIT 50",
					array_merge( $following, [ (int) $uid ] )
				),
				ARRAY_A
			);
			$out = [];
			foreach ( $rows as $r ) {
				$out[ (int) $r['target_id'] ] = (int) $r['cnt'];
			}
			return $out;
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	private static function exchange_code( $code ) {
		$resp = self::request( 'POST', self::TOKEN_URL, [
			'timeout' => 10,
			'body'    => [
				'client_id'     => trim( (string) Secrets::get( 'INSTAGRAM_APP_ID' ) ),
				'client_secret' => trim( (string) Secrets::get( 'INSTAGRAM_APP_SECRET' ) ),
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => self::callback_url(),
				'code'          => $code,
			],
		] );
		if ( is_wp_error( $resp ) ) { return $resp; }
		$http_code = (int) ( $resp['response']['code'] ?? 0 );
		$data      = json_decode( (string) ( $resp['body'] ?? '' ), true );
		if ( $http_code < 200 || $http_code >= 300 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			return new \WP_Error( 'ig_token_failed', 'Instagram token exchange failed.' );
		}
		return $data;
	}

	private static function fetch_ig_me( $access_token ) {
		$url  = self::ME_URL . '?' . http_build_query( [ 'fields' => 'id,username,name', 'access_token' => $access_token ] );
		$resp = self::request( 'GET', $url, [ 'timeout' => 10 ] );
		if ( is_wp_error( $resp ) ) { return $resp; }
		$http_code = (int) ( $resp['response']['code'] ?? 0 );
		$data      = json_decode( (string) ( $resp['body'] ?? '' ), true );
		if ( $http_code < 200 || $http_code >= 300 || ! is_array( $data ) || empty( $data['username'] ) ) {
			return new \WP_Error( 'ig_me_failed', 'Instagram profile fetch failed.' );
		}
		return $data;
	}

	private static function fetch_public_bio( $handle ) {
		if ( is_callable( self::$bio_fetcher ) ) {
			return call_user_func( self::$bio_fetcher, $handle );
		}
		$url  = 'https://www.instagram.com/' . rawurlencode( $handle ) . '/';
		$resp = self::request( 'GET', $url, [
			'timeout' => 10,
			'headers' => [ 'User-Agent' => 'ArtaQuest-ClaimVerify/1.0' ],
		] );
		if ( is_wp_error( $resp ) ) { return $resp; }
		$http_code = (int) ( $resp['response']['code'] ?? 0 );
		if ( $http_code < 200 || $http_code >= 300 ) {
			return new \WP_Error( 'ig_bio_http', 'Instagram returned HTTP ' . $http_code );
		}
		return (string) ( $resp['body'] ?? '' );
	}

	private static function request( $method, $url, array $args ) {
		if ( is_callable( self::$http ) ) {
			return call_user_func( self::$http, $method, $url, $args );
		}
		$args['method'] = $method;
		return wp_remote_request( $url, $args );
	}

	private static function sign_in_user( $uid ) {
		if ( function_exists( 'wp_set_current_user' ) ) { wp_set_current_user( (int) $uid ); }
		if ( function_exists( 'wp_set_auth_cookie' ) ) { wp_set_auth_cookie( (int) $uid, true ); }
		if ( class_exists( '\\AQ\\Sessions' ) && method_exists( '\\AQ\\Sessions', 'on_sign_in' ) ) {
			try { Sessions::on_sign_in( (int) $uid ); } catch ( \Throwable $e ) { /* non-fatal */ }
		}
	}

	private static function redirect_response( $url ) {
		return new \WP_REST_Response( null, 302, [
			'Location'      => $url,
			'Cache-Control' => 'private, no-store',
			'Pragma'        => 'no-cache',
		] );
	}

	private static function claim_target_url( $claim, $redirect, array $query ) {
		$path = $claim !== '' ? '/u/' . rawurlencode( $claim ) . '/' : ( $redirect !== '' ? $redirect : '/' );
		$sep  = strpos( $path, '?' ) === false ? '?' : '&';
		return home_url( $path . $sep . http_build_query( $query ) );
	}

	private static function safe_path( $raw ) {
		$raw = trim( (string) $raw );
		if ( $raw === '' || $raw[0] !== '/' || ( isset( $raw[1] ) && ( $raw[1] === '/' || $raw[1] === '\\' ) ) ) {
			return '';
		}
		return $raw;
	}

	private static function random_hex( $bytes ) {
		try {
			return bin2hex( random_bytes( $bytes ) );
		} catch ( \Throwable $e ) {
			return substr( md5( uniqid( '', true ) . mt_rand() ), 0, $bytes * 2 );
		}
	}

	private static function state_key( $state ) { return 'aq_ig_oauth_' . $state; }
	private static function bio_key( $handle )  { return 'aq_ig_bio_' . md5( strtolower( $handle ) ); }
}
