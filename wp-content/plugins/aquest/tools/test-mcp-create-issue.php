<?php
/**
 * Standalone tests for `gh_create_issue` (src/McpCreateIssue.php + Mcp.php wiring).
 *
 * No WordPress, no database, no network: stubs WP primitives and drives both
 * AQ\McpCreateIssue directly and AQ\Mcp::serve() against a scripted GitHub fake.
 *
 * Run: php wp-content/plugins/aquest/tools/test-mcp-create-issue.php
 */
namespace {
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
	if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', false ); }
	if ( ! defined( 'AQ_VERSION' ) ) { define( 'AQ_VERSION', '9.9.9' ); }
	$GLOBALS['aq_secrets'] = [];
	$GLOBALS['aq_wd_log']  = [];
	$GLOBALS['aq_is_ssl']  = true;
	$GLOBALS['aq_rl']      = [];
	$GLOBALS['aq_headers'] = [];
	$GLOBALS['aq_filters'] = [];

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
		public static function get( $name, $default = '' ) {
			return array_key_exists( $name, $GLOBALS['aq_secrets'] ) ? (string) $GLOBALS['aq_secrets'][ $name ] : $default;
		}
	}
	final class Watchdog {
		public static function note( $line ) { $GLOBALS['aq_wd_log'][] = (string) $line; }
	}
	final class Rest {
		public static function throttle( $bucket, $limit = 30, $window = 60 ) {
			$k = $bucket . '|' . ( $_SERVER['REMOTE_ADDR'] ?? '0' );
			$GLOBALS['aq_rl'][ $k ] = ( $GLOBALS['aq_rl'][ $k ] ?? 0 ) + 1;
			return $GLOBALS['aq_rl'][ $k ] > $limit;
		}
	}
	require dirname( __DIR__ ) . '/src/McpCreateIssue.php';
	require dirname( __DIR__ ) . '/src/Mcp.php';
}

namespace {
	use AQ\Mcp;
	use AQ\McpCreateIssue;

	$fails = 0;
	$n     = 0;
	function check( $ok, $what ) {
		global $fails, $n;
		$n++;
		if ( $ok ) { echo "PASS $what\n"; } else { $fails++; echo "FAIL $what\n"; }
	}

	$gh_secret = 'ghsecret-create-issue-987654321';
	$tok       = [];
	$pairs     = [];
	foreach ( [ 'A', 'B', 'C', 'D', 'E' ] as $l ) {
		$tok[ $l ] = 'tok-' . $l . '-' . str_repeat( strtolower( $l ), 40 );
		$pairs[]   = $l . ':' . hash( 'sha256', $tok[ $l ] );
	}
	$GLOBALS['aq_secrets'] = [
		'MCP_NEON_TOKEN_HASHES' => implode( ',', $pairs ),
		'GITHUB_MCP_TOKEN'      => $gh_secret,
	];
	$_SERVER['REMOTE_ADDR'] = '203.0.113.15';

	// ── 1. Tool spec ──
	$spec = McpCreateIssue::tool_spec();
	check( 'gh_create_issue' === $spec[0], 'tool_spec handler is gh_create_issue' );
	check( is_string( $spec[1] ) && '' !== $spec[1] && mb_strlen( $spec[1] ) <= 120, 'tool_spec description is non-empty and <= 120 chars' );
	check(
		'string' === ( $spec[2]['title']['type'] ?? '' )
		&& 'string' === ( $spec[2]['body']['type'] ?? '' )
		&& 'array' === ( $spec[2]['labels']['type'] ?? '' )
		&& 'string' === ( $spec[2]['labels']['items']['type'] ?? '' )
		&& [ 'title', 'body' ] === $spec[3],
		'tool_spec defines title, body, optional labels string[], and required [title, body]'
	);

