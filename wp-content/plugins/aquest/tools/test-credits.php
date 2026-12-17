<?php
/**
 * Standalone unit tests for AQ\Credits helpers
 * (constants, bucket, slice_words, bucket_words, country_name, countries, options,
 * cents_for, donor_name, clean_donor_name, part_code, band_range, age_band,
 * buckets_for_user, used_this_moon, match).
 *
 * No WordPress, no database, no network: stubs only the small WP helpers and
 * AQ collaborators over in-memory arrays.
 *
 *   php wp-content/plugins/aquest/tools/test-credits.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}
	if ( ! defined( 'AQ_DIR' ) ) {
		define( 'AQ_DIR', dirname( __DIR__ ) );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	$GLOBALS['T_META']              = [];
	$GLOBALS['T_SALT']              = 'test-auth-salt-credits-286';
	$GLOBALS['T_NOW']               = 1766000000;
	$GLOBALS['T_SELL']              = 0.25;
	$GLOBALS['T_COUNTERS']          = [];
	$GLOBALS['T_VIA_TOKEN']         = false;
	$GLOBALS['T_ENTRIES']           = [];
	$GLOBALS['T_GRANTS']            = [];
	$GLOBALS['T_GIFTS']             = [];
	$GLOBALS['T_LAST_GRANTS_SINCE'] = null;
	$GLOBALS['T_FEAR_VERDICT']      = null;
	$GLOBALS['T_FEAR_LIMIT']        = 70;

	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
	}

	function wp_salt( $scheme = 'auth' ) {
		return (string) $GLOBALS['T_SALT'] . ':' . (string) $scheme;
	}
}

namespace AQ {
	final class Economy {
		public static function coin_price() {
			return [ 'sell' => (float) $GLOBALS['T_SELL'] ];
		}
		public static function counter( $name ) {
			return (int) ( $GLOBALS['T_COUNTERS'][ (string) $name ] ?? 0 );
		}
	}

	final class Api {
		public static function via_token() {
			return (bool) $GLOBALS['T_VIA_TOKEN'];
		}
	}

	final class Fearometer {
		public static function score( $text ) {
			return $GLOBALS['T_FEAR_VERDICT'];
		}
		public static function limit() {
			return (int) $GLOBALS['T_FEAR_LIMIT'];
		}
	}

	final class Data {
		public static function now() {
			return (int) $GLOBALS['T_NOW'];
		}
		public static function t( $name ) {
			return 'wp_' . (string) $name;
		}
		public static function col( $sql, $args = [] ) {
			if ( false !== strpos( $sql, 'aq_nb_entries' ) ) {
				$chid    = (int) ( $args[0] ?? 0 );
				$uid     = (int) ( $args[1] ?? 0 );
				$creator = (int) ( $args[2] ?? 0 );
				$n       = 0;
				foreach ( $GLOBALS['T_ENTRIES'] as $e ) {
					if ( (int) $e['ch_id'] === $chid && (int) $e['user_id'] !== $uid && (int) $e['user_id'] !== $creator ) {
						$n++;
					}
				}
				return $n;
			}
			if ( false !== strpos( $sql, 'aq_credit_grants' ) ) {
				$uid   = (int) ( $args[0] ?? 0 );
				$since = (int) ( $args[1] ?? 0 );
				$GLOBALS['T_LAST_GRANTS_SINCE'] = $since;
				$n     = 0;
				foreach ( $GLOBALS['T_GRANTS'] as $r ) {
					if ( (int) $r['user_id'] === $uid && (int) $r['created'] >= $since ) {
						$n++;
					}
				}
				return $n;
			}
			return 0;
		}
		public static function all( $sql, $args = [] ) {
			if ( false !== strpos( $sql, 'aq_credit_gifts' ) ) {
				$fee     = (int) end( $args );
				$buckets = array_slice( $args, 0, -1 );
				$used    = [];
				foreach ( $GLOBALS['T_GRANTS'] as $r ) {
					$gid          = (int) ( $r['gift_id'] ?? 0 );
					$used[ $gid ] = ( $used[ $gid ] ?? 0 ) + 1;
				}
				$out = [];
				foreach ( $GLOBALS['T_GIFTS'] as $g ) {
					$gid = (int) $g['id'];
					if ( ! in_array( (string) $g['bucket'], $buckets, true ) ) {
						continue;
					}
					if ( (int) $g['fee_cap'] < $fee ) {
						continue;
					}
					if ( (int) ( $g['widened'] ?? 0 ) !== 0 ) {
						continue;
					}
					if ( ( $used[ $gid ] ?? 0 ) >= (int) $g['entries'] ) {
						continue;
					}
					$out[] = $g;
				}
				usort( $out, static fn( $a, $b ) => (int) $a['id'] - (int) $b['id'] );
				return array_slice( $out, 0, 60 );
			}
			return [];
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Verify.php';
	require_once dirname( __DIR__ ) . '/src/Credits.php';

	use AQ\Credits;
	use AQ\Verify;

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

	$call = function ( $method, ...$args ) {
		$m = new \ReflectionMethod( Credits::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invokeArgs( null, $args );
	};

	// ── 1. Rule constants ─────────────────────────────────────────────────────
	$ok( Credits::ANY === 'x', 'ANY constant is x' );
	$ok( Credits::FEE_CAP === 5, 'FEE_CAP constant is 5' );
	$ok( Credits::MIN_FIELD === 2, 'MIN_FIELD constant is 2' );
	$ok( Credits::MOON_CAP === 2, 'MOON_CAP constant is 2' );
	$ok( Credits::REACH_MIN === 5, 'REACH_MIN constant is 5' );
	$ok( Credits::SETTLE_DAYS === 30, 'SETTLE_DAYS constant is 30' );
	$ok( Credits::SYNODIC_S === 2551443, 'SYNODIC_S constant is 2551443' );
	// PHP coerces numeric string array keys to int, so cast back to string for strict comparison.
	$ok(
		array_map( 'strval', array_keys( Credits::BANDS ) ) === [ '13', '18', '25', '35', '50', '65' ],
		'BANDS keys cover under-18 through 65+'
	);
	$ok(
		Credits::SLICE_BANDS === [ '18', '25', '35', '50', '65' ] && ! in_array( '13', Credits::SLICE_BANDS, true ),
		'SLICE_BANDS excludes under-18 band 13'
	);

	// ── 2. bucket(), slice_words(), bucket_words() ────────────────────────────
	$ok( Credits::bucket( Credits::ANY, Credits::ANY ) === 'crd_x_x', 'bucket(x, x) -> crd_x_x' );
	$ok( Credits::bucket( '', '' ) === 'crd_x_x', 'bucket("", "") collapses both axes to ANY' );
	$ok( Credits::bucket( 'IR', '25' ) === 'crd_ir_25', 'bucket(IR, 25) lowercases country and keeps valid band' );
	$ok( Credits::bucket( ' tr ', '35' ) === 'crd_tr_35', 'bucket(" tr ", 35) strips non-letters and normalises' );
	$ok( Credits::bucket( 'U.S.', '18' ) === 'crd_us_18', 'bucket("U.S.", 18) strips punctuation before ISO validation' );
	$ok( Credits::bucket( 'ir', Credits::ANY ) === 'crd_ir_x', 'bucket(ir, x) restricts country only' );
	$ok( Credits::bucket( Credits::ANY, '50' ) === 'crd_x_50', 'bucket(x, 50) restricts age band only' );
	$ok( Credits::bucket( 'XX', '25' ) === 'crd_x_25', 'bucket(XX, 25) collapses invalid ISO-2 country to ANY' );
	$ok( Credits::bucket( 'ir', '13' ) === 'crd_ir_x', 'bucket(ir, 13) collapses under-18 band to ANY' );
	$ok( Credits::bucket( 'ir', '99' ) === 'crd_ir_x', 'bucket(ir, 99) collapses unknown band to ANY' );
	$ok( strlen( Credits::bucket( 'ir', '25' ) ) === 9, 'bucket() key length is at most 9 chars' );

	$ok( Credits::slice_words( Credits::ANY, Credits::ANY ) === 'any member of ArtaQuest', 'slice_words(x, x) -> any member of ArtaQuest' );
	$ok( Credits::slice_words( 'ir', '25' ) === 'members in Iran aged 25–34', 'slice_words(ir, 25) formats country and band' );
	$ok( Credits::slice_words( 'IR', '65' ) === 'members in Iran aged 65 and over', 'slice_words(IR, 65) lowercases band label' );
	$ok( Credits::slice_words( 'tr', Credits::ANY ) === 'members in Turkey', 'slice_words(tr, x) formats country only' );
	$ok( Credits::slice_words( Credits::ANY, '18' ) === 'members aged 18–24', 'slice_words(x, 18) formats band only' );
	$ok( Credits::slice_words( 'ir', '13' ) === 'members in Iran', 'slice_words(ir, 13) ignores under-18 band' );
	$ok( Credits::slice_words( 'XX', '99' ) === 'any member of ArtaQuest', 'slice_words(XX, 99) falls back to any member' );

	// Round-trip bucket() -> bucket_words()
	$ok(
		Credits::bucket_words( Credits::bucket( 'ir', '25' ) ) === 'members in Iran aged 25–34',
		'bucket_words(bucket(ir, 25)) round-trips to full slice description'
	);
	$ok(
		Credits::bucket_words( Credits::bucket( 'tr', Credits::ANY ) ) === 'members in Turkey',
		'bucket_words(bucket(tr, x)) round-trips country-only slice'
	);
	$ok(
		Credits::bucket_words( Credits::bucket( Credits::ANY, '35' ) ) === 'members aged 35–49',
		'bucket_words(bucket(x, 35)) round-trips band-only slice'
	);
	$ok(
		Credits::bucket_words( Credits::bucket( Credits::ANY, Credits::ANY ) ) === 'any member of ArtaQuest',
		'bucket_words(bucket(x, x)) round-trips unrestricted slice'
	);
	$ok(
		Credits::bucket_words( 'crd_ir_f_25' ) === 'members in Iran aged 25–34',
		'bucket_words() still decodes legacy 4-segment key and drops retired gender segment'
	);
	$ok(
		Credits::bucket_words( 'crd_x_m_x' ) === 'any member of ArtaQuest',
		'bucket_words() decodes legacy 4-segment unrestricted key'
	);
	$ok(
		Credits::bucket_words( '' ) === 'any member of ArtaQuest'
		&& Credits::bucket_words( 'crd_onlytwo' ) === 'any member of ArtaQuest'
		&& Credits::bucket_words( 'a_b_c_d_e' ) === 'any member of ArtaQuest',
		'bucket_words() falls back to any member on malformed keys'
	);

	// ── 3. country_name(), countries(), options() ─────────────────────────────
	$ok( Credits::country_name( 'ir' ) === 'Iran', 'country_name(ir) -> Iran' );
	$ok( Credits::country_name( 'IR' ) === 'Iran', 'country_name(IR) is case-insensitive' );
	$ok( Credits::country_name( 'tr' ) === 'Turkey', 'country_name(tr) -> Turkey' );
	$ok( Credits::country_name( 'us' ) === 'United States', 'country_name(us) -> United States' );
	$ok( Credits::country_name( 'zz' ) === 'ZZ', 'country_name() falls back to uppercase ISO for unknown code' );

	$countries = Credits::countries();
	$expected_country_count = count( explode( ' ', Verify::COUNTRIES ) );
	$ok(
		count( $countries ) === $expected_country_count
		&& isset( $countries[0]['iso'], $countries[0]['name'] ),
		'countries() lists every code in Verify::COUNTRIES with iso and name'
	);
	$opts = Credits::options();
	$ok(
		count( $opts['bands'] ) === 5
		&& $opts['fee_cap'] === Credits::FEE_CAP
		&& $opts['moon_cap'] === Credits::MOON_CAP
		&& $opts['reach_min'] === Credits::REACH_MIN
		&& $opts['symbol'] === '₳',
		'options() exposes SLICE_BANDS and rule constants'
	);

	// ── 4. cents_for() — below, at, and above FEE_CAP + rounding ──────────────
	$GLOBALS['T_SELL'] = 0.25;
	$ok( Credits::cents_for( 0 ) === 0, 'cents_for(0) returns 0' );
	$ok( Credits::cents_for( 2 ) === 50, 'cents_for(2) below FEE_CAP computes 2 * 0.25 * 100 = 50' );
	$ok( Credits::cents_for( Credits::FEE_CAP ) === 125, 'cents_for(FEE_CAP) computes 5 * 0.25 * 100 = 125' );
	$ok( Credits::cents_for( Credits::FEE_CAP + 5 ) === 250, 'cents_for(10) above FEE_CAP scales linearly without clamping' );

	$GLOBALS['T_SELL'] = 0.1234;
	$ok( Credits::cents_for( 3 ) === 37, 'cents_for() rounds fractional cents down (37.02 -> 37)' );
	$GLOBALS['T_SELL'] = 0.1255;
	$ok( Credits::cents_for( 3 ) === 38, 'cents_for() rounds fractional cents up (37.65 -> 38)' );

	// ── 5. donor_name() & clean_donor_name() ──────────────────────────────────
	$ok( Credits::donor_name( [ 'donor_name' => '  Ada  ' ] ) === 'Ada', 'donor_name() trims stored name' );
	$ok( Credits::donor_name( [ 'donor_name' => '   ' ] ) === '', 'donor_name() returns empty for whitespace' );
	$ok( Credits::donor_name( [] ) === '', 'donor_name() returns empty when key is absent' );

	$GLOBALS['T_FEAR_VERDICT'] = null;
	$ok( Credits::clean_donor_name( '' ) === '', 'clean_donor_name("") -> empty' );
	$ok( Credits::clean_donor_name( "  \t\n  " ) === '', 'clean_donor_name(whitespace) -> empty' );
	$ok( Credits::clean_donor_name( '---...12345!!!' ) === '', 'clean_donor_name(no letters) -> empty' );
	$ok( Credits::clean_donor_name( "  Ada   Lovelace \t " ) === 'Ada Lovelace', 'clean_donor_name() trims and collapses whitespace' );
	$ok( Credits::clean_donor_name( 'J. R. R. Tolkien' ) === 'J. R. R. Tolkien', 'clean_donor_name() preserves initials with dots' );
	$ok( Credits::clean_donor_name( "O\u{2019}Connor-Smith" ) === "O\u{2019}Connor-Smith", 'clean_donor_name() preserves curly apostrophe and hyphen' );
	$ok( Credits::clean_donor_name( 'spam.example' ) === 'spamexample', 'clean_donor_name() strips dots between letters (domain shape)' );
	$ok( Credits::clean_donor_name( '<b>Ada</b>' ) === 'bAdab', 'clean_donor_name() strips markup punctuation via character class' );
	$ok( Credits::clean_donor_name( '@handle_123' ) === 'handle', 'clean_donor_name() strips @, underscore, and digits' );
	$ok( Credits::clean_donor_name( 'https://evil.example/x' ) === 'httpsevilexamplex', 'clean_donor_name() strips URL punctuation and domain dots' );

	$long_ascii = str_repeat( 'A', 100 );
	$clean_ascii = Credits::clean_donor_name( $long_ascii );
	$ok( strlen( $clean_ascii ) === 80 && $clean_ascii === str_repeat( 'A', 80 ), 'clean_donor_name() truncates ASCII input to 80 bytes' );

	// 50 Persian characters (2 bytes each in UTF-8 = 100 bytes) -> 40 chars = 80 bytes.
	$long_fa  = str_repeat( 'آ', 50 );
	$clean_fa = Credits::clean_donor_name( $long_fa );
	$ok(
		strlen( $clean_fa ) === 80 && mb_strlen( $clean_fa, 'UTF-8' ) === 40 && mb_check_encoding( $clean_fa, 'UTF-8' ),
		'clean_donor_name() truncates 2-byte UTF-8 on character boundary at <= 80 bytes'
	);

	// 30 CJK characters (3 bytes each in UTF-8 = 90 bytes) -> 26 chars = 78 bytes.
	$long_cjk  = str_repeat( '漢', 30 );
	$clean_cjk = Credits::clean_donor_name( $long_cjk );
	$ok(
		strlen( $clean_cjk ) === 78 && mb_strlen( $clean_cjk, 'UTF-8' ) === 26 && mb_check_encoding( $clean_cjk, 'UTF-8' ),
		'clean_donor_name() truncates 3-byte UTF-8 on character boundary (78 bytes <= 80)'
	);

	// Fearometer verdict integration in clean_donor_name()
	$GLOBALS['T_FEAR_LIMIT']   = 70;
	$GLOBALS['T_FEAR_VERDICT'] = [ 'fear' => 69 ];
	$ok( Credits::clean_donor_name( 'Ada Lovelace' ) === 'Ada Lovelace', 'clean_donor_name() keeps name when Fearometer fear < limit' );
	$GLOBALS['T_FEAR_VERDICT'] = [ 'fear' => 70 ];
	$ok( Credits::clean_donor_name( 'Ada Lovelace' ) === '', 'clean_donor_name() blanks name when Fearometer fear >= limit' );
	$GLOBALS['T_FEAR_VERDICT'] = null;

	// ── 6. part_code() ────────────────────────────────────────────────────────
	$expected_code = strtoupper( substr( hash_hmac( 'sha256', 'part|42|7', wp_salt( 'auth' ) ), 0, 10 ) );
	$code_42_7     = Credits::part_code( 42, 7 );
	$ok( $code_42_7 === $expected_code, 'part_code(42, 7) matches HMAC-SHA256 prefix over wp_salt(auth)' );
	$ok( 1 === preg_match( '/^[0-9A-F]{10}$/', $code_42_7 ), 'part_code() is 10 uppercase hex chars' );
	$ok( Credits::part_code( 42, 8 ) !== $code_42_7, 'part_code() changes when challenge id changes' );
	$ok( Credits::part_code( 43, 7 ) !== $code_42_7, 'part_code() changes when user id changes' );
	$GLOBALS['T_SALT'] = 'different-salt';
	$ok( Credits::part_code( 42, 7 ) !== $code_42_7, 'part_code() changes when auth salt changes' );
	$GLOBALS['T_SALT'] = 'test-auth-salt-credits-286';

	// ── 7. band_range() (via reflection) for every key in BANDS ───────────────
	$ok( $call( 'band_range', '13' ) === null, 'band_range(13) returns null (under-18 band is never a donor slice)' );
	$ok( $call( 'band_range', Credits::ANY ) === null, 'band_range(x) returns null' );
	$ok( $call( 'band_range', '99' ) === null, 'band_range(99) returns null' );

	$expected_edges = [
		'18' => [ 18, 24 ],
		'25' => [ 25, 34 ],
		'35' => [ 35, 49 ],
		'50' => [ 50, 64 ],
		'65' => [ 65, 130 ],
	];
	foreach ( array_keys( Credits::BANDS ) as $band_key ) {
		$band_key = (string) $band_key;
		if ( '13' === $band_key ) {
			continue;
		}
		[ $lo, $hi ] = $expected_edges[ $band_key ];
		$range       = $call( 'band_range', $band_key );
		$exp_min     = gmdate( 'Y-m-d', strtotime( '-' . ( $hi + 1 ) . ' years +1 day' ) );
		$exp_max     = gmdate( 'Y-m-d', strtotime( '-' . $lo . ' years' ) );
		$ok(
			is_array( $range )
			&& count( $range ) === 2
			&& $range[0] === $exp_min
			&& $range[1] === $exp_max
			&& $range[0] < $range[1],
			"band_range($band_key) returns expected inclusive [min, max] YYYY-MM-DD bounds"
		);
	}

	// ── 8. age_band() & buckets_for_user() ────────────────────────────────────
	$cur_y = (int) gmdate( 'Y' );
	// Use Jan 1 so age = cur_y - birth_y on every calendar day of the year.
	$GLOBALS['T_META'][1] = [];
	$GLOBALS['T_META'][2] = [ 'aq_birthday' => 'not-a-date' ];
	$GLOBALS['T_META'][3] = [ 'aq_birthday' => ( $cur_y + 2 ) . '-01-01' ];
	$GLOBALS['T_META'][4] = [ 'aq_birthday' => ( $cur_y - 135 ) . '-01-01' ];
	$GLOBALS['T_META'][5] = [ 'aq_birthday' => ( $cur_y - 15 ) . '-01-01' ];
	$GLOBALS['T_META'][6] = [ 'aq_birthday' => ( $cur_y - 20 ) . '-01-01' ];
	$GLOBALS['T_META'][7] = [ 'aq_birthday' => ( $cur_y - 30 ) . '-01-01' ];
	$GLOBALS['T_META'][8] = [ 'aq_birthday' => ( $cur_y - 40 ) . '-01-01' ];
	$GLOBALS['T_META'][9] = [ 'aq_birthday' => ( $cur_y - 55 ) . '-01-01' ];
	$GLOBALS['T_META'][10] = [ 'aq_birthday' => ( $cur_y - 70 ) . '-01-01' ];
	$GLOBALS['T_META'][11] = [ '_aq_birthday' => ( $cur_y - 30 ) . '-01-01' ];

	$ok( Credits::age_band( 1 ) === '', 'age_band() returns empty when member has no birthday' );
	$ok( Credits::age_band( 2 ) === '', 'age_band() returns empty for malformed birthday' );
	$ok( Credits::age_band( 3 ) === '', 'age_band() returns empty for future birthday' );
	$ok( Credits::age_band( 4 ) === '', 'age_band() returns empty for age > 130' );
	$ok( Credits::age_band( 5 ) === '13', 'age_band() classifies 15yo into band 13' );
	$ok( Credits::age_band( 6 ) === '18', 'age_band() classifies 20yo into band 18' );
	$ok( Credits::age_band( 7 ) === '25', 'age_band() classifies 30yo into band 25' );
	$ok( Credits::age_band( 8 ) === '35', 'age_band() classifies 40yo into band 35' );
	$ok( Credits::age_band( 9 ) === '50', 'age_band() classifies 55yo into band 50' );
	$ok( Credits::age_band( 10 ) === '65', 'age_band() classifies 70yo into band 65' );
	$ok( Credits::age_band( 11 ) === '25', 'age_band() reads legacy _aq_birthday fallback via Verify::birthday()' );

	// buckets_for_user(): minor protection, settled vs unsettled facets, most-specific-first ordering
	$now        = $GLOBALS['T_NOW'];
	$settled_at = $now - Credits::SETTLE_DAYS * DAY_IN_SECONDS;
	$recent_at  = $now - 5 * DAY_IN_SECONDS;

	$GLOBALS['T_META'][20] = [
		'aq_birthday'       => ( $cur_y - 15 ) . '-01-01',
		'aq_nationality'    => 'IR',
		'aq_nationality_at' => $settled_at,
		'aq_birthday_at'    => $settled_at,
	];
	$ok(
		Credits::buckets_for_user( 20 ) === [ 'crd_x_x' ],
		'buckets_for_user() restricts under-18 member to crd_x_x only'
	);

	$GLOBALS['T_META'][21] = [
		'aq_birthday'       => ( $cur_y - 30 ) . '-01-01',
		'aq_nationality'    => 'IR',
		'aq_nationality_at' => $settled_at,
		'aq_birthday_at'    => $settled_at,
	];
	$ok(
		Credits::buckets_for_user( 21 ) === [ 'crd_ir_25', 'crd_ir_x', 'crd_x_25', 'crd_x_x' ],
		'buckets_for_user() orders settled adult buckets most-specific first'
	);

	$GLOBALS['T_META'][22] = [
		'aq_birthday'       => ( $cur_y - 30 ) . '-01-01',
		'aq_nationality'    => 'IR',
		'aq_nationality_at' => $recent_at,
		'aq_birthday_at'    => $settled_at,
	];
	$ok(
		Credits::buckets_for_user( 22 ) === [ 'crd_x_25', 'crd_x_x' ],
		'buckets_for_user() ignores unsettled nationality (< SETTLE_DAYS)'
	);

	$GLOBALS['T_META'][23] = [
		'aq_birthday'       => ( $cur_y - 30 ) . '-01-01',
		'aq_nationality'    => 'IR',
		'aq_nationality_at' => $settled_at,
		'aq_birthday_at'    => $recent_at,
	];
	$ok(
		Credits::buckets_for_user( 23 ) === [ 'crd_ir_x', 'crd_x_x' ],
		'buckets_for_user() ignores unsettled birthday (< SETTLE_DAYS)'
	);

	// ── 9. used_this_moon() & match() ─────────────────────────────────────────
	$GLOBALS['T_GRANTS'] = [
		[ 'gift_id' => 1, 'user_id' => 21, 'created' => $now - 100 ],
		[ 'gift_id' => 2, 'user_id' => 21, 'created' => $now - Credits::SYNODIC_S ],
		[ 'gift_id' => 3, 'user_id' => 21, 'created' => $now - Credits::SYNODIC_S - 1 ],
		[ 'gift_id' => 4, 'user_id' => 99, 'created' => $now - 10 ],
	];
	$ok(
		Credits::used_this_moon( 21 ) === 2
		&& $GLOBALS['T_LAST_GRANTS_SINCE'] === $now - Credits::SYNODIC_S,
		'used_this_moon() counts grants within SYNODIC_S window for the given user only'
	);

	// Set up a valid challenge and gifts for match()
	$ch = [ 'id' => 500, 'creator_id' => 100 ];
	$GLOBALS['T_SELL']      = 0.25;
	$GLOBALS['T_VIA_TOKEN'] = false;
	$GLOBALS['T_GRANTS']    = [];
	$GLOBALS['T_ENTRIES']   = [
		[ 'ch_id' => 500, 'user_id' => 100 ], // founder does not count toward MIN_FIELD
		[ 'ch_id' => 500, 'user_id' => 201 ],
		[ 'ch_id' => 500, 'user_id' => 202 ],
	];
	$GLOBALS['T_GIFTS'] = [
		[ 'id' => 10, 'bucket' => 'crd_x_x', 'fee_cap' => 5, 'entries' => 2, 'widened' => 0 ],
		[ 'id' => 11, 'bucket' => 'crd_ir_25', 'fee_cap' => 5, 'entries' => 2, 'widened' => 0 ],
		[ 'id' => 12, 'bucket' => 'crd_ir_25', 'fee_cap' => 5, 'entries' => 2, 'widened' => 0 ],
	];
	$GLOBALS['T_COUNTERS'] = [
		'fund_crd_x_x'   => 500,
		'fund_crd_ir_25' => 500,
	];

	// Fee gates
	$ok( Credits::match( 21, $ch, 0 ) === null, 'match() refuses fee < 1' );
	$ok( Credits::match( 21, $ch, Credits::FEE_CAP + 1 ) === null, 'match() refuses fee > FEE_CAP' );

	// Gate 3: API token refused
	$GLOBALS['T_VIA_TOKEN'] = true;
	$ok( Credits::match( 21, $ch, 2 ) === null, 'match() refuses API token requests' );
	$GLOBALS['T_VIA_TOKEN'] = false;

	// Gate 1: founder refused
	$ok( Credits::match( 100, $ch, 2 ) === null, 'match() refuses the challenge founder' );

	// Gate 2: fewer than MIN_FIELD non-founder entrants refused
	$GLOBALS['T_ENTRIES'] = [
		[ 'ch_id' => 500, 'user_id' => 100 ],
		[ 'ch_id' => 500, 'user_id' => 201 ],
	];
	$ok( Credits::match( 21, $ch, 2 ) === null, 'match() refuses field smaller than MIN_FIELD non-founder entrants' );
	$GLOBALS['T_ENTRIES'] = [
		[ 'ch_id' => 500, 'user_id' => 100 ],
		[ 'ch_id' => 500, 'user_id' => 201 ],
		[ 'ch_id' => 500, 'user_id' => 202 ],
	];

	// Moon cap gate
	$GLOBALS['T_GRANTS'] = [
		[ 'gift_id' => 90, 'user_id' => 21, 'created' => $now - 60 ],
		[ 'gift_id' => 91, 'user_id' => 21, 'created' => $now - 30 ],
	];
	$ok( Credits::match( 21, $ch, 2 ) === null, 'match() refuses member at MOON_CAP' );
	$GLOBALS['T_GRANTS'] = [];

	// Zero-price guard
	$GLOBALS['T_SELL'] = 0.0;
	$ok( Credits::match( 21, $ch, 2 ) === null, 'match() refuses when cents_for(fee) < 1' );
	$GLOBALS['T_SELL'] = 0.25;

	// Prefers most-specific bucket over general bucket, and oldest gift within same bucket
	$picked = Credits::match( 21, $ch, Credits::FEE_CAP );
	$ok(
		is_array( $picked ) && (int) $picked['id'] === 11,
		'match() prefers most-specific bucket (crd_ir_25 over crd_x_x) and oldest gift (id 11 over 12)'
	);

	// Falls back to general bucket when specific bucket earmark lacks funds for cents_for(fee)
	$GLOBALS['T_COUNTERS']['fund_crd_ir_25'] = 100; // < 125 cents for fee=5
	$fallback = Credits::match( 21, $ch, Credits::FEE_CAP );
	$ok(
		is_array( $fallback ) && (int) $fallback['id'] === 10,
		'match() skips underfunded specific bucket and falls back to funded crd_x_x gift'
	);

	echo $fails ? "✗ $fails FAILED ($passes passed)\n" : "✓ $passes/$passes passed\n";
	exit( $fails ? 1 : 0 );
}
