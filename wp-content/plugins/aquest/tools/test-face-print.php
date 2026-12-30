<?php
/**
 * Standalone unit + SQLite integration test harness for AQ\FacePrint (#370).
 *
 * Exercises:
 *   1. Self-installed `aq_face_prints` table (PRIMARY KEY user_id, VARBINARY(512)) & idempotency.
 *   2. Valid 128-d write + server-side unit L2 normalization + compact 512-byte float32 packing.
 *   3. Strict validation: wrong length, non-numeric, NaN, Inf, zero vector, bad model,
 *      stale/mismatched avatar, signed-out caller (401), bot/suspended caller (400), bad opt_out.
 *   4. GET /profile/similar ranking order (`similarity DESC, user_id ASC`), tie-breaking,
 *      limit default/clamping, excludes self, excludes opted-out, suspended, bot, stale, and
 *      deleted users, includes happy_score/happy_status, and NEVER leaks raw embeddings.
 *   5. DELETE /profile/face-print and POST { opt_out: true|false } lifecycle.
 *   6. Avatar-affecting meta changes (aq_avatar_url, aq_typology_pic, aq_season, aq_birthday,
 *      _aq_birthday) invalidate stored fingerprint (preserving opt-out); account purge deletes
 *      row and all `aq_face_print_*` user meta.
 *   7. GET /admin/face-duplicates rejects non-admins and API tokens (403), validates threshold,
 *      returns pairs >= threshold ordered by similarity DESC, bounds O(N^2) scan via DUP_MAX_SCAN
 *      with scanned/truncated flags, never leaks embeddings.
 *   8. Rate limiting (429) on both POST /profile/face-print and GET /profile/similar, plus
 *      public DB/offline table-exposure guard.
 *
 * Run: php wp-content/plugins/aquest/tools/test-face-print.php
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
	$GLOBALS['aq_test_is_admin']   = false;
	$GLOBALS['aq_test_via_token']  = false;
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
	function current_user_can( $cap ) {
		return 'manage_options' === $cap && ! empty( $GLOBALS['aq_test_is_admin'] );
	}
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
		$uid     = (int) $uid;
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
		$s = preg_replace( '/\bVARBINARY\s*\(\d+\)/i', 'BLOB', $s );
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

	final class T_FacePrint_Request {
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

	final class T_FacePrint_Wpdb {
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
		private function quote_val( $col, $v ) {
			if ( is_int( $v ) ) {
				return (string) $v;
			}
			$s = (string) $v;
			if ( 'embedding' === $col || false !== strpos( $s, "\0" ) ) {
				return "X'" . bin2hex( $s ) . "'";
			}
			return $this->pdo->quote( $s );
		}
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i   = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				if ( '%d' === $m[0] ) { return (string) (int) $v; }
				$s = (string) $v;
				if ( false !== strpos( $s, "\0" ) ) {
					return "X'" . bin2hex( $s ) . "'";
				}
				return $pdo->quote( $s );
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
			$vals = [];
			foreach ( $data as $c => $v ) {
				$vals[] = $this->quote_val( $c, $v );
			}
			$sql = "INSERT INTO {$table} (" . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')';
			$rc  = $this->query( $sql );
			if ( false === $rc ) { return false; }
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		public function update( $table, $data, $where ) {
			$sets  = [];
			$conds = [];
			foreach ( $data as $c => $v ) {
				$sets[] = "{$c} = " . $this->quote_val( $c, $v );
			}
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . $this->quote_val( $c, $v );
			}
			return $this->query( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $conds ) );
		}
		public function delete( $table, $where ) {
			$conds = [];
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . $this->quote_val( $c, $v );
			}
			return $this->query( "DELETE FROM {$table} WHERE " . implode( ' AND ', $conds ) );
		}
	}
}

namespace AQ {
	final class Arta {
		public static $arta_uid = 999;
		public static function is_arta( $uid ) { return (int) $uid === self::$arta_uid; }
	}
	final class Api {
		public static function via_token() { return ! empty( $GLOBALS['aq_test_via_token'] ); }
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
	require_once $plugin_dir . '/src/FacePrint.php';

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_FacePrint_Wpdb( $pdo );

	$pass  = 0;
	$fail  = 0;
	$check = static function ( $cond, $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$msg}\n";
		}
	};

	$seed_user = static function ( $id, $name, $slug, $avatar = '', $opts = [] ) {
		$GLOBALS['aq_test_users'][ $id ] = (object) [
			'ID'            => $id,
			'display_name'  => $name,
			'user_nicename' => $slug,
			'user_login'    => $slug,
			'user_status'   => (int) ( $opts['user_status'] ?? 0 ),
		];
		if ( '' !== $avatar ) {
			$GLOBALS['aq_test_usermeta'][ $id ]['aq_avatar_url'] = $avatar;
		}
		if ( ! empty( $opts['bot'] ) ) {
			$GLOBALS['aq_test_usermeta'][ $id ]['_aq_is_bot'] = '1';
		}
		if ( ! empty( $opts['suspended'] ) ) {
			$GLOBALS['aq_test_usermeta'][ $id ]['aq_suspended'] = '1';
		}
		if ( isset( $opts['happy_score'] ) ) {
			$GLOBALS['aq_test_usermeta'][ $id ]['aq_happy_score']  = (string) $opts['happy_score'];
			$GLOBALS['aq_test_usermeta'][ $id ]['aq_happy_status'] = 'scored';
			$GLOBALS['aq_test_usermeta'][ $id ]['aq_happy_avatar'] = $avatar;
		}
	};

	$vec_angle = static function ( $rad, $scale = 1.0 ) {
		$v    = array_fill( 0, 128, 0.0 );
		$v[0] = cos( $rad ) * $scale;
		$v[1] = sin( $rad ) * $scale;
		return $v;
	};

	// ── 1. Schema / ensure_table() + idempotency ──────────────────────────────
	\AQ\FacePrint::ensure_table();
	$check( count( $GLOBALS['aq_test_ddl'] ) === 1, 'ensure_table ran dbDelta once' );
	$ddl = $GLOBALS['aq_test_ddl'][0] ?? '';
	$check( false !== strpos( $ddl, 'PRIMARY KEY  (user_id)' ), 'DDL defines PRIMARY KEY (user_id)' );
	$check( false !== strpos( $ddl, 'VARBINARY(512)' ), 'DDL defines VARBINARY(512) embedding column' );
	$check( get_option( \AQ\FacePrint::VER_OPTION ) === \AQ\FacePrint::TABLE_VERSION, 'table version option stored' );
	\AQ\FacePrint::ensure_table();
	$check( count( $GLOBALS['aq_test_ddl'] ) === 1, 'ensure_table is idempotent' );

	\AQ\FacePrint::hooks();

	// Seed test users.
	$seed_user( 10, 'Alice', 'alice', 'https://artaquest.com/uploads/alice-v1.jpg', [ 'happy_score' => '91.1234' ] );
	$seed_user( 11, 'Bob', 'bob', 'https://artaquest.com/uploads/bob.jpg', [ 'happy_score' => '77.6543' ] );
	$seed_user( 12, 'Celine', 'celine', 'https://artaquest.com/uploads/celine.jpg', [ 'happy_score' => '0.4321' ] );
	$seed_user( 13, 'David', 'david', 'https://artaquest.com/uploads/david.jpg' );
	$seed_user( 14, 'Elena', 'elena', 'https://artaquest.com/uploads/elena.jpg' );
	$seed_user( 15, 'Suspended User', 'suspended-u', 'https://artaquest.com/uploads/susp.jpg', [ 'suspended' => true ] );
	$seed_user( 16, 'Deleted Soon', 'deleted-soon', 'https://artaquest.com/uploads/del.jpg' );
	$seed_user( 25, 'Helper Bot', 'helper-bot', 'https://artaquest.com/uploads/bot.png', [ 'bot' => true ] );
	$seed_user( 999, 'Arta', 'arta', 'https://artaquest.com/uploads/arta.png' );

	// ── 2. Valid 128-d write + unit normalization ─────────────────────────────
	$GLOBALS['aq_test_uid'] = 10;
	$unnorm = $vec_angle( 0.0, 5.0 ); // norm = 5.0; server must re-normalize to 1.0
	$res = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
		'embedding' => $unnorm,
		'model'     => 'yunet-2023mar+sface-2021dec',
		'avatar'    => 'https://artaquest.com/uploads/alice-v1.jpg',
	] ) );
	$check( is_array( $res ) && ! empty( $res['ok'] ) && $res['opt_out'] === false, 'valid POST returns ok:true' );
	$check( ! array_key_exists( 'embedding', $res ), 'POST response never leaks raw embedding' );

	$row10 = \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_face_prints' ) . ' WHERE user_id = %d', [ 10 ] );
	$check( is_array( $row10 ) && strlen( (string) $row10['embedding'] ) === 512, 'embedding stored as 512-byte packed float32' );
	$decoded10 = \AQ\FacePrint::unpack_embedding( $row10['embedding'] );
	$norm10    = 0.0;
	foreach ( $decoded10 as $v ) { $norm10 += $v * $v; }
	$check( abs( sqrt( $norm10 ) - 1.0 ) < 1e-5 && abs( $decoded10[0] - 1.0 ) < 1e-5, 'stored embedding is unit-normalized' );

	// ── 3. Validation & auth rejections ───────────────────────────────────────
	$GLOBALS['aq_test_uid'] = 0;
	$r401 = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [] ) );
	$check( $r401 instanceof WP_REST_Response && $r401->get_status() === 401, 'signed-out POST returns 401' );

	$r401_del = \AQ\FacePrint::delete( new T_FacePrint_Request( '/aq/v1/profile/face-print', [] ) );
	$check( $r401_del instanceof WP_REST_Response && $r401_del->get_status() === 401, 'signed-out DELETE returns 401' );

	$GLOBALS['aq_test_uid'] = 25;
	$rbot = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
		'embedding' => $vec_angle( 0.0 ),
		'model'     => 'yunet-2023mar+sface-2021dec',
		'avatar'    => 'https://artaquest.com/uploads/bot.png',
	] ) );
	$check( $rbot instanceof WP_REST_Response && $rbot->get_status() === 400, 'bot caller rejected with 400' );

	$GLOBALS['aq_test_uid'] = 15;
	$rsusp = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
		'embedding' => $vec_angle( 0.0 ),
		'model'     => 'yunet-2023mar+sface-2021dec',
		'avatar'    => 'https://artaquest.com/uploads/susp.jpg',
	] ) );
	$check( $rsusp instanceof WP_REST_Response && $rsusp->get_status() === 400, 'suspended caller rejected with 400' );

	$GLOBALS['aq_test_uid'] = 10;
	$nan_vec    = $vec_angle( 0.0 ); $nan_vec[5] = NAN;
	$inf_vec    = $vec_angle( 0.0 ); $inf_vec[7] = INF;
	$str_vec    = $vec_angle( 0.0 ); $str_vec[2] = '0.5';
	$zero_vec   = array_fill( 0, 128, 0.0 );
	$short_vec  = array_fill( 0, 127, 1.0 );
	$long_vec   = array_fill( 0, 129, 1.0 );
	$bad_cases  = [
		'wrong length 127'  => [ 'embedding' => $short_vec, 'model' => 'sface', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'wrong length 129'  => [ 'embedding' => $long_vec,  'model' => 'sface', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'NaN element'       => [ 'embedding' => $nan_vec,   'model' => 'sface', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'Inf element'       => [ 'embedding' => $inf_vec,   'model' => 'sface', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'string element'    => [ 'embedding' => $str_vec,   'model' => 'sface', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'zero vector'       => [ 'embedding' => $zero_vec,  'model' => 'sface', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'empty model'       => [ 'embedding' => $vec_angle( 0.0 ), 'model' => '', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'overlong model'    => [ 'embedding' => $vec_angle( 0.0 ), 'model' => str_repeat( 'a', 65 ), 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'unsafe model'      => [ 'embedding' => $vec_angle( 0.0 ), 'model' => 'bad <script>', 'avatar' => 'https://artaquest.com/uploads/alice-v1.jpg' ],
		'mismatched avatar' => [ 'embedding' => $vec_angle( 0.0 ), 'model' => 'sface', 'avatar' => 'https://artaquest.com/uploads/stale.jpg' ],
		'bad opt_out type'  => [ 'opt_out' => 'yes' ],
	];
	foreach ( $bad_cases as $label => $payload ) {
		$GLOBALS['aq_test_transients'] = [];
		$r = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', $payload ) );
		$check( $r instanceof WP_REST_Response && $r->get_status() === 400, "invalid payload ({$label}) returns 400" );
	}

	// ── 4. GET /profile/similar ranking, tie-break, exclusions, no embedding leak ──
	foreach ( [
		[ 11, 0.2, 'https://artaquest.com/uploads/bob.jpg' ],
		[ 12, 0.2, 'https://artaquest.com/uploads/celine.jpg' ],
		[ 13, 0.1, 'https://artaquest.com/uploads/david.jpg' ],
		[ 14, 1.2, 'https://artaquest.com/uploads/elena.jpg' ],
		[ 16, 0.05, 'https://artaquest.com/uploads/del.jpg' ],
	] as [ $uid, $rad, $av ] ) {
		$GLOBALS['aq_test_transients'] = [];
		$GLOBALS['aq_test_uid']        = $uid;
		\AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
			'embedding' => $vec_angle( $rad, 3.0 ),
			'model'     => 'yunet-2023mar+sface-2021dec',
			'avatar'    => $av,
		] ) );
	}
	// Simulate user 16 deleted from wp_users without purge hook to verify defense-in-depth exclusion.
	unset( $GLOBALS['aq_test_users'][16] );

	$GLOBALS['aq_test_transients'] = [];
	$sim = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'alice', 'limit' => 12 ] ) );
	$check( is_array( $sim ) && $sim['status'] === 'ok' && count( $sim['items'] ) === 4, 'similar returns 4 active members (excludes self and deleted)' );
	$ids = array_column( $sim['items'], 'id' );
	$check( $ids === [ 13, 11, 12, 14 ], 'similar orders by similarity DESC, user_id ASC tie-break' );
	$check( $sim['items'][1]['happy_score'] === 77.6543 && $sim['items'][1]['happy_status'] === 'scored', 'similar preserves 4-decimal float happy_score' );
	$check( $sim['items'][2]['happy_score'] === 0.4321 && $sim['items'][2]['happy_status'] === 'scored', 'similar preserves sub-1.0 float happy_score without truncating to 0' );
	$check( $sim['items'][0]['happy_score'] === null && $sim['items'][0]['happy_status'] === 'unscored', 'unscored member returns null/unscored' );
	$json_sim = json_encode( $sim );
	$check( false === strpos( $json_sim, 'embedding' ), 'similar response never leaks embedding key' );

	// Limit clamping.
	$sim2 = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'alice', 'limit' => 2 ] ) );
	$check( count( $sim2['items'] ) === 2 && array_column( $sim2['items'], 'id' ) === [ 13, 11 ], 'similar respects explicit limit=2' );

	// Unknown slug -> unavailable.
	$sim_miss = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'no-such-user' ] ) );
	$check( $sim_miss === [ 'items' => [], 'status' => 'unavailable' ], 'unknown slug returns unavailable' );

	// ── 5. DELETE & opt_out lifecycle ─────────────────────────────────────────
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 13;
	$rdel = \AQ\FacePrint::delete( new T_FacePrint_Request( '/aq/v1/profile/face-print', [] ) );
	$check( is_array( $rdel ) && ! empty( $rdel['ok'] ) && $rdel['opt_out'] === true, 'DELETE returns ok:true, opt_out:true' );
	$check( get_user_meta( 13, 'aq_face_print_opt_out', true ) === '1', 'DELETE sets aq_face_print_opt_out=1' );
	$row13 = \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_face_prints' ) . ' WHERE user_id = %d', [ 13 ] );
	$check( null === $row13, 'DELETE removes aq_face_prints row immediately' );

	// Opted-out user cannot write until opting back in.
	$r409 = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
		'embedding' => $vec_angle( 0.1 ),
		'model'     => 'sface',
		'avatar'    => 'https://artaquest.com/uploads/david.jpg',
	] ) );
	$check( $r409 instanceof WP_REST_Response && $r409->get_status() === 409, 'write while opted out returns 409' );

	// Opted-out user is excluded from others' similar results and returns unavailable for own slug.
	$sim_after_optout = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'alice' ] ) );
	$check( array_column( $sim_after_optout['items'], 'id' ) === [ 11, 12, 14 ], 'opted-out user excluded from similar results' );
	$sim_david = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'david' ] ) );
	$check( $sim_david === [ 'items' => [], 'status' => 'unavailable' ], 'opted-out target returns unavailable' );

	// Opt back in via POST { opt_out: false }, then re-write succeeds.
	$GLOBALS['aq_test_transients'] = [];
	$roptin = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [ 'opt_out' => false ] ) );
	$check( is_array( $roptin ) && ! empty( $roptin['ok'] ) && $roptin['opt_out'] === false, 'POST opt_out:false opts back in' );
	$check( get_user_meta( 13, 'aq_face_print_opt_out', true ) === '', 'opt_out:false clears meta' );

	// POST { opt_out: true } on user 12 removes row.
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 12;
	$roptout12 = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [ 'opt_out' => true ] ) );
	$check( is_array( $roptout12 ) && $roptout12['opt_out'] === true, 'POST opt_out:true succeeds' );
	$check( null === \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_face_prints' ) . ' WHERE user_id = %d', [ 12 ] ), 'POST opt_out:true deletes row' );

	// ── 6. Avatar change invalidation & account purge ─────────────────────────
	// Changing Alice's avatar triggers updated_user_meta -> deletes Alice's row.
	update_user_meta( 10, 'aq_avatar_url', 'https://artaquest.com/uploads/alice-v2.jpg' );
	$check( null === \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_face_prints' ) . ' WHERE user_id = %d', [ 10 ] ), 'avatar change deletes stored fingerprint row' );
	$sim_stale = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'alice' ] ) );
	$check( $sim_stale === [ 'items' => [], 'status' => 'unavailable' ], 'invalidated target returns unavailable' );

	// Changing avatar while opted out preserves opt-out.
	update_user_meta( 12, 'aq_avatar_url', 'https://artaquest.com/uploads/celine-v2.jpg' );
	$check( \AQ\FacePrint::is_opted_out( 12 ) === true, 'avatar change preserves opt_out' );

	// Re-store Alice on v2 and verify aq_season / aq_birthday / _aq_birthday also invalidate.
	foreach ( [ 'aq_season', 'aq_birthday', '_aq_birthday' ] as $mk ) {
		$GLOBALS['aq_test_transients'] = [];
		$GLOBALS['aq_test_uid']        = 10;
		\AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
			'embedding' => $vec_angle( 0.0 ),
			'model'     => 'yunet-2023mar+sface-2021dec',
			'avatar'    => 'https://artaquest.com/uploads/alice-v2.jpg',
		] ) );
		update_user_meta( 10, $mk, 'changed-' . $mk );
		$check( null === \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_face_prints' ) . ' WHERE user_id = %d', [ 10 ] ), "{$mk} change invalidates stored fingerprint row" );
	}

	// Re-store Alice on v2 for duplicate check; test purge_user on user 14.
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 10;
	\AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
		'embedding' => $vec_angle( 0.0 ),
		'model'     => 'yunet-2023mar+sface-2021dec',
		'avatar'    => 'https://artaquest.com/uploads/alice-v2.jpg',
	] ) );

	update_user_meta( 14, 'aq_face_print_opt_out', '1' );
	update_user_meta( 14, 'aq_face_print_extra', 'test' );
	\AQ\FacePrint::purge_user( 14 );
	$check( null === \AQ\Data::one( 'SELECT * FROM ' . \AQ\Data::t( 'aq_face_prints' ) . ' WHERE user_id = %d', [ 14 ] ), 'purge_user deletes aq_face_prints row' );
	$check( get_user_meta( 14, 'aq_face_print_opt_out', true ) === '', 'purge_user deletes aq_face_print_opt_out meta' );
	$check( get_user_meta( 14, 'aq_face_print_extra', true ) === '', 'purge_user deletes aq_face_print_* meta' );

	// ── 7. Admin duplicate-signal endpoint ────────────────────────────────────
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;
	$r403 = \AQ\FacePrint::admin_duplicates( new T_FacePrint_Request( '/aq/v1/admin/face-duplicates', [] ) );
	$check( $r403 instanceof WP_REST_Response && $r403->get_status() === 403, 'admin_duplicates rejects non-admin with 403' );

	$GLOBALS['aq_test_is_admin']  = true;
	$GLOBALS['aq_test_via_token'] = true;
	$r403_tok = \AQ\FacePrint::admin_duplicates( new T_FacePrint_Request( '/aq/v1/admin/face-duplicates', [] ) );
	$check( $r403_tok instanceof WP_REST_Response && $r403_tok->get_status() === 403, 'admin_duplicates rejects API token with 403' );

	$GLOBALS['aq_test_via_token'] = false;
	$rbad_t = \AQ\FacePrint::admin_duplicates( new T_FacePrint_Request( '/aq/v1/admin/face-duplicates', [ 'threshold' => 1.5 ] ) );
	$check( $rbad_t instanceof WP_REST_Response && $rbad_t->get_status() === 400, 'admin_duplicates rejects out-of-range threshold' );

	// Re-add David (13) at angle 1.4 (cos(1.4) ~ 0.1699 < 0.363 with Alice, cos(1.2) ~ 0.3623 < 0.363 with Bob).
	// Alice (10) at 0.0 and Bob (11) at 0.2 have cos(0.2) ~ 0.980067 >= 0.363.
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 13;
	\AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [
		'embedding' => $vec_angle( 1.4 ),
		'model'     => 'yunet-2023mar+sface-2021dec',
		'avatar'    => 'https://artaquest.com/uploads/david.jpg',
	] ) );

	$dups = \AQ\FacePrint::admin_duplicates( new T_FacePrint_Request( '/aq/v1/admin/face-duplicates', [ 'threshold' => 0.363 ] ) );
	$check( is_array( $dups ) && count( $dups['pairs'] ) === 1, 'admin_duplicates returns only pairs >= threshold' );
	$check( $dups['scanned'] === 3 && $dups['truncated'] === false, 'admin_duplicates reports scanned count and truncated:false' );
	$check( $dups['pairs'][0]['user_a']['id'] === 10 && $dups['pairs'][0]['user_b']['id'] === 11, 'admin_duplicates identifies Alice-Bob pair' );
	$check( false === strpos( json_encode( $dups ), 'embedding' ), 'admin_duplicates never leaks embeddings' );

	// Verify O(N^2) scan cap via $dup_max_scan seam (3 rows stored -> cap 2 sets truncated:true).
	\AQ\FacePrint::$dup_max_scan = 2;
	$dups_cap = \AQ\FacePrint::admin_duplicates( new T_FacePrint_Request( '/aq/v1/admin/face-duplicates', [ 'threshold' => 0.363 ] ) );
	\AQ\FacePrint::$dup_max_scan = null;
	$check( is_array( $dups_cap ) && $dups_cap['truncated'] === true && $dups_cap['scanned'] === 2, 'admin_duplicates caps scan at DUP_MAX_SCAN and sets truncated:true' );

	// ── 8. Rate limiting & public DB privacy guard ────────────────────────────
	$GLOBALS['aq_test_transients'] = [];
	$GLOBALS['aq_test_uid']        = 10;
	$hit_429                       = false;
	for ( $i = 0; $i < 35; $i++ ) {
		$rr = \AQ\FacePrint::update( new T_FacePrint_Request( '/aq/v1/profile/face-print', [ 'opt_out' => false ] ) );
		if ( $rr instanceof WP_REST_Response && $rr->get_status() === 429 ) {
			$hit_429 = true;
			break;
		}
	}
	$check( $hit_429, 'POST /profile/face-print enforces rate limit (429)' );

	$GLOBALS['aq_test_transients'] = [];
	$hit_sim_429                   = false;
	for ( $i = 0; $i < 65; $i++ ) {
		$sr = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'alice' ] ) );
		if ( $sr instanceof WP_REST_Response && $sr->get_status() === 429 ) {
			$hit_sim_429 = true;
			break;
		}
	}
	$check( $hit_sim_429, 'GET /profile/similar enforces rate limit (429)' );

	$blocked_db = \AQ\FacePrint::block_public_table_read( null, null, new T_FacePrint_Request( '/aq/v1/db', [ 'table' => 'wp_aq_face_prints' ] ) );
	$check( $blocked_db instanceof WP_REST_Response && $blocked_db->get_status() === 404, 'public /db read of aq_face_prints blocked with 404' );

	$blocked_off = \AQ\FacePrint::block_public_table_read( null, null, new T_FacePrint_Request( '/aq/v1/offline/db/aq_face_prints', [] ) );
	$check( $blocked_off instanceof WP_REST_Response && $blocked_off->get_status() === 404, 'public /offline/db read of aq_face_prints blocked with 404' );

	$cat_res = new WP_REST_Response( [
		'tables' => [
			[ 'name' => 'wp_aq_notebooks' ],
			[ 'name' => 'wp_aq_face_prints' ],
		],
	], 200 );
	$cat_out = \AQ\FacePrint::hide_from_public_catalogs( $cat_res, null, new T_FacePrint_Request( '/aq/v1/db', [] ) );
	$check( count( $cat_out->get_data()['tables'] ) === 1 && $cat_out->get_data()['tables'][0]['name'] === 'wp_aq_notebooks', 'public /db catalog strips aq_face_prints' );

	// ── 9. Happy score precision & strict (0, 100) bounds (#555) ──────────────
	$find_item = static function ( $res, $target_id ) {
		foreach ( $res['items'] ?? [] as $it ) {
			if ( (int) ( $it['id'] ?? 0 ) === $target_id ) {
				return $it;
			}
		}
		return null;
	};

	// Standalone fallback path (AQ\HappyScore not loaded yet).
	$check( ! class_exists( '\\AQ\\HappyScore', false ), 'HappyScore not loaded yet (exercises standalone fallback)' );
	$fallback_cases = [
		[ '87.6543', 87.6543, 'scored', 'fallback preserves 87.6543 float' ],
		[ '0.4321', 0.4321, 'scored', 'fallback preserves 0.4321 float' ],
		[ '0.0001', 0.0001, 'scored', 'fallback accepts lower boundary 0.0001' ],
		[ '99.9999', 99.9999, 'scored', 'fallback accepts upper boundary 99.9999' ],
		[ '0', null, 'unscored', 'fallback rejects 0 as unscored' ],
		[ '100', null, 'unscored', 'fallback rejects 100 as unscored' ],
		[ '-5.1234', null, 'unscored', 'fallback rejects negative score' ],
		[ '0.00001', null, 'unscored', 'fallback rejects sub-0.0001 rounding to 0' ],
		[ '99.99999', null, 'unscored', 'fallback rejects >99.9999 rounding to 100' ],
	];
	foreach ( $fallback_cases as [ $raw_val, $exp_score, $exp_status, $label ] ) {
		$GLOBALS['aq_test_transients'] = [];
		$GLOBALS['aq_test_usermeta'][11]['aq_happy_score']  = $raw_val;
		$GLOBALS['aq_test_usermeta'][11]['aq_happy_status'] = 'scored';
		$GLOBALS['aq_test_usermeta'][11]['aq_happy_avatar'] = 'https://artaquest.com/uploads/bob.jpg';
		$res_fb = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'alice' ] ) );
		$bob_it = $find_item( $res_fb, 11 );
		$check( is_array( $bob_it ) && $bob_it['happy_score'] === $exp_score && $bob_it['happy_status'] === $exp_status, $label );
	}

	// Delegation path (AQ\HappyScore loaded): FacePrint::happy_for_user delegates to HappyScore::for_user.
	require_once $plugin_dir . '/src/HappyScore.php';
	$check( class_exists( '\\AQ\\HappyScore', false ), 'HappyScore loaded (exercises delegation path)' );
	$delegated_cases = [
		[ '87.6543', 87.6543, 'scored', 'delegated path preserves 87.6543 float' ],
		[ '0.4321', 0.4321, 'scored', 'delegated path preserves 0.4321 float' ],
		[ '0', null, 'unscored', 'delegated path rejects 0 as unscored' ],
		[ '100', null, 'unscored', 'delegated path rejects 100 as unscored' ],
	];
	foreach ( $delegated_cases as [ $raw_val, $exp_score, $exp_status, $label ] ) {
		$GLOBALS['aq_test_transients'] = [];
		$GLOBALS['aq_test_usermeta'][11]['aq_happy_score']  = $raw_val;
		$GLOBALS['aq_test_usermeta'][11]['aq_happy_status'] = 'scored';
		$GLOBALS['aq_test_usermeta'][11]['aq_happy_avatar'] = 'https://artaquest.com/uploads/bob.jpg';
		\AQ\HappyScore::reset_cache( 11 );
		$res_del = \AQ\FacePrint::similar( new T_FacePrint_Request( '/aq/v1/profile/similar', [ 'slug' => 'alice' ] ) );
		$bob_it  = $find_item( $res_del, 11 );
		$check( is_array( $bob_it ) && $bob_it['happy_score'] === $exp_score && $bob_it['happy_status'] === $exp_status, $label );
	}

	echo "FacePrint: {$pass} passed, {$fail} failed\n";
	exit( $fail === 0 ? 0 : 1 );
}
