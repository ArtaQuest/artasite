<?php
/**
 * Standalone regression tests for issue #554:
 *   InstagramAuth::redirect_response() must send Cache-Control: private, no-store
 *   (and Pragma: no-cache) on all OAuth start/callback 302 redirects, including
 *   anonymous public GET requests dispatched through Rest::dispatch().
 *
 *   php wp-content/plugins/aquest/tools/test-instagram-auth-cache-control.php   (exit 0 pass, 1 fail)
 */

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_UID']        = 0;
	$GLOBALS['T_ROUTES']     = array();
	$GLOBALS['T_TRANSIENTS'] = array();
	$GLOBALS['T_SECRETS']    = array();

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();
		public function __construct( $data = null, $status = 200, $headers = array() ) {
			$this->data    = $data;
			$this->status  = (int) $status;
			$this->headers = (array) $headers;
		}
		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}
		public function get_headers() {
			return $this->headers;
		}
		public function get_status() {
			return $this->status;
		}
		public function get_data() {
			return $this->data;
		}
	}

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

	class WP_REST_Request {
		private $params;
		private $method;
		public function __construct( $params = array(), $method = 'GET' ) {
			$this->params = (array) $params;
			$this->method = strtoupper( (string) $method );
		}
		public function get_method()      { return $this->method; }
		public function get_params()      { return $this->params; }
		public function get_json_params() { return $this->params; }
		public function get_param( $k )   { return $this->params[ $k ] ?? null; }
		public function get_header( $k )  { return ''; }
	}

	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function get_current_user_id() { return (int) $GLOBALS['T_UID']; }
	function is_user_logged_in() { return (int) $GLOBALS['T_UID'] > 0; }
	function current_user_can( $cap ) { return false; }
	function wp_set_current_user( $uid ) { $GLOBALS['T_UID'] = (int) $uid; }
	function wp_set_auth_cookie( $uid, $remember = false ) {}
	function home_url( $path = '' ) { return 'https://artaquest.org' . (string) $path; }
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['T_TRANSIENTS'][ $key ] = $value;
		return true;
	}
	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['T_TRANSIENTS'] ) ? $GLOBALS['T_TRANSIENTS'][ $key ] : false;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['T_TRANSIENTS'][ $key ] );
		return true;
	}
	function register_rest_route( $ns, $route, $args, $override = false ) {
		$GLOBALS['T_ROUTES'][ $ns . $route ] = $args;
	}
}

namespace AQ {
	class Api {
		public static function via_token() { return false; }
		public static function token_gate( $p, $m ) { return false; }
	}
	class Auth {
		public static function mark_seen( $uid ) {}
	}
	class Verify {
		public static function has_birthday( $uid ) { return true; }
	}
	class Secrets {
		public static function get( $k ) { return (string) ( $GLOBALS['T_SECRETS'][ $k ] ?? '' ); }
	}
	class SeedProfiles {
		public static function find_by_ig_handle( $h ) { return null; }
		public static function find_by_ig_id( $id ) {
			if ( (string) $id === 'ig-42' ) {
				return (object) array( 'ID' => 42, 'user_nicename' => 'alice' );
			}
			return null;
		}
		public static function is_unclaimed( $uid ) { return false; }
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Rest.php';
	require_once dirname( __DIR__ ) . '/src/InstagramAuth.php';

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

	$assert_no_store_redirect = function ( $res, $label ) use ( $ok ) {
		$headers = $res instanceof WP_REST_Response
			? array_change_key_case( (array) $res->get_headers(), CASE_LOWER )
			: array();
		$ok(
			$res instanceof WP_REST_Response
				&& $res->get_status() === 302
				&& ! empty( $headers['location'] )
				&& ( $headers['cache-control'] ?? '' ) === 'private, no-store'
				&& ( $headers['pragma'] ?? '' ) === 'no-cache',
			$label
		);
		return $headers;
	};

	// 1. Direct InstagramAuth::start() when unconfigured (anonymous)
	$GLOBALS['T_UID']     = 0;
	$GLOBALS['T_SECRETS'] = array();
	$res_unconf = \AQ\InstagramAuth::start( new WP_REST_Request() );
	$h_unconf   = $assert_no_store_redirect(
		$res_unconf,
		'InstagramAuth::start() unconfigured 302 sends Cache-Control: private, no-store and Pragma: no-cache'
	);
	$ok(
		strpos( (string) ( $h_unconf['location'] ?? '' ), 'claim_error=unavailable' ) !== false,
		'InstagramAuth::start() unconfigured redirects with claim_error=unavailable'
	);

