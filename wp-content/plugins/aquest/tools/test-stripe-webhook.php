<?php
/**
 * Standalone regression tests for bug #509:
 *   Stripe::verify_webhook() must check all v1= signatures in the Stripe-Signature
 *   header (not only the first), so webhook verification succeeds during Stripe
 *   signing-secret rotation.
 *
 *   php wp-content/plugins/aquest/tools/test-stripe-webhook.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['T_SECRETS'] = array();
}

namespace AQ {
	class Secrets {
		public static function get( $name, $default = '' ) {
			return isset( $GLOBALS['T_SECRETS'][ $name ] ) ? (string) $GLOBALS['T_SECRETS'][ $name ] : (string) $default;
		}
		public static function has( $name ) {
			return self::get( $name ) !== '';
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Stripe.php';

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

	$now     = time();
	$payload = json_encode( array( 'id' => 'evt_test_509', 'type' => 'checkout.session.completed' ) );
	$old_sec = 'whsec_old_rotation_secret';
	$new_sec = 'whsec_new_rotation_secret';
	$sig_old = hash_hmac( 'sha256', $now . '.' . $payload, $old_sec );
	$sig_new = hash_hmac( 'sha256', $now . '.' . $payload, $new_sec );
	$sig_bad = hash_hmac( 'sha256', $now . '.' . $payload, 'whsec_unrelated' );

	$GLOBALS['T_SECRETS']['STRIPE_WEBHOOK_SECRET'] = $new_sec;

	// 1. Single valid v1 signature succeeds
	$ev = \AQ\Stripe::verify_webhook( $payload, "t={$now},v1={$sig_new}" );
	$ok( is_array( $ev ) && ( $ev['id'] ?? '' ) === 'evt_test_509', 'single valid v1 signature verifies' );

	// 2. Rotation case (#509 repro): old v1 first, new v1 second
	$ev = \AQ\Stripe::verify_webhook( $payload, "t={$now},v1={$sig_old},v1={$sig_new}" );
	$ok( is_array( $ev ) && ( $ev['id'] ?? '' ) === 'evt_test_509', 'multiple v1 signatures: second v1 matches (secret rotation)' );

	// 3. Rotation case reversed: new v1 first, old v1 second
	$ev = \AQ\Stripe::verify_webhook( $payload, "t={$now},v1={$sig_new},v1={$sig_old}" );
	$ok( is_array( $ev ) && ( $ev['id'] ?? '' ) === 'evt_test_509', 'multiple v1 signatures: first v1 matches' );

	// 4. Three v1 signatures + unknown v0 scheme, third v1 matches
	$ev = \AQ\Stripe::verify_webhook( $payload, "t={$now},v0=legacy,v1={$sig_bad},v1={$sig_old},v1={$sig_new}" );
	$ok( is_array( $ev ) && ( $ev['id'] ?? '' ) === 'evt_test_509', 'multiple v1 signatures with v0 scheme: third v1 matches' );

	// 5. Whitespace after commas in Stripe-Signature header
	$ev = \AQ\Stripe::verify_webhook( $payload, "t={$now}, v1={$sig_old}, v1={$sig_new}" );
	$ok( is_array( $ev ) && ( $ev['id'] ?? '' ) === 'evt_test_509', 'whitespace after commas handled across multiple v1 signatures' );

	// 6. Empty first v1= followed by valid v1=
	$ev = \AQ\Stripe::verify_webhook( $payload, "t={$now},v1=,v1={$sig_new}" );
	$ok( is_array( $ev ) && ( $ev['id'] ?? '' ) === 'evt_test_509', 'empty v1= followed by valid v1= verifies' );

	// 7. Multiple v1 signatures where none match -> null
	$ev = \AQ\Stripe::verify_webhook( $payload, "t={$now},v1={$sig_old},v1={$sig_bad}" );
	$ok( $ev === null, 'multiple v1 signatures with no match returns null' );

	// 8. Only empty v1= or missing v1 -> null
	$ok( \AQ\Stripe::verify_webhook( $payload, "t={$now},v1=" ) === null, 'only empty v1= returns null' );
	$ok( \AQ\Stripe::verify_webhook( $payload, "t={$now}" ) === null, 'missing v1 returns null' );

	// 9. Expired timestamp rejected even when a later v1 matches
	$stale     = $now - 600;
	$sig_stale = hash_hmac( 'sha256', $stale . '.' . $payload, $new_sec );
	$ok( \AQ\Stripe::verify_webhook( $payload, "t={$stale},v1={$sig_old},v1={$sig_stale}", 300 ) === null, 'expired timestamp rejected even with matching v1' );

	// 10. Non-numeric timestamp rejected
	$ok( \AQ\Stripe::verify_webhook( $payload, "t=notanumber,v1={$sig_new}" ) === null, 'non-numeric timestamp returns null' );

	// 11. Tampered payload rejected
	$ok( \AQ\Stripe::verify_webhook( $payload . ' ', "t={$now},v1={$sig_old},v1={$sig_new}" ) === null, 'tampered payload returns null' );

	// 12. Invalid JSON payload with valid signature -> null
	$bad_json     = '{not-json';
	$sig_bad_json = hash_hmac( 'sha256', $now . '.' . $bad_json, $new_sec );
	$ok( \AQ\Stripe::verify_webhook( $bad_json, "t={$now},v1={$sig_old},v1={$sig_bad_json}" ) === null, 'invalid JSON payload returns null' );

	// 13. Missing webhook secret -> null
	$GLOBALS['T_SECRETS']['STRIPE_WEBHOOK_SECRET'] = '';
	$ok( \AQ\Stripe::verify_webhook( $payload, "t={$now},v1={$sig_new}" ) === null, 'empty STRIPE_WEBHOOK_SECRET returns null' );

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
