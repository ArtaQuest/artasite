<?php
/**
 * Standalone unit tests for AQ\Verify identity, blue-check, and default avatar helpers
 * (birthday fallback, full_name, nationality, claimed_country, valid_birthday,
 * has_identity, is_verified, is_granted, has_badge, badge_via, grant_badge,
 * birthday_numerology, numerology_avatar_url, avatar_url, filter_avatar).
 *
 *   php wp-content/plugins/aquest/tools/test-verify.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class Arta {
		public static $arta_uid = 0;
		public static function is_arta( $uid ) {
			return self::$arta_uid > 0 && (int) $uid === self::$arta_uid;
		}
		public static function avatar_url() {
			return 'https://example.test/wp-content/themes/artaquest-theme/assets/arta/arta-think.svg';
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_META']      = [];
	$GLOBALS['T_USERS']     = [];
	$GLOBALS['T_THEME_URI'] = 'https://example.test/wp-content/themes/artaquest-theme';

	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
	}

	function update_user_meta( $uid, $key, $val ) {
		$GLOBALS['T_META'][ (int) $uid ][ $key ] = $val;
		return true;
	}

	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['T_META'][ (int) $uid ][ $key ] );
		return true;
	}

	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
	}

	function get_stylesheet_directory_uri() {
		return $GLOBALS['T_THEME_URI'];
	}

	function get_avatar_url( $uid, $args = [] ) {
		$size = (int) ( $args['size'] ?? 96 );
		$def  = (string) ( $args['default'] ?? '' );
		return 'https://gravatar.example/avatar/' . (int) $uid . '?s=' . $size . '&d=' . $def;
	}

	require_once dirname( __DIR__ ) . '/src/Seasons.php';
	require_once dirname( __DIR__ ) . '/src/Verify.php';

	$passes = 0;
	$fails  = 0;
	$ok = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$make_user = function ( $uid, $display_name, $nicename = 'member' ) {
		$u                = new \stdClass();
		$u->ID            = (int) $uid;
		$u->display_name  = $display_name;
		$u->user_nicename = $nicename;
		return $u;
	};

	// ── 1. full_name() ────────────────────────────────────────────────────────
	$GLOBALS['T_META'][1] = [ 'aq_full_name' => '  Ada Lovelace  ' ];
	$GLOBALS['T_META'][2] = [ 'aq_full_name' => " \t\n " ];
	$GLOBALS['T_META'][3] = [];
	$ok( \AQ\Verify::full_name( 1 ) === 'Ada Lovelace', 'full_name() trims surrounding whitespace' );
	$ok( \AQ\Verify::full_name( 2 ) === '', 'full_name() returns empty string for whitespace-only value' );
	$ok( \AQ\Verify::full_name( 3 ) === '', 'full_name() returns empty string when unset' );

	// ── 2. birthday() fallback (aq_birthday -> _aq_birthday) ──────────────────
	$GLOBALS['T_META'][10] = [
		'aq_birthday'  => '1994-02-15',
		'_aq_birthday' => '1990-01-01',
	];
	$GLOBALS['T_META'][11] = [
		'aq_birthday'  => '',
		'_aq_birthday' => '1992-06-20',
	];
	$GLOBALS['T_META'][12] = [
		'_aq_birthday' => '1988-11-03',
	];
	$GLOBALS['T_META'][13] = [
		'aq_birthday'  => '',
		'_aq_birthday' => '',
	];
	$GLOBALS['T_META'][14] = [];

	$ok( \AQ\Verify::birthday( 10 ) === '1994-02-15', 'birthday() prefers aq_birthday when both keys exist' );
	$ok( \AQ\Verify::birthday( 11 ) === '1992-06-20', 'birthday() falls back to _aq_birthday when aq_birthday is empty' );
	$ok( \AQ\Verify::birthday( 12 ) === '1988-11-03', 'birthday() falls back to _aq_birthday when aq_birthday is unset' );
	$ok( \AQ\Verify::birthday( 13 ) === '', 'birthday() returns empty string when both keys are empty' );
	$ok( \AQ\Verify::birthday( 14 ) === '', 'birthday() returns empty string when neither key is set' );

	// ── 3. valid_birthday() via is_exact_birthday(), has_birthday(), age() ────
	$now_utc       = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	$cur_year      = (int) $now_utc->format( 'Y' );
	$future_bday   = ( $cur_year + 1 ) . '-01-01';
	$too_young     = $now_utc->modify( '-' . \AQ\Verify::MIN_AGE . ' years' )->modify( '+2 days' )->format( 'Y-m-d' );
	$just_old_ok   = $now_utc->modify( '-' . \AQ\Verify::MIN_AGE . ' years' )->modify( '-2 days' )->format( 'Y-m-d' );
	$too_old       = ( $cur_year - 125 ) . '-01-01';

	$ok( \AQ\Verify::is_exact_birthday( '1994-02-15' ) === true, 'is_exact_birthday() accepts valid adult YYYY-MM-DD' );
	$ok( \AQ\Verify::is_exact_birthday( '2000-02-29' ) === true, 'is_exact_birthday() accepts leap day 2000-02-29' );
	$ok( \AQ\Verify::is_exact_birthday( $just_old_ok ) === true, 'is_exact_birthday() accepts member just over MIN_AGE' );
	$ok( \AQ\Verify::is_exact_birthday( '2001-02-29' ) === false, 'is_exact_birthday() rejects non-leap-year Feb 29' );
	$ok( \AQ\Verify::is_exact_birthday( '2000-04-31' ) === false, 'is_exact_birthday() rejects invalid calendar day Apr 31' );
	$ok( \AQ\Verify::is_exact_birthday( '2000-13-01' ) === false, 'is_exact_birthday() rejects month 13' );
	$ok( \AQ\Verify::is_exact_birthday( '' ) === false, 'is_exact_birthday() rejects empty string' );
	$ok( \AQ\Verify::is_exact_birthday( '1994' ) === false, 'is_exact_birthday() rejects year-only string' );
	$ok( \AQ\Verify::is_exact_birthday( 'February 1994' ) === false, 'is_exact_birthday() rejects partial text date' );
	$ok( \AQ\Verify::is_exact_birthday( '1994/02/15' ) === false, 'is_exact_birthday() rejects slash-separated date' );
	$ok( \AQ\Verify::is_exact_birthday( $future_bday ) === false, 'is_exact_birthday() rejects future date' );
	$ok( \AQ\Verify::is_exact_birthday( $too_young ) === false, 'is_exact_birthday() rejects age below MIN_AGE' );
	$ok( \AQ\Verify::is_exact_birthday( $too_old ) === false, 'is_exact_birthday() rejects age above 120' );

	$ok( \AQ\Verify::has_birthday( 10 ) === true, 'has_birthday() is true for valid aq_birthday' );
	$ok( \AQ\Verify::has_birthday( 11 ) === true, 'has_birthday() is true for valid legacy _aq_birthday fallback' );
	$ok( \AQ\Verify::has_birthday( 14 ) === false, 'has_birthday() is false when unset' );
	$ok( \AQ\Verify::age( 10 ) >= 13, 'age() returns computed age for valid birthday' );
	$ok( \AQ\Verify::age( 14 ) === 0, 'age() returns 0 when no valid birthday is stored' );

	// ── 4. nationality(), valid_country(), claimed_country(), badge_country() ─
	$GLOBALS['T_META'][20] = [ 'aq_nationality' => '  tr  ' ];
	$GLOBALS['T_META'][21] = [ 'aq_nationality' => '  xx  ' ];
	$GLOBALS['T_META'][22] = [ 'aq_nationality' => 'usa' ];
	$GLOBALS['T_META'][23] = [ 'aq_nationality' => '   ' ];
	$GLOBALS['T_META'][24] = [];
	$GLOBALS['T_META'][25] = [ 'aq_nationality' => ' ir ', 'aq_verified' => 1700000000 ];
	$GLOBALS['T_META'][26] = [ 'aq_nationality' => ' ir ', \AQ\Verify::BADGE_META => 1700000000 ];

	$ok( \AQ\Verify::nationality( 20 ) === 'TR', 'nationality() upper-cases and trims valid code' );
	$ok( \AQ\Verify::nationality( 21 ) === 'XX', 'nationality() upper-cases and trims unvalidated value' );
	$ok( \AQ\Verify::nationality( 22 ) === 'USA', 'nationality() upper-cases 3-letter value without validating' );
	$ok( \AQ\Verify::nationality( 23 ) === '', 'nationality() returns empty string for whitespace' );
	$ok( \AQ\Verify::nationality( 24 ) === '', 'nationality() returns empty string when unset' );

	$ok( \AQ\Verify::valid_country( 'tr' ) === true, 'valid_country() accepts lowercase ISO 3166-1 alpha-2' );
	$ok( \AQ\Verify::valid_country( ' US ' ) === true, 'valid_country() trims and accepts uppercase alpha-2' );
	$ok( \AQ\Verify::valid_country( 'XX' ) === false, 'valid_country() refuses unassigned alpha-2 XX' );
	$ok( \AQ\Verify::valid_country( 'USA' ) === false, 'valid_country() refuses alpha-3 code' );
	$ok( \AQ\Verify::valid_country( '' ) === false, 'valid_country() refuses empty string' );

	$ok( \AQ\Verify::claimed_country( 20 ) === 'TR', 'claimed_country() returns validated ISO 3166-1 alpha-2 code' );
	$ok( \AQ\Verify::claimed_country( 21 ) === '', 'claimed_country() refuses non-ISO alpha-2 XX' );
	$ok( \AQ\Verify::claimed_country( 22 ) === '', 'claimed_country() refuses 3-letter USA' );
	$ok( \AQ\Verify::claimed_country( 23 ) === '', 'claimed_country() returns empty string for whitespace' );
	$ok( \AQ\Verify::claimed_country( 24 ) === '', 'claimed_country() returns empty string when unset' );

	$ok( \AQ\Verify::badge_country( 25 ) === 'IR', 'badge_country() returns claimed country when ID-verified' );
	$ok( \AQ\Verify::badge_country( 26 ) === '', 'badge_country() returns empty string when only operator-granted (not ID-verified)' );
	$ok( \AQ\Verify::badge_country( 20 ) === '', 'badge_country() returns empty string when unverified' );

	// ── 5. has_identity() ─────────────────────────────────────────────────────
	// 30: no birthday, has full_name + display_name -> false
	$GLOBALS['T_META'][30]  = [ 'aq_full_name' => 'Grace Hopper' ];
	$GLOBALS['T_USERS'][30] = $make_user( 30, 'Grace' );

	// 31: invalid birthday, has full_name + display_name -> false
	$GLOBALS['T_META'][31]  = [ 'aq_birthday' => '2001-02-29', 'aq_full_name' => 'Grace Hopper' ];
	$GLOBALS['T_USERS'][31] = $make_user( 31, 'Grace' );

	// 32: valid birthday + full_name (no userdata) -> true
	$GLOBALS['T_META'][32] = [ 'aq_birthday' => '1994-02-15', 'aq_full_name' => 'Ada Lovelace' ];

	// 33: valid legacy _aq_birthday + full_name -> true
	$GLOBALS['T_META'][33] = [ '_aq_birthday' => '1992-06-20', 'aq_full_name' => 'Emmy Noether' ];

	// 34: valid birthday + empty full_name + non-empty display_name -> true
	$GLOBALS['T_META'][34]  = [ 'aq_birthday' => '1994-02-15', 'aq_full_name' => '' ];
	$GLOBALS['T_USERS'][34] = $make_user( 34, 'Alan Turing' );

	// 35: valid birthday + empty full_name + empty display_name -> false
	$GLOBALS['T_META'][35]  = [ 'aq_birthday' => '1994-02-15', 'aq_full_name' => '' ];
	$GLOBALS['T_USERS'][35] = $make_user( 35, '   ' );

	// 36: valid birthday + whitespace full_name + missing userdata -> false
	$GLOBALS['T_META'][36] = [ 'aq_birthday' => '1994-02-15', 'aq_full_name' => '   ' ];

	$ok( \AQ\Verify::has_identity( 30 ) === false, 'has_identity() is false without a birthday' );
	$ok( \AQ\Verify::has_identity( 31 ) === false, 'has_identity() is false with an invalid birthday' );
	$ok( \AQ\Verify::has_identity( 32 ) === true, 'has_identity() is true with valid birthday and full_name' );
	$ok( \AQ\Verify::has_identity( 33 ) === true, 'has_identity() is true with valid legacy _aq_birthday and full_name' );
	$ok( \AQ\Verify::has_identity( 34 ) === true, 'has_identity() is true with valid birthday and display_name only' );
	$ok( \AQ\Verify::has_identity( 35 ) === false, 'has_identity() is false when both full_name and display_name are empty' );
	$ok( \AQ\Verify::has_identity( 36 ) === false, 'has_identity() is false when full_name is blank and userdata is missing' );

	// ── 6. is_verified(), is_granted(), has_badge(), badge_via(), memo ────────
	// Even if meta is planted under uid 0 or negative, has_badge() refuses uid <= 0.
	$GLOBALS['T_META'][0]  = [ 'aq_verified' => 1700000000, \AQ\Verify::BADGE_META => 1700000000 ];
	$GLOBALS['T_META'][-5] = [ 'aq_verified' => 1700000000 ];

	$GLOBALS['T_META'][40] = [ 'aq_verified' => 1700000000 ];                      // earned only
	$GLOBALS['T_META'][41] = [ \AQ\Verify::BADGE_META => 1700000000 ];             // granted only
	$GLOBALS['T_META'][42] = [ 'aq_verified' => 1700000000, \AQ\Verify::BADGE_META => 1700000001 ]; // both
	$GLOBALS['T_META'][43] = [];                                                    // neither
	$GLOBALS['T_META'][44] = [ 'aq_verified' => 0, \AQ\Verify::BADGE_META => 0 ];  // zero timestamps

	$ok( \AQ\Verify::has_badge( 0 ) === false, 'has_badge(0) is false even with verified meta' );
	$ok( \AQ\Verify::has_badge( -5 ) === false, 'has_badge(-5) is false for negative uid' );

	$ok( \AQ\Verify::is_verified( 40 ) === true, 'is_verified() is true when aq_verified > 0' );
	$ok( \AQ\Verify::is_granted( 40 ) === false, 'is_granted() is false when only aq_verified is set' );
	$ok( \AQ\Verify::has_badge( 40 ) === true, 'has_badge() is true when earned (aq_verified)' );
	$ok( \AQ\Verify::badge_via( 40 ) === 'id', 'badge_via() returns id when earned' );

	$ok( \AQ\Verify::is_verified( 41 ) === false, 'is_verified() is false when only aq_badge_granted is set' );
	$ok( \AQ\Verify::is_granted( 41 ) === true, 'is_granted() is true when aq_badge_granted > 0' );
	$ok( \AQ\Verify::has_badge( 41 ) === true, 'has_badge() is true when operator-granted (aq_badge_granted)' );
	$ok( \AQ\Verify::badge_via( 41 ) === 'team', 'badge_via() returns team when granted only' );

	$ok( \AQ\Verify::has_badge( 42 ) === true, 'has_badge() is true when both earned and granted' );
	$ok( \AQ\Verify::badge_via( 42 ) === 'id', 'badge_via() prefers id when both earned and granted' );

	$ok( \AQ\Verify::is_verified( 43 ) === false, 'is_verified() is false when unset' );
	$ok( \AQ\Verify::is_granted( 43 ) === false, 'is_granted() is false when unset' );
	$ok( \AQ\Verify::has_badge( 43 ) === false, 'has_badge() is false when neither earned nor granted' );
	$ok( \AQ\Verify::badge_via( 43 ) === '', 'badge_via() returns empty string when neither' );
	$ok( \AQ\Verify::has_badge( 44 ) === false, 'has_badge() is false when timestamps are 0' );

	// Memoisation isolation: uid 40 (true) and uid 43 (false) are already memoised above.
	// Mutating underlying meta directly proves memo is used for uid 40, while uid 45 (fresh)
	// and uid 43 (false) are unaffected — no cross-uid leakage.
	$GLOBALS['T_META'][40] = [];
	$GLOBALS['T_META'][45] = [ \AQ\Verify::BADGE_META => 1700000000 ];
	$GLOBALS['T_META'][46] = [];
	$ok( \AQ\Verify::has_badge( 40 ) === true, 'has_badge() returns memoised true for uid 40 after raw meta mutation' );
	$ok( \AQ\Verify::has_badge( 43 ) === false, 'has_badge() memo for uid 40 does not leak into uid 43' );
	$ok( \AQ\Verify::has_badge( 45 ) === true, 'has_badge() resolves fresh uid 45 independently (true)' );
	$ok( \AQ\Verify::has_badge( 46 ) === false, 'has_badge() resolves fresh uid 46 independently (false)' );

	// ── 7. grant_badge() writes/deletes meta and invalidates memo ─────────────
	$GLOBALS['T_META'][50]  = [];
	$GLOBALS['T_USERS'][50] = $make_user( 50, 'Hypatia', 'hypatia' );
	$ok( \AQ\Verify::has_badge( 50 ) === false, 'uid 50 starts without badge (memoised false)' );
	$ok( \AQ\Verify::grant_badge( 50, true, 'test' ) === true, 'grant_badge(50, true) returns true' );
	$ok( \AQ\Verify::is_granted( 50 ) === true, 'grant_badge(50, true) writes aq_badge_granted' );
	$ok( \AQ\Verify::has_badge( 50 ) === true, 'grant_badge(50, true) invalidates memo so has_badge() turns true' );
	$ok( \AQ\Verify::grant_badge( 50, false, 'test' ) === false, 'grant_badge(50, false) returns false' );
	$ok( \AQ\Verify::is_granted( 50 ) === false, 'grant_badge(50, false) deletes aq_badge_granted' );
	$ok( \AQ\Verify::has_badge( 50 ) === false, 'grant_badge(50, false) invalidates memo so has_badge() turns false' );
	$ok( \AQ\Verify::grant_badge( 0, true ) === false, 'grant_badge(0, true) refuses uid 0' );
	$ok( \AQ\Verify::grant_badge( 9999, true ) === false, 'grant_badge() refuses unknown uid without userdata' );

	// ── 8. birthday_numerology() and numerology_avatar_url() (#319) ───────────
	$expected_by_day = [
		1  => 1,  2  => 2,  3  => 3,  4  => 4,  5  => 5,  6  => 6,  7  => 7,  8  => 8,  9  => 9,
		10 => 1,  11 => 2,  12 => 3,  13 => 4,  14 => 5,  15 => 6,  16 => 7,  17 => 8,  18 => 9,
		19 => 1,  20 => 2,  21 => 3,  22 => 4,  23 => 5,  24 => 6,  25 => 7,  26 => 8,  27 => 9,
		28 => 1,  29 => 2,  30 => 3,  31 => 4,
	];
	$all_days_ok = true;
	foreach ( $expected_by_day as $day => $exp ) {
		$bday = sprintf( '1996-03-%02d', $day );
		if ( \AQ\Verify::birthday_numerology( $bday ) !== $exp ) {
			$all_days_ok = false;
		}
	}
	$ok( $all_days_ok, 'birthday_numerology() reduces all days 1..31 deterministically to 1..9' );
	$ok( \AQ\Verify::birthday_numerology( '1996-03-24' ) === 6, 'birthday_numerology() maps day 24 -> 6' );
	$ok( \AQ\Verify::birthday_numerology( '1994-05-15' ) === 6, 'birthday_numerology() maps day 15 -> 6' );
	$ok( \AQ\Verify::birthday_numerology( '1994-01-09' ) === 9, 'birthday_numerology() maps day 9 -> 9' );
	$ok( \AQ\Verify::birthday_numerology( '1994-01-10' ) === 1, 'birthday_numerology() maps day 10 -> 1' );
	$ok( \AQ\Verify::birthday_numerology( '1994-01-19' ) === 1, 'birthday_numerology() maps day 19 -> 1' );
	$ok( \AQ\Verify::birthday_numerology( '1994-01-28' ) === 1, 'birthday_numerology() maps day 28 -> 1' );
	$ok( \AQ\Verify::birthday_numerology( '2000-02-29' ) === 2, 'birthday_numerology() maps leap day 29 -> 2' );
	$ok( \AQ\Verify::birthday_numerology( '1994-01-31' ) === 4, 'birthday_numerology() maps day 31 -> 4' );
	$ok( \AQ\Verify::birthday_numerology( '' ) === 0, 'birthday_numerology() returns 0 for empty string' );
	$ok( \AQ\Verify::birthday_numerology( null ) === 0, 'birthday_numerology() returns 0 for null' );
	$ok( \AQ\Verify::birthday_numerology( 'not-a-date' ) === 0, 'birthday_numerology() returns 0 for garbage string' );
	$ok( \AQ\Verify::birthday_numerology( '2001-02-29' ) === 0, 'birthday_numerology() returns 0 for non-leap Feb 29' );
	$ok( \AQ\Verify::birthday_numerology( '2000-04-31' ) === 0, 'birthday_numerology() returns 0 for Apr 31' );
	$ok( \AQ\Verify::birthday_numerology( '2000-13-24' ) === 0, 'birthday_numerology() returns 0 for month 13' );
	$ok( \AQ\Verify::birthday_numerology( '1996/03/24' ) === 0, 'birthday_numerology() returns 0 for slash-separated date' );

	$rev  = \AQ\Seasons::SIGIL_REV;
	$base = $GLOBALS['T_THEME_URI'] . '/app/seasons/';
	$ok( \AQ\Verify::numerology_avatar_url( 0 ) === '', 'numerology_avatar_url(0) returns empty string' );
	$ok( \AQ\Verify::numerology_avatar_url( -1 ) === '', 'numerology_avatar_url(-1) returns empty string' );
	$ok( \AQ\Verify::numerology_avatar_url( 10 ) === '', 'numerology_avatar_url(10) returns empty string' );

	$repo_root     = dirname( __DIR__, 4 );
	$svg_digits_ok = true;
	foreach ( range( 1, 9 ) as $num ) {
		$expected_url = $base . 's' . ( $num + 1 ) . '.svg?v=' . $rev;
		if ( \AQ\Verify::numerology_avatar_url( $num ) !== $expected_url ) {
			$svg_digits_ok = false;
		}
		$svg_path = $repo_root . '/artaquest-web/public/seasons/s' . ( $num + 1 ) . '.svg';
		$svg_body = is_readable( $svg_path ) ? (string) file_get_contents( $svg_path ) : '';
		if ( strpos( $svg_body, '>' . $num . '</text>' ) === false ) {
			$svg_digits_ok = false;
		}
	}
	$ok( $svg_digits_ok, 'numerology_avatar_url(1..9) maps to bundled SVG sigils displaying exact digits 1..9' );

	// ── 9. avatar_url() and filter_avatar() precedence and fallback (#319) ────
	// 60: born on 24th of March (season 8 -> s8.svg shows 7), must get numerology 6 -> s7.svg (shows 6).
	$GLOBALS['T_META'][60] = [ 'aq_birthday' => '1996-03-24', 'aq_season' => 8 ];
	$ok(
		\AQ\Verify::avatar_url( 60 ) === $base . 's7.svg?v=' . $rev,
		'avatar_url() uses birthday numerology 6 (s7.svg) for day 24 instead of season 8 (s8.svg)'
	);

	// 61: legacy _aq_birthday key only (day 24 -> 6 -> s7.svg).
	$GLOBALS['T_META'][61] = [ '_aq_birthday' => '1998-07-24' ];
	$ok(
		\AQ\Verify::avatar_url( 61 ) === $base . 's7.svg?v=' . $rev,
		'avatar_url() honours legacy _aq_birthday for numerology default'
	);

	// 62: uploaded avatar takes precedence over typology pick and birthday numerology.
	$GLOBALS['T_META'][62] = [
		'aq_avatar_url'   => 'https://example.test/uploads/member-62.jpg',
		'aq_typology_pic' => 'https://example.test/uploads/typology-62.png',
		'aq_birthday'     => '1996-03-24',
	];
	$ok(
		\AQ\Verify::avatar_url( 62 ) === 'https://example.test/uploads/member-62.jpg',
		'avatar_url() prefers uploaded aq_avatar_url over typology pick and birthday numerology'
	);

	// 63: explicit typology pick takes precedence over birthday numerology when no upload exists.
	$GLOBALS['T_META'][63] = [
		'aq_typology_pic' => 'https://example.test/uploads/typology-63.png',
		'aq_birthday'     => '1996-03-24',
	];
	$ok(
		\AQ\Verify::avatar_url( 63 ) === 'https://example.test/uploads/typology-63.png',
		'avatar_url() prefers explicit aq_typology_pic over birthday numerology'
	);

	// 64: Arta mascot takes precedence over uploaded avatar and birthday numerology.
	\AQ\Arta::$arta_uid    = 64;
	$GLOBALS['T_META'][64] = [
		'aq_avatar_url' => 'https://example.test/uploads/ignored.jpg',
		'aq_birthday'   => '1996-03-24',
	];
	$ok(
		\AQ\Verify::avatar_url( 64 ) === \AQ\Arta::avatar_url(),
		'avatar_url() keeps Arta mascot untouched'
	);
	\AQ\Arta::$arta_uid = 0;

	// 65: missing birthday with explicit season subscription falls back to season sigil.
	$GLOBALS['T_META'][65] = [ 'aq_season' => 4 ];
	$ok(
		\AQ\Verify::avatar_url( 65 ) === $base . 's4.svg?v=' . $rev,
		'avatar_url() falls back to season sigil when birthday is missing'
	);

	// 66: invalid birthday and no season falls back to gravatar d=404.
	$GLOBALS['T_META'][66] = [ 'aq_birthday' => '2001-02-29' ];
	$ok(
		\AQ\Verify::avatar_url( 66, 96 ) === 'https://gravatar.example/avatar/66?s=96&d=404',
		'avatar_url() falls back to gravatar d=404 when birthday is invalid and no season is set'
	);

	// filter_avatar() mirrors own_picture() and leaves args untouched when no own picture exists.
	$filtered_60 = \AQ\Verify::filter_avatar( [ 'url' => 'https://gravatar.example/orig' ], 60 );
	$filtered_66 = \AQ\Verify::filter_avatar( [ 'url' => 'https://gravatar.example/orig' ], 66 );
	$ok(
		$filtered_60['url'] === $base . 's7.svg?v=' . $rev,
		'filter_avatar() swaps in birthday-numerology avatar for day 24'
	);
	$ok(
		$filtered_66['url'] === 'https://gravatar.example/orig',
		'filter_avatar() leaves args url untouched when member has no own picture'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
