<?php
/**
 * Standalone offline unit-test harness for Unclaimed Profiles, Instagram Claiming,
 * Required DOB Gate, Follower Recommendations, and Immediate KVKK Deletion with
 * Google Drive Archival (issue #383).
 *
 * No WordPress, no database, no network: stubs only the minimal WP functions and
 * in-memory user/meta/transient stores needed to exercise the real AQ classes.
 *
 * Run: php wp-content/plugins/aquest/tools/test-seed-profiles.php
 * Exit codes: 0 = pass, 1 = fail.
 */

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}

	// ── Minimal WordPress stubs (in-memory users, meta, transients, wpdb, REST) ──
	$GLOBALS['__aq_users']      = [];
	$GLOBALS['__aq_next_uid']   = 100;
	$GLOBALS['__aq_meta']       = [];
	$GLOBALS['__aq_transients'] = [];
	$GLOBALS['__aq_options']    = [];
	$GLOBALS['__aq_uid']        = 0;
	$GLOBALS['__aq_is_admin']   = false;
	$GLOBALS['__aq_logged_out'] = false;

	final class T_SeedProfiles_Wpdb {
		public $prefix   = 'wp_';
		public $users    = 'wp_users';
		public $usermeta = 'wp_usermeta';
		public function prepare( $sql, ...$args ) { return (string) $sql; }
		public function query( $sql ) { return 0; }
		public function get_var( $sql ) { return null; }
		public function get_col( $sql, $x = 0 ) { return []; }
		public function get_row( $sql, $output = ARRAY_A ) { return null; }
		public function get_results( $sql, $output = ARRAY_A ) { return []; }
		public function insert( $table, $data ) { return 1; }
		public function delete( $table, $where ) { return 0; }
		public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
		public function update( $table, $data, $where ) {
			if ( $table === $this->users && isset( $where['ID'] ) ) {
				$uid = (int) $where['ID'];
				if ( isset( $GLOBALS['__aq_users'][ $uid ] ) ) {
					foreach ( (array) $data as $k => $v ) {
						$GLOBALS['__aq_users'][ $uid ]->$k = (string) $v;
					}
					return 1;
				}
			}
			return 0;
		}
	}
	$GLOBALS['wpdb'] = new T_SeedProfiles_Wpdb();

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			public $code;
			public $message;
			public $data;
			public function __construct( $code = '', $message = '', $data = '' ) {
				$this->code    = (string) $code;
				$this->message = (string) $message;
				$this->data    = $data;
			}
			public function get_error_code()    { return $this->code; }
			public function get_error_message() { return $this->message; }
			public function get_error_data()    { return $this->data; }
		}
	}

	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			public $data;
			public $status;
			public $headers;
			public function __construct( $data = null, $status = 200, $headers = [] ) {
				$this->data    = $data;
				$this->status  = (int) $status;
				$this->headers = (array) $headers;
			}
			public function get_status()  { return $this->status; }
			public function get_data()    { return $this->data; }
			public function get_headers() { return $this->headers; }
		}
	}

	if ( ! class_exists( 'WP_REST_Request' ) ) {
		class WP_REST_Request {
			private $params;
			private $method;
			public function __construct( $method = 'GET', $params = [] ) {
				$this->method = strtoupper( (string) $method );
				$this->params = (array) $params;
			}
			public function get_method()      { return $this->method; }
			public function get_params()      { return $this->params; }
			public function get_json_params() { return $this->params; }
			public function get_param( $k )   { return $this->params[ $k ] ?? null; }
			public function get_header( $k )  { return ''; }
		}
	}

	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
	function wp_unslash( $v ) { return $v; }
	function absint( $v ) { return abs( (int) $v ); }
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
	function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t]+/', ' ', strip_tags( (string) $s ) ) ); }
	function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9\-]+/', '-', strtolower( (string) $s ) ), '-' ); }
	function sanitize_user( $s, $strict = false ) { return preg_replace( '/[^a-zA-Z0-9._\-@ ]/', '', (string) $s ); }
	function esc_url_raw( $u ) { return trim( (string) $u ); }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
	function is_email( $e ) { return (bool) filter_var( (string) $e, FILTER_VALIDATE_EMAIL ); }
	function home_url( $path = '' ) { return 'https://artaquest.com' . ( $path !== '' && $path[0] !== '/' ? '/' : '' ) . $path; }
	function site_url( $path = '' ) { return home_url( $path ); }
	function wp_generate_password( $len = 12, $special = true, $extra = false ) { return bin2hex( random_bytes( max( 4, (int) ceil( $len / 2 ) ) ) ); }
	function wp_hash( $data ) { return hash_hmac( 'sha256', (string) $data, 'aq-test-salt' ); }
	function wp_using_ext_object_cache() { return false; }
	function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? (int) ( $r['response']['code'] ?? 0 ) : 0; }
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
	function get_current_user_id() { return (int) $GLOBALS['__aq_uid']; }
	function wp_set_current_user( $uid ) { $GLOBALS['__aq_uid'] = (int) $uid; }
	function wp_set_auth_cookie( $uid, $remember = false ) { $GLOBALS['__aq_uid'] = (int) $uid; }
	function wp_clear_auth_cookie() { $GLOBALS['__aq_uid'] = 0; $GLOBALS['__aq_logged_out'] = true; }
	function wp_logout() { wp_clear_auth_cookie(); }
	function current_user_can( $cap ) { return $cap === 'manage_options' && ! empty( $GLOBALS['__aq_is_admin'] ); }
	function user_can( $uid, $cap ) { return false; }
	function wp_cache_delete( $k, $g = '' ) {}
	function clean_user_cache( $uid ) {}
	function get_avatar_url( $uid, $args = [] ) { return 'https://artaquest.com/avatar/' . (int) $uid . '.png'; }
	function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['__aq_options'] ) ? $GLOBALS['__aq_options'][ $k ] : $default; }
	function update_option( $k, $v ) {
		$GLOBALS['__aq_options'][ $k ] = $v;
		if ( strpos( (string) $k, '_transient_' ) === 0 ) {
			$GLOBALS['__aq_transients'][ substr( (string) $k, 11 ) ] = $v;
		}
		return true;
	}
	function get_transient( $k ) { return $GLOBALS['__aq_transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['__aq_transients'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['__aq_transients'][ $k ] ); return true; }
	function add_query_arg( $args, $url = '' ) {
		$q = http_build_query( (array) $args );
		return $url . ( strpos( (string) $url, '?' ) === false ? '?' : '&' ) . $q;
	}

	function get_user_meta( $uid, $key = '', $single = false ) {
		$uid = (int) $uid;
		$bag = $GLOBALS['__aq_meta'][ $uid ] ?? [];
		if ( $key === '' ) {
			$out = [];
			foreach ( $bag as $k => $v ) { $out[ $k ] = [ $v ]; }
			return $out;
		}
		if ( ! array_key_exists( $key, $bag ) ) {
			return $single ? '' : [];
		}
		return $single ? $bag[ $key ] : [ $bag[ $key ] ];
	}
	function update_user_meta( $uid, $key, $val ) {
		$GLOBALS['__aq_meta'][ (int) $uid ][ (string) $key ] = $val;
		return true;
	}
	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['__aq_meta'][ (int) $uid ][ (string) $key ] );
		return true;
	}

	function wp_insert_user( $data ) {
		$uid = $GLOBALS['__aq_next_uid']++;
		$u   = (object) [
			'ID'              => $uid,
			'user_login'      => (string) ( $data['user_login'] ?? '' ),
			'user_nicename'   => (string) ( $data['user_nicename'] ?? '' ),
			'user_email'      => (string) ( $data['user_email'] ?? '' ),
			'display_name'    => (string) ( $data['display_name'] ?? '' ),
			'user_registered' => gmdate( 'Y-m-d H:i:s' ),
			'roles'           => [ (string) ( $data['role'] ?? 'subscriber' ) ],
		];
		$GLOBALS['__aq_users'][ $uid ] = $u;
		return $uid;
	}
	function wp_update_user( $data ) {
		$uid = (int) ( $data['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['__aq_users'][ $uid ] ) ) {
			return new WP_Error( 'not_found', 'User not found.' );
		}
		foreach ( [ 'user_nicename', 'display_name', 'user_email', 'user_login' ] as $f ) {
			if ( isset( $data[ $f ] ) ) { $GLOBALS['__aq_users'][ $uid ]->$f = (string) $data[ $f ]; }
		}
		return $uid;
	}
	function wp_delete_user( $uid ) {
		$uid = (int) $uid;
		unset( $GLOBALS['__aq_users'][ $uid ], $GLOBALS['__aq_meta'][ $uid ] );
		return true;
	}
	function get_userdata( $uid ) {
		return $GLOBALS['__aq_users'][ (int) $uid ] ?? false;
	}
	function username_exists( $login ) {
		$login = strtolower( (string) $login );
		foreach ( $GLOBALS['__aq_users'] as $u ) {
			if ( strtolower( (string) $u->user_login ) === $login ) { return (int) $u->ID; }
		}
		return false;
	}
	function get_user_by( $field, $val ) {
		$val = strtolower( (string) $val );
		foreach ( $GLOBALS['__aq_users'] as $u ) {
			if ( $field === 'slug' && strtolower( (string) $u->user_nicename ) === $val ) { return $u; }
			if ( $field === 'login' && strtolower( (string) $u->user_login ) === $val ) { return $u; }
			if ( $field === 'email' && $val !== '' && strtolower( (string) $u->user_email ) === $val ) { return $u; }
			if ( $field === 'id' && (int) $u->ID === (int) $val ) { return $u; }
		}
		return false;
	}
	function get_users( $args = [] ) {
		$mk  = (string) ( $args['meta_key'] ?? '' );
		$mv  = (string) ( $args['meta_value'] ?? '' );
		$num = (int) ( $args['number'] ?? 100 );
		$out = [];
		foreach ( $GLOBALS['__aq_users'] as $uid => $u ) {
			if ( $mk !== '' ) {
				$actual = (string) get_user_meta( $uid, $mk, true );
				if ( $actual !== $mv ) { continue; }
			}
			$out[] = $u;
			if ( count( $out ) >= $num ) { break; }
		}
		return $out;
	}
}

