<?php
/**
 * Regression test for #631:
 *   1. AutoPublishStatus::platform_connections() clears missing_secrets whenever
 *      LyricVideoPublisher::is_configured() is true (including TikTok and SoundCloud
 *      OAuth refresh-triad configurations when *_ACCESS_TOKEN is unset).
 *   2. AutoPublishQueue::scrub_error() and AutoPublishStatus::configured_secret_values()
 *      (exercised through admin_overview() and mine()) scrub TikTok and SoundCloud
 *      refresh-triad secrets (client key/id, client secret, refresh token) as well as
 *      access tokens and X extras.
 *
 * Run: php wp-content/plugins/aquest/tools/test-autopublish-refresh-secrets.php
 * Exit codes: 0 = pass, 1 = fail, 2 = skip (missing pdo_sqlite).
 */

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}
	if ( ! extension_loaded( 'pdo_sqlite' ) ) {
		echo "SKIP pdo_sqlite extension is required\n";
		exit( 2 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	$GLOBALS['aq_test_opts']     = [];
	$GLOBALS['aq_test_is_admin'] = true;
	$GLOBALS['aq_test_uid']      = 42;

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $v, $flags = 0 ) {
			return json_encode( $v, $flags );
		}
	}
	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		function wp_strip_all_tags( $text ) {
			return trim( strip_tags( (string) $text ) );
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $k, $default = false ) {
			return array_key_exists( $k, $GLOBALS['aq_test_opts'] ) ? $GLOBALS['aq_test_opts'][ $k ] : $default;
		}
	}
	if ( ! function_exists( 'update_option' ) ) {
		function update_option( $k, $v, $autoload = null ) {
			$GLOBALS['aq_test_opts'][ $k ] = $v;
			return true;
		}
	}
	if ( ! function_exists( 'current_user_can' ) ) {
		function current_user_can( $cap ) {
			return ! empty( $GLOBALS['aq_test_is_admin'] );
		}
	}

	if ( ! class_exists( 'WP_REST_Request', false ) ) {
		final class WP_REST_Request {
			private $params;
			public function __construct( array $params = [] ) { $this->params = $params; }
			public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
		}
	}
	if ( ! class_exists( 'WP_REST_Response', false ) ) {
		final class WP_REST_Response {
			public $data;
			public $status;
			public $headers = [];
			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = (int) $status;
			}
			public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		}
	}

	final class T_RefreshSecrets_Wpdb {
		public $prefix     = 'wp_';
		public $insert_id  = 0;
		public $last_error = '';
		private $pdo;
		private $suppress  = false;

		public function __construct( \PDO $pdo ) {
			$this->pdo = $pdo;
		}
		public function get_charset_collate() { return ''; }
		public function suppress_errors( $s = true ) {
			$prev           = $this->suppress;
			$this->suppress = (bool) $s;
			return $prev;
		}
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i   = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return '%d' === $m[0] ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) {
			$this->last_error = '';
			try {
				return $this->pdo->exec( $sql );
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) {
					return false;
				}
				throw $e;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			$this->last_error = '';
			try {
				$stmt = $this->pdo->query( $sql );
				return $stmt ? $stmt->fetchAll( \PDO::FETCH_ASSOC ) : [];
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) {
					return [];
				}
				throw $e;
			}
		}
		public function get_row( $sql, $output = ARRAY_A ) {
			$rows = $this->get_results( $sql, $output );
			return $rows ? $rows[0] : null;
		}
		public function get_var( $sql ) {
			$this->last_error = '';
			try {
				$stmt = $this->pdo->query( $sql );
				if ( ! $stmt ) {
					return false;
				}
				$v = $stmt->fetchColumn( 0 );
				return false === $v ? null : $v;
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( $this->suppress ) {
					return false;
				}
				throw $e;
			}
		}
	}
}

