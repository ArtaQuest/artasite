<?php
/**
 * Standalone unit tests for AQ\KaggleId handle helpers: norm() and plausible() via Reflection.
 *
 *   php wp-content/plugins/aquest/tools/test-kaggle-id.php   (exit 0 pass, 1 fail)
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'DAY_IN_SECONDS', 86400 );

	require_once dirname( __DIR__ ) . '/src/KaggleId.php';

	$norm_ref = new \ReflectionMethod( \AQ\KaggleId::class, 'norm' );
	$norm_ref->setAccessible( true );
	$plausible_ref = new \ReflectionMethod( \AQ\KaggleId::class, 'plausible' );
	$plausible_ref->setAccessible( true );

	$norm      = static function ( $s ) use ( $norm_ref ) { return $norm_ref->invoke( null, $s ); };
	$plausible = static function ( $h ) use ( $plausible_ref ) { return $plausible_ref->invoke( null, $h ); };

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

	// ── 1. norm() ─────────────────────────────────────────────────────────────
	$ok( $norm( 'ArashUser' ) === 'arashuser', 'norm() lowercases mixed case' );
	$ok( $norm( 'KAGGLE-123' ) === 'kaggle-123', 'norm() lowercases uppercase with digits and hyphen' );
	$ok( $norm( "  Alice-99 \t\n" ) === 'alice-99', 'norm() trims leading and trailing whitespace' );
	$ok( $norm( 'already-clean-1' ) === 'already-clean-1', 'norm() preserves already-normalized handle' );
	$ok( $norm( '' ) === '', 'norm() handles empty string' );
	$ok( $norm( "   \t\r\n  " ) === '', 'norm() trims whitespace-only string to empty' );
	$ok( $norm( null ) === '', 'norm() coerces null to empty string' );
	$ok( $norm( 12345 ) === '12345', 'norm() coerces integer to string' );

	// ── 2. plausible() — valid handles ────────────────────────────────────────
	$ok( $plausible( 'ab' ) === true, 'plausible() accepts 2-char minimum length (letters)' );
	$ok( $plausible( 'a0' ) === true, 'plausible() accepts 2-char letter+digit' );
	$ok( $plausible( '9z' ) === true, 'plausible() accepts leading digit' );
	$ok( $plausible( 'arash-94' ) === true, 'plausible() accepts internal hyphen' );
	$ok( $plausible( 'a--b' ) === true, 'plausible() accepts consecutive internal hyphens' );
	$ok( $plausible( 'a-' ) === true, 'plausible() accepts trailing hyphen per regex' );
	$ok( $plausible( str_repeat( 'a', 80 ) ) === true, 'plausible() accepts 80-char maximum length' );

	// ── 3. plausible() — invalid handles ──────────────────────────────────────
	$ok( $plausible( '' ) === false, 'plausible() rejects empty string' );
	$ok( $plausible( 'a' ) === false, 'plausible() rejects 1-char handle (below min length 2)' );
	$ok( $plausible( str_repeat( 'a', 81 ) ) === false, 'plausible() rejects 81-char handle (above regex max 80)' );
	$ok( $plausible( str_repeat( 'a', 121 ) ) === false, 'plausible() rejects 121-char handle (above 120 cap)' );
	$ok( $plausible( '-abc' ) === false, 'plausible() rejects leading hyphen' );
	$ok( $plausible( '-' ) === false, 'plausible() rejects single hyphen' );
	$ok( $plausible( 'Alice' ) === false, 'plausible() rejects un-normalized uppercase' );
	$ok( $plausible( 'foo bar' ) === false, 'plausible() rejects internal space' );
	$ok( $plausible( ' abc' ) === false, 'plausible() rejects leading space' );
	$ok( $plausible( 'abc ' ) === false, 'plausible() rejects trailing space' );
	$ok( $plausible( 'foo_bar' ) === false, 'plausible() rejects underscore' );
	$ok( $plausible( 'foo.bar' ) === false, 'plausible() rejects dot' );
	$ok( $plausible( 'kaggle/user' ) === false, 'plausible() rejects slash' );
	$ok( $plausible( "a\nb" ) === false, 'plausible() rejects internal newline' );
	$ok( $plausible( 'üser' ) === false, 'plausible() rejects non-ASCII characters' );

	// ── 4. norm() -> plausible() pipeline ─────────────────────────────────────
	$ok( $plausible( $norm( '  Arash-94  ' ) ) === true, 'norm() then plausible() accepts trimmed mixed-case handle' );
	$ok( $plausible( $norm( '   ' ) ) === false, 'norm() then plausible() rejects whitespace-only input' );
	$ok( $plausible( $norm( '  -LeadingHyphen  ' ) ) === false, 'norm() then plausible() still rejects leading hyphen' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
