<?php
/**
 * Standalone SQLite regression test for AQ\Music::remove() release directory takedown (#630).
 *
 * Verifies:
 *  1. Deleting an ingested release removes all files and subdirectories under
 *     wp-content/uploads/aq-releases/{track_id}/ (audio, video, short_video, cover,
 *     notebook.ipynb, release-meta.json, dotfiles) and clears audio_url/cover in aq_tracks.
 *  2. Sibling release directories (aq-releases/{other_id}/) are untouched.
 *  3. Unauthorized non-owners receive HTTP 403 and files remain intact.
 *  4. Administrators (manage_options) can take down another creator's release and unlink its dir.
 *  5. Standard AI-generated tracks in uploads/music/ (audio, cover, sources, takes) still unlink cleanly.
 *  6. Symlinked aq-releases/{id} pointing outside aq-releases/ is never traversed or deleted.
 *
 * Run: php wp-content/plugins/aquest/tools/test-music-remove-release.php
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

	$GLOBALS['aq_test_options']     = [];
	$GLOBALS['aq_test_uid']         = 0;
	$GLOBALS['aq_test_is_admin']    = false;
	$GLOBALS['aq_test_uploads_dir'] = '';

	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['aq_test_options'] ) ? $GLOBALS['aq_test_options'][ $k ] : $d;
	}
	function update_option( $k, $v, $auto = null ) {
		$GLOBALS['aq_test_options'][ $k ] = $v;
		return true;
	}
	function current_user_can( $cap ) {
		return $cap === 'manage_options' && ! empty( $GLOBALS['aq_test_is_admin'] );
	}
	function wp_upload_dir() {
		return [
			'basedir' => $GLOBALS['aq_test_uploads_dir'],
			'baseurl' => 'https://artaquest.com/wp-content/uploads',
			'error'   => false,
		];
	}

	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			public $data;
			public $status;
			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = (int) $status;
			}
			public function get_status() { return $this->status; }
			public function get_data() { return $this->data; }
		}
	}

	final class T_MusicRemove_Req {
		private $params;
		public function __construct( array $params = [] ) { $this->params = $params; }
		public function get_param( $k ) {
			return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null;
		}
	}

	final class T_MusicRemove_Wpdb {
		public $prefix    = 'wp_';
		public $insert_id = 0;
		private $pdo;

		public function __construct( \PDO $pdo ) { $this->pdo = $pdo; }
		public function get_charset_collate() { return ''; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i   = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%([dsf])/', static function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				if ( $m[1] === 'd' ) { return (string) (int) $v; }
				if ( $m[1] === 'f' ) { return (string) (float) $v; }
				return $pdo->quote( (string) $v );
			}, (string) $sql );
		}
		public function query( $sql ) {
			$r = $this->pdo->exec( (string) $sql );
			return $r === false ? false : (int) $r;
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			$st = $this->pdo->query( (string) $sql );
			return $st ? $st->fetchAll( \PDO::FETCH_ASSOC ) : [];
		}
		public function get_row( $sql, $output = ARRAY_A ) {
			$rows = $this->get_results( $sql, $output );
			return $rows[0] ?? null;
		}
		public function get_var( $sql ) {
			$row = $this->get_row( $sql, ARRAY_A );
			if ( ! is_array( $row ) || empty( $row ) ) { return null; }
			return reset( $row );
		}
		public function insert( $table, array $data ) {
			$cols = array_keys( $data );
			$qs   = implode( ', ', array_fill( 0, count( $cols ), '?' ) );
			$st   = $this->pdo->prepare( "INSERT INTO {$table} (" . implode( ', ', $cols ) . ") VALUES ({$qs})" );
			$ok   = $st->execute( array_values( $data ) );
			if ( $ok ) { $this->insert_id = (int) $this->pdo->lastInsertId(); }
			return $ok ? 1 : false;
		}
		public function update( $table, array $data, array $where ) {
			$set = [];
			$val = [];
			foreach ( $data as $k => $v ) { $set[] = "{$k} = ?"; $val[] = $v; }
			$wh = [];
			foreach ( $where as $k => $v ) { $wh[] = "{$k} = ?"; $val[] = $v; }
			$st = $this->pdo->prepare( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $wh ) );
			$st->execute( $val );
			return (int) $st->rowCount();
		}
		public function delete( $table, array $where ) {
			$wh  = [];
			$val = [];
			foreach ( $where as $k => $v ) { $wh[] = "{$k} = ?"; $val[] = $v; }
			$st = $this->pdo->prepare( "DELETE FROM {$table} WHERE " . implode( ' AND ', $wh ) );
			$st->execute( $val );
			return (int) $st->rowCount();
		}
	}
}

namespace AQ {
	if ( ! class_exists( 'AQ\\Rest', false ) ) {
		final class Rest {
			public static function uid() { return (int) $GLOBALS['aq_test_uid']; }
			public static function err( $code, $msg, $status = 400 ) {
				return new \WP_REST_Response( [ 'error' => $code, 'message' => $msg ], (int) $status );
			}
			public static function pint( $req, $k, $d = 0 ) {
				$v = $req ? $req->get_param( $k ) : null;
				return null === $v ? (int) $d : (int) $v;
			}
		}
	}
}

namespace {
	$src_dir = dirname( __DIR__ ) . '/src/';
	require_once $src_dir . 'Data.php';
	require_once $src_dir . 'ReleaseIngest.php';
	require_once $src_dir . 'Music.php';

	$pass = 0;
	$fail = 0;
	$assert = static function ( $cond, $label ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$label}\n";
		}
	};

	$tmp = sys_get_temp_dir() . '/aq-music-remove-' . bin2hex( random_bytes( 6 ) );
	@mkdir( $tmp, 0755, true );
	$GLOBALS['aq_test_uploads_dir'] = $tmp;

	$rm_recursive = static function ( $dir ) use ( &$rm_recursive ) {
		if ( is_link( $dir ) || is_file( $dir ) ) { @unlink( $dir ); return; }
		if ( ! is_dir( $dir ) ) { return; }
		foreach ( @scandir( $dir ) ?: [] as $e ) {
			if ( $e === '.' || $e === '..' ) { continue; }
			$rm_recursive( $dir . DIRECTORY_SEPARATOR . $e );
		}
		@rmdir( $dir );
	};
	register_shutdown_function( static function () use ( $tmp, $rm_recursive ) {
		$rm_recursive( $tmp );
	} );

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_MusicRemove_Wpdb( $pdo );
	global $wpdb;

	$wpdb->query( 'CREATE TABLE wp_aq_tracks (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		author_id INTEGER NOT NULL DEFAULT 0,
		slug TEXT NOT NULL DEFAULT "",
		title TEXT NOT NULL DEFAULT "",
		kind TEXT NOT NULL DEFAULT "music",
		audio_url TEXT NOT NULL DEFAULT "",
		cover TEXT NOT NULL DEFAULT "",
		status TEXT NOT NULL DEFAULT "published",
		track_state TEXT NOT NULL DEFAULT "live",
		created INTEGER NOT NULL DEFAULT 0,
		updated INTEGER NOT NULL DEFAULT 0
	)' );
	$wpdb->query( 'CREATE TABLE wp_aq_track_sources (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		track_id INTEGER NOT NULL DEFAULT 0,
		file_url TEXT NOT NULL DEFAULT ""
	)' );
	$wpdb->query( 'CREATE TABLE wp_aq_track_reviews (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		track_id INTEGER NOT NULL DEFAULT 0,
		audio_url TEXT NOT NULL DEFAULT ""
	)' );
	$GLOBALS['aq_test_options']['aq_music_table_version'] = \AQ\Music::TABLE_VERSION;

	$baseurl = 'https://artaquest.com/wp-content/uploads';

	// ── Scenario 1 & 2: Owner takedown removes aq-releases/{id}/ without touching sibling ────────
	$t1_dir = $tmp . '/aq-releases/101';
	$t2_dir = $tmp . '/aq-releases/102';
	@mkdir( $t1_dir . '/nested', 0755, true );
	@mkdir( $t2_dir, 0755, true );
	foreach ( [ 'audio.mp3', 'video.mp4', 'short_video.mp4', 'cover.jpg', 'notebook.ipynb', 'release-meta.json', '.hidden', 'nested/extra.txt' ] as $f ) {
		file_put_contents( $t1_dir . '/' . $f, 'payload-' . $f );
	}
	file_put_contents( $t2_dir . '/audio.mp3', 'sibling-audio' );
	file_put_contents( $t2_dir . '/release-meta.json', '{"track_id":102}' );

	$wpdb->insert( 'wp_aq_tracks', [
		'id' => 101, 'author_id' => 42, 'slug' => 'rel-101', 'title' => 'Release 101',
		'audio_url' => $baseurl . '/aq-releases/101/audio.mp3',
		'cover'     => $baseurl . '/aq-releases/101/cover.jpg',
		'status'    => 'published', 'track_state' => 'live',
	] );
	$wpdb->insert( 'wp_aq_tracks', [
		'id' => 102, 'author_id' => 42, 'slug' => 'rel-102', 'title' => 'Release 102',
		'audio_url' => $baseurl . '/aq-releases/102/audio.mp3',
		'cover'     => '', 'status' => 'published', 'track_state' => 'live',
	] );

	$GLOBALS['aq_test_uid']      = 42;
	$GLOBALS['aq_test_is_admin'] = false;
	$res = \AQ\Music::remove( new T_MusicRemove_Req( [ 'id' => 101 ] ) );

	$assert( is_array( $res ) && ! empty( $res['ok'] ), 'owner remove returns ok=true' );
	$assert( ! is_dir( $t1_dir ), 'aq-releases/101 directory is completely removed' );
	$assert( ! file_exists( $t1_dir . '/audio.mp3' ), 'aq-releases/101/audio.mp3 is deleted' );
	$assert( ! file_exists( $t1_dir . '/video.mp4' ), 'aq-releases/101/video.mp4 is deleted' );
	$assert( ! file_exists( $t1_dir . '/short_video.mp4' ), 'aq-releases/101/short_video.mp4 is deleted' );
	$assert( ! file_exists( $t1_dir . '/cover.jpg' ), 'aq-releases/101/cover.jpg is deleted' );
	$assert( ! file_exists( $t1_dir . '/notebook.ipynb' ), 'aq-releases/101/notebook.ipynb is deleted' );
	$assert( ! file_exists( $t1_dir . '/release-meta.json' ), 'aq-releases/101/release-meta.json is deleted' );
	$assert( is_file( $t2_dir . '/audio.mp3' ) && is_file( $t2_dir . '/release-meta.json' ), 'sibling aq-releases/102 files remain intact' );

	$row101 = \AQ\Data::one( 'SELECT * FROM wp_aq_tracks WHERE id = %d', [ 101 ] );
	$assert( $row101['status'] === 'removed', 'track 101 status updated to removed' );
	$assert( $row101['track_state'] === '', 'track 101 track_state cleared' );
	$assert( $row101['audio_url'] === '', 'track 101 audio_url cleared' );
	$assert( $row101['cover'] === '', 'track 101 cover cleared' );

	// ── Scenario 3: Non-owner receives 403 and files remain intact ───────────────────────────────
	$GLOBALS['aq_test_uid']      = 99;
	$GLOBALS['aq_test_is_admin'] = false;
	$res_forbid = \AQ\Music::remove( new T_MusicRemove_Req( [ 'id' => 102 ] ) );
	$assert( $res_forbid instanceof \WP_REST_Response && $res_forbid->get_status() === 403, 'non-owner remove returns 403' );
	$assert( is_file( $t2_dir . '/audio.mp3' ), 'non-owner 403 leaves aq-releases/102 untouched' );

	// ── Scenario 4: Admin takedown removes another creator's aq-releases/{id}/ ──────────────────
	$GLOBALS['aq_test_uid']      = 1;
	$GLOBALS['aq_test_is_admin'] = true;
	$res_admin = \AQ\Music::remove( new T_MusicRemove_Req( [ 'id' => 102 ] ) );
	$assert( is_array( $res_admin ) && ! empty( $res_admin['ok'] ), 'admin remove returns ok=true' );
	$assert( ! is_dir( $t2_dir ), 'admin remove deletes aq-releases/102 directory' );

	// ── Scenario 5: Standard uploads/music/ track + cover + source + round take ─────────────────
	@mkdir( $tmp . '/music', 0755, true );
	@mkdir( $tmp . '/music-sources', 0755, true );
	$m_audio = $tmp . '/music/track-201-abc.mp3';
	$m_cover = $tmp . '/music/track-201-cover.jpg';
	$m_take  = $tmp . '/music/track-201-r1.mp3';
	$m_src   = $tmp . '/music-sources/src-201.mp3';
	foreach ( [ $m_audio, $m_cover, $m_take, $m_src ] as $p ) {
		file_put_contents( $p, 'bytes' );
	}
	$wpdb->insert( 'wp_aq_tracks', [
		'id' => 201, 'author_id' => 42, 'slug' => 'gen-201', 'title' => 'Generated 201',
		'audio_url' => $baseurl . '/music/track-201-abc.mp3',
		'cover'     => $baseurl . '/music/track-201-cover.jpg',
		'status'    => 'published', 'track_state' => 'live',
	] );
	$wpdb->insert( 'wp_aq_track_sources', [ 'track_id' => 201, 'file_url' => $baseurl . '/music-sources/src-201.mp3' ] );
	$wpdb->insert( 'wp_aq_track_reviews', [ 'track_id' => 201, 'audio_url' => $baseurl . '/music/track-201-r1.mp3' ] );

	$GLOBALS['aq_test_uid']      = 42;
	$GLOBALS['aq_test_is_admin'] = false;
	$res_std = \AQ\Music::remove( new T_MusicRemove_Req( [ 'id' => 201 ] ) );
	$assert( is_array( $res_std ) && ! empty( $res_std['ok'] ), 'standard track remove returns ok=true' );
	$assert( ! file_exists( $m_audio ), 'standard uploads/music audio deleted' );
	$assert( ! file_exists( $m_cover ), 'standard uploads/music cover deleted' );
	$assert( ! file_exists( $m_take ), 'standard uploads/music round take deleted' );
	$assert( ! file_exists( $m_src ), 'standard uploads/music-sources file deleted' );

	// ── Scenario 6: Symlinked aq-releases/{id} pointing outside is never followed ───────────────
	$outside = $tmp . '/outside-target';
	@mkdir( $outside, 0755, true );
	file_put_contents( $outside . '/keep.txt', 'must-stay' );
	@symlink( $outside, $tmp . '/aq-releases/301' );
	$wpdb->insert( 'wp_aq_tracks', [
		'id' => 301, 'author_id' => 42, 'slug' => 'sym-301', 'title' => 'Symlink 301',
		'audio_url' => $baseurl . '/aq-releases/301/audio.mp3',
		'cover'     => '', 'status' => 'published', 'track_state' => 'live',
	] );
	$res_sym = \AQ\Music::remove( new T_MusicRemove_Req( [ 'id' => 301 ] ) );
	$assert( is_array( $res_sym ) && ! empty( $res_sym['ok'] ), 'symlinked dir remove succeeds without error' );
	$assert( is_file( $outside . '/keep.txt' ), 'outside symlink target is never touched' );

	echo "PASS  {$pass} assertions passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
