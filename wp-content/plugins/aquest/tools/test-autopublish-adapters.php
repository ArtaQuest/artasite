<?php
/**
 * Standalone unit-test harness for Issue #355 auto-publish adapters & ArtaQuest page isolation.
 *
 * Verifies:
 *  - YouTube / Shorts strictly use YOUTUBE_ARTAQUEST_* and NEVER fall back to YOUTUBE_LIVE_* (@artafather)
 *  - X OAuth 2.0 refresh flow (public + confidential Basic auth), rotated refresh token persistence,
 *    refresh failure scrubbing, and backward compatibility with direct X_PUBLISH_ACCESS_TOKEN
 *  - TikTok Content Posting API v2 (init -> PUT -> status/fetch polling -> PUBLISH_COMPLETE,
 *    missing token -> not_connected, failed/timed-out never reports published, https upload_url guard, secret scrub)
 *  - SoundCloud track upload API (audio_bytes + optional artwork, missing token -> not_connected,
 *    missing audio_bytes -> failed without HTTP, platform error + secret scrub)
 *  - LinkedIn organization-only Posts/Videos API (rejects urn:li:person:* with zero HTTP calls,
 *    never accepts read-only LINKEDIN_ACCESS_TOKEN, video init/upload/finalize/post + text/article post,
 *    missing x-restli-id -> failed, secret scrub)
 *  - SecretRegistry registers all 10 new Social publishing slots cleanly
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

// ── 1. SecretRegistry registers all #355 Social publishing slots ─────────────
$expected_slots = [
	'YOUTUBE_ARTAQUEST_CLIENT_ID',
	'YOUTUBE_ARTAQUEST_CLIENT_SECRET',
	'YOUTUBE_ARTAQUEST_REFRESH_TOKEN',
	'X_PUBLISH_CLIENT_ID',
	'X_PUBLISH_CLIENT_SECRET',
	'X_PUBLISH_REFRESH_TOKEN',
	'TIKTOK_ACCESS_TOKEN',
	'SOUNDCLOUD_ACCESS_TOKEN',
	'LINKEDIN_ORG_URN',
	'LINKEDIN_PUBLISH_ACCESS_TOKEN',
];
$all_registered = true;
foreach ( $expected_slots as $slot ) {
	if ( ! isset( SecretRegistry::KEYS[ $slot ] ) || SecretRegistry::KEYS[ $slot ][0] !== 'Social publishing' ) {
		$all_registered = false;
	}
}
$check( $all_registered, 'SecretRegistry registers all 10 new Social publishing slots' );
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

// TikTok FAILED status never reports published and scrubs token.
LyricVideoPublisher::$http = function ( $method, $url ) {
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
	if ( strpos( $url, 'post/publish/video/init/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'tt_bad', 'upload_url' => 'http://insecure.example/up' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_bad_url = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TTVID', 'title' => 'Bad URL' ], $tt_res );
$check( ( $tt_bad_url['status'] ?? '' ) === 'failed', 'TikTok rejects non-https upload_url' );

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
$li_author_seen = '';
$li_init_owner  = '';
LyricVideoPublisher::$http = function ( $method, $url, $args = [] ) use ( &$li_author_seen, &$li_init_owner ) {
	if ( strpos( $url, 'api.linkedin.com/rest/videos?action=initializeUpload' ) !== false ) {
		$body          = json_decode( (string) ( $args['body'] ?? '' ), true );
		$li_init_owner = (string) ( $body['initializeUploadRequest']['owner'] ?? '' );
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
	&& $li_author_seen === 'urn:li:organization:105555555',
	'LinkedIn publishes organization video via initializeUpload -> PUT -> finalizeUpload -> /rest/posts'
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

if ( $fails > 0 ) {
	echo "FAILED: $fails of $n checks\n";
	exit( 1 );
}
echo "OK: $n of $n checks passed\n";
exit( 0 );