	// ── 2. Label normalization ──
	check(
		[ 'neon-task', 'enhancement', 'neon:E' ] === McpCreateIssue::normalize_labels( [ '  neon-task ', '', '   ', 'enhancement', 'neon-task', 'neon:E', '  enhancement  ' ] ),
		'normalize_labels trims, drops empties, and deduplicates preserving order'
	);
	check( [] === McpCreateIssue::normalize_labels( [] ), 'normalize_labels handles empty array' );
	check( [] === McpCreateIssue::normalize_labels( [ '', '   ', "\t\n" ] ), 'normalize_labels drops whitespace-only entries' );
	check( [] === McpCreateIssue::normalize_labels( 'not-an-array' ), 'normalize_labels returns [] for non-array' );

	// ── 3. Direct handle(): validation before calling GitHub ──
	$direct_calls = [];
	$fake_gh = function ( $method, $path, $body = null ) use ( &$direct_calls ) {
		$direct_calls[] = [ $method, $path, $body ];
		return [ 201, [ 'number' => 401, 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/401', 'title' => $body['title'] ?? '', 'labels' => [], 'state' => 'open' ], '' ];
	};
	$fake_err = function ( $code, $j, $raw, $path = '' ) {
		$msg = 'GitHub HTTP ' . (int) $code . ': ' . (string) ( $j['message'] ?? $raw );
		if ( 403 === (int) $code && '/issues' === $path ) { $msg .= ' — GITHUB_MCP_TOKEN lacks Issues: write'; }
		return [ 'error' => $msg ];
	};

	$bad_cases = [
		'missing title'         => [ 'body' => 'Details' ],
		'empty title'           => [ 'title' => '', 'body' => 'Details' ],
		'whitespace title'      => [ 'title' => "  \t\n ", 'body' => 'Details' ],
		'non-string title'      => [ 'title' => 123, 'body' => 'Details' ],
		'missing body'          => [ 'title' => 'Fix bug' ],
		'empty body'            => [ 'title' => 'Fix bug', 'body' => '' ],
		'whitespace body'       => [ 'title' => 'Fix bug', 'body' => "   \n" ],
		'non-string body'       => [ 'title' => 'Fix bug', 'body' => [ 'x' ] ],
		'non-array labels'      => [ 'title' => 'Fix bug', 'body' => 'Details', 'labels' => 'neon-task' ],
		'assoc labels'          => [ 'title' => 'Fix bug', 'body' => 'Details', 'labels' => [ 'a' => 'b' ] ],
		'non-string label item' => [ 'title' => 'Fix bug', 'body' => 'Details', 'labels' => [ 'neon-task', 42 ] ],
	];
	foreach ( $bad_cases as $label => $args ) {
		$res = McpCreateIssue::handle( $args, $fake_gh, $fake_err );
		check( isset( $res['error'] ) && '' !== $res['error'], "handle() rejects $label" );
	}
	check( [] === $direct_calls, 'invalid arguments never invoke GitHub API' );

	// ── 4. Direct handle(): secret scanning before calling GitHub ──
	$fake_pat = 'ghp_' . str_repeat( 'a', 36 );
	$r1 = McpCreateIssue::handle( [ 'title' => 'Leak ' . $fake_pat, 'body' => 'ok' ], $fake_gh, $fake_err );
	$r2 = McpCreateIssue::handle( [ 'title' => 'ok', 'body' => 'Token ' . $gh_secret ], $fake_gh, $fake_err );
	$r3 = McpCreateIssue::handle( [ 'title' => 'ok', 'body' => 'ok', 'labels' => [ $fake_pat ] ], $fake_gh, $fake_err );
	check( isset( $r1['error'] ) && isset( $r2['error'] ) && isset( $r3['error'] ) && [] === $direct_calls, 'handle() blocks secret-shaped title, body, and labels before calling GitHub' );

	// ── 5. Direct handle(): success mapping (with and without labels) ──
	$gh_with_labels = function ( $method, $path, $body = null ) use ( &$direct_calls ) {
		$direct_calls[] = [ $method, $path, $body ];
		return [
			201,
			[
				'number'   => 512,
				'html_url' => 'https://github.com/ArtaQuest/artasite/issues/512',
				'title'    => $body['title'],
				'state'    => 'open',
				'labels'   => [
					[ 'id' => 1, 'name' => 'neon-task', 'color' => '0052cc' ],
					[ 'id' => 2, 'name' => 'neon:E', 'color' => '5319e7' ],
				],
				'user'     => [ 'login' => 'ArtaCEO' ],
			],
			'',
		];
	};
	$ok = McpCreateIssue::handle(
		[ 'title' => '  Add gh_create_issue  ', 'body' => "## Details\nWorks.", 'labels' => [ ' neon-task ', '', 'neon:E', 'neon-task' ] ],
		$gh_with_labels,
		$fake_err
	);
	check(
		1 === count( $direct_calls )
		&& 'POST' === $direct_calls[0][0]
		&& '/issues' === $direct_calls[0][1]
		&& 'Add gh_create_issue' === $direct_calls[0][2]['title']
		&& "## Details\nWorks." === $direct_calls[0][2]['body']
		&& [ 'neon-task', 'neon:E' ] === $direct_calls[0][2]['labels'],
		'handle() sends POST /issues with trimmed title, body, and normalized labels'
	);
	check(
		[
			'number'   => 512,
			'html_url' => 'https://github.com/ArtaQuest/artasite/issues/512',
			'title'    => 'Add gh_create_issue',
			'labels'   => [ 'neon-task', 'neon:E' ],
			'state'    => 'open',
		] === $ok,
		'handle() maps 201 response to compact number/html_url/title/labels/state'
	);

	$direct_calls = [];
	$ok_no_lbl = McpCreateIssue::handle(
		[ 'title' => 'Plain issue', 'body' => 'No labels', 'labels' => [ '  ', '' ] ],
		$fake_gh,
		$fake_err
	);
	check(
		1 === count( $direct_calls )
		&& ! array_key_exists( 'labels', $direct_calls[0][2] )
		&& [] === $ok_no_lbl['labels']
		&& 401 === $ok_no_lbl['number'],
		'handle() omits labels key when normalized labels are empty'
	);

	// ── 6. Direct handle(): GitHub API error handling ──
	$err_403 = McpCreateIssue::handle(
		[ 'title' => 'T', 'body' => 'B' ],
		function () { return [ 403, [ 'message' => 'Resource not accessible by personal access token' ], '' ]; },
		$fake_err
	);
	check(
		isset( $err_403['error'] )
		&& false !== strpos( $err_403['error'], 'GitHub HTTP 403' )
		&& false !== strpos( $err_403['error'], 'GITHUB_MCP_TOKEN lacks Issues: write' ),
		'handle() passes /issues path to gh_err so 403 includes Issues: write hint'
	);
	$err_422 = McpCreateIssue::handle(
		[ 'title' => 'T', 'body' => 'B' ],
		function () { return [ 422, [ 'message' => 'Validation Failed' ], '' ]; },
		$fake_err
	);
	check( isset( $err_422['error'] ) && false !== strpos( $err_422['error'], 'GitHub HTTP 422: Validation Failed' ), 'handle() surfaces 422 GitHub error cleanly' );
	$err_500 = McpCreateIssue::handle(
		[ 'title' => 'T', 'body' => 'B' ],
		function () { return [ 500, null, 'internal error' ]; },
		$fake_err
	);
	check( isset( $err_500['error'] ) && false !== strpos( $err_500['error'], 'GitHub HTTP 500' ), 'handle() handles non-JSON 500 response cleanly' );

	// ── 7. End-to-end MCP registration, auth, dispatch, and redaction ──
	$rpc = function ( $method, $params = [], $id = 1 ) {
		return json_encode( [ 'jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => $id ] );
	};

	$list_resp = Mcp::serve( $tok['A'], $rpc( 'tools/list' ) );
	$tools     = $list_resp->data['result']['tools'] ?? [];
	$found     = null;
	foreach ( $tools as $t ) {
		if ( 'gh_create_issue' === ( $t['name'] ?? '' ) ) { $found = $t; break; }
	}
	check(
		is_array( $found )
		&& mb_strlen( (string) ( $found['description'] ?? '' ) ) <= 120
		&& [ 'title', 'body' ] === ( $found['inputSchema']['required'] ?? [] )
		&& 'string' === ( $found['inputSchema']['properties']['title']['type'] ?? '' )
		&& 'string' === ( $found['inputSchema']['properties']['body']['type'] ?? '' )
		&& 'array' === ( $found['inputSchema']['properties']['labels']['type'] ?? '' ),
		'Mcp tools/list registers gh_create_issue with accurate schema and description'
	);

	// Missing required arg rejected at JSON-RPC protocol level (-32602)
	$missing_rpc = Mcp::serve( $tok['A'], $rpc( 'tools/call', [ 'name' => 'gh_create_issue', 'arguments' => [ 'title' => 'Only title' ] ] ) )->data;
	check( -32602 === ( $missing_rpc['error']['code'] ?? 0 ), 'Mcp tools/call rejects missing body with -32602' );

	// End-to-end call with Neon token (same tier as gh_create_pr / gh_comment)
	$http_calls = [];
	$http_mode  = 'ok';
	Mcp::$http = function ( $method, $url, $args ) use ( &$http_calls, &$http_mode, $gh_secret ) {
		$http_calls[] = [ $method, $url, $args ];
		if ( 'err_leak' === $http_mode ) {
			return [ 502, json_encode( [ 'message' => 'upstream echoed ' . $gh_secret ] ) ];
		}
		if ( 'err_403' === $http_mode ) {
			return [ 403, json_encode( [ 'message' => 'Forbidden' ] ) ];
		}
		$body = json_decode( (string) ( $args['body'] ?? '' ), true );
		return [
			201,
			json_encode( [
				'number'   => 777,
				'html_url' => 'https://github.com/ArtaQuest/artasite/issues/777',
				'title'    => $body['title'] ?? '',
				'state'    => 'open',
				'labels'   => array_map( function ( $l ) { return [ 'name' => $l ]; }, (array) ( $body['labels'] ?? [] ) ),
			] ),
		];
	};

	$e2e = Mcp::serve(
		$tok['A'],
		$rpc( 'tools/call', [
			'name'      => 'gh_create_issue',
			'arguments' => [
				'title'  => 'Critic follow-up',
				'body'   => 'Please fix X.',
				'labels' => [ ' neon-task ', 'neon:E', 'neon-task' ],
			],
		] )
	);
	$e2e_res  = $e2e->data['result'] ?? [];
	$e2e_text = (string) ( $e2e_res['content'][0]['text'] ?? '' );
	$e2e_json = json_decode( $e2e_text, true );
	check(
		200 === $e2e->status
		&& false === ( $e2e_res['isError'] ?? true )
		&& 1 === count( $http_calls )
		&& 'POST' === $http_calls[0][0]
		&& 'https://api.github.com/repos/ArtaQuest/artasite/issues' === $http_calls[0][1]
		&& 'Bearer ' . $gh_secret === ( $http_calls[0][2]['headers']['Authorization'] ?? '' )
		&& 777 === ( $e2e_json['number'] ?? 0 )
		&& 'https://github.com/ArtaQuest/artasite/issues/777' === ( $e2e_json['html_url'] ?? '' )
		&& 'Critic follow-up' === ( $e2e_json['title'] ?? '' )
		&& [ 'neon-task', 'neon:E' ] === ( $e2e_json['labels'] ?? null )
		&& 'open' === ( $e2e_json['state'] ?? '' ),
		'Mcp serve() executes gh_create_issue via GITHUB_MCP_TOKEN and returns compact JSON'
	);
	check( false === strpos( $e2e_text, $gh_secret ) && false === strpos( $e2e_text, 'Authorization' ), 'success response never echoes token or auth headers' );

	// Error redaction: even if upstream echoes the token, Mcp::result() scrubs it
	$http_mode = 'err_leak';
	$leak_resp = Mcp::serve(
		$tok['A'],
		$rpc( 'tools/call', [ 'name' => 'gh_create_issue', 'arguments' => [ 'title' => 'T', 'body' => 'B' ] ] )
	);
	$leak_text = (string) ( $leak_resp->data['result']['content'][0]['text'] ?? '' );
	check(
		true === ( $leak_resp->data['result']['isError'] ?? false )
		&& false === strpos( $leak_text, $gh_secret )
		&& false !== strpos( $leak_text, '[redacted]' ),
		'error response scrubs GITHUB_MCP_TOKEN before returning'
	);


	// MCP follow-up: full https:// links are passed through unchanged; defanged links are restored.
	$seen_payload = null;
	$mk_gh = function ( $method, $path, $body = null ) use ( &$seen_payload ) {
		$seen_payload = $body;
		return [ 201, [ 'number' => 77, 'html_url' => 'https://github.com/ArtaQuest/artasite/issues/77', 'title' => $body['title'], 'labels' => [], 'state' => 'open' ], '' ];
	};
	$noop_err = function ( $c, $j, $r, $p = '' ) { return [ 'error' => 'gh ' . $c ]; };
	$link_body = "Broken: https://artaquest.com/u/arta/ returns 404, see https://github.com/ArtaQuest/artasite/issues/523 and https://example.org/page.";
	$r_links = McpCreateIssue::handle( [ 'title' => 'Links https://artaquest.com/wishlist/', 'body' => $link_body ], $mk_gh, $noop_err );
	check( 77 === ( $r_links['number'] ?? 0 ), 'gh_create_issue accepts a body with full https:// links (artaquest.com, github.com, ordinary https)' );
	check( $link_body === ( $seen_payload['body'] ?? '' ), 'gh_create_issue forwards full https:// links unchanged' );
	check( 'Links https://artaquest.com/wishlist/' === ( $seen_payload['title'] ?? '' ), 'gh_create_issue forwards https:// links in the title unchanged' );
	$r_def = McpCreateIssue::handle( [ 'title' => 'T', 'body' => 'Broken hxxps://artaquest.com/u/arta/ and https[:]//github.com/ArtaQuest/artasite and http[://]example.org/x' ], $mk_gh, $noop_err );
	check( 'Broken https://artaquest.com/u/arta/ and https://github.com/ArtaQuest/artasite and http://example.org/x' === ( $seen_payload['body'] ?? '' ), 'gh_create_issue restores defanged hxxps://, https[:]// and http[://] links' );
	check( 'myhxxps://keep' === McpCreateIssue::restore_defanged_links( 'myhxxps://keep' ), 'defang restore only matches at a word boundary' );
	$r_sec = McpCreateIssue::handle( [ 'title' => 'T', 'body' => 'token ghp_' . str_repeat( 'a', 36 ) . ' https://artaquest.com/' ], $mk_gh, $noop_err );
	check( isset( $r_sec['error'] ) && false !== strpos( $r_sec['error'], 'GitHub token' ), 'gh_create_issue still refuses secrets even when links are present' );

	// 403 permission hint end-to-end
	$http_mode = 'err_403';
	$e403_resp = Mcp::serve(
		$tok['A'],
		$rpc( 'tools/call', [ 'name' => 'gh_create_issue', 'arguments' => [ 'title' => 'T', 'body' => 'B' ] ] )
	);
	$e403_text = (string) ( $e403_resp->data['result']['content'][0]['text'] ?? '' );
	check(
		true === ( $e403_resp->data['result']['isError'] ?? false )
		&& false !== strpos( $e403_text, 'GITHUB_MCP_TOKEN lacks Issues: write' ),
		'Mcp serve() surfaces 403 Issues: write permission hint for gh_create_issue'
	);

	echo ( $n - $fails ) . "/$n checks passed\n";
	exit( $fails ? 1 : 0 );
}