namespace AQ {
	if ( ! class_exists( 'AQ\\Api', false ) ) {
		final class Api {
			public static $via_token = false;
			public static function via_token() { return self::$via_token; }
		}
	}
	if ( ! class_exists( 'AQ\\Vault', false ) ) {
		final class Vault {
			public static function get( $k ) { return ''; }
			public static function has( $k ) { return false; }
		}
	}
	if ( ! class_exists( 'AQ\\Economy', false ) ) {
		final class Economy {
			public static function acquire_lock( $k, $ttl = 10 ) { return true; }
			public static function release_lock( $k ) { return true; }
		}
	}
	if ( ! class_exists( 'AQ\\Notebook', false ) ) {
		final class Notebook {
			public static function ensure_tables() {}
		}
	}
	if ( ! class_exists( 'AQ\\Seasons', false ) ) {
		final class Seasons {
			const META = 'aq_season';
			public static function sigil_url( $idx ) { return ''; }
			public static function for_birthday( $b ) { return 0; }
		}
	}
	if ( ! class_exists( 'AQ\\Notify', false ) ) {
		final class Notify {
			public static function push( ...$args ) {}
		}
	}
}

namespace {
	// ── Load real AQ classes ─────────────────────────────────────────────────────
	$src = dirname( __DIR__ ) . '/src';
	require_once $src . '/Data.php';
	require_once $src . '/SecretRegistry.php';
	require_once $src . '/Secrets.php';
	require_once $src . '/Rest.php';
	require_once $src . '/Arta.php';
	require_once $src . '/Auth.php';
	require_once $src . '/Verify.php';
	require_once $src . '/DriveArchive.php';
	require_once $src . '/Account.php';
	require_once $src . '/SeedProfiles.php';
	require_once $src . '/InstagramAuth.php';

