<?php
/**
 * Standalone regression tests for #517:
 *   /arta/ (ArtaProfile) must not return HTTP 404, noindex, or trigger WordPress's
 *   redirect_guess_404_permalink prefix match (e.g. /arta -> /artaillustration/).
 *
 *   php wp-content/plugins/aquest/tools/test-arta-route.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	if ( ! class_exists( 'WP_Post' ) ) {
		class WP_Post {
			public $ID = 0;
			public $post_name = '';
			public $post_title = '';
			public $post_type = 'page';
			public $post_status = 'publish';
			public $post_content = '';
			public function __construct( array $data = array() ) {
				foreach ( $data as $k => $v ) {
					$this->$k = $v;
				}
			}
		}
	}

	$GLOBALS['T_ACTIONS']     = array();
	$GLOBALS['T_FILTERS']     = array();
	$GLOBALS['T_OPTIONS']     = array();
	$GLOBALS['T_PAGES']       = array();
	$GLOBALS['T_NEXT_ID']     = 100;
	$GLOBALS['T_STATUS_CODE'] = null;
	$GLOBALS['T_IS_404']      = true;
	$GLOBALS['T_LOGGED_IN']   = false;
	$GLOBALS['T_POST']        = null;

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['T_ACTIONS'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio );
	}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['T_FILTERS'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio );
	}
	function add_shortcode( $tag, $cb ) {}
	function remove_action( $tag, $cb, $prio = 10 ) {}
	function is_admin() { return false; }
	function is_404() { return (bool) $GLOBALS['T_IS_404']; }
	function is_user_logged_in() { return (bool) $GLOBALS['T_LOGGED_IN']; }
	function is_front_page() { return false; }
	function is_singular( $t = '' ) { return $GLOBALS['T_POST'] instanceof WP_Post; }
	function is_page( $p = '' ) {
		if ( ! ( $GLOBALS['T_POST'] instanceof WP_Post ) ) {
			return false;
		}
		if ( '' === $p ) {
			return true;
		}
		$slug = $GLOBALS['T_POST']->post_name;
		return is_array( $p ) ? in_array( $slug, $p, true ) : ( $slug === (string) $p );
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
	function status_header( $code ) { $GLOBALS['T_STATUS_CODE'] = (int) $code; }
	function nocache_headers() {}
	function get_query_var( $k, $d = '' ) { return $d; }
	function get_post( $id = null ) {
		if ( null === $id ) {
			return $GLOBALS['T_POST'];
		}
		return $GLOBALS['T_PAGES'][ (int) $id ] ?? null;
	}
	function get_post_type( $id = null ) {
		$p = get_post( $id );
		return $p instanceof WP_Post ? $p->post_type : false;
	}
	function get_post_status( $id = null ) {
		$p = get_post( $id );
		return $p instanceof WP_Post ? $p->post_status : false;
	}
	function get_page_by_path( $slug ) {
		foreach ( $GLOBALS['T_PAGES'] as $p ) {
			if ( $p->post_name === $slug && 'publish' === $p->post_status ) {
				return $p;
			}
		}
		return null;
	}
	function wp_insert_post( $args ) {
		$id = ++$GLOBALS['T_NEXT_ID'];
		$GLOBALS['T_PAGES'][ $id ] = new WP_Post(
			array(
				'ID'           => $id,
				'post_name'    => (string) ( $args['post_name'] ?? '' ),
				'post_title'   => (string) ( $args['post_title'] ?? '' ),
				'post_type'    => (string) ( $args['post_type'] ?? 'page' ),
				'post_status'  => (string) ( $args['post_status'] ?? 'publish' ),
				'post_content' => (string) ( $args['post_content'] ?? '' ),
			)
		);
		return $id;
	}
	function wp_delete_post( $id, $force = false ) {
		unset( $GLOBALS['T_PAGES'][ (int) $id ] );
		return true;
	}
	function is_wp_error( $v ) { return false; }
	function get_option( $k, $default = false ) {
		return array_key_exists( $k, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $k ] : $default;
	}
	function update_option( $k, $v, $autoload = null ) {
		$GLOBALS['T_OPTIONS'][ $k ] = $v;
		return true;
	}
	function get_permalink( $post = null ) {
		$p = $post instanceof WP_Post ? $post : $GLOBALS['T_POST'];
		return $p instanceof WP_Post ? home_url( '/' . $p->post_name . '/' ) : home_url( '/' );
	}
	function get_bloginfo( $show = '' ) { return 'ArtaQuest'; }
	function home_url( $path = '' ) { return 'https://artaquest.com' . ( $path && $path[0] === '/' ? $path : '/' . ltrim( (string) $path, '/' ) ); }
	function wp_unslash( $v ) { return $v; }
	function wp_parse_url( $url, $comp = -1 ) { return parse_url( $url, $comp ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ) ); }
	function get_userdata( $id ) { return false; }
	function aq_unprefixed_url( $u ) { return $u; }
	function wp_get_document_title() { return 'Arta – ArtaQuest'; }
	function aq_display_mentions( $t ) { return (string) $t; }
	function set_url_scheme( $u, $scheme = null ) { return (string) $u; }
	function get_theme_file_uri( $f = '' ) { return 'https://artaquest.com/wp-content/themes/artaquest-theme/' . ltrim( (string) $f, '/' ); }
	function __( $s, $d = '' ) { return $s; }
	function _n( $s, $p, $n, $d = '' ) { return $n === 1 ? $s : $p; }
	function has_shortcode( $c, $tag ) { return false; }

	class MockWpdb517 {
		public $prefix = 'wp_';
		public function prepare( $query, ...$args ) { return $query; }
		public function get_var( $sql ) { return null; }
		public function get_row( $sql ) { return null; }
	}
	$GLOBALS['wpdb'] = new MockWpdb517();

	$theme_dir = dirname( __DIR__, 3 ) . '/themes/artaquest-theme';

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

	require_once dirname( __DIR__ ) . '/src/I18n.php';
	require_once $theme_dir . '/includes/aq-app.php';

	// 1. Self-heal creates published WP page at slug 'arta' on init priority 20.
	foreach ( $GLOBALS['T_ACTIONS']['init'] ?? array() as $hook ) {
		if ( $hook['prio'] === 20 ) {
			( $hook['cb'] )();
		}
	}
	$arta_id   = (int) get_option( 'aq_page_id_arta', 0 );
	$arta_page = $arta_id ? get_post( $arta_id ) : null;
	$ok( $arta_page instanceof WP_Post && 'arta' === $arta_page->post_name && 'Arta' === $arta_page->post_title && 'publish' === $arta_page->post_status, 'init self-heals published WP page for /arta/ with title Arta' );

	// 2. aq_app_is_arta_path() matches /arta, /arta/, and valid non-en locale prefixes (case-insensitively), rejects invalid ones.
	foreach ( array( '/arta', '/arta/', '/ARTA/', '/fa/arta/', '/FA/ARTA/', '/zh-tw/arta/' ) as $good_uri ) {
		$_SERVER['REQUEST_URI'] = $good_uri;
		$ok( aq_app_is_arta_path() === true, "aq_app_is_arta_path() matches $good_uri" );
	}
	foreach ( array( '/en/arta/', '/EN/arta/', '/zz/arta/', '/foo/arta/', '/arta/sub/', '/artacast/', '/artaillustration/' ) as $bad_uri ) {
		$_SERVER['REQUEST_URI'] = $bad_uri;
		$ok( aq_app_is_arta_path() === false, "aq_app_is_arta_path() rejects $bad_uri" );
	}

	// 3. Soft-route fallback when is_404() is true: /arta/ and /fa/arta/ are not genuine 404s,
	//    return HTTP 200, are not noindexed, and block redirect_guess_404_permalink.
	foreach ( array( '/arta/', '/fa/arta/' ) as $uri ) {
		$_SERVER['REQUEST_URI']   = $uri;
		$GLOBALS['T_IS_404']      = true;
		$GLOBALS['T_POST']        = null;
		$GLOBALS['T_STATUS_CODE'] = null;

		$ok( aq_app_is_genuine_404() === false, "$uri is not a genuine 404" );

		foreach ( $GLOBALS['T_ACTIONS']['template_redirect'] ?? array() as $hook ) {
			if ( $hook['prio'] === 6 ) {
				( $hook['cb'] )();
			}
		}
		$ok( $GLOBALS['T_STATUS_CODE'] === 200, "template_redirect sets HTTP 200 for $uri" );

		$do_guess = true;
		foreach ( $GLOBALS['T_FILTERS']['do_redirect_guess_404_permalink'] ?? array() as $hook ) {
			$do_guess = ( $hook['cb'] )( $do_guess );
		}
		$ok( $do_guess === false, "do_redirect_guess_404_permalink returns false for $uri" );

		$robots = array( 'max-image-preview' => 'large' );
		foreach ( $GLOBALS['T_FILTERS']['wp_robots'] ?? array() as $hook ) {
			$robots = ( $hook['cb'] )( $robots );
		}
		$ok( empty( $robots['noindex'] ), "wp_robots does not noindex $uri" );

		$title_parts = array( 'title' => 'Page not found' );
		foreach ( $GLOBALS['T_FILTERS']['document_title_parts'] ?? array() as $hook ) {
			$title_parts = ( $hook['cb'] )( $title_parts );
		}
		$ok( $title_parts['title'] === 'Arta', "document_title_parts sets title Arta for $uri" );
	}

	// 4. Unrelated 404 stays genuine 404, noindexed, and does not disable guess-redirect.
	$_SERVER['REQUEST_URI']   = '/zz/arta/';
	$GLOBALS['T_IS_404']      = true;
	$GLOBALS['T_POST']        = null;
	$GLOBALS['T_STATUS_CODE'] = null;
	$ok( aq_app_is_genuine_404() === true, '/zz/arta/ stays genuine 404' );
	foreach ( $GLOBALS['T_ACTIONS']['template_redirect'] ?? array() as $hook ) {
		if ( $hook['prio'] === 6 ) {
			( $hook['cb'] )();
		}
	}
	$ok( $GLOBALS['T_STATUS_CODE'] !== 200, 'template_redirect does not set HTTP 200 for /zz/arta/' );
	$do_guess = true;
	foreach ( $GLOBALS['T_FILTERS']['do_redirect_guess_404_permalink'] ?? array() as $hook ) {
		$do_guess = ( $hook['cb'] )( $do_guess );
	}
	$ok( $do_guess === true, 'do_redirect_guess_404_permalink untouched for unrelated 404' );

	// 5. SEO fallback HTML and head meta on /arta/ (both soft-route and page-backed).
	$_SERVER['REQUEST_URI'] = '/arta/';
	$GLOBALS['T_IS_404']    = true;
	$GLOBALS['T_POST']      = null;

	$seo = aq_app_route_seo( 'arta' );
	$ok( is_array( $seo ) && $seo[0] === 'Arta' && ! empty( $seo[1][0] ), 'aq_app_route_seo("arta") returns heading and summary' );

	$seo_html = aq_app_seo_html();
	$ok( strpos( $seo_html, '<h1>Arta</h1>' ) !== false && strpos( $seo_html, 'Sagittarius' ) !== false, 'aq_app_seo_html() renders Arta character-bible summary in soft-route mode' );

	ob_start();
	aq_app_head_meta();
	$head = (string) ob_get_clean();
	$ok( strpos( $head, '<meta name="description" content="Meet Arta,' ) !== false, 'aq_app_head_meta() emits meta description for /arta/' );
	$ok( strpos( $head, '<link rel="canonical" href="https://artaquest.com/arta/" />' ) !== false, 'aq_app_head_meta() emits canonical https://artaquest.com/arta/' );
	$ok( strpos( $head, '<meta property="og:title" content="Arta' ) !== false, 'aq_app_head_meta() emits og:title for /arta/' );

	echo "\nTotal: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
