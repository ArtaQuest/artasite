<?php
/**
 * Standalone unit tests for AQ\Topics fixed taxonomy helpers and lockstep check against
 * artaquest-web/src/lib/typology-meta.ts.
 *
 * Stubs only get_option(); leaves the DB-editable discipline registry (disciplines(), disc_map())
 * out of scope.
 *
 *   php wp-content/plugins/aquest/tools/test-topics.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_OPTIONS'] = [];

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default = false ) {
			return array_key_exists( $name, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $name ] : $default;
		}
	}

	require_once dirname( __DIR__ ) . '/src/Topics.php';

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

	$reset_label_caches = static function () {
		foreach ( [ 'house_ov', 'sign_ov' ] as $prop ) {
			$rp = new \ReflectionProperty( \AQ\Topics::class, $prop );
			if ( PHP_VERSION_ID < 80100 ) {
				$rp->setAccessible( true );
			}
			$rp->setValue( null, null );
		}
	};

	// ── 1. slugs() & is_valid() ───────────────────────────────────────────────
	$expected_houses = [
		'psychology', 'economics', 'communication', 'history',
		'arts', 'medicine', 'politics', 'anthropology',
		'philosophy', 'management', 'sociology', 'theology',
	];
	$slugs = \AQ\Topics::slugs();
	$ok( $slugs === $expected_houses, 'slugs() returns the 12 houses in canonical order' );
	$ok( count( $slugs ) === 12 && count( array_unique( $slugs ) ) === 12, 'slugs() has 12 unique entries' );

	$all_valid = true;
	foreach ( $slugs as $h ) {
		if ( \AQ\Topics::is_valid( $h ) !== true ) {
			$all_valid = false;
		}
	}
	$ok( $all_valid, 'is_valid() is true for every slug returned by slugs()' );
	$ok( \AQ\Topics::is_valid( \AQ\Topics::DEFAULT_HOUSE ) === true, 'is_valid(DEFAULT_HOUSE) is true' );
	$ok( \AQ\Topics::is_valid( \AQ\Topics::OTHER ) === false, 'is_valid(OTHER) is false (sentinel, not a house)' );

	foreach ( [
		'empty string'  => '',
		'unknown slug'  => 'astronomy',
		'wrong case'    => 'Psychology',
		'padded slug'   => ' psychology ',
		'null'          => null,
		'int zero'      => 0,
		'int positive'  => 123,
		'bool true'     => true,
		'bool false'    => false,
		'array'         => [ 'psychology' ],
		'object'        => new \stdClass(),
	] as $desc => $bad ) {
		$ok( \AQ\Topics::is_valid( $bad ) === false, "is_valid() rejects $desc" );
	}

	// ── 2. label(), is_valid_sub(), sub_label() ───────────────────────────────
	$all_labels_ok = true;
	foreach ( $slugs as $h ) {
		$lbl = \AQ\Topics::label( $h );
		if ( ! is_string( $lbl ) || '' === trim( $lbl ) || preg_match( '/[.!?:;]$/', $lbl ) ) {
			$all_labels_ok = false;
		}
	}
	$ok( $all_labels_ok, 'label() returns non-empty chip text without trailing punctuation for every house' );
	$ok( \AQ\Topics::label( 'psychology' ) === 'Psychology', 'label(psychology) === Psychology' );
	$ok( \AQ\Topics::label( 'communication' ) === 'Science', 'label(communication) === Science' );
	$ok( \AQ\Topics::label( 'history' ) === 'Family', 'label(history) === Family' );
	$ok( \AQ\Topics::label( 'medicine' ) === 'Health', 'label(medicine) === Health' );
	$ok( \AQ\Topics::label( 'anthropology' ) === 'Engineering', 'label(anthropology) === Engineering' );
	$ok( \AQ\Topics::label( 'management' ) === 'Business', 'label(management) === Business' );
	$ok( \AQ\Topics::label( 'theology' ) === 'Spirituality', 'label(theology) === Spirituality' );
	$ok( \AQ\Topics::label( '' ) === '', 'label("") returns empty string' );
	$ok( \AQ\Topics::label( 'unknown' ) === '', 'label("unknown") returns empty string' );
	$ok( \AQ\Topics::label( \AQ\Topics::OTHER ) === '', 'label(OTHER) returns empty string' );
	$ok( \AQ\Topics::label( null ) === '', 'label(null) returns empty string' );
	$ok( \AQ\Topics::label( 42 ) === '', 'label(42) returns empty string' );

	$subs_ok = true;
	$sub_count = 0;
	foreach ( \AQ\Topics::ALL as $h => $meta ) {
		foreach ( $meta['subs'] as $sub => $sm ) {
			$sub_count++;
			if ( \AQ\Topics::is_valid_sub( $h, $sub ) !== true || \AQ\Topics::sub_label( $h, $sub ) !== $sm['label'] || '' === $sm['label'] ) {
				$subs_ok = false;
			}
		}
	}
	$ok( $subs_ok && $sub_count > 0, "is_valid_sub() and sub_label() succeed for all $sub_count defined subs" );
	$ok( \AQ\Topics::is_valid_sub( 'psychology', 'psychology-clinical' ) === true, 'is_valid_sub(psychology, psychology-clinical) is true' );
	$ok( \AQ\Topics::sub_label( 'psychology', 'psychology-clinical' ) === 'Clinical Psychology', 'sub_label(psychology, psychology-clinical) === Clinical Psychology' );
	$ok( \AQ\Topics::sub_label( 'economics', 'economics-finance' ) === 'Finance', 'sub_label(economics, economics-finance) === Finance' );
	$ok( \AQ\Topics::sub_label( 'theology', 'mythology' ) === 'Mythology & Legend', 'sub_label(theology, mythology) === Mythology & Legend' );

	// Wrong-house sub rejection.
	$ok( \AQ\Topics::is_valid_sub( 'economics', 'psychology-clinical' ) === false, 'is_valid_sub() rejects psychology sub under economics' );
	$ok( \AQ\Topics::sub_label( 'economics', 'psychology-clinical' ) === '', 'sub_label() returns empty string for sub under wrong house' );
	$ok( \AQ\Topics::is_valid_sub( 'psychology', 'economics-finance' ) === false, 'is_valid_sub() rejects economics sub under psychology' );
	$ok( \AQ\Topics::is_valid_sub( 'arts', 'law-international' ) === false, 'is_valid_sub() rejects politics sub under arts' );

	// Unknown / malformed house or sub.
	$ok( \AQ\Topics::is_valid_sub( 'unknown', 'psychology-clinical' ) === false, 'is_valid_sub() rejects unknown house' );
	$ok( \AQ\Topics::is_valid_sub( '', 'psychology-clinical' ) === false, 'is_valid_sub() rejects empty house' );
	$ok( \AQ\Topics::is_valid_sub( 'psychology', '' ) === false, 'is_valid_sub() rejects empty sub' );
	$ok( \AQ\Topics::is_valid_sub( 'psychology', 'nonexistent' ) === false, 'is_valid_sub() rejects unknown sub' );
	$ok( \AQ\Topics::is_valid_sub( 'psychology', null ) === false, 'is_valid_sub() rejects null sub' );
	$ok( \AQ\Topics::is_valid_sub( 'psychology', 123 ) === false, 'is_valid_sub() rejects non-string sub' );
	$ok( \AQ\Topics::is_valid_sub( null, 'psychology-clinical' ) === false, 'is_valid_sub() rejects null house' );
	$ok( \AQ\Topics::sub_label( 'unknown', 'psychology-clinical' ) === '', 'sub_label() returns empty string for unknown house' );
	$ok( \AQ\Topics::sub_label( 'psychology', 'nonexistent' ) === '', 'sub_label() returns empty string for unknown sub' );
	$ok( \AQ\Topics::sub_label( 'psychology', '' ) === '', 'sub_label() returns empty string for empty sub' );

	// ── 3. HOUSE_STYLE / HOUSE_MOTIVATION, house_sign/planet, is_sign/planet ─
	$ok( array_keys( \AQ\Topics::HOUSE_STYLE ) === $slugs, 'HOUSE_STYLE covers all 12 houses in canonical order' );
	$ok( array_keys( \AQ\Topics::HOUSE_MOTIVATION ) === $slugs, 'HOUSE_MOTIVATION covers all 12 houses in canonical order' );

	$style_map_ok = true;
	$motiv_map_ok = true;
	foreach ( $slugs as $h ) {
		$sign = \AQ\Topics::house_sign( $h );
		if ( ! \AQ\Topics::is_sign( $sign ) || '' === \AQ\Topics::sign_label( $sign ) ) {
			$style_map_ok = false;
		}
		$planet = \AQ\Topics::house_planet( $h );
		if ( ! \AQ\Topics::is_planet( $planet ) || '' === \AQ\Topics::planet_label( $planet ) ) {
			$motiv_map_ok = false;
		}
	}
	$ok( $style_map_ok, 'every house in HOUSE_STYLE maps via house_sign() to a value accepted by is_sign() with a label' );
	$ok( $motiv_map_ok, 'every house in HOUSE_MOTIVATION maps via house_planet() to a value accepted by is_planet() with a label' );

	$ok( \AQ\Topics::house_sign( 'psychology' ) === 'mysterious', 'house_sign(psychology) === mysterious' );
	$ok( \AQ\Topics::house_sign( 'arts' ) === 'creative', 'house_sign(arts) === creative' );
	$ok( \AQ\Topics::house_planet( 'philosophy' ) === 'reflecting', 'house_planet(philosophy) === reflecting' );
	$ok( \AQ\Topics::house_planet( 'theology' ) === 'transcending', 'house_planet(theology) === transcending' );

	// Unknown house fallbacks.
	$ok( \AQ\Topics::house_sign( 'unknown' ) === 'detailed', 'house_sign(unknown) falls back to detailed' );
	$ok( \AQ\Topics::house_sign( '' ) === 'detailed', 'house_sign("") falls back to detailed' );
	$ok( \AQ\Topics::house_sign( \AQ\Topics::OTHER ) === 'detailed', 'house_sign(OTHER) falls back to detailed' );
	$ok( \AQ\Topics::house_planet( 'unknown' ) === 'understanding', 'house_planet(unknown) falls back to understanding' );
	$ok( \AQ\Topics::house_planet( '' ) === 'understanding', 'house_planet("") falls back to understanding' );
	$ok( \AQ\Topics::house_planet( \AQ\Topics::OTHER ) === 'understanding', 'house_planet(OTHER) falls back to understanding' );
	$ok( \AQ\Topics::is_sign( 'detailed' ) === true, 'is_sign() accepts fallback detailed' );
	$ok( \AQ\Topics::is_planet( 'understanding' ) === true, 'is_planet() accepts fallback understanding' );

	foreach ( [ '', 'unknown', 'Detailed', null, 0, 123, [] ] as $bad ) {
		$label = is_scalar( $bad ) ? var_export( $bad, true ) : gettype( $bad );
		$ok( \AQ\Topics::is_sign( $bad ) === false, "is_sign() rejects $label" );
		$ok( \AQ\Topics::is_planet( $bad ) === false, "is_planet() rejects $label" );
	}

	// Default labels and get_option() overrides for house_label() / sign_label() / planet_label().
	$ok( \AQ\Topics::sign_label( 'detailed' ) === 'Complete', 'sign_label(detailed) returns default Complete' );
	$ok( \AQ\Topics::sign_label( 'unknown' ) === '', 'sign_label(unknown) returns empty string' );
	$ok( \AQ\Topics::planet_label( 'understanding' ) === 'Questioning', 'planet_label(understanding) returns default Questioning' );
	$ok( \AQ\Topics::planet_label( 'unknown' ) === '', 'planet_label(unknown) returns empty string' );
	$ok( \AQ\Topics::house_label( 'communication' ) === 'Science', 'house_label(communication) returns default Science' );
	$ok( \AQ\Topics::house_label( 'unknown' ) === 'unknown', 'house_label(unknown) falls back to key' );

	$reset_label_caches();
	$GLOBALS['T_OPTIONS']['aq_house_labels'] = json_encode( [ 'communication' => 'Natural Science', 'arts' => '' ] );
	$GLOBALS['T_OPTIONS']['aq_sign_labels']  = json_encode( [ 'detailed' => 'In-Depth', 'quick' => '' ] );
	$ok( \AQ\Topics::house_label( 'communication' ) === 'Natural Science', 'house_label() applies non-empty aq_house_labels override' );
	$ok( \AQ\Topics::house_label( 'arts' ) === 'Arts', 'house_label() ignores empty override and keeps default' );
	$ok( \AQ\Topics::sign_label( 'detailed' ) === 'In-Depth', 'sign_label() applies non-empty aq_sign_labels override' );
	$ok( \AQ\Topics::sign_label( 'quick' ) === 'Crash Course', 'sign_label() ignores empty override and keeps default' );
	$GLOBALS['T_OPTIONS'] = [];
	$reset_label_caches();

	// ── 4. Lockstep with artaquest-web/src/lib/typology-meta.ts ───────────────
	$ts_path = dirname( __DIR__, 4 ) . '/artaquest-web/src/lib/typology-meta.ts';
	$ts_src  = is_readable( $ts_path ) ? file_get_contents( $ts_path ) : false;
	$ok( is_string( $ts_src ) && '' !== $ts_src, 'typology-meta.ts is readable from repo' );

	$ts_houses = [];
	if ( is_string( $ts_src ) && preg_match( '/const\s+CATEGORY_DEFAULTS\b[^=]*=\s*\[(.*?)\];/s', $ts_src, $blk ) ) {
		if ( preg_match_all( '/\{\s*key:\s*"([^"]+)"\s*,\s*label:\s*"([^"]+)"\s*\}/', $blk[1], $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$ts_houses[ $m[1] ] = $m[2];
			}
		}
	}
	$ok( count( $ts_houses ) === 12, 'parsed 12 CATEGORY_DEFAULTS houses from typology-meta.ts' );
	$ok( array_keys( $ts_houses ) === $slugs, 'typology-meta.ts CATEGORY_DEFAULTS keys match Topics::slugs() order' );

	foreach ( $slugs as $h ) {
		$php_lbl = \AQ\Topics::label( $h );
		$ts_lbl  = $ts_houses[ $h ] ?? null;
		$ok(
			$php_lbl === $ts_lbl,
			sprintf( 'house "%s" label matches typology-meta.ts (%s === %s)', $h, $php_lbl, (string) $ts_lbl )
		);
	}

	// Verify STYLE_DEFAULTS and MOTIVATIONS in typology-meta.ts stay in lockstep with SIGNS and PLANETS.
	$ts_styles = [];
	if ( is_string( $ts_src ) && preg_match( '/const\s+STYLE_DEFAULTS\b[^=]*=\s*\[(.*?)\];/s', $ts_src, $blk ) ) {
		if ( preg_match_all( '/\{\s*key:\s*"([^"]+)"\s*,\s*label:\s*"([^"]+)"/', $blk[1], $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$ts_styles[ $m[1] ] = $m[2];
			}
		}
	}
	$ok( $ts_styles === \AQ\Topics::SIGNS, 'typology-meta.ts STYLE_DEFAULTS matches Topics::SIGNS (keys and labels)' );

	$ts_motivations = [];
	if ( is_string( $ts_src ) && preg_match( '/export\s+const\s+MOTIVATIONS\b[^=]*=\s*\[(.*?)\];/s', $ts_src, $blk ) ) {
		if ( preg_match_all( '/\{\s*key:\s*"([^"]+)"\s*,\s*label:\s*"([^"]+)"/', $blk[1], $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$ts_motivations[ $m[1] ] = $m[2];
			}
		}
	}
	$ok( $ts_motivations === \AQ\Topics::PLANETS, 'typology-meta.ts MOTIVATIONS matches Topics::PLANETS (keys and labels)' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
