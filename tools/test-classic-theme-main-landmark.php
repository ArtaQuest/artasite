<?php
/**
 * Standalone regression test for #599:
 *   Every classic WordPress template in wp-content/themes/artaquest-theme/ that
 *   calls get_header() (which emits `<a class="skip-link ..." href="#main">`)
 *   must render exactly one `<main id="main" tabindex="-1">` landmark, with a
 *   unique `id="main"`, and no template partial under `templates/` may emit a
 *   competing `<main>` landmark.
 *
 *   php tools/test-classic-theme-main-landmark.php   (exit 0 pass, 1 fail)
 */

$GLOBALS['T_THEME_DIR']  = dirname( __DIR__ ) . '/wp-content/themes/artaquest-theme';
$GLOBALS['T_POST_TYPE']  = 'post';
$GLOBALS['T_POSTS_LEFT'] = 1;

function get_template_directory() {
	return $GLOBALS['T_THEME_DIR'];
}
function get_post_type() {
	return $GLOBALS['T_POST_TYPE'];
}
function have_posts() {
	return $GLOBALS['T_POSTS_LEFT'] > 0;
}
function the_post() {
	if ( $GLOBALS['T_POSTS_LEFT'] > 0 ) {
		--$GLOBALS['T_POSTS_LEFT'];
	}
}
function the_content() {
	echo '<p>Stub content</p>';
}
function get_option( $key, $default = false ) {
	return is_array( $default ) ? $default : array();
}
function get_language_attributes() {
	return 'lang="en-US"';
}
function bloginfo( $show = '' ) {
	echo 'UTF-8';
}
function wp_head() {}
function body_class() {
	echo 'class="test-body"';
}
function wp_body_open() {}
function esc_html_e( $text, $domain = '' ) {
	echo htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}
function home_url( $path = '' ) {
	return 'https://artaquest.com/' . ltrim( (string) $path, '/' );
}
function get_header() {
	require $GLOBALS['T_THEME_DIR'] . '/header.php';
}
function get_footer() {
	echo "\n</body></html>";
}
function get_template_part( $slug, $name = null ) {
	if ( 'templates/single/post/index' === $slug ) {
		require $GLOBALS['T_THEME_DIR'] . '/templates/single/post/index.php';
		return;
	}
	echo '<!-- part:' . htmlspecialchars( (string) $slug . ( $name ? '-' . $name : '' ), ENT_QUOTES, 'UTF-8' ) . ' -->';
}

$passed = 0;
$failed = 0;
function t_assert( bool $cond, string $msg ): void {
	global $passed, $failed;
	if ( $cond ) {
		++$passed;
	} else {
		++$failed;
		fwrite( STDERR, "FAIL: {$msg}\n" );
	}
}

function t_render( string $path, string $post_type = 'post', int $posts = 1 ): string {
	$GLOBALS['T_POST_TYPE']  = $post_type;
	$GLOBALS['T_POSTS_LEFT'] = $posts;
	ob_start();
	require $path;
	return (string) ob_get_clean();
}

$theme_dir = $GLOBALS['T_THEME_DIR'];

// 1. Discover every top-level theme template calling get_header(.
$classic_templates = array();
foreach ( glob( $theme_dir . '/*.php' ) ?: array() as $file ) {
	$src = (string) file_get_contents( $file );
	if ( preg_match( '/\bget_header\s*\(/', $src ) ) {
		$classic_templates[] = basename( $file );
	}
}
sort( $classic_templates );

$expected = array( '404.php', 'archive.php', 'index.php', 'search.php', 'single.php' );
foreach ( $expected as $tpl ) {
	t_assert( in_array( $tpl, $classic_templates, true ), "Expected classic template {$tpl} calling get_header()" );
}

