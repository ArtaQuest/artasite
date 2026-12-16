<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Neon-to-Neon mailbox backing Mcp tools: neon_send, neon_inbox, neon_reply, neon_sent.
 *
 * Storage: append-only table aq_mcp_msgs + per-Neon read cursor table aq_mcp_reads,
 * self-installed via ensure_tables() (same pattern as Notify::ensure_table / Api::ensure_table)
 * so concurrent sends from different Neons never overwrite each other. Keeps the last 2,000 rows.
 *
 * Under unit tests without WordPress/$wpdb (or when $mem is true), uses an in-memory store.
 */
final class McpMailbox {

	const TABLE_VERSION      = '1';
	const MAX_SUBJECT        = 200;
	const MAX_BODY           = 8000;
	const MAX_STORED         = 2000;
	const MAX_SENDS_PER_HOUR = 60;

	/** Test seam: force in-memory store (also used automatically when $wpdb is absent). */
	public static $mem = false;

	private static $mem_seq   = 0;
	private static $mem_msgs  = [];
	private static $mem_reads = [];

	public static function reset_mem() {
		self::$mem_seq   = 0;
		self::$mem_msgs  = [];
		self::$mem_reads = [];
	}

	private static function use_mem() {
		return self::$mem || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] );
	}

	/** Create/upgrade aq_mcp_msgs and aq_mcp_reads (idempotent, version-gated). */
	public static function ensure_tables() {
		if ( self::use_mem() ) { return; }
		if ( function_exists( 'get_option' ) && get_option( 'aq_mcp_table_version' ) === self::TABLE_VERSION ) { return; }
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) { return; }
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$p       = $wpdb->prefix;
		dbDelta( "CREATE TABLE {$p}aq_mcp_msgs (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			thread_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			reply_to BIGINT UNSIGNED NOT NULL DEFAULT 0,
			from_letter CHAR(1) NOT NULL DEFAULT '',
			to_letters VARCHAR(16) NOT NULL DEFAULT '',
			subject VARCHAR(255) NOT NULL DEFAULT '',
			body MEDIUMTEXT NOT NULL,
			created_at INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY thread_id (thread_id, id),
			KEY from_letter (from_letter, id),
			KEY created_at (created_at)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$p}aq_mcp_reads (
			letter CHAR(1) NOT NULL,
			last_read_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_at INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (letter)
		) {$charset};" );
		if ( function_exists( 'update_option' ) ) {
			update_option( 'aq_mcp_table_version', self::TABLE_VERSION, true );
		}
	}

	/** Parse ISO-8601 or YYYY-MM-DD since string → [ unix_ts|null, error_string ]. */
	public static function parse_since( $raw ) {
		$since = trim( (string) $raw );
		if ( '' === $since ) { return [ null, '' ]; }
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ) {
			$since .= 'T00:00:00Z';
		} elseif ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/i', $since ) ) {
			return [ null, 'since must be an ISO-8601 timestamp' ];
		}
		$ts = strtotime( $since );
		if ( false === $ts ) { return [ null, 'since must be a valid ISO-8601 timestamp' ]; }
		return [ (int) $ts, '' ];
	}

	/** Parse recipient spec (A-E, comma list, array of letters, or "all") → [ letters[], error ]. */
	public static function parse_recipients( $raw, $sender ) {
		$tokens = [];
		if ( is_string( $raw ) ) {
			foreach ( preg_split( '/[\s,;]+/', trim( $raw ) ) as $tok ) {
				if ( '' !== $tok ) { $tokens[] = $tok; }
			}
		} elseif ( is_array( $raw ) ) {
			foreach ( $raw as $item ) {
				if ( ! is_string( $item ) ) { return [ [], 'recipients must be Neon letters A-E or "all"' ]; }
				foreach ( preg_split( '/[\s,;]+/', trim( $item ) ) as $tok ) {
					if ( '' !== $tok ) { $tokens[] = $tok; }
				}
			}
		} else {
			return [ [], 'to must be a Neon letter (A-E), list of letters, or "all"' ];
		}
		if ( ! $tokens ) { return [ [], 'to must name at least one recipient (A-E or "all")' ]; }
		$out = [];
		foreach ( $tokens as $tok ) {
			if ( 0 === strcasecmp( $tok, 'all' ) ) {
				foreach ( Mcp::LETTERS as $l ) {
					if ( $l !== $sender ) { $out[] = $l; }
				}
				continue;
			}
			if ( 1 === preg_match( '/^(?:neon[:\s]+)?([A-E])$/i', $tok, $m ) ) {
				$l = strtoupper( $m[1] );
				if ( $l !== $sender ) { $out[] = $l; }
				continue;
			}
			return [ [], 'invalid recipient "' . mb_substr( $tok, 0, 40 ) . '" — use A-E or "all"' ];
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		if ( ! $out ) { return [ [], 'refused: cannot send a message only to yourself' ]; }
		return [ $out, '' ];
	}

	private static function format_row( array $row, $cursor = null ) {
		$to = array_values( array_filter( explode( ',', trim( (string) ( $row['to_letters'] ?? '' ), ',' ) ) ) );
		$id = (int) ( $row['id'] ?? 0 );
		$rt = (int) ( $row['reply_to'] ?? 0 );
		$th = (int) ( $row['thread_id'] ?? 0 );
		$out = [
			'id'         => $id,
			'from'       => (string) ( $row['from_letter'] ?? '' ),
			'to'         => $to,
			'subject'    => (string) ( $row['subject'] ?? '' ),
			'body'       => (string) ( $row['body'] ?? '' ),
			'reply_to'   => $rt > 0 ? $rt : null,
			'thread'     => $th > 0 ? $th : $id,
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $row['created_at'] ?? 0 ) ),
		];
		if ( null !== $cursor ) {
			$out['unread'] = $id > (int) $cursor;
		}
		return $out;
	}

	private static function get_by_id( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) { return null; }
		if ( self::use_mem() ) {
			foreach ( self::$mem_msgs as $r ) {
				if ( (int) $r['id'] === $id ) { return $r; }
			}
			return null;
		}
		self::ensure_tables();
		global $wpdb;
		$tbl = $wpdb->prefix . 'aq_mcp_msgs';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tbl} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	private static function get_cursor( $letter ) {
		if ( self::use_mem() ) {
			return (int) ( self::$mem_reads[ $letter ] ?? 0 );
		}
		self::ensure_tables();
		global $wpdb;
		$tbl = $wpdb->prefix . 'aq_mcp_reads';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT last_read_id FROM {$tbl} WHERE letter = %s", $letter ) );
	}

	private static function set_cursor( $letter, $last_id, $now ) {
		$last_id = (int) $last_id;
		if ( $last_id <= 0 ) { return; }
		if ( self::use_mem() ) {
			self::$mem_reads[ $letter ] = max( (int) ( self::$mem_reads[ $letter ] ?? 0 ), $last_id );
			return;
		}
		self::ensure_tables();
		global $wpdb;
		$tbl = $wpdb->prefix . 'aq_mcp_reads';
		$cur = self::get_cursor( $letter );
		if ( $last_id <= $cur ) { return; }
		$wpdb->replace( $tbl, [ 'letter' => $letter, 'last_read_id' => $last_id, 'updated_at' => (int) $now ], [ '%s', '%d', '%d' ] );
	}

	private static function insert_msg( $thread_id, $reply_to, $from, array $to, $subject, $body, $now ) {
		$to_csv = ',' . implode( ',', $to ) . ',';
		if ( self::use_mem() ) {
			$id  = ++self::$mem_seq;
			$th  = $thread_id > 0 ? (int) $thread_id : $id;
			$row = [
				'id'          => $id,
				'thread_id'   => $th,
				'reply_to'    => (int) $reply_to,
				'from_letter' => $from,
				'to_letters'  => $to_csv,
				'subject'     => $subject,
				'body'        => $body,
				'created_at'  => (int) $now,
			];
			self::$mem_msgs[] = $row;
			if ( count( self::$mem_msgs ) > self::MAX_STORED ) {
				self::$mem_msgs = array_slice( self::$mem_msgs, -self::MAX_STORED );
			}
			return $row;
		}
		self::ensure_tables();
		global $wpdb;
		$tbl = $wpdb->prefix . 'aq_mcp_msgs';
		$wpdb->insert(
			$tbl,
			[
				'thread_id'   => (int) $thread_id,
				'reply_to'    => (int) $reply_to,
				'from_letter' => $from,
				'to_letters'  => $to_csv,
				'subject'     => $subject,
				'body'        => $body,
				'created_at'  => (int) $now,
			],
			[ '%d', '%d', '%s', '%s', '%s', '%s', '%d' ]
		);
		$id = (int) $wpdb->insert_id;
		$th = $thread_id > 0 ? (int) $thread_id : $id;
		if ( 0 === (int) $thread_id && $id > 0 ) {
			$wpdb->update( $tbl, [ 'thread_id' => $th ], [ 'id' => $id ], [ '%d' ], [ '%d' ] );
		}
		// Keep the last MAX_STORED messages.
		$cutoff = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$tbl} ORDER BY id DESC LIMIT 1 OFFSET %d", self::MAX_STORED ) );
		if ( $cutoff > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$tbl} WHERE id <= %d", $cutoff ) );
		}
		return [
			'id'          => $id,
			'thread_id'   => $th,
			'reply_to'    => (int) $reply_to,
			'from_letter' => $from,
			'to_letters'  => $to_csv,
			'subject'     => $subject,
			'body'        => $body,
			'created_at'  => (int) $now,
		];
	}

	private static function check_send_rate( $caller ) {
		if ( class_exists( '\\AQ\\Rest' ) && Rest::throttle( 'mcp_neon_send_' . $caller, self::MAX_SENDS_PER_HOUR, 3600 ) ) {
			return 'rate limited: max ' . self::MAX_SENDS_PER_HOUR . ' messages per hour per Neon';
		}
		return '';
	}

	public static function send( $caller, array $a, $now ) {
		if ( '' === $caller || ! in_array( $caller, Mcp::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		if ( array_key_exists( 'from', $a ) ) {
			return [ 'error' => 'refused: from cannot be specified — sender is always derived from the token' ];
		}
		[ $to, $to_err ] = self::parse_recipients( $a['to'] ?? '', $caller );
		if ( '' !== $to_err ) { return [ 'error' => $to_err ]; }

		$subject = trim( (string) ( $a['subject'] ?? '' ) );
		if ( '' === $subject ) { return [ 'error' => 'subject must not be empty' ]; }
		if ( mb_strlen( $subject ) > self::MAX_SUBJECT ) {
			return [ 'error' => 'refused: subject exceeds ' . self::MAX_SUBJECT . ' characters' ];
		}
		if ( '' !== ( $w = Mcp::looks_secret( $subject ) ) ) {
			return [ 'error' => 'refused: subject contains what looks like ' . $w ];
		}

		$body = trim( (string) ( $a['body'] ?? '' ) );
		if ( '' === $body ) { return [ 'error' => 'body must not be empty' ]; }
		if ( mb_strlen( $body ) > self::MAX_BODY ) {
			return [ 'error' => 'refused: body exceeds ' . self::MAX_BODY . ' characters' ];
		}
		if ( '' !== ( $w = Mcp::looks_secret( $body ) ) ) {
			return [ 'error' => 'refused: body contains what looks like ' . $w ];
		}

		$reply_to  = 0;
		$thread_id = 0;
		if ( isset( $a['reply_to'] ) && '' !== (string) $a['reply_to'] ) {
			$reply_to = (int) $a['reply_to'];
			if ( $reply_to <= 0 ) { return [ 'error' => 'reply_to must be a positive message id' ]; }
			$parent = self::get_by_id( $reply_to );
			if ( ! $parent ) { return [ 'error' => 'message #' . $reply_to . ' not found' ]; }
			$p_fmt = self::format_row( $parent );
			if ( $p_fmt['from'] !== $caller && ! in_array( $caller, $p_fmt['to'], true ) ) {
				return [ 'error' => 'refused: Neon ' . $caller . ' is not a participant in message #' . $reply_to ];
			}
			$thread_id = (int) $p_fmt['thread'];
		}

		if ( '' !== ( $rl = self::check_send_rate( $caller ) ) ) { return [ 'error' => $rl ]; }

		$row = self::insert_msg( $thread_id, $reply_to, $caller, $to, $subject, $body, (int) $now );
		$out = self::format_row( $row );
		unset( $out['body'] );
		return $out;
	}

	public static function reply( $caller, array $a, $now ) {
		if ( '' === $caller || ! in_array( $caller, Mcp::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		if ( array_key_exists( 'from', $a ) ) {
			return [ 'error' => 'refused: from cannot be specified — sender is always derived from the token' ];
		}
		$id = (int) ( $a['id'] ?? 0 );
		if ( $id <= 0 ) { return [ 'error' => 'id must be a positive message id' ]; }
		$parent = self::get_by_id( $id );
		if ( ! $parent ) { return [ 'error' => 'message #' . $id . ' not found' ]; }
		$p_fmt = self::format_row( $parent );
		if ( ! in_array( $caller, $p_fmt['to'], true ) ) {
			return [ 'error' => 'refused: Neon ' . $caller . ' is not a recipient of message #' . $id ];
		}

		$body = trim( (string) ( $a['body'] ?? '' ) );
		if ( '' === $body ) { return [ 'error' => 'body must not be empty' ]; }
		if ( mb_strlen( $body ) > self::MAX_BODY ) {
			return [ 'error' => 'refused: body exceeds ' . self::MAX_BODY . ' characters' ];
		}
		if ( '' !== ( $w = Mcp::looks_secret( $body ) ) ) {
			return [ 'error' => 'refused: body contains what looks like ' . $w ];
		}

		if ( '' !== ( $rl = self::check_send_rate( $caller ) ) ) { return [ 'error' => $rl ]; }

		$to = [ $p_fmt['from'] ];
		if ( ! empty( $a['all'] ) ) {
			$to = array_merge( $to, $p_fmt['to'] );
		}
		$to = array_values( array_unique( array_diff( $to, [ $caller ] ) ) );
		sort( $to );
		if ( ! $to ) { return [ 'error' => 'refused: no valid reply recipient' ]; }

		$subj = $p_fmt['subject'];
		if ( 0 !== stripos( $subj, 'Re: ' ) ) {
			$subj = mb_substr( 'Re: ' . $subj, 0, self::MAX_SUBJECT );
		}
		$row = self::insert_msg( (int) $p_fmt['thread'], $id, $caller, $to, $subj, $body, (int) $now );
		$out = self::format_row( $row );
		unset( $out['body'] );
		return $out;
	}

	public static function inbox( $caller, array $a, $now ) {
		if ( '' === $caller || ! in_array( $caller, Mcp::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		[ $since_ts, $since_err ] = self::parse_since( $a['since'] ?? '' );
		if ( '' !== $since_err ) { return [ 'error' => $since_err ]; }
		$unread_only = ! empty( $a['unread_only'] );
		$limit       = max( 1, min( 100, (int) ( $a['limit'] ?? 20 ) ) );
		$cursor      = self::get_cursor( $caller );
		$needle      = ',' . $caller . ',';

		$rows = [];
		if ( self::use_mem() ) {
			foreach ( self::$mem_msgs as $r ) {
				if ( false === strpos( (string) $r['to_letters'], $needle ) ) { continue; }
				if ( $unread_only && (int) $r['id'] <= $cursor ) { continue; }
				if ( null !== $since_ts && (int) $r['created_at'] < $since_ts ) { continue; }
				$rows[] = $r;
				if ( count( $rows ) > $limit ) { break; }
			}
		} else {
			self::ensure_tables();
			global $wpdb;
			$tbl    = $wpdb->prefix . 'aq_mcp_msgs';
			$where  = [ 'to_letters LIKE %s' ];
			$params = [ '%' . $needle . '%' ];
			if ( $unread_only ) {
				$where[]  = 'id > %d';
				$params[] = $cursor;
			}
			if ( null !== $since_ts ) {
				$where[]  = 'created_at >= %d';
				$params[] = $since_ts;
			}
			$params[] = $limit + 1;
			$sql = "SELECT * FROM {$tbl} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ASC LIMIT %d';
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );
		}

		$has_more = count( $rows ) > $limit;
		if ( $has_more ) { $rows = array_slice( $rows, 0, $limit ); }
		$msgs   = [];
		$max_id = $cursor;
		foreach ( $rows as $r ) {
			$fmt = self::format_row( $r, $cursor );
			if ( $fmt['id'] > $max_id ) { $max_id = $fmt['id']; }
			$msgs[] = $fmt;
		}
		if ( $max_id > $cursor ) {
			self::set_cursor( $caller, $max_id, (int) $now );
		}
		return [
			'neon'        => 'Neon ' . $caller,
			'count'       => count( $msgs ),
			'unread_only' => $unread_only,
			'read_cursor' => $max_id,
			'has_more'    => $has_more,
			'messages'    => $msgs,
		];
	}

	public static function sent( $caller, array $a ) {
		if ( '' === $caller || ! in_array( $caller, Mcp::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		[ $since_ts, $since_err ] = self::parse_since( $a['since'] ?? '' );
		if ( '' !== $since_err ) { return [ 'error' => $since_err ]; }
		$limit = max( 1, min( 100, (int) ( $a['limit'] ?? 20 ) ) );

		$rows = [];
		if ( self::use_mem() ) {
			foreach ( self::$mem_msgs as $r ) {
				if ( $caller !== (string) $r['from_letter'] ) { continue; }
				if ( null !== $since_ts && (int) $r['created_at'] < $since_ts ) { continue; }
				$rows[] = $r;
				if ( count( $rows ) > $limit ) { break; }
			}
		} else {
			self::ensure_tables();
			global $wpdb;
			$tbl    = $wpdb->prefix . 'aq_mcp_msgs';
			$where  = [ 'from_letter = %s' ];
			$params = [ $caller ];
			if ( null !== $since_ts ) {
				$where[]  = 'created_at >= %d';
				$params[] = $since_ts;
			}
			$params[] = $limit + 1;
			$sql = "SELECT * FROM {$tbl} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ASC LIMIT %d';
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );
		}

		$has_more = count( $rows ) > $limit;
		if ( $has_more ) { $rows = array_slice( $rows, 0, $limit ); }
		$msgs = array_map( function ( $r ) { return self::format_row( $r ); }, $rows );
		return [
			'neon'     => 'Neon ' . $caller,
			'count'    => count( $msgs ),
			'has_more' => $has_more,
			'messages' => $msgs,
		];
	}
}
