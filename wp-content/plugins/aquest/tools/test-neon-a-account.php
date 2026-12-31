<?php
/**
 * Regression tests for issue #576: recognize replacement Neon A account from AQ Security
 * (NEON_GOOGLE_U1_EMAIL), reject the retired Neon A address as Neon A, keep Titan mailbox A/B
 * separated from the Neon Google account mapping, preserve actor/critic identity checks, and
 * keep Neons B through F unchanged.
 *
 * No WordPress, no database, no network.
 * Run: php wp-content/plugins/aquest/tools/test-neon-a-account.php
 */
namespace {
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
	if ( ! defined( 'AUTH_KEY' ) ) { define( 'AUTH_KEY', str_repeat( 'K', 64 ) ); }
	if ( ! defined( 'AUTH_SALT' ) ) { define( 'AUTH_SALT', str_repeat( 'S', 64 ) ); }
	if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', false ); }
	if ( ! defined( 'AQ_VERSION' ) ) { define( 'AQ_VERSION', '1.25.318' ); }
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

	$fixed_bf = [
		'B' => 'support@artaquest.org',
		'C' => 'arash.ashra@gmail.com',
		'D' => 'arash.asn94@gmail.com',
		'E' => 'artafather@gmail.com',
		'F' => 'arash.ashrafnejad@gmail.com',
	];

	// 1) Static maps keep B-F unchanged and do not hardcode Neon A
	$ok( Vault::NEON_EMAILS === $fixed_bf, 'Vault::NEON_EMAILS keeps B-F unchanged and omits hardcoded A' );
	$ok( Mcp::EMAILS === $fixed_bf, 'Mcp::EMAILS keeps B-F unchanged and omits hardcoded A' );
	$ok( ! array_key_exists( 'A', Vault::NEON_EMAILS ) && ! array_key_exists( 'A', Mcp::EMAILS ), 'no hardcoded A in Vault::NEON_EMAILS or Mcp::EMAILS' );

	// 2) Titan mailbox mapping is separated and preserves mailbox A (arash@artaquest.org) and B
	$ok(
		Mcp::TITAN_MAILBOXES === [ 'A' => 'arash@artaquest.org', 'B' => 'support@artaquest.org' ],
		'Mcp::TITAN_MAILBOXES preserves Titan mailbox A and B separately'
	);
	$GLOBALS['aq_secrets'] = [ 'NEON_GOOGLE_U1_EMAIL' => 'replacement-a@example.test' ];
	$ok( Mcp::titan_mailbox( 'A' ) === 'arash@artaquest.org', 'titan_mailbox(A) stays arash@artaquest.org when Neon A is replaced' );
	$ok( Mcp::titan_mailbox( 'B' ) === 'support@artaquest.org', 'titan_mailbox(B) stays support@artaquest.org' );
	$ok( Mcp::titan_mailbox( 'b' ) === 'support@artaquest.org' && Mcp::titan_mailbox( '' ) === 'arash@artaquest.org', 'titan_mailbox handles lowercase and default A' );

	// 3) Vault::neon_a_email() resolution and rejection rules
	$GLOBALS['aq_secrets'] = [ 'NEON_GOOGLE_U1_EMAIL' => '  Replacement.A@Example.Test  ' ];
	$ok( Vault::neon_a_email() === 'replacement.a@example.test', 'Vault::neon_a_email trims and lowercases NEON_GOOGLE_U1_EMAIL' );
	$ok( Mcp::neon_a_email() === 'replacement.a@example.test', 'Mcp::neon_a_email resolves the same replacement account' );
	$ok( Vault::neon_letter_for_email( 'Replacement.A@Example.Test' ) === 'A', 'Vault::neon_letter_for_email identifies replacement email as A' );
	$ok( Vault::neon_letter_for_email( 'arash@artaquest.org' ) === '', 'Vault::neon_letter_for_email never identifies retired arash@artaquest.org as A' );
	$ok( Vault::neon_letter_for_email( 'support@artaquest.org' ) === 'B', 'Vault::neon_letter_for_email keeps B unchanged' );

