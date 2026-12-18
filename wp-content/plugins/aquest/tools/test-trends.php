<?php
/**
 * Standalone unit tests for AQ\Trends:
 *   score_series(), import_array(), import_rest(), and get_rest().
 *
 * No WordPress, no database, no network: stubs only a minimal in-memory $wpdb
 * plus sanitize_text_field(), wp_json_encode(), current_user_can(), and AQ\Rest::err().
 *
 *   php wp-content/plugins/aquest/tools/test-trends.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class Rest {
		public static function err( $code, $message, $status = 400 ) {
			return [
				'error'   => (string) $code,
				'message' => (string) $message,
				'status'  => (int) $status,
			];
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['T_CAN'] = [];

	function sanitize_text_field( $str ) {
		$s = preg_replace( '/[\r\n\t]+/', ' ', strip_tags( (string) $str ) );
		return trim( (string) preg_replace( '/ {2,}/', ' ', (string) $s ) );
	}

	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}

	function current_user_can( $cap ) {
		return ! empty( $GLOBALS['T_CAN'][ (string) $cap ] );
	}

	final class T_Rest_Request {
		private $params;

		public function __construct( array $params = [] ) {
			$this->params = $params;
		}

		public function get_param( $key ) {
			return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
		}
	}

	final class T_Trends_Wpdb {
		public $prefix        = 'wp_';
		public $trends        = [];
		public $next_id       = 1;
		public $inserts       = 0;
		public $updates       = 0;
		public $topic_updates = [];

		public function reset() {
			$this->trends        = [];
			$this->next_id       = 1;
			$this->inserts       = 0;
			$this->updates       = 0;
			$this->topic_updates = [];
		}

		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return preg_replace_callback(
				'/%[ds]/',
				static function ( $m ) use ( &$i, $args ) {
					$val = $args[ $i++ ] ?? null;
					if ( $m[0] === '%d' ) {
						return (string) (int) $val;
					}
					return "'" . addslashes( (string) $val ) . "'";
				},
				$sql
			);
		}

		public function get_var( $sql ) {
			if ( preg_match( "/SELECT id FROM {$this->prefix}aq_trends WHERE ref = '((?:\\\\.|[^'])*)'/", $sql, $m ) ) {
				$ref = stripslashes( $m[1] );
				foreach ( $this->trends as $id => $row ) {
					if ( $row['ref'] === $ref ) {
						return (string) $id;
					}
				}
			}
			return null;
		}

		public function get_row( $sql, $output = ARRAY_A ) {
			if ( preg_match( "/FROM {$this->prefix}aq_trends WHERE ref = '((?:\\\\.|[^'])*)'/", $sql, $m ) ) {
				$ref = stripslashes( $m[1] );
				foreach ( $this->trends as $row ) {
					if ( $row['ref'] === $ref ) {
						// Return numeric columns as strings to mirror MySQL/wpdb wire types.
						return [
							'ref'      => (string) $row['ref'],
							'kind'     => (string) $row['kind'],
							'query'    => (string) $row['query'],
							'series'   => (string) $row['series'],
							'score'    => (string) $row['score'],
							'recent'   => (string) $row['recent'],
							'peak'     => (string) $row['peak'],
							'trough'   => (string) $row['trough'],
							'band'     => (string) $row['band'],
							'momentum' => (string) $row['momentum'],
							'updated'  => (string) $row['updated'],
						];
					}
				}
			}
			return null;
		}

		public function insert( $table, array $data ) {
			if ( $table === $this->prefix . 'aq_trends' ) {
				$id                  = $this->next_id++;
				$data['id']          = $id;
				$this->trends[ $id ] = $data;
				$this->inserts++;
				return 1;
			}
			return false;
		}

		public function update( $table, array $data, array $where ) {
			if ( $table === $this->prefix . 'aq_trends' && isset( $where['id'], $this->trends[ (int) $where['id'] ] ) ) {
				$id                  = (int) $where['id'];
				$this->trends[ $id ] = array_merge( $this->trends[ $id ], $data );
				$this->updates++;
				return 1;
			}
			return 0;
		}

		public function query( $sql ) {
			if ( preg_match( "/UPDATE {$this->prefix}aq_topics SET trend_score = (-?\d+) WHERE topic_key = '((?:\\\\.|[^'])*)'/", $sql, $m ) ) {
				$this->topic_updates[] = [
					'topic_key'   => stripslashes( $m[2] ),
					'trend_score' => (int) $m[1],
				];
				return 1;
			}
			return 0;
		}
	}

	$wpdb = new T_Trends_Wpdb();
	$GLOBALS['wpdb'] = $wpdb;

	require_once dirname( __DIR__ ) . '/src/Trends.php';

	$passes = 0;
	$fails  = 0;
	$ok     = static function ( $cond, $label, $detail = '' ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label" . ( $detail !== '' ? " — $detail" : '' ) . "\n";
		}
	};

	$eq = static function ( $actual, $expected, $label ) use ( $ok ) {
		$ok(
			$actual === $expected,
			$label,
			sprintf( 'got %s, expected %s', var_export( $actual, true ), var_export( $expected, true ) )
		);
	};

	// ── 1. Trends::score_series() ─────────────────────────────────────────────
	$eq( \AQ\Trends::score_series( [] ), null, 'score_series([]) returns null' );
	$eq( \AQ\Trends::score_series( [ 50 ] ), null, 'score_series([50]) returns null' );
	$eq( \AQ\Trends::score_series( array_fill( 0, 23, 50 ) ), null, 'score_series() returns null for 23 points (< 24)' );

	// Rising series: 12 × 20 then 12 × 80.
	// recent=80, trough=20, peak=80, band=100, momentum=60, momScore=80
	// score = round(0.45*80 + 0.25*100 + 0.30*80) = round(36 + 25 + 24) = 85
	$rising = array_merge( array_fill( 0, 12, 20 ), array_fill( 0, 12, 80 ) );
	$eq(
		\AQ\Trends::score_series( $rising ),
		[
			'score'    => 85,
			'recent'   => 80,
			'peak'     => 80,
			'trough'   => 20,
			'band'     => 100,
			'momentum' => 60,
		],
		'score_series() computes exact components and weighted score for rising 24-point series'
	);

	// Falling series: 12 × 80 then 12 × 20.
	// recent=20, trough=20, peak=80, band=0, momentum=-60, momScore=20
	// score = round(0.45*20 + 0.25*0 + 0.30*20) = round(9 + 0 + 6) = 15
	$falling = array_merge( array_fill( 0, 12, 80 ), array_fill( 0, 12, 20 ) );
	$eq(
		\AQ\Trends::score_series( $falling ),
		[
			'score'    => 15,
			'recent'   => 20,
			'peak'     => 80,
			'trough'   => 20,
			'band'     => 0,
			'momentum' => -60,
		],
		'score_series() computes exact components and weighted score for falling 24-point series'
	);

	// 36-point mid-band series: 12 × 20, 12 × 100, 12 × 40.
	// recent=40, trough=20, peak=100, band=25, momentum=20, momScore=60
	// score = round(0.45*40 + 0.25*25 + 0.30*60) = round(18 + 6.25 + 18) = 42
	$midband = array_merge( array_fill( 0, 12, 20 ), array_fill( 0, 12, 100 ), array_fill( 0, 12, 40 ) );
	$eq(
		\AQ\Trends::score_series( $midband ),
		[
			'score'    => 42,
			'recent'   => 40,
			'peak'     => 100,
			'trough'   => 20,
			'band'     => 25,
			'momentum' => 20,
		],
		'score_series() uses first 12 and last 12 months with full-series peak/trough on 36-point series'
	);

	// Flat series: 24 × 40 -> band=50 (no division by zero), momentum=0, momScore=50
	// score = round(0.45*40 + 0.25*50 + 0.30*50) = round(45.5) = 46
	$eq(
		\AQ\Trends::score_series( array_fill( 0, 24, 40 ) ),
		[
			'score'    => 46,
			'recent'   => 40,
			'peak'     => 40,
			'trough'   => 40,
			'band'     => 50,
			'momentum' => 0,
		],
		'score_series() gives band=50 with no division by zero on flat series (40)'
	);

	// All-zero flat series: recent=0, band=50, momentum=0, momScore=50
	// score = round(0 + 12.5 + 15) = round(27.5) = 28
	$eq(
		\AQ\Trends::score_series( array_fill( 0, 24, 0 ) ),
		[
			'score'    => 28,
			'recent'   => 0,
			'peak'     => 0,
			'trough'   => 0,
			'band'     => 50,
			'momentum' => 0,
		],
		'score_series() gives band=50 with no division by zero on all-zero series'
	);

	// Momentum upper clamp: 12 × 0 then 12 × 140 -> momentum=140, 50+70=120 clamped to 100.
	// score = round(0.45*140 + 0.25*100 + 0.30*100) = round(63 + 25 + 30) = 118 (unclamped would be 124).
	$clamp_hi = array_merge( array_fill( 0, 12, 0 ), array_fill( 0, 12, 140 ) );
	$eq(
		\AQ\Trends::score_series( $clamp_hi ),
		[
			'score'    => 118,
			'recent'   => 140,
			'peak'     => 140,
			'trough'   => 0,
			'band'     => 100,
			'momentum' => 140,
		],
		'score_series() clamps momScore upper bound at 100'
	);

	// Momentum lower clamp: 12 × 140 then 12 × 0 -> momentum=-140, 50-70=-20 clamped to 0.
	// score = round(0 + 0 + 0) = 0 (unclamped would be -6).
	$clamp_lo = array_merge( array_fill( 0, 12, 140 ), array_fill( 0, 12, 0 ) );
	$eq(
		\AQ\Trends::score_series( $clamp_lo ),
		[
			'score'    => 0,
			'recent'   => 0,
			'peak'     => 140,
			'trough'   => 0,
			'band'     => 0,
			'momentum' => -140,
		],
		'score_series() clamps momScore lower bound at 0'
	);

	// Int-casting and associative keys: string floats are intval-truncated, outputs are strict ints.
	$assoc = [];
	for ( $i = 0; $i < 12; $i++ ) {
		$assoc[ 'm' . $i ] = '20.9';
	}
	for ( $i = 12; $i < 24; $i++ ) {
		$assoc[ 'm' . $i ] = '80.7';
	}
	$res_cast = \AQ\Trends::score_series( $assoc );
	$eq(
		$res_cast,
		[
			'score'    => 85,
			'recent'   => 80,
			'peak'     => 80,
			'trough'   => 20,
			'band'     => 100,
			'momentum' => 60,
		],
		'score_series() int-casts values and ignores associative array keys'
	);
	$all_ints = is_array( $res_cast );
	if ( is_array( $res_cast ) ) {
		foreach ( $res_cast as $v ) {
			if ( ! is_int( $v ) ) {
				$all_ints = false;
			}
		}
	}
	$ok( $all_ints, 'score_series() returns strict int values for every field' );

	// ── 2. Trends::import_array() ─────────────────────────────────────────────
	$wpdb->reset();
	$written = \AQ\Trends::import_array( [
		[ 'ref' => '', 'query' => 'empty' ],
		[ 'ref' => '   ', 'query' => 'whitespace' ],
		[ 'query' => 'missing-ref' ],
		// Topic ref: default kind = 'topic', authoritative score recomputed from 24-pt series
		// (ignoring supplied score=1), syncs aq_topics with key minus "topic:".
		[
			'ref'    => 'topic:physics-quantum',
			'query'  => 'quantum physics',
			'series' => $rising,
			'score'  => 1,
		],
		// Cycle ref: default kind = 'cycle', short series falls back to supplied components,
		// does NOT update aq_topics.
		[
			'ref'      => 'cycle:ai-winter',
			'query'    => 'ai winter',
			'series'   => [ 10, 20, 30 ],
			'score'    => 62,
			'recent'   => 30,
			'peak'     => 90,
			'trough'   => 10,
			'band'     => 25,
			'momentum' => -12,
		],
		// Short series with missing components: score defaults to -1, others default to 0.
		[
			'ref'    => 'topic:new-field',
			'series' => [ 5, 10 ],
		],
		// Explicit non-topic kind (discipline): does NOT update aq_topics.
		[
			'ref'    => 'disc:astronomy',
			'kind'   => 'discipline',
			'query'  => 'astronomy',
			'series' => $falling,
		],
	] );

	$eq( $written, 4, 'import_array() skips empty/blank/missing refs and returns count of rows written' );
	$eq( $wpdb->inserts, 4, 'import_array() inserts 4 new rows' );
	$eq( $wpdb->updates, 0, 'import_array() performs 0 updates on fresh refs' );

	$row_topic = $wpdb->trends[1] ?? null;
	$ok(
		is_array( $row_topic )
		&& $row_topic['ref'] === 'topic:physics-quantum'
		&& $row_topic['kind'] === 'topic'
		&& $row_topic['query'] === 'quantum physics'
		&& $row_topic['score'] === 85
		&& $row_topic['recent'] === 80
		&& $row_topic['series'] === wp_json_encode( $rising )
		&& is_int( $row_topic['updated'] ) && $row_topic['updated'] > 0,
		'import_array() defaults topic ref to kind=topic and recomputes authoritative score from series'
	);

	$row_cycle = $wpdb->trends[2] ?? null;
	$ok(
		is_array( $row_cycle )
		&& $row_cycle['ref'] === 'cycle:ai-winter'
		&& $row_cycle['kind'] === 'cycle'
		&& $row_cycle['score'] === 62
		&& $row_cycle['recent'] === 30
		&& $row_cycle['peak'] === 90
		&& $row_cycle['trough'] === 10
		&& $row_cycle['band'] === 25
		&& $row_cycle['momentum'] === -12
		&& $row_cycle['series'] === '[10,20,30]',
		'import_array() defaults cycle: ref to kind=cycle and falls back to supplied components on short series'
	);

	$row_missing = $wpdb->trends[3] ?? null;
	$ok(
		is_array( $row_missing )
		&& $row_missing['ref'] === 'topic:new-field'
		&& $row_missing['kind'] === 'topic'
		&& $row_missing['score'] === -1
		&& $row_missing['recent'] === 0
		&& $row_missing['peak'] === 0
		&& $row_missing['trough'] === 0
		&& $row_missing['band'] === 0
		&& $row_missing['momentum'] === 0,
		'import_array() defaults score to -1 and components to 0 when series is short and fields are missing'
	);

	$row_disc = $wpdb->trends[4] ?? null;
	$ok(
		is_array( $row_disc )
		&& $row_disc['ref'] === 'disc:astronomy'
		&& $row_disc['kind'] === 'discipline'
		&& $row_disc['score'] === 15,
		'import_array() respects explicit kind=discipline'
	);

	$eq(
		$wpdb->topic_updates,
		[
			[ 'topic_key' => 'physics-quantum', 'trend_score' => 85 ],
			[ 'topic_key' => 'new-field', 'trend_score' => -1 ],
		],
		'import_array() updates aq_topics.trend_score only for topic refs, stripping the "topic:" prefix'
	);

	// Re-importing an existing ref updates in place instead of inserting a duplicate.
	$written2 = \AQ\Trends::import_array( [
		[
			'ref'    => 'topic:physics-quantum',
			'query'  => 'quantum mechanics',
			'series' => $falling,
		],
	] );
	$eq( $written2, 1, 'import_array() returns 1 when updating an existing ref' );
	$eq( $wpdb->inserts, 4, 'import_array() does not insert a duplicate row on existing ref' );
	$eq( $wpdb->updates, 1, 'import_array() updates existing ref in place' );
	$eq( $wpdb->trends[1]['query'], 'quantum mechanics', 'import_array() overwrites query on update' );
	$eq( $wpdb->trends[1]['score'], 15, 'import_array() recomputes score on update' );
	$eq(
		$wpdb->topic_updates[2] ?? null,
		[ 'topic_key' => 'physics-quantum', 'trend_score' => 15 ],
		'import_array() pushes updated trend_score to aq_topics on re-import'
	);

	// ── 3. Trends::import_rest() ──────────────────────────────────────────────
	$GLOBALS['T_CAN'] = [];
	$eq(
		\AQ\Trends::import_rest( new T_Rest_Request( [ 'items' => [] ] ) ),
		[ 'error' => 'forbidden', 'message' => 'Operators only', 'status' => 403 ],
		'import_rest() returns 403 forbidden for non-operators'
	);

	$GLOBALS['T_CAN'] = [ 'manage_options' => true ];
	$eq(
		\AQ\Trends::import_rest( new T_Rest_Request( [] ) ),
		[ 'error' => 'bad_request', 'message' => 'items[] required', 'status' => 400 ],
		'import_rest() returns 400 when items param is missing'
	);
	$eq(
		\AQ\Trends::import_rest( new T_Rest_Request( [ 'items' => 'not-an-array' ] ) ),
		[ 'error' => 'bad_request', 'message' => 'items[] required', 'status' => 400 ],
		'import_rest() returns 400 when items param is a string'
	);

	$rest_ok = \AQ\Trends::import_rest( new T_Rest_Request( [
		'items' => [
			[ 'ref' => 'cycle:dotcom', 'series' => $rising ],
		],
	] ) );
	$eq( $rest_ok, [ 'ok' => true, 'imported' => 1 ], 'import_rest() imports valid items[] for operator and returns ok/imported' );

	// ── 4. Trends::get_rest() ─────────────────────────────────────────────────
	$eq(
		\AQ\Trends::get_rest( new T_Rest_Request( [] ) ),
		[ 'error' => 'bad_request', 'message' => 'ref required', 'status' => 400 ],
		'get_rest() returns 400 when ref is missing'
	);
	$eq(
		\AQ\Trends::get_rest( new T_Rest_Request( [ 'ref' => '   ' ] ) ),
		[ 'error' => 'bad_request', 'message' => 'ref required', 'status' => 400 ],
		'get_rest() returns 400 when ref is whitespace-only'
	);

	$eq(
		\AQ\Trends::get_rest( new T_Rest_Request( [ 'ref' => 'topic:unknown' ] ) ),
		[ 'ref' => 'topic:unknown', 'found' => false, 'series' => [] ],
		'get_rest() returns found:false and empty series for unknown ref'
	);

	$got = \AQ\Trends::get_rest( new T_Rest_Request( [ 'ref' => 'cycle:dotcom' ] ) );
	$ok(
		is_array( $got )
		&& $got['found'] === true
		&& $got['ref'] === 'cycle:dotcom'
		&& $got['kind'] === 'cycle'
		&& $got['series'] === $rising
		&& $got['score'] === 85
		&& $got['recent'] === 80
		&& $got['peak'] === 80
		&& $got['trough'] === 20
		&& $got['band'] === 100
		&& $got['momentum'] === 60
		&& is_int( $got['updated'] ) && $got['updated'] > 0,
		'get_rest() decodes series JSON and casts numeric fields to strict ints for stored row'
	);
	$int_keys_ok = true;
	foreach ( [ 'score', 'recent', 'peak', 'trough', 'band', 'momentum', 'updated' ] as $k ) {
		if ( ! isset( $got[ $k ] ) || ! is_int( $got[ $k ] ) ) {
			$int_keys_ok = false;
		}
	}
	$ok( $int_keys_ok, 'get_rest() returns strict int types for all 7 numeric fields (from string DB row)' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
