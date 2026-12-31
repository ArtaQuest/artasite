<?php
/**
 * Standalone regression tests for #522:
 *   1. wp-content/themes/artaquest-theme/templates/single/post/parts/author.php
 *      must fall back to $author_login (display_name) when first_name and
 *      last_name are empty, without emitting an undefined variable warning.
 *   2. wp-content/themes/artaquest-theme/templates/post/index.php
 *      must guard get_option( 'theme_mods_ms-lms-starter-theme' ) when unset
 *      (false), missing keys, or non-scalar values, falling back to 'list' / '1'.
 *
 *   php wp-content/plugins/aquest/tools/test-theme-post-templates.php   (exit 0 pass, 1 fail)
 */

namespace {
	$GLOBALS['T_AUTHOR_META'] = array();
	$GLOBALS['T_USER_META']   = array();
	$GLOBALS['T_OPTIONS']     = array();
	$GLOBALS['T_POSTS_LEFT']  = 0;
	$GLOBALS['T_STICKY']      = false;

	function get_the_author_meta( $field = '', $user_id = false ) {
		return isset( $GLOBALS['T_AUTHOR_META'][ $field ] ) ? $GLOBALS['T_AUTHOR_META'][ $field ] : '';
	}
	function get_user_meta( $user_id, $key = '', $single = false ) {
		return isset( $GLOBALS['T_USER_META'][ $key ] ) ? $GLOBALS['T_USER_META'][ $key ] : '';
	}
	function get_avatar( $id_or_email, $size = 96 ) {
		return '<img class="avatar" src="https://example.test/avatar.png" width="' . (int) $size . '" height="' . (int) $size . '">';
	}
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
	}
	function esc_html_e( $text, $domain = '' ) {
		echo htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function wp_kses_post( $data ) {
		return (string) $data;
	}
	function get_option( $option, $default = false ) {
		return array_key_exists( $option, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $option ] : $default;
	}
	function have_posts() {
		return $GLOBALS['T_POSTS_LEFT'] > 0;
	}
	function the_post() {
		$GLOBALS['T_POSTS_LEFT']--;
	}
	function get_the_title( $post = 0 ) {
		return 'Blog';
	}
	function the_ID() {
		echo 42;
	}
	function post_class( $css_class = '' ) {
		echo 'class="post"';
	}
	function get_template_part( $slug, $name = null ) {
		echo '<!-- part:' . $slug . ' -->';
	}
	function is_sticky( $post_id = 0 ) {
		return (bool) $GLOBALS['T_STICKY'];
	}
	function posts_pages_pagination( $arg = '' ) {}
	function wp_reset_postdata() {}

	$theme_dir  = dirname( __DIR__, 3 ) . '/themes/artaquest-theme';
	$author_tpl = $theme_dir . '/templates/single/post/parts/author.php';
	$index_tpl  = $theme_dir . '/templates/post/index.php';

	$render = function ( $tpl ) {
		$warnings = array();
		set_error_handler(
			function ( $errno, $errstr ) use ( &$warnings ) {
				$warnings[] = $errstr;
				return true;
			}
		);
		ob_start();
		try {
			include $tpl;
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

	// 1. author.php: empty first_name and last_name falls back to display_name ($author_login) with zero warnings.
	$GLOBALS['T_AUTHOR_META'] = array(
		'ID'           => 7,
		'first_name'   => '',
		'last_name'    => '',
		'display_name' => 'Arta Author <script>',
		'description'  => 'Bio text',
		'email'        => 'author@example.test',
	);
	$GLOBALS['T_USER_META']   = array();
	list( $html, $warnings )  = $render( $author_tpl );
	$ok(
		0 === count( $warnings ),
		'author.php empty first/last: zero PHP warnings (' . implode( '; ', $warnings ) . ')'
	);
	$ok(
		false !== strpos( $html, 'Arta Author &lt;script&gt;' ),
		'author.php empty first/last: echoes escaped display_name ($author_login)'
	);

	// 2. author.php: first_name and last_name present renders trimmed full name.
	$GLOBALS['T_AUTHOR_META']['first_name'] = 'Ada';
	$GLOBALS['T_AUTHOR_META']['last_name']  = 'Lovelace';
	list( $html, $warnings )                = $render( $author_tpl );
	$ok(
		0 === count( $warnings ),
		'author.php full name: zero PHP warnings'
	);
	$ok(
		false !== strpos( $html, 'Ada Lovelace' ),
		'author.php full name: renders first and last name'
	);

	// 3. author.php: only first_name present trims trailing space.
	$GLOBALS['T_AUTHOR_META']['first_name'] = 'Hypatia';
	$GLOBALS['T_AUTHOR_META']['last_name']  = '';
	list( $html, $warnings )                = $render( $author_tpl );
	$ok(
		0 === count( $warnings ) && 1 === preg_match( '/single-post-author-bio__name">\s*Hypatia\s*<\/div>/', $html ),
		'author.php first_name only: renders trimmed first name with zero warnings'
	);

	// 4. author.php static guard: no $author_name reference.
	$author_src = (string) file_get_contents( $author_tpl );
	$ok(
		false === strpos( $author_src, '$author_name' ) && false !== strpos( $author_src, 'esc_html( $author_login )' ),
		'author.php source guard: uses $author_login and never references $author_name'
	);

	// 5. post/index.php: option unset (false) emits zero warnings and uses list / 1 defaults.
	$GLOBALS['T_OPTIONS']    = array( 'theme_mods_ms-lms-starter-theme' => false );
	$GLOBALS['T_POSTS_LEFT'] = 1;
	list( $html, $warnings ) = $render( $index_tpl );
	$ok(
		0 === count( $warnings ),
		'post/index.php unset option (false): zero PHP warnings (' . implode( '; ', $warnings ) . ')'
	);
	$ok(
		false !== strpos( $html, 'class="posts-template post-layout-list post-layout-columns-1"' ),
		'post/index.php unset option (false): defaults to post-layout-list and post-layout-columns-1'
	);

	// 6. post/index.php: empty array option emits zero warnings and uses defaults.
	$GLOBALS['T_OPTIONS']    = array( 'theme_mods_ms-lms-starter-theme' => array() );
	$GLOBALS['T_POSTS_LEFT'] = 1;
	list( $html, $warnings ) = $render( $index_tpl );
	$ok(
		0 === count( $warnings ) && false !== strpos( $html, 'class="posts-template post-layout-list post-layout-columns-1"' ),
		'post/index.php empty array option: zero warnings and safe defaults'
	);

	// 7. post/index.php: non-scalar / empty string values fall back to safe defaults with zero warnings.
	$GLOBALS['T_OPTIONS']    = array(
		'theme_mods_ms-lms-starter-theme' => array(
			'ms_lms_starter_blog_skin'         => array( 'bad' ),
			'ms_lms_starter_blog_skin_columns' => '',
		),
	);
	$GLOBALS['T_POSTS_LEFT'] = 1;
	list( $html, $warnings ) = $render( $index_tpl );
	$ok(
		0 === count( $warnings ) && false !== strpos( $html, 'class="posts-template post-layout-list post-layout-columns-1"' ),
		'post/index.php non-scalar/empty values: zero warnings and safe defaults'
	);

	// 8. post/index.php: valid configured skin and columns are preserved and escaped.
	$GLOBALS['T_OPTIONS']    = array(
		'theme_mods_ms-lms-starter-theme' => array(
			'ms_lms_starter_blog_skin'         => 'grid',
			'ms_lms_starter_blog_skin_columns' => 3,
		),
	);
	$GLOBALS['T_POSTS_LEFT'] = 1;
	list( $html, $warnings ) = $render( $index_tpl );
	$ok(
		0 === count( $warnings ) && false !== strpos( $html, 'class="posts-template post-layout-grid post-layout-columns-3"' ),
		'post/index.php valid option: renders configured skin and columns'
	);

	// 9. post/index.php: no posts renders nothing with zero warnings.
	$GLOBALS['T_OPTIONS']    = array();
	$GLOBALS['T_POSTS_LEFT'] = 0;
	list( $html, $warnings ) = $render( $index_tpl );
	$ok(
		0 === count( $warnings ) && '' === trim( $html ),
		'post/index.php no posts: empty output and zero warnings'
	);

	foreach ( $lines as $line ) {
		echo $line . "\n";
	}
	$total = $passes + $fails;
	echo "theme-post-templates: {$passes}/{$total} passed\n";
	exit( 0 === $fails ? 0 : 1 );
}
