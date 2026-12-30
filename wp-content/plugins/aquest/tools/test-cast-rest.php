<?php
/**
 * Standalone regression tests for #508 and #510:
 *   1. AQ_Cast_REST::post_room_chat/post_room_question/vote_room_question must preserve
 *      WP_REST_Response error responses (400/401/404/409/429/500) from AQ\CastQA instead of
 *      double-wrapping them inside HTTP 200 OK.
 *   2. AQ_Cast_REST::get_state() must send Cache-Control: private, no-store.
 *
 *   php wp-content/plugins/aquest/tools/test-cast-rest.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_UID']   = 0;
	$GLOBALS['T_META']  = array();
	$GLOBALS['T_TRANS'] = array();
	$GLOBALS['T_OPTS']  = array();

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
		public function __construct( $method = 'GET', $route = '' ) {}
		public function set_body_params( $params ) {
			$this->params = is_array( $params ) ? $params : array();
		}
		public function get_param( $key ) {
			return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
		}
	}

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function get_current_user_id() {
		return (int) $GLOBALS['T_UID'];
	}
	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
	}
	function get_transient( $key ) {
		return $GLOBALS['T_TRANS'][ $key ] ?? false;
	}
	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['T_OPTS'] ) ? $GLOBALS['T_OPTS'][ $key ] : $default;
	}
	function home_url( $path = '' ) {
		return 'https://artaquest.com' . $path;
	}
}

namespace AQ {
	final class CastQA {
		public static $next_chat = null;
		public static $next_ask  = null;
		public static $next_vote = null;
		public static $last_sub  = null;

		public static function chat( $req ) {
			self::$last_sub = $req;
			return self::$next_chat;
		}
		public static function ask( $req ) {
			self::$last_sub = $req;
			return self::$next_ask;
		}
		public static function vote( $req ) {
			self::$last_sub = $req;
			return self::$next_vote;
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/artacast/class-aq-cast-rest.php';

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

	// 1. post_room_chat preserves WP_REST_Response 404 error without double-wrapping
	\AQ\CastQA::$next_chat = new WP_REST_Response( array( 'error' => 'not_found', 'message' => 'There is no ArtaCast room here.' ), 404 );
	$req = new WP_REST_Request( 'POST', '/aquest/v1/cast/rooms/missing/chat' );
	$req->set_body_params( array( 'room_id' => 'missing', 'text' => 'hello' ) );
	$res = \AQ_Cast_REST::post_room_chat( $req );
	$ok(
		$res instanceof WP_REST_Response
		&& $res->get_status() === 404
		&& is_array( $res->get_data() )
		&& ( $res->get_data()['error'] ?? '' ) === 'not_found',
		'post_room_chat preserves 404 WP_REST_Response without double-wrapping as 200'
	);

	// 2. post_room_chat wraps plain array success as 200 WP_REST_Response
	\AQ\CastQA::$next_chat = array( 'ok' => true, 'id' => 17 );
	$res_ok = \AQ_Cast_REST::post_room_chat( $req );
	$ok(
		$res_ok instanceof WP_REST_Response
		&& $res_ok->get_status() === 200
		&& ( $res_ok->get_data()['id'] ?? 0 ) === 17,
		'post_room_chat wraps plain array result in 200 WP_REST_Response'
	);

	// 3. post_room_chat passes WP_Error through unchanged
	\AQ\CastQA::$next_chat = new WP_Error( 'boom', 'fail', array( 'status' => 500 ) );
	$res_err = \AQ_Cast_REST::post_room_chat( $req );
	$ok(
		$res_err instanceof WP_Error && $res_err->get_error_code() === 'boom',
		'post_room_chat preserves WP_Error unchanged'
	);

	// 4. post_room_question preserves WP_REST_Response 409 error
	\AQ\CastQA::$next_ask = new WP_REST_Response( array( 'error' => 'duplicate', 'message' => 'Already asked.' ), 409 );
	$qreq = new WP_REST_Request( 'POST', '/aquest/v1/cast/rooms/live1/questions' );
	$qreq->set_body_params( array( 'room_id' => 'live1', 'question' => 'What inspired this research?' ) );
	$qres = \AQ_Cast_REST::post_room_question( $qreq );
	$ok(
		$qres instanceof WP_REST_Response
		&& $qres->get_status() === 409
		&& is_array( $qres->get_data() )
		&& ( $qres->get_data()['error'] ?? '' ) === 'duplicate',
		'post_room_question preserves 409 WP_REST_Response without double-wrapping as 200'
	);

	// 5. post_room_question wraps plain array success as 200
	\AQ\CastQA::$next_ask = array( 'ok' => true, 'id' => 23 );
	$qres_ok = \AQ_Cast_REST::post_room_question( $qreq );
	$ok(
		$qres_ok instanceof WP_REST_Response
		&& $qres_ok->get_status() === 200
		&& ( $qres_ok->get_data()['id'] ?? 0 ) === 23,
		'post_room_question wraps plain array result in 200 WP_REST_Response'
	);

	// 6. vote_room_question preserves WP_REST_Response 400 error
	\AQ\CastQA::$next_vote = new WP_REST_Response( array( 'error' => 'own', 'message' => 'Own question.' ), 400 );
	$vreq = new WP_REST_Request( 'POST', '/aquest/v1/cast/rooms/live1/questions/23/vote' );
	$vreq->set_body_params( array( 'room_id' => 'live1', 'question_id' => 23 ) );
	$vres = \AQ_Cast_REST::vote_room_question( $vreq );
	$ok(
		$vres instanceof WP_REST_Response
		&& $vres->get_status() === 400
		&& is_array( $vres->get_data() )
		&& ( $vres->get_data()['error'] ?? '' ) === 'own',
		'vote_room_question preserves 400 WP_REST_Response without double-wrapping as 200'
	);

	// 7. vote_room_question wraps plain array success as 200
	\AQ\CastQA::$next_vote = array( 'ok' => true, 'id' => 23, 'votes' => 2, 'voted' => true );
	$vres_ok = \AQ_Cast_REST::vote_room_question( $vreq );
	$ok(
		$vres_ok instanceof WP_REST_Response
		&& $vres_ok->get_status() === 200
		&& ( $vres_ok->get_data()['votes'] ?? 0 ) === 2,
		'vote_room_question wraps plain array result in 200 WP_REST_Response'
	);

	// 8. get_state (anonymous) sends Cache-Control: private, no-store
	$GLOBALS['T_UID'] = 0;
	$s_anon = \AQ_Cast_REST::get_state();
	$ok(
		$s_anon instanceof WP_REST_Response
		&& $s_anon->get_status() === 200
		&& ( $s_anon->get_headers()['Cache-Control'] ?? '' ) === 'private, no-store'
		&& $s_anon->get_data()['application'] === null,
		'get_state (anonymous) sends Cache-Control: private, no-store'
	);

	// 9. get_state (logged-in with application) sends Cache-Control: private, no-store and returns application
	$GLOBALS['T_UID'] = 42;
	$GLOBALS['T_META'][42]['aq_cast_application'] = array(
		'status'      => 'scheduled',
		'topic'       => 'Graph Theory',
		'slotStartTs' => time() + 600,
		'slotEndTs'   => time() + 3600,
	);
	$s_auth = \AQ_Cast_REST::get_state();
	$ok(
		$s_auth instanceof WP_REST_Response
		&& $s_auth->get_status() === 200
		&& ( $s_auth->get_headers()['Cache-Control'] ?? '' ) === 'private, no-store'
		&& is_array( $s_auth->get_data()['application'] )
		&& ( $s_auth->get_data()['application']['topic'] ?? '' ) === 'Graph Theory'
		&& ( $s_auth->get_data()['application']['roomOpen'] ?? false ) === true,
		'get_state (logged-in) sends Cache-Control: private, no-store and returns application'
	);

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
