<?php
/**
 * Standalone unit + SQLite integration test harness for AQ\DistroKid (#378, #418).
 *
 * Exercises:
 *   1. Self-installed `aq_distrokid_jobs` table with UNIQUE(track_id).
 *   2. Publishing an AI music track via AutoPublishOutbox enqueues one DistroKid job
 *      with structured release metadata (audio_url, cover_url, title, artist_name,
 *      songwriter_credits, language, genre, explicit, ai_generated).
 *   3. Non-AI tracks and audiobooks (kind='audiobook') create zero DistroKid jobs.
 *   4. Repeated publishes/re-saves are idempotent (never duplicate jobs).
 *   5. Unpublishing/deleting a track marks its pending DistroKid job `unpublished`.
 *   6. Worker claim endpoint: claims oldest pending job with claim_token, idempotent
 *      against concurrent claim, reclaims expired `processing` leases (>30m) but NEVER
 *      auto-reclaims `needs_verification` jobs.
 *   7. Worker status callback: rejects mismatched claim_token (409), enforces atomic CAS
 *      on concurrent lease change (409), handles `processing` heartbeat, pauses cleanly
 *      on `needs_verification`, rejects unconfirmed `published` payloads (empty or /new/)
 *      with 400, stores validated `album_uuid` + `hyperfollow_url` + `distrokid_url` on
 *      `published` (rejects non-https/off-domain), and scrubs credentials from `failed`.
 *   8. Admin retry resets `needs_verification` and `failed` back to `pending`, refuses
 *      `published` and `unpublished` (409).
 *   9. List scoping: creators see only their own jobs; admins see all jobs + counts.
 *  10. `build_release_payload()` and `enqueue_from_outbox()` prefer non-empty `artist_name`,
 *      `language`, and `genre` from outbox `meta_json` / overrides and fall back cleanly
 *      to author `display_name` / `'ArtaQuest'`, `'English'`, and `'Electronic'`.
 *  11. `aquest.php` eager-load, `ensure_table()`, and `register_rest` wiring.
 *
 * Run: php wp-content/plugins/aquest/tools/test-distrokid-worker.php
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

	$GLOBALS['aq_test_options']       = [];
	$GLOBALS['aq_test_query_filters'] = [];
	$GLOBALS['aq_test_uid']           = 77;
	$GLOBALS['aq_test_is_admin']      = false;
	$GLOBALS['aq_test_via_token']     = false;
	$GLOBALS['aq_test_secrets']       = [ 'BOT_WORKER_TOKEN' => 'test-worker-secret-0123456789abcdef' ];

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
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		if ( 'query' === $tag ) {
			$GLOBALS['aq_test_query_filters'][] = $cb;
		}
		return true;
	}

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = [];
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
		public function header( $key, $value, $replace = true ) {
			$this->headers[ (string) $key ] = (string) $value;
		}
		public function get_headers() { return $this->headers; }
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

	final class T_DK_Req {
		private $params;
		public function __construct( array $params = [] ) { $this->params = $params; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
	}

	final class T_DK_Wpdb {
		public $prefix        = 'wp_';
		public $insert_id     = 0;
		public $before_update = null;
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
			try {
				return $this->pdo->exec( $sql );
			} catch ( \PDOException $e ) {
				if ( $this->suppress ) { return false; }
				throw $e;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			if ( preg_match( '/^\s*SHOW\s+COLUMNS\s+FROM\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) ) {
				$stmt = $this->pdo->query( "PRAGMA table_info({$m[1]})" );
				$rows = $stmt ? $stmt->fetchAll( \PDO::FETCH_ASSOC ) : [];
				return array_map( static fn( $r ) => [ 'Field' => $r['name'], 'Type' => $r['type'] ], $rows );
			}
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
			if ( is_callable( $this->before_update ) ) {
				$cb                  = $this->before_update;
				$this->before_update = null;
				$cb( $table, $data, $where );
			}
			$sets = [];
			foreach ( $data as $c => $v ) {
				$sets[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$conds = [];
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$sql = "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $conds );
			return $this->query( $sql );
		}
	}
}

namespace AQ {
	final class Secrets {
		public static function get( $name ) {
			return (string) ( $GLOBALS['aq_test_secrets'][ $name ] ?? '' );
		}
	}
	final class Api {
		public static function via_token() { return ! empty( $GLOBALS['aq_test_via_token'] ); }
	}
	final class Rest {
		const NS = 'aq/v1';
		public static function uid() { return (int) $GLOBALS['aq_test_uid']; }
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

namespace {
	$plugin_dir = dirname( __DIR__ );
	require_once $plugin_dir . '/src/Data.php';
	require_once $plugin_dir . '/src/AutoPublishOutbox.php';
	require_once $plugin_dir . '/src/DistroKid.php';

	$pdo  = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$wpdb = new T_DK_Wpdb( $pdo );

	// Minimal aq_tracks table for studio publish tests.
	$wpdb->query( "CREATE TABLE wp_aq_tracks (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		author_id INTEGER NOT NULL DEFAULT 0,
		slug TEXT NOT NULL DEFAULT '',
		title TEXT NOT NULL DEFAULT '',
		kind TEXT NOT NULL DEFAULT 'music',
		summary TEXT NULL,
		lyrics TEXT NULL,
		audio_url TEXT NOT NULL DEFAULT '',
		audio_mime TEXT NOT NULL DEFAULT 'audio/mpeg',
		cover TEXT NOT NULL DEFAULT '',
		status TEXT NOT NULL DEFAULT 'draft',
		ai_generated INTEGER NOT NULL DEFAULT 1,
		ai_model TEXT NOT NULL DEFAULT 'artasound',
		created INTEGER NOT NULL DEFAULT 0,
		updated INTEGER NOT NULL DEFAULT 0
	)" );

	AQ\DistroKid::$author_loader = static function ( $uid ) {
		if ( (int) $uid === 77 ) {
			return [ 'name' => 'Arash', 'slug' => 'artaceo' ];
		}
		return [ 'name' => 'Creator ' . $uid, 'slug' => 'creator-' . $uid ];
	};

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

	// 1. Seed a music track, an audiobook, and a non-AI track.
	$wpdb->insert( 'wp_aq_tracks', [
		'author_id'    => 77,
		'slug'         => 'midnight-signal',
		'title'        => 'Midnight Signal',
		'kind'         => 'music',
		'summary'      => 'Ambient synth ballad',
		'lyrics'       => 'Signals in the dark',
		'audio_url'    => 'https://artaquest.com/uploads/music/midnight.mp3',
		'audio_mime'   => 'audio/mpeg',
		'cover'        => 'https://artaquest.com/uploads/music/midnight.jpg',
		'status'       => 'draft',
		'ai_generated' => 1,
		'ai_model'     => 'ace-step',
	] );
	$track_id = $wpdb->insert_id;

	$wpdb->insert( 'wp_aq_tracks', [
		'author_id'    => 77,
		'slug'         => 'spoken-book',
		'title'        => 'Spoken Book',
		'kind'         => 'audiobook',
		'audio_url'    => 'https://artaquest.com/uploads/music/book.mp3',
		'status'       => 'draft',
		'ai_generated' => 1,
		'ai_model'     => 'edge-tts',
	] );
	$book_id = $wpdb->insert_id;

	$wpdb->insert( 'wp_aq_tracks', [
		'author_id'    => 77,
		'slug'         => 'human-song',
		'title'        => 'Human Song',
		'kind'         => 'music',
		'audio_url'    => 'https://artaquest.com/uploads/music/human.mp3',
		'status'       => 'draft',
		'ai_generated' => 0,
		'ai_model'     => '',
	] );
	$human_id = $wpdb->insert_id;

	// 2. Publish AI music track -> outbox + DistroKid job created.
	AQ\Data::update( 'aq_tracks', [ 'status' => 'published' ], [ 'id' => $track_id ] );
	$job = AQ\DistroKid::get_by_track( $track_id );
	$ok( is_array( $job ), 'AI music track publish enqueues DistroKid job' );
	$ok( (string) ( $job['status'] ?? '' ) === 'pending', 'New DistroKid job starts pending' );
	$rel = AQ\Data::dec( (string) ( $job['release_json'] ?? '' ) );
	$ok( ( $rel['title'] ?? '' ) === 'Midnight Signal', 'Release payload has title' );
	$ok( ( $rel['artist_name'] ?? '' ) === 'Arash', 'Release payload has author display name' );
	$ok( ( $rel['audio_url'] ?? '' ) === 'https://artaquest.com/uploads/music/midnight.mp3', 'Release payload has audio_url' );
	$ok( ( $rel['cover_url'] ?? '' ) === 'https://artaquest.com/uploads/music/midnight.jpg', 'Release payload has cover_url' );
	$ok( ( $rel['language'] ?? '' ) === 'English', 'Release payload has default language' );
	$ok( ( $rel['genre'] ?? '' ) === 'Electronic', 'Release payload has default genre' );
	$ok( ( $rel['explicit'] ?? null ) === false, 'Release payload has explicit flag' );
	$ok( ! empty( $rel['songwriter_credits'] ), 'Release payload has songwriter_credits' );

	// 3. Publish audiobook & non-AI track -> ZERO DistroKid jobs.
	AQ\Data::update( 'aq_tracks', [ 'status' => 'published' ], [ 'id' => $book_id ] );
	AQ\Data::update( 'aq_tracks', [ 'status' => 'published' ], [ 'id' => $human_id ] );
	$ok( null === AQ\DistroKid::get_by_track( $book_id ), 'Audiobook does not enqueue DistroKid job' );
	$ok( null === AQ\DistroKid::get_by_track( $human_id ), 'Non-AI track does not enqueue DistroKid job' );

	// 4. Repeated publish is idempotent.
	AQ\Data::update( 'aq_tracks', [ 'status' => 'published', 'summary' => 'Edited' ], [ 'id' => $track_id ] );
	$count = (int) AQ\Data::col( 'SELECT COUNT(*) FROM ' . AQ\Data::t( AQ\DistroKid::TABLE ) . ' WHERE track_id = %d', [ $track_id ] );
	$ok( $count === 1, 'Repeated publish never duplicates DistroKid job' );

	// 5. Worker auth check.
	$_SERVER['HTTP_X_AQ_WORKER'] = 'wrong-token';
	$ok( false === AQ\DistroKid::worker_ok(), 'Wrong X-AQ-Worker token rejected' );
	$_SERVER['HTTP_X_AQ_WORKER'] = $GLOBALS['aq_test_secrets']['BOT_WORKER_TOKEN'];
	$ok( true === AQ\DistroKid::worker_ok(), 'Valid X-AQ-Worker token accepted' );

	// 6. Worker claim + idempotent second claim.
	$c1 = AQ\DistroKid::rest_claim( new T_DK_Req( [ 'worker_id' => 'box-1' ] ) );
	$ok( ! empty( $c1['job']['id'] ) && ! empty( $c1['job']['claim_token'] ), 'Worker claims pending job with claim_token' );
	$ok( (string) ( $c1['job']['status'] ?? '' ) === 'processing', 'Claimed job transitions to processing' );
	$c2 = AQ\DistroKid::rest_claim( new T_DK_Req( [ 'worker_id' => 'box-2' ] ) );
	$ok( array_key_exists( 'job', $c2 ) && null === $c2['job'], 'Second concurrent claim returns null when queue empty' );

	$job_id = (int) $c1['job']['id'];
	$tok1   = (string) $c1['job']['claim_token'];

	// 7. Mismatched claim_token rejected with 409.
	$bad_tok = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'      => $job_id,
		'claim_token' => 'stale-token',
		'status'      => 'published',
	] ) );
	$ok( $bad_tok instanceof WP_REST_Response && $bad_tok->get_status() === 409, 'Mismatched claim_token returns 409' );

	// 8. 2FA pause -> needs_verification, NEVER auto-reclaimed even if old.
	$paused = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'            => $job_id,
		'claim_token'       => $tok1,
		'status'            => 'needs_verification',
		'verification_note' => 'Email 2FA code requested by DistroKid',
	] ) );
	$ok( ( $paused['job']['status'] ?? '' ) === 'needs_verification', 'Job pauses cleanly as needs_verification' );
	$wpdb->update( AQ\Data::t( AQ\DistroKid::TABLE ), [ 'claimed_at' => 1 ], [ 'id' => $job_id ] );
	$c3 = AQ\DistroKid::rest_claim( new T_DK_Req( [ 'worker_id' => 'box-1' ] ) );
	$ok( array_key_exists( 'job', $c3 ) && null === $c3['job'], 'needs_verification job is NEVER auto-reclaimed' );

	// 9. Admin retry re-queues needs_verification -> pending.
	$retried = AQ\DistroKid::rest_retry( new T_DK_Req( [ 'id' => $job_id ] ) );
	$ok( ( $retried['job']['status'] ?? '' ) === 'pending', 'Admin retry moves needs_verification back to pending' );

	// 10. Re-claim, test stale processing lease reclaim (>30 min), unconfirmed publish rejection, invalid URL rejection & valid publish.
	$c4 = AQ\DistroKid::rest_claim( new T_DK_Req( [ 'worker_id' => 'box-1' ] ) );
	$wpdb->update( AQ\Data::t( AQ\DistroKid::TABLE ), [ 'claimed_at' => AQ\Data::now() - 3600 ], [ 'id' => $job_id ] );
	$c5 = AQ\DistroKid::rest_claim( new T_DK_Req( [ 'worker_id' => 'box-2' ] ) );
	$ok( ! empty( $c5['job']['claim_token'] ) && $c5['job']['claim_token'] !== $c4['job']['claim_token'], 'Expired processing lease is reclaimed with fresh token' );
	$tok5 = (string) $c5['job']['claim_token'];

	$unconfirmed_empty = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'      => $job_id,
		'claim_token' => $tok5,
		'status'      => 'published',
	] ) );
	$ok( $unconfirmed_empty instanceof WP_REST_Response && $unconfirmed_empty->get_status() === 400, 'Empty published payload rejected with 400' );

	$unconfirmed_new = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'        => $job_id,
		'claim_token'   => $tok5,
		'status'        => 'published',
		'distrokid_url' => 'https://distrokid.com/new/',
	] ) );
	$ok( $unconfirmed_new instanceof WP_REST_Response && $unconfirmed_new->get_status() === 400, 'Unconfirmed /new/ published payload rejected with 400' );

	$bad_url = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'          => $job_id,
		'claim_token'     => $tok5,
		'status'          => 'published',
		'hyperfollow_url' => 'https://evil.example/phish',
	] ) );
	$ok( $bad_url instanceof WP_REST_Response && $bad_url->get_status() === 400, 'Off-domain hyperfollow_url rejected with 400' );

	$pub = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'          => $job_id,
		'claim_token'     => $tok5,
		'status'          => 'published',
		'album_uuid'      => 'DK-UUID-12345',
		'hyperfollow_url' => 'https://distrokid.com/hyperfollow/arash/midnight-signal',
		'distrokid_url'   => 'https://distrokid.com/dashboard/album/?albumuuid=DK-UUID-12345',
	] ) );
	$ok( ( $pub['job']['status'] ?? '' ) === 'published', 'Job transitions to published' );
	$ok( ( $pub['job']['album_uuid'] ?? '' ) === 'DK-UUID-12345', 'Stores DistroKid album_uuid' );
	$ok( ( $pub['job']['hyperfollow_url'] ?? '' ) === 'https://distrokid.com/hyperfollow/arash/midnight-signal', 'Stores HyperFollow URL' );
	$ok( ! array_key_exists( 'claim_token', $pub['job'] ), 'Public job shape never leaks claim_token' );

	// 11. Cannot retry a published job (409).
	$no_retry = AQ\DistroKid::rest_retry( new T_DK_Req( [ 'id' => $job_id ] ) );
	$ok( $no_retry instanceof WP_REST_Response && $no_retry->get_status() === 409, 'Published job refuses retry with 409' );

	// 12. Second track: test atomic CAS conflict (409), failed scrubbing + unpublish cancellation.
	$wpdb->insert( 'wp_aq_tracks', [
		'author_id'    => 99,
		'slug'         => 'second-track',
		'title'        => 'Second Track',
		'kind'         => 'music',
		'audio_url'    => 'https://artaquest.com/uploads/music/second.mp3',
		'status'       => 'draft',
		'ai_generated' => 1,
	] );
	$t2_id = $wpdb->insert_id;
	AQ\Data::update( 'aq_tracks', [ 'status' => 'published' ], [ 'id' => $t2_id ] );
	$c6      = AQ\DistroKid::rest_claim( new T_DK_Req( [ 'worker_id' => 'box-2' ] ) );
	$job2_id = (int) $c6['job']['id'];
	$tok6    = (string) $c6['job']['claim_token'];

	// Simulate a concurrent reclaim between SELECT and UPDATE in rest_status().
	$wpdb->before_update = static function () use ( $pdo, $job2_id ) {
		$pdo->exec( "UPDATE wp_aq_distrokid_jobs SET claim_token = 'reclaimed-by-other' WHERE id = {$job2_id}" );
	};
	$cas_conflict = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'        => $job2_id,
		'claim_token'   => $tok6,
		'status'        => 'failed',
		'error_code'    => 'stale_worker',
		'error_message' => 'Should not overwrite',
	] ) );
	$ok( $cas_conflict instanceof WP_REST_Response && $cas_conflict->get_status() === 409, 'Concurrent lease change triggers atomic CAS 409 claim_mismatch' );

	// Restore tok6 and verify failed scrubbing.
	$pdo->exec( "UPDATE wp_aq_distrokid_jobs SET claim_token = " . $pdo->quote( $tok6 ) . " WHERE id = {$job2_id}" );
	$failed = AQ\DistroKid::rest_status( new T_DK_Req( [
		'job_id'        => $job2_id,
		'claim_token'   => $tok6,
		'status'        => 'failed',
		'error_code'    => 'upload_err',
		'error_message' => 'Failed with password=SuperSecret123 and Bearer abcdefgh12345678',
	] ) );
	$ok( ( $failed['job']['status'] ?? '' ) === 'failed', 'Failed status recorded' );
	$ok( strpos( (string) ( $failed['job']['error_message'] ?? '' ), 'SuperSecret123' ) === false, 'Failed error_message scrubs password' );
	$ok( strpos( (string) ( $failed['job']['error_message'] ?? '' ), 'abcdefgh12345678' ) === false, 'Failed error_message scrubs Bearer token' );

	// Auth & cache-control regression (#481): session-only user_ok() + private, no-store on rest_list().
	$GLOBALS['aq_test_uid']       = 77;
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;
	$ok( true === AQ\DistroKid::user_ok(), 'Cookie-authenticated user passes user_ok()' );
	$GLOBALS['aq_test_via_token'] = true;
	$ok( false === AQ\DistroKid::user_ok(), 'Personal access token rejected by user_ok() (#481)' );
	$GLOBALS['aq_test_via_token'] = false;
	$GLOBALS['aq_test_uid']       = 0;
	$ok( false === AQ\DistroKid::user_ok(), 'Logged-out caller rejected by user_ok()' );

	// List scoping: creator 77 sees only track 1; admin sees both + counts; both send Cache-Control: private, no-store.
	$GLOBALS['aq_test_uid']      = 77;
	$GLOBALS['aq_test_is_admin'] = false;
	$list_user_res               = AQ\DistroKid::rest_list( new T_DK_Req() );
	$list_user                   = $list_user_res instanceof WP_REST_Response ? $list_user_res->get_data() : $list_user_res;
	$ok( $list_user_res instanceof WP_REST_Response && $list_user_res->get_status() === 200, 'Creator rest_list() returns 200 WP_REST_Response (#481)' );
	$ok( ( $list_user_res instanceof WP_REST_Response ? ( $list_user_res->get_headers()['Cache-Control'] ?? '' ) : '' ) === 'private, no-store', 'Creator rest_list() sets Cache-Control: private, no-store (#481)' );
	$ok( count( $list_user['items'] ) === 1 && (int) $list_user['items'][0]['track_id'] === $track_id, 'Creator list scoped to own tracks' );

	$GLOBALS['aq_test_is_admin'] = true;
	$list_admin_res              = AQ\DistroKid::rest_list( new T_DK_Req() );
	$list_admin                  = $list_admin_res instanceof WP_REST_Response ? $list_admin_res->get_data() : $list_admin_res;
	$ok( $list_admin_res instanceof WP_REST_Response && $list_admin_res->get_status() === 200, 'Admin rest_list() returns 200 WP_REST_Response (#481)' );
	$ok( ( $list_admin_res instanceof WP_REST_Response ? ( $list_admin_res->get_headers()['Cache-Control'] ?? '' ) : '' ) === 'private, no-store', 'Admin rest_list() sets Cache-Control: private, no-store (#481)' );
	$ok( count( $list_admin['items'] ) === 2 && (int) ( $list_admin['counts']['published'] ?? 0 ) === 1 && (int) ( $list_admin['counts']['failed'] ?? 0 ) === 1, 'Admin list sees all jobs and status counts' );

	// Unpublishing track 2 marks its failed job unpublished.
	AQ\Data::update( 'aq_tracks', [ 'status' => 'removed' ], [ 'id' => $t2_id ] );
	$j2 = AQ\DistroKid::get_by_track( $t2_id );
	$ok( (string) ( $j2['status'] ?? '' ) === 'unpublished', 'Unpublishing track marks non-published DistroKid job unpublished' );

	// 13. Release metadata overrides: artist_name, language, genre (#418).
	$jp_payload = AQ\DistroKid::build_release_payload(
		[ 'id' => 303, 'title' => 'Sakura Track 03', 'audio_url' => 'https://artaquest.com/uploads/music/t03.mp3' ],
		[ 'name' => 'Arash', 'slug' => 'artaceo' ],
		[ 'artist_name' => 'ArtaSong', 'language' => 'Japanese', 'genre' => 'J-Pop' ]
	);
	$ok( $jp_payload['artist_name'] === 'ArtaSong', 'build_release_payload prefers override artist_name over author display_name' );
	$ok( $jp_payload['language'] === 'Japanese', 'build_release_payload prefers override language' );
	$ok( $jp_payload['genre'] === 'J-Pop', 'build_release_payload prefers override genre' );
	$ok( $jp_payload['songwriter_credits'] === 'ArtaSong (AI-assisted via ArtaSound)', 'songwriter_credits uses resolved artist_name' );

	$meta_json_payload = AQ\DistroKid::build_release_payload(
		[ 'id' => 304, 'title' => 'Tokyo Drift', 'audio_url' => 'https://artaquest.com/uploads/music/t04.mp3' ],
		[ 'name' => 'Arash', 'slug' => 'artaceo' ],
		[ 'meta_json' => json_encode( [ 'artist_name' => 'ArtaSong', 'language' => 'Japanese', 'genre' => 'Anime' ] ) ]
	);
	$ok( $meta_json_payload['artist_name'] === 'ArtaSong', 'build_release_payload reads artist_name from meta_json string' );
	$ok( $meta_json_payload['language'] === 'Japanese', 'build_release_payload reads language from meta_json string' );
	$ok( $meta_json_payload['genre'] === 'Anime', 'build_release_payload reads genre from meta_json string' );

	$blank_override = AQ\DistroKid::build_release_payload(
		[ 'id' => 305, 'title' => 'Blank Overrides', 'audio_url' => 'https://artaquest.com/uploads/music/t05.mp3' ],
		[ 'name' => 'Arash', 'slug' => 'artaceo' ],
		[ 'artist_name' => '   ', 'language' => '', 'genre' => '   ' ]
	);
	$ok( $blank_override['artist_name'] === 'Arash', 'Empty/whitespace artist_name override falls back to author display_name' );
	$ok( $blank_override['language'] === 'English', 'Empty language override falls back to English' );
	$ok( $blank_override['genre'] === 'Electronic', 'Empty genre override falls back to Electronic' );

	$no_author = AQ\DistroKid::build_release_payload(
		[ 'id' => 306, 'title' => 'No Author' ],
		[],
		[ 'artist_name' => '' ]
	);
	$ok( $no_author['artist_name'] === 'ArtaQuest', 'Missing author and blank artist_name falls back to ArtaQuest' );

	// enqueue_from_outbox reads artist_name, language, genre from aq_autopublish_outbox.meta_json via outbox_id.
	$wpdb->insert( 'wp_aq_tracks', [
		'author_id'    => 77,
		'slug'         => 'jp-track-03',
		'title'        => 'Japanese Track 03',
		'kind'         => 'music',
		'audio_url'    => 'https://artaquest.com/uploads/music/jp03.mp3',
		'status'       => 'published',
		'ai_generated' => 1,
	] );
	$t3_id = $wpdb->insert_id;
	AQ\AutoPublishOutbox::ensure_table();
	$wpdb->insert( AQ\Data::t( AQ\AutoPublishOutbox::TABLE ), [
		'kind'         => 'track',
		'item_id'      => $t3_id,
		'creator_id'   => 77,
		'ai_generated' => 1,
		'studio'       => 'artasound',
		'ai_model'     => 'artasound',
		'public_url'   => 'https://artaquest.com/listen/' . $t3_id . '/',
		'meta_json'    => json_encode( [
			'artist_name' => 'ArtaSong',
			'language'    => 'Japanese',
			'genre'       => 'J-Pop',
		] ),
		'status'       => 'pending',
		'created'      => AQ\Data::now(),
		'updated'      => AQ\Data::now(),
	] );
	$outbox3_id = $wpdb->insert_id;
	AQ\DistroKid::enqueue_from_outbox( $t3_id, 77, [ 'ai_generated' => 1 ], $outbox3_id );
	$j3   = AQ\DistroKid::get_by_track( $t3_id );
	$rel3 = AQ\Data::dec( (string) ( $j3['release_json'] ?? '' ) );
	$ok( ( $rel3['artist_name'] ?? '' ) === 'ArtaSong', 'enqueue_from_outbox reads artist_name from outbox meta_json' );
	$ok( ( $rel3['language'] ?? '' ) === 'Japanese', 'enqueue_from_outbox reads language from outbox meta_json' );
	$ok( ( $rel3['genre'] ?? '' ) === 'J-Pop', 'enqueue_from_outbox reads genre from outbox meta_json' );

	// 14. Wiring check in aquest.php.
	$aquest_php = (string) file_get_contents( $plugin_dir . '/aquest.php' );
	$ok( strpos( $aquest_php, "'DistroKid'" ) !== false, 'aquest.php eager-loads DistroKid' );
	$ok( strpos( $aquest_php, 'DistroKid::ensure_table' ) !== false, 'aquest.php calls DistroKid::ensure_table()' );
	$ok( strpos( $aquest_php, 'DistroKid' ) !== false && strpos( $aquest_php, 'register_rest' ) !== false, 'aquest.php wires DistroKid::register_rest' );

	echo "DistroKid worker tests: {$pass} passed, {$fail} failed\n";
	exit( $fail === 0 ? 0 : 1 );
}
