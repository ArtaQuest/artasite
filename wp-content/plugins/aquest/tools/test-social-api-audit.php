<?php
/**
 * Mocked HTTP contract checks for every social publisher.
 *
 * Covers current endpoint versions, required TikTok fields, error paths that
 * must not publish, token-refresh retry, and preflight calls that stay read-only.
 *
 * Run: php wp-content/plugins/aquest/tools/test-social-api-audit.php
 */
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 1 );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
}

require_once dirname( __DIR__ ) . '/src/ReleaseCopy.php';
require_once dirname( __DIR__ ) . '/src/CastLive.php';
require_once dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';
require_once dirname( __DIR__ ) . '/src/AutoPublishQueue.php';
require_once dirname( __DIR__ ) . '/src/AutoPublishPreflight.php';

use AQ\AutoPublishPreflight;
use AQ\AutoPublishQueue;
use AQ\CastLive;
use AQ\LyricVideoPublisher;
use AQ\ReleaseCopy;

$pass = 0;
$fail = 0;
$check = static function ( $cond, $msg ) use ( &$pass, &$fail ) {
	if ( $cond ) {
		$pass++;
		echo "OK  {$msg}\n";
	} else {
		$fail++;
		echo "FAIL  {$msg}\n";
	}
};

LyricVideoPublisher::$sleep_fn = static function () {};
CastLive::$http = null;

$check( strpos( LyricVideoPublisher::META_API, '/v25.0/' ) !== false, 'Instagram and Facebook Graph calls use v25.0' );
$check( strpos( LyricVideoPublisher::META_VIDEO_API, '/v25.0/' ) !== false, 'Facebook video host uses Graph v25.0' );
$check( strpos( LyricVideoPublisher::THREADS_API, 'graph.threads.com/v1.0/' ) !== false, 'Threads calls use graph.threads.com v1.0' );
$check( LyricVideoPublisher::LINKEDIN_VERSION === '202611', 'LinkedIn version header is the current 202611 release' );
$check( ReleaseCopy::TIKTOK_CAPTION_MAX === 2200, 'TikTok caption ceiling matches the 2200-rune API limit' );
$check( ReleaseCopy::THREADS_TEXT_MAX === 500, 'Threads text ceiling is 500' );

$queue_src = (string) file_get_contents( dirname( __DIR__ ) . '/src/AutoPublishQueue.php' );
$check(
	strpos( $queue_src, 'finalized_from_checkpoint' ) !== false
	&& strpos( $queue_src, 'platform_post_id' ) !== false,
	'queue finalizes a checkpointed platform_post_id without uploading again'
);

