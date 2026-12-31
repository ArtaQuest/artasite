<?php
/**
 * Standalone regression tests for #520:
 *   1. Published notebooks with kind='article' emit Google Scholar Highwire citation_* meta tags
 *      (citation_title, citation_author, citation_publication_date, citation_publisher,
 *      citation_abstract, citation_doi, citation_abstract_html_url).
 *   2. citation_author prefers verified founder Kaggle handle -> kg_facts['author'] -> kg_owner,
 *      falling back to the ArtaQuest submitter (aq_profile_name()) only when Kaggle metadata is absent,
 *      and is omitted when no author can be determined.
 *   3. Legacy kind='paper' notebooks still emit citation_* tags for backward compatibility.
 *   4. Non-article kinds (dataset, model, music) emit zero citation_* tags.
 *   5. Empty optional fields (doi, abstract, author) are omitted and attribute values are escaped.
 *
 *   php wp-content/plugins/aquest/tools/test-scholar-citation-meta.php   (exit 0 pass, 1 fail)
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
			return array( 'en', 'fr' );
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
		public $ID           = 0;
		public $post_name    = '';
		public $post_title   = '';
		public $post_status  = 'publish';
		public $post_type    = 'page';
		public $post_content = '';
	}

	class WP_User {
		public $ID            = 0;
		public $display_name  = '';
		public $user_login    = '';
		public $user_nicename = '';

		public function __construct( array $data ) {
			$this->ID            = (int) ( $data['ID'] ?? 0 );
			$this->display_name  = (string) ( $data['display_name'] ?? '' );
			$this->user_login    = (string) ( $data['user_login'] ?? '' );
			$this->user_nicename = (string) ( $data['user_nicename'] ?? '' );
		}
	}

	$GLOBALS['T_IS_404']    = true;
	$GLOBALS['T_USERS']     = array();
	$GLOBALS['T_USER_META'] = array();
	$GLOBALS['T_NOTEBOOKS'] = array();

	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {}
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {}
	function add_shortcode( $tag, $cb ) {}
	function remove_action( $tag, $cb, $prio = 10 ) {}
	function apply_filters( $tag, $value ) { return $value; }
	function get_option( $name, $default = false ) { return $default; }
	function update_option( $name, $value, $autoload = null ) { return true; }
	function get_post( $id = null ) { return null; }
	function is_admin() { return false; }
	function is_404() { return (bool) $GLOBALS['T_IS_404']; }
	function is_user_logged_in() { return false; }
	function is_front_page() { return false; }
	function is_singular( $t = '' ) { return false; }
	function is_page( $page = '' ) { return false; }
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
		return 'https://artaquest.com/' . ltrim( (string) $path, '/' );
	}
	function get_permalink( $post ) { return home_url( '/' ); }
	function get_the_excerpt( $post ) { return ''; }
	function get_the_title( $post ) { return ''; }
	function has_shortcode( $content, $tag ) { return false; }
	function wp_unslash( $v ) { return $v; }
	function wp_parse_url( $url, $comp = -1 ) { return parse_url( $url, $comp ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_safe_redirect( $location, $status = 302 ) {}
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ) ); }
	function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $s ) ); }
	function get_userdata( $id ) { return $GLOBALS['T_USERS'][ (int) $id ] ?? false; }
	function get_user_meta( $uid, $key = '', $single = false ) {
		return $GLOBALS['T_USER_META'][ (int) $uid ][ (string) $key ] ?? '';
	}
	function get_user_by( $field, $value ) { return false; }
	function aq_unprefixed_url( $u ) { return (string) $u; }
	function aq_founder_same_as() {
		return array(
			'https://x.com/ArtaCEO',
			'https://www.kaggle.com/artafather',
		);
	}
	function wp_get_document_title() { return 'ArtaQuest'; }
	function aq_display_mentions( $t ) { return (string) $t; }
	function set_url_scheme( $u, $scheme = null ) { return (string) $u; }
	function get_theme_file_uri( $f = '' ) {
		return 'https://artaquest.com/wp-content/themes/artaquest-theme/' . ltrim( (string) $f, '/' );
	}
	function wp_json_encode( $data ) { return json_encode( $data ); }
	function user_trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
	function __( $s, $d = '' ) { return $s; }
	function _n( $s, $p, $n, $d = '' ) { return 1 === (int) $n ? $s : $p; }

	class MockWpdb520 {
		public $prefix = 'wp_';
		public $posts  = 'wp_posts';

		public function prepare( $query, ...$args ) {
			$i = 0;
			return preg_replace_callback(
				'/%[ds]/',
				function ( $m ) use ( &$i, $args ) {
					$v = $args[ $i++ ] ?? '';
					return '%d' === $m[0] ? (string) (int) $v : (string) $v;
				},
				(string) $query
			);
		}

		public function get_var( $sql ) {
			if ( 0 === strpos( (string) $sql, 'SHOW TABLES LIKE ' ) ) {
				return trim( substr( (string) $sql, strlen( 'SHOW TABLES LIKE ' ) ) );
			}
			return null;
		}

		public function get_row( $sql ) {
			if ( preg_match( '/WHERE id = ([0-9]+) AND status = \'published\'/', (string) $sql, $m ) ) {
				$nb = $GLOBALS['T_NOTEBOOKS'][ (int) $m[1] ] ?? null;
				if ( $nb && 'published' === (string) ( $nb->status ?? '' ) ) {
					return $nb;
				}
			}
			return null;
		}

		public function get_results( $sql ) { return array(); }
	}
	$GLOBALS['wpdb'] = new MockWpdb520();

	$aq_app = dirname( __DIR__, 3 ) . '/themes/artaquest-theme/includes/aq-app.php';
	require_once $aq_app;

	$GLOBALS['T_USERS'][42] = new WP_User(
		array(
			'ID'            => 42,
			'display_name'  => 'submitter_handle',
			'user_login'    => 'submitter_handle',
			'user_nicename' => 'submitter-handle',
		)
	);
	$GLOBALS['T_USER_META'][42] = array( 'aq_full_name' => 'Grace Hopper' );

	$GLOBALS['T_NOTEBOOKS'][101] = (object) array(
		'id'           => 101,
		'kind'         => 'article',
		'slug'         => 'reproducible-study',
		'title'        => 'A Reproducible "Article" <Study>',
		'abstract'     => '<p>A <b>reproducible</b> study of open notebooks.</p>',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '10.5281/zenodo.123456',
		'published_at' => '2026-08-15 12:00:00',
		'author_id'    => 42,
		'kg_url'       => 'https://www.kaggle.com/code/adalovelace/reproducible-study',
		'kg_owner'     => 'adalovelace',
		'kg_facts'     => '{"author":"Ada \"Countess\" Lovelace"}',
	);

	$GLOBALS['T_NOTEBOOKS'][102] = (object) array(
		'id'           => 102,
		'kind'         => 'article',
		'slug'         => 'owner-fallback',
		'title'        => 'Owner Handle Fallback',
		'abstract'     => 'Abstract text.',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '',
		'published_at' => '2026-09-01 00:00:00',
		'author_id'    => 42,
		'kg_url'       => 'https://www.kaggle.com/code/euler_kg/owner-fallback',
		'kg_owner'     => 'euler_kg',
		'kg_facts'     => '{}',
	);

	$GLOBALS['T_NOTEBOOKS'][103] = (object) array(
		'id'           => 103,
		'kind'         => 'article',
		'slug'         => 'founder-article',
		'title'        => 'Founder Authored Article',
		'abstract'     => 'Founder abstract.',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '10.5281/zenodo.654321',
		'published_at' => '2026-10-10 00:00:00',
		'author_id'    => 42,
		'kg_url'       => 'https://www.kaggle.com/code/artafather/founder-article',
		'kg_owner'     => 'artafather',
		'kg_facts'     => '{"author":"ArtaFatherHandle"}',
	);

	$GLOBALS['T_NOTEBOOKS'][104] = (object) array(
		'id'           => 104,
		'kind'         => 'article',
		'slug'         => 'submitter-fallback',
		'title'        => 'Pre-Reset Article',
		'abstract'     => '',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '',
		'published_at' => '',
		'author_id'    => 42,
		'kg_url'       => '',
		'kg_owner'     => '',
		'kg_facts'     => '',
	);

	$GLOBALS['T_NOTEBOOKS'][105] = (object) array(
		'id'           => 105,
		'kind'         => 'article',
		'slug'         => 'no-author-article',
		'title'        => 'Anonymous Article',
		'abstract'     => '',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '',
		'published_at' => '',
		'author_id'    => 999,
		'kg_url'       => '',
		'kg_owner'     => '',
		'kg_facts'     => '',
	);

	$GLOBALS['T_NOTEBOOKS'][106] = (object) array(
		'id'           => 106,
		'kind'         => 'paper',
		'slug'         => 'legacy-paper',
		'title'        => 'Legacy Paper Row',
		'abstract'     => 'Legacy paper abstract.',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '10.5281/zenodo.999999',
		'published_at' => '2026-06-01 00:00:00',
		'author_id'    => 42,
		'kg_url'       => '',
		'kg_owner'     => 'hypatia',
		'kg_facts'     => '{"author":"Hypatia"}',
	);

	$GLOBALS['T_NOTEBOOKS'][107] = (object) array(
		'id'           => 107,
		'kind'         => 'dataset',
		'slug'         => 'open-dataset',
		'title'        => 'Open Dataset',
		'abstract'     => 'Not an article.',
		'thumb'        => '',
		'status'       => 'published',
		'doi'          => '10.5281/zenodo.111111',
		'published_at' => '2026-08-01 00:00:00',
		'author_id'    => 42,
		'kg_url'       => '',
		'kg_owner'     => 'adalovelace',
		'kg_facts'     => '{"author":"Ada Lovelace"}',
	);

	$render_head = function ( $uri ) {
		$_SERVER['REQUEST_URI'] = $uri;
		$warnings               = array();
		set_error_handler(
			function ( $errno, $errstr ) use ( &$warnings ) {
				$warnings[] = $errstr;
				return true;
			}
		);
		ob_start();
		try {
			aq_app_head_meta();
			$html = (string) ob_get_clean();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			restore_error_handler();
			throw $e;
		}
		restore_error_handler();
		return array( $html, $warnings );
	};

	$passes = 0;
	$fails  = 0;
	$lines  = array();
	$ok     = function ( $cond, $label ) use ( &$passes, &$fails, &$lines ) {
		if ( $cond ) {
			$passes++;
			$lines[] = "PASS  $label";
		} else {
			$fails++;
			$lines[] = "FAIL  $label";
		}
	};

	// 1. Published kind='article' with Kaggle author emits full citation_* meta set, preferring kg_facts['author'] over submitter.
	list( $html, $warnings ) = $render_head( '/nb/101/reproducible-study/' );
	$ok( 0 === count( $warnings ), 'article #101: zero PHP warnings (' . implode( '; ', $warnings ) . ')' );
	$ok(
		false !== strpos( $html, '<meta name="citation_title" content="A Reproducible &quot;Article&quot; &lt;Study&gt;" />' ),
		'article #101: emits escaped citation_title'
	);
	$ok(
		false !== strpos( $html, '<meta name="citation_author" content="Ada &quot;Countess&quot; Lovelace" />' )
		&& false === strpos( $html, 'content="Grace Hopper"' ),
		'article #101: citation_author prefers escaped kg_facts[author] over submitter'
	);
	$ok(
		false !== strpos( $html, '<meta name="citation_publication_date" content="2026/08/15" />' ),
		'article #101: emits citation_publication_date in Y/m/d'
	);
	$ok(
		false !== strpos( $html, '<meta name="citation_publisher" content="ArtaQuest Foundation" />' ),
		'article #101: emits citation_publisher'
	);
	$ok(
		false !== strpos( $html, '<meta name="citation_abstract" content="A reproducible study of open notebooks." />' ),
		'article #101: emits stripped citation_abstract'
	);
	$ok(
		false !== strpos( $html, '<meta name="citation_doi" content="10.5281/zenodo.123456" />' ),
		'article #101: emits citation_doi'
	);
	$ok(
		false !== strpos( $html, '<meta name="citation_abstract_html_url" content="https://artaquest.com/nb/101/reproducible-study/" />' ),
		'article #101: emits citation_abstract_html_url'
	);

	// 2. Empty kg_facts falls back to kg_owner before submitter, and omits empty doi.
	list( $html, $warnings ) = $render_head( '/nb/102/owner-fallback/' );
	$ok( 0 === count( $warnings ), 'article #102: zero PHP warnings' );
	$ok(
		false !== strpos( $html, '<meta name="citation_author" content="euler_kg" />' ),
		'article #102: citation_author falls back to kg_owner when kg_facts[author] is empty'
	);
	$ok(
		false === strpos( $html, 'name="citation_doi"' ),
		'article #102: omits citation_doi when doi is empty'
	);

	// 3. Verified founder Kaggle handle resolves to Arash Ashrafnejad (matching aq_seo_work_author()).
	list( $html, $warnings ) = $render_head( '/nb/103/founder-article/' );
	$ok( 0 === count( $warnings ), 'article #103: zero PHP warnings' );
	$ok(
		false !== strpos( $html, '<meta name="citation_author" content="Arash Ashrafnejad" />' ),
		'article #103: verified founder Kaggle handle resolves to Arash Ashrafnejad'
	);

	// 4. Pre-reset article with no Kaggle identity falls back to submitter aq_profile_name().
	list( $html, $warnings ) = $render_head( '/nb/104/submitter-fallback/' );
	$ok( 0 === count( $warnings ), 'article #104: zero PHP warnings' );
	$ok(
		false !== strpos( $html, '<meta name="citation_author" content="Grace Hopper" />' ),
		'article #104: falls back to submitter aq_profile_name() when Kaggle identity is absent'
	);
	$ok(
		false === strpos( $html, 'name="citation_abstract"' )
		&& false === strpos( $html, 'name="citation_publication_date"' ),
		'article #104: omits empty citation_abstract and citation_publication_date'
	);

	// 5. Article with no Kaggle identity and unknown submitter omits citation_author rather than emitting blank.
	list( $html, $warnings ) = $render_head( '/nb/105/no-author-article/' );
	$ok( 0 === count( $warnings ), 'article #105: zero PHP warnings' );
	$ok(
		false !== strpos( $html, 'name="citation_title"' )
		&& false === strpos( $html, 'name="citation_author"' ),
		'article #105: omits citation_author when no author can be determined'
	);

	// 6. Legacy kind='paper' still emits citation_* meta for backward compatibility.
	list( $html, $warnings ) = $render_head( '/nb/106/legacy-paper/' );
	$ok( 0 === count( $warnings ), 'legacy paper #106: zero PHP warnings' );
	$ok(
		false !== strpos( $html, '<meta name="citation_title" content="Legacy Paper Row" />' )
		&& false !== strpos( $html, '<meta name="citation_author" content="Hypatia" />' ),
		'legacy paper #106: still emits citation_* meta tags'
	);

	// 7. Non-article kind ('dataset') emits zero citation_* meta tags.
	list( $html, $warnings ) = $render_head( '/nb/107/open-dataset/' );
	$ok( 0 === count( $warnings ), 'dataset #107: zero PHP warnings' );
	$ok(
		false === strpos( $html, 'name="citation_' ),
		'dataset #107: emits zero citation_* meta tags'
	);

	echo implode( "\n", $lines ) . "\n";
	echo "\n{$passes} passed, {$fails} failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