	foreach ( [
		'unset'          => [],
		'empty'          => [ 'NEON_GOOGLE_U1_EMAIL' => '   ' ],
		'invalid email'  => [ 'NEON_GOOGLE_U1_EMAIL' => 'not-an-email' ],
		'retired lower'  => [ 'NEON_GOOGLE_U1_EMAIL' => 'arash@artaquest.org' ],
		'retired mixed'  => [ 'NEON_GOOGLE_U1_EMAIL' => 'Arash@ArtaQuest.org' ],
		'collides B'     => [ 'NEON_GOOGLE_U1_EMAIL' => 'support@artaquest.org' ],
		'collides F'     => [ 'NEON_GOOGLE_U1_EMAIL' => 'Arash.Ashrafnejad@gmail.com' ],
	] as $case => $sec ) {
		$GLOBALS['aq_secrets'] = $sec;
		$ok( Vault::neon_a_email() === '' && Mcp::neon_a_email() === '', "neon_a_email rejects {$case}" );
		$ok( ! array_key_exists( 'A', Vault::neon_emails() ), "Vault::neon_emails omits A when {$case}" );
	}

	// 4) Vault::rest_neon pairs Neon A email (NEON_GOOGLE_U1_EMAIL) with NEON_GOOGLE_U1_PASSWORD
	$TOKEN = 'gho_' . str_repeat( 'Ab9', 12 );
	$GLOBALS['aq_gh'] = [
		'/user' => [ 200, [ 'login' => 'artafather' ] ],
		'/repos/ArtaQuest/artasite/collaborators/artafather/permission' => [ 200, [ 'permission' => 'admin' ] ],
	];
	$_SERVER['REMOTE_ADDR']        = '10.9.0.1';
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $TOKEN;
	Vault::$neon_audit_path        = '';

	$GLOBALS['aq_secrets'] = [
		'NEON_GOOGLE_U0_EMAIL' => 'support@artaquest.org',         'NEON_GOOGLE_U0_PASSWORD' => 'pw-B',
		'NEON_GOOGLE_U1_EMAIL' => 'NeonA.New@Example.Test',        'NEON_GOOGLE_U1_PASSWORD' => 'pw-A-new',
		'NEON_GOOGLE_U2_EMAIL' => 'artafather@gmail.com',          'NEON_GOOGLE_U2_PASSWORD' => 'pw-E',
		'NEON_GOOGLE_U3_EMAIL' => 'arash.ashra@gmail.com',         'NEON_GOOGLE_U3_PASSWORD' => 'pw-C',
		'NEON_GOOGLE_U4_EMAIL' => 'arash.asn94@gmail.com',         'NEON_GOOGLE_U4_PASSWORD' => 'pw-D',
		'NEON_GOOGLE_U5_EMAIL' => 'arash.ashrafnejad@gmail.com',   'NEON_GOOGLE_U5_PASSWORD' => 'pw-F',
	];
	$r = Vault::rest_neon( null );
	$d = $r->get_data();
	$ok(
		200 === $r->get_status()
		&& [ 'A', 'B', 'C', 'D', 'E', 'F' ] === array_keys( $d['neons'] ?? [] )
		&& 'neona.new@example.test' === ( $d['neons']['A']['email'] ?? '' )
		&& 'pw-A-new' === ( $d['neons']['A']['password'] ?? '' )
		&& 'support@artaquest.org' === ( $d['neons']['B']['email'] ?? '' )
		&& 'pw-B' === ( $d['neons']['B']['password'] ?? '' ),
		'rest_neon returns replacement Neon A paired with U1 password and preserves B-F'
	);

	// 4b) Retired Neon A email is never returned even when paired with a non-empty password
	$GLOBALS['aq_secrets'] = [
		'NEON_GOOGLE_U0_EMAIL' => 'support@artaquest.org', 'NEON_GOOGLE_U0_PASSWORD' => 'pw-B',
		'NEON_GOOGLE_U1_EMAIL' => 'arash@artaquest.org',   'NEON_GOOGLE_U1_PASSWORD' => 'pw-A-old',
	];
	$r = Vault::rest_neon( null );
	$d = $r->get_data();
	$ok(
		200 === $r->get_status() && [ 'B' ] === array_keys( $d['neons'] ?? [] ),
		'rest_neon skips retired arash@artaquest.org even with a non-empty password'
	);