// 2. Render each classic template and verify skip-link + single <main id="main" tabindex="-1">.
foreach ( $classic_templates as $tpl ) {
	$html = t_render( $theme_dir . '/' . $tpl, 'post', 1 );

	t_assert(
		1 === preg_match( '/<a\b[^>]*\bhref\s*=\s*(["\'])#main\1/i', $html ),
		"{$tpl}: rendered output must contain skip-link href=\"#main\""
	);

	$open_count  = preg_match_all( '/<main\b([^>]*)>/i', $html, $main_matches );
	$close_count = preg_match_all( '/<\/main\s*>/i', $html );
	t_assert( 1 === $open_count, "{$tpl}: expected exactly 1 <main> opening tag, got {$open_count}" );
	t_assert( 1 === $close_count, "{$tpl}: expected exactly 1 </main> closing tag, got {$close_count}" );

	$attrs = $main_matches[1][0] ?? '';
	t_assert(
		1 === preg_match( '/\bid\s*=\s*(["\'])main\1/i', $attrs ),
		"{$tpl}: <main> must carry id=\"main\" (got attrs: {$attrs})"
	);
	t_assert(
		1 === preg_match( '/\btabindex\s*=\s*(["\'])-1\1/i', $attrs ),
		"{$tpl}: <main> must carry tabindex=\"-1\" for skip-link focus (got attrs: {$attrs})"
	);

	$id_count = preg_match_all( '/\bid\s*=\s*(["\'])main\1/i', $html );
	t_assert( 1 === $id_count, "{$tpl}: id=\"main\" must be unique in rendered HTML, got {$id_count}" );
}

// 3. Single post renders two <div class="post-container"> blocks inside the single <main id="main">, never <main class="post-container">.
$single_post_html = t_render( $theme_dir . '/single.php', 'post', 1 );
$div_post_containers  = preg_match_all( '/<div\b[^>]*\bclass\s*=\s*(["\'])post-container\1/i', $single_post_html );
$main_post_containers = preg_match_all( '/<main\b[^>]*\bclass\s*=\s*(["\'])post-container\1/i', $single_post_html );
t_assert( 2 === $div_post_containers, "single.php (post): expected 2 <div class=\"post-container\"> blocks, got {$div_post_containers}" );
t_assert( 0 === $main_post_containers, "single.php (post): expected 0 <main class=\"post-container\"> blocks, got {$main_post_containers}" );

// 4. Single fallback branch (custom post type without templates/single/<cpt>/index.php) also renders a single <main id="main" tabindex="-1">.
$single_fallback_html = t_render( $theme_dir . '/single.php', 'custom_fallback_type', 1 );
$fb_open_count        = preg_match_all( '/<main\b([^>]*)>/i', $single_fallback_html, $fb_matches );
t_assert( 1 === $fb_open_count, "single.php (fallback): expected exactly 1 <main>, got {$fb_open_count}" );
t_assert(
	false !== strpos( $single_fallback_html, '<p>Stub content</p>' ),
	'single.php (fallback): expected fallback loop content inside <main>'
);

// 5. No template partial under templates/ may emit a <main> tag (prevents duplicate <main> landmarks).
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $theme_dir . '/templates' ) );
$partials_checked = 0;
foreach ( $it as $file_info ) {
	if ( ! $file_info->isFile() || 'php' !== $file_info->getExtension() ) {
		continue;
	}
	++$partials_checked;
	$rel = str_replace( $theme_dir . '/', '', $file_info->getPathname() );
	$src = (string) file_get_contents( $file_info->getPathname() );
	// Strip PHP comments (T_COMMENT / T_DOC_COMMENT) so prose comments mentioning "<main>" do not false-positive,
	// while still checking both inline HTML and PHP string literals.
	$code_only = '';
	foreach ( token_get_all( $src ) as $tok ) {
		if ( is_array( $tok ) && in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$code_only .= is_array( $tok ) ? $tok[1] : $tok;
	}
	t_assert(
		0 === preg_match( '/<main[\s>]/i', $code_only ),
		"Template partial {$rel} must not emit a <main> landmark"
	);
}
t_assert( $partials_checked > 0, 'Expected to scan template partials under templates/' );

if ( $failed > 0 ) {
	fwrite( STDERR, "FAIL: {$failed} failed, {$passed} passed\n" );
	exit( 1 );
}
echo "PASS: {$passed} assertions (" . count( $classic_templates ) . " classic templates, {$partials_checked} partials)\n";
exit( 0 );
