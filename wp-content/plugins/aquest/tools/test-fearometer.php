<?php
/**
 * Standalone unit tests for AQ\Fearometer verdict normaliser (score, finish, limit).
 *
 * No WordPress, no database, no network, no relay: stubs only the small WP helpers
 * Fearometer::score(), limit(), and finish() call and drives the `aq_fearometer_verdict`
 * test seam directly.
 *
 *   php wp-content/plugins/aquest/tools/test-fearometer.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_OPTIONS'] = [];
	$GLOBALS['T_FILTERS'] = [];
	$GLOBALS['T_VERDICT'] = null;

	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		if ( null === $text ) {
			return '';
		}
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
		$text = strip_tags( $text );
		if ( $remove_breaks ) {
			$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
		}
		return trim( $text );
	}

	function apply_filters( $hook, $value, ...$args ) {
		$GLOBALS['T_FILTERS'][] = [
			'hook'  => $hook,
			'value' => $value,
			'args'  => $args,
		];
		if ( 'aq_fearometer_verdict' === $hook ) {
			if ( is_callable( $GLOBALS['T_VERDICT'] ) ) {
				return ( $GLOBALS['T_VERDICT'] )( $value, ...$args );
			}
			return $GLOBALS['T_VERDICT'];
		}
		return $value;
	}

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $name ] : $default;
	}

	function sanitize_key( $key ) {
		if ( ! is_scalar( $key ) ) {
			return '';
		}
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	function sanitize_text_field( $str ) {
		$filtered = wp_strip_all_tags( (string) $str, true );
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) );
	}

	require_once dirname( __DIR__ ) . '/src/Fearometer.php';

	$passes = 0;
	$fails  = 0;
	$ok     = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$reset = function ( $verdict = null, $options = [] ) {
		$GLOBALS['T_VERDICT'] = $verdict;
		$GLOBALS['T_OPTIONS'] = $options;
		$GLOBALS['T_FILTERS'] = [];
	};

	// ── 1. Empty / whitespace / tags-only text ────────────────────────────────
	$empty_expected = [
		'fear'       => 0,
		'flagged'    => false,
		'reason'     => '',
		'categories' => [],
	];
	$empty_inputs = [
		'empty string'      => '',
		'whitespace only'   => "   \t\r\n  ",
		'empty HTML tags'   => '<p></p>',
		'nested tags+space' => '<b><i>   </i></b>',
		'script block only' => '<script>alert("x")</script>',
		'style block only'  => '<style>body{color:red}</style>  ',
		'null input'        => null,
	];
	foreach ( $empty_inputs as $name => $sample ) {
		$reset( 99, [ 'aq_mod_threshold' => 1 ] );
		$res = \AQ\Fearometer::score( $sample );
		$ok(
			$res === $empty_expected && count( $GLOBALS['T_FILTERS'] ) === 0,
			"empty/tags-only ($name) returns score 0, not flagged, and never calls filter"
		);
	}

	// ── 2. 'fail' mock, no mock, and unsupported mock types return null ───────
	$reset( 'fail' );
	$ok( \AQ\Fearometer::score( 'hello world' ) === null, "'fail' mock returns null" );
	$ok(
		count( $GLOBALS['T_FILTERS'] ) === 1
		&& $GLOBALS['T_FILTERS'][0]['hook'] === 'aq_fearometer_verdict'
		&& $GLOBALS['T_FILTERS'][0]['value'] === null
		&& $GLOBALS['T_FILTERS'][0]['args'] === [ 'hello world' ],
		"filter receives hook 'aq_fearometer_verdict', default null, and cleaned text"
	);

	$reset( null );
	$ok( \AQ\Fearometer::score( 'hello world' ) === null, 'no mock (null) returns null' );
	$ok( count( $GLOBALS['T_FILTERS'] ) === 1, 'no mock still invokes the filter once' );

	$reset( false );
	$ok( \AQ\Fearometer::score( 'hello world' ) === null, 'boolean false mock returns null' );

	$reset( 'unexpected' );
	$ok( \AQ\Fearometer::score( 'hello world' ) === null, 'non-numeric string mock returns null' );

	// ── 3. Numeric mock & finish() clamping and rounding ──────────────────────
	$reset( -5 );
	$r = \AQ\Fearometer::score( 'test' );
	$ok(
		$r === [ 'fear' => 0, 'flagged' => false, 'reason' => '', 'categories' => [] ],
		'scalar numeric mock -5 clamps to 0 (not flagged)'
	);

	$reset( 0 );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 0 && $r['flagged'] === false, 'scalar numeric mock 0 stays 0 (not flagged)' );

	$reset( 150 );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 100 && $r['flagged'] === true, 'scalar numeric mock 150 clamps to 100 (flagged)' );

	$reset( '85' );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 85 && $r['flagged'] === true, "numeric string mock '85' parses to 85 (flagged)" );

	$reset( 69.6 );
	$r = \AQ\Fearometer::score( 'test' );
	$ok(
		$r['fear'] === 69 && $r['flagged'] === false,
		'scalar float mock 69.6 is cast to (int) 69 in score() before finish()'
	);

	// Array verdicts pass through finish() where float fear is clamped to 0..100 and rounded.
	$reset( [ 'fear' => -5.8 ] );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 0 && $r['flagged'] === false, 'array mock fear -5.8 clamps to 0' );

	$reset( [ 'fear' => 150.4 ] );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 100 && $r['flagged'] === true, 'array mock fear 150.4 clamps to 100' );

	$reset( [ 'fear' => 69.4 ] );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 69 && $r['flagged'] === false, 'array mock fear 69.4 rounds down to 69 (not flagged)' );

	$reset( [ 'fear' => 69.5 ] );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 70 && $r['flagged'] === true, 'array mock fear 69.5 rounds up to 70 (flagged)' );

	$reset( [ 'fear' => 69.6 ] );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 70 && $r['flagged'] === true, 'array mock fear 69.6 rounds up to 70 (flagged)' );

	$reset( [ 'fear' => '42.6' ] );
	$r = \AQ\Fearometer::score( 'test' );
	$ok( $r['fear'] === 43 && $r['flagged'] === false, "array mock numeric string fear '42.6' rounds to 43" );

	$reset( [] );
	$r = \AQ\Fearometer::score( 'test' );
	$ok(
		$r === [ 'fear' => 0, 'flagged' => false, 'reason' => '', 'categories' => [] ],
		'empty array mock defaults fear to 0, not flagged, empty reason/categories'
	);

	// ── 4. Threshold boundary & aq_mod_threshold override ─────────────────────
	$limit = \AQ\Fearometer::LIMIT;
	$ok( $limit === 70, 'Fearometer::LIMIT default constant is 70' );

	$reset( $limit - 1 );
	$ok( \AQ\Fearometer::limit() === $limit, 'limit() returns LIMIT when aq_mod_threshold is unset' );
	$ok( \AQ\Fearometer::score( 'test' )['flagged'] === false, 'no override: LIMIT-1 is not flagged' );

	$reset( $limit );
	$ok( \AQ\Fearometer::score( 'test' )['flagged'] === true, 'no override: LIMIT is flagged' );

	// Out-of-range overrides fall back to LIMIT.
	foreach ( [ 0, -10, 101, 999, 'not-a-number' ] as $bad_thr ) {
		$reset( $limit - 1, [ 'aq_mod_threshold' => $bad_thr ] );
		$ok(
			\AQ\Fearometer::limit() === $limit && \AQ\Fearometer::score( 'test' )['flagged'] === false,
			'aq_mod_threshold=' . var_export( $bad_thr, true ) . ' falls back to LIMIT (LIMIT-1 not flagged)'
		);
		$reset( $limit, [ 'aq_mod_threshold' => $bad_thr ] );
		$ok(
			\AQ\Fearometer::score( 'test' )['flagged'] === true,
			'aq_mod_threshold=' . var_export( $bad_thr, true ) . ' falls back to LIMIT (LIMIT flagged)'
		);
	}

	// Valid overrides in 1..100.
	foreach ( [ 1, 50, 100 ] as $thr ) {
		$reset( $thr - 1, [ 'aq_mod_threshold' => $thr ] );
		$ok(
			\AQ\Fearometer::limit() === $thr && \AQ\Fearometer::score( 'test' )['flagged'] === false,
			"aq_mod_threshold=$thr overrides limit() and leaves " . ( $thr - 1 ) . ' unflagged'
		);
		$reset( $thr, [ 'aq_mod_threshold' => $thr ] );
		$ok(
			\AQ\Fearometer::score( 'test' )['flagged'] === true,
			"aq_mod_threshold=$thr flags score $thr"
		);
	}

	$reset( 41, [ 'aq_mod_threshold' => '42' ] );
	$ok(
		\AQ\Fearometer::limit() === 42 && \AQ\Fearometer::score( 'test' )['flagged'] === false,
		"numeric string aq_mod_threshold='42' overrides limit() to 42"
	);

	// ── 5. Array mock: categories sanitised & empties dropped; reason cleaned ─
	$reset( [
		'fear'       => 82,
		'categories' => [ 'HATE', 'Fear & Panic!', '   ', '!!!', 'self_harm-1', '' ],
		'reason'     => "  <b>Dehumanising</b>\n\t language   aimed at a group.  ",
	] );
	$r = \AQ\Fearometer::score( 'sample comment' );
	$ok(
		array_keys( $r ) === [ 'fear', 'flagged', 'reason', 'categories' ],
		'array mock verdict returns exact public keys'
	);
	$ok(
		$r['fear'] === 82 && $r['flagged'] === true,
		'array mock preserves fear=82 and derives flagged=true'
	);
	$ok(
		$r['categories'] === [ 'hate', 'fearpanic', 'self_harm-1' ],
		'categories are sanitize_key-normalised, empties dropped, and array re-indexed'
	);
	$ok(
		$r['reason'] === 'Dehumanising language aimed at a group.',
		'reason is sanitised via sanitize_text_field (tags stripped, whitespace collapsed)'
	);

	$reset( [
		'fear'       => 10,
		'categories' => [ '', '   ', '@@@' ],
		'reason'     => '<script>bad()</script>   ',
	] );
	$r = \AQ\Fearometer::score( 'sample comment' );
	$ok(
		$r['categories'] === [] && $r['reason'] === '',
		'all-empty categories collapse to [] and script-only reason sanitises to empty string'
	);

	$reset( [ 'fear' => 15, 'categories' => 'HATE' ] );
	$r = \AQ\Fearometer::score( 'sample comment' );
	$ok(
		$r['categories'] === [ 'hate' ],
		'scalar string category is coerced to array and sanitised'
	);

	// ── 6. MAX_CHARS truncation before invoking the filter ────────────────────
	$max = \AQ\Fearometer::MAX_CHARS;
	$ok( $max === 8000, 'Fearometer::MAX_CHARS constant is 8000' );

	$seen_text = null;
	$capture   = function ( $default, $text ) use ( &$seen_text ) {
		$seen_text = $text;
		return 10;
	};

	$reset( $capture );
	$long_ascii = str_repeat( 'a', $max ) . str_repeat( 'b', 500 );
	\AQ\Fearometer::score( $long_ascii );
	$ok(
		mb_strlen( $seen_text ) === $max && strpos( $seen_text, 'b' ) === false,
		'ASCII text longer than MAX_CHARS reaches filter truncated to MAX_CHARS'
	);

	$reset( $capture );
	$exact_ascii = str_repeat( 'z', $max );
	\AQ\Fearometer::score( $exact_ascii );
	$ok(
		$seen_text === $exact_ascii && mb_strlen( $seen_text ) === $max,
		'text of exact MAX_CHARS length reaches filter unchanged'
	);

	$reset( $capture );
	$long_utf8 = str_repeat( 'ğ', $max ) . str_repeat( 'ş', 50 );
	\AQ\Fearometer::score( $long_utf8 );
	$ok(
		mb_strlen( $seen_text ) === $max
		&& strlen( $seen_text ) === $max * 2
		&& strpos( $seen_text, 'ş' ) === false,
		'multibyte UTF-8 text longer than MAX_CHARS is truncated by characters (mb_substr), not bytes'
	);

	$reset( $capture );
	$wrapped_exact = '   <div>' . str_repeat( 'x', $max ) . '</div>   ';
	\AQ\Fearometer::score( $wrapped_exact );
	$ok(
		mb_strlen( $seen_text ) === $max && $seen_text === str_repeat( 'x', $max ),
		'HTML tags and outer whitespace are stripped before MAX_CHARS truncation'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
