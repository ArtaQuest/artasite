<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AQ_Session {
	public const SESSION_TTL      = 365 * DAY_IN_SECONDS;
	public const RENEW_BEFORE_TTL = 30 * DAY_IN_SECONDS;
	public const DEVICE_COOKIE    = 'aq_device_trust';

	public static function init(): void {
		// Do not filter auth_cookie_expiration. AQ\Auth already sets the member and admin
		// lifetimes; a second filter here would rewrite every session on the site.
		add_action( 'init', [ self::class, 'restore_from_device_cookie' ], 5 );
		add_action( 'init', [ self::class, 'maybe_renew_session' ], 20 );
		add_action( 'wp_logout', [ self::class, 'on_logout' ] );
		add_action( 'send_headers', [ self::class, 'send_cache_headers' ] );
	}

	public static function filter_cookie_expiration( int $expiration, int $user_id, bool $remember ): int {
		return $remember ? self::SESSION_TTL : $expiration;
	}

	public static function issue_session( int $user_id, bool $keep_signed_in = true ): void {
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, $keep_signed_in );
		update_user_meta( $user_id, '_aq_cookie_issued_at', time() );

		if ( $keep_signed_in && ! user_can( $user_id, 'manage_options' ) ) {
			self::set_device_cookie( $user_id );
		} else {
			self::clear_device_cookie();
		}
	}

	/**
	 * Parse and verify the HMAC-signed device trust cookie from $_COOKIE.
	 *
	 * @return array{uid:int,exp:int,gen:string}|null
	 */
	private static function parse_device_cookie(): ?array {
		if ( empty( $_COOKIE[ self::DEVICE_COOKIE ] ) ) {
			return null;
		}

		$raw   = (string) wp_unslash( $_COOKIE[ self::DEVICE_COOKIE ] );
		$parts = explode( '.', $raw, 2 );
		if ( count( $parts ) !== 2 ) {
			return null;
		}

		[ $b64, $sig ] = $parts;
		$payload_json = base64_decode( $b64, true );
		if ( $payload_json === false ) {
			return null;
		}

		$expected_sig = hash_hmac( 'sha256', $payload_json, wp_salt( 'auth' ) );
		if ( ! hash_equals( $expected_sig, $sig ) ) {
			return null;
		}

		$data = json_decode( $payload_json, true );
		if ( ! is_array( $data ) || empty( $data['uid'] ) || empty( $data['exp'] ) ) {
			return null;
		}

		return [
			'uid' => (int) $data['uid'],
			'exp' => (int) $data['exp'],
			'gen' => isset( $data['gen'] ) ? (string) $data['gen'] : '',
		];
	}

	/**
	 * True when the current request carries a valid, unexpired, non-admin device trust cookie
	 * matching $user_id and its current _aq_device_gen.
	 */
	public static function has_valid_device_cookie( int $user_id ): bool {
		if ( $user_id <= 0 || user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		$data = self::parse_device_cookie();
		if ( $data === null || $data['uid'] !== $user_id || time() > $data['exp'] ) {
			return false;
		}
		$stored = (string) get_user_meta( $user_id, '_aq_device_gen', true );
		return $data['gen'] !== '' && $stored !== '' && hash_equals( $stored, $data['gen'] );
	}

	public static function restore_from_device_cookie(): void {
		if ( is_user_logged_in() || empty( $_COOKIE[ self::DEVICE_COOKIE ] ) ) {
			return;
		}

		$data = self::parse_device_cookie();
		if ( $data === null ) {
			return;
		}

		if ( time() > $data['exp'] ) {
			self::clear_device_cookie();
			return;
		}

		$uid  = $data['uid'];
		$user = get_userdata( $uid );
		if ( ! ( $user instanceof \WP_User ) ) {
			return;
		}
		if ( user_can( $uid, 'manage_options' ) ) {
			self::clear_device_cookie();
			return;
		}
		$gen    = $data['gen'];
		$stored = (string) get_user_meta( $uid, '_aq_device_gen', true );
		if ( $gen === '' || $stored === '' || ! hash_equals( $stored, $gen ) ) {
			self::clear_device_cookie();
			return;
		}
		wp_set_current_user( $uid );
		wp_set_auth_cookie( $uid, true );
		update_user_meta( $uid, '_aq_cookie_issued_at', time() );
	}

	/** New random generation. Old device cookies fail hash_equals and cannot sign the member back in. */
	public static function rotate_device_gen( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		update_user_meta( $user_id, '_aq_device_gen', bin2hex( random_bytes( 16 ) ) );
	}

	private static function device_gen( int $user_id ): string {
		$gen = (string) get_user_meta( $user_id, '_aq_device_gen', true );
		if ( $gen === '' ) {
			$gen = bin2hex( random_bytes( 16 ) );
			update_user_meta( $user_id, '_aq_device_gen', $gen );
		}
		return $gen;
	}

	public static function on_logout(): void {
		$uid = (int) get_current_user_id();
		if ( $uid > 0 ) {
			self::rotate_device_gen( $uid );
		}
		self::clear_device_cookie();
	}

	public static function maybe_renew_session(): void {
		if ( ! is_user_logged_in() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$user_id   = get_current_user_id();
		$issued_at = (int) get_user_meta( $user_id, '_aq_cookie_issued_at', true );
		$age       = $issued_at > 0 ? ( time() - $issued_at ) : self::SESSION_TTL;

		if ( $age >= ( self::SESSION_TTL - self::RENEW_BEFORE_TTL ) ) {
			$last_check = (int) get_user_meta( $user_id, '_aq_renew_check', true );
			if ( ( time() - $last_check ) < DAY_IN_SECONDS ) {
				return;
			}
			update_user_meta( $user_id, '_aq_renew_check', time() );
			wp_set_auth_cookie( $user_id, true );
			update_user_meta( $user_id, '_aq_cookie_issued_at', time() );
			if ( ! empty( $_COOKIE[ self::DEVICE_COOKIE ] ) ) {
				self::set_device_cookie( $user_id );
			}
		}
	}

	public static function set_device_cookie( int $user_id ): void {
		if ( $user_id <= 0 || user_can( $user_id, 'manage_options' ) ) {
			if ( ! empty( $_COOKIE[ self::DEVICE_COOKIE ] ) ) {
				self::clear_device_cookie();
			}
			return;
		}
		$payload = wp_json_encode( [
			'uid' => $user_id,
			'exp' => time() + self::SESSION_TTL,
			'gen' => self::device_gen( $user_id ),
		] );
		$sig   = hash_hmac( 'sha256', (string) $payload, wp_salt( 'auth' ) );
		$token = base64_encode( (string) $payload ) . '.' . $sig;

		$_COOKIE[ self::DEVICE_COOKIE ] = $token;
		if ( ! headers_sent() ) {
			setcookie( self::DEVICE_COOKIE, $token, [
				'expires'  => time() + self::SESSION_TTL,
				'path'     => defined( 'COOKIEPATH' ) ? COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			] );
		}
	}

	public static function clear_device_cookie(): void {
		unset( $_COOKIE[ self::DEVICE_COOKIE ] );
		if ( ! headers_sent() ) {
			setcookie( self::DEVICE_COOKIE, '', [
				'expires'  => time() - HOUR_IN_SECONDS,
				'path'     => defined( 'COOKIEPATH' ) ? COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			] );
		}
	}

	public static function send_cache_headers(): void {
		if ( is_user_logged_in() || ! empty( $GLOBALS['aq_artacast_view'] ) ) {
			nocache_headers();
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate', true );
		}
	}
}