	// 2. Direct InstagramAuth::start() when configured (anonymous, mints CSRF state)
	$GLOBALS['T_UID']     = 0;
	$GLOBALS['T_SECRETS'] = array(
		'INSTAGRAM_APP_ID'     => 'test-app-id',
		'INSTAGRAM_APP_SECRET' => 'test-app-secret',
	);
	$res_start = \AQ\InstagramAuth::start( new WP_REST_Request() );
	$h_start   = $assert_no_store_redirect(
		$res_start,
		'InstagramAuth::start() configured 302 sends Cache-Control: private, no-store and Pragma: no-cache'
	);
	$start_loc = (string) ( $h_start['location'] ?? '' );
	parse_str( (string) parse_url( $start_loc, PHP_URL_QUERY ), $start_q );
	$state = (string) ( $start_q['state'] ?? '' );
	$ok(
		strpos( $start_loc, \AQ\InstagramAuth::AUTH_URL . '?' ) === 0 && $state !== '',
		'InstagramAuth::start() redirects to Instagram authorize URL with state token'
	);

	// 3. Direct InstagramAuth::callback() error paths (anonymous)
	$GLOBALS['T_UID'] = 0;
	$res_cancel = \AQ\InstagramAuth::callback( new WP_REST_Request( array( 'error' => 'access_denied' ) ) );
	$h_cancel   = $assert_no_store_redirect(
		$res_cancel,
		'InstagramAuth::callback() cancelled 302 sends Cache-Control: private, no-store and Pragma: no-cache'
	);
	$ok(
		strpos( (string) ( $h_cancel['location'] ?? '' ), 'claim_error=cancelled' ) !== false,
		'InstagramAuth::callback() error param redirects with claim_error=cancelled'
	);

	$res_bad_state = \AQ\InstagramAuth::callback( new WP_REST_Request( array( 'code' => 'abc', 'state' => 'deadbeef' ) ) );
	$h_bad_state   = $assert_no_store_redirect(
		$res_bad_state,
		'InstagramAuth::callback() invalid_state 302 sends Cache-Control: private, no-store and Pragma: no-cache'
	);
	$ok(
		strpos( (string) ( $h_bad_state['location'] ?? '' ), 'claim_error=invalid_state' ) !== false,
		'InstagramAuth::callback() unknown state redirects with claim_error=invalid_state'
	);

	// 4. Direct InstagramAuth::callback() success path (valid state + mocked token/profile exchange)
	\AQ\InstagramAuth::$http = function ( $method, $url, $args ) {
		if ( strpos( $url, \AQ\InstagramAuth::TOKEN_URL ) === 0 ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'access_token' => 'tok-123', 'user_id' => 'ig-42' ) ),
			);
		}
		if ( strpos( $url, \AQ\InstagramAuth::ME_URL ) === 0 ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'id' => 'ig-42', 'username' => 'alice', 'name' => 'Alice' ) ),
			);
		}
		return new WP_Error( 'unexpected_url', $url );
	};
	$GLOBALS['T_UID'] = 0;
	$res_ok = \AQ\InstagramAuth::callback( new WP_REST_Request( array( 'code' => 'good-code', 'state' => $state ) ) );
	$h_ok   = $assert_no_store_redirect(
		$res_ok,
		'InstagramAuth::callback() success 302 sends Cache-Control: private, no-store and Pragma: no-cache'
	);
	$ok(
		( $h_ok['location'] ?? '' ) === 'https://artaquest.org/u/alice/',
		'InstagramAuth::callback() success redirects to /u/alice/'
	);
	\AQ\InstagramAuth::$http = null;

	// 5. End-to-end through Rest::register() + Rest::dispatch() as anonymous visitor (uid = 0, public route)
	\AQ\Rest::register();
	$find_get_cb = function ( $route_key ) {
		foreach ( ( $GLOBALS['T_ROUTES'][ $route_key ] ?? array() ) as $ep ) {
			if ( ( $ep['methods'] ?? '' ) === 'GET' && is_callable( $ep['callback'] ?? null ) ) {
				return $ep['callback'];
			}
		}
		return null;
	};

	$start_cb    = $find_get_cb( 'aq/v1/auth/instagram/start' );
	$callback_cb = $find_get_cb( 'aq/v1/auth/instagram/callback' );
	$ok( is_callable( $start_cb ), 'GET /aq/v1/auth/instagram/start is registered' );
	$ok( is_callable( $callback_cb ), 'GET /aq/v1/auth/instagram/callback is registered' );

	$GLOBALS['T_UID'] = 0;
	$res_disp_start = $start_cb( new WP_REST_Request() );
	$assert_no_store_redirect(
		$res_disp_start,
		'Rest::dispatch() anonymous GET /auth/instagram/start preserves Cache-Control: private, no-store'
	);

	$GLOBALS['T_UID'] = 0;
	$res_disp_cb = $callback_cb( new WP_REST_Request( array( 'code' => 'x', 'state' => 'bad' ) ) );
	$assert_no_store_redirect(
		$res_disp_cb,
		'Rest::dispatch() anonymous GET /auth/instagram/callback preserves Cache-Control: private, no-store'
	);

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