	use AQ\Account;
	use AQ\Api;
	use AQ\Arta;
	use AQ\Auth;
	use AQ\DriveArchive;
	use AQ\InstagramAuth;
	use AQ\SeedProfiles;
	use AQ\Verify;

	$fails = 0;
	$n     = 0;
	$check = function ( $ok, $what ) use ( &$fails, &$n ) {
		$n++;
		if ( $ok ) {
			echo "PASS $what\n";
		} else {
			$fails++;
			echo "FAIL $what\n";
		}
	};
	$err_code = function ( $res ) {
		if ( is_wp_error( $res ) ) { return $res->get_error_code(); }
		if ( $res instanceof WP_REST_Response ) {
			$d = $res->get_data();
			return is_array( $d ) ? (string) ( $d['error'] ?? '' ) : '';
		}
		return '';
	};
	$err_status = function ( $res ) {
		if ( is_wp_error( $res ) ) { return (int) $res->get_error_data(); }
		if ( $res instanceof WP_REST_Response ) { return (int) $res->get_status(); }
		return 0;
	};

	// ── 1. IG-handle usernames (. and _) & Arta @handle extraction ───────────────
	$check( Auth::handle_problem( 'bilkent.cs_2026', 0 ) === null, 'handle_problem allows dots and underscores' );
	$check( Auth::handle_problem( 'a_b.c-1', 0 ) === null, 'handle_problem allows mixed . _ -' );
	$check( Auth::handle_problem( '.leading', 0 ) !== null, 'handle_problem rejects leading dot' );
	$check( Auth::handle_problem( 'trailing.', 0 ) !== null, 'handle_problem rejects trailing dot' );
	$check( Auth::handle_problem( '-leading', 0 ) !== null, 'handle_problem rejects leading hyphen' );
	$check( Auth::handle_problem( 'trailing-', 0 ) !== null, 'handle_problem rejects trailing hyphen' );
	$check( Auth::handle_problem( 'two..dots', 0 ) !== null, 'handle_problem rejects consecutive dots' );
	$check( Auth::handle_problem( 'ab', 0 ) !== null, 'handle_problem rejects <3 chars' );
	$check( Auth::normalize_slug( '  Bilkent.CS_2026 ' ) === 'bilkent.cs_2026', 'normalize_slug preserves . and _ in lowercase' );