	// 4c) Neon A stays paired strictly with U1 password (cannot borrow password from another slot)
	$GLOBALS['aq_secrets'] = [
		'NEON_GOOGLE_U0_EMAIL' => 'neona.new@example.test', 'NEON_GOOGLE_U0_PASSWORD' => 'wrong-slot-pw',
		'NEON_GOOGLE_U1_EMAIL' => 'neona.new@example.test', 'NEON_GOOGLE_U1_PASSWORD' => '',
		'NEON_GOOGLE_U2_EMAIL' => 'support@artaquest.org',  'NEON_GOOGLE_U2_PASSWORD' => 'pw-B',
	];
	$r = Vault::rest_neon( null );
	$d = $r->get_data();
	$ok(
		200 === $r->get_status() && [ 'B' ] === array_keys( $d['neons'] ?? [] ),
		'rest_neon refuses to pair Neon A with a password from another slot when U1 password is empty'
	);

	// 5) MCP neon_whoami and review_submit actor/critic checks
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
		'NEON_GOOGLE_U1_EMAIL'  => 'NeonA.New@Example.Test',
	];
	$wa = json_decode( $call( 'neon_whoami', [], 'A' )['content'][0]['text'] ?? '', true );
	$ok(
		'Neon A' === ( $wa['you'] ?? '' )
		&& 'neona.new@example.test' === ( $wa['account'] ?? '' )
		&& 'Neon A — neona.new@example.test' === ( $wa['team'][0] ?? '' )
		&& 6 === count( $wa['team'] ?? [] )
		&& false === strpos( json_encode( $wa ), 'arash@artaquest.org' ),
		'neon_whoami reports replacement Neon A account and never reports retired arash@artaquest.org'
	);

	// When NEON_GOOGLE_U1_EMAIL still holds the retired address, neon_whoami never reports it as Neon A
	$GLOBALS['aq_secrets']['NEON_GOOGLE_U1_EMAIL'] = 'arash@artaquest.org';
	$wa_ret = json_decode( $call( 'neon_whoami', [], 'A' )['content'][0]['text'] ?? '', true );
	$ok(
		'' === ( $wa_ret['account'] ?? null )
		&& 'Neon A — (unconfigured)' === ( $wa_ret['team'][0] ?? '' )
		&& false === strpos( json_encode( $wa_ret ), 'arash@artaquest.org' ),
		'neon_whoami reports unconfigured (never retired email) when NEON_GOOGLE_U1_EMAIL holds retired address'
	);

	// Actor/critic self-review checks with replacement Neon A email
	$GLOBALS['aq_secrets']['NEON_GOOGLE_U1_EMAIL'] = 'neona.new@example.test';
	Mcp::$http = function ( $method, $url, $args ) {
		if ( 'GET' === $method && preg_match( '#/pulls/101$#', $url ) ) {
			return [ 200, json_encode( [ 'number' => 101, 'state' => 'open', 'merged' => false, 'body' => "- **Actor:** neona.new@example.test\n- **Critic:** pending\n- **Critic verdict / score:** pending\n- **All MUSTs fixed:** no\n" ] ) ];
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
	$ok( $r_self_a['isError'] && false !== strpos( $r_self_a['content'][0]['text'], 'self-review' ), 'review_submit blocks Neon A self-review when Actor is replacement email' );

	$r_other_d = $call( 'review_submit', [ 'number' => 101, 'verdict' => 'APPROVE', 'score' => 9 ], 'D' );
	$ok( false === $r_other_d['isError'], 'review_submit allows Neon D to review Neon A PR' );

	$r_ret_a = $call( 'review_submit', [ 'number' => 102, 'verdict' => 'APPROVE', 'score' => 9 ], 'A' );
	$ok( false === $r_ret_a['isError'], 'review_submit does not identify retired arash@artaquest.org as Neon A' );

	$r_self_b = $call( 'review_submit', [ 'number' => 103, 'verdict' => 'APPROVE', 'score' => 9 ], 'B' );
	$ok( $r_self_b['isError'] && false !== strpos( $r_self_b['content'][0]['text'], 'self-review' ), 'review_submit still blocks Neon B self-review by email' );

	echo $fail ? "\n$fail assertion(s) FAILED\n" : "\nneon-a-account: all assertions passed\n";
	exit( $fail ? 1 : 0 );
}
