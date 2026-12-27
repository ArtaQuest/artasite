<?php
/**
 * Standalone unit + SQLite integration test harness for AQ\ReleaseIngest,
 * AutoPublishOutbox media/release meta preservation, and AutoPublishQueue
 * resolve_media() URL fallback (#416).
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

	\AQ\ReleaseIngest::$uploads_dir           = $uploads_dir;
	\AQ\ReleaseIngest::$uploads_url           = $uploads_url;
	\AQ\ReleaseIngest::$allow_local_tmp_files = true;
	\AQ\AutoPublishQueue::$uploads_dir        = $uploads_dir;
	\AQ\AutoPublishQueue::$uploads_url        = $uploads_url;
	\AQ\AutoPublishQueue::$now_fn             = static fn() => 1766700000;

	// Build minimal valid fixture files with real magic headers.
	$wav_bytes = "RIFF\x24\x00\x00\x00WAVEfmt " . str_repeat( "\x00", 64 );
	$mp3_bytes = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat( "\x00", 64 );
	$mp4_bytes = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2" . str_repeat( "\x00", 64 );
	$png_bytes = "\x89PNG\r\n\x1a\n" . str_repeat( "\x00", 64 );
	$nb_bytes  = json_encode( [ 'nbformat' => 4, 'nbformat_minor' => 5, 'cells' => [], 'metadata' => new \stdClass() ] );

	$f_wav = $fixture_dir . '/track03.wav';
	$f_mp3 = $fixture_dir . '/audio_only.mp3';
	$f_mp4 = $fixture_dir . '/track03.mp4';
	$f_png = $fixture_dir . '/cover.png';
	$f_nb  = $fixture_dir . '/track03.ipynb';
	$f_bad = $fixture_dir . '/fake.wav';
	file_put_contents( $f_wav, $wav_bytes );
	file_put_contents( $f_mp3, $mp3_bytes );
	file_put_contents( $f_mp4, $mp4_bytes );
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
	$check( count( $qpf ) === count( \AQ\AutoPublishQueue::TARGET_PLATFORMS ), 'video-bearing track queues all 9 social platforms' );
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

	// 5. Audio-only release with publish_now=1 queues SoundCloud only (not video platforms).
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
	$tid_a = (int) ( $ing_audio['track_id'] ?? 0 );
	$dist_a = \AQ\ReleaseIngest::rest_distribute( new T_Ingest_Request( [ 'id' => $tid_a ] ) );
	$check( is_array( $dist_a ) && ( $dist_a['queued_platforms'] ?? [] ) === [ 'soundcloud' ], 'audio-only track queues soundcloud only' );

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
	$check( $dist_h instanceof \WP_REST_Response && $dist_h->get_status() === 400, 'non-AI track is rejected on distribute with 400' );
	$check( null === \AQ\AutoPublishOutbox::get( 'track', $tid_h ), 'non-AI track creates no outbox row' );

	// 7. aquest.php wiring check.
	$aq_php = (string) file_get_contents( dirname( __DIR__ ) . '/aquest.php' );
	$check( strpos( $aq_php, "'ReleaseIngest'" ) !== false, 'aquest.php eager-loads ReleaseIngest' );
	$check( strpos( $aq_php, "AQ\\\\ReleaseIngest', 'register_rest'" ) !== false, 'aquest.php wires ReleaseIngest::register_rest on rest_api_init' );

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