	$handles = Arta::extract_handles( 'Hi @bilkent.cs_2026 and @ali.veli. Email foo@bar.com ignored.' );
	$check( $handles === [ 'bilkent.cs_2026', 'ali.veli' ], 'Arta::extract_handles parses IG handles and strips trailing dot' );

	// ── 2. Admin session-only guard on seed_rest & remove_rest (MUST-4) ──────────
	$GLOBALS['__aq_is_admin'] = false;
	Api::$via_token           = false;
	$unauth_seed = SeedProfiles::seed_rest( new WP_REST_Request( 'POST', [ 'profiles' => [] ] ) );
	$check( $err_code( $unauth_seed ) === 'forbidden' && $err_status( $unauth_seed ) === 403, 'seed_rest rejects non-admin with 403' );
	$unauth_rm = SeedProfiles::remove_rest( new WP_REST_Request( 'POST', [ 'handle' => 'anyone' ] ) );
	$check( $err_code( $unauth_rm ) === 'forbidden' && $err_status( $unauth_rm ) === 403, 'remove_rest rejects non-admin with 403' );

	$GLOBALS['__aq_is_admin'] = true;
	Api::$via_token           = true;
	$tok_seed = SeedProfiles::seed_rest( new WP_REST_Request( 'POST', [ 'profiles' => [] ] ) );
	$check( $err_code( $tok_seed ) === 'forbidden' && $err_status( $tok_seed ) === 403, 'seed_rest rejects API-token caller with 403' );
	$tok_rm = SeedProfiles::remove_rest( new WP_REST_Request( 'POST', [ 'handle' => 'anyone' ] ) );
	$check( $err_code( $tok_rm ) === 'forbidden' && $err_status( $tok_rm ) === 403, 'remove_rest rejects API-token caller with 403' );

