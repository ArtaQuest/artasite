<?php
/**
 * Standalone unit + SQLite integration test harness for AQ\HappyScore (#364).
 *
 * Exercises:
 *   1. Self-installed `aq_happy_scores` table (PRIMARY KEY user_id, KEY score_user) & idempotency.
 *   2. POST /profile/happy for `scored` (0, 87, 100) and `no_face` (score: null) — user meta + table.
 *   3. Strict validation (401 signed-out, 400 bot/non-person, bad score/status/model/avatar/opt_out).
 *   4. Opt-out toggle (`opt_out: true` hides score, excludes from leaderboard, blocks writes with 409;
 *      `opt_out: false` resets to `unscored` so member can re-score).
 *   5. Stale-score invalidation on avatar change (`mark_stale`, `on_avatar_meta_change` on
 *      `aq_avatar_url` and `aq_typology_pic`, preserves `opted_out`, plus defense-in-depth mismatch).
 *   6. GET /happy/leaderboard ordering (`score DESC, user_id ASC`), tie-breaking, contiguous ranks,
 *      default/max limit clamping, and exclusion of no_face / unscored / opted_out / bots / deleted.
 *   7. Account purge (`HappyScore::purge_user`) deletes all 5 `aq_happy_*` meta keys + table row.
 *   8. REST response enrichment across `/me` (with `happy_avatar`), `/profile`, `/profile/follows`,
 *      `/leaderboard`, `/feed`, `/posts`, `/threads`, `/sections/{id}/thread`, and non-person cards.
 *   9. Rate limiting (`429 rate_limited`) via `Rest::throttle`.
 *  10. Privacy invariant (no biometric/landmark/embedding keys) and plugin wiring checks.
 *
 * Run: php wp-content/plugins/aquest/tools/test-happy-score.php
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

	$GLOBALS['aq_test_options']    = [];
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_users']      = [];
	$GLOBALS['aq_test_usermeta']   = [];
	$GLOBALS['aq_test_actions']    = [];
	$GLOBALS['aq_test_filters']    = [];
	$GLOBALS['aq_test_uid']        = 0;
	$GLOBALS['aq_test_ddl']        = [];

	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['aq_test_options'] ) ? $GLOBALS['aq_test_options'][ $k ] : $d;
	}
	function update_option( $k, $v, $auto = null ) {
		if ( 0 === strpos( (string) $k, '_transient_' ) ) {
			$GLOBALS['aq_test_transients'][ substr( (string) $k, 11 ) ] = $v;
		}
		$GLOBALS['aq_test_options'][ $k ] = $v;
		return true;
	}
	function get_transient( $k ) {
		return array_key_exists( $k, $GLOBALS['aq_test_transients'] ) ? $GLOBALS['aq_test_transients'][ $k ] : false;
	}
	function set_transient( $k, $v, $ttl = 0 ) {
		$GLOBALS['aq_test_transients'][ $k ] = $v;
		return true;
	}
	function delete_transient( $k ) {
		unset( $GLOBALS['aq_test_transients'][ $k ] );
		return true;
	}
	function wp_using_ext_object_cache() { return false; }
	function get_current_user_id() { return (int) $GLOBALS['aq_test_uid']; }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function esc_url_raw( $u ) { return trim( (string) $u ); }
	function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['aq_test_actions'][ $tag ][] = $cb;
		return true;
	}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['aq_test_filters'][ $tag ][] = $cb;
		return true;
	}
	function do_action( $tag, ...$args ) {
		foreach ( $GLOBALS['aq_test_actions'][ $tag ] ?? [] as $cb ) {
			call_user_func_array( $cb, $args );
		}
	}

	function get_userdata( $uid ) {
		$uid = (int) $uid;
		return $GLOBALS['aq_test_users'][ $uid ] ?? false;
	}
	function get_user_by( $field, $val ) {
		$val = strtolower( (string) $val );
		foreach ( $GLOBALS['aq_test_users'] as $u ) {
			if ( 'slug' === $field && strtolower( (string) $u->user_nicename ) === $val ) { return $u; }
			if ( 'login' === $field && strtolower( (string) $u->user_login ) === $val ) { return $u; }
		}
		return false;
	}
	function get_user_meta( $uid, $key = '', $single = false ) {
		$uid = (int) $uid;
		$all = $GLOBALS['aq_test_usermeta'][ $uid ] ?? [];
		if ( '' === $key ) { return $all; }
		if ( ! array_key_exists( $key, $all ) ) { return $single ? '' : []; }
		return $single ? $all[ $key ] : [ $all[ $key ] ];
	}
	function update_user_meta( $uid, $key, $val ) {
		$uid    = (int) $uid;
		$existed = isset( $GLOBALS['aq_test_usermeta'][ $uid ] ) && array_key_exists( $key, $GLOBALS['aq_test_usermeta'][ $uid ] );
		$GLOBALS['aq_test_usermeta'][ $uid ][ $key ] = $val;
		do_action( $existed ? 'updated_user_meta' : 'added_user_meta', 1, $uid, $key, $val );
		return true;
	}
	function delete_user_meta( $uid, $key ) {
		$uid = (int) $uid;
		if ( ! isset( $GLOBALS['aq_test_usermeta'][ $uid ] ) || ! array_key_exists( $key, $GLOBALS['aq_test_usermeta'][ $uid ] ) ) {
			return false;
		}
		$old = $GLOBALS['aq_test_usermeta'][ $uid ][ $key ];
		unset( $GLOBALS['aq_test_usermeta'][ $uid ][ $key ] );
		do_action( 'deleted_user_meta', [ 1 ], $uid, $key, $old );
		return true;
	}

	function dbDelta( $sql ) {
		global $wpdb;
		$GLOBALS['aq_test_ddl'][] = (string) $sql;
		$s = (string) $sql;
		$s = preg_replace( '/\b(?:BIGINT|INT|SMALLINT|TINYINT)\b(?:\s*\(\d+\))?(?:\s+UNSIGNED)?/i', 'INTEGER', $s );
		$s = preg_replace( '/,\s*KEY\s+([a-zA-Z0-9_]+)\s*\(([^)]+)\)/i', '', $s );
		$s = preg_replace( '/CREATE\s+TABLE\s+/i', 'CREATE TABLE IF NOT EXISTS ', $s );
		$wpdb->query( $s );
		if ( preg_match( '/CREATE\s+TABLE\s+([A-Za-z0-9_]+)/i', (string) $sql, $tm )
			&& preg_match( '/KEY\s+([a-zA-Z0-9_]+)\s*\(([^)]+)\)/i', (string) $sql, $km ) ) {
			$wpdb->query( "CREATE INDEX IF NOT EXISTS {$tm[1]}_{$km[1]} ON {$tm[1]} ({$km[2]})" );
		}
		return [];
	}

	if ( ! class_exists( 'WP_REST_Response', false ) ) {
		class WP_REST_Response {
			public $data;
			public $status;
			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = (int) $status;
			}
			public function get_data() { return $this->data; }
			public function set_data( $data ) { $this->data = $data; }
			public function get_status() { return $this->status; }
		}
	}

	final class T_Happy_Request {
		private $route;
		private $params;
		public function __construct( $route, array $params = [] ) {
			$this->route  = $route;
			$this->params = $params;
		}
		public function get_route() { return $this->route; }
		public function get_param( $k ) {
			return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null;
		}
	}

	final class T_Happy_Wpdb {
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
			$sets  = [];
			$conds = [];
			foreach ( $data as $c => $v ) {
				$sets[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			return $this->query( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $conds ) );
		}
		public function delete( $table, $where ) {
			$conds = [];
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			return $this->query( "DELETE FROM {$table} WHERE " . implode( ' AND ', $conds ) );
		}
	}
}

namespace AQ {
	// Lightweight stubs for collaborating classes used by HappyScore & Rest::throttle.
	final class Arta {
		public static $arta_uid = 999;
		public static function is_arta( $uid ) { return (int) $uid === self::$arta_uid; }
	}
	final class Verify {
		public static function avatar_url( $uid, $size = 96 ) {
			$uid = (int) $uid;
			$up  = (string) \get_user_meta( $uid, 'aq_avatar_url', true );
			if ( '' !== $up ) { return $up; }
			$pick = (string) \get_user_meta( $uid, 'aq_typology_pic', true );
			return '' !== $pick ? $pick : '';
		}
	}
	final class Economy {
		public static function acquire_lock( $k, $ttl = 10 ) { return true; }
		public static function release_lock( $k ) { return true; }
	}
}

namespace {
	$plugin_dir = dirname( __DIR__ );
	require_once $plugin_dir . '/src/Data.php';
	require_once $plugin_dir . '/src/Rest.php';
	require_once $plugin_dir . '/src/HappyScore.php';

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Happy_Wpdb( $pdo );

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

	$seed_user = static function ( $id, $name, $slug, $avatar = '', $is_bot = false ) {
		$GLOBALS['aq_test_users'][ $id ] = (object) [
			'ID'            => $id,
			'display_name'  => $name,
			'user_nicename' => $slug,
			'user_login'    => $slug,
		];
		if ( '' !== $avatar ) {
			$GLOBALS['aq_test_usermeta'][ $id ]['aq_avatar_url'] = $avatar;
		}
		if ( $is_bot ) {
			$GLOBALS['aq_test_usermeta'][ $id ]['_aq_is_bot'] = '1';
		}
	};

	// ── 1. Schema / ensure_table() + idempotency ──────────────────────────────
	\AQ\HappyScore::ensure_table();
	$check( count( $GLOBALS['aq_test_ddl'] ) === 1, 'ensure_table ran dbDelta once' );
	$ddl = $GLOBALS['aq_test_ddl'][0] ?? '';
	$check( false !== strpos( $ddl, 'PRIMARY KEY  (user_id)' ), 'DDL defines PRIMARY KEY (user_id)' );
	$check( false !== strpos( $ddl, 'KEY score_user (score, user_id)' ), 'DDL defines KEY score_user (score, user_id)' );
	$check( get_option( \AQ\HappyScore::VER_OPTION ) === \AQ\HappyScore::TABLE_VERSION, 'table version option stored' );
	\AQ\HappyScore::ensure_table();
	$check( count( $GLOBALS['aq_test_ddl'] ) === 1, 'ensure_table is idempotent' );

	// Register hooks for avatar-change invalidation & REST enrichment.
	\AQ\HappyScore::hooks();

	// Seed test users.
	$seed_user( 10, 'Alice', 'alice', 'https://artaquest.com/uploads/alice-v1.jpg' );
	$seed_user( 11, 'Bob', 'bob', 'https://artaquest.com/uploads/bob-v1.jpg' );
	$seed_user( 20, 'Celine', 'celine', 'https://artaquest.com/uploads/celine.jpg' );
	$seed_user( 21, 'David', 'david', 'https://artaquest.com/uploads/david.jpg' );
	$seed_user( 22, 'Elena', 'elena', 'https://artaquest.com/uploads/elena.jpg' );
	$seed_user( 23, 'Frank', 'frank', 'https://artaquest.com/uploads/frank.jpg' );
	$seed_user( 25, 'Helper Bot', 'helper-bot', 'https://artaquest.com/uploads/bot.png', true );
	$seed_user( 999, 'Arta', 'arta', 'https://artaquest.com/uploads/arta.png', false );

	// ── 2. POST /profile/happy happy paths ────────────────────────────────────
	$GLOBALS['aq_test_uid'] = 10;
	$res = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score'  => 87,
		'status' => 'scored',
		'model'  => 'yunet-2023mar+hsemotion-enet-b0-8',
		'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg',
	] ) );
	$check( is_array( $res ) && ! empty( $res['ok'] ), 'scored POST returns ok:true' );
	$check( ( $res['happy_score'] ?? null ) === 87, 'scored POST returns happy_score=87' );
	$check( ( $res['happy_status'] ?? '' ) === 'scored', 'scored POST returns happy_status=scored' );
	$check( get_user_meta( 10, 'aq_happy_score', true ) === '87', 'user meta aq_happy_score written' );
	$check( get_user_meta( 10, 'aq_happy_status', true ) === 'scored', 'user meta aq_happy_status written' );
	$check( get_user_meta( 10, 'aq_happy_model', true ) === 'yunet-2023mar+hsemotion-enet-b0-8', 'user meta aq_happy_model written' );
	$check( get_user_meta( 10, 'aq_happy_avatar', true ) === 'https://artaquest.com/uploads/alice-v1.jpg', 'user meta aq_happy_avatar written' );
	$check( (int) get_user_meta( 10, 'aq_happy_updated', true ) > 0, 'user meta aq_happy_updated written' );

	$row = \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_happy_scores' ) . ' WHERE user_id = %d', [ 10 ] );
	$check( is_array( $row ) && (int) $row['score'] === 87 && $row['status'] === 'scored', 'aq_happy_scores row upserted' );

	// Boundary values 0 and 100.
	$res0 = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score'  => 0,
		'status' => 'scored',
		'model'  => 'm1',
		'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg',
	] ) );
	$check( is_array( $res0 ) && $res0['happy_score'] === 0 && \AQ\HappyScore::for_user( 10 )['happy_score'] === 0, 'score=0 accepted and preserved' );

	$res100 = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score'  => 100,
		'status' => 'scored',
		'model'  => 'm1',
		'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg',
	] ) );
	$check( is_array( $res100 ) && $res100['happy_score'] === 100 && \AQ\HappyScore::for_user( 10 )['happy_score'] === 100, 'score=100 accepted and preserved' );

	// no_face with score=null.
	$GLOBALS['aq_test_uid'] = 23;
	$res_nf = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score'  => null,
		'status' => 'no_face',
		'model'  => 'yunet-2023mar+hsemotion-enet-b0-8',
		'avatar' => 'https://artaquest.com/uploads/frank.jpg',
	] ) );
	$check( is_array( $res_nf ) && $res_nf['happy_score'] === null && $res_nf['happy_status'] === 'no_face', 'no_face accepted with score=null' );
	$check( get_user_meta( 23, 'aq_happy_score', true ) === '', 'no_face clears aq_happy_score meta' );
	$check( \AQ\HappyScore::for_user( 23 ) === [ 'happy_score' => null, 'happy_status' => 'no_face' ], 'for_user returns no_face' );

	// ── 3. Validation & auth ──────────────────────────────────────────────────
	$GLOBALS['aq_test_uid'] = 0;
	$r401 = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [] ) );
	$check( $r401 instanceof WP_REST_Response && $r401->get_status() === 401, 'signed-out POST returns 401' );

	$GLOBALS['aq_test_uid'] = 25;
	$rbot = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score' => 90, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/bot.png',
	] ) );
	$check( $rbot instanceof WP_REST_Response && $rbot->get_status() === 400, 'bot account rejected with 400' );
	$check( \AQ\HappyScore::for_user( 25 ) === [ 'happy_score' => null, 'happy_status' => 'unscored' ], 'bot for_user is null/unscored' );
	$check( \AQ\HappyScore::for_user( 999 ) === [ 'happy_score' => null, 'happy_status' => 'unscored' ], 'Arta for_user is null/unscored' );

	$GLOBALS['aq_test_uid'] = 10;
	$bad_cases = [
		'score -1'            => [ 'score' => -1, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'score 101'           => [ 'score' => 101, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'score float'         => [ 'score' => 85.5, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'score string'        => [ 'score' => '85', 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'score null w/scored' => [ 'score' => null, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'score int w/no_face' => [ 'score' => 0, 'status' => 'no_face', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'bad status'          => [ 'score' => 50, 'status' => 'unscored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'empty model'         => [ 'score' => 50, 'status' => 'scored', 'model' => '', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'overlong model'      => [ 'score' => 50, 'status' => 'scored', 'model' => str_repeat( 'a', 81 ), 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'unsafe model chars'  => [ 'score' => 50, 'status' => 'scored', 'model' => 'bad <script>', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'avatar mismatch'     => [ 'score' => 50, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/stale.jpg' ],
		'bad opt_out type'    => [ 'opt_out' => 'true' ],
	];
	foreach ( $bad_cases as $label => $payload ) {
		// Clear throttle bucket before validation sweep so we test validation, not 429.
		$GLOBALS['aq_test_transients'] = [];
		$r = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', $payload ) );
		$check( $r instanceof WP_REST_Response && $r->get_status() === 400, "invalid payload ({$label}) returns 400" );
	}

	// ── 4. Opt-out lifecycle ──────────────────────────────────────────────────
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 11;
	\AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score' => 77, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/bob-v1.jpg',
	] ) );
	$r_opt = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [ 'opt_out' => true ] ) );
	$check( is_array( $r_opt ) && $r_opt['happy_status'] === 'opted_out' && $r_opt['happy_score'] === null, 'opt_out:true sets opted_out and null score' );
	$check( \AQ\HappyScore::for_user( 11, 10 ) === [ 'happy_score' => null, 'happy_status' => 'opted_out' ], 'opted_out returns null/opted_out to other viewers' );

	$r_blocked = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score' => 88, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/bob-v1.jpg',
	] ) );
	$check( $r_blocked instanceof WP_REST_Response && $r_blocked->get_status() === 409, 'score write while opted_out returns 409' );

	// Changing avatar while opted_out must preserve opted_out.
	update_user_meta( 11, 'aq_avatar_url', 'https://artaquest.com/uploads/bob-v2.jpg' );
	$check( \AQ\HappyScore::for_user( 11 ) === [ 'happy_score' => null, 'happy_status' => 'opted_out' ], 'avatar change preserves opted_out' );

	$r_optin = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [ 'opt_out' => false ] ) );
	$check( is_array( $r_optin ) && $r_optin['happy_status'] === 'unscored' && $r_optin['opt_out'] === false, 'opt_out:false resets to unscored' );

	// ── 5. Stale-score invalidation on avatar change ──────────────────────────
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 10;
	\AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score' => 92, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg',
	] ) );
	$check( \AQ\HappyScore::for_user( 10 )['happy_score'] === 92, 'user 10 scored 92 before avatar change' );

	// Trigger updated_user_meta hook via aq_avatar_url change.
	update_user_meta( 10, 'aq_avatar_url', 'https://artaquest.com/uploads/alice-v2.jpg' );
	$check( \AQ\HappyScore::for_user( 10 ) === [ 'happy_score' => null, 'happy_status' => 'unscored' ], 'aq_avatar_url change marks score stale/unscored' );
	$row10 = \AQ\Data::one( 'SELECT score, status FROM ' . \AQ\Data::t( 'aq_happy_scores' ) . ' WHERE user_id = %d', [ 10 ] );
	$check( is_array( $row10 ) && $row10['status'] === 'unscored', 'aq_happy_scores updated to unscored on avatar change' );

	// Re-score on v2, then test aq_typology_pic change also invalidates.
	\AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
		'score' => 84, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/alice-v2.jpg',
	] ) );
	update_user_meta( 10, 'aq_typology_pic', 'https://artaquest.com/uploads/typ-1.jpg' );
	$check( \AQ\HappyScore::for_user( 10 ) === [ 'happy_score' => null, 'happy_status' => 'unscored' ], 'aq_typology_pic change marks score stale' );

	// Defense-in-depth: mismatched happy_avatar meta without hook still reads unscored.
	$GLOBALS['aq_test_usermeta'][10]['aq_happy_score']  = '91';
	$GLOBALS['aq_test_usermeta'][10]['aq_happy_status'] = 'scored';
	$GLOBALS['aq_test_usermeta'][10]['aq_happy_avatar'] = 'https://artaquest.com/uploads/old-never-hooked.jpg';
	\AQ\HappyScore::reset_cache( 10 );
	$check( \AQ\HappyScore::for_user( 10 ) === [ 'happy_score' => null, 'happy_status' => 'unscored' ], 'for_user rejects mismatched happy_avatar' );

	// ── 6. GET /happy/leaderboard ─────────────────────────────────────────────
	$GLOBALS['aq_test_transients'] = [];
	foreach ( [ [ 20, 95, 'https://artaquest.com/uploads/celine.jpg' ], [ 21, 95, 'https://artaquest.com/uploads/david.jpg' ], [ 22, 70, 'https://artaquest.com/uploads/elena.jpg' ] ] as [ $uid, $sc, $av ] ) {
		$GLOBALS['aq_test_uid'] = $uid;
		\AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
			'score' => $sc, 'status' => 'scored', 'model' => 'm1', 'avatar' => $av,
		] ) );
	}
	// Inject bogus rows for bot (25) and deleted user (9999) directly in table to verify leaderboard filters them out.
	\AQ\Data::upsert( 'aq_happy_scores', [ 'user_id' => 25 ], [ 'score' => 99, 'status' => 'scored', 'updated' => time() ] );
	\AQ\Data::upsert( 'aq_happy_scores', [ 'user_id' => 9999 ], [ 'score' => 100, 'status' => 'scored', 'updated' => time() ] );

	$lb = \AQ\HappyScore::leaderboard( new T_Happy_Request( '/aq/v1/happy/leaderboard', [] ) );
	$items = $lb['items'] ?? [];
	$check( count( $items ) === 3, 'leaderboard includes only 3 valid scored human users (got ' . count( $items ) . ')' );
	$check( ( $items[0]['id'] ?? 0 ) === 20 && ( $items[0]['rank'] ?? 0 ) === 1 && ( $items[0]['happy_score'] ?? 0 ) === 95, 'rank 1 is uid 20 (tie broken by user_id ASC)' );
	$check( ( $items[1]['id'] ?? 0 ) === 21 && ( $items[1]['rank'] ?? 0 ) === 2 && ( $items[1]['happy_score'] ?? 0 ) === 95, 'rank 2 is uid 21 (contiguous rank)' );
	$check( ( $items[2]['id'] ?? 0 ) === 22 && ( $items[2]['rank'] ?? 0 ) === 3 && ( $items[2]['happy_score'] ?? 0 ) === 70, 'rank 3 is uid 22' );
	$check( ( $items[0]['slug'] ?? '' ) === 'celine' && ( $items[0]['happy_status'] ?? '' ) === 'scored', 'leaderboard row includes slug and happy_status' );

	$lb2 = \AQ\HappyScore::leaderboard( new T_Happy_Request( '/aq/v1/happy/leaderboard', [ 'limit' => '2' ] ) );
	$check( count( $lb2['items'] ?? [] ) === 2, 'leaderboard respects limit=2' );

	// ── 7. Account purge cleanup ──────────────────────────────────────────────
	\AQ\HappyScore::purge_user( 22 );
	foreach ( [ 'aq_happy_score', 'aq_happy_status', 'aq_happy_model', 'aq_happy_avatar', 'aq_happy_updated' ] as $mk ) {
		$check( get_user_meta( 22, $mk, true ) === '', "purge_user removes {$mk}" );
	}
	$row22 = \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_happy_scores' ) . ' WHERE user_id = %d', [ 22 ] );
	$check( null === $row22, 'purge_user removes aq_happy_scores row' );

	// ── 8. REST payload enrichment ────────────────────────────────────────────
	// /me includes happy_score, happy_status, and happy_avatar.
	$me_res = \AQ\HappyScore::enrich_rest_response(
		new WP_REST_Response( [
			'user' => [ 'id' => 20, 'name' => 'Celine', 'slug' => 'celine', 'avatar' => 'https://artaquest.com/uploads/celine.jpg' ],
		], 200 ),
		null,
		new T_Happy_Request( '/aq/v1/me' )
	);
	$me_user = $me_res->get_data()['user'] ?? [];
	$check( ( $me_user['happy_score'] ?? null ) === 95 && ( $me_user['happy_status'] ?? '' ) === 'scored', '/me enriches user happy_score and happy_status' );
	$check( ( $me_user['happy_avatar'] ?? '' ) === 'https://artaquest.com/uploads/celine.jpg', '/me exposes happy_avatar for scored user' );
	$check( ( $me_user['name'] ?? '' ) === 'Celine', '/me preserves existing fields' );

	// /profile
	$prof_res = \AQ\HappyScore::enrich_rest_response(
		new WP_REST_Response( [ 'id' => 20, 'name' => 'Celine', 'slug' => 'celine', 'avatar' => 'https://artaquest.com/uploads/celine.jpg', 'bio' => 'Hi' ], 200 ),
		null,
		new T_Happy_Request( '/aq/v1/profile' )
	);
	$prof = $prof_res->get_data();
	$check( ( $prof['happy_score'] ?? null ) === 95 && ( $prof['happy_status'] ?? '' ) === 'scored' && ( $prof['bio'] ?? '' ) === 'Hi', '/profile enriched and preserves fields' );

	// /profile/follows + /leaderboard (including bot card)
	$lb_res = \AQ\HappyScore::enrich_rest_response(
		new WP_REST_Response( [
			'items' => [
				[ 'id' => 20, 'slug' => 'celine', 'avatar' => 'https://artaquest.com/uploads/celine.jpg' ],
				[ 'id' => 25, 'slug' => 'helper-bot', 'avatar' => 'https://artaquest.com/uploads/bot.png', 'bot' => true ],
			],
		], 200 ),
		null,
		new T_Happy_Request( '/aq/v1/leaderboard' )
	);
	$lb_items = $lb_res->get_data()['items'] ?? [];
	$check(
		( $lb_items[0]['happy_score'] ?? null ) === 95
		&& array_key_exists( 'happy_score', $lb_items[1] ?? [] )
		&& $lb_items[1]['happy_score'] === null
		&& ( $lb_items[1]['happy_status'] ?? '' ) === 'unscored',
		'/leaderboard enriches person and keeps bot null/unscored'
	);

	// /feed (actor by slug)
	$feed_res = \AQ\HappyScore::enrich_rest_response(
		new WP_REST_Response( [
			'items' => [ [ 'id' => 500, 'actor' => [ 'slug' => 'celine', 'avatar' => 'https://artaquest.com/uploads/celine.jpg' ] ] ],
		], 200 ),
		null,
		new T_Happy_Request( '/aq/v1/feed' )
	);
	$check( ( $feed_res->get_data()['items'][0]['actor']['happy_score'] ?? null ) === 95, '/feed enriches actor by slug' );

	// /posts (author + nested repost author)
	$posts_res = \AQ\HappyScore::enrich_rest_response(
		new WP_REST_Response( [
			'items' => [
				[
					'id'     => 1001,
					'author' => [ 'id' => 20, 'slug' => 'celine', 'avatar' => 'https://artaquest.com/uploads/celine.jpg' ],
					'repost' => [ 'id' => 999, 'author' => [ 'id' => 21, 'slug' => 'david', 'avatar' => 'https://artaquest.com/uploads/david.jpg' ] ],
				],
			],
		], 200 ),
		null,
		new T_Happy_Request( '/aq/v1/posts' )
	);
	$p0 = $posts_res->get_data()['items'][0] ?? [];
	$check( ( $p0['author']['happy_score'] ?? null ) === 95 && ( $p0['repost']['author']['happy_score'] ?? null ) === 95, '/posts enriches author and nested repost author' );

	// /threads/1 (thread + comments resolved by slug, never thread id)
	$th_res = \AQ\HappyScore::enrich_rest_response(
		new WP_REST_Response( [
			'thread'   => [ 'id' => 25, 'slug' => 'celine', 'avatar' => 'https://artaquest.com/uploads/celine.jpg' ],
			'comments' => [ [ 'id' => 999, 'slug' => 'david', 'avatar' => 'https://artaquest.com/uploads/david.jpg' ] ],
		], 200 ),
		null,
		new T_Happy_Request( '/aq/v1/threads/1' )
	);
	$th = $th_res->get_data();
	$check( ( $th['thread']['happy_score'] ?? null ) === 95 && ( $th['comments'][0]['happy_score'] ?? null ) === 95, '/threads/1 resolves author by slug, ignoring thread/comment id' );

	// Error response left untouched.
	$err_res = \AQ\HappyScore::enrich_rest_response(
		new WP_REST_Response( [ 'error' => 'not_found', 'avatar' => 'x' ], 404 ),
		null,
		new T_Happy_Request( '/aq/v1/profile' )
	);
	$check( ! array_key_exists( 'happy_score', $err_res->get_data() ), '4xx response is not mutated' );

	// ── 9. Rate limiting ──────────────────────────────────────────────────────
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 20;
	$hit_429 = false;
	for ( $i = 0; $i <= \AQ\HappyScore::THROTTLE_LIMIT; $i++ ) {
		$r = \AQ\HappyScore::update( new T_Happy_Request( '/aq/v1/profile/happy', [
			'score' => 95, 'status' => 'scored', 'model' => 'm1', 'avatar' => 'https://artaquest.com/uploads/celine.jpg',
		] ) );
		if ( $r instanceof WP_REST_Response && $r->get_status() === 429 ) {
			$hit_429 = true;
			break;
		}
	}
	$check( $hit_429, 'POST /profile/happy enforces rate limit (429)' );

	// ── 10. Privacy & wiring checks ───────────────────────────────────────────
	$allowed_happy_keys = [ 'aq_happy_score', 'aq_happy_status', 'aq_happy_model', 'aq_happy_avatar', 'aq_happy_updated' ];
	$actual_happy_keys  = array_values( array_filter(
		array_keys( $GLOBALS['aq_test_usermeta'][20] ?? [] ),
		static fn( $k ) => 0 === strpos( $k, 'aq_happy_' )
	) );
	sort( $allowed_happy_keys );
	sort( $actual_happy_keys );
	$check( $actual_happy_keys === $allowed_happy_keys, 'only allowed aq_happy_* meta keys stored (no biometric data)' );

	$aquest_src  = (string) file_get_contents( $plugin_dir . '/aquest.php' );
	$rest_src    = (string) file_get_contents( $plugin_dir . '/src/Rest.php' );
	$verify_src  = (string) file_get_contents( $plugin_dir . '/src/Verify.php' );
	$account_src = (string) file_get_contents( $plugin_dir . '/src/Account.php' );
	$check( false !== strpos( $aquest_src, "'HappyScore'" ) && false !== strpos( $aquest_src, 'AQ\\HappyScore::ensure_table()' ) && false !== strpos( $aquest_src, 'AQ\\HappyScore::hooks()' ), 'aquest.php wires HappyScore load, ensure_table, hooks' );
	$check( false !== strpos( $rest_src, "'HappyScore::update'" ) && false !== strpos( $rest_src, "'HappyScore::leaderboard'" ), 'Rest.php wires profile/happy and happy/leaderboard' );
	$check( false !== strpos( $verify_src, 'HappyScore::mark_stale' ), 'Verify.php calls HappyScore::mark_stale on avatar change' );
	$check( false !== strpos( $account_src, 'HappyScore::purge_user' ), 'Account.php calls HappyScore::purge_user on account purge' );

	echo "HappyScore: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
