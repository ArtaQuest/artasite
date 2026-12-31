<?php
/**
 * Standalone regression tests for #603 (SEO/Sitemap):
 *   1. /news/ placeholder page is excluded from wp_sitemaps_posts_query_args for pages,
 *      while /topics/ and /finances/ remain eligible for the page sitemap.
 *   2. Bare /news/ (and localized /<lang>/news/) 301-redirects to home_url('/'), while
 *      /news/<slug>/ detection routes are NOT redirected.
 *   3. /topics/ and /finances/ have aq_app_route_seo() entries, are indexable (not in
 *      aq_app_noindex_page_slugs()), emit crawler prose in aq_app_seo_html(), and emit
 *      meta description, og:description, and twitter:description in aq_app_head_meta().
 *
 *   php wp-content/plugins/aquest/tools/test-seo-sitemap-603.php   (exit 0 pass, 1 fail)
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

	class AQ_Test_Redirect_603 extends \RuntimeException {
		public $url;
		public $status;
		public function __construct( $url, $status ) {
			parent::__construct( 'redirect' );
			$this->url    = (string) $url;
			$this->status = (int) $status;
		}
	}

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
		throw new AQ_Test_Redirect_603( $location, $status );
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

	class MockWpdb603 {
		public $prefix = 'wp_';
		public $posts  = 'wp_posts';
		public function prepare( $query, ...$args ) { return (string) $query; }
		public function get_var( $sql ) { return null; }
		public function get_row( $sql ) { return null; }
		public function get_results( $sql ) { return array(); }
	}
	$GLOBALS['wpdb'] = new MockWpdb603();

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

	// 1. Self-heal pages via init hook.
	foreach ( $GLOBALS['T_ACTIONS']['init'] ?? array() as $hook ) {
		if ( $hook['prio'] <= 20 ) {
			call_user_func( $hook['cb'] );
		}
	}
	$news_page     = get_page_by_path( 'news' );
	$topics_page   = get_page_by_path( 'topics' );
	$finances_page = get_page_by_path( 'finances' );
	$ok( $news_page instanceof WP_Post, 'init self-heals news placeholder page' );
	$ok( $topics_page instanceof WP_Post, 'init self-heals topics page' );
	$ok( $finances_page instanceof WP_Post, 'init self-heals finances page' );

	// 2. wp_sitemaps_posts_query_args excludes 'news' from page sitemap, keeps 'topics' & 'finances'.
	$page_args = array();
	foreach ( $GLOBALS['T_FILTERS']['wp_sitemaps_posts_query_args'] ?? array() as $hook ) {
		$page_args = call_user_func( $hook['cb'], $page_args, 'page' );
	}
	$excluded = (array) ( $page_args['post__not_in'] ?? array() );
	$ok( in_array( $news_page->ID, $excluded, true ), 'wp_sitemaps_posts_query_args excludes news page ID' );
	$ok( ! in_array( $topics_page->ID, $excluded, true ), 'wp_sitemaps_posts_query_args keeps topics page ID' );
	$ok( ! in_array( $finances_page->ID, $excluded, true ), 'wp_sitemaps_posts_query_args keeps finances page ID' );

	$post_args = array();
	foreach ( $GLOBALS['T_FILTERS']['wp_sitemaps_posts_query_args'] ?? array() as $hook ) {
		$post_args = call_user_func( $hook['cb'], $post_args, 'post' );
	}
	$ok( empty( $post_args['post__not_in'] ), 'wp_sitemaps_posts_query_args leaves non-page post types untouched' );

	// 3. Bare /news/ and localized /fa/news/ 301-redirect to home_url('/'), while /news/<slug>/ does not.
	$run_redirects = static function () {
		foreach ( $GLOBALS['T_ACTIONS']['template_redirect'] ?? array() as $hook ) {
			if ( 0 === $hook['prio'] ) {
				call_user_func( $hook['cb'] );
			}
		}
		return null;
	};

	\AQ\I18n::$current         = 'en';
	$_SERVER['REQUEST_URI']    = '/news/';
	$GLOBALS['T_CURRENT_POST'] = $news_page;
	$GLOBALS['T_IS_404']       = false;
	$redir = null;
	try {
		$run_redirects();
	} catch ( AQ_Test_Redirect_603 $e ) {
		$redir = $e;
	}
	$ok( $redir && 301 === $redir->status && 'https://artaquest.com/' === $redir->url, 'bare /news/ 301-redirects to https://artaquest.com/' );

	\AQ\I18n::$current      = 'fa';
	$_SERVER['REQUEST_URI'] = '/fa/news/';
	$redir = null;
	try {
		$run_redirects();
	} catch ( AQ_Test_Redirect_603 $e ) {
		$redir = $e;
	}
	$ok( $redir && 301 === $redir->status && 'https://artaquest.com/fa/' === $redir->url, 'localized /fa/news/ 301-redirects to https://artaquest.com/fa/' );

	\AQ\I18n::$current         = 'en';
	$_SERVER['REQUEST_URI']    = '/news/iran-netloss-e42/';
	$GLOBALS['T_CURRENT_POST'] = null;
	$GLOBALS['T_IS_404']       = true;
	$redir = null;
	try {
		$run_redirects();
	} catch ( AQ_Test_Redirect_603 $e ) {
		$redir = $e;
	}
	$ok( null === $redir, '/news/<slug>/ detection route is not redirected by bare /news/ 301' );

	// 4. /topics/ and /finances/ have aq_app_route_seo(), crawler prose, and meta/OG/Twitter descriptions.
	foreach ( array( 'topics' => $topics_page, 'finances' => $finances_page ) as $slug => $page ) {
		$seo = aq_app_route_seo( $slug );
		$ok( is_array( $seo ) && '' !== trim( (string) ( $seo[0] ?? '' ) ) && '' !== trim( (string) ( $seo[1][0] ?? '' ) ), "aq_app_route_seo($slug) returns non-empty heading and description" );
		$ok( ! in_array( $slug, aq_app_noindex_page_slugs(), true ), "$slug is indexable (not in aq_app_noindex_page_slugs())" );

		\AQ\I18n::$current         = 'en';
		$_SERVER['REQUEST_URI']    = '/' . $slug . '/';
		$GLOBALS['T_CURRENT_POST'] = $page;
		$GLOBALS['T_IS_404']       = false;

		$body = aq_app_seo_html();
		$ok( false !== strpos( $body, '<h1>' ) && false !== strpos( $body, '<p>' ), "/$slug/ aq_app_seo_html() emits <h1> and <p> crawler prose" );

		ob_start();
		aq_app_head_meta();
		$head = (string) ob_get_clean();
		$ok( false !== strpos( $head, '<meta name="description" content="' ), "/$slug/ emits <meta name=\"description\">" );
		$ok( false !== strpos( $head, '<meta property="og:description" content="' ), "/$slug/ emits og:description" );
		$ok( false !== strpos( $head, '<meta name="twitter:description" content="' ), "/$slug/ emits twitter:description" );
		$ok( false !== strpos( $head, '<link rel="canonical" href="https://artaquest.com/' . $slug . '/" />' ), "/$slug/ emits self-canonical link" );
	}

	echo "\n$passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