namespace AQ {
	if ( ! class_exists( '\\AQ\\Rest', false ) ) {
		final class Rest {
			public static function uid() { return (int) ( $GLOBALS['aq_test_uid'] ?? 0 ); }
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
	require_once dirname( __DIR__ ) . '/src/Data.php';
	require_once dirname( __DIR__ ) . '/src/AutoPublishOutbox.php';
	require_once dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';
	require_once dirname( __DIR__ ) . '/src/AutoPublishQueue.php';
	require_once dirname( __DIR__ ) . '/src/AutoPublishStatus.php';

	use AQ\AutoPublishQueue;
	use AQ\AutoPublishStatus;
	use AQ\LyricVideoPublisher;

	$fails = 0;
	$n     = 0;
	$check = static function ( $ok, $what ) use ( &$fails, &$n ) {
		$n++;
		if ( $ok ) {
			echo "PASS {$what}\n";
		} else {
			$fails++;
			echo "FAIL {$what}\n";
		}
	};

	$find_platform = static function ( array $list, $name ) {
		foreach ( $list as $row ) {
			if ( ( $row['platform'] ?? '' ) === $name ) {
				return $row;
			}
		}
		return null;
	};

	// ── 1. LyricVideoPublisher::all_secret_names() ──────────────────────────────
	$tt_names = LyricVideoPublisher::all_secret_names( 'tiktok' );
	$check(
		in_array( 'TIKTOK_ACCESS_TOKEN', $tt_names, true )
			&& in_array( 'TIKTOK_CLIENT_KEY', $tt_names, true )
			&& in_array( 'TIKTOK_CLIENT_SECRET', $tt_names, true )
			&& in_array( 'TIKTOK_REFRESH_TOKEN', $tt_names, true ),
		'all_secret_names(tiktok) includes access token and refresh triad'
	);

	$sc_names = LyricVideoPublisher::all_secret_names( 'soundcloud' );
	$check(
		in_array( 'SOUNDCLOUD_ACCESS_TOKEN', $sc_names, true )
			&& in_array( 'SOUNDCLOUD_CLIENT_ID', $sc_names, true )
			&& in_array( 'SOUNDCLOUD_CLIENT_SECRET', $sc_names, true )
			&& in_array( 'SOUNDCLOUD_REFRESH_TOKEN', $sc_names, true ),
		'all_secret_names(soundcloud) includes access token and refresh triad'
	);

	$x_names = LyricVideoPublisher::all_secret_names( 'x' );
	$check(
		in_array( 'X_PUBLISH_REFRESH_TOKEN', $x_names, true )
			&& in_array( 'X_PUBLISH_CLIENT_ID', $x_names, true )
			&& in_array( 'X_PUBLISH_CLIENT_SECRET', $x_names, true )
			&& in_array( 'X_PUBLISH_ACCESS_TOKEN', $x_names, true ),
		'all_secret_names(x) includes refresh, client, and access secrets'
	);

	$check(
		LyricVideoPublisher::all_secret_names( 'unknown' ) === [],
		'all_secret_names(unknown) returns empty array'
	);

	// ── 2. AutoPublishStatus::platform_connections() — refresh triad vs partial ─
	$tt_key = 'tt_client_key_test_val_991';
	$tt_sec = 'tt_client_sec_test_val_992';
	$tt_ref = 'tt_refresh_tok_test_val_993';
	$tt_acc = 'tt_access_tok_test_val_994';

	$sc_cid = 'sc_client_id_test_val_995';
	$sc_sec = 'sc_client_sec_test_val_996';
	$sc_ref = 'sc_refresh_tok_test_val_997';
	$sc_acc = 'sc_access_tok_test_val_998';

	$x_sec  = 'x_client_sec_test_val_999';
	$x_acc  = 'x_access_tok_test_val_990';

	// Full refresh triads for TikTok & SoundCloud (access tokens unset), plus X direct access token.
	$triad_map = [
		'TIKTOK_CLIENT_KEY'        => $tt_key,
		'TIKTOK_CLIENT_SECRET'     => $tt_sec,
		'TIKTOK_REFRESH_TOKEN'     => $tt_ref,
		'SOUNDCLOUD_CLIENT_ID'     => $sc_cid,
		'SOUNDCLOUD_CLIENT_SECRET' => $sc_sec,
		'SOUNDCLOUD_REFRESH_TOKEN' => $sc_ref,
		'X_PUBLISH_ACCESS_TOKEN'   => $x_acc,
	];
	AutoPublishStatus::$secret_getter = static function ( $name ) use ( $triad_map ) {
		return (string) ( $triad_map[ $name ] ?? '' );
	};

	$conns = AutoPublishStatus::platform_connections();
	$tt    = $find_platform( $conns, 'tiktok' );
	$sc    = $find_platform( $conns, 'soundcloud' );
	$xp    = $find_platform( $conns, 'x' );

	$check(
		is_array( $tt ) && $tt['configured'] === true && $tt['status'] === 'configured' && $tt['missing_secrets'] === [],
		'platform_connections reports tiktok refresh triad as configured with empty missing_secrets'
	);
	$check(
		is_array( $sc ) && $sc['configured'] === true && $sc['status'] === 'configured' && $sc['missing_secrets'] === [],
		'platform_connections reports soundcloud refresh triad as configured with empty missing_secrets'
	);
	$check(
		is_array( $xp ) && $xp['configured'] === true && $xp['status'] === 'configured' && $xp['missing_secrets'] === [],
		'platform_connections still reports x direct access token as configured with empty missing_secrets'
	);

	// Partial triads must remain not_connected and report missing_secrets.
	$partial_map = [
		'TIKTOK_CLIENT_KEY'        => $tt_key,
		'TIKTOK_CLIENT_SECRET'     => $tt_sec,
		'SOUNDCLOUD_CLIENT_ID'     => $sc_cid,
		'SOUNDCLOUD_REFRESH_TOKEN' => $sc_ref,
	];
	AutoPublishStatus::$secret_getter = static function ( $name ) use ( $partial_map ) {
		return (string) ( $partial_map[ $name ] ?? '' );
	};

	$p_conns = AutoPublishStatus::platform_connections();
	$p_tt    = $find_platform( $p_conns, 'tiktok' );
	$p_sc    = $find_platform( $p_conns, 'soundcloud' );

	$check(
		is_array( $p_tt ) && $p_tt['configured'] === false && $p_tt['status'] === 'not_connected' && $p_tt['missing_secrets'] === [ 'TIKTOK_ACCESS_TOKEN' ],
		'platform_connections flags missing TIKTOK_ACCESS_TOKEN when refresh triad is incomplete'
	);
	$check(
		is_array( $p_sc ) && $p_sc['configured'] === false && $p_sc['status'] === 'not_connected' && $p_sc['missing_secrets'] === [ 'SOUNDCLOUD_ACCESS_TOKEN' ],
		'platform_connections flags missing SOUNDCLOUD_ACCESS_TOKEN when refresh triad is incomplete'
	);

	// Direct access tokens still report configured with empty missing_secrets.
	$direct_map = [
		'TIKTOK_ACCESS_TOKEN'     => $tt_acc,
		'SOUNDCLOUD_ACCESS_TOKEN' => $sc_acc,
	];
	AutoPublishStatus::$secret_getter = static function ( $name ) use ( $direct_map ) {
		return (string) ( $direct_map[ $name ] ?? '' );
	};
	$d_conns = AutoPublishStatus::platform_connections();
	$d_tt    = $find_platform( $d_conns, 'tiktok' );
	$d_sc    = $find_platform( $d_conns, 'soundcloud' );

	$check(
		is_array( $d_tt ) && $d_tt['configured'] === true && $d_tt['missing_secrets'] === [],
		'platform_connections reports tiktok direct access token as configured with empty missing_secrets'
	);
	$check(
		is_array( $d_sc ) && $d_sc['configured'] === true && $d_sc['missing_secrets'] === [],
		'platform_connections reports soundcloud direct access token as configured with empty missing_secrets'
	);

	// ── 3. AutoPublishQueue::scrub_error() — TikTok, SoundCloud, X ─────────────
	$all_secrets_map = [
		'TIKTOK_ACCESS_TOKEN'      => $tt_acc,
		'TIKTOK_CLIENT_KEY'        => $tt_key,
		'TIKTOK_CLIENT_SECRET'     => $tt_sec,
		'TIKTOK_REFRESH_TOKEN'     => $tt_ref,
		'SOUNDCLOUD_ACCESS_TOKEN'  => $sc_acc,
		'SOUNDCLOUD_CLIENT_ID'     => $sc_cid,
		'SOUNDCLOUD_CLIENT_SECRET' => $sc_sec,
		'SOUNDCLOUD_REFRESH_TOKEN' => $sc_ref,
		'X_PUBLISH_CLIENT_SECRET'  => $x_sec,
		'X_PUBLISH_ACCESS_TOKEN'   => $x_acc,
	];
	$getter = static function ( $name ) use ( $all_secrets_map ) {
		return (string) ( $all_secrets_map[ $name ] ?? '' );
	};

	$tt_scrubbed = AutoPublishQueue::scrub_error(
		"TikTok OAuth failed key={$tt_key} secret={$tt_sec} refresh={$tt_ref} access={$tt_acc}",
		'tiktok',
		$getter
	);
	$check(
		strpos( $tt_scrubbed, $tt_key ) === false
			&& strpos( $tt_scrubbed, $tt_sec ) === false
			&& strpos( $tt_scrubbed, $tt_ref ) === false
			&& strpos( $tt_scrubbed, $tt_acc ) === false
			&& strpos( $tt_scrubbed, 'TikTok OAuth failed' ) !== false,
		'AutoPublishQueue::scrub_error scrubs all TikTok refresh-triad and access secrets'
	);

	$sc_scrubbed = AutoPublishQueue::scrub_error(
		"SoundCloud OAuth failed id={$sc_cid} secret={$sc_sec} refresh={$sc_ref} access={$sc_acc}",
		'soundcloud',
		$getter
	);
	$check(
		strpos( $sc_scrubbed, $sc_cid ) === false
			&& strpos( $sc_scrubbed, $sc_sec ) === false
			&& strpos( $sc_scrubbed, $sc_ref ) === false
			&& strpos( $sc_scrubbed, $sc_acc ) === false
			&& strpos( $sc_scrubbed, 'SoundCloud OAuth failed' ) !== false,
		'AutoPublishQueue::scrub_error scrubs all SoundCloud refresh-triad and access secrets'
	);

	$x_scrubbed = AutoPublishQueue::scrub_error(
		"X OAuth failed secret={$x_sec} access={$x_acc}",
		'x',
		$getter
	);
	$check(
		strpos( $x_scrubbed, $x_sec ) === false
			&& strpos( $x_scrubbed, $x_acc ) === false
			&& strpos( $x_scrubbed, 'X OAuth failed' ) !== false,
		'AutoPublishQueue::scrub_error preserves X optional secret scrubbing'
	);

	// ── 4. AutoPublishStatus::admin_overview() & mine() end-to-end scrubbing ───
	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$pdo->exec(
		'CREATE TABLE wp_aq_autopublish_outbox (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			kind TEXT NOT NULL,
			item_id INTEGER NOT NULL,
			creator_id INTEGER NOT NULL,
			studio TEXT NOT NULL DEFAULT "",
			ai_model TEXT NOT NULL DEFAULT "",
			public_url TEXT NOT NULL DEFAULT "",
			meta_json TEXT NOT NULL DEFAULT "{}",
			status TEXT NOT NULL DEFAULT "pending",
			created INTEGER NOT NULL DEFAULT 0,
			updated INTEGER NOT NULL DEFAULT 0
		)'
	);
	$pdo->exec(
		'CREATE TABLE wp_aq_autopublish_jobs (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			outbox_id INTEGER NOT NULL DEFAULT 0,
			kind TEXT NOT NULL,
			item_id INTEGER NOT NULL,
			creator_id INTEGER NOT NULL,
			platform TEXT NOT NULL,
			status TEXT NOT NULL DEFAULT "failed",
			published_url TEXT NOT NULL DEFAULT "",
			platform_post_id TEXT NOT NULL DEFAULT "",
			attempts INTEGER NOT NULL DEFAULT 1,
			next_attempt_at INTEGER NOT NULL DEFAULT 0,
			last_error TEXT NULL,
			updated_at INTEGER NOT NULL DEFAULT 0
		)'
	);

