<?php
/**
 * Standalone regression test for #628:
 * POST /aq/v1/studio/lyric-video/publish must never enqueue a pending outbox row that
 * causes AutoPublishQueue::tick() to publicly post private/unlisted or non-LinkedIn
 * lyric videos to the official ArtaQuest LinkedIn organization page.
 *
 * Run: php wp-content/plugins/aquest/tools/test-lyric-video-outbox-628.php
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

	$GLOBALS['aq_lv628_options'] = [];
	$GLOBALS['aq_lv628_uid']     = 42;

	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['aq_lv628_options'] ) ? $GLOBALS['aq_lv628_options'][ $k ] : $d;
	}
	function update_option( $k, $v, $auto = null ) {
		$GLOBALS['aq_lv628_options'][ $k ] = $v;
		return true;
	}
	function home_url( $path = '' ) {
		return 'https://artaquest.com/' . ltrim( (string) $path, '/' );
	}
	function get_current_user_id() {
		return (int) $GLOBALS['aq_lv628_uid'];
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function sanitize_textarea_field( $s ) {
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
	function wp_next_scheduled( $hook ) { return false; }
	function wp_schedule_event( $ts, $rec, $hook ) { return true; }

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

	final class T_LV628_Request {
		private $method;
		private $route;
		private $params;
		public function __construct( $method, $route, array $params = [] ) {
			$this->method = $method;
			$this->route  = $route;
			$this->params = $params;
		}
		public function get_method() { return $this->method; }
		public function get_route() { return $this->route; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
		public function get_file_params() { return []; }
	}

	final class T_LV628_Response {
		private $data;
		private $status;
		public function __construct( $data, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function get_data() { return $this->data; }
		public function set_data( $d ) { $this->data = $d; }
		public function get_status() { return $this->status; }
	}

	final class T_LV628_Wpdb {
		public $prefix     = 'wp_';
		public $insert_id  = 0;
		public $last_error = '';
		private $pdo;
		private $suppress = false;

		public function __construct() {
			$this->pdo = new \PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		}
		public function get_charset_collate() { return ''; }
		public function suppress_errors( $suppress = true ) {
			$prev           = $this->suppress;
			$this->suppress = (bool) $suppress;
			return $prev;
		}
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( $args, &$i ) {
				$v = $args[ $i++ ] ?? '';
				if ( $m[0] === '%d' ) { return (string) (int) $v; }
				if ( $m[0] === '%f' ) { return (string) (float) $v; }
				return $this->pdo->quote( (string) $v );
			}, (string) $sql );
		}
		private function rewrite_sql( $sql ) {
			return preg_replace( '/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', (string) $sql );
		}
		public function query( $sql ) {
			$this->last_error = '';
			try {
				$res = $this->pdo->exec( $this->rewrite_sql( $sql ) );
				return $res === false ? false : $res;
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) { throw $e; }
				return false;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			$this->last_error = '';
			try {
				$st = $this->pdo->query( $this->rewrite_sql( $sql ) );
				return $st ? $st->fetchAll( \PDO::FETCH_ASSOC ) : [];
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) { throw $e; }
				return [];
			}
		}
		public function get_row( $sql, $output = ARRAY_A ) {
			$rows = $this->get_results( $sql, $output );
			return $rows[0] ?? null;
		}
		public function get_var( $sql ) {
			$this->last_error = '';
			try {
				$st = $this->pdo->query( $this->rewrite_sql( $sql ) );
				if ( ! $st ) { return null; }
				$v = $st->fetchColumn( 0 );
				return $v === false ? null : $v;
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) { throw $e; }
				return false;
			}
		}
		public function insert( $table, array $data ) {
			$this->last_error = '';
			$cols = array_keys( $data );
			$ph   = implode( ', ', array_fill( 0, count( $cols ), '?' ) );
			$sql  = "INSERT INTO {$table} (" . implode( ', ', $cols ) . ") VALUES ({$ph})";
			try {
				$st = $this->pdo->prepare( $sql );
				$ok = $st->execute( array_values( $data ) );
				$this->insert_id = (int) $this->pdo->lastInsertId();
				return $ok ? 1 : false;
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) { throw $e; }
				return false;
			}
		}
		public function update( $table, array $data, array $where ) {
			$this->last_error = '';
			$sets = [];
			$vals = [];
			foreach ( $data as $k => $v ) { $sets[] = "{$k} = ?"; $vals[] = $v; }
			$wh = [];
			foreach ( $where as $k => $v ) { $wh[] = "{$k} = ?"; $vals[] = $v; }
			$sql = "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $wh );
			try {
				$st = $this->pdo->prepare( $sql );
				$st->execute( $vals );
				return $st->rowCount();
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) { throw $e; }
				return false;
			}
		}
	}

	global $wpdb;
	$wpdb = new T_LV628_Wpdb();

	require_once dirname( __DIR__ ) . '/src/Data.php';
	require_once dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';
	require_once dirname( __DIR__ ) . '/src/AutoPublishOutbox.php';
	require_once dirname( __DIR__ ) . '/src/AutoPublishQueue.php';

	$pass = 0;
	$fail = 0;
	$ok   = static function ( $cond, $label ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$label}\n";
		}
	};

	\AQ\AutoPublishOutbox::ensure_table();
	\AQ\AutoPublishQueue::ensure_table();
	\AQ\AutoPublishQueue::set_enabled( true );

	// Configure LinkedIn organization secrets and capture any outgoing HTTP calls.
	$http_calls = [];
	\AQ\AutoPublishQueue::$secret_getter = static function ( $name ) {
		if ( $name === 'LINKEDIN_PUBLISH_ACCESS_TOKEN' ) { return 'li_test_token_628'; }
		if ( $name === 'LINKEDIN_ORG_URN' ) { return 'urn:li:organization:123456'; }
		return '';
	};
	\AQ\LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$http_calls ) {
		$http_calls[] = [ 'method' => $method, 'url' => $url ];
		return [ 201, json_encode( [ 'id' => 'urn:li:share:999' ] ), [ 'x-restli-id' => 'urn:li:share:999' ] ];
	};

	// 1. Private direct publish -> no outbox row, 0 queue jobs, 0 LinkedIn HTTP calls.
	$req_priv = new T_LV628_Request( 'POST', '/aq/v1/studio/lyric-video/publish', [
		'track_id'     => 101,
		'title'        => 'Internal Test Private',
		'caption'      => 'Do not leak to LinkedIn',
		'privacy'      => 'private',
		'platforms'    => [ 'youtube' ],
		'video_base64' => base64_encode( 'mp4-private-101' ),
	] );
	$resp_priv = [ 'ok' => true, 'title' => 'Internal Test Private', 'results' => [ 'youtube' => [ 'status' => 'published' ] ] ];
	\AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_LV628_Response( $resp_priv, 200 ), null, $req_priv );
	$ok( \AQ\AutoPublishOutbox::get( 'lyric_video', 101 ) === null, 'private lyric-video publish writes no outbox row' );

	// 2. Unlisted and omitted-privacy (defaults to unlisted) direct publishes -> no outbox rows.
	$req_unlisted = new T_LV628_Request( 'POST', '/aq/v1/studio/lyric-video/publish', [
		'track_id'     => 102,
		'title'        => 'Internal Test Unlisted',
		'privacy'      => 'unlisted',
		'platforms'    => [ 'youtube' ],
		'video_base64' => base64_encode( 'mp4-unlisted-102' ),
	] );
	\AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_LV628_Response( [ 'ok' => true, 'title' => 'Internal Test Unlisted', 'results' => [ 'youtube' => [ 'status' => 'published' ] ] ], 200 ), null, $req_unlisted );
	$ok( \AQ\AutoPublishOutbox::get( 'lyric_video', 102 ) === null, 'unlisted lyric-video publish writes no outbox row' );

	$req_default = new T_LV628_Request( 'POST', '/aq/v1/studio/lyric-video/publish', [
		'track_id'     => 103,
		'title'        => 'Internal Test Default Privacy',
		'platforms'    => [ 'youtube' ],
		'video_base64' => base64_encode( 'mp4-default-103' ),
	] );
	\AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_LV628_Response( [ 'ok' => true, 'title' => 'Internal Test Default Privacy', 'results' => [ 'youtube' => [ 'status' => 'published' ] ] ], 200 ), null, $req_default );
	$ok( \AQ\AutoPublishOutbox::get( 'lyric_video', 103 ) === null, 'omitted-privacy lyric-video publish defaults to unlisted and writes no outbox row' );

	// 3. Public direct publish selecting only youtube -> records non-pending 'direct' outbox row; tick() creates 0 jobs and makes 0 LinkedIn calls.
	$req_pub = new T_LV628_Request( 'POST', '/aq/v1/studio/lyric-video/publish', [
		'track_id'     => 104,
		'title'        => 'Public YouTube Only',
		'caption'      => 'Published only to YouTube',
		'privacy'      => 'public',
		'platforms'    => [ 'youtube' ],
		'video_base64' => base64_encode( 'mp4-public-104' ),
	] );
	\AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_LV628_Response( [ 'ok' => true, 'title' => 'Public YouTube Only', 'results' => [ 'youtube' => [ 'status' => 'published' ] ] ], 200 ), null, $req_pub );
	$row_pub  = \AQ\AutoPublishOutbox::get( 'lyric_video', 104 );
	$meta_pub = is_array( $row_pub ) ? \AQ\Data::dec( (string) ( $row_pub['meta_json'] ?? '' ) ) : [];
	$ok( is_array( $row_pub ) && $row_pub['status'] === \AQ\AutoPublishOutbox::STATUS_DIRECT, 'public direct lyric-video publish records status=direct' );
	$ok( ! empty( $meta_pub['direct_publish'] ) && ( $meta_pub['privacy'] ?? '' ) === 'public', 'public direct lyric-video outbox meta records direct_publish and privacy=public' );

	$tick1 = \AQ\AutoPublishQueue::tick( 20, 'test628' );
	$ok( (int) ( $tick1['expanded']['jobs_created'] ?? -1 ) === 0, 'tick() creates 0 jobs for private/unlisted/direct lyric-video publishes' );
	$ok( count( $http_calls ) === 0, 'tick() makes 0 LinkedIn HTTP calls for direct lyric-video publishes' );

	// 4. Legacy pending lyric_video outbox row (pre-fix row without video_path) -> LinkedIn job is skipped, never posted.
	$now = time();
	$wpdb->insert(
		\AQ\Data::t( \AQ\AutoPublishOutbox::TABLE ),
		[
			'kind'         => 'lyric_video',
			'item_id'      => 205,
			'creator_id'   => 42,
			'ai_generated' => 1,
			'studio'       => 'lyric_video',
			'ai_model'     => 'lyric-video-producer',
			'public_url'   => 'https://artaquest.com/studio/lyric-video/',
			'meta_json'    => json_encode( [
				'ai_generated' => true,
				'title'        => 'Legacy Pending Lyric Video',
				'caption'      => 'Legacy row without video_path',
				'platforms'    => [ 'youtube' ],
			] ),
			'status'       => \AQ\AutoPublishOutbox::STATUS_PENDING,
			'created'      => $now,
			'updated'      => $now,
		]
	);
	\AQ\AutoPublishQueue::tick( 20, 'test628' );
	$li_job = \AQ\AutoPublishQueue::get_job_by_key( 'lyric_video', 205, 'linkedin' );
	$ok( is_array( $li_job ) && $li_job['status'] === \AQ\AutoPublishQueue::STATUS_SKIPPED, 'legacy pending lyric_video without video bytes is skipped on LinkedIn' );
	$ok( count( $http_calls ) === 0, 'legacy pending lyric_video without video bytes makes 0 LinkedIn HTTP calls' );

	// 5. Defense-in-depth: pending row with non-public privacy or direct_publish=true is never expanded.
	$wpdb->insert(
		\AQ\Data::t( \AQ\AutoPublishOutbox::TABLE ),
		[
			'kind'         => 'film',
			'item_id'      => 301,
			'creator_id'   => 42,
			'ai_generated' => 1,
			'studio'       => 'artafilm',
			'ai_model'     => 'artafilm',
			'public_url'   => 'https://artaquest.com/film/301/',
			'meta_json'    => json_encode( [
				'ai_generated' => true,
				'title'        => 'Private Film',
				'privacy'      => 'private',
			] ),
			'status'       => \AQ\AutoPublishOutbox::STATUS_PENDING,
			'created'      => $now,
			'updated'      => $now,
		]
	);
	\AQ\AutoPublishQueue::tick( 20, 'test628' );
	$ok( \AQ\AutoPublishQueue::get_job_by_key( 'film', 301, 'linkedin' ) === null, 'expand_outbox skips pending row with non-public privacy' );
	$ok( \AQ\AutoPublishQueue::media_skip_reason( 'film', 'linkedin', [ 'title' => 'Private Film', 'privacy' => 'private' ] ) !== null, 'media_skip_reason rejects non-public privacy' );

	// 6. Non-regression: public non-lyric_video text/link posts to LinkedIn remain allowed (#431).
	$ok(
		\AQ\AutoPublishQueue::media_skip_reason( 'notebook', 'linkedin', [
			'title'   => 'Public AI Notebook',
			'url'     => 'https://artaquest.com/nb/99/',
			'privacy' => 'public',
		] ) === null,
		'public notebook text/link post to LinkedIn remains allowed'
	);

	\AQ\AutoPublishQueue::$secret_getter = null;
	\AQ\LyricVideoPublisher::$http       = null;

	$total = $pass + $fail;
	if ( $fail > 0 ) {
		echo "FAIL: {$pass}/{$total} checks passed ({$fail} failed)\n";
		exit( 1 );
	}
	echo "OK: {$pass}/{$total} checks passed\n";
	exit( 0 );
}
