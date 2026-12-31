<?php
/**
 * Standalone regression tests for #518:
 *   aq_app_resolve_cache_control() must NOT return public caching directives for:
 *     - private soft paths (/console/, /studio/nb/42/, /lab/, /calendar/, /book/host/, /artaoutreach/, /artacast/live/7/, /messages/, /meet/)
 *     - private/transactional/HMAC WP pages (/verify/, /certificate/, /user-account/, /login/, /wallet/)
 *     - singular pages containing the [aq_app] shortcode
 *     - genuine 404 responses (both WP is_404() and forced http_response_code(404))
 *     - logged-in users, non-GET requests, admin, feed, or robots.txt
 *   while preserving short edge-revalidation on public soft routes and real public pages.
 *
 *   php wp-content/plugins/aquest/tools/test-theme-cache-control.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_IS_404']      = false;
	$GLOBALS['T_LOGGED_IN']   = false;
	$GLOBALS['T_IS_ADMIN']    = false;
	$GLOBALS['T_IS_FEED']     = false;
	$GLOBALS['T_IS_ROBOTS']   = false;
	$GLOBALS['T_PAGE_SLUG']   = '';
	$GLOBALS['T_IS_SINGULAR'] = false;
	$GLOBALS['T_POST']        = null;

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {}
	function add_shortcode( $tag, $cb ) {}
	function remove_action( $tag, $cb, $prio = 10 ) {}
	function is_admin() { return (bool) $GLOBALS['T_IS_ADMIN']; }
	function is_404() { return (bool) $GLOBALS['T_IS_404']; }
	function is_user_logged_in() { return (bool) $GLOBALS['T_LOGGED_IN']; }
	function is_front_page() { return false; }
	function is_singular( $t = '' ) { return (bool) $GLOBALS['T_IS_SINGULAR']; }
	function has_shortcode( $content, $tag ) { return false !== strpos( (string) $content, '[' . $tag ); }
	function is_page( $p = '' ) {
		if ( '' === $GLOBALS['T_PAGE_SLUG'] ) {
			return false;
		}
		if ( '' === $p ) {
			return true;
		}
		if ( is_array( $p ) ) {
			return in_array( $GLOBALS['T_PAGE_SLUG'], $p, true );
		}
		return $GLOBALS['T_PAGE_SLUG'] === $p;
	}
	function is_feed() { return (bool) $GLOBALS['T_IS_FEED']; }
	function is_robots() { return (bool) $GLOBALS['T_IS_ROBOTS']; }
	function is_search() { return false; }
	function is_category() { return false; }
	function is_tag() { return false; }
	function is_date() { return false; }
	function is_author() { return false; }
	function wp_doing_ajax() { return false; }
	function wp_doing_cron() { return false; }
	function status_header( $code ) {}
	function nocache_headers() {}
	function get_query_var( $k, $d = '' ) { return $d; }
	function get_post() { return $GLOBALS['T_POST']; }
	function get_bloginfo( $show = '' ) { return 'ArtaQuest'; }
	function home_url( $path = '' ) { return 'https://artaquest.com' . ( $path && $path[0] === '/' ? $path : '/' . ltrim( (string) $path, '/' ) ); }
	function wp_unslash( $v ) { return $v; }
	function wp_parse_url( $url, $comp = -1 ) { return parse_url( $url, $comp ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ) ); }
	function __( $s, $d = '' ) { return $s; }
	function _n( $s, $p, $n, $d = '' ) { return $n === 1 ? $s : $p; }

	class MockWpdb518 {
		public $prefix = 'wp_';
		public function prepare( $query, ...$args ) { return $query; }
		public function get_var( $sql ) { return null; }
		public function get_row( $sql ) { return null; }
	}
	$GLOBALS['wpdb'] = new MockWpdb518();

	$theme_dir = dirname( __DIR__, 3 ) . '/themes/artaquest-theme';
	require_once $theme_dir . '/includes/aq-app.php';

	$passes = 0;
	$fails  = 0;
	$lines  = array();
	$ok = function ( $cond, $label ) use ( &$passes, &$fails, &$lines ) {
		if ( $cond ) {
			$passes++;
			$lines[] = "PASS  $label";
		} else {
			$fails++;
			$lines[] = "FAIL  $label";
		}
	};

	$reset = function () {
		$GLOBALS['T_IS_404']        = false;
		$GLOBALS['T_LOGGED_IN']     = false;
		$GLOBALS['T_IS_ADMIN']      = false;
		$GLOBALS['T_IS_FEED']       = false;
		$GLOBALS['T_IS_ROBOTS']     = false;
		$GLOBALS['T_PAGE_SLUG']     = '';
		$GLOBALS['T_IS_SINGULAR']   = false;
		$GLOBALS['T_POST']          = null;
		$_SERVER['REQUEST_METHOD']  = 'GET';
		$_SERVER['REQUEST_URI']     = '/';
		http_response_code( 200 );
	};

	// 1. Private soft paths must return private, no-store (never public).
	foreach ( array( '/console/', '/studio/', '/studio/nb/42/', '/lab/', '/calendar/', '/book/host/', '/artaoutreach/', '/artacast/live/7/', '/messages/', '/meet/' ) as $priv_uri ) {
		$reset();
		$_SERVER['REQUEST_URI'] = $priv_uri;
		$GLOBALS['T_IS_404']    = true;
		$cc = aq_app_resolve_cache_control( false );
		$ok( 'private, no-store' === $cc, "private soft path $priv_uri returns private, no-store (got " . var_export( $cc, true ) . ')' );
	}

	// 2. Private / transactional / HMAC WP pages must return private, no-store.
	foreach ( array( 'verify', 'certificate', 'user-account', 'login', 'wallet' ) as $slug ) {
		$reset();
		$_SERVER['REQUEST_URI'] = '/' . $slug . '/?p=1&u=2&k=deadbeef';
		$GLOBALS['T_PAGE_SLUG'] = $slug;
		$cc = aq_app_resolve_cache_control( false );
		$ok( 'private, no-store' === $cc, "noindex/HMAC page /$slug/ returns private, no-store (got " . var_export( $cc, true ) . ')' );
	}

	// 2b. Singular page containing [aq_app] shortcode (aq_app_is_dashboard() shortcode branch).
	$reset();
	$_SERVER['REQUEST_URI']   = '/dashboard/';
	$GLOBALS['T_IS_SINGULAR'] = true;
	$GLOBALS['T_POST']        = (object) array( 'post_content' => '[aq_app]' );
	$cc = aq_app_resolve_cache_control( false );
	$ok( 'private, no-store' === $cc, 'singular [aq_app] shortcode page returns private, no-store (got ' . var_export( $cc, true ) . ')' );

	$reset();
	$_SERVER['REQUEST_URI']   = '/about/';
	$GLOBALS['T_IS_SINGULAR'] = true;
	$GLOBALS['T_POST']        = (object) array( 'post_content' => '<p>Public page</p>' );
	$cc = aq_app_resolve_cache_control( false );
	$ok( 'public, max-age=0, s-maxage=60, must-revalidate' === $cc, 'singular page without [aq_app] returns public, max-age=0, s-maxage=60, must-revalidate' );

	// 3. Genuine 404 (WP is_404()) returns null so WP nocache_headers() stay intact.
	$reset();
	$_SERVER['REQUEST_URI'] = '/does-not-exist/';
	$GLOBALS['T_IS_404']    = true;
	$cc = aq_app_resolve_cache_control( false );
	$ok( null === $cc, 'genuine WP 404 returns null (got ' . var_export( $cc, true ) . ')' );

	// 4. Forced 404 status (e.g. missing thread query param) returns null.
	$reset();
	$_SERVER['REQUEST_URI'] = '/discussions/?thread=999999';
	http_response_code( 404 );
	$cc = aq_app_resolve_cache_control( false );
	$ok( null === $cc, 'forced HTTP 404 status returns null (got ' . var_export( $cc, true ) . ')' );

	// 5. Public soft routes return max-age=30, must-revalidate.
	$reset();
	$_SERVER['REQUEST_URI'] = '/works/';
	$GLOBALS['T_IS_404']    = true;
	$cc = aq_app_resolve_cache_control( true );
	$ok( 'max-age=30, must-revalidate' === $cc, 'public soft route /works/ returns max-age=30, must-revalidate' );

	// 6. Real public pages return public, max-age=0, s-maxage=60, must-revalidate.
	$reset();
	$_SERVER['REQUEST_URI'] = '/about/';
	$GLOBALS['T_PAGE_SLUG'] = 'about';
	$cc = aq_app_resolve_cache_control( false );
	$ok( 'public, max-age=0, s-maxage=60, must-revalidate' === $cc, 'real public page /about/ returns public, max-age=0, s-maxage=60, must-revalidate' );

	// 7. Logged-in user, non-GET, admin, feed, and robots all return null.
	$reset();
	$GLOBALS['T_LOGGED_IN'] = true;
	$ok( null === aq_app_resolve_cache_control( false ), 'logged-in user returns null' );

	$reset();
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$ok( null === aq_app_resolve_cache_control( true ), 'POST request returns null even on soft_public' );

	$reset();
	$GLOBALS['T_IS_ADMIN'] = true;
	$ok( null === aq_app_resolve_cache_control( false ), 'admin request returns null' );

	$reset();
	$GLOBALS['T_IS_FEED'] = true;
	$ok( null === aq_app_resolve_cache_control( false ), 'feed request returns null' );

	$reset();
	$GLOBALS['T_IS_ROBOTS'] = true;
	$ok( null === aq_app_resolve_cache_control( false ), 'robots request returns null' );

	echo implode( "\n", $lines ) . "\n";
	echo "\n{$passes} passed, {$fails} failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
