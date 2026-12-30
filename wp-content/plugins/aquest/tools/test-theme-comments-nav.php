<?php
/**
 * Standalone regression tests for #521:
 *   wp-content/themes/artaquest-theme/comments.php must escape the HTML anchor
 *   strings returned by get_previous_comments_link() and get_next_comments_link()
 *   with wp_kses_post() rather than esc_url(), which corrupts <a> markup.
 *
 *   php wp-content/plugins/aquest/tools/test-theme-comments-nav.php   (exit 0 pass, 1 fail)
 */

namespace {
	$GLOBALS['T_PASS_REQUIRED']   = false;
	$GLOBALS['T_HAVE_COMMENTS']   = true;
	$GLOBALS['T_COMMENT_PAGES']   = 3;
	$GLOBALS['T_PAGE_COMMENTS']   = true;
	$GLOBALS['T_PREV_LINK']       = null;
	$GLOBALS['T_NEXT_LINK']       = null;
	$GLOBALS['T_COMMENTS_OPEN']   = true;
	$GLOBALS['T_COMMENTS_NUMBER'] = 12;
	$GLOBALS['T_ESC_URL_CALLS']   = 0;
	$GLOBALS['T_KSES_POST_CALLS'] = array();

	function post_password_required() {
		return (bool) $GLOBALS['T_PASS_REQUIRED'];
	}
	function have_comments() {
		return (bool) $GLOBALS['T_HAVE_COMMENTS'];
	}
	function comments_number() {
		echo '12 Comments';
	}
	function wp_list_comments( $args = array() ) {
		echo '<li>Sample comment</li>';
	}
	function get_comment_pages_count() {
		return (int) $GLOBALS['T_COMMENT_PAGES'];
	}
	function get_option( $option, $default = false ) {
		if ( 'page_comments' === $option ) {
			return $GLOBALS['T_PAGE_COMMENTS'];
		}
		return $default;
	}
	function esc_html_e( $text, $domain = '' ) {
		echo htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function esc_html__( $text, $domain = '' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function get_previous_comments_link( $label = '' ) {
		return $GLOBALS['T_PREV_LINK'];
	}
	function get_next_comments_link( $label = '' ) {
		return $GLOBALS['T_NEXT_LINK'];
	}
	function esc_url( $url ) {
		$GLOBALS['T_ESC_URL_CALLS']++;
		// Mimic WordPress esc_url() stripping HTML tag characters from an anchor string.
		$stripped = preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', (string) $url );
		return 'http://' . ltrim( (string) $stripped, '/' );
	}
	function wp_kses_post( $data ) {
		$GLOBALS['T_KSES_POST_CALLS'][] = (string) $data;
		// Strip disallowed script blocks while preserving safe anchor markup.
		$clean = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $data );
		return strip_tags( (string) $clean, '<a><span><strong><em>' );
	}
	function comment_form( $args = array() ) {}
	function comments_open() {
		return (bool) $GLOBALS['T_COMMENTS_OPEN'];
	}
	function get_comments_number() {
		return (int) $GLOBALS['T_COMMENTS_NUMBER'];
	}
	function post_type_supports( $post_type, $feature ) {
		return true;
	}
	function get_post_type() {
		return 'post';
	}

	$comments_tpl = dirname( __DIR__, 3 ) . '/themes/artaquest-theme/comments.php';

	$render = function () use ( $comments_tpl ) {
		ob_start();
		try {
			include $comments_tpl;
			return (string) ob_get_clean();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
	};

	$reset = function () {
		$GLOBALS['T_PASS_REQUIRED']   = false;
		$GLOBALS['T_HAVE_COMMENTS']   = true;
		$GLOBALS['T_COMMENT_PAGES']   = 3;
		$GLOBALS['T_PAGE_COMMENTS']   = true;
		$GLOBALS['T_PREV_LINK']       = null;
		$GLOBALS['T_NEXT_LINK']       = null;
		$GLOBALS['T_COMMENTS_OPEN']   = true;
		$GLOBALS['T_COMMENTS_NUMBER'] = 12;
		$GLOBALS['T_ESC_URL_CALLS']   = 0;
		$GLOBALS['T_KSES_POST_CALLS'] = array();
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

	$prev_anchor = '<a href="https://artaquest.com/sample-post/comment-page-1/#comments">Older Comments</a>';
	$next_anchor = '<a href="https://artaquest.com/sample-post/comment-page-3/#comments">Newer Comments</a>';

	// 1. Both previous and next comment links render as intact <a> elements via wp_kses_post().
	$reset();
	$GLOBALS['T_PREV_LINK'] = $prev_anchor;
	$GLOBALS['T_NEXT_LINK'] = $next_anchor;
	$html                   = $render();
	$ok(
		false !== strpos( $html, '<div class="nav-previous">' . $prev_anchor . '</div>' ),
		'both links: nav-previous renders intact <a> anchor'
	);
	$ok(
		false !== strpos( $html, '<div class="nav-next">' . $next_anchor . '</div>' ),
		'both links: nav-next renders intact <a> anchor'
	);
	$ok(
		0 === $GLOBALS['T_ESC_URL_CALLS'],
		'both links: esc_url() is never called on comment pagination links'
	);
	$ok(
		2 === count( $GLOBALS['T_KSES_POST_CALLS'] ),
		'both links: wp_kses_post() is called for both prev and next links'
	);

	// 2. Only previous link present (last page of comments).
	$reset();
	$GLOBALS['T_PREV_LINK'] = $prev_anchor;
	$GLOBALS['T_NEXT_LINK'] = null;
	$html                   = $render();
	$ok(
		false !== strpos( $html, '<div class="nav-previous">' . $prev_anchor . '</div>' ),
		'prev only: nav-previous renders intact <a> anchor'
	);
	$ok(
		false === strpos( $html, 'class="nav-next"' ),
		'prev only: nav-next wrapper is omitted'
	);

	// 3. Only next link present (first page of comments).
	$reset();
	$GLOBALS['T_PREV_LINK'] = null;
	$GLOBALS['T_NEXT_LINK'] = $next_anchor;
	$html                   = $render();
	$ok(
		false === strpos( $html, 'class="nav-previous"' ),
		'next only: nav-previous wrapper is omitted'
	);
	$ok(
		false !== strpos( $html, '<div class="nav-next">' . $next_anchor . '</div>' ),
		'next only: nav-next renders intact <a> anchor'
	);

	// 4. Single comment page or disabled pagination omits navigation entirely.
	$reset();
	$GLOBALS['T_COMMENT_PAGES'] = 1;
	$GLOBALS['T_PREV_LINK']     = $prev_anchor;
	$html                       = $render();
	$ok(
		false === strpos( $html, 'comment-navigation' ),
		'single page: comment-navigation is omitted'
	);

	$reset();
	$GLOBALS['T_PAGE_COMMENTS'] = false;
	$GLOBALS['T_PREV_LINK']     = $prev_anchor;
	$html                       = $render();
	$ok(
		false === strpos( $html, 'comment-navigation' ),
		'page_comments disabled: comment-navigation is omitted'
	);

	// 5. Disallowed script markup in filtered link is stripped while <a> survives.
	$reset();
	$GLOBALS['T_PREV_LINK'] = $prev_anchor . '<script>alert(1)</script>';
	$html                   = $render();
	$ok(
		false !== strpos( $html, '<div class="nav-previous">' . $prev_anchor . '</div>' )
			&& false === strpos( $html, '<script>' ),
		'sanitization: wp_kses_post() strips <script> while preserving <a>'
	);

	// 6. Static source guard on comments.php.
	$src = (string) file_get_contents( $comments_tpl );
	$ok(
		1 === preg_match( '/wp_kses_post\s*\(\s*\$prev_link\s*\)/', $src )
			&& 1 === preg_match( '/wp_kses_post\s*\(\s*\$next_link\s*\)/', $src ),
		'source guard: comments.php escapes $prev_link and $next_link with wp_kses_post()'
	);
	$ok(
		0 === preg_match( '/esc_url\s*\(\s*\$(?:prev|next)_link\s*\)/', $src ),
		'source guard: comments.php does not pass $prev_link or $next_link to esc_url()'
	);

	foreach ( $lines as $line ) {
		echo $line . "\n";
	}
	$total = $passes + $fails;
	echo "theme-comments-nav: {$passes}/{$total} passed\n";
	exit( 0 === $fails ? 0 : 1 );
}
