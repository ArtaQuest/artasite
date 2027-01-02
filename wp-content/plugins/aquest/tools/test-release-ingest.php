<?php
/**
 * Standalone unit + SQLite integration test harness for AQ\ReleaseIngest,
 * AutoPublishOutbox media/release meta preservation, AutoPublishQueue
 * resolve_media() URL fallback (#416), and server-side scheduled auto-publish,
 * vertical short_video routing, and >100 MiB streaming support (#450).
 *
 * Run: php wp-content/plugins/aquest/tools/test-release-ingest.php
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
	if ( ! defined( 'UPLOAD_ERR_OK' ) ) { define( 'UPLOAD_ERR_OK', 0 ); }

	$GLOBALS['aq_test_options']  = [];
	$GLOBALS['aq_test_uid']      = 0;
	$GLOBALS['aq_test_is_admin'] = false;
	$GLOBALS['aq_test_users']    = [
		42 => (object) [ 'ID' => 42, 'display_name' => 'Creator FortyTwo', 'user_nicename' => 'creator42' ],
		99 => (object) [ 'ID' => 99, 'display_name' => 'Other Member', 'user_nicename' => 'other99' ],
		1  => (object) [ 'ID' => 1, 'display_name' => 'Site Admin', 'user_nicename' => 'admin' ],
	];

	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['aq_test_options'] ) ? $GLOBALS['aq_test_options'][ $k ] : $d;
	}
	function update_option( $k, $v, $auto = null ) {
		$GLOBALS['aq_test_options'][ $k ] = $v;
		return true;
	}
	function delete_option( $k ) {
		unset( $GLOBALS['aq_test_options'][ $k ] );
		return true;
	}
	function home_url( $path = '' ) {
		return 'https://artaquest.com/' . ltrim( (string) $path, '/' );
	}
	function get_current_user_id() {
		return (int) $GLOBALS['aq_test_uid'];
	}
	function is_user_logged_in() {
		return (int) $GLOBALS['aq_test_uid'] > 0;
	}
	function current_user_can( $cap ) {
		return $cap === 'manage_options' && ! empty( $GLOBALS['aq_test_is_admin'] );
	}
	function get_userdata( $uid ) {
		return $GLOBALS['aq_test_users'][ (int) $uid ] ?? false;
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function sanitize_textarea_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function sanitize_title( $s ) {
		$s = strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $s ), '-' ) );
		return $s;
	}
	function esc_url_raw( $u ) {
		return trim( (string) $u );
	}
	function wp_json_encode( $v, $flags = 0 ) {
		return json_encode( $v, $flags );
	}
	function wp_mkdir_p( $dir ) {
		return is_dir( $dir ) || @mkdir( $dir, 0755, true );
	}
	function add_action( $tag, $cb, $prio = 10, $args = 1 ) { return true; }
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { return true; }

	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			public $data;
			public $status;
			public $headers = [];
			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = (int) $status;
			}
			public function get_status() { return $this->status; }
			public function get_data() { return $this->data; }
			public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		}
	}

	function dbDelta( $sql ) {
		global $wpdb;
		$s = (string) $sql;
		$s = preg_replace( '/\bBIGINT\s+UNSIGNED\s+NOT\s+NULL\s+AUTO_INCREMENT\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $s );
		$s = preg_replace( '/\b(?:BIGINT|INT|SMALLINT|TINYINT)\b(?:\s*\(\d+\))?(?:\s+UNSIGNED)?/i', 'INTEGER', $s );
		$s = preg_replace( '/\bLONGTEXT\b/i', 'TEXT', $s );
		$s = preg_replace( '/,\s*PRIMARY\s+KEY\s+\([^)]+\)/i', '', $s );
		$s = preg_replace( '/,\s*UNIQUE\s+KEY\s+[a-zA-Z0-9_]+\s*(\([^)]+\))/i', ', UNIQUE $1', $s );
		$s = preg_replace( '/,\s*KEY\s+[a-zA-Z0-9_]+\s*\([^)]+\)/i', '', $s );
		$wpdb->query( $s );
		return [];
	}

	final class T_Ingest_Request {
		private $params;
		private $files;
		public function __construct( array $params = [], array $files = [] ) {
			$this->params = $params;
			$this->files  = $files;
		}
		public function get_param( $k ) {
			return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null;
		}
		public function get_file_params() {
			return $this->files;
		}
	}

	final class T_Ingest_Wpdb {
		public $prefix    = 'wp_';
		public $insert_id = 0;
		private $pdo;
		private $suppress = false;

		public function __construct( \PDO $pdo ) { $this->pdo = $pdo; }
		public function get_charset_collate() { return ''; }
		public function suppress_errors( $s = true ) {
			$prev           = $this->suppress;
			$this->suppress = (bool) $s;
			return $prev;
		}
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
		private function rewrite( $sql ) {
			$s = (string) $sql;
			if ( preg_match( '/^\s*SHOW\s+COLUMNS\s+FROM\s+`?([a-zA-Z0-9_]+)`?/i', $s, $m ) ) {
				return 'PRAGMA table_info(' . $m[1] . ')';
			}
			$s = preg_replace( '/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $s );
			return $s;
		}
		public function query( $sql ) {
			try {
				$r = $this->pdo->exec( $this->rewrite( $sql ) );
				return $r === false ? false : (int) $r;
			} catch ( \Throwable $e ) {
				if ( ! $this->suppress ) { throw $e; }
				return false;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			try {
				$st = $this->pdo->query( $this->rewrite( $sql ) );
				return $st ? $st->fetchAll( \PDO::FETCH_ASSOC ) : [];
			} catch ( \Throwable $e ) {
				if ( ! $this->suppress ) { throw $e; }
				return [];
			}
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
			$sql  = "INSERT INTO {$table} (" . implode( ', ', $cols ) . ") VALUES ({$qs})";
			try {
				$st = $this->pdo->prepare( $sql );
				$ok = $st->execute( array_values( $data ) );
				if ( $ok ) {
					$this->insert_id = (int) $this->pdo->lastInsertId();
				}
				return $ok ? 1 : false;
			} catch ( \Throwable $e ) {
				if ( ! $this->suppress ) { throw $e; }
				return false;
			}
		}
		public function update( $table, array $data, array $where ) {
			$set = [];
			$val = [];
			foreach ( $data as $k => $v ) { $set[] = "{$k} = ?"; $val[] = $v; }
			$wh = [];
			foreach ( $where as $k => $v ) { $wh[] = "{$k} = ?"; $val[] = $v; }
			$sql = "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $wh );
			try {
				$st = $this->pdo->prepare( $sql );
				$st->execute( $val );
				return (int) $st->rowCount();
			} catch ( \Throwable $e ) {
				if ( ! $this->suppress ) { throw $e; }
				return false;
			}
		}
		public function delete( $table, array $where ) {
			$wh  = [];
			$val = [];
			foreach ( $where as $k => $v ) { $wh[] = "{$k} = ?"; $val[] = $v; }
			$sql = "DELETE FROM {$table} WHERE " . implode( ' AND ', $wh );
			$st  = $this->pdo->prepare( $sql );
			$st->execute( $val );
			return (int) $st->rowCount();
		}
	}
}

namespace AQ {
	if ( ! class_exists( 'AQ\\Rest', false ) ) {
		final class Rest {
			public static function err( $code, $msg, $status = 400 ) {
				return new \WP_REST_Response( [ 'error' => $code, 'message' => $msg ], (int) $status );
			}
			public static function p( $req, $k, $d = '' ) {
				$v = $req ? $req->get_param( $k ) : null;
				return null === $v ? $d : $v;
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
	require_once $src_dir . 'Cron.php';
	require_once $src_dir . 'LyricVideoPublisher.php';
	require_once $src_dir . 'DistroKid.php';
	require_once $src_dir . 'AutoPublishOutbox.php';
	require_once $src_dir . 'AutoPublishQueue.php';
	require_once $src_dir . 'ReleaseIngest.php';

	$pass = 0;
	$fail = 0;
	$check = static function ( $cond, $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$msg}\n";
		}
	};

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Ingest_Wpdb( $pdo );

	// Create aq_tracks & aq_notebooks tables matching production schema.
	$pdo->exec( "CREATE TABLE wp_aq_tracks (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		author_id INTEGER NOT NULL DEFAULT 0,
		slug TEXT NOT NULL DEFAULT '' UNIQUE,
		title TEXT NOT NULL DEFAULT '',
		kind TEXT NOT NULL DEFAULT 'music',
		voice TEXT NOT NULL DEFAULT '',
		seconds INTEGER NOT NULL DEFAULT 0,
		brief TEXT,
		manuscript TEXT,
		summary TEXT,
		lyrics TEXT,
		segments TEXT,
		audio_url TEXT NOT NULL DEFAULT '',
		audio_mime TEXT NOT NULL DEFAULT 'audio/mpeg',
		cover TEXT NOT NULL DEFAULT '',
		rights_ok INTEGER NOT NULL DEFAULT 0,
		status TEXT NOT NULL DEFAULT 'draft',
		track_state TEXT NOT NULL DEFAULT '',
		round INTEGER NOT NULL DEFAULT 0,
		progress TEXT NOT NULL DEFAULT '',
		claimed_at INTEGER NOT NULL DEFAULT 0,
		play_count INTEGER NOT NULL DEFAULT 0,
		created INTEGER NOT NULL DEFAULT 0,
		updated INTEGER NOT NULL DEFAULT 0
	)" );
	$pdo->exec( "CREATE TABLE wp_aq_notebooks (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		author_id INTEGER NOT NULL DEFAULT 0,
		kind TEXT NOT NULL DEFAULT '',
		slug TEXT NOT NULL DEFAULT '' UNIQUE,
		title TEXT NOT NULL DEFAULT '',
		abstract TEXT,
		ipynb TEXT,
		thumb TEXT NOT NULL DEFAULT '',
		size_bytes INTEGER NOT NULL DEFAULT 0,
		status TEXT NOT NULL DEFAULT 'draft',
		record_url TEXT NOT NULL DEFAULT '',
		colab_url TEXT NOT NULL DEFAULT '',
		kaggle_url TEXT NOT NULL DEFAULT '',
		created INTEGER NOT NULL DEFAULT 0,
		updated INTEGER NOT NULL DEFAULT 0
	)" );

	$tmp_root    = sys_get_temp_dir() . '/aq-release-ingest-test-' . bin2hex( random_bytes( 4 ) );
	$uploads_dir = $tmp_root . '/uploads';
	$uploads_url = 'https://artaquest.com/wp-content/uploads';
	$fixture_dir = $tmp_root . '/fixtures';
	mkdir( $uploads_dir, 0755, true );
	mkdir( $fixture_dir, 0755, true );

	$base_now = 1766700000;
	$cur_now  = $base_now;

	\AQ\ReleaseIngest::$uploads_dir           = $uploads_dir;
	\AQ\ReleaseIngest::$uploads_url           = $uploads_url;
	\AQ\ReleaseIngest::$allow_local_tmp_files = true;
	\AQ\ReleaseIngest::$now_fn                = static function () use ( &$cur_now ) { return $cur_now; };
	\AQ\AutoPublishQueue::$uploads_dir        = $uploads_dir;
	\AQ\AutoPublishQueue::$uploads_url        = $uploads_url;
	\AQ\AutoPublishQueue::$now_fn             = static function () use ( &$cur_now ) { return $cur_now; };

	// Build minimal valid fixture files with real magic headers.
	$wav_bytes   = "RIFF\x24\x00\x00\x00WAVEfmt " . str_repeat( "\x00", 64 );
	$mp3_bytes   = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat( "\x00", 64 );
	$mp4_bytes   = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2" . str_repeat( "\x00", 64 );
	$short_bytes = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat( "\x01", 80 );
	$png_bytes   = "\x89PNG\r\n\x1a\n" . str_repeat( "\x00", 64 );
	$nb_bytes    = json_encode( [ 'nbformat' => 4, 'nbformat_minor' => 5, 'cells' => [], 'metadata' => new \stdClass() ] );

	$f_wav   = $fixture_dir . '/track03.wav';
	$f_mp3   = $fixture_dir . '/audio_only.mp3';
	$f_mp4   = $fixture_dir . '/track03.mp4';
	$f_short = $fixture_dir . '/track03_short.mp4';
	$f_png   = $fixture_dir . '/cover.png';
	$f_nb    = $fixture_dir . '/track03.ipynb';
	$f_bad   = $fixture_dir . '/fake.wav';
	file_put_contents( $f_wav, $wav_bytes );
	file_put_contents( $f_mp3, $mp3_bytes );
	file_put_contents( $f_mp4, $mp4_bytes );
	file_put_contents( $f_short, $short_bytes );
	file_put_contents( $f_png, $png_bytes );
	file_put_contents( $f_nb, $nb_bytes );
	file_put_contents( $f_bad, 'not a real wav file at all' );

	// 1. Auth & validation guards.
	$GLOBALS['aq_test_uid'] = 0;
	$r = \AQ\ReleaseIngest::rest_ingest( new T_Ingest_Request( [ 'title' => 'Unauth' ] ) );
	$check( $r instanceof \WP_REST_Response && $r->get_status() === 401, 'ingest rejects unauthenticated caller with 401' );
	$r = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => 1 ] ) );
	$check( $r instanceof \WP_REST_Response && $r->get_status() === 401, 'distribute rejects unauthenticated caller with 401' );

	$GLOBALS['aq_test_uid'] = 42;
	$r = \AQ\ReleaseIngest::rest_ingest( new T_Ingest_Request( [] ) );
	$check( $r instanceof \WP_REST_Response && $r->get_status() === 400, 'ingest rejects missing title with 400' );
	$r = \AQ\ReleaseIngest::rest_ingest( new T_Ingest_Request( [ 'title' => 'No Audio' ] ) );
	$check( $r instanceof \WP_REST_Response && $r->get_status() === 400, 'ingest rejects missing audio with 400' );
	$r = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request( [ 'title' => 'Fake Wav' ], [ 'audio' => [ 'name' => 'fake.wav', 'tmp_name' => $f_bad, 'error' => 0 ] ] )
	);
	$check( $r instanceof \WP_REST_Response && $r->get_status() === 400, 'ingest rejects invalid WAV magic bytes with 400' );

	// 2. Full ingest (WAV + MP4 + PNG + .ipynb) -> distribute -> queue resolve_media() flow.
	$ing = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'        => 'Tokyo Midnight Signal',
				'artist_name'  => 'Arta Collective',
				'language'     => 'Japanese',
				'genre'        => 'Synthwave',
				'caption'      => 'Track 03 finished master release.',
				'ai_generated' => '1',
				'notebook_url' => 'https://colab.research.google.com/drive/track03',
				'publish_now'  => '0',
			],
			[
				'audio'         => [ 'name' => 'track03.wav', 'tmp_name' => $f_wav, 'error' => 0 ],
				'video'         => [ 'name' => 'track03.mp4', 'tmp_name' => $f_mp4, 'error' => 0 ],
				'cover'         => [ 'name' => 'cover.png', 'tmp_name' => $f_png, 'error' => 0 ],
				'notebook_file' => [ 'name' => 'track03.ipynb', 'tmp_name' => $f_nb, 'error' => 0 ],
			]
		)
	);
	$check( is_array( $ing ) && ! empty( $ing['ok'] ), 'full ingest returns ok=true' );
	$tid = (int) ( $ing['track_id'] ?? 0 );
	$nid = (int) ( $ing['notebook_id'] ?? 0 );
	$check( $tid > 0, 'full ingest creates positive track_id' );
	$check( ( $ing['public_url'] ?? '' ) === "/listen/{$tid}/", 'full ingest returns /listen/{id}/ public_url' );
	$check( $nid > 0, 'full ingest creates linked aq_notebooks row' );
	$check( ( $ing['state'] ?? '' ) === 'review', 'full ingest defaults to state=review' );
	$check( is_file( (string) ( $ing['media']['audio_path'] ?? '' ) ), 'audio stored on disk under aq-releases/{id}/' );
	$check( is_file( (string) ( $ing['media']['video_path'] ?? '' ) ), 'video stored on disk under aq-releases/{id}/' );
	$check( is_file( (string) ( $ing['media']['thumb_path'] ?? '' ) ), 'cover stored on disk under aq-releases/{id}/' );

	$track_row = \AQ\Data::one( 'SELECT * FROM wp_aq_tracks WHERE id = %d', [ $tid ] );
	$check( is_array( $track_row ) && $track_row['status'] === 'draft' && $track_row['track_state'] === 'review', 'aq_tracks row starts as draft/review' );
	$check( strpos( (string) $track_row['audio_url'], "/aq-releases/{$tid}/audio.wav" ) !== false, 'aq_tracks.audio_url populated' );
	$check( strpos( (string) $track_row['cover'], "/aq-releases/{$tid}/cover.png" ) !== false, 'aq_tracks.cover populated' );
	$check( (int) ( $track_row['ai_generated'] ?? 0 ) === 1, 'aq_tracks.ai_generated set to 1' );

	$nb_row = \AQ\Data::one( 'SELECT * FROM wp_aq_notebooks WHERE id = %d', [ $nid ] );
	$check( is_array( $nb_row ) && (int) ( $nb_row['ai_generated'] ?? 0 ) === 1 && $nb_row['status'] === 'draft', 'aq_notebooks row has ai_generated=1 and status=draft' );

	// Non-owner non-admin cannot distribute.
	$GLOBALS['aq_test_uid']      = 99;
	$GLOBALS['aq_test_is_admin'] = false;
	$forb = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid ] ) );
	$check( $forb instanceof \WP_REST_Response && $forb->get_status() === 403, 'distribute rejects non-owner non-admin with 403' );

	// Owner distributes track -> publishes track, populates outbox meta_json, enqueues all 9 social platforms + DistroKid.
	$GLOBALS['aq_test_uid'] = 42;
	$dist = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid ] ) );
	$check( is_array( $dist ) && ! empty( $dist['ok'] ), 'distribute returns ok=true' );
	$check( (int) ( $dist['outbox_id'] ?? 0 ) > 0, 'distribute returns positive outbox_id' );
	$check( (int) ( $dist['distrokid_job_id'] ?? 0 ) > 0, 'distribute enqueues DistroKid job and returns distrokid_job_id' );
	$check( ( $dist['queue_enabled'] ?? true ) === false, 'distribute reports queue_enabled=false when kill switch is off' );
	$qpf = $dist['queued_platforms'] ?? [];
	$check( count( $qpf ) === count( \AQ\AutoPublishQueue::TARGET_PLATFORMS ), 'video-bearing track queues every social platform' );
	$check( in_array( 'youtube', $qpf, true ) && in_array( 'instagram', $qpf, true ) && in_array( 'soundcloud', $qpf, true ), 'queued_platforms includes youtube, instagram, and soundcloud' );

	$track_pub = \AQ\Data::one( 'SELECT status, track_state FROM wp_aq_tracks WHERE id = %d', [ $tid ] );
	$check( $track_pub['status'] === 'published' && $track_pub['track_state'] === 'live', 'distribute publishes review track to published/live' );

	$outbox = \AQ\AutoPublishOutbox::get( 'track', $tid );
	$meta   = \AQ\Data::dec( (string) ( $outbox['meta_json'] ?? '' ) );
	$check( is_array( $meta ), 'outbox meta_json decodes cleanly' );
	$check( ( $meta['video_path'] ?? '' ) === $ing['media']['video_path'], 'outbox meta_json preserves video_path' );
	$check( ( $meta['video_mime'] ?? '' ) === 'video/mp4', 'outbox meta_json preserves video_mime' );
	$check( ( $meta['audio_path'] ?? '' ) === $ing['media']['audio_path'], 'outbox meta_json preserves audio_path' );
	$check( ( $meta['audio_mime'] ?? '' ) === 'audio/wav', 'outbox meta_json preserves audio_mime' );
	$check( ( $meta['thumb_path'] ?? '' ) === $ing['media']['thumb_path'], 'outbox meta_json preserves thumb_path' );
	$check( ( $meta['thumb_mime'] ?? '' ) === 'image/png', 'outbox meta_json preserves thumb_mime' );
	$check( ( $meta['artist_name'] ?? '' ) === 'Arta Collective', 'outbox meta_json preserves artist_name' );
	$check( ( $meta['language'] ?? '' ) === 'Japanese', 'outbox meta_json preserves language' );
	$check( ( $meta['genre'] ?? '' ) === 'Synthwave', 'outbox meta_json preserves genre' );
	$check( (int) ( $meta['notebook_id'] ?? 0 ) === $nid, 'outbox meta_json preserves notebook_id' );

	// Verify DistroKid release_json received artist_name, language, genre.
	$dk_row  = \AQ\Data::one( 'SELECT * FROM wp_aq_distrokid_jobs WHERE track_id = %d', [ $tid ] );
	$dk_json = \AQ\Data::dec( (string) ( $dk_row['release_json'] ?? '' ) );
	$check( is_array( $dk_json ) && ( $dk_json['artist_name'] ?? '' ) === 'Arta Collective', 'DistroKid job payload has artist_name' );
	$check( ( $dk_json['language'] ?? '' ) === 'Japanese' && ( $dk_json['genre'] ?? '' ) === 'Synthwave', 'DistroKid job payload has language and genre' );

	// Verify AutoPublishQueue::resolve_media() returns non-empty video_bytes, audio_bytes, thumb_bytes + release meta.
	$media = \AQ\AutoPublishQueue::resolve_media( $outbox, 'youtube' );
	$check( ( $media['video_bytes'] ?? '' ) === $mp4_bytes, 'resolve_media returns exact non-empty video_bytes' );
	$check( ( $media['audio_bytes'] ?? '' ) === $wav_bytes, 'resolve_media returns exact non-empty audio_bytes' );
	$check( ( $media['thumb_bytes'] ?? '' ) === $png_bytes, 'resolve_media returns exact non-empty thumb_bytes' );
	$check( ( $media['artist_name'] ?? '' ) === 'Arta Collective', 'resolve_media exposes artist_name' );
	$check( ( $media['language'] ?? '' ) === 'Japanese', 'resolve_media exposes language' );
	$check( ( $media['genre'] ?? '' ) === 'Synthwave', 'resolve_media exposes genre' );
	$check( (int) ( $media['notebook_id'] ?? 0 ) === $nid, 'resolve_media exposes notebook_id' );
	$check( null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'youtube', $media ), 'track with video_bytes is allowed on youtube' );
	$check( null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'instagram', $media ), 'track with video_bytes is allowed on instagram' );
	$check( null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'soundcloud', $media ), 'track with audio_bytes is allowed on soundcloud' );

	// Landscape-only track (no short_video) skips YouTube Shorts cleanly (#450).
	$shorts_no_vert = \AQ\AutoPublishQueue::resolve_media( $outbox, 'shorts' );
	$check( ! empty( $shorts_no_vert['short_video_missing'] ), 'resolve_media flags short_video_missing on landscape-only track for shorts' );
	$check( is_string( \AQ\AutoPublishQueue::media_skip_reason( 'track', 'shorts', $shorts_no_vert ) ), 'media_skip_reason skips shorts when vertical short_video is absent' );

	// 3. Subsequent AutoPublishOutbox::record() without media paths preserves existing media/release metadata.
	\AQ\AutoPublishOutbox::record( 'track', $tid, 42, [
		'ai_generated' => true,
		'studio'       => 'artasound',
		'title'        => 'Tokyo Midnight Signal (Remaster)',
		'public_url'   => "https://artaquest.com/listen/{$tid}/",
	] );
	$outbox2 = \AQ\AutoPublishOutbox::get( 'track', $tid );
	$meta2   = \AQ\Data::dec( (string) ( $outbox2['meta_json'] ?? '' ) );
	$check( ( $meta2['video_path'] ?? '' ) === $ing['media']['video_path'], 'subsequent outbox update preserves video_path' );
	$check( ( $meta2['artist_name'] ?? '' ) === 'Arta Collective', 'subsequent outbox update preserves artist_name' );
	$check( ( $meta2['language'] ?? '' ) === 'Japanese', 'subsequent outbox update preserves language' );
	$check( ( $meta2['genre'] ?? '' ) === 'Synthwave', 'subsequent outbox update preserves genre' );

	// 4. AutoPublishQueue::resolve_media() fallback from aq_tracks.audio_url & cover when meta_json omits paths.
	$fallback_outbox = [
		'kind'       => 'track',
		'item_id'    => $tid,
		'creator_id' => 42,
		'public_url' => "https://artaquest.com/listen/{$tid}/",
		'meta_json'  => json_encode( [ 'title' => 'Fallback Test' ] ),
	];
	$fb_media = \AQ\AutoPublishQueue::resolve_media( $fallback_outbox, 'soundcloud' );
	$check( ( $fb_media['audio_bytes'] ?? '' ) === $wav_bytes, 'resolve_media falls back to aq_tracks.audio_url -> local uploads path' );
	$check( ( $fb_media['thumb_bytes'] ?? '' ) === $png_bytes, 'resolve_media falls back to aq_tracks.cover -> local uploads path' );
	$check( \AQ\AutoPublishQueue::upload_url_to_path( 'https://evil.example/wp-content/uploads/aq-releases/1/audio.wav' ) === '', 'upload_url_to_path rejects foreign host URL' );

	// 5. Audio-only release with publish_now=1 queues SoundCloud + X, Instagram, and LinkedIn (#431).
	//    LinkedIn may post without video; video-only X/Instagram record `skipped` with a clear reason.
	$ing_audio = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'       => 'Acoustic Sketch',
				'publish_now' => '1',
			],
			[
				'audio' => [ 'name' => 'audio_only.mp3', 'tmp_name' => $f_mp3, 'error' => 0 ],
			]
		)
	);
	$check( is_array( $ing_audio ) && ! empty( $ing_audio['ok'] ) && ( $ing_audio['state'] ?? '' ) === 'published', 'publish_now=1 returns state=published' );
	$tid_a  = (int) ( $ing_audio['track_id'] ?? 0 );
	$dist_a = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_a ] ) );
	$check(
		is_array( $dist_a ) && ( $dist_a['queued_platforms'] ?? [] ) === [ 'instagram', 'facebook', 'x', 'bsky', 'soundcloud', 'linkedin', 'threads' ],
		'audio-only track queues soundcloud plus text-capable social platforms'
	);
	$outbox_a   = \AQ\AutoPublishOutbox::get( 'track', $tid_a );
	$media_li_a = \AQ\AutoPublishQueue::resolve_media( $outbox_a, 'linkedin' );
	$media_x_a  = \AQ\AutoPublishQueue::resolve_media( $outbox_a, 'x' );
	$media_ig_a = \AQ\AutoPublishQueue::resolve_media( $outbox_a, 'instagram' );
	$check( null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'linkedin', $media_li_a ), 'audio-only track is allowed on linkedin without video' );
	$check( null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'x', $media_x_a ), 'audio-only track on x can publish a text/link post' );
	$media_th_a = \AQ\AutoPublishQueue::resolve_media( $outbox_a, 'threads' );
	$check( null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'threads', $media_th_a ), 'audio-only track on threads can publish a text/link post' );
	$check( is_string( \AQ\AutoPublishQueue::media_skip_reason( 'track', 'instagram', $media_ig_a ) ), 'audio-only track on instagram returns explicit video-required skip reason' );

	// Guard (#431): removed audio platform must never reappear in pipeline code, docs, or UI.
	$banned_platform = 'audio' . 'mack';
	$check( ! in_array( $banned_platform, \AQ\AutoPublishQueue::TARGET_PLATFORMS, true ), 'AutoPublishQueue::TARGET_PLATFORMS excludes removed platform' );
	$repo_root = dirname( __DIR__, 4 );
	$guard_files = [
		$src_dir . 'LyricVideoPublisher.php',
		$src_dir . 'AutoPublishQueue.php',
		$src_dir . 'AutoPublishStatus.php',
		$src_dir . 'AutoPublishOutbox.php',
		$src_dir . 'ReleaseIngest.php',
		$src_dir . 'SecretRegistry.php',
		$repo_root . '/docs/SECRETS.md',
		$repo_root . '/artaquest-web/src/lib/autopublish.ts',
		$repo_root . '/artaquest-web/src/components/AutoPublishPanels.tsx',
		$repo_root . '/tools/distrokid-worker/worker.mjs',
	];
	foreach ( $guard_files as $gf ) {
		if ( is_file( $gf ) ) {
			$check( stripos( (string) file_get_contents( $gf ), $banned_platform ) === false, 'pipeline guard: ' . basename( $gf ) . ' has no removed platform reference' );
		}
	}

	// Admin can distribute another user's track.
	$GLOBALS['aq_test_uid']      = 1;
	$GLOBALS['aq_test_is_admin'] = true;
	$dist_adm = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_a ] ) );
	$check( is_array( $dist_adm ) && ! empty( $dist_adm['ok'] ), 'admin can distribute another creator track' );

	// 6. Non-AI release (ai_generated=0) is rejected on distribute.
	$GLOBALS['aq_test_uid']      = 42;
	$GLOBALS['aq_test_is_admin'] = false;
	$ing_human = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'        => 'Human Live Recording',
				'ai_generated' => '0',
			],
			[
				'audio' => [ 'name' => 'audio_only.mp3', 'tmp_name' => $f_mp3, 'error' => 0 ],
			]
		)
	);
	$tid_h  = (int) ( $ing_human['track_id'] ?? 0 );
	$dist_h = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_h ] ) );
	$check( is_array( $dist_h ) && ! empty( $dist_h['ok'] ), 'non-AI track can be distributed' );
	$check( is_array( \AQ\AutoPublishOutbox::get( 'track', $tid_h ) ), 'non-AI track creates an outbox row' );

	// 7. Scheduled auto-publish (`publish_at` >= 24h lead enforcement & tick release, #450).
	$too_soon_iso = gmdate( 'Y-m-d\TH:i:s\Z', $base_now + 3600 ); // 1 hour from now (< 24h)
	$r_soon       = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'      => 'Too Soon Release',
				'publish_at' => $too_soon_iso,
			],
			[
				'audio' => [ 'name' => 'audio_only.mp3', 'tmp_name' => $f_mp3, 'error' => 0 ],
			]
		)
	);
	$check( $r_soon instanceof \WP_REST_Response && $r_soon->get_status() === 400 && ( $r_soon->get_data()['error'] ?? '' ) === 'publish_at_too_soon', 'ingest rejects publish_at < 24h with 400 publish_at_too_soon' );

	$r_bad_dt = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'      => 'Bad Date Release',
				'publish_at' => 'tomorrow afternoon',
			],
			[
				'audio' => [ 'name' => 'audio_only.mp3', 'tmp_name' => $f_mp3, 'error' => 0 ],
			]
		)
	);
	$check( $r_bad_dt instanceof \WP_REST_Response && $r_bad_dt->get_status() === 400 && ( $r_bad_dt->get_data()['error'] ?? '' ) === 'invalid_publish_at', 'ingest rejects non-ISO publish_at with 400 invalid_publish_at' );

	$sched_ts  = $base_now + 90000; // 25 hours from now (>= 24h)
	$sched_iso = gmdate( 'Y-m-d\TH:i:s\Z', $sched_ts );
	$ing_sched = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'       => 'Scheduled Midnight Drop',
				'artist_name' => 'Arta Collective',
				'publish_at'  => $sched_iso,
				'publish_now' => '1', // must stay scheduled/draft until publish_at
			],
			[
				'audio'       => [ 'name' => 'track03.wav', 'tmp_name' => $f_wav, 'error' => 0 ],
				'video'       => [ 'name' => 'track03.mp4', 'tmp_name' => $f_mp4, 'error' => 0 ],
				'short_video' => [ 'name' => 'track03_short.mp4', 'tmp_name' => $f_short, 'error' => 0 ],
			]
		)
	);
	$check( is_array( $ing_sched ) && ! empty( $ing_sched['ok'] ), 'scheduled ingest (>=24h) succeeds' );
	$check( ( $ing_sched['state'] ?? '' ) === 'scheduled', 'scheduled ingest returns state=scheduled' );
	$check( ( $ing_sched['publish_at'] ?? '' ) === $sched_iso, 'scheduled ingest returns canonical UTC publish_at' );
	$check( is_file( (string) ( $ing_sched['media']['short_video_path'] ?? '' ) ), 'short_video stored on disk under aq-releases/{id}/' );
	$tid_s = (int) ( $ing_sched['track_id'] ?? 0 );

	$sched_track = \AQ\Data::one( 'SELECT status, track_state FROM wp_aq_tracks WHERE id = %d', [ $tid_s ] );
	$check( $sched_track['status'] === 'draft' && $sched_track['track_state'] === 'scheduled', 'scheduled track stays draft/scheduled before publish_at' );

	// Distribute with <24h explicit override fails.
	$r_dist_soon = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_s, 'publish_at' => $too_soon_iso ] ) );
	$check( $r_dist_soon instanceof \WP_REST_Response && $r_dist_soon->get_status() === 400, 'distribute rejects explicit publish_at < 24h with 400' );

	// Distribute honoring stored publish_at keeps track draft/scheduled and sets next_attempt_at = sched_ts.
	$dist_s = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_s ] ) );
	$check( is_array( $dist_s ) && ! empty( $dist_s['ok'] ) && ! empty( $dist_s['scheduled'] ), 'distribute honors stored future publish_at' );
	$sched_track2 = \AQ\Data::one( 'SELECT status, track_state FROM wp_aq_tracks WHERE id = %d', [ $tid_s ] );
	$check( $sched_track2['status'] === 'draft' && $sched_track2['track_state'] === 'scheduled', 'distribute keeps scheduled track non-public before publish_at' );
	$yt_job = \AQ\AutoPublishQueue::get_job_by_key( 'track', $tid_s, 'youtube' );
	$check( is_array( $yt_job ) && (int) $yt_job['next_attempt_at'] === $sched_ts, 'scheduled job next_attempt_at equals publish_at timestamp' );

	// Verify short_video routing: shorts/tiktok/instagram get short_video, youtube gets master video.
	$outbox_s  = \AQ\AutoPublishOutbox::get( 'track', $tid_s );
	$m_shorts  = \AQ\AutoPublishQueue::resolve_media( $outbox_s, 'shorts' );
	$m_tiktok  = \AQ\AutoPublishQueue::resolve_media( $outbox_s, 'tiktok' );
	$m_ig      = \AQ\AutoPublishQueue::resolve_media( $outbox_s, 'instagram' );
	$m_yt      = \AQ\AutoPublishQueue::resolve_media( $outbox_s, 'youtube' );
	$check( ( $m_shorts['video_bytes'] ?? '' ) === $short_bytes && null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'shorts', $m_shorts ), 'shorts uses dedicated short_video_path when present' );
	$check( ( $m_tiktok['video_bytes'] ?? '' ) === $short_bytes, 'tiktok prefers short_video_path when present' );
	$check( ( $m_ig['video_bytes'] ?? '' ) === $short_bytes, 'instagram prefers short_video_path when present' );
	$check( ( $m_yt['video_bytes'] ?? '' ) === $mp4_bytes, 'youtube uses master landscape video_path' );

	// Before publish_at: tick() does NOT publish scheduled track or claim its jobs.
	// Clear earlier immediate outbox & job rows so tick() only sees our scheduled track.
	$pdo->exec( 'DELETE FROM wp_aq_autopublish_jobs WHERE item_id != ' . $tid_s );
	$pdo->exec( 'DELETE FROM wp_aq_autopublish_outbox WHERE item_id != ' . $tid_s );
	\AQ\AutoPublishQueue::set_enabled( true );
	$dispatched = [];
	\AQ\AutoPublishQueue::$secret_resolver = static fn( $n ) => 'test_secret_' . $n;
	\AQ\AutoPublishQueue::$dispatcher      = static function ( $pf, $m, $gs ) use ( &$dispatched ) {
		$dispatched[] = $pf;
		return [ 'status' => 'published', 'id' => 'post_' . $pf, 'url' => 'https://example.com/' . $pf ];
	};

	$tick_early = \AQ\AutoPublishQueue::tick( 20 );
	$check( (int) ( $tick_early['scheduled_published'] ?? -1 ) === 0 && (int) ( $tick_early['claimed'] ?? -1 ) === 0, 'tick before publish_at publishes 0 tracks and claims 0 jobs' );
	$sched_track3 = \AQ\Data::one( 'SELECT status, track_state FROM wp_aq_tracks WHERE id = %d', [ $tid_s ] );
	$check( $sched_track3['status'] === 'draft' && $sched_track3['track_state'] === 'scheduled', 'track remains draft/scheduled before publish_at' );

	// Advance clock to publish_at: tick() publishes track and dispatches all 9 platforms!
	$cur_now  = $sched_ts;
	$tick_due = \AQ\AutoPublishQueue::tick( 20 );
	$check( (int) ( $tick_due['scheduled_published'] ?? 0 ) === 1, 'tick at publish_at transitions scheduled track to live' );
	$check( (int) ( $tick_due['claimed'] ?? 0 ) === count( \AQ\AutoPublishQueue::TARGET_PLATFORMS ) && count( $dispatched ) === count( \AQ\AutoPublishQueue::TARGET_PLATFORMS ), 'tick at publish_at claims and dispatches every scheduled platform job' );
	$sched_track4 = \AQ\Data::one( 'SELECT status, track_state FROM wp_aq_tracks WHERE id = %d', [ $tid_s ] );
	$check( $sched_track4['status'] === 'published' && $sched_track4['track_state'] === 'live', 'track transitions to published/live at publish_at' );

	// 8. Large master video (>16 MiB inline cap, up to 512 MiB) streams via video_path without OOM (#450).
	$check( \AQ\ReleaseIngest::MAX_MEDIA_BYTES === 536870912, 'ReleaseIngest::MAX_MEDIA_BYTES raised to 512 MiB' );
	$check( \AQ\AutoPublishQueue::MAX_MEDIA_BYTES === 536870912, 'AutoPublishQueue::MAX_MEDIA_BYTES raised to 512 MiB' );
	$large_dir  = $uploads_dir . '/aq-releases/999';
	mkdir( $large_dir, 0755, true );
	$large_file = $large_dir . '/video.mp4';
	$large_size = 17 * 1024 * 1024; // 17 MiB (> 16 MiB INLINE_MEDIA_BYTES)
	$fh         = fopen( $large_file, 'wb' );
	fwrite( $fh, "\x00\x00\x00\x18ftypisom" );
	ftruncate( $fh, $large_size );
	fclose( $fh );

	$large_outbox = [
		'kind'       => 'track',
		'item_id'    => 999,
		'creator_id' => 42,
		'public_url' => 'https://artaquest.com/listen/999/',
		'meta_json'  => json_encode( [
			'title'      => 'Large Master Video',
			'video_path' => $large_file,
			'video_mime' => 'video/mp4',
		] ),
	];
	$large_media = \AQ\AutoPublishQueue::resolve_media( $large_outbox, 'tiktok' );
	$check( ! isset( $large_media['video_bytes'] ), 'resolve_media does not load >16 MiB video into video_bytes RAM' );
	$check( ( $large_media['video_path'] ?? '' ) === realpath( $large_file ) && (int) ( $large_media['video_size'] ?? 0 ) === $large_size, 'resolve_media exposes validated video_path and video_size for >16 MiB video' );
	$check( null === \AQ\AutoPublishQueue::media_skip_reason( 'track', 'tiktok', $large_media ), 'media_skip_reason accepts path-backed >16 MiB video' );

	// Exercise LyricVideoPublisher::publish('tiktok', ...) chunked reads from video_path across 2 chunks (10 MiB + 7 MiB).
	$tiktok_chunks = [];
	\AQ\LyricVideoPublisher::$sleep_fn = static function ( $s ) {};
	\AQ\LyricVideoPublisher::$http     = static function ( $method, $url, $args ) use ( &$tiktok_chunks ) {
		if ( strpos( $url, 'creator_info' ) !== false ) {
			return [ 200, json_encode( [ 'error' => [ 'code' => 'ok' ], 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'SELF_ONLY' ] ] ] ) ];
		}
		if ( strpos( $url, 'video/init/' ) !== false ) {
			return [ 200, json_encode( [ 'error' => [ 'code' => 'ok' ], 'data' => [ 'publish_id' => 'pub_999', 'upload_url' => 'https://upload.tiktok.example/put' ] ] ) ];
		}
		if ( $method === 'PUT' && strpos( $url, 'upload.tiktok.example' ) !== false ) {
			$tiktok_chunks[] = strlen( (string) ( $args['body'] ?? '' ) );
			return [ 201, '' ];
		}
		if ( strpos( $url, 'status/fetch/' ) !== false ) {
			return [ 200, json_encode( [ 'error' => [ 'code' => 'ok' ], 'data' => [ 'status' => 'PUBLISH_COMPLETE', 'publicly_available_post_id' => [ '777888' ] ] ] ) ];
		}
		return [ 404, '{}' ];
	};
	$tt_res = \AQ\LyricVideoPublisher::publish( 'tiktok', $large_media, static fn( $n ) => 'tok_12345' );
	\AQ\LyricVideoPublisher::$http     = null;
	\AQ\LyricVideoPublisher::$sleep_fn = null;
	$check( ( $tt_res['status'] ?? '' ) === 'published', 'LyricVideoPublisher streams >16 MiB video_path to TikTok successfully' );
	$check( $tiktok_chunks === [ 10485760, $large_size - 10485760 ], 'TikTok chunked upload read exact 10 MiB + 7 MiB slices from video_path' );

	// 9. aquest.php, Health.php, and CastRelay.php wiring checks.
	$aq_php    = (string) file_get_contents( dirname( __DIR__ ) . '/aquest.php' );
	$health    = (string) file_get_contents( $src_dir . 'Health.php' );
	$castrelay = (string) file_get_contents( $src_dir . 'CastRelay.php' );
	$check( strpos( $aq_php, "'ReleaseIngest'" ) !== false, 'aquest.php eager-loads ReleaseIngest' );
	$check( strpos( $aq_php, "AQ\\\\ReleaseIngest', 'register_rest'" ) !== false, 'aquest.php wires ReleaseIngest::register_rest on rest_api_init' );
	$check( strpos( $health, "'aq_autopublish_tick'" ) !== false, 'Health::CRONS monitors aq_autopublish_tick' );
	$check( strpos( $castrelay, 'AutoPublishQueue::tick( 3 )' ) !== false, 'CastRelay::rest_tick invokes AutoPublishQueue::tick with bounded batch size 3' );
	$check( strpos( $castrelay, "Cron::guard( 'aq_autopublish_tick'" ) !== false, 'CastRelay::rest_tick wraps AutoPublishQueue::tick in Cron::guard(aq_autopublish_tick)' );
	$pos_self_tick = strpos( $castrelay, '$act = self::tick( false );' );
	$pos_ap_tick   = strpos( $castrelay, 'AutoPublishQueue::tick( 3 )' );
	$check( $pos_self_tick !== false && $pos_ap_tick !== false && $pos_self_tick < $pos_ap_tick, 'CastRelay::rest_tick runs self::tick(false) before AutoPublishQueue::tick' );
	$check( \AQ\AutoPublishQueue::LEASE_SECONDS === 600, 'AutoPublishQueue::LEASE_SECONDS raised to 600s to match Cron::guard TTL' );

	// 10. Regression test (MUST 1): >200 already-published scheduled tracks in outbox must NOT block track #206+.
	$past_iso   = gmdate( 'Y-m-d\TH:i:s\Z', $cur_now - 3600 );
	$past_meta  = json_encode( [ 'title' => 'Old Published Track', 'publish_at' => $past_iso ] );
	$ins_track  = $pdo->prepare( 'INSERT INTO wp_aq_tracks (author_id, slug, title, status, track_state, created, updated) VALUES (42, ?, ?, ?, ?, ?, ?)' );
	$ins_outbox = $pdo->prepare( 'INSERT INTO wp_aq_autopublish_outbox (kind, item_id, creator_id, ai_generated, studio, public_url, meta_json, status, created, updated) VALUES (\'track\', ?, 42, 1, \'artasound\', ?, ?, \'pending\', ?, ?)' );
	for ( $i = 1; $i <= 205; $i++ ) {
		$ins_track->execute( [ 'pub-sched-' . $i, 'Published ' . $i, 'published', 'live', $cur_now - 7200, $cur_now - 3600 ] );
		$oid = (int) $pdo->lastInsertId();
		$ins_outbox->execute( [ $oid, 'https://artaquest.com/listen/' . $oid . '/', $past_meta, $cur_now - 7200, $cur_now - 3600 ] );
	}
	$ins_track->execute( [ 'due-sched-206', 'Due Track 206', 'draft', 'scheduled', $cur_now - 7200, $cur_now - 7200 ] );
	$tid_206 = (int) $pdo->lastInsertId();
	$ins_outbox->execute( [ $tid_206, 'https://artaquest.com/listen/' . $tid_206 . '/', json_encode( [ 'title' => 'Due Track 206', 'publish_at' => $past_iso ] ), $cur_now - 7200, $cur_now - 7200 ] );

	$pub_after_205 = \AQ\AutoPublishQueue::publish_due_scheduled_tracks();
	$row_206       = \AQ\Data::one( 'SELECT status, track_state FROM wp_aq_tracks WHERE id = %d', [ $tid_206 ] );
	$check( $pub_after_205 === 1, 'publish_due_scheduled_tracks publishes due track #206 even after 205 already-published outbox rows' );
	$check( ( $row_206['status'] ?? '' ) === 'published' && ( $row_206['track_state'] ?? '' ) === 'live', 'track #206 transitioned to published/live after >200 published rows' );

	// Exercise Cron::guard('aq_autopublish_tick', ...) to confirm stats are recorded for Health::CRONS.
	\AQ\Cron::guard( 'aq_autopublish_tick', static function () { \AQ\AutoPublishQueue::tick( 3 ); }, 600 );
	$ap_stats = \AQ\Cron::stats()['aq_autopublish_tick'] ?? [];
	$check( (int) ( $ap_stats['ok'] ?? 0 ) >= 1 && ( $ap_stats['err'] ?? 'x' ) === '', 'Cron::guard(aq_autopublish_tick) records ok stats with empty err' );

	// 11. Regression test (#473 / #480): API tokens (even read-only) must NEVER pass ReleaseIngest auth.
	require_once $src_dir . 'Api.php';
	$tok_prop = new \ReflectionProperty( '\AQ\Api', 'token' );
	$tok_prop->setAccessible( true );
	$GLOBALS['aq_test_uid']      = 42;
	$GLOBALS['aq_test_is_admin'] = false;
	$check( \AQ\ReleaseIngest::session_user_ok() === true, 'session_user_ok allows signed-in browser session without API token' );
	$tok_prop->setValue( null, [ 'id' => 7, 'user_id' => 42, 'scopes' => 'read' ] );
	try {
		$check( \AQ\Api::via_token() === true, 'Api::via_token is active for regression test' );
		$check( \AQ\ReleaseIngest::session_user_ok() === false, 'session_user_ok rejects personal access tokens' );
		$tok_ingest = \AQ\ReleaseIngest::rest_ingest( new T_Ingest_Request( [ 'title' => 'Token Upload' ], [] ) );
		$check(
			$tok_ingest instanceof \WP_REST_Response
				&& $tok_ingest->get_status() === 403
				&& ( $tok_ingest->get_data()['error'] ?? '' ) === 'session_only',
			'rest_ingest rejects API token with 403 session_only'
		);
		$tok_dist = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_206 ] ) );
		$check(
			$tok_dist instanceof \WP_REST_Response
				&& $tok_dist->get_status() === 403
				&& ( $tok_dist->get_data()['error'] ?? '' ) === 'session_only',
			'rest_distribute rejects API token with 403 session_only'
		);
	} finally {
		$tok_prop->setValue( null, null );
	}
	$check( \AQ\ReleaseIngest::session_user_ok() === true, 'session_user_ok works again after clearing API token' );

	// 12. Regression test (#629): rest_ingest() writes lyrics to aq_tracks.lyrics (not manuscript),
	//     and DistroKid::build_release_payload() + rest_distribute() read aq_tracks.lyrics.
	$GLOBALS['aq_test_uid']      = 42;
	$GLOBALS['aq_test_is_admin'] = false;
	$sample_lyrics               = "[Verse 1]\nLine one\nLine two";
	$ing_lyrics                  = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'       => 'Lyrics Column Regression',
				'caption'     => 'Caption stays separate from lyrics.',
				'lyrics'      => $sample_lyrics,
				'publish_now' => '1',
			],
			[
				'audio' => [ 'name' => 'audio_only.mp3', 'tmp_name' => $f_mp3, 'error' => 0 ],
			]
		)
	);
	$check( is_array( $ing_lyrics ) && ! empty( $ing_lyrics['ok'] ), '#629 ingest with lyrics returns ok=true' );
	$tid_lyrics = (int) ( $ing_lyrics['track_id'] ?? 0 );
	$row_lyrics = \AQ\Data::one( 'SELECT * FROM wp_aq_tracks WHERE id = %d', [ $tid_lyrics ] );
	$check( is_array( $row_lyrics ) && ( $row_lyrics['kind'] ?? '' ) === 'music', '#629 ingested track has kind=music' );
	$check( (string) ( $row_lyrics['lyrics'] ?? '' ) === $sample_lyrics, '#629 rest_ingest populates aq_tracks.lyrics' );
	$check( (string) ( $row_lyrics['manuscript'] ?? '' ) === '', '#629 rest_ingest leaves aq_tracks.manuscript empty' );
	$check( (string) ( $row_lyrics['summary'] ?? '' ) === 'Caption stays separate from lyrics.', '#629 rest_ingest keeps caption in aq_tracks.summary' );

	// DistroKid reads lyrics directly from the track row when no override is passed.
	$dk_payload = \AQ\DistroKid::build_release_payload( $row_lyrics, [], [] );
	$check( (string) ( $dk_payload['lyrics'] ?? '' ) === $sample_lyrics, '#629 DistroKid::build_release_payload reads aq_tracks.lyrics' );

	// When release-meta.json is absent, rest_distribute() falls back to aq_tracks.lyrics.
	$meta_file_lyrics = $uploads_dir . DIRECTORY_SEPARATOR . \AQ\ReleaseIngest::SUBDIR . DIRECTORY_SEPARATOR . $tid_lyrics . DIRECTORY_SEPARATOR . \AQ\ReleaseIngest::META_FILENAME;
	@unlink( $meta_file_lyrics );
	$dist_lyrics = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_lyrics ] ) );
	$check( is_array( $dist_lyrics ) && ! empty( $dist_lyrics['ok'] ), '#629 rest_distribute succeeds without release-meta.json' );
	$outbox_lyrics = \AQ\AutoPublishOutbox::get( 'track', $tid_lyrics );
	$meta_lyrics   = \AQ\Data::dec( (string) ( $outbox_lyrics['meta_json'] ?? '' ) );
	$check( (string) ( $meta_lyrics['lyrics'] ?? '' ) === $sample_lyrics, '#629 rest_distribute falls back to aq_tracks.lyrics when release-meta.json is missing' );

	// Legacy fallback: a pre-fix track row with empty lyrics and populated manuscript still distributes lyrics.
	$legacy_lyrics = "[Legacy Verse]\nPreserved from manuscript";
	$tid_legacy    = (int) \AQ\Data::insert(
		'aq_tracks',
		[
			'author_id'   => 42,
			'slug'        => 'legacy-manuscript-lyrics-629',
			'title'       => 'Legacy Manuscript Track',
			'kind'        => 'music',
			'voice'       => '',
			'seconds'     => 0,
			'brief'       => 'Legacy ingest',
			'manuscript'  => $legacy_lyrics,
			'summary'     => 'Legacy summary',
			'lyrics'      => '',
			'audio_url'   => $uploads_url . '/aq-releases/legacy/audio.mp3',
			'audio_mime'  => 'audio/mpeg',
			'cover'       => '',
			'rights_ok'   => 1,
			'status'      => 'published',
			'track_state' => 'live',
			'created'     => $cur_now,
			'updated'     => $cur_now,
		]
	);
	\AQ\AutoPublishOutbox::set_ai_metadata( 'track', $tid_legacy, true, 'release-ingest' );
	$dist_legacy   = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_legacy ] ) );
	$check( is_array( $dist_legacy ) && ! empty( $dist_legacy['ok'] ), '#629 rest_distribute succeeds on legacy manuscript-only track' );
	$outbox_legacy = \AQ\AutoPublishOutbox::get( 'track', $tid_legacy );
	$meta_legacy   = \AQ\Data::dec( (string) ( $outbox_legacy['meta_json'] ?? '' ) );
	$check( (string) ( $meta_legacy['lyrics'] ?? '' ) === $legacy_lyrics, '#629 rest_distribute falls back to aq_tracks.manuscript for legacy pre-fix tracks' );

	// Ingest with lyrics and empty caption still populates both lyrics and summary fallback while keeping manuscript empty.
	$ing_nocap = \AQ\ReleaseIngest::rest_ingest(
		new T_Ingest_Request(
			[
				'title'       => 'Lyrics Only No Caption',
				'lyrics'      => $sample_lyrics,
				'publish_now' => '0',
			],
			[
				'audio' => [ 'name' => 'audio_only.mp3', 'tmp_name' => $f_mp3, 'error' => 0 ],
			]
		)
	);
	$tid_nocap = (int) ( $ing_nocap['track_id'] ?? 0 );
	$row_nocap = \AQ\Data::one( 'SELECT lyrics, manuscript, summary FROM wp_aq_tracks WHERE id = %d', [ $tid_nocap ] );
	$check( (string) ( $row_nocap['lyrics'] ?? '' ) === $sample_lyrics && (string) ( $row_nocap['manuscript'] ?? '' ) === '' && (string) ( $row_nocap['summary'] ?? '' ) === $sample_lyrics, '#629 ingest without caption stores lyrics in lyrics + summary and keeps manuscript empty' );

	// Cleanup temp files.
	\AQ\ReleaseIngest::reset_seams();
	\AQ\AutoPublishQueue::reset_seams();
	$rm = static function ( $dir ) use ( &$rm ) {
		if ( ! is_dir( $dir ) ) { return; }
		foreach ( scandir( $dir ) ?: [] as $f ) {
			if ( $f === '.' || $f === '..' ) { continue; }
			$p = $dir . DIRECTORY_SEPARATOR . $f;
			is_dir( $p ) ? $rm( $p ) : @unlink( $p );
		}
		@rmdir( $dir );
	};
	$rm( $tmp_root );

	if ( $fail > 0 ) {
		echo "FAILED: {$fail} failed, {$pass} passed\n";
		exit( 1 );
	}
	echo "OK  test-release-ingest.php ({$pass} assertions passed)\n";
	exit( 0 );
}
