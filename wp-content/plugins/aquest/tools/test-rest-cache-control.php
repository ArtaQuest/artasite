<?php
/**
 * Standalone regression tests for security bug #482:
 *   Rest::dispatch() must send Cache-Control: private, no-store on any non-'public' GET route
 *   (worker, arta, cast_relay, admin, outreach, user) even when get_current_user_id() === 0,
 *   including GET /wp-json/aq/v1/agent/queue.
 *
 *   php wp-content/plugins/aquest/tools/test-rest-cache-control.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_UID']    = 0;
	$GLOBALS['T_ROUTES'] = array();

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}
		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}
		public function get_headers() {
			return $this->headers;
		}
	}

	class WP_Error {
		public function get_error_code() { return 'err'; }
		public function get_error_message() { return 'err'; }
		public function get_error_data() { return 400; }
	}

	class WP_REST_Request {
		private $params;
		public function __construct( $params = array() ) { $this->params = $params; }
		public function get_param( $k ) { return $this->params[ $k ] ?? null; }
	}

	function get_current_user_id() { return (int) $GLOBALS['T_UID']; }
	function is_user_logged_in() { return (int) $GLOBALS['T_UID'] > 0; }
	function current_user_can( $cap ) { return false; }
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
		public static function get( $k ) { return ''; }
	}
	class Tickets {
		public static function agent_queue( $req ) {
			return array( 'items' => array( array( 'id' => 42, 'status' => 'in_progress' ) ) );
		}
	}
	class CacheTestStub {
		public static function plain_array( $req ) {
			return array( 'ok' => true );
		}
		public static function bare_response( $req ) {
			return new \WP_REST_Response( array( 'ok' => true ), 200 );
		}
		public static function custom_cache_response( $req ) {
			$r = new \WP_REST_Response( array( 'ok' => true ), 200 );
			$r->header( 'Cache-Control', 'no-cache, private' );
			return $r;
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Rest.php';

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

	// 1. Register routes and invoke GET /agent/queue callback with uid = 0 (worker auth)
	\AQ\Rest::register();
	$agent_eps = $GLOBALS['T_ROUTES']['aq/v1/agent/queue'] ?? array();
	$agent_get = null;
	foreach ( $agent_eps as $ep ) {
		if ( ( $ep['methods'] ?? '' ) === 'GET' ) {
			$agent_get = $ep;
			break;
		}
	}
	$ok( is_array( $agent_get ) && is_callable( $agent_get['callback'] ?? null ), 'GET /aq/v1/agent/queue is registered' );

	$GLOBALS['T_UID'] = 0;
	$res_queue = ( $agent_get['callback'] )( new WP_REST_Request( array( 'peek' => 1 ) ) );
	$ok(
		$res_queue instanceof WP_REST_Response && ( $res_queue->get_headers()['Cache-Control'] ?? '' ) === 'private, no-store',
		'GET /agent/queue (worker auth, uid=0) sends Cache-Control: private, no-store'
	);

	// 2. Direct dispatch checks across auth levels
	$ref = new ReflectionMethod( '\AQ\Rest', 'dispatch' );
	$ref->setAccessible( true );
	$req = new WP_REST_Request();

	foreach ( array( 'worker', 'arta', 'cast_relay', 'admin', 'outreach', 'user' ) as $auth ) {
		$GLOBALS['T_UID'] = 0;
		$r = $ref->invoke( null, 'CacheTestStub::plain_array', 'GET', $req, $auth );
		$ok(
			( $r->get_headers()['Cache-Control'] ?? '' ) === 'private, no-store',
			"GET with auth='$auth' and uid=0 sends Cache-Control: private, no-store"
		);
	}

	// 3. Anonymous public GET still sends public Cache-Control
	$GLOBALS['T_UID'] = 0;
	$r_pub = $ref->invoke( null, 'CacheTestStub::plain_array', 'GET', $req, 'public' );
	$ok(
		( $r_pub->get_headers()['Cache-Control'] ?? '' ) === 'public, max-age=30, s-maxage=300, stale-while-revalidate=600',
		"GET with auth='public' and uid=0 keeps public edge Cache-Control"
	);

	// 4. Logged-in public GET sends private, no-store
	$GLOBALS['T_UID'] = 7;
	$r_pub_auth = $ref->invoke( null, 'CacheTestStub::plain_array', 'GET', $req, 'public' );
	$ok(
		( $r_pub_auth->get_headers()['Cache-Control'] ?? '' ) === 'private, no-store',
		"GET with auth='public' and uid>0 sends Cache-Control: private, no-store"
	);

	// 5. WP_REST_Response without Cache-Control on non-public GET gets private, no-store
	$GLOBALS['T_UID'] = 0;
	$r_bare = $ref->invoke( null, 'CacheTestStub::bare_response', 'GET', $req, 'worker' );
	$ok(
		( $r_bare->get_headers()['Cache-Control'] ?? '' ) === 'private, no-store',
		'WP_REST_Response without Cache-Control on worker GET gets private, no-store'
	);

	// 6. Handler-supplied Cache-Control on WP_REST_Response is preserved
	$r_custom = $ref->invoke( null, 'CacheTestStub::custom_cache_response', 'GET', $req, 'worker' );
	$ok(
		( $r_custom->get_headers()['Cache-Control'] ?? '' ) === 'no-cache, private',
		'Handler-supplied Cache-Control on WP_REST_Response is preserved'
	);

	// 7. POST does not attach GET Cache-Control header
	$GLOBALS['T_UID'] = 0;
	$r_post = $ref->invoke( null, 'CacheTestStub::plain_array', 'POST', $req, 'public' );
	$ok(
		! isset( $r_post->get_headers()['Cache-Control'] ),
		'POST response does not attach GET Cache-Control header'
	);

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
