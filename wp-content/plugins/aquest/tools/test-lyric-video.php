<?php
/**
 * Standalone unit-test harness for AQ\LyricVideo & AQ\LyricVideoPublisher (#323, #349, #355).
 *
 * Verifies:
 *  - Public routes (config, track, render_spec, stt) work for anonymous/non-admin callers
 *  - Admin-only official publish routes (publish_status, publish) enforce 401/403/200, Rest::ROUTES 'admin' auth,
 *    and reject AQ\Api::via_token() === true with 403 even for an admin user
 *  - Axis Color System, 9-track album sequence, 64-point lightning traces, and lyricY = 88 default
 *  - STT & render-spec rate limits (429), audio size cap (413 including oversized data: URIs),
 *    per-line/total lyric array caps, title/artist caps, MIME validation (400), Gemini key rotation &
 *    429 failover, BYOK support, and zero secret leakage in responses/errors
 *  - Zero unreleased lyrics bundled (runtime lyrics required for render_spec)
 *  - Official social publish (#349, #355):
 *      * Requires rendered video media (rejects missing video / bad MIME; maps .mov -> video/quicktime)
 *      * App-only X_BEARER_TOKEN and read-only IG_ACCESS_TOKEN are never treated as publish credentials
 *      * YouTube uses dedicated YOUTUBE_ARTAQUEST_* (never YOUTUBE_LIVE_* / @artafather)
 *      * Mocked end-to-end API uploads for YouTube, YouTube Shorts, Instagram Reels, Facebook Page,
 *        X (chunked INIT/APPEND/FINALIZE/STATUS + tweet), and Bluesky (session + didDoc PDS + aud=did:web:<pds-host>
 *        + uploadVideo + unauthenticated getJobStatus + PDS createRecord + HTTP 409 already_exists)
 *      * YouTube 308 non-advancing Range guard & https:// upload_uri validation
 *      * Missing credentials return not_connected while other selected platforms still publish
 *      * Platform API errors return failed with both vault secrets and dynamically minted tokens scrubbed
 *      * TikTok & SoundCloud are server_api platforms and return not_connected when credentials are unset
 *
 * Run: php wp-content/plugins/aquest/tools/test-lyric-video.php
 * Exit codes: 0 = pass, 1 = fail.
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

// Minimal WordPress test stubs.
$aq_test_logged_in = false;
$aq_test_is_admin  = false;

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		global $aq_test_logged_in;
		return (bool) $aq_test_logged_in;
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap ) {
		global $aq_test_is_admin;
		return $cap === 'manage_options' && (bool) $aq_test_is_admin;
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $v, $flags = 0 ) {
		return json_encode( $v, $flags );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
	}
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $params;
		private $files;
		public function __construct( $params = [], $files = [] ) {
			$this->params = $params;
			$this->files  = $files;
		}
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
		public function get_file_params() { return $this->files; }
	}
}

require dirname( __DIR__ ) . '/src/Api.php';
require dirname( __DIR__ ) . '/src/Rest.php';
require dirname( __DIR__ ) . '/src/CastLive.php';
require dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';
require dirname( __DIR__ ) . '/src/LyricVideo.php';

use AQ\Api;
use AQ\LyricVideo;
use AQ\LyricVideoPublisher;
use AQ\Rest;

$fails = 0;
$n     = 0;
$check = function ( $ok, $what ) use ( &$fails, &$n ) {
	$n++;
	if ( $ok ) {
		echo "PASS $what\n";
	} else {
		$fails++;
		echo "FAIL $what\n";
	}
};

$req = function ( $params = [], $files = [] ) {
	return new \WP_REST_Request( $params, $files );
};

// Default test seams: no real secrets, no throttling, fixed clock, zero-delay sleep.
$test_secrets         = [];
$test_throttled       = false;
$last_throttle_bucket = '';
$test_now             = 1700000000;
LyricVideo::$secrets_fn = function ( $name ) use ( &$test_secrets ) {
	return $test_secrets[ $name ] ?? '';
};
LyricVideo::$throttle_fn = function ( $bucket ) use ( &$test_throttled, &$last_throttle_bucket ) {
	$last_throttle_bucket = (string) $bucket;
	return $test_throttled;
};
LyricVideo::$clock_fn = function () use ( &$test_now ) {
	return $test_now;
};
LyricVideoPublisher::$sleep_fn = function () {};

// ── 1. Rest::ROUTES auth mapping ─────────────────────────────────────────────
$route_auth = [];
foreach ( Rest::ROUTES as $r ) {
	$route_auth[ $r[0] . ' ' . $r[1] ] = $r[3];
}
$check( ( $route_auth['GET studio/lyric-video/config'] ?? '' ) === 'public', 'GET studio/lyric-video/config is public in Rest::ROUTES' );
$check( ( $route_auth['GET studio/lyric-video/tracks/(?P<id>[1-9])'] ?? '' ) === 'public', 'GET studio/lyric-video/tracks/(?P<id>[1-9]) is public in Rest::ROUTES' );
$check( ( $route_auth['POST studio/lyric-video/stt'] ?? '' ) === 'public', 'POST studio/lyric-video/stt is public in Rest::ROUTES' );
$check( ( $route_auth['POST studio/lyric-video/render-spec'] ?? '' ) === 'public', 'POST studio/lyric-video/render-spec is public in Rest::ROUTES' );
$check( ( $route_auth['GET studio/lyric-video/publish/status'] ?? '' ) === 'admin', 'GET studio/lyric-video/publish/status is admin in Rest::ROUTES' );
$check( ( $route_auth['POST studio/lyric-video/publish'] ?? '' ) === 'admin', 'POST studio/lyric-video/publish is admin in Rest::ROUTES' );

// ── 2. Public config & Axis Color System & 64-point lightning traces ─────────
$aq_test_logged_in = false;
$aq_test_is_admin  = false;
$cfg = LyricVideo::config( $req() );
$check( ! empty( $cfg['ok'] ) && $cfg['song_sequence'] === [ 7, 8, 9, 1, 2, 3, 4, 5, 6 ], 'public config returns 9-track album sequence' );
$check( $cfg['default_lyric_y'] === 88, 'default lyricY is 88%' );
$check( $cfg['can_official_publish'] === false, 'anonymous caller has can_official_publish=false' );
$check( $cfg['lyrics_policy'] === 'runtime_only', 'lyrics_policy is runtime_only' );
$check( count( $cfg['tracks'] ) === 9 && count( $cfg['platforms'] ) === 10, 'config has 9 tracks and 10 platforms' );

$by_id = [];
foreach ( $cfg['tracks'] as $t ) { $by_id[ $t['id'] ] = $t; }
$check( $by_id[3]['color'] === '#a642ff' && $by_id[5]['color'] === '#a642ff' && $by_id[8]['color'] === '#a642ff', 'Left (Liberal) tracks #3, #5, #8 use #a642ff' );
$check( $by_id[2]['color'] === '#42a6ff' && $by_id[4]['color'] === '#42a6ff' && $by_id[7]['color'] === '#42a6ff', 'Right (Conservative) tracks #2, #4, #7 use #42a6ff' );
$check( $by_id[9]['color'] === '#d94e2a' && $by_id[1]['color'] === '#ffd842' && $by_id[6]['color'] === '#ffa642', 'Center Axis tracks #9 (#d94e2a), #1 (#ffd842), #6 (#ffa642)' );
$check( count( $by_id[7]['lightning']['purple'] ) === 64 && count( $by_id[7]['lightning']['blue'] ) === 64, '1v1 track lightning traces have 64 points per bolt' );
$check( ! empty( $by_id[6]['lightning']['isSoloBridge'] ), 'Finale #6 War Breaker lightning trace marks isSoloBridge' );

// Single track fetch & invalid track 404.
$t6 = LyricVideo::track( $req( [ 'id' => 6 ] ) );
$check( ! empty( $t6['ok'] ) && $t6['track']['archetype'] === 'War Breaker', 'GET track 6 returns War Breaker' );
$t0 = LyricVideo::track( $req( [ 'id' => 99 ] ) );
$check( $t0 instanceof \WP_REST_Response && $t0->get_status() === 404, 'GET invalid track returns 404' );

// ── 3. Public render-spec (runtime lyrics, throttling, length caps) ──────────
$empty_spec = LyricVideo::render_spec( $req( [ 'track_id' => 6 ] ) );
$check( $empty_spec instanceof \WP_REST_Response && $empty_spec->get_status() === 400, 'render-spec requires runtime lyrics (no bundled lyrics)' );

$test_throttled = true;
$spec_rl = LyricVideo::render_spec( $req( [ 'track_id' => 6, 'lyrics' => 'Hello', 'duration' => 20 ] ) );
$check( $spec_rl instanceof \WP_REST_Response && $spec_rl->get_status() === 429 && $last_throttle_bucket === 'lyric_video_render_spec', 'render-spec enforces rate limit with 429' );
$test_throttled = false;

$spec = LyricVideo::render_spec( $req( [
	'track_id'     => 6,
	'lyrics'       => "Line one test\nLINE TWO CHORUS\nLeft | Right",
	'duration'     => 30,
	'aspect_ratio' => '16:9',
	'resolution'   => 1080,
	'fps'          => 60,
] ) );
$check( ! empty( $spec['ok'] ) && $spec['video']['width'] === 1920 && $spec['video']['height'] === 1080 && $spec['video']['lyric_y'] === 88, 'public render-spec succeeds for anonymous caller with 16:9 1080p & lyric_y=88' );
$check( count( $spec['lyrics'] ) === 3 && $spec['lyrics'][1]['chorus'] === true && $spec['lyrics'][2]['align'] === 'split', 'render-spec normalizes chorus & split alignment' );
$check( strpos( $spec['srt'], '-->' ) !== false && strpos( $spec['lrc'], '[00:' ) !== false, 'render-spec emits SRT and LRC' );
$check( count( $spec['release'] ) === 10, 'render-spec emits 10-platform release kit' );

// Oversized JSON array lines & oversized title/artist are capped cleanly.
$huge_lines = [];
for ( $k = 0; $k < 100; $k++ ) {
	$huge_lines[] = [ 'time' => $k * 0.2, 'text' => str_repeat( 'X', 500 ) ];
}
$capped_spec = LyricVideo::render_spec( $req( [
	'track_id' => 6,
	'lyrics'   => $huge_lines,
	'duration' => 30,
	'title'    => str_repeat( 'T', 300 ),
	'artist'   => str_repeat( 'A', 250 ),
] ) );
$total_len = 0;
$max_line  = 0;
foreach ( $capped_spec['lyrics'] as $cl ) {
	$len        = strlen( $cl['text'] );
	$total_len += $len;
	if ( $len > $max_line ) { $max_line = $len; }
}
$check( ! empty( $capped_spec['ok'] ) && $max_line <= LyricVideo::MAX_LINE_CHARS && $total_len <= LyricVideo::MAX_LYRICS_CHARS, 'normalize_lines caps per-line and total chars to MAX_LINE_CHARS and MAX_LYRICS_CHARS' );
$check( strlen( $capped_spec['title'] ) <= LyricVideo::MAX_TITLE_CHARS && strlen( $capped_spec['artist'] ) <= LyricVideo::MAX_ARTIST_CHARS, 'render-spec caps title and artist length' );

// ── 4. Public STT guardrails, key rotation, 429 failover, no secret leak ─────
$even = LyricVideo::stt( $req( [ 'mode' => 'even', 'lyrics' => "First line\nSecond line", 'duration' => 20 ] ) );
$check( ! empty( $even['ok'] ) && $even['mode'] === 'even' && count( $even['lyrics'] ) === 2, 'public STT mode=even works without API key' );

$bad_mime = LyricVideo::stt( $req( [ 'audio_base64' => base64_encode( 'abc' ), 'audio_mime' => 'application/x-executable' ] ) );
$check( $bad_mime instanceof \WP_REST_Response && $bad_mime->get_status() === 400, 'STT rejects disallowed MIME type with 400' );

$oversize = LyricVideo::stt( $req( [ 'audio_base64' => str_repeat( 'A', 17000000 ), 'audio_mime' => 'audio/mpeg' ] ) );
$check( $oversize instanceof \WP_REST_Response && $oversize->get_status() === 413, 'STT rejects oversized audio with 413' );

$oversize_data_uri = LyricVideo::stt( $req( [ 'audio_base64' => 'data:audio/mpeg;base64,' . str_repeat( 'A', 17000000 ), 'audio_mime' => 'audio/mpeg' ] ) );
$check( $oversize_data_uri instanceof \WP_REST_Response && $oversize_data_uri->get_status() === 413, 'STT rejects oversized data: URI before regex with 413' );

$test_throttled = true;
$rl = LyricVideo::stt( $req( [ 'mode' => 'even', 'lyrics' => 'Hello', 'duration' => 10 ] ) );
$check( $rl instanceof \WP_REST_Response && $rl->get_status() === 429, 'STT enforces rate limit with 429' );
$test_throttled = false;

// Key rotation + 429 failover + zero secret leakage.
LyricVideo::reset_key_pool_state();
$test_secrets = [
	'GEMINI_API_KEY_1' => 'dummy_key_alpha_001',
	'GEMINI_API_KEY_2' => 'dummy_key_beta_002',
];
$seen_keys = [];
LyricVideo::$http_post = function ( $url, $payload, $headers ) use ( &$seen_keys ) {
	$k = $headers['x-goog-api-key'] ?? '';
	$seen_keys[] = $k;
	if ( $k === 'dummy_key_alpha_001' ) {
		return [ 'status' => 429, 'body' => 'RESOURCE_EXHAUSTED for dummy_key_alpha_001' ];
	}
	return [
		'status' => 200,
		'body'   => json_encode( [
			'candidates' => [
				[
					'content' => [
						'parts' => [
							[ 'text' => json_encode( [ [ 'time' => 1.5, 'text' => 'Synced line', 'chorus' => false, 'align' => 'center' ] ] ) ],
						],
					],
				],
			],
		] ),
	];
};
$stt_ok = LyricVideo::stt( $req( [
	'audio_base64' => base64_encode( 'fake-mp3-bytes' ),
	'audio_mime'   => 'audio/mpeg',
	'lyrics'       => 'Synced line',
	'duration'     => 15,
] ) );
$check( ! empty( $stt_ok['ok'] ) && $stt_ok['mode'] === 'gemini' && count( $stt_ok['lyrics'] ) === 1, 'STT rotates past 429 key to second key and succeeds' );
$check( $seen_keys === [ 'dummy_key_alpha_001', 'dummy_key_beta_002' ], 'STT attempted key 1 then failed over to key 2' );
$encoded_ok = json_encode( $stt_ok );
$check( strpos( $encoded_ok, 'dummy_key_alpha_001' ) === false && strpos( $encoded_ok, 'dummy_key_beta_002' ) === false, 'STT response never leaks server API keys' );

// Error path also scrubs server keys.
LyricVideo::reset_key_pool_state();
LyricVideo::$http_post = function () {
	return [ 'status' => 500, 'body' => 'Error with dummy_key_alpha_001' ];
};
$stt_err = LyricVideo::stt( $req( [ 'audio_base64' => base64_encode( 'fake' ), 'audio_mime' => 'audio/mpeg' ] ) );
$check( $stt_err instanceof \WP_REST_Response && $stt_err->get_status() === 500 && strpos( json_encode( $stt_err->get_data() ), 'dummy_key_alpha_001' ) === false, 'STT error response never leaks server API key' );

// Parameterized audio MIME types & parameterized data URIs (#627).
LyricVideo::reset_key_pool_state();
$seen_inline = [];
LyricVideo::$http_post = function ( $url, $payload ) use ( &$seen_inline ) {
	$decoded_payload = is_string( $payload ) ? json_decode( $payload, true ) : $payload;
	$seen_inline[]   = $decoded_payload['contents'][0]['parts'][0]['inline_data'] ?? null;
	return [
		'status' => 200,
		'body'   => json_encode( [
			'candidates' => [
				[
					'content' => [
						'parts' => [
							[ 'text' => json_encode( [ [ 'time' => 0.5, 'text' => 'Param MIME line', 'chorus' => false, 'align' => 'center' ] ] ) ],
						],
					],
				],
			],
		] ),
	];
};
$raw_webm_b64 = base64_encode( 'fake-webm-opus-bytes' );
$stt_param_mime = LyricVideo::stt( $req( [
	'mode'         => 'gemini',
	'audio_mime'   => 'audio/webm;codecs=opus',
	'audio_base64' => $raw_webm_b64,
	'lyrics'       => 'Param MIME line',
	'duration'     => 10,
] ) );
$check(
	! empty( $stt_param_mime['ok'] )
	&& ( $seen_inline[0]['mime_type'] ?? '' ) === 'audio/webm'
	&& ( $seen_inline[0]['data'] ?? '' ) === $raw_webm_b64,
	'STT normalizes parameterized audio_mime (audio/webm;codecs=opus -> audio/webm) (#627)'
);

$stt_param_data_uri = LyricVideo::stt( $req( [
	'mode'         => 'gemini',
	'audio_base64' => 'data:audio/ogg; codecs=opus;base64,' . $raw_webm_b64,
	'lyrics'       => 'Param MIME line',
	'duration'     => 10,
] ) );
$check(
	! empty( $stt_param_data_uri['ok'] )
	&& ( $seen_inline[1]['mime_type'] ?? '' ) === 'audio/ogg'
	&& ( $seen_inline[1]['data'] ?? '' ) === $raw_webm_b64,
	'STT strips parameterized data URI prefix and normalizes MIME (audio/ogg; codecs=opus -> audio/ogg) (#627)'
);

$bad_param_mime = LyricVideo::stt( $req( [
	'mode'         => 'gemini',
	'audio_mime'   => 'application/x-executable;charset=utf-8',
	'audio_base64' => $raw_webm_b64,
] ) );
$check(
	$bad_param_mime instanceof \WP_REST_Response
	&& $bad_param_mime->get_status() === 400
	&& ( $bad_param_mime->get_data()['error'] ?? '' ) === 'invalid_audio_mime',
	'STT still rejects disallowed parameterized audio_mime with 400 invalid_audio_mime (#627)'
);

$bad_param_uri = LyricVideo::stt( $req( [
	'mode'         => 'gemini',
	'audio_base64' => 'data:application/pdf;charset=utf-8;base64,' . $raw_webm_b64,
] ) );
$check(
	$bad_param_uri instanceof \WP_REST_Response
	&& $bad_param_uri->get_status() === 400
	&& ( $bad_param_uri->get_data()['error'] ?? '' ) === 'invalid_audio_mime',
	'STT still rejects disallowed parameterized data URI MIME with 400 invalid_audio_mime (#627)'
);

// ── 5. Admin-only official publish gating (401 anon / 403 sub / 403 API token) ─
$fake_video_b64 = base64_encode( str_repeat( 'V', 512 ) );
$fake_thumb_b64 = base64_encode( str_repeat( 'P', 128 ) );

$aq_test_logged_in = false;
$aq_test_is_admin  = false;
$ps_anon = LyricVideo::publish_status( $req() );
$p_anon  = LyricVideo::publish( $req( [ 'platforms' => [ 'youtube' ], 'title' => 'Test', 'video_base64' => $fake_video_b64 ] ) );
$check( $ps_anon instanceof \WP_REST_Response && $ps_anon->get_status() === 401, 'publish/status returns 401 for anonymous' );
$check( $p_anon instanceof \WP_REST_Response && $p_anon->get_status() === 401, 'publish returns 401 for anonymous' );

$aq_test_logged_in = true;
$aq_test_is_admin  = false;
$ps_sub = LyricVideo::publish_status( $req() );
$p_sub  = LyricVideo::publish( $req( [ 'platforms' => [ 'youtube' ], 'title' => 'Test', 'video_base64' => $fake_video_b64 ] ) );
$check( $ps_sub instanceof \WP_REST_Response && $ps_sub->get_status() === 403, 'publish/status returns 403 for non-admin user' );
$check( $p_sub instanceof \WP_REST_Response && $p_sub->get_status() === 403, 'publish returns 403 for non-admin user' );

// Even when logged in as an admin (manage_options), API-token requests (AQ\Api::via_token() === true) MUST be rejected with 403.
$aq_test_logged_in = true;
$aq_test_is_admin  = true;
$api_token_prop = new \ReflectionProperty( Api::class, 'token' );
$api_token_prop->setAccessible( true );
$api_token_prop->setValue( null, [ 'id' => 1, 'user_id' => 1, 'scopes' => 'read,write,economy' ] );
$cfg_tok = LyricVideo::config( $req() );
$ps_tok  = LyricVideo::publish_status( $req() );
$p_tok   = LyricVideo::publish( $req( [ 'platforms' => [ 'youtube' ], 'title' => 'Test', 'video_base64' => $fake_video_b64 ] ) );
$check( Api::via_token() === true && $cfg_tok['can_official_publish'] === false, 'API-token admin caller sees can_official_publish=false' );
$check( $ps_tok instanceof \WP_REST_Response && $ps_tok->get_status() === 403, 'publish/status rejects AQ\\Api::via_token() === true with 403 even for admin' );
$check( $p_tok instanceof \WP_REST_Response && $p_tok->get_status() === 403, 'publish rejects AQ\\Api::via_token() === true with 403 even for admin' );
$api_token_prop->setValue( null, null );

// ── 6. Official publish validation & credential separation (#349, #355) ──────
$aq_test_logged_in = true;
$aq_test_is_admin  = true;

// Missing rendered video is rejected (never reports ready without media).
$no_vid = LyricVideo::publish( $req( [ 'platforms' => [ 'youtube' ], 'title' => 'Finale' ] ) );
$check( $no_vid instanceof \WP_REST_Response && $no_vid->get_status() === 400 && ( $no_vid->get_data()['error'] ?? '' ) === 'missing_video', 'publish rejects request with no rendered video (400 missing_video)' );

$bad_vid_mime = LyricVideo::publish( $req( [
	'platforms'    => [ 'youtube' ],
	'title'        => 'Finale',
	'video_base64' => $fake_video_b64,
	'video_mime'   => 'application/pdf',
] ) );
$check( $bad_vid_mime instanceof \WP_REST_Response && $bad_vid_mime->get_status() === 400 && ( $bad_vid_mime->get_data()['error'] ?? '' ) === 'invalid_video_mime', 'publish rejects unsupported video MIME type (400 invalid_video_mime)' );

// Read-only marketplace tokens (X_BEARER_TOKEN, IG_ACCESS_TOKEN) and @artafather YOUTUBE_LIVE_* must NOT mark platforms connected.
$test_secrets = [
	'X_BEARER_TOKEN'             => 'readonly_x_bearer_1234',
	'IG_ACCESS_TOKEN'            => 'readonly_ig_token_1234',
	'IG_USER_ID'                 => 'ig_user_99',
	'YOUTUBE_LIVE_CLIENT_ID'     => 'artafather_cid',
	'YOUTUBE_LIVE_CLIENT_SECRET' => 'artafather_csec',
	'YOUTUBE_LIVE_REFRESH_TOKEN' => 'artafather_rtok',
];
$ps_ro = LyricVideo::publish_status( $req() );
$check(
	! empty( $ps_ro['ok'] )
	&& $ps_ro['platforms']['x']['configured'] === false
	&& $ps_ro['platforms']['instagram']['configured'] === false
	&& $ps_ro['platforms']['facebook']['configured'] === false
	&& $ps_ro['platforms']['bsky']['configured'] === false
	&& $ps_ro['platforms']['youtube']['configured'] === false
	&& $ps_ro['platforms']['shorts']['configured'] === false
	&& $ps_ro['platforms']['tiktok']['mode'] === 'server_api'
	&& $ps_ro['platforms']['tiktok']['configured'] === false
	&& $ps_ro['platforms']['soundcloud']['mode'] === 'server_api'
	&& $ps_ro['platforms']['soundcloud']['configured'] === false,
	'publish/status never treats read-only tokens or YOUTUBE_LIVE_* as ArtaQuest publish credentials'
);

// ── 7. Mocked real API publish across all 5 platforms + Shorts + unconfigured TikTok ─
$test_secrets = [
	'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'yt_cid_secret_1',
	'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'yt_csec_secret_2',
	'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'yt_rtok_secret_3',
	'IG_PUBLISH_ACCESS_TOKEN'         => 'ig_pub_secret_4',
	'IG_USER_ID'                      => '17841400001',
	'FB_PAGE_ID'                      => '109900002',
	'FB_PAGE_ACCESS_TOKEN'            => 'fb_page_secret_5',
	'X_PUBLISH_ACCESS_TOKEN'          => 'x_user_secret_6',
	'BLUESKY_HANDLE'                  => 'artaquest.bsky.social',
	'BLUESKY_APP_PASSWORD'            => 'bsky_app_secret_7',
];

$ps_all = LyricVideo::publish_status( $req() );
$check(
	$ps_all['platforms']['youtube']['configured'] === true
	&& $ps_all['platforms']['shorts']['configured'] === true
	&& $ps_all['platforms']['instagram']['configured'] === true
	&& $ps_all['platforms']['facebook']['configured'] === true
	&& $ps_all['platforms']['x']['configured'] === true
	&& $ps_all['platforms']['bsky']['configured'] === true
	&& $ps_all['platforms']['tiktok']['configured'] === false,
	'publish/status marks YouTube (ArtaQuest), Shorts, Instagram, Facebook, X, and Bluesky configured when vault keys exist'
);
$check( strpos( json_encode( $ps_all ), 'yt_rtok_secret_3' ) === false && strpos( json_encode( $ps_all ), 'bsky_app_secret_7' ) === false, 'publish/status never exposes vault credentials' );

$http_calls         = [];
$ig_polls           = 0;
$x_polls            = 0;
$bsky_polls         = 0;
$bsky_pds_host      = 'porcini.us-east.host.bsky.network';
$bsky_svc_auth_url  = '';
$bsky_create_url    = '';
$bsky_status_hdrs   = [];

LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use (
	&$http_calls,
	&$ig_polls,
	&$x_polls,
	&$bsky_polls,
	$bsky_pds_host,
	&$bsky_svc_auth_url,
	&$bsky_create_url,
	&$bsky_status_hdrs
) {
	$http_calls[] = [ 'method' => $method, 'url' => $url, 'args' => $args ];

	// YouTube OAuth + resumable upload + thumbnail
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_access_tok' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/videos?uploadType=resumable' ) !== false ) {
		return [ 200, '{}', [ 'Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=MOCK_YT_SESSION' ] ];
	}
	if ( strpos( $url, 'upload_id=MOCK_YT_SESSION' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'YT_VID_349' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/thumbnails/set' ) !== false ) {
		return [ 200, json_encode( [ 'items' => [ [ 'default' => [ 'url' => 'https://i.ytimg.com/vi/YT_VID_349/default.jpg' ] ] ] ] ), [] ];
	}

	// Instagram Reels resumable flow
	if ( strpos( $url, 'graph.facebook.com/v21.0/17841400001/media_publish' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'IG_MEDIA_777' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v21.0/17841400001/media' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'IG_CONT_111', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v21.0/IG_CONT_111' ] ), [] ];
	}
	if ( strpos( $url, 'rupload.facebook.com/ig-api-upload/v21.0/IG_CONT_111' ) !== false ) {
		return [ 200, json_encode( [ 'success' => true ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v21.0/IG_CONT_111?fields=status_code' ) !== false ) {
		$ig_polls++;
		return [ 200, json_encode( [ 'status_code' => $ig_polls >= 2 ? 'FINISHED' : 'IN_PROGRESS' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v21.0/IG_MEDIA_777?fields=permalink' ) !== false ) {
		return [ 200, json_encode( [ 'permalink' => 'https://www.instagram.com/reel/MOCKREEL349/' ] ), [] ];
	}

	// Facebook Page video upload
	if ( strpos( $url, 'graph-video.facebook.com/v21.0/109900002/videos' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'FB_VID_555', 'permalink_url' => 'https://www.facebook.com/artaquest/videos/FB_VID_555/' ] ), [] ];
	}

	// X API v2 chunked media upload + tweet
	if ( strpos( $url, 'api.x.com/2/media/upload/initialize' ) !== false ) {
		return [ 202, json_encode( [ 'data' => [ 'id' => 'X_MEDIA_900' ] ] ), [] ];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload/X_MEDIA_900/append' ) !== false ) {
		return [ 204, '', [] ];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload/X_MEDIA_900/finalize' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'id' => 'X_MEDIA_900', 'processing_info' => [ 'state' => 'pending', 'check_after_secs' => 1 ] ] ] ), [] ];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload?command=STATUS' ) !== false ) {
		$x_polls++;
		return [ 200, json_encode( [ 'data' => [ 'processing_info' => [ 'state' => 'succeeded' ] ] ] ), [] ];
	}
	if ( strpos( $url, 'api.x.com/2/tweets' ) !== false ) {
		return [ 201, json_encode( [ 'data' => [ 'id' => '1900000000000000349' ] ] ), [] ];
	}

	// Bluesky AT Protocol video upload + createRecord (with user PDS from didDoc.service)
	if ( strpos( $url, 'bsky.social/xrpc/com.atproto.server.createSession' ) !== false ) {
		return [
			200,
			json_encode( [
				'accessJwt' => 'bsky_jwt_tok',
				'did'       => 'did:plc:artaquest123',
				'handle'    => 'artaquest.bsky.social',
				'didDoc'    => [
					'service' => [
						[
							'id'              => '#atproto_pds',
							'type'            => 'AtprotoPersonalDataServer',
							'serviceEndpoint' => 'https://' . $bsky_pds_host,
						],
					],
				],
			] ),
			[],
		];
	}
	if ( strpos( $url, $bsky_pds_host . '/xrpc/com.atproto.server.getServiceAuth' ) !== false ) {
		$bsky_svc_auth_url = $url;
		return [ 200, json_encode( [ 'token' => 'bsky_svc_tok' ] ), [] ];
	}
	if ( strpos( $url, 'video.bsky.app/xrpc/app.bsky.video.uploadVideo' ) !== false ) {
		return [ 200, json_encode( [ 'jobStatus' => [ 'jobId' => 'BSKY_JOB_42', 'state' => 'JOB_STATE_CREATED' ] ] ), [] ];
	}
	if ( strpos( $url, 'video.bsky.app/xrpc/app.bsky.video.getJobStatus' ) !== false ) {
		$bsky_polls++;
		$bsky_status_hdrs = $args['headers'] ?? [];
		return [ 200, json_encode( [ 'jobStatus' => [ 'jobId' => 'BSKY_JOB_42', 'state' => 'JOB_STATE_COMPLETED', 'blob' => [ '$type' => 'blob', 'ref' => [ '$link' => 'bafkreimock' ], 'mimeType' => 'video/mp4', 'size' => 512 ] ] ] ), [] ];
	}
	if ( strpos( $url, $bsky_pds_host . '/xrpc/com.atproto.repo.createRecord' ) !== false ) {
		$bsky_create_url = $url;
		return [ 200, json_encode( [ 'uri' => 'at://did:plc:artaquest123/app.bsky.feed.post/3lbmock349' ] ), [] ];
	}

	return [ 500, json_encode( [ 'error' => 'unexpected URL: ' . $url ] ), [] ];
};

// Test multipart file upload via get_file_params() as sent by Studio UI FormData.
$tmp_vid   = tempnam( sys_get_temp_dir(), 'aq_lv_vid_' );
$tmp_thumb = tempnam( sys_get_temp_dir(), 'aq_lv_th_' );
file_put_contents( $tmp_vid, str_repeat( 'M', 512 ) );
file_put_contents( $tmp_thumb, str_repeat( 'T', 128 ) );

$pub_all = LyricVideo::publish( $req(
	[
		'platforms' => json_encode( [ 'youtube', 'shorts', 'instagram', 'facebook', 'x', 'bsky', 'tiktok' ] ),
		'title'     => '09 · War Breaker',
		'caption'   => 'Official ArtaQuest lyric video',
		'captions'  => json_encode( [ 'x' => 'War Breaker on X', 'bsky' => 'War Breaker on Bluesky' ] ),
		'privacy'   => 'unlisted',
	],
	[
		'video'     => [ 'tmp_name' => $tmp_vid, 'name' => 'war-breaker.mp4', 'type' => 'video/mp4', 'size' => 512, 'error' => UPLOAD_ERR_OK ],
		'thumbnail' => [ 'tmp_name' => $tmp_thumb, 'name' => 'thumbnail.png', 'type' => 'image/png', 'size' => 128, 'error' => UPLOAD_ERR_OK ],
	]
) );
@unlink( $tmp_vid );
@unlink( $tmp_thumb );

$check( ! empty( $pub_all['ok'] ) && ( $pub_all['summary']['published'] ?? 0 ) === 6 && ( $pub_all['summary']['not_connected'] ?? 0 ) === 1, 'one-click publish succeeds across 6 configured platforms while unconfigured TikTok returns not_connected' );
$check( ( $pub_all['results']['youtube']['status'] ?? '' ) === 'published' && ( $pub_all['results']['youtube']['url'] ?? '' ) === 'https://www.youtube.com/watch?v=YT_VID_349' && ! empty( $pub_all['results']['youtube']['thumbnail_uploaded'] ), 'YouTube returns published + watch URL + thumbnail uploaded' );
$check( ( $pub_all['results']['shorts']['status'] ?? '' ) === 'published' && ( $pub_all['results']['shorts']['url'] ?? '' ) === 'https://www.youtube.com/shorts/YT_VID_349', 'YouTube Shorts returns published + /shorts/ URL' );
$check( ( $pub_all['results']['instagram']['status'] ?? '' ) === 'published' && ( $pub_all['results']['instagram']['url'] ?? '' ) === 'https://www.instagram.com/reel/MOCKREEL349/' && $ig_polls === 2, 'Instagram Reels completes resumable upload + status poll + publish + permalink' );
$check( ( $pub_all['results']['facebook']['status'] ?? '' ) === 'published' && ( $pub_all['results']['facebook']['url'] ?? '' ) === 'https://www.facebook.com/artaquest/videos/FB_VID_555/' && ! empty( $pub_all['results']['facebook']['thumbnail_uploaded'] ), 'Facebook returns published + video URL + thumbnail uploaded' );
$check( ( $pub_all['results']['x']['status'] ?? '' ) === 'published' && ( $pub_all['results']['x']['url'] ?? '' ) === 'https://x.com/i/status/1900000000000000349' && $x_polls === 1, 'X completes chunked INIT/APPEND/FINALIZE/STATUS + tweet URL' );
$check( ( $pub_all['results']['bsky']['status'] ?? '' ) === 'published' && ( $pub_all['results']['bsky']['url'] ?? '' ) === 'https://bsky.app/profile/artaquest.bsky.social/post/3lbmock349' && $bsky_polls === 1, 'Bluesky completes session + PDS service auth + uploadVideo + poll + post URL' );
$check( strpos( $bsky_svc_auth_url, 'aud=' . rawurlencode( 'did:web:' . $bsky_pds_host ) ) !== false && strpos( $bsky_create_url, 'https://' . $bsky_pds_host . '/xrpc/com.atproto.repo.createRecord' ) === 0, 'Bluesky getServiceAuth uses aud=did:web:<pds-host> and calls PDS for getServiceAuth & createRecord' );
$check( ! array_key_exists( 'Authorization', $bsky_status_hdrs ), 'Bluesky getJobStatus omits uploadBlob-scoped Authorization header' );
$check( ( $pub_all['results']['tiktok']['status'] ?? '' ) === 'not_connected', 'TikTok returns not_connected when TIKTOK_ACCESS_TOKEN is unset' );

// ── 7b. QuickTime .mov fallback MIME + Bluesky 409 already_exists + IG fallback ─
$tmp_mov = tempnam( sys_get_temp_dir(), 'aq_lv_mov_' );
file_put_contents( $tmp_mov, str_repeat( 'Q', 512 ) );
$seen_mov_mime = '';
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( $bsky_pds_host, &$seen_mov_mime ) {
	if ( strpos( $url, 'bsky.social/xrpc/com.atproto.server.createSession' ) !== false ) {
		return [
			200,
			json_encode( [
				'accessJwt' => 'bsky_jwt_409',
				'did'       => 'did:plc:artaquest123',
				'handle'    => 'artaquest.bsky.social',
				'didDoc'    => [
					'service' => [
						[ 'id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://' . $bsky_pds_host ],
					],
				],
			] ),
			[],
		];
	}
	if ( strpos( $url, $bsky_pds_host . '/xrpc/com.atproto.server.getServiceAuth' ) !== false ) {
		return [ 200, json_encode( [ 'token' => 'bsky_svc_409' ] ), [] ];
	}
	if ( strpos( $url, 'video.bsky.app/xrpc/app.bsky.video.uploadVideo' ) !== false ) {
		$seen_mov_mime = (string) ( $args['headers']['Content-Type'] ?? '' );
		return [
			409,
			json_encode( [
				'error'     => 'already_exists',
				'jobStatus' => [
					'jobId' => 'BSKY_EXISTING_99',
					'state' => 'JOB_STATE_COMPLETED',
					'blob'  => [ '$type' => 'blob', 'ref' => [ '$link' => 'bafkreiexisting' ], 'mimeType' => 'video/quicktime', 'size' => 512 ],
				],
			] ),
			[],
		];
	}
	if ( strpos( $url, $bsky_pds_host . '/xrpc/com.atproto.repo.createRecord' ) !== false ) {
		return [ 200, json_encode( [ 'uri' => 'at://did:plc:artaquest123/app.bsky.feed.post/3lb409ok' ] ), [] ];
	}
	// Instagram permalink failure fallback check
	if ( strpos( $url, 'graph.facebook.com/v21.0/17841400001/media_publish' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'IG_MEDIA_FALLBACK' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v21.0/17841400001/media' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'IG_CONT_FB', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v21.0/IG_CONT_FB' ] ), [] ];
	}
	if ( strpos( $url, 'rupload.facebook.com/ig-api-upload/v21.0/IG_CONT_FB' ) !== false ) {
		return [ 200, json_encode( [ 'success' => true ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v21.0/IG_CONT_FB?fields=status_code' ) !== false ) {
		return [ 200, json_encode( [ 'status_code' => 'FINISHED' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v21.0/IG_MEDIA_FALLBACK?fields=permalink' ) !== false ) {
		return [ 500, json_encode( [ 'error' => [ 'message' => 'permalink unavailable' ] ] ), [] ];
	}
	return [ 500, json_encode( [ 'error' => 'unexpected URL: ' . $url ] ), [] ];
};
$pub_409 = LyricVideo::publish( $req(
	[ 'platforms' => [ 'bsky', 'instagram' ], 'title' => 'Re-publish MOV' ],
	[ 'video' => [ 'tmp_name' => $tmp_mov, 'name' => 'clip.mov', 'type' => 'application/octet-stream', 'size' => 512, 'error' => UPLOAD_ERR_OK ] ]
) );
@unlink( $tmp_mov );
$check( $seen_mov_mime === 'video/quicktime', '.mov upload with application/octet-stream maps to video/quicktime' );
$check( ( $pub_409['results']['bsky']['status'] ?? '' ) === 'published' && ( $pub_409['results']['bsky']['url'] ?? '' ) === 'https://bsky.app/profile/artaquest.bsky.social/post/3lb409ok', 'Bluesky HTTP 409 already_exists with jobStatus succeeds cleanly' );
$check( ( $pub_409['results']['instagram']['status'] ?? '' ) === 'published' && ( $pub_409['results']['instagram']['url'] ?? '' ) === 'https://www.instagram.com/', 'Instagram falls back to https://www.instagram.com/ when permalink fetch fails' );

// ── 7c. YouTube 308 non-advancing Range guard & https:// upload_uri check ────
LyricVideoPublisher::$http = function ( $method, $url ) {
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_ephemeral_token_777' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/videos?uploadType=resumable' ) !== false ) {
		return [ 200, '{}', [ 'Location' => 'http://insecure.example.com/upload' ] ];
	}
	return [ 500, '{}', [] ];
};
$yt_http_uri = LyricVideo::publish( $req( [
	'platforms'    => [ 'youtube' ],
	'title'        => 'Insecure URI',
	'video_base64' => $fake_video_b64,
	'video_mime'   => 'video/mp4',
] ) );
$check( ( $yt_http_uri['results']['youtube']['status'] ?? '' ) === 'failed', 'YouTube rejects non-https upload_uri before sending video bytes' );

$yt_308_calls = 0;
LyricVideoPublisher::$http = function ( $method, $url ) use ( &$yt_308_calls ) {
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_ephemeral_token_888' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/videos?uploadType=resumable' ) !== false ) {
		return [ 200, '{}', [ 'Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=STALL_TEST' ] ];
	}
	if ( strpos( $url, 'upload_id=STALL_TEST' ) !== false ) {
		$yt_308_calls++;
		// First chunk advances to byte 100 (offset 101); second chunk stalls at bytes=0-100 (next=101 <= off=101).
		return [ 308, '', [ 'Range' => 'bytes=0-100' ] ];
	}
	return [ 500, '{}', [] ];
};
$yt_stall = LyricVideo::publish( $req( [
	'platforms'    => [ 'youtube' ],
	'title'        => 'Stall Test',
	'video_base64' => $fake_video_b64,
	'video_mime'   => 'video/mp4',
] ) );
$check( ( $yt_stall['results']['youtube']['status'] ?? '' ) === 'failed' && $yt_308_calls === 2, 'YouTube 308 Range guard aborts on non-advancing offset without looping' );

// ── 8. Partial credentials: missing returns not_connected while others publish ─
LyricVideoPublisher::$http = function ( $method, $url ) {
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_access_tok' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/videos?uploadType=resumable' ) !== false ) {
		return [ 200, '{}', [ 'Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=MOCK_YT_SESSION' ] ];
	}
	if ( strpos( $url, 'upload_id=MOCK_YT_SESSION' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'YT_VID_349' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
unset( $test_secrets['FB_PAGE_ACCESS_TOKEN'], $test_secrets['BLUESKY_APP_PASSWORD'] );
$pub_partial = LyricVideo::publish( $req( [
	'platforms'    => [ 'youtube', 'facebook', 'bsky' ],
	'title'        => 'Partial Run',
	'video_base64' => $fake_video_b64,
	'video_mime'   => 'video/mp4',
] ) );
$check(
	! empty( $pub_partial['ok'] )
	&& ( $pub_partial['results']['youtube']['status'] ?? '' ) === 'published'
	&& ( $pub_partial['results']['facebook']['status'] ?? '' ) === 'not_connected'
	&& ( $pub_partial['results']['bsky']['status'] ?? '' ) === 'not_connected'
	&& ( $pub_partial['summary']['published'] ?? 0 ) === 1
	&& ( $pub_partial['summary']['not_connected'] ?? 0 ) === 2,
	'missing credentials return not_connected while configured platforms still publish'
);

// ── 9. Platform API error scrubs vault secrets AND dynamically minted tokens ──
$test_secrets['X_PUBLISH_ACCESS_TOKEN'] = 'x_secret_value_to_scrub_999';
$test_secrets['BLUESKY_APP_PASSWORD']   = 'bsky_app_secret_7';
LyricVideoPublisher::$http = function ( $method, $url ) {
	if ( strpos( $url, 'api.x.com/2/media/upload/initialize' ) !== false ) {
		return [ 403, json_encode( [ 'detail' => 'Forbidden for token x_secret_value_to_scrub_999' ] ), [] ];
	}
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_minted_bearer_secret_42' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/videos?uploadType=resumable' ) !== false ) {
		return [ 401, json_encode( [ 'error' => [ 'message' => 'Rejected Bearer yt_minted_bearer_secret_42' ] ] ), [] ];
	}
	if ( strpos( $url, 'bsky.social/xrpc/com.atproto.server.createSession' ) !== false ) {
		return [ 200, json_encode( [ 'accessJwt' => 'bsky_minted_jwt_secret_42', 'did' => 'did:plc:x', 'handle' => 'a.bsky.social' ] ), [] ];
	}
	if ( strpos( $url, 'com.atproto.server.getServiceAuth' ) !== false ) {
		return [ 200, json_encode( [ 'token' => 'bsky_minted_svc_secret_42' ] ), [] ];
	}
	if ( strpos( $url, 'app.bsky.video.uploadVideo' ) !== false ) {
		return [ 401, json_encode( [ 'message' => 'Bad tokens bsky_minted_jwt_secret_42 and bsky_minted_svc_secret_42' ] ), [] ];
	}
	return [ 500, json_encode( [ 'error' => [ 'message' => 'Upstream down' ] ] ), [] ];
};
$pub_err = LyricVideo::publish( $req( [
	'platforms'    => [ 'x', 'youtube', 'bsky' ],
	'title'        => 'Error Check',
	'video_base64' => $fake_video_b64,
	'video_mime'   => 'video/mp4',
] ) );
$err_json = json_encode( $pub_err );
$check(
	( $pub_err['results']['x']['status'] ?? '' ) === 'failed'
	&& strpos( (string) ( $pub_err['results']['x']['error'] ?? '' ), 'X media initialize failed' ) !== false
	&& strpos( $err_json, 'x_secret_value_to_scrub_999' ) === false,
	'platform API error returns failed with clear message and scrubs vault credentials'
);
$check(
	( $pub_err['results']['youtube']['status'] ?? '' ) === 'failed'
	&& strpos( $err_json, 'yt_minted_bearer_secret_42' ) === false
	&& ( $pub_err['results']['bsky']['status'] ?? '' ) === 'failed'
	&& strpos( $err_json, 'bsky_minted_jwt_secret_42' ) === false
	&& strpos( $err_json, 'bsky_minted_svc_secret_42' ) === false,
	'platform API error scrubs dynamically minted OAuth/session/service-auth tokens'
);

if ( $fails > 0 ) {
	echo "FAILED: $fails of $n checks\n";
	exit( 1 );
}
echo "OK: $n of $n checks passed\n";
exit( 0 );
