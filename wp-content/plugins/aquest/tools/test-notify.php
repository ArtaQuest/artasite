<?php
/**
 * Standalone unit tests for AQ\Notify:
 *   push(), push_mail(), mail(), mail_allowed() cap, list(), and mark_read().
 *
 *   php wp-content/plugins/aquest/tools/test-notify.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class Data {
		public static function t( $name ) {
			return 'wp_' . $name;
		}
		public static function now() {
			return (int) $GLOBALS['T_NOW'];
		}
		public static function insert( $table, array $row ) {
			$GLOBALS['T_NEXT_ID']++;
			$row['id'] = $GLOBALS['T_NEXT_ID'];
			$GLOBALS['T_ROWS'][] = $row;
			return $row['id'];
		}
		public static function col( $sql, $args = [] ) {
			if ( false !== strpos( $sql, 'SELECT 1 FROM ' ) && false !== strpos( $sql, 'WHERE user_id = %d AND ref = %s' ) ) {
				$uid = (int) ( $args[0] ?? 0 );
				$ref = (string) ( $args[1] ?? '' );
				foreach ( $GLOBALS['T_ROWS'] as $r ) {
					if ( (int) $r['user_id'] === $uid && (string) $r['ref'] === $ref ) {
						return '1';
					}
				}
				return null;
			}
			if ( false !== strpos( $sql, 'SELECT COUNT(*) FROM ' ) && false !== strpos( $sql, 'WHERE user_id = %d AND `read` = 0' ) ) {
				$uid = (int) ( $args[0] ?? 0 );
				$n   = 0;
				foreach ( $GLOBALS['T_ROWS'] as $r ) {
					if ( (int) $r['user_id'] === $uid && (int) $r['read'] === 0 ) {
						$n++;
					}
				}
				return (string) $n;
			}
			throw new \RuntimeException( 'Unexpected Data::col SQL: ' . $sql );
		}
		public static function all( $sql, $args = [] ) {
			if ( false !== strpos( $sql, 'WHERE user_id = %d ORDER BY id DESC LIMIT 30' ) ) {
				$uid  = (int) ( $args[0] ?? 0 );
				$rows = array_values( array_filter( $GLOBALS['T_ROWS'], static fn( $r ) => (int) $r['user_id'] === $uid ) );
				usort( $rows, static fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
				return array_slice( $rows, 0, 30 );
			}
			throw new \RuntimeException( 'Unexpected Data::all SQL: ' . $sql );
		}
	}

	final class Mailer {
		public static function send( $tpl, $to, $vars = [] ) {
			$GLOBALS['T_MAILS'][] = [
				'tpl'  => (string) $tpl,
				'to'   => (string) $to,
				'vars' => $vars,
			];
			if ( null !== $GLOBALS['T_MAILER_THROW'] ) {
				throw new \RuntimeException( (string) $GLOBALS['T_MAILER_THROW'] );
			}
			return (bool) $GLOBALS['T_MAILER_RET'];
		}
	}

	final class Rest {
		public static function uid() {
			return (int) $GLOBALS['T_UID'];
		}
		public static function pint( $req, $key, $default = 0 ) {
			return ( is_array( $req ) && isset( $req[ $key ] ) ) ? (int) $req[ $key ] : (int) $default;
		}
		public static function err( $code, $msg, $status = 400 ) {
			return [
				'error'   => true,
				'code'    => (string) $code,
				'message' => (string) $msg,
				'status'  => (int) $status,
			];
		}
	}

	final class Arta {
		public static function display_mentions( $s ) {
			return preg_replace( '/@artabot\b/i', 'Arta', (string) $s );
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_NOW']            = 1700000000;
	$GLOBALS['T_NEXT_ID']        = 0;
	$GLOBALS['T_ROWS']           = [];
	$GLOBALS['T_MAILS']          = [];
	$GLOBALS['T_MAILER_RET']     = true;
	$GLOBALS['T_MAILER_THROW']   = null;
	$GLOBALS['T_UID']            = 0;
	$GLOBALS['T_META']           = [];
	$GLOBALS['T_USERS']          = [];
	$GLOBALS['T_TRANSIENTS']     = [];
	$GLOBALS['T_TRANSIENT_TTLS'] = [];

	$GLOBALS['wpdb'] = new class {
		public $prefix = 'wp_';
		public function update( $table, array $data, array $where ) {
			if ( 'wp_aq_notifications' !== $table ) {
				return 0;
			}
			$hits = 0;
			foreach ( $GLOBALS['T_ROWS'] as &$r ) {
				if ( (int) $r['id'] === (int) $where['id'] && (int) $r['user_id'] === (int) $where['user_id'] ) {
					foreach ( $data as $k => $v ) {
						$r[ $k ] = $v;
					}
					$hits++;
				}
			}
			unset( $r );
			return $hits;
		}
		public function prepare( $sql, ...$args ) {
			return vsprintf( $sql, $args );
		}
		public function query( $sql ) {
			if ( preg_match( '/UPDATE\s+wp_aq_notifications\s+SET\s+`read`\s*=\s*1\s+WHERE\s+user_id\s*=\s*(\d+)\s+AND\s+`read`\s*=\s*0/i', (string) $sql, $m ) ) {
				$uid  = (int) $m[1];
				$hits = 0;
				foreach ( $GLOBALS['T_ROWS'] as &$r ) {
					if ( (int) $r['user_id'] === $uid && (int) $r['read'] === 0 ) {
						$r['read'] = 1;
						$hits++;
					}
				}
				unset( $r );
				return $hits;
			}
			throw new \RuntimeException( 'Unexpected wpdb::query SQL: ' . $sql );
		}
	};

	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
	}

	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
	}

	function is_email( $email ) {
		return is_string( $email ) && false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}

	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['T_TRANSIENTS'] ) ? $GLOBALS['T_TRANSIENTS'][ $key ] : false;
	}

	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['T_TRANSIENTS'][ $key ]     = $value;
		$GLOBALS['T_TRANSIENT_TTLS'][ $key ] = (int) $expiration;
		return true;
	}

	$reset = static function () {
		$GLOBALS['T_NOW']            = 1700000000;
		$GLOBALS['T_NEXT_ID']        = 0;
		$GLOBALS['T_ROWS']           = [];
		$GLOBALS['T_MAILS']          = [];
		$GLOBALS['T_MAILER_RET']     = true;
		$GLOBALS['T_MAILER_THROW']   = null;
		$GLOBALS['T_UID']            = 0;
		$GLOBALS['T_META']           = [];
		$GLOBALS['T_USERS']          = [
			1 => (object) [ 'ID' => 1, 'user_email' => 'alice@example.org' ],
			2 => (object) [ 'ID' => 2, 'user_email' => 'bob@example.org' ],
			3 => (object) [ 'ID' => 3, 'user_email' => 'not-an-email' ],
			4 => (object) [ 'ID' => 4, 'user_email' => '' ],
		];
		$GLOBALS['T_TRANSIENTS']     = [];
		$GLOBALS['T_TRANSIENT_TTLS'] = [];
	};

	require_once dirname( __DIR__ ) . '/src/Notify.php';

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

	// ── 1. push(): uid 0, ref idempotence, empty ref, field truncation ────────
	$reset();
	$ok( \AQ\Notify::push( 0, 'meet', 'Hello' ) === false, 'push(0, ...) returns false' );
	$ok( count( $GLOBALS['T_ROWS'] ) === 0, 'push(0, ...) writes no row' );

	$ok( \AQ\Notify::push( 1, 'meet', 'Booked', 'See you soon', '/meet/10', 'meet:10' ) === true, 'push() with new ref returns true' );
	$ok( count( $GLOBALS['T_ROWS'] ) === 1, 'push() with new ref writes one row' );
	$row = $GLOBALS['T_ROWS'][0];
	$ok(
		$row['user_id'] === 1
			&& $row['type'] === 'meet'
			&& $row['title'] === 'Booked'
			&& $row['body'] === 'See you soon'
			&& $row['url'] === '/meet/10'
			&& $row['ref'] === 'meet:10'
			&& $row['read'] === 0
			&& $row['created'] === 1700000000,
		'push() stores expected fields, read=0, and Data::now() timestamp'
	);

	$ok( \AQ\Notify::push( 1, 'meet', 'Booked again', 'Dup', '/meet/10', 'meet:10' ) === false, 'push() with same ref for same member returns false' );
	$ok( count( $GLOBALS['T_ROWS'] ) === 1, 'push() with same ref writes no second row' );

	$ok( \AQ\Notify::push( 2, 'meet', 'Booked', 'Other member', '/meet/10', 'meet:10' ) === true, 'push() with same ref for different member returns true' );
	$ok( count( $GLOBALS['T_ROWS'] ) === 2, 'push() with same ref for different member writes a row' );

	$ok( \AQ\Notify::push( 1, 'ping', 'First empty ref', '', '', '' ) === true, 'push() with empty ref writes first row' );
	$ok( \AQ\Notify::push( 1, 'ping', 'Second empty ref', '', '', '' ) === true, 'push() with empty ref writes second row' );
	$ok( count( $GLOBALS['T_ROWS'] ) === 4, 'push() with empty ref always writes' );

	$long_type  = str_repeat( 't', 40 );
	$long_title = str_repeat( 'h', 250 );
	$long_body  = str_repeat( 'b', 300 );
	$long_url   = '/' . str_repeat( 'u', 250 );
	$long_ref   = str_repeat( 'r', 90 );
	$ok( \AQ\Notify::push( 1, $long_type, $long_title, $long_body, $long_url, $long_ref ) === true, 'push() with overlong fields succeeds' );
	$trunc = $GLOBALS['T_ROWS'][ count( $GLOBALS['T_ROWS'] ) - 1 ];
	$ok( strlen( $trunc['type'] ) === 24 && $trunc['type'] === substr( $long_type, 0, 24 ), 'push() truncates type to 24 bytes' );
	$ok( strlen( $trunc['title'] ) === 191 && $trunc['title'] === substr( $long_title, 0, 191 ), 'push() truncates title to 191 bytes' );
	$ok( strlen( $trunc['url'] ) === 191 && $trunc['url'] === substr( $long_url, 0, 191 ), 'push() truncates url to 191 bytes' );
	$ok( strlen( $trunc['ref'] ) === 64 && $trunc['ref'] === substr( $long_ref, 0, 64 ), 'push() truncates ref to 64 bytes' );
	$ok( $trunc['body'] === $long_body, 'push() preserves body without truncation' );

	// ── 2. push_mail(): mail sent only when push wrote the row ────────────────
	$reset();
	$ok(
		\AQ\Notify::push_mail( 1, 'meet', 'Reminder', 'Starts in 15m', '/meet/5', 'rem:5', 'meet_reminder', [ 'room' => 5 ] ) === true,
		'push_mail() returns true on first delivery for a ref'
	);
	$ok( count( $GLOBALS['T_ROWS'] ) === 1 && count( $GLOBALS['T_MAILS'] ) === 1, 'push_mail() writes one bell row and sends one email' );
	$ok(
		$GLOBALS['T_MAILS'][0]['tpl'] === 'meet_reminder'
			&& $GLOBALS['T_MAILS'][0]['to'] === 'alice@example.org'
			&& $GLOBALS['T_MAILS'][0]['vars'] === [ 'room' => 5 ],
		'push_mail() passes template, member email, and vars to Mailer::send'
	);

	$ok(
		\AQ\Notify::push_mail( 1, 'meet', 'Reminder', 'Starts in 15m', '/meet/5', 'rem:5', 'meet_reminder', [ 'room' => 5 ] ) === false,
		'push_mail() returns false when ref already rung'
	);
	$ok( count( $GLOBALS['T_ROWS'] ) === 1 && count( $GLOBALS['T_MAILS'] ) === 1, 'push_mail() sends no second email when push() skipped duplicate ref' );

	$GLOBALS['T_MAILER_THROW'] = 'SMTP down';
	$ok(
		\AQ\Notify::push_mail( 1, 'meet', 'Second', 'Body', '/meet/6', 'rem:6', 'meet_reminder', [] ) === true,
		'push_mail() still returns true when bell row was written and Mailer::send throws'
	);
	$ok( count( $GLOBALS['T_ROWS'] ) === 2, 'push_mail() kept the written bell row despite throwing Mailer' );

	// ── 3. mail(): uid 0, opt-out meta, empty $off_meta, invalid/missing email, throwing Mailer ─
	$reset();
	$ok( \AQ\Notify::mail( 0, 'meet_booked' ) === false, 'mail(0, ...) returns false' );
	$ok( count( $GLOBALS['T_MAILS'] ) === 0, 'mail(0, ...) does not invoke Mailer::send' );

	$GLOBALS['T_META'][1]['aq_meet_email_off'] = '1';
	$ok( \AQ\Notify::mail( 1, 'meet_booked', [ 'a' => 1 ] ) === false, 'mail() blocks when default opt-out meta is set' );
	$ok( count( $GLOBALS['T_MAILS'] ) === 0, 'mail() does not call Mailer::send when opted out' );
	$ok( count( $GLOBALS['T_TRANSIENTS'] ) === 0, 'mail() checks opt-out before incrementing mail cap transient' );

	$ok( \AQ\Notify::mail( 1, 'meet_booked', [ 'a' => 1 ], '' ) === true, 'mail() with empty $off_meta ignores opt-out meta and sends' );
	$ok( count( $GLOBALS['T_MAILS'] ) === 1, 'mail() with empty $off_meta called Mailer::send once' );

	$GLOBALS['T_META'][2]['custom_opt_out'] = '1';
	$ok( \AQ\Notify::mail( 2, 'custom_tpl', [], 'custom_opt_out' ) === false, 'mail() respects custom $off_meta key' );
	$ok( count( $GLOBALS['T_MAILS'] ) === 1, 'mail() did not call Mailer::send for custom opt-out' );

	$ok( \AQ\Notify::mail( 999, 'meet_booked' ) === false, 'mail() blocks when user does not exist' );
	$ok( \AQ\Notify::mail( 3, 'meet_booked' ) === false, 'mail() blocks when user_email is invalid' );
	$ok( \AQ\Notify::mail( 4, 'meet_booked' ) === false, 'mail() blocks when user_email is empty' );
	$ok( count( $GLOBALS['T_MAILS'] ) === 1, 'missing/invalid emails never invoke Mailer::send' );

	$GLOBALS['T_MAILER_RET'] = false;
	$ok( \AQ\Notify::mail( 2, 'meet_booked' ) === false, 'mail() returns false when Mailer::send returns false' );
	$GLOBALS['T_MAILER_RET'] = true;

	$GLOBALS['T_MAILER_THROW'] = 'transport exploded';
	$threw = false;
	try {
		$res = \AQ\Notify::mail( 2, 'meet_booked' );
	} catch ( \Throwable $e ) {
		$threw = true;
		$res   = null;
	}
	$ok( ! $threw && $res === false, 'mail() catches throwing Mailer::send and returns false without throwing' );

	// ── 4. mail_allowed() cap: 10/hr per (template, member) ───────────────────
	$reset();
	$ok( \AQ\Notify::MAIL_CAP === 10 && \AQ\Notify::MAIL_WINDOW === 3600, 'MAIL_CAP is 10 and MAIL_WINDOW is 3600' );

	$all_ten_ok = true;
	for ( $i = 1; $i <= \AQ\Notify::MAIL_CAP; $i++ ) {
		if ( \AQ\Notify::mail( 1, 'book_taken', [ 'n' => $i ] ) !== true ) {
			$all_ten_ok = false;
		}
	}
	$ok( $all_ten_ok && count( $GLOBALS['T_MAILS'] ) === 10, 'first 10 mails of one template to one member succeed' );

	$cap_key = 'aq_nmail_' . md5( 'book_taken|1' );
	$ok(
		( $GLOBALS['T_TRANSIENTS'][ $cap_key ] ?? null ) === 10
			&& ( $GLOBALS['T_TRANSIENT_TTLS'][ $cap_key ] ?? null ) === 3600,
		'mail_allowed() stores count 10 with MAIL_WINDOW (3600s) TTL'
	);

	$ok( \AQ\Notify::mail( 1, 'book_taken', [ 'n' => 11 ] ) === false, '11th mail of same template to same member within window is refused' );
	$ok( count( $GLOBALS['T_MAILS'] ) === 10, 'refused 11th mail does not invoke Mailer::send' );

	$ok( \AQ\Notify::mail( 1, 'book_cancelled', [ 'n' => 1 ] ) === true, 'different template to same member still goes through' );
	$ok( \AQ\Notify::mail( 2, 'book_taken', [ 'n' => 1 ] ) === true, 'same template to different member still goes through' );
	$ok( count( $GLOBALS['T_MAILS'] ) === 12, 'different template and different member each invoked Mailer::send' );

	// ── 5. list() and mark_read(): signed-out shapes, unread count, one vs all ─
	$reset();
	$GLOBALS['T_UID'] = 0;
	$out_list = \AQ\Notify::list( [] );
	$ok( $out_list === [ 'items' => [], 'unread' => 0 ], 'list() when signed out returns empty items and unread 0' );

	$out_read = \AQ\Notify::mark_read( [] );
	$ok(
		is_array( $out_read ) && ( $out_read['status'] ?? null ) === 401 && ( $out_read['code'] ?? null ) === 'auth',
		'mark_read() when signed out returns 401 auth error'
	);

	// Seed 3 notifications for member 1 and 1 for member 2.
	$GLOBALS['T_NOW'] = 1700000100;
	\AQ\Notify::push( 1, 'mention', 'Hi from @artabot', 'Ask @artabot anything', '/c/1', 'm:1' );
	$GLOBALS['T_NOW'] = 1700000200;
	\AQ\Notify::push( 1, 'follow', 'Bob followed you', '', '/u/bob', 'f:2' );
	$GLOBALS['T_NOW'] = 1700000300;
	\AQ\Notify::push( 1, 'upvote', 'Upvote on reply', 'Nice point', '/d/3', 'u:3' );
	\AQ\Notify::push( 2, 'follow', 'Other user bell', '', '/u/alice', 'f:1' );

	$GLOBALS['T_UID'] = 1;
	$listed = \AQ\Notify::list( [] );
	$ok( $listed['unread'] === 3 && count( $listed['items'] ) === 3, 'list() returns only member 1 items and unread count 3' );
	$ok(
		$listed['items'][0]['id'] === 3 && $listed['items'][1]['id'] === 2 && $listed['items'][2]['id'] === 1,
		'list() orders items by id DESC'
	);
	$ok(
		$listed['items'][2]['title'] === 'Hi from Arta'
			&& $listed['items'][2]['body'] === 'Ask Arta anything'
			&& $listed['items'][2]['url'] === '/c/1'
			&& $listed['items'][2]['read'] === false
			&& $listed['items'][2]['at'] === 1700000100,
		'list() formats item fields and runs title/body through Arta::display_mentions()'
	);

	// Mark one read (id = 2)
	$m1 = \AQ\Notify::mark_read( [ 'id' => 2 ] );
	$ok( $m1 === [ 'ok' => true, 'unread' => 2 ], 'mark_read(id=2) marks one read and returns unread 2' );
	$after_one = \AQ\Notify::list( [] );
	$by_id = [];
	foreach ( $after_one['items'] as $it ) {
		$by_id[ $it['id'] ] = $it['read'];
	}
	$ok( $by_id[2] === true && $by_id[1] === false && $by_id[3] === false, 'mark_read(id=2) marks only id 2 read' );

	// Attempting to mark member 2's notification (id=4) as member 1 does not alter member 2's unread.
	$m_other = \AQ\Notify::mark_read( [ 'id' => 4 ] );
	$ok( $m_other === [ 'ok' => true, 'unread' => 2 ], 'mark_read(id=4) leaves member 1 unread at 2' );
	$GLOBALS['T_UID'] = 2;
	$ok( \AQ\Notify::list( [] )['unread'] === 1, 'mark_read() scoped by user_id cannot mark another member notification read' );

	// Mark all read for member 1
	$GLOBALS['T_UID'] = 1;
	$m_all = \AQ\Notify::mark_read( [] );
	$ok( $m_all === [ 'ok' => true, 'unread' => 0 ], 'mark_read() with no id marks all unread notifications read' );
	$after_all = \AQ\Notify::list( [] );
	$all_read  = true;
	foreach ( $after_all['items'] as $it ) {
		if ( $it['read'] !== true ) {
			$all_read = false;
		}
	}
	$ok( $after_all['unread'] === 0 && $all_read, 'list() reports 0 unread and all items read=true after mark_read()' );

	// Member 2's unread row is still untouched after member 1 marks all read.
	$GLOBALS['T_UID'] = 2;
	$ok( \AQ\Notify::list( [] )['unread'] === 1, 'mark_read() all for member 1 does not touch member 2 unread count' );

	echo $fails ? "✗ $fails FAILED ($passes passed)\n" : "✓ $passes/$passes passed\n";
	exit( $fails ? 1 : 0 );
}
