<?php
/**
 * Standalone unit tests for AQ\ProfileSync:
 *   split(), email_default(), is_bot(), plan(), sync(), rest_preview(), and rest_apply().
 *
 * No WordPress, no database, no network: stubs only the small WP helpers,
 * $wpdb, AQ\Rest, and AQ\Arta::HANDLE over in-memory arrays.
 *
 *   php wp-content/plugins/aquest/tools/test-profile-sync.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class Arta {
		const HANDLE = 'artabot';
	}

	final class Rest {
		public static function p( $req, $key, $default = null ) {
			return ( is_array( $req ) && array_key_exists( $key, $req ) ) ? $req[ $key ] : $default;
		}
		public static function pint( $req, $key, $default = 0 ) {
			return ( is_array( $req ) && isset( $req[ $key ] ) ) ? (int) $req[ $key ] : (int) $default;
		}
		public static function throttle( $bucket, $limit, $window ) {
			$GLOBALS['T_THROTTLE_CALLS'][] = [ $bucket, (int) $limit, (int) $window ];
			return ! empty( $GLOBALS['T_THROTTLED'][ (string) $bucket ] );
		}
		public static function err( $code, $msg, $status = 400 ) {
			return [
				'error'   => true,
				'code'    => (string) $code,
				'message' => (string) $msg,
				'status'  => (int) $status,
			];
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}

	class WP_Error {
		public $code;
		public $message;
		public function __construct( $code = '', $message = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}
	}

	$GLOBALS['T_USERS']          = [];
	$GLOBALS['T_META']           = [];
	$GLOBALS['T_UPDATES']        = [];
	$GLOBALS['T_UPDATE_ERROR']   = null;
	$GLOBALS['T_UPDATE_HOOK']    = null;
	$GLOBALS['T_THROTTLED']      = [];
	$GLOBALS['T_THROTTLE_CALLS'] = [];
	$GLOBALS['T_HOME_URL']       = 'https://artaquest.test';
	$GLOBALS['T_LAST_QUERY']     = null;

	function home_url( $path = '' ) {
		return rtrim( $GLOBALS['T_HOME_URL'], '/' ) . '/' . ltrim( (string) $path, '/' );
	}

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}

	function get_userdata( $uid ) {
		$uid = (int) $uid;
		if ( ! isset( $GLOBALS['T_USERS'][ $uid ] ) ) {
			return false;
		}
		return clone $GLOBALS['T_USERS'][ $uid ];
	}

	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ (string) $key ] ?? '';
	}

	function wp_update_user( array $args ) {
		$GLOBALS['T_UPDATES'][] = $args;
		if ( is_callable( $GLOBALS['T_UPDATE_HOOK'] ) ) {
			call_user_func( $GLOBALS['T_UPDATE_HOOK'], $args );
		}
		if ( null !== $GLOBALS['T_UPDATE_ERROR'] ) {
			return $GLOBALS['T_UPDATE_ERROR'];
		}
		$uid = (int) ( $args['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['T_USERS'][ $uid ] ) ) {
			return new WP_Error( 'invalid_user_id', 'Invalid user ID.' );
		}
		foreach ( $args as $k => $v ) {
			if ( 'ID' === $k ) {
				continue;
			}
			$GLOBALS['T_USERS'][ $uid ]->$k = $v;
		}
		return $uid;
	}

	$GLOBALS['wpdb'] = new class {
		public $users = 'wp_users';
		public function prepare( $sql, ...$args ) {
			$GLOBALS['T_LAST_QUERY'] = [ 'sql' => (string) $sql, 'args' => $args ];
			return vsprintf( (string) $sql, $args );
		}
		public function get_col( $sql ) {
			if ( preg_match( '/WHERE\s+ID\s*>\s*(-?\d+)\s+ORDER\s+BY\s+ID\s+ASC\s+LIMIT\s+(\d+)/i', (string) $sql, $m ) ) {
				$cursor = (int) $m[1];
				$limit  = (int) $m[2];
				$ids    = array_keys( $GLOBALS['T_USERS'] );
				sort( $ids, SORT_NUMERIC );
				$out = [];
				foreach ( $ids as $id ) {
					if ( $id > $cursor ) {
						$out[] = (string) $id;
						if ( count( $out ) >= $limit ) {
							break;
						}
					}
				}
				return $out;
			}
			throw new \RuntimeException( 'Unexpected wpdb::get_col SQL: ' . $sql );
		}
	};

	$reset = static function () {
		$GLOBALS['T_USERS']          = [];
		$GLOBALS['T_META']           = [];
		$GLOBALS['T_UPDATES']        = [];
		$GLOBALS['T_UPDATE_ERROR']   = null;
		$GLOBALS['T_UPDATE_HOOK']    = null;
		$GLOBALS['T_THROTTLED']      = [];
		$GLOBALS['T_THROTTLE_CALLS'] = [];
		$GLOBALS['T_LAST_QUERY']     = null;
	};

	$add_user = static function ( $id, array $overrides = [], array $meta = [] ) {
		$u = (object) array_merge(
			[
				'ID'            => (int) $id,
				'user_login'    => 'login_' . (int) $id,
				'user_email'    => 'user.' . (int) $id . '@example.org',
				'user_nicename' => 'user' . (int) $id,
				'first_name'    => '',
				'last_name'     => '',
				'nickname'      => '',
				'display_name'  => '',
				'user_url'      => '',
			],
			$overrides
		);
		$GLOBALS['T_USERS'][ (int) $id ] = $u;
		if ( $meta ) {
			$GLOBALS['T_META'][ (int) $id ] = $meta;
		}
		return $u;
	};

	require_once dirname( __DIR__ ) . '/src/ProfileSync.php';

	use AQ\ProfileSync;

	$passes = 0;
	$fails  = 0;
	$ok     = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	// ── 1. split(): last space, whitespace collapse, single word, multibyte ───
	$ok( ProfileSync::split( 'Ada Lovelace' ) === [ 'Ada', 'Lovelace' ], 'split() splits two-word name' );
	$ok( ProfileSync::split( 'Mary Jane Watson' ) === [ 'Mary Jane', 'Watson' ], 'split() splits at the last space' );
	$ok( ProfileSync::split( "  Mary \t\n  Jane   Watson  " ) === [ 'Mary Jane', 'Watson' ], 'split() trims and collapses extra whitespace' );
	$ok( ProfileSync::split( 'Aristotle' ) === [ 'Aristotle', '' ], 'split() puts a single word in first_name only' );
	$ok( ProfileSync::split( '' ) === [ '', '' ], 'split() handles empty string' );
	$ok( ProfileSync::split( "   \t\n  " ) === [ '', '' ], 'split() handles whitespace-only string' );
	$ok(
		ProfileSync::split( 'سید آرش اشرف‌نژاد' ) === [ 'سید آرش', 'اشرف‌نژاد' ],
		'split() handles multibyte Persian name and splits at the last space'
	);
	$ok(
		ProfileSync::split( 'آرش' ) === [ 'آرش', '' ],
		'split() handles single-word multibyte Persian name'
	);
	$ok(
		ProfileSync::split( 'José García López' ) === [ 'José García', 'López' ],
		'split() handles accented multibyte Latin name'
	);

	// ── 2. email_default(): separators -> spaces + ucwords, missing @ -> '' ───
	$ok(
		ProfileSync::email_default( 'arash.ashrafnejad@example.org' ) === 'Arash Ashrafnejad',
		'email_default() turns dots into spaces and title-cases'
	);
	$ok(
		ProfileSync::email_default( 'jane_doe-smith@example.org' ) === 'Jane Doe Smith',
		'email_default() turns underscores and hyphens into spaces and title-cases'
	);
	$ok(
		ProfileSync::email_default( 'first.mid_last-jr@sub.example.com' ) === 'First Mid Last Jr',
		'email_default() handles mixed . _ - separators'
	);
	$ok(
		ProfileSync::email_default( 'single@example.org' ) === 'Single',
		'email_default() title-cases single-token local part'
	);
	$ok( ProfileSync::email_default( 'not-an-email' ) === '', 'email_default() returns empty string without @' );
	$ok( ProfileSync::email_default( '' ) === '', 'email_default() returns empty string for empty input' );
	$ok( ProfileSync::email_default( '@example.org' ) === '', 'email_default() returns empty string for empty local part' );

	// ── 3. is_bot() and plan() ────────────────────────────────────────────────
	$reset();
	$u_bot_meta   = $add_user( 1, [ 'user_nicename' => 'helperbot' ], [ '_aq_is_bot' => '1', 'aq_full_name' => 'Helper Bot' ] );
	$u_bot_handle = $add_user( 2, [ 'user_nicename' => 'artabot' ], [ 'aq_full_name' => 'Arta Assistant' ] );
	$u_normal     = $add_user(
		3,
		[
			'user_email'    => 'ada.lovelace@example.org',
			'user_nicename' => 'ada',
			'display_name'  => '',
		],
		[ 'aq_full_name' => 'Ada Augusta Lovelace' ]
	);

	$ok( ProfileSync::is_bot( null ) === true, 'is_bot(null) returns true' );
	$ok( ProfileSync::is_bot( false ) === true, 'is_bot(false) returns true' );
	$ok( ProfileSync::is_bot( $u_bot_meta ) === true, 'is_bot() detects _aq_is_bot user meta' );
	$ok( ProfileSync::is_bot( $u_bot_handle ) === true, 'is_bot() detects Arta::HANDLE nicename' );
	$ok( ProfileSync::is_bot( $u_normal ) === false, 'is_bot() returns false for normal member' );

	$ok( ProfileSync::plan( 999 ) === [], 'plan() returns [] for missing user' );
	$ok( ProfileSync::plan( 1 ) === [], 'plan() returns [] for _aq_is_bot user' );
	$ok( ProfileSync::plan( 2 ) === [], 'plan() returns [] for Arta::HANDLE bot' );

	$plan3 = ProfileSync::plan( 3 );
	$ok(
		$plan3 === [
			'first_name'   => [ '', 'Ada Augusta' ],
			'last_name'    => [ '', 'Lovelace' ],
			'nickname'     => [ '', 'Ada Augusta Lovelace' ],
			'display_name' => [ '', 'Ada Augusta Lovelace' ],
			'user_url'     => [ '', 'https://artaquest.test/u/ada/' ],
		],
		'plan() populates first/last/nickname/display_name (when empty) and user_url'
	);

	// Replaces display_name when equal to email_default().
	$add_user(
		4,
		[
			'user_email'    => 'mary_jane-watson@example.org',
			'user_nicename' => 'mj',
			'display_name'  => 'Mary Jane Watson',
		],
		[ 'aq_full_name' => 'Mary J. Watson' ]
	);
	$plan4 = ProfileSync::plan( 4 );
	$ok(
		( $plan4['display_name'] ?? null ) === [ 'Mary Jane Watson', 'Mary J. Watson' ],
		'plan() replaces display_name when it matches email_default()'
	);

	// Preserves display_name chosen by the member (not empty and not email_default).
	$add_user(
		5,
		[
			'user_email'    => 'arash.ashrafnejad@example.org',
			'user_nicename' => 'arash',
			'display_name'  => 'Arash the Physicist',
			'first_name'    => 'Arash',
			'user_url'      => 'https://artaquest.test/u/arash/',
		],
		[ 'aq_full_name' => 'Arash Ashrafnejad' ]
	);
	$plan5 = ProfileSync::plan( 5 );
	$ok(
		! array_key_exists( 'display_name', $plan5 )
		&& ! array_key_exists( 'first_name', $plan5 )
		&& ! array_key_exists( 'user_url', $plan5 )
		&& $plan5 === [
			'last_name' => [ '', 'Ashrafnejad' ],
			'nickname'  => [ '', 'Arash Ashrafnejad' ],
		],
		'plan() keeps custom display_name and returns only changed fields'
	);

	// Empty aq_full_name only plans user_url; empty user_nicename omits user_url.
	$add_user( 6, [ 'user_nicename' => 'handleonly' ], [ 'aq_full_name' => '   ' ] );
	$ok(
		ProfileSync::plan( 6 ) === [ 'user_url' => [ '', 'https://artaquest.test/u/handleonly/' ] ],
		'plan() with blank aq_full_name only plans user_url'
	);
	$add_user( 7, [ 'user_nicename' => '', 'display_name' => 'Custom' ], [ 'aq_full_name' => 'Plato' ] );
	$ok(
		! array_key_exists( 'user_url', ProfileSync::plan( 7 ) )
		&& ProfileSync::plan( 7 ) === [
			'first_name' => [ '', 'Plato' ],
			'nickname'   => [ '', 'Plato' ],
		],
		'plan() with empty user_nicename omits user_url and single-word unchanged last_name'
	);

	// ── 4. sync(): applies plan, in-sync no-op, WP_Error, re-entrancy guard ──
	$reset();
	$add_user(
		10,
		[
			'user_email'    => 'nikola.tesla@example.org',
			'user_nicename' => 'tesla',
			'display_name'  => 'Nikola Tesla',
		],
		[ 'aq_full_name' => 'Nikola Tesla' ]
	);
	$expected_diff = ProfileSync::plan( 10 );
	$applied       = ProfileSync::sync( 10 );
	$ok( $applied === $expected_diff && count( $GLOBALS['T_UPDATES'] ) === 1, 'sync() applies plan via wp_update_user and returns diff' );
	$ok(
		$GLOBALS['T_UPDATES'][0] === [
			'ID'         => 10,
			'first_name' => 'Nikola',
			'last_name'  => 'Tesla',
			'nickname'   => 'Nikola Tesla',
			'user_url'   => 'https://artaquest.test/u/tesla/',
		],
		'sync() passes exact changed fields and ID to wp_update_user'
	);

	// Already in sync -> returns [] and does not call wp_update_user again.
	$ok( ProfileSync::sync( 10 ) === [] && count( $GLOBALS['T_UPDATES'] ) === 1, 'sync() returns [] without calling wp_update_user when already in sync' );

	// WP_Error -> returns [] and leaves $busy reset so subsequent sync succeeds.
	$add_user( 11, [ 'user_nicename' => 'curie', 'display_name' => '' ], [ 'aq_full_name' => 'Marie Curie' ] );
	$GLOBALS['T_UPDATE_ERROR'] = new WP_Error( 'db_fail', 'write failed' );
	$ok( ProfileSync::sync( 11 ) === [], 'sync() returns [] when wp_update_user returns WP_Error' );
	$GLOBALS['T_UPDATE_ERROR'] = null;
	$ok(
		count( ProfileSync::sync( 11 ) ) === 5,
		'sync() resets busy flag after WP_Error so a subsequent sync succeeds'
	);

	// Re-entrancy guard: profile_update hook re-entering sync() returns [] without recursing.
	$add_user( 12, [ 'user_nicename' => 'euler', 'display_name' => '' ], [ 'aq_full_name' => 'Leonhard Euler' ] );
	$reentry_result            = 'not-called';
	$GLOBALS['T_UPDATES']      = [];
	$GLOBALS['T_UPDATE_HOOK']  = static function ( $args ) use ( &$reentry_result ) {
		$reentry_result = ProfileSync::sync( $args['ID'] );
	};
	$outer_diff                = ProfileSync::sync( 12 );
	$GLOBALS['T_UPDATE_HOOK']  = null;
	$ok(
		$reentry_result === []
		&& count( $GLOBALS['T_UPDATES'] ) === 1
		&& count( $outer_diff ) === 5,
		'sync() returns [] on re-entry while busy and prevents recursive wp_update_user'
	);

	// on_meta() only syncs for aq_full_name.
	$add_user( 13, [ 'user_nicename' => 'gauss', 'display_name' => '' ], [ 'aq_full_name' => 'Carl Gauss' ] );
	$GLOBALS['T_UPDATES'] = [];
	ProfileSync::on_meta( 1, 13, 'unrelated_meta' );
	$ok( count( $GLOBALS['T_UPDATES'] ) === 0, 'on_meta() ignores meta keys other than aq_full_name' );
	ProfileSync::on_meta( 1, 13, 'aq_full_name' );
	$ok( count( $GLOBALS['T_UPDATES'] ) === 1, 'on_meta() triggers sync() for aq_full_name' );

	// ── 5. rest_preview(): limit clamp, bots_skipped, privacy, cursor, 429 ───
	$reset();
	$add_user( 1, [ 'user_login' => 'secret_login_1', 'user_email' => 'alice.one@example.org', 'user_nicename' => 'alice' ], [ 'aq_full_name' => 'Alice One' ] );
	$add_user( 2, [ 'user_nicename' => 'bot2' ], [ '_aq_is_bot' => '1', 'aq_full_name' => 'Bot Two' ] );
	$add_user( 3, [ 'user_nicename' => 'artabot' ], [ 'aq_full_name' => 'Arta Bot' ] );
	$add_user(
		4,
		[
			'user_nicename' => 'synced',
			'first_name'    => 'Sync',
			'last_name'     => 'Done',
			'nickname'      => 'Sync Done',
			'display_name'  => 'Sync Done',
			'user_url'      => 'https://artaquest.test/u/synced/',
		],
		[ 'aq_full_name' => 'Sync Done' ]
	);
	$add_user( 5, [ 'user_login' => 'secret_login_5', 'user_email' => 'bob.five@example.org', 'user_nicename' => 'bob' ], [ 'aq_full_name' => 'Bob Five' ] );

	$ok( ProfileSync::PAGE_MAX === 200 && ProfileSync::APPLY_MAX === 200, 'PAGE_MAX and APPLY_MAX are 200' );

	// Default limit (100) and limit=0 fallback to 100.
	$p_def = ProfileSync::rest_preview( [] );
	$ok( ( $GLOBALS['T_LAST_QUERY']['args'][1] ?? null ) === 100, 'rest_preview() defaults limit to 100' );
	$ok(
		$p_def['scanned'] === 5
		&& $p_def['bots_skipped'] === 2
		&& count( $p_def['items'] ) === 2
		&& $p_def['next'] === null
		&& count( $GLOBALS['T_UPDATES'] ) === 0,
		'rest_preview() scans 5, counts 2 bots_skipped, returns 2 dirty items, next=null on partial page, writes nothing'
	);

	// Privacy: items carry id/handle/changes only — no user_login or user_email.
	$item0 = $p_def['items'][0];
	$json0 = json_encode( $item0 );
	$ok(
		array_keys( $item0 ) === [ 'id', 'handle', 'changes' ]
		&& $item0['id'] === 1
		&& $item0['handle'] === 'alice'
		&& false === strpos( $json0, 'secret_login_1' )
		&& false === strpos( $json0, 'alice.one@example.org' ),
		'rest_preview() items contain only id/handle/changes and never leak user_login or user_email'
	);

	// Limit clamping: 0 -> 100, negative -> 1, >200 -> 200.
	ProfileSync::rest_preview( [ 'limit' => 0 ] );
	$ok( ( $GLOBALS['T_LAST_QUERY']['args'][1] ?? null ) === 100, 'rest_preview() treats limit=0 as default 100' );
	ProfileSync::rest_preview( [ 'limit' => -5 ] );
	$ok( ( $GLOBALS['T_LAST_QUERY']['args'][1] ?? null ) === 1, 'rest_preview() clamps negative limit to 1' );
	ProfileSync::rest_preview( [ 'limit' => 500 ] );
	$ok( ( $GLOBALS['T_LAST_QUERY']['args'][1] ?? null ) === 200, 'rest_preview() clamps limit >200 to 200' );

	// Keyset pagination: full page sets next to last scanned ID; second page ends with null.
	$page1 = ProfileSync::rest_preview( [ 'cursor' => 0, 'limit' => 3 ] );
	$ok(
		$page1['scanned'] === 3 && $page1['bots_skipped'] === 2 && count( $page1['items'] ) === 1 && $page1['next'] === 3,
		'rest_preview() returns next cursor equal to last scanned ID on a full page'
	);
	$page2 = ProfileSync::rest_preview( [ 'cursor' => $page1['next'], 'limit' => 3 ] );
	$ok(
		$page2['scanned'] === 2 && $page2['bots_skipped'] === 0 && count( $page2['items'] ) === 1 && $page2['items'][0]['id'] === 5 && $page2['next'] === null,
		'rest_preview() advances past cursor and returns next=null on final partial page'
	);

	// Throttled -> 429 rate_limited.
	$GLOBALS['T_THROTTLED']['profile_sync_preview'] = true;
	$p_429 = ProfileSync::rest_preview( [] );
	$ok(
		( $p_429['status'] ?? null ) === 429 && ( $p_429['code'] ?? null ) === 'rate_limited',
		'rest_preview() returns 429 rate_limited when throttled'
	);

	// ── 6. rest_apply(): confirm, throttle, ids parsing/dedup, limits, counts, idempotence ─
	$reset();
	$add_user( 1, [ 'user_nicename' => 'u1', 'display_name' => '' ], [ 'aq_full_name' => 'One User' ] );
	$add_user( 2, [ 'user_nicename' => 'u2', 'display_name' => 'Custom Two', 'user_url' => 'https://artaquest.test/u/u2/' ], [ 'aq_full_name' => 'Two User' ] );
	$add_user(
		3,
		[
			'user_nicename' => 'u3',
			'first_name'    => 'Three',
			'last_name'     => 'User',
			'nickname'      => 'Three User',
			'display_name'  => 'Three User',
			'user_url'      => 'https://artaquest.test/u/u3/',
		],
		[ 'aq_full_name' => 'Three User' ]
	);
	$add_user( 4, [ 'user_nicename' => 'artabot' ], [ 'aq_full_name' => 'Arta' ] );

	// Confirm required.
	$e_conf1 = ProfileSync::rest_apply( [ 'ids' => [ 1 ] ] );
	$e_conf2 = ProfileSync::rest_apply( [ 'ids' => [ 1 ], 'confirm' => 'false' ] );
	$ok(
		( $e_conf1['code'] ?? null ) === 'confirm_required' && ( $e_conf2['code'] ?? null ) === 'confirm_required',
		'rest_apply() requires confirm=true'
	);

	// Throttled -> 429.
	$GLOBALS['T_THROTTLED']['profile_sync_apply'] = true;
	$a_429 = ProfileSync::rest_apply( [ 'confirm' => true, 'ids' => [ 1 ] ] );
	$ok(
		( $a_429['status'] ?? null ) === 429 && ( $a_429['code'] ?? null ) === 'rate_limited',
		'rest_apply() returns 429 rate_limited when throttled'
	);
	$GLOBALS['T_THROTTLED']['profile_sync_apply'] = false;

	// no_ids error (empty, non-numeric/zero only).
	$e_noids1 = ProfileSync::rest_apply( [ 'confirm' => true, 'ids' => [] ] );
	$e_noids2 = ProfileSync::rest_apply( [ 'confirm' => true, 'ids' => [ 0, '0', 'abc' ] ] );
	$ok(
		( $e_noids1['code'] ?? null ) === 'no_ids' && ( $e_noids2['code'] ?? null ) === 'no_ids',
		'rest_apply() returns no_ids when no positive integer IDs remain'
	);

	// too_many error (>200 unique IDs).
	$e_many = ProfileSync::rest_apply( [ 'confirm' => true, 'ids' => range( 1, 201 ) ] );
	$ok( ( $e_many['code'] ?? null ) === 'too_many', 'rest_apply() rejects >200 unique IDs with too_many' );

	// Exactly 200 unique IDs after deduplicating >200 raw entries is allowed.
	$dup_200 = array_merge( range( 1001, 1200 ), [ 1001, 1002, 1003, 0 ] );
	$res_200 = ProfileSync::rest_apply( [ 'confirm' => true, 'ids' => $dup_200 ] );
	$ok(
		( $res_200['ok'] ?? false ) === true && ( $res_200['skipped'] ?? null ) === 200,
		'rest_apply() deduplicates before enforcing APPLY_MAX=200'
	);

	// Mixed batch via JSON string with duplicates, string ints, and zero:
	// id 1: 5 fields updated; id 2: 3 fields updated (first/last/nickname); id 3: unchanged; id 4 (bot) & 999 (missing): skipped.
	$res1 = ProfileSync::rest_apply( [ 'confirm' => 'true', 'ids' => '[1, "1", "2", 0, 3, 4, 999, 2]' ] );
	$ok(
		$res1 === [
			'ok'        => true,
			'updated'   => 2,
			'unchanged' => 1,
			'skipped'   => 2,
			'fields'    => 8,
		],
		'rest_apply() deduplicates/int-casts JSON ids and returns exact updated/unchanged/skipped/fields counts'
	);

	// Second call is idempotent: 0 updated, 0 fields, previously updated users now unchanged.
	$res2 = ProfileSync::rest_apply( [ 'confirm' => true, 'ids' => [ 1, 2, 3, 4, 999 ] ] );
	$ok(
		$res2 === [
			'ok'        => true,
			'updated'   => 0,
			'unchanged' => 3,
			'skipped'   => 2,
			'fields'    => 0,
		],
		'rest_apply() is idempotent: second call reports 0 updated and 0 fields'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