	// Enable admin session for seeding tests
	Api::$via_token           = false;
	$GLOBALS['__aq_is_admin'] = true;

	// ── 3. Bulk seeding: dry-run, boundary hyphens, creation, idempotency, conflicts ──
	$dry = SeedProfiles::seed_rest( new WP_REST_Request( 'POST', [
		'dry_run'  => true,
		'profiles' => [
			[ 'ig_id' => '9001', 'ig_handle' => 'ayse.bilkent_26', 'name' => 'Ayse Yilmaz', 'bio' => 'CS student', 'followers' => 420 ],
			[ 'ig_id' => 'bad', 'ig_handle' => 'ayse.bilkent_26' ],
			[ 'ig_id' => '9002', 'ig_handle' => 'admin' ],
			[ 'ig_id' => '9004', 'ig_handle' => '-leading' ],
			[ 'ig_id' => '9005', 'ig_handle' => 'trailing-' ],
		],
	] ) );
	$check( ! empty( $dry['ok'] ) && $dry['dry_run'] === true && $dry['counts']['created'] === 1 && $dry['counts']['invalid'] === 4, 'seed_rest dry_run validates and rejects leading/trailing hyphens without mutating' );
	$check( SeedProfiles::find_by_ig_id( '9001' ) === null, 'dry_run created zero users' );

	$seed1 = SeedProfiles::seed_rest( new WP_REST_Request( 'POST', [
		'seed_source' => 'bilkentig',
		'profiles'    => [
			[ 'ig_id' => '9001', 'ig_handle' => '@Ayse.Bilkent_26', 'name' => 'Ayse Yilmaz', 'bio' => 'CS @ Bilkent', 'followers' => 420, 'following' => 310, 'posts' => 18 ],
			[ 'ig_id' => '9002', 'ig_handle' => 'mehmet_k.01', 'name' => '...', 'bio' => '', 'followers' => 50 ],
			[ 'ig_id' => '9003', 'ig_handle' => 'zeynep.art', 'name' => 'Zeynep', 'followers' => 100 ],
		],
	] ) );
	$check( ! empty( $seed1['ok'] ) && $seed1['counts']['created'] === 3, 'seed_rest creates 3 unclaimed profiles' );

	$ayse = SeedProfiles::find_by_ig_id( '9001' );
	$mehmet = SeedProfiles::find_by_ig_id( '9002' );
	$zeynep = SeedProfiles::find_by_ig_id( '9003' );
	$check( $ayse && $ayse->user_nicename === 'ayse.bilkent_26', 'seeded profile preserves exact IG nicename with . and _' );
	$check( $ayse && SeedProfiles::is_unclaimed( $ayse->ID ) === true, 'seeded profile has claim_status=unclaimed' );
	$check( $ayse && SeedProfiles::ig_handle( $ayse->ID ) === 'ayse.bilkent_26', 'ig_handle meta stored lowercase' );
	$check( $ayse && SeedProfiles::ig_url( $ayse->ID ) === 'https://www.instagram.com/ayse.bilkent_26/', 'ig_url formatted cleanly' );
	$check( $ayse && ! get_user_meta( $ayse->ID, '_aq_is_bot', true ), 'seeded profile never sets _aq_is_bot' );
	$check( $ayse && ! Verify::has_birthday( $ayse->ID ), 'seeded profile has no birthday until claimed' );
	$check( $mehmet && $mehmet->display_name === 'mehmet_k.01', 'punctuation-only name falls back to IG handle' );

	// Idempotency + conflict detection
	$seed2 = SeedProfiles::seed_rest( new WP_REST_Request( 'POST', [
		'profiles' => [
			[ 'ig_id' => '9001', 'ig_handle' => 'ayse.bilkent_26' ],
			[ 'ig_id' => '9001', 'ig_handle' => 'ayse.renamed' ],
			[ 'ig_id' => '9999', 'ig_handle' => 'ayse.bilkent_26' ],
		],
	] ) );
	$check( $seed2['counts']['exists'] === 1 && $seed2['counts']['conflict'] === 2, 're-seeding is idempotent on ig_id and flags mismatches/collisions as conflict' );

