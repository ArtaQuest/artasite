<?php
/**
 * Upgrade cleanup for leftover Neon Google login values in AQ Security.
 *
 * No WordPress: a temp WP_CONTENT_DIR, real SecretRegistry + Vault, stub Watchdog.
 * Run: php wp-content/plugins/aquest/tools/test-neon-google-purge.php
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'AUTH_KEY', str_repeat( 'K', 64 ) );
	define( 'AUTH_SALT', str_repeat( 'S', 64 ) );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/aq-neon-purge-test-' . getmypid() );
	@mkdir( WP_CONTENT_DIR );
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
}
namespace AQ {
	final class Watchdog {
		public static $log = [];
		public static function accept_vault_change( $why ) { self::$log[] = $why; }
		public static function note( $l ) { self::$log[] = $l; }
	}
	require __DIR__ . '/../src/SecretRegistry.php';
	require __DIR__ . '/../src/Vault.php';
	require __DIR__ . '/../src/Secrets.php';

	$fail = 0;
	$ok = function ( $c, $m ) use ( &$fail ) {
		echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n";
		if ( ! $c ) { $fail++; }
	};

	$sentinel_pw = 'neon-purge-sentinel-password-NEVER-LOG';
	$keep_secret = 'stripe-keep-sentinel-value-1234';
	Vault::set( 'STRIPE_SECRET_KEY', $keep_secret );
	Vault::set( 'MAIL_TITAN_PASSWORD', 'titan-keep-sentinel-9999' );
	Vault::set( 'NEON_GOOGLE_U0_EMAIL', 'support@artaquest.org' );
	Vault::set( 'NEON_GOOGLE_U0_PASSWORD', $sentinel_pw );
	Vault::set( 'NEON_GOOGLE_U1_PASSWORD', 'another-neon-sentinel-pw' );
	Vault::set( 'NEON_GITHUB_LOGINS', 'artafather,ArtaCEO' );

	$ok( Secrets::get( 'NEON_GOOGLE_U0_PASSWORD' ) === $sentinel_pw, 'seeded Neon password is readable before cleanup' );
	$ok( Secrets::get( 'STRIPE_SECRET_KEY' ) === $keep_secret, 'unrelated secret is present before cleanup' );

	Watchdog::$log = [];
	$n = Vault::purge_neon_google();
	$ok( $n >= 4, 'first cleanup removes the stored Neon Google rows' );
	$ok( Secrets::get( 'NEON_GOOGLE_U0_PASSWORD' ) === '' && Secrets::get( 'NEON_GOOGLE_U0_EMAIL' ) === '' && Secrets::get( 'NEON_GOOGLE_U1_PASSWORD' ) === '', 'Neon Google values are gone from the vault' );
	$ok( Secrets::get( 'NEON_GITHUB_LOGINS' ) === '', 'retired Neon GitHub allowlist value is gone' );
	$ok( Secrets::get( 'STRIPE_SECRET_KEY' ) === $keep_secret, 'Stripe secret is unchanged' );
	$ok( Secrets::get( 'MAIL_TITAN_PASSWORD' ) === 'titan-keep-sentinel-9999', 'Titan password is unchanged' );

	$raw = (string) file_get_contents( Vault::path() );
	$ok( strpos( $raw, $sentinel_pw ) === false && strpos( $raw, 'another-neon-sentinel-pw' ) === false, 'vault file no longer contains Neon password ciphertext leftovers in plaintext form' );
	$log = implode( "\n", Watchdog::$log );
	$ok( strpos( $log, 'removed stored Neon Google login values' ) !== false, 'cleanup logs that values were removed' );
	$ok( strpos( $log, $sentinel_pw ) === false && strpos( $log, 'another-neon-sentinel-pw' ) === false && strpos( $log, 'titan-keep' ) === false, 'cleanup log never contains a secret value' );

	Watchdog::$log = [];
	$n2 = Vault::purge_neon_google();
	$ok( $n2 === 0, 'second cleanup is a no-op' );
	$ok( Watchdog::$log === [], 'second cleanup writes no log line' );
	$ok( Secrets::get( 'STRIPE_SECRET_KEY' ) === $keep_secret, 'second cleanup still leaves other secrets in place' );

	$ok( ! isset( SecretRegistry::KEYS['NEON_GOOGLE_U0_PASSWORD'] ) && ! isset( SecretRegistry::KEYS['NEON_GITHUB_LOGINS'] ), 'Neon Google keys are not in the live registry' );
	$ok( isset( SecretRegistry::RETIRED['NEON_GOOGLE_U0_PASSWORD'] ), 'leftover Neon Google names are marked retired' );
	$ok( isset( SecretRegistry::KEYS['MAIL_TITAN_PASSWORD'] ) && isset( SecretRegistry::KEYS['STRIPE_SECRET_KEY'] ), 'Titan and Stripe stay registered' );

	$routes = (string) file_get_contents( __DIR__ . '/../src/Rest.php' );
	$ok( strpos( $routes, "'secret/neon'" ) === false && strpos( $routes, "'secret/titan'" ) !== false, 'REST table keeps secret/titan and drops secret/neon' );

	@unlink( Vault::path() );
	@rmdir( WP_CONTENT_DIR );
	echo $fail ? "FAILED: $fail\n" : "neon google purge: all assertions passed\n";
	exit( $fail ? 1 : 0 );
}
