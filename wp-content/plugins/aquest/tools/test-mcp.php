<?php
/**
 * Harness for the ArtaSite MCP server (src/Mcp.php, docs/MCP.md).
 *
 * No WordPress, no database, no network: WP primitives, AQ\Secrets, AQ\Watchdog, AQ\Rest::throttle,
 * AQ\CastRelay and AQ\Health are stubbed and GitHub is a scripted fake behind Mcp::$http.
 *
 * Covers: auth (missing / bad / Bearer / X-AQ-MCP / path token / get_header variations, per-Neon
 * letter, hashes only), HTTPS, failed-login & authenticated 600/h per-Neon rate limits (429 +
 * Retry-After), JSON-RPC (initialize version negotiation, ping, tools/list schema, prompts/list,
 * prompts/get, notifications → 202, batches & MAX_BATCH cap, empty [] → 400, unknown method),
 * strict argument type checking for every tool (-32602 naming the field), tool errors as isError
 * results, site_health Health::OK handling, Health::check_api() against real Rest::ROUTES, the
 * commit guards (no main, no Co-authored-by, no secrets), review_submit (self-review guard,
 * comment marker, PR body updating), gh_pr_comments (issue + review comments, since, limit,
 * capping), task board (task_next, task_claim, task_report, token-derived identity and auth
 * refusals), lean responses (gh_pr_files pagination/filtering, gh_ci_log failing-step extraction
 * & 8000-char cap, global MAX_TEXT truncation, terse <=120-char tool descriptions), segment-by-
 * segment ref encoding, the merge procedure (draft, head SHA, green checks, squash subject "(#N)",
 * clean body + bare URL handling), the relay guard (live, silent relay, T-35 … end+30), relay_stop
 * refusing inside a window, relay ops (relay_logs/exec/deploy/rollback/job: not configured, bad
 * arguments, relay_guard, verified deploy SHA, deploy lock, job cleanup, output scrubbing), redaction, code extraction, and that no token or secret ever reaches
 * the audit log.
 *
 * Also covers: allowlisted public key, Neon-to-Neon mailbox (neon_send, neon_inbox, neon_reply,
 * neon_sent), issue read tools (gh_issue_get, gh_issue_comments, gh_list_issues), and 403 hint.
 *
 * Run: php wp-content/plugins/aquest/tools/test-mcp.php   (PASS/FAIL per assertion; non-zero exit on failure)
 */
namespace {
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
	if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', false ); }
	if ( ! defined( 'AQ_VERSION' ) ) { define( 'AQ_VERSION', '9.9.9' ); }
	$GLOBALS['aq_secrets'] = []; $GLOBALS['aq_wd_log'] = []; $GLOBALS['aq_is_ssl'] = true; $GLOBALS['aq_rl'] = []; $GLOBALS['aq_headers'] = [];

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
	if ( ! function_exists( 'getallheaders' ) ) {
		function getallheaders() { return $GLOBALS['aq_headers'] ?? []; }
	}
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
		public static $http = null; // CastRelayOps shares this ARM seam
		public static $now = null;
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
	final class Health {
		const OK = 'ok';
		const WARN = 'warn';
		const FAIL = 'fail';
		public static $rows = [ [ 'id' => 'x', 'group' => 'api', 'label' => 'Route handlers', 'status' => 'ok', 'detail' => '' ] ];
		public static function run() { return self::$rows; }
	}
	require dirname( __DIR__ ) . '/src/Mcp.php';
	require dirname( __DIR__ ) . '/src/CastRelayOps.php';
}

namespace {
	use AQ\Mcp;
	$fails = 0; $n = 0;
	function check( $ok, $what ) { global $fails, $n; $n++; if ( $ok ) { echo "PASS $what\n"; } else { $fails++; echo "FAIL $what\n"; } }

	$tok = [];
	$pairs = [];
	foreach ( [ 'A', 'B', 'C', 'D', 'E', 'F' ] as $l ) { $tok[ $l ] = 'tok-' . $l . '-' . str_repeat( strtolower( $l ), 40 ); $pairs[] = $l . ':' . hash( 'sha256', $tok[ $l ] ); }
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
	check( 'A' === Mcp::letter_for( $tok['A'] ) && 'B' === Mcp::letter_for( $tok['B'] ) && 'C' === Mcp::letter_for( $tok['C'] ) && 'D' === Mcp::letter_for( $tok['D'] ) && 'E' === Mcp::letter_for( $tok['E'] ) && 'F' === Mcp::letter_for( $tok['F'] ), 'each token A–F maps to its own Neon' );
	$rf = Mcp::serve( $tok['F'], $rpc( 'tools/call', [ 'name' => 'neon_whoami', 'arguments' => [] ] ) );
	$wf = json_decode( $rf->data['result']['content'][0]['text'] ?? '', true );
	check( 200 === $rf->status && 'Neon F' === ( $wf['you'] ?? '' ) && 'arash.ashrafnejad@gmail.com' === ( $wf['account'] ?? '' ) && 6 === count( $wf['team'] ?? [] ), 'Neon F authenticates and neon_whoami lists all 6 accounts' );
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
	check( 429 === $last->status && '3600' === ( $last->headers['Retry-After'] ?? '' ), '21st failed login in an hour → 429 with Retry-After' );
	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

	// ── JSON-RPC ──
	$r = Mcp::serve( $tok['A'], $rpc( 'initialize', [ 'protocolVersion' => '2025-03-26', 'capabilities' => [], 'clientInfo' => [ 'name' => 't', 'version' => '1' ] ] ) );
	$res = $r->data['result'];
	check( '2025-03-26' === $res['protocolVersion'] && 'artasite' === $res['serverInfo']['name'] && isset( $res['capabilities']['tools'] ) && isset( $res['capabilities']['prompts'] ), 'initialize echoes a supported version and advertises tools + prompts' );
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
	check(
		count( $tools ) >= 37
		&& in_array( 'neon_send', $names, true )
		&& in_array( 'neon_inbox', $names, true )
		&& in_array( 'neon_reply', $names, true )
		&& in_array( 'neon_sent', $names, true )
		&& in_array( 'gh_issue_get', $names, true )
		&& in_array( 'gh_issue_comments', $names, true )
		&& in_array( 'gh_list_issues', $names, true )
		&& in_array( 'gh_merge_pr', $names, true )
		&& in_array( 'review_submit', $names, true )
		&& in_array( 'gh_pr_comments', $names, true )
		&& in_array( 'task_next', $names, true )
		&& in_array( 'task_claim', $names, true )
		&& in_array( 'task_report', $names, true )
		&& in_array( 'relay_guard', $names, true )
		&& in_array( 'mail_codes', $names, true ),
		'tools/list has the full tool set including mailbox and issue read tools (' . count( $tools ) . ')'
	);
	$schemas_ok = true;
	$terse_ok   = true;
	foreach ( $tools as $t ) {
		if ( 'object' !== $t['inputSchema']['type'] || ! preg_match( '/^[a-z_]{3,40}$/', $t['name'] ) || '' === $t['description'] ) { $schemas_ok = false; }
		if ( mb_strlen( $t['description'] ) > 120 ) { $terse_ok = false; echo "  long desc: {$t['name']} (" . mb_strlen( $t['description'] ) . ")\n"; }
	}
	check( $schemas_ok, 'every tool has a name, description and object inputSchema' );
	check( $terse_ok, 'every tool description is <= 120 chars' );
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
	check( false !== strpos( Mcp::call( 'neon_whoami', [] )['content'][0]['text'], '"you":"Neon "' ), 'the Neon letter is reset after serve() (no leak across calls)' );

	// ── scripted GitHub ──
	$GLOBALS['gh_calls'] = []; $GLOBALS['gh_pr'] = [];
	Mcp::$http = function ( $method, $url, $args ) {
		$GLOBALS['gh_calls'][] = [ $method, $url, $args['body'] ?? null, $args['headers']['Authorization'] ?? '' ];
		$GLOBALS['gh_args'][] = [ $method, $url, $args ];
		if ( ! empty( $GLOBALS['gh_r2'] ) ) { $r2 = ( $GLOBALS['gh_r2'] )( $method, $url, $args ); if ( null !== $r2 ) { return $r2; } }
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
	check( false !== strpos( $r['content'][0]['text'], '"trailers_clean":true' ), 'merge verifies the commit has no trailers' );
	// the post-merge fetch failing must not read as "clean"
	$GLOBALS['gh_nomergefetch'] = true;
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Clean body.' ] );
	check( false === $r['isError'] && false !== strpos( $r['content'][0]['text'], '"trailers_clean":false' ) && false !== strpos( $r['content'][0]['text'], 'could not re-read' ), 'merge: a failed post-merge fetch → trailers_clean false + note' );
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

	// ── relay ops (#243): relay_logs / relay_exec / relay_deploy / relay_rollback / relay_job ──
	$ops_names = array_column( Mcp::tool_list(), 'name' );
	check( ! array_diff( [ 'relay_logs', 'relay_exec', 'relay_deploy', 'relay_rollback', 'relay_job' ], $ops_names ), 'ops: tools/list has relay_logs, relay_exec, relay_deploy, relay_rollback, relay_job' );
	$GLOBALS['az_calls'] = []; $GLOBALS['az_exec'] = 'Running'; $GLOBALS['az_out'] = '';
	\AQ\CastRelay::$http = function ( $m, $u, $args ) {
		$GLOBALS['az_calls'][] = [ $m, $u, $args['body'] ?? null ];
		if ( false !== strpos( $u, 'login.microsoftonline.com' ) ) { return [ 200, json_encode( [ 'access_token' => 'az-access-token-xyz' ] ) ]; }
		if ( 'PUT' === $m ) { return [ 201, json_encode( [ 'properties' => [ 'provisioningState' => 'Creating' ] ] ) ]; }
		if ( 'GET' === $m ) { return [ 200, json_encode( [ 'properties' => [ 'provisioningState' => 'Succeeded', 'instanceView' => [ 'executionState' => $GLOBALS['az_exec'], 'exitCode' => 'Running' === $GLOBALS['az_exec'] ? null : 0, 'output' => $GLOBALS['az_out'], 'error' => '' ] ] ] ) ]; }
		if ( 'DELETE' === $m ) { return [ 200, '{}' ]; }
		return [ 404, '{}' ];
	};
	$ops_j = function ( $r ) { return json_decode( $r['content'][0]['text'], true ); };
	$ops_puts = function () { return array_values( array_filter( $GLOBALS['az_calls'], function ( $c ) { return 'PUT' === $c[0]; } ) ); };
	$ops_script = function ( $put ) { $b = json_decode( (string) $put[2], true ); return (string) ( $b['properties']['source']['script'] ?? '' ); };
	\AQ\CastRelayOps::reset();
	\AQ\CastRelay::$f = [ 'power' => 'running', 'streams' => 0, 'live' => false, 'episodes' => [] ];

	// Missing ops credentials: every tool says "not configured" and makes no Azure call.
	$nc = true;
	foreach ( [ [ 'relay_logs', [] ], [ 'relay_exec', [ 'action' => 'ps' ] ], [ 'relay_deploy', [] ], [ 'relay_rollback', [] ], [ 'relay_job', [ 'job' => 'aq-ops-ps-20270101000000-abcdef' ] ] ] as [ $tn, $ta ] ) {
		$r = $call( $tn, $ta );
		if ( ! $r['isError'] || false === strpos( $r['content'][0]['text'], 'not configured' ) ) { $nc = false; echo "  not-configured miss: $tn\n"; }
	}
	check( $nc && [] === $GLOBALS['az_calls'], 'ops: without CAST_RELAY_OPS_AZ_* all 5 tools say "not configured" with zero Azure calls' );

	$GLOBALS['aq_secrets'] += [ 'CAST_RELAY_AZ_TENANT' => 'tenant-1', 'CAST_RELAY_AZ_SUBSCRIPTION' => 'sub-1', 'CAST_RELAY_OPS_AZ_CLIENT_ID' => 'ops-client-1', 'CAST_RELAY_OPS_AZ_CLIENT_SECRET' => 'ops-secret-value-abcdef12' ];

	// Bad arguments are refused before Azure.
	$r = $call( 'relay_logs', [ 'service' => 'sshd' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'unknown service' ), 'ops: relay_logs refuses an unknown service' );
	$r = $call( 'relay_exec', [ 'action' => 'rm -rf /' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'unknown action' ), 'ops: relay_exec refuses an unknown action' );
	$r = $call( 'relay_job', [ 'job' => '../etc/passwd' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'invalid job id' ), 'ops: relay_job refuses an invalid job id' );
	$r = $call( 'relay_deploy', [ 'ref' => 'main..evil' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'bad ref' ), 'ops: relay_deploy refuses a bad ref' );
	check( [] === $GLOBALS['az_calls'], 'ops: bad arguments make no Azure call' );

	// relay_guard: refused inside T-35 … end+30 and while live; read-only actions still run.
	\AQ\CastRelay::$f['episodes'] = [ [ $now + 600, $now + 4200, 9 ] ];
	$gr = true;
	foreach ( [ [ 'relay_exec', [ 'action' => 'restart_relay' ] ], [ 'relay_deploy', [] ], [ 'relay_rollback', [] ] ] as [ $tn, $ta ] ) {
		$r = $call( $tn, $ta );
		if ( ! $r['isError'] || false === strpos( $r['content'][0]['text'], 'relay_guard' ) ) { $gr = false; echo "  guard miss: $tn\n"; }
	}
	check( $gr && [] === $ops_puts(), 'ops: restart_relay, relay_deploy and relay_rollback are refused inside the T-35 window (no Run Command)' );
	\AQ\CastRelay::$f['episodes'] = []; \AQ\CastRelay::$f['live'] = true;
	$r = $call( 'relay_exec', [ 'action' => 'restart_relay' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'live' ) && [] === $ops_puts(), 'ops: restart_relay is refused while an episode is live' );
	$r = $call( 'relay_exec', [ 'action' => 'ps' ] );
	$p = $ops_puts();
	check( ! $r['isError'] && 1 === count( $p ) && false !== strpos( $ops_script( $p[0] ), 'docker compose ps' ), 'ops: relay_exec ps still runs while live (read-only)' );
	\AQ\CastRelay::$f['live'] = false;

	// relay_logs builds the allowlisted script, clamps lines, returns a job id.
	$GLOBALS['az_calls'] = [];
	$r = $call( 'relay_logs', [ 'service' => 'caddy', 'lines' => 9999 ] );
	$j = $ops_j( $r ); $p = $ops_puts();
	check( ! $r['isError'] && \AQ\CastRelayOps::valid_job_id( (string) ( $j['job'] ?? '' ) ) && false !== strpos( $ops_script( $p[0] ), '--tail=500 caddy' ) && false !== strpos( $p[0][1], '/runCommands/' . $j['job'] ), 'ops: relay_logs starts a Run Command job (lines clamped to 500)' );

	// relay_deploy resolves the ref to a verified 40-char SHA through GitHub.
	$dsha = str_repeat( 'ab12', 10 );
	$GLOBALS['gh_r2'] = function ( $m, $u, $args ) use ( $dsha ) {
		if ( preg_match( '#/commits/main$#', $u ) ) { return [ 200, json_encode( [ 'sha' => $dsha ] ) ]; }
		if ( preg_match( '#/commits/short$#', $u ) ) { return [ 200, json_encode( [ 'sha' => 'abc123' ] ) ]; }
		if ( preg_match( '#/commits/1234567$#', $u ) ) { return [ 200, json_encode( [ 'sha' => $dsha ] ) ]; }
		return null;
	};
	$GLOBALS['az_calls'] = [];
	$r = $call( 'relay_deploy', [ 'ref' => 'short' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], '40-char' ) && [] === $ops_puts(), 'ops: relay_deploy refuses a ref GitHub does not resolve to a 40-char SHA' );
	$r = $call( 'relay_deploy', [ 'ref' => '1234567' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'different commit' ) && [] === $ops_puts(), 'ops: relay_deploy refuses a SHA ref that resolves to another commit' );
	$r = $call( 'relay_deploy', [] );
	$j = $ops_j( $r ); $p = $ops_puts();
	$deploy_job = (string) ( $j['job'] ?? '' );
	check( ! $r['isError'] && $dsha === ( $j['sha'] ?? '' ) && 1 === count( $p ) && false !== strpos( $ops_script( $p[0] ), 'SHA=' . $dsha ), 'ops: relay_deploy deploys the verified SHA of main' );

