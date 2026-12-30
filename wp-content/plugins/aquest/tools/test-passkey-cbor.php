<?php
/**
 * Standalone unit & regression tests for AQ\Passkey CBOR bounds, item-count, depth checks,
 * and Passkey::register() DoS/truncation handling (#528).
 *
 *   php wp-content/plugins/aquest/tools/test-passkey-cbor.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	class Api {
		public static function via_token() { return false; }
	}
	class Rest {
		public static function uid() { return 42; }
		public static function p( $req, $k, $def = '' ) {
			return is_array( $req ) && array_key_exists( $k, $req ) ? $req[ $k ] : $def;
		}
		public static function err( $code, $msg, $status = 400 ) {
			return [ 'error' => $code, 'message' => $msg, 'status' => $status ];
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) { define( 'MINUTE_IN_SECONDS', 60 ); }

	$GLOBALS['aq_test_transients'] = [];

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $k, $def = false ) {
			return $k === 'aq_passkey_table_version' ? '1' : $def;
		}
	}
	if ( ! function_exists( 'get_transient' ) ) {
		function get_transient( $k ) {
			return $GLOBALS['aq_test_transients'][ $k ] ?? false;
		}
	}
	if ( ! function_exists( 'delete_transient' ) ) {
		function delete_transient( $k ) {
			unset( $GLOBALS['aq_test_transients'][ $k ] );
			return true;
		}
	}
	if ( ! function_exists( 'home_url' ) ) {
		function home_url( $path = '' ) { return 'https://artaquest.org' . $path; }
	}
	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	}

	require_once dirname( __DIR__ ) . '/src/Passkey.php';

	$warnings = [];
	set_error_handler( static function ( $errno, $errstr, $errfile, $errline ) use ( &$warnings ) {
		$warnings[] = "$errstr ($errfile:$errline)";
		return true;
	} );

	$passes = 0;
	$fails  = 0;
	$ok = static function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$cbor_ref = new \ReflectionMethod( \AQ\Passkey::class, 'cbor' );
	if ( PHP_VERSION_ID < 80100 ) { $cbor_ref->setAccessible( true ); }
	$cbor = static function ( $bin ) use ( $cbor_ref ) {
		$off = 0;
		return $cbor_ref->invokeArgs( null, [ $bin, &$off ] );
	};

	$cose_ref = new \ReflectionMethod( \AQ\Passkey::class, 'cose_to_pem' );
	if ( PHP_VERSION_ID < 80100 ) { $cose_ref->setAccessible( true ); }
	$cose_to_pem = static function ( $bin ) use ( $cose_ref ) {
		return $cose_ref->invoke( null, $bin );
	};

	// ── 1. OOM / CPU DoS & bounds checks on Passkey::cbor() ──────────────────
	$ok( $cbor( '' ) === null, 'empty input returns null' );
	$ok( $cbor( "\x9a\x7f\xff\xff\xff" ) === null, '5-byte OOM array payload (2^31-1 items) returns null immediately' );
	$ok( $cbor( "\xba\x7f\xff\xff\xff" ) === null, '5-byte OOM map payload (2^31-1 pairs) returns null immediately' );
	$ok( $cbor( "\x18" ) === null, 'truncated uint8 (0 trailing bytes) returns null' );
	$ok( $cbor( "\x19" ) === null, 'truncated uint16 (0 trailing bytes) returns null' );
	$ok( $cbor( "\x19\x01" ) === null, 'truncated uint16 (1 trailing byte) returns null' );
	$ok( $cbor( "\x1a\x01\x02\x03" ) === null, 'truncated uint32 (3 trailing bytes) returns null' );
	$ok( $cbor( "\x1b\x01\x02\x03\x04\x05\x06\x07" ) === null, 'truncated uint64 (7 trailing bytes) returns null' );
	$ok( $cbor( "\x45abc" ) === null, 'truncated byte string (claims 5, has 3) returns null' );
	$ok( $cbor( "\x65abc" ) === null, 'truncated text string (claims 5, has 3) returns null' );
	$ok( $cbor( "\x5b\xff\xff\xff\xff\xff\xff\xff\xff" ) === null, 'uint64 max byte string (negative signed int64) returns null' );
	$ok( $cbor( "\x9b\xff\xff\xff\xff\xff\xff\xff\xff" ) === null, 'uint64 max array (negative signed int64) returns null' );
	$ok( $cbor( "\xbb\xff\xff\xff\xff\xff\xff\xff\xff" ) === null, 'uint64 max map (negative signed int64) returns null' );
	$ok( $cbor( "\x9f\xff" ) === null, 'indefinite-length array (ai=31) returns null' );
	$ok( $cbor( "\x1c" ) === null, 'reserved additional info (ai=28) returns null' );
	$ok( $cbor( "\x8a\x00\x01" ) === null, 'array length exceeding remaining bytes returns null' );
	$ok( $cbor( "\xaa" . str_repeat( "\x00", 10 ) ) === null, 'map pair count exceeding remaining bytes / 2 returns null' );
	$ok( $cbor( "\xa1\x80\x00" ) === null, 'map with non-scalar (array) key returns null without warning' );

	// ── 2. Container item-count cap (CBOR_MAX_ITEMS = 256) ───────────────────
	$arr_256 = $cbor( "\x99\x01\x00" . str_repeat( "\x00", 256 ) );
	$ok( is_array( $arr_256 ) && count( $arr_256 ) === 256, '256-item array succeeds at cap boundary' );
	$ok( $cbor( "\x99\x01\x01" . str_repeat( "\x00", 257 ) ) === null, '257-item array rejected above cap' );

	$map_256_body = '';
	for ( $i = 0; $i < 256; $i++ ) {
		$map_256_body .= ( $i < 24 ? chr( $i ) : "\x18" . chr( $i ) ) . "\x01";
	}
	$map_256 = $cbor( "\xb9\x01\x00" . $map_256_body );
	$ok( is_array( $map_256 ) && count( $map_256 ) === 256, '256-pair map succeeds at cap boundary' );
	$ok( $cbor( "\xb9\x01\x01" . $map_256_body . "\x19\x01\x00\x01" ) === null, '257-pair map rejected above cap' );

	// ── 3. Recursion depth cap (CBOR_MAX_DEPTH = 16) ─────────────────────────
	$ok( $cbor( str_repeat( "\x81", 1000 ) ) === null, '1000 nested 0x81 arrays returns null without stack overflow' );
	$ok( $cbor( str_repeat( "\x81", 16 ) . "\x00" ) === null, '16 nested arrays + leaf hits depth cap and returns null' );
	$deep_15 = $cbor( str_repeat( "\x81", 15 ) . "\x00" );
	$ok( is_array( $deep_15 ), '15 nested arrays + leaf succeeds within depth cap' );

	// Truncated nested item inside valid outer map must fail the whole decode.
	$outer_with_bad_inner = "\xa2\x61a\x01\x61b\x45abc";
	$ok( $cbor( $outer_with_bad_inner ) === null, 'truncated nested value fails entire outer map decode' );

	// ── 4. Valid CBOR & COSE ES256 key decoding ──────────────────────────────
	$cose_x   = str_repeat( "\xaa", 32 );
	$cose_y   = str_repeat( "\xbb", 32 );
	$cose_bin = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $cose_x . "\x22\x58\x20" . $cose_y;
	$cose_map = $cbor( $cose_bin );
	$ok(
		is_array( $cose_map ) && ( $cose_map['3'] ?? null ) === -7
			&& ( $cose_map['-2'] ?? '' ) === $cose_x && ( $cose_map['-3'] ?? '' ) === $cose_y,
		'valid ES256 COSE key CBOR map decodes accurately'
	);
	$pem = $cose_to_pem( $cose_bin );
	$ok( strpos( $pem, '-----BEGIN PUBLIC KEY-----' ) === 0 && strpos( $pem, '-----END PUBLIC KEY-----' ) !== false, 'cose_to_pem produces valid PEM for ES256 key' );

	// Malformed COSE key where -2 is an array instead of 32-byte string.
	$bad_cose = "\xa3\x03\x26\x21\x80\x22\x58\x20" . $cose_y;
	$ok( $cose_to_pem( $bad_cose ) === '', 'cose_to_pem rejects non-string -2 coordinate without warning' );

	// ── 5. Passkey::register() end-to-end returns HTTP 400 bad_attestation ───
	$run_register = static function ( $att_b64u ) {
		$ch = 'test-challenge-528';
		$GLOBALS['aq_test_transients']['aq_pk_reg_42'] = $ch;
		$cdj = json_encode( [
			'type'      => 'webauthn.create',
			'challenge' => $ch,
			'origin'    => 'https://artaquest.org',
		] );
		return \AQ\Passkey::register( [
			'clientDataJSON'    => \AQ\Passkey::b64u_enc( $cdj ),
			'attestationObject' => $att_b64u,
			'label'             => 'Test',
		] );
	};

	$r1 = $run_register( 'mn____8' ); // base64url("\x9a\x7f\xff\xff\xff")
	$ok( ( $r1['error'] ?? '' ) === 'bad_attestation' && ( $r1['status'] ?? 0 ) === 400, 'register() returns 400 bad_attestation for 5-byte OOM payload (mn____8)' );

	$r2 = $run_register( 'GQ' ); // base64url("\x19")
	$ok( ( $r2['error'] ?? '' ) === 'bad_attestation' && ( $r2['status'] ?? 0 ) === 400, 'register() returns 400 bad_attestation for 1-byte truncated payload (GQ)' );

	$r3 = $run_register( \AQ\Passkey::b64u_enc( str_repeat( "\x81", 1000 ) ) );
	$ok( ( $r3['error'] ?? '' ) === 'bad_attestation' && ( $r3['status'] ?? 0 ) === 400, 'register() returns 400 bad_attestation for 1000 nested 0x81 payload' );

	// Map with authData as an array instead of byte string.
	$r4 = $run_register( \AQ\Passkey::b64u_enc( "\xa1\x68authData\x81\x01" ) );
	$ok( ( $r4['error'] ?? '' ) === 'bad_attestation' && ( $r4['status'] ?? 0 ) === 400, 'register() returns 400 bad_attestation when authData is an array' );

	// Valid authData header but credIdLen exceeds remaining bytes.
	$rp_hash  = hash( 'sha256', 'artaquest.org', true );
	$bad_auth = $rp_hash . "\x45" . "\x00\x00\x00\x00" . str_repeat( "\x00", 16 ) . "\x01\x00" . 'short';
	$att_map  = "\xa1\x68authData\x58" . chr( strlen( $bad_auth ) ) . $bad_auth;
	$r5       = $run_register( \AQ\Passkey::b64u_enc( $att_map ) );
	$ok( ( $r5['error'] ?? '' ) === 'bad_attestation' && ( $r5['status'] ?? 0 ) === 400, 'register() returns 400 bad_attestation when credIdLen exceeds authData length' );

	// ── 6. Zero PHP warnings/notices across entire run ───────────────────────
	if ( count( $warnings ) > 0 ) {
		foreach ( $warnings as $w ) { echo "WARN  $w\n"; }
	}
	$ok( count( $warnings ) === 0, 'zero PHP warnings/notices emitted during all tests' );

	echo $fails ? "✗ $fails FAILED ($passes passed)\n" : "✓ $passes/$passes passed\n";
	exit( $fails ? 1 : 0 );
}