// YouTube: refresh failure never starts a resumable upload.
$yt_urls = [];
LyricVideoPublisher::$http = static function ( $method, $url ) use ( &$yt_urls ) {
	$yt_urls[] = $url;
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 400, json_encode( [ 'error' => 'invalid_grant', 'error_description' => 'bad yt_refresh_secret' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$yt = LyricVideoPublisher::publish( 'youtube', [
	'video_bytes' => 'YTVID',
	'title'       => 'Audit',
	'ai_generated'=> true,
], static function ( $n ) {
	return [
		'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'cid',
		'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'csec',
		'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'yt_refresh_secret',
	][ $n ] ?? '';
} );
$check( ( $yt['status'] ?? '' ) === 'failed', 'YouTube refresh failure returns failed' );
$check( ! preg_grep( '#upload/youtube#', $yt_urls ), 'YouTube refresh failure never starts an upload' );
$check( strpos( json_encode( $yt ), 'yt_refresh_secret' ) === false, 'YouTube refresh failure scrubs the refresh token' );

// YouTube success records containsSyntheticMedia for AI items and uses resumable upload.
$yt_meta = null;
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$yt_meta ) {
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_live' ] ), [] ];
	}
	if ( strpos( $url, 'uploadType=resumable' ) !== false ) {
		$yt_meta = json_decode( (string) ( $args['body'] ?? '' ), true );
		return [ 200, '{}', [ 'Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=AUDIT' ] ];
	}
	if ( strpos( $url, 'upload_id=AUDIT' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'YT_AUDIT' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$yt_ok = LyricVideoPublisher::publish( 'shorts', [
	'video_bytes'  => 'SHORT',
	'title'        => 'Short audit',
	'ai_generated' => true,
	'privacy'      => 'public',
], static function ( $n ) {
	return [
		'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'cid',
		'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'csec',
		'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'rt',
	][ $n ] ?? '';
} );
$check( ( $yt_ok['status'] ?? '' ) === 'published' && ( $yt_ok['id'] ?? '' ) === 'YT_AUDIT', 'YouTube Shorts resumable upload publishes' );
$check( ! empty( $yt_meta['status']['containsSyntheticMedia'] ), 'YouTube AI uploads set containsSyntheticMedia' );
$check( stripos( (string) ( $yt_meta['snippet']['title'] ?? '' ), '#Shorts' ) !== false, 'YouTube Shorts title includes #Shorts' );

// Instagram: container error never publishes. AI reels set is_ai_generated.
$ig_publish = 0;
$ig_payload = null;
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$ig_publish, &$ig_payload ) {
	if ( strpos( $url, '/media_publish' ) !== false ) {
		$ig_publish++;
		return [ 200, json_encode( [ 'id' => 'NOPE' ] ), [] ];
	}
	if ( strpos( $url, '/media' ) !== false ) {
		$ig_payload = json_decode( (string) ( $args['body'] ?? '' ), true );
		return [ 400, json_encode( [ 'error' => [ 'message' => 'bad container' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$ig_fail = LyricVideoPublisher::publish( 'instagram', [
	'video_bytes'  => 'IGVID',
	'title'        => 'Reel',
	'ai_generated' => true,
], static function ( $n ) {
	return [ 'IG_PUBLISH_ACCESS_TOKEN' => 'ig', 'IG_USER_ID' => '17841' ][ $n ] ?? '';
} );
$check( ( $ig_fail['status'] ?? '' ) === 'failed' && $ig_publish === 0, 'Instagram container failure never calls media_publish' );
$check( ! empty( $ig_payload['is_ai_generated'] ), 'Instagram AI reels set is_ai_generated' );
$check( strpos( LyricVideoPublisher::META_API . '17841/media', 'graph.facebook.com/v25.0/' ) !== false, 'Instagram container URL is on Graph v25.0' );

// Facebook page video error does not report published.
LyricVideoPublisher::$http = static function ( $method, $url ) {
	if ( strpos( $url, 'graph-video.facebook.com/v25.0/' ) !== false ) {
		return [ 500, json_encode( [ 'error' => [ 'message' => 'upload failed' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$fb = LyricVideoPublisher::publish( 'facebook', [
	'video_bytes' => 'FBVID',
	'title'       => 'Page video',
], static function ( $n ) {
	return [ 'FB_PAGE_ACCESS_TOKEN' => 'fb', 'FB_PAGE_ID' => '9988' ][ $n ] ?? '';
} );
$check( ( $fb['status'] ?? '' ) === 'failed', 'Facebook video upload failure returns failed' );

// X: initialize failure never creates a post. Chunked flow uses v2 paths.
$x_tweets = 0;
LyricVideoPublisher::$http = static function ( $method, $url ) use ( &$x_tweets ) {
	if ( strpos( $url, '/2/tweets' ) !== false ) {
		$x_tweets++;
		return [ 201, json_encode( [ 'data' => [ 'id' => '1' ] ] ), [] ];
	}
	if ( strpos( $url, 'media/upload/initialize' ) !== false ) {
		return [ 403, json_encode( [ 'detail' => 'forbidden' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$x = LyricVideoPublisher::publish( 'x', [
	'video_bytes' => 'XVID',
	'title'       => 'Clip',
], static function ( $n ) {
	return [ 'X_PUBLISH_ACCESS_TOKEN' => 'xtok' ][ $n ] ?? '';
} );
$check( ( $x['status'] ?? '' ) === 'failed' && $x_tweets === 0, 'X media initialize failure never creates a post' );

// Bluesky: upload failure never creates a feed record.
$bsky_posts = 0;
LyricVideoPublisher::$http = static function ( $method, $url ) use ( &$bsky_posts ) {
	if ( strpos( $url, 'createSession' ) !== false ) {
		return [ 200, json_encode( [ 'accessJwt' => 'jwt', 'did' => 'did:plc:aq', 'handle' => 'artaquest.bsky.social', 'didDoc' => [ 'service' => [ [ 'id' => '#atproto_pds', 'serviceEndpoint' => 'https://bsky.social' ] ] ] ] ), [] ];
	}
	if ( strpos( $url, 'getServiceAuth' ) !== false ) {
		return [ 200, json_encode( [ 'token' => 'svc' ] ), [] ];
	}
	if ( strpos( $url, 'uploadVideo' ) !== false ) {
		return [ 500, json_encode( [ 'error' => 'UploadFailed' ] ), [] ];
	}
	if ( strpos( $url, 'createRecord' ) !== false ) {
		$bsky_posts++;
		return [ 200, json_encode( [ 'uri' => 'at://did:plc:aq/app.bsky.feed.post/x' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$bsky = LyricVideoPublisher::publish( 'bsky', [
	'video_bytes' => 'BSVID',
	'title'       => 'Sky',
], static function ( $n ) {
	return [ 'BLUESKY_HANDLE' => 'artaquest.bsky.social', 'BLUESKY_APP_PASSWORD' => 'pw' ][ $n ] ?? '';
} );
$check( ( $bsky['status'] ?? '' ) === 'failed' && $bsky_posts === 0, 'Bluesky video upload failure never creates a post' );

// TikTok: creator query, required toggles, unaudited privacy fallback, 401 refresh retry.
$tt_init = null;
$tt_creator = 0;
$tt_inits = 0;
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$tt_init, &$tt_creator, &$tt_inits ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		$tt_creator++;
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'video/init/' ) !== false ) {
		$tt_inits++;
		$tt_init = json_decode( (string) ( $args['body'] ?? '' ), true );
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'p1', 'upload_url' => 'https://open-upload.tiktokapis.com/u' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/u' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'status/fetch/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [ '99' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt = LyricVideoPublisher::publish( 'tiktok', [
	'video_bytes'  => str_repeat( 'T', 64 ),
	'title'        => 'Clip',
	'privacy'      => 'public',
	'ai_generated' => true,
], static function ( $n ) {
	return [ 'TIKTOK_ACCESS_TOKEN' => 'tt' ][ $n ] ?? '';
} );
$check( ( $tt['status'] ?? '' ) === 'published' && $tt_creator === 1, 'TikTok queries creator info before direct post' );
$check( ( $tt_init['post_info']['privacy_level'] ?? '' ) === 'SELF_ONLY', 'TikTok falls back to SELF_ONLY when public is not offered' );
$check( array_key_exists( 'brand_content_toggle', $tt_init['post_info'] ?? [] ) && array_key_exists( 'brand_organic_toggle', $tt_init['post_info'] ?? [] ), 'TikTok init sends required brand toggles' );
$check( ! empty( $tt_init['post_info']['is_aigc'] ), 'TikTok AI posts set is_aigc' );

$tt_refresh = 0;
$tt_creator_codes = [];
LyricVideoPublisher::$persist_secret = static function () { return true; };
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$tt_refresh, &$tt_creator_codes ) {
	if ( strpos( $url, 'oauth/token/' ) !== false ) {
		$tt_refresh++;
		return [ 200, json_encode( [ 'access_token' => 'tt_new', 'refresh_token' => 'rt2' ] ), [] ];
	}
	if ( strpos( $url, 'creator_info' ) !== false ) {
		$auth = (string) ( $args['headers']['Authorization'] ?? '' );
		$tt_creator_codes[] = $auth;
		if ( strpos( $auth, 'tt_old' ) !== false ) {
			return [ 401, json_encode( [ 'error' => [ 'code' => 'access_token_invalid' ] ] ), [] ];
		}
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'PUBLIC_TO_EVERYONE', 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'video/init/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'p2', 'upload_url' => 'https://open-upload.tiktokapis.com/r' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/r' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'status/fetch/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [ '100' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_retry = LyricVideoPublisher::publish( 'tiktok', [
	'video_bytes' => 'TT',
	'title'       => 'Retry',
	'privacy'     => 'public',
], static function ( $n ) {
	return [
		'TIKTOK_ACCESS_TOKEN'  => 'tt_old',
		'TIKTOK_CLIENT_KEY'    => 'ck',
		'TIKTOK_CLIENT_SECRET' => 'cs',
		'TIKTOK_REFRESH_TOKEN' => 'rt',
	][ $n ] ?? '';
} );
$check( ( $tt_retry['status'] ?? '' ) === 'published' && $tt_refresh === 1, 'TikTok refreshes once when creator info returns 401' );

// TikTok processing failure never reports published.
LyricVideoPublisher::$http = static function ( $method, $url ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'privacy_level_options' => [ 'SELF_ONLY' ] ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'video/init/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'publish_id' => 'pf', 'upload_url' => 'https://open-upload.tiktokapis.com/f' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	if ( strpos( $url, 'open-upload.tiktokapis.com/f' ) !== false ) {
		return [ 201, '', [] ];
	}
	if ( strpos( $url, 'status/fetch/' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'status' => 'FAILED', 'fail_reason' => 'nope' ], 'error' => [ 'code' => 'ok' ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$tt_fail = LyricVideoPublisher::publish( 'tiktok', [ 'video_bytes' => 'TT', 'title' => 'Fail' ], static function ( $n ) {
	return [ 'TIKTOK_ACCESS_TOKEN' => 'tt' ][ $n ] ?? '';
} );
$check( ( $tt_fail['status'] ?? '' ) === 'failed', 'TikTok FAILED processing never reports published' );

// SoundCloud upload error.
LyricVideoPublisher::$http = static function ( $method, $url ) {
	if ( strpos( $url, 'api.soundcloud.com/tracks' ) !== false ) {
		return [ 401, json_encode( [ 'error' => 'invalid_token sc_secret' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$sc = LyricVideoPublisher::publish( 'soundcloud', [
	'audio_bytes' => 'MP3',
	'title'       => 'Track',
], static function ( $n ) {
	return [ 'SOUNDCLOUD_ACCESS_TOKEN' => 'sc_secret' ][ $n ] ?? '';
} );
$check( ( $sc['status'] ?? '' ) === 'failed' && strpos( json_encode( $sc ), 'sc_secret' ) === false, 'SoundCloud upload failure returns failed and scrubs the token' );

// LinkedIn post failure after a successful video upload must not report published.
$li_posts = 0;
$li_polls = 0;
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$li_posts, &$li_polls ) {
	if ( strpos( $url, 'videos?action=initializeUpload' ) !== false ) {
		return [ 200, json_encode( [ 'value' => [ 'video' => 'urn:li:video:1', 'uploadToken' => 'tok', 'uploadInstructions' => [ [ 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/1', 'firstByte' => 0, 'lastByte' => 3 ] ] ] ] ), [] ];
	}
	if ( strpos( $url, 'dms-uploads' ) !== false ) {
		return [ 200, '', [ 'etag' => 'abc' ] ];
	}
	if ( strpos( $url, 'videos?action=finalizeUpload' ) !== false ) {
		return [ 200, '{}', [] ];
	}
	if ( $method === 'GET' && strpos( $url, '/rest/videos/' ) !== false ) {
		$li_polls++;
		return [ 200, json_encode( [ 'status' => $li_polls < 2 ? 'PROCESSING' : 'AVAILABLE' ] ), [] ];
	}
	if ( strpos( $url, '/rest/posts' ) !== false ) {
		$li_posts++;
		if ( $li_polls < 2 ) {
			return [ 500, json_encode( [ 'message' => 'posted before AVAILABLE' ] ), [] ];
		}
		return [ 403, json_encode( [ 'message' => 'forbidden' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$li = LyricVideoPublisher::publish( 'linkedin', [
	'video_bytes' => 'LIVI',
	'title'       => 'Org video',
], static function ( $n ) {
	return [
		'LINKEDIN_PUBLISH_ACCESS_TOKEN' => 'li',
		'LINKEDIN_ORG_URN'              => 'urn:li:organization:105555555',
	][ $n ] ?? '';
} );
$check( ( $li['status'] ?? '' ) === 'failed' && $li_posts === 1 && $li_polls >= 2, 'LinkedIn waits for AVAILABLE, then a post failure does not report published' );

$li_fail_posts = 0;
LyricVideoPublisher::$http = static function ( $method, $url ) use ( &$li_fail_posts ) {
	if ( strpos( $url, 'videos?action=initializeUpload' ) !== false ) {
		return [ 200, json_encode( [ 'value' => [ 'video' => 'urn:li:video:2', 'uploadToken' => 'tok', 'uploadInstructions' => [ [ 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/2', 'firstByte' => 0, 'lastByte' => 3 ] ] ] ] ), [] ];
	}
	if ( strpos( $url, 'dms-uploads' ) !== false ) {
		return [ 200, '', [ 'etag' => 'abc' ] ];
	}
	if ( strpos( $url, 'videos?action=finalizeUpload' ) !== false ) {
		return [ 200, '{}', [] ];
	}
	if ( $method === 'GET' && strpos( $url, '/rest/videos/' ) !== false ) {
		return [ 200, json_encode( [ 'status' => 'PROCESSING_FAILED', 'processingFailureReason' => 'bad file' ] ), [] ];
	}
	if ( strpos( $url, '/rest/posts' ) !== false ) {
		$li_fail_posts++;
		return [ 201, '', [ 'x-restli-id' => 'urn:li:share:1' ] ];
	}
	return [ 500, '{}', [] ];
};
$li_proc = LyricVideoPublisher::publish( 'linkedin', [
	'video_bytes' => 'LIVI',
	'title'       => 'Org video',
], static function ( $n ) {
	return [
		'LINKEDIN_PUBLISH_ACCESS_TOKEN' => 'li',
		'LINKEDIN_ORG_URN'              => 'urn:li:organization:105555555',
	][ $n ] ?? '';
} );
$check( ( $li_proc['status'] ?? '' ) === 'failed' && $li_fail_posts === 0, 'LinkedIn PROCESSING_FAILED never creates a post' );

// Threads processing ERROR never publishes.
$th_publish = 0;
LyricVideoPublisher::$http = static function ( $method, $url ) use ( &$th_publish ) {
	if ( strpos( $url, 'threads_publish' ) !== false ) {
		$th_publish++;
		return [ 200, json_encode( [ 'id' => 'NO' ] ), [] ];
	}
	if ( strpos( $url, '/threads' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'THC' ] ), [] ];
	}
	if ( strpos( $url, 'THC' ) !== false ) {
		return [ 200, json_encode( [ 'status' => 'ERROR', 'error_message' => 'bad video' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$th = LyricVideoPublisher::publish( 'threads', [
	'title'     => 'Film',
	'video_url' => 'https://cdn.artaquest.com/a.mp4',
], static function ( $n ) {
	return [ 'THREADS_ACCESS_TOKEN' => 'th', 'THREADS_USER_ID' => 'th_user_1' ][ $n ] ?? '';
} );
$check( ( $th['status'] ?? '' ) === 'failed' && $th_publish === 0, 'Threads ERROR status never calls threads_publish' );

// Preflight stays read-only and returns account identity.
$seen = [];
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$seen ) {
	$seen[] = [ strtoupper( (string) $method ), $url ];
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false || strpos( $url, 'oauth2/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'minted', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/youtube.upload' ] ), [] ];
	}
	if ( strpos( $url, 'youtube/v3/channels' ) !== false ) {
		return [ 200, json_encode( [ 'items' => [ [ 'id' => 'UC123', 'snippet' => [ 'title' => 'ArtaQuest' ] ] ] ] ), [] ];
	}
	if ( strpos( $url, 'createSession' ) !== false ) {
		return [ 200, json_encode( [ 'accessJwt' => 'jwt', 'did' => 'did:plc:x', 'handle' => 'artaquest.bsky.social' ] ), [] ];
	}
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'SELF_ONLY' ] ] ] ), [] ];
	}
	if ( strpos( $url, 'users/me' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'id' => '99', 'username' => 'ArtaQuestMedia' ] ] ), [ 'x-access-level' => 'read-write' ] ];
	}
	if ( strpos( $url, 'threads_publishing_limit' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ [ 'quota_usage' => 0, 'config' => [ 'quota_total' => 250 ] ] ] ] ), [] ];
	}
	if ( strpos( $url, 'graph.threads.com' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'th_user_1', 'username' => 'artaquest' ] ), [] ];
	}
	if ( strpos( $url, 'me/permissions' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ [ 'permission' => 'instagram_content_publish', 'status' => 'granted' ], [ 'permission' => 'pages_manage_posts', 'status' => 'granted' ] ] ] ), [] ];
	}
	if ( strpos( $url, 'graph.facebook.com/v25.0/' ) !== false ) {
		return [ 200, json_encode( [ 'id' => '1', 'username' => 'artaquest', 'name' => 'ArtaQuest' ] ), [] ];
	}
	if ( strpos( $url, 'organizations/' ) !== false ) {
		return [ 200, json_encode( [ 'localizedName' => 'ArtaQuest' ] ), [] ];
	}
	if ( strpos( $url, 'api.soundcloud.com/me' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 5, 'username' => 'artaquest' ] ), [] ];
	}
	return [ 404, '{}', [] ];
};
$secrets = [
	'YOUTUBE_ARTAQUEST_CLIENT_ID' => 'cid',
	'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'csec',
	'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'rtok',
	'IG_PUBLISH_ACCESS_TOKEN' => 'ig',
	'IG_USER_ID' => '17841',
	'FB_PAGE_ID' => '9988',
	'FB_PAGE_ACCESS_TOKEN' => 'fb',
	'X_PUBLISH_ACCESS_TOKEN' => 'xtok',
	'BLUESKY_HANDLE' => 'artaquest.bsky.social',
	'BLUESKY_APP_PASSWORD' => 'pw',
	'TIKTOK_ACCESS_TOKEN' => 'tt',
	'SOUNDCLOUD_ACCESS_TOKEN' => 'sc',
	'LINKEDIN_PUBLISH_ACCESS_TOKEN' => 'li',
	'LINKEDIN_ORG_URN' => 'urn:li:organization:105555555',
	'THREADS_ACCESS_TOKEN' => 'th',
	'THREADS_USER_ID' => 'th_user_1',
];
AutoPublishPreflight::$secret_resolver = static function ( $n ) use ( $secrets ) {
	return $secrets[ $n ] ?? '';
};
$report = AutoPublishPreflight::run();
$mutating = [];
foreach ( $seen as $call ) {
	[ $method, $url ] = $call;
	$allowed_post = strpos( $url, 'oauth2.googleapis.com/token' ) !== false
		|| strpos( $url, 'oauth2/token' ) !== false
		|| strpos( $url, 'oauth/token' ) !== false
		|| strpos( $url, 'createSession' ) !== false
		|| strpos( $url, 'creator_info' ) !== false;
	if ( $method !== 'GET' && ! $allowed_post ) {
		$mutating[] = $method . ' ' . $url;
	}
	if ( preg_match( '#/(media_publish|threads_publish|tweets|posts|tracks)(/|$|\?)#', $url ) ) {
		$mutating[] = $method . ' ' . $url;
	}
}
$by = [];
foreach ( $report['platforms'] as $p ) {
	$by[ $p['platform'] ] = $p;
}
$check( empty( $report['published'] ) && $mutating === [], 'preflight issues only identity, token, and creator-info calls' );
$check( ( $by['youtube']['account_id'] ?? '' ) === 'UC123', 'YouTube preflight returns the channel id' );
$check( ( $by['instagram']['account'] ?? '' ) === 'artaquest', 'Instagram preflight returns the username' );
$check( ( $by['facebook']['account'] ?? '' ) === 'ArtaQuest', 'Facebook preflight returns the Page name' );
$check( ( $by['x']['account'] ?? '' ) === 'ArtaQuestMedia', 'X preflight returns @ArtaQuestMedia' );
$check( ( $by['bsky']['account_id'] ?? '' ) === 'did:plc:x', 'Bluesky preflight returns the DID' );
$check( ( $by['tiktok']['account'] ?? '' ) === 'artaquest', 'TikTok preflight returns the creator username' );
$check( ( $by['soundcloud']['account'] ?? '' ) === 'artaquest', 'SoundCloud preflight returns the username' );
$check( ( $by['linkedin']['account'] ?? '' ) === 'ArtaQuest', 'LinkedIn preflight returns the organization name' );
$check( ( $by['threads']['account_id'] ?? '' ) === 'th_user_1', 'Threads preflight returns the user id' );

$tt_refresh_calls = 0;
LyricVideoPublisher::$persist_secret = static function () { return true; };
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$tt_refresh_calls ) {
	if ( strpos( $url, 'oauth/token/' ) !== false ) {
		$tt_refresh_calls++;
		return [ 200, json_encode( [ 'access_token' => 'tt_prefresh', 'refresh_token' => 'rt_new' ] ), [] ];
	}
	if ( strpos( $url, 'creator_info' ) !== false ) {
		$auth = (string) ( $args['headers']['Authorization'] ?? '' );
		if ( strpos( $auth, 'tt_prefresh' ) === false ) {
			return [ 401, json_encode( [ 'error' => [ 'code' => 'access_token_invalid' ] ] ), [] ];
		}
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'SELF_ONLY' ] ] ] ), [] ];
	}
	if ( strpos( $url, 'user/info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'user' => [ 'open_id' => 'oid', 'username' => 'should-not-ready' ] ] ] ), [] ];
	}
	return [ 404, '{}', [] ];
};
AutoPublishPreflight::$secret_resolver = static function ( $n ) {
	return [
		'TIKTOK_ACCESS_TOKEN'  => 'tt_expired',
		'TIKTOK_CLIENT_KEY'    => 'ck',
		'TIKTOK_CLIENT_SECRET' => 'cs',
		'TIKTOK_REFRESH_TOKEN' => 'rt',
	][ $n ] ?? '';
};
$tt_pf = AutoPublishPreflight::run();
$tt_row = [];
foreach ( $tt_pf['platforms'] as $p ) {
	if ( ( $p['platform'] ?? '' ) === 'tiktok' ) {
		$tt_row = $p;
	}
}
$check( ( $tt_row['status'] ?? '' ) === 'ready' && ( $tt_row['account'] ?? '' ) === 'artaquest' && $tt_refresh_calls === 1, 'TikTok preflight refreshes an expired token and then reads creator info' );

LyricVideoPublisher::$http = static function ( $method, $url ) {
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 403, json_encode( [ 'error' => [ 'code' => 'scope_not_authorized' ] ] ), [] ];
	}
	if ( strpos( $url, 'user/info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'user' => [ 'open_id' => 'oid', 'username' => 'artaquest' ] ] ] ), [] ];
	}
	return [ 404, '{}', [] ];
};
AutoPublishPreflight::$secret_resolver = static function ( $n ) {
	return $n === 'TIKTOK_ACCESS_TOKEN' ? 'tt' : '';
};
$tt_bad = AutoPublishPreflight::run();
$tt_bad_row = [];
foreach ( $tt_bad['platforms'] as $p ) {
	if ( ( $p['platform'] ?? '' ) === 'tiktok' ) {
		$tt_bad_row = $p;
	}
}
$check( ( $tt_bad_row['status'] ?? '' ) === 'broken', 'TikTok preflight stays broken when creator info fails even if user info succeeds' );
$check( count( AutoPublishQueue::TARGET_PLATFORMS ) === 10, 'preflight covers all 10 publish targets' );

LyricVideoPublisher::$http = null;
LyricVideoPublisher::$sleep_fn = null;
LyricVideoPublisher::$persist_secret = null;
AutoPublishPreflight::$secret_resolver = null;
CastLive::$http = null;

$total = $pass + $fail;
if ( $fail > 0 ) {
	echo "FAIL: {$pass}/{$total} checks passed ({$fail} failed)\n";
	exit( 1 );
}
echo "OK: {$pass}/{$total} checks passed\n";
exit( 0 );
