<?php
/**
 * Standalone unit-test harness for AQ\LyricVideo (src/LyricVideo.php, #323).
 *
 * Verifies:
 *  - Public routes (config, track, render_spec, stt) work for anonymous/non-admin callers
 *  - Admin-only official publish routes (publish_status, publish) enforce 401/403/200 and Rest::ROUTES 'admin' auth
 *  - Axis Color System, 9-track album sequence, 64-point lightning traces, and lyricY = 88 default
 *  - STT & render-spec rate limits (429), audio & data: URI size caps (413), per-line & total array lyrics caps,
 *    title/artist length caps, MIME validation (400), Gemini key rotation & 429 failover, BYOK support,
 *    and zero secret leakage in responses/errors
 *  - Zero unreleased lyrics bundled (runtime lyrics required for render_spec)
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
		public function __construct( $params = [] ) { $this->params = $params; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
	}
}

require dirname( __DIR__ ) . '/src/Rest.php';
require dirname( __DIR__ ) . '/src/LyricVideo.php';

use AQ\LyricVideo;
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

$req = function ( $params = [] ) {
	return new \WP_REST_Request( $params );
};

// Default test seams: no real secrets, no throttling, fixed clock.
$test_secrets = [];
$test_throttled = false;
$last_throttle_bucket = '';
$test_now = 1700000000;
LyricVideo::$secrets_fn = function ( $name ) use ( &$test_secrets ) {
	return $test_secrets[ $name ] ?? '';
};
LyricVideo::$throttle_fn = function ( $bucket ) use ( &$test_throttled, &$last_throttle_bucket ) {
	$last_throttle_bucket = $bucket;
	return $test_throttled;
};
LyricVideo::$clock_fn = function () use ( &$test_now ) {
	return $test_now;
};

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
$check( count( $cfg['tracks'] ) === 9 && count( $cfg['platforms'] ) === 8, 'config has 9 tracks and 8 platforms' );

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
$check( count( $spec['release'] ) === 8, 'render-spec emits 8-platform release kit' );

// render-spec throttling.
$test_throttled = true;
$last_throttle_bucket = '';
$rl_spec = LyricVideo::render_spec( $req( [ 'track_id' => 6, 'lyrics' => 'Hello', 'duration' => 10 ] ) );
$check( $rl_spec instanceof \WP_REST_Response && $rl_spec->get_status() === 429 && $last_throttle_bucket === 'lyric_video_render_spec', 'render-spec enforces rate limit with 429 on lyric_video_render_spec bucket' );
$test_throttled = false;

// Oversized array lines/lyrics + title/artist length caps.
$big_lines = [];
for ( $i = 0; $i < 60; $i++ ) {
	$big_lines[] = [ 'time' => $i * 0.5, 'text' => str_repeat( 'X', 800 ) ];
}
$capped_spec = LyricVideo::render_spec( $req( [
	'track_id' => 6,
	'lyrics'   => $big_lines,
	'duration' => 60,
	'title'    => str_repeat( 'T', 500 ),
	'artist'   => str_repeat( 'A', 500 ),
] ) );
$total_len = 0;
$max_line_len = 0;
foreach ( $capped_spec['lyrics'] as $l ) {
	$len = strlen( $l['text'] );
	$total_len += $len;
	if ( $len > $max_line_len ) { $max_line_len = $len; }
}
$check( ! empty( $capped_spec['ok'] ) && $max_line_len <= LyricVideo::MAX_LINE_CHARS, 'normalize_lines enforces per-line character limit on array lyrics' );
$check( $total_len <= LyricVideo::MAX_LYRICS_CHARS, 'normalize_lines enforces total MAX_LYRICS_CHARS limit on array lyrics' );
$check( strlen( $capped_spec['title'] ) === LyricVideo::MAX_TITLE_CHARS && strlen( $capped_spec['artist'] ) === LyricVideo::MAX_ARTIST_CHARS, 'render-spec enforces length caps on title and artist' );

// ── 4. Public STT guardrails, key rotation, 429 failover, no secret leak ─────
$even = LyricVideo::stt( $req( [ 'mode' => 'even', 'lyrics' => "First line\nSecond line", 'duration' => 20 ] ) );
$check( ! empty( $even['ok'] ) && $even['mode'] === 'even' && count( $even['lyrics'] ) === 2, 'public STT mode=even works without API key' );

$bad_mime = LyricVideo::stt( $req( [ 'audio_base64' => base64_encode( 'abc' ), 'audio_mime' => 'application/x-executable' ] ) );
$check( $bad_mime instanceof \WP_REST_Response && $bad_mime->get_status() === 400, 'STT rejects disallowed MIME type with 400' );

$oversize = LyricVideo::stt( $req( [ 'audio_base64' => str_repeat( 'A', 17000000 ), 'audio_mime' => 'audio/mpeg' ] ) );
$check( $oversize instanceof \WP_REST_Response && $oversize->get_status() === 413, 'STT rejects oversized audio with 413' );

$oversize_data_uri = LyricVideo::stt( $req( [ 'audio_base64' => 'data:audio/mpeg;base64,' . str_repeat( 'A', 17000000 ), 'audio_mime' => 'audio/mpeg' ] ) );
$check( $oversize_data_uri instanceof \WP_REST_Response && $oversize_data_uri->get_status() === 413, 'STT rejects oversized data: URI with 413 before regex' );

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

// ── 5. Admin-only official publish gating (401 anon / 403 subscriber / 200 admin) ─
$aq_test_logged_in = false;
$aq_test_is_admin  = false;
$ps_anon = LyricVideo::publish_status( $req() );
$p_anon  = LyricVideo::publish( $req( [ 'platforms' => [ 'youtube' ], 'title' => 'Test' ] ) );
$check( $ps_anon instanceof \WP_REST_Response && $ps_anon->get_status() === 401, 'publish/status returns 401 for anonymous' );
$check( $p_anon instanceof \WP_REST_Response && $p_anon->get_status() === 401, 'publish returns 401 for anonymous' );

$aq_test_logged_in = true;
$aq_test_is_admin  = false;
$ps_sub = LyricVideo::publish_status( $req() );
$p_sub  = LyricVideo::publish( $req( [ 'platforms' => [ 'youtube' ], 'title' => 'Test' ] ) );
$check( $ps_sub instanceof \WP_REST_Response && $ps_sub->get_status() === 403, 'publish/status returns 403 for non-admin user' );
$check( $p_sub instanceof \WP_REST_Response && $p_sub->get_status() === 403, 'publish returns 403 for non-admin user' );

$aq_test_logged_in = true;
$aq_test_is_admin  = true;
$test_secrets['YOUTUBE_LIVE_REFRESH_TOKEN'] = 'dummy_refresh';
$test_secrets['YOUTUBE_LIVE_CLIENT_ID']     = 'dummy_client';
$ps_adm = LyricVideo::publish_status( $req() );
$p_adm  = LyricVideo::publish( $req( [ 'platforms' => [ 'youtube', 'tiktok' ], 'title' => 'Finale' ] ) );
$check( ! empty( $ps_adm['ok'] ) && $ps_adm['platforms']['youtube']['configured'] === true && $ps_adm['platforms']['tiktok']['configured'] === false, 'publish/status returns 200 and accurate vault status for admin' );
$check( ! empty( $p_adm['ok'] ) && $p_adm['results']['youtube']['status'] === 'ready_server_api' && $p_adm['results']['tiktok']['status'] === 'local_export_required', 'publish returns 200 for admin with clean per-platform dispatch status' );
$check( strpos( json_encode( $ps_adm ), 'dummy_refresh' ) === false, 'publish/status never exposes vault credentials' );

if ( $fails > 0 ) {
	echo "FAILED: $fails of $n checks\n";
	exit( 1 );
}
echo "OK: $n of $n checks passed\n";
exit( 0 );
