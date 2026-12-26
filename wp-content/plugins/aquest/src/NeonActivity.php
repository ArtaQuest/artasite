<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Neon MCP activity telemetry & Admin Dev Dashboard API (issue #320, #352).
 *
 * Records per-Neon (A–F) MCP tool call counts, byte volumes, and estimated token
 * production into an hourly rollup table (`aq_neon_activity`). Never logs raw
 * arguments, file contents, or secrets — only counts and metadata.
 *
 * Endpoint (admin-only, manage_options, cookie session only):
 *   GET /wp-json/aq/v1/studio/neon-activity?range=24h|7d|30d
 */
final class NeonActivity {

	const TABLE            = 'aq_neon_activity';
	const TABLE_VERSION    = '1';
	const LETTERS          = [ 'A', 'B', 'C', 'D', 'E', 'F' ];
	const RANGES           = [ '24h' => 24, '7d' => 168, '30d' => 720 ];
	const IDLE_THRESHOLD_S = 3600; // 60 minutes

	/** Test seams: fixed unix clock and in-memory rollup store (array when active). */
	public static $now   = null;
	public static $store = null;

	/** Current unix timestamp (respects test seam). */
	public static function now() {
		return null !== self::$now ? (int) self::$now : time();
	}

	/** Estimate tokens from UTF-8 byte length using ceil(bytes / 4). */
	public static function estimate_tokens( $bytes ) {
		$b = max( 0, (int) $bytes );
		return 0 === $b ? 0 : (int) ceil( $b / 4 );
	}

	/** Measure payload size in bytes without retaining any content. */
	public static function payload_bytes( $value ) {
		if ( null === $value || '' === $value || [] === $value ) {
			return 0;
		}
		if ( is_string( $value ) ) {
			return strlen( $value );
		}
		$enc = function_exists( 'wp_json_encode' )
			? wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			: json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $enc ) || '' === $enc || '{}' === $enc || '[]' === $enc ) {
			return 0;
		}
		return strlen( $enc );
	}

	/** Align a unix timestamp down to the start of its UTC hour. */
	public static function hour_bucket( $ts ) {
		$t = max( 0, (int) $ts );
		return (int) ( floor( $t / 3600 ) * 3600 );
	}

	/** Normalise a requested range string into one of 24h, 7d, 30d. */
	public static function normalize_range( $range ) {
		$r = strtolower( trim( (string) $range ) );
		return isset( self::RANGES[ $r ] ) ? $r : '24h';
	}

	private static function use_mem_store() {
		return is_array( self::$store ) || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] );
	}

	/** Self-install aq_neon_activity (idempotent, version-gated; same pattern as Mcp/Notify). */
	public static function ensure_table() {
		if ( self::use_mem_store() ) { return; }
		if ( function_exists( 'get_option' ) && get_option( 'aq_neon_activity_v' ) === self::TABLE_VERSION ) { return; }
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) { return; }
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$tbl     = $wpdb->prefix . self::TABLE;
		dbDelta( "CREATE TABLE {$tbl} (
			hour_ts INT UNSIGNED NOT NULL DEFAULT 0,
			neon CHAR(1) NOT NULL DEFAULT '',
			tool VARCHAR(64) NOT NULL DEFAULT '',
			calls INT UNSIGNED NOT NULL DEFAULT 0,
			ok_calls INT UNSIGNED NOT NULL DEFAULT 0,
			err_calls INT UNSIGNED NOT NULL DEFAULT 0,
			input_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
			output_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
			input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
			output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_ts INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (hour_ts, neon, tool),
			KEY neon_hour (neon, hour_ts),
			KEY neon_last (neon, last_ts)
		) {$charset};" );
		if ( function_exists( 'update_option' ) ) {
			update_option( 'aq_neon_activity_v', self::TABLE_VERSION, true );
		}
	}

	/**
	 * Fail-safe telemetry recorder called from Mcp::call().
	 *
	 * Output tokens = tokens produced by the Neon in tool arguments ($args).
	 * Input tokens  = tokens returned to the Neon in tool responses ($result_text).
	 * Raw arguments, file contents, and secrets are NEVER stored or logged.
	 */
	public static function record( $letter, $tool, $ok, $args = [], $result_text = '', $ts = null ) {
		try {
			$neon = strtoupper( trim( (string) $letter ) );
			if ( ! in_array( $neon, self::LETTERS, true ) ) {
				return false;
			}
			$clean_tool = substr( (string) preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $tool ), 0, 64 );
			if ( '' === $clean_tool ) {
				$clean_tool = 'unknown';
			}
			$now           = null !== $ts ? (int) $ts : self::now();
			$hour_ts       = self::hour_bucket( $now );
			$is_ok         = $ok ? 1 : 0;
			$is_err        = $ok ? 0 : 1;
			$output_bytes  = self::payload_bytes( $args );
			$input_bytes   = self::payload_bytes( $result_text );
			$output_tokens = self::estimate_tokens( $output_bytes );
			$input_tokens  = self::estimate_tokens( $input_bytes );

			if ( self::use_mem_store() ) {
				if ( ! is_array( self::$store ) ) { self::$store = []; }
				$key = $hour_ts . '|' . $neon . '|' . $clean_tool;
				if ( ! isset( self::$store[ $key ] ) ) {
					self::$store[ $key ] = [
						'hour_ts'       => $hour_ts,
						'neon'          => $neon,
						'tool'          => $clean_tool,
						'calls'         => 0,
						'ok_calls'      => 0,
						'err_calls'     => 0,
						'input_bytes'   => 0,
						'output_bytes'  => 0,
						'input_tokens'  => 0,
						'output_tokens' => 0,
						'last_ts'       => 0,
					];
				}
				self::$store[ $key ]['calls']         += 1;
				self::$store[ $key ]['ok_calls']      += $is_ok;
				self::$store[ $key ]['err_calls']     += $is_err;
				self::$store[ $key ]['input_bytes']   += $input_bytes;
				self::$store[ $key ]['output_bytes']  += $output_bytes;
				self::$store[ $key ]['input_tokens']  += $input_tokens;
				self::$store[ $key ]['output_tokens'] += $output_tokens;
				if ( $now > self::$store[ $key ]['last_ts'] ) {
					self::$store[ $key ]['last_ts'] = $now;
				}
				return true;
			}

			global $wpdb;
			self::ensure_table();
			$tbl  = $wpdb->prefix . self::TABLE;
			$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			try {
				$sql = $wpdb->prepare(
					"INSERT INTO `{$tbl}`
						(hour_ts, neon, tool, calls, ok_calls, err_calls, input_bytes, output_bytes, input_tokens, output_tokens, last_ts)
					 VALUES (%d, %s, %s, 1, %d, %d, %d, %d, %d, %d, %d)
					 ON DUPLICATE KEY UPDATE
						calls = calls + 1,
						ok_calls = ok_calls + VALUES(ok_calls),
						err_calls = err_calls + VALUES(err_calls),
						input_bytes = input_bytes + VALUES(input_bytes),
						output_bytes = output_bytes + VALUES(output_bytes),
						input_tokens = input_tokens + VALUES(input_tokens),
						output_tokens = output_tokens + VALUES(output_tokens),
						last_ts = GREATEST(last_ts, VALUES(last_ts))",
					$hour_ts, $neon, $clean_tool, $is_ok, $is_err, $input_bytes, $output_bytes, $input_tokens, $output_tokens, $now
				);
				$res = $wpdb->query( $sql );
				return false !== $res;
			} finally {
				if ( method_exists( $wpdb, 'suppress_errors' ) ) {
					$wpdb->suppress_errors( $prev );
				}
			}
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Register the admin-only REST route on rest_api_init. */
	public static function register_rest() {
		if ( ! function_exists( 'register_rest_route' ) ) { return; }
		register_rest_route( 'aq/v1', '/studio/neon-activity', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'dashboard' ],
			'permission_callback' => [ __CLASS__, 'permission_check' ],
		] );
	}

	/**
	 * Strict admin-only auth check:
	 *  - signed-out user → 401
	 *  - API token or non-admin user → 403
	 *  - signed-in admin (manage_options) → true
	 */
	public static function permission_check() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return new \WP_Error( 'unauthorized', 'Sign in required.', [ 'status' => 401 ] );
		}
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return new \WP_Error( 'forbidden', 'Admin session required.', [ 'status' => 403 ] );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'forbidden', 'Admins only.', [ 'status' => 403 ] );
		}
		return true;
	}

	/** GET /wp-json/aq/v1/studio/neon-activity?range=24h|7d|30d */
	public static function dashboard( $req = null ) {
		$perm = self::permission_check();
		if ( true !== $perm ) {
			$status = 403;
			$code   = 'forbidden';
			$msg    = 'Admins only.';
			if ( is_object( $perm ) && method_exists( $perm, 'get_error_code' ) ) {
				$code = (string) $perm->get_error_code();
				$msg  = (string) $perm->get_error_message();
				$data = $perm->get_error_data();
				if ( is_array( $data ) && isset( $data['status'] ) ) {
					$status = (int) $data['status'];
				} elseif ( is_int( $data ) ) {
					$status = $data;
				}
			}
			$res = new \WP_REST_Response( [ 'error' => $code, 'message' => $msg ], $status );
			$res->header( 'Cache-Control', 'private, no-store' );
			return $res;
		}

		$raw_range = '';
		if ( is_object( $req ) && method_exists( $req, 'get_param' ) ) {
			$raw_range = (string) $req->get_param( 'range' );
		} elseif ( is_array( $req ) && isset( $req['range'] ) ) {
			$raw_range = (string) $req['range'];
		}
		$range   = self::normalize_range( $raw_range );
		$now     = self::now();
		$hours   = self::RANGES[ $range ];
		$to_ts   = self::hour_bucket( $now );
		$from_ts = $to_ts - ( $hours - 1 ) * 3600;
		$min_ts  = min( $from_ts, $to_ts - 23 * 3600 ); // always cover at least 24h for tokens_24h

		[ $rows, $last_seen ] = self::load_rows( $min_ts );
		$payload = self::aggregate( $rows, $range, $now, self::IDLE_THRESHOLD_S, $last_seen );

		$res = new \WP_REST_Response( $payload, 200 );
		$res->header( 'Cache-Control', 'private, no-store' );
		return $res;
	}

	/** Load rollup rows >= $min_ts plus all-time last_ts per Neon. */
	private static function load_rows( $min_ts ) {
		$last_seen = [];
		if ( self::use_mem_store() ) {
			$rows = [];
			foreach ( (array) self::$store as $r ) {
				if ( ! is_array( $r ) ) { continue; }
				$n  = strtoupper( (string) ( $r['neon'] ?? '' ) );
				$lt = (int) ( $r['last_ts'] ?? 0 );
				if ( in_array( $n, self::LETTERS, true ) && $lt > ( $last_seen[ $n ] ?? 0 ) ) {
					$last_seen[ $n ] = $lt;
				}
				if ( (int) ( $r['hour_ts'] ?? 0 ) >= $min_ts ) {
					$rows[] = $r;
				}
			}
			return [ $rows, $last_seen ];
		}

		global $wpdb;
		self::ensure_table();
		$tbl  = $wpdb->prefix . self::TABLE;
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		try {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT hour_ts, neon, tool, calls, ok_calls, err_calls, input_bytes, output_bytes, input_tokens, output_tokens, last_ts
					   FROM `{$tbl}`
					  WHERE hour_ts >= %d
					  ORDER BY hour_ts ASC",
					(int) $min_ts
				),
				ARRAY_A
			);
			$seen_rows = $wpdb->get_results(
				"SELECT neon, MAX(last_ts) AS last_ts FROM `{$tbl}` GROUP BY neon",
				ARRAY_A
			);
			if ( is_array( $seen_rows ) ) {
				foreach ( $seen_rows as $sr ) {
					$n = strtoupper( (string) ( $sr['neon'] ?? '' ) );
					if ( in_array( $n, self::LETTERS, true ) ) {
						$last_seen[ $n ] = (int) ( $sr['last_ts'] ?? 0 );
					}
				}
			}
			return [ is_array( $rows ) ? $rows : [], $last_seen ];
		} finally {
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}
		}
	}

	/**
	 * Aggregate rollup rows into the Dev Dashboard response payload.
	 * Pure function so it can be unit-tested deterministically without a DB.
	 */
	public static function aggregate( array $rows, $range = '24h', $now = null, $idle_threshold_s = null, array $last_seen_override = [] ) {
		$range            = self::normalize_range( $range );
		$hours            = self::RANGES[ $range ];
		$now              = null !== $now ? (int) $now : self::now();
		$idle_threshold_s = null !== $idle_threshold_s ? max( 60, (int) $idle_threshold_s ) : self::IDLE_THRESHOLD_S;
		$to_ts            = self::hour_bucket( $now );
		$from_ts          = $to_ts - ( $hours - 1 ) * 3600;
		$day_from_ts      = $to_ts - 23 * 3600;

		// Pre-seed every hour bucket in [from_ts .. to_ts] so charts have a continuous timeline.
		$buckets = [];
		for ( $i = 0; $i < $hours; $i++ ) {
			$h = $from_ts + $i * 3600;
			$buckets[ $h ] = [
				'hour_ts'        => $h,
				'iso'            => gmdate( 'Y-m-d\TH:00:00\Z', $h ),
				'total_tokens'   => 0,
				'output_tokens'  => 0,
				'input_tokens'   => 0,
				'calls'          => 0,
				'errors'         => 0,
				'by_neon'        => array_fill_keys( self::LETTERS, 0 ),
				'by_neon_output' => array_fill_keys( self::LETTERS, 0 ),
			];
		}

		// Per-Neon accumulators.
		$neon_acc = [];
		foreach ( self::LETTERS as $l ) {
			$neon_acc[ $l ] = [
				'current_tokens' => 0,
				'tokens_24h'     => 0,
				'total_tokens'   => 0,
				'output_tokens'  => 0,
				'input_tokens'   => 0,
				'calls'          => 0,
				'errors'         => 0,
				'last_active_ts' => (int) ( $last_seen_override[ $l ] ?? 0 ),
				'tools'          => [],
			];
		}

		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) ) { continue; }
			$neon = strtoupper( (string) ( $r['neon'] ?? '' ) );
			if ( ! isset( $neon_acc[ $neon ] ) ) { continue; }
			$h        = self::hour_bucket( (int) ( $r['hour_ts'] ?? 0 ) );
			$tool     = (string) ( $r['tool'] ?? 'unknown' );
			$calls    = max( 0, (int) ( $r['calls'] ?? 0 ) );
			$errs     = max( 0, (int) ( $r['err_calls'] ?? 0 ) );
			$in_tok   = max( 0, (int) ( $r['input_tokens'] ?? 0 ) );
			$out_tok  = max( 0, (int) ( $r['output_tokens'] ?? 0 ) );
			$tot_tok  = $in_tok + $out_tok;
			$last_ts  = max( 0, (int) ( $r['last_ts'] ?? 0 ) );

			if ( $last_ts > $neon_acc[ $neon ]['last_active_ts'] ) {
				$neon_acc[ $neon ]['last_active_ts'] = $last_ts;
			}
			if ( $h >= $day_from_ts && $h <= $to_ts ) {
				$neon_acc[ $neon ]['tokens_24h'] += $tot_tok;
			}
			if ( $h === $to_ts ) {
				$neon_acc[ $neon ]['current_tokens'] += $tot_tok;
			}
			if ( isset( $buckets[ $h ] ) ) {
				$buckets[ $h ]['total_tokens']           += $tot_tok;
				$buckets[ $h ]['output_tokens']          += $out_tok;
				$buckets[ $h ]['input_tokens']           += $in_tok;
				$buckets[ $h ]['calls']                  += $calls;
				$buckets[ $h ]['errors']                 += $errs;
				$buckets[ $h ]['by_neon'][ $neon ]       += $tot_tok;
				$buckets[ $h ]['by_neon_output'][ $neon ] += $out_tok;

				$neon_acc[ $neon ]['total_tokens']  += $tot_tok;
				$neon_acc[ $neon ]['output_tokens'] += $out_tok;
				$neon_acc[ $neon ]['input_tokens']  += $in_tok;
				$neon_acc[ $neon ]['calls']         += $calls;
				$neon_acc[ $neon ]['errors']        += $errs;

				if ( ! isset( $neon_acc[ $neon ]['tools'][ $tool ] ) ) {
					$neon_acc[ $neon ]['tools'][ $tool ] = [ 'tool' => $tool, 'calls' => 0, 'tokens' => 0, 'errors' => 0 ];
				}
				$neon_acc[ $neon ]['tools'][ $tool ]['calls']  += $calls;
				$neon_acc[ $neon ]['tools'][ $tool ]['tokens'] += $tot_tok;
				$neon_acc[ $neon ]['tools'][ $tool ]['errors'] += $errs;
			}
		}

		$neons         = [];
		$idle_neons    = [];
		$tot_tokens    = 0;
		$tot_output    = 0;
		$tot_input     = 0;
		$tot_24h       = 0;
		$tot_cur       = 0;
		$tot_calls     = 0;
		$tot_errors    = 0;
		$sum_x         = 0.0;
		$sum_x2        = 0.0;

		foreach ( self::LETTERS as $l ) {
			$a         = $neon_acc[ $l ];
			$last_ts   = (int) $a['last_active_ts'];
			$idle_sec  = $last_ts > 0 ? max( 0, $now - $last_ts ) : null;
			$is_idle   = ( null === $idle_sec ) || ( $idle_sec > $idle_threshold_s );
			if ( $is_idle ) {
				$idle_neons[] = $l;
			}

			$tools = array_values( $a['tools'] );
			usort( $tools, function ( $x, $y ) {
				if ( $x['calls'] !== $y['calls'] ) { return $y['calls'] <=> $x['calls']; }
				if ( $x['tokens'] !== $y['tokens'] ) { return $y['tokens'] <=> $x['tokens']; }
				return strcmp( $x['tool'], $y['tool'] );
			} );

			$calls      = (int) $a['calls'];
			$errors     = (int) $a['errors'];
			$error_rate = $calls > 0 ? round( $errors / $calls, 4 ) : 0.0;

			$neons[] = [
				'letter'                  => $l,
				'label'                   => 'Neon ' . $l,
				'current_tokens_per_hour' => (int) $a['current_tokens'],
				'avg_tokens_per_hour'     => round( $a['total_tokens'] / $hours, 1 ),
				'tokens_24h'              => (int) $a['tokens_24h'],
				'total_tokens'            => (int) $a['total_tokens'],
				'output_tokens'           => (int) $a['output_tokens'],
				'input_tokens'            => (int) $a['input_tokens'],
				'calls'                   => $calls,
				'calls_per_hour'          => round( $calls / $hours, 2 ),
				'errors'                  => $errors,
				'error_rate'              => $error_rate,
				'last_active_ts'          => $last_ts,
				'last_active_iso'         => $last_ts > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $last_ts ) : null,
				'idle_seconds'            => $idle_sec,
				'idle'                    => $is_idle,
				'top_tools'               => array_slice( $tools, 0, 5 ),
			];

			$tot_tokens += (int) $a['total_tokens'];
			$tot_output += (int) $a['output_tokens'];
			$tot_input  += (int) $a['input_tokens'];
			$tot_24h    += (int) $a['tokens_24h'];
			$tot_cur    += (int) $a['current_tokens'];
			$tot_calls  += $calls;
			$tot_errors += $errors;

			$x       = (float) $a['total_tokens'];
			$sum_x  += $x;
			$sum_x2 += $x * $x;
		}

		// Jain's fairness index across the 6 Neons (0 when no activity, 1.0 when perfectly balanced).
		$n_neons    = count( self::LETTERS );
		$uniformity = ( $sum_x > 0 && $sum_x2 > 0 )
			? round( ( $sum_x * $sum_x ) / ( $n_neons * $sum_x2 ), 4 )
			: 0.0;
		$active_cnt = $n_neons - count( $idle_neons );
		$h_status   = 0 === $active_cnt ? 'idle' : ( count( $idle_neons ) > 0 ? 'warn' : 'ok' );

		return [
			'range'              => $range,
			'hours'              => $hours,
			'now'                => $now,
			'from_ts'            => $from_ts,
			'to_ts'              => $to_ts,
			'idle_threshold_min' => (int) round( $idle_threshold_s / 60 ),
			'series'             => array_values( $buckets ),
			'neons'              => $neons,
			'totals'             => [
				'tokens'                  => $tot_tokens,
				'output_tokens'           => $tot_output,
				'input_tokens'            => $tot_input,
				'tokens_24h'              => $tot_24h,
				'current_tokens_per_hour' => $tot_cur,
				'calls'                   => $tot_calls,
				'errors'                  => $tot_errors,
				'error_rate'              => $tot_calls > 0 ? round( $tot_errors / $tot_calls, 4 ) : 0.0,
			],
			'health'             => [
				'status'             => $h_status,
				'active_count'       => $active_cnt,
				'total_count'        => $n_neons,
				'idle_neons'         => $idle_neons,
				'idle_threshold_min' => (int) round( $idle_threshold_s / 60 ),
				'uniformity'         => $uniformity,
			],
		];
	}
}
