<?php
/**
 * Standalone SQLite integration & unit test suite for AQ\ExternalRevenue (#356).
 *
 * Exercises:
 *   1. Tier-ladder creator splits (Quester 0%, Creator 50%, Expert 70%, Pioneer 90%, Legend 100%).
 *   2. Gold/FX net-revenue -> ArtaCoins conversion with strict floor rounding (no invented rates).
 *   3. Idempotency per (kind, item_id, period, platform): duplicate imports credit once.
 *   4. Attribution via #354 distribution log (`aq_autopublish_jobs`), #353 outbox fallback
 *      (`aq_autopublish_outbox`), studio table fallback (`aq_tracks`), and mismatch refusals.
 *   5. Economy invariants: `Economy::verify_reserve()`, `Economy::verify_projections()`,
 *      and ledger-to-balance reconciliation.
 *   6. REST endpoints & auth: admin-only cookie-session enforcement (non-admin and API token
 *      refused with 403), CSV/JSON/manual import, whole-number float `*_cents`, admin list,
 *      and creator self-read (`/external-revenue/mine`) with `kind` + `item_id` filters.
 *   7. `table_exists()` allowlist + placeholder-prepared SQL (never triggers zero-placeholder prepare).
 *   8. `aquest.php` eager-load/version sync and `Rest.php` route wiring.
 *
 * Run: php wp-content/plugins/aquest/tools/test-external-revenue.php
 * Exit codes: 0 = pass, 1 = fail, 2 = skip (missing pdo_sqlite).
 */

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}
	if ( ! extension_loaded( 'pdo_sqlite' ) ) {
		echo "SKIP  pdo_sqlite extension not available\n";
		exit( 2 );
	}
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' ); }
	if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }

	$GLOBALS['aq_test_options']    = [];
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 0;
	$GLOBALS['aq_test_is_admin']   = false;
	$GLOBALS['aq_test_via_token']  = false;
	$GLOBALS['aq_prepare_zero']    = 0;

	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['aq_test_options'] ) ? $GLOBALS['aq_test_options'][ $k ] : $d;
	}
	function update_option( $k, $v, $auto = null ) {
		$GLOBALS['aq_test_options'][ $k ] = $v;
		return true;
	}
	function get_transient( $k ) {
		return array_key_exists( $k, $GLOBALS['aq_test_transients'] ) ? $GLOBALS['aq_test_transients'][ $k ] : false;
	}
	function set_transient( $k, $v, $ttl = 0 ) {
		$GLOBALS['aq_test_transients'][ $k ] = $v;
		return true;
	}
	function wp_using_ext_object_cache() { return false; }
	function get_current_user_id() { return (int) $GLOBALS['aq_test_uid']; }
	function current_user_can( $cap ) {
		return $cap === 'manage_options' ? (bool) $GLOBALS['aq_test_is_admin'] : false;
	}
	function user_can( $uid, $cap ) { return false; }

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = [];
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}
		public function get_data() { return $this->data; }
		public function get_status() { return $this->status; }
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
	}

	class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
	function is_wp_error( $v ) { return $v instanceof WP_Error; }

	/** Convert MySQL CREATE TABLE DDL to SQLite DDL while preserving UNIQUE keys. */
	function dbDelta( $sql ) {
		global $wpdb;
		$s = (string) $sql;
		$s = preg_replace( '/\bBIGINT\s+UNSIGNED\s+NOT\s+NULL\s+AUTO_INCREMENT\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $s );
		$s = preg_replace( '/\b(?:BIGINT|INT|SMALLINT|TINYINT)\b(?:\s*\(\d+\))?(?:\s+UNSIGNED)?/i', 'INTEGER', $s );
		$s = preg_replace( '/\bDECIMAL\s*\(\d+\s*,\s*\d+\)/i', 'REAL', $s );
		$s = preg_replace( '/\bCHAR\s*\(\d+\)/i', 'TEXT', $s );
		$s = preg_replace( '/\bVARCHAR\s*\(\d+\)/i', 'TEXT', $s );
		$s = preg_replace( '/,\s*PRIMARY\s+KEY\s+\([^)]+\)/i', '', $s );
		$s = preg_replace( '/,\s*UNIQUE\s+KEY\s+[a-zA-Z0-9_]+\s*(\([^)]+\))/i', ', UNIQUE $1', $s );
		$s = preg_replace( '/,\s*KEY\s+[a-zA-Z0-9_]+\s*\([^)]+\)/i', '', $s );
		$wpdb->query( $s );
		return [];
	}

	final class T_ExtRev_Req {
		private $params;
		public function __construct( array $params = [] ) { $this->params = $params; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
	}

	final class T_ExtRev_Wpdb {
		public $prefix     = 'wp_';
		public $options    = 'wp_options';
		public $insert_id  = 0;
		public $last_error = '';
		private $pdo;
		private $suppress = false;
		public function __construct( \PDO $pdo ) { $this->pdo = $pdo; }
		public function get_charset_collate() { return ''; }
		public function suppress_errors( $s = true ) {
			$prev           = $this->suppress;
			$this->suppress = (bool) $s;
			return $prev;
		}
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			if ( ! preg_match( '/%[dsf]/', (string) $sql ) ) {
				$GLOBALS['aq_prepare_zero']++;
			}
			$i   = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				if ( '%d' === $m[0] ) { return (string) (int) $v; }
				if ( '%f' === $m[0] ) { return (string) (float) $v; }
				return $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) {
			$this->last_error = '';
			try {
				return $this->pdo->exec( $sql );
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) { return false; }
				throw $e;
			}
		}
		public function insert( $table, array $data ) {
			$this->last_error = '';
			$cols = array_keys( $data );
			$vals = [];
			foreach ( $data as $v ) {
				if ( is_int( $v ) || is_float( $v ) ) {
					$vals[] = (string) $v;
				} elseif ( $v === null ) {
					$vals[] = 'NULL';
				} else {
					$vals[] = $this->pdo->quote( (string) $v );
				}
			}
			$sql = 'INSERT INTO ' . $table . ' (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')';
			try {
				$this->pdo->exec( $sql );
				$this->insert_id = (int) $this->pdo->lastInsertId();
				return 1;
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) { return false; }
				throw $e;
			}
		}
		public function update( $table, array $data, array $where ) {
			$sets = [];
			foreach ( $data as $k => $v ) {
				$sets[] = $k . ' = ' . ( is_int( $v ) || is_float( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$conds = [];
			foreach ( $where as $k => $v ) {
				$conds[] = $k . ' = ' . ( is_int( $v ) || is_float( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			return $this->query( 'UPDATE ' . $table . ' SET ' . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $conds ) );
		}
		public function get_var( $sql ) {
			$this->last_error = '';
			try {
				$stmt = $this->pdo->query( $sql );
				if ( ! $stmt ) { return null; }
				$v = $stmt->fetchColumn();
				return $v === false ? null : $v;
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) { return false; }
				throw $e;
			}
		}
		public function get_row( $sql, $output = ARRAY_A ) {
			$this->last_error = '';
			try {
				$stmt = $this->pdo->query( $sql );
				if ( ! $stmt ) { return null; }
				$r = $stmt->fetch( \PDO::FETCH_ASSOC );
				return $r === false ? null : $r;
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) { return null; }
				throw $e;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			$this->last_error = '';
			try {
				$stmt = $this->pdo->query( $sql );
				return $stmt ? $stmt->fetchAll( \PDO::FETCH_ASSOC ) : [];
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) { return []; }
				throw $e;
			}
		}
	}
}

namespace AQ {
	// Minimal stubs for classes referenced by Economy::verify_projections / ExternalRevenue::is_admin.
	final class Api {
		public static function via_token() { return (bool) $GLOBALS['aq_test_via_token']; }
	}
	final class Funds {
		public static function verify_fund_counters() { return []; }
	}
	final class Credits {
		public static function verify_credits() { return []; }
	}
	final class Extra {
		public static function nudge_tag_slot( $uid, $before, $after ) {}
	}
	final class Watchdog {
		public static function alert( $k, $t, $b, $crit = false ) {}
	}
}

namespace {
	$plugin_dir = dirname( __DIR__ );
	require_once $plugin_dir . '/src/Data.php';
	require_once $plugin_dir . '/src/Economy.php';
	require_once $plugin_dir . '/src/Rest.php';
	require_once $plugin_dir . '/src/ExternalRevenue.php';

	$pdo = new PDO( 'sqlite::memory:' );
	$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_ExtRev_Wpdb( $pdo );

	// Core tables needed by Economy + attribution lookups.
	$pdo->exec( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)' );
	$pdo->exec( 'CREATE TABLE wp_aq_coin_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, delta INTEGER, reason TEXT, ref TEXT, created INTEGER)' );
	$pdo->exec( 'CREATE TABLE wp_aq_points_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, delta INTEGER, track TEXT, ref TEXT, created INTEGER)' );
	$pdo->exec( 'CREATE TABLE wp_aq_standing (track TEXT, user_id INTEGER, points INTEGER, updated INTEGER, PRIMARY KEY (track, user_id))' );
	$pdo->exec( 'CREATE TABLE wp_aq_counters (name TEXT PRIMARY KEY, value INTEGER, updated INTEGER)' );
	$pdo->exec( 'CREATE TABLE wp_aq_autopublish_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, platform TEXT, kind TEXT, item_id INTEGER, creator_id INTEGER, platform_post_id TEXT, published_at INTEGER)' );
	$pdo->exec( 'CREATE TABLE wp_aq_autopublish_outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, item_id INTEGER, creator_id INTEGER)' );
	$pdo->exec( 'CREATE TABLE wp_aq_tracks (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER)' );

	$pass = 0;
	$fail = 0;
	$assert = function ( $cond, $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$msg}\n";
		}
	};

	// Deterministic clock & gold spot: 3110.3477 USD/oz => 1 USD = 10 ₳ (100 cents = 10 coins, 10 cents = 1 coin).
	\AQ\ExternalRevenue::$clock_fn = static fn() => 1766700000;
	update_option( 'aq_gold_spot_oz_usd', 3110.3477 );
	update_option( 'aq_fx_rates', [ 'EUR' => 0.80, 'CAD' => 1.25 ] );

	// Seed 5 creators across all 5 Economy::TIERS rungs.
	// Quester (u10: 0 pts), Creator (u11: 1000 pts), Expert (u12: 10000 pts),
	// Pioneer (u13: 100000 pts), Legend (u14: 1000000 pts).
	\AQ\Economy::award_points( 11, 1000, 'learn', 'seed_u11' );
	\AQ\Economy::award_points( 12, 10000, 'learn', 'seed_u12' );
	\AQ\Economy::award_points( 13, 100000, 'learn', 'seed_u13' );
	\AQ\Economy::award_points( 14, 1000000, 'learn', 'seed_u14' );

	// 1. net_to_coins: USD, floor rounding, FX conversion, missing rates refused.
	$c_usd = \AQ\ExternalRevenue::net_to_coins( 1000, 'USD' ); // $10.00 -> 100 coins
	$assert( $c_usd['ok'] === true && $c_usd['coins'] === 100, 'net_to_coins $10.00 USD => 100 coins' );

	$c_floor = \AQ\ExternalRevenue::net_to_coins( 109, 'USD' ); // $1.09 -> 10.9 -> floor 10
	$assert( $c_floor['ok'] === true && $c_floor['coins'] === 10, 'net_to_coins floors 10.9 -> 10' );

	$c_eur = \AQ\ExternalRevenue::net_to_coins( 800, 'EUR' ); // 8 EUR / 0.80 = $10 USD -> 100 coins
	$assert( $c_eur['ok'] === true && $c_eur['coins'] === 100, 'net_to_coins 8.00 EUR @ 0.80 => 100 coins' );

	$c_bad_fx = \AQ\ExternalRevenue::net_to_coins( 1000, 'JPY' );
	$assert( $c_bad_fx['ok'] === false && $c_bad_fx['error'] === 'unsupported_currency', 'net_to_coins rejects missing FX rate' );

	$c_no_gold = \AQ\ExternalRevenue::net_to_coins( 1000, 'USD', 0 );
	$assert( $c_no_gold['ok'] === false && $c_no_gold['error'] === 'gold_price_unavailable', 'net_to_coins refuses missing gold spot' );

	// 2. split_coins across all 5 tiers + exact floor rounding on odd coin counts.
	$sp_q = \AQ\ExternalRevenue::split_coins( 101, 10 );
	$sp_c = \AQ\ExternalRevenue::split_coins( 101, 11 ); // floor(101 * 0.50) = 50, foundation = 51
	$sp_e = \AQ\ExternalRevenue::split_coins( 101, 12 ); // floor(101 * 0.70) = 70, foundation = 31
	$sp_p = \AQ\ExternalRevenue::split_coins( 101, 13 ); // floor(101 * 0.90) = 90, foundation = 11
	$sp_l = \AQ\ExternalRevenue::split_coins( 101, 14 ); // 101, foundation = 0

	$assert( $sp_q['tier'] === 'Quester' && $sp_q['credited_coins'] === 0 && $sp_q['foundation_coins'] === 101, 'Quester 0% split' );
	$assert( $sp_c['tier'] === 'Creator' && $sp_c['credited_coins'] === 50 && $sp_c['foundation_coins'] === 51, 'Creator 50% split floors odd coin' );
	$assert( $sp_e['tier'] === 'Expert' && $sp_e['credited_coins'] === 70 && $sp_e['foundation_coins'] === 31, 'Expert 70% split floors odd coin' );
	$assert( $sp_p['tier'] === 'Pioneer' && $sp_p['credited_coins'] === 90 && $sp_p['foundation_coins'] === 11, 'Pioneer 90% split floors odd coin' );
	$assert( $sp_l['tier'] === 'Legend' && $sp_l['credited_coins'] === 101 && $sp_l['foundation_coins'] === 0, 'Legend 100% split' );

	// 3. Attribution chain: #354 jobs -> #353 outbox -> studio content table.
	$pdo->exec( "INSERT INTO wp_aq_autopublish_jobs (platform, kind, item_id, creator_id, platform_post_id, published_at) VALUES ('youtube', 'track', 101, 11, 'yt_vid_101', 1766600000)" );
	$pdo->exec( "INSERT INTO wp_aq_autopublish_jobs (platform, kind, item_id, creator_id, platform_post_id, published_at) VALUES ('tiktok', 'film', 202, 12, 'tt_vid_202', 1766600000)" );
	$pdo->exec( "INSERT INTO wp_aq_autopublish_outbox (kind, item_id, creator_id) VALUES ('animation', 303, 13)" );
	$pdo->exec( "INSERT INTO wp_aq_tracks (id, author_id) VALUES (404, 14)" );

	$a_job = \AQ\ExternalRevenue::resolve_attribution( [ 'platform' => 'youtube', 'external_post_id' => 'yt_vid_101' ] );
	$assert( $a_job['ok'] && $a_job['kind'] === 'track' && $a_job['item_id'] === 101 && $a_job['creator_id'] === 11, 'attribution via #354 distribution log by external_post_id' );

	$a_outbox = \AQ\ExternalRevenue::resolve_attribution( [ 'platform' => 'instagram', 'kind' => 'animation', 'item_id' => 303 ] );
	$assert( $a_outbox['ok'] && $a_outbox['creator_id'] === 13, 'attribution fallback to #353 outbox' );

	$a_studio = \AQ\ExternalRevenue::resolve_attribution( [ 'platform' => 'soundcloud', 'kind' => 'track', 'item_id' => 404 ] );
	$assert( $a_studio['ok'] && $a_studio['creator_id'] === 14, 'attribution fallback to aq_tracks studio table' );

	$a_mismatch = \AQ\ExternalRevenue::resolve_attribution( [ 'platform' => 'youtube', 'external_post_id' => 'yt_vid_101', 'creator_id' => 14 ] );
	$assert( ! $a_mismatch['ok'] && $a_mismatch['error'] === 'creator_mismatch', 'attribution rejects creator_mismatch' );

	$a_unmapped = \AQ\ExternalRevenue::resolve_attribution( [ 'platform' => 'youtube', 'external_post_id' => 'unknown_vid' ] );
	$assert( ! $a_unmapped['ok'] && $a_unmapped['error'] === 'unmapped_post', 'attribution rejects unmapped external_post_id' );

	// 4. record_row + idempotency + ledger/reserve reconciliation across tiers.
	$r1 = \AQ\ExternalRevenue::record_row( [
		'platform'         => 'youtube',
		'period'           => '2026-12',
		'external_post_id' => 'yt_vid_101',
		'gross_cents'      => 1200,
		'fees_cents'       => 200,
		'net_cents'        => 1000,
		'currency'         => 'USD',
		'source_ref'       => 'yt-stmt-2026-12',
	] );
	$assert( $r1['ok'] && $r1['status'] === 'recorded' && $r1['net_coins'] === 100 && $r1['credited_coins'] === 50 && $r1['foundation_coins'] === 50, 'Creator record_row credits 50/100 coins' );
	$assert( \AQ\Economy::coin_balance( 11 ) === 50, 'Creator coin_balance == 50 after first record' );

	// Duplicate import must be a no-op and never double-credit.
	$r1_dup = \AQ\ExternalRevenue::record_row( [
		'platform'         => 'youtube',
		'period'           => '2026-12',
		'external_post_id' => 'yt_vid_101',
		'net_cents'        => 1000,
		'currency'         => 'USD',
	] );
	$assert( $r1_dup['ok'] && $r1_dup['status'] === 'duplicate', 'Duplicate (kind, item_id, period, platform) returns duplicate' );
	$assert( \AQ\Economy::coin_balance( 11 ) === 50, 'Duplicate import does not double-credit Creator' );

	// Record Expert (70%), Pioneer (90%), Legend (100%), Quester (0%) rows.
	$r2 = \AQ\ExternalRevenue::record_row( [ 'platform' => 'tiktok', 'period' => '2026-12', 'external_post_id' => 'tt_vid_202', 'net' => '10.00' ] );
	$r3 = \AQ\ExternalRevenue::record_row( [ 'platform' => 'instagram', 'period' => '2026-12', 'kind' => 'animation', 'item_id' => 303, 'net_cents' => 1000.0 ] ); // float *_cents (SHOULD-2)
	$r4 = \AQ\ExternalRevenue::record_row( [ 'platform' => 'soundcloud', 'period' => '2026-12', 'kind' => 'track', 'item_id' => 404, 'net_cents' => 800, 'currency' => 'EUR' ] );
	$r5 = \AQ\ExternalRevenue::record_row( [ 'platform' => 'x', 'period' => '2026-12', 'kind' => 'course', 'item_id' => 505, 'creator_id' => 10, 'net_cents' => 1000 ] );

	$assert( $r2['status'] === 'recorded' && \AQ\Economy::coin_balance( 12 ) === 70, 'Expert credited 70 coins' );
	$assert( $r3['status'] === 'recorded' && \AQ\Economy::coin_balance( 13 ) === 90, 'Pioneer credited 90 coins (whole-number float net_cents accepted)' );
	$assert( $r4['status'] === 'recorded' && \AQ\Economy::coin_balance( 14 ) === 100, 'Legend credited 100 coins from EUR statement' );
	$assert( $r5['status'] === 'recorded' && \AQ\Economy::coin_balance( 10 ) === 0 && $r5['foundation_coins'] === 100, 'Quester credited 0 coins, foundation retains 100' );

	// Fractional float *_cents must still be rejected.
	$r_bad_float = \AQ\ExternalRevenue::record_row( [ 'platform' => 'x', 'period' => '2026-11', 'kind' => 'course', 'item_id' => 505, 'creator_id' => 10, 'net_cents' => 100.5 ] );
	$assert( ! $r_bad_float['ok'] && $r_bad_float['error'] === 'bad_amount', 'Fractional float *_cents rejected' );

	// 5. Economy invariants: verify_reserve & verify_projections.
	$resv = \AQ\Economy::verify_reserve();
	$assert( $resv['ok'] === true && $resv['issued'] === 310 && $resv['backing'] === 500, 'verify_reserve holds (backing 500 >= issued 310)' );
	$proj = \AQ\Economy::verify_projections();
	$all_proj_ok = true;
	foreach ( $proj as $chk ) {
		if ( empty( $chk['ok'] ) ) { $all_proj_ok = false; }
	}
	$assert( $all_proj_ok === true, 'Economy::verify_projections all checks ok' );

	// 6. REST auth & endpoints.
	// Non-admin refused on import & list.
	$GLOBALS['aq_test_uid']       = 11;
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;
	$resp_unauth_imp  = \AQ\ExternalRevenue::rest_import( new T_ExtRev_Req( [ 'rows' => [] ] ) );
	$resp_unauth_list = \AQ\ExternalRevenue::rest_list( new T_ExtRev_Req() );
	$assert( $resp_unauth_imp instanceof WP_REST_Response && $resp_unauth_imp->get_status() === 403, 'non-admin POST /external-revenue/import => 403' );
	$assert( $resp_unauth_list instanceof WP_REST_Response && $resp_unauth_list->get_status() === 403, 'non-admin GET /external-revenue => 403' );

	// Admin via API token ALSO refused (cookie session only).
	$GLOBALS['aq_test_is_admin']  = true;
	$GLOBALS['aq_test_via_token'] = true;
	$resp_tok_imp  = \AQ\ExternalRevenue::rest_import( new T_ExtRev_Req( [ 'rows' => [] ] ) );
	$resp_tok_list = \AQ\ExternalRevenue::rest_list( new T_ExtRev_Req() );
	$assert( $resp_tok_imp instanceof WP_REST_Response && $resp_tok_imp->get_status() === 403, 'API token admin POST /external-revenue/import => 403' );
	$assert( $resp_tok_list instanceof WP_REST_Response && $resp_tok_list->get_status() === 403, 'API token admin GET /external-revenue => 403' );

	// Admin cookie session CSV import (1 new + 1 duplicate).
	$GLOBALS['aq_test_uid']       = 1;
	$GLOBALS['aq_test_is_admin']  = true;
	$GLOBALS['aq_test_via_token'] = false;
	$csv = "platform,period,kind,item_id,creator_id,net,currency,source_ref\n"
	     . "youtube,2026-12,track,101,11,10.00,USD,dup-row\n"
	     . "youtube,2026-11,track,101,11,20.00,USD,new-row\n";
	$imp_res = \AQ\ExternalRevenue::rest_import( new T_ExtRev_Req( [ 'csv' => $csv ] ) );
	$assert( is_array( $imp_res ) && $imp_res['imported'] === 1 && $imp_res['duplicates'] === 1 && $imp_res['total_credited_coins'] === 100, 'Admin CSV import records 1 new, skips 1 dup, credits 100' );
	$assert( \AQ\Economy::coin_balance( 11 ) === 150, 'Creator u11 balance reconciles to 150 after CSV import' );

	// Admin list endpoint with filter.
	$list_res = \AQ\ExternalRevenue::rest_list( new T_ExtRev_Req( [ 'creator_id' => 11 ] ) );
	$assert( is_array( $list_res ) && $list_res['totals']['rows'] === 2 && $list_res['totals']['credited_coins'] === 150, 'Admin GET /external-revenue filters by creator_id and totals reconcile' );

	// Creator self-read (/external-revenue/mine): anon -> 401; signed-in u11 -> own rows only + kind/item_id filters.
	$GLOBALS['aq_test_uid']      = 0;
	$GLOBALS['aq_test_is_admin'] = false;
	$anon_mine = \AQ\ExternalRevenue::rest_mine( new T_ExtRev_Req() );
	$assert( $anon_mine instanceof WP_REST_Response && $anon_mine->get_status() === 401, 'Anon GET /external-revenue/mine => 401' );

	$GLOBALS['aq_test_uid'] = 11;
	$mine_all = \AQ\ExternalRevenue::rest_mine( new T_ExtRev_Req() );
	$assert( is_array( $mine_all ) && $mine_all['totals']['rows'] === 2 && $mine_all['coin_balance'] === 150 && $mine_all['tier'] === 'Creator', 'Creator GET /external-revenue/mine returns own rows only' );

	$mine_filtered = \AQ\ExternalRevenue::rest_mine( new T_ExtRev_Req( [ 'kind' => 'track', 'item_id' => 101, 'period' => '2026-11' ] ) );
	$assert( is_array( $mine_filtered ) && $mine_filtered['totals']['rows'] === 1 && $mine_filtered['totals']['credited_coins'] === 100, 'GET /external-revenue/mine filters by kind + item_id + period' );

	$mine_none = \AQ\ExternalRevenue::rest_mine( new T_ExtRev_Req( [ 'kind' => 'film', 'item_id' => 202 ] ) );
	$assert( is_array( $mine_none ) && $mine_none['totals']['rows'] === 0, 'GET /external-revenue/mine never leaks another creator item' );

	// 7. table_exists() never called wpdb::prepare() with zero placeholders.
	$assert( $GLOBALS['aq_prepare_zero'] === 0, 'No zero-placeholder wpdb::prepare() calls occurred' );

	// 8. Wiring checks: aquest.php eager-load + version match, Rest.php routes.
	$aquest_src = file_get_contents( $plugin_dir . '/aquest.php' );
	$assert( strpos( $aquest_src, "'ExternalRevenue'" ) !== false, 'aquest.php eager-loads ExternalRevenue' );
	$assert( strpos( $aquest_src, 'ExternalRevenue::ensure_table()' ) !== false, 'aquest.php calls ExternalRevenue::ensure_table()' );
	preg_match( '/^\s*\*\s*Version:\s*([0-9.]+)/m', $aquest_src, $mv1 );
	preg_match( "/define\(\s*'AQ_VERSION'\s*,\s*'([0-9.]+)'\s*\)/", $aquest_src, $mv2 );
	$assert( ! empty( $mv1[1] ) && ! empty( $mv2[1] ) && $mv1[1] === $mv2[1], 'aquest.php Version header matches AQ_VERSION' );

	$rest_src = file_get_contents( $plugin_dir . '/src/Rest.php' );
	$assert( strpos( $rest_src, 'ExternalRevenue::rest_import' ) !== false, 'Rest.php wires ExternalRevenue::rest_import' );
	$assert( strpos( $rest_src, 'ExternalRevenue::rest_list' ) !== false, 'Rest.php wires ExternalRevenue::rest_list' );
	$assert( strpos( $rest_src, 'ExternalRevenue::rest_mine' ) !== false, 'Rest.php wires ExternalRevenue::rest_mine' );

	echo "OK  test-external-revenue.php ({$pass} passed, {$fail} failed)\n";
	exit( $fail > 0 ? 1 : 0 );
}
