<?php
/**
 * Standalone regression tests for #524:
 *   1. /wishlist/ redirects in a single 301 hop directly to /articles/ (never via retired /playlists/).
 *   2. 404.php secondary CTA links directly to live /works/ (never retired /courses/).
 *   3. templates/footer/index.php Learn column links directly to live /works/ (never retired /courses).
 *
 *   php wp-content/plugins/aquest/tools/test-wishlist-and-legacy-links.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	final class RedirectSentinel524 extends \RuntimeException {}

	$GLOBALS['T_ACTIONS']  = array();
	$GLOBALS['T_FILTERS']  = array();
	$GLOBALS['T_IS_PAGE']  = '';
	$GLOBALS['T_REDIRECT'] = null;

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['T_ACTIONS'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio );
	}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['T_FILTERS'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio );
	}
	function add_shortcode( $tag, $cb ) {}
	function remove_action( $tag, $cb, $prio = 10 ) {}
	function is_admin() { return false; }
	function is_404() { return false; }
	function is_user_logged_in() { return false; }
	function is_front_page() { return false; }
	function is_singular( $t = '' ) { return false; }
	function is_page( $p = '' ) {
		if ( '' === $p ) {
			return '' !== (string) $GLOBALS['T_IS_PAGE'];
		}
		if ( is_array( $p ) ) {
			return in_array( $GLOBALS['T_IS_PAGE'], $p, true );
		}
		return (string) $p === (string) $GLOBALS['T_IS_PAGE'];
	}
	function is_feed() { return false; }
	function is_robots() { return false; }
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
	function get_post() { return null; }
	function get_bloginfo( $show = '' ) { return 'ArtaQuest'; }
	function home_url( $path = '' ) {
		return 'https://artaquest.com' . ( $path && '/' === $path[0] ? $path : '/' . ltrim( (string) $path, '/' ) );
	}
	function wp_unslash( $v ) { return $v; }
	function wp_parse_url( $url, $comp = -1 ) { return parse_url( $url, $comp ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_html_e( $s, $d = '' ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ) ); }
	function get_userdata( $id ) { return false; }
	function aq_unprefixed_url( $u ) { return $u; }
	function wp_get_document_title() { return 'ArtaQuest'; }
	function aq_display_mentions( $t ) { return (string) $t; }
	function set_url_scheme( $u, $scheme = null ) { return (string) $u; }
	function get_theme_file_uri( $f = '' ) { return 'https://artaquest.com/wp-content/themes/artaquest-theme/' . ltrim( (string) $f, '/' ); }
	function __( $s, $d = '' ) { return $s; }
	function _n( $s, $p, $n, $d = '' ) { return 1 === $n ? $s : $p; }
	function wp_safe_redirect( $location, $status = 302 ) {
		$GLOBALS['T_REDIRECT'] = array(
			'url'    => (string) $location,
			'status' => (int) $status,
		);
		throw new RedirectSentinel524( 'redirect' );
	}
	function get_header() {}
	function get_footer() {}
	function get_theme_mod( $k, $default = false ) { return $default; }
	function get_option( $k, $default = false ) { return $default; }
	function get_template_part( $slug, $name = null ) {}
	function wp_kses_post( $data ) { return (string) $data; }
	function aq_social_profiles() { return array(); }

	$theme_dir = dirname( __DIR__, 3 ) . '/themes/artaquest-theme';
	require_once $theme_dir . '/includes/aq-app.php';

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

	$run_hooks = function ( $tag, $prio = null ) {
		$GLOBALS['T_REDIRECT'] = null;
		foreach ( $GLOBALS['T_ACTIONS'][ $tag ] ?? array() as $hook ) {
			if ( null !== $prio && (int) $hook['prio'] !== (int) $prio ) {
				continue;
			}
			try {
				( $hook['cb'] )();
			} catch ( RedirectSentinel524 $e ) {
				return $GLOBALS['T_REDIRECT'];
			}
		}
		return null;
	};

	// ── 1. /wishlist/ redirects directly to /articles/ in a single 301 hop ───
	$GLOBALS['T_IS_PAGE'] = 'wishlist';
	$redir                = $run_hooks( 'template_redirect', 0 );
	$ok(
		is_array( $redir ) && 301 === $redir['status'] && 'https://artaquest.com/articles/' === $redir['url'],
		'/wishlist/ issues a 301 redirect directly to https://artaquest.com/articles/'
	);

	// Confirm the /wishlist/ destination is a live final URL (does not chain through legacy hubs or parse_request map).
	$target_path = (string) parse_url( $redir['url'] ?? '', PHP_URL_PATH );
	$target_slug = trim( $target_path, '/' );
	$legacy_hubs = aq_feed_legacy_hubs();
	$ok(
		! isset( $legacy_hubs[ $target_slug ] ),
		'/wishlist/ redirect target is not a retired hub in aq_feed_legacy_hubs()'
	);

	$GLOBALS['T_IS_PAGE']   = '';
	$_SERVER['REQUEST_URI'] = $target_path;
	$second_hop_parse       = $run_hooks( 'parse_request', 1 );
	$second_hop_legacy      = $run_hooks( 'template_redirect', 4 );
	$ok(
		null === $second_hop_parse && null === $second_hop_legacy,
		'/wishlist/ redirect target (/articles/) terminates in 1 hop with no second redirect'
	);

	// Harness sanity: confirm retired /playlists/ and /courses/ still trigger redirects when requested.
	$_SERVER['REQUEST_URI'] = '/playlists/';
	$playlists_hop          = $run_hooks( 'template_redirect', 4 );
	$ok(
		is_array( $playlists_hop ) && 301 === $playlists_hop['status'] && 'https://artaquest.com/articles/' === $playlists_hop['url'],
		'sanity: retired /playlists/ triggers 301 -> /articles/'
	);
	$_SERVER['REQUEST_URI'] = '/courses/';
	$courses_hop            = $run_hooks( 'parse_request', 1 );
	$ok(
		is_array( $courses_hop ) && 301 === $courses_hop['status'] && 'https://artaquest.com/articles/' === $courses_hop['url'],
		'sanity: retired /courses/ triggers 301 -> /articles/'
	);

	// ── 2. 404.php secondary CTA points to live /works/ (not retired /courses/) ─
	ob_start();
	include $theme_dir . '/404.php';
	$html_404 = (string) ob_get_clean();
	$ok(
		false !== strpos( $html_404, 'href="https://artaquest.com/works/"' ),
		'404.php secondary CTA links directly to https://artaquest.com/works/'
	);
	$ok(
		false === stripos( $html_404, '/courses' ) && false === stripos( $html_404, 'Browse courses' ),
		'404.php contains no links or labels for retired /courses/'
	);

	// ── 3. Classic footer points to live /works/ (not retired /courses) ──────
	ob_start();
	include $theme_dir . '/templates/footer/index.php';
	$html_footer = (string) ob_get_clean();
	$ok(
		false !== strpos( $html_footer, 'href="https://artaquest.com/works/"' ),
		'templates/footer/index.php Learn column links directly to https://artaquest.com/works/'
	);
	$ok(
		false === stripos( $html_footer, '/courses' ),
		'templates/footer/index.php contains no link to retired /courses'
	);

	// Confirm /works/ itself triggers no redirect in parse_request or legacy hub maps.
	$_SERVER['REQUEST_URI'] = '/works/';
	$works_parse            = $run_hooks( 'parse_request', 1 );
	$works_legacy           = $run_hooks( 'template_redirect', 4 );
	$ok(
		null === $works_parse && null === $works_legacy,
		'/works/ is a live final URL (no redirect in parse_request or legacy hub map)'
	);

	// ── 4. Static source guards ──────────────────────────────────────────────
	$aq_app_src = (string) file_get_contents( $theme_dir . '/includes/aq-app.php' );
	$ok(
		0 === preg_match( "/is_page\\s*\\(\\s*'wishlist'\\s*\\)[^{]*\\{[^}]*\\/playlists\\//s", $aq_app_src ),
		'source guard: aq-app.php wishlist handler does not redirect to /playlists/'
	);

	$total = $passes + $fails;
	echo "wishlist-and-legacy-links: {$passes}/{$total} passed\n";
	exit( 0 === $fails ? 0 : 1 );
}
