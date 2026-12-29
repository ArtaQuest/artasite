<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * SoundCloud OAuth 2.1 token auto-refresh with locked atomic single-use refresh token rotation (#448).
 *
 * SoundCloud OAuth 2.1 access tokens expire in ~1 hour (`expires_in: 3599`) and refresh tokens are
 * single-use: every successful refresh returns a brand-new `refresh_token` and invalidates the old one.
 *
 * Guarantees:
 *   - Exclusive `flock()` around refresh + Vault persistence so concurrent workers cannot race and burn
 *     the single-use refresh token.
 *   - Double-checked lock: if another worker rotated the token while we waited for the lock, we reuse
 *     the newly stored access token without issuing a duplicate `/oauth/token` call.
 *   - Rotated `SOUNDCLOUD_REFRESH_TOKEN` is persisted atomically FIRST, followed by `SOUNDCLOUD_ACCESS_TOKEN`
 *     and the non-secret expiry epoch (`aq_soundcloud_token_expires_at`).
 *   - Credentials and minted/rotated tokens are NEVER logged, printed, or leaked in error strings.
 */
final class SoundCloudOAuth {

	const TOKEN_URL     = 'https://secure.soundcloud.com/oauth/token';
	const EXPIRY_OPTION = 'aq_soundcloud_token_expires_at';
	const REFRESH_SKEW  = 300; // Refresh proactively 5 minutes before ~1h expiry.

	/** Test seam: callable() => int current Unix timestamp. Null in production (uses time()). */
	public static $clock_fn = null;

	/** Test seam: callable( callable $fn ) => mixed lock wrapper. Null in production (uses flock()). */
	public static $lock_fn = null;

	/** Test seam: int|null override for stored expiry epoch (used when WP options are mocked/unavailable). */
	public static $expires_at = null;

	/** Test seam: callable( $name, $value ) => bool. Falls back to LyricVideoPublisher::$persist_secret, then Vault::set(). */
	public static $persist_fn = null;

	/** Reset all test seams to production defaults. */
	public static function reset_test_seams() {
		self::$clock_fn   = null;
		self::$lock_fn    = null;
		self::$expires_at = null;
		self::$persist_fn = null;
	}

	/** Current Unix timestamp (supports $clock_fn test seam). */
	public static function now_ts() {
		return is_callable( self::$clock_fn ) ? (int) call_user_func( self::$clock_fn ) : time();
	}

	/** Read the stored non-secret access token expiry timestamp (0 if unknown). */
	public static function get_expires_at() {
		if ( null !== self::$expires_at ) {
			return max( 0, (int) self::$expires_at );
		}
		if ( function_exists( 'get_option' ) ) {
			return max( 0, (int) get_option( self::EXPIRY_OPTION, 0 ) );
		}
		return 0;
	}

	/** Store the non-secret access token expiry timestamp (never stores any token value). */
	public static function set_expires_at( $epoch ) {
		$ts = max( 0, (int) $epoch );
		if ( null === self::$expires_at && function_exists( 'update_option' ) ) {
			update_option( self::EXPIRY_OPTION, $ts, false );
			return;
		}
		self::$expires_at = $ts;
	}

	/** True when a known expiry timestamp exists and is within REFRESH_SKEW seconds of expiring. */
	public static function is_expiring_soon( $now = null ) {
		$exp = self::get_expires_at();
		if ( $exp <= 0 ) {
			return false;
		}
		$ts = null === $now ? self::now_ts() : (int) $now;
		return $ts >= ( $exp - self::REFRESH_SKEW );
	}

	/** True when the refresh triad (client_id + client_secret + refresh_token) is present. */
	public static function has_refresh_triad( array $secrets ) {
		return trim( (string) ( $secrets['SOUNDCLOUD_CLIENT_ID'] ?? '' ) ) !== ''
			&& trim( (string) ( $secrets['SOUNDCLOUD_CLIENT_SECRET'] ?? '' ) ) !== ''
			&& trim( (string) ( $secrets['SOUNDCLOUD_REFRESH_TOKEN'] ?? '' ) ) !== '';
	}

	/** True when either SOUNDCLOUD_ACCESS_TOKEN or the full OAuth 2.1 refresh triad is configured. */
	public static function is_configured( callable $get_secret ) {
		$has = static function ( $name ) use ( $get_secret ) {
			return trim( (string) $get_secret( $name ) ) !== '';
		};
		return $has( 'SOUNDCLOUD_ACCESS_TOKEN' )
			|| ( $has( 'SOUNDCLOUD_REFRESH_TOKEN' ) && $has( 'SOUNDCLOUD_CLIENT_ID' ) && $has( 'SOUNDCLOUD_CLIENT_SECRET' ) );
	}

	/** Execute $fn under an exclusive process lock so concurrent runs cannot burn the single-use refresh token. */
	public static function with_lock( callable $fn ) {
		if ( is_callable( self::$lock_fn ) ) {
			return call_user_func( self::$lock_fn, $fn );
		}
		$lock_path = rtrim( sys_get_temp_dir(), '/\\' ) . '/aq-soundcloud-oauth.lock';
		$fp        = @fopen( $lock_path, 'c+' );
		if ( ! is_resource( $fp ) ) {
			return [
				'ok'    => false,
				'error' => 'SoundCloud OAuth token refresh could not open refresh lock.',
			];
		}
		@chmod( $lock_path, 0600 );
		if ( ! @flock( $fp, LOCK_EX ) ) {
			@fclose( $fp );
			return [
				'ok'    => false,
				'error' => 'SoundCloud OAuth token refresh could not acquire exclusive lock.',
			];
		}
		try {
			return $fn();
		} finally {
			@flock( $fp, LOCK_UN );
			@fclose( $fp );
		}
	}

	/**
	 * Refresh the SoundCloud OAuth 2.1 access token under an exclusive lock and atomically persist
	 * both the rotated single-use refresh token (first) and the new access token back to AQ Security.
	 *
	 * @param array         $secrets       Map containing SOUNDCLOUD_CLIENT_ID, SOUNDCLOUD_CLIENT_SECRET, SOUNDCLOUD_REFRESH_TOKEN.
	 * @param array         $extra_secrets Collected dynamically minted/rotated secrets for downstream scrubbing.
	 * @param callable|null $get_secret    Optional secret resolver re-queried after acquiring the lock (double-check).
	 * @param string        $stale_access  The access token that was empty, expiring, or rejected with 401.
	 * @return array{ok:bool,access_token?:string,rotated?:bool,reused?:bool,expires_in?:int,error?:string}
	 */
	public static function refresh( array $secrets, array &$extra_secrets = [], $get_secret = null, $stale_access = '' ) {
		$cid     = trim( (string) ( $secrets['SOUNDCLOUD_CLIENT_ID'] ?? '' ) );
		$csec    = trim( (string) ( $secrets['SOUNDCLOUD_CLIENT_SECRET'] ?? '' ) );
		$refresh = trim( (string) ( $secrets['SOUNDCLOUD_REFRESH_TOKEN'] ?? '' ) );
		if ( $cid === '' || $csec === '' || $refresh === '' ) {
			return [
				'ok'    => false,
				'error' => 'SoundCloud OAuth token refresh requires SOUNDCLOUD_CLIENT_ID, SOUNDCLOUD_CLIENT_SECRET, and SOUNDCLOUD_REFRESH_TOKEN.',
			];
		}

		$stale_access = trim( (string) $stale_access );

		return self::with_lock( static function () use ( $cid, $csec, $refresh, &$extra_secrets, $get_secret, $stale_access ) {
			$current_refresh = $refresh;

			// Double-check after acquiring the lock: another worker may have already rotated the
			// single-use refresh token and saved a fresh access token while we waited.
			if ( is_callable( $get_secret ) ) {
				$latest_refresh = trim( (string) call_user_func( $get_secret, 'SOUNDCLOUD_REFRESH_TOKEN' ) );
				$latest_access  = trim( (string) call_user_func( $get_secret, 'SOUNDCLOUD_ACCESS_TOKEN' ) );
				if ( $latest_refresh !== '' ) {
					$extra_secrets[] = $latest_refresh;
				}
				if ( $latest_access !== '' ) {
					$extra_secrets[] = $latest_access;
				}
				if (
					$latest_access !== ''
					&& ! self::is_expiring_soon()
					&& ( $latest_access !== $stale_access || ( $latest_refresh !== '' && $latest_refresh !== $refresh ) )
				) {
					return [
						'ok'           => true,
						'access_token' => $latest_access,
						'rotated'      => false,
						'reused'       => true,
					];
				}
				if ( $latest_refresh !== '' ) {
					$current_refresh = $latest_refresh;
				}
			}

			[ $rc, $rj ] = LyricVideoPublisher::http_full( 'POST', self::TOKEN_URL, [
				'headers' => [
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json; charset=utf-8',
				],
				'body' => http_build_query( [
					'grant_type'    => 'refresh_token',
					'client_id'     => $cid,
					'client_secret' => $csec,
					'refresh_token' => $current_refresh,
				], '', '&' ),
			] );

			$new_access = ( $rc >= 200 && $rc < 300 && is_array( $rj ) && ! empty( $rj['access_token'] ) )
				? trim( (string) $rj['access_token'] )
				: '';
			if ( $new_access === '' ) {
				$err = 'SoundCloud OAuth token refresh failed: ' . self::error_message( $rc, $rj );
				$err = LyricVideoPublisher::scrub_secrets( $err, array_merge( [ $csec, $refresh, $current_refresh, $stale_access ], $extra_secrets ) );
				return [
					'ok'    => false,
					'error' => $err,
				];
			}

			$extra_secrets[] = $new_access;

			// Persist the rotated single-use refresh token FIRST so it is never lost if a later write fails.
			$rotated     = false;
			$new_refresh = is_array( $rj ) ? trim( (string) ( $rj['refresh_token'] ?? '' ) ) : '';
			if ( $new_refresh !== '' ) {
				$extra_secrets[] = $new_refresh;
				if ( $new_refresh !== $current_refresh ) {
					$rotated = self::persist_secret( 'SOUNDCLOUD_REFRESH_TOKEN', $new_refresh );
				}
			}

			self::persist_secret( 'SOUNDCLOUD_ACCESS_TOKEN', $new_access );

			$expires_in = is_array( $rj ) ? (int) ( $rj['expires_in'] ?? 0 ) : 0;
			if ( $expires_in > 0 ) {
				self::set_expires_at( self::now_ts() + $expires_in );
			}

			return [
				'ok'           => true,
				'access_token' => $new_access,
				'rotated'      => $rotated,
				'expires_in'   => $expires_in,
			];
		} );
	}

	/** Extract a safe, bounded error message from a SoundCloud API or OAuth response. */
	public static function error_message( $code, $j ) {
		$first_err = ( is_array( $j ) && isset( $j['errors'][0] ) && is_array( $j['errors'][0] ) )
			? (string) ( $j['errors'][0]['error_message'] ?? $j['errors'][0]['message'] ?? '' )
			: '';
		$msg = $first_err !== ''
			? $first_err
			: ( is_array( $j ) ? (string) ( $j['error_description'] ?? $j['error'] ?? $j['message'] ?? '' ) : '' );
		$clean = trim( preg_replace( '/\s+/', ' ', strip_tags( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) ) ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $clean, 0, 240, 'UTF-8' );
		}
		return substr( $clean, 0, 240 );
	}

	/** Atomically persist a rotated credential to AQ Security (or test seam). */
	private static function persist_secret( $name, $value ) {
		$value = trim( (string) $value );
		if ( $value === '' ) {
			return false;
		}
		if ( is_callable( self::$persist_fn ) ) {
			return (bool) call_user_func( self::$persist_fn, (string) $name, $value );
		}
		if ( class_exists( '\\AQ\\LyricVideoPublisher' ) && is_callable( LyricVideoPublisher::$persist_secret ) ) {
			return (bool) call_user_func( LyricVideoPublisher::$persist_secret, (string) $name, $value );
		}
		if ( class_exists( '\\AQ\\Vault' ) && Vault::available() ) {
			$saved = Vault::set( (string) $name, $value );
			if ( $saved && class_exists( '\\AQ\\Watchdog' ) ) {
				Watchdog::accept_vault_change( 'SoundCloudOAuth: rotated ' . (string) $name );
			}
			return (bool) $saved;
		}
		return false;
	}
}
