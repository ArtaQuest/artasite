<?php
/**
 * Endpoint harness for the Neon Google logins route (Vault::rest_neon in src/Vault.php).
 *
 * No WordPress, no database, no network: WP primitives (WP_REST_Response, is_ssl, transients,
 * wp_remote_get) and the AQ\Secrets / AQ\Watchdog / AQ\Rest collaborators are stubbed, GitHub is a
 * scripted map, then src/Vault.php is required and the handler is driven under crafted $_SERVER
 * conditions.
 *
 * Covers: HTTPS, missing token (401), malformed token (403, no outbound call), GitHub rejecting the
 * token (403), allowlist reject (403), read-only collaborator (403), GitHub unreachable (503),
 * NEON_GITHUB_LOGINS override, unset secrets (404), success shape + email-based letter mapping +
 * Cache-Control: no-store, per-IP and overall rate limits (429), and that neither the token nor a
 * password ever reaches the audit log, an error body or a GitHub URL.
 *
 * Run: php wp-content/plugins/aquest/tools/test-secret-neon.php
 * Prints PASS/FAIL per assertion and exits non-zero on any failure.
 */
namespace {
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
	if ( ! defined( 'AUTH_KEY' ) )  { define( 'AUTH_KEY',  str_repeat( 'K', 64 ) ); }
	if ( ! defined( 'AUTH_SALT' ) ) { define( 'AUTH_SALT', str_repeat( 'S', 64 ) ); }
	if ( ! defined( 'WP_DEBUG' ) )  { define( 'WP_DEBUG', false ); }        // HTTPS enforced
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }

	$GLOBALS['aq_secrets']    = [];
	$GLOBALS['aq_transients'] = [];
	$GLOBALS['aq_wd_log']     = [];
	$GLOBALS['aq_is_ssl']     = true;
	$GLOBALS['aq_gh']         = [];   // path => [ http status, body array ] | 'error'
	$GLOBALS['aq_gh_calls']   = [];   // every outbound request: [ url, headers ]

	class WP_REST_Response {
		public $data; public $status; public $headers = [];
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		public function get_data() { return $this->data; }
		public function get_status() { return $this->status; }
		public function get_headers() { return $this->headers; }
	}
	class WP_Error {}

	function is_ssl() { return (bool) ( $GLOBALS['aq_is_ssl'] ?? false ); }
	function get_transient( $k ) { return $GLOBALS['aq_transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['aq_transients'][ $k ] = $v; return true; }
	function is_wp_error( $x ) { return $x instanceof WP_Error; }
	function wp_remote_get( $url, $args = [] ) {
		$GLOBALS['aq_gh_calls'][] = [ $url, $args['headers'] ?? [], (int) ( $args['timeout'] ?? 0 ) ];
		$path = (string) parse_url( $url, PHP_URL_PATH );
		$hit  = $GLOBALS['aq_gh'][ $path ] ?? [ 404, [ 'message' => 'Not Found' ] ];
		if ( $hit === 'error' ) { return new WP_Error(); }
		return [ 'code' => $hit[0], 'body' => json_encode( $hit[1] ) ];
	}
	function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
	function wp_remote_retrieve_body( $r ) { return $r['body']; }
}

namespace AQ {

	// Stand-in for the DB-backed option lock the global counter serialises on (Economy::acquire_lock).
	final class Economy {
		public static $held = false;
		public static $refuse = false;   // simulate a lock that cannot be taken
		public static $taken = 0;
		public static function acquire_lock( $name, $ttl = 30 ) {
			if ( self::$refuse || self::$held ) { return false; }
			self::$held = true; self::$taken++;
			return true;
		}
		public static function release_lock( $name ) { self::$held = false; }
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
		public static function throttle( $bucket, $limit = 30, $window = 60 ) {
			$id = $_SERVER['REMOTE_ADDR'] ?? '0';
			$w  = max( 1, (int) $window );
			$k  = 'aq_rl_' . md5( $bucket . '|' . $id . '|' . (int) floor( time() / $w ) );
			$n  = (int) get_transient( $k );
			if ( $n >= $limit ) { return true; }
			set_transient( $k, $n + 1, $w );
			return false;
		}
	}

	require __DIR__ . '/../src/SecretRegistry.php';
	require __DIR__ . '/../src/Vault.php';

	$fail = 0;
	$ok = function ( $cond, $label, $detail = '' ) use ( &$fail ) {
		if ( $cond ) { echo "PASS  $label\n"; return; }
		$fail++;
		echo "FAIL  $label" . ( $detail !== '' ? " — $detail" : '' ) . "\n";
	};

	$TOKEN = 'gho_' . str_repeat( 'Tq7', 12 );                    // shaped like a GitHub OAuth token
	$PW    = [ 'A' => 'pw-A-DO-NOT-LEAK-1', 'B' => 'pw-B-DO-NOT-LEAK-2', 'C' => 'pw-C-DO-NOT-LEAK-3', 'D' => 'pw-D-DO-NOT-LEAK-4', 'E' => 'pw-E-DO-NOT-LEAK-5', 'F' => 'pw-F-DO-NOT-LEAK-6' ];
	$VAULT = [   // vault slots deliberately NOT in letter order: the route must map by email
		'NEON_GOOGLE_U0_EMAIL' => 'support@artaquest.org',         'NEON_GOOGLE_U0_PASSWORD' => $PW['B'],
		'NEON_GOOGLE_U1_EMAIL' => 'NeonA.Replacement@Example.Test', 'NEON_GOOGLE_U1_PASSWORD' => $PW['A'],
		'NEON_GOOGLE_U2_EMAIL' => 'artafather@gmail.com',          'NEON_GOOGLE_U2_PASSWORD' => $PW['E'],
		'NEON_GOOGLE_U3_EMAIL' => 'arash.ashra@gmail.com',         'NEON_GOOGLE_U3_PASSWORD' => $PW['C'],
		'NEON_GOOGLE_U4_EMAIL' => 'arash.asn94@gmail.com',         'NEON_GOOGLE_U4_PASSWORD' => $PW['D'],
		'NEON_GOOGLE_U5_EMAIL' => 'Arash.Ashrafnejad@gmail.com',   'NEON_GOOGLE_U5_PASSWORD' => $PW['F'],
	];
	$REPO = '/repos/ArtaQuest/artasite/collaborators/artafather/permission';

	// Fresh request environment; every scenario gets its own IP so rate buckets don't bleed across tests.
	$reset = function ( $ip, $login = 'artafather', $permission = 'admin', $role = null ) use ( $VAULT, $REPO ) {
		foreach ( [ 'HTTP_X_AQ_ARTAMAIL', 'HTTP_AUTHORIZATION', 'HTTP_X_FORWARDED_PROTO' ] as $h ) { unset( $_SERVER[ $h ] ); }
		$_SERVER['REMOTE_ADDR'] = $ip;
		$GLOBALS['aq_is_ssl']   = true;
		$GLOBALS['aq_secrets']  = $VAULT;
		$GLOBALS['aq_gh']       = [
			'/user' => [ 200, [ 'login' => $login ] ],
			'/repos/ArtaQuest/artasite/collaborators/' . strtolower( $login ) . '/permission' => [ 200, [ 'permission' => $permission, 'role_name' => $role ?? $permission ] ],
		];
		$GLOBALS['aq_gh_calls'] = [];
	};
	$bearer = function ( $t ) { $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $t; };

	// The registry knows the new names.
	foreach ( [ 'NEON_GITHUB_LOGINS', 'NEON_GOOGLE_U0_EMAIL', 'NEON_GOOGLE_U4_PASSWORD', 'NEON_GOOGLE_U5_EMAIL', 'NEON_GOOGLE_U5_PASSWORD' ] as $k ) {
		$ok( array_key_exists( $k, SecretRegistry::KEYS ), "registry has $k" );
	}
	// No generic secret/{name} route: the only secret/* routes are titan and neon.
	preg_match_all( "/'GET',\\s+'(secret\\/[^']*)'/", (string) file_get_contents( __DIR__ . '/../src/Rest.php' ), $m );
	$ok( $m[1] === [ 'secret/titan', 'secret/neon' ], 'Rest::ROUTES has only secret/titan and secret/neon', json_encode( $m[1] ) );

	// 1) No token → 401, no GitHub call
	$reset( '10.1.0.1' );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 401 && ( $r->get_data()['error'] ?? '' ) === 'unauthorized', 'no token → 401', 'got ' . $r->get_status() );
	$ok( ( $r->get_headers()['Cache-Control'] ?? '' ) === 'no-store', 'no token → no-store' );
	$ok( count( $GLOBALS['aq_gh_calls'] ) === 0, 'no token → no GitHub call' );

	// 1b) Only Authorization: Bearer counts (the ArtaMail header is not an alternative way in)
	$reset( '10.1.0.2' );
	$_SERVER['HTTP_X_AQ_ARTAMAIL'] = $TOKEN;
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 401, 'X-AQ-ArtaMail header is not accepted → 401', 'got ' . $r->get_status() );

	// 2) Malformed token → 403 without calling GitHub
	$reset( '10.1.0.3' );
	$bearer( 'short' );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403 && count( $GLOBALS['aq_gh_calls'] ) === 0, 'malformed token → 403, no outbound call', 'got ' . $r->get_status() );

	// 3) GitHub rejects the token → 403
	$reset( '10.1.0.4' );
	$bearer( $TOKEN );
	$GLOBALS['aq_gh']['/user'] = [ 401, [ 'message' => 'Bad credentials' ] ];
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'GitHub 401 → 403', 'got ' . $r->get_status() );
	$ok( ! isset( $r->get_data()['neons'] ), 'GitHub 401 → no secrets in body' );

	// 3b) GitHub unreachable → 503
	$reset( '10.1.0.5' );
	$bearer( $TOKEN );
	$GLOBALS['aq_gh']['/user'] = 'error';
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 503, 'GitHub unreachable → 503', 'got ' . $r->get_status() );

	// 4) A valid GitHub user who is not on the allowlist → 403, repo permission never asked
	$reset( '10.1.0.6', 'someone-else', 'admin' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'login not on allowlist → 403', 'got ' . $r->get_status() );
	$ok( count( $GLOBALS['aq_gh_calls'] ) === 1, 'allowlist reject stops before the permission call', (string) count( $GLOBALS['aq_gh_calls'] ) );

	// 4b) On the allowlist but only read access → 403
	$reset( '10.1.0.7', 'artafather', 'read' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403 && ! isset( $r->get_data()['neons'] ), 'read-only collaborator → 403' );

	// 4c) Allowlisted but not a collaborator at all (permission call 404) → 403
	$reset( '10.1.0.8' );
	$bearer( $TOKEN );
	unset( $GLOBALS['aq_gh'][ $REPO ] );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'permission call fails → 403', 'got ' . $r->get_status() );

	// 4d) NEON_GITHUB_LOGINS overrides the default
	$reset( '10.1.0.9', 'helper-bot', 'write' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'helper-bot rejected by default allowlist' );
	$reset( '10.1.0.10', 'Helper-Bot', 'write' );
	$bearer( $TOKEN );
	$GLOBALS['aq_secrets']['NEON_GITHUB_LOGINS'] = 'artafather, helper-bot';
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200, 'NEON_GITHUB_LOGINS adds helper-bot (case-insensitive, write is enough) → 200', 'got ' . $r->get_status() );
	$reset( '10.1.0.11', 'artafather', 'admin' );
	$bearer( $TOKEN );
	$GLOBALS['aq_secrets']['NEON_GITHUB_LOGINS'] = 'helper-bot';
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'override replaces the default (artafather not listed → 403)', 'got ' . $r->get_status() );

	// 4e) Default allowlist is artafather and ArtaCEO (GitHub logins are case-insensitive)
	$reset( '10.1.1.1', 'ArtaCEO', 'write' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200 && isset( $r->get_data()['neons'] ), 'ArtaCEO allowed by default (write) → 200', 'got ' . $r->get_status() );
	$reset( '10.1.1.2', 'artaceo', 'admin' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200, 'artaceo (lowercase) allowed by default → 200', 'got ' . $r->get_status() );
	$reset( '10.1.1.3', 'ARTAFATHER', 'admin' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200, 'ARTAFATHER (uppercase) still allowed by default → 200', 'got ' . $r->get_status() );
	$reset( '10.1.1.4', 'artaceo-helper', 'admin' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403 && ! isset( $r->get_data()['neons'] ), 'unlisted login artaceo-helper refused by default → 403', 'got ' . $r->get_status() );
	$reset( '10.1.1.5', 'ArtaCEO', 'read' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'ArtaCEO with only read access → 403', 'got ' . $r->get_status() );
	$reset( '10.1.1.6', 'ArtaCEO', 'write' );
	$bearer( $TOKEN );
	$GLOBALS['aq_secrets']['NEON_GITHUB_LOGINS'] = 'artafather';
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'explicit NEON_GITHUB_LOGINS=artafather overrides the default (ArtaCEO → 403)', 'got ' . $r->get_status() );
	$reset( '10.1.1.7', 'ArtaCEO', 'write' );
	$bearer( $TOKEN );
	$GLOBALS['aq_secrets']['NEON_GITHUB_LOGINS'] = ' , ';
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200, 'blank NEON_GITHUB_LOGINS falls back to the default (ArtaCEO → 200)', 'got ' . $r->get_status() );

	// 5) Neon secrets unset → 404 after a valid auth
	$reset( '10.1.0.12' );
	$bearer( $TOKEN );
	$GLOBALS['aq_secrets'] = [];
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 404 && ( $r->get_data()['error'] ?? '' ) === 'not_found', 'secrets unset → 404', 'got ' . $r->get_status() );
	$ok( ( $r->get_headers()['Cache-Control'] ?? '' ) === 'no-store', '404 → no-store' );

	// 5b) An email we do not know, or a pair with an empty password, is skipped
	$reset( '10.1.0.13' );
	$bearer( $TOKEN );
	$GLOBALS['aq_secrets'] = [ 'NEON_GOOGLE_U0_EMAIL' => 'stranger@example.com', 'NEON_GOOGLE_U0_PASSWORD' => 'x', 'NEON_GOOGLE_U1_EMAIL' => 'arash@artaquest.org', 'NEON_GOOGLE_U1_PASSWORD' => '' ];
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 404, 'unknown email / empty password → nothing served → 404', 'got ' . $r->get_status() );

	// 6) Success: shape, email-based mapping, no-store, GitHub called with the token only in a header
	$reset( '10.1.0.14' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$d = $r->get_data();
	$ok( $r->get_status() === 200, 'good caller → 200', 'got ' . $r->get_status() );
	$ok( array_keys( $d['neons'] ?? [] ) === [ 'A', 'B', 'C', 'D', 'E', 'F' ], 'six letters A–F in order', json_encode( array_keys( $d['neons'] ?? [] ) ) );
	$good = true;
	foreach ( Vault::neon_emails() as $L => $email ) {
		$good = $good && ( $d['neons'][ $L ]['email'] ?? '' ) === $email && ( $d['neons'][ $L ]['password'] ?? '' ) === $PW[ $L ] && count( $d['neons'][ $L ] ) === 2;
	}
	$ok( $good, 'each letter carries its own email + password, mapped by email not by slot' );
	$ok( count( $d ) === 1, 'body has only the neons key' );
	$ok( ( $r->get_headers()['Cache-Control'] ?? '' ) === 'no-store', 'success → Cache-Control: no-store' );
	$calls = $GLOBALS['aq_gh_calls'];
	$ok( count( $calls ) === 2 && $calls[0][0] === 'https://api.github.com/user' && $calls[1][0] === 'https://api.github.com/repos/ArtaQuest/artasite/collaborators/artafather/permission', 'two GitHub calls: /user then the repo permission' );
	$urls = implode( ' ', array_column( $calls, 0 ) );
	$ok( strpos( $urls, $TOKEN ) === false, 'token never appears in a GitHub URL' );
	$ok( ( $calls[0][1]['Authorization'] ?? '' ) === 'Bearer ' . $TOKEN && $calls[0][2] > 0 && $calls[0][2] <= 10, 'token goes in the Authorization header, with a short timeout' );

	// 6b) Partial vault → only what is stored (also verifies Neon F in slot U5 alone)
	$reset( '10.1.0.15' );
	$bearer( $TOKEN );
	$GLOBALS['aq_secrets'] = array_intersect_key( $VAULT, array_flip( [ 'NEON_GOOGLE_U3_EMAIL', 'NEON_GOOGLE_U3_PASSWORD', 'NEON_GOOGLE_U5_EMAIL', 'NEON_GOOGLE_U5_PASSWORD' ] ) );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200 && array_keys( $r->get_data()['neons'] ) === [ 'C', 'F' ], 'partial vault → just the letters stored (C and F)' );

	// 7) HTTPS enforcement
	$reset( '10.1.0.16' );
	$GLOBALS['aq_is_ssl'] = false;
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403 && ( $r->get_data()['error'] ?? '' ) === 'https_required' && count( $GLOBALS['aq_gh_calls'] ) === 0, 'plain HTTP → 403 https_required, no outbound call' );
	$reset( '10.1.0.17' );
	$GLOBALS['aq_is_ssl'] = false;
	$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200, 'X-Forwarded-Proto https → 200', 'got ' . $r->get_status() );

	// 8) Per-IP rate limit: 5 per hour, the 6th is 429
	$GLOBALS['aq_transients'] = [];
	$reset( '10.1.0.20' );
	$bearer( $TOKEN );
	$codes = [];
	for ( $i = 0; $i < 6; $i++ ) { $codes[] = Vault::rest_neon( null )->get_status(); }
	$ok( array_slice( $codes, 0, 5 ) === [ 200, 200, 200, 200, 200 ] && $codes[5] === 429, 'per-IP limit: 5 ok then 429', implode( ',', $codes ) );

	// 8b) Overall limit: 20 per hour across IPs, the 21st is 429 even from a fresh IP
	$GLOBALS['aq_transients'] = [];
	$codes = [];
	for ( $i = 0; $i < 21; $i++ ) {
		$reset( '10.2.0.' . $i );
		$bearer( $TOKEN );
		$codes[] = Vault::rest_neon( null )->get_status();
	}
	$ok( count( array_filter( array_slice( $codes, 0, 20 ), fn( $c ) => $c === 200 ) ) === 20 && $codes[20] === 429, 'overall limit: 20 ok then 429', implode( ',', $codes ) );
	$ok( ! Economy::$held, 'global counter lock is released after use' );

	// 8c) Requests with no token or a malformed token do NOT spend the overall budget
	$GLOBALS['aq_transients'] = [];
	for ( $i = 0; $i < 30; $i++ ) {
		$reset( '10.3.0.' . $i );
		Vault::rest_neon( null );                       // no token -> 401
		$reset( '10.4.0.' . $i );
		$bearer( 'short' );
		Vault::rest_neon( null );                       // malformed -> 403
	}
	$gk = 'aq_neon_g_' . (int) floor( time() / HOUR_IN_SECONDS );
	$ok( ! isset( $GLOBALS['aq_transients'][ $gk ] ), 'token-less and malformed requests take no overall slot' );
	$reset( '10.5.0.1' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200, 'owner still served after a flood of token-less requests', 'got ' . $r->get_status() );
	$ok( (int) $GLOBALS['aq_transients'][ $gk ] === 1, 'a shape-valid token takes exactly one overall slot' );

	// 8d) The overall slot is taken under the lock; a lock that cannot be had fails closed (429), no GitHub call
	Economy::$refuse = true;
	$reset( '10.5.0.2' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 429 && count( $GLOBALS['aq_gh_calls'] ) === 0, 'global lock unavailable -> 429, no outbound call', 'got ' . $r->get_status() );
	Economy::$refuse = false;

	// 8e) Per-IP limit still comes first: the 6th call from one IP is 429 even without a token
	$GLOBALS['aq_transients'] = [];
	$reset( '10.5.0.3' );
	$codes = [];
	for ( $i = 0; $i < 6; $i++ ) { $codes[] = Vault::rest_neon( null )->get_status(); }
	$ok( array_slice( $codes, 0, 5 ) === [ 401, 401, 401, 401, 401 ] && $codes[5] === 429, 'per-IP limit applies to token-less calls too', implode( ',', $codes ) );

	// 8f) Case-insensitive Bearer scheme
	$GLOBALS['aq_transients'] = [];
	foreach ( [ 'bearer', 'BEARER', 'BeArEr' ] as $n => $scheme ) {
		$reset( '10.6.0.' . $n );
		$_SERVER['HTTP_AUTHORIZATION'] = $scheme . ' ' . $TOKEN;
		$r = Vault::rest_neon( null );
		$ok( $r->get_status() === 200, "scheme '$scheme' accepted", 'got ' . $r->get_status() );
	}

	// 8g) Permission is decided on the permission field only: a role_name alone never grants, maintain shows as write
	$reset( '10.7.0.1', 'artafather', 'read', 'admin' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'permission=read with role_name=admin -> 403', 'got ' . $r->get_status() );
	$reset( '10.7.0.2', 'artafather', 'read', 'maintain' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'permission=read with role_name=maintain -> 403', 'got ' . $r->get_status() );
	$reset( '10.7.0.3', 'artafather', 'none', 'write' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'a custom role named write without permission -> 403', 'got ' . $r->get_status() );
	$reset( '10.7.0.4', 'artafather', 'write', 'maintain' );
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 200, 'permission=write (maintain) -> 200', 'got ' . $r->get_status() );
	$reset( '10.7.0.5', 'artafather', 'admin', 'admin' );
	$GLOBALS['aq_gh'][ $REPO ] = [ 200, [ 'role_name' => 'admin' ] ];
	$bearer( $TOKEN );
	$r = Vault::rest_neon( null );
	$ok( $r->get_status() === 403, 'missing permission field -> 403', 'got ' . $r->get_status() );

	// 9) Audit: every attempt is logged with result + ip + github login; nothing secret ever is
	$log = implode( "\n", $GLOBALS['aq_wd_log'] );
	$ok( strpos( $log, $TOKEN ) === false, 'token never written to the audit log' );
	$leak = false;
	foreach ( $PW as $p ) { if ( strpos( $log, $p ) !== false ) { $leak = true; } }
	$ok( ! $leak, 'no password ever written to the audit log' );
	$ok( strpos( $log, 'secret/neon ok n=6 ip=10.2.0.0 github=artafather' ) !== false, 'success is audited with ip + github login' );
	$ok( strpos( $log, 'fail:no-token' ) !== false && strpos( $log, 'fail:rate' ) !== false, 'failures are audited too' );

	// F1 & F2: WP_DEBUG=true still enforces HTTPS (403 https_required), and durable audit log records
	// attempts without leaking tokens or passwords, rotates keeping .php, and never breaks the route.
	( function () use ( &$fail ) {
		$vault   = dirname( __DIR__ ) . '/src/Vault.php';
		$tmp     = sys_get_temp_dir() . '/aq-neon-s1-' . getmypid();
		@mkdir( $tmp, 0700, true );
		$audit   = $tmp . '/aq-neon-audit.log.php';
		$rot     = $tmp . '/aq-neon-rot.log.php';
		$rot_bak = $tmp . '/aq-neon-rot.log.1.php';
		$runner  = $tmp . '/run.php';
		$cleanup = function () use ( $audit, $rot, $rot_bak, $runner, $tmp ) {
			@unlink( $audit );
			@unlink( substr( $audit, 0, -4 ) . '.1.php' );
			@unlink( $rot );
			@unlink( $rot_bak );
			@unlink( $rot . '.1' );
			@unlink( $runner );
			@rmdir( $tmp );
		};
		register_shutdown_function( $cleanup );

		$script = <<<'PHP'
<?php
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'WP_DEBUG', true );
	define( 'HOUR_IN_SECONDS', 3600 );
	$GLOBALS['aq_s1_ssl'] = false;
	function is_ssl() { return $GLOBALS['aq_s1_ssl']; }
	function is_wp_error( $v ) { return false; }
	function wp_remote_get( $url, $args = [] ) {
		if ( strpos( $url, '/user' ) !== false ) {
			return [ 'code' => 200, 'body' => json_encode( [ 'login' => 'artafather' ] ) ];
		}
		if ( strpos( $url, '/permission' ) !== false ) {
			return [ 'code' => 200, 'body' => json_encode( [ 'permission' => 'write' ] ) ];
		}
		return [ 'code' => 404, 'body' => '{}' ];
	}
	function wp_remote_retrieve_response_code( $res ) { return $res['code']; }
	function wp_remote_retrieve_body( $res ) { return $res['body']; }
	function get_transient( $k ) { return false; }
	function set_transient( $k, $v, $t ) { return true; }
	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = [];
		public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
	}
}
namespace AQ {
	class Watchdog { public static $notes = []; public static function note( $m ) { self::$notes[] = $m; } }
	class Rest { public static function throttle( $k, $l, $w ) { return false; } }
	class Economy {
		public static function acquire_lock( $k, $t ) { return true; }
		public static function release_lock( $k ) { return true; }
	}
	class Secrets {
		public static function get( $k ) {
			$map = [
				'NEON_GITHUB_LOGINS'      => 'artafather',
				'NEON_GOOGLE_U1_EMAIL'    => 'neon-a-test@example.test',
				'NEON_GOOGLE_U1_PASSWORD' => 'fake-neon-pass-never-log',
			];
			return $map[ $k ] ?? '';
		}
	}
	require_once $_SERVER['argv'][1];
	Vault::$neon_audit_path = $_SERVER['argv'][2];

