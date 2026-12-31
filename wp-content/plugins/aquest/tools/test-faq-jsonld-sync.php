<?php
/**
 * Standalone regression tests for #608:
 *   1. aq_faq_items() in wp-content/themes/artaquest-theme/includes/aq-app.php stays in
 *      exact byte-for-byte lockstep with SECTIONS in artaquest-web/src/pages/FaqContact.tsx.
 *   2. /faq-contact/ emits exactly one FAQPage JSON-LD node via aq-seo-schema.php, whose
 *      mainEntity matches aq_faq_items() / FaqContact.tsx verbatim.
 *   3. Non-FAQ pages emit zero FAQPage JSON-LD nodes.
 *   4. FaqContact.tsx does not inject a duplicate client-side FAQPage JSON-LD <script>.
 *
 *   php wp-content/plugins/aquest/tools/test-faq-jsonld-sync.php   (exit 0 pass, 1 fail)
 */

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_PAGE']           = '';
	$GLOBALS['T_WP_HEAD_SCHEMA'] = array();
	$GLOBALS['T_CAPTURE_SCHEMA'] = false;

	class MockFaqWpdb {
		public $prefix = 'wp_';
		public function prepare( $query, ...$args ) {
			return (string) $query;
		}
		public function get_var( $sql ) {
			return null;
		}
		public function get_row( $sql ) {
			return null;
		}
		public function get_results( $sql ) {
			return array();
		}
	}
	$GLOBALS['wpdb'] = new MockFaqWpdb();

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		if ( 'wp_head' === $tag && ! empty( $GLOBALS['T_CAPTURE_SCHEMA'] ) ) {
			$GLOBALS['T_WP_HEAD_SCHEMA'][] = $cb;
		}
	}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {}
	function add_shortcode( $tag, $cb ) {}
	function remove_action( $tag, $cb, $prio = 10 ) {}
	function get_option( $k, $d = false ) { return $d; }
	function get_user_by( $field, $val ) { return false; }
	function get_userdata( $id ) { return false; }
	function get_user_meta( $id, $k, $single = false ) { return ''; }
	function is_admin() { return false; }
	function is_404() { return false; }
	function is_user_logged_in() { return false; }
	function is_front_page() { return false; }
	function is_singular( $t = '' ) { return false; }
	function is_page( $p = '' ) { return '' !== $p && $GLOBALS['T_PAGE'] === $p; }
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
	function get_post( $id = null ) { return null; }
	function get_permalink( $p = null ) { return 'https://artaquest.com/'; }
	function get_the_title( $p = null ) { return ''; }
	function wp_unslash( $v ) { return $v; }
	function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9-]+/', '-', trim( (string) $s ) ) ); }
	function home_url( $path = '' ) { return 'https://artaquest.com/' . ltrim( (string) $path, '/' ); }
	function user_trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
	function get_theme_file_uri( $file = '' ) { return 'https://artaquest.com/wp-content/themes/artaquest-theme/' . ltrim( (string) $file, '/' ); }
	function set_url_scheme( $url, $scheme = null ) {
		$url = (string) $url;
		if ( 'https' === $scheme ) {
			return preg_replace( '#^http://#i', 'https://', $url );
		}
		return $url;
	}
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function __( $s, $d = '' ) { return $s; }
	function wp_json_encode( $data, $opts = 0 ) { return json_encode( $data, $opts ); }
	function absint( $v ) { return abs( (int) $v ); }

	$repo_root = dirname( __DIR__, 4 );
	$app_file  = $repo_root . '/wp-content/themes/artaquest-theme/includes/aq-app.php';
	$seo_file  = $repo_root . '/wp-content/themes/artaquest-theme/includes/aq-seo-schema.php';
	$tsx_file  = $repo_root . '/artaquest-web/src/pages/FaqContact.tsx';

	require_once $app_file;
	$GLOBALS['T_CAPTURE_SCHEMA'] = true;
	require_once $seo_file;
	$GLOBALS['T_CAPTURE_SCHEMA'] = false;

	$pass = 0;
	$fail = 0;
	$ok   = function ( $cond, $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL: $msg\n";
		}
	};

	// 1. Parse SECTIONS from FaqContact.tsx and compare with aq_faq_items().
	$tsx = file_get_contents( $tsx_file );
	$ok( false !== $tsx && '' !== $tsx, 'FaqContact.tsx is readable' );

	$sections_block = '';
	if ( preg_match( '/const\s+SECTIONS\s*:\s*Section\[\]\s*=\s*\[(.*?)\n\];/s', (string) $tsx, $sm ) ) {
		$sections_block = $sm[1];
	}
	$ok( '' !== $sections_block, 'located SECTIONS array in FaqContact.tsx' );

	$tsx_items = array();
	$pair_re   = '/\{\s*q\s*:\s*("(?:\\\\.|[^"\\\\])*")\s*,\s*a\s*:\s*("(?:\\\\.|[^"\\\\])*")\s*\}/s';
	if ( preg_match_all( $pair_re, $sections_block, $matches, PREG_SET_ORDER ) ) {
		foreach ( $matches as $m ) {
			$q = json_decode( $m[1], true );
			$a = json_decode( $m[2], true );
			if ( is_string( $q ) && is_string( $a ) ) {
				$tsx_items[] = array( $q, $a );
			}
		}
	}

	$php_items = aq_faq_items();
	$ok( count( $tsx_items ) >= 25, 'FaqContact.tsx has at least 25 Q&As (got ' . count( $tsx_items ) . ')' );
	$ok( count( $php_items ) === count( $tsx_items ), 'aq_faq_items() count (' . count( $php_items ) . ') matches FaqContact.tsx (' . count( $tsx_items ) . ')' );

	$seen_q = array();
	$limit  = min( count( $php_items ), count( $tsx_items ) );
	for ( $i = 0; $i < $limit; $i++ ) {
		$pq = (string) ( $php_items[ $i ][0] ?? '' );
		$pa = (string) ( $php_items[ $i ][1] ?? '' );
		$tq = $tsx_items[ $i ][0];
		$ta = $tsx_items[ $i ][1];
		$ok( $pq === $tq, "FAQ #$i question matches verbatim (PHP: '$pq' vs TSX: '$tq')" );
		$ok( $pa === $ta, "FAQ #$i answer matches verbatim for '$tq'" );
		$ok( ! isset( $seen_q[ $tq ] ), "FAQ #$i question '$tq' is unique" );
		$seen_q[ $tq ] = true;
	}

	// 2. Render aq-seo-schema.php on /faq-contact/ and verify exactly one FAQPage node.
	$ok( count( $GLOBALS['T_WP_HEAD_SCHEMA'] ) === 1, 'aq-seo-schema.php registers one wp_head callback' );

	$render_schema = function ( $page_slug, $uri ) {
		$GLOBALS['T_PAGE']      = $page_slug;
		$_SERVER['REQUEST_URI'] = $uri;
		ob_start();
		foreach ( $GLOBALS['T_WP_HEAD_SCHEMA'] as $cb ) {
			$cb();
		}
		return (string) ob_get_clean();
	};

	$faq_html = $render_schema( 'faq-contact', '/faq-contact/' );
	preg_match_all( '#<script\s+type="application/ld\+json">(.*?)</script>#s', $faq_html, $ld_blocks );
	$ok( count( $ld_blocks[1] ) === 1, '/faq-contact/ emits exactly one JSON-LD script block (got ' . count( $ld_blocks[1] ) . ')' );

	$graph     = json_decode( (string) ( $ld_blocks[1][0] ?? '' ), true );
	$ok( is_array( $graph ) && isset( $graph['@graph'] ) && is_array( $graph['@graph'] ), '/faq-contact/ JSON-LD decodes to a valid @graph' );

	$faq_nodes = array();
	if ( is_array( $graph['@graph'] ?? null ) ) {
		foreach ( $graph['@graph'] as $node ) {
			$type = $node['@type'] ?? '';
			if ( 'FAQPage' === $type || ( is_array( $type ) && in_array( 'FAQPage', $type, true ) ) ) {
				$faq_nodes[] = $node;
			}
		}
	}
	$ok( count( $faq_nodes ) === 1, '/faq-contact/ @graph contains exactly one FAQPage node (got ' . count( $faq_nodes ) . ')' );

	$main_entity = $faq_nodes[0]['mainEntity'] ?? array();
	$ok( is_array( $main_entity ) && count( $main_entity ) === count( $tsx_items ), 'FAQPage mainEntity count matches FaqContact.tsx (' . count( $main_entity ) . ' vs ' . count( $tsx_items ) . ')' );
	for ( $i = 0; $i < min( count( $main_entity ), count( $tsx_items ) ); $i++ ) {
		$ok(
			( $main_entity[ $i ]['@type'] ?? '' ) === 'Question'
			&& ( $main_entity[ $i ]['name'] ?? '' ) === $tsx_items[ $i ][0]
			&& ( $main_entity[ $i ]['acceptedAnswer']['@type'] ?? '' ) === 'Answer'
			&& ( $main_entity[ $i ]['acceptedAnswer']['text'] ?? '' ) === $tsx_items[ $i ][1],
			"FAQPage JSON-LD mainEntity[$i] matches FaqContact.tsx verbatim"
		);
	}

	// 3. Non-FAQ page emits zero FAQPage nodes.
	$about_html = $render_schema( 'about', '/about/' );
	preg_match_all( '#<script\s+type="application/ld\+json">(.*?)</script>#s', $about_html, $about_blocks );
	$about_graph = json_decode( (string) ( $about_blocks[1][0] ?? '' ), true );
	$about_faq   = 0;
	if ( is_array( $about_graph['@graph'] ?? null ) ) {
		foreach ( $about_graph['@graph'] as $node ) {
			$type = $node['@type'] ?? '';
			if ( 'FAQPage' === $type || ( is_array( $type ) && in_array( 'FAQPage', $type, true ) ) ) {
				$about_faq++;
			}
		}
	}
	$ok( 0 === $about_faq, '/about/ emits zero FAQPage nodes (got ' . $about_faq . ')' );

	// 4. FaqContact.tsx must not inject a duplicate client-side FAQPage JSON-LD <script>.
	$ok( false === strpos( (string) $tsx, 'aq-faq-schema' ), 'FaqContact.tsx does not inject #aq-faq-schema' );
	$ok( false === strpos( (string) $tsx, 'application/ld+json' ), 'FaqContact.tsx does not inject application/ld+json script' );
	$ok( ! preg_match( '/["\']@type["\']\s*:\s*["\']FAQPage["\']/', (string) $tsx ), 'FaqContact.tsx does not emit client-side @type FAQPage' );

	echo "test-faq-jsonld-sync: $pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