	$now = 1798700000;
	$stmt_o = $pdo->prepare(
		'INSERT INTO wp_aq_autopublish_outbox (kind, item_id, creator_id, studio, ai_model, public_url, meta_json, status, created, updated)
		 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
	);
	$stmt_o->execute( [ 'track', 101, 42, 'music', 'arta-v1', 'https://artaquest.com/track/101', '{"title":"Refresh Test"}', 'pending', $now, $now ] );

	$stmt_j = $pdo->prepare(
		'INSERT INTO wp_aq_autopublish_jobs (outbox_id, kind, item_id, creator_id, platform, status, last_error, updated_at)
		 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
	);
	$stmt_j->execute( [ 1, 'track', 101, 42, 'tiktok', 'failed', "TT err k={$tt_key} s={$tt_sec} r={$tt_ref}", $now ] );
	$stmt_j->execute( [ 1, 'track', 101, 42, 'soundcloud', 'failed', "SC err i={$sc_cid} s={$sc_sec} r={$sc_ref}", $now ] );

	$GLOBALS['wpdb']                  = new T_RefreshSecrets_Wpdb( $pdo );
	AutoPublishStatus::$secret_getter = static function ( $name ) use ( $triad_map ) {
		return (string) ( $triad_map[ $name ] ?? '' );
	};

