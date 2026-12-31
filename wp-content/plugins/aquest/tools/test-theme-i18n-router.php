<?php
/**
 * Standalone regression tests for #519:
 *   Dead AQ_I18N_Router checks in theme files broke aq_current_locale(),
 *   aq_locale_is_sanctioned(), aq_locale_currency_code(), RTL logo class,
 *   and the_content root-relative href localization.
 *
 *   php wp-content/plugins/aquest/tools/test-theme-i18n-router.php   (exit 0 pass, 1 fail)
 */

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

$GLOBALS['T_ACTIONS'] = array();
$GLOBALS['T_FILTERS'] = array();

function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['T_ACTIONS'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio );
}
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['T_FILTERS'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio );
}
function add_shortcode( $tag, $cb ) {}
function remove_action( $tag, $cb, $prio = 10 ) {}
function __( $s, $d = '' ) { return $s; }
function esc_html__( $s, $d = '' ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function get_bloginfo( $show = '' ) { return 'ArtaQuest'; }
function wp_unslash( $v ) { return $v; }
function wp_parse_url( $url, $comp = -1 ) { return parse_url( $url, $comp ); }
function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ) ); }
function aq_brand_svg( $size = 32 ) { return '<svg class="aq-brand-mark" width="' . (int) $size . '"></svg>'; }
function home_url( $path = '' ) {
	$url = 'https://artaquest.com' . ( $path !== '' && $path[0] === '/' ? $path : '/' . ltrim( (string) $path, '/' ) );
	return \AQ\I18n::filter_home_url( $url );
}

$plugin_dir = dirname( __DIR__ );
$theme_dir  = dirname( __DIR__, 3 ) . '/themes/artaquest-theme';

require_once $plugin_dir . '/src/I18n.php';
require_once $theme_dir . '/includes/aq-currency.php';
require_once $theme_dir . '/includes/artaquest-features.php';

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

$current_prop = new \ReflectionProperty( \AQ\I18n::class, 'current' );
if ( PHP_VERSION_ID < 80100 ) {
	$current_prop->setAccessible( true );
}
$set_locale = function ( $url_lang, $cookie_lang = null ) use ( $current_prop ) {
	$current_prop->setValue( null, $url_lang );
	if ( $cookie_lang === null ) {
		unset( $_COOKIE['ay_lang'] );
	} else {
		$_COOKIE['ay_lang'] = $cookie_lang;
	}
};

// ── 1. aq_current_locale(), aq_locale_is_sanctioned(), aq_locale_currency_code() ──
$set_locale( 'fa' );
$ok( aq_current_locale() === 'fa', 'aq_current_locale() returns fa when \\AQ\\I18n::current() is fa' );
$ok( aq_locale_is_sanctioned() === true, 'aq_locale_is_sanctioned() is true on /fa/' );
$ok( aq_locale_currency_code() === 'IRR', 'aq_locale_currency_code() returns IRR on /fa/' );

$set_locale( 'de' );
$ok( aq_current_locale() === 'de', 'aq_current_locale() returns de when \\AQ\\I18n::current() is de' );
$ok( aq_locale_is_sanctioned() === false, 'aq_locale_is_sanctioned() is false on /de/' );
$ok( aq_locale_currency_code() === 'EUR', 'aq_locale_currency_code() returns EUR on /de/' );

$set_locale( null, 'ru' );
$ok( aq_current_locale() === 'ru', 'aq_current_locale() honors ay_lang cookie fallback (ru)' );
$ok( aq_locale_is_sanctioned() === true, 'aq_locale_is_sanctioned() is true on ru cookie' );

$set_locale( null, null );
$ok( aq_current_locale() === 'en', 'aq_current_locale() defaults to en when no locale is active' );
$ok( aq_locale_is_sanctioned() === false, 'aq_locale_is_sanctioned() is false on en' );
$ok( aq_locale_currency_code() === 'USD', 'aq_locale_currency_code() returns USD on en' );

