<?php
/**
 * Standalone unit tests for AQ\Awards:
 *   catalog invariants, metrics(0) short-circuit, DB/service metric aggregation,
 *   streak and active_days runs, early_member / member_year boundaries,
 *   archived + live podium placements and grand_slam_courses, triple_crown,
 *   evaluate() threshold semantics, and list() REST resolution / 404s.
 *
 * No WordPress, no database, no network: stubs only the small WP helpers and
 * AQ\{Data, Economy, Learn, Rest, Season} over in-memory arrays.
 *
 *   php wp-content/plugins/aquest/tools/test-awards.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	date_default_timezone_set( 'UTC' );

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}

	$GLOBALS['T_USERS_BY_ID']   = [];
	$GLOBALS['T_USERS_BY_SLUG'] = [];
	$GLOBALS['T_REST_UID']      = 0;
	$GLOBALS['T_NOW']           = 1800000000;
	$GLOBALS['T_SEASON']        = [ 'start' => 1798000000, 'end' => 1800551443 ];
	$GLOBALS['T_QUERIES']       = [];
	$GLOBALS['T_PODIUM_CALLS']  = [];

	$GLOBALS['T_POINTS']             = 0;
	$GLOBALS['T_TRACKS']             = [];
	$GLOBALS['T_COINS']              = 0;
	$GLOBALS['T_CERTS']              = 0;
	$GLOBALS['T_SC']                 = [];
	$GLOBALS['T_SCR']                = [];
	$GLOBALS['T_TH']                 = [];
	$GLOBALS['T_TK']                 = [];
	$GLOBALS['T_BF']                 = 0;
	$GLOBALS['T_DAYS']               = [];
	$GLOBALS['T_ENROLLED']           = 0;
	$GLOBALS['T_CHANNELS_CERTIFIED'] = 0;
	$GLOBALS['T_COURSES_VOTED']      = 0;
	$GLOBALS['T_REVIEWS']            = 0;
	$GLOBALS['T_BIG_COURSE_CERTS']   = 0;
	$GLOBALS['T_LONG_COURSE_CERTS']  = 0;
	$GLOBALS['T_UPVOTES_CAST']       = 0;
	$GLOBALS['T_FOLLOWERS']          = 0;
	$GLOBALS['T_SEASONS_PLACED']     = 0;
	$GLOBALS['T_ARCHIVED_PLACES']    = [];
	$GLOBALS['T_LIVE_COURSES']       = [];
	$GLOBALS['T_PODIUMS']            = [];

	function get_userdata( $uid ) {
		$uid = (int) $uid;
		return $GLOBALS['T_USERS_BY_ID'][ $uid ] ?? false;
	}

	function get_user_by( $field, $value ) {
		if ( 'slug' === $field ) {
			return $GLOBALS['T_USERS_BY_SLUG'][ (string) $value ] ?? false;
		}
		return false;
	}

	function sanitize_title( $title ) {
		$title = strtolower( trim( (string) $title ) );
		$title = preg_replace( '/[^a-z0-9_-]+/', '-', $title );
		return trim( (string) $title, '-' );
	}
}

namespace AQ {
	final class Economy {
		const REWARD_MIN_ENROL = 20;

		public static function points_balance( $uid ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'Economy::points_balance', 'uid' => (int) $uid ];
			return (int) $GLOBALS['T_POINTS'];
		}

		public static function points_by_track( $uid ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'Economy::points_by_track', 'uid' => (int) $uid ];
			return (array) $GLOBALS['T_TRACKS'];
		}

		public static function coin_balance( $uid ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'Economy::coin_balance', 'uid' => (int) $uid ];
			return (int) $GLOBALS['T_COINS'];
		}

		public static function podium( $course_id, $limit = 0, $start = 0, $end = 0 ) {
			$GLOBALS['T_PODIUM_CALLS'][] = [
				'course_id' => (int) $course_id,
				'limit'     => (int) $limit,
				'start'     => (int) $start,
				'end'       => (int) $end,
			];
			return (array) ( $GLOBALS['T_PODIUMS'][ (int) $course_id ] ?? [] );
		}
	}

	final class Learn {
		const PASS_PCT = 100;

		public static function completed_count( $uid ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'Learn::completed_count', 'uid' => (int) $uid ];
			return (int) $GLOBALS['T_CERTS'];
		}
	}

	final class Season {
		public static function current() {
			return $GLOBALS['T_SEASON'];
		}
	}

	final class Data {
		public static function t( $name ) {
			return (string) $name;
		}

		public static function now() {
			return (int) $GLOBALS['T_NOW'];
		}

		public static function one( $sql, $params = [] ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'Data::one', 'sql' => $sql, 'params' => $params ];
			if ( false !== strpos( $sql, 'FROM aq_comments' ) ) {
				return false !== strpos( $sql, 'parent_id > 0' ) ? $GLOBALS['T_SCR'] : $GLOBALS['T_SC'];
			}
			if ( false !== strpos( $sql, 'FROM aq_threads' ) ) {
				return $GLOBALS['T_TH'];
			}
			if ( false !== strpos( $sql, 'FROM aq_tickets' ) ) {
				return $GLOBALS['T_TK'];
			}
			return null;
		}

		public static function col( $sql, $params = [] ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'Data::col', 'sql' => $sql, 'params' => $params ];
			if ( false !== strpos( $sql, 'FROM aq_bug_findings' ) ) {
				return $GLOBALS['T_BF'];
			}
			if ( false !== strpos( $sql, 'FROM aq_enroll' ) ) {
				if ( false !== strpos( $sql, 'c.channel' ) ) {
					return $GLOBALS['T_CHANNELS_CERTIFIED'];
				}
				if ( false !== strpos( $sql, 'c.enroll_count' ) ) {
					return $GLOBALS['T_BIG_COURSE_CERTS'];
				}
				if ( false !== strpos( $sql, 'c.lesson_count' ) ) {
					return $GLOBALS['T_LONG_COURSE_CERTS'];
				}
				return $GLOBALS['T_ENROLLED'];
			}
			if ( false !== strpos( $sql, 'FROM aq_votes' ) ) {
				return false !== strpos( $sql, 'DISTINCT course_id' )
					? $GLOBALS['T_COURSES_VOTED']
					: $GLOBALS['T_UPVOTES_CAST'];
			}
			if ( false !== strpos( $sql, 'FROM aq_reviews' ) ) {
				return $GLOBALS['T_REVIEWS'];
			}
			if ( false !== strpos( $sql, 'FROM aq_follows' ) ) {
				return $GLOBALS['T_FOLLOWERS'];
			}
			if ( false !== strpos( $sql, 'FROM aq_season_results' ) ) {
				return $GLOBALS['T_SEASONS_PLACED'];
			}
			return 0;
		}

		public static function all( $sql, $params = [] ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'Data::all', 'sql' => $sql, 'params' => $params ];
			if ( false !== strpos( $sql, 'FROM aq_points_ledger' ) ) {
				return array_map( static fn( $d ) => [ 'd' => $d ], $GLOBALS['T_DAYS'] );
			}
			if ( false !== strpos( $sql, 'FROM aq_season_results' ) ) {
				return $GLOBALS['T_ARCHIVED_PLACES'];
			}
			if ( false !== strpos( $sql, 'FROM aq_comments' ) ) {
				return array_map( static fn( $cid ) => [ 'course_id' => $cid ], $GLOBALS['T_LIVE_COURSES'] );
			}
			return [];
		}
	}

	final class Rest {
		public static function p( $req, $key, $default = '' ) {
			return ( is_array( $req ) && array_key_exists( $key, $req ) ) ? $req[ $key ] : $default;
		}

		public static function uid() {
			return (int) $GLOBALS['T_REST_UID'];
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
	require_once dirname( __DIR__ ) . '/src/Awards.php';

	use AQ\Awards;
	use AQ\Economy;
	use AQ\Learn;

	$passes = 0;
	$fails  = 0;
	$ok     = static function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$reset = static function () {
		$GLOBALS['T_USERS_BY_ID']        = [];
		$GLOBALS['T_USERS_BY_SLUG']      = [];
		$GLOBALS['T_REST_UID']           = 0;
		$GLOBALS['T_NOW']                = 1800000000;
		$GLOBALS['T_SEASON']             = [ 'start' => 1798000000, 'end' => 1800551443 ];
		$GLOBALS['T_QUERIES']            = [];
		$GLOBALS['T_PODIUM_CALLS']       = [];
		$GLOBALS['T_POINTS']             = 0;
		$GLOBALS['T_TRACKS']             = [];
		$GLOBALS['T_COINS']              = 0;
		$GLOBALS['T_CERTS']              = 0;
		$GLOBALS['T_SC']                 = [];
		$GLOBALS['T_SCR']                = [];
		$GLOBALS['T_TH']                 = [];
		$GLOBALS['T_TK']                 = [];
		$GLOBALS['T_BF']                 = 0;
		$GLOBALS['T_DAYS']               = [];
		$GLOBALS['T_ENROLLED']           = 0;
		$GLOBALS['T_CHANNELS_CERTIFIED'] = 0;
		$GLOBALS['T_COURSES_VOTED']      = 0;
		$GLOBALS['T_REVIEWS']            = 0;
		$GLOBALS['T_BIG_COURSE_CERTS']   = 0;
		$GLOBALS['T_LONG_COURSE_CERTS']  = 0;
		$GLOBALS['T_UPVOTES_CAST']       = 0;
		$GLOBALS['T_FOLLOWERS']          = 0;
		$GLOBALS['T_SEASONS_PLACED']     = 0;
		$GLOBALS['T_ARCHIVED_PLACES']    = [];
		$GLOBALS['T_LIVE_COURSES']       = [];
		$GLOBALS['T_PODIUMS']            = [];
	};

	$add_user = static function ( $id, $slug, $name, $registered ) {
		$u = (object) [
			'ID'              => (int) $id,
			'user_nicename'   => (string) $slug,
			'display_name'    => (string) $name,
			'user_registered' => (string) $registered,
		];
		$GLOBALS['T_USERS_BY_ID'][ (int) $id ]       = $u;
		$GLOBALS['T_USERS_BY_SLUG'][ (string) $slug ] = $u;
		return $u;
	};

	// ── 1. Catalog structural invariants ─────────────────────────────────────
	$reset();
	$catalog     = Awards::catalog();
	$zero        = Awards::metrics( 0 );
	$valid_tiers = [ Awards::TIER_BRONZE, Awards::TIER_SILVER, Awards::TIER_GOLD ];
	$valid_grps  = [ 'learning', 'discussion', 'competition', 'community', 'economy', 'service', 'standing' ];

	$ok( count( $catalog ) >= 60, 'catalog has at least 60 badges' );
	$ok( 0 === count( $GLOBALS['T_QUERIES'] ), 'metrics(0) issues zero DB/service calls' );
	$ok( 36 === count( $zero ), 'metrics(0) defines all 36 metric keys' );
	$ok( array_sum( $zero ) === 0, 'metrics(0) values are all zero' );

	$seen_keys    = [];
	$used_metrics = [];
	$all_shape_ok = true;
	$all_tier_ok  = true;
	$all_grp_ok   = true;
	$all_need_ok  = true;
	$all_text_ok  = true;
	$all_met_ok   = true;

	foreach ( $catalog as $row ) {
		if ( ! is_array( $row ) || 8 !== count( $row ) ) {
			$all_shape_ok = false;
			continue;
		}
		[ $key, $group, $tier, $icon, $label, $desc, $metric, $need ] = $row;
		$seen_keys[] = $key;
		if ( ! in_array( $tier, $valid_tiers, true ) ) {
			$all_tier_ok = false;
		}
		if ( ! in_array( $group, $valid_grps, true ) ) {
			$all_grp_ok = false;
		}
		if ( ! is_int( $need ) || $need < 1 ) {
			$all_need_ok = false;
		}
		if ( '' === trim( (string) $key ) || '' === trim( (string) $icon ) || '' === trim( (string) $label ) || '' === trim( (string) $desc ) ) {
			$all_text_ok = false;
		}
		if ( ! array_key_exists( $metric, $zero ) ) {
			$all_met_ok = false;
		}
		$used_metrics[ $metric ] = true;
	}

	$ok( $all_shape_ok, 'every catalog entry is an 8-tuple' );
	$ok( count( $seen_keys ) === count( array_unique( $seen_keys ) ), 'all catalog badge keys are unique' );
	$ok( $all_tier_ok, 'every catalog tier is bronze, silver, or gold' );
	$ok( $all_grp_ok, 'every catalog group is in the 7 known groups' );
	$ok( $all_need_ok, 'every catalog need is a positive integer' );
	$ok( $all_text_ok, 'every catalog key, icon, label, and desc is non-empty' );
	$ok( $all_met_ok, 'every catalog metric exists in metrics(0)' );

	$orphaned = array_diff( array_keys( $zero ), array_keys( $used_metrics ) );
	$ok( empty( $orphaned ), 'no orphaned metrics in metrics(0) unused by catalog' );

	// Zero-like uid inputs short-circuit cleanly.
	$GLOBALS['T_QUERIES'] = [];
	$m_str_zero           = Awards::metrics( '0' );
	$ok( $m_str_zero === $zero && 0 === count( $GLOBALS['T_QUERIES'] ), 'metrics("0") short-circuits without queries' );

	// ── 2. Direct aggregates, tracks_active, findings vs contributions ───────
	$reset();
	$add_user( 42, 'ada', 'Ada Lovelace', '2026-07-01 12:00:00' );
	$GLOBALS['T_POINTS']             = 12345;
	$GLOBALS['T_TRACKS']             = [ 'learn' => 500, 'donate' => 25, 'volunteer' => 10, 'outreach' => 0 ];
	$GLOBALS['T_COINS']              = 105;
	$GLOBALS['T_CERTS']              = 3;
	$GLOBALS['T_SC']                 = [ 'c' => 14, 'ce' => 4, 'mx' => 12, 'sm' => 110 ];
	$GLOBALS['T_SCR']                = [ 'c' => 11, 'sm' => 30 ];
	$GLOBALS['T_TH']                 = [ 'n' => 12, 'mx' => 15, 'nl' => 2, 'nt' => 3 ];
	$GLOBALS['T_TK']                 = [ 'c' => 7, 'b' => 2 ];
	$GLOBALS['T_BF']                 = 1;
	$GLOBALS['T_ENROLLED']           = 6;
	$GLOBALS['T_CHANNELS_CERTIFIED'] = 3;
	$GLOBALS['T_COURSES_VOTED']      = 4;
	$GLOBALS['T_REVIEWS']            = 5;
	$GLOBALS['T_BIG_COURSE_CERTS']   = 2;
	$GLOBALS['T_LONG_COURSE_CERTS']  = 1;
	$GLOBALS['T_UPVOTES_CAST']       = 27;
	$GLOBALS['T_FOLLOWERS']          = 18;
	$GLOBALS['T_SEASONS_PLACED']     = 3;
	$GLOBALS['T_DAYS']               = [ 100, 101, 102 ];

	$m = Awards::metrics( 42 );
	$ok( 6 === $m['enrolled'], 'enrolled metric read' );
	$ok( 3 === $m['certificates'], 'certificates metric read' );
	$ok( 14 === $m['comments'], 'comments metric read from aq_comments' );
	$ok( 4 === $m['courses_engaged'], 'courses_engaged read from aq_comments' );
	$ok( 12 === $m['best_comment_votes'], 'best_comment_votes read from aq_comments' );
	$ok( 110 === $m['upvotes_received'], 'upvotes_received read from aq_comments' );
	$ok( 11 === $m['replies'], 'replies read from threaded aq_comments' );
	$ok( 30 === $m['reply_upvotes'], 'reply_upvotes read from threaded aq_comments' );
	$ok( 3 === $m['channels_certified'], 'channels_certified metric read' );
	$ok( 4 === $m['courses_voted'], 'courses_voted metric read' );
	$ok( 5 === $m['reviews'], 'reviews metric read' );
	$ok( 2 === $m['big_course_certs'], 'big_course_certs metric read' );
	$ok( 1 === $m['long_course_certs'], 'long_course_certs metric read' );
	$ok( 27 === $m['upvotes_cast'], 'upvotes_cast metric read' );
	$ok( 12 === $m['threads'], 'threads read from aq_threads' );
	$ok( 15 === $m['top_thread_score'], 'top_thread_score read from aq_threads' );
	$ok( 2 === $m['langs'], 'langs read from aq_threads' );
	$ok( 3 === $m['topics_active'], 'topics_active read from aq_threads' );
	$ok( 18 === $m['followers'], 'followers metric read' );
	$ok( 3 === $m['seasons_placed'], 'seasons_placed metric read' );
	$ok( 105 === $m['coins'], 'coins metric read from Economy' );
	$ok( 12345 === $m['points'], 'points metric read from Economy' );
	$ok( 25 === $m['donate_points'], 'donate_points extracted from tracks' );
	$ok( 3 === $m['tracks_active'], 'tracks_active counts learn+donate+volunteer (>0)' );
	$ok( 3 === $m['findings'], 'findings sums bug tickets (2) + legacy bug_findings (1)' );
	$ok( 8 === $m['contributions'], 'contributions sums all tickets (7) + legacy bug_findings (1)' );

	// Verify big_course_certs query passed [ uid, Learn::PASS_PCT, Economy::REWARD_MIN_ENROL ].
	$big_q = null;
	foreach ( $GLOBALS['T_QUERIES'] as $q ) {
		if ( 'Data::col' === $q['fn'] && false !== strpos( $q['sql'], 'c.enroll_count' ) ) {
			$big_q = $q;
			break;
		}
	}
	$ok(
		null !== $big_q && $big_q['params'] === [ 42, Learn::PASS_PCT, Economy::REWARD_MIN_ENROL ],
		'big_course_certs passes [uid, Learn::PASS_PCT, Economy::REWARD_MIN_ENROL]'
	);

	// tracks_active also counts outreach when positive and ignores non-positive values.
	$GLOBALS['T_TRACKS'] = [ 'learn' => 1, 'donate' => 1, 'volunteer' => 1, 'outreach' => 5 ];
	$ok( 4 === Awards::metrics( 42 )['tracks_active'], 'tracks_active includes outreach when > 0' );
	$GLOBALS['T_TRACKS'] = [ 'learn' => 0, 'donate' => -3, 'volunteer' => 0, 'outreach' => 0 ];
	$ok( 0 === Awards::metrics( 42 )['tracks_active'], 'tracks_active is 0 when all tracks <= 0' );

	// ── 3. Streak & active_days calculation ──────────────────────────────────
	$reset();
	$GLOBALS['T_DAYS'] = [];
	$m                 = Awards::metrics( 7 );
	$ok( 0 === $m['active_days'] && 0 === $m['streak'], 'empty days -> active_days=0, streak=0' );

	$GLOBALS['T_DAYS'] = [ 500 ];
	$m                 = Awards::metrics( 7 );
	$ok( 1 === $m['active_days'] && 1 === $m['streak'], 'single day -> active_days=1, streak=1' );

	$GLOBALS['T_DAYS'] = [ 10, 12, 15, 20 ];
	$m                 = Awards::metrics( 7 );
	$ok( 4 === $m['active_days'] && 1 === $m['streak'], 'non-consecutive days -> active_days=4, streak=1' );

	$GLOBALS['T_DAYS'] = [ 10, 11, 12, 20, 21, 22, 23, 24, 30, 31 ];
	$m                 = Awards::metrics( 7 );
	$ok( 10 === $m['active_days'] && 5 === $m['streak'], 'middle island wins -> active_days=10, streak=5' );

	$GLOBALS['T_DAYS'] = [ 1, 5, 6, 7, 8 ];
	$m                 = Awards::metrics( 7 );
	$ok( 5 === $m['active_days'] && 4 === $m['streak'], 'trailing island wins -> active_days=5, streak=4' );

	// ── 4. Loyalty date boundaries (early_member & member_year) ──────────────
	$reset();
	$GLOBALS['T_NOW'] = strtotime( '2027-07-06 23:59:59' );

	$add_user( 10, 'on-cutoff', 'On Cutoff', Awards::EARLY_CUTOFF . ' 23:59:59' );
	$m = Awards::metrics( 10 );
	$ok( 1 === $m['early_member'], 'registered at exact EARLY_CUTOFF 23:59:59 -> early_member=1' );
	$ok( 1 === $m['member_year'], 'registered exactly 31536000s ago -> member_year=1' );

	$add_user( 11, 'after-cutoff', 'After Cutoff', '2026-07-07 00:00:00' );
	$m = Awards::metrics( 11 );
	$ok( 0 === $m['early_member'], 'registered 1s after EARLY_CUTOFF -> early_member=0' );
	$ok( 0 === $m['member_year'], 'registered 31535999s ago -> member_year=0' );

	$m_missing = Awards::metrics( 999 );
	$ok( 0 === $m_missing['early_member'] && 0 === $m_missing['member_year'], 'missing user -> early_member=0, member_year=0' );

	$add_user( 12, 'blank-reg', 'Blank Reg', '' );
	$m_blank = Awards::metrics( 12 );
	$ok( 0 === $m_blank['early_member'] && 0 === $m_blank['member_year'], 'empty user_registered -> early_member=0, member_year=0' );

	// ── 5. Placements (archived + live podium, zero-vote filter, grand slam) ─
	$reset();
	$GLOBALS['T_ARCHIVED_PLACES'] = [
		[ 'place' => 1, 'course_id' => 101 ],   // win, podium, top10, top100 (course 101)
		[ 'place' => 3, 'course_id' => 101 ],   // podium, top10, top100 (SAME course 101!)
		[ 'place' => 10, 'course_id' => 102 ],  // top10, top100
		[ 'place' => 100, 'course_id' => 103 ], // top100
		[ 'place' => 101, 'course_id' => 104 ], // outside top100
	];
	$GLOBALS['T_LIVE_COURSES'] = [ 201, 202, 203 ];
	$GLOBALS['T_PODIUMS']      = [
		// Course 201: user 55 is rank 2 with 4 votes -> counts as podium + distinct course.
		201 => [
			[ 'user_id' => 99, 'rank' => 1, 'votes' => 10 ],
			[ 'user_id' => 55, 'rank' => 2, 'votes' => 4 ],
		],
		// Course 202: user 55 is rank 1 with 0 votes -> MUST be ignored (0 votes != real placement).
		202 => [
			[ 'user_id' => 55, 'rank' => 1, 'votes' => 0 ],
		],
		// Course 203: user 55 is rank 3 with 1 vote -> counts as 3rd distinct podium course.
		203 => [
			[ 'user_id' => 55, 'rank' => 3, 'votes' => 1 ],
		],
	];

	$m = Awards::metrics( 55 );
	$ok( 1 === $m['wins'], 'wins counts rank 1 with votes > 0 (ignores 0-vote live rank 1)' );
	$ok( 4 === $m['podiums'], 'podiums counts archived (1,3) + live (2,3) = 4' );
	$ok( 5 === $m['top10'], 'top10 counts places <= 10 (1,3,10,2,3) = 5' );
	$ok( 6 === $m['top100'], 'top100 counts places <= 100 (excludes 101) = 6' );
	$ok( 3 === $m['grand_slam_courses'], 'grand_slam_courses deduplicates same course (101,201,203 = 3)' );
	$ok(
		3 === count( $GLOBALS['T_PODIUM_CALLS'] )
		&& $GLOBALS['T_PODIUM_CALLS'][0] === [
			'course_id' => 201,
			'limit'     => 0,
			'start'     => $GLOBALS['T_SEASON']['start'],
			'end'       => $GLOBALS['T_SEASON']['end'],
		],
		'live podium() called with (course_id, 0, season.start, season.end)'
	);

	// ── 6. Triple Crown capstone ─────────────────────────────────────────────
	$reset();
	$GLOBALS['T_CERTS']           = 1;
	$GLOBALS['T_ARCHIVED_PLACES'] = [ [ 'place' => 2, 'course_id' => 10 ] ];
	$GLOBALS['T_TH']              = [ 'n' => 0 ];
	$ok( 0 === Awards::metrics( 5 )['triple_crown'], 'triple_crown=0 when threads=0' );

	$GLOBALS['T_TH'] = [ 'n' => 1 ];
	$ok( 1 === Awards::metrics( 5 )['triple_crown'], 'triple_crown=1 when cert>=1, podium>=1, threads>=1' );

	$GLOBALS['T_CERTS'] = 0;
	$ok( 0 === Awards::metrics( 5 )['triple_crown'], 'triple_crown=0 when certificates=0' );

	$GLOBALS['T_CERTS']           = 1;
	$GLOBALS['T_ARCHIVED_PLACES'] = [ [ 'place' => 4, 'course_id' => 10 ] ];
	$ok( 0 === Awards::metrics( 5 )['triple_crown'], 'triple_crown=0 when best place is 4 (no podium)' );

	// ── 7. evaluate() shape & exact threshold boundaries ─────────────────────
	$reset();
	$GLOBALS['T_ENROLLED'] = 5;    // first_steps (1) earned, lifelong_learner (5) earned, veteran (10) not earned
	$GLOBALS['T_REVIEWS']  = 4;    // reviewer (5) not earned (need - 1)
	$GLOBALS['T_POINTS']   = 1000; // explorer (1000) earned, voyager (10000) not earned
	$eval                  = Awards::evaluate( 8 );
	$by_key                = [];
	foreach ( $eval as $item ) {
		$by_key[ $item['key'] ] = $item;
	}

	$ok( count( $eval ) === count( Awards::catalog() ), 'evaluate() returns one entry per catalog badge' );
	$ok(
		array_keys( $eval[0] ) === [ 'key', 'group', 'tier', 'icon', 'label', 'desc', 'earned', 'have', 'need' ],
		'evaluate() item has exact expected keys'
	);
	$ok( true === $by_key['first_steps']['earned'] && 5 === $by_key['first_steps']['have'] && 1 === $by_key['first_steps']['need'], 'have > need -> earned=true' );
	$ok( true === $by_key['lifelong_learner']['earned'] && 5 === $by_key['lifelong_learner']['have'] && 5 === $by_key['lifelong_learner']['need'], 'have === need -> earned=true' );
	$ok( false === $by_key['veteran']['earned'] && 5 === $by_key['veteran']['have'] && 10 === $by_key['veteran']['need'], 'have < need -> earned=false' );
	$ok( false === $by_key['reviewer']['earned'] && 4 === $by_key['reviewer']['have'] && 5 === $by_key['reviewer']['need'], 'have === need - 1 -> earned=false' );
	$ok( true === $by_key['explorer']['earned'] && false === $by_key['voyager']['earned'], 'points ladder boundary at 1000' );

	// ── 8. list() REST handler: slug, fallback to Rest::uid(), 404s ──────────
	$reset();
	$add_user( 77, 'grace-hopper', 'Grace Hopper', '2026-06-01 00:00:00' );
	$GLOBALS['T_ENROLLED'] = 1;
	$GLOBALS['T_COINS']    = 1;

	$res_slug = Awards::list( [ 'slug' => '  Grace-Hopper!! ' ] );
	$ok(
		is_array( $res_slug )
		&& empty( $res_slug['error'] )
		&& 'grace-hopper' === $res_slug['slug']
		&& 'Grace Hopper' === $res_slug['name']
		&& count( Awards::catalog() ) === $res_slug['total'],
		'list() resolves sanitized slug and returns profile envelope'
	);
	$counted_earned = count( array_filter( $res_slug['awards'], static fn( $a ) => ! empty( $a['earned'] ) ) );
	$ok( $res_slug['earned'] === $counted_earned && $counted_earned >= 3, 'list() earned count matches earned awards (first_steps, coin_holder, early_adopter)' );

	// Without slug, falls back to signed-in Rest::uid().
	$GLOBALS['T_REST_UID'] = 77;
	$res_me                = Awards::list( [] );
	$ok(
		is_array( $res_me ) && empty( $res_me['error'] ) && 'grace-hopper' === $res_me['slug'],
		'list() without slug resolves signed-in Rest::uid()'
	);

	// Unknown slug -> 404 even when signed in.
	$res_unknown = Awards::list( [ 'slug' => 'nobody-here' ] );
	$ok(
		! empty( $res_unknown['error'] ) && 'not_found' === $res_unknown['code'] && 404 === $res_unknown['status'],
		'list() returns 404 not_found for unknown slug'
	);

	// No slug and anonymous (Rest::uid() === 0) -> 404.
	$GLOBALS['T_REST_UID'] = 0;
	$res_anon              = Awards::list( [] );
	$ok(
		! empty( $res_anon['error'] ) && 'not_found' === $res_anon['code'] && 404 === $res_anon['status'],
		'list() returns 404 not_found when anonymous without slug'
	);

	echo "\nAwards tests: $passes passed, $fails failed\n";
	exit( $fails ? 1 : 0 );
}
