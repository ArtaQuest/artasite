<?php
/**
 * Standalone regression tests for #604:
 *   /news/<slug>/ (ArtaNews detections) must emit:
 *   1. Non-empty crawler/no-JS HTML in aq_app_seo_html() with <h1>, provenance, measurements, and /works/ link.
 *   2. NewsArticle + BreadcrumbList JSON-LD in aq-seo-schema.php.
 *   3. Canonical /news/<slug>-e<id>/ URL and registered `aqnews` XML sitemap provider (cold-site safe).
 *
 *   php wp-content/plugins/aquest/tools/test-news-detection-seo.php   (exit 0 pass, 1 fail)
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
		}
	}
	if ( ! class_exists( 'WP_User' ) ) {
		class WP_User {
			public $ID = 0;
			public $user_nicename = '';
			public $user_login = '';
			public $display_name = '';
		}
	}
	if ( ! class_exists( 'WP_Sitemaps_Provider' ) ) {
		abstract class WP_Sitemaps_Provider {
			public $name = '';
			public $object_type = '';
			abstract public function get_url_list( $page_num, $object_subtype = '' );
			abstract public function get_max_num_pages( $object_subtype = '' );
		}
	}

	$GLOBALS['T_ACTIONS']           = array();
	$GLOBALS['T_FILTERS']           = array();
	$GLOBALS['T_SITEMAP_PROVIDERS'] = array();
	$GLOBALS['T_OPTIONS']           = array();
	$GLOBALS['T_IS_404']            = true;
	$GLOBALS['T_POST']              = null;
	$GLOBALS['T_SITEMAP_MAX_URLS']  = 2000;

	class MockWpdb {
		public $prefix = 'wp_';
		public $posts = 'wp_posts';
		public $has_news_table = true;
		public $rows = array();

		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ] ?? '';
				if ( '%d' === $m[0] ) {
					return (string) (int) $v;
				}
				return "'" . str_replace( "'", "\\'", (string) $v ) . "'";
			}, $sql );
		}

		public function get_var( $sql ) {
			if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) {
				if ( $m[1] === $this->prefix . 'aq_news_events' ) {
					return $this->has_news_table ? $m[1] : null;
				}
				return null;
			}
			if ( false !== strpos( $sql, 'SELECT COUNT(*)' ) && false !== strpos( $sql, 'aq_news_events' ) ) {
				$c = 0;
				foreach ( $this->rows as $r ) {
					if ( '' !== (string) ( $r->headline ?? '' ) ) {
						$c++;
					}
				}
				return $c;
			}
			return 0;
		}

		public function get_row( $sql ) {
			if ( false === strpos( $sql, 'aq_news_events' ) ) {
				return null;
			}
			if ( preg_match( '/WHERE id = (\d+)/', $sql, $m ) ) {
				$id = (int) $m[1];
				foreach ( $this->rows as $r ) {
					if ( (int) $r->id === $id ) {
						return $r;
					}
				}
			}
			if ( preg_match( "/WHERE ekey = '([^']+)'/", $sql, $m ) ) {
				$ekey = $m[1];
				foreach ( $this->rows as $r ) {
					if ( (string) $r->ekey === $ekey ) {
						return $r;
					}
				}
			}
			return null;
		}

		public function get_results( $sql ) {
			if ( false === strpos( $sql, 'aq_news_events' ) ) {
				return array();
			}
			$out = array();
			foreach ( $this->rows as $r ) {
				if ( '' !== (string) ( $r->headline ?? '' ) ) {
					$out[] = $r;
				}
			}
			usort( $out, function ( $a, $b ) {
				return (int) $a->id <=> (int) $b->id;
			} );
			$limit  = 2000;
			$offset = 0;
			if ( preg_match( '/LIMIT (\d+) OFFSET (\d+)/', $sql, $m ) ) {
				$limit  = (int) $m[1];
				$offset = (int) $m[2];
			}
			return array_slice( $out, $offset, $limit );
		}
	}

	$GLOBALS['wpdb'] = new MockWpdb();
	$GLOBALS['wp']   = (object) array( 'request' => '' );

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
	function is_user_logged_in() { return false; }
	function is_front_page() { return false; }
	function is_singular( $t = '' ) { return $GLOBALS['T_POST'] instanceof WP_Post; }
	function is_page( $p = '' ) { return false; }
	function is_feed() { return false; }
	function is_robots() { return false; }
	function is_search() { return false; }
	function is_category() { return false; }
	function is_tag() { return false; }
	function is_date() { return false; }
	function is_author() { return false; }
	function wp_doing_ajax() { return false; }
	function wp_doing_cron() { return false; }
	function get_query_var( $k, $d = '' ) { return $d; }
	function get_post( $id = null ) { return $GLOBALS['T_POST']; }
	function get_queried_object() { return $GLOBALS['T_POST']; }
	function get_user_by( $field, $val ) { return false; }
	function get_userdata( $id ) { return false; }
	function get_option( $k, $d = false ) { return $GLOBALS['T_OPTIONS'][ $k ] ?? $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['T_OPTIONS'][ $k ] = $v; return true; }
	function get_bloginfo( $k = '' ) { return 'ArtaQuest'; }
	function wp_get_document_title() { return 'ArtaNews Detection – ArtaQuest'; }
	function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
	function wp_parse_url( $url, $c = -1 ) { return -1 === $c ? parse_url( $url ) : parse_url( $url, $c ); }
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
	function home_url( $path = '' ) { return 'https://artaquest.com/' . ltrim( (string) $path, '/' ); }
	function get_theme_file_uri( $file = '' ) { return 'https://artaquest.com/wp-content/themes/artaquest-theme/' . ltrim( (string) $file, '/' ); }
	function get_theme_file_path( $file = '' ) { return __DIR__ . '/' . ltrim( (string) $file, '/' ); }
	function user_trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
	function set_url_scheme( $url, $scheme = null ) { return $url; }
	function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
	function remove_accents( $s ) { return (string) $s; }
	function sanitize_title( $s ) {
		$s = strtolower( trim( (string) $s ) );
		$s = preg_replace( '/[^a-z0-9]+/', '-', $s );
		return trim( (string) $s, '-' );
	}
	function __( $s, $d = 'default' ) { return (string) $s; }
	function wp_sitemaps_get_max_urls( $object_type = '' ) { return (int) $GLOBALS['T_SITEMAP_MAX_URLS']; }
	function wp_register_sitemap_provider( $name, $provider ) {
		$GLOBALS['T_SITEMAP_PROVIDERS'][ $name ] = $provider;
		return true;
	}

	require_once __DIR__ . '/../../../themes/artaquest-theme/includes/aq-app.php';
	require_once __DIR__ . '/../../../themes/artaquest-theme/includes/aq-seo-schema.php';

	$pass = 0;
	$fail = 0;
	$assert = function ( $cond, $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		}
	};

	// Seed sample detections in mock aq_news_events.
	$det1 = (object) array(
		'id'       => 42,
		'ekey'     => 'quake-us6000tlkl',
		'headline' => 'M5.8 earthquake, Tehran, Iran',
		'detector' => 'quake',
		'place'    => 'Tehran',
		'country'  => 'Iran',
		'first_ts' => 1767100000,
		'last_ts'  => 1767103600,
		'status'   => 'active',
		'measures' => json_encode( array(
			'kind'     => 'earthquake',
			'measures' => array(
				'Magnitude' => 'M5.8',
				'Depth'     => '10 km',
			),
			'source'   => array(
				'name' => 'USGS Earthquake Hazards Program',
				'url'  => 'https://earthquake.usgs.gov/earthquakes/eventpage/us6000tlkl',
			),
		) ),
	);
	$det_xss = (object) array(
		'id'       => 99,
		'ekey'     => 'xss-test',
		'headline' => 'Heat signature <script>alert(1)</script>, Ankara',
		'detector' => 'thermal',
		'place'    => 'Ankara',
		'country'  => 'Turkey',
		'first_ts' => 1767200000,
		'last_ts'  => 0,
		'status'   => 'active',
		'measures' => json_encode( array(
			'measures' => array( 'Power' => '<b>900 MW</b>' ),
			'source'   => array(
				'name' => 'NASA FIRMS',
				'url'  => 'javascript:alert(1)',
			),
		) ),
	);
	$det_empty = (object) array(
		'id'       => 100,
		'ekey'     => 'empty-headline',
		'headline' => '',
		'detector' => 'price',
		'place'    => '',
		'country'  => '',
		'first_ts' => 1767200000,
		'last_ts'  => 1767200000,
		'status'   => 'active',
		'measures' => '{}',
	);
	$GLOBALS['wpdb']->rows = array( $det1, $det_xss, $det_empty );

	// 1. Crawler/no-JS HTML for a valid detection (/news/m5-8-earthquake-tehran-iran-e42/).
	$_SERVER['REQUEST_URI'] = '/news/m5-8-earthquake-tehran-iran-e42/';
	$html = aq_app_seo_html();
	$assert( '' !== $html, 'aq_app_seo_html() returns non-empty HTML for valid detection' );
	$assert( false !== strpos( $html, '<h1>M5.8 earthquake, Tehran, Iran</h1>' ), 'aq_app_seo_html() includes <h1> headline' );
	$assert( false !== strpos( $html, 'USGS Earthquake Hazards Program' ), 'aq_app_seo_html() includes instrument source name' );
	$assert( false !== strpos( $html, 'https://earthquake.usgs.gov/earthquakes/eventpage/us6000tlkl' ), 'aq_app_seo_html() links https provenance URL' );
	$assert( false !== strpos( $html, 'Tehran, Iran' ), 'aq_app_seo_html() includes place/country' );
	$assert( false !== strpos( $html, 'M5.8' ) && false !== strpos( $html, '10 km' ), 'aq_app_seo_html() includes instrument measurements' );
	$assert( false !== strpos( $html, 'href="https://artaquest.com/works/"' ), 'aq_app_seo_html() links back to /works/' );

	// 2. NewsArticle + BreadcrumbList JSON-LD in aq-seo-schema.php.
	ob_start();
	foreach ( $GLOBALS['T_ACTIONS']['wp_head'] ?? array() as $hook ) {
		if ( is_callable( $hook['cb'] ) && $hook['cb'] !== 'aq_app_head_meta' ) {
			( $hook['cb'] )();
		}
	}
	$schema_out = ob_get_clean();
	$assert(
		(bool) preg_match( '#<script type="application/ld\+json">(.*?)</script>#s', $schema_out, $jm ),
		'aq-seo-schema.php emits JSON-LD script block on /news/<slug>/'
	);
	$graph = isset( $jm[1] ) ? json_decode( $jm[1], true ) : null;
	$nodes = is_array( $graph['@graph'] ?? null ) ? $graph['@graph'] : array();
	$news_node = null;
	$bc_node   = null;
	foreach ( $nodes as $n ) {
		if ( ( $n['@type'] ?? '' ) === 'NewsArticle' ) {
			$news_node = $n;
		}
		if ( ( $n['@type'] ?? '' ) === 'BreadcrumbList' ) {
			$bc_node = $n;
		}
	}
	$assert( is_array( $news_node ), 'JSON-LD @graph includes NewsArticle node' );
	$assert( ( $news_node['headline'] ?? '' ) === 'M5.8 earthquake, Tehran, Iran', 'NewsArticle headline matches detection' );
	$assert( ( $news_node['url'] ?? '' ) === 'https://artaquest.com/news/m5-8-earthquake-tehran-iran-e42/', 'NewsArticle url is canonical' );
	$assert( ( $news_node['datePublished'] ?? '' ) === gmdate( 'c', 1767100000 ), 'NewsArticle datePublished matches first_ts' );
	$assert( ( $news_node['dateModified'] ?? '' ) === gmdate( 'c', 1767103600 ), 'NewsArticle dateModified matches last_ts' );
	$assert( ( $news_node['contentLocation']['name'] ?? '' ) === 'Tehran, Iran', 'NewsArticle contentLocation names place' );
	$assert( ( $news_node['isBasedOn'] ?? '' ) === 'https://earthquake.usgs.gov/earthquakes/eventpage/us6000tlkl', 'NewsArticle isBasedOn carries provenance URL' );
	$assert( is_array( $bc_node ) && count( $bc_node['itemListElement'] ?? array() ) === 3, 'JSON-LD @graph includes 3-item BreadcrumbList' );
	$assert(
		( $bc_node['itemListElement'][1]['item'] ?? '' ) === 'https://artaquest.com/works/',
		'BreadcrumbList middle crumb points to /works/ (never redirecting /news/)'
	);
	$assert(
		( $bc_node['itemListElement'][2]['item'] ?? '' ) === 'https://artaquest.com/news/m5-8-earthquake-tehran-iran-e42/',
		'BreadcrumbList leaf crumb points to canonical detection URL'
	);

	// 3. Canonical URL for legacy ekey path resolves to canonical -e<id> URL.
	$_SERVER['REQUEST_URI'] = '/news/quake-us6000tlkl/';
	$GLOBALS['wp']->request = 'news/quake-us6000tlkl';
	ob_start();
	aq_app_head_meta();
	$head_out = ob_get_clean();
	$assert(
		false !== strpos( $head_out, '<link rel="canonical" href="https://artaquest.com/news/m5-8-earthquake-tehran-iran-e42/" />' ),
		'aq_app_head_meta() canonicalizes legacy ekey URL to /news/<slug>-e<id>/'
	);

	// 4. XSS escaping and javascript: provenance URL rejection.
	$_SERVER['REQUEST_URI'] = '/news/heat-signature-e99/';
	$html_xss = aq_app_seo_html();
	$assert( false === strpos( $html_xss, '<script>' ), 'aq_app_seo_html() escapes HTML in headline' );
	$assert( false === strpos( $html_xss, '<b>900 MW</b>' ), 'aq_app_seo_html() escapes HTML in measurement values' );
	$assert( false === strpos( $html_xss, 'javascript:' ), 'aq_app_seo_html() refuses javascript: provenance URL' );
	$assert( false !== strpos( $html_xss, 'NASA FIRMS' ), 'aq_app_seo_html() still renders source name when URL is unsafe' );

	// 5. Missing detection stays empty (no fabricated content on 404).
	$_SERVER['REQUEST_URI'] = '/news/does-not-exist-e99999/';
	$assert( '' === aq_app_seo_html(), 'aq_app_seo_html() returns empty string for nonexistent detection' );

	// 6. Sitemap provider registration & behavior.
	foreach ( $GLOBALS['T_ACTIONS']['init'] ?? array() as $hook ) {
		if ( is_callable( $hook['cb'] ) ) {
			// Only run sitemap registration closures (avoid unrelated init hooks needing full WP).
			$ref = new ReflectionFunction( $hook['cb'] );
			if ( $ref->getStartLine() > 2900 ) {
				( $hook['cb'] )();
			}
		}
	}
	$assert( isset( $GLOBALS['T_SITEMAP_PROVIDERS']['aqnews'] ), 'aqnews sitemap provider is registered on init' );
	$provider = $GLOBALS['T_SITEMAP_PROVIDERS']['aqnews'];
	$assert( $provider->name === 'aqnews', 'aqnews provider name is hyphen-free' );
	$assert( $provider->get_max_num_pages() === 1, 'aqnews reports 1 page for 2 non-empty detections' );
	$urls = $provider->get_url_list( 1 );
	$assert( count( $urls ) === 2, 'aqnews skips rows with empty headline' );
	$assert(
		( $urls[0]['loc'] ?? '' ) === 'https://artaquest.com/news/m5-8-earthquake-tehran-iran-e42/',
		'aqnews first URL matches canonical detection URL'
	);
	$assert(
		( $urls[0]['lastmod'] ?? '' ) === gmdate( 'c', 1767103600 ),
		'aqnews lastmod uses last_ts when set'
	);
	$assert(
		( $urls[1]['lastmod'] ?? '' ) === gmdate( 'c', 1767200000 ),
		'aqnews lastmod falls back to first_ts when last_ts is 0'
	);

	// 7. Cold site without aq_news_events table reports 0 pages and empty URL list.
	$GLOBALS['wpdb']->has_news_table = false;
	$cold_provider = new AQ_Sitemap_News();
	$assert( $cold_provider->get_max_num_pages() === 0, 'AQ_Sitemap_News reports 0 pages when table does not exist' );
	$assert( $cold_provider->get_url_list( 1 ) === array(), 'AQ_Sitemap_News returns [] when table does not exist' );

	if ( $fail > 0 ) {
		fwrite( STDERR, "test-news-detection-seo.php: {$pass} passed, {$fail} failed\n" );
		exit( 1 );
	}
	echo "test-news-detection-seo.php: {$pass} passed\n";
	exit( 0 );
}