	// ── 4. Instagram OAuth start + resolve_oauth_login + required DOB gate ───────
	putenv( 'INSTAGRAM_APP_ID=' );
	putenv( 'INSTAGRAM_APP_SECRET=' );
	$unconf = InstagramAuth::start( new WP_REST_Request( 'GET', [ 'claim' => 'ayse.bilkent_26' ] ) );
	$check( $unconf instanceof WP_REST_Response && $unconf->get_status() === 302 && strpos( (string) ( $unconf->get_headers()['Location'] ?? '' ), 'claim_error=unavailable' ) !== false, 'unconfigured OAuth start redirects with claim_error=unavailable' );

	putenv( 'INSTAGRAM_APP_ID=test-ig-app-id' );
	putenv( 'INSTAGRAM_APP_SECRET=test-ig-app-secret' );
	$started = InstagramAuth::start( new WP_REST_Request( 'GET', [ 'claim' => 'ayse.bilkent_26' ] ) );
	$check( $started instanceof WP_REST_Response && $started->get_status() === 302 && strpos( (string) ( $started->get_headers()['Location'] ?? '' ), 'instagram.com/oauth/authorize' ) !== false, 'configured OAuth start redirects to Instagram authorize URL' );

	$mismatch = InstagramAuth::resolve_oauth_login( '7777', 'wrong.user', 'Wrong', 'ayse.bilkent_26' );
	$check( empty( $mismatch['ok'] ) && ( $mismatch['error'] ?? '' ) === 'mismatch', 'OAuth claim rejects mismatched IG handle' );

	$claimed_step1 = InstagramAuth::resolve_oauth_login( '9001', 'ayse.bilkent_26', 'Ayse Yilmaz', 'ayse.bilkent_26' );
	$check( ! empty( $claimed_step1['ok'] ) && (int) $claimed_step1['user_id'] === (int) $ayse->ID, 'OAuth claim matches unclaimed profile and signs user in' );
	$check( SeedProfiles::claim_status( $ayse->ID ) === 'unclaimed' && SeedProfiles::is_pending_dob( $ayse->ID ) === true, 'claim stays unclaimed + pending_dob until valid DOB is submitted' );

	// Submit DOB via POST /profile/claim/complete (delegates to Verify::set_identity)
	wp_set_current_user( $ayse->ID );
	$dob_res = InstagramAuth::claim_complete( new WP_REST_Request( 'POST', [ 'birthday' => '2003-05-14' ] ) );
	$check( is_array( $dob_res ) && empty( $dob_res['error'] ) && ( $dob_res['claim_status'] ?? '' ) === 'claimed', 'claim_complete with valid DOB flips claim_status to claimed' );
	$check( SeedProfiles::claim_status( $ayse->ID ) === 'claimed' && SeedProfiles::is_pending_dob( $ayse->ID ) === false, 'claim_pending_dob cleared after DOB saved' );

	$already = InstagramAuth::resolve_oauth_login( '9001', 'ayse.bilkent_26', 'Ayse', 'ayse.bilkent_26' );
	$check( empty( $already['ok'] ) && ( $already['error'] ?? '' ) === 'already_claimed', 'cannot re-claim an already claimed profile' );

	// ── 5. Bio-code fallback claim + 429 rate limit ──────────────────────────────
	wp_set_current_user( 0 );
	$bio_s = InstagramAuth::bio_start( new WP_REST_Request( 'POST', [ 'handle' => 'mehmet_k.01' ] ) );
	$code  = (string) ( $bio_s['code'] ?? '' );
	$check( ! empty( $bio_s['ok'] ) && preg_match( '/^AQ-[A-F0-9]{8}$/', $code ) === 1, 'bio_start mints AQ-XXXXXXXX code' );

