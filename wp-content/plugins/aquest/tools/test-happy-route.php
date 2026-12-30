<?php
/**
 * Standalone regression tests for P1 #516 (/happy/ Happy leaderboard route):
 *   1. init hook self-heals a published WP page at slug 'happy' titled 'Happy leaderboard'
 *      and is idempotent on repeat runs.
 *   2. aq_app_route_seo('happy') provides the title and description for crawler/meta layers.
 *   3. 'happy' is indexable (not in aq_app_noindex_page_slugs()) and not redirected by parse_request.
 *   4. Direct loads of /happy/ and /<lang>/happy/ resolve as non-404 app pages with title,
 *      canonical, hreflang alternates, meta description, and crawler-readable SEO fallback HTML.
 *
 *   php wp-content/plugins/aquest/tools/test-happy-route.php   (exit 0 pass, 1 fail)
 */

namespace AQ {
	final class I18n {
		public static $current = 'en';
		public static function current() {
			return self::$current;
		}
		public static function is_locale( $code ) {
			return in_array( strtolower( (string) $code ), array( 'en', 'fr', 'es', 'fa' ), true );
		}
		public static function codes() {
			return array( 'en', 'fr', 'es', 'fa' );
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Post {
		public $ID;
		public $post_name;
		public $post_title;
		public $post_status;
		public $post_type;
		public $post_content;

		public function __construct( array $data ) {
			$this->ID           = (int) ( $data['ID'] ?? 0 );
			$this->post_name    = (string) ( $data['post_name'] ?? '' );
			$this->post_title   = (string) ( $data['post_title'] ?? '' );
			$this->post_status  = (string) ( $data['post_status'] ?? 'publish' );
			$this->post_type    = (string) ( $data['post_type'] ?? 'page' );
			$this->post_content = (string) ( $data['post_content'] ?? '' );
		}
	}

	$GLOBALS['T_ACTIONS']      = array();
	$GLOBALS['T_FILTERS']      = array();
	$GLOBALS['T_OPTIONS']      = array( 'aq_seo_index_cleanup' => 1 );
	$GLOBALS['T_POSTS']        = array();
	$GLOBALS['T_NEXT_ID']      = 100;
	$GLOBALS['T_CURRENT_POST'] = null;
	$GLOBALS['T_IS_404']       = false;
	$GLOBALS['T_REDIRECTS']    = array();

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['T_ACTIONS'][ $tag ][] = array( 'cb' => $cb, 'prio' => (int) $prio );
	}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['T_FILTERS'][ $tag ][] = array( 'cb' => $cb, 'prio' => (int) $prio );
	}
	function add_shortcode( $tag, $cb ) {}
	function remove_action( $tag, $cb, $prio = 10 ) {}
	function apply_filters( $tag, $value ) { return $value; }
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $name ] : $default;
	}
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['T_OPTIONS'][ $name ] = $value;
		return true;
	}
	function get_post( $id = null ) {
		if ( null === $id ) {
			return $GLOBALS['T_CURRENT_POST'];
		}
		return $GLOBALS['T_POSTS'][ (int) $id ] ?? null;
	}
	function get_post_type( $id ) {
		$p = $GLOBALS['T_POSTS'][ (int) $id ] ?? null;
		return $p ? $p->post_type : false;
	}
	function get_post_status( $id ) {
		$p = $GLOBALS['T_POSTS'][ (int) $id ] ?? null;
		return $p ? $p->post_status : false;
	}
	function get_page_by_path( $slug, $output = 'OBJECT', $post_type = 'page' ) {
		foreach ( $GLOBALS['T_POSTS'] as $p ) {
			if ( $p->post_name === $slug && $p->post_type === $post_type ) {
				return $p;
			}
		}
		return null;
	}
	function wp_insert_post( $args ) {
		$id = ++$GLOBALS['T_NEXT_ID'];
		$args['ID'] = $id;
		$GLOBALS['T_POSTS'][ $id ] = new WP_Post( $args );
		return $id;
	}
	function wp_delete_post( $id, $force = false ) {
		unset( $GLOBALS['T_POSTS'][ (int) $id ] );
		return true;
	}
	function is_wp_error( $thing ) { return false; }
	function is_admin() { return false; }
	function is_404() { return (bool) $GLOBALS['T_IS_404']; }
	function is_user_logged_in() { return false; }
	function is_front_page() { return false; }
	function is_singular( $t = '' ) {
		$p = $GLOBALS['T_CURRENT_POST'];
		if ( ! $p ) {
			return false;
		}
		return '' === $t || $p->post_type === $t;
	}
	function is_page( $page = '' ) {
		$p = $GLOBALS['T_CURRENT_POST'];
		if ( ! $p || 'page' !== $p->post_type ) {
			return false;
		}
		if ( '' === $page ) {
			return true;
		}
		if ( is_array( $page ) ) {
			return in_array( $p->post_name, $page, true );
		}
		return (string) $page === $p->post_name;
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
	function get_bloginfo( $show = '' ) { return 'ArtaQuest'; }
	function home_url( $path = '' ) {
		$p    = '/' . ltrim( (string) $path, '/' );
		$lang = \AQ\I18n::current();
		if ( 'en' !== $lang ) {
			$p = '/' . $lang . $p;
		}
		return 'https://artaquest.com' . $p;
	}
	function get_permalink( $post ) {
		if ( $post instanceof WP_Post ) {
			return home_url( '/' . $post->post_name . '/' );
		}
		return home_url( '/' );
	}
	function get_the_excerpt( $post ) { return ''; }
	function get_the_title( $post ) { return $post instanceof WP_Post ? $post->post_title : ''; }
	function has_shortcode( $content, $tag ) { return false !== strpos( (string) $content, '[' . $tag ); }
	function wp_unslash( $v ) { return $v; }
	function wp_parse_url( $url, $comp = -1 ) { return parse_url( $url, $comp ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_safe_redirect( $location, $status = 302 ) {
		$GLOBALS['T_REDIRECTS'][] = array( 'url' => $location, 'status' => (int) $status );
	}
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ) ); }
	function get_userdata( $id ) { return false; }
	function aq_unprefixed_url( $u ) { return $u; }
	function wp_get_document_title() {
		$p = $GLOBALS['T_CURRENT_POST'];
		return ( $p ? $p->post_title : 'Page not found' ) . ' – ArtaQuest';
	}
	function aq_display_mentions( $t ) { return (string) $t; }
	function set_url_scheme( $u, $scheme = null ) { return (string) $u; }
	function get_theme_file_uri( $f = '' ) { return 'https://artaquest.com/wp-content/themes/artaquest-theme/' . ltrim( (string) $f, '/' ); }
	function __( $s, $d = '' ) { return $s; }
	function _n( $s, $p, $n, $d = '' ) { return 1 === (int) $n ? $s : $p; }

	class MockWpdb516 {
		public $prefix = 'wp_';
		public $posts  = 'wp_posts';
		public function prepare( $query, ...$args ) { return (string) $query; }
		public function get_var( $sql ) { return null; }
		public function get_row( $sql ) { return null; }
		public function get_results( $sql ) { return array(); }
	}
	$GLOBALS['wpdb'] = new MockWpdb516();

	$aq_app = dirname( __DIR__, 3 ) . '/themes/artaquest-theme/includes/aq-app.php';
	require_once $aq_app;

	$passes = 0;
	$fails  = 0;
	$ok     = static function ( $cond, $label, $detail = '' ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label" . ( '' !== $detail ? " — $detail" : '' ) . "\n";
		}
	};

	// 1. init hook self-heals the published 'happy' page and is idempotent.
	foreach ( $GLOBALS['T_ACTIONS']['init'] ?? array() as $hook ) {
		if ( $hook['prio'] <= 20 ) {
			call_user_func( $hook['cb'] );
		}
	}
	$happy_page = get_page_by_path( 'happy' );
	$ok( $happy_page instanceof WP_Post, 'init creates published WP page at slug happy' );
	$ok( $happy_page && 'Happy leaderboard' === $happy_page->post_title, 'happy page title is Happy leaderboard' );
	$ok( $happy_page && 'publish' === $happy_page->post_status, 'happy page status is publish' );
	$ok( $happy_page && (int) get_option( 'aq_page_id_happy' ) === $happy_page->ID, 'aq_page_id_happy option caches page ID' );

	$count_before = count( $GLOBALS['T_POSTS'] );
	foreach ( $GLOBALS['T_ACTIONS']['init'] ?? array() as $hook ) {
		if ( $hook['prio'] <= 20 ) {
			call_user_func( $hook['cb'] );
		}
	}
	$ok( count( $GLOBALS['T_POSTS'] ) === $count_before, 'repeat init run is idempotent (no duplicate page)' );

	// 2. aq_app_route_seo('happy') and indexability checks.
	$seo = aq_app_route_seo( 'happy' );
	$ok( is_array( $seo ) && 'Happy leaderboard' === ( $seo[0] ?? '' ), 'aq_app_route_seo(happy) returns Happy leaderboard H1' );
	$ok( is_array( $seo ) && ! empty( $seo[1][0] ), 'aq_app_route_seo(happy) returns non-empty description paragraph' );
	$ok( ! in_array( 'happy', aq_app_noindex_page_slugs(), true ), 'happy is not in aq_app_noindex_page_slugs()' );

	// 3. parse_request legacy redirect map does not hijack /happy/ or /fr/happy/.
	foreach ( array( '/happy/', '/fr/happy/' ) as $uri ) {
		$_SERVER['REQUEST_URI'] = $uri;
		$GLOBALS['T_REDIRECTS'] = array();
		foreach ( $GLOBALS['T_ACTIONS']['parse_request'] ?? array() as $hook ) {
			call_user_func( $hook['cb'] );
		}
		$ok( array() === $GLOBALS['T_REDIRECTS'], "parse_request does not redirect $uri" );
	}

	// 4. Direct load of /happy/ renders non-404 app page with canonical, hreflang, meta, and SEO body.
	\AQ\I18n::$current         = 'en';
	$_SERVER['REQUEST_URI']    = '/happy/';
	$GLOBALS['T_CURRENT_POST'] = $happy_page;
	$GLOBALS['T_IS_404']       = false;

	$ok( aq_app_is_app_page(), '/happy/ is served by the React app template' );
	$ok( ! aq_app_is_dashboard(), '/happy/ is public (not a noindex dashboard route)' );
	$ok( ! aq_app_is_genuine_404(), '/happy/ is not a genuine 404' );

	$body_html = aq_app_seo_html();
	$ok( false !== strpos( $body_html, '<h1>Happy leaderboard</h1>' ), '/happy/ SEO fallback body contains <h1>Happy leaderboard</h1>' );
	$ok( false !== strpos( $body_html, 'happy score' ), '/happy/ SEO fallback body contains leaderboard description' );

	ob_start();
	aq_app_head_meta();
	$head_en = (string) ob_get_clean();
	$ok( false !== strpos( $head_en, '<link rel="canonical" href="https://artaquest.com/happy/" />' ), '/happy/ emits self-canonical link' );
	$ok( false !== strpos( $head_en, '<link rel="alternate" hreflang="x-default" href="https://artaquest.com/happy/" />' ), '/happy/ emits x-default hreflang' );
	$ok( false !== strpos( $head_en, '<link rel="alternate" hreflang="fr" href="https://artaquest.com/fr/happy/" />' ), '/happy/ emits fr hreflang alternate' );
	$ok( false !== strpos( $head_en, '<meta name="description"' ), '/happy/ emits meta description' );
	$ok( false === strpos( $head_en, 'noindex' ), '/happy/ head meta does not emit noindex' );

	// 5. Localized /fr/happy/ emits locale self-canonical and English x-default hreflang.
	\AQ\I18n::$current      = 'fr';
	$_SERVER['REQUEST_URI'] = '/fr/happy/';
	ob_start();
	aq_app_head_meta();
	$head_fr = (string) ob_get_clean();
	$ok( false !== strpos( $head_fr, '<link rel="canonical" href="https://artaquest.com/fr/happy/" />' ), '/fr/happy/ emits locale canonical link' );
	$ok( false !== strpos( $head_fr, '<link rel="alternate" hreflang="x-default" href="https://artaquest.com/happy/" />' ), '/fr/happy/ emits English x-default hreflang' );

	echo "\n$passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
