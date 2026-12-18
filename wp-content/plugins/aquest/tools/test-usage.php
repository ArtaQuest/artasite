<?php
/**
 * Standalone unit tests for AQ\Usage pricing helpers:
 *   tier(), azure_usd(), usd_to_coins(), meter(), and ai_factor().
 *
 *   php wp-content/plugins/aquest/tools/test-usage.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class Data {
		public static function t( $name ) {
			return 'wp_' . $name;
		}
		public static function col( $sql, $args = [] ) {
			$GLOBALS['T_DATA_CALLS']++;
			$GLOBALS['T_LAST_SQL'] = [ $sql, $args ];
			return $GLOBALS['T_DATA_COL'];
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['T_OPTS']           = [];
	$GLOBALS['T_TRANSIENTS']     = [];
	$GLOBALS['T_TRANSIENT_TTLS'] = [];
	$GLOBALS['T_DATA_COL']       = 0.0;
	$GLOBALS['T_DATA_CALLS']     = 0;
	$GLOBALS['T_LAST_SQL']       = null;

	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['T_OPTS'] ) ? $GLOBALS['T_OPTS'][ $key ] : $default;
	}

	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['T_TRANSIENTS'] ) ? $GLOBALS['T_TRANSIENTS'][ $key ] : false;
	}

	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['T_TRANSIENTS'][ $key ]     = $value;
		$GLOBALS['T_TRANSIENT_TTLS'][ $key ] = (int) $expiration;
		return true;
	}

	require_once dirname( __DIR__ ) . '/src/Economy.php';
	require_once dirname( __DIR__ ) . '/src/Usage.php';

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
	$near = static function ( $a, $b, $eps = 1e-12 ) {
		return abs( (float) $a - (float) $b ) <= $eps;
	};

	// ── 1. Usage::tier() ──────────────────────────────────────────────────────
	$ok( \AQ\Usage::DEFAULT_TIER === 'low', 'DEFAULT_TIER is low' );
	$known_tiers = [ 'low', 'medium', 'high', 'xhigh', 'max', 'workflow' ];
	$ok( array_keys( \AQ\Usage::TIERS ) === $known_tiers, 'TIERS defines the six expected tier keys' );

	foreach ( $known_tiers as $tk ) {
		$ok( \AQ\Usage::tier( $tk ) === $tk, "tier('$tk') returns '$tk'" );
		$spec = \AQ\Usage::TIERS[ $tk ];
		$ok(
			$spec['cpu'] > 0 && $spec['ram'] > 0 && $spec['secs'] > 0 && $spec['maxtok'] > 0,
			"TIERS['$tk'] has positive cpu/ram/secs/maxtok ceilings"
		);
	}

	$ok( \AQ\Usage::tier( '  HIGH  ' ) === 'high', 'tier() trims whitespace and lowercases' );
	$ok( \AQ\Usage::tier( "\tWorkFlow\n" ) === 'workflow', 'tier() handles mixed case and tabs/newlines' );
	$ok( \AQ\Usage::tier( 'ultra' ) === 'low', 'tier() falls back to low on unknown string' );
	$ok( \AQ\Usage::tier( '' ) === 'low', 'tier() falls back to low on empty string' );
	$ok( \AQ\Usage::tier( '   ' ) === 'low', 'tier() falls back to low on whitespace-only string' );
	$ok( \AQ\Usage::tier( null ) === 'low', 'tier() falls back to low on null' );
	$ok( \AQ\Usage::tier( 123 ) === 'low', 'tier() falls back to low on numeric input' );

	// ── 2. Usage::azure_usd() ─────────────────────────────────────────────────
	$ok( \AQ\Usage::azure_usd( 0, 0, 0 ) === 0.0, 'azure_usd(0, 0, 0) === 0.0' );
	$ok( \AQ\Usage::azure_usd( 1.0, 2, 0 ) === 0.0, 'azure_usd(1.0, 2, 0) === 0.0' );
	$ok( \AQ\Usage::azure_usd( 0, 0, 60 ) === 0.0, 'azure_usd(0, 0, 60) === 0.0' );

	$ok(
		$near( \AQ\Usage::azure_usd( 1.0, 0, 1 ), \AQ\Usage::USD_PER_VCPU_SEC ),
		'azure_usd(1, 0, 1) equals USD_PER_VCPU_SEC'
	);
	$ok(
		$near( \AQ\Usage::azure_usd( 0, 1.0, 1 ), \AQ\Usage::USD_PER_GIB_SEC ),
		'azure_usd(0, 1, 1) equals USD_PER_GIB_SEC'
	);
	$ok(
		$near( \AQ\Usage::azure_usd( 1.0, 2, 60 ), 0.0018 ),
		'azure_usd(1.0, 2, 60) = $0.0018 (low/medium 1 min)'
	);
	$ok(
		$near( \AQ\Usage::azure_usd( 2.0, 4, 600 ), 0.036 ),
		'azure_usd(2.0, 4, 600) = $0.036 (high/xhigh 10 min)'
	);
	$ok(
		$near( \AQ\Usage::azure_usd( 4.0, 8, 1800 ), 0.216 ),
		'azure_usd(4.0, 8, 1800) = $0.216 (max 30 min)'
	);
	$ok(
		$near( \AQ\Usage::azure_usd( 4.0, 8, 86400 ), 10.368 ),
		'azure_usd(4.0, 8, 86400) = $10.368 (max 24 hours)'
	);
	$ok(
		$near( \AQ\Usage::azure_usd( 16.0, 32, 1000000 ), 480.0 ),
		'azure_usd(16, 32, 1_000_000) = $480.0 (large compute)'
	);

	// Clamping and coercion behaviour in azure_usd(): secs is clamped at 0 via max(0.0, (float) $secs).
	$ok( \AQ\Usage::azure_usd( 4.0, 8, -1 ) === 0.0, 'azure_usd() clamps negative secs (-1) to 0.0' );
	$ok( \AQ\Usage::azure_usd( 4.0, 8, -600.5 ) === 0.0, 'azure_usd() clamps large negative secs to 0.0' );
	$ok( \AQ\Usage::azure_usd( 2.0, 4, 'abc' ) === 0.0, 'azure_usd() coerces non-numeric secs to 0.0' );
	$ok( \AQ\Usage::azure_usd( 2.0, 4, null ) === 0.0, 'azure_usd() coerces null secs to 0.0' );
	$ok( \AQ\Usage::azure_usd( 'abc', '', 60 ) === 0.0, 'azure_usd() coerces non-numeric cpu/ram to 0.0' );
	$ok(
		$near( \AQ\Usage::azure_usd( '2.0', '4', '60' ), 0.0036 ),
		'azure_usd() accepts numeric strings'
	);

	// ── 3. Usage::usd_to_coins() ──────────────────────────────────────────────
	$ok( \AQ\Usage::usd_to_coins( 1.0, 0 ) === 0.0, 'usd_to_coins() returns 0.0 when spot is 0' );
	$ok( \AQ\Usage::usd_to_coins( 1.0, -2500.0 ) === 0.0, 'usd_to_coins() returns 0.0 when spot is negative' );
	$ok( \AQ\Usage::usd_to_coins( 1.0, '' ) === 0.0, 'usd_to_coins() returns 0.0 when spot is empty string' );
	$ok( \AQ\Usage::usd_to_coins( 1.0, null ) === 0.0, 'usd_to_coins() returns 0.0 when spot is null' );
	$ok( \AQ\Usage::usd_to_coins( 0.0, 3000.0 ) === 0.0, 'usd_to_coins(0, 3000) === 0.0' );

	// Exact arithmetic & 4-decimal rounding.
	$ok(
		\AQ\Usage::usd_to_coins( 1.0, \AQ\Usage::MG_PER_OZT ) === 1.0,
		'usd_to_coins(1.0, MG_PER_OZT) === 1.0'
	);
	$ok(
		\AQ\Usage::usd_to_coins( 0.12344, \AQ\Usage::MG_PER_OZT ) === 0.1234,
		'usd_to_coins() rounds down at 5th decimal (< 5)'
	);
	$ok(
		\AQ\Usage::usd_to_coins( 0.12345, \AQ\Usage::MG_PER_OZT ) === 0.1235,
		'usd_to_coins() rounds up at 5th decimal (half-up)'
	);
	$ok(
		\AQ\Usage::usd_to_coins( 0.00004, \AQ\Usage::MG_PER_OZT ) === 0.0,
		'usd_to_coins() rounds sub-0.00005 coin amounts to 0.0'
	);
	$ok(
		\AQ\Usage::usd_to_coins( 1.0, 2500.0 ) === 12.4414,
		'usd_to_coins(1.0, 2500.0) === 12.4414'
	);
	$ok(
		\AQ\Usage::usd_to_coins( 1.0, 3110.34768 ) === 10.0,
		'usd_to_coins(1.0, 3110.34768) === 10.0'
	);

	// Monotonicity in USD (non-decreasing overall, strictly increasing on meaningful steps).
	$usd_samples = [ 0.0, 0.0001, 0.001, 0.01, 0.1, 1.0, 10.0, 100.0 ];
	$mono_usd    = true;
	$prev_coins  = -1.0;
	foreach ( $usd_samples as $u ) {
		$c = \AQ\Usage::usd_to_coins( $u, 2800.0 );
		if ( $c < $prev_coins ) {
			$mono_usd = false;
		}
		$prev_coins = $c;
	}
	$ok( $mono_usd, 'usd_to_coins() is monotonically non-decreasing in usd' );

	$strict_usd = \AQ\Usage::usd_to_coins( 0.01, 2800.0 ) < \AQ\Usage::usd_to_coins( 0.1, 2800.0 )
		&& \AQ\Usage::usd_to_coins( 0.1, 2800.0 ) < \AQ\Usage::usd_to_coins( 1.0, 2800.0 )
		&& \AQ\Usage::usd_to_coins( 1.0, 2800.0 ) < \AQ\Usage::usd_to_coins( 10.0, 2800.0 );
	$ok( $strict_usd, 'usd_to_coins() is strictly increasing across 0.01 < 0.1 < 1.0 < 10.0 USD' );

	// Monotonicity in spot (higher gold spot => fewer coins per USD).
	$spot_samples = [ 1000.0, 2000.0, 2500.0, 3000.0, 4000.0, 5000.0 ];
	$mono_spot    = true;
	$prev_spot_c  = INF;
	foreach ( $spot_samples as $sp ) {
		$c = \AQ\Usage::usd_to_coins( 10.0, $sp );
		if ( ! ( $c < $prev_spot_c ) ) {
			$mono_spot = false;
		}
		$prev_spot_c = $c;
	}
	$ok( $mono_spot, 'usd_to_coins() is strictly decreasing as gold spot rises' );

	// ── 4. Usage::meter() ─────────────────────────────────────────────────────
	$GLOBALS['T_OPTS']['aq_gold_spot_oz_usd'] = 3110.34768; // 1 USD = 10 coins exactly

	$m_low = \AQ\Usage::meter( 'low', 60 );
	$ok(
		array_keys( $m_low ) === [ 'secs', 'usd', 'coins', 'tier', 'cpu', 'ram' ],
		'meter() returns exact expected key shape'
	);
	$ok(
		$m_low['secs'] === 60
			&& $m_low['usd'] === 0.0018
			&& $m_low['coins'] === 0.018
			&& $m_low['tier'] === 'low'
			&& $m_low['cpu'] === 1.0
			&& $m_low['ram'] === 2,
		'meter("low", 60) without ai_usd returns compute-only USD and coins'
	);

	$m_high_ai = \AQ\Usage::meter( 'high', 60, 0.25 );
	$ok(
		$m_high_ai['secs'] === 60
			&& $m_high_ai['usd'] === 0.2536
			&& $m_high_ai['coins'] === 2.536
			&& $m_high_ai['tier'] === 'high'
			&& $m_high_ai['cpu'] === 2.0
			&& $m_high_ai['ram'] === 4,
		'meter("high", 60, 0.25) adds ai_usd to tier compute cost'
	);

	$m_round = \AQ\Usage::meter( 'low', 1, 0.0000004 );
	$ok(
		$m_round['usd'] === 0.00003,
		'meter() rounds usd to 6 decimal places'
	);

	$m_unknown = \AQ\Usage::meter( 'nonexistent', 60, 0.10 );
	$ok(
		$m_unknown['tier'] === 'low'
			&& $m_unknown['cpu'] === 1.0
			&& $m_unknown['ram'] === 2
			&& $m_unknown['usd'] === 0.1018
			&& $m_unknown['coins'] === 1.018,
		'meter() normalises unknown tier to low'
	);

	// Zero / missing spot: usd still populated, coins === 0.0.
	$GLOBALS['T_OPTS']['aq_gold_spot_oz_usd'] = 0;
	$m_nospot = \AQ\Usage::meter( 'max', 120, 0.50 );
	$ok(
		$m_nospot['usd'] === 0.5144 && $m_nospot['coins'] === 0.0 && $m_nospot['tier'] === 'max',
		'meter() returns coins === 0.0 when gold spot is 0'
	);

	// meter() is pure and does NOT apply ai_factor() (ai_factor() is applied in record(), not meter()).
	$GLOBALS['T_OPTS']['aq_gold_spot_oz_usd'] = 3110.34768;
	$GLOBALS['T_TRANSIENTS']                  = [ 'aq_ai_factor' => 0.4 ];
	$calls_before                             = $GLOBALS['T_DATA_CALLS'];
	$m_direct                                 = \AQ\Usage::meter( 'low', 60, 0.50 );
	$ok(
		$m_direct['usd'] === 0.5018
			&& $m_direct['coins'] === 5.018
			&& $GLOBALS['T_DATA_CALLS'] === $calls_before,
		'meter() adds ai_usd directly without applying ai_factor() or querying DB'
	);

	// ── 5. Usage::ai_factor() ─────────────────────────────────────────────────
	// Cached transient hit returns cached float without DB query.
	$GLOBALS['T_TRANSIENTS'] = [ 'aq_ai_factor' => 0.4 ];
	$calls_before            = $GLOBALS['T_DATA_CALLS'];
	$ok(
		\AQ\Usage::ai_factor() === 0.4 && $GLOBALS['T_DATA_CALLS'] === $calls_before,
		'ai_factor() returns cached transient value without DB query'
	);

	// Cache miss: list <= PLAN_USD_MONTH (0, 150, 200) caps factor at 1.0 and caches for 6 hours.
	foreach ( [ 0.0, 150.0, 200.0 ] as $list_usd ) {
		$GLOBALS['T_TRANSIENTS']     = [];
		$GLOBALS['T_TRANSIENT_TTLS'] = [];
		$GLOBALS['T_DATA_COL']       = $list_usd;
		$f                           = \AQ\Usage::ai_factor();
		$ok(
			$f === 1.0
				&& ( $GLOBALS['T_TRANSIENTS']['aq_ai_factor'] ?? null ) === 1.0
				&& ( $GLOBALS['T_TRANSIENT_TTLS']['aq_ai_factor'] ?? 0 ) === 6 * HOUR_IN_SECONDS,
			sprintf( 'ai_factor() caps at 1.0 and caches 6h when 30d list is $%.1f', $list_usd )
		);
	}

	// Cache miss: list > PLAN_USD_MONTH amortises as PLAN_USD_MONTH / list.
	$GLOBALS['T_TRANSIENTS']     = [];
	$GLOBALS['T_TRANSIENT_TTLS'] = [];
	$GLOBALS['T_DATA_COL']       = 400.0;
	$ok(
		\AQ\Usage::ai_factor() === 0.5
			&& ( $GLOBALS['T_TRANSIENTS']['aq_ai_factor'] ?? null ) === 0.5
			&& ( $GLOBALS['T_TRANSIENT_TTLS']['aq_ai_factor'] ?? 0 ) === 6 * HOUR_IN_SECONDS,
		'ai_factor() returns 0.5 when 30d list is $400 (200 / 400)'
	);

	$GLOBALS['T_TRANSIENTS']     = [];
	$GLOBALS['T_TRANSIENT_TTLS'] = [];
	$GLOBALS['T_DATA_COL']       = 500.0;
	$ok(
		$near( \AQ\Usage::ai_factor(), 0.4 )
			&& ( $GLOBALS['T_TRANSIENT_TTLS']['aq_ai_factor'] ?? 0 ) === 6 * HOUR_IN_SECONDS,
		'ai_factor() returns 0.4 when 30d list is $500 (200 / 500)'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
