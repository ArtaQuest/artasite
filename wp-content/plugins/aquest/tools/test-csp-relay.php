#!/usr/bin/env php
<?php
/**
 * Standalone regression test for the ArtaCast live relay CSP connect-src origin.
 *
 * Extracts and exercises aq_csp_relay_origin() and aq_build_csp_header() directly
 * from wp-content/themes/artaquest-theme/functions.php with stubbed Vault/WP
 * helpers. Exit codes: 0 = pass, 1 = fail, 2 = skip.
 */

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}
}

namespace AQ {
	class CastLive {
		public static $url = '';
		public static function relay_url() {
			return trim( (string) self::$url );
		}
	}
	class Media {
		public static $cdn = '';
		public static function cdn_base() {
			return self::$cdn;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}

	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) {
			return parse_url( $url, $component );
		}
	}

	if ( ! function_exists( 'home_url' ) ) {
		function home_url( $path = '' ) {
			return 'https://artaquest.com' . $path;
		}
	}

	$functions_file = dirname( __DIR__, 3 ) . '/themes/artaquest-theme/functions.php';
	if ( ! is_file( $functions_file ) ) {
		fwrite( STDERR, "SKIP: {$functions_file} not found\n" );
		exit( 2 );
	}

	$src = file_get_contents( $functions_file );
	if ( false === $src ) {
		fwrite( STDERR, "FAIL: unable to read {$functions_file}\n" );
		exit( 1 );
	}

	/**
	 * Extract a top-level named function definition from PHP source using tokens.
	 */
	function aq_test_extract_function( $php_src, $func_name ) {
		$tokens = token_get_all( $php_src );
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
				continue;
			}
			$j = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				$j++;
			}
			if ( $j >= $count || ! is_array( $tokens[ $j ] ) || T_STRING !== $tokens[ $j ][0] || $tokens[ $j ][1] !== $func_name ) {
				continue;
			}
			$out   = '';
			$depth = 0;
			$open  = false;
			for ( $k = $i; $k < $count; $k++ ) {
				$tok = $tokens[ $k ];
				$str = is_array( $tok ) ? $tok[1] : $tok;
				$out .= $str;
				if ( '{' === $str || ( is_array( $tok ) && ( T_CURLY_OPEN === $tok[0] || T_DOLLAR_OPEN_CURLY_BRACES === $tok[0] ) ) ) {
					$depth++;
					$open = true;
				} elseif ( '}' === $str ) {
					$depth--;
					if ( $open && 0 === $depth ) {
						return $out;
					}
				}
			}
		}
		return null;
	}

	$failures = 0;
	$checks   = 0;
	$assert   = function ( $cond, $label ) use ( &$failures, &$checks ) {
		$checks++;
		if ( ! $cond ) {
			$failures++;
			fwrite( STDERR, "FAIL: {$label}\n" );
		}
	};

	$fn_relay = aq_test_extract_function( $src, 'aq_csp_relay_origin' );
	$fn_csp   = aq_test_extract_function( $src, 'aq_build_csp_header' );
	$assert( null !== $fn_relay, 'aq_csp_relay_origin() defined in functions.php' );
	$assert( null !== $fn_csp, 'aq_build_csp_header() defined in functions.php' );
	$assert(
		1 === preg_match( '/header\(\s*aq_build_csp_header\(\s*\)\s*\)\s*;/', $src ),
		'send_headers callback emits header( aq_build_csp_header() )'
	);
	if ( $failures > 0 ) {
		exit( 1 );
	}

	eval( $fn_relay . "\n" . $fn_csp );

	$connect_tokens = function ( $header ) {
		if ( ! preg_match( '/\bconnect-src\s+([^;]+);/', $header, $m ) ) {
			return null;
		}
		return preg_split( '/\s+/', trim( $m[1] ) );
	};

	// Baseline: relay unset.
	\AQ\Media::$cdn    = '';
	\AQ\CastLive::$url = '';
	$baseline_hdr     = aq_build_csp_header();
	$baseline_tokens  = $connect_tokens( $baseline_hdr );
	$assert( is_array( $baseline_tokens ), 'baseline connect-src directive parses' );
	$assert(
		substr( $baseline_hdr, -strlen( 'upgrade-insecure-requests' ) ) === 'upgrade-insecure-requests',
		'baseline CSP header ends with upgrade-insecure-requests'
	);
	$assert(
		in_array( 'wss://*.azurecontainerapps.io', $baseline_tokens, true ),
		'baseline connect-src retains wss://*.azurecontainerapps.io'
	);
	$assert(
		! in_array( 'wss:', $baseline_tokens, true ) && ! in_array( '*', $baseline_tokens, true ),
		'baseline connect-src has no bare wss: and no *'
	);

	// (1) Configured relay origin added cleanly (path/query/credentials stripped, port 443 omitted).
	\AQ\CastLive::$url = 'wss://artacast-live.spaincentral.cloudapp.azure.com/ingest';
	$live_hdr         = aq_build_csp_header();
	$live_tokens      = $connect_tokens( $live_hdr );
	$assert(
		in_array( 'wss://artacast-live.spaincentral.cloudapp.azure.com', $live_tokens, true ),
		'connect-src contains exact wss://<configured host>'
	);
	$assert(
		false === strpos( $live_hdr, '/ingest' ),
		'CSP header does not leak relay path /ingest'
	);
	$assert(
		substr( $live_hdr, -strlen( 'upgrade-insecure-requests' ) ) === 'upgrade-insecure-requests',
		'configured CSP header still ends with upgrade-insecure-requests'
	);
	$assert(
		in_array( 'wss://*.azurecontainerapps.io', $live_tokens, true ),
		'configured connect-src still retains wss://*.azurecontainerapps.io'
	);
	$assert(
		! in_array( 'wss:', $live_tokens, true ) && ! in_array( '*', $live_tokens, true ),
		'configured connect-src has no bare wss: and no *'
	);
	$assert(
		1 === substr_count( $live_hdr, 'wss://artacast-live.spaincentral.cloudapp.azure.com' )
		&& str_replace( ' wss://artacast-live.spaincentral.cloudapp.azure.com', '', $live_hdr ) === $baseline_hdr,
		'relay origin is added to connect-src only and leaves all other directives unchanged'
	);

	$assert(
		'wss://relay.example.com' === aq_csp_relay_origin( 'WSS://Relay.Example.COM:443/ingest?k=v' ),
		'lowercases host, strips default port 443, path, and query'
	);
	$assert(
		'wss://relay.example.com:8443' === aq_csp_relay_origin( 'wss://relay.example.com:8443/ingest' ),
		'preserves non-443 port'
	);
	$assert(
		'wss://relay.example.com' === aq_csp_relay_origin( 'wss://user:pass@relay.example.com/ingest' ),
		'strips credentials from relay URL'
	);

	// Coexistence with Media CDN origin.
	\AQ\Media::$cdn    = 'https://pub-example.r2.dev';
	\AQ\CastLive::$url = 'wss://artacast-live.spaincentral.cloudapp.azure.com/ingest';
	$both_tokens      = $connect_tokens( aq_build_csp_header() );
	$assert(
		in_array( 'https://pub-example.r2.dev', $both_tokens, true )
		&& in_array( 'wss://artacast-live.spaincentral.cloudapp.azure.com', $both_tokens, true ),
		'connect-src preserves CDN origin alongside relay origin'
	);
	\AQ\Media::$cdn = '';

	// (2) Unset or malformed values leave connect-src unchanged with no stray token.
	$malformed = array(
		'',
		'   ',
		'not-a-url',
		'wss://',
		'wss:///ingest',
		'wss://-bad.example.com/ingest',
		'wss://bad..example.com/ingest',
		'wss://singlelabel/ingest',
		'wss://relay.example.com:99999/ingest',
	);
	foreach ( $malformed as $val ) {
		\AQ\CastLive::$url = $val;
		$hdr              = aq_build_csp_header();
		$assert(
			'' === aq_csp_relay_origin( $val ) && $hdr === $baseline_hdr,
			'malformed/unset value adds nothing: ' . var_export( $val, true )
		);
	}

	// (3) Hostile values (space, ';', '*', quotes, comma, CRLF, non-wss scheme) add nothing.
	$hostile = array(
		'wss://relay.example.com https://evil.example.com',
		'wss://relay.example.com; script-src *',
		'wss://relay.example.com/ingest;default-src',
		'wss://*.example.com/ingest',
		'*',
		"wss://relay.example.com'unsafe-eval'",
		'wss://relay.example.com"evil',
		'wss://a.example.com,wss://b.example.com',
		"wss://relay.example.com\r\nX-Injected: 1",
		'ws://relay.example.com/ingest',
		'https://relay.example.com/ingest',
		'http://relay.example.com/ingest',
		'javascript:alert(1)',
	);
	foreach ( $hostile as $val ) {
		\AQ\CastLive::$url = $val;
		$hdr              = aq_build_csp_header();
		$assert(
			'' === aq_csp_relay_origin( $val ) && $hdr === $baseline_hdr,
			'hostile value adds nothing: ' . var_export( $val, true )
		);
	}

	if ( $failures > 0 ) {
		fwrite( STDERR, "test-csp-relay: {$failures} of {$checks} checks failed\n" );
		exit( 1 );
	}
	echo "PASS: test-csp-relay ({$checks} checks)\n";
	exit( 0 );
}
