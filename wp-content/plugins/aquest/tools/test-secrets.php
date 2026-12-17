<?php
/**
 * Standalone unit tests for AQ\Secrets (resolution order, aliases, empty handling,
 * has(), and source()).
 *
 * No WordPress, no database, no network, no real vault or env names: stubs only
 * AQ\Vault::get() and AQ\SecretRegistry::names() over in-memory arrays and uses
 * made-up AQ_TEST_SECRET_* names with dummy values.
 *
 *   php wp-content/plugins/aquest/tools/test-secrets.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class SecretRegistry {
		public static function names( $name ) {
			$name  = (string) $name;
			$canon = $name;
			foreach ( $GLOBALS['T_ALIASES'] as $new => $olds ) {
				if ( $name === $new || in_array( $name, $olds, true ) ) {
					$canon = $new;
					break;
				}
			}
			$out = [ $canon ];
			foreach ( $GLOBALS['T_ALIASES'][ $canon ] ?? [] as $old ) {
				$out[] = $old;
			}
			return array_values( array_unique( $out ) );
		}
	}

	final class Vault {
		public static function get( $name ) {
			foreach ( SecretRegistry::names( $name ) as $n ) {
				if ( isset( $GLOBALS['T_VAULT'][ $n ] ) && (string) $GLOBALS['T_VAULT'][ $n ] !== '' ) {
					return (string) $GLOBALS['T_VAULT'][ $n ];
				}
			}
			return '';
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}

	$GLOBALS['T_VAULT']   = [];
	$GLOBALS['T_ALIASES'] = [];

	require_once dirname( __DIR__ ) . '/src/Secrets.php';

	use AQ\Secrets;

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

	$touched_env = [];
	$set_env     = static function ( $name, $value ) use ( &$touched_env ) {
		$touched_env[ $name ] = true;
		putenv( $name . '=' . $value );
	};
	$unset_env   = static function ( $name ) use ( &$touched_env ) {
		$touched_env[ $name ] = true;
		putenv( $name );
	};
	$set_server  = static function ( $name, $value ) use ( &$touched_env ) {
		$touched_env[ $name ] = true;
		$_SERVER[ $name ]     = $value;
	};
	$unset_server = static function ( $name ) {
		unset( $_SERVER[ $name ] );
	};
	$clear_all = static function () use ( &$touched_env ) {
		$GLOBALS['T_VAULT']   = [];
		$GLOBALS['T_ALIASES'] = [];
		foreach ( array_keys( $touched_env ) as $n ) {
			putenv( $n );
			unset( $_SERVER[ $n ] );
		}
		$touched_env = [];
	};

	// ── 1. Resolution order: vault > env > $_SERVER > wp-config constant ──────
	$clear_all();
	define( 'AQ_TEST_SECRET_ORDER', 'const-val-order' );
	$set_server( 'AQ_TEST_SECRET_ORDER', 'server-val-order' );
	$set_env( 'AQ_TEST_SECRET_ORDER', 'env-val-order' );
	$GLOBALS['T_VAULT']['AQ_TEST_SECRET_ORDER'] = 'vault-val-order';

	$ok( Secrets::get( 'AQ_TEST_SECRET_ORDER' ) === 'vault-val-order', 'order: vault wins over env, $_SERVER, and constant' );
	$ok( Secrets::has( 'AQ_TEST_SECRET_ORDER' ) === true, 'order: has() is true when resolved from vault' );
	$ok( Secrets::source( 'AQ_TEST_SECRET_ORDER' ) === 'vault', 'order: source() returns vault when all four are set' );

	unset( $GLOBALS['T_VAULT']['AQ_TEST_SECRET_ORDER'] );
	$ok( Secrets::get( 'AQ_TEST_SECRET_ORDER' ) === 'env-val-order', 'order: env wins over $_SERVER and constant when vault is unset' );
	$ok( Secrets::has( 'AQ_TEST_SECRET_ORDER' ) === true, 'order: has() is true when resolved from env' );
	$ok( Secrets::source( 'AQ_TEST_SECRET_ORDER' ) === 'environment', 'order: source() returns environment when resolved from env' );

	$unset_env( 'AQ_TEST_SECRET_ORDER' );
	$ok( Secrets::get( 'AQ_TEST_SECRET_ORDER' ) === 'server-val-order', 'order: $_SERVER wins over constant when vault and env are unset' );
	$ok( Secrets::has( 'AQ_TEST_SECRET_ORDER' ) === true, 'order: has() is true when resolved from $_SERVER' );
	$ok( Secrets::source( 'AQ_TEST_SECRET_ORDER' ) === 'environment', 'order: source() returns environment when resolved from $_SERVER' );

	$unset_server( 'AQ_TEST_SECRET_ORDER' );
	$ok( Secrets::get( 'AQ_TEST_SECRET_ORDER' ) === 'const-val-order', 'order: wp-config constant is used last when vault, env, and $_SERVER are unset' );
	$ok( Secrets::has( 'AQ_TEST_SECRET_ORDER' ) === true, 'order: has() is true when resolved from constant' );
	$ok( Secrets::source( 'AQ_TEST_SECRET_ORDER' ) === 'wp-config', 'order: source() returns wp-config when resolved from constant' );

	// Non-string scalar constant (e.g. integer port) is cast to string.
	define( 'AQ_TEST_SECRET_INT_CONST', 587 );
	$ok( Secrets::get( 'AQ_TEST_SECRET_INT_CONST' ) === '587', 'order: integer wp-config constant resolves as string' );
	$ok( Secrets::has( 'AQ_TEST_SECRET_INT_CONST' ) === true, 'order: has() is true for integer constant' );
	$ok( Secrets::source( 'AQ_TEST_SECRET_INT_CONST' ) === 'wp-config', 'order: source() returns wp-config for integer constant' );

	// ── 2. Aliases via SecretRegistry::names() (new -> old and old -> new) ────
	$clear_all();
	$GLOBALS['T_ALIASES'] = [
		'AQ_TEST_SECRET_NEW' => [ 'AQ_TEST_SECRET_OLD', 'AQ_TEST_SECRET_OLDER' ],
	];

	// Vault stored under old alias -> found via new name; stored under new name -> found via old alias.
	$GLOBALS['T_VAULT']['AQ_TEST_SECRET_OLD'] = 'vault-from-old';
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_NEW' ) === 'vault-from-old'
		&& Secrets::has( 'AQ_TEST_SECRET_NEW' ) === true
		&& Secrets::source( 'AQ_TEST_SECRET_NEW' ) === 'vault',
		'aliases: new name resolves vault value stored under old alias'
	);

	$GLOBALS['T_VAULT'] = [ 'AQ_TEST_SECRET_NEW' => 'vault-from-new' ];
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_OLD' ) === 'vault-from-new'
		&& Secrets::has( 'AQ_TEST_SECRET_OLD' ) === true
		&& Secrets::source( 'AQ_TEST_SECRET_OLD' ) === 'vault',
		'aliases: old alias resolves vault value stored under new name'
	);
	$GLOBALS['T_VAULT'] = [];

	// Env var stored under old alias -> found via new name; stored under new name -> found via old alias.
	$set_env( 'AQ_TEST_SECRET_OLD', 'env-from-old' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_NEW' ) === 'env-from-old'
		&& Secrets::has( 'AQ_TEST_SECRET_NEW' ) === true
		&& Secrets::source( 'AQ_TEST_SECRET_NEW' ) === 'environment',
		'aliases: new name resolves env value stored under old alias'
	);

	// Canonical env takes precedence over old alias env even when queried by old alias.
	$set_env( 'AQ_TEST_SECRET_NEW', 'env-from-new' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_OLD' ) === 'env-from-new'
		&& Secrets::get( 'AQ_TEST_SECRET_NEW' ) === 'env-from-new',
		'aliases: canonical name takes precedence over old alias in env'
	);

	$unset_env( 'AQ_TEST_SECRET_OLD' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_OLD' ) === 'env-from-new'
		&& Secrets::source( 'AQ_TEST_SECRET_OLD' ) === 'environment',
		'aliases: old alias resolves env value stored under new name'
	);
	$unset_env( 'AQ_TEST_SECRET_NEW' );

	// Second legacy alias in the list also resolves.
	$set_server( 'AQ_TEST_SECRET_OLDER', 'server-from-older' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_NEW' ) === 'server-from-older'
		&& Secrets::get( 'AQ_TEST_SECRET_OLD' ) === 'server-from-older'
		&& Secrets::source( 'AQ_TEST_SECRET_NEW' ) === 'environment',
		'aliases: $_SERVER value on secondary legacy alias resolves from new and old names'
	);
	$unset_server( 'AQ_TEST_SECRET_OLDER' );

	// $_SERVER stored under new name resolves when queried via old alias.
	$set_server( 'AQ_TEST_SECRET_NEW', 'server-from-new' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_OLD' ) === 'server-from-new'
		&& Secrets::source( 'AQ_TEST_SECRET_OLD' ) === 'environment',
		'aliases: old alias resolves $_SERVER value stored under new name'
	);
	$unset_server( 'AQ_TEST_SECRET_NEW' );

	// Constant defined under old alias resolves via new name.
	$GLOBALS['T_ALIASES']['AQ_TEST_SECRET_CONST_NEW'] = [ 'AQ_TEST_SECRET_CONST_OLD' ];
	define( 'AQ_TEST_SECRET_CONST_OLD', 'const-from-old' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_CONST_NEW' ) === 'const-from-old'
		&& Secrets::has( 'AQ_TEST_SECRET_CONST_NEW' ) === true
		&& Secrets::source( 'AQ_TEST_SECRET_CONST_NEW' ) === 'wp-config',
		'aliases: new name resolves wp-config constant defined under old alias'
	);

	// Constant defined under new name resolves via old alias, and canonical constant wins over old alias env
	// because Secrets checks all outside() layers per name in SecretRegistry::names() order.
	$GLOBALS['T_ALIASES']['AQ_TEST_SECRET_CANON_NEW'] = [ 'AQ_TEST_SECRET_CANON_OLD' ];
	define( 'AQ_TEST_SECRET_CANON_NEW', 'const-from-canon' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_CANON_OLD' ) === 'const-from-canon'
		&& Secrets::source( 'AQ_TEST_SECRET_CANON_OLD' ) === 'wp-config',
		'aliases: old alias resolves wp-config constant defined under new name'
	);
	$set_env( 'AQ_TEST_SECRET_CANON_OLD', 'env-from-old-loser' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_CANON_NEW' ) === 'const-from-canon'
		&& Secrets::source( 'AQ_TEST_SECRET_CANON_NEW' ) === 'wp-config',
		'aliases: canonical name outside() check completes before falling through to old alias'
	);
	// Vault on old alias still overrides canonical constant because Vault::get() runs first.
	$GLOBALS['T_VAULT']['AQ_TEST_SECRET_CANON_OLD'] = 'vault-beats-canon-const';
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_CANON_NEW' ) === 'vault-beats-canon-const'
		&& Secrets::source( 'AQ_TEST_SECRET_CANON_NEW' ) === 'vault',
		'aliases: vault value on old alias still beats canonical wp-config constant'
	);

	// ── 3. Empty values & defaults ────────────────────────────────────────────
	$clear_all();
	$ok( Secrets::get( 'AQ_TEST_SECRET_UNSET' ) === '', 'empty: unset secret returns empty string by default' );
	$ok( Secrets::get( 'AQ_TEST_SECRET_UNSET', 'my-default' ) === 'my-default', 'empty: unset secret returns caller $default' );
	$ok( Secrets::has( 'AQ_TEST_SECRET_UNSET' ) === false, 'empty: has() is false when nothing is set' );
	$ok( Secrets::source( 'AQ_TEST_SECRET_UNSET' ) === '', 'empty: source() returns empty string when nothing is set' );

	// Empty vault string counts as unset and falls through to $default.
	$GLOBALS['T_VAULT']['AQ_TEST_SECRET_EMPTY_VAULT'] = '';
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_EMPTY_VAULT', 'def-v' ) === 'def-v'
		&& Secrets::has( 'AQ_TEST_SECRET_EMPTY_VAULT' ) === false
		&& Secrets::source( 'AQ_TEST_SECRET_EMPTY_VAULT' ) === '',
		'empty: empty vault string counts as unset'
	);

	// Empty env var counts as unset and falls through to $default.
	$set_env( 'AQ_TEST_SECRET_EMPTY_ENV', '' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_EMPTY_ENV', 'def-e' ) === 'def-e'
		&& Secrets::has( 'AQ_TEST_SECRET_EMPTY_ENV' ) === false
		&& Secrets::source( 'AQ_TEST_SECRET_EMPTY_ENV' ) === '',
		'empty: empty env var counts as unset'
	);

	// Empty $_SERVER entry counts as unset and falls through to $default.
	$set_server( 'AQ_TEST_SECRET_EMPTY_SRV', '' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_EMPTY_SRV', 'def-s' ) === 'def-s'
		&& Secrets::has( 'AQ_TEST_SECRET_EMPTY_SRV' ) === false
		&& Secrets::source( 'AQ_TEST_SECRET_EMPTY_SRV' ) === '',
		'empty: empty $_SERVER entry counts as unset'
	);

	// Constant defined as '' counts as unset.
	define( 'AQ_TEST_SECRET_EMPTY_CONST', '' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_EMPTY_CONST', 'def-c' ) === 'def-c'
		&& Secrets::has( 'AQ_TEST_SECRET_EMPTY_CONST' ) === false
		&& Secrets::source( 'AQ_TEST_SECRET_EMPTY_CONST' ) === '',
		'empty: wp-config constant defined as empty string counts as unset'
	);

	// Constant defined as null counts as unset.
	define( 'AQ_TEST_SECRET_NULL_CONST', null );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_NULL_CONST', 'def-n' ) === 'def-n'
		&& Secrets::has( 'AQ_TEST_SECRET_NULL_CONST' ) === false
		&& Secrets::source( 'AQ_TEST_SECRET_NULL_CONST' ) === '',
		'empty: wp-config constant defined as null counts as unset'
	);

	// Empty higher-precedence layers fall through to the next populated layer.
	define( 'AQ_TEST_SECRET_FALLTHROUGH', 'const-fallback-val' );
	$GLOBALS['T_VAULT']['AQ_TEST_SECRET_FALLTHROUGH'] = '';
	$set_env( 'AQ_TEST_SECRET_FALLTHROUGH', '' );
	$set_server( 'AQ_TEST_SECRET_FALLTHROUGH', '' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_FALLTHROUGH', 'unused-default' ) === 'const-fallback-val'
		&& Secrets::has( 'AQ_TEST_SECRET_FALLTHROUGH' ) === true
		&& Secrets::source( 'AQ_TEST_SECRET_FALLTHROUGH' ) === 'wp-config',
		'empty: empty vault/env/$_SERVER fall through to non-empty wp-config constant'
	);

	// Empty env on canonical name falls through to non-empty env on old alias.
	$GLOBALS['T_ALIASES']['AQ_TEST_SECRET_ALIAS_FALL_NEW'] = [ 'AQ_TEST_SECRET_ALIAS_FALL_OLD' ];
	$set_env( 'AQ_TEST_SECRET_ALIAS_FALL_NEW', '' );
	$set_env( 'AQ_TEST_SECRET_ALIAS_FALL_OLD', 'old-alias-populated' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_ALIAS_FALL_NEW' ) === 'old-alias-populated'
		&& Secrets::has( 'AQ_TEST_SECRET_ALIAS_FALL_NEW' ) === true
		&& Secrets::source( 'AQ_TEST_SECRET_ALIAS_FALL_NEW' ) === 'environment',
		'empty: empty canonical env falls through to non-empty old alias env'
	);

	// Empty constant on canonical name falls through to non-empty constant on old alias.
	$GLOBALS['T_ALIASES']['AQ_TEST_SECRET_CONST_FALL_NEW'] = [ 'AQ_TEST_SECRET_CONST_FALL_OLD' ];
	define( 'AQ_TEST_SECRET_CONST_FALL_NEW', '' );
	define( 'AQ_TEST_SECRET_CONST_FALL_OLD', 'old-const-populated' );
	$ok(
		Secrets::get( 'AQ_TEST_SECRET_CONST_FALL_NEW' ) === 'old-const-populated'
		&& Secrets::has( 'AQ_TEST_SECRET_CONST_FALL_NEW' ) === true
		&& Secrets::source( 'AQ_TEST_SECRET_CONST_FALL_NEW' ) === 'wp-config',
		'empty: empty canonical constant falls through to non-empty old alias constant'
	);

	$clear_all();

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
