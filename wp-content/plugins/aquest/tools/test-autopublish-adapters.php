<?php
/**
 * Standalone unit-test harness for Issue #355 auto-publish adapters, ArtaQuest page isolation,
 * author handle tagging, Instagram collaborator invites, and Issue #437 TikTok URL verification
 * + OAuth v2 token refresh.
 *
 * Verifies:
 *  - YouTube / Shorts strictly use YOUTUBE_ARTAQUEST_* and NEVER fall back to YOUTUBE_LIVE_* (@artafather)
 *  - X OAuth 2.0 refresh flow (public + confidential Basic auth), rotated refresh token persistence,
 *    refresh failure scrubbing, and backward compatibility with direct X_PUBLISH_ACCESS_TOKEN
 *  - TikTok Content Posting API v2 (init -> PUT -> status/fetch polling -> PUBLISH_COMPLETE,
 *    chunk_size === video_size for 10-15 MiB single-slice merge and exact 15 MiB two-slice split,
 *    missing token -> not_connected, failed/timed-out never reports published, https upload_url guard, secret scrub)
 *  - TikTok Developer URL prefix verification file (/tiktokszd1SMiwZNtY1XF1sdnk3aZrbh5PzfiZ.txt) and
 *    automatic OAuth v2 token refresh (missing access token, 401/access_token_invalid retry, persistence, scrubbing)
 *  - SoundCloud track upload API (audio_bytes + optional artwork, missing token -> not_connected,
 *    missing audio_bytes -> failed without HTTP, platform error + secret scrub)
 *  - LinkedIn organization-only Posts/Videos API (rejects urn:li:person:* with zero HTTP calls,
 *    never accepts read-only LINKEDIN_ACCESS_TOKEN, video init/upload/finalize/post + text/article post,
 *    current non-sunset LinkedIn-Version header, missing x-restli-id -> failed, secret scrub)
 *  - SecretRegistry registers all Social publishing slots cleanly (including TikTok OAuth v2 refresh slots)
 *  - Author handle resolution (per-platform override, $author_resolver seam, ArtaQuest @handle fallback,
 *    YouTube UC... channel ID fallback), caption tagging across all 9 platforms without duplication and
 *    preserving tags under X 280 / Bluesky 300 char caps
 *  - Instagram Reels collaborator invite (`collaborators: ["artaceo"]`), graceful retry fallback on any
 *    HTTP 400 (including generic Invalid parameter without "collab") while excluding 401/403, and
 *    skipping self-invite for @artaquest
 *
 * Run: php wp-content/plugins/aquest/tools/test-autopublish-adapters.php
 * Exit codes: 0 = pass, 1 = fail.
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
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

require dirname( __DIR__ ) . '/src/SecretRegistry.php';
require dirname( __DIR__ ) . '/src/CastLive.php';
require dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';

use AQ\LyricVideoPublisher;
use AQ\SecretRegistry;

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

LyricVideoPublisher::$sleep_fn = function () {};

$make_resolver = static function ( array $map ) {
	return static function ( $name ) use ( $map ) {
		return (string) ( $map[ $name ] ?? '' );
	};
};

// ── 1. SecretRegistry registers all #355 & #437 Social publishing slots ──────
$expected_slots = [
	'YOUTUBE_ARTAQUEST_CLIENT_ID',
	'YOUTUBE_ARTAQUEST_CLIENT_SECRET',
	'YOUTUBE_ARTAQUEST_REFRESH_TOKEN',
	'X_PUBLISH_CLIENT_ID',
	'X_PUBLISH_CLIENT_SECRET',
	'X_PUBLISH_REFRESH_TOKEN',
	'TIKTOK_ACCESS_TOKEN',
	'TIKTOK_CLIENT_KEY',
	'TIKTOK_CLIENT_SECRET',
	'TIKTOK_REFRESH_TOKEN',
	'SOUNDCLOUD_ACCESS_TOKEN',
	'LINKEDIN_ORG_URN',
	'LINKEDIN_PUBLISH_ACCESS_TOKEN',
	'THREADS_USER_ID',
	'THREADS_ACCESS_TOKEN',
];
$all_registered = true;
foreach ( $expected_slots as $slot ) {
	if ( ! isset( SecretRegistry::KEYS[ $slot ] ) || SecretRegistry::KEYS[ $slot ][0] !== 'Social publishing' ) {
		$all_registered = false;
	}
}
$check( $all_registered, 'SecretRegistry registers all Social publishing slots including TikTok OAuth refresh keys' );
$check( isset( SecretRegistry::KEYS['YOUTUBE_LIVE_REFRESH_TOKEN'] ) && SecretRegistry::KEYS['YOUTUBE_LIVE_REFRESH_TOKEN'][0] === 'Google', 'YOUTUBE_LIVE_REFRESH_TOKEN remains intact in Google group for @artafather' );

// ── 2. YouTube: ArtaQuest-only, NEVER falls back to YOUTUBE_LIVE_* ───────────
$yt_http_called = 0;
LyricVideoPublisher::$http = function () use ( &$yt_http_called ) {
	$yt_http_called++;
	return [ 500, '{}', [] ];
};
$live_only = $make_resolver( [
	'YOUTUBE_LIVE_CLIENT_ID'     => 'artafather_live_cid',
	'YOUTUBE_LIVE_CLIENT_SECRET' => 'artafather_live_csec',
	'YOUTUBE_LIVE_REFRESH_TOKEN' => 'artafather_live_rtok',
] );
$check( LyricVideoPublisher::is_configured( 'youtube', $live_only ) === false, 'YouTube is_configured=false when only YOUTUBE_LIVE_* is set' );
$check( LyricVideoPublisher::is_configured( 'shorts', $live_only ) === false, 'Shorts is_configured=false when only YOUTUBE_LIVE_* is set' );

$yt_nc = LyricVideoPublisher::publish( 'youtube', [ 'video_bytes' => 'VID', 'title' => 'ArtaQuest Release' ], $live_only );
$check(
	( $yt_nc['status'] ?? '' ) === 'not_connected'
	&& $yt_http_called === 0
	&& in_array( 'YOUTUBE_ARTAQUEST_REFRESH_TOKEN', $yt_nc['missing'] ?? [], true ),
	'YouTube returns not_connected with zero HTTP calls when YOUTUBE_ARTAQUEST_* is missing (never falls back to YOUTUBE_LIVE_*)'
);

$seen_yt_body = [];
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$seen_yt_body ) {
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		$seen_yt_body = is_array( $args['body'] ?? null ) ? $args['body'] : [];
		return [ 200, json_encode( [ 'access_token' => 'aq_yt_access_tok' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/videos?uploadType=resumable' ) !== false ) {
		return [ 200, '{}', [ 'Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=AQ_YT_355' ] ];
	}
	if ( strpos( $url, 'upload_id=AQ_YT_355' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'AQ_YT_VID_1' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$both_yt = $make_resolver( [
	'YOUTUBE_LIVE_CLIENT_ID'          => 'artafather_live_cid',
	'YOUTUBE_LIVE_CLIENT_SECRET'      => 'artafather_live_csec',
	'YOUTUBE_LIVE_REFRESH_TOKEN'      => 'artafather_live_rtok',
	'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'artaquest_yt_cid',
	'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'artaquest_yt_csec',
	'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'artaquest_yt_rtok',
] );
$yt_ok = LyricVideoPublisher::publish( 'youtube', [ 'video_bytes' => 'VIDBYTES', 'title' => 'ArtaQuest Release' ], $both_yt );
$check(
	( $yt_ok['status'] ?? '' ) === 'published'
	&& ( $seen_yt_body['client_id'] ?? '' ) === 'artaquest_yt_cid'
	&& ( $seen_yt_body['refresh_token'] ?? '' ) === 'artaquest_yt_rtok',
	'YouTube publish uses YOUTUBE_ARTAQUEST_* even when YOUTUBE_LIVE_* is also present'
);

// ── 3. X OAuth 2.0 refresh, rotated refresh token persistence, and scrubbing ─
$persisted = [];
LyricVideoPublisher::$persist_secret = function ( $name, $val ) use ( &$persisted ) {
	$persisted[ $name ] = $val;
	return true;
};

$x_refresh_hdrs = [];
$x_refresh_body = '';
$x_used_bearer  = '';
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$x_refresh_hdrs, &$x_refresh_body, &$x_used_bearer ) {
	if ( strpos( $url, 'api.x.com/2/oauth2/token' ) !== false ) {
		$x_refresh_hdrs = $args['headers'] ?? [];
		$x_refresh_body = (string) ( $args['body'] ?? '' );
		return [
			200,
			json_encode( [
				'access_token'  => 'x_fresh_access_tok_355',
				'refresh_token' => 'x_rotated_refresh_tok_355',
				'token_type'    => 'bearer',
			] ),
			[],
		];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload/initialize' ) !== false ) {
		$x_used_bearer = (string) ( $args['headers']['Authorization'] ?? '' );
		return [ 202, json_encode( [ 'data' => [ 'id' => 'X_MED_355' ] ] ), [] ];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload/X_MED_355/append' ) !== false ) {
		return [ 204, '', [] ];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload/X_MED_355/finalize' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'id' => 'X_MED_355' ] ] ), [] ];
	}
	if ( strpos( $url, 'api.x.com/2/tweets' ) !== false ) {
		return [ 201, json_encode( [ 'data' => [ 'id' => '1900000000000000355' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};

$x_refresh_res = $make_resolver( [
	'X_PUBLISH_CLIENT_ID'     => 'x_cid_355',
	'X_PUBLISH_CLIENT_SECRET' => 'x_csec_secret_355',
	'X_PUBLISH_REFRESH_TOKEN' => 'x_old_refresh_tok_355',
] );
$check( LyricVideoPublisher::is_configured( 'x', $x_refresh_res ) === true, 'X is_configured=true with refresh token + client id' );
$x_pub = LyricVideoPublisher::publish( 'x', [ 'video_bytes' => 'XVID', 'title' => 'ArtaQuest X' ], $x_refresh_res );
$x_pub_json = json_encode( $x_pub );
$check(
	( $x_pub['status'] ?? '' ) === 'published'
	&& ( $x_pub['url'] ?? '' ) === 'https://x.com/i/status/1900000000000000355'
	&& ! empty( $x_pub['refresh_token_rotated'] )
	&& $x_used_bearer === 'Bearer x_fresh_access_tok_355',
	'X refreshes access token before upload and publishes with fresh bearer token'
);
$check(
	( $x_refresh_hdrs['Authorization'] ?? '' ) === 'Basic ' . base64_encode( 'x_cid_355:x_csec_secret_355' )
	&& strpos( $x_refresh_body, 'grant_type=refresh_token' ) !== false
	&& strpos( $x_refresh_body, 'refresh_token=x_old_refresh_tok_355' ) !== false,
	'X confidential refresh sends HTTP Basic auth and form-encoded refresh_token'
);
$check(
	( $persisted['X_PUBLISH_REFRESH_TOKEN'] ?? '' ) === 'x_rotated_refresh_tok_355'
	&& strpos( $x_pub_json, 'x_rotated_refresh_tok_355' ) === false
	&& strpos( $x_pub_json, 'x_fresh_access_tok_355' ) === false,
	'X persists rotated refresh token to AQ Security seam and never leaks tokens in result'
);

// X refresh error scrubs refresh token, client secret, and Basic auth value.
$expected_basic = base64_encode( 'x_cid_355:x_csec_secret_355' );
LyricVideoPublisher::$http = function ( $method, $url ) use ( $expected_basic ) {
	if ( strpos( $url, 'api.x.com/2/oauth2/token' ) !== false ) {
		return [
			401,
			json_encode( [
				'error_description' => "Invalid refresh x_old_refresh_tok_355 secret x_csec_secret_355 basic {$expected_basic}",
			] ),
			[],
		];
	}
	return [ 500, '{}', [] ];
};
$x_err = LyricVideoPublisher::publish( 'x', [ 'video_bytes' => 'XVID', 'title' => 'Err' ], $x_refresh_res );
$x_err_json = json_encode( $x_err );
$check(
	( $x_err['status'] ?? '' ) === 'failed'
	&& strpos( (string) ( $x_err['error'] ?? '' ), 'X OAuth token refresh failed' ) !== false
	&& strpos( $x_err_json, 'x_old_refresh_tok_355' ) === false
	&& strpos( $x_err_json, 'x_csec_secret_355' ) === false
	&& strpos( $x_err_json, $expected_basic ) === false,
	'X refresh failure returns clear error and scrubs refresh token, client secret, and Basic auth'
);

// ── 4. TikTok Content Posting API v2 adapter ─────────────────────────────────
$empty_res = $make_resolver( [] );
$tt_nc     = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TTVID', 'title' => 'Clip' ], $empty_res );
$check( ( $tt_nc['status'] ?? '' ) === 'not_connected' && ( $tt_nc['missing'] ?? [] ) === [ 'TIKTOK_ACCESS_TOKEN' ], 'TikTok returns not_connected when TIKTOK_ACCESS_TOKEN is missing' );

$tt_polls = 0;
LyricVideoPublisher::$http = function ( $method, $url ) use ( &$tt_polls ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/video/init/' ) !== false ) {
		return [
			200,
			json_encode( [
				'data'  => [ 'publish_id' => 'tt_pub_355', 'upload_url' => 'https://open-upload.tiktokapis.com/upload/tt_pub_355' ],
				'error' => [ 'code' => 'ok', 'message' => '' ],
			] ),
			[],
		];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/upload/tt_pub_355' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/status/fetch/' ) !== false ) {
		$tt_polls++;
		if ( $tt_polls < 2 ) {
			return [ 200, json_encode( [ 'data' => [ 'status' => 'PROCESSING_UPLOAD' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
		}
		return [
			200,
			json_encode( [
				'data'  => [
					'status'                      => 'PUBLISH_COMPLETE',
					'publicaly_available_post_id' => [ '7450000000000000355' ],
				],
				'error' => [ 'code' => 'ok' ],
			] ),
			[],
		];
	}
	return [ 500, '{}', [] ];
};
$tt_res = $make_resolver( [ 'TIKTOK_ACCESS_TOKEN' => 'tt_secret_tok_355' ] );
$tt_ok  = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => str_repeat( 'T', 1024 ), 'title' => 'ArtaQuest Short', 'privacy' => 'public' ], $tt_res );
$check(
	( $tt_ok['status'] ?? '' ) === 'published'
	&& ( $tt_ok['id'] ?? '' ) === '7450000000000000355'
	&& ( $tt_ok['url'] ?? '' ) === 'https://www.tiktok.com/@artaquest/video/7450000000000000355'
	&& $tt_polls === 2,
	'TikTok completes init -> PUT -> status polling -> PUBLISH_COMPLETE with live URL'
);

// TikTok chunk sizing: 12 MiB merges into 1 slice with chunk_size === video_size; exact 15 MiB splits into 2 slices (10 MiB + 5 MiB).
$tt_init_info = [];
$tt_put_ranges = [];
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$tt_init_info, &$tt_put_ranges ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/video/init/' ) !== false ) {
		$j            = json_decode( (string) ( $args['body'] ?? '' ), true );
		$tt_init_info = $j['source_info'] ?? [];
		return [
			200,
			json_encode( [
				'data'  => [ 'publish_id' => 'tt_chunk_ok', 'upload_url' => 'https://open-upload.tiktokapis.com/upload/chunk' ],
				'error' => [ 'code' => 'ok' ],
			] ),
			[],
		];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/upload/chunk' ) !== false ) {
		$tt_put_ranges[] = (string) ( $args['headers']['Content-Range'] ?? '' );
		return [ 206, '', [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/status/fetch/' ) !== false ) {
		return [
			200,
			json_encode( [
				'data'  => [ 'status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [ '7450000000000000999' ] ],
				'error' => [ 'code' => 'ok' ],
			] ),
			[],
		];
	}
	return [ 500, '{}', [] ];
};
$tt_12m_len   = 12 * 1024 * 1024;
$tt_12m_bytes = str_repeat( 'A', $tt_12m_len );
$tt_12m_res   = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => $tt_12m_bytes, 'title' => '12MiB' ], $tt_res );
unset( $tt_12m_bytes );
$check(
	( $tt_12m_res['status'] ?? '' ) === 'published'
	&& ( $tt_init_info['video_size'] ?? 0 ) === $tt_12m_len
	&& ( $tt_init_info['total_chunk_count'] ?? 0 ) === 1
	&& ( $tt_init_info['chunk_size'] ?? 0 ) === $tt_12m_len
	&& count( $tt_put_ranges ) === 1
	&& $tt_put_ranges[0] === 'bytes 0-' . ( $tt_12m_len - 1 ) . '/' . $tt_12m_len,
	'TikTok 12 MiB video merges to 1 chunk with chunk_size === video_size'
);

$tt_init_info  = [];
$tt_put_ranges = [];
$tt_15m_len    = 15 * 1024 * 1024;
$tt_15m_bytes  = str_repeat( 'B', $tt_15m_len );
$tt_15m_res    = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => $tt_15m_bytes, 'title' => '15MiB' ], $tt_res );
unset( $tt_15m_bytes );
$check(
	( $tt_15m_res['status'] ?? '' ) === 'published'
	&& ( $tt_init_info['video_size'] ?? 0 ) === $tt_15m_len
	&& ( $tt_init_info['total_chunk_count'] ?? 0 ) === 2
	&& ( $tt_init_info['chunk_size'] ?? 0 ) === LyricVideoPublisher::TIKTOK_CHUNK_BYTES
	&& $tt_put_ranges === [
		'bytes 0-' . ( LyricVideoPublisher::TIKTOK_CHUNK_BYTES - 1 ) . '/' . $tt_15m_len,
		'bytes ' . LyricVideoPublisher::TIKTOK_CHUNK_BYTES . '-' . ( $tt_15m_len - 1 ) . '/' . $tt_15m_len,
	],
	'TikTok exact 15 MiB video splits into 2 chunks (10 MiB + 5 MiB) without over-merging'
);

// TikTok FAILED status never reports published and scrubs token.
LyricVideoPublisher::$http = function ( $method, $url ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'post/publish/video/init/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'tt_fail_1', 'upload_url' => 'https://open-upload.tiktokapis.com/upload/fail' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/upload/fail' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'post/publish/status/fetch/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'status' => 'FAILED', 'fail_reason' => 'rejected tt_secret_tok_355' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_fail = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TTVID', 'title' => 'Fail' ], $tt_res );
$check(
	( $tt_fail['status'] ?? '' ) === 'failed'
	&& strpos( (string) ( $tt_fail['error'] ?? '' ), 'TikTok video processing failed' ) !== false
	&& strpos( json_encode( $tt_fail ), 'tt_secret_tok_355' ) === false,
	'TikTok FAILED status returns failed (never published) and scrubs access token'
);

// TikTok rejects non-https upload_url.
LyricVideoPublisher::$http = function ( $method, $url ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'post/publish/video/init/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'tt_bad', 'upload_url' => 'http://insecure.example/up' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_bad_url = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TTVID', 'title' => 'Bad URL' ], $tt_res );
$check( ( $tt_bad_url['status'] ?? '' ) === 'failed', 'TikTok rejects non-https upload_url' );

// ── 4b. TikTok URL prefix verification & automatic OAuth v2 token refresh (#437) ─
$tt_ver_get = LyricVideoPublisher::tiktok_verification_response( '/tiktokszd1SMiwZNtY1XF1sdnk3aZrbh5PzfiZ.txt', 'GET' );
$check(
	is_array( $tt_ver_get )
	&& ( $tt_ver_get['status'] ?? 0 ) === 200
	&& ( $tt_ver_get['headers']['Content-Type'] ?? '' ) === 'text/plain; charset=utf-8'
	&& ( $tt_ver_get['body'] ?? '' ) === 'tiktok-developers-site-verification=szd1SMiwZNtY1XF1sdnk3aZrbh5PzfiZ',
	'TikTok verification endpoint serves exact token with HTTP 200 and text/plain; charset=utf-8 on GET'
);
$tt_ver_qs = LyricVideoPublisher::tiktok_verification_response( '/tiktokszd1SMiwZNtY1XF1sdnk3aZrbh5PzfiZ.txt?v=1', 'HEAD' );
$check(
	is_array( $tt_ver_qs )
	&& ( $tt_ver_qs['status'] ?? 0 ) === 200
	&& ( $tt_ver_qs['body'] ?? 'x' ) === '',
	'TikTok verification endpoint supports HEAD with empty body and ignores query string'
);
$check(
	LyricVideoPublisher::tiktok_verification_response( '/tiktokszd1SMiwZNtY1XF1sdnk3aZrbh5PzfiZ.txt', 'POST' ) === null
	&& LyricVideoPublisher::tiktok_verification_response( '/other.txt', 'GET' ) === null,
	'TikTok verification endpoint ignores non-GET/HEAD methods and unrelated paths'
);

// TikTok refresh when TIKTOK_ACCESS_TOKEN is absent (refresh credentials only).
$tt_persisted = [];
LyricVideoPublisher::$persist_secret = function ( $name, $val ) use ( &$tt_persisted ) {
	$tt_persisted[ $name ] = $val;
	return true;
};
$tt_refresh_only = $make_resolver( [
	'TIKTOK_CLIENT_KEY'    => 'tt_ckey_437',
	'TIKTOK_CLIENT_SECRET' => 'tt_csec_secret_437',
	'TIKTOK_REFRESH_TOKEN' => 'tt_rtok_old_437',
] );
$check( LyricVideoPublisher::is_configured( 'tiktok', $tt_refresh_only ) === true, 'TikTok is_configured=true when only refresh triad is set' );

$tt_refresh_body = '';
$tt_init_auth    = '';
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$tt_refresh_body, &$tt_init_auth ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/oauth/token/' ) !== false ) {
		$tt_refresh_body = (string) ( $args['body'] ?? '' );
		return [
			200,
			json_encode( [
				'access_token'  => 'tt_fresh_access_437',
				'refresh_token' => 'tt_rtok_rotated_437',
				'token_type'    => 'Bearer',
				'expires_in'    => 86400,
			] ),
			[],
		];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/video/init/' ) !== false ) {
		$tt_init_auth = (string) ( $args['headers']['Authorization'] ?? '' );
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'tt_rf_1', 'upload_url' => 'https://open-upload.tiktokapis.com/upload/rf1' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/upload/rf1' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/status/fetch/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [ '7450000000000000437' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_rf_pub  = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TTVID', 'title' => 'Refresh Only' ], $tt_refresh_only );
$tt_rf_json = json_encode( $tt_rf_pub );
$check(
	( $tt_rf_pub['status'] ?? '' ) === 'published'
	&& ! empty( $tt_rf_pub['token_refreshed'] )
	&& $tt_init_auth === 'Bearer tt_fresh_access_437'
	&& strpos( $tt_refresh_body, 'grant_type=refresh_token' ) !== false
	&& strpos( $tt_refresh_body, 'client_key=tt_ckey_437' ) !== false
	&& strpos( $tt_refresh_body, 'client_secret=tt_csec_secret_437' ) !== false
	&& strpos( $tt_refresh_body, 'refresh_token=tt_rtok_old_437' ) !== false
	&& ( $tt_persisted['TIKTOK_ACCESS_TOKEN'] ?? '' ) === 'tt_fresh_access_437'
	&& ( $tt_persisted['TIKTOK_REFRESH_TOKEN'] ?? '' ) === 'tt_rtok_rotated_437'
	&& strpos( $tt_rf_json, 'tt_fresh_access_437' ) === false
	&& strpos( $tt_rf_json, 'tt_rtok_rotated_437' ) === false,
	'TikTok refreshes missing access token via OAuth v2, persists access + rotated refresh token, and never leaks tokens'
);

// TikTok automatic retry once on 401 / access_token_invalid with expired TIKTOK_ACCESS_TOKEN.
$tt_persisted    = [];
$tt_init_calls   = 0;
$tt_refresh_hits = 0;
$tt_seen_auths   = [];
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$tt_init_calls, &$tt_refresh_hits, &$tt_seen_auths ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/oauth/token/' ) !== false ) {
		$tt_refresh_hits++;
		return [
			200,
			json_encode( [
				'access_token'  => 'tt_retry_access_437',
				'refresh_token' => 'tt_rtok_old_437',
			] ),
			[],
		];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/video/init/' ) !== false ) {
		$tt_init_calls++;
		$tt_seen_auths[] = (string) ( $args['headers']['Authorization'] ?? '' );
		if ( $tt_init_calls === 1 ) {
			return [ 401, json_encode( [ 'error' => [ 'code' => 'access_token_invalid', 'message' => 'Access token expired' ] ] ), [] ];
		}
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'tt_retry_ok', 'upload_url' => 'https://open-upload.tiktokapis.com/upload/retry' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/upload/retry' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/status/fetch/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [ '7450000000000000438' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_expired_res = $make_resolver( [
	'TIKTOK_ACCESS_TOKEN'  => 'tt_expired_tok_437',
	'TIKTOK_CLIENT_KEY'    => 'tt_ckey_437',
	'TIKTOK_CLIENT_SECRET' => 'tt_csec_secret_437',
	'TIKTOK_REFRESH_TOKEN' => 'tt_rtok_old_437',
] );
$tt_retry_pub = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TTVID', 'title' => 'Retry' ], $tt_expired_res );
$check(
	( $tt_retry_pub['status'] ?? '' ) === 'published'
	&& ! empty( $tt_retry_pub['token_refreshed'] )
	&& $tt_refresh_hits === 1
	&& $tt_init_calls === 2
	&& $tt_seen_auths === [ 'Bearer tt_expired_tok_437', 'Bearer tt_retry_access_437' ]
	&& ( $tt_persisted['TIKTOK_ACCESS_TOKEN'] ?? '' ) === 'tt_retry_access_437'
	&& ! isset( $tt_persisted['TIKTOK_REFRESH_TOKEN'] ),
	'TikTok refreshes once on 401/access_token_invalid, retries init with fresh token, and skips unchanged refresh token write'
);

// TikTok refresh error scrubs client_secret and refresh_token.
LyricVideoPublisher::$http = function ( $method, $url ) {
	if ( strpos( $url, 'open.tiktokapis.com/v2/oauth/token/' ) !== false ) {
		return [ 400, json_encode( [ 'error' => 'invalid_grant', 'error_description' => 'Bad refresh tt_rtok_old_437 secret tt_csec_secret_437' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_rf_err  = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TTVID', 'title' => 'Refresh Fail' ], $tt_refresh_only );
$tt_rf_ejson = json_encode( $tt_rf_err );
$check(
	( $tt_rf_err['status'] ?? '' ) === 'failed'
	&& strpos( (string) ( $tt_rf_err['error'] ?? '' ), 'TikTok OAuth token refresh failed' ) !== false
	&& strpos( $tt_rf_ejson, 'tt_rtok_old_437' ) === false
	&& strpos( $tt_rf_ejson, 'tt_csec_secret_437' ) === false,
	'TikTok refresh failure returns clear error and scrubs client_secret and refresh_token'
);

// ── 5. SoundCloud track upload API adapter ───────────────────────────────────
$sc_nc = LyricVideoPublisher::publish( 'soundcloud', [ 'audio_bytes' => 'MP3DATA', 'title' => 'Song' ], $empty_res );
$check( ( $sc_nc['status'] ?? '' ) === 'not_connected' && ( $sc_nc['missing'] ?? [] ) === [ 'SOUNDCLOUD_ACCESS_TOKEN' ], 'SoundCloud returns not_connected when SOUNDCLOUD_ACCESS_TOKEN is missing' );

$sc_res         = $make_resolver( [ 'SOUNDCLOUD_ACCESS_TOKEN' => 'sc_secret_tok_355' ] );
$sc_http_called = 0;
LyricVideoPublisher::$http = function () use ( &$sc_http_called ) {
	$sc_http_called++;
	return [ 201, json_encode( [ 'id' => 999 ] ), [] ];
};
$sc_no_audio = LyricVideoPublisher::publish( 'soundcloud', [ 'video_bytes' => 'VIDONLY', 'title' => 'No Audio' ], $sc_res );
$check( ( $sc_no_audio['status'] ?? '' ) === 'failed' && $sc_http_called === 0, 'SoundCloud rejects missing audio_bytes without making HTTP calls' );

$sc_seen_body = '';
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$sc_seen_body ) {
	if ( strpos( $url, 'api.soundcloud.com/tracks' ) !== false ) {
		$sc_seen_body = (string) ( $args['body'] ?? '' );
		return [
			201,
			json_encode( [
				'id'            => 123456789,
				'permalink_url' => 'https://soundcloud.com/artaquest/war-breaker',
			] ),
			[],
		];
	}
	return [ 500, '{}', [] ];
};
$sc_ok = LyricVideoPublisher::publish( 'soundcloud', [
	'audio_bytes' => 'FAKE_MP3_BYTES',
	'audio_mime'  => 'audio/mpeg',
	'audio_name'  => 'war-breaker.mp3',
	'thumb_bytes' => str_repeat( 'A', 128 ),
	'thumb_mime'  => 'image/png',
	'title'       => 'War Breaker',
	'caption'     => 'Official ArtaQuest audio release',
	'privacy'     => 'public',
], $sc_res );
$check(
	( $sc_ok['status'] ?? '' ) === 'published'
	&& ( $sc_ok['id'] ?? '' ) === '123456789'
	&& ( $sc_ok['url'] ?? '' ) === 'https://soundcloud.com/artaquest/war-breaker'
	&& ! empty( $sc_ok['artwork_uploaded'] )
	&& strpos( $sc_seen_body, 'name="track[asset_data]"' ) !== false
	&& strpos( $sc_seen_body, 'name="track[artwork_data]"' ) !== false,
	'SoundCloud uploads audio + artwork multipart and returns permalink_url'
);

LyricVideoPublisher::$http = function () {
	return [ 401, json_encode( [ 'errors' => [ [ 'error_message' => 'Bad token sc_secret_tok_355' ] ] ] ), [] ];
};
$sc_err = LyricVideoPublisher::publish( 'soundcloud', [ 'audio_bytes' => 'MP3', 'title' => 'Err' ], $sc_res );
$check(
	( $sc_err['status'] ?? '' ) === 'failed'
	&& strpos( (string) ( $sc_err['error'] ?? '' ), 'SoundCloud track upload failed' ) !== false
	&& strpos( json_encode( $sc_err ), 'sc_secret_tok_355' ) === false,
	'SoundCloud error surfaces cleanly and scrubs access token'
);

// ── 6. LinkedIn organization-only Posts/Videos API adapter ───────────────────
$li_readonly = $make_resolver( [
	'LINKEDIN_ACCESS_TOKEN' => 'readonly_feed_li_tok',
	'LINKEDIN_ORG_URN'      => 'urn:li:organization:105555555',
] );
$check( LyricVideoPublisher::is_configured( 'linkedin', $li_readonly ) === false, 'LinkedIn never treats read-only LINKEDIN_ACCESS_TOKEN as publish credential' );
$li_nc = LyricVideoPublisher::publish( 'linkedin', [ 'title' => 'Post' ], $li_readonly );
$check( ( $li_nc['status'] ?? '' ) === 'not_connected' && ( $li_nc['missing'] ?? [] ) === [ 'LINKEDIN_PUBLISH_ACCESS_TOKEN' ], 'LinkedIn returns not_connected when LINKEDIN_PUBLISH_ACCESS_TOKEN is missing' );

// Personal URN MUST be rejected with zero HTTP calls.
$li_person_calls = 0;
LyricVideoPublisher::$http = function () use ( &$li_person_calls ) {
	$li_person_calls++;
	return [ 201, '{}', [ 'x-restli-id' => 'urn:li:share:999' ] ];
};
$li_person = $make_resolver( [
	'LINKEDIN_PUBLISH_ACCESS_TOKEN' => 'li_pub_secret_355',
	'LINKEDIN_ORG_URN'              => 'urn:li:person:artaceo123',
] );
$li_refused = LyricVideoPublisher::publish( 'linkedin', [ 'title' => 'Personal Forbidden', 'video_bytes' => 'VID' ], $li_person );
$check(
	( $li_refused['status'] ?? '' ) === 'failed'
	&& $li_person_calls === 0
	&& strpos( (string) ( $li_refused['error'] ?? '' ), 'organization URN' ) !== false,
	'LinkedIn strictly refuses urn:li:person:* personal profiles with zero HTTP calls'
);

// LinkedIn organization video upload + post.
$li_author_seen  = '';
$li_init_owner   = '';
$li_version_seen = '';
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$li_author_seen, &$li_init_owner, &$li_version_seen ) {
	if ( strpos( $url, 'api.linkedin.com/rest/videos?action=initializeUpload' ) !== false ) {
		$body            = json_decode( (string) ( $args['body'] ?? '' ), true );
		$li_init_owner   = (string) ( $body['initializeUploadRequest']['owner'] ?? '' );
		$li_version_seen = (string) ( $args['headers']['LinkedIn-Version'] ?? '' );
		return [
			200,
			json_encode( [
				'value' => [
					'video'              => 'urn:li:video:D4E05AQMock355',
					'uploadToken'        => 'li_up_tok_355',
					'uploadInstructions' => [
						[ 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/part0', 'firstByte' => 0, 'lastByte' => 511 ],
					],
				],
			] ),
			[],
		];
	}
	if ( strpos( $url, 'linkedin.com/dms-uploads/part0' ) !== false ) {
		return [ 200, '', [ 'ETag' => '"etag-part-0"' ] ];
	}
	if ( strpos( $url, 'api.linkedin.com/rest/videos?action=finalizeUpload' ) !== false ) {
		return [ 200, '{}', [] ];
	}
	if ( strpos( $url, 'api.linkedin.com/rest/videos/' ) !== false ) {
		return [ 200, json_encode( [ 'status' => 'AVAILABLE' ] ), [] ];
	}
	if ( strpos( $url, 'api.linkedin.com/rest/posts' ) !== false ) {
		$body           = json_decode( (string) ( $args['body'] ?? '' ), true );
		$li_author_seen = (string) ( $body['author'] ?? '' );
		return [ 201, '', [ 'x-restli-id' => 'urn:li:share:7280000000000000355' ] ];
	}
	return [ 500, '{}', [] ];
};
$li_org = $make_resolver( [
	'LINKEDIN_PUBLISH_ACCESS_TOKEN' => 'li_pub_secret_355',
	'LINKEDIN_ORG_URN'              => 'urn:li:organization:105555555',
] );
$li_vid_ok = LyricVideoPublisher::publish( 'linkedin', [
	'video_bytes' => str_repeat( 'L', 512 ),
	'title'       => 'ArtaQuest Release',
	'caption'     => 'Official ArtaQuest LinkedIn video post',
], $li_org );
$check(
	( $li_vid_ok['status'] ?? '' ) === 'published'
	&& ( $li_vid_ok['id'] ?? '' ) === 'urn:li:share:7280000000000000355'
	&& ( $li_vid_ok['url'] ?? '' ) === 'https://www.linkedin.com/feed/update/' . rawurlencode( 'urn:li:share:7280000000000000355' ) . '/'
	&& $li_init_owner === 'urn:li:organization:105555555'
	&& $li_author_seen === 'urn:li:organization:105555555'
	&& $li_version_seen === '202611',
	'LinkedIn publishes organization video via initializeUpload -> PUT -> finalizeUpload -> /rest/posts with current LinkedIn-Version'
);

// LinkedIn text/article post without video also succeeds.
$li_text_ok = LyricVideoPublisher::publish( 'linkedin', [
	'title'   => 'ArtaQuest Announcement',
	'caption' => 'New publication live on ArtaQuest',
	'url'     => 'https://artaquest.com/research',
], $li_org );
$check( ( $li_text_ok['status'] ?? '' ) === 'published' && ( $li_text_ok['id'] ?? '' ) === 'urn:li:share:7280000000000000355', 'LinkedIn publishes organization article/text post without video' );

// LinkedIn error scrubs publish access token.
LyricVideoPublisher::$http = function () {
	return [ 403, json_encode( [ 'message' => 'Denied li_pub_secret_355' ] ), [] ];
};
$li_err = LyricVideoPublisher::publish( 'linkedin', [ 'title' => 'Err' ], $li_org );
$check(
	( $li_err['status'] ?? '' ) === 'failed'
	&& strpos( (string) ( $li_err['error'] ?? '' ), 'LinkedIn post creation failed' ) !== false
	&& strpos( json_encode( $li_err ), 'li_pub_secret_355' ) === false,
	'LinkedIn error surfaces cleanly and scrubs publish token'
);

// ── 7. Author handle resolution, caption tagging across all 9 platforms ──────
$check(
	LyricVideoPublisher::resolve_author_handle( 'instagram', [
		'author_handles'   => [ 'instagram' => '@artaceo', 'bluesky' => 'artaceo.bsky.social' ],
		'author_aq_handle' => 'arash',
	] ) === 'artaceo',
	'Author handle resolver prefers platform-specific handle and strips leading @'
);
$check(
	LyricVideoPublisher::resolve_author_handle( 'bsky', [
		'author_handles'   => [ 'bluesky' => 'artaceo.bsky.social' ],
		'author_aq_handle' => 'artaceo',
	] ) === 'artaceo.bsky.social',
	'Author handle resolver maps bsky platform key to bluesky social link key'
);
$check(
	LyricVideoPublisher::resolve_author_handle( 'youtube', [
		'author_handles'   => [ 'youtube' => 'UC1234567890123456789012' ],
		'author_aq_handle' => 'artaceo',
	] ) === 'artaceo',
	'Author handle resolver skips raw YouTube UC... channel ID and falls back to ArtaQuest @handle'
);

LyricVideoPublisher::$author_resolver = static function ( $uid, $platform ) {
	if ( (int) $uid === 7 ) {
		if ( $platform === 'instagram' ) {
			return [ 'handle' => 'artaceo', 'aq_handle' => 'artaceo' ];
		}
		if ( $platform === 'bsky' ) {
			return [ 'handle' => 'artaceo.bsky.social', 'aq_handle' => 'artaceo' ];
		}
		return [ 'handle' => '', 'aq_handle' => 'artaceo' ];
	}
	return '';
};
$check(
	LyricVideoPublisher::resolve_author_handle( 'tiktok', [ 'creator_id' => 7 ] ) === 'artaceo'
	&& LyricVideoPublisher::resolve_author_handle( 'bsky', [ 'creator_id' => 7 ] ) === 'artaceo.bsky.social',
	'Author handle resolver uses $author_resolver per-platform handle and falls back to ArtaQuest handle'
);

// Deduplication & length-limit preservation on X (280) and Bluesky (300).
$check(
	LyricVideoPublisher::apply_author_tag( 'New release by @ArtaCEO tonight', '@artaceo', 280 ) === 'New release by @ArtaCEO tonight',
	'apply_author_tag does not double-tag when handle is already present (case-insensitive)'
);
$long_x = LyricVideoPublisher::apply_author_tag( str_repeat( 'A', 300 ), '@artaceo', 280 );
$check(
	strlen( $long_x ) === 280 && substr( $long_x, -8 ) === '@artaceo',
	'apply_author_tag preserves @artaceo at the end when caption exceeds X 280-char limit'
);

// Verify all 9 social platforms include the resolved author tag in their published payload.
$captured_texts = [];
$ig_init_payloads = [];
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$captured_texts, &$ig_init_payloads ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	$body_str = is_string( $args['body'] ?? null ) ? $args['body'] : '';
	// YouTube / Shorts
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_tok' ] ), [] ];
	}
	if ( strpos( $url, 'upload/youtube/v3/videos?uploadType=resumable' ) !== false ) {
		$j = json_decode( $body_str, true );
		$k = stripos( (string) ( $j['snippet']['title'] ?? '' ), '#shorts' ) !== false ? 'shorts' : 'youtube';
		$captured_texts[ $k ] = (string) ( $j['snippet']['description'] ?? '' );
		return [ 200, '{}', [ 'Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=TAG1' ] ];
	}
	if ( strpos( $url, 'upload_id=TAG1' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'YT_TAG_1' ] ), [] ];
	}
	// Instagram
	if ( strpos( $url, 'graph.facebook.com/v25.0/17841/media_publish' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'IG_MEDIA_1' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/17841/media' ) !== false ) {
		$j = json_decode( $body_str, true );
		$ig_init_payloads[] = $j;
		$captured_texts['instagram'] = (string) ( $j['caption'] ?? '' );
		return [ 200, json_encode( [ 'id' => 'IG_C1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/IG_C1' ] ), [] ];
	}
	if ( strpos( $url, 'rupload.facebook.com/ig-api-upload/IG_C1' ) !== false ) {
		return [ 200, json_encode( [ 'success' => true ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/IG_C1?fields=status_code' ) !== false ) {
		return [ 200, json_encode( [ 'status_code' => 'FINISHED' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/IG_MEDIA_1?fields=permalink' ) !== false ) {
		return [ 200, json_encode( [ 'permalink' => 'https://www.instagram.com/reel/AQ355/' ] ), [] ];
	}
	// Facebook
	if ( strpos( $url, 'graph-video.facebook.com/v25.0/9988/videos' ) !== false ) {
		$captured_texts['facebook'] = $body_str;
		return [ 200, json_encode( [ 'id' => 'FB_VID_1' ] ), [] ];
	}
	// X
	if ( strpos( $url, 'api.x.com/2/media/upload/initialize' ) !== false ) {
		return [ 202, json_encode( [ 'data' => [ 'id' => 'XM1' ] ] ), [] ];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload/XM1/append' ) !== false ) {
		return [ 204, '', [] ];
	}
	if ( strpos( $url, 'api.x.com/2/media/upload/XM1/finalize' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'id' => 'XM1' ] ] ), [] ];
	}
	if ( strpos( $url, 'api.x.com/2/tweets' ) !== false ) {
		$j = json_decode( $body_str, true );
		$captured_texts['x'] = (string) ( $j['text'] ?? '' );
		return [ 201, json_encode( [ 'data' => [ 'id' => 'TW1' ] ] ), [] ];
	}
	// Bluesky
	if ( strpos( $url, 'com.atproto.server.createSession' ) !== false ) {
		return [ 200, json_encode( [ 'accessJwt' => 'bsky_jwt', 'did' => 'did:plc:artaquest', 'handle' => 'artaquest.bsky.social' ] ), [] ];
	}
	if ( strpos( $url, 'com.atproto.server.getServiceAuth' ) !== false ) {
		return [ 200, json_encode( [ 'token' => 'bsky_svc' ] ), [] ];
	}
	if ( strpos( $url, 'app.bsky.video.uploadVideo' ) !== false ) {
		return [ 200, json_encode( [ 'jobStatus' => [ 'jobId' => 'j1', 'state' => 'JOB_STATE_COMPLETED', 'blob' => [ '$type' => 'blob' ] ] ] ), [] ];
	}
	if ( strpos( $url, 'com.atproto.repo.createRecord' ) !== false ) {
		$j = json_decode( $body_str, true );
		$captured_texts['bsky'] = (string) ( $j['record']['text'] ?? '' );
		return [ 200, json_encode( [ 'uri' => 'at://did:plc:artaquest/app.bsky.feed.post/rkey1' ] ), [] ];
	}
	// TikTok
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/video/init/' ) !== false ) {
		$j = json_decode( $body_str, true );
		$captured_texts['tiktok'] = (string) ( $j['post_info']['title'] ?? '' );
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'tp1', 'upload_url' => 'https://open-upload.tiktokapis.com/upload/tp1' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/upload/tp1' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'open.tiktokapis.com/v2/post/publish/status/fetch/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [ '74500001' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	// SoundCloud
	if ( strpos( $url, 'api.soundcloud.com/tracks' ) !== false ) {
		$captured_texts['soundcloud'] = $body_str;
		return [ 201, json_encode( [ 'id' => 888, 'permalink_url' => 'https://soundcloud.com/artaquest/tag-test' ] ), [] ];
	}
	// LinkedIn
	if ( strpos( $url, 'api.linkedin.com/rest/posts' ) !== false ) {
		$j = json_decode( $body_str, true );
		$captured_texts['linkedin'] = (string) ( $j['commentary'] ?? '' );
		return [ 201, '', [ 'x-restli-id' => 'urn:li:share:7280001' ] ];
	}
	// Threads container flow
	if ( strpos( $url, 'graph.threads.com/v1.0/th_user_1/threads_publish' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'TH_MEDIA_1' ] ), [] ];
	}
	if ( strpos( $url, 'graph.threads.com/v1.0/th_user_1/threads' ) !== false ) {
		$j = json_decode( $body_str, true );
		$captured_texts['threads'] = (string) ( $j['text'] ?? '' );
		return [ 200, json_encode( [ 'id' => 'TH_CONT_1' ] ), [] ];
	}
	if ( strpos( $url, 'graph.threads.com/v1.0/TH_CONT_1' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'TH_CONT_1', 'status' => 'FINISHED' ] ), [] ];
	}
	if ( strpos( $url, 'graph.threads.com/v1.0/TH_MEDIA_1' ) !== false ) {
		return [ 200, json_encode( [ 'permalink' => 'https://www.threads.net/@artaquest/post/TH1' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};

$all_secrets = $make_resolver( [
	'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'yt_cid',
	'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'yt_csec',
	'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'yt_rtok',
	'IG_PUBLISH_ACCESS_TOKEN'         => 'ig_tok',
	'IG_USER_ID'                      => '17841',
	'FB_PAGE_ID'                      => '9988',
	'FB_PAGE_ACCESS_TOKEN'            => 'fb_tok',
	'X_PUBLISH_ACCESS_TOKEN'          => 'x_tok',
	'BLUESKY_HANDLE'                  => 'artaquest.bsky.social',
	'BLUESKY_APP_PASSWORD'            => 'bsky_pw',
	'TIKTOK_ACCESS_TOKEN'             => 'tt_tok',
	'SOUNDCLOUD_ACCESS_TOKEN'         => 'sc_tok',
	'LINKEDIN_PUBLISH_ACCESS_TOKEN'   => 'li_tok',
	'LINKEDIN_ORG_URN'                => 'urn:li:organization:105555555',
	'THREADS_ACCESS_TOKEN'            => 'th_tok',
	'THREADS_USER_ID'                 => 'th_user_1',
] );

$base_media = [
	'video_bytes' => 'VID',
	'audio_bytes' => 'AUD',
	'title'       => 'Japanese Release',
	'caption'     => 'Official release on ArtaQuest',
	'creator_id'  => 7,
];
$all_9_tagged = true;
$ig_collab_res = null;
foreach ( [ 'youtube', 'shorts', 'instagram', 'facebook', 'x', 'bsky', 'tiktok', 'soundcloud', 'linkedin', 'threads' ] as $plat ) {
	$m = $plat === 'linkedin' ? [ 'title' => 'Japanese Release', 'caption' => 'Official release on ArtaQuest', 'creator_id' => 7 ] : $base_media;
	if ( $plat === 'threads' ) {
		$m['video_url'] = 'https://cdn.artaquest.com/releases/japanese.mp4';
	}
	$r = LyricVideoPublisher::publish( $plat, $m, $all_secrets );
	if ( $plat === 'instagram' ) {
		$ig_collab_res = $r;
	}
	$expected_tag = $plat === 'bsky' ? '@artaceo.bsky.social' : '@artaceo';
	if (
		( $r['status'] ?? '' ) !== 'published'
		|| ( $r['author_tag'] ?? '' ) !== $expected_tag
		|| strpos( (string) ( $captured_texts[ $plat ] ?? '' ), $expected_tag ) === false
	) {
		$all_9_tagged = false;
	}
}
$check( $all_9_tagged, 'All social adapters include the resolved author @handle tag in caption/description and return author_tag' );

// ── 8. Instagram Reels collaborator invite + graceful fallback + self-skip ───
$check(
	( $ig_collab_res['collaborator_status'] ?? '' ) === 'invited'
	&& ( $ig_collab_res['collaborator_invited'] ?? '' ) === '@artaceo'
	&& ( $ig_init_payloads[0]['collaborators'] ?? [] ) === [ 'artaceo' ],
	'Instagram Reels publish sends collaborators: ["artaceo"] alongside caption tag and reports collaborator_status=invited'
);

// Graceful fallback when Instagram rejects with generic HTTP 400 (e.g. code 100 "Invalid parameter" without "collab").
$ig_fallback_attempts = 0;
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$ig_fallback_attempts ) {
	if ( strpos( $url, 'graph.facebook.com/v25.0/17841/media_publish' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'IG_MEDIA_FB' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/17841/media' ) !== false ) {
		$ig_fallback_attempts++;
		$j = json_decode( (string) ( $args['body'] ?? '' ), true );
		if ( ! empty( $j['collaborators'] ) ) {
			return [ 400, json_encode( [ 'error' => [ 'code' => 100, 'message' => 'Invalid parameter' ] ] ), [] ];
		}
		return [ 200, json_encode( [ 'id' => 'IG_CFB', 'uri' => 'https://rupload.facebook.com/ig-api-upload/IG_CFB' ] ), [] ];
	}
	if ( strpos( $url, 'rupload.facebook.com/ig-api-upload/IG_CFB' ) !== false ) {
		return [ 200, json_encode( [ 'success' => true ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/IG_CFB?fields=status_code' ) !== false ) {
		return [ 200, json_encode( [ 'status_code' => 'FINISHED' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/IG_MEDIA_FB?fields=permalink' ) !== false ) {
		return [ 200, json_encode( [ 'permalink' => 'https://www.instagram.com/reel/AQFB/' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$ig_fb = LyricVideoPublisher::publish( 'instagram', $base_media, $all_secrets );
$check(
	( $ig_fb['status'] ?? '' ) === 'published'
	&& $ig_fallback_attempts === 2
	&& ( $ig_fb['author_tag'] ?? '' ) === '@artaceo'
	&& ( $ig_fb['collaborator_status'] ?? '' ) === 'failed'
	&& strpos( (string) ( $ig_fb['collaborator_error'] ?? '' ), 'Invalid parameter' ) !== false,
	'Instagram retries container init without collaborators on generic HTTP 400 and still publishes with @artaceo tag'
);

// Auth errors (401/403) MUST NOT retry without collaborators.
$ig_auth_attempts = 0;
LyricVideoPublisher::$http = function ( $method, $url ) use ( &$ig_auth_attempts ) {
	if ( strpos( $url, 'graph.facebook.com/v25.0/17841/media' ) !== false ) {
		$ig_auth_attempts++;
		return [ 401, json_encode( [ 'error' => [ 'message' => 'Invalid OAuth access token' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$ig_auth_fail = LyricVideoPublisher::publish( 'instagram', $base_media, $all_secrets );
$check(
	( $ig_auth_fail['status'] ?? '' ) === 'failed' && $ig_auth_attempts === 1,
	'Instagram does not retry without collaborators on HTTP 401 auth errors'
);

// Self-invite guard: @artaquest author skips collaborator invite on @artaquest page.
$ig_self_seen_collab = null;
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$ig_self_seen_collab ) {
	if ( strpos( $url, 'graph.facebook.com/v25.0/17841/media_publish' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'IG_SELF' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/17841/media' ) !== false ) {
		$j = json_decode( (string) ( $args['body'] ?? '' ), true );
		$ig_self_seen_collab = array_key_exists( 'collaborators', $j );
		return [ 200, json_encode( [ 'id' => 'IG_CS', 'uri' => 'https://rupload.facebook.com/ig-api-upload/IG_CS' ] ), [] ];
	}
	if ( strpos( $url, 'rupload.facebook.com/ig-api-upload/IG_CS' ) !== false ) {
		return [ 200, json_encode( [ 'success' => true ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/IG_CS?fields=status_code' ) !== false ) {
		return [ 200, json_encode( [ 'status_code' => 'FINISHED' ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/IG_SELF?fields=permalink' ) !== false ) {
		return [ 200, json_encode( [ 'permalink' => 'https://www.instagram.com/reel/AQSELF/' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$ig_self = LyricVideoPublisher::publish( 'instagram', [
	'video_bytes'   => 'VID',
	'title'         => 'Self Post',
	'author_handle' => 'artaquest',
], $all_secrets );
$check(
	( $ig_self['status'] ?? '' ) === 'published'
	&& $ig_self_seen_collab === false
	&& ( $ig_self['collaborator_status'] ?? '' ) === 'skipped',
	'Instagram skips collaborator invite when author handle is @artaquest itself'
);

LyricVideoPublisher::$author_resolver = null;

if ( $fails > 0 ) {
	echo "FAILED: $fails of $n checks\n";
	exit( 1 );
}
echo "OK: $n of $n checks passed\n";
exit( 0 );
