<?php
/**
 * Standalone regression tests for P1 #436:
 *   1. aq_brand_svg() does not throw PHP 8 ValueError on linearGradient offset percentages
 *      (which caused HTTP 500 on /?s=test and all classic WP templates calling get_header()).
 *   2. /listen/{id}/ soft route resolves published aq_tracks rows, sends HTTP 200, sets
 *      document title & SEO fallback HTML, and keeps draft/nonexistent/malformed IDs on 404.
 *
 *   php wp-content/plugins/aquest/tools/test-listen-search.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_ACTIONS']     = array();
	$GLOBALS['T_FILTERS']     = array();
	$GLOBALS['T_STATUS_CODE'] = null;
	$GLOBALS['T_IS_404']      = true;
	$GLOBALS['T_LOGGED_IN']   = false;
	$GLOBALS['T_USERS']       = array(
		138324856 => (object) array(
			'ID'            => 138324856,
			'user_nicename' => 'artaceo',
			'display_name'  => 'Arash',
		),
	);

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
	function is_singular( $t = '' ) { return false; }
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
	function status_header( $code ) { $GLOBALS['T_STATUS_CODE'] = (int) $code; }
	function nocache_headers() {}
	function get_query_var( $k, $d = '' ) { return $d; }
	function get_post() { return null; }
	function get_bloginfo( $show = '' ) { return 'ArtaQuest'; }
	function home_url( $path = '' ) { return 'https://artaquest.com' . ( $path && $path[0] === '/' ? $path : '/' . ltrim( (string) $path, '/' ) ); }
	function wp_unslash( $v ) { return $v; }
	function wp_parse_url( $url, $comp = -1 ) { return parse_url( $url, $comp ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ) ); }
	function get_userdata( $id ) { return $GLOBALS['T_USERS'][ (int) $id ] ?? false; }
	function aq_unprefixed_url( $u ) { return $u; }
	function wp_get_document_title() { return 'Enma Daio vs Susanoo'; }
	function aq_display_mentions( $t ) { return (string) $t; }
	function set_url_scheme( $u, $scheme = null ) { return (string) $u; }
	function get_theme_file_uri( $f = '' ) { return 'https://artaquest.com/wp-content/themes/artaquest-theme/' . ltrim( (string) $f, '/' ); }
	function __( $s, $d = '' ) { return $s; }
	function _n( $s, $p, $n, $d = '' ) { return $n === 1 ? $s : $p; }

	class MockWpdb436 {
		public $prefix = 'wp_';
		public $tracks = array();
		public function prepare( $query, ...$args ) {
			$i = 0;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ] ?? '';
				return $m[0] === '%d' ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
			}, $query );
		}
		public function get_var( $sql ) {
			if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) {
				return $m[1] === 'wp_aq_tracks' ? 'wp_aq_tracks' : null;
			}
			return null;
		}
		public function get_row( $sql ) {
			if ( preg_match( "/WHERE id = (\\d+) AND status = 'published'/", $sql, $m ) ) {
				$id = (int) $m[1];
				if ( isset( $this->tracks[ $id ] ) && $this->tracks[ $id ]->status === 'published' ) {
					return $this->tracks[ $id ];
				}
			}
			return null;
		}
	}

	$wpdb = new MockWpdb436();
	$wpdb->tracks[5] = (object) array(
		'id'          => 5,
		'author_id'   => 138324856,
		'slug'        => 'day-9-japanese-track-5',
		'title'       => 'Enma Daio vs Susanoo',
		'kind'        => 'music',
		'seconds'     => 180,
		'summary'     => 'Mythological shamisen rock track.',
		'audio_url'   => 'https://artaquest.com/wp-content/uploads/aq-releases/5/audio.wav',
		'audio_mime'  => 'audio/wav',
		'cover'       => 'https://artaquest.com/wp-content/uploads/aq-releases/5/cover.jpg',
		'status'      => 'published',
		'track_state' => 'live',
		'play_count'  => 9,
		'created'     => 1798327134,
		'updated'     => 1798327134,
	);
	$wpdb->tracks[6] = (object) array(
		'id'          => 6,
		'author_id'   => 138324856,
		'slug'        => 'unpublished-draft',
		'title'       => 'Secret Draft',
		'kind'        => 'music',
		'seconds'     => 60,
		'summary'     => 'Draft track.',
		'audio_url'   => '',
		'audio_mime'  => '',
		'cover'       => '',
		'status'      => 'draft',
		'track_state' => 'queued',
		'play_count'  => 0,
		'created'     => 1798327135,
		'updated'     => 1798327135,
	);
	$GLOBALS['wpdb'] = $wpdb;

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

	// ── 1. Extract and invoke aq_brand_svg() directly from functions.php ──────
	// functions.php requires full WP constants at the bottom, so extract the function body
	// faithfully and evaluate it to verify PHP 8 sprintf() does not throw ValueError.
	$fn_src = file_get_contents( $theme_dir . '/functions.php' );
	$fn_start = is_string( $fn_src ) ? strpos( $fn_src, 'function aq_brand_svg(' ) : false;
	$fn_end   = ( false !== $fn_start ) ? strpos( $fn_src, "\n}\n", $fn_start ) : false;
	$ok( false !== $fn_start && false !== $fn_end, 'extracted aq_brand_svg() from functions.php' );
	if ( false !== $fn_start && false !== $fn_end ) {
		eval( substr( $fn_src, $fn_start, $fn_end - $fn_start + 2 ) );
	}
	$svg = '';
	$err = null;
	try {
		$svg = aq_brand_svg( 32 );
	} catch ( \Throwable $e ) {
		$err = $e->getMessage();
	}
	$ok( $err === null, 'aq_brand_svg(32) executes without throwing in PHP 8' . ( $err ? " ($err)" : '' ) );
	$ok( strpos( $svg, '<svg class="aq-brand-mark"' ) === 0, 'aq_brand_svg(32) emits valid <svg> root' );
	$ok( strpos( $svg, 'offset="0%"' ) !== false && strpos( $svg, 'offset="100%"' ) !== false, 'aq_brand_svg(32) renders literal offset="0%" and offset="100%"' );
	$ok( strpos( $svg, 'width="32" height="32"' ) !== false, 'aq_brand_svg(32) renders requested dimensions' );

	// Verify templates/header/parts/logo.php renders cleanly without fatal error.
	ob_start();
	include $theme_dir . '/templates/header/parts/logo.php';
	$logo_html = ob_get_clean();
	$ok( strpos( $logo_html, '<svg class="aq-brand-mark"' ) !== false && strpos( $logo_html, 'ArtaQuest' ) !== false, 'templates/header/parts/logo.php renders cleanly (no 500 on /?s=test)' );

	// ── 2. /listen/{id}/ soft-route resolution in includes/aq-app.php ─────────
	// Load the real \AQ\I18n so the locale-prefix branch in aq_app_current_track() runs the
	// production path (class_exists( '\AQ\I18n' ) === true) instead of short-circuiting.
	require_once dirname( __DIR__ ) . '/src/I18n.php';
	require_once $theme_dir . '/includes/aq-app.php';

	// 2a. Published track /listen/5/ resolves
	$_SERVER['REQUEST_URI'] = '/listen/5/';
	$GLOBALS['T_IS_404']    = true;
	$t5 = aq_app_current_track();
	$ok( is_object( $t5 ) && (int) $t5->id === 5, '/listen/5/ resolves published track 5' );
	$ok( aq_app_is_genuine_404() === false, '/listen/5/ is not a genuine 404' );

	// 2b. template_redirect priority 6 sends status_header(200) for /listen/5/
	$GLOBALS['T_STATUS_CODE'] = null;
	foreach ( $GLOBALS['T_ACTIONS']['template_redirect'] ?? array() as $hook ) {
		if ( $hook['prio'] === 6 ) {
			( $hook['cb'] )();
		}
	}
	$ok( $GLOBALS['T_STATUS_CODE'] === 200, 'template_redirect sets HTTP 200 for published /listen/5/' );

	// 2c. document_title_parts sets track title
	$title_parts = array( 'title' => 'Page not found' );
	foreach ( $GLOBALS['T_FILTERS']['document_title_parts'] ?? array() as $hook ) {
		$title_parts = ( $hook['cb'] )( $title_parts );
	}
	$ok( $title_parts['title'] === 'Enma Daio vs Susanoo', 'document_title_parts sets published track title' );

	// 2d. aq_app_seo_html() includes title, summary, and audio URL
	$seo_html = aq_app_seo_html();
	$ok( strpos( $seo_html, '<h1>Enma Daio vs Susanoo</h1>' ) !== false, 'aq_app_seo_html() emits track title h1' );
	$ok( strpos( $seo_html, 'Mythological shamisen rock track.' ) !== false, 'aq_app_seo_html() emits track summary' );
	$ok( strpos( $seo_html, 'audio.wav' ) !== false, 'aq_app_seo_html() emits track audio element' );

	// 2e. Locale-prefixed track URLs, with \AQ\I18n loaded (production path)
	$ok( class_exists( '\AQ\I18n' ), '\AQ\I18n is loaded so the locale branch is exercised' );
	$_SERVER['REQUEST_URI'] = '/fa/listen/5/';
	$t5_fa = aq_app_current_track();
	$ok( is_object( $t5_fa ) && (int) $t5_fa->id === 5, '/fa/listen/5/ resolves published track 5' );
	$ok( aq_app_is_genuine_404() === false, '/fa/listen/5/ is not a genuine 404' );
	$_SERVER['REQUEST_URI'] = '/zh-tw/listen/5/';
	$t5_zh = aq_app_current_track();
	$ok( is_object( $t5_zh ) && (int) $t5_zh->id === 5, '/zh-tw/listen/5/ resolves published track 5' );
	foreach ( array( '/zz/listen/5/', '/foo/listen/5/' ) as $bad_prefix_uri ) {
		$_SERVER['REQUEST_URI'] = $bad_prefix_uri;
		$ok( aq_app_current_track() === null && aq_app_is_genuine_404() === true, $bad_prefix_uri . ' (non-locale prefix) stays genuine 404' );
	}

	// 2e-meta. aq_app_head_meta() on /listen/5/: description, canonical, music.song, og:image
	$_SERVER['REQUEST_URI'] = '/listen/5/';
	ob_start();
	aq_app_head_meta();
	$head = (string) ob_get_clean();
	$ok( strpos( $head, '<meta name="description" content="Mythological shamisen rock track." />' ) !== false, 'aq_app_head_meta() emits track summary as meta description on /listen/5/' );
	$ok( strpos( $head, '<link rel="canonical" href="https://artaquest.com/listen/5/" />' ) !== false, 'aq_app_head_meta() emits canonical /listen/5/' );
	$ok( strpos( $head, '<meta property="og:type" content="music.song" />' ) !== false, 'aq_app_head_meta() emits og:type music.song on /listen/5/' );
	$ok( strpos( $head, '<meta property="og:image" content="https://artaquest.com/wp-content/uploads/aq-releases/5/cover.jpg" />' ) !== false, 'aq_app_head_meta() emits track cover as og:image on /listen/5/' );

	// 2f. Draft track /listen/6/ stays 404
	$_SERVER['REQUEST_URI']   = '/listen/6/';
	$GLOBALS['T_STATUS_CODE'] = null;
	$t6 = aq_app_current_track();
	$ok( $t6 === null, '/listen/6/ (draft) does not resolve publicly' );
	$ok( aq_app_is_genuine_404() === true, '/listen/6/ (draft) stays genuine 404' );
	foreach ( $GLOBALS['T_ACTIONS']['template_redirect'] ?? array() as $hook ) {
		if ( $hook['prio'] === 6 ) {
			( $hook['cb'] )();
		}
	}
	$ok( $GLOBALS['T_STATUS_CODE'] !== 200, 'template_redirect does not send 200 for draft /listen/6/' );

	// 2g. Nonexistent /listen/999/ and malformed /listen/abc/ stay 404
	$_SERVER['REQUEST_URI'] = '/listen/999/';
	$ok( aq_app_current_track() === null && aq_app_is_genuine_404() === true, '/listen/999/ stays genuine 404' );
	$_SERVER['REQUEST_URI'] = '/listen/abc/';
	$ok( aq_app_current_track() === null && aq_app_is_genuine_404() === true, '/listen/abc/ stays genuine 404' );

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
