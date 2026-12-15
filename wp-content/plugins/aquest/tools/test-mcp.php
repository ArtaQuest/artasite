<?php
/**
 * Harness for the ArtaSite MCP server (src/Mcp.php, docs/MCP.md).
 *
 * No WordPress, no database, no network: WP primitives, AQ\Secrets, AQ\Watchdog, AQ\Rest::throttle,
 * AQ\CastRelay and AQ\Health are stubbed and GitHub is a scripted fake behind Mcp::$http.
 *
 * Covers: auth (missing / bad / Bearer / X-AQ-MCP / path token, per-Neon letter, hashes only),
 * HTTPS, failed-login rate limit, JSON-RPC (initialize version negotiation, ping, tools/list schema,
 * notifications → 202, batches, unknown method), tool errors as isError results, the commit guards
 * (no main, no Co-authored-by, no secrets), the merge procedure (draft, head SHA, green checks, squash
 * subject "(#N)", clean body), the relay guard (live, silent relay, T-35 … end+30), relay_stop refusing
 * inside a window, redaction, code extraction, and that no token or secret ever reaches the audit log.
 *
 * Run: php wp-content/plugins/aquest/tools/test-mcp.php   (PASS/FAIL per assertion; non-zero exit on failure)
 */
namespace {
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
	if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', false ); }
	if ( ! defined( 'AQ_VERSION' ) ) { define( 'AQ_VERSION', '9.9.9' ); }
	$GLOBALS['aq_secrets'] = []; $GLOBALS['aq_wd_log'] = []; $GLOBALS['aq_is_ssl'] = true; $GLOBALS['aq_rl'] = [];

	class WP_REST_Response {
		public $data; public $status; public $headers = [];
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
	}
	function is_ssl() { return (bool) $GLOBALS['aq_is_ssl']; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
}

namespace AQ {
	final class Secrets {
		public static function get( $name, $default = '' ) { return array_key_exists( $name, $GLOBALS['aq_secrets'] ) ? (string) $GLOBALS['aq_secrets'][ $name ] : $default; }
	}
	final class Watchdog { public static function note( $line ) { $GLOBALS['aq_wd_log'][] = (string) $line; } }
	final class Rest {
		public static function throttle( $bucket, $limit = 30, $window = 60 ) {
			$k = $bucket . '|' . ( $_SERVER['REMOTE_ADDR'] ?? '0' );
			$GLOBALS['aq_rl'][ $k ] = ( $GLOBALS['aq_rl'][ $k ] ?? 0 ) + 1;
			return $GLOBALS['aq_rl'][ $k ] > $limit;
		}
	}
	final class CastRelay {
		public static $f = [];
		public static $stopped = 0;
		public static function managed() { return true; }
		public static function power() { return [ self::$f['power'], '' ]; }
		public static function healthz() { return [ 0 === self::$f['streams'], self::$f['streams'], 'stub' ]; }
		public static function db_live( $now ) { return self::$f['live']; }
		public static function episodes( $now ) { return self::$f['episodes']; }
		public static function state() { return [ 'log' => [] ]; }
		public static function start_now() { return 'start'; }
		public static function stop_now() { self::$stopped++; return [ true, '' ]; }
		public static function test_now() { return [ true, '' ]; }
	}
	final class Health { public static function run() { return [ [ 'id' => 'x', 'status' => 'pass' ] ]; } }
	require dirname( __DIR__ ) . '/src/Mcp.php';
}

namespace {
	use AQ\Mcp;
	$fails = 0; $n = 0;
	function check( $ok, $what ) { global $fails, $n; $n++; if ( $ok ) { echo "PASS $what\n"; } else { $fails++; echo "FAIL $what\n"; } }

	$tok = [];
	$pairs = [];
	foreach ( [ 'A', 'B', 'C', 'D', 'E' ] as $l ) { $tok[ $l ] = 'tok-' . $l . '-' . str_repeat( strtolower( $l ), 40 ); $pairs[] = $l . ':' . hash( 'sha256', $tok[ $l ] ); }
	$GLOBALS['aq_secrets'] = [ 'MCP_NEON_TOKEN_HASHES' => implode( ',', $pairs ), 'GITHUB_MCP_TOKEN' => 'ghsecret-value-123456789', 'MAIL_TITAN_PASSWORD' => 'titan-pass-987654' ];
	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	$rpc = function ( $method, $params = [], $id = 1 ) { $m = [ 'jsonrpc' => '2.0', 'method' => $method, 'params' => $params ]; if ( null !== $id ) { $m['id'] = $id; } return json_encode( $m ); };

