<?php
/**
 * Standalone unit-test harness for NeonActivity (src/NeonActivity.php, issue #320, #352).
 *
 * No WordPress, no database, no network: stubs only the minimal WP functions/classes
 * needed to test token estimation, hourly bucketing, fail-safe recording, per-Neon
 * aggregation (24h / 7d / 30d), idle detection, uniformity, secret hygiene, and
 * strict admin-only auth gating (401 signed-out, 403 non-admin, 403 token auth, 200 admin).
 *
 * Run: php wp-content/plugins/aquest/tools/test-neon-activity.php
 * Exit codes: 0 = pass, 1 = fail.
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' ); }

	$GLOBALS['aq_test_logged_in']  = false;
	$GLOBALS['aq_test_is_admin']   = false;
	$GLOBALS['aq_test_via_token']  = false;

	class WP_Error {
		public $code; public $message; public $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code = $code; $this->message = $message; $this->data = $data;
		}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
	class WP_REST_Response {
		public $data; public $status; public $headers = [];
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
	}
	function is_user_logged_in() { return (bool) $GLOBALS['aq_test_logged_in']; }
	function current_user_can( $cap ) { return 'manage_options' === $cap && (bool) $GLOBALS['aq_test_is_admin']; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
}

namespace AQ {
	final class Api {
		public static function via_token() { return (bool) $GLOBALS['aq_test_via_token']; }
	}
	require dirname( __DIR__ ) . '/src/NeonActivity.php';
}

namespace {
	use AQ\NeonActivity;

	$fails = 0;
	$n     = 0;
	$check = function ( $ok, $what ) use ( &$fails, &$n ) {
		$n++;
		if ( $ok ) {
			echo "PASS $what\n";
		} else {
			$fails++;
			echo "FAIL $what\n";
		}
	};

	// 1. Token estimation (ceil(bytes / 4))
	$check( 0 === NeonActivity::estimate_tokens( 0 ), 'estimate_tokens(0) === 0' );
	$check( 0 === NeonActivity::estimate_tokens( -12 ), 'estimate_tokens(negative) === 0' );
	$check( 1 === NeonActivity::estimate_tokens( 1 ), 'estimate_tokens(1) === 1' );
	$check( 1 === NeonActivity::estimate_tokens( 4 ), 'estimate_tokens(4) === 1' );
	$check( 2 === NeonActivity::estimate_tokens( 5 ), 'estimate_tokens(5) === 2' );
	$check( 250 === NeonActivity::estimate_tokens( 1000 ), 'estimate_tokens(1000) === 250' );

	// 2. Payload byte measurement
	$check( 0 === NeonActivity::payload_bytes( [] ), 'payload_bytes([]) === 0' );
	$check( 0 === NeonActivity::payload_bytes( '' ), 'payload_bytes("") === 0' );
	$check( 5 === NeonActivity::payload_bytes( 'hello' ), 'payload_bytes("hello") === 5' );
	$check( NeonActivity::payload_bytes( [ 'a' => '1234' ] ) === strlen( '{"a":"1234"}' ), 'payload_bytes(array) uses JSON byte length' );

	// 3. UTC hour bucketing
	$base_ts = 1797724800; // 2026-12-20T00:00:00Z
	$check( $base_ts === NeonActivity::hour_bucket( $base_ts ), 'hour_bucket exact hour unchanged' );
	$check( $base_ts === NeonActivity::hour_bucket( $base_ts + 3599 ), 'hour_bucket +3599s stays in same hour' );
	$check( $base_ts + 3600 === NeonActivity::hour_bucket( $base_ts + 3600 ), 'hour_bucket +3600s advances to next hour' );

	// 4. Fail-safe recording + secret hygiene (in-memory store)
	NeonActivity::$store = [];
	$now                 = $base_ts + 12 * 3600 + 1800; // 12:30:00Z
	NeonActivity::$now   = $now;

	$secret_sample = 'opaque-secret-payload-never-stored-xyz987';
	$ok_rec        = NeonActivity::record( 'b', 'gh_commit_files', true, [ 'branch' => 'feat', 'content' => $secret_sample ], '{"sha":"abc123"}', $now - 600 );
	$check( true === $ok_rec, 'record() accepts lowercase letter and returns true' );
	$check( true === NeonActivity::record( 'f', 'task_next', true, [ 'neon' => 'F' ], '{"task":null}', $now - 60 ), 'record() accepts Neon F' );
	$check( false === NeonActivity::record( '-', 'auth', false, [], '', $now ), 'record() ignores non-Neon letter "-"' );
	$check( false === NeonActivity::record( 'Z', 'ping', true, [], '', $now ), 'record() ignores invalid letter "Z"' );

	$serialized_store = json_encode( NeonActivity::$store );
	$check( false === strpos( $serialized_store, $secret_sample ), 'stored telemetry never contains raw argument values or secrets' );
	$check( false === strpos( $serialized_store, 'abc123' ), 'stored telemetry never contains raw response text' );

	// Record more calls across Neons & hours
	NeonActivity::record( 'B', 'gh_commit_files', false, [ 'x' => str_repeat( 'a', 400 ) ], '{"error":"boom"}', $now - 300 );
	NeonActivity::record( 'A', 'gh_get_file', true, [ 'path' => 'README.md' ], str_repeat( 'b', 800 ), $now - 7200 ); // 2h ago (idle > 60m)
	NeonActivity::record( 'C', 'review_submit', true, [ 'verdict' => 'APPROVE' ], '{"ok":true}', $now - 120 );
	NeonActivity::record( 'D', 'neon_send', true, [ 'body' => str_repeat( 'c', 200 ) ], '{"sent":true}', $now - 30 );
	NeonActivity::record( 'E', 'gh_ci', true, [ 'ref' => 'main' ], str_repeat( 'd', 1200 ), $now - 4500 ); // 75m ago (idle > 60m)

	// 5. Aggregation across 24h, 7d, 30d
	$agg24 = NeonActivity::aggregate( array_values( NeonActivity::$store ), '24h', $now );
	$check( '24h' === $agg24['range'] && 24 === $agg24['hours'] && 24 === count( $agg24['series'] ), '24h range produces 24 hourly buckets' );
	$check( [ 'A', 'B', 'C', 'D', 'E', 'F' ] === array_keys( $agg24['series'][0]['by_neon'] ), 'series by_neon has six letter keys A-F' );
	$agg7 = NeonActivity::aggregate( array_values( NeonActivity::$store ), '7d', $now );
	$check( '7d' === $agg7['range'] && 168 === $agg7['hours'] && 168 === count( $agg7['series'] ), '7d range produces 168 hourly buckets' );
	$agg30 = NeonActivity::aggregate( array_values( NeonActivity::$store ), '30d', $now );
	$check( '30d' === $agg30['range'] && 720 === $agg30['hours'] && 720 === count( $agg30['series'] ), '30d range produces 720 hourly buckets' );
	$agg_bad = NeonActivity::aggregate( array_values( NeonActivity::$store ), 'invalid', $now );
	$check( '24h' === $agg_bad['range'], 'invalid range falls back to 24h' );

	// Map neons by letter
	$by_l = [];
	foreach ( $agg24['neons'] as $card ) { $by_l[ $card['letter'] ] = $card; }
	$check( 6 === count( $by_l ), 'exactly 6 Neon summary cards (A-F)' );
	$check( 2 === $by_l['B']['calls'] && 1 === $by_l['B']['errors'] && 0.5 === $by_l['B']['error_rate'], 'Neon B tracks calls, errors, and 0.5 error rate' );
	$check( 1 === $by_l['F']['calls'] && false === $by_l['F']['idle'], 'Neon F tracks calls and is active within 60 min' );
	$check( false === $by_l['B']['idle'] && false === $by_l['C']['idle'] && false === $by_l['D']['idle'], 'Neons B, C, D active within 60 min are not idle' );
	$check( true === $by_l['A']['idle'] && true === $by_l['E']['idle'], 'Neons A (2h ago) and E (75m ago) are flagged idle (> 60 min)' );
	$check( [ 'A', 'E' ] === $agg24['health']['idle_neons'], 'health.idle_neons lists A and E' );
	$check( 'warn' === $agg24['health']['status'] && 4 === $agg24['health']['active_count'] && 6 === $agg24['health']['total_count'], 'health.status is warn with 4/6 active Neons' );
	$check( $agg24['health']['uniformity'] > 0 && $agg24['health']['uniformity'] <= 1.0, 'health.uniformity is in (0, 1]' );
	$check( 'gh_commit_files' === ( $by_l['B']['top_tools'][0]['tool'] ?? '' ), 'Neon B top_tools includes gh_commit_files' );
	$check( $agg24['totals']['calls'] === 7 && $agg24['totals']['errors'] === 1, 'totals aggregate calls and errors accurately across six Neons' );

	// Balance (Jain's fairness index) over six Neons: 6 equal = 1.0, 5 equal + 1 zero = 5/6
	$even_rows = [];
	foreach ( [ 'A', 'B', 'C', 'D', 'E', 'F' ] as $l ) {
		$even_rows[] = [ 'hour_ts' => NeonActivity::hour_bucket( $now ), 'neon' => $l, 'tool' => 'ping', 'calls' => 1, 'err_calls' => 0, 'input_tokens' => 100, 'output_tokens' => 100, 'last_ts' => $now - 10 ];
	}
	$even6 = NeonActivity::aggregate( $even_rows, '24h', $now );
	$check( 'ok' === $even6['health']['status'] && 6 === $even6['health']['active_count'] && 1.0 === $even6['health']['uniformity'], 'six evenly balanced active Neons yield ok status and 1.0 uniformity' );
	$five_only = NeonActivity::aggregate( array_slice( $even_rows, 0, 5 ), '24h', $now );
	$check( abs( $five_only['health']['uniformity'] - round( 5 / 6, 4 ) ) < 0.0002, 'five active Neons out of six yield 5/6 uniformity' );

	// Empty state
	$empty = NeonActivity::aggregate( [], '24h', $now );
	$check( 'idle' === $empty['health']['status'] && 0 === $empty['totals']['tokens'] && 0.0 === $empty['health']['uniformity'], 'empty state returns idle status, 0 tokens, 0 uniformity' );

	// 6. Strict admin-only auth gating (401 signed-out, 403 non-admin, 403 token auth, 200 admin)
	$GLOBALS['aq_test_logged_in'] = false;
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;
	$res_anon = NeonActivity::dashboard( [ 'range' => '24h' ] );
	$check( 401 === $res_anon->get_status(), 'signed-out request receives 401' );

	$GLOBALS['aq_test_logged_in'] = true;
	$GLOBALS['aq_test_is_admin']  = false;
	$res_member = NeonActivity::dashboard( [ 'range' => '24h' ] );
	$check( 403 === $res_member->get_status(), 'signed-in non-admin receives 403' );

	$GLOBALS['aq_test_logged_in'] = true;
	$GLOBALS['aq_test_is_admin']  = true;
	$GLOBALS['aq_test_via_token'] = true;
	$res_tok = NeonActivity::dashboard( [ 'range' => '24h' ] );
	$check( 403 === $res_tok->get_status(), 'token-authenticated admin receives 403 (cookie session only)' );

	$GLOBALS['aq_test_logged_in'] = true;
	$GLOBALS['aq_test_is_admin']  = true;
	$GLOBALS['aq_test_via_token'] = false;
	$res_admin = NeonActivity::dashboard( [ 'range' => '7d' ] );
	$check( 200 === $res_admin->get_status() && '7d' === ( $res_admin->get_data()['range'] ?? '' ), 'cookie-authenticated admin receives 200 with 7d payload' );

	// 7. Fail-safe DB path (NeonActivity::$store = null, stub $wpdb returning false or throwing)
	$saved_store         = NeonActivity::$store;
	NeonActivity::$store = null;

	$wpdb_false = new class {
		public $prefix     = 'wp_';
		public $suppressed = false;
		public $queries    = 0;
		public function suppress_errors( $suppress = true ) {
			$prev             = $this->suppressed;
			$this->suppressed = (bool) $suppress;
			return $prev;
		}
		public function prepare( $query, ...$args ) { return $query; }
		public function query( $sql ) {
			$this->queries++;
			return false;
		}
	};
	$GLOBALS['wpdb'] = $wpdb_false;
	$ok_db_false     = NeonActivity::record( 'B', 'gh_ci', true, [ 'ref' => 'main' ], '{"ok":true}', $now );
	$check( false === $ok_db_false && 1 === $wpdb_false->queries && false === $wpdb_false->suppressed, 'record() returns false cleanly and restores suppress_errors when $wpdb->query returns false' );

	$wpdb_throw = new class {
		public $prefix     = 'wp_';
		public $suppressed = false;
		public $queries    = 0;
		public function suppress_errors( $suppress = true ) {
			$prev             = $this->suppressed;
			$this->suppressed = (bool) $suppress;
			return $prev;
		}
		public function prepare( $query, ...$args ) { return $query; }
		public function query( $sql ) {
			$this->queries++;
			throw new \RuntimeException( 'Simulated DB failure' );
		}
	};
	$GLOBALS['wpdb'] = $wpdb_throw;
	$threw           = false;
	try {
		$ok_db_throw = NeonActivity::record( 'B', 'gh_ci', true, [ 'ref' => 'main' ], '{"ok":true}', $now );
	} catch ( \Throwable $e ) {
		$threw       = true;
		$ok_db_throw = true;
	}
	$check( ! $threw && false === $ok_db_throw && 1 === $wpdb_throw->queries && false === $wpdb_throw->suppressed, 'record() catches DB exceptions, returns false, and restores suppress_errors' );

	unset( $GLOBALS['wpdb'] );
	NeonActivity::$store = $saved_store;

	printf( "\n%s  %d/%d assertions\n", 0 === $fails ? 'PASS' : 'FAIL', $n - $fails, $n );
	exit( 0 === $fails ? 0 : 1 );
}
