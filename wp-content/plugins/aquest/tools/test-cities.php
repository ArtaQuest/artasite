<?php
/**
 * Standalone unit tests for AQ\Cities::fold() and consistency with data/cities.tsv.
 *
 *   php wp-content/plugins/aquest/tools/test-cities.php   (exit 0 pass, 1 fail)
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'AQ_DIR', dirname( __DIR__ ) );

	require_once dirname( __DIR__ ) . '/src/Cities.php';

	$passes = 0;
	$fails  = 0;
	$ok = function ( $cond, $label, $detail = '' ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label" . ( $detail !== '' ? " — $detail" : '' ) . "\n";
		}
	};

	$eq = function ( $actual, $expected, $label ) use ( $ok ) {
		$ok(
			$actual === $expected,
			$label,
			sprintf( 'got %s, expected %s', var_export( $actual, true ), var_export( $expected, true ) )
		);
	};

	// ── 1. Plain ASCII, whitespace, mixed case ────────────────────────────────
	$eq( \AQ\Cities::fold( '  Tehran ' ), 'tehran', 'fold() trims surrounding whitespace and lowercases' );
	$eq( \AQ\Cities::fold( 'New York City' ), 'new york city', 'fold() preserves internal spaces and lowercases mixed case' );
	$eq( \AQ\Cities::fold( 'ISTANBUL' ), 'istanbul', 'fold() lowercases all-caps ASCII' );
	$eq( \AQ\Cities::fold( '   ' ), '', 'fold() folds whitespace-only string to empty string' );
	$eq( \AQ\Cities::fold( '' ), '', 'fold() folds empty string to empty string' );
	$eq( \AQ\Cities::fold( 'Area 51' ), 'area 51', 'fold() keeps digits' );

	// ── 2. Accents / diacritics ───────────────────────────────────────────────
	$eq( \AQ\Cities::fold( 'São Paulo' ), 'sao paulo', 'fold() transliterates São Paulo -> sao paulo' );
	$eq( \AQ\Cities::fold( 'Zürich' ), 'zurich', 'fold() transliterates Zürich -> zurich' );
	$eq( \AQ\Cities::fold( 'Kraków' ), 'krakow', 'fold() transliterates Kraków -> krakow' );
	$eq( \AQ\Cities::fold( 'Bogotá' ), 'bogota', 'fold() transliterates Bogotá -> bogota' );
	$eq( \AQ\Cities::fold( 'Brasília' ), 'brasilia', 'fold() transliterates Brasília -> brasilia' );
	$eq( \AQ\Cities::fold( 'Córdoba' ), 'cordoba', 'fold() transliterates Córdoba -> cordoba' );
	$eq( \AQ\Cities::fold( 'Lomé' ), 'lome', 'fold() transliterates Lomé -> lome' );
	$eq( \AQ\Cities::fold( 'İzmir' ), 'izmir', 'fold() transliterates Turkish dotted İ (İzmir -> izmir)' );

	// ── 3. Punctuation removed ────────────────────────────────────────────────
	$eq( \AQ\Cities::fold( "St. John's" ), 'st johns', "fold() strips period and apostrophe from St. John's" );
	$eq( \AQ\Cities::fold( 'Stratford-upon-Avon' ), 'stratforduponavon', 'fold() strips hyphens from hyphenated names' );
	$eq( \AQ\Cities::fold( 'Mbuji-Mayi' ), 'mbujimayi', 'fold() strips hyphen from Mbuji-Mayi' );
	$eq( \AQ\Cities::fold( 'Xi’an' ), 'xian', 'fold() strips curly apostrophe from Xi’an' );
	$eq( \AQ\Cities::fold( 'Saint-Étienne' ), 'saintetienne', 'fold() strips hyphen and folds accent in Saint-Étienne' );

	// ── 4. Non-string input does not error ────────────────────────────────────
	$eq( \AQ\Cities::fold( null ), '', 'fold(null) returns empty string without error' );
	$eq( \AQ\Cities::fold( 0 ), '0', 'fold(0) coerces int to string' );
	$eq( \AQ\Cities::fold( 12345 ), '12345', 'fold(12345) coerces int to string' );
	$eq( \AQ\Cities::fold( false ), '', 'fold(false) returns empty string' );
	$eq( \AQ\Cities::fold( true ), '1', 'fold(true) returns "1"' );

	// ── 5. Consistency with data/cities.tsv ───────────────────────────────────
	$tsv = \AQ\Cities::FILE;
	$ok( is_readable( $tsv ), 'data/cities.tsv is readable' );

	if ( is_readable( $tsv ) ) {
		$fh            = fopen( $tsv, 'r' );
		$total         = 0;
		$exact_match   = 0;
		$dual_match    = 0; // cities-build.mjs emits "$a $b" when fold(name) !== fold(ascii)
		$punct_diff    = 0; // column 2 retains punctuation stripped by fold()
		$iconv_diff    = 0; // other transliteration differences
		$sample_punct  = [];
		$sample_iconv  = [];

		while ( ( $line = fgets( $fh ) ) !== false ) {
			$p = explode( "\t", rtrim( $line, "\r\n" ) );
			if ( count( $p ) < 8 ) {
				continue;
			}
			$total++;
			$name   = $p[0];
			$search = $p[1];
			$folded = \AQ\Cities::fold( $name );

			if ( $folded === $search ) {
				$exact_match++;
			} elseif ( $folded !== '' && str_starts_with( $search, $folded . ' ' ) ) {
				$dual_match++;
			} else {
				$clean_search = preg_replace( '/[^a-z0-9 ]+/', '', $search );
				if ( $folded === $clean_search || ( $folded !== '' && str_starts_with( $clean_search, $folded . ' ' ) ) ) {
					$punct_diff++;
					if ( count( $sample_punct ) < 5 ) {
						$sample_punct[] = sprintf( '%s => fold=%s vs col2=%s', $name, $folded, $search );
					}
				} else {
					$iconv_diff++;
					if ( count( $sample_iconv ) < 10 ) {
						$sample_iconv[] = sprintf( '%s => fold=%s vs col2=%s', $name, $folded, $search );
					}
				}
			}
		}
		fclose( $fh );

		$ok( $total > 30000, "data/cities.tsv has expected row count ($total rows)" );
		$ok(
			$punct_diff === 0 && $iconv_diff === 0,
			sprintf(
				'gazetteer fold consistency: %d exact, %d dual-name, %d punct-diff, %d iconv-diff (of %d)',
				$exact_match,
				$dual_match,
				$punct_diff,
				$iconv_diff,
				$total
			),
			'punct=[' . implode( '; ', $sample_punct ) . '] iconv=[' . implode( '; ', $sample_iconv ) . ']'
		);
	}

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
