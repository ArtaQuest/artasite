<?php
/**
 * Regression test for #586: AQ\Chat::gc_blobs() must check wp_aq_room_msgs.att in addition to
 * wp_aq_chat_msgs.blob so ArtaRoom attachments are not unlinked after 24 hours.
 *
 *   php wp-content/plugins/aquest/tools/test-chat-gc-blobs.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['T_UP']  = sys_get_temp_dir() . '/aq-chat-gc-blobs-' . getmypid();
	@mkdir( $GLOBALS['T_UP'], 0777, true );
	$GLOBALS['T_OPT'] = [];

	function get_option( $k, $d = false ) { return $GLOBALS['T_OPT'][ $k ] ?? $d; }
	function wp_upload_dir() { return [ 'basedir' => $GLOBALS['T_UP'], 'baseurl' => 'https://aq.test/wp-content/uploads' ]; }
	function trailingslashit( $s ) { return rtrim( $s, '/\\' ) . '/'; }
	function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }

	final class T_Wpdb {
		public $prefix = 'wp_';
		public $queries = [];
		private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function get_var( $sql ) {
			$this->queries[] = $sql;
			if ( preg_match( "/^\\s*SHOW\\s+TABLES\\s+LIKE\\s+'([^']*)'\\s*$/i", $sql, $m ) ) {
				$tbl = str_replace( [ '\\_', '\\%', '\\\\' ], [ '_', '%', '\\' ], $m[1] );
				$st  = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?" );
				$st->execute( [ $tbl ] );
				$got = $st->fetchColumn();
				return false === $got ? null : $got;
			}
			$r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_NUM );
			return $r ? $r[0] : null;
		}
		public function get_col( $sql ) {
			$this->queries[] = $sql;
			return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_COLUMN );
		}
	}

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$wpdb = new T_Wpdb( $pdo );
	$GLOBALS['wpdb'] = $wpdb;

	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Chat.php';

	$GLOBALS['T_OPT']['aq_chat_table_version'] = \AQ\Chat::TABLE_VERSION;

	$fails = 0;
	$passes = 0;
	function t_ok( $c, $l ) {
		global $fails, $passes;
		if ( $c ) { $passes++; echo "PASS  $l\n"; }
		else      { $fails++;  echo "FAIL  $l\n"; }
	}

	$pdo->exec( "CREATE TABLE wp_aq_chat_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, blob TEXT DEFAULT '')" );
	$pdo->exec( "CREATE TABLE wp_aq_room_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, att TEXT DEFAULT '')" );

	$dir = $GLOBALS['T_UP'] . '/aq-chat';
	@mkdir( $dir, 0777, true );
	$old_ts   = time() - DAY_IN_SECONDS - 120;
	$fresh_ts = time() - 60;

	$mk_blob = function ( $name, $mtime ) use ( $dir ) {
		$path = $dir . '/' . $name;
		file_put_contents( $path, 'payload' );
		touch( $path, $mtime );
		return $path;
	};

	// ── 1. Mixed DM, room-only, shared, aged orphan, and fresh orphan ─────────
	$dm_blob      = '11111111111111111111111111111111.bin';
	$room_blob    = '22222222222222222222222222222222.bin';
	$shared_blob  = '33333333333333333333333333333333.bin';
	$orphan_old   = '44444444444444444444444444444444.bin';
	$orphan_fresh = '55555555555555555555555555555555.bin';

	$p_dm     = $mk_blob( $dm_blob, $old_ts );
	$p_room   = $mk_blob( $room_blob, $old_ts );
	$p_shared = $mk_blob( $shared_blob, $old_ts );
	$p_old    = $mk_blob( $orphan_old, $old_ts );
	$p_fresh  = $mk_blob( $orphan_fresh, $fresh_ts );

	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (blob) VALUES ('$dm_blob'), ('$shared_blob')" );
	$pdo->exec( "INSERT INTO wp_aq_room_msgs (att) VALUES ('$room_blob'), ('$shared_blob')" );

	$removed = \AQ\Chat::gc_blobs();
	t_ok( 1 === $removed, 'gc_blobs() unlinks only the single aged unreferenced orphan' );
	t_ok( is_file( $p_dm ), 'aged DM attachment referenced in aq_chat_msgs.blob survives' );
	t_ok( is_file( $p_room ), 'aged ArtaRoom attachment referenced only in aq_room_msgs.att survives (#586)' );
	t_ok( is_file( $p_shared ), 'aged attachment referenced in both DM and room tables survives' );
	t_ok( ! is_file( $p_old ), 'aged unreferenced orphan is unlinked' );
	t_ok( is_file( $p_fresh ), 'fresh (<24h) unreferenced blob is preserved' );

	// ── 2. Chunk boundary (>200 stale files) ──────────────────────────────────
	$chunk_room_blob = 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz.bin';
	$p_chunk_room    = $mk_blob( $chunk_room_blob, $old_ts );
	$pdo->exec( "INSERT INTO wp_aq_room_msgs (att) VALUES ('$chunk_room_blob')" );
	$chunk_orphans = [];
	for ( $i = 0; $i < 204; $i++ ) {
		$name = sprintf( 'aa%030d.bin', $i );
		$chunk_orphans[] = $mk_blob( $name, $old_ts );
	}
	$removed_chunk = \AQ\Chat::gc_blobs();
	t_ok( 204 === $removed_chunk, 'gc_blobs() unlinks all 204 chunked orphans across the 200-item boundary' );
	t_ok( is_file( $p_chunk_room ), 'ArtaRoom attachment in the second 200-item chunk survives' );
	t_ok( ! is_file( $chunk_orphans[0] ) && ! is_file( $chunk_orphans[203] ), 'orphans from both chunks are unlinked' );

	// ── 3. Graceful fallback when wp_aq_room_msgs table does not exist ────────
	$pdo->exec( 'DROP TABLE wp_aq_room_msgs' );
	$orphan_no_rooms = '66666666666666666666666666666666.bin';
	$p_no_rooms      = $mk_blob( $orphan_no_rooms, $old_ts );
	$wpdb->queries   = [];

	$removed_no_rooms = \AQ\Chat::gc_blobs();
	// Note: $room_blob and $chunk_room_blob are no longer backed by a room table now, plus $orphan_no_rooms => 3 unlinked.
	t_ok( 3 === $removed_no_rooms, 'gc_blobs() succeeds without error when wp_aq_room_msgs does not exist' );
	t_ok( is_file( $p_dm ) && is_file( $p_shared ), 'DM-referenced blobs still survive when wp_aq_room_msgs is absent' );
	t_ok( ! is_file( $p_no_rooms ), 'orphan is unlinked when wp_aq_room_msgs is absent' );
	$queried_rooms = false;
	foreach ( $wpdb->queries as $q ) {
		if ( false !== strpos( $q, 'SELECT att FROM wp_aq_room_msgs' ) ) { $queried_rooms = true; }
	}
	t_ok( ! $queried_rooms, 'gc_blobs() skips querying wp_aq_room_msgs when the table does not exist' );

	// Cleanup
	foreach ( glob( $dir . '/*' ) ?: [] as $f ) { @unlink( $f ); }
	foreach ( glob( $dir . '/.*' ) ?: [] as $f ) {
		$b = basename( $f );
		if ( '.' !== $b && '..' !== $b ) { @unlink( $f ); }
	}
	@rmdir( $dir );
	@rmdir( $GLOBALS['T_UP'] );

	echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
