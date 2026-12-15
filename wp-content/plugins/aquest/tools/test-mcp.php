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
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
	}
	function is_ssl() { return (bool) $GLOBALS['aq_is_ssl']; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
	function add_filter( $tag, $cb, $prio = 10, $n = 1 ) { $GLOBALS['aq_filters'][ $tag ] = $cb; return true; }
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
		public static $healthz_ok = null;
		public static function healthz() { return [ null === self::$healthz_ok ? 0 === self::$f['streams'] : self::$healthz_ok, self::$f['streams'], 'stub' ]; }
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
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami', 'arguments' => [] ] ) ) { private $b; function __construct( $b ) { $this->b = $b; } function get_param( $k ) { return null; } function get_url_params() { return []; } function get_body() { return $this->b; } } );
	check( 200 === $r->status && false !== strpos( $r->data['result']['content'][0]['text'], 'Neon B' ), 'Bearer header → Neon B' );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	$_SERVER['HTTP_X_AQ_MCP'] = $tok['D'];
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ) ) { private $b; function __construct( $b ) { $this->b = $b; } function get_param( $k ) { return null; } function get_url_params() { return []; } function get_body() { return $this->b; } } );
	check( false !== strpos( $r->data['result']['content'][0]['text'], 'Neon D' ), 'X-AQ-MCP header → Neon D' );
	unset( $_SERVER['HTTP_X_AQ_MCP'] );
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ), $tok['A'] ) { private $b; private $t; function __construct( $b, $t ) { $this->b = $b; $this->t = $t; } function get_param( $k ) { return 'token' === $k ? $this->t : null; } function get_url_params() { return [ 'token' => $this->t ]; } function get_body() { return $this->b; } } );
	check( false !== strpos( $r->data['result']['content'][0]['text'], 'Neon A' ), 'token in the path → Neon A' );
	// MUST 3: ?token= / a JSON "token" field (both surface through get_param, not get_url_params) are never a credential
	$qreq = function ( $b, $t ) { return new class( $b, $t ) { private $b; private $t; function __construct( $b, $t ) { $this->b = $b; $this->t = $t; } function get_param( $k ) { return 'token' === $k ? $this->t : null; } function get_url_params() { return []; } function get_body() { return $this->b; } }; };
	$r = Mcp::rest_post( $qreq( $rpc( 'ping' ), $tok['A'] ) );
	check( 401 === $r->status, 'MUST3: a ?token= / body token (get_param only) is refused → 401' );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tok['B'];
	$r = Mcp::rest_post( $qreq( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ), $tok['A'] ) );
	check( 200 === $r->status && false !== strpos( $r->data['result']['content'][0]['text'], 'Neon B' ), 'MUST3: a body/query token cannot override the Authorization header' );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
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
	check( true === Mcp::serve_empty( false, $r ) && false === Mcp::serve_empty( false, new WP_REST_Response( null, 202 ) ) && 'x' === Mcp::serve_empty( 'x', new WP_REST_Response( [], 200 ) ), 'the 202 is served with an empty body (rest_pre_serve_request), other responses untouched' );
	check( ! empty( $GLOBALS['aq_filters'] ), '202 registers the rest_pre_serve_request filter' );
	$r = Mcp::serve( $tok['A'], '"str"' ); check( 400 === $r->status && -32600 === $r->data['error']['code'], 'valid JSON that is not an object → -32600' );
	$r = Mcp::serve( $tok['A'], '123' ); check( -32600 === $r->data['error']['code'], 'a JSON number → -32600' );
	$r = Mcp::serve( $tok['A'], 'null' ); check( -32600 === $r->data['error']['code'], 'JSON null → -32600' );
	$r = Mcp::serve( $tok['A'], json_encode( [ 'id' => 1, 'method' => 'ping' ] ) ); check( -32600 === $r->data['error']['code'], 'missing jsonrpc:"2.0" → -32600' );
	$r = Mcp::serve( $tok['A'], json_encode( [ 'jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping' ] ) ); check( -32600 === $r->data['error']['code'], 'jsonrpc 1.0 → -32600' );
	$r = Mcp::serve( $tok['A'], json_encode( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => [ 'x' ] ] ) ); check( -32600 === $r->data['error']['code'] && 1 === $r->data['id'], 'array method → -32600 (id echoed), no warning' );
	$r = Mcp::serve( $tok['A'], json_encode( [ 'jsonrpc' => '2.0', 'id' => 5, 'result' => [] ] ) ); check( 202 === $r->status, 'a client response is swallowed → 202' );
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
	$prot = function ( $name, $args ) use ( $rpc, $tok ) { return Mcp::serve( $tok['A'], $rpc( 'tools/call', [ 'name' => $name, 'arguments' => $args ] ) )->data; };
	$d = $prot( 'no_such', [] );
	check( -32602 === $d['error']['code'] && ! isset( $d['result'] ), 'unknown tool → protocol error -32602' );
	$d = $prot( 'gh_get_file', [] );
	check( -32602 === $d['error']['code'] && false !== strpos( $d['error']['message'], 'missing argument: path' ), 'missing argument → protocol error -32602' );
	$d = Mcp::serve( $tok['A'], $rpc( 'tools/call', [ 'name' => 'gh_get_file', 'arguments' => 'x' ] ) )->data;
	check( -32602 === $d['error']['code'], 'arguments that are not an object → -32602' );
	$d = Mcp::serve( $tok['A'], $rpc( 'tools/call', [ 'arguments' => [] ] ) )->data;
	check( -32602 === $d['error']['code'], 'tools/call without a name → -32602' );
	check( true === Mcp::call( 'no_such', [] )['isError'], 'Mcp::call still answers isError when used directly' );
	check( false !== strpos( Mcp::call( 'neon_whoami', [] )['content'][0]['text'], '"you": "Neon "' ), 'the Neon letter is reset after serve() (no leak across calls)' );

	// ── scripted GitHub ──
	$GLOBALS['gh_calls'] = []; $GLOBALS['gh_pr'] = [];
	Mcp::$http = function ( $method, $url, $args ) {
		$GLOBALS['gh_calls'][] = [ $method, $url, $args['body'] ?? null, $args['headers']['Authorization'] ?? '' ];
		$p = $GLOBALS['gh_pr'];
		if ( preg_match( '#/pulls/7$#', $url ) && 'GET' === $method ) { return [ 200, json_encode( $p ) ]; }
		if ( false !== strpos( $url, '/check-runs' ) ) { return [ 200, json_encode( [ 'check_runs' => $GLOBALS['gh_checks'] ] ) ]; }
		if ( preg_match( '#/pulls/7/merge$#', $url ) ) { return [ 200, json_encode( [ 'sha' => 'm3rg3d', 'merged' => true ] ) ]; }
		if ( preg_match( '#/git/commits/m3rg3d$#', $url ) && ! empty( $GLOBALS['gh_nomergefetch'] ) ) { return [ 502, 'bad gateway' ]; }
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

	// ── MUST 1: branch-guard bypass ──
	$evil = [ '/main', '//main', 'foo/../main', 'refs/heads/main', 'heads/main', '/refs/heads/main', 'refs/heads/../heads/main', 'MAIN', 'Main', ' main ', 'main/', './main', 'main/.', 'x/./../main', "main\n", 'refs/heads/master', '/master', 'foo/../master', '\\main', 'foo\\..\\main' ];
	$allprot = true; foreach ( $evil as $b ) { if ( ! Mcp::protected_branch( $b ) ) { $allprot = false; echo "  not protected: " . json_encode( $b ) . "\n"; } }
	check( $allprot, 'protected_branch canonicalises every spelling of main/master (' . count( $evil ) . ' variants)' );
	check( ! Mcp::protected_branch( 'feat/main' ) && ! Mcp::protected_branch( 'maintenance' ) && ! Mcp::protected_branch( 'feat/x' ) && ! Mcp::protected_branch( 'main-2' ), 'protected_branch does not over-match' );
	$GLOBALS['gh_calls'] = [];
	$all_refused = true;
	foreach ( $evil as $b ) {
		foreach ( [ [ 'gh_commit_files', [ 'branch' => $b, 'message' => 'x', 'files' => [ [ 'path' => 'a', 'content' => 'b' ] ] ] ], [ 'gh_create_branch', [ 'branch' => $b ] ], [ 'gh_create_pr', [ 'head' => $b, 'title' => 't', 'body' => 'b' ] ] ] as [ $tool, $args ] ) {
			$r = $call( $tool, $args );
			if ( ! $r['isError'] ) { $all_refused = false; echo "  accepted: $tool " . json_encode( $b ) . "\n"; }
		}
	}
	check( $all_refused && ! $GLOBALS['gh_calls'], 'gh_commit_files / gh_create_branch / gh_create_pr refuse every main spelling before any GitHub call' );
	$bad_names = [ '', '/x', 'x/', 'a//b', 'a/../b', '..', '.', 'a/.', 'a/./b', 'x.lock', 'a/x.lock/b', 'a b', "a\tb", "a\x01b", 'a~b', 'a^b', 'a:b', 'a?b', 'a*b', 'a[b', 'a\\b', 'a@{b', '.hidden', 'a/.hidden', 'x.', '-rf', 'refs/heads/x', 'heads/x', 'refs/tags/x', str_repeat( 'a', 101 ), 'a;b', 'a%2e%2e' ];
	$strict = true; foreach ( $bad_names as $b ) { if ( Mcp::valid_branch( $b ) ) { $strict = false; echo "  valid_branch accepted: " . json_encode( $b ) . "\n"; } }
	check( $strict, 'valid_branch rejects ' . count( $bad_names ) . ' malformed names' );
	check( Mcp::valid_branch( 'feat/mcp-fix_1.2' ) && Mcp::valid_branch( 'site-mcp-server' ) && Mcp::valid_branch( 'neon-d/s7' ), 'valid_branch accepts ordinary names' );
	$GLOBALS['gh_calls'] = [];
	$r = $call( 'gh_commit_files', [ 'branch' => 'a b', 'message' => 'x', 'files' => [ [ 'path' => 'a', 'content' => 'b' ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'bad branch name' ) && ! $GLOBALS['gh_calls'], 'gh_commit_files: a malformed (non-main) branch → bad branch name' );
	$r = $call( 'gh_create_pr', [ 'head' => 'owner:feat', 'title' => 't', 'body' => 'b' ] );
	check( $r['isError'] && ! $GLOBALS['gh_calls'], 'gh_create_pr: a "fork:branch" head is refused' );

	// ── MUST 2: path / ref traversal ──
	$bad_paths = [ '', '.', '..', '../x', 'a/../b', 'a/..', '../../issues', '/etc/passwd', '/x', 'a//b', "a\0b", "a\nb", './a', 'a/./b', '.git/config', '.GIT/config', 'a\\b', '/' ];
	$pstrict = true; foreach ( $bad_paths as $p ) { if ( '' !== Mcp::clean_repo_path( $p ) ) { $pstrict = false; echo "  clean_repo_path accepted: " . json_encode( $p ) . "\n"; } }
	check( $pstrict, 'clean_repo_path rejects ' . count( $bad_paths ) . ' unsafe paths' );
	check( 'wp-content/plugins/aquest/src/Mcp.php' === Mcp::clean_repo_path( 'wp-content/plugins/aquest/src/Mcp.php' ) && 'docs' === Mcp::clean_repo_path( 'docs/' ) && '.github/workflows/ci.yml' === Mcp::clean_repo_path( '.github/workflows/ci.yml' ) && 'a..b.txt' === Mcp::clean_repo_path( 'a..b.txt' ), 'clean_repo_path keeps ordinary paths (dir/, .github/, a..b.txt)' );
	$GLOBALS['gh_calls'] = [];
	$tr = true;
	foreach ( [ '../../issues', '../../../../user', '/x', 'a/../../b', 'a//b' ] as $p ) { if ( ! $call( 'gh_get_file', [ 'path' => $p ] )['isError'] ) { $tr = false; echo "  gh_get_file accepted $p\n"; } }
	check( $tr && ! $GLOBALS['gh_calls'], 'gh_get_file refuses traversal paths before any GitHub call' );
	$tr = true;
	foreach ( [ '..', '.', '../x', 'a/../b', '/x', "a\0b" ] as $p ) { if ( ! $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => $p, 'content' => 'b' ] ] ] )['isError'] ) { $tr = false; echo "  gh_commit_files accepted path $p\n"; } }
	check( $tr && ! $GLOBALS['gh_calls'], 'gh_commit_files refuses traversal paths before any GitHub call' );
	$tr = true;
	foreach ( [ [ 'gh_ci', 'ref' ], [ 'gh_tree', 'ref' ], [ 'gh_create_branch', 'from' ], [ 'gh_compare', 'head' ], [ 'gh_compare', 'base' ] ] as [ $tool, $k ] ) {
		foreach ( [ '..', '.', 'a/../b', "x\ny", 'a b' ] as $v ) {
			$args = [ 'ref' => 'main', 'branch' => 'feat/ok', 'head' => 'feat/x' ]; $args[ $k ] = $v;
			if ( ! $call( $tool, $args )['isError'] ) { $tr = false; echo "  $tool accepted $k=" . json_encode( $v ) . "\n"; }
		}
	}
	check( $tr && ! $GLOBALS['gh_calls'], 'gh_ci / gh_tree / gh_create_branch(from) / gh_compare refuse "." ".." and malformed refs before any GitHub call' );
	check( Mcp::valid_ref( 'main' ) && Mcp::valid_ref( 'v1.2.3' ) && Mcp::valid_ref( 'abcdef1234567890abcdef1234567890abcdef12' ) && Mcp::valid_ref( 'feat/x' ) && ! Mcp::valid_ref( '..' ) && ! Mcp::valid_ref( '.' ), 'valid_ref: branches, tags, SHAs ok; "." ".." not' );
	$call( 'gh_get_file', [ 'path' => 'README.md', 'ref' => 'main' ] );
	check( (bool) preg_match( '#/contents/README\.md\?ref=main$#', end( $GLOBALS['gh_calls'] )[1] ), 'an ordinary gh_get_file still reaches /contents/README.md?ref=main' );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'k/.ENV', 'content' => 'A=1' ], ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'credential file' ), 'credential filenames are matched case-insensitively (.ENV)' );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'K.PEM', 'content' => 'A=1' ], ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'credential file' ), 'credential filenames are matched case-insensitively (.PEM)' );

	// ── secrets in messages, titles and bodies ──
	$GLOBALS['gh_calls'] = [];
	$gh = 'ghp_' . str_repeat( 'B', 36 );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => "add\n\n" . $gh, 'files' => [ [ 'path' => 'a.txt', 'content' => 'b' ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'commit message' ), 'a token in a commit message refused' );
	$r = $call( 'gh_create_pr', [ 'head' => 'feat/x', 'title' => 'x ' . $gh, 'body' => 'b' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'title' ), 'a token in a PR title refused' );
	$r = $call( 'gh_create_pr', [ 'head' => 'feat/x', 'title' => 't', 'body' => 'x ' . $gh ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'body' ), 'a token in a PR body refused' );
	$r = $call( 'gh_update_pr', [ 'number' => 7, 'title' => 'x ' . $gh ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'title' ), 'a token in an updated PR title refused' );
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Plain words ' . $gh ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'merge body' ), 'a token in a merge body refused' );
	check( ! $GLOBALS['gh_calls'], 'none of those reached GitHub' );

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
	// the post-merge fetch failing must not read as "clean"
	$GLOBALS['gh_nomergefetch'] = true;
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Clean body.' ] );
	check( false === $r['isError'] && false !== strpos( $r['content'][0]['text'], '"trailers_clean": false' ) && false !== strpos( $r['content'][0]['text'], 'could not re-read' ), 'merge: a failed post-merge fetch → trailers_clean false + note' );
	unset( $GLOBALS['gh_nomergefetch'] );
	// "Key:value" without a space is still a trailer
	check( '' !== Mcp::bad_body( "Fine.\nReviewed-by:Neon D" ) && '' !== Mcp::bad_body( "Fine.\nSigned-off-by:x" ), 'bad_body catches Key:value without a space' );
	check( '' === Mcp::bad_body( 'Plain sentences only. Nothing else here.' ), 'bad_body: plain prose is clean' );
	// checks_green needs at least one success
	check( ! Mcp::checks_green( [ [ 'name' => 'a', 'status' => 'completed', 'conclusion' => 'skipped' ], [ 'name' => 'b', 'status' => 'completed', 'conclusion' => 'neutral' ] ] )[0], 'checks_green: all skipped/neutral is not green' );
	check( Mcp::checks_green( [ [ 'name' => 'a', 'status' => 'completed', 'conclusion' => 'skipped' ], [ 'name' => 'b', 'status' => 'completed', 'conclusion' => 'success' ] ] )[0], 'checks_green: one success + skipped is green' );
	check( ! Mcp::checks_green( [] )[0] && ! Mcp::checks_green( null )[0], 'checks_green: none / unreadable is not green' );
	$GLOBALS['gh_checks'] = [ [ 'name' => 'verify', 'status' => 'completed', 'conclusion' => 'skipped', 'id' => 1 ] ];
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Clean body.' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'no check succeeded' ), 'merge refuses when every check was skipped' );
	$GLOBALS['gh_checks'] = [ [ 'name' => 'verify', 'status' => 'completed', 'conclusion' => 'success', 'id' => 1 ] ];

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
	[ $ok ] = Mcp::guard( $now, [], false, 0, 'running', 0, false );
	check( ! $ok, 'guard: a failed /healthz (0 streams reported) on a running VM → refuse' );
	[ $ok ] = Mcp::guard( $now, [], false, 0, 'running', 0, true );
	check( $ok, 'guard: a healthy /healthz with 0 streams → fine' );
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
	\AQ\CastRelay::$healthz_ok = false; // /healthz failed even though it "reports" 0 streams
	$r = $call( 'relay_stop' );
	check( $r['isError'] && 0 === \AQ\CastRelay::$stopped, 'relay_stop refuses on a failed /healthz while the VM runs' );
	\AQ\CastRelay::$healthz_ok = null;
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

	// ── JSON output ──
	$d = Mcp::serve( $tok['A'], $rpc( 'tools/call', [ 'name' => 'neon_whoami', 'arguments' => [] ] ) )->data['result'];
	check( '' !== $d['content'][0]['text'], 'normal results are non-empty' );
	$rr = ( new ReflectionMethod( Mcp::class, 'result' ) ); $rr->setAccessible( true );
	$out = $rr->invoke( null, [ 'log' => "ok \xff\xfe bad bytes" ], false );
	check( '' !== $out['content'][0]['text'] && false !== strpos( $out['content'][0]['text'], 'bad bytes' ), 'invalid UTF-8 in a result is substituted, not turned into an empty string' );

	// ── transport ──
	$GLOBALS['aq_is_ssl'] = false; $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
	$r = Mcp::serve( $tok['A'], $rpc( 'ping' ) );
	check( 403 === $r->status, 'a spoofed X-Forwarded-Proto: https is not trusted — only is_ssl() counts' );
	unset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ); $GLOBALS['aq_is_ssl'] = true;
	$r = Mcp::rest_get( null );
	check( 405 === $r->status && 'POST' === $r->headers['Allow'], 'GET → 405 with Allow: POST' );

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