	$admin = AutoPublishStatus::admin_overview( new \WP_REST_Request() );
	$check( is_array( $admin ) && ! empty( $admin['ok'] ), 'admin_overview returns ok=true' );

	$admin_tt = $find_platform( $admin['platforms'] ?? [], 'tiktok' );
	$admin_sc = $find_platform( $admin['platforms'] ?? [], 'soundcloud' );
	$check(
		is_array( $admin_tt ) && $admin_tt['configured'] === true && $admin_tt['missing_secrets'] === [],
		'admin_overview platforms reports tiktok refresh triad with empty missing_secrets'
	);
	$check(
		is_array( $admin_sc ) && $admin_sc['configured'] === true && $admin_sc['missing_secrets'] === [],
		'admin_overview platforms reports soundcloud refresh triad with empty missing_secrets'
	);

	$admin_err_by_pf = [];
	foreach ( ( $admin['queue']['recent'] ?? [] ) as $jr ) {
		$admin_err_by_pf[ $jr['platform'] ] = (string) ( $jr['error'] ?? '' );
	}
	$check(
		isset( $admin_err_by_pf['tiktok'] )
			&& strpos( $admin_err_by_pf['tiktok'], $tt_key ) === false
			&& strpos( $admin_err_by_pf['tiktok'], $tt_sec ) === false
			&& strpos( $admin_err_by_pf['tiktok'], $tt_ref ) === false,
		'admin_overview scrubs TikTok refresh-triad secrets from recent job errors'
	);
	$check(
		isset( $admin_err_by_pf['soundcloud'] )
			&& strpos( $admin_err_by_pf['soundcloud'], $sc_cid ) === false
			&& strpos( $admin_err_by_pf['soundcloud'], $sc_sec ) === false
			&& strpos( $admin_err_by_pf['soundcloud'], $sc_ref ) === false,
		'admin_overview scrubs SoundCloud refresh-triad secrets from recent job errors'
	);

