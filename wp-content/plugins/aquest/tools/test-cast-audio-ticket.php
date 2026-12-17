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

	class WP_REST_Response {
		public $data;
		public int $status;
		public array $headers = [];
		public function __construct( $data = null, int $status = 200 ) {
			$this->data = $data;
			$this->status = $status;
		}
		public function header( string $k, string $v ): void { $this->headers[ $k ] = $v; }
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
	function wp_strip_all_tags( $s ): string { return trim( strip_tags( (string) $s ) ); }

	function wp_json_encode( $data, int $options = 0, int $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

namespace AQ {
	class Cast {
		const FORMAT = 'academic';
		public static array $rows = [];
		public static array $hosts = [];
		public static function row( $id ) { return self::$rows[ (int) $id ] ?? null; }
		public static function can_moderate( $r, $uid ): bool { return false; }
		public static function is_academic( $r ): bool { return $r && self::FORMAT === (string) ( $r['format'] ?? '' ); }
		public static function host_of( $r ) {
			$id = (int) ( $r['id'] ?? 0 );
			if ( array_key_exists( $id, self::$hosts ) ) {
				return self::$hosts[ $id ];
			}
			$hid = (int) ( $r['host_id'] ?? 0 );
			return $hid > 0 ? (object) [ 'ID' => $hid ] : null;
		}
	}

	class Data {
		public static array $meets = [];
		public static int $now = 0;
		public static function t( string $name ): string { return 'wp_' . $name; }
		public static function now(): int { return self::$now > 0 ? self::$now : time(); }
		public static function one( string $sql, array $args = [] ) {
			if ( str_contains( $sql, 'aq_meets' ) && isset( $args[0] ) ) {
				return self::$meets[ (int) $args[0] ] ?? null;
			}
			return null;
		}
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
		public static function pint( $req, string $k, int $d = 0 ): int {
			if ( $req instanceof \WP_REST_Request ) {
				$v = $req->get_param( $k );
				return $v !== null ? (int) $v : $d;
			}
			return (int) ( $req[ $k ] ?? $d );
		}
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

	// 6. Requester resolves to host (legacy couples format without meeting host)
	$GLOBALS['__test_uid'] = 10;
	$resHost = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 42 ] ) );
	expect_true( is_array( $resHost ) && $resHost['role'] === 'host', 'requester_id must resolve to host role' );

	// 7. Academic interview format (partner_id = 0, requester_id = guest, host_id = host)
	$now = time();
	AQ\Data::$now = $now;
	AQ\Data::$meets[500] = [
		'id'       => 500,
		'host_id'  => 50,
		'room_id'  => 12,
		'start_ts' => $now - 60,
		'end_ts'   => $now + 3600,
		'status'   => 'scheduled',
	];
	AQ\Cast::$rows[50] = [
		'id'           => 50,
		'format'       => 'academic',
		'status'       => 'scheduled',
		'requester_id' => 60,
		'partner_id'   => 0,
		'host_id'      => 50,
		'meet_id'      => 500,
		'yt_broadcast' => 'BID50',
		'yt_stream'    => 'SID50',
		'yt_state'     => 'live',
	];

	// 7a. Academic host gets 200 with role = 'host'
	$GLOBALS['__test_uid'] = 50;
	$resAcadHost = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 50 ] ) );
	expect_true( is_array( $resAcadHost ) && $resAcadHost['role'] === 'host', 'academic host must receive 200 with role = host' );
	$openedAcadHost = open_test( (string) $resAcadHost['ticket'], $key );
	expect_true( is_array( $openedAcadHost ) && $openedAcadHost['r'] === 50 && $openedAcadHost['uid'] === 50 && $openedAcadHost['role'] === 'host', 'academic host ticket must seal host uid and role' );

	// 7b. Academic guest (requester_id) gets 200 with role = 'guest'
	$GLOBALS['__test_uid'] = 60;
	$resAcadGuest = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 50 ] ) );
	expect_true( is_array( $resAcadGuest ) && $resAcadGuest['role'] === 'guest', 'academic guest (requester_id) must receive 200 with role = guest' );
	$openedAcadGuest = open_test( (string) $resAcadGuest['ticket'], $key );
	expect_true( is_array( $openedAcadGuest ) && $openedAcadGuest['r'] === 50 && $openedAcadGuest['uid'] === 60 && $openedAcadGuest['role'] === 'guest', 'academic guest ticket must seal guest uid and role' );

	// 7c. Stranger gets 403 cast_forbidden
	$GLOBALS['__test_uid'] = 999;
	$resAcadStranger = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 50 ] ) );
	expect_true( $resAcadStranger instanceof WP_Error && $resAcadStranger->get_error_code() === 'cast_forbidden' && ( $resAcadStranger->get_error_data()['status'] ?? 0 ) === 403, 'stranger on academic episode must receive 403 cast_forbidden' );

	// 7d. Academic host fallback to Cast::host_of($r)->ID when no meeting row is linked
	AQ\Cast::$rows[51] = [
		'id'           => 51,
		'format'       => 'academic',
		'requester_id' => 61,
		'partner_id'   => 0,
		'host_id'      => 0,
		'meet_id'      => 0,
		'yt_state'     => 'starting',
	];
	AQ\Cast::$hosts[51] = (object) [ 'ID' => 55 ];
	$GLOBALS['__test_uid'] = 55;
	$resFallbackHost = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 51 ] ) );
	expect_true( is_array( $resFallbackHost ) && $resFallbackHost['role'] === 'host', 'academic host fallback via Cast::host_of must resolve to host' );
	$GLOBALS['__test_uid'] = 61;
	$resFallbackGuest = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 51 ] ) );
	expect_true( is_array( $resFallbackGuest ) && $resFallbackGuest['role'] === 'guest', 'academic guest must still resolve to guest on Cast::host_of fallback' );

	// 8. relay_ingest() returns [host_uid, guest_uid] in expected_speaker_uids for academic episode
	AQ\Secrets::$values['YOUTUBE_LIVE_CLIENT_ID'] = 'cid.test';
	AQ\Secrets::$values['YOUTUBE_LIVE_CLIENT_SECRET'] = 'csec.test';
	AQ\Secrets::$values['YOUTUBE_LIVE_REFRESH_TOKEN'] = 'rtok.test';
	AQ\CastLive::reset_token();
	AQ\CastLive::$http = static function ( string $method, string $url ) {
		if ( str_contains( $url, 'oauth2.googleapis.com/token' ) ) {
			return [ 200, json_encode( [ 'access_token' => 'tok' ] ) ];
		}
		return [ 200, json_encode( [ 'items' => [ [ 'cdn' => [ 'ingestionInfo' => [
			'rtmpsIngestionAddress' => 'rtmps://a.rtmps.youtube.com/live2',
			'streamName'            => 'test-stream-key',
		] ] ] ] ] ) ];
	};
	$ingest = AQ\CastLive::relay_ingest( new WP_REST_Request( [ 'id' => 50 ] ) );
	expect_true( $ingest instanceof WP_REST_Response && $ingest->status === 200, 'academic relay_ingest must return 200 WP_REST_Response' );
	expect_true( ( $ingest->data['expected_speaker_uids'] ?? null ) === [ 50, 60 ], 'academic relay_ingest must return [host_uid, guest_uid] in expected_speaker_uids' );

	// 9. Legacy couples episode with linked meeting row (host_id -> host, requester & partner -> guest, stranger -> 403)
	AQ\Data::$meets[501] = [
		'id'       => 501,
		'host_id'  => 70,
		'room_id'  => 13,
		'start_ts' => $now - 60,
		'end_ts'   => $now + 3600,
		'status'   => 'scheduled',
	];
	AQ\Cast::$rows[52] = [
		'id'           => 52,
		'format'       => '',
		'status'       => 'scheduled',
		'requester_id' => 71,
		'partner_id'   => 72,
		'meet_id'      => 501,
		'yt_state'     => 'live',
	];
	$GLOBALS['__test_uid'] = 70;
	$resCouplesHost = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 52 ] ) );
	expect_true( is_array( $resCouplesHost ) && $resCouplesHost['role'] === 'host', 'couples meeting host_id must resolve to host' );
	$GLOBALS['__test_uid'] = 71;
	$resCouplesReq = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 52 ] ) );
	expect_true( is_array( $resCouplesReq ) && $resCouplesReq['role'] === 'guest', 'couples requester_id with linked meeting must resolve to guest' );
	$GLOBALS['__test_uid'] = 72;
	$resCouplesPartner = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 52 ] ) );
	expect_true( is_array( $resCouplesPartner ) && $resCouplesPartner['role'] === 'guest', 'couples partner_id with linked meeting must resolve to guest' );
	$GLOBALS['__test_uid'] = 999;
	$resCouplesStranger = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 52 ] ) );
	expect_true( $resCouplesStranger instanceof WP_Error && $resCouplesStranger->get_error_code() === 'cast_forbidden' && ( $resCouplesStranger->get_error_data()['status'] ?? 0 ) === 403, 'stranger on couples episode with linked meeting must receive 403 cast_forbidden' );
	$resolvedCouples = AQ\CastLive::resolve_participants( AQ\Cast::$rows[52] );
	expect_true( $resolvedCouples['expected_uids'] === [ 70, 71, 72 ], 'couples episode with linked meeting must list [meeting_host, requester, partner] in expected_uids' );

	// 10. Barred host: Cast::host_of($r) returns null -> raw host_id must NOT be admitted
	AQ\Cast::$rows[53] = [
		'id'           => 53,
		'format'       => 'academic',
		'requester_id' => 81,
		'partner_id'   => 0,
		'host_id'      => 80,
		'meet_id'      => 0,
		'yt_state'     => 'live',
	];
	AQ\Cast::$hosts[53] = null;
	$GLOBALS['__test_uid'] = 80;
	$resBarredHost = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 53 ] ) );
	expect_true( $resBarredHost instanceof WP_Error && $resBarredHost->get_error_code() === 'cast_forbidden' && ( $resBarredHost->get_error_data()['status'] ?? 0 ) === 403, 'raw host_id must receive 403 cast_forbidden when Cast::host_of() returns null' );
	$resolvedBarred = AQ\CastLive::resolve_participants( AQ\Cast::$rows[53] );
	expect_true( $resolvedBarred['roles'] === [ 81 => 'guest' ] && $resolvedBarred['expected_uids'] === [ 81 ], 'resolve_participants() must omit raw host_id when Cast::host_of() returns null' );
	$GLOBALS['__test_uid'] = 81;
	$resBarredGuest = AQ\CastLive::audio_ticket( new WP_REST_Request( [ 'id' => 53 ] ) );
	expect_true( is_array( $resBarredGuest ) && $resBarredGuest['role'] === 'guest', 'academic guest must still resolve to guest when Cast::host_of() returns null' );

	echo "PASS: CastLive::audio_ticket() and relay_ingest() auth, academic roles, flag parsing, 503 guard, and seal/open contract\n";
}