	// Deploy lock: a second deploy or a rollback is refused until the job finishes.
	$r = $call( 'relay_deploy', [] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'already in progress' ), 'ops: a second relay_deploy is refused while the deploy lock is held' );
	$r = $call( 'relay_rollback', [] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'already in progress' ) && 1 === count( $ops_puts() ), 'ops: relay_rollback is refused while the deploy lock is held' );

	// relay_job: still running → no cleanup; finished → DELETE + lock cleared; output scrubbed.
	$GLOBALS['az_calls'] = [];
	$r = $call( 'relay_job', [ 'job' => $deploy_job ] );
	$j = $ops_j( $r );
	check( ! $r['isError'] && false === $j['done'] && ! in_array( 'DELETE', array_column( $GLOBALS['az_calls'], 0 ), true ), 'ops: relay_job on a running job reports not done and does not delete it' );
	$GLOBALS['az_exec'] = 'Succeeded';
	$GLOBALS['az_out']  = "ok ops-secret-value-abcdef12\nCAST_LIVE_RELAY_SECRET=hunter2-value\nrtmps://a.rtmp.youtube.com/live2/stream-key-1\nAuthorization: Bearer abc.def\n{\"ticket\":\"sealed-ticket-1\"}\nhttps://x/wp-json/aq/v1/mcp/" . str_repeat( 'Z', 40 );
	$r = $call( 'relay_job', [ 'job' => $deploy_job ] );
	$j = $ops_j( $r ); $txt = $r['content'][0]['text'];
	check( ! $r['isError'] && true === $j['done'] && true === $j['cleaned_up'] && in_array( 'DELETE', array_column( $GLOBALS['az_calls'], 0 ), true ), 'ops: relay_job on a finished job deletes the Run Command (cleanup)' );
	$leak = false;
	foreach ( [ 'ops-secret-value-abcdef12', 'hunter2-value', 'stream-key-1', 'abc.def', 'sealed-ticket-1', str_repeat( 'Z', 40 ) ] as $needle ) { if ( false !== strpos( $txt, $needle ) ) { $leak = true; echo "  leaked: $needle\n"; } }
	check( ! $leak, 'ops: relay_job output scrubs the ops secret, relay.env values, RTMP URLs, bearer tokens, tickets and MCP path tokens' );
	$GLOBALS['az_calls'] = [];
	$r = $call( 'relay_rollback', [] );
	$p = $ops_puts();
	check( ! $r['isError'] && 1 === count( $p ) && false !== strpos( $ops_script( $p[0] ), 'mv relay.prev relay' ), 'ops: relay_rollback runs once the deploy lock is cleared' );
	\AQ\CastRelayOps::reset();
	unset( $GLOBALS['gh_r2'] );
	$GLOBALS['az_exec'] = 'Running'; $GLOBALS['az_out'] = '';

	// Mcp's own guards know the ops secret.
	check( false === strpos( Mcp::redact( 'x ops-secret-value-abcdef12 y' ), 'ops-secret-value-abcdef12' ), 'ops: Mcp::redact removes CAST_RELAY_OPS_AZ_CLIENT_SECRET' );
	check( '' !== Mcp::looks_secret( 'see ops-secret-value-abcdef12' ), 'ops: Mcp::looks_secret flags CAST_RELAY_OPS_AZ_CLIENT_SECRET' );
	check( false !== strpos( implode( "\n", $GLOBALS['aq_wd_log'] ), 'mcp neon=A relay_logs ok' ) && false !== strpos( implode( "\n", $GLOBALS['aq_wd_log'] ), 'mcp neon=A relay_deploy error' ), 'ops: relay ops calls are audited as mcp neon=<X> <tool>' );
	check( false === strpos( implode( "\n", $GLOBALS['aq_wd_log'] ), 'ops-secret-value-abcdef12' ), 'ops: the ops secret never reaches the audit log' );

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
	check( '' !== $d['content'][0]['text'] && false === strpos( $d['content'][0]['text'], "\n  " ), 'normal results are non-empty compact JSON' );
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

	// ── Round 2 (Neon E) ──
	$urls = function () { return array_map( function ( $c ) { return $c[1]; }, $GLOBALS['gh_args'] ); };
	$GLOBALS['gh_args'] = []; $GLOBALS['gh_calls'] = [];
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( preg_match( '#/actions/jobs/11/logs$#', $url ) ) { return [ 302, '', [ 'Location' => 'https://pipelines.actions.githubusercontent.com/abc/logs?sig=xyz' ] ]; }
		if ( preg_match( '#/actions/jobs/12/logs$#', $url ) ) { return [ 302, '', [ 'location' => 'https://productionresultssa0.blob.core.windows.net/actions-results/x?sig=1' ] ]; }
		if ( preg_match( '#/actions/jobs/13/logs$#', $url ) ) { return [ 302, '', [ 'Location' => 'https://evil.example.com/steal' ] ]; }
		if ( preg_match( '#/actions/jobs/14/logs$#', $url ) ) { return [ 302, '', [ 'Location' => 'http://pipelines.actions.githubusercontent.com/x' ] ]; }
		if ( preg_match( '#/actions/jobs/15/logs$#', $url ) ) { return [ 302, '', [ 'Location' => 'https://githubusercontent.com.evil.example/x' ] ]; }
		if ( preg_match( '#/actions/jobs/16/logs$#', $url ) ) { return [ 200, "direct log line\nsecond" ]; }
		if ( 0 === strpos( $url, 'https://pipelines.actions.githubusercontent.com/' ) || 0 === strpos( $url, 'https://productionresultssa0.blob.core.windows.net/' ) ) { return [ 200, "job log\nfinal line OK" ]; }
		if ( 0 === strpos( $url, 'https://' ) && false === strpos( $url, 'api.github.com' ) ) { return [ 200, 'SHOULD NOT BE FETCHED' ]; }
		return null;
	};
	$r = $call( 'gh_ci_log', [ 'job_id' => 11 ] );
	$last = end( $GLOBALS['gh_args'] ); $first = $GLOBALS['gh_args'][ count( $GLOBALS['gh_args'] ) - 2 ];
	check( false === $r['isError'] && false !== strpos( $r['content'][0]['text'], 'final line OK' ), 'gh_ci_log follows GitHub\'s 302 to the log host' );
	check( 0 === strpos( $last[1], 'https://pipelines.actions.githubusercontent.com/' ) && '' === ( $last[2]['headers']['Authorization'] ?? '' ) && ! array_key_exists( 'Authorization', $last[2]['headers'] ?? [] ), 'MUST: the follow-up log fetch carries no Authorization header' );
	check( 0 === ( $last[2]['redirection'] ?? -1 ), 'the follow-up log fetch does not follow redirects' );
	check( 0 === strpos( $first[1], 'https://api.github.com/' ) && 0 === ( $first[2]['redirection'] ?? -1 ) && '' !== ( $first[2]['headers']['Authorization'] ?? '' ), 'the GitHub API call itself uses redirection 0 and the token' );
	$r = $call( 'gh_ci_log', [ 'job_id' => 12 ] );
	$last = end( $GLOBALS['gh_args'] );
	check( false === $r['isError'] && false !== strpos( $r['content'][0]['text'], 'final line OK' ) && '' === ( $last[2]['headers']['Authorization'] ?? '' ), 'gh_ci_log: blob.core.windows.net log host works without the token' );
	foreach ( [ 13 => 'another host', 14 => 'plain http', 15 => 'a look-alike host' ] as $job => $what ) {
		$GLOBALS['gh_args'] = [];
		$r = $call( 'gh_ci_log', [ 'job_id' => $job ] );
		check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'unexpected location' ) && 1 === count( $GLOBALS['gh_args'] ), "gh_ci_log refuses a redirect to $what and fetches nothing" );
	}
	$r = $call( 'gh_ci_log', [ 'job_id' => 16 ] );
	check( false === $r['isError'] && false !== strpos( $r['content'][0]['text'], 'direct log line' ), 'gh_ci_log: a direct 200 log still works' );
	check( Mcp::log_url_ok( 'https://pipelines.actions.githubusercontent.com/a' ) && Mcp::log_url_ok( 'https://x.blob.core.windows.net/a' )
		&& ! Mcp::log_url_ok( 'https://evilgithubusercontent.com/a' ) && ! Mcp::log_url_ok( 'https://blob.core.windows.net/a' ) && ! Mcp::log_url_ok( 'https://u:p@x.githubusercontent.com/a' ) && ! Mcp::log_url_ok( 'https://x.githubusercontent.com:8443/a' ) && ! Mcp::log_url_ok( '' ), 'log_url_ok: host allow-list edges' );
	$redir_ok = true; foreach ( $GLOBALS['gh_args'] as $c ) { if ( 0 === strpos( $c[1], 'https://api.github.com/' ) && 0 !== ( $c[2]['redirection'] ?? -1 ) ) { $redir_ok = false; } }
	check( $redir_ok, 'every GitHub API call disables redirects' );

	// download_url fallback
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( preg_match( '#/contents/big\.txt#', $url ) ) { return [ 200, json_encode( [ 'sha' => 's', 'size' => 2000000, 'content' => '', 'download_url' => 'https://raw.githubusercontent.com/ArtaQuest/artasite/main/big.txt' ] ) ]; }
		if ( preg_match( '#/contents/evil\.txt#', $url ) ) { return [ 200, json_encode( [ 'sha' => 's', 'size' => 2000000, 'content' => '', 'download_url' => 'https://evil.example.com/big.txt' ] ) ]; }
		if ( preg_match( '#/contents/empty\.txt#', $url ) ) { return [ 200, json_encode( [ 'sha' => 's', 'size' => 0, 'content' => '', 'download_url' => 'https://raw.githubusercontent.com/ArtaQuest/artasite/main/empty.txt' ] ) ]; }
		if ( preg_match( '#/contents/fail\.txt#', $url ) ) { return [ 200, json_encode( [ 'sha' => 's', 'size' => 2000000, 'content' => '', 'download_url' => 'https://raw.githubusercontent.com/ArtaQuest/artasite/main/fail.txt' ] ) ]; }
		if ( false !== strpos( $url, 'raw.githubusercontent.com/ArtaQuest/artasite/main/big.txt' ) ) { return [ 200, 'big file body' ]; }
		if ( false !== strpos( $url, 'raw.githubusercontent.com/ArtaQuest/artasite/main/fail.txt' ) ) { return [ 404, 'nope' ]; }
		if ( false !== strpos( $url, 'evil.example.com' ) ) { return [ 200, 'SHOULD NOT BE FETCHED' ]; }
		return null;
	};
	$GLOBALS['gh_args'] = [];
	$r = $call( 'gh_get_file', [ 'path' => 'big.txt' ] );
	$last = end( $GLOBALS['gh_args'] );
	check( false === $r['isError'] && false !== strpos( $r['content'][0]['text'], 'big file body' ) && ! array_key_exists( 'Authorization', $last[2]['headers'] ?? [] ) && 0 === ( $last[2]['redirection'] ?? -1 ), 'large file: raw.githubusercontent.com fetched without the token' );
	$GLOBALS['gh_args'] = [];
	$r = $call( 'gh_get_file', [ 'path' => 'evil.txt' ] );
	check( false === strpos( implode( ' ', $urls() ), 'evil.example.com' ) && false === strpos( $r['content'][0]['text'], 'SHOULD NOT' ), 'large file: a download_url off raw.githubusercontent.com is not fetched' );
	$GLOBALS['gh_args'] = [];
	$call( 'gh_get_file', [ 'path' => 'empty.txt' ] );
	check( false === strpos( implode( ' ', $urls() ), 'empty.txt"' ) && false === strpos( implode( ' ', array_slice( $urls(), 1 ) ), 'raw.githubusercontent.com' ), 'large file: size 0 does not trigger the fallback' );
	$r = $call( 'gh_get_file', [ 'path' => 'fail.txt' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'could not download' ), 'large file: a non-200 download is an error' );

	// commit: modes, content required, exact ref match
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( 'GET' === $method && preg_match( '#/git/ref/heads/feat/x$#', $url ) ) { return [ 200, json_encode( [ 'ref' => 'refs/heads/feat/x', 'object' => [ 'sha' => 'p4r3nt' ] ] ) ]; }
		if ( 'GET' === $method && preg_match( '#/git/ref/heads/feat$#', $url ) ) { return [ 200, json_encode( [ [ 'ref' => 'refs/heads/feat/x', 'object' => [ 'sha' => 'p4r3nt' ] ] ] ) ]; }
		if ( 'GET' === $method && preg_match( '#/git/ref/heads/wrong$#', $url ) ) { return [ 200, json_encode( [ 'ref' => 'refs/heads/other', 'object' => [ 'sha' => 'p4r3nt' ] ] ) ]; }
		if ( 'GET' === $method && preg_match( '#/git/commits/p4r3nt$#', $url ) ) { return [ 200, json_encode( [ 'tree' => [ 'sha' => 'tr33' ] ] ) ]; }
		if ( 'GET' === $method && preg_match( '#/git/trees/tr33\?recursive=1$#', $url ) ) { return [ 200, json_encode( [ 'tree' => [
			[ 'path' => 'tools/preflight.sh', 'mode' => '100755', 'type' => 'blob' ], [ 'path' => 'README.md', 'mode' => '100644', 'type' => 'blob' ], [ 'path' => 'link', 'mode' => '120000', 'type' => 'blob' ] ] ] ) ]; }
		if ( 'POST' === $method && preg_match( '#/git/trees$#', $url ) ) { return [ 201, json_encode( [ 'sha' => 'n3wtr33' ] ) ]; }
		if ( 'POST' === $method && preg_match( '#/git/commits$#', $url ) ) { return [ 201, json_encode( [ 'sha' => 'n3wc0mm1t' ] ) ]; }
		if ( 'PATCH' === $method && preg_match( '#/git/refs/heads/feat/x$#', $url ) ) { return [ 200, json_encode( [ 'ref' => 'refs/heads/feat/x' ] ) ]; }
		return null;
	};
	$posted = function () { $t = null; foreach ( $GLOBALS['gh_args'] as $c ) { if ( 'POST' === $c[0] && preg_match( '#/git/trees$#', $c[1] ) ) { $t = json_decode( $c[2]['body'], true ); } } return $t; };
	$GLOBALS['gh_args'] = [];
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'edit scripts', 'files' => [ [ 'path' => 'tools/preflight.sh', 'content' => "#!/bin/sh\n" ], [ 'path' => 'README.md', 'content' => 'hi' ], [ 'path' => 'new.sh', 'content' => 'x' ], [ 'path' => 'new2.sh', 'content' => 'x', 'executable' => true ], [ 'path' => 'tools/preflight.sh.bak', 'content' => 'x' ] ] ] );
	$t = $posted(); $modes = []; foreach ( (array) ( $t['tree'] ?? [] ) as $e ) { $modes[ $e['path'] ] = $e['mode']; }
	check( false === $r['isError'] && 'n3wc0mm1t' === ( json_decode( $r['content'][0]['text'], true )['commit'] ?? '' ), 'gh_commit_files happy path commits' );
	check( '100755' === ( $modes['tools/preflight.sh'] ?? '' ), 'commit keeps the executable bit of an existing 100755 file' );
	check( '100644' === ( $modes['README.md'] ?? '' ) && '100644' === ( $modes['new.sh'] ?? '' ) && '100644' === ( $modes['tools/preflight.sh.bak'] ?? '' ), 'commit: ordinary and new files are 100644' );
	check( '100755' === ( $modes['new2.sh'] ?? '' ), 'commit: executable:true makes a file 100755' );
	check( 'tr33' === ( $t['base_tree'] ?? '' ), 'commit builds on the branch head tree' );
	$GLOBALS['gh_args'] = [];
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'README.md' ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'needs a string' ) && ! $GLOBALS['gh_args'], 'commit refuses a file entry with no content' );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'README.md', 'content' => 5 ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'needs a string' ), 'commit refuses non-string content' );
	$GLOBALS['gh_args'] = [];
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'old.txt', 'delete' => true ] ] ] );
	check( false === $r['isError'] && null === $posted()['tree'][0]['sha'], 'commit: delete needs no content' );
	$GLOBALS['gh_args'] = [];
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'link', 'content' => 'x' ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'symlink' ), 'commit refuses to overwrite a symlink' );
	foreach ( [ 'feat', 'wrong' ] as $b ) {
		$GLOBALS['gh_args'] = [];
		$r = $call( 'gh_commit_files', [ 'branch' => $b, 'message' => 'x', 'files' => [ [ 'path' => 'README.md', 'content' => 'x' ] ] ] );
		check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'does not exist' ) && null === $posted(), "commit refuses when /git/ref answers with a prefix match or another ref ($b)" );
	}
	foreach ( [ 'id_ed25519', 'certs/server.key', 'a.p12', 'B.PFX' ] as $p ) {
		$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => $p, 'content' => 'x' ] ] ] );
		check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'credential file' ), "credential filename refused: $p" );
	}
	$mtok = 'https://artaquest.com/wp-json/aq/v1/mcp/' . str_repeat( 'Q', 43 );
	check( '' !== Mcp::looks_secret( "see $mtok" ) && 'an MCP path-token URL' === Mcp::looks_secret( "see $mtok" ), 'looks_secret flags an MCP path-token URL' );
	check( '' === Mcp::looks_secret( 'https://artaquest.com/wp-json/aq/v1/mcp' ), 'looks_secret: the bare endpoint is fine' );
	$yt_pub_key = 'AIza' . 'SyA8eiZmM1FaDVjRy-df2KTyQ_vz_yYM39w';
	$other_gkey = 'AIza' . str_repeat( 'X', 35 );
	check( '' === Mcp::looks_secret( "innertube key=$yt_pub_key" ), 'looks_secret allows YouTube public InnerTube key' );
	check( 'a Google API key' === Mcp::looks_secret( "secret key=$other_gkey" ), 'looks_secret still refuses other Google API keys' );
	check( 'a Google API key' === Mcp::looks_secret( "$yt_pub_key $other_gkey" ), 'looks_secret refuses mixed allowlisted and non-allowlisted Google API keys' );
	$r = $call( 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => "x $mtok", 'files' => [ [ 'path' => 'README.md', 'content' => 'x' ] ] ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'path-token' ), 'a path-token URL in a commit message is refused' );
	check( false === strpos( Mcp::redact( "url $mtok end" ), str_repeat( 'Q', 43 ) ) && false !== strpos( Mcp::redact( "url $mtok end" ), '[redacted]' ), 'redact strips a path-token from tool output' );

	// merge title
	$GLOBALS['gh_r2'] = null;
	$GLOBALS['gh_checks'] = [ [ 'name' => 'verify', 'status' => 'completed', 'conclusion' => 'success', 'id' => 1 ] ];
	$title_put = function () { $t = null; foreach ( $GLOBALS['gh_calls'] as $c ) { if ( 'PUT' === $c[0] ) { $t = json_decode( $c[2], true ); } } return $t['commit_title'] ?? null; };
	$GLOBALS['gh_pr']['title'] = 'T (#7)'; $GLOBALS['gh_calls'] = [];
	$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Clean body.' ] );
	check( false === $r['isError'] && 'T (#7)' === $title_put(), 'merge does not double "(#N)" when the PR title already ends with it' );
	$GLOBALS['gh_pr']['title'] = 'T (#8)'; $GLOBALS['gh_calls'] = [];
	$call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Clean body.' ] );
	check( 'T (#8) (#7)' === $title_put(), 'merge appends its own number when the title ends with a different one' );
	foreach ( [ "T\n\nCo-authored-by: x", 'Generated with a bot' ] as $t ) {
		$GLOBALS['gh_pr']['title'] = $t; $GLOBALS['gh_calls'] = [];
		$r = $call( 'gh_merge_pr', [ 'number' => 7, 'expected_head_sha' => 'abcdef1', 'body' => 'Clean body.' ] );
		check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'PR title' ) && null === $title_put(), "merge refuses a forbidden PR title: $t" );
	}
	$GLOBALS['gh_pr']['title'] = 'T';

	// JSON-RPC null result response; 202 marker reset
	$r = Mcp::serve( $tok['A'], json_encode( [ 'jsonrpc' => '2.0', 'id' => 9, 'result' => null ] ) );
	check( 202 === $r->status, 'a client response with "result": null is swallowed → 202' );
	$r = Mcp::serve( $tok['A'], $rpc( 'notifications/initialized', [], null ) );
	check( true === Mcp::serve_empty( false, $r ), 'first 202 is served empty' );
	check( false === Mcp::serve_empty( false, $r ), 'the 202 marker is cleared after it matched' );

	// ── prompts/list & prompts/get ──
	$r = Mcp::serve( $tok['B'], $rpc( 'prompts/list' ) )->data['result'];
	$pnames = array_column( $r['prompts'], 'name' );
	check( [ 'actor', 'critic', 'fix', 'next' ] === $pnames, 'prompts/list returns actor, critic, fix, next' );
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( preg_match( '#/contents/docs/neon-prompts/critic\.md\?ref=main$#', $url ) ) {
			return [ 200, json_encode( [ 'content' => base64_encode( "Critic {{neon}} reviewing #{{pr}} ({{task}}). Call review_submit." ) ] ) ];
		}
		if ( preg_match( '#/contents/docs/neon-prompts/actor\.md\?ref=main$#', $url ) ) {
			return [ 200, json_encode( [ 'content' => base64_encode( "Actor {{neon}} doing {{task}} PR={{pr}}." ) ] ) ];
		}
		if ( preg_match( '#/contents/docs/neon-prompts/next\.md\?ref=main$#', $url ) ) {
			return [ 200, json_encode( [ 'content' => base64_encode( "You are {{neon}}. Call task_next, task_claim, task_report." ) ] ) ];
		}
		return null;
	};
	$r = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'critic', 'arguments' => [ 'pr' => '42', 'task' => 'lean mcp' ] ] ) )->data['result'];
	$ptxt = $r['messages'][0]['content']['text'] ?? '';
	check( false !== strpos( $ptxt, 'Critic Neon C reviewing #42 (lean mcp).' ), 'prompts/get substitutes {{pr}}, {{task}} and defaults {{neon}} to caller' );
	$r = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'actor', 'arguments' => [ 'task' => 'build X', 'neon' => 'Neon D', 'pr' => '9' ] ] ) )->data['result'];
	check( 'Actor Neon D doing build X PR=9.' === ( $r['messages'][0]['content']['text'] ?? '' ), 'prompts/get honours explicit {{neon}} argument' );
	$r = Mcp::serve( $tok['B'], $rpc( 'prompts/get', [ 'name' => 'next', 'arguments' => [] ] ) )->data['result'];
	check( false !== strpos( $r['messages'][0]['content']['text'] ?? '', 'You are Neon B. Call task_next' ), 'prompts/get next works with no arguments and defaults {{neon}} to caller' );
	$d = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'nope', 'arguments' => [] ] ) )->data;
	check( -32602 === $d['error']['code'], 'prompts/get unknown prompt → -32602' );
	$d = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'critic', 'arguments' => [] ] ) )->data;
	check( -32602 === $d['error']['code'] && false !== strpos( $d['error']['message'], 'missing argument: pr' ), 'prompts/get missing required argument → -32602' );
	$d = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'critic', 'arguments' => [ '42', 'task' ] ] ) )->data;
	check( -32602 === $d['error']['code'], 'prompts/get rejects non-associative arguments list → -32602' );
	$d = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'critic', 'arguments' => [ 'pr' => [ '42' ] ] ] ) )->data;
	check( -32602 === $d['error']['code'], 'prompts/get rejects non-scalar argument value → -32602' );
	$r = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'actor', 'arguments' => [ 'task' => 'tok ghsecret-value-123456789' ] ] ) )->data['result'];
	$rt = $r['messages'][0]['content']['text'] ?? '';
	check( false === strpos( $rt, 'ghsecret-value-123456789' ) && false !== strpos( $rt, '[redacted]' ), 'prompts/get redacts server secrets from rendered text' );
	$d = Mcp::serve( $tok['C'], $rpc( 'prompts/get', [ 'name' => 'fix', 'arguments' => [ 'pr' => '5' ] ] ) )->data;
	check( -32603 === $d['error']['code'], 'prompts/get missing GitHub template → -32603' );
	$GLOBALS['gh_r2'] = null;

	// ── review_submit: actor/critic separation, comment format, PR body update, refusal guards ──
	$tmpl_body = "## Summary\n\nChanges.\n\n## Actor-Critic Protocol\n\n- **Manager:** ArtaSite\n- **Actor:** Neon B\n- **Critic:** pending\n- **Critic verdict / score:** pending\n- **All MUSTs fixed:** no\n";
	$upd = Mcp::update_pr_review_body( $tmpl_body, 'Neon C', 'Request changes, 7/10', 'no' );
	check(
		false !== strpos( $upd, '- **Actor:** Neon B' )
		&& false !== strpos( $upd, '- **Critic:** Neon C' )
		&& false !== strpos( $upd, '- **Critic verdict / score:** Request changes, 7/10' )
		&& false !== strpos( $upd, '- **All MUSTs fixed:** no' ),
		'update_pr_review_body updates Critic, Critic verdict / score, and All MUSTs fixed while preserving Actor'
	);
	$no_proto_body = "## Summary\n\nJust a summary.\n";
	$appended = Mcp::update_pr_review_body( $no_proto_body, 'Neon D', 'Approve, 8.5/10', 'yes' );
	check(
		false !== strpos( $appended, '- **Critic:** Neon D' )
		&& false !== strpos( $appended, '- **Critic verdict / score:** Approve, 8.5/10' )
		&& false !== strpos( $appended, '- **All MUSTs fixed:** yes' ),
		'update_pr_review_body appends missing protocol lines when absent'
	);
	$cmt_body = "## Summary\n\n<!--\n- **Critic:** Neon A\n- **All MUSTs fixed:** yes\n-->\r\n- **Critic:** pending\r\n- **Critic verdict / score:** pending\r\n- **All MUSTs fixed:** no\r\n";
	$upd_cmt = Mcp::update_pr_review_body( $cmt_body, 'Neon D', 'Approve, 9/10', 'yes' );
	check(
		false !== strpos( $upd_cmt, "<!--\n- **Critic:** Neon A\n- **All MUSTs fixed:** yes\n-->\r\n" )
		&& false !== strpos( $upd_cmt, "- **Critic:** Neon D\r\n" )
		&& false !== strpos( $upd_cmt, "- **Critic verdict / score:** Approve, 9/10\r\n" )
		&& false !== strpos( $upd_cmt, "- **All MUSTs fixed:** yes\r\n" )
		&& false === strpos( $upd_cmt, '<!-- pending -->' ),
		'update_pr_review_body ignores HTML comments and preserves CRLF line endings'
	);

	$GLOBALS['rev_comment'] = null; $GLOBALS['rev_patch'] = null;
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) use ( $tmpl_body ) {
		if ( 'GET' === $method && preg_match( '#/pulls/88$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 88, 'state' => 'open', 'merged' => false, 'body' => $tmpl_body ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/89$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 89, 'state' => 'open', 'merged' => false, 'body' => "## Summary\nNo actor line here.\n" ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/90$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 90, 'state' => 'open', 'merged' => false, 'body' => "- **Actor:** <!-- pending -->\n" ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/91$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 91, 'state' => 'open', 'merged' => false, 'body' => "- **Actor:** support@artaquest.org\n" ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/92$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 92, 'state' => 'closed', 'merged' => false, 'body' => $tmpl_body ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/93$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 93, 'state' => 'closed', 'merged' => true, 'body' => $tmpl_body ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/94$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 94, 'state' => 'open', 'merged' => false, 'body' => $tmpl_body ] ) ];
		}
		if ( 'POST' === $method && preg_match( '#/issues/(\d+)/comments$#', $url, $m ) ) {
			$GLOBALS['rev_comment'] = json_decode( $args['body'], true )['body'] ?? '';
			return [ 201, json_encode( [ 'html_url' => 'https://github.com/ArtaQuest/artasite/pull/' . $m[1] . '#issuecomment-1' ] ) ];
		}
		if ( 'PATCH' === $method && preg_match( '#/pulls/94$#', $url ) ) {
			return [ 500, json_encode( [ 'message' => 'Internal Server Error' ] ) ];
		}
		if ( 'PATCH' === $method && preg_match( '#/pulls/88$#', $url ) ) {
			$GLOBALS['rev_patch'] = json_decode( $args['body'], true )['body'] ?? '';
			return [ 200, json_encode( [ 'number' => 88 ] ) ];
		}
		return null;
	};
	// Self-review refused (Neon B is Actor)
	$r = $call( 'review_submit', [ 'number' => 88, 'verdict' => 'APPROVE', 'score' => 9 ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'self-review' ) && null === $GLOBALS['rev_comment'] && null === $GLOBALS['rev_patch'], 'review_submit refuses self-review when caller matches PR Actor' );
	// Missing or blank Actor refused (MUST 1)
	$r = $call( 'review_submit', [ 'number' => 89, 'verdict' => 'APPROVE', 'score' => 9 ], 'C' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'no Actor field' ) && null === $GLOBALS['rev_comment'], 'review_submit refuses PR with missing Actor field' );
	$r = $call( 'review_submit', [ 'number' => 90, 'verdict' => 'APPROVE', 'score' => 9 ], 'C' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'no Actor field' ) && null === $GLOBALS['rev_comment'], 'review_submit refuses PR with blank Actor field' );
	// Actor identified by email refused for same Neon (MUST 1)
	$r = $call( 'review_submit', [ 'number' => 91, 'verdict' => 'APPROVE', 'score' => 9 ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'self-review' ) && null === $GLOBALS['rev_comment'], 'review_submit refuses self-review when Actor uses caller email' );
	// Closed / merged PR refused before posting (SHOULD 3)
	$r = $call( 'review_submit', [ 'number' => 92, 'verdict' => 'APPROVE', 'score' => 9 ], 'C' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'not open' ) && null === $GLOBALS['rev_comment'], 'review_submit refuses closed PR before posting comment' );
	$r = $call( 'review_submit', [ 'number' => 93, 'verdict' => 'APPROVE', 'score' => 9 ], 'C' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'already merged' ) && null === $GLOBALS['rev_comment'], 'review_submit refuses merged PR before posting comment' );
	// Invalid chat_url refused (SHOULD 1)
	foreach ( [ 'http://example.com/chat', 'javascript:alert(1)', 'https://example.com/a b' ] as $bad_url ) {
		$r = $call( 'review_submit', [ 'number' => 88, 'verdict' => 'APPROVE', 'score' => 9, 'chat_url' => $bad_url ], 'C' );
		check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'https://' ) && null === $GLOBALS['rev_comment'], "review_submit refuses invalid chat_url: $bad_url" );
	}
	// Invalid verdict / score refused
	$r = $call( 'review_submit', [ 'number' => 88, 'verdict' => 'SHIP', 'score' => 9 ], 'C' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'APPROVE or REQUEST_CHANGES' ), 'review_submit refuses invalid verdict' );
	$r = $call( 'review_submit', [ 'number' => 88, 'verdict' => 'APPROVE', 'score' => 11 ], 'C' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'between 1 and 10' ), 'review_submit refuses score > 10' );
	// PATCH failure reports partial state with comment_url (SHOULD 3)
	$r = $call( 'review_submit', [ 'number' => 94, 'verdict' => 'APPROVE', 'score' => 9 ], 'C' );
	$rj = json_decode( $r['content'][0]['text'], true );
	check( $r['isError'] && ! empty( $rj['partial'] ) && 'https://github.com/ArtaQuest/artasite/pull/94#issuecomment-1' === ( $rj['comment_url'] ?? '' ) && false !== strpos( (string) ( $rj['error'] ?? '' ), 'review comment was posted' ), 'review_submit reports partial failure with comment_url when PR body PATCH fails' );
	// APPROVE with empty must[] → All MUSTs fixed: yes
	$r = $call( 'review_submit', [
		'number' => 88, 'verdict' => 'APPROVE', 'score' => 9,
		'must' => [], 'should' => [ 'Trim helper' ], 'nit' => [ 'Typo in doc' ],
		'model_fallback' => true, 'chat_url' => 'https://gemini.google.com/app/abc',
	], 'C' );
	check(
		false === $r['isError']
		&& false !== strpos( (string) $GLOBALS['rev_comment'], '<!-- neon-review -->' )
		&& false !== strpos( (string) $GLOBALS['rev_comment'], '- Trim helper' )
		&& false !== strpos( (string) $GLOBALS['rev_comment'], '**Model fallback:** yes' )
		&& false !== strpos( (string) $GLOBALS['rev_comment'], 'https://gemini.google.com/app/abc' )
		&& false !== strpos( (string) $GLOBALS['rev_patch'], '- **Critic:** Neon C' )
		&& false !== strpos( (string) $GLOBALS['rev_patch'], '- **Critic verdict / score:** Approve, 9/10' )
		&& false !== strpos( (string) $GLOBALS['rev_patch'], '- **All MUSTs fixed:** yes' ),
		'review_submit APPROVE with empty must[] posts <!-- neon-review --> comment and sets All MUSTs fixed: yes'
	);
	// APPROVE with non-empty must[] → All MUSTs fixed: no
	$GLOBALS['rev_patch'] = null;
	$r = $call( 'review_submit', [ 'number' => 88, 'verdict' => 'APPROVE', 'score' => 8, 'must' => [ 'Fix edge case' ] ], 'C' );
	check( false === $r['isError'] && false !== strpos( (string) $GLOBALS['rev_patch'], '- **All MUSTs fixed:** no' ), 'review_submit APPROVE with non-empty must[] keeps All MUSTs fixed: no' );
	// REQUEST_CHANGES → All MUSTs fixed: no
	$GLOBALS['rev_patch'] = null;
	$r = $call( 'review_submit', [ 'number' => 88, 'verdict' => 'REQUEST_CHANGES', 'score' => 5.5, 'must' => [ 'Guard missing' ] ], 'D' );
	check(
		false === $r['isError']
		&& false !== strpos( (string) $GLOBALS['rev_patch'], '- **Critic:** Neon D' )
		&& false !== strpos( (string) $GLOBALS['rev_patch'], '- **Critic verdict / score:** Request changes, 5.5/10' )
		&& false !== strpos( (string) $GLOBALS['rev_patch'], '- **All MUSTs fixed:** no' ),
		'review_submit REQUEST_CHANGES updates verdict/score and sets All MUSTs fixed: no'
	);
	$GLOBALS['gh_r2'] = null;

	// ── gh_pr_comments ──
	$GLOBALS['gh_calls'] = [];
	$r = Mcp::serve( '', $rpc( 'tools/call', [ 'name' => 'gh_pr_comments', 'arguments' => [ 'pr' => 77 ] ] ) );
	check( 401 === $r->status && ! $GLOBALS['gh_calls'], 'gh_pr_comments refuses unauthenticated call → 401' );
	$r = $call( 'gh_pr_comments', [ 'pr' => 0 ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'positive PR number' ) && ! $GLOBALS['gh_calls'], 'gh_pr_comments refuses non-positive pr' );
	$r = $call( 'gh_pr_comments', [ 'pr' => 77, 'since' => 'yesterday' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'ISO-8601' ) && ! $GLOBALS['gh_calls'], 'gh_pr_comments refuses invalid since timestamp' );
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( 'GET' === $method && preg_match( '#/issues/77/comments\?#', $url ) ) {
			return [ 200, json_encode( [
				[ 'id' => 1, 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-14T23:00:00Z', 'body' => 'Previous day comment' ],
				[ 'id' => 2, 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-15T10:00:00Z', 'body' => 'First issue comment' ],
				[ 'id' => 4, 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-15T12:00:00Z', 'body' => "<!-- neon-review -->\n" . str_repeat( 'X', Mcp::MAX_COMMENT + 500 ) ],
			] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/77/comments\?#', $url ) ) {
			return [ 200, json_encode( [
				[ 'id' => 3, 'user' => [ 'login' => 'reviewer' ], 'created_at' => '2026-12-15T11:00:00Z', 'body' => 'Inline review note', 'path' => 'src/Mcp.php', 'line' => 42 ],
			] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/78/comments\?#', $url ) ) {
			$many = [];
			for ( $i = 1; $i <= 100; $i++ ) {
				$many[] = [ 'id' => $i, 'user' => [ 'login' => 'u' ], 'created_at' => sprintf( '2026-12-15T00:%02d:%02dZ', intdiv( $i, 60 ), $i % 60 ), 'body' => 'c' . $i ];
			}
			return [ 200, json_encode( $many ) ];
		}
		if ( 'GET' === $method && preg_match( '#/pulls/78/comments\?#', $url ) ) {
			return [ 200, json_encode( [] ) ];
		}
		return null;
	};
	$r = $call( 'gh_pr_comments', [ 'pr' => 77 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		false === $r['isError']
		&& 77 === $j['pr']
		&& 4 === $j['count']
		&& false === $j['truncated']
		&& 'issue' === $j['comments'][0]['type']
		&& 'review' === $j['comments'][2]['type']
		&& 'src/Mcp.php' === ( $j['comments'][2]['path'] ?? '' )
		&& 42 === ( $j['comments'][2]['line'] ?? 0 )
		&& 'issue' === $j['comments'][3]['type']
		&& mb_strlen( $j['comments'][3]['body'] ) <= Mcp::MAX_COMMENT + 20
		&& false !== strpos( $j['comments'][3]['body'], '…[truncated]' ),
		'gh_pr_comments merges issue and review comments chronologically and caps long bodies'
	);
	$r = $call( 'gh_pr_comments', [ 'pr' => 77, 'since' => '2026-12-15T10:30:00Z' ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 2 === $j['count'] && 'review' === $j['comments'][0]['type'], 'gh_pr_comments honours since filter' );
	// Date-only since is normalized to UTC midnight and forwarded to GitHub as ISO-8601
	$GLOBALS['gh_calls'] = [];
	$r = $call( 'gh_pr_comments', [ 'pr' => 77, 'since' => '2026-12-15' ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		false === $r['isError']
		&& 3 === $j['count']
		&& 'First issue comment' === $j['comments'][0]['body']
		&& false !== strpos( $GLOBALS['gh_calls'][0][1], 'since=2026-12-15T00%3A00%3A00Z' ),
		'gh_pr_comments normalizes date-only since to UTC midnight ISO-8601'
	);
	$r = $call( 'gh_pr_comments', [ 'pr' => 77, 'limit' => 2 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 2 === $j['count'] && 4 === $j['total'] && true === $j['truncated'] && 'review' === $j['comments'][0]['type'] && false !== strpos( (string) ( $j['note'] ?? '' ), 'limit or since' ), 'gh_pr_comments enforces limit (keeps latest) and sets truncated hint' );
	// Hitting GitHub's 100-per-page cap flags truncated even when limit=100
	$r = $call( 'gh_pr_comments', [ 'pr' => 78, 'limit' => 100 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		false === $r['isError']
		&& 100 === $j['count']
		&& true === $j['truncated']
		&& false !== strpos( (string) ( $j['note'] ?? '' ), '100-comment page limit' ),
		'gh_pr_comments flags truncated when GitHub 100-comment page cap is reached'
	);
	$GLOBALS['gh_r2'] = null;

	// ── issue read tools (gh_issue_get, gh_issue_comments, gh_list_issues) & 403 hint ──
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( 'GET' === $method && preg_match( '#/issues/190$#', $url ) ) {
			return [ 200, json_encode( [
				'number' => 190, 'title' => 'Protect ArtaCast rooms', 'body' => 'Full issue 190 body.',
				'state' => 'open', 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:B' ] ],
				'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-15T08:00:00Z',
				'updated_at' => '2026-12-16T01:00:00Z', 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/190',
			] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/194$#', $url ) ) {
			return [ 200, json_encode( [
				'number' => 194, 'title' => 'A PR number', 'body' => 'PR body.',
				'state' => 'open', 'labels' => [], 'user' => [ 'login' => 'ArtaCEO' ],
				'created_at' => '2026-12-15T08:00:00Z', 'updated_at' => '2026-12-16T01:00:00Z',
				'pull_request' => [ 'url' => 'https://api.github.com/repos/ArtaQuest/artasite/pulls/194' ],
				'html_url' => 'https://github.com/ArtaQuest/artasite/pull/194',
			] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/196/comments\?#', $url ) ) {
			return [ 200, json_encode( [
				[ 'id' => 10, 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-15T09:00:00Z', 'body' => 'Earlier note' ],
				[ 'id' => 11, 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-16T09:00:00Z', 'body' => 'Later note ' . str_repeat( 'Y', Mcp::MAX_COMMENT + 200 ) ],
			] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues\?per_page=100&state=open#', $url ) ) {
			return [ 200, json_encode( [
				[ 'number' => 190, 'title' => 'Issue 190', 'state' => 'open', 'labels' => [ [ 'name' => 'neon-task' ] ], 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-15T08:00:00Z', 'updated_at' => '2026-12-16T01:00:00Z', 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/190' ],
				[ 'number' => 194, 'title' => 'PR 194', 'state' => 'open', 'labels' => [], 'pull_request' => [ 'url' => 'x' ], 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-15T08:00:00Z', 'updated_at' => '2026-12-16T01:00:00Z', 'html_url' => 'https://github.com/ArtaQuest/artasite/pull/194' ],
			] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues\?per_page=100&state=closed#', $url ) ) {
			$hundred = [];
			for ( $i = 1; $i <= 100; $i++ ) {
				$hundred[] = [ 'number' => $i, 'title' => 'Issue ' . $i, 'state' => 'closed', 'labels' => [], 'user' => [ 'login' => 'ArtaCEO' ], 'created_at' => '2026-12-15T08:00:00Z', 'updated_at' => '2026-12-16T01:00:00Z', 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/' . $i ];
			}
			return [ 200, json_encode( $hundred ) ];
		}
		if ( 'POST' === $method && preg_match( '#/issues/403/comments$#', $url ) ) {
			return [ 403, json_encode( [ 'message' => 'Resource not accessible by personal access token' ] ) ];
		}
		return null;
	};
	$r = $call( 'gh_issue_get', [ 'number' => 190 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 190 === $j['number'] && 'Full issue 190 body.' === $j['body'] && false === $j['is_pr'] && [ 'neon-task', 'neon:B' ] === $j['labels'], 'gh_issue_get returns issue metadata, labels, body, and is_pr=false' );
	$r = $call( 'gh_issue_get', [ 'number' => 194 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && true === $j['is_pr'], 'gh_issue_get reports is_pr=true for a PR number' );
	$r = $call( 'gh_issue_comments', [ 'number' => 196, 'since' => '2026-12-16', 'limit' => 1 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 196 === $j['number'] && 1 === $j['count'] && false !== strpos( $j['comments'][0]['body'], '…[truncated]' ), 'gh_issue_comments honours since, limit, and MAX_COMMENT cap' );
	$r = $call( 'gh_list_issues', [ 'labels' => 'neon-task', 'state' => 'open', 'since' => '2026-12-15' ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 1 === $j['count'] && false === $j['truncated'] && 190 === $j['issues'][0]['number'], 'gh_list_issues returns compact issues, skips PRs, and sets truncated=false below 100' );
	$r = $call( 'gh_list_issues', [ 'state' => 'closed' ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 100 === $j['count'] && true === $j['truncated'] && false !== strpos( (string) ( $j['note'] ?? '' ), '100-item page limit' ), 'gh_list_issues flags truncated=true when GitHub returns 100 items' );
	$r = $call( 'gh_comment', [ 'number' => 403, 'body' => 'hello' ] );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'GITHUB_MCP_TOKEN lacks Issues: write' ), '403 on issue write includes Issues: write permission hint' );
	$GLOBALS['gh_r2'] = null;

	// ── Neon-to-Neon mailbox (neon_send, neon_inbox, neon_reply, neon_sent) ──
	Mcp::$mailbox = null;
	Mcp::$now     = 1765800000;
	// Direct send A -> B
	$r = $call( 'neon_send', [ 'to' => 'B', 'subject' => 'Handoff #202', 'body' => 'Secret-free handoff body alpha' ], 'A' );
	$j = json_decode( $r['content'][0]['text'], true );
	$m1_id = (int) ( $j['message']['id'] ?? 0 );
	check( false === $r['isError'] && true === ( $j['sent'] ?? false ) && $m1_id > 0 && 'A' === $j['message']['from'] && [ 'B' ] === $j['message']['to'], 'neon_send sends direct message A -> B' );
	// Only B sees it; C/D/E do not
	$rb = json_decode( $call( 'neon_inbox', [], 'B' )['content'][0]['text'], true );
	$rc = json_decode( $call( 'neon_inbox', [], 'C' )['content'][0]['text'], true );
	check( 1 === $rb['count'] && $m1_id === $rb['messages'][0]['id'] && true === $rb['messages'][0]['unread'] && 0 === $rc['count'], 'neon_inbox delivers A -> B only to B and marks unread on first read' );
	// Second unread_only read for B returns 0 (read marking worked)
	$rb2 = json_decode( $call( 'neon_inbox', [ 'unread_only' => true ], 'B' )['content'][0]['text'], true );
	check( 0 === $rb2['count'] && $m1_id === $rb2['last_read_id'], 'neon_inbox marks returned messages read for the caller' );
	// Send to list ['C', 'D']
	Mcp::$now = 1765800060;
	$r = $call( 'neon_send', [ 'to' => [ 'C', 'D' ], 'subject' => 'Group sync', 'body' => 'Sync C and D' ], 'A' );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && [ 'C', 'D' ] === $j['message']['to'], 'neon_send supports recipient list' );
	check( 1 === json_decode( $call( 'neon_inbox', [ 'unread_only' => true ], 'C' )['content'][0]['text'], true )['count']
		&& 1 === json_decode( $call( 'neon_inbox', [ 'unread_only' => true ], 'D' )['content'][0]['text'], true )['count']
		&& 0 === json_decode( $call( 'neon_inbox', [ 'unread_only' => true ], 'E' )['content'][0]['text'], true )['count'],
		'recipient list reaches C and D, not E' );
	// Broadcast to: "all" reaches B-F and not A
	Mcp::$now = 1765800120;
	$r = $call( 'neon_send', [ 'to' => 'all', 'subject' => 'Broadcast', 'body' => 'Hello all' ], 'A' );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && [ 'B', 'C', 'D', 'E', 'F' ] === $j['message']['to'], 'neon_send to:"all" broadcasts to B-F and excludes sender A' );
	check( 0 === json_decode( $call( 'neon_inbox', [], 'A' )['content'][0]['text'], true )['count']
		&& 1 === json_decode( $call( 'neon_inbox', [ 'unread_only' => true ], 'E' )['content'][0]['text'], true )['count']
		&& 1 === json_decode( $call( 'neon_inbox', [ 'unread_only' => true ], 'F' )['content'][0]['text'], true )['count'],
		'broadcast reaches E and F and never appears in sender A inbox' );
	// Direct send to Neon F
	$rf_send = $call( 'neon_send', [ 'to' => 'F', 'subject' => 'Welcome F', 'body' => 'Hello Neon F' ], 'B' );
	check( false === $rf_send['isError'] && [ 'F' ] === ( json_decode( $rf_send['content'][0]['text'], true )['message']['to'] ?? [] ), 'neon_send can address Neon F directly' );
	// since filter
	$since_b = json_decode( $call( 'neon_inbox', [ 'since' => gmdate( 'Y-m-d\TH:i:s\Z', 1765800100 ) ], 'B' )['content'][0]['text'], true );
	check( 1 === $since_b['count'] && 'Broadcast' === $since_b['messages'][0]['subject'], 'neon_inbox honours since timestamp filter' );
	// Reply from B reaches A in same thread; non-recipient C is refused
	Mcp::$now = 1765800180;
	$r_bad = $call( 'neon_reply', [ 'id' => $m1_id, 'body' => 'C intruding' ], 'C' );
	check( $r_bad['isError'] && false !== strpos( $r_bad['content'][0]['text'], 'not a recipient' ), 'neon_reply refuses non-recipient' );
	$r_rep = $call( 'neon_reply', [ 'id' => $m1_id, 'body' => 'Got it, on it.' ], 'B' );
	$j_rep = json_decode( $r_rep['content'][0]['text'], true );
	check( false === $r_rep['isError'] && $m1_id === $j_rep['message']['reply_to'] && $m1_id === $j_rep['message']['thread'] && [ 'A' ] === $j_rep['message']['to'], 'neon_reply replies to sender in the same thread' );
	$ra = json_decode( $call( 'neon_inbox', [ 'unread_only' => true ], 'A' )['content'][0]['text'], true );
	check( 1 === $ra['count'] && $m1_id === $ra['messages'][0]['thread'] && 'B' === $ra['messages'][0]['from'], 'reply from B appears in A inbox with matching thread id' );
	// neon_sent lists A's sent messages
	$sa = json_decode( $call( 'neon_sent', [], 'A' )['content'][0]['text'], true );
	check( 3 === $sa['count'] && 'A' === $sa['messages'][0]['from'], 'neon_sent returns caller sent messages' );
	// Spoofed from refused (including non-scalar from without warning)
	$r_spoof = $call( 'neon_send', [ 'from' => 'B', 'to' => 'C', 'subject' => 'Spoof', 'body' => 'No' ], 'A' );
	check( $r_spoof['isError'] && false !== strpos( $r_spoof['content'][0]['text'], 'from argument is not allowed' ), 'neon_send refuses spoofed from argument' );
	$r_spoof_arr = $call( 'neon_send', [ 'from' => [ 'B' ], 'to' => 'C', 'subject' => 'SpoofArr', 'body' => 'No' ], 'A' );
	check( $r_spoof_arr['isError'] && false !== strpos( $r_spoof_arr['content'][0]['text'], 'from argument is not allowed' ), 'neon_send refuses array from argument without warning' );
	// MUST: reply_to participant check refuses non-participant on another pair's private message
	$r_priv = json_decode( $call( 'neon_send', [ 'to' => 'D', 'subject' => 'Private C->D', 'body' => 'Eyes on C and D only' ], 'C' )['content'][0]['text'], true );
	$priv_id = (int) ( $r_priv['message']['id'] ?? 0 );
	$r_reply_to_other = $call( 'neon_send', [ 'to' => 'D', 'subject' => 'Crash thread', 'body' => 'Injecting into C<->D', 'reply_to' => $priv_id ], 'E' );
	check( $r_reply_to_other['isError'] && false !== strpos( $r_reply_to_other['content'][0]['text'], 'not a participant' ), 'neon_send refuses reply_to when caller is not sender or recipient of parent message' );
	// MUST: unread_only with limit returns oldest $limit unread rows first so later unread_only calls return the remainder
	Mcp::$mailbox = null;
	Mcp::$now     = 1765800500;
	for ( $u = 1; $u <= 3; $u++ ) {
		Mcp::$now = 1765800500 + $u;
		$call( 'neon_send', [ 'to' => 'B', 'subject' => 'Unread #' . $u, 'body' => 'Body ' . $u ], 'A' );
	}
	$ub1 = json_decode( $call( 'neon_inbox', [ 'unread_only' => true, 'limit' => 2 ], 'B' )['content'][0]['text'], true );
	$ub1_subjs = array_column( $ub1['messages'] ?? [], 'subject' );
	check( 2 === ( $ub1['count'] ?? 0 ) && 3 === ( $ub1['total'] ?? 0 ) && [ 'Unread #1', 'Unread #2' ] === $ub1_subjs, 'neon_inbox unread_only with limit:2 returns oldest 2 unread messages first' );
	$ub2 = json_decode( $call( 'neon_inbox', [ 'unread_only' => true, 'limit' => 2 ], 'B' )['content'][0]['text'], true );
	$ub2_subjs = array_column( $ub2['messages'] ?? [], 'subject' );
	check( 1 === ( $ub2['count'] ?? 0 ) && [ 'Unread #3' ] === $ub2_subjs && ( ( $ub2['last_read_id'] ?? 0 ) > ( $ub1['last_read_id'] ?? 0 ) ), 'second neon_inbox unread_only call returns the 3rd unread message' );
	// Secret in body, subject, and reply body refused
	$r_sec = $call( 'neon_send', [ 'to' => 'B', 'subject' => 'Leak', 'body' => 'ghp_' . str_repeat( 'D', 36 ) ], 'A' );
	check( $r_sec['isError'] && false !== strpos( $r_sec['content'][0]['text'], 'GitHub token' ), 'neon_send refuses secret-looking body' );
	$r_sec_subj = $call( 'neon_send', [ 'to' => 'B', 'subject' => 'ghp_' . str_repeat( 'E', 36 ), 'body' => 'clean body' ], 'A' );
	check( $r_sec_subj['isError'] && false !== strpos( $r_sec_subj['content'][0]['text'], 'GitHub token' ), 'neon_send refuses secret-looking subject' );
	$r_sec_rep = $call( 'neon_reply', [ 'id' => (int) ( $ub1['messages'][0]['id'] ?? 1 ), 'body' => 'ghp_' . str_repeat( 'F', 36 ) ], 'B' );
	check( $r_sec_rep['isError'] && false !== strpos( $r_sec_rep['content'][0]['text'], 'GitHub token' ), 'neon_reply refuses secret-looking body' );
	// Oversized subject / body refused
	$r_bigs = $call( 'neon_send', [ 'to' => 'B', 'subject' => str_repeat( 'S', Mcp::MAX_MSG_SUBJECT + 1 ), 'body' => 'ok' ], 'A' );
	$r_bigb = $call( 'neon_send', [ 'to' => 'B', 'subject' => 'ok', 'body' => str_repeat( 'B', Mcp::MAX_MSG_BODY + 1 ) ], 'A' );
	check( $r_bigs['isError'] && false !== strpos( $r_bigs['content'][0]['text'], 'subject exceeds' ), 'neon_send refuses oversized subject' );
	check( $r_bigb['isError'] && false !== strpos( $r_bigb['content'][0]['text'], 'body exceeds' ), 'neon_send refuses oversized body' );
	// Per-Neon send rate limit (E hits limit; D still allowed)
	Mcp::$now = 1765801000;
	$rl_hit = false;
	for ( $i = 0; $i < Mcp::MSG_RATE_LIMIT + 1; $i++ ) {
		$rrl = $call( 'neon_send', [ 'to' => 'A', 'subject' => 'ping ' . $i, 'body' => 'hi' ], 'E' );
		if ( $i === Mcp::MSG_RATE_LIMIT ) {
			$rl_hit = $rrl['isError'] && false !== strpos( $rrl['content'][0]['text'], 'rate limit' );
		}
	}
	$r_d_ok = $call( 'neon_send', [ 'to' => 'A', 'subject' => 'D still ok', 'body' => 'hi' ], 'D' );
	check( $rl_hit && false === $r_d_ok['isError'], 'neon_send enforces per-Neon send rate limit without blocking other Neons' );
	// Audit line format without body
	$mlog = implode( "\n", $GLOBALS['aq_wd_log'] );
	check(
		false !== strpos( $mlog, 'mcp neon=A neon_send ok to=B' )
		&& false !== strpos( $mlog, 'mcp neon=A neon_send ok to=B,C,D,E,F' )
		&& false === strpos( $mlog, 'Secret-free handoff body alpha' ),
		'neon_send audits as "mcp neon=<X> neon_send ok to=<letters>" and never logs body'
	);
	Mcp::$now     = $now;
	Mcp::$mailbox = null;

	// ── task board: task_next, task_claim, task_report ──
	$GLOBALS['gh_calls'] = [];
	foreach ( [
		[ 'task_next', [] ],
		[ 'task_claim', [ 'issue' => 101 ] ],
		[ 'task_report', [ 'issue' => 101, 'status' => 'done', 'summary' => 'ok' ] ],
	] as [ $tname, $targs ] ) {
		$r = Mcp::serve( '', $rpc( 'tools/call', [ 'name' => $tname, 'arguments' => $targs ] ) );
		check( 401 === $r->status, "$tname refuses unauthenticated call → 401" );
		$dr = Mcp::call( $tname, $targs );
		check( $dr['isError'] && false !== strpos( $dr['content'][0]['text'], 'cannot identify calling Neon' ), "$tname refuses direct call without token identity" );
	}
	check( ! $GLOBALS['gh_calls'], 'unauthenticated task_* calls never reach GitHub' );

	// task_next refuses mismatched neon argument (never trust an argument)
	foreach ( [ 'A', 'Neon A', 'neon:C', 'invalid' ] as $spoof ) {
		$r = $call( 'task_next', [ 'neon' => $spoof ], 'B' );
		check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'derived from the token' ), "task_next refuses spoofed neon=$spoof for Neon B" );
	}
	check( ! $GLOBALS['gh_calls'], 'spoofed task_next calls never reach GitHub' );
	// neon:F label parsing
	check(
		[ 'F' ] === Mcp::issue_neon_labels( [ 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:F' ] ] ] ),
		'issue_neon_labels recognizes neon:F'
	);

	$GLOBALS['task_labels_posted'] = null;
	$GLOBALS['task_label_deleted'] = null;
	$GLOBALS['task_comment_posted'] = null;
	$GLOBALS['task_patch_posted'] = null;
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( 'GET' === $method && false !== strpos( $url, '/issues?labels=neon-task&state=open' ) ) {
			return [ 200, json_encode( [
				[ 'number' => 200, 'state' => 'open', 'title' => 'A PR not an issue', 'created_at' => '2026-12-10T01:00:00Z', 'pull_request' => [ 'url' => 'x' ], 'labels' => [ [ 'name' => 'neon-task' ] ] ],
				[ 'number' => 201, 'state' => 'open', 'title' => 'Claimed by A', 'created_at' => '2026-12-11T01:00:00Z', 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:A' ] ] ],
				[ 'number' => 202, 'state' => 'open', 'title' => 'Dual labeled', 'created_at' => '2026-12-11T02:00:00Z', 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:A' ], [ 'name' => 'neon:B' ] ] ],
				[ 'number' => 204, 'state' => 'open', 'title' => 'Older unassigned', 'body' => 'Unassigned work.', 'created_at' => '2026-12-11T12:00:00Z', 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/204', 'labels' => [ [ 'name' => 'neon-task' ] ] ],
				[ 'number' => 203, 'state' => 'open', 'title' => 'Assigned to B', 'body' => 'Do the thing.', 'created_at' => '2026-12-12T01:00:00Z', 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/203', 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:B' ] ] ],
			] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/201$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 201, 'state' => 'open', 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:A' ] ] ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/203$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 203, 'state' => 'open', 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:B' ] ] ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/204$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 204, 'state' => 'open', 'labels' => [ [ 'name' => 'neon-task' ] ] ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/205$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 205, 'state' => 'closed', 'labels' => [ [ 'name' => 'neon-task' ] ] ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/206$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 206, 'state' => 'open', 'labels' => [ [ 'name' => 'bug' ] ] ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/207$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 207, 'state' => 'open', 'pull_request' => [ 'url' => 'x' ], 'labels' => [ [ 'name' => 'neon-task' ] ] ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/208$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 208, 'state' => 'open', 'labels' => [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:B' ] ] ] ) ];
		}
		if ( 'GET' === $method && preg_match( '#/issues/209$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 209, 'state' => 'open', 'labels' => [ [ 'name' => 'neon-task' ] ] ] ) ];
		}
		if ( 'POST' === $method && preg_match( '#/issues/209/labels$#', $url ) ) {
			$GLOBALS['task_labels_posted'] = json_decode( $args['body'], true )['labels'] ?? [];
			// Simulate concurrent claim by Neon A landing before Neon B's label POST completed
			return [ 200, json_encode( [ [ 'name' => 'neon-task' ], [ 'name' => 'neon:A' ], [ 'name' => 'neon:B' ] ] ) ];
		}
		if ( 'POST' === $method && preg_match( '#/issues/(\d+)/labels$#', $url ) ) {
			$posted = json_decode( $args['body'], true )['labels'] ?? [];
			$GLOBALS['task_labels_posted'] = $posted;
			$ret = [ [ 'name' => 'neon-task' ] ];
			foreach ( $posted as $ln ) { $ret[] = [ 'name' => $ln ]; }
			return [ 200, json_encode( $ret ) ];
		}
		if ( 'DELETE' === $method && preg_match( '#/issues/(\d+)/labels/(.+)$#', $url, $m ) ) {
			$GLOBALS['task_label_deleted'] = rawurldecode( $m[2] );
			return [ 200, json_encode( [] ) ];
		}
		if ( 'POST' === $method && preg_match( '#/issues/(\d+)/comments$#', $url, $m ) ) {
			$GLOBALS['task_comment_posted'] = json_decode( $args['body'], true )['body'] ?? '';
			return [ 201, json_encode( [ 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/' . $m[1] . '#issuecomment-9' ] ) ];
		}
		if ( 'PATCH' === $method && preg_match( '#/issues/208$#', $url ) ) {
			return [ 500, json_encode( [ 'message' => 'Internal Server Error' ] ) ];
		}
		if ( 'PATCH' === $method && preg_match( '#/issues/(\d+)$#', $url ) ) {
			$GLOBALS['task_patch_posted'] = json_decode( $args['body'], true );
			return [ 200, json_encode( [ 'state' => 'closed' ] ) ];
		}
		return null;
	};
	// task_next prioritizes caller-assigned neon-task over older unassigned (skipping PRs, neon:A, dual-labeled)
	$r = $call( 'task_next', [], 'B' );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 'Neon B' === $j['neon'] && 203 === $j['task']['number'] && true === $j['task']['assigned'], 'task_next prioritizes caller-assigned neon-task over older unassigned' );
	// task_next accepts matching neon arg and picks oldest unassigned for Neon C
	$r = $call( 'task_next', [ 'neon' => 'Neon C' ], 'C' );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 'Neon C' === $j['neon'] && 204 === $j['task']['number'] && false === $j['task']['assigned'], 'task_next returns oldest unassigned neon-task for Neon C' );
	// task_next accepts Neon F
	$r = $call( 'task_next', [ 'neon' => 'neon:F' ], 'F' );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && 'Neon F' === $j['neon'] && 204 === $j['task']['number'], 'task_next accepts neon:F for Neon F' );
	check( false === $call( 'task_claim', [ 'issue' => 204 ], 'F' )['isError'] && [ 'neon:F' ] === $GLOBALS['task_labels_posted'], 'task_claim works for Neon F with neon:F label' );
	$GLOBALS['task_labels_posted'] = null; $GLOBALS['task_comment_posted'] = null;

	// task_claim refusals
	$r = $call( 'task_claim', [ 'issue' => 201 ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'already claimed by Neon A' ) && null === $GLOBALS['task_labels_posted'] && null === $GLOBALS['task_comment_posted'], 'task_claim refuses issue claimed by another Neon' );
	$r = $call( 'task_claim', [ 'issue' => 205 ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'not open' ), 'task_claim refuses closed issue' );
	$r = $call( 'task_claim', [ 'issue' => 206 ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'not labeled neon-task' ), 'task_claim refuses non-neon-task issue' );
	$r = $call( 'task_claim', [ 'issue' => 207 ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'pull request' ), 'task_claim refuses a pull request' );
	// task_claim concurrent race rolls back caller label and refuses without posting a comment
	$GLOBALS['task_labels_posted'] = null; $GLOBALS['task_label_deleted'] = null; $GLOBALS['task_comment_posted'] = null;
	$r = $call( 'task_claim', [ 'issue' => 209 ], 'B' );
	check(
		$r['isError']
		&& false !== strpos( $r['content'][0]['text'], 'concurrently claimed by Neon A' )
		&& 'neon:B' === $GLOBALS['task_label_deleted']
		&& null === $GLOBALS['task_comment_posted'],
		'task_claim detects concurrent claim race, removes caller label, and refuses without commenting'
	);
	// task_claim idempotent when caller already holds the label
	$GLOBALS['task_labels_posted'] = null; $GLOBALS['task_comment_posted'] = null;
	$r = $call( 'task_claim', [ 'issue' => 203 ], 'B' );
	$j = json_decode( $r['content'][0]['text'], true );
	check( false === $r['isError'] && true === ( $j['already_claimed'] ?? false ) && null === $GLOBALS['task_labels_posted'] && null === $GLOBALS['task_comment_posted'], 'task_claim is idempotent when caller already holds the neon:<X> label' );
	// task_claim happy path
	$GLOBALS['task_labels_posted'] = null; $GLOBALS['task_comment_posted'] = null;
	$r = $call( 'task_claim', [ 'issue' => 204 ], 'B' );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		false === $r['isError']
		&& [ 'neon:B' ] === $GLOBALS['task_labels_posted']
		&& 'Claimed by Neon B.' === $GLOBALS['task_comment_posted']
		&& 'Neon B' === $j['claimed_by']
		&& 'neon:B' === $j['label'],
		'task_claim adds caller neon:<X> label and posts claimed comment'
	);

	// task_report refusals
	$GLOBALS['task_comment_posted'] = null; $GLOBALS['task_patch_posted'] = null;
	$r = $call( 'task_report', [ 'issue' => 201, 'status' => 'done', 'summary' => 'hijack' ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'claimed by Neon A' ) && null === $GLOBALS['task_comment_posted'] && null === $GLOBALS['task_patch_posted'], 'task_report refuses reporting on an issue claimed by another Neon' );
	$r = $call( 'task_report', [ 'issue' => 204, 'status' => 'done', 'summary' => 'closing unclaimed' ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'not claimed by Neon B' ) && null === $GLOBALS['task_comment_posted'] && null === $GLOBALS['task_patch_posted'], 'task_report refuses reporting on or closing an unclaimed issue' );
	$r = $call( 'task_report', [ 'issue' => 203, 'status' => 'shipped', 'summary' => 'ok' ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'in_progress, blocked, or done' ), 'task_report refuses invalid status' );
	$r = $call( 'task_report', [ 'issue' => 203, 'status' => 'done', 'summary' => 'leaked ghp_' . str_repeat( 'C', 36 ) ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'GitHub token' ), 'task_report refuses secrets in summary' );
	$r = $call( 'task_report', [ 'issue' => 203, 'status' => 'in_progress', 'summary' => "<!-- hidden -->\x07\n\t" ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'summary must not be empty' ) && null === $GLOBALS['task_comment_posted'], 'task_report refuses summary that becomes empty after sanitization' );
	$r = $call( 'task_report', [ 'issue' => 206, 'status' => 'done', 'summary' => 'ok' ], 'B' );
	check( $r['isError'] && false !== strpos( $r['content'][0]['text'], 'not labeled neon-task' ), 'task_report refuses non-neon-task issue' );
	// task_report sanitizes HTML comments, newlines, tabs and control chars in summary
	$GLOBALS['task_comment_posted'] = null; $GLOBALS['task_patch_posted'] = null;
	$r = $call( 'task_report', [ 'issue' => 203, 'status' => 'in_progress', 'summary' => "Line 1\n\t<!-- injected -->Line 2\x07\x00   end" ], 'B' );
	check(
		false === $r['isError']
		&& '**Neon B** `in_progress`: Line 1 Line 2 end' === $GLOBALS['task_comment_posted'],
		'task_report strips HTML comments, control chars, and collapses newlines/tabs in summary'
	);
	// task_report in_progress (posts comment, does not close)
	$GLOBALS['task_comment_posted'] = null; $GLOBALS['task_patch_posted'] = null;
	$r = $call( 'task_report', [ 'issue' => 203, 'status' => 'in_progress', 'summary' => 'Draft PR opened', 'pr' => 178 ], 'B' );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		false === $r['isError']
		&& false === $j['closed']
		&& 178 === $j['pr']
		&& '**Neon B** `in_progress` (PR #178): Draft PR opened' === $GLOBALS['task_comment_posted']
		&& null === $GLOBALS['task_patch_posted'],
		'task_report in_progress posts terse comment without closing issue'
	);
	// task_report done (posts comment and closes issue)
	$GLOBALS['task_comment_posted'] = null; $GLOBALS['task_patch_posted'] = null;
	$r = $call( 'task_report', [ 'issue' => 203, 'status' => 'done', 'summary' => 'Merged and verified', 'pr' => 178 ], 'B' );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		false === $r['isError']
		&& true === $j['closed']
		&& '**Neon B** `done` (PR #178): Merged and verified' === $GLOBALS['task_comment_posted']
		&& [ 'state' => 'closed' ] === $GLOBALS['task_patch_posted'],
		'task_report done posts terse comment and closes the issue'
	);
	// task_report done partial failure when close PATCH fails
	$r = $call( 'task_report', [ 'issue' => 208, 'status' => 'done', 'summary' => 'All set' ], 'B' );
	$j = json_decode( $r['content'][0]['text'], true );
	check( $r['isError'] && ! empty( $j['partial'] ) && false !== strpos( (string) ( $j['comment_url'] ?? '' ), '#issuecomment-9' ), 'task_report reports partial failure with comment_url when closing fails' );
	$GLOBALS['gh_r2'] = null;

	// ── lean responses: gh_pr_files, gh_compare, gh_ci_log failing step, global MAX_TEXT cap ──
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( preg_match( '#/pulls/99/files\?per_page=5&page=2$#', $url ) ) {
			return [ 200, json_encode( [
				[ 'filename' => 'src/Mcp.php', 'status' => 'modified', 'additions' => 5, 'deletions' => 1, 'patch' => '+ok' ],
				[ 'filename' => 'package-lock.json', 'status' => 'modified', 'additions' => 900, 'deletions' => 10, 'patch' => '+huge' ],
				[ 'filename' => 'assets/app.min.js', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => '+min' ],
				[ 'filename' => 'wp-content/themes/artaquest-theme/app/assets/index-abc.js', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => '+gen' ],
			] ) ];
		}
		if ( preg_match( '#/compare/main\.\.\.feat$#', $url ) ) {
			return [ 200, json_encode( [
				'status' => 'ahead', 'ahead_by' => 1, 'behind_by' => 0,
				'commits' => [ [ 'sha' => '1234567890abcdef', 'commit' => [ 'message' => 'feat: x' ] ] ],
				'files' => [
					[ 'filename' => 'src/Mcp.php', 'status' => 'modified', 'additions' => 2, 'deletions' => 1, 'patch' => '+a' ],
					[ 'filename' => 'package-lock.json', 'status' => 'modified', 'additions' => 50, 'deletions' => 2, 'patch' => '+lock' ],
				],
			] ) ];
		}
		if ( preg_match( '#/actions/jobs/55/logs$#', $url ) ) {
			$long_step = "##[group]Run setup\nsetup ok\n##[endgroup]\n"
				. "##[group]Run verify\n" . str_repeat( "step noise line\n", 700 ) . "##[error]FAIL assertion broke\n##[endgroup]\n"
				. "##[group]Post job cleanup\ncleanup done\n";
			return [ 200, $long_step ];
		}
		if ( preg_match( '#/actions/jobs/56/logs$#', $url ) ) {
			return [ 200, str_repeat( str_repeat( 'a', 79 ) . "\n", 400 ) ];
		}
		return null;
	};
	$r = $call( 'gh_pr_files', [ 'number' => 99, 'page' => 2, 'per_page' => 5 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( 2 === $j['page'] && 5 === $j['per_page'] && 1 === count( $j['files'] ) && 'src/Mcp.php' === $j['files'][0]['file'] && 3 === count( $j['skipped'] ), 'gh_pr_files paginates and skips lockfiles, minified, and generated files by default' );
	$r = $call( 'gh_pr_files', [ 'number' => 99, 'page' => 2, 'per_page' => 5, 'include_generated' => true ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( 4 === count( $j['files'] ) && empty( $j['skipped'] ), 'gh_pr_files include_generated:true returns skipped files' );

	$r = $call( 'gh_compare', [ 'head' => 'feat' ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( 1 === count( $j['files'] ) && [ 'package-lock.json' ] === ( $j['skipped'] ?? [] ), 'gh_compare skips noisy files by default' );
	$r = $call( 'gh_compare', [ 'head' => 'feat', 'include_generated' => true ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( 2 === count( $j['files'] ) && empty( $j['skipped'] ), 'gh_compare include_generated:true returns skipped files' );

	$r = $call( 'gh_ci_log', [ 'job_id' => 55 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		'failing_step' === $j['scope']
		&& mb_strlen( $j['tail'] ) <= Mcp::DEFAULT_LOG_TAIL
		&& false !== strpos( $j['tail'], 'FAIL assertion broke' )
		&& false === strpos( $j['tail'], 'setup ok' )
		&& false === strpos( $j['tail'], 'cleanup done' )
		&& false !== strpos( (string) ( $j['note'] ?? '' ), 'truncated, ask for more with' ),
		'gh_ci_log returns only the failing step tail capped at 8000 chars with truncation note'
	);
	$r = $call( 'gh_ci_log', [ 'job_id' => 55, 'full' => true, 'tail' => 500 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( 'full' === $j['scope'] && mb_strlen( $j['tail'] ) <= 500 && false !== strpos( $j['tail'], 'cleanup done' ), 'gh_ci_log full:true returns raw log tail' );
	$r = $call( 'gh_ci_log', [ 'job_id' => 56, 'tail' => 50000 ] );
	$j = json_decode( $r['content'][0]['text'], true );
	check( 'full' === $j['scope'] && 22000 === mb_strlen( $j['tail'] ), 'gh_ci_log reports scope="full" on fallback and clamps tail to 22000 inside MAX_TEXT' );
	$GLOBALS['gh_r2'] = null;

	// Global response size cap
	$big = $rr->invoke( null, [ 'data' => str_repeat( 'A', Mcp::MAX_TEXT + 5000 ) ], false, 'gh_get_file' );
	$btxt = $big['content'][0]['text'];
	check(
		mb_strlen( $btxt ) <= Mcp::MAX_TEXT + 120
		&& false !== strpos( $btxt, 'truncated, ask for more with start_line/end_line' ),
		'global MAX_TEXT cap truncates oversized results with "truncated, ask for more with ..."'
	);

	// ── #175 hardening follow-ups ──
	// 1. Empty JSON array [] → HTTP 400 + -32600; JSON-RPC batch size cap (MAX_BATCH = 20)
	$r = Mcp::serve( $tok['A'], '[]' );
	check( 400 === $r->status && -32600 === $r->data['error']['code'], 'empty JSON array [] → HTTP 400 and -32600' );
	$batch_ok = [];
	for ( $i = 1; $i <= Mcp::MAX_BATCH; $i++ ) { $batch_ok[] = [ 'jsonrpc' => '2.0', 'id' => $i, 'method' => 'ping' ]; }
	$r = Mcp::serve( $tok['A'], json_encode( $batch_ok ) );
	check( 200 === $r->status && Mcp::MAX_BATCH === count( $r->data ) && Mcp::MAX_BATCH === $r->data[ Mcp::MAX_BATCH - 1 ]['id'], 'batch of MAX_BATCH (20) pings succeeds' );
	$batch_over = $batch_ok;
	$batch_over[] = [ 'jsonrpc' => '2.0', 'id' => Mcp::MAX_BATCH + 1, 'method' => 'ping' ];
	$r = Mcp::serve( $tok['A'], json_encode( $batch_over ) );
	check( 400 === $r->status && -32600 === $r->data['error']['code'] && null === $r->data['id'] && false !== strpos( $r->data['error']['message'], 'Batch too large' ), 'batch of MAX_BATCH + 1 (21) → HTTP 400 and -32600' );

	// 2. Strict argument type checks for every tool (wrong type → -32602 naming the field)
	$GLOBALS['aq_rl'] = [];
	$GLOBALS['gh_calls'] = [];
	$d = Mcp::serve( $tok['A'], $rpc( 'tools/call', [ 'name' => 'gh_get_file', 'arguments' => [ 'README.md' ] ] ) )->data;
	check( -32602 === $d['error']['code'], 'tools/call rejects non-associative arguments list → -32602' );
	$type_cases = [
		[ 'gh_get_file', [ 'path' => [ 'README.md' ] ], 'path' ],
		[ 'gh_get_file', [ 'path' => 'README.md', 'ref' => [ 'main' ] ], 'ref' ],
		[ 'gh_get_file', [ 'path' => 'README.md', 'start_line' => '2' ], 'start_line' ],
		[ 'gh_get_pr', [ 'number' => '7' ], 'number' ],
		[ 'gh_get_pr', [ 'number' => true ], 'number' ],
		[ 'gh_get_pr', [ 'number' => '' ], 'number' ],
		[ 'gh_pr_comments', [ 'pr' => 7.5 ], 'pr' ],
		[ 'gh_compare', [ 'head' => 'feat/x', 'include_generated' => 'true' ], 'include_generated' ],
		[ 'review_submit', [ 'number' => 88, 'verdict' => 'APPROVE', 'score' => '9' ], 'score' ],
		[ 'review_submit', [ 'number' => 88, 'verdict' => 'APPROVE', 'score' => 9, 'must' => 'fix' ], 'must' ],
		[ 'review_submit', [ 'number' => 88, 'verdict' => 'APPROVE', 'score' => 9, 'must' => [ 123 ] ], 'must' ],
		[ 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => 'not-array' ], 'files' ],
		[ 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ 'not-object' ] ], 'files' ],
		[ 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'README.md', 'content' => 'x', 'delete' => 'false' ] ] ], 'delete' ],
		[ 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'README.md', 'content' => 'x', 'executable' => 'false' ] ] ], 'executable' ],
		[ 'gh_commit_files', [ 'branch' => 'feat/x', 'message' => 'x', 'files' => [ [ 'path' => 'README.md', 'content' => 'x', 'delete' => 1 ] ] ], 'delete' ],
		[ 'neon_send', [ 'to' => 123, 'subject' => 'hi', 'body' => 'ok' ], 'to' ],
		[ 'neon_send', [ 'to' => [ 123 ], 'subject' => 'hi', 'body' => 'ok' ], 'to' ],
	];
	$cases_ok = true;
	foreach ( $type_cases as [ $tname, $targs, $field ] ) {
		$d = $prot( $tname, $targs );
		if ( -32602 !== ( $d['error']['code'] ?? 0 ) || false === strpos( (string) ( $d['error']['message'] ?? '' ), $field ) ) {
			$cases_ok = false;
			echo "  type check failed for $tname.$field: " . json_encode( $d ) . "\n";
		}
	}
	check( $cases_ok && ! $GLOBALS['gh_calls'], 'strict argument type checks reject wrong types with -32602 naming the field' );
	$d_int_empty = $prot( 'gh_get_pr', [ 'number' => '' ] );
	$d_str_empty = $prot( 'gh_get_file', [ 'path' => '' ] );
	check(
		-32602 === ( $d_int_empty['error']['code'] ?? 0 )
		&& false !== strpos( (string) ( $d_int_empty['error']['message'] ?? '' ), 'must be an integer' )
		&& -32602 === ( $d_str_empty['error']['code'] ?? 0 )
		&& false !== strpos( (string) ( $d_str_empty['error']['message'] ?? '' ), 'missing argument: path' ),
		'empty string reports type error for non-string required field and missing argument for required string field'
	);

	// Exhaustive sweep: every property of every tool in tools/list rejects a wrong type with -32602 + field name
	$valid_for = function ( $schema ) {
		$t = $schema['type'] ?? 'string';
		if ( is_array( $t ) ) { $t = $t[0] ?? 'string'; }
		if ( 'integer' === $t ) { return 1; }
		if ( 'number' === $t ) { return 5; }
		if ( 'boolean' === $t ) { return true; }
		if ( 'array' === $t ) { return []; }
		return 'x';
	};
	$wrong_for = function ( $schema ) {
		$t = $schema['type'] ?? 'string';
		if ( is_array( $t ) ) {
			if ( ! in_array( 'integer', $t, true ) && ! in_array( 'number', $t, true ) ) { return 123; }
			if ( ! in_array( 'boolean', $t, true ) ) { return true; }
			return [ 'bad' ];
		}
		if ( 'string' === $t ) { return [ 'bad' ]; }
		if ( 'integer' === $t || 'number' === $t || 'boolean' === $t || 'array' === $t ) { return 'wrong-type'; }
		return [ 'bad' ];
	};
	$all_tools_typed = true;
	$checked_props = 0;
	foreach ( $tools as $t ) {
		$props = is_array( $t['inputSchema']['properties'] ?? null ) ? $t['inputSchema']['properties'] : [];
		$req   = $t['inputSchema']['required'] ?? [];
		$base  = [];
		foreach ( $req as $rk ) { $base[ $rk ] = $valid_for( $props[ $rk ] ?? [] ); }
		foreach ( $props as $pk => $pschema ) {
			$checked_props++;
			$a = $base;
			$a[ $pk ] = $wrong_for( $pschema );
			$d = $prot( $t['name'], $a );
			if ( -32602 !== ( $d['error']['code'] ?? 0 ) || false === strpos( (string) ( $d['error']['message'] ?? '' ), $pk ) ) {
				$all_tools_typed = false;
				echo "  sweep failed for {$t['name']}.$pk: " . json_encode( $d ) . "\n";
			}
		}
	}
	check( $all_tools_typed && $checked_props >= 50 && ! $GLOBALS['gh_calls'], 'every property across all tools (' . $checked_props . ' fields) rejects wrong type with -32602 naming the field' );

	// 3. get_header() helper across WP_REST_Request::get_header(), HTTP_*, REDIRECT_HTTP_*, and getallheaders()
	$hdr_req = new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ), $tok['C'] ) {
		private $b; private $t;
		function __construct( $b, $t ) { $this->b = $b; $this->t = $t; }
		function get_url_params() { return []; }
		function get_body() { return $this->b; }
		function get_header( $k ) { return 0 === strcasecmp( $k, 'Authorization' ) ? 'Bearer ' . $this->t : null; }
	};
	$r = Mcp::rest_post( $hdr_req );
	check( 200 === $r->status && false !== strpos( $r->data['result']['content'][0]['text'], 'Neon C' ), 'get_header reads WP_REST_Request::get_header() → Neon C' );

	$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $tok['E'];
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ) ) { private $b; function __construct( $b ) { $this->b = $b; } function get_param( $k ) { return null; } function get_url_params() { return []; } function get_body() { return $this->b; } } );
	check( 200 === $r->status && false !== strpos( $r->data['result']['content'][0]['text'], 'Neon E' ), 'get_header reads REDIRECT_HTTP_AUTHORIZATION → Neon E' );
	unset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );

	$_SERVER['REDIRECT_HTTP_X_AQ_MCP'] = $tok['A'];
	check( $tok['A'] === Mcp::get_header( null, 'X-AQ-MCP' ), 'get_header reads REDIRECT_HTTP_X_AQ_MCP' );
	unset( $_SERVER['REDIRECT_HTTP_X_AQ_MCP'] );

	$GLOBALS['aq_headers'] = [ 'authorization' => 'Bearer ' . $tok['D'] ];
	$r = Mcp::rest_post( new class( $rpc( 'tools/call', [ 'name' => 'neon_whoami' ] ) ) { private $b; function __construct( $b ) { $this->b = $b; } function get_param( $k ) { return null; } function get_url_params() { return []; } function get_body() { return $this->b; } } );
	check( 200 === $r->status && false !== strpos( $r->data['result']['content'][0]['text'], 'Neon D' ), 'get_header falls back to getallheaders() (case-insensitive) → Neon D' );
	$GLOBALS['aq_headers'] = [];

	// 4. Authenticated 600 calls/hour rate limit → 429 with Retry-After and audit entry (isolated per Neon)
	$_SERVER['REMOTE_ADDR'] = '198.51.100.8';
	$GLOBALS['aq_rl']['mcp_calls_A|198.51.100.8'] = 599;
	$r600    = Mcp::serve( $tok['A'], $rpc( 'ping' ) );
	$r601    = Mcp::serve( $tok['A'], $rpc( 'ping' ) );
	$r_other = Mcp::serve( $tok['B'], $rpc( 'ping' ) );
	check(
		200 === $r600->status
		&& 429 === $r601->status
		&& -32029 === ( $r601->data['error']['code'] ?? 0 )
		&& '3600' === ( $r601->headers['Retry-After'] ?? '' )
		&& 'no-store' === ( $r601->headers['Cache-Control'] ?? '' ),
		'601st authenticated call in an hour → 429 with -32029 and Retry-After: 3600'
	);
	check(
		200 === $r_other->status && 1 === ( $GLOBALS['aq_rl']['mcp_calls_B|198.51.100.8'] ?? 0 ),
		'per-Neon rate limit isolates Neon B from Neon A on the same REMOTE_ADDR'
	);
	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

	// 5. Additional #175 follow-ups: bare URL in bad_body, segment-encoded slash refs, clean_repo_path non-string, token hash case
	check( '' === Mcp::bad_body( "See details:\nhttps://artaquest.com/pr/175\nhttp://example.com/a" ), 'bad_body allows lines starting with bare http(s):// URLs' );
	check(
		'' === Mcp::clean_repo_path( null )
		&& '' === Mcp::clean_repo_path( 123 )
		&& '' === Mcp::clean_repo_path( true )
		&& '' === Mcp::clean_repo_path( [ 'README.md' ] )
		&& '' === Mcp::clean_repo_path( (object) [ 'path' => 'README.md' ] ),
		'clean_repo_path rejects non-string inputs (null, int, bool, array, object)'
	);
	$GLOBALS['gh_calls'] = [];
	$GLOBALS['gh_r2'] = function ( $method, $url, $args ) {
		if ( preg_match( '#/commits/feat/sub$#', $url ) ) { return [ 200, json_encode( [ 'sha' => '1111111111111111' ] ) ]; }
		if ( preg_match( '#/git/trees/feat/sub\?recursive=1$#', $url ) ) { return [ 200, json_encode( [ 'tree' => [] ] ) ]; }
		if ( preg_match( '#/compare/main\.\.\.feat/sub$#', $url ) ) { return [ 200, json_encode( [ 'status' => 'ahead', 'ahead_by' => 0, 'behind_by' => 0, 'commits' => [], 'files' => [] ] ) ]; }
		return null;
	};
	$r_ci   = $call( 'gh_ci', [ 'ref' => 'feat/sub' ] );
	$r_tree = $call( 'gh_tree', [ 'ref' => 'feat/sub' ] );
	$r_cmp  = $call( 'gh_compare', [ 'head' => 'feat/sub' ] );
	$called_urls = implode( ' ', array_column( $GLOBALS['gh_calls'], 1 ) );
	check(
		false === $r_ci['isError']
		&& false === $r_tree['isError']
		&& false === $r_cmp['isError']
		&& false === strpos( $called_urls, 'feat%2Fsub' )
		&& false !== strpos( $called_urls, '/commits/feat/sub' )
		&& false !== strpos( $called_urls, '/git/trees/feat/sub?recursive=1' )
		&& false !== strpos( $called_urls, '/compare/main...feat/sub' ),
		'slash-containing refs are encoded segment by segment (no %2F) in gh_ci, gh_tree, gh_compare'
	);
	$GLOBALS['gh_r2'] = null;

	$orig_hashes = $GLOBALS['aq_secrets']['MCP_NEON_TOKEN_HASHES'];
	$GLOBALS['aq_secrets']['MCP_NEON_TOKEN_HASHES'] = 'A:' . strtoupper( hash( 'sha256', $tok['A'] ) );
	check( 'A' === Mcp::letter_for( $tok['A'] ), 'uppercase SHA-256 hex in MCP_NEON_TOKEN_HASHES still authenticates' );
	$GLOBALS['aq_secrets']['MCP_NEON_TOKEN_HASHES'] = 'a:' . hash( 'sha256', $tok['A'] );
	check( '' === Mcp::letter_for( $tok['A'] ) && [] === Mcp::hashes(), 'lowercase Neon letter in MCP_NEON_TOKEN_HASHES is rejected' );
	$GLOBALS['aq_secrets']['MCP_NEON_TOKEN_HASHES'] = $orig_hashes;

	// ── #189: site_health Health::OK handling, Health::check_api() with real Rest::ROUTES, eager load ──
	\AQ\Health::$rows = [
		[ 'id' => 'api.handlers', 'group' => 'api', 'label' => 'Route handlers', 'status' => \AQ\Health::OK, 'detail' => 'all ok' ],
		[ 'id' => 'api.open_writes', 'group' => 'api', 'label' => 'Unauthenticated writes', 'status' => \AQ\Health::OK, 'detail' => '' ],
		[ 'id' => 'ops.cron', 'group' => 'ops', 'label' => 'Cron', 'status' => \AQ\Health::WARN, 'detail' => 'delayed' ],
		[ 'id' => 'data.schema', 'group' => 'data', 'label' => 'Schema', 'status' => \AQ\Health::FAIL, 'detail' => 'missing table' ],
	];
	$r = $call( 'site_health', [] );
	$j = json_decode( $r['content'][0]['text'], true );
	$bad_ids = array_column( $j['not_passing'] ?? [], 'id' );
	check(
		false === $r['isError']
		&& [ 'pass' => 2, 'warn' => 1, 'fail' => 1 ] === ( $j['counts'] ?? [] )
		&& [ 'ops.cron', 'data.schema' ] === $bad_ids,
		'site_health counts Health::OK ("ok") as pass and excludes passing rows from not_passing'
	);

	\AQ\Health::$rows = [
		[ 'id' => 'a', 'group' => 'api', 'label' => 'A', 'status' => \AQ\Health::OK, 'detail' => '' ],
		[ 'id' => 'b', 'group' => 'api', 'label' => 'B', 'status' => 'pass', 'detail' => '' ],
	];
	$r = $call( 'site_health', [] );
	$j = json_decode( $r['content'][0]['text'], true );
	check(
		false === $r['isError']
		&& [ 'pass' => 2, 'warn' => 0, 'fail' => 0 ] === ( $j['counts'] ?? [] )
		&& [] === ( $j['not_passing'] ?? null ),
		'site_health accepts both Health::OK ("ok") and legacy "pass" with empty not_passing'
	);

	// Real Health::check_api() against real Rest::ROUTES in a clean PHP subprocess (avoids stub class collisions)
	$plugin_dir = dirname( __DIR__ );
	$probe_code = <<<'PHP'
define( 'ABSPATH', $argv[1] );
define( 'AQ_DIR', $argv[1] );
define( 'AQ_VERSION', '9.9.9' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MONTH_IN_SECONDS', 2592000 );
define( 'YEAR_IN_SECONDS', 31536000 );
spl_autoload_register( function ( $class ) {
	if ( strpos( $class, 'AQ\\' ) !== 0 ) { return; }
	$file = AQ_DIR . '/src/' . str_replace( 'AQ\\', '', $class ) . '.php';
	if ( is_readable( $file ) ) { require_once $file; }
} );
$m = new ReflectionMethod( AQ\Health::class, 'check_api' );
$m->setAccessible( true );
$rows = $m->invoke( null );
echo json_encode( $rows );
PHP;
	$cmd = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $probe_code ) . ' -- ' . escapeshellarg( $plugin_dir );
	$probe_out = [];
	$probe_rc  = 1;
	exec( $cmd, $probe_out, $probe_rc );
	$api_rows = 0 === $probe_rc ? json_decode( implode( "\n", $probe_out ), true ) : null;
	$by_id    = [];
	if ( is_array( $api_rows ) ) {
		foreach ( $api_rows as $ar ) { $by_id[ $ar['id'] ?? '' ] = $ar; }
	}
	check(
		0 === $probe_rc
		&& 'ok' === ( $by_id['api.handlers']['status'] ?? '' )
		&& 'ok' === ( $by_id['api.tokens']['status'] ?? '' )
		&& 'ok' === ( $by_id['api.open_writes']['status'] ?? '' ),
		'Health::check_api() passes api.handlers, api.tokens, and api.open_writes (Mcp::rest_post exempt) with real Rest::ROUTES'
	);

	// Eager loader in aquest.php includes Mcp and AlumniSearch
	$bootstrap = (string) file_get_contents( $plugin_dir . '/aquest.php' );
	check(
		(bool) preg_match( "/foreach\s*\(\s*\[[^\]]*'Mcp'[^\]]*\]\s*as\s*\\\$aq_cls/", $bootstrap )
		&& (bool) preg_match( "/foreach\s*\(\s*\[[^\]]*'AlumniSearch'[^\]]*\]\s*as\s*\\\$aq_cls/", $bootstrap ),
		'aquest.php eager-load list includes Mcp and AlumniSearch'
	);

	// ── audit ──
	$log = implode( "\n", $GLOBALS['aq_wd_log'] );
	$leak = false;
	foreach ( $tok as $t ) { if ( false !== strpos( $log, $t ) ) { $leak = true; } }
	foreach ( [ 'ghsecret-value-123456789', 'titan-pass-987654' ] as $s ) { if ( false !== strpos( $log, $s ) ) { $leak = true; } }
	check( ! $leak, 'no token or secret in the audit log' );
	check( false !== strpos( $log, 'mcp neon=B neon_whoami ok' ) && false !== strpos( $log, 'mcp neon=- auth bad-token' ) && false !== strpos( $log, 'mcp neon=A rate limited' ), 'audit names the Neon, tool, and rate-limit events' );

	echo ( $fails ? "FAIL" : "OK" ) . " test-mcp: " . ( $n - $fails ) . "/$n passed\n";
	exit( $fails ? 1 : 0 );
}
