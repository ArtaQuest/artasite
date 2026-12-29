<?php
/**
 * Standalone unit + SQLite integration test harness for AQ\AutoPublishQueue (#354).
 *
 * Exercises (zero real HTTP calls):
 *   1. Self-installed `aq_autopublish_jobs` table with UNIQUE(kind, item_id, platform).
 *   2. Admin kill switch (`aq_autopublish_enabled`) defaults OFF; stops claiming/dispatching until enabled.
 *   3. Outbox expansion dedupes per (kind, item_id, platform), skips `unpublished` outbox rows,
 *      expands past `$limit` without starvation, and marks queued/retry jobs `skipped` if unpublished.
 *   4. Concurrent claim safety: two workers cannot claim the same due job.
 *   5. Lease expiration & checkpoint recovery: a crash after `checkpoint_post()` lets a second
 *      worker reclaim the expired lease and finalize to `published` WITHOUT uploading twice
 *      (including at `attempts >= MAX_ATTEMPTS`), while expired uncheckpointed jobs at MAX_ATTEMPTS
 *      are swept to `dead`.
 *   6. Exponential backoff schedule (60, 120, 240, 480) and dead-letter (`dead`) after MAX_ATTEMPTS (5).
 *   7. Missing credentials -> `not_connected` (not retried forever), while configured platforms succeed.
 *   8. Per-platform media mapping & safe local upload reads (uploads-dir realpath containment + byte cap).
 *   9. Secret scrubbing: `last_error` is scrubbed through `LyricVideoPublisher::scrub_secrets()`.
 *  10. REST auth & contracts: admin status/toggle/retry reject non-admin and API-token callers with 403,
 *      never expose secret values, refuse retry on published/running/checkpointed jobs (409), omit
 *      `claim_token` on retry response, and creator status returns only caller's items.
 *  11. `aquest.php` + `Rest.php` wiring (eager load, ensure_table, aq_cron_on, deactivation hook, routes).
 *
 * Run: php wp-content/plugins/aquest/tools/test-autopublish-queue.php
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

	$GLOBALS['aq_test_options']   = [];
	$GLOBALS['aq_test_uid']       = 0;
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;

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
	function current_user_can( $cap ) {
		return $cap === 'manage_options' && ! empty( $GLOBALS['aq_test_is_admin'] );
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function esc_url_raw( $u ) {
		return trim( (string) $u );
	}
	function wp_json_encode( $v, $flags = 0 ) {
		return json_encode( $v, $flags );
	}
	function add_action( $tag, $cb, $prio = 10, $args = 1 ) { return true; }
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { return true; }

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

	/** Convert MySQL CREATE TABLE DDL to SQLite DDL while preserving UNIQUE keys. */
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

	final class T_Queue_Request {
		private $params;
		public function __construct( array $params = [] ) { $this->params = $params; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
	}

	final class T_Queue_Wpdb {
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
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return '%d' === $m[0] ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) {
			// Translate MySQL `INSERT IGNORE INTO` to SQLite `INSERT OR IGNORE INTO`.
			$sql = preg_replace( '/^\s*INSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', (string) $sql );
			try {
				return $this->pdo->exec( $sql );
			} catch ( \PDOException $e ) {
				if ( $this->suppress ) { return false; }
				throw $e;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			$stmt = $this->pdo->query( $sql );
			return $stmt ? $stmt->fetchAll( \PDO::FETCH_ASSOC ) : [];
		}
		public function get_row( $sql, $output = ARRAY_A ) {
			$rows = $this->get_results( $sql, $output );
			return $rows ? $rows[0] : null;
		}
		public function get_var( $sql ) {
			$stmt = $this->pdo->query( $sql );
			if ( ! $stmt ) { return null; }
			$v = $stmt->fetchColumn( 0 );
			return false === $v ? null : $v;
		}
		public function insert( $table, $data ) {
			$cols = array_keys( $data );
			$vals = array_map( fn( $v ) => is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ), array_values( $data ) );
			$sql  = "INSERT INTO {$table} (" . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')';
			$rc   = $this->query( $sql );
			if ( false === $rc ) { return false; }
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		public function update( $table, $data, $where ) {
			$sets = [];
			foreach ( $data as $c => $v ) {
				$sets[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$conds = [];
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			return $this->query( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $conds ) );
		}
	}
}

namespace AQ {
	// Minimal stubs for Api::via_token() and Rest helpers so AutoPublishQueue runs standalone.
	if ( ! class_exists( '\\AQ\\Api', false ) ) {
		final class Api {
			public static function via_token() { return ! empty( $GLOBALS['aq_test_via_token'] ); }
		}
	}
	if ( ! class_exists( '\\AQ\\Rest', false ) ) {
		final class Rest {
			public static function err( $code, $msg, $status = 400, $extra = [] ) {
				return new \WP_REST_Response( array_merge( (array) $extra, [ 'error' => $code, 'message' => $msg ] ), $status );
			}
			public static function p( $req, $key, $default = '' ) {
				$v = $req->get_param( $key );
				return $v === null ? $default : $v;
			}
			public static function pint( $req, $key, $default = 0 ) {
				$v = $req->get_param( $key );
				return $v === null ? $default : (int) $v;
			}
		}
	}
}

namespace {
	require dirname( __DIR__ ) . '/src/Data.php';
	require dirname( __DIR__ ) . '/src/AutoPublishOutbox.php';
	require dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';
	require dirname( __DIR__ ) . '/src/AutoPublishQueue.php';

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$wpdb = new T_Queue_Wpdb( $pdo );

	$pass = 0;
	$fail = 0;
	$ok   = function ( $cond, $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$msg}\n";
		}
	};

	$now = 1770000000;
	\AQ\AutoPublishQueue::$now_fn = function () use ( &$now ) { return $now; };

	// Install outbox, queue, and tracks tables.
	\AQ\AutoPublishOutbox::ensure_table();
	\AQ\AutoPublishQueue::ensure_table();
	$pdo->exec( "CREATE TABLE wp_aq_tracks (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		status TEXT NOT NULL DEFAULT 'draft',
		track_state TEXT NOT NULL DEFAULT '',
		updated INTEGER NOT NULL DEFAULT 0
	)" );

	// 1. Admin kill switch defaults OFF.
	$ok( \AQ\AutoPublishQueue::is_enabled() === false, 'kill switch aq_autopublish_enabled defaults OFF' );

	// Seed outbox rows: 1 pending film (creator 11), 1 pending track (creator 12),
	// 1 pending illustration (creator 11), and 1 unpublished film (creator 11).
	\AQ\AutoPublishOutbox::record( 'film', 101, 11, [ 'ai_generated' => true, 'studio' => 'artafilm', 'title' => 'Solar Film', 'public_url' => 'https://artaquest.com/film/101/' ] );
	\AQ\AutoPublishOutbox::record( 'track', 202, 12, [ 'ai_generated' => true, 'studio' => 'artasound', 'title' => 'Dawn Track', 'public_url' => 'https://artaquest.com/listen/202/' ] );
	\AQ\AutoPublishOutbox::record( 'illustration', 303, 11, [ 'ai_generated' => true, 'studio' => 'artaillustration', 'title' => 'Star Plate', 'public_url' => 'https://artaquest.com/illustration/303/' ] );
	\AQ\AutoPublishOutbox::record( 'film', 104, 11, [ 'ai_generated' => true, 'studio' => 'artafilm', 'title' => 'Pulled Film', 'public_url' => 'https://artaquest.com/film/104/' ] );
	\AQ\AutoPublishOutbox::mark_unpublished( 'film', 104, 'deleted' );

	// 2. While kill switch is OFF, tick() and claim_next() do zero work.
	$tick_off = \AQ\AutoPublishQueue::tick();
	$ok( $tick_off['enabled'] === false && $tick_off['claimed'] === 0 && $tick_off['processed'] === 0, 'tick() does nothing while kill switch is OFF' );
	$ok( \AQ\AutoPublishQueue::claim_next( 5 ) === [], 'claim_next() returns empty while kill switch is OFF' );

	// 3. Outbox expansion dedupes per (kind, item_id, platform), ignores unpublished rows, and advances past $limit without starvation.
	$exp_batch1 = \AQ\AutoPublishQueue::expand_outbox( 2, [ 'youtube', 'instagram', 'soundcloud' ] );
	$ok( $exp_batch1['outbox_seen'] === 2 && $exp_batch1['jobs_created'] === 6, 'expand_outbox(2) expands first 2 pending items (6 jobs)' );
	$exp_batch2 = \AQ\AutoPublishQueue::expand_outbox( 2, [ 'youtube', 'instagram', 'soundcloud' ] );
	$ok( $exp_batch2['outbox_seen'] === 1 && $exp_batch2['jobs_created'] === 3, 'second expand_outbox(2) advances to 3rd pending item without starvation (3 jobs)' );
	$exp_batch3 = \AQ\AutoPublishQueue::expand_outbox( 2, [ 'youtube', 'instagram', 'soundcloud' ] );
	$ok( $exp_batch3['outbox_seen'] === 0 && $exp_batch3['jobs_created'] === 0, 'third expand_outbox(2) sees 0 unexpanded rows and creates 0 duplicates' );
	$ok( \AQ\AutoPublishQueue::get_job_by_key( 'film', 104, 'youtube' ) === null, 'unpublished outbox row never gets a job' );

	// 4. Enable kill switch; test concurrent claim isolation (two workers cannot claim the same job).
	\AQ\AutoPublishQueue::set_enabled( true );
	$ok( \AQ\AutoPublishQueue::is_enabled() === true, 'set_enabled(true) turns kill switch ON' );
	$w1 = \AQ\AutoPublishQueue::claim_next( 1, 'workerA' );
	$w2 = \AQ\AutoPublishQueue::claim_next( 1, 'workerB' );
	$ok( count( $w1 ) === 1 && count( $w2 ) === 1 && (int) $w1[0]['id'] !== (int) $w2[0]['id'], 'two workers claim distinct jobs (never the same job)' );
	$ok( $w1[0]['status'] === 'running' && (int) $w1[0]['attempts'] === 1 && (int) $w1[0]['lease_until'] === $now + \AQ\AutoPublishQueue::LEASE_SECONDS, 'claimed job has running status, attempts=1, and lease_until' );

	// Reset those two claims back to queued so we can run deterministic per-scenario tests cleanly.
	$pdo->exec( "UPDATE wp_aq_autopublish_jobs SET status = 'queued', attempts = 0, lease_until = 0, claim_token = ''" );

	// 5. Configure secrets for youtube + soundcloud (leave instagram NOT connected).
	$secret_map = [
		'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'yt-cid-secret-111',
		'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'yt-csec-secret-222',
		'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'yt-rtok-secret-333',
		'SOUNDCLOUD_ACCESS_TOKEN'         => 'sc-tok-secret-444',
	];
	\AQ\AutoPublishQueue::$secret_resolver = function ( $name ) use ( &$secret_map ) {
		return $secret_map[ $name ] ?? '';
	};
	\AQ\AutoPublishQueue::$media_resolver = function ( array $outbox, $platform ) {
		$kind = (string) ( $outbox['kind'] ?? '' );
		$base = [ 'title' => 'Title', 'caption' => 'Caption', 'creator_id' => (int) $outbox['creator_id'] ];
		if ( $kind === 'film' ) {
			$base['video_bytes'] = 'FAKE_MP4_BYTES';
			$base['video_mime']  = 'video/mp4';
		} elseif ( $kind === 'track' ) {
			$base['audio_bytes'] = 'FAKE_MP3_BYTES';
			$base['audio_mime']  = 'audio/mpeg';
		}
		// illustration intentionally has neither video_bytes nor audio_bytes.
		return $base;
	};

	// 5a. Checkpoint + crash + lease reclaim -> MUST NOT upload twice!
	$upload_calls = [];
	\AQ\AutoPublishQueue::$dispatcher = function ( $platform, array $media, callable $get_secret ) use ( &$upload_calls ) {
		$upload_calls[] = $platform . ':' . ( $media['creator_id'] ?? 0 );
		return [
			'status' => 'published',
			'id'     => 'ext_' . $platform . '_001',
			'url'    => 'https://example.test/' . $platform . '/ext_001',
		];
	};
	// Simulate crash right after checkpoint on film 101 youtube job.
	$film_yt_job = \AQ\AutoPublishQueue::get_job_by_key( 'film', 101, 'youtube' );
	$pdo->exec( "UPDATE wp_aq_autopublish_jobs SET next_attempt_at = " . ( $now - 10 ) . " WHERE id = " . (int) $film_yt_job['id'] );
	$claimed_yt = \AQ\AutoPublishQueue::claim_next( 1, 'crashWorker' );
	$ok( count( $claimed_yt ) === 1 && (int) $claimed_yt[0]['id'] === (int) $film_yt_job['id'], 'claimed film/youtube job for crash test' );

	\AQ\AutoPublishQueue::$after_checkpoint = function () {
		throw new \RuntimeException( 'simulated worker crash after checkpoint' );
	};
	$crashed = false;
	try {
		\AQ\AutoPublishQueue::process_job( $claimed_yt[0] );
	} catch ( \RuntimeException $e ) {
		$crashed = true;
	}
	\AQ\AutoPublishQueue::$after_checkpoint = null;

	$mid = \AQ\AutoPublishQueue::get_job( (int) $film_yt_job['id'] );
	$ok( $crashed && $mid['status'] === 'running' && $mid['platform_post_id'] === 'ext_youtube_001', 'crash after checkpoint leaves job running WITH platform_post_id persisted' );
	$ok( count( $upload_calls ) === 1, 'upload called exactly once before crash' );

	// Before lease expires, another worker cannot reclaim it.
	$now += 60;
	$early = \AQ\AutoPublishQueue::claim_next( 1, 'earlyWorker' );
	$ok( empty( $early ) || (int) $early[0]['id'] !== (int) $film_yt_job['id'], 'active lease cannot be stolen before lease_until' );
	if ( ! empty( $early ) ) {
		// Release the unrelated job we just picked up so it stays queued for the next test.
		$pdo->exec( "UPDATE wp_aq_autopublish_jobs SET status = 'queued', attempts = 0, lease_until = 0, claim_token = '' WHERE id = " . (int) $early[0]['id'] );
	}

	// Advance past lease_until -> reclaim and finalize WITHOUT re-uploading.
	$now += \AQ\AutoPublishQueue::LEASE_SECONDS + 10;
	$reclaimed = \AQ\AutoPublishQueue::claim_next( 1, 'recoveryWorker' );
	$ok( count( $reclaimed ) === 1 && (int) $reclaimed[0]['id'] === (int) $film_yt_job['id'], 'expired lease is reclaimed by recovery worker' );
	$res_rec   = \AQ\AutoPublishQueue::process_job( $reclaimed[0] );
	$after_rec = \AQ\AutoPublishQueue::get_job( (int) $film_yt_job['id'] );
	$ok( ! empty( $res_rec['finalized_from_checkpoint'] ) && $after_rec['status'] === 'published' && $after_rec['platform_post_id'] === 'ext_youtube_001', 'reclaimed job finalizes to published from checkpoint' );
	$ok( count( $upload_calls ) === 1, 'recovery from checkpoint NEVER triggers a second upload' );

	// 6. Process remaining 8 jobs via tick() -> verify not_connected, skipped media mapping, and soundcloud publish.
	$tick_run = \AQ\AutoPublishQueue::tick( 20, [ 'youtube', 'instagram', 'soundcloud' ] );
	$ok( $tick_run['processed'] === 8, 'tick() processes remaining 8 jobs' );

	$j_film_ig  = \AQ\AutoPublishQueue::get_job_by_key( 'film', 101, 'instagram' );
	$j_film_sc  = \AQ\AutoPublishQueue::get_job_by_key( 'film', 101, 'soundcloud' );
	$j_track_sc = \AQ\AutoPublishQueue::get_job_by_key( 'track', 202, 'soundcloud' );
	$j_track_yt = \AQ\AutoPublishQueue::get_job_by_key( 'track', 202, 'youtube' );
	$j_ill_yt   = \AQ\AutoPublishQueue::get_job_by_key( 'illustration', 303, 'youtube' );
	$j_ill_sc   = \AQ\AutoPublishQueue::get_job_by_key( 'illustration', 303, 'soundcloud' );

	$ok( $j_film_ig['status'] === 'not_connected', 'unconfigured instagram job is marked not_connected (not retried)' );
	$ok( $j_film_sc['status'] === 'skipped' && strpos( $j_film_sc['last_error'], 'audio' ) !== false, 'film on soundcloud is skipped with audio-required reason' );
	$ok( $j_track_sc['status'] === 'published' && $j_track_sc['platform_post_id'] === 'ext_soundcloud_001', 'track publishes to soundcloud' );
	$ok( $j_track_yt['status'] === 'skipped' && strpos( $j_track_yt['last_error'], 'video' ) !== false, 'audio-only track on youtube is skipped with video-required reason' );
	$ok( $j_ill_yt['status'] === 'skipped' && strpos( $j_ill_yt['last_error'], 'video' ) !== false, 'illustration on youtube is skipped (never fakes success)' );
	$ok( $j_ill_sc['status'] === 'skipped' && strpos( $j_ill_sc['last_error'], 'audio' ) !== false, 'illustration on soundcloud is skipped (never fakes success)' );

	// 7. Exponential backoff + dead-letter + secret scrubbing on errors.
	\AQ\AutoPublishOutbox::record( 'film', 105, 11, [ 'ai_generated' => true, 'studio' => 'artafilm', 'title' => 'Flaky Film', 'public_url' => 'https://artaquest.com/film/105/' ] );
	\AQ\AutoPublishQueue::expand_outbox( 50, [ 'youtube' ] );
	$flaky_job = \AQ\AutoPublishQueue::get_job_by_key( 'film', 105, 'youtube' );
	\AQ\AutoPublishQueue::$dispatcher = function ( $platform, array $media, callable $get_secret ) {
		return [
			'status' => 'failed',
			'error'  => 'Upstream 503 with leaked token yt-rtok-secret-333 and yt-csec-secret-222',
		];
	};

	$expected_backoffs = [ 60, 120, 240, 480 ];
	for ( $attempt = 1; $attempt <= \AQ\AutoPublishQueue::MAX_ATTEMPTS; $attempt++ ) {
		$c = \AQ\AutoPublishQueue::claim_next( 1, 'retryWorker' );
		$ok( count( $c ) === 1 && (int) $c[0]['id'] === (int) $flaky_job['id'], "flaky job claimed on attempt {$attempt}" );
		$out = \AQ\AutoPublishQueue::process_job( $c[0] );
		$row = \AQ\AutoPublishQueue::get_job( (int) $flaky_job['id'] );
		$ok( strpos( $row['last_error'], 'yt-rtok-secret-333' ) === false && strpos( $row['last_error'], 'yt-csec-secret-222' ) === false && strpos( $row['last_error'], '[REDACTED]' ) !== false, "attempt {$attempt} scrubs secrets from last_error" );
		if ( $attempt < \AQ\AutoPublishQueue::MAX_ATTEMPTS ) {
			$want_delay = $expected_backoffs[ $attempt - 1 ];
			$ok( $row['status'] === 'retry' && (int) $row['next_attempt_at'] === $now + $want_delay, "attempt {$attempt} schedules retry with {$want_delay}s backoff" );
			// Still not claimable before next_attempt_at.
			$now += $want_delay - 1;
			$ok( \AQ\AutoPublishQueue::claim_next( 1 ) === [], "attempt {$attempt} not claimable 1s before backoff expires" );
			$now += 1;
		} else {
			$ok( $row['status'] === 'dead' && (int) $row['attempts'] === \AQ\AutoPublishQueue::MAX_ATTEMPTS, 'attempt 5 transitions job to dead' );
			$ok( \AQ\AutoPublishQueue::claim_next( 1 ) === [], 'dead job is never claimed again' );
		}
	}

	// 7b. Expired running lease at attempts >= MAX_ATTEMPTS:
	//     - with checkpointed platform_post_id -> reclaimed & finalized to published without re-upload
	//     - without checkpointed platform_post_id -> swept to dead
	\AQ\AutoPublishOutbox::record( 'film', 107, 11, [ 'ai_generated' => true, 'studio' => 'artafilm', 'title' => 'Final Attempt Checkpointed', 'public_url' => 'https://artaquest.com/film/107/' ] );
	\AQ\AutoPublishOutbox::record( 'film', 108, 11, [ 'ai_generated' => true, 'studio' => 'artafilm', 'title' => 'Final Attempt Crashed', 'public_url' => 'https://artaquest.com/film/108/' ] );
	\AQ\AutoPublishQueue::expand_outbox( 50, [ 'youtube' ] );
	$j107 = \AQ\AutoPublishQueue::get_job_by_key( 'film', 107, 'youtube' );
	$j108 = \AQ\AutoPublishQueue::get_job_by_key( 'film', 108, 'youtube' );
	$pdo->exec( "UPDATE wp_aq_autopublish_jobs SET status = 'running', attempts = 5, lease_until = " . ( $now - 5 ) . ", claim_token = 'old107', platform_post_id = 'ext_final_107', published_url = 'https://example.test/yt/107' WHERE id = " . (int) $j107['id'] );
	$pdo->exec( "UPDATE wp_aq_autopublish_jobs SET status = 'running', attempts = 5, lease_until = " . ( $now - 5 ) . ", claim_token = 'old108', platform_post_id = '' WHERE id = " . (int) $j108['id'] );
	$reclaimed_max = \AQ\AutoPublishQueue::claim_next( 5, 'maxSweepWorker' );
	$j108_after    = \AQ\AutoPublishQueue::get_job( (int) $j108['id'] );
	$ok( $j108_after['status'] === 'dead', 'expired running job at MAX_ATTEMPTS without checkpoint is swept to dead' );
	$ok( count( $reclaimed_max ) === 1 && (int) $reclaimed_max[0]['id'] === (int) $j107['id'], 'expired running job at MAX_ATTEMPTS WITH checkpoint is reclaimed' );
	$res_107 = \AQ\AutoPublishQueue::process_job( $reclaimed_max[0] );
	$j107_after = \AQ\AutoPublishQueue::get_job( (int) $j107['id'] );
	$ok( ! empty( $res_107['finalized_from_checkpoint'] ) && $j107_after['status'] === 'published', 'reclaimed MAX_ATTEMPTS checkpointed job finalizes to published' );

	// 8. Mid-flight outbox unpublish marks queued/retry jobs skipped.
	\AQ\AutoPublishOutbox::record( 'film', 106, 11, [ 'ai_generated' => true, 'studio' => 'artafilm', 'title' => 'Later Pulled', 'public_url' => 'https://artaquest.com/film/106/' ] );
	\AQ\AutoPublishQueue::expand_outbox( 50, [ 'youtube' ] );
	\AQ\AutoPublishOutbox::mark_unpublished( 'film', 106, 'removed' );
	$exp_unpub = \AQ\AutoPublishQueue::expand_outbox( 50, [ 'youtube' ] );
	$j_unpub   = \AQ\AutoPublishQueue::get_job_by_key( 'film', 106, 'youtube' );
	$ok( $exp_unpub['unpublished_skipped'] === 1 && $j_unpub['status'] === 'skipped', 'unpublishing outbox item skips queued job' );

	// 8b. Safe local file reads in resolve_media(): enforces uploads-dir containment and byte cap.
	$tmp_root   = sys_get_temp_dir() . '/aq_apq_test_' . bin2hex( random_bytes( 4 ) );
	$upload_dir = $tmp_root . '/uploads';
	mkdir( $upload_dir, 0700, true );
	$inside_ok  = $upload_dir . '/ok.mp4';
	$inside_big = $upload_dir . '/big.mp4';
	$outside    = $tmp_root . '/secret.txt';
	file_put_contents( $inside_ok, 'SAFE_VIDEO_DATA' );
	file_put_contents( $inside_big, str_repeat( 'A', 64 ) );
	file_put_contents( $outside, 'OUTSIDE_SECRET' );
	\AQ\AutoPublishQueue::$uploads_dir = $upload_dir;

	$ok( \AQ\AutoPublishQueue::read_safe_upload_bytes( $inside_ok, 1024 ) === 'SAFE_VIDEO_DATA', 'read_safe_upload_bytes reads valid file inside uploads dir' );
	$ok( \AQ\AutoPublishQueue::read_safe_upload_bytes( $outside, 1024 ) === null, 'read_safe_upload_bytes rejects file outside uploads dir' );
	$ok( \AQ\AutoPublishQueue::read_safe_upload_bytes( $upload_dir . '/../secret.txt', 1024 ) === null, 'read_safe_upload_bytes rejects path traversal escaping uploads dir' );
	$ok( \AQ\AutoPublishQueue::read_safe_upload_bytes( $inside_big, 32 ) === null, 'read_safe_upload_bytes rejects file exceeding max_bytes cap' );

	$resolved_bad = \AQ\AutoPublishQueue::resolve_media( [ 'kind' => 'film', 'item_id' => 999, 'creator_id' => 11, 'public_url' => '', 'meta_json' => json_encode( [ 'video_path' => $outside ] ) ], 'youtube' );
	$ok( empty( $resolved_bad['video_bytes'] ), 'resolve_media refuses to load out-of-uploads video_path' );
	$resolved_ok = \AQ\AutoPublishQueue::resolve_media( [ 'kind' => 'film', 'item_id' => 999, 'creator_id' => 11, 'public_url' => '', 'meta_json' => json_encode( [ 'video_path' => $inside_ok ] ) ], 'youtube' );
	$ok( ( $resolved_ok['video_bytes'] ?? '' ) === 'SAFE_VIDEO_DATA', 'resolve_media loads in-uploads video_path' );

	@unlink( $inside_ok );
	@unlink( $inside_big );
	@unlink( $outside );
	@rmdir( $upload_dir );
	@rmdir( $tmp_root );
	\AQ\AutoPublishQueue::$uploads_dir = null;

	// 9. REST auth & contracts.
	// 9a. Non-admin caller rejected with 403.
	$GLOBALS['aq_test_uid']       = 11;
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;
	$r_nonadmin  = \AQ\AutoPublishQueue::rest_admin_status( new T_Queue_Request() );
	$ok( $r_nonadmin instanceof \WP_REST_Response && $r_nonadmin->get_status() === 403, 'admin/autopublish/status rejects non-admin with 403' );
	$r_toggle_na = \AQ\AutoPublishQueue::rest_admin_toggle( new T_Queue_Request( [ 'enabled' => false ] ) );
	$ok( $r_toggle_na instanceof \WP_REST_Response && $r_toggle_na->get_status() === 403, 'admin/autopublish/toggle rejects non-admin with 403' );

	// 9b. Admin via API token rejected with 403.
	$GLOBALS['aq_test_is_admin']  = true;
	$GLOBALS['aq_test_via_token'] = true;
	$r_token = \AQ\AutoPublishQueue::rest_admin_status( new T_Queue_Request() );
	$ok( $r_token instanceof \WP_REST_Response && $r_token->get_status() === 403, 'admin/autopublish/status rejects API token with 403' );

	// 9c. Admin cookie session succeeds, never leaks secret values, toggles kill switch, retries dead job, refuses retry on published/running jobs.
	$GLOBALS['aq_test_via_token'] = false;
	$st      = \AQ\AutoPublishQueue::rest_admin_status( new T_Queue_Request() );
	$st_json = json_encode( $st );
	$ok( is_array( $st ) && $st['enabled'] === true && (int) $st['counts']['published'] === 3 && (int) $st['counts']['dead'] === 2, 'admin status returns accurate counts' );
	$ok( strpos( $st_json, 'yt-rtok-secret-333' ) === false && strpos( $st_json, 'sc-tok-secret-444' ) === false, 'admin status never leaks secret values' );

	$tg = \AQ\AutoPublishQueue::rest_admin_toggle( new T_Queue_Request( [ 'enabled' => false ] ) );
	$ok( is_array( $tg ) && $tg['ok'] === true && $tg['enabled'] === false && \AQ\AutoPublishQueue::is_enabled() === false, 'admin toggle turns kill switch OFF' );

	$retry_pub = \AQ\AutoPublishQueue::rest_admin_retry( new T_Queue_Request( [ 'id' => (int) $film_yt_job['id'] ] ) );
	$ok( $retry_pub instanceof \WP_REST_Response && $retry_pub->get_status() === 409, 'admin retry refuses published job with 409' );

	// Running job cannot be retried (409).
	$pdo->exec( "UPDATE wp_aq_autopublish_jobs SET status = 'running', claim_token = 'active_tok', lease_until = " . ( $now + 300 ) . " WHERE id = " . (int) $j108['id'] );
	$retry_run = \AQ\AutoPublishQueue::rest_admin_retry( new T_Queue_Request( [ 'id' => (int) $j108['id'] ] ) );
	$ok( $retry_run instanceof \WP_REST_Response && $retry_run->get_status() === 409, 'admin retry refuses running job with 409' );
	$pdo->exec( "UPDATE wp_aq_autopublish_jobs SET status = 'dead', claim_token = '', lease_until = 0 WHERE id = " . (int) $j108['id'] );

	$retry_dead = \AQ\AutoPublishQueue::rest_admin_retry( new T_Queue_Request( [ 'id' => (int) $flaky_job['id'] ] ) );
	$ok( is_array( $retry_dead ) && ! empty( $retry_dead['ok'] ) && $retry_dead['job']['status'] === 'queued' && (int) $retry_dead['job']['attempts'] === 0 && ! array_key_exists( 'claim_token', $retry_dead['job'] ), 'admin retry re-queues dead job cleanly and omits claim_token' );

	// 9d. Creator-scoped status endpoint returns ONLY caller's own items.
	$GLOBALS['aq_test_uid']      = 12;
	$GLOBALS['aq_test_is_admin'] = false;
	$c12 = \AQ\AutoPublishQueue::rest_creator_status( new T_Queue_Request() );
	$ok( is_array( $c12 ) && count( $c12['items'] ) === 1 && (int) $c12['items'][0]['item_id'] === 202, 'creator status returns only creator 12 items (never creator 11)' );

	$GLOBALS['aq_test_uid'] = 0;
	$c0 = \AQ\AutoPublishQueue::rest_creator_status( new T_Queue_Request() );
	$ok( $c0 instanceof \WP_REST_Response && $c0->get_status() === 401, 'creator status rejects anonymous caller with 401' );

	// 10. Verify aquest.php and Rest.php wiring.
	$boot = (string) file_get_contents( dirname( __DIR__ ) . '/aquest.php' );
	$rest = (string) file_get_contents( dirname( __DIR__ ) . '/src/Rest.php' );
	$ok( strpos( $boot, "'AutoPublishQueue'" ) !== false, 'aquest.php eager-loads AutoPublishQueue' );
	$ok( strpos( $boot, 'AQ\\AutoPublishQueue::ensure_table();' ) !== false, 'aquest.php calls AutoPublishQueue::ensure_table()' );
	$ok( strpos( $boot, "aq_cron_on( 'aq_autopublish_tick'" ) !== false, 'aquest.php registers aq_autopublish_tick via aq_cron_on' );
	$ok( strpos( $boot, "wp_clear_scheduled_hook( 'aq_autopublish_tick' )" ) !== false, 'aquest.php clears aq_autopublish_tick on deactivation' );
	$ok( strpos( $rest, "'AutoPublishQueue::rest_admin_status'" ) !== false && strpos( $rest, "'AutoPublishQueue::rest_admin_toggle'" ) !== false && strpos( $rest, "'AutoPublishQueue::rest_creator_status'" ) !== false, 'Rest.php registers admin and creator autopublish routes' );

	\AQ\AutoPublishQueue::reset_seams();

	$total = $pass + $fail;
	if ( $fail > 0 ) {
		echo "FAIL: {$pass}/{$total} checks passed ({$fail} failed)\n";
		exit( 1 );
	}
	echo "OK: {$pass}/{$total} checks passed\n";
	exit( 0 );
}
