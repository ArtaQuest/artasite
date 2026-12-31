<?php
/**
 * ArtaChat is plain text (plugin 1.25.69): no device keys, no sealing — a message is a validated JSON
 * payload stored in aq_chat_msgs.body. Real Chat.php and Data.php over SQLite.
 *   · send + read round-trips a plain payload, and the rows carry no ciphertext;
 *   · markup in a message is stored as written (it is escaped where it is DISPLAYED) — and the client
 *     never renders a message through raw HTML;
 *   · the server refuses what it cannot validate: bad JSON, bad UTF-8, an unknown kind, an oversize
 *     body, a malformed or missing attachment; control characters are stripped; an attachment's URL
 *     is rebuilt from our own blob store, never trusted;
 *   · rows written while chat was still encrypted (body NULL, ct present) are flagged legacy and
 *     NEVER shipped — not as ciphertext, not as a body — in the thread or in the list preview;
 *   · the non-encryption protections still hold: blocks, the message-request cap, unsend, the TTL purge;
 *   · every key route and key function is gone.
 *
 *   php wp-content/plugins/aquest/tools/test-chat-plain.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) { echo "SKIP  pdo_sqlite is not installed (CI has it)\n"; exit( 2 ); }
	if ( ! function_exists( 'mb_substr' ) || ! function_exists( 'mb_check_encoding' ) ) { echo "SKIP  mbstring is not installed (production and CI have it)\n"; exit( 2 ); }
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	$GLOBALS['T_UP'] = sys_get_temp_dir() . '/aq-chat-plain-' . getmypid();
	@mkdir( $GLOBALS['T_UP'], 0777, true );
	$GLOBALS['T_OPT'] = [ 'aq_chat_table_version' => '7' ];
	$GLOBALS['T_TR']  = [];
	$GLOBALS['T_CRON'] = [];
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-z0-9_-]+/i', '-', trim( (string) $s ) ) ); }
	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function get_user_by( $f, $v ) { foreach ( $GLOBALS['T_USERS'] as $u ) { if ( $u['user_nicename'] === $v ) { return (object) $u; } } return false; }
	function get_option( $k, $d = false ) { return $GLOBALS['T_OPT'][ $k ] ?? $d; }
	function update_option( $k, $v ) { $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function get_transient( $k ) { return $GLOBALS['T_TR'][ $k ] ?? false; }
	function set_transient( $k, $v, $t = 0 ) { $GLOBALS['T_TR'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['T_TR'][ $k ] ); return true; }
	function get_user_meta( $u, $k, $s = false ) { return ''; }
	function update_user_meta( $u, $k, $v ) { return true; }
	function delete_user_meta( $u, $k ) { return true; }
	function wp_schedule_single_event( $t, $h, $a = [] ) { $GLOBALS['T_CRON'][] = [ $h, $a ]; return true; }
	function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
	function wp_specialchars_decode( $s, $q = 0 ) { return html_entity_decode( (string) $s, ENT_QUOTES ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function wp_check_invalid_utf8( $s, $strip = false ) { return mb_check_encoding( (string) $s, 'UTF-8' ) ? (string) $s : ''; }
	function wp_upload_dir() { return [ 'basedir' => $GLOBALS['T_UP'], 'baseurl' => 'https://aq.test/wp-content/uploads' ]; }
	function trailingslashit( $s ) { return rtrim( $s, '/\\' ) . '/'; }
	function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
	final class T_Wpdb {
		public $prefix = 'wp_'; public $insert_id = 0; private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0; $pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) { $v = $args[ $i++ ] ?? null; return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v ); }, $sql );
		}
		public function query( $sql ) { $n = $this->pdo->exec( $sql ); return $n === false ? false : $n; }
		public function get_row( $sql, $o = null ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_ASSOC ); return $r ?: null; }
		public function get_results( $sql, $o = null ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC ); }
		public function get_var( $sql ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_NUM ); return $r ? $r[0] : null; }
		public function get_col( $sql ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_COLUMN ); }
		public function suppress_errors( $s = true ) { return false; }
		private function q( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }
		public function insert( $t, $d ) {
			$cols = implode( ',', array_map( fn( $c ) => '"' . $c . '"', array_keys( $d ) ) );
			$vals = implode( ',', array_map( fn( $v ) => $this->q( $v ), $d ) );
			try { $this->pdo->exec( "INSERT INTO $t ($cols) VALUES ($vals)" ); } catch ( \PDOException $e ) { return false; }
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		private function where( $w ) { return implode( ' AND ', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $w ), $w ) ); }
		public function update( $t, $d, $w ) {
			$set = implode( ',', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $d ), $d ) );
			return $this->pdo->exec( "UPDATE $t SET $set WHERE " . $this->where( $w ) );
		}
		public function delete( $t, $w ) { return $this->pdo->exec( "DELETE FROM $t WHERE " . $this->where( $w ) ); }
	}
	final class WP_REST_Request { private $p = []; public function set_param( $k, $v ) { $this->p[ $k ] = $v; } public function get_param( $k ) { return $this->p[ $k ] ?? null; } }
}

namespace AQ {
	final class Rest {
		public static $uid = 0;
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = null ) { $v = $req->get_param( $k ); return null === $v ? $d : $v; }
		public static function pint( $req, $k, $d = 0 ) { return (int) self::p( $req, $k, $d ); }
		public static function err( $code, $msg, $status = 400 ) { return [ 'error' => $code, 'message' => $msg, 'status' => $status ]; }
		public static function throttle( $b, $l = 30, $w = 60 ) { return false; }
	}
	final class Arta { public static function is_arta( $uid ) { return false; } }
	final class Notify { public static $log = []; public static function push( ...$a ) { self::$log[] = $a; } }
}

namespace {
	use AQ\Chat;
	use AQ\Rest;
	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );
	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Chat.php';

	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }

	$A = 11; $B = 12; $C = 13;
	$GLOBALS['T_USERS'] = [
		$A => [ 'ID' => $A, 'display_name' => 'Alice', 'user_nicename' => 'alice', 'user_email' => 'a@example.com' ],
		$B => [ 'ID' => $B, 'display_name' => 'Bob',   'user_nicename' => 'bob',   'user_email' => 'b@example.com' ],
		$C => [ 'ID' => $C, 'display_name' => 'Cleo',  'user_nicename' => 'cleo',  'user_email' => 'c@example.com' ],
	];
	$pdo->exec( 'CREATE TABLE wp_aq_chats (id INTEGER PRIMARY KEY AUTOINCREMENT, a_uid INT DEFAULT 0, b_uid INT DEFAULT 0, last_id INT DEFAULT 0, last_at INT DEFAULT 0, a_read INT DEFAULT 0, b_read INT DEFAULT 0, ttl INT DEFAULT 0, starter INT DEFAULT 0, accepted INT DEFAULT 1, a_block INT DEFAULT 0, b_block INT DEFAULT 0, a_mute INT DEFAULT 0, b_mute INT DEFAULT 0, a_pin INT DEFAULT 0, b_pin INT DEFAULT 0, a_arch INT DEFAULT 0, b_arch INT DEFAULT 0, created INT DEFAULT 0, UNIQUE (a_uid, b_uid))' );
	$pdo->exec( "CREATE TABLE wp_aq_chat_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id INT DEFAULT 0, sender_id INT DEFAULT 0, akid INT DEFAULT 0, bkid INT DEFAULT 0, iv TEXT DEFAULT '', ct TEXT NULL, blob TEXT DEFAULT '', body TEXT NULL, created INT DEFAULT 0)" );
	$pdo->exec( 'CREATE TABLE wp_aq_follows (follower_id INT, target_id INT)' );

	$req = function ( array $p ) { $r = new \WP_REST_Request(); foreach ( $p as $k => $v ) { $r->set_param( $k, $v ); } return $r; };
	$send = function ( $from, $to, $payload, array $extra = [] ) use ( $req ) {
		Rest::$uid = $from;
		return Chat::send( $req( [ 'to' => $to, 'body' => is_string( $payload ) ? $payload : json_encode( $payload ) ] + $extra ) );
	};
	$thread = function ( $as, $with, array $extra = [] ) use ( $req ) { Rest::$uid = $as; return Chat::messages( $req( [ 'with' => $with ] + $extra ) ); };
	$last_body = fn() => $pdo->query( 'SELECT body FROM wp_aq_chat_msgs ORDER BY id DESC LIMIT 1' )->fetchColumn();
	$count = fn() => (int) $pdo->query( 'SELECT COUNT(*) FROM wp_aq_chat_msgs' )->fetchColumn();

	// ── 1. plain send and read ────────────────────────────────────────────────
	$r = $send( $A, $A, [ 'v' => 2, 't' => 'text', 'body' => 'hello, notes to self' ], [ 'notify' => 0 ] );
	t_ok( ! empty( $r['ok'] ) && $r['id'] > 0, 'a plain text message is accepted (no key, no PIN, no setup)' );
	$row = $pdo->query( 'SELECT * FROM wp_aq_chat_msgs WHERE id = ' . (int) $r['id'] )->fetch( \PDO::FETCH_ASSOC );
	t_ok( 'hello, notes to self' === ( json_decode( $row['body'], true )['body'] ?? null ), 'it is stored as plain text in body' );
	t_ok( '' === $row['iv'] && '' === (string) $row['ct'] && 0 === (int) $row['akid'] && 0 === (int) $row['bkid'], 'and carries no ciphertext, IV or key ids' );
	$th = $thread( $A, $A );
	t_ok( 1 === count( $th['items'] ) && false === $th['items'][0]['legacy'] && 'text' === json_decode( $th['items'][0]['body'], true )['t'], 'the thread returns it as a readable body, not legacy' );
	t_ok( ! array_key_exists( 'ct', $th['items'][0] ) && ! array_key_exists( 'iv', $th['items'][0] ) && ! array_key_exists( 'peer_key', $th ) && ! array_key_exists( 'keys', $th ), 'the thread response has no ct / iv / key fields at all' );

	// ── 2. markup is data ─────────────────────────────────────────────────────
	$xss = '<script>alert(1)<\/script><img src=x onerror=alert(2)> & "quotes" \'single\' 日本語 😀';
	$send( $A, $A, [ 'v' => 2, 't' => 'text', 'body' => $xss ], [ 'notify' => 0 ] );
	t_ok( $xss === json_decode( $last_body(), true )['body'], 'markup is stored exactly as written (the server does not mangle text; the client escapes it)' );
	$ui = '';
	foreach ( [ 'pages/Messages.tsx', 'components/chat/RoomThread.tsx', 'components/ArtaChatDock.tsx', 'components/chat/RoomCall.tsx' ] as $f ) { $ui .= file_get_contents( dirname( __DIR__, 4 ) . '/artaquest-web/src/' . $f ); }
	t_ok( false === strpos( $ui, 'dangerouslySetInnerHTML' ), 'no chat surface renders a message through raw HTML' );
	$mb = file_get_contents( dirname( __DIR__, 4 ) . '/artaquest-web/src/components/chat/MessageBody.tsx' );
	t_ok( false !== strpos( $mb, 'dangerouslySetInnerHTML' ) && ( false !== strpos( $mb, 'esc(' ) || false !== strpos( $mb, 'escape' ) ), 'the one place that does (code highlighting) escapes first' );

	// ── 3. what the server refuses ────────────────────────────────────────────
	$before = $count();
	$bad = [
		'not json'                => 'hello',
		'empty'                   => '',
		'a JSON list'             => '[1,2]',
		'wrong version'           => '{"v":1,"t":"text","body":"x"}',
		'unknown kind'            => '{"v":2,"t":"exec","body":"x"}',
		'empty text'              => '{"v":2,"t":"text","body":"   "}',
		'edit without ref'        => '{"v":2,"t":"edit","body":"x"}',
		'react without emoji'     => '{"v":2,"t":"react","ref":1,"emoji":""}',
		'invalid UTF-8'           => "{\"v\":2,\"t\":\"text\",\"body\":\"\xB1\xB2\"}",
		'too deep'                => '{"v":2,"t":"text","body":"x","a":{"b":{"c":{"d":{"e":{"f":{"g":{"h":{"i":1}}}}}}}}}',
		'oversize'                => json_encode( [ 'v' => 2, 't' => 'text', 'body' => str_repeat( 'a', Chat::BODY_MAX ) ] ),
		'attachment w/o ref'      => '{"v":2,"t":"img","att":{"url":"https://evil.example/x.png"}}',
		'attachment bad name'     => '{"v":2,"t":"img","att":{"blob":"../../etc/passwd"}}',
		'attachment not uploaded' => '{"v":2,"t":"file","att":{"blob":"' . str_repeat( 'a', 32 ) . '.bin"}}',
	];
	foreach ( $bad as $why => $p ) {
		$e = $send( $A, $A, $p, [ 'notify' => 0 ] );
		t_ok( ( $e['error'] ?? '' ) === 'bad_body' && 400 === $e['status'], "refused: $why" );
	}
	t_ok( $count() === $before, '… and none of them wrote a row' );
	$bp = $send( $A, 9999, [ 'v' => 2, 't' => 'text', 'body' => 'x' ] );
	t_ok( 'bad_peer' === ( $bp['error'] ?? '' ), 'an unknown recipient is still refused' );

	// ── 4. normalisation ──────────────────────────────────────────────────────
	$send( $A, $A, [ 'v' => 2, 't' => 'text', 'body' => "a\x00b\x07c\nline2\ttab" ], [ 'notify' => 0 ] );
	t_ok( "abc\nline2\ttab" === json_decode( $last_body(), true )['body'], 'control characters are stripped; newline and tab survive' );
	$send( $A, $A, [ 'v' => 2, 't' => 'text', 'body' => 'x', 'ref' => 3, 'ev!l key' => 'y' ], [ 'notify' => 0 ] );
	t_ok( ! array_key_exists( 'ev!l key', json_decode( $last_body(), true ) ), 'a key that is not a plain identifier is dropped' );

	// ── 5. attachments ────────────────────────────────────────────────────────
	$name = bin2hex( random_bytes( 16 ) ) . '.bin';
	@mkdir( $GLOBALS['T_UP'] . '/aq-chat', 0777, true );
	file_put_contents( $GLOBALS['T_UP'] . '/aq-chat/' . $name, 'bytes' );
	$ok = $send( $A, $A, [ 'v' => 2, 't' => 'img', 'att' => [ 'blob' => $name, 'url' => 'https://evil.example/track.png', 'mime' => 'image/png', 'size' => 5, 'w' => 10, 'h' => 20, 'name' => 'a.png', 'junk' => 1 ] ], [ 'notify' => 0 ] );
	$att = json_decode( $last_body(), true )['att'] ?? [];
	t_ok( ! empty( $ok['ok'] ) && 'https://aq.test/wp-content/uploads/aq-chat/' . $name === ( $att['url'] ?? '' ), "an attachment's URL is rebuilt from our own blob store, never trusted" );
	t_ok( ! array_key_exists( 'junk', $att ) && 10 === $att['w'] && 'a.png' === $att['name'], 'unknown attachment fields are dropped, known ones kept' );
	t_ok( $name === $pdo->query( 'SELECT blob FROM wp_aq_chat_msgs ORDER BY id DESC LIMIT 1' )->fetchColumn(), 'the blob name is recorded on the row (so unsend / expiry can unlink it)' );
	$id = (int) $pdo->query( 'SELECT MAX(id) FROM wp_aq_chat_msgs' )->fetchColumn();
	Rest::$uid = $A;
	Chat::unsend( $req( [ 'id' => $id ] ) );
	t_ok( ! is_file( $GLOBALS['T_UP'] . '/aq-chat/' . $name ) && 0 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_msgs WHERE id = $id" )->fetchColumn(), 'unsend deletes the row and its attachment' );
	$id2 = (int) $send( $A, $A, [ 'v' => 2, 't' => 'text', 'body' => 'mine' ], [ 'notify' => 0 ] )['id'];
	Rest::$uid = $B;
	t_ok( 'not_found' === ( Chat::unsend( $req( [ 'id' => $id2 ] ) )['error'] ?? '' ), "nobody can unsend somebody else's message" );

	// ── 6. legacy (encrypted-era) rows ────────────────────────────────────────
	$pdo->exec( "INSERT INTO wp_aq_chats (a_uid, b_uid, starter, accepted, created) VALUES ($A, $B, $A, 1, 1000)" );
	$cid = (int) $pdo->lastInsertId();
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, akid, bkid, iv, ct, blob, body, created) VALUES ($cid, $A, 5, 6, 'SVZJVklWSVZJVkk=', 'U0VDUkVUQ0lQSEVSVEVYVA==', 'f00', NULL, 1001)" );
	$leg_id = (int) $pdo->lastInsertId();
	$pdo->exec( "UPDATE wp_aq_chats SET last_id = $leg_id, last_at = 1001 WHERE id = $cid" );
	$th = $thread( $B, $A );
	$it = $th['items'][0];
	t_ok( true === $it['legacy'] && '' === $it['body'] && '' === $it['blob'], 'a legacy row is flagged legacy and ships no body and no attachment' );
	t_ok( false === strpos( json_encode( $th ), 'U0VDUkVUQ0lQSEVSVEVYVA' ) && false === strpos( json_encode( $th ), 'SVZJVklWSVZJVkk' ), 'its ciphertext and IV are never sent to anyone' );
	Rest::$uid = $B;
	$list = Chat::list_chats( $req( [] ) );
	$pv = $list['items'][0]['last'];
	t_ok( true === $pv['legacy'] && '' === $pv['body'] && ! array_key_exists( 'ct', $pv ), 'the conversation list previews a legacy row as legacy' );
	t_ok( 1 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_msgs WHERE id = $leg_id AND ct = 'U0VDUkVUQ0lQSEVSVEVYVA==' AND akid = 5" )->fetchColumn(), 'nothing was migrated or deleted: the legacy row is untouched' );
	$send( $B, $A, [ 'v' => 2, 't' => 'text', 'body' => 'new and plain' ], [ 'notify' => 0 ] );
	$th = $thread( $A, $B );
	t_ok( 2 === count( $th['items'] ) && false === $th['items'][0]['legacy'] && true === $th['items'][1]['legacy'], 'old and new (newest first) rows mix in one thread, each marked correctly' );
	Rest::$uid = $A;
	$pv = Chat::list_chats( $req( [] ) )['items'];
	$mine = array_values( array_filter( $pv, fn( $c ) => 12 === $c['peer']['id'] ) )[0];
	t_ok( false === $mine['last']['legacy'] && 'new and plain' === json_decode( $mine['last']['body'], true )['body'], 'the list previews the newest plain row' );
	// An oversized body is not shipped with the list (a preview is one line)…
	$big = json_encode( [ 'v' => 2, 't' => 'text', 'body' => str_repeat( 'z', Chat::PREVIEW_BODY_MAX + 100 ) ] );
	$send( $B, $A, $big, [ 'notify' => 0 ] );
	Rest::$uid = $A;
	$mine = array_values( array_filter( Chat::list_chats( $req( [] ) )['items'], fn( $c ) => 12 === $c['peer']['id'] ) )[0];
	t_ok( 'new and plain' === json_decode( $mine['last']['body'], true )['body'], '… so a very long newest message previews the one before it' );
	$all = $thread( $A, $B )['items'];
	t_ok( strlen( $all[0]['body'] ) > Chat::PREVIEW_BODY_MAX, 'while the thread itself still returns the long message in full' );

	// ── 7. the protections that are not encryption ────────────────────────────
	// message requests: a stranger gets REQUEST_MAX messages, then waits
	for ( $i = 1; $i <= Chat::REQUEST_MAX; $i++ ) { $r = $send( $C, $B, [ 'v' => 2, 't' => 'text', 'body' => "hi $i" ], [ 'notify' => 0 ] ); }
	t_ok( ! empty( $r['ok'] ) && true === $r['request'], 'a stranger can send up to REQUEST_MAX messages as a request' );
	$r = $send( $C, $B, [ 'v' => 2, 't' => 'text', 'body' => 'one more' ], [ 'notify' => 0 ] );
	t_ok( 'pending' === ( $r['error'] ?? '' ) && 403 === $r['status'], 'and then the request cap holds' );
	Rest::$uid = $B;
	$reqs = Chat::list_chats( $req( [ 'box' => 'requests' ] ) );
	t_ok( 1 === count( $reqs['items'] ) && 1 === $reqs['requests'], 'the request sits in the recipient\'s request box' );
	$r = $send( $B, $C, [ 'v' => 2, 't' => 'text', 'body' => 'ok, hello' ], [ 'notify' => 0 ] );
	t_ok( ! empty( $r['ok'] ) && 1 === (int) $pdo->query( 'SELECT accepted FROM wp_aq_chats WHERE a_uid = ' . $B . ' AND b_uid = ' . $C )->fetchColumn(), 'replying accepts the request' );
	// blocking
	Rest::$uid = $B;
	$pdo->exec( 'UPDATE wp_aq_chats SET a_block = 1 WHERE a_uid = ' . $B . ' AND b_uid = ' . $C );
	$r = $send( $C, $B, [ 'v' => 2, 't' => 'text', 'body' => 'let me in' ], [ 'notify' => 0 ] );
	t_ok( 'blocked' === ( $r['error'] ?? '' ) && 403 === $r['status'], 'a block still stops the blocked member writing' );
	// disappearing messages
	$pdo->exec( 'UPDATE wp_aq_chats SET ttl = 3600 WHERE a_uid = ' . $A . ' AND b_uid = ' . $B );
	$old = (int) $pdo->query( 'SELECT MIN(id) FROM wp_aq_chat_msgs WHERE chat_id = ' . $cid )->fetchColumn();
	$pdo->exec( "UPDATE wp_aq_chat_msgs SET created = 5 WHERE id = $old" );
	$th = $thread( $A, $B );
	t_ok( ! in_array( $old, array_column( $th['items'], 'id' ), true ) && 0 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_msgs WHERE id = $old" )->fetchColumn(), 'the disappearing-message purge still hard-deletes expired rows (plain and legacy alike)' );
	// notifications carry no text
	$GLOBALS['T_TR'] = []; \AQ\Notify::$log = [];
	$send( $A, $C, [ 'v' => 2, 't' => 'text', 'body' => 'SECRET-SNIPPET' ] );
	t_ok( 1 === count( \AQ\Notify::$log ) && false === strpos( json_encode( \AQ\Notify::$log ), 'SECRET-SNIPPET' ), 'the bell names the sender and never quotes the message' );
	t_ok( false === strpos( json_encode( $GLOBALS['T_CRON'] ), 'SECRET-SNIPPET' ) && ! empty( $GLOBALS['T_CRON'] ), 'the away-email is still scheduled, and does not carry the message' );
	// self-chat ("Notes to yourself") never notifies or emails the sender (#590)
	$GLOBALS['T_TR'] = []; $GLOBALS['T_CRON'] = []; \AQ\Notify::$log = [];
	$self1 = $send( $B, $B, [ 'v' => 2, 't' => 'text', 'body' => 'first note to self' ], [ 'notify' => 1 ] );
	t_ok( ! empty( $self1['ok'] ) && 0 === count( \AQ\Notify::$log ), 'self-chat first message does not push a bell notification to yourself' );
	t_ok( empty( $GLOBALS['T_CRON'] ) && ! isset( $GLOBALS['T_TR'][ 'aq_dm_mail_' . $B . '_' . $B ], $GLOBALS['T_TR'][ 'aq_dm_mail_rcpt_' . $B ], $GLOBALS['T_TR'][ 'aq_dm_mail_send_' . $B ] ), 'self-chat first message schedules no away-email and consumes no email rate-limit quota' );
	$GLOBALS['T_TR'] = []; $GLOBALS['T_CRON'] = []; \AQ\Notify::$log = [];
	$self2 = $send( $B, $B, [ 'v' => 2, 't' => 'text', 'body' => 'second note after presence expired' ] );
	t_ok( ! empty( $self2['ok'] ) && 0 === count( \AQ\Notify::$log ) && empty( $GLOBALS['T_CRON'] ), 'self-chat after presence expires still pushes no bell or email notification' );

	// ── 8. the key machinery is gone ──────────────────────────────────────────
	foreach ( [ 'set_key', 'get_key', 'key_by_id', 'active_key', 'touch_key', 'key_payload', 'get_vault', 'set_vault', 'knock' ] as $fn ) {
		t_ok( ! method_exists( Chat::class, $fn ), "Chat::$fn no longer exists" );
	}
	$rest = file_get_contents( $src . 'Rest.php' );
	foreach ( [ "'chat/keys'", "'chat/vault'", "'chat/knock'", "'rooms/key'", "'rooms/pending'" ] as $route ) {
		t_ok( false === strpos( $rest, $route ), "route $route is not registered" );
	}
	t_ok( false !== strpos( $rest, "'chat/peer'" ) && false !== strpos( $rest, "'chat/send'" ) && false !== strpos( $rest, "'rooms/send'" ), 'the plain routes are (chat/peer, chat/send, rooms/send)' );
	$chat_src = file_get_contents( $src . 'Chat.php' );
	t_ok( false !== strpos( $chat_src, "Rest::throttle( 'aq_chat_send'" ) && false !== strpos( $chat_src, "Rest::throttle( 'aq_chat_peer'" ), 'the send and peer rate limits are still in place' );
	t_ok( ! is_file( dirname( __DIR__, 4 ) . '/artaquest-web/src/lib/e2ee.ts' ) && ! is_file( dirname( __DIR__, 4 ) . '/artaquest-web/src/lib/rooms.ts' ), 'the client-side crypto modules are gone' );
	$fe = '';
	foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 4 ) . '/artaquest-web/src', \FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		if ( preg_match( '/\.(ts|tsx)$/', $f->getFilename() ) ) { $fe .= file_get_contents( $f->getPathname() ); }
	}
	t_ok( ! preg_match( '/crypto\.subtle\.(deriveKey|deriveBits|generateKey|encrypt|decrypt)|\bgenerateKey\(|importPeerPub|ensureIdentity|enableRecovery/', $fe ), 'the SPA has no message-encryption code (no crypto.subtle encrypt/decrypt/derive/generate for chat)' );

	// cleanup
	foreach ( glob( $GLOBALS['T_UP'] . '/aq-chat/*' ) ?: [] as $f ) { @unlink( $f ); }
	@rmdir( $GLOBALS['T_UP'] . '/aq-chat' ); @rmdir( $GLOBALS['T_UP'] );

	echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
