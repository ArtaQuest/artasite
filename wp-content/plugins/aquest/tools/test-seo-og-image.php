<?php
/**
 * Standalone regression tests for #605:
 *   aq_app_head_meta() must emit track title in og:image:alt / twitter:image:alt
 *   on /listen/<id>/ with cover art, fall back to the ArtaQuest logo alt when
 *   cover/thumb is empty, and absolutize root-relative or protocol-relative
 *   og:image / twitter:image / og:image:secure_url URLs for /listen/ and /nb/.
 *
 *   php wp-content/plugins/aquest/tools/test-seo-og-image.php   (exit 0 pass, 1 fail)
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

	$GLOBALS['T_TRACKS']    = array();
	$GLOBALS['T_NOTEBOOKS'] = array();
	$GLOBALS['T_IS_404']    = true;
	$GLOBALS['T_POST']      = null;

	class MockWpdb {
		public $prefix = 'wp_';
		public function prepare( $query, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( $args, &$i ) {
				$v = $args[ $i++ ] ?? '';
				return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
			}, $query );
		}
		public function get_var( $sql ) {
			if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) {
				return $m[1];
			}
			return null;
		}
		public function get_row( $sql ) {
			if ( false !== strpos( $sql, 'wp_aq_tracks' ) && preg_match( '/WHERE id = (\d+)/', $sql, $m ) ) {
				return $GLOBALS['T_TRACKS'][ (int) $m[1] ] ?? null;
			}
			if ( false !== strpos( $sql, 'wp_aq_notebooks' ) && preg_match( '/WHERE id = (\d+)/', $sql, $m ) ) {
				return $GLOBALS['T_NOTEBOOKS'][ (int) $m[1] ] ?? null;
			}
			return null;
		}
	}
	$GLOBALS['wpdb'] = new MockWpdb();

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {}
	function add_shortcode( $tag, $cb ) {}
	function remove_action( $tag, $cb, $prio = 10 ) {}
	function is_admin() { return false; }
	function is_404() { return (bool) $GLOBALS['T_IS_404']; }
	function is_user_logged_in() { return false; }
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
	function get_query_var( $k, $d = '' ) { return $d; }
	function get_post( $id = null ) { return $GLOBALS['T_POST']; }
	function get_userdata( $id ) { return false; }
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
	function wp_get_document_title() { return 'Test Title – ArtaQuest'; }
	function aq_display_mentions( $s ) { return (string) $s; }
	function __( $s, $d = '' ) { return $s; }

	require_once dirname( __DIR__, 3 ) . '/themes/artaquest-theme/includes/aq-app.php';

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

	$render_head = function ( $uri ) {
		$_SERVER['REQUEST_URI'] = $uri;
		ob_start();
		aq_app_head_meta();
		return (string) ob_get_clean();
	};

	// 1. /listen/5/ with root-relative cover art
	$GLOBALS['T_TRACKS'][5] = (object) array(
		'id'          => 5,
		'author_id'   => 1,
		'slug'        => 'solar-hymn',
		'title'       => 'Solar Hymn',
		'kind'        => 'music',
		'seconds'     => 180,
		'summary'     => 'A generative hymn.',
		'audio_url'   => '/wp-content/uploads/tracks/5.mp3',
		'audio_mime'  => 'audio/mpeg',
		'cover'       => '/wp-content/uploads/tracks/5.jpg',
		'status'      => 'published',
		'track_state' => 'live',
		'play_count'  => 10,
		'created'     => 1700000000,
		'updated'     => 1700000000,
	);
	$head = $render_head( '/listen/5/' );
	$ok( false !== strpos( $head, '<meta property="og:image" content="https://artaquest.com/wp-content/uploads/tracks/5.jpg" />' ), 'listen relative cover absolutized in og:image' );
	$ok( false !== strpos( $head, '<meta name="twitter:image" content="https://artaquest.com/wp-content/uploads/tracks/5.jpg" />' ), 'listen relative cover absolutized in twitter:image' );
	$ok( false !== strpos( $head, '<meta property="og:image:secure_url" content="https://artaquest.com/wp-content/uploads/tracks/5.jpg" />' ), 'listen relative cover absolutized in og:image:secure_url' );
	$ok( false !== strpos( $head, '<meta property="og:image:alt" content="Solar Hymn" />' ), 'listen with cover emits track title in og:image:alt' );
	$ok( false !== strpos( $head, '<meta name="twitter:image:alt" content="Solar Hymn" />' ), 'listen with cover emits track title in twitter:image:alt' );

	// 2. /listen/6/ with empty cover falls back to brand card and logo alt
	$GLOBALS['T_TRACKS'][6] = (object) array(
		'id'          => 6,
		'author_id'   => 1,
		'slug'        => 'no-cover',
		'title'       => 'No Cover Track',
		'kind'        => 'music',
		'seconds'     => 120,
		'summary'     => '',
		'audio_url'   => '',
		'audio_mime'  => '',
		'cover'       => '',
		'status'      => 'published',
		'track_state' => 'live',
		'play_count'  => 0,
		'created'     => 1700000000,
		'updated'     => 1700000000,
	);
	$head = $render_head( '/listen/6/' );
	$ok( false !== strpos( $head, 'social-card-1200x630.png" />' ), 'listen without cover uses default brand card' );
	$ok( false !== strpos( $head, '<meta property="og:image:alt" content="The ArtaQuest logo on a dark background" />' ), 'listen without cover uses logo alt' );

	// 3. /nb/42/ with root-relative thumb
	$GLOBALS['T_NOTEBOOKS'][42] = (object) array(
		'id'           => 42,
		'kind'         => 'dataset',
		'slug'         => 'solar-cycles',
		'title'        => 'Solar Cycles Dataset',
		'abstract'     => 'Daily sunspot observations.',
		'thumb'        => '/wp-content/uploads/nb/42.png',
		'status'       => 'published',
		'doi'          => '',
		'published_at' => 1700000000,
		'author_id'    => 1,
		'kg_url'       => '',
		'kg_owner'     => '',
		'kg_facts'     => '',
	);
	$head = $render_head( '/nb/42/solar-cycles/' );
	$ok( false !== strpos( $head, '<meta property="og:image" content="https://artaquest.com/wp-content/uploads/nb/42.png" />' ), 'nb relative thumb absolutized in og:image' );
	$ok( false !== strpos( $head, '<meta property="og:image:alt" content="Solar Cycles Dataset" />' ), 'nb with thumb emits notebook title in og:image:alt' );

	// 4. /nb/43/ with protocol-relative thumb
	$GLOBALS['T_NOTEBOOKS'][43] = (object) array(
		'id'           => 43,
		'kind'         => 'model',
		'slug'         => 'cdn-model',
		'title'        => 'CDN Model',
		'abstract'     => 'Model hosted with protocol-relative thumb.',
		'thumb'        => '//cdn.example.com/nb/43.jpg',
		'status'       => 'published',
		'doi'          => '',
		'published_at' => 1700000000,
		'author_id'    => 1,
		'kg_url'       => '',
		'kg_owner'     => '',
		'kg_facts'     => '',
	);
	$head = $render_head( '/nb/43/cdn-model/' );
	$ok( false !== strpos( $head, '<meta property="og:image" content="https://cdn.example.com/nb/43.jpg" />' ), 'nb protocol-relative thumb upgraded to https in og:image' );

	// 5. /nb/44/ with empty thumb falls back to brand card and logo alt
	$GLOBALS['T_NOTEBOOKS'][44] = (object) array(
		'id'           => 44,
		'kind'         => 'article',
		'slug'         => 'no-thumb',
		'title'        => 'Text Only Article',
		'abstract'     => 'No thumbnail.',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '',
		'published_at' => 1700000000,
		'author_id'    => 1,
		'kg_url'       => '',
		'kg_owner'     => '',
		'kg_facts'     => '',
	);
	$head = $render_head( '/nb/44/no-thumb/' );
	$ok( false !== strpos( $head, 'social-card-1200x630.png" />' ), 'nb without thumb uses default brand card' );
	$ok( false !== strpos( $head, '<meta property="og:image:alt" content="The ArtaQuest logo on a dark background" />' ), 'nb without thumb uses logo alt' );

	echo "test-seo-og-image: {$pass} passed, {$fail} failed\n";
	exit( $fail ? 1 : 0 );
}