	InstagramAuth::$bio_fetcher = function () { return 'Just a normal bio without code'; };
	$bio_miss = InstagramAuth::bio_verify( new WP_REST_Request( 'POST', [ 'handle' => 'mehmet_k.01' ] ) );
	$check( $err_code( $bio_miss ) === 'code_not_found', 'bio_verify rejects bio without matching code' );

	InstagramAuth::$bio_fetcher = function () use ( $code ) { return "Bilkent CS | $code | Ankara"; };
	$bio_ok = InstagramAuth::bio_verify( new WP_REST_Request( 'POST', [ 'handle' => 'mehmet_k.01' ] ) );
	$check( is_array( $bio_ok ) && ! empty( $bio_ok['ok'] ) && (int) $bio_ok['user_id'] === (int) $mehmet->ID && SeedProfiles::is_pending_dob( $mehmet->ID ) === true, 'bio_verify succeeds when code is in bio and gates completion on DOB' );
	InstagramAuth::$bio_fetcher = null;

	// Verify bio_start returns HTTP 429 on rate_limited
	$GLOBALS['__aq_transients'] = [];
	$bio_429 = false;
	for ( $i = 0; $i < 12; $i++ ) {
		$r = InstagramAuth::bio_start( new WP_REST_Request( 'POST', [ 'handle' => 'zeynep.art' ] ) );
		if ( $err_code( $r ) === 'rate_limited' && $err_status( $r ) === 429 ) {
			$bio_429 = true;
			break;
		}
	}
	$check( $bio_429, 'bio_start enforces HTTP 429 on rate_limited' );
	$GLOBALS['__aq_transients'] = [];

	// ── 6. Post-login follower import & recommendations ──────────────────────────
	wp_set_current_user( $ayse->ID );
	$imp = InstagramAuth::import_instagram( new WP_REST_Request( 'POST', [ 'handles' => [ 'mehmet_k.01', 'ayse.bilkent_26', 'nonexistent.user' ] ] ) );
	$check( ! empty( $imp['ok'] ) && $imp['matched'] === 1 && $imp['ids'] === [ (int) $mehmet->ID ], 'import_instagram matches existing IG handles and excludes self' );

	$recs = InstagramAuth::recommendations( new WP_REST_Request( 'GET', [ 'source' => 'instagram', 'limit' => 10 ] ) );
	$rec_slugs = array_map( function ( $r ) { return $r['slug']; }, $recs['items'] ?? [] );
	$check( ! empty( $recs['ok'] ) && in_array( 'mehmet_k.01', $rec_slugs, true ) && in_array( 'zeynep.art', $rec_slugs, true ) && ! in_array( 'ayse.bilkent_26', $rec_slugs, true ), 'recommendations returns matched IG connections + same-cohort peers and excludes self' );
	$first_rec = $recs['items'][0] ?? [];
	$check( ( $first_rec['source'] ?? '' ) === 'instagram_connection' && isset( $first_rec['ig_handle'], $first_rec['claim_status'], $first_rec['mutual_count'] ), 'recommendation item includes expected contract fields and prioritizes IG connections' );

	// ── 7. Drive archive fail_open/fail_closed + immediate KVKK deletion + takedown ──
	putenv( 'DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON=' );
	putenv( 'DRIVE_ARCHIVE_FOLDER_ID=' );
	putenv( 'DRIVE_ARCHIVE_FAIL_MODE=' );
	$check( DriveArchive::fail_mode() === 'fail_open', 'DriveArchive::fail_mode defaults to fail_open (matching SecretRegistry & docs/SECRETS.md)' );
	$skip_arch = DriveArchive::archive_user( $zeynep->ID );
	$check( ! empty( $skip_arch['ok'] ) && $skip_arch['archived'] === false && ! empty( $skip_arch['skipped'] ), 'DriveArchive skips cleanly when unconfigured under fail_open default' );

	putenv( 'DRIVE_ARCHIVE_FAIL_MODE=fail_closed' );
	$check( DriveArchive::fail_mode() === 'fail_closed', 'DriveArchive::fail_mode honors fail_closed' );
	$unconf_closed = DriveArchive::archive_user( $zeynep->ID );
	$check( $err_code( $unconf_closed ) === 'archive_failed' && $err_status( $unconf_closed ) === 503, 'DriveArchive aborts with 503 when unconfigured under fail_closed' );

