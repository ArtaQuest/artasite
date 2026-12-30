<?php
/**
 * Standalone regression tests for security/auth bug #513:
 *   1. AQ\Sessions::revoke() and revoke_others() rotate _aq_device_gen so revoked devices
 *      holding an aq_device_trust cookie cannot silently re-authenticate, while preserving
 *      a fresh device cookie for the current device when appropriate.
 *   2. AQ_Session::set_device_cookie() and restore_from_device_cookie() refuse to issue or
 *      restore aq_device_trust cookies for administrators (manage_options), preserving
 *      Auth::admin_cookie_cap()'s 72-hour idle limit.
 *
 *   php wp-content/plugins/aquest/tools/test-session-revoke-devgen.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['T_CURRENT_UID']   = 0;
	$GLOBALS['T_AUTH_COOKIES']  = [];
	$GLOBALS['T_META']          = [];
	$GLOBALS['T_USERS']         = [];
	$GLOBALS['T_ADMINS']        = [ 1 => true ];
	$GLOBALS['T_SESSION_TOKEN'] = '';
	$GLOBALS['T_DESTROYED_ALL'] = false;

	class WP_User {
		public $ID;
		public function __construct( int $id ) { $this->ID = $id; }
	}

	class WP_Session_Tokens {
		private $uid;
		private function __construct( int $uid ) { $this->uid = $uid; }
		public static function get_instance( int $uid ): self { return new self( $uid ); }
		public function destroy_others( string $token ): void {
			$verifier = hash( 'sha256', $token );
			$map      = $GLOBALS['T_META'][ $this->uid ]['session_tokens'] ?? [];
			if ( is_array( $map ) && isset( $map[ $verifier ] ) ) {
				$GLOBALS['T_META'][ $this->uid ]['session_tokens'] = [ $verifier => $map[ $verifier ] ];
			} else {
				$GLOBALS['T_META'][ $this->uid ]['session_tokens'] = [];
			}
		}
	}

	class T_Req {
		private $params;
		public function __construct( array $params = [] ) { $this->params = $params; }
		public function get_param( string $k ) { return $this->params[ $k ] ?? null; }
	}

	function wp_set_current_user( $uid ) { $GLOBALS['T_CURRENT_UID'] = (int) $uid; }
	function get_current_user_id() { return (int) $GLOBALS['T_CURRENT_UID']; }
	function is_user_logged_in() { return (int) $GLOBALS['T_CURRENT_UID'] > 0; }
	function wp_set_auth_cookie( $uid, $remember = false ) {
		$GLOBALS['T_AUTH_COOKIES'][] = [ 'uid' => (int) $uid, 'remember' => (bool) $remember ];
	}
	function get_user_meta( $uid, $key, $single = false ) {
		$val = $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
		return $single ? $val : [ $val ];
	}
	function update_user_meta( $uid, $key, $val ) {
		$GLOBALS['T_META'][ (int) $uid ][ $key ] = $val;
		return true;
	}
	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['T_META'][ (int) $uid ][ $key ] );
		return true;
	}
	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
	}
	function user_can( $uid, $cap ) {
		return $cap === 'manage_options' && ! empty( $GLOBALS['T_ADMINS'][ (int) $uid ] );
	}
	function wp_unslash( $v ) { return $v; }
	function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function is_ssl() { return true; }
	function wp_get_session_token() { return (string) $GLOBALS['T_SESSION_TOKEN']; }
	function wp_destroy_other_sessions() { $GLOBALS['T_DESTROYED_ALL'] = true; }
}

namespace AQ {
	final class Rest {
		public static $uid = 0;
		public static function uid() { return self::$uid; }
		public static function throttle( $b, $l = 30, $w = 60 ) { return false; }
		public static function p( $req, $k, $d = '' ) { $v = $req->get_param( $k ); return $v === null ? $d : $v; }
		public static function err( $code, $msg, $status = 400 ) { return [ 'error' => $code, 'message' => $msg, 'status' => $status ]; }
	}
	final class Notify {
		public static $log = [];
		public static function push( ...$a ) { self::$log[] = $a; }
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/artacast/class-aq-session.php';
	require_once dirname( __DIR__ ) . '/src/Sessions.php';

	$passes = 0;
	$fails  = 0;
	$ok = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$member_id = 42;
	$admin_id  = 1;
	$GLOBALS['T_USERS'][ $member_id ] = new WP_User( $member_id );
	$GLOBALS['T_USERS'][ $admin_id ]  = new WP_User( $admin_id );

	// 1. Member issue_session sets device cookie and _aq_device_gen; restore works while logged out.
	$_COOKIE = [];
	\AQ_Session::issue_session( $member_id, true );
	$gen1    = (string) get_user_meta( $member_id, '_aq_device_gen', true );
	$cookie1 = (string) ( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ?? '' );
	$ok( $gen1 !== '' && $cookie1 !== '', 'Member issue_session sets _aq_device_gen and aq_device_trust cookie' );

	$GLOBALS['T_CURRENT_UID']  = 0;
	$GLOBALS['T_AUTH_COOKIES'] = [];
	\AQ_Session::restore_from_device_cookie();
	$ok( $GLOBALS['T_CURRENT_UID'] === $member_id && count( $GLOBALS['T_AUTH_COOKIES'] ) === 1, 'Member valid aq_device_trust cookie restores session' );

	// 2. Sessions::revoke() on another session rotates _aq_device_gen, invalidates old cookie, and re-issues for current device.
	$cur_token   = 'current-device-token';
	$other_token = 'compromised-device-token';
	$cur_ver     = hash( 'sha256', $cur_token );
	$other_ver   = hash( 'sha256', $other_token );
	$future      = time() + 86400;
	update_user_meta( $member_id, 'session_tokens', [
		$cur_ver   => [ 'expiration' => $future ],
		$other_ver => [ 'expiration' => $future ],
	] );
	\AQ\Rest::$uid              = $member_id;
	$GLOBALS['T_CURRENT_UID']   = $member_id;
	$GLOBALS['T_SESSION_TOKEN'] = $cur_token;
	$_COOKIE[ \AQ_Session::DEVICE_COOKIE ] = $cookie1; // current device holds valid cookie1

	$rev_res = \AQ\Sessions::revoke( new T_Req( [ 'id' => $other_ver ] ) );
	$gen2    = (string) get_user_meta( $member_id, '_aq_device_gen', true );
	$cookie2 = (string) ( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ?? '' );
	$ok( ! empty( $rev_res['ok'] ) && empty( $rev_res['was_current'] ), 'Sessions::revoke() succeeds for other session' );
	$ok( $gen2 !== '' && $gen2 !== $gen1, 'Sessions::revoke() rotates _aq_device_gen' );
	$ok( $cookie2 !== '' && $cookie2 !== $cookie1, 'Sessions::revoke() re-issues fresh device cookie for current device' );

	// Revoked device tries to restore with old cookie1 -> must fail and clear cookie.
	$GLOBALS['T_CURRENT_UID']  = 0;
	$GLOBALS['T_AUTH_COOKIES'] = [];
	$_COOKIE[ \AQ_Session::DEVICE_COOKIE ] = $cookie1;
	\AQ_Session::restore_from_device_cookie();
	$ok( $GLOBALS['T_CURRENT_UID'] === 0 && empty( $GLOBALS['T_AUTH_COOKIES'] ) && empty( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ), 'Revoked device old aq_device_trust cookie cannot re-authenticate after revoke()' );

	// Current device with fresh cookie2 can still restore.
	$_COOKIE[ \AQ_Session::DEVICE_COOKIE ] = $cookie2;
	\AQ_Session::restore_from_device_cookie();
	$ok( $GLOBALS['T_CURRENT_UID'] === $member_id, 'Current device re-issued cookie2 still restores after revoking other session' );

	// 3. Sessions::revoke_others() rotates _aq_device_gen and re-issues current cookie only if current device had one.
	$third_ver = hash( 'sha256', 'third-device-token' );
	update_user_meta( $member_id, 'session_tokens', [
		$cur_ver   => [ 'expiration' => $future ],
		$third_ver => [ 'expiration' => $future ],
	] );
	$_COOKIE[ \AQ_Session::DEVICE_COOKIE ] = $cookie2;
	$ro_res  = \AQ\Sessions::revoke_others( new T_Req() );
	$gen3    = (string) get_user_meta( $member_id, '_aq_device_gen', true );
	$cookie3 = (string) ( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ?? '' );
	$ok( ! empty( $ro_res['ok'] ) && $gen3 !== '' && $gen3 !== $gen2, 'Sessions::revoke_others() rotates _aq_device_gen' );
	$ok( $cookie3 !== '' && $cookie3 !== $cookie2, 'Sessions::revoke_others() re-issues fresh cookie when current device held valid cookie' );

	// Old cookie2 is now invalid.
	$GLOBALS['T_CURRENT_UID']  = 0;
	$GLOBALS['T_AUTH_COOKIES'] = [];
	$_COOKIE[ \AQ_Session::DEVICE_COOKIE ] = $cookie2;
	\AQ_Session::restore_from_device_cookie();
	$ok( $GLOBALS['T_CURRENT_UID'] === 0 && empty( $GLOBALS['T_AUTH_COOKIES'] ), 'Old aq_device_trust cookie cannot re-authenticate after revoke_others()' );

	// revoke_others() when current device has NO device cookie must rotate gen and NOT mint a new cookie.
	$GLOBALS['T_CURRENT_UID'] = $member_id;
	$_COOKIE                  = [];
	\AQ\Sessions::revoke_others( new T_Req() );
	$gen4 = (string) get_user_meta( $member_id, '_aq_device_gen', true );
	$ok( $gen4 !== '' && $gen4 !== $gen3 && empty( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ), 'Sessions::revoke_others() rotates gen without minting cookie when current device had none' );

	// 4. Sessions::revoke() targeting current session rotates gen and clears current device cookie.
	$_COOKIE = [];
	\AQ_Session::set_device_cookie( $member_id );
	$gen_before_self = (string) get_user_meta( $member_id, '_aq_device_gen', true );
	update_user_meta( $member_id, 'session_tokens', [ $cur_ver => [ 'expiration' => $future ] ] );
	$self_res = \AQ\Sessions::revoke( new T_Req( [ 'id' => $cur_ver ] ) );
	$gen_after_self = (string) get_user_meta( $member_id, '_aq_device_gen', true );
	$ok( ! empty( $self_res['was_current'] ) && $gen_after_self !== $gen_before_self && empty( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ), 'Sessions::revoke() on current session rotates gen and clears device cookie' );

	// 5. Admin (manage_options) never receives aq_device_trust cookie and cannot restore from one.
	$_COOKIE = [];
	\AQ_Session::issue_session( $admin_id, true );
	$ok( empty( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ), 'Admin issue_session(keepSignedIn=true) does not set aq_device_trust cookie' );

	\AQ_Session::set_device_cookie( $admin_id );
	$ok( empty( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ), 'Admin set_device_cookie() refuses to issue aq_device_trust cookie' );

	// Simulate a pre-existing validly signed aq_device_trust cookie for the admin.
	$admin_gen = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	update_user_meta( $admin_id, '_aq_device_gen', $admin_gen );
	$admin_payload = wp_json_encode( [
		'uid' => $admin_id,
		'exp' => time() + DAY_IN_SECONDS,
		'gen' => $admin_gen,
	] );
	$admin_cookie = base64_encode( (string) $admin_payload ) . '.' . hash_hmac( 'sha256', (string) $admin_payload, wp_salt( 'auth' ) );
	$GLOBALS['T_CURRENT_UID']  = 0;
	$GLOBALS['T_AUTH_COOKIES'] = [];
	$_COOKIE[ \AQ_Session::DEVICE_COOKIE ] = $admin_cookie;
	\AQ_Session::restore_from_device_cookie();
	$ok( $GLOBALS['T_CURRENT_UID'] === 0 && empty( $GLOBALS['T_AUTH_COOKIES'] ) && empty( $_COOKIE[ \AQ_Session::DEVICE_COOKIE ] ), 'Admin restore_from_device_cookie() refuses restoration and clears cookie' );

	echo "\nSummary: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