// ── 2. templates/header/parts/logo.php RTL/LTR class ──
$render_logo = function () use ( $theme_dir ) {
	ob_start();
	include $theme_dir . '/templates/header/parts/logo.php';
	return ob_get_clean();
};

$set_locale( 'fa' );
$logo_fa = $render_logo();
$ok( strpos( $logo_fa, 'ay-logo--rtl' ) !== false && strpos( $logo_fa, 'ay-logo--ltr' ) === false, 'logo.php emits ay-logo--rtl on /fa/' );

$set_locale( 'ar' );
$logo_ar = $render_logo();
$ok( strpos( $logo_ar, 'ay-logo--rtl' ) !== false, 'logo.php emits ay-logo--rtl on /ar/' );

$set_locale( 'he' );
$logo_he = $render_logo();
$ok( strpos( $logo_he, 'ay-logo--rtl' ) !== false, 'logo.php uses \\AQ\\I18n::RTL (emits ay-logo--rtl on /he/)' );

$set_locale( 'de' );
$logo_de = $render_logo();
$ok( strpos( $logo_de, 'ay-logo--ltr' ) !== false && strpos( $logo_de, 'ay-logo--rtl' ) === false, 'logo.php emits ay-logo--ltr on /de/' );

// ── 3. artaquest-features.php the_content link-localization filter ──
$content_filter = null;
foreach ( $GLOBALS['T_FILTERS']['the_content'] ?? array() as $entry ) {
	if ( (int) $entry['prio'] === 9999 ) {
		$content_filter = $entry['cb'];
		break;
	}
}
$ok( is_callable( $content_filter ), 'artaquest-features.php registers the_content localization filter at priority 9999' );

$sample = '<p><a href="/courses/">Courses</a> <a href="/de/about/">About</a> <a href="/wp-content/a.png">Img</a> <a href="#top">Top</a> <a href="//cdn.example/x">CDN</a> <a href="https://example.org/p">Ext</a></p>';

$set_locale( 'en' );
$out_en = $content_filter( $sample );
$ok( $out_en === $sample, 'the_content filter leaves links unchanged on en' );

$set_locale( 'de' );
$out_de = $content_filter( $sample );
$ok(
	strpos( $out_de, 'href="https://artaquest.com/de/courses/"' ) !== false
	&& strpos( $out_de, '/de/de/' ) === false
	&& strpos( $out_de, 'href="/de/about/"' ) !== false
	&& strpos( $out_de, 'href="/wp-content/a.png"' ) !== false
	&& strpos( $out_de, 'href="#top"' ) !== false
	&& strpos( $out_de, 'href="//cdn.example/x"' ) !== false
	&& strpos( $out_de, 'href="https://example.org/p"' ) !== false,
	'the_content filter rewrites bare root-relative hrefs on /de/ without double-prefixing or touching special links'
);

$set_locale( null, 'fa' );
$out_fa = $content_filter( '<a href="/about/">About</a>' );
$ok(
	strpos( $out_fa, 'href="https://artaquest.com/fa/about/"' ) !== false,
	'the_content filter prefixes bare root-relative hrefs on cookie-only fa locale'
);

// ── 4. Static guard: no dead AQ_I18N_Router references in fixed theme files ──
$checked_files = array(
	'includes/aq-currency.php',
	'templates/header/parts/logo.php',
	'includes/artaquest-features.php',
	'templates/header/index.php',
	'templates/footer/index.php',
	'templates/header/parts/sidebar-icons.php',
);
$leftover = array();
foreach ( $checked_files as $rel ) {
	$src = (string) file_get_contents( $theme_dir . '/' . $rel );
	if ( strpos( $src, 'AQ_I18N_Router' ) !== false ) {
		$leftover[] = $rel;
	}
}
$ok( empty( $leftover ), 'No dead AQ_I18N_Router references remain in fixed theme files' );

echo "\nThemeI18nRouter: $passes passed, $fails failed\n";
exit( $fails > 0 ? 1 : 0 );
