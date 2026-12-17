<?php
/**
 * Standalone unit tests for AQ\Svg (allow-list sanitiser, refusals, fixed point, is_clean).
 *
 *   php wp-content/plugins/aquest/tools/test-svg.php   (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	if ( ! function_exists( 'size_format' ) ) {
		function size_format( $bytes ) {
			return (string) (int) $bytes . ' B';
		}
	}

	if ( ! class_exists( '\\DOMDocument' ) ) {
		echo "SKIP  ext-dom not available\n";
		exit( 2 );
	}

	require_once dirname( __DIR__ ) . '/src/Svg.php';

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

	$refused = function ( $svg, $label ) use ( $ok ) {
		$res = \AQ\Svg::clean( $svg );
		$ok(
			isset( $res['ok'] ) && false === $res['ok']
				&& '' === ( $res['svg'] ?? null )
				&& is_string( $res['why'] ?? null ) && '' !== trim( $res['why'] ),
			"refused: $label"
		);
	};

	$NS = 'http://www.w3.org/2000/svg';

	// ── 1. Valid animated scene + fixed point ─────────────────────────────────
	$valid_scene = <<<SVG
<svg xmlns="$NS" viewBox="0 0 100 100" width="100" height="100">
  <title>Pulse</title>
  <defs>
    <linearGradient id="g" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0%" stop-color="#FFA642"/>
      <stop offset="100%" stop-color="#42A6FF"/>
    </linearGradient>
    <circle id="dot" cx="10" cy="10" r="4" fill="#FFA642"/>
  </defs>
  <style type="text/css">@keyframes pulse { from { opacity: 0.4; } to { opacity: 1; } } .p { animation: pulse 2s infinite; }</style>
  <rect class="p" x="0" y="0" width="100" height="100" fill="url(#g)"/>
  <use href="#dot" x="20" y="20"/>
  <path d="M10 50 L90 50" stroke="#42A6FF" stroke-width="2" vector-effect="non-scaling-stroke">
    <animate attributeName="opacity" from="0.4" to="1" dur="2s" repeatCount="indefinite"/>
    <animateTransform attributeName="transform" type="rotate" from="0 50 50" to="360 50 50" dur="4s" repeatCount="indefinite"/>
  </path>
  <text x="50" y="90" text-anchor="middle">ok</text>
</svg>
SVG;

	$cleaned = \AQ\Svg::clean( $valid_scene );
	$ok( true === ( $cleaned['ok'] ?? null ) && '' === ( $cleaned['why'] ?? null ) && '' !== ( $cleaned['svg'] ?? '' ), 'valid animated scene passes clean()' );
	$ok( \AQ\Svg::is_clean( $cleaned['svg'] ) === true, 'is_clean(clean(x)["svg"]) is true (fixed point)' );
	$cleaned_again = \AQ\Svg::clean( $cleaned['svg'] );
	$ok( true === ( $cleaned_again['ok'] ?? null ) && $cleaned_again['svg'] === $cleaned['svg'], 'clean(clean(x)["svg"]) is byte-identical' );

	// ── 2. Refusals (ok === false, non-empty why) ─────────────────────────────
	$refused( "<svg xmlns=\"$NS\"><script>alert(1)</script></svg>", '<script> element' );
	$refused( "<svg xmlns=\"$NS\" onload=\"alert(1)\"><rect width=\"10\" height=\"10\"/></svg>", 'onload event attribute on <svg>' );
	$refused( "<svg xmlns=\"$NS\"><rect width=\"10\" height=\"10\" onclick=\"alert(1)\"/></svg>", 'onclick event attribute on <rect>' );
	$refused( "<svg xmlns=\"$NS\"><rect width=\"10\" height=\"10\" ONMOUSEOVER=\"alert(1)\"/></svg>", 'uppercase ONMOUSEOVER event attribute' );
	$refused( "<svg xmlns=\"$NS\"><foreignObject width=\"10\" height=\"10\"><div xmlns=\"http://www.w3.org/1999/xhtml\">x</div></foreignObject></svg>", '<foreignObject> element' );
	$refused( "<svg xmlns=\"$NS\"><use href=\"https://evil.example/a.svg#x\"/></svg>", 'external href on <use>' );
	$refused( "<svg xmlns=\"$NS\" xmlns:xlink=\"http://www.w3.org/1999/xlink\"><use xlink:href=\"https://evil.example/a.svg#x\"/></svg>", 'external xlink:href on <use>' );
	$refused( "<svg xmlns=\"$NS\"><use href=\"javascript:alert(1)\"/></svg>", 'javascript: href on <use>' );
	$refused( "<svg xmlns=\"$NS\"><use href=\"&#106;avascript:alert(1)\"/></svg>", 'entity-encoded javascript: href on <use>' );
	$refused( "<svg xmlns=\"$NS\"><style>rect { fill: url(https://evil.example/beacon.png); }</style><rect width=\"10\" height=\"10\"/></svg>", 'remote url() in <style>' );
	$refused( "<svg xmlns=\"$NS\"><rect width=\"10\" height=\"10\" style=\"fill: url('https://evil.example/beacon.png')\"/></svg>", 'remote url() in inline style attribute' );
	$refused( "<svg xmlns=\"$NS\"><style>@import url(\"https://evil.example/a.css\");</style></svg>", '@import in <style>' );
	$refused( "<svg xmlns=\"$NS\"><foobar/></svg>", 'unknown element <foobar>' );
	$refused( "<svg xmlns=\"$NS\" xmlns:h=\"http://www.w3.org/1999/xhtml\"><h:div>x</h:div></svg>", 'non-SVG namespace element' );
	$refused( "<svg xmlns=\"$NS\"><rect width=\"10\" height=\"10\"><set attributeName=\"href\" to=\"javascript:alert(1)\"/></rect></svg>", 'SMIL <set> targeting href' );
	$refused( "<svg xmlns=\"$NS\"><defs><circle id=\"a\" r=\"1\"/><g id=\"b\"><use href=\"#a\"/></g></defs><use href=\"#b\"/></svg>", 'chained <use> reference' );
	$direct_chain = \AQ\Svg::clean( "<svg xmlns=\"$NS\"><defs><circle id=\"a\" r=\"1\"/><use id=\"b\" href=\"#a\"/></defs><use href=\"#b\"/></svg>" );
	$ok( false === ( $direct_chain['ok'] ?? null ) && '' === ( $direct_chain['svg'] ?? null ) && false !== strpos( (string) ( $direct_chain['why'] ?? '' ), 'chained reuse' ), 'refused: direct <use> to <use> chain' );
	$self_use = \AQ\Svg::clean( "<svg xmlns=\"$NS\"><use id=\"a\" href=\"#a\"/></svg>" );
	$ok( false === ( $self_use['ok'] ?? null ) && '' === ( $self_use['svg'] ?? null ) && false !== strpos( (string) ( $self_use['why'] ?? '' ), 'chained reuse' ), 'refused: self-referencing <use>' );
	$refused( "<svg xmlns=\"$NS\"><use href=\"#missing\"/></svg>", 'dangling <use> reference' );
	$refused( "<!DOCTYPE svg><svg xmlns=\"$NS\"/>", 'DOCTYPE declaration' );
	$refused( "<?xml-stylesheet type=\"text/css\" href=\"https://evil.example/x.css\"?><svg xmlns=\"$NS\"/>", 'xml-stylesheet processing instruction' );

	// ── 3. is_clean() negative cases ──────────────────────────────────────────
	$ok( \AQ\Svg::is_clean( $valid_scene ) === false, 'is_clean() is false for unnormalised author bytes (extra whitespace)' );

	$with_comment_and_xlink = "<svg xmlns=\"$NS\" xmlns:xlink=\"http://www.w3.org/1999/xlink\"><!-- strip me --><defs><circle id=\"d\" r=\"2\"/></defs><use href=\"#d\" xlink:href=\"#d\"/></svg>";
	$norm = \AQ\Svg::clean( $with_comment_and_xlink );
	$ok( true === ( $norm['ok'] ?? null ), 'SVG with comment and redundant xlink:href passes clean()' );
	$ok( \AQ\Svg::is_clean( $with_comment_and_xlink ) === false, 'is_clean() is false when comment/redundant xlink:href was stripped' );
	$ok( \AQ\Svg::is_clean( $norm['svg'] ) === true, 'is_clean() is true on normalised output after strip' );
	$ok( \AQ\Svg::is_clean( "<svg xmlns=\"$NS\"><script>alert(1)</script></svg>" ) === false, 'is_clean() is false on refused SVG' );

	// ── 4. Garbage input ──────────────────────────────────────────────────────
	$refused( '', 'empty string' );
	$ok( \AQ\Svg::is_clean( '' ) === false, 'is_clean() is false on empty string' );
	$refused( 'not xml at all', 'non-XML text' );
	$refused( "<svg xmlns=\"$NS\"><rect></svg>", 'malformed XML' );
	$refused( '<html><body>hi</body></html>', 'non-SVG root element' );
	$refused( "\xFF\xFE<svg xmlns=\"$NS\"/>", 'invalid UTF-8' );

	echo $fails ? "✗ $fails FAILED ($passes passed)\n" : "✓ $passes/$passes passed\n";
	exit( $fails ? 1 : 0 );
}