	$sa_json = wp_json_encode( [ 'client_email' => 'archive@test.iam.gserviceaccount.com', 'private_key' => 'stub-key' ] );
	putenv( 'DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON=' . $sa_json );
	putenv( 'DRIVE_ARCHIVE_FOLDER_ID=folder-123' );
	putenv( 'DRIVE_ARCHIVE_FAIL_MODE=fail_closed' );

	$uploaded_bodies = [];
	DriveArchive::$token_provider = function () { return 'stub-access-token'; };
	DriveArchive::$http = function ( $method, $url, $args ) use ( &$uploaded_bodies ) {
		$uploaded_bodies[] = (string) ( $args['body'] ?? '' );
		return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'id' => 'drive-file-42', 'name' => 'bundle.json' ] ) ];
	};
	$ok_arch = DriveArchive::archive_user( $zeynep->ID, [ 'reason' => 'test' ] );
	$check( ! empty( $ok_arch['ok'] ) && $ok_arch['archived'] === true && ( $ok_arch['file_id'] ?? '' ) === 'drive-file-42', 'DriveArchive uploads bundle when configured' );
	$check( ! empty( $uploaded_bodies ) && strpos( $uploaded_bodies[0], 'zeynep.art' ) !== false, 'DriveArchive multipart payload contains archived profile data' );

	// fail_closed (and strict alias) aborts deletion on Drive upload failure (user survives!)
	DriveArchive::$http = function () { return new WP_Error( 'http_fail', 'Drive 500' ); };
	wp_set_current_user( $mehmet->ID );
	$no_confirm = Account::delete_immediate( new WP_REST_Request( 'POST', [] ) );
	$check( $err_code( $no_confirm ) === 'bad_confirm', 'POST /account/delete requires confirm=true' );

	$closed_del = Account::delete_immediate( new WP_REST_Request( 'POST', [ 'confirm' => true ] ) );
	$check( $err_code( $closed_del ) === 'archive_failed' && $err_status( $closed_del ) === 503, 'fail_closed Drive failure aborts account deletion with 503' );
	$check( get_userdata( $mehmet->ID ) !== false, 'user is preserved when fail_closed archive fails' );

	// fail_open (default, and log alias) allows deletion even when Drive upload fails
	putenv( 'DRIVE_ARCHIVE_FAIL_MODE=fail_open' );
	$open_del = Account::delete_immediate( new WP_REST_Request( 'DELETE', [] ) );
	$check( is_array( $open_del ) && ! empty( $open_del['ok'] ) && $open_del['archived'] === false && ( $open_del['redirect'] ?? '' ) === '/', 'DELETE /account succeeds in fail_open mode even if Drive fails' );
	$check( get_userdata( $mehmet->ID ) === false, 'user is immediately purged after DELETE /account' );

	// Admin takedown refuses claimed profile (409) and removes unclaimed profile after archive
	putenv( 'DRIVE_ARCHIVE_FAIL_MODE=fail_closed' );
	DriveArchive::$http = function () {
		return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'id' => 'drive-file-99' ] ) ];
	};
	$refuse_claimed = SeedProfiles::remove_rest( new WP_REST_Request( 'POST', [ 'handle' => 'ayse.bilkent_26' ] ) );
	$check( $err_code( $refuse_claimed ) === 'already_claimed', 'admin takedown refuses already-claimed profile (409)' );

	$rm_unclaimed = SeedProfiles::remove_rest( new WP_REST_Request( 'POST', [ 'handle' => 'zeynep.art' ] ) );
	$check( is_array( $rm_unclaimed ) && ! empty( $rm_unclaimed['removed'] ) && $rm_unclaimed['archived'] === true && get_userdata( $zeynep->ID ) === false, 'admin takedown archives and purges unclaimed profile' );

	DriveArchive::$http           = null;
	DriveArchive::$token_provider = null;

	echo "$n checks, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
