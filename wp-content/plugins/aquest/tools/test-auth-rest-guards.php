<?php
/**
 * Standalone regression tests for #514:
 *   AQ_Auth_REST (/aquest/v1/auth/send-code & verify-code) must enforce:
 *     1. SeedProfiles::is_unclaimed() gate (403 unclaimed_profile) on send-code & verify-code.
 *     2. Per-IP caller burst/hourly limits, IP-independent per-email send cap,
 *        sitewide unknown-address ceiling (with Watchdog alert, not blocking known users),
 *        per-IP verify limit, and IP-independent escalating failure lockout + admin Watchdog alert.
 *     3. Auth::RESERVED_USERNAMES and Arta::is_reserved() on user creation (user_login,
 *        aq_handle, suggestedHandle) and complete_profile().
 *
 *   php wp-content/plugins/aquest/tools/test-auth-rest-guards.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['T_UID']       = 0;
	$GLOBALS['T_NEXT_UID']  = 100;
	$GLOBALS['T_USERS']     = array();
	$GLOBALS['T_ADMIN_IDS'] = array();
	$GLOBALS['T_META']      = array();
	$GLOBALS['T_TRANS']     = array();
	$GLOBALS['T_THROTTLE']  = array();
	$GLOBALS['T_MAILS']     = array();
	$GLOBALS['T_ALERTS']    = array();
	$GLOBALS['T_NOTIFY']    = array();
	$GLOBALS['T_MAILER']    = array();
	$GLOBALS['T_SESSIONS']  = array();

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}
		public function header( $key, $value ) { $this->headers[ $key ] = $value; }
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
	}

	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}

	class WP_REST_Request {
		private $params = array();
		public function __construct( $method = 'POST', $route = '' ) {}
		public function set_body_params( $params ) {
			$this->params = is_array( $params ) ? $params : array();
		}
		public function get_param( $key ) {
			return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
		}
	}

	class WP_User {
		public $ID;
		public $user_login;
		public $user_email;
		public $display_name;
		public $user_nicename;
		public function __construct( $id, $login, $email, $display_name = '' ) {
			$this->ID            = (int) $id;
			$this->user_login    = (string) $login;
			$this->user_email    = (string) $email;
			$this->display_name  = (string) $display_name;
			$this->user_nicename = strtolower( (string) $login );
		}
	}

	class AQ_Session {
		public static function issue_session( int $user_id, bool $keep = true ): void {
			$GLOBALS['T_SESSIONS'][] = array( 'user_id' => $user_id, 'keep' => $keep );
		}
	}

	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
	function sanitize_email( $email ) { return trim( strtolower( (string) $email ) ); }
	function is_email( $email ) { return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL ); }
	function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function sanitize_text_field( $str ) { return trim( strip_tags( (string) $str ) ); }
	function sanitize_user( $username, $strict = false ) {
		$u = strip_tags( (string) $username );
		return $strict ? preg_replace( '/[^a-zA-Z0-9 _.\-@]/', '', $u ) : $u;
	}
	function esc_url_raw( $url ) { return (string) $url; }
	function wp_create_nonce( $action = -1 ) { return 'nonce_' . $action; }
	function get_avatar_url( $uid, $args = array() ) { return 'https://example.test/avatar/' . (int) $uid; }
	function get_current_user_id() { return (int) $GLOBALS['T_UID']; }
	function get_transient( $key ) { return array_key_exists( $key, $GLOBALS['T_TRANS'] ) ? $GLOBALS['T_TRANS'][ $key ] : false; }
	function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['T_TRANS'][ $key ] = $value; return true; }
	function delete_transient( $key ) { unset( $GLOBALS['T_TRANS'][ $key ] ); return true; }
	function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? ''; }
	function update_user_meta( $uid, $key, $val ) { $GLOBALS['T_META'][ (int) $uid ][ $key ] = $val; return true; }
	function delete_user_meta( $uid, $key ) { unset( $GLOBALS['T_META'][ (int) $uid ][ $key ] ); return true; }
	function get_user_by( $field, $value ) {
		foreach ( $GLOBALS['T_USERS'] as $u ) {
			if ( $field === 'email' && strtolower( $u->user_email ) === strtolower( (string) $value ) ) {
				return $u;
			}
			if ( $field === 'id' && (int) $u->ID === (int) $value ) {
				return $u;
			}
			if ( $field === 'slug' && strtolower( $u->user_nicename ) === strtolower( (string) $value ) ) {
				return $u;
			}
			if ( $field === 'login' && strtolower( $u->user_login ) === strtolower( (string) $value ) ) {
				return $u;
			}
		}
		return false;
	}
	function get_users( $args = array() ) {
		$exclude = array_map( 'intval', (array) ( $args['exclude'] ?? array() ) );
		$mq      = $args['meta_query'][0] ?? null;
		$out     = array();
		foreach ( $GLOBALS['T_USERS'] as $uid => $u ) {
			if ( in_array( (int) $uid, $exclude, true ) ) {
				continue;
			}
			if ( is_array( $mq ) && isset( $mq['key'], $mq['value'] ) ) {
				$mv   = (string) ( $GLOBALS['T_META'][ (int) $uid ][ $mq['key'] ] ?? '' );
				$vals = array_map( 'strtolower', (array) $mq['value'] );
				if ( ! in_array( strtolower( $mv ), $vals, true ) ) {
					continue;
				}
			}
			$out[] = ( ( $args['fields'] ?? '' ) === 'ID' ) ? (int) $uid : $u;
			if ( ! empty( $args['number'] ) && count( $out ) >= (int) $args['number'] ) {
				break;
			}
		}
		return $out;
	}
	function username_exists( $username ) {
		foreach ( $GLOBALS['T_USERS'] as $u ) {
			if ( strtolower( $u->user_login ) === strtolower( (string) $username ) ) {
				return $u->ID;
			}
		}
		return false;
	}
	function wp_insert_user( $data ) {
		$id = $GLOBALS['T_NEXT_UID']++;
		$u  = new WP_User(
			$id,
			$data['user_login'] ?? ( 'user' . $id ),
			$data['user_email'] ?? '',
			$data['display_name'] ?? ''
		);
		$GLOBALS['T_USERS'][ $id ] = $u;
		return $id;
	}
	function wp_update_user( $data ) {
		$id = (int) ( $data['ID'] ?? 0 );
		if ( isset( $GLOBALS['T_USERS'][ $id ] ) && isset( $data['display_name'] ) ) {
			$GLOBALS['T_USERS'][ $id ]->display_name = (string) $data['display_name'];
		}
		return $id;
	}
	function wp_generate_password( $length = 12, $special = true, $extra = false ) {
		return substr( str_repeat( 'abcdef0123456789', 4 ), 0, (int) $length );
	}
	function wp_hash_password( $pw ) { return 'hash:' . (string) $pw; }
	function wp_check_password( $pw, $hash ) { return hash_equals( (string) $hash, 'hash:' . (string) $pw ); }
	function wp_mail( $to, $subject, $body, $headers = array() ) {
		$code = '';
		if ( preg_match( '/\b(\d{6})\b/', (string) $body, $m ) ) {
			$code = $m[1];
		}
		$GLOBALS['T_MAILS'][] = array( 'to' => $to, 'subject' => $subject, 'body' => $body, 'code' => $code );
		return true;
	}
	function user_can( $user, $cap ) {
		$uid = $user instanceof WP_User ? (int) $user->ID : (int) $user;
		return $cap === 'manage_options' && in_array( $uid, $GLOBALS['T_ADMIN_IDS'], true );
	}
}

namespace AQ {
	final class Rest {
		public static function throttle( $bucket, $limit = 30, $window = 60 ) {
			$ip  = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
			$key = $bucket . '|' . $ip;
			$n   = (int) ( $GLOBALS['T_THROTTLE'][ $key ] ?? 0 );
			if ( $n >= (int) $limit ) {
				return true;
			}
			$GLOBALS['T_THROTTLE'][ $key ] = $n + 1;
			return false;
		}
	}

	final class Watchdog {
		public static function alert( $key, $subject, $body, $critical = false ) {
			$GLOBALS['T_ALERTS'][] = array(
				'key'      => $key,
				'subject'  => $subject,
				'body'     => $body,
				'critical' => (bool) $critical,
			);
		}
	}

	final class Notify {
		public static function push( $uid, $type, $title, $body, $url = '', $ref = '' ) {
			$GLOBALS['T_NOTIFY'][] = array( 'uid' => $uid, 'type' => $type, 'title' => $title );
		}
	}

	final class Mailer {
		public static function send( $template, $to, $vars = array() ) {
			$GLOBALS['T_MAILER'][] = array( 'template' => $template, 'to' => $to, 'vars' => $vars );
			return true;
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Arta.php';
	require_once dirname( __DIR__ ) . '/src/SeedProfiles.php';
	require_once dirname( __DIR__ ) . '/src/Auth.php';
	require_once dirname( __DIR__ ) . '/artacast/class-aq-auth-rest.php';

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

	$reset = function () {
		$GLOBALS['T_UID']       = 0;
		$GLOBALS['T_NEXT_UID']  = 100;
		$GLOBALS['T_USERS']     = array();
		$GLOBALS['T_ADMIN_IDS'] = array();
		$GLOBALS['T_META']      = array();
		$GLOBALS['T_TRANS']     = array();
		$GLOBALS['T_THROTTLE']  = array();
		$GLOBALS['T_MAILS']     = array();
		$GLOBALS['T_ALERTS']    = array();
		$GLOBALS['T_NOTIFY']    = array();
		$GLOBALS['T_MAILER']    = array();
		$GLOBALS['T_SESSIONS']  = array();
		$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
	};

	$send_req = function ( string $email, string $mode = 'signin' ) {
		$req = new WP_REST_Request( 'POST', '/aquest/v1/auth/send-code' );
		$req->set_body_params( array( 'email' => $email, 'mode' => $mode ) );
		return \AQ_Auth_REST::send_code( $req );
	};

	$verify_req = function ( string $email, string $code, string $mode = 'signin' ) {
		$req = new WP_REST_Request( 'POST', '/aquest/v1/auth/verify-code' );
		$req->set_body_params( array( 'email' => $email, 'code' => $code, 'mode' => $mode ) );
		return \AQ_Auth_REST::verify_code( $req );
	};

	// ── 1. SeedProfiles::is_unclaimed() gate on send_code and verify_code ──────────────────────
	$reset();
	$unclaimed_id = wp_insert_user( array(
		'user_login'   => 'seeded_ig_user',
		'user_email'   => 'seeded@example.com',
		'display_name' => 'Seeded User',
	) );
	update_user_meta( $unclaimed_id, 'aq_claim_status', 'unclaimed' );

	$r_send = $send_req( 'seeded@example.com' );
	$ok(
		is_wp_error( $r_send )
		&& $r_send->get_error_code() === 'unclaimed_profile'
		&& ( $r_send->get_error_data()['status'] ?? 0 ) === 403
		&& count( $GLOBALS['T_MAILS'] ) === 0,
		'send_code blocks unclaimed SeedProfile with 403 unclaimed_profile and sends no mail'
	);

	// Even if an OTP transient existed, verify_code must still block unclaimed profiles.
	set_transient( 'aq_otp_' . md5( 'seeded@example.com' ), array(
		'hash'         => wp_hash_password( '123456' ),
		'mode'         => 'signin',
		'keepSignedIn' => true,
		'tries'        => 0,
	), 600 );
	$r_ver = $verify_req( 'seeded@example.com', '123456' );
	$ok(
		is_wp_error( $r_ver )
		&& $r_ver->get_error_code() === 'unclaimed_profile'
		&& ( $r_ver->get_error_data()['status'] ?? 0 ) === 403
		&& count( $GLOBALS['T_SESSIONS'] ) === 0,
		'verify_code blocks unclaimed SeedProfile with 403 unclaimed_profile and issues no session'
	);

	// Claimed profile succeeds normally.
	update_user_meta( $unclaimed_id, 'aq_claim_status', 'claimed' );
	$r_claimed_send = $send_req( 'seeded@example.com' );
	$claimed_code   = $GLOBALS['T_MAILS'][0]['code'] ?? '';
	$r_claimed_ver  = $verify_req( 'seeded@example.com', $claimed_code );
	$ok(
		$r_claimed_send instanceof WP_REST_Response
		&& $r_claimed_send->get_status() === 200
		&& $r_claimed_ver instanceof WP_REST_Response
		&& $r_claimed_ver->get_status() === 200
		&& count( $GLOBALS['T_SESSIONS'] ) === 1,
		'claimed SeedProfile is allowed through send_code and verify_code'
	);

	// ── 2. Per-IP caller burst limit across varying emails ─────────────────────────────────────
	$reset();
	$blocked_at = 0;
	for ( $i = 1; $i <= \AQ\Auth::CALLER_BURST + 2; $i++ ) {
		$res = $send_req( "victim{$i}@example.com", 'signup' );
		if ( is_wp_error( $res ) && $res->get_error_code() === 'rate_limited' ) {
			$blocked_at = $i;
			break;
		}
	}
	$ok(
		$blocked_at === \AQ\Auth::CALLER_BURST + 1,
		'send_code enforces per-IP caller burst cap (' . \AQ\Auth::CALLER_BURST . ') even when varying email'
	);

	// Hourly per-IP caller throttle (code_caller)
	$reset();
	$GLOBALS['T_THROTTLE'][ 'code_caller|' . $_SERVER['REMOTE_ADDR'] ] = \AQ\Auth::CALLER_PER_HOUR;
	$r_hourly = $send_req( 'hourly@example.com', 'signup' );
	$ok(
		is_wp_error( $r_hourly )
		&& $r_hourly->get_error_code() === 'rate_limited'
		&& ( $r_hourly->get_error_data()['status'] ?? 0 ) === 429,
		'send_code enforces per-IP hourly code_caller throttle'
	);

	// ── 3. IP-independent per-email send cap across rotating IPs ───────────────────────────────
	$reset();
	$cap_blocked = null;
	for ( $i = 1; $i <= \AQ\Auth::MAX_SENDS + 1; $i++ ) {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . $i;
		$res = $send_req( 'target@example.com', 'signin' );
		if ( is_wp_error( $res ) ) {
			$cap_blocked = $res;
			break;
		}
	}
	$ok(
		is_wp_error( $cap_blocked )
		&& $cap_blocked->get_error_code() === 'send_cap'
		&& ( $cap_blocked->get_error_data()['status'] ?? 0 ) === 429
		&& count( $GLOBALS['T_MAILS'] ) === \AQ\Auth::MAX_SENDS,
		'send_code enforces IP-independent MAX_SENDS (' . \AQ\Auth::MAX_SENDS . ') across rotating IPs'
	);

	// ── 4. Sitewide unknown-address ceiling + Watchdog alert, known user unaffected ────────────
	$reset();
	$known_uid = wp_insert_user( array(
		'user_login'   => 'known_member',
		'user_email'   => 'member@example.com',
		'display_name' => 'Known Member',
	) );
	$global_key = 'aq_mail_h_' . gmdate( 'YmdH' );
	set_transient( $global_key, \AQ\Auth::GLOBAL_SENDS, 2 * HOUR_IN_SECONDS );

	$r_stranger = $send_req( 'stranger@example.com', 'signup' );
	$ok(
		is_wp_error( $r_stranger )
		&& $r_stranger->get_error_code() === 'rate_limited'
		&& count( $GLOBALS['T_MAILS'] ) === 0
		&& count( $GLOBALS['T_ALERTS'] ) === 1
		&& $GLOBALS['T_ALERTS'][0]['key'] === 'auth_mail_ceiling',
		'send_code blocks unknown address at GLOBAL_SENDS ceiling and triggers Watchdog auth_mail_ceiling'
	);

	$r_known = $send_req( 'member@example.com', 'signin' );
	$ok(
		$r_known instanceof WP_REST_Response
		&& $r_known->get_status() === 200
		&& count( $GLOBALS['T_MAILS'] ) === 1,
		'known registered member is NOT blocked by unknown-address GLOBAL_SENDS ceiling'
	);

	// ── 5. Per-IP verify_ip throttle ───────────────────────────────────────────────────────────
	$reset();
	$GLOBALS['T_THROTTLE'][ 'verify_ip|' . $_SERVER['REMOTE_ADDR'] ] = \AQ\Auth::VERIFY_IP_PER_10M;
	$r_vip = $verify_req( 'someone@example.com', '123456' );
	$ok(
		is_wp_error( $r_vip )
		&& $r_vip->get_error_code() === 'rate_limited'
		&& ( $r_vip->get_error_data()['status'] ?? 0 ) === 429,
		'verify_code enforces per-IP verify_ip throttle'
	);

	// ── 6. IP-independent escalating lockout + admin Watchdog alert + correct code wins ────────
	$reset();
	$admin_uid = wp_insert_user( array(
		'user_login'   => 'site_operator',
		'user_email'   => 'operator@example.com',
		'display_name' => 'Site Operator',
	) );
	$GLOBALS['T_ADMIN_IDS'][] = $admin_uid;

	// Issue fresh codes as needed and send MAX_FAILS wrong guesses from rotating IPs.
	$otp_key = 'aq_otp_' . md5( 'operator@example.com' );
	for ( $i = 1; $i <= \AQ\Auth::MAX_FAILS; $i++ ) {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . $i;
		if ( ! get_transient( $otp_key ) ) {
			set_transient( $otp_key, array(
				'hash'         => wp_hash_password( '654321' ),
				'mode'         => 'signin',
				'keepSignedIn' => true,
				'tries'        => 0,
			), 600 );
			delete_transient( 'aq_otp_tries_' . md5( 'operator@example.com' ) );
		}
		$verify_req( 'operator@example.com', '000000' );
	}

	$lock_rem = \AQ\Auth::lock_remaining( 'operator@example.com' );
	$admin_alerted = false;
	foreach ( $GLOBALS['T_ALERTS'] as $a ) {
		if ( $a['key'] === 'auth_admin_lock' ) {
			$admin_alerted = true;
		}
	}
	$ok(
		$lock_rem > 0 && $lock_rem <= \AQ\Auth::BASE_LOCK && $admin_alerted,
		'verify_code triggers IP-independent cooldown lock and Watchdog auth_admin_lock after MAX_FAILS'
	);

	// Subsequent wrong guess from a brand-new IP is rejected as locked.
	$_SERVER['REMOTE_ADDR'] = '203.0.113.200';
	set_transient( $otp_key, array(
		'hash'         => wp_hash_password( '654321' ),
		'mode'         => 'signin',
		'keepSignedIn' => true,
		'tries'        => 0,
	), 600 );
	delete_transient( 'aq_otp_tries_' . md5( 'operator@example.com' ) );
	$r_locked = $verify_req( 'operator@example.com', '111111' );
	$ok(
		is_wp_error( $r_locked )
		&& $r_locked->get_error_code() === 'locked'
		&& ( $r_locked->get_error_data()['status'] ?? 0 ) === 429,
		'subsequent wrong guess during cooldown lock returns 429 locked even from a new IP'
	);

	// Correct code still wins during cooldown lock and clears the lock.
	$r_good = $verify_req( 'operator@example.com', '654321' );
	$ok(
		$r_good instanceof WP_REST_Response
		&& $r_good->get_status() === 200
		&& \AQ\Auth::lock_remaining( 'operator@example.com' ) === 0,
		'correct code still signs in during cooldown lock and clears failure lock'
	);

	// ── 7. Reserved usernames & Arta::is_reserved() on user creation ───────────────────────────
	$reset();
	$reserved_emails = array( 'admin@example.com', 'support@example.com', 'arta@example.com', 'arta_bot@example.com' );
	$all_safe        = true;
	$display_safe    = true;
	foreach ( $reserved_emails as $idx => $em ) {
		$_SERVER['REMOTE_ADDR'] = '192.0.2.' . ( $idx + 1 );
		$send_res = $send_req( $em, 'signup' );
		$mail     = end( $GLOBALS['T_MAILS'] );
		$ver_res  = $verify_req( $em, $mail['code'], 'signup' );
		if ( ! ( $ver_res instanceof WP_REST_Response ) || $ver_res->get_status() !== 200 ) {
			$all_safe = false;
			break;
		}
		$data    = $ver_res->get_data();
		$uid     = (int) ( $data['user']['id'] ?? 0 );
		$created = get_user_by( 'id', $uid );
		$login   = strtolower( (string) $created->user_login );
		$handle  = ltrim( strtolower( (string) ( $data['user']['handle'] ?? '' ) ), '@' );
		$sugg    = ltrim( strtolower( (string) ( $data['user']['suggestedHandle'] ?? '' ) ), '@' );
		if ( (string) $created->display_name !== 'Quester' ) {
			$display_safe = false;
		}
		foreach ( array( $login, $handle, $sugg ) as $val ) {
			$norm = str_replace( array( '.', '_' ), '-', $val );
			if (
				in_array( $val, \AQ\Auth::RESERVED_USERNAMES, true )
				|| in_array( $norm, \AQ\Auth::RESERVED_USERNAMES, true )
				|| \AQ\Arta::is_reserved( $val )
				|| \AQ\Arta::is_reserved( $norm )
			) {
				$all_safe = false;
			}
		}
	}
	$ok(
		$all_safe && $display_safe,
		'verify_code never assigns reserved names to user_login, aq_handle, suggestedHandle, or display_name'
	);

	// ── 8. complete_profile rejects reserved handles (including leading/trailing underscores) ──
	$GLOBALS['T_UID'] = 100;
	$cp_blocked       = true;
	foreach ( array( '@admin', '@support', '@arta', '@arta_bot', '@_admin_', '@_arta_' ) as $bad_h ) {
		$req = new WP_REST_Request( 'POST', '/aquest/v1/auth/complete-profile' );
		$req->set_body_params( array(
			'displayName' => 'Test Member',
			'handle'      => $bad_h,
			'dob'         => '1995-05-15',
		) );
		$res = \AQ_Auth_REST::complete_profile( $req );
		if ( ! is_wp_error( $res ) || $res->get_error_code() !== 'reserved_handle' ) {
			$cp_blocked = false;
		}
	}
	$ok(
		$cp_blocked,
		'complete_profile rejects Auth::RESERVED_USERNAMES, Arta::is_reserved(), and @_admin_/@_arta_ with reserved_handle'
	);

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
