<?php
/**
 * Standalone unit tests for canonical ArtaQuest & ArtaCEO social links (#360):
 *   - aq_social_profiles() defaults and option overrides
 *   - aq_org_same_as() official ArtaQuest Organization sameAs
 *   - aq_founder_same_as() ArtaCEO personal sameAs + verified research/code links, disjoint from org
 *   - templates/footer/index.php icon & label coverage for every aq_social_profiles() key
 *   - SPA brand-links.ts parity with PHP schema defaults
 *
 *   php wp-content/plugins/aquest/tools/test-social-links.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	if ( ! class_exists( '\\AQ\\Auth', false ) ) {
		final class Auth {
			public static $links = array();
			public static function links( $uid ) {
				return self::$links[ (int) $uid ] ?? array();
			}
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_OPTIONS'] = array();
	$GLOBALS['T_USERS']   = array();
	$GLOBALS['T_ACTIONS'] = array();

	function add_action( $tag, $cb, $prio = 10 ) {
		$GLOBALS['T_ACTIONS'][] = array( $tag, $cb, $prio );
	}

	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $key ] : $default;
	}

	function get_user_by( $field, $val ) {
		return $GLOBALS['T_USERS'][ $field . ':' . $val ] ?? false;
	}

	$theme_dir = dirname( __DIR__, 3 ) . '/themes/artaquest-theme';
	require_once $theme_dir . '/includes/aq-seo-schema.php';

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

	// ── 1. Official ArtaQuest defaults in aq_social_profiles() ────────────────
	$profiles = aq_social_profiles();
	$expected_org = array(
		'bluesky'   => 'https://bsky.app/profile/artaquest.com',
		'youtube'   => 'https://www.youtube.com/@ArtaQuestOfficial',
		'facebook'  => 'https://www.facebook.com/profile.php?id=61594732287692',
		'audiomack' => 'https://audiomack.com/artaquest',
	);
	$ok( $profiles === $expected_org, 'aq_social_profiles() returns the four canonical ArtaQuest URLs' );

	foreach ( $profiles as $k => $url ) {
		$ok( false === stripos( $url, 'artafather' ), "aq_social_profiles()[$k] contains no old artafather handle" );
		$ok( false === stripos( $url, 'ArtaMusicOfficial' ), "aq_social_profiles()[$k] does not link unpublished ArtaMusicOfficial" );
	}

	// Option override support.
	$GLOBALS['T_OPTIONS']['aq_social_facebook'] = 'https://www.facebook.com/ArtaQuestOfficial';
	$overridden = aq_social_profiles();
	$ok(
		'https://www.facebook.com/ArtaQuestOfficial' === ( $overridden['facebook'] ?? '' ),
		'aq_social_profiles() honors aq_social_* option overrides'
	);
	$GLOBALS['T_OPTIONS'] = array();

	// ── 2. Organization sameAs ────────────────────────────────────────────────
	$org_same_as = aq_org_same_as();
	$ok( in_array( 'https://github.com/ArtaQuest', $org_same_as, true ), 'aq_org_same_as() includes GitHub org' );
	foreach ( $expected_org as $k => $url ) {
		$ok( in_array( $url, $org_same_as, true ), "aq_org_same_as() includes official $k URL" );
	}

	// ── 3. Founder sameAs (ArtaCEO) + strict org separation ───────────────────
	$founder = new \stdClass();
	$founder->ID = 7;
	$founder->user_nicename = 'artafather';
	$GLOBALS['T_USERS']['slug:artafather'] = $founder;
	\AQ\Auth::$links[7] = array(
		'github'    => 'https://github.com/artafather',
		'scholar'   => 'https://scholar.google.com/citations?user=example',
		'kaggle'    => 'https://www.kaggle.com/artafather',
		'instagram' => 'https://www.instagram.com/artafather/', // stale personal handle must not replace artaceo
		'youtube'   => 'https://www.youtube.com/@ArtaQuestOfficial', // org link must never leak into founder
	);

	$founder_same_as = aq_founder_same_as();
	$expected_founder = array(
		'https://www.instagram.com/artaceo/',
		'https://x.com/ArtaCEO',
		'https://bsky.app/profile/arta-ceo.bsky.social',
		'https://www.tiktok.com/@artaceo',
		'https://soundcloud.com/artaceo',
		'https://www.linkedin.com/in/artafather/',
		'https://github.com/artafather',
		'https://scholar.google.com/citations?user=example',
		'https://www.kaggle.com/artafather',
	);
	foreach ( $expected_founder as $url ) {
		$ok( in_array( $url, $founder_same_as, true ), "aq_founder_same_as() includes $url" );
	}
	$ok(
		! in_array( 'https://www.instagram.com/artafather/', $founder_same_as, true ),
		'aq_founder_same_as() does not emit old instagram.com/artafather/'
	);
	$overlap = array_intersect(
		array_map( 'strtolower', $org_same_as ),
		array_map( 'strtolower', $founder_same_as )
	);
	$ok( empty( $overlap ), 'Organization.sameAs and founder Person.sameAs are strictly disjoint' );

	// ── 4. Footer template & SPA parity ───────────────────────────────────────
	$footer_src = (string) @file_get_contents( $theme_dir . '/templates/footer/index.php' );
	$brand_src  = (string) @file_get_contents( dirname( __DIR__, 4 ) . '/artaquest-web/src/lib/brand-links.ts' );
	foreach ( array_keys( $expected_org ) as $k ) {
		$ok( false !== strpos( $footer_src, "'{$k}'" ), "templates/footer/index.php defines SVG/label for $k" );
	}
	foreach ( $expected_org as $k => $url ) {
		$ok( false !== strpos( $brand_src, $url ), "brand-links.ts matches PHP aq_social_profiles() for $k" );
	}

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
