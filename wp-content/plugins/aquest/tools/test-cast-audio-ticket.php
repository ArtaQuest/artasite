<?php
/**
 * Unit test for CastLive::audio_ticket() and per-participant raw-audio ticket sealing contract.
 * Run: php wp-content/plugins/aquest/tools/test-cast-audio-ticket.php
 */
declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$GLOBALS['__test_uid'] = 0;
	$GLOBALS['__test_options'] = [];

	class WP_REST_Request {
		private array $params;
		public function __construct( array $params = [] ) { $this->params = $params; }
		public function get_param( string $k ) { return $this->params[ $k ] ?? null; }
	}

	class WP_Error {
		public string $code;
		public string $message;
		public array $data;
		public function __construct( string $code, string $message = '', array $data = [] ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}
		public function get_error_code(): string { return $this->code; }
		public function get_error_data(): array { return $this->data; }
	}

	function get_current_user_id(): int { return (int) $GLOBALS['__test_uid']; }
	function rest_ensure_response( $data ) { return $data; }
	function get_option( string $k, $default = false ) { return $GLOBALS['__test_options'][ $k ] ?? $default; }
	function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }

	function wp_json_encode( $data, int $options = 0, int $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

namespace AQ {
	class Cast {
		public static array $rows = [];
		public static function row( $id ) { return self::$rows[ (int) $id ] ?? null; }
		public static function can_moderate( $r, $uid ): bool { return false; }
	}

	class Secrets {
		public static array $values = [];
		public static function get( string $key, string $default = '' ): string {
			if ( array_key_exists( $key, self::$values ) ) return (string) self::$values[ $key ];
			$env = getenv( $key );
			return $env !== false ? (string) $env : $default;
		}
	}

	class Rest {
		public static function throttle( ...$args ): bool { return false; }
		public static function err( string $c, string $m, int $s = 400 ): \WP_Error {
			return new \WP_Error( $c, $m, [ 'status' => $s ] );
		}
	}
}

namespace {
	require_once __DIR__ . '/../src/CastLive.php';

	$secret = 'test-only-ephemeral-secret-not-prod-32';
	$key    = hash( 'sha256', $secret, true );

	function open_test( string $token, string $key ): ?array {
		$raw = base64_decode( strtr( $token, '-_', '+/' ), true );
		if ( $raw === false || strlen( $raw ) < 29 ) return null;
		$pt = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return $pt === false ? null : json_decode( $pt, true );
	}

	function expect_true( bool $cond, string $msg ): void {
		if ( ! $cond ) {
			fwrite( STDERR, "FAIL: {$msg}\n" );
			exit( 1 );
		}
	}

	AQ\Cast::$rows[42] = [
		'id'           => 42,
		'requester_id' => 10,
		'partner_id'   => 7,
		'yt_state'     => 'live',
	];

	// 1. String "false" must NOT enable raw audio (PHP (bool) "false" bug regression test)
	putenv( 'CAST_RAW_AUDIO_ENABLED=false' );
	$GLOBALS['__test_uid'] = 10;
	$res = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 42 ] ) );
	expect_true( $res instanceof WP_Error && $res->get_error_code() === 'cast_raw_audio_disabled', 'CAST_RAW_AUDIO_ENABLED=false must return 403 cast_raw_audio_disabled' );

	// 2. Enabled + non-participant -> 403 cast_forbidden
	putenv( 'CAST_RAW_AUDIO_ENABLED=1' );
	putenv( 'CAST_LIVE_RELAY_SECRET=' . $secret );
	putenv( 'CAST_LIVE_RELAY_URL=wss://relay.example.invalid/ingest' );
	AQ\Secrets::$values['CAST_LIVE_RELAY_SECRET'] = $secret;
	AQ\Secrets::$values['CAST_LIVE_RELAY_URL'] = 'wss://relay.example.invalid/ingest';
	$GLOBALS['__test_uid'] = 999;
	$res = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 42 ] ) );
	expect_true( $res instanceof WP_Error && $res->get_error_code() === 'cast_forbidden', 'non-participant must be rejected with cast_forbidden' );

	// 3. Enabled + non-live episode -> 409 cast_not_live
	AQ\Cast::$rows[43] = [ 'id' => 43, 'requester_id' => 10, 'partner_id' => 7, 'yt_state' => 'idle' ];
	$GLOBALS['__test_uid'] = 10;
	$res = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 43 ] ) );
	expect_true( $res instanceof WP_Error && $res->get_error_code() === 'cast_not_live', 'idle episode must return cast_not_live' );

	// 4. Enabled + missing relay secret -> 503 cast_relay_unconfigured
	putenv( 'CAST_LIVE_RELAY_SECRET=' );
	AQ\Secrets::$values['CAST_LIVE_RELAY_SECRET'] = '';
	$res = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 42 ] ) );
	expect_true( $res instanceof WP_Error && $res->get_error_code() === 'cast_relay_unconfigured', 'empty relay secret must return 503 cast_relay_unconfigured' );

	// 5. Enabled + booked partner (guest) -> valid sealed ticket decryptable with relay secret
	putenv( 'CAST_LIVE_RELAY_SECRET=' . $secret );
	AQ\Secrets::$values['CAST_LIVE_RELAY_SECRET'] = $secret;
	$GLOBALS['__test_uid'] = 7;
	$res = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 42 ] ) );
	expect_true( is_array( $res ) && $res['role'] === 'guest', 'partner_id must resolve to guest role' );
	expect_true( $res['url'] === 'wss://relay.example.invalid/audio', 'url must rewrite /ingest -> /audio' );
	$opened = open_test( (string) $res['ticket'], $key );
	expect_true( is_array( $opened ) && $opened['r'] === 42 && $opened['uid'] === 7 && $opened['role'] === 'guest' && $opened['kind'] === 'raw-audio', 'sealed ticket must open with expected payload' );

	$wrongKey = hash( 'sha256', 'wrong-secret', true );
	expect_true( open_test( (string) $res['ticket'], $wrongKey ) === null, 'wrong secret must fail authentication' );

	// 6. Requester resolves to host
	$GLOBALS['__test_uid'] = 10;
	$resHost = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 42 ] ) );
	expect_true( is_array( $resHost ) && $resHost['role'] === 'host', 'requester_id must resolve to host role' );

	echo "PASS: CastLive::audio_ticket() auth, flag parsing, 503 guard, and seal/open contract\n";
}