	$mine = AutoPublishStatus::mine( new \WP_REST_Request() );
	$check( is_array( $mine ) && ! empty( $mine['ok'] ) && count( $mine['items'] ?? [] ) === 1, 'mine returns creator item' );

	$mine_err_by_pf = [];
	foreach ( ( $mine['items'][0]['platforms'] ?? [] ) as $pe ) {
		$mine_err_by_pf[ $pe['platform'] ] = (string) ( $pe['error'] ?? '' );
	}
	$check(
		isset( $mine_err_by_pf['tiktok'] )
			&& strpos( $mine_err_by_pf['tiktok'], $tt_key ) === false
			&& strpos( $mine_err_by_pf['tiktok'], $tt_sec ) === false
			&& strpos( $mine_err_by_pf['tiktok'], $tt_ref ) === false,
		'mine scrubs TikTok refresh-triad secrets from creator job errors'
	);
	$check(
		isset( $mine_err_by_pf['soundcloud'] )
			&& strpos( $mine_err_by_pf['soundcloud'], $sc_cid ) === false
			&& strpos( $mine_err_by_pf['soundcloud'], $sc_sec ) === false
			&& strpos( $mine_err_by_pf['soundcloud'], $sc_ref ) === false,
		'mine scrubs SoundCloud refresh-triad secrets from creator job errors'
	);

	AutoPublishStatus::$secret_getter = null;

	echo ( $fails === 0 ? "PASS" : "FAIL" ) . " {$n} checks (" . ( $n - $fails ) . " passed, {$fails} failed)\n";
	exit( $fails === 0 ? 0 : 1 );
}
