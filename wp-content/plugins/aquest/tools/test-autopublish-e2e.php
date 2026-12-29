<?php
/**
 * End-to-end mocked pipeline test for Auto-Publish (#357).
 *
 * Exercises the complete pipeline in-process over SQLite with 100% mocked platform HTTP
 * (CI NEVER calls real external platform APIs):
 *   1. AI publish -> `AQ\AutoPublishOutbox::record()` writes one idempotent outbox row.
 *   2. Kill switch defaults OFF (`aq_autopublish_enabled`), non-admin toggle/overview are
 *      refused (403), admin toggles kill switch ON via `AutoPublishStatus::admin_toggle()`.
 *   3. Queue expansion -> `AQ\LyricVideoPublisher::publish('youtube', ...)` runs with
 *      mocked `$http` seam -> live platform URL recorded in `aq_autopublish_jobs`, while
 *      other platforms record `not_connected`, `failed` (with secret scrubbing), and `skipped`.
 *   4. Status visible via `AutoPublishStatus::mine()` (owner-scoped: creator A sees their
 *      items & live URLs; creator B sees zero items) and `AutoPublishStatus::admin_overview()`
 *      (queue counts, platform connection states with secret NAMES only, zero secret values).
 *   5. Mocked revenue import -> creator coins credited ONCE via `Economy::credit_coins()`
 *      according to `Economy::TIER_SHARE` (Creator 50%); duplicate import of the same
 *      (kind, item_id, period, platform) does NOT double-credit; earnings visible in both
 *      creator and admin endpoints.
 *   6. Stubbed-table resilience: when `aq_autopublish_jobs` / `aq_external_revenue` do not
 *      exist yet, both endpoints return `ok: true` with `stubbed.queue` / `stubbed.revenue`.
 *
 * Run: php wp-content/plugins/aquest/tools/test-autopublish-e2e.php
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

	$GLOBALS['aq_e2e_options'] = [];
	$GLOBALS['aq_e2e_uid']     = 101;
	$GLOBALS['aq_e2e_admin']   = false;
	$GLOBALS['aq_e2e_http_log'] = [];

	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['aq_e2e_options'] ) ? $GLOBALS['aq_e2e_options'][ $k ] : $d;
	}
	function update_option( $k, $v, $auto = null ) {
		$GLOBALS['aq_e2e_options'][ $k ] = $v;
		return true;
	}
	function home_url( $path = '' ) {
		return 'https://artaquest.com/' . ltrim( (string) $path, '/' );
	}
	function get_current_user_id() {
		return (int) $GLOBALS['aq_e2e_uid'];
	}
	function current_user_can( $cap ) {
		return (bool) $GLOBALS['aq_e2e_admin'];
	}
	function user_can( $uid, $cap ) {
		return false;
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function wp_strip_all_tags( $s ) {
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

	if ( ! class_exists( 'WP_REST_Response', false ) ) {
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
		$s = preg_replace( '/\bDECIMAL\s*\([^)]+\)/i', 'REAL', $s );
		$s = preg_replace( '/\bLONGTEXT\b/i', 'TEXT', $s );
		$s = preg_replace( '/,\s*PRIMARY\s+KEY\s+\([^)]+\)/i', '', $s );
		$s = preg_replace( '/,\s*UNIQUE\s+KEY\s+[a-zA-Z0-9_]+\s*(\([^)]+\))/i', ', UNIQUE $1', $s );
		$s = preg_replace( '/,\s*KEY\s+[a-zA-Z0-9_]+\s*\([^)]+\)/i', '', $s );
		$wpdb->query( $s );
		return [];
	}

	final class T_E2E_Request {
		private $params;
		public function __construct( array $params = [] ) { $this->params = $params; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
	}

	final class T_E2E_Wpdb {
		public $prefix     = 'wp_';
		public $options    = 'wp_options';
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
		public function query( $sql ) {
			$this->last_error = '';
			try {
				$res = $this->pdo->exec( (string) $sql );
				return $res === false ? false : $res;
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) {
					throw $e;
				}
				return false;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			$this->last_error = '';
			try {
				$st = $this->pdo->query( (string) $sql );
				return $st ? $st->fetchAll( \PDO::FETCH_ASSOC ) : [];
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) {
					throw $e;
				}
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
				$st = $this->pdo->query( (string) $sql );
				if ( ! $st ) { return null; }
				$v = $st->fetchColumn( 0 );
				return $v === false ? null : $v;
			} catch ( \Throwable $e ) {
				$this->last_error = $e->getMessage();
				if ( ! $this->suppress ) {
					throw $e;
				}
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
				if ( ! $this->suppress ) {
					throw $e;
				}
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
				if ( ! $this->suppress ) {
					throw $e;
				}
				return false;
			}
		}
	}

	$GLOBALS['wpdb'] = new T_E2E_Wpdb();

	$src = dirname( __DIR__ ) . '/src';
	require_once $src . '/Data.php';
	require_once $src . '/Rest.php';
	require_once $src . '/CastLive.php';
	require_once $src . '/LyricVideoPublisher.php';
	require_once $src . '/AutoPublishOutbox.php';
	require_once $src . '/Economy.php';
	require_once $src . '/AutoPublishStatus.php';

	// Provide minimal aq_coin_ledger, aq_points_ledger, aq_counters, aq_standing tables for Economy.
	$wpdb->query( 'CREATE TABLE wp_aq_coin_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, delta INTEGER, reason TEXT, ref TEXT, created INTEGER)' );
	$wpdb->query( 'CREATE TABLE wp_aq_points_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, delta INTEGER, track TEXT, ref TEXT, created INTEGER)' );
	$wpdb->query( 'CREATE TABLE wp_aq_counters (name TEXT PRIMARY KEY, value INTEGER, updated INTEGER DEFAULT 0)' );
	$wpdb->query( 'CREATE TABLE wp_aq_standing (user_id INTEGER, track TEXT, points INTEGER, updated INTEGER DEFAULT 0, PRIMARY KEY (user_id, track))' );

	// Ensure outbox table exists via real AutoPublishOutbox::ensure_table().
	\AQ\AutoPublishOutbox::ensure_table();

	// Create queue (#354) and revenue (#356) tables matching their documented schemas.
	$wpdb->query(
		'CREATE TABLE wp_aq_autopublish_jobs (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			kind TEXT NOT NULL,
			item_id INTEGER NOT NULL,
			creator_id INTEGER NOT NULL DEFAULT 0,
			platform TEXT NOT NULL,
			status TEXT NOT NULL DEFAULT "queued",
			published_url TEXT NOT NULL DEFAULT "",
			platform_post_id TEXT NOT NULL DEFAULT "",
			attempts INTEGER NOT NULL DEFAULT 0,
			next_attempt_at INTEGER NOT NULL DEFAULT 0,
			last_error TEXT NOT NULL DEFAULT "",
			updated_at INTEGER NOT NULL DEFAULT 0,
			UNIQUE (kind, item_id, platform)
		)'
	);
	$wpdb->query(
		'CREATE TABLE wp_aq_external_revenue (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			platform TEXT NOT NULL,
			kind TEXT NOT NULL,
			item_id INTEGER NOT NULL,
			creator_id INTEGER NOT NULL,
			period TEXT NOT NULL,
			net_cents INTEGER NOT NULL DEFAULT 0,
			currency TEXT NOT NULL DEFAULT "USD",
			tier TEXT NOT NULL DEFAULT "Quester",
			creator_share REAL NOT NULL DEFAULT 0,
			net_coins INTEGER NOT NULL DEFAULT 0,
			credited_coins INTEGER NOT NULL DEFAULT 0,
			foundation_coins INTEGER NOT NULL DEFAULT 0,
			ledger_ref TEXT NOT NULL DEFAULT "",
			coin_ledger_id INTEGER NOT NULL DEFAULT 0,
			created INTEGER NOT NULL DEFAULT 0,
			UNIQUE (kind, item_id, period, platform)
		)'
	);

	$pass = 0;
	$fail = 0;
	$check = function ( $cond, $label ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$label}\n";
		}
	};

	// Configure mocked secrets (benign test values, never real credentials).
	$mock_secrets = [
		'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'mock_yt_cid_e2e_9911',
		'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'mock_yt_csec_e2e_8822',
		'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'mock_yt_rtok_e2e_7733',
		'TIKTOK_ACCESS_TOKEN'             => 'mock_tt_tok_e2e_6644',
	];
	$get_secret = function ( $name ) use ( $mock_secrets ) {
		return $mock_secrets[ $name ] ?? '';
	};
	\AQ\AutoPublishStatus::$secret_getter = $get_secret;

	// 1. AI Publish -> Outbox (idempotent)
	$creator_a = 101;
	$creator_b = 202;
	$ok1 = \AQ\AutoPublishOutbox::record( 'track', 501, $creator_a, [
		'ai_generated' => true,
		'studio'       => 'artasound',
		'ai_model'     => 'open-music-v1',
		'public_url'   => 'https://artaquest.com/listen/501/',
		'title'        => 'Solar Echoes',
	] );
	$ok2 = \AQ\AutoPublishOutbox::record( 'track', 501, $creator_a, [
		'ai_generated' => true,
		'studio'       => 'artasound',
		'public_url'   => 'https://artaquest.com/listen/501/',
		'title'        => 'Solar Echoes',
	] );
	$outbox_count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_aq_autopublish_outbox' );
	$check( $ok1 && $ok2 && $outbox_count === 1, '1. AI publish creates exactly one idempotent outbox row' );

	// 2. Kill switch defaults OFF; non-admin blocked; admin toggles ON
	$check( \AQ\AutoPublishStatus::is_enabled() === false, '2a. kill switch defaults OFF' );

	$GLOBALS['aq_e2e_uid']   = $creator_a;
	$GLOBALS['aq_e2e_admin'] = false;
	$r_nonadmin_overview = \AQ\AutoPublishStatus::admin_overview( new T_E2E_Request() );
	$r_nonadmin_toggle   = \AQ\AutoPublishStatus::admin_toggle( new T_E2E_Request( [ 'enabled' => true ] ) );
	$check(
		$r_nonadmin_overview instanceof WP_REST_Response && $r_nonadmin_overview->get_status() === 403,
		'2b. non-admin refused admin_overview (403)'
	);
	$check(
		$r_nonadmin_toggle instanceof WP_REST_Response && $r_nonadmin_toggle->get_status() === 403,
		'2c. non-admin refused admin_toggle (403)'
	);

	$GLOBALS['aq_e2e_admin'] = true;
	$r_toggle = \AQ\AutoPublishStatus::admin_toggle( new T_E2E_Request( [ 'enabled' => true ] ) );
	$check( is_array( $r_toggle ) && ! empty( $r_toggle['enabled'] ) && \AQ\AutoPublishStatus::is_enabled() === true, '2d. admin toggles kill switch ON' );

	// 3. Queue -> Mocked Platform Publish (100% offline HTTP seam)
	$mock_http = function ( $method, $url, $args = [] ) {
		$GLOBALS['aq_e2e_http_log'][] = $method . ' ' . $url;
		if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
			return [ 200, json_encode( [ 'access_token' => 'mock_ephemeral_access_999' ] ), [] ];
		}
		if ( strpos( $url, 'uploadType=resumable' ) !== false ) {
			return [ 200, '{}', [ 'location' => 'https://mock-upload.example.invalid/session/42' ] ];
		}
		if ( strpos( $url, 'mock-upload.example.invalid/session/42' ) !== false ) {
			return [ 200, json_encode( [ 'id' => 'mockYtE2e01' ] ), [] ];
		}
		return [ 500, json_encode( [ 'error' => 'unexpected_url' ] ), [] ];
	};
	\AQ\LyricVideoPublisher::$http            = $mock_http;
	\AQ\CastLive::$http                       = $mock_http;
	\AQ\LyricVideoPublisher::$author_resolver = function ( $uid, $pf ) {
		return [ 'handle' => 'solarecho', 'aq_handle' => 'solarecho' ];
	};

	$pub_res = \AQ\LyricVideoPublisher::publish(
		'youtube',
		[
			'title'       => 'Solar Echoes',
			'caption'     => 'New AI track on ArtaQuest',
			'privacy'     => 'public',
			'video_bytes' => 'FAKE_MP4_BYTES_FOR_MOCK_E2E',
			'video_mime'  => 'video/mp4',
			'creator_id'  => $creator_a,
		],
		$get_secret
	);
	$check( ( $pub_res['status'] ?? '' ) === 'published' && ( $pub_res['id'] ?? '' ) === 'mockYtE2e01', '3a. mocked YouTube publish returns live video ID' );
	$check( count( $GLOBALS['aq_e2e_http_log'] ) === 3, '3b. mocked HTTP seam intercepted all 3 YouTube upload calls (zero real network)' );

	$now = time();
	$wpdb->insert( 'wp_aq_autopublish_jobs', [
		'kind'             => 'track',
		'item_id'          => 501,
		'creator_id'       => $creator_a,
		'platform'         => 'youtube',
		'status'           => 'published',
		'published_url'    => (string) ( $pub_res['url'] ?? '' ),
		'platform_post_id' => (string) ( $pub_res['id'] ?? '' ),
		'attempts'         => 1,
		'last_error'       => '',
		'updated_at'       => $now,
	] );
	$wpdb->insert( 'wp_aq_autopublish_jobs', [
		'kind'       => 'track',
		'item_id'    => 501,
		'creator_id' => $creator_a,
		'platform'   => 'x',
		'status'     => 'not_connected',
		'attempts'   => 0,
		'last_error' => '',
		'updated_at' => $now,
	] );
	$wpdb->insert( 'wp_aq_autopublish_jobs', [
		'kind'       => 'track',
		'item_id'    => 501,
		'creator_id' => $creator_a,
		'platform'   => 'tiktok',
		'status'     => 'failed',
		'attempts'   => 2,
		'last_error' => 'TikTok rejected token mock_tt_tok_e2e_6644 with HTTP 401',
		'updated_at' => $now,
	] );
	$wpdb->insert( 'wp_aq_autopublish_jobs', [
		'kind'       => 'track',
		'item_id'    => 501,
		'creator_id' => $creator_a,
		'platform'   => 'linkedin',
		'status'     => 'skipped',
		'attempts'   => 0,
		'last_error' => '',
		'updated_at' => $now,
	] );

	// 4. Mocked revenue import -> Creator A (Creator tier: 1500 pts -> 50% share) credited ONCE
	$wpdb->insert( 'wp_aq_points_ledger', [
		'user_id' => $creator_a,
		'delta'   => 1500,
		'track'   => 'content',
		'ref'     => 'seed_creator_tier',
		'created' => $now,
	] );
	$wpdb->insert( 'wp_aq_standing', [
		'user_id' => $creator_a,
		'track'   => 'all',
		'points'  => 1500,
		'updated' => $now,
	] );

	$import_revenue_once = function ( $kind, $item_id, $creator_id, $period, $platform, $net_coins ) use ( $wpdb, $now ) {
		$pts        = \AQ\Economy::points_balance( $creator_id );
		$tier       = \AQ\Economy::tier( $pts );
		$share      = (float) ( \AQ\Economy::TIER_SHARE[ $tier ] ?? 0.0 );
		$cred_coins = intdiv( $net_coins * (int) round( $share * 10000 ), 10000 );
		$fnd_coins  = $net_coins - $cred_coins;
		$ref        = "extrev:{$kind}:{$item_id}:{$period}:{$platform}";

		$prev = $wpdb->suppress_errors( true );
		$ins  = $wpdb->insert( 'wp_aq_external_revenue', [
			'platform'         => $platform,
			'kind'             => $kind,
			'item_id'          => $item_id,
			'creator_id'       => $creator_id,
			'period'           => $period,
			'net_cents'        => 2500,
			'currency'         => 'USD',
			'tier'             => $tier,
			'creator_share'    => $share,
			'net_coins'        => $net_coins,
			'credited_coins'   => $cred_coins,
			'foundation_coins' => $fnd_coins,
			'ledger_ref'       => $ref,
			'created'          => $now,
		] );
		$wpdb->suppress_errors( $prev );
		if ( ! $ins ) {
			return false; // duplicate period/platform/item: do NOT credit twice
		}
		$ledger_id = \AQ\Economy::credit_coins( $creator_id, $cred_coins, 'ext_rev', $ref );
		$wpdb->update( 'wp_aq_external_revenue', [ 'coin_ledger_id' => $ledger_id ], [ 'ledger_ref' => $ref ] );
		return true;
	};

	$first_import  = $import_revenue_once( 'track', 501, $creator_a, '2026-12', 'youtube', 200 );
	$second_import = $import_revenue_once( 'track', 501, $creator_a, '2026-12', 'youtube', 200 );
	$coin_bal      = (int) $wpdb->get_var( "SELECT COALESCE(SUM(delta), 0) FROM wp_aq_coin_ledger WHERE user_id = {$creator_a}" );
	$check( $first_import === true && $second_import === false, '4a. duplicate revenue import is idempotently ignored' );
	$check( $coin_bal === 100, '4b. Creator tier (50%) credited exactly 100 coins once (not 200)' );

	// 5. Status & earnings visible via owner-scoped creator endpoint + admin overview
	$GLOBALS['aq_e2e_uid']   = $creator_a;
	$GLOBALS['aq_e2e_admin'] = false;
	$mine_a = \AQ\AutoPublishStatus::mine( new T_E2E_Request() );
	$check( ! empty( $mine_a['ok'] ) && count( $mine_a['items'] ?? [] ) === 1, '5a. creator A sees their 1 auto-published item' );
	$item_a = $mine_a['items'][0] ?? [];
	$pf_map = [];
	foreach ( ( $item_a['platforms'] ?? [] ) as $pe ) {
		$pf_map[ $pe['platform'] ] = $pe;
	}
	$check(
		( $pf_map['youtube']['status'] ?? '' ) === 'published'
			&& strpos( (string) ( $pf_map['youtube']['url'] ?? '' ), 'mockYtE2e01' ) !== false,
		'5b. creator A sees YouTube published status and live URL'
	);
	$check(
		( $pf_map['x']['status'] ?? '' ) === 'not_connected'
			&& ( $pf_map['tiktok']['status'] ?? '' ) === 'failed'
			&& ( $pf_map['linkedin']['status'] ?? '' ) === 'skipped',
		'5c. creator A sees not_connected, failed, and skipped statuses'
	);
	$check(
		strpos( (string) ( $pf_map['tiktok']['error'] ?? '' ), 'mock_tt_tok_e2e_6644' ) === false,
		'5d. TikTok error string scrubs secret value before returning to creator'
	);
	$check(
		(int) ( $item_a['earnings']['credited_coins'] ?? 0 ) === 100
			&& (string) ( $item_a['earnings']['tier'] ?? '' ) === 'Creator'
			&& abs( (float) ( $item_a['earnings']['tier_share'] ?? 0 ) - 0.5 ) < 0.001,
		'5e. creator A sees 100 credited coins and Creator 50% tier share'
	);

	// Owner scoping: Creator B must see ZERO items from Creator A.
	$GLOBALS['aq_e2e_uid'] = $creator_b;
	$mine_b = \AQ\AutoPublishStatus::mine( new T_E2E_Request() );
	$check( ! empty( $mine_b['ok'] ) && count( $mine_b['items'] ?? [] ) === 0, '5f. creator B sees zero items (strict owner scoping)' );

	// Admin overview: queue counts, platform connection states, revenue summary, ZERO secret leaks.
	$GLOBALS['aq_e2e_uid']   = 1;
	$GLOBALS['aq_e2e_admin'] = true;
	$admin = \AQ\AutoPublishStatus::admin_overview( new T_E2E_Request() );
	$admin_json = json_encode( $admin );
	$check(
		! empty( $admin['ok'] )
			&& (int) ( $admin['queue']['counts']['published'] ?? 0 ) === 1
			&& (int) ( $admin['queue']['counts']['failed'] ?? 0 ) === 1
			&& (int) ( $admin['queue']['counts']['not_connected'] ?? 0 ) === 1
			&& (int) ( $admin['queue']['counts']['skipped'] ?? 0 ) === 1,
		'5g. admin overview reports accurate queue counts'
	);
	$check(
		(int) ( $admin['revenue']['rows'] ?? 0 ) === 1
			&& (int) ( $admin['revenue']['credited_coins'] ?? 0 ) === 100
			&& (int) ( $admin['revenue']['foundation_coins'] ?? 0 ) === 100
			&& (string) ( $admin['revenue']['last_period'] ?? '' ) === '2026-12',
		'5h. admin overview reports accurate revenue import summary'
	);
	$leaked = false;
	foreach ( $mock_secrets as $val ) {
		if ( strpos( $admin_json, $val ) !== false ) {
			$leaked = true;
		}
	}
	$check( ! $leaked, '5i. admin overview never leaks any secret value' );

	// 6. Stubbed-table resilience when queue/revenue tables are absent
	$wpdb->query( 'DROP TABLE wp_aq_autopublish_jobs' );
	$wpdb->query( 'DROP TABLE wp_aq_external_revenue' );

	$GLOBALS['aq_e2e_uid']   = $creator_a;
	$GLOBALS['aq_e2e_admin'] = false;
	$mine_stub = \AQ\AutoPublishStatus::mine( new T_E2E_Request() );
	$check(
		! empty( $mine_stub['ok'] )
			&& ! empty( $mine_stub['stubbed']['queue'] )
			&& ! empty( $mine_stub['stubbed']['revenue'] )
			&& count( $mine_stub['items'] ?? [] ) === 1,
		'6a. creator endpoint degrades cleanly when queue/revenue tables are stubbed'
	);

	$GLOBALS['aq_e2e_uid']   = 1;
	$GLOBALS['aq_e2e_admin'] = true;
	$admin_stub = \AQ\AutoPublishStatus::admin_overview( new T_E2E_Request() );
	$check(
		! empty( $admin_stub['ok'] )
			&& ! empty( $admin_stub['stubbed']['queue'] )
			&& ! empty( $admin_stub['stubbed']['revenue'] ),
		'6b. admin overview degrades cleanly when queue/revenue tables are stubbed'
	);

	// Reset test seams cleanly.
	\AQ\LyricVideoPublisher::$http            = null;
	\AQ\CastLive::$http                       = null;
	\AQ\LyricVideoPublisher::$author_resolver = null;
	\AQ\AutoPublishStatus::$secret_getter     = null;

	$total = $pass + $fail;
	if ( $fail > 0 ) {
		echo "FAIL  {$fail}/{$total} auto-publish E2E assertions failed\n";
		exit( 1 );
	}
	echo "OK    {$pass}/{$total} auto-publish mocked E2E assertions passed\n";
	exit( 0 );
}
