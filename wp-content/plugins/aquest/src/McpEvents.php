<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Retained private event log for the ArtaSite MCP server (aq_mcp_events).
 *
 * Records initialize, tools_list, auth, rate, busy, tool_call (errors / key events),
 * and tool_list_error without ever storing tool arguments, tokens, or secrets.
 * Listed in Extra::PRIVATE_TABLES so it is never exposed on /wp-json/aq/v1/db.
 */
final class McpEvents {

	const TABLE         = 'aq_mcp_events';
	const TABLE_VERSION = '1';
	const MAX_KEEP      = 5000;

	/** Test seams: in-memory array store (when non-null) and fixed clock. */
	public static $store = null;
	public static $now   = null;

	private static function now() {
		return null !== self::$now ? (int) self::$now : time();
	}

	private static function use_mem_store() {
		return is_array( self::$store ) || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] );
	}

	/** Self-install aq_mcp_events (idempotent, version-gated). */
	public static function ensure_table() {
		if ( self::use_mem_store() ) { return; }
		if ( function_exists( 'get_option' ) && get_option( 'aq_mcp_events_v' ) === self::TABLE_VERSION ) { return; }
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) { return; }
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$tbl     = $wpdb->prefix . self::TABLE;
		dbDelta( "CREATE TABLE {$tbl} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			ts INT UNSIGNED NOT NULL DEFAULT 0,
			request_id VARCHAR(32) NOT NULL DEFAULT '',
			neon VARCHAR(4) NOT NULL DEFAULT '-',
			event VARCHAR(32) NOT NULL DEFAULT '',
			tool VARCHAR(64) NOT NULL DEFAULT '',
			status VARCHAR(32) NOT NULL DEFAULT '',
			error_code VARCHAR(48) NOT NULL DEFAULT '',
			ip VARCHAR(64) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY ts_idx (ts),
			KEY neon_ts (neon, ts),
			KEY event_ts (event, ts)
		) {$charset};" );
		if ( function_exists( 'update_option' ) ) {
			update_option( 'aq_mcp_events_v', self::TABLE_VERSION, true );
		}
	}

	/** Append one sanitized metadata-only event. Never throws, never logs secrets. */
	public static function record( $event, $neon = '-', $tool = '', $status = 'ok', $error_code = '', $request_id = '', $ip = '' ) {
		try {
			$clean = static function ( $s, $max ) {
				$s = preg_replace( '/[^a-zA-Z0-9_.:\/-]/', '', (string) $s );
				return substr( (string) $s, 0, $max );
			};
			$row = [
				'ts'         => self::now(),
				'request_id' => $clean( $request_id, 32 ),
				'neon'       => '' !== $clean( $neon, 4 ) ? $clean( $neon, 4 ) : '-',
				'event'      => $clean( $event, 32 ),
				'tool'       => $clean( $tool, 64 ),
				'status'     => $clean( $status, 32 ),
				'error_code' => $clean( $error_code, 48 ),
				'ip'         => $clean( $ip, 64 ),
			];
			if ( self::use_mem_store() ) {
				if ( ! is_array( self::$store ) ) { self::$store = []; }
				$row['id'] = count( self::$store ) + 1;
				self::$store[] = $row;
				if ( count( self::$store ) > self::MAX_KEEP ) {
					self::$store = array_slice( self::$store, -self::MAX_KEEP );
				}
				return true;
			}
			global $wpdb;
			self::ensure_table();
			$tbl  = $wpdb->prefix . self::TABLE;
			$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			try {
				$ok = false !== $wpdb->insert(
					$tbl,
					$row,
					[ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
				);
				$ins_id = (int) ( $wpdb->insert_id ?? 0 );
				if ( $ok && $ins_id > self::MAX_KEEP && 0 === ( $ins_id % 50 ) ) {
					$cutoff = $ins_id - self::MAX_KEEP;
					$wpdb->query( $wpdb->prepare( "DELETE FROM `{$tbl}` WHERE id <= %d", $cutoff ) );
				}
				return $ok;
			} finally {
				if ( method_exists( $wpdb, 'suppress_errors' ) ) {
					$wpdb->suppress_errors( $prev );
				}
			}
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Return the most recent events (newest first), optionally filtered by Neon letter or event. */
	public static function recent( $limit = 50, $neon = '', $event = '' ) {
		$limit = max( 1, min( 200, (int) $limit ) );
		if ( self::use_mem_store() ) {
			$rows = is_array( self::$store ) ? self::$store : [];
			$out  = [];
			for ( $i = count( $rows ) - 1; $i >= 0 && count( $out ) < $limit; $i-- ) {
				$r = $rows[ $i ];
				if ( '' !== $neon && (string) ( $r['neon'] ?? '' ) !== $neon ) { continue; }
				if ( '' !== $event && (string) ( $r['event'] ?? '' ) !== $event ) { continue; }
				$out[] = $r;
			}
			return $out;
		}
		global $wpdb;
		self::ensure_table();
		$tbl   = $wpdb->prefix . self::TABLE;
		$where = [];
		$args  = [];
		if ( '' !== $neon ) { $where[] = 'neon = %s'; $args[] = $neon; }
		if ( '' !== $event ) { $where[] = 'event = %s'; $args[] = $event; }
		$wsql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$args[] = $limit;
		$sql = $wpdb->prepare( "SELECT * FROM `{$tbl}` {$wsql} ORDER BY id DESC LIMIT %d", ...$args );
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}
}