	// ── auth ──
	$r = Mcp::serve( '', $rpc( 'ping' ) );
	check( 401 === $r->status && -32001 === $r->data['error']['code'], 'missing token → 401' );
	check( isset( $r->headers['WWW-Authenticate'] ) && 'no-store' === $r->headers['Cache-Control'], '401 carries WWW-Authenticate and no-store' );
	$r = Mcp::serve( str_repeat( 'x', 40 ), $rpc( 'ping' ) );
	check( 401 === $r->status, 'wrong token → 401' );
	check( '' === Mcp::letter_for( 'short' ), 'short token never matches' );
	check( 'C' === Mcp::letter_for( $tok['C'] ) && 'E' === Mcp::letter_for( $tok['E'] ), 'each token maps to its own Neon' );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tok['B'];
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami', 'arguments' => [] ] ) ) { private $b; function __construct( $b ) { $this->b = $b; } function get_param( $k ) { return null; } function get_body() { return $this->b; } } );
	check( 200 === $r->status && false !== strpos( $r->data['result']['content'][0]['text'], 'Neon B' ), 'Bearer header → Neon B' );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	$_SERVER['HTTP_X_AQ_MCP'] = $tok['D'];
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ) ) { private $b; function __construct( $b ) { $this->b = $b; } function get_param( $k ) { return null; } function get_body() { return $this->b; } } );
	check( false !== strpos( $r->data['result']['content'][0]['text'], 'Neon D' ), 'X-AQ-MCP header → Neon D' );
	unset( $_SERVER['HTTP_X_AQ_MCP'] );
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ), $tok['A'] ) { private $b; private $t; function __construct( $b, $t ) { $this->b = $b; $this->t = $t; } function get_param( $k ) { return 'token' === $k ? $this->t : null; } function get_body() { return $this->b; } } );
	check( false !== strpos( $r->data['result']['content'][0]['text'], 'Neon A' ), 'token in the path → Neon A' );
	$GLOBALS['aq_is_ssl'] = false;
	$r = Mcp::serve( $tok['A'], $rpc( 'ping' ) );
	check( 403 === $r->status, 'plain HTTP refused' );
	$GLOBALS['aq_is_ssl'] = true;
	$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
	$last = null; for ( $i = 0; $i < 21; $i++ ) { $last = Mcp::serve( str_repeat( 'y', 40 ), $rpc( 'ping' ) ); }
	check( 429 === $last->status, '21st failed login in an hour → 429' );
	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

	// ── JSON-RPC ──
	$r = Mcp::serve( $tok['A'], $rpc( 'initialize', [ 'protocolVersion' => '2025-03-26', 'capabilities' => [], 'clientInfo' => [ 'name' => 't', 'version' => '1' ] ] ) );
	$res = $r->data['result'];
	check( '2025-03-26' === $res['protocolVersion'] && 'artasite' === $res['serverInfo']['name'] && isset( $res['capabilities']['tools'] ), 'initialize echoes a supported version' );
	$r = Mcp::serve( $tok['A'], $rpc( 'initialize', [ 'protocolVersion' => '1999-01-01' ] ) );
	check( '2025-06-18' === $r->data['result']['protocolVersion'], 'initialize offers the latest version for an unknown one' );
	$r = Mcp::serve( $tok['A'], $rpc( 'notifications/initialized', [], null ) );
	check( 202 === $r->status && null === $r->data, 'notification → 202, no body' );
	$r = Mcp::serve( $tok['A'], $rpc( 'ping' ) );
	check( 200 === $r->status && '{}' === json_encode( $r->data['result'] ), 'ping → {}' );
	$r = Mcp::serve( $tok['A'], $rpc( 'nope/x' ) );
	check( -32601 === $r->data['error']['code'], 'unknown method → -32601' );
	$r = Mcp::serve( $tok['A'], '{not json' );
	check( 400 === $r->status && -32700 === $r->data['error']['code'], 'bad JSON → -32700' );
	$r = Mcp::serve( $tok['A'], '[' . $rpc( 'ping', [], 1 ) . ',' . $rpc( 'ping', [], 2 ) . ']' );
	check( 2 === count( $r->data ) && 2 === $r->data[1]['id'], 'batch → array of responses' );
	$r = Mcp::serve( $tok['A'], $rpc( 'tools/list' ) );
	$tools = $r->data['result']['tools'];
	$names = array_column( $tools, 'name' );
	check( count( $tools ) >= 25 && in_array( 'gh_merge_pr', $names, true ) && in_array( 'relay_guard', $names, true ) && in_array( 'mail_codes', $names, true ), 'tools/list has the tool set (' . count( $tools ) . ')' );
	$schemas_ok = true;
	foreach ( $tools as $t ) { if ( 'object' !== $t['inputSchema']['type'] || ! preg_match( '/^[a-z_]{3,40}$/', $t['name'] ) || '' === $t['description'] ) { $schemas_ok = false; } }
	check( $schemas_ok, 'every tool has a name, description and object inputSchema' );
	check( false !== strpos( json_encode( $tools ), '"properties":{}' ), 'empty properties serialise as an object' );

	// ── tool errors ──
	$call = function ( $name, $args = [], $who = 'A' ) use ( $rpc, $tok ) { return Mcp::serve( $tok[ $who ], $rpc( 'tools/call', [ 'name' => $name, 'arguments' => $args ] ) )->data['result']; };
	check( true === $call( 'no_such' )['isError'], 'unknown tool → isError' );
	check( true === $call( 'gh_get_file' )['isError'] && false !== strpos( $call( 'gh_get_file' )['content'][0]['text'], 'missing argument' ), 'missing argument → isError' );

	// ── scripted GitHub ──
	$GLOBALS['gh_calls'] = []; $GLOBALS['gh_pr'] = [];
	Mcp::$http = function ( $method, $url, $args ) {
		$GLOBALS['gh_calls'][] = [ $method, $url, $args['body'] ?? null, $args['headers']['Authorization'] ?? '' ];
		$p = $GLOBALS['gh_pr'];
		if ( preg_match( '#/pulls/7$#', $url ) && 'GET' === $method ) { return [ 200, json_encode( $p ) ]; }
		if ( false !== strpos( $url, '/check-runs' ) ) { return [ 200, json_encode( [ 'check_runs' => $GLOBALS['gh_checks'] ] ) ]; }
		if ( preg_match( '#/pulls/7/merge$#', $url ) ) { return [ 200, json_encode( [ 'sha' => 'm3rg3d', 'merged' => true ] ) ]; }
		if ( preg_match( '#/git/commits/m3rg3d$#', $url ) ) { return [ 200, json_encode( [ 'message' => "T (#7)\n\nClean body." ] ) ]; }
		if ( preg_match( '#/contents/README.md#', $url ) ) { return [ 200, json_encode( [ 'sha' => 's', 'content' => base64_encode( "l1\nl2\nl3\nghsecret-value-123456789" ) ] ) ]; }
		return [ 404, '{"message":"Not Found"}' ];
	};
	$r = $call( 'gh_get_file', [ 'path' => 'README.md', 'start_line' => 2, 'end_line' => 4 ] );
	check( false === $r['isError'] && false !== strpos( $r['content'][0]['text'], 'l2' ) && false === strpos( $r['content'][0]['text'], 'l1' ), 'gh_get_file honours the line range' );
	check( false === strpos( $r['content'][0]['text'], 'ghsecret-value-123456789' ) && false !== strpos( $r['content'][0]['text'], '[redacted]' ), 'a server secret in tool output is redacted' );
	check( 'Bearer ghsecret-value-123456789' === end( $GLOBALS['gh_calls'] )[3], 'GitHub is called with GITHUB_MCP_TOKEN' );

	$GLOBALS['gh_calls'] = [];
	$r = $call( 'gh_commit_files', [ 'branch' => 'main', 'message' => 'x', 'files' => [ [ 'path' => 'a', 'content' => 'b' ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'never commit to main' ) && ! $GLOBALS['gh_calls'], 'commit to main refused before any GitHub call' );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => "x\n\nCo-authored-by: a <b@c>", 'files' => [ [ 'path' => 'a', 'content' => 'b' ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'Co-authored-by' ), 'Co-authored-by trailer refused' );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'a.txt', 'content' => 'ghp_' . str_repeat( 'A', 36 ) ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'GitHub token' ), 'a token in file content refused' );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'tools/.env', 'content' => 'A=1' ] ] ] );
	check( $r['isError'], '.env file refused' );
	$r = $call( 'gh_create_branch', [ 'branch' => 'main' ] );
	check( $r['isError'], 'creating "main" refused' );

	$GLOBALS['gh_pr'] = [ 'state' => 'open', 'draft' => true, 'base' => [ 'ref' => 'main' ], 'head' => [ 'sha' => 'abcdef1234567890', 'ref' => 'b' ], 'title' => 'T' ];
	$GLOBALS['gh_checks'] = [ [ 'name' => 'verify', 'status' => 'completed', 'conclusion' => 'success', 'id' => 1 ] ];
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'draft' ), 'merge refuses a draft' );
	$GLOBALS['gh_pr']['draft'] = false;
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => '9999999' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'not the reviewed' ), 'merge refuses a moved head' );
	$GLOBALS['gh_checks'] = [ [ 'name' => 'protocol', 'status' => 'in_progress', 'conclusion' => null, 'id' => 2 ] ];
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'still running' ), 'merge refuses while checks run' );
	$GLOBALS['gh_checks'] = [ [ 'name' => 'protocol', 'status' => 'completed', 'conclusion' => 'failure', 'id' => 2 ] ];
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'not green' ), 'merge refuses a red check' );
	$GLOBALS['gh_checks'] = [ [ 'name' => 'verify', 'status' => 'completed', 'conclusion' => 'success', 'id' => 1 ] ];
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => "Fine.\nReview: Neon D" ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'trailer' ), 'merge refuses a Key: value body' );
	$GLOBALS['gh_calls'] = [];
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Clean body.' ] );
	$put = null; foreach ( $GLOBALS['gh_calls'] as $c ) { if ( 'PUT' === $c[0] ) { $put = json_decode( $c[2], true ); } }
	check( false === $r['isError'] && $put && 'squash' === $put['merge_method'] && 'abcdef1234567890' === $put['sha'] && 'T (#7)' === $put['commit_title'] && 'Clean body.' === $put['commit_message'], 'merge: squash, match-head-commit, "<title> (#N)", clean body' );
	check( false !== strpos( $r['content'][0]['text'], '"trailers_clean": true' ), 'merge verifies the commit has no trailers' );

	// ── relay guard ──
	$now = 1800000000;
	[ $ok ] = Mcp::guard( $now, [], true, 0, 'running' );
	check( ! $ok, 'guard: live in the DB → refuse' );
	[ $ok ] = Mcp::guard( $now, [], false, 1, 'running' );
	check( ! $ok, 'guard: a stream on /healthz → refuse' );
	[ $ok ] = Mcp::guard( $now, [], false, -1, 'running' );
	check( ! $ok, 'guard: silent relay on a running VM → refuse' );
	[ $ok ] = Mcp::guard( $now, [], false, -1, 'deallocated' );
	check( $ok, 'guard: silent relay on a deallocated VM → fine' );
	[ $ok ] = Mcp::guard( $now, [ [ $now + 2000, $now + 5600, 3 ] ], false, 0, 'running' );
	check( ! $ok, 'guard: 33 min before an episode (inside T-35) → refuse' );
	[ $ok ] = Mcp::guard( $now, [ [ $now + 2200, $now + 5800, 3 ] ], false, 0, 'running' );
	check( $ok, 'guard: 36 min before an episode → fine' );
	[ $ok ] = Mcp::guard( $now, [ [ $now + 2200, $now + 5800, 3 ] ], false, 0, 'running', 600 );
	check( ! $ok, 'guard: margin pushes the window earlier' );
	[ $ok ] = Mcp::guard( $now, [ [ $now - 4000, $now - 1000, 3 ] ], false, 0, 'running' );
	check( ! $ok, 'guard: 17 min after the end (inside end+30) → refuse' );
	[ $ok ] = Mcp::guard( $now, [ [ $now - 6000, $now - 1900, 3 ] ], false, 0, 'running' );
	check( $ok, 'guard: 32 min after the end → fine' );
	Mcp::$now = $now;
	\AQ\CastRelay::$f = [ 'power' => 'running', 'streams' => 0, 'live' => false, 'episodes' => [ [ $now + 600, $now + 4200, 5 ] ] ];
	$r = $call( 'relay_stop' );
	check( $r['isError'] && 0 === \AQ\CastRelay::$stopped, 'relay_stop refuses inside a window and never calls Azure' );
	\AQ\CastRelay::$f['episodes'] = [];
	$r = $call( 'relay_stop' );
	check( ! $r['isError'] && 1 === \AQ\CastRelay::$stopped, 'relay_stop deallocates when the guard allows' );

	// ── mail ──
	check( [ '123456' ] === Mcp::codes_in( 'G-123456 is your Google verification code' ), 'codes: Google G-code' );
	check( in_array( '847201', Mcp::codes_in( 'Your sign-in code: 847201' ), true ), 'codes: "code: NNNNNN"' );
	check( [] === Mcp::codes_in( 'Invoice 2026 total 1234' ), 'codes: no false positive' );
	if ( ! function_exists( 'imap_open' ) ) {
		$r = $call( 'mail_list' );
		check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'imap' ), 'mail without php-imap → clear error' );
	}

	// ── audit ──
	$log = implode( "\n", $GLOBALS['aq_wd_log'] );
	$leak = false;
	foreach ( $tok as $t ) { if ( false !== strpos( $log, $t ) ) { $leak = true; } }
	foreach ( [ 'ghsecret-value-123456789', 'titan-pass-987654' ] as $s ) { if ( false !== strpos( $log, $s ) ) { $leak = true; } }
	check( ! $leak, 'no token or secret in the audit log' );
	check( false !== strpos( $log, 'mcp neon=B neon_whoami ok' ) && false !== strpos( $log, 'mcp neon=- auth bad-token' ), 'audit names the Neon and the tool' );

	echo ( $fails ? "FAIL" : "OK" ) . " test-mcp: " . ( $n - $fails ) . "/$n passed\n";
	exit( $fails ? 1 : 0 );
}
