<?php
/**
 * Neon A Google account identity, Titan mailbox split, and actor/critic checks.
 *
 * Neon Google logins are not stored in AQ Security. Neon A is identified by
 * asn.businesses@gmail.com. Titan mailboxes stay arash@ / support@.
 *
 * No WordPress, no database, no network.
 * Run: php wp-content/plugins/aquest/tools/test-neon-a-account.php
 */
namespace {
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
	if ( ! defined( 'AUTH_KEY' ) ) { define( 'AUTH_KEY', str_repeat( 'K', 64 ) ); }
	if ( ! defined( 'AUTH_SALT' ) ) { define( 'AUTH_SALT', str_repeat( 'S', 64 ) ); }
	if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', false ); }
	if ( ! defined( 'AQ_VERSION' ) ) { define( 'AQ_VERSION', '1.25.398' ); }
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }

	$GLOBALS['aq_secrets']    = [];
	$GLOBALS['aq_transients'] = [];
	$GLOBALS['aq_wd_log']     = [];
	$GLOBALS['aq_is_ssl']     = true;
	$GLOBALS['aq_gh']         = [];
	$GLOBALS['aq_headers']    = [];
	$GLOBALS['aq_rl']         = [];

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = [];
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		public function get_data() { return $this->data; }
		public function get_status() { return $this->status; }
		public function get_headers() { return $this->headers; }
	}
	class WP_Error {}

	function is_ssl() { return (bool) ( $GLOBALS['aq_is_ssl'] ?? false ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
	function add_filter( $tag, $cb, $prio = 10, $n = 1 ) { return true; }
	function get_transient( $k ) { return $GLOBALS['aq_transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['aq_transients'][ $k ] = $v; return true; }
	function is_wp_error( $x ) { return $x instanceof WP_Error; }
	function wp_remote_get( $url, $args = [] ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		$hit  = $GLOBALS['aq_gh'][ $path ] ?? [ 404, [ 'message' => 'Not Found' ] ];
		if ( 'error' === $hit ) { return new WP_Error(); }
		return [ 'code' => $hit[0], 'body' => json_encode( $hit[1] ) ];
	}
	function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
	function wp_remote_retrieve_body( $r ) { return $r['body']; }
	if ( ! function_exists( 'getallheaders' ) ) {
		function getallheaders() { return $GLOBALS['aq_headers'] ?? []; }
	}
}

namespace AQ {
	final class Economy {
		public static function acquire_lock( $name, $ttl = 30 ) { return true; }
		public static function release_lock( $name ) {}
	}
	final class Secrets {
		public static function get( $name, $default = '' ) {
			$bag = $GLOBALS['aq_secrets'] ?? [];
			return array_key_exists( $name, $bag ) ? (string) $bag[ $name ] : $default;
		}
	}
	final class Watchdog {
		public static function note( $line ) { $GLOBALS['aq_wd_log'][] = (string) $line; }
	}
	final class Rest {
		public static function throttle( $bucket, $limit = 30, $window = 60 ) { return false; }
	}

	require dirname( __DIR__ ) . '/src/SecretRegistry.php';
	require dirname( __DIR__ ) . '/src/Vault.php';
	require dirname( __DIR__ ) . '/src/Mcp.php';

	$fail = 0;
	$ok   = function ( $cond, $label, $detail = '' ) use ( &$fail ) {
		if ( $cond ) {
			echo "PASS  $label\n";
			return;
		}
		$fail++;
		echo "FAIL  $label" . ( '' !== $detail ? " — $detail" : '' ) . "\n";
	};

	$roster = [
		'A' => 'asn.businesses@gmail.com',
		'B' => 'support@artaquest.org',
		'C' => 'arash.ashra@gmail.com',
		'D' => 'arash.asn94@gmail.com',
		'E' => 'artafather@gmail.com',
		'F' => 'arash.ashrafnejad@gmail.com',
	];

	$ok( Mcp::EMAILS === $roster, 'Mcp::EMAILS is the six-account Neon roster' );
	$ok( Mcp::neon_a_email() === 'asn.businesses@gmail.com', 'Neon A is identified by asn.businesses@gmail.com' );
	$ok( Mcp::neon_email( 'A' ) === 'asn.businesses@gmail.com' && Mcp::neon_emails() === $roster, 'neon_email helpers use the roster' );
	$ok( ! method_exists( '\\AQ\\Vault', 'rest_neon' ) && ! method_exists( '\\AQ\\Vault', 'neon_a_email' ), 'Vault no longer serves or resolves Neon Google logins' );

	$ok(
		Mcp::TITAN_MAILBOXES === [ 'A' => 'arash@artaquest.org', 'B' => 'support@artaquest.org' ],
		'Mcp::TITAN_MAILBOXES preserves Titan mailbox A and B separately'
	);
	$ok( Mcp::titan_mailbox( 'A' ) === 'arash@artaquest.org', 'titan_mailbox(A) stays arash@artaquest.org' );
	$ok( Mcp::titan_mailbox( 'B' ) === 'support@artaquest.org', 'titan_mailbox(B) stays support@artaquest.org' );
	$ok( Mcp::titan_mailbox( 'b' ) === 'support@artaquest.org' && Mcp::titan_mailbox( '' ) === 'arash@artaquest.org', 'titan_mailbox handles lowercase and default A' );

	$tok   = [];
	$pairs = [];
	foreach ( Mcp::LETTERS as $l ) {
		$tok[ $l ] = 'tok-' . $l . '-' . str_repeat( strtolower( $l ), 40 );
		$pairs[]   = $l . ':' . hash( 'sha256', $tok[ $l ] );
	}
	$rpc  = function ( $method, $params = [], $id = 1 ) {
		return json_encode( [ 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params ] );
	};
	$call = function ( $name, $args = [], $who = 'A' ) use ( $rpc, $tok ) {
		return Mcp::serve( $tok[ $who ], $rpc( 'tools/call', [ 'name' => $name, 'arguments' => $args ] ) )->data['result'];
	};

	$GLOBALS['aq_secrets'] = [
		'MCP_NEON_TOKEN_HASHES' => implode( ',', $pairs ),
		'GITHUB_MCP_TOKEN'      => 'ghsecret-value-123456789',
	];
	$wa = json_decode( $call( 'neon_whoami', [], 'A' )['content'][0]['text'] ?? '', true );
	$ok(
		'Neon A' === ( $wa['you'] ?? '' )
		&& 'asn.businesses@gmail.com' === ( $wa['account'] ?? '' )
		&& 'Neon A — asn.businesses@gmail.com' === ( $wa['team'][0] ?? '' )
		&& 6 === count( $wa['team'] ?? [] )
		&& false === strpos( json_encode( $wa ), 'arash@artaquest.org' ),
		'neon_whoami reports Neon A as asn.businesses@gmail.com and never as the Titan mailbox'
	);

	Mcp::$http = function ( $method, $url, $args ) {
		if ( 'GET' === $method && preg_match( '#/pulls/101$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 101, 'state' => 'open', 'merged' => false, 'body' => "- **Actor:** asn.businesses@gmail.com\n- **Critic:** pending\n- **Critic verdict / score:** pending\n- **All MUSTs fixed:** no\n" ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/102$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 102, 'state' => 'open', 'merged' => false, 'body' => "- **Actor:** arash@artaquest.org\n- **Critic:** pending\n- **Critic verdict / score:** pending\n- **All MUSTs fixed:** no\n" ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/103$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 103, 'state' => 'open', 'merged' => false, 'body' => "- **Actor:** support@artaquest.org\n- **Critic:** pending\n- **Critic verdict / score:** pending\n- **All MUSTs fixed:** no\n" ] ) ];
		}
		if ( 'POST' === $method && preg_match( '#/issues/(\d+)/comments$#', $url, $m ) ) {
			return [ 201, json_encode( [ 'html_url' => 'https://github.com/ArtaQuest/artasite/pull/' . $m[1] . '#issuecomment-1' ] ) ];
		}
		if ( 'PATCH' === $method && preg_match( '#/pulls/(\d+)$#', $url, $m ) ) {
			return [ 200, json_encode( [ 'number' => (int) $m[1] ] ) ];
		}
		return [ 404, '{"message":"Not Found"}' ];
	};

	$r_self_a = $call( 'review_submit', [ 'number' => 101, 'verdict' => 'APPROVE', 'score' => 9 ], 'A' );
	$ok( $r_self_a['isError'] && false !== strpos( $r_self_a['content'][0]['text'], 'self-review' ), 'review_submit blocks Neon A self-review when Actor is the Neon A email' );

	$r_other_d = $call( 'review_submit', [ 'number' => 101, 'verdict' => 'APPROVE', 'score' => 9 ], 'D' );
	$ok( false === $r_other_d['isError'], 'review_submit allows Neon D to review Neon A PR' );

	$r_ret_a = $call( 'review_submit', [ 'number' => 102, 'verdict' => 'APPROVE', 'score' => 9 ], 'A' );
	$ok( false === $r_ret_a['isError'], 'review_submit does not identify Titan mailbox arash@artaquest.org as Neon A' );

	$r_self_b = $call( 'review_submit', [ 'number' => 103, 'verdict' => 'APPROVE', 'score' => 9 ], 'B' );
	$ok( $r_self_b['isError'] && false !== strpos( $r_self_b['content'][0]['text'], 'self-review' ), 'review_submit still blocks Neon B self-review by email' );

	echo $fail ? "\n$fail assertion(s) FAILED\n" : "\nneon-a-account: all assertions passed\n";
	exit( $fail ? 1 : 0 );
}