	// 1) Plain HTTP with WP_DEBUG=true must still return 403 https_required (F1)
	$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
	unset( $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_AUTHORIZATION'] );
	$r1 = Vault::rest_neon( null );

	// 2) HTTPS without token -> 401 fail:no-token (F2)
	$GLOBALS['aq_s1_ssl'] = true;
	$r2 = Vault::rest_neon( null );

	// 3) HTTPS with valid token -> 200 ok n=1 (F2)
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer fake_token_never_log_0123456789';
	$r3 = Vault::rest_neon( null );

	// 4) Unwritable audit path must not break the route (F2)
	Vault::$neon_audit_path = $_SERVER['argv'][2] . '.missing-dir/audit.log.php';
	$r4 = Vault::rest_neon( null );

	// 5) Rotation at NEON_AUDIT_MAX_BYTES keeps .php ending and PHP exit guard on both files (F2)
	Vault::$neon_audit_path = $_SERVER['argv'][3];
	file_put_contents( Vault::$neon_audit_path, "<?php exit; ?>\n" . str_repeat( 'x', Vault::NEON_AUDIT_MAX_BYTES ) . "\n" );
	$r5 = Vault::rest_neon( null );

	// 6) Failed rotation (target exists as a directory) must not deadlock and falls back to appending (F2)
	$rf = $_SERVER['argv'][3] . '.norot.php';
	@mkdir( $_SERVER['argv'][3] . '.norot.1.php' );
	file_put_contents( $rf, "<?php exit; ?>\n" . str_repeat( 'x', Vault::NEON_AUDIT_MAX_BYTES ) . "\n" );
	Vault::$neon_audit_path = $rf;
	Vault::rest_neon( null );
	Vault::$neon_audit_path = $_SERVER['argv'][3];

	echo json_encode( [
		'r1' => [ 'status' => $r1->status, 'data' => $r1->data, 'cc' => $r1->headers['Cache-Control'] ?? '' ],
		'r2' => [ 'status' => $r2->status ],
		'r3' => [ 'status' => $r3->status, 'has_a' => isset( $r3->data['neons']['A'] ) ],
		'r4' => [ 'status' => $r4->status, 'has_a' => isset( $r4->data['neons']['A'] ) ],
		'r5' => [ 'status' => $r5->status, 'has_a' => isset( $r5->data['neons']['A'] ) ],
	] );
}
PHP;
		file_put_contents( $runner, $script );
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $runner ) . ' ' . escapeshellarg( $vault ) . ' ' . escapeshellarg( $audit ) . ' ' . escapeshellarg( $rot );
		$out = [];
		$rc  = 0;
		exec( $cmd, $out, $rc );
		$res     = json_decode( implode( "\n", $out ), true );
		$log     = is_file( $audit ) ? (string) file_get_contents( $audit ) : '';
		$rot_new = is_file( $rot ) ? (string) file_get_contents( $rot ) : '';
		$rot_old = is_file( $rot_bak ) ? (string) file_get_contents( $rot_bak ) : '';

		$checks = [
			'F1: WP_DEBUG=true plain HTTP -> 403 https_required'          => $rc === 0 && is_array( $res ) && ( $res['r1']['status'] ?? 0 ) === 403 && ( $res['r1']['data']['error'] ?? '' ) === 'https_required' && ( $res['r1']['cc'] ?? '' ) === 'no-store',
			'F2: durable audit starts with PHP exit guard'                => strpos( $log, "<?php exit; ?>\n" ) === 0,
			'F2: durable audit records fail:insecure with ip/-'           => (bool) preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00 secret\/neon fail:insecure ip=198\.51\.100\.7 github=-$/m', $log ),
			'F2: durable audit records fail:no-token'                     => strpos( $log, 'secret/neon fail:no-token ip=198.51.100.7 github=-' ) !== false,
			'F2: durable audit records ok n=1 with github login'          => strpos( $log, 'secret/neon ok n=1 ip=198.51.100.7 github=artafather' ) !== false,
			'F2: durable audit never contains token or password'          => strpos( $log, 'fake_token_never_log_0123456789' ) === false && strpos( $log, 'fake-neon-pass-never-log' ) === false,
			'F2: unwritable audit path does not break route'              => ( $res['r4']['status'] ?? 0 ) === 200 && ! empty( $res['r4']['has_a'] ),
			'F2: rotation creates .1.php (not .php.1) with PHP exit guard' => ( $res['r5']['status'] ?? 0 ) === 200 && is_file( $rot_bak ) && ! is_file( $rot . '.1' ) && strpos( $rot_old, "<?php exit; ?>\n" ) === 0 && strlen( $rot_old ) >= Vault::NEON_AUDIT_MAX_BYTES,
			'F2: rotation creates fresh active file with PHP exit guard'   => strpos( $rot_new, "<?php exit; ?>\n" ) === 0 && strlen( $rot_new ) < Vault::NEON_AUDIT_MAX_BYTES && strpos( $rot_new, 'secret/neon ok n=1 ip=198.51.100.7 github=artafather' ) !== false,
			'F2: failed rotation does not deadlock and appends to active file' => ( static function ( $f, $d ) {
				$raw = is_file( $f ) ? (string) @file_get_contents( $f ) : '';
				$ok  = is_dir( $d ) && strlen( $raw ) > Vault::NEON_AUDIT_MAX_BYTES + 16 && strpos( $raw, 'secret/neon ' ) !== false;
				@unlink( $f );
				@rmdir( $d );
				return $ok;
			} )( $rot . '.norot.php', $rot . '.norot.1.php' ),
		];
		foreach ( $checks as $label => $passed ) {
			echo ( $passed ? 'PASS' : 'FAIL' ) . ': ' . $label . "\n";
			if ( ! $passed ) { $fail++; }
		}
		$cleanup();
	} )();

	echo $fail ? "\n$fail assertion(s) FAILED\n" : "\nAll assertions passed\n";
	exit( $fail ? 1 : 0 );
}
