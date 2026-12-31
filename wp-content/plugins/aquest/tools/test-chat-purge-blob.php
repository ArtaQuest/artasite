<?php
/**
 * Standalone regression tests for issue #587:
 *   AQ\Chat::purge_member() must backtick the reserved MySQL keyword `blob` when querying
 *   wp_aq_chat_msgs so attachment .bin files are actually unlinked on account purge.
 *
 *   php wp-content/plugins/aquest/tools/test-chat-purge-blob.php   (exit 0 pass, 1 fail, 2 skip)
 */

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['T_UP'] = sys_get_temp_dir() . '/aq-chat-purge-blob-' . getmypid() . '-' . mt_rand( 1000, 9999 );
	@mkdir( $GLOBALS['T_UP'] . '/aq-chat', 0777, true );
	register_shutdown_function( function () {
		$dir = $GLOBALS['T_UP'] ?? '';
		if ( ! $dir || ! is_dir( $dir ) ) { return; }
		foreach ( glob( $dir . '/aq-chat/*' ) ?: [] as $f ) { @unlink( $f ); }
		@rmdir( $dir . '/aq-chat' );
		@rmdir( $dir );
	} );

	function wp_upload_dir() {
		return [ 'basedir' => $GLOBALS['T_UP'], 'baseurl' => 'https://aq.test/wp-content/uploads' ];
	}
	function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
	function wp_mkdir_p( $d ) { return is_dir( $d ) || @mkdir( $d, 0777, true ); }

	final class T_Wpdb {
		public $prefix     = 'wp_';
		public $insert_id  = 0;
		public $queries    = [];
		public $sql_errors = [];
		private $pdo;

		public function __construct( \PDO $pdo ) { $this->pdo = $pdo; }

		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i   = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}

		public function query( $sql ) {
			$this->queries[] = $sql;
			$n = $this->pdo->exec( $sql );
			return $n === false ? false : $n;
		}

		public function get_results( $sql, $o = null ) {
			$this->queries[] = $sql;
			// Reproduce MySQL ERROR 1064: BLOB is a reserved keyword and must be backticked.
			if ( preg_match( '/(?<!`)\bblob\b(?!`)/i', $sql ) ) {
				$this->sql_errors[] = $sql;
				return [];
			}
			return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC );
		}

		private function q( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }

		private function where( $w ) {
			return implode( ' AND ', array_map(
				fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ),
				array_keys( $w ),
				$w
			) );
		}

		public function delete( $t, $w ) {
			$sql = "DELETE FROM $t WHERE " . $this->where( $w );
			$this->queries[] = $sql;
			return $this->pdo->exec( $sql );
		}
	}

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$wpdb = new T_Wpdb( $pdo );
	$GLOBALS['wpdb'] = $wpdb;

	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Chat.php';

	$fails  = 0;
	$passes = 0;
	function t_ok( $cond, $label ) {
		global $fails, $passes;
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	}

	$pdo->exec( 'CREATE TABLE wp_aq_chats (id INTEGER PRIMARY KEY AUTOINCREMENT, a_uid INT DEFAULT 0, b_uid INT DEFAULT 0)' );
	$pdo->exec( "CREATE TABLE wp_aq_chat_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id INT DEFAULT 0, sender_id INT DEFAULT 0, blob TEXT DEFAULT '')" );
	$pdo->exec( 'CREATE TABLE wp_aq_chat_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_chat_vault (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT DEFAULT 0)' );

	$A = 11;
	$B = 12;
	$C = 13;

	$blob_dir = $GLOBALS['T_UP'] . '/aq-chat';
	$a_blob_1 = str_repeat( 'a', 32 ) . '.bin';
	$a_blob_2 = str_repeat( 'b', 32 ) . '.bin';
	$b_blob_1 = str_repeat( 'c', 32 ) . '.bin';
	$b_blob_2 = str_repeat( 'd', 32 ) . '.bin';

	foreach ( [ $a_blob_1, $a_blob_2, $b_blob_1, $b_blob_2 ] as $name ) {
		file_put_contents( $blob_dir . '/' . $name, 'test-attachment-bytes' );
	}

	$pdo->exec( "INSERT INTO wp_aq_chats (a_uid, b_uid) VALUES ($A, $B), ($B, $C)" );
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, blob) VALUES
		(1, $A, '$a_blob_1'),
		(1, $A, '$a_blob_2'),
		(1, $A, ''),
		(1, $B, '$b_blob_1'),
		(2, $B, '$b_blob_2')" );
	$pdo->exec( "INSERT INTO wp_aq_chat_keys (user_id) VALUES ($A), ($B)" );
	$pdo->exec( "INSERT INTO wp_aq_chat_vault (user_id) VALUES ($A), ($B)" );

	\AQ\Chat::purge_member( $A );

	// 1. MySQL reserved-keyword SQL guard
	t_ok( 0 === count( $wpdb->sql_errors ), 'purge_member() executes zero queries with unbackticked reserved keyword blob' );
	$select_sql = '';
	foreach ( $wpdb->queries as $q ) {
		if ( stripos( $q, 'SELECT' ) === 0 && stripos( $q, 'aq_chat_msgs' ) !== false ) {
			$select_sql = $q;
			break;
		}
	}
	t_ok(
		'' !== $select_sql
		&& false !== strpos( $select_sql, 'SELECT `blob`' )
		&& false !== strpos( $select_sql, '`blob` <>' ),
		'purge_member() SELECT query backticks `blob` in both SELECT and WHERE clauses'
	);

	// 2. Attachment unlinking on disk
	t_ok( ! is_file( $blob_dir . '/' . $a_blob_1 ), 'purged member attachment 1 is unlinked from uploads/aq-chat' );
	t_ok( ! is_file( $blob_dir . '/' . $a_blob_2 ), 'purged member attachment 2 is unlinked from uploads/aq-chat' );
	t_ok( is_file( $blob_dir . '/' . $b_blob_1 ), 'other member attachment in shared chat is preserved' );
	t_ok( is_file( $blob_dir . '/' . $b_blob_2 ), 'other member attachment in separate chat is preserved' );

	// 3. Database row cleanup
	$a_msgs = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_msgs WHERE sender_id = $A" )->fetchColumn();
	$b_msgs = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_msgs WHERE sender_id = $B" )->fetchColumn();
	t_ok( 0 === $a_msgs && 2 === $b_msgs, 'purged member message rows are deleted while peer rows remain' );

	$a_chats = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chats WHERE a_uid = $A OR b_uid = $A" )->fetchColumn();
	$bc_chat = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chats WHERE a_uid = $B AND b_uid = $C" )->fetchColumn();
	t_ok( 0 === $a_chats && 1 === $bc_chat, 'purged member conversations are deleted while unrelated chats remain' );

	$a_keys  = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_keys WHERE user_id = $A" )->fetchColumn();
	$b_keys  = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_keys WHERE user_id = $B" )->fetchColumn();
	$a_vault = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_vault WHERE user_id = $A" )->fetchColumn();
	$b_vault = (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_vault WHERE user_id = $B" )->fetchColumn();
	t_ok( 0 === $a_keys && 1 === $b_keys && 0 === $a_vault && 1 === $b_vault, 'purged member keys and vault rows are deleted while peer rows remain' );

	// 4. Static source guard on Chat::purge_member()
	$chat_src = (string) file_get_contents( $src . 'Chat.php' );
	$matched  = preg_match( '/function\s+purge_member\s*\([^)]*\)\s*\{(.*?)\n\t\}/s', $chat_src, $m );
	$body     = $matched ? $m[1] : '';
	t_ok(
		$matched
		&& false !== strpos( $body, 'SELECT `blob`' )
		&& false !== strpos( $body, '`blob` <>' )
		&& ! preg_match( '/SELECT\s+blob\b/i', $body )
		&& ! preg_match( '/AND\s+blob\b/i', $body ),
		'static source guard: Chat::purge_member() SQL in Chat.php backticks `blob`'
	);

	$total = $passes + $fails;
	if ( $fails > 0 ) {
		echo "FAIL  $passes/$total chat purge_member blob checks passed\n";
		exit( 1 );
	}
	echo "PASS  $passes/$total chat purge_member blob checks passed\n";
	exit( 0 );
}
