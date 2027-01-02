<?php
/**
 * Preflight, Threads publisher, caption builder, and public-content outbox checks.
 *
 * Run: php wp-content/plugins/aquest/tools/test-autopublish-preflight.php
 */
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 1 );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
}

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

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap ) { return ! empty( $GLOBALS['aq_pf_admin'] ); }
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
	}
}

require_once dirname( __DIR__ ) . '/src/SecretRegistry.php';
require_once dirname( __DIR__ ) . '/src/ReleaseCopy.php';
require_once dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';
require_once dirname( __DIR__ ) . '/src/AutoPublishQueue.php';
require_once dirname( __DIR__ ) . '/src/AutoPublishPreflight.php';
require_once dirname( __DIR__ ) . '/src/Rest.php';

use AQ\LyricVideoPublisher;
use AQ\ReleaseCopy;
use AQ\AutoPublishPreflight;
use AQ\AutoPublishQueue;
use AQ\SecretRegistry;

$check( isset( SecretRegistry::KEYS['THREADS_USER_ID'] ) && isset( SecretRegistry::KEYS['THREADS_ACCESS_TOKEN'] ), 'SecretRegistry lists Threads publishing secrets' );
$check( LyricVideoPublisher::is_api_platform( 'threads' ), 'threads is an API platform' );
$check( in_array( 'threads', AutoPublishQueue::TARGET_PLATFORMS, true ), 'queue targets include threads' );

$x = ReleaseCopy::build_share_caption( 'x', [
	'title'   => str_repeat( 'A', 80 ),
	'caption' => 'Notebook abstract',
	'url'     => 'https://artaquest.com/nb/12/demo/',
	'kind'    => 'notebook',
	'lang'    => 'en',
] );
$check( ReleaseCopy::x_weighted_len( $x['text'] ) <= 280, 'X share caption fits 280 weighted characters' );
$check( strpos( $x['text'], 'https://artaquest.com/nb/12/demo/' ) !== false, 'X share caption keeps the public link' );

$bsky = ReleaseCopy::build_share_caption( 'bsky', [
	'title' => 'بحث عمومی',
	'url'   => 'https://artaquest.com/discussions/?thread=9',
	'kind'  => 'discussion',
	'lang'  => 'fa',
] );
$check( ReleaseCopy::grapheme_len( $bsky['text'] ) <= 300, 'Bluesky share caption fits 300 graphemes' );
$check( $bsky['default_language'] === 'fa', 'Persian discussion caption keeps fa language' );

$fa = ReleaseCopy::build_share_caption( 'threads', [
	'title'          => 'English title',
	'caption'        => 'English caption',
	'captions_i18n'  => [ 'fa' => 'شرح فارسی', 'tr' => 'Turkce aciklama' ],
	'titles_i18n'    => [ 'fa' => 'عنوان فارسی' ],
	'url'            => 'https://artaquest.com/film/3/',
	'kind'           => 'film',
	'lang'           => 'fa',
] );
$check( strpos( $fa['text'], 'عنوان فارسی' ) !== false || strpos( $fa['text'], 'شرح فارسی' ) !== false, 'fa captions_i18n is preferred when the content carries Persian copy' );
$check( ReleaseCopy::threads_len( $fa['text'] ) <= 500, 'Threads share caption fits the 500 limit' );

$yt = ReleaseCopy::build_share_caption( 'youtube', [
	'title' => str_repeat( 'T', 140 ),
	'kind'  => 'film',
	'url'   => 'https://artaquest.com/film/3/',
] );
$check( ReleaseCopy::utf8_len( $yt['title'] ) <= 100, 'YouTube title is clipped to 100 characters' );

$tr = ReleaseCopy::build_share_caption( 'facebook', [
	'title'         => 'Release',
	'captions_i18n' => [ 'tr' => 'Yeni calisma ArtaQuest uzerinde' ],
	'lang'          => 'tr',
	'kind'          => 'book',
	'url'           => 'https://artaquest.com/read/4/',
] );
$check( strpos( $tr['text'], 'Yeni calisma' ) !== false, 'Turkish caption is used when the content carries tr copy' );

$calls = [];
LyricVideoPublisher::$sleep_fn = static function () {};
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$calls ) {
	$calls[] = [ $method, $url, $args ];
	if ( strpos( $url, '/threads_publish' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'THM1' ] ) ];
	}
	if ( preg_match( '#/threads$#', parse_url( $url, PHP_URL_PATH ) ?: '' ) || strpos( $url, '/th_user_1/threads' ) !== false && strpos( $url, 'threads_publish' ) === false ) {
		return [ 200, json_encode( [ 'id' => 'THC1' ] ) ];
	}
	if ( strpos( $url, 'THC1' ) !== false ) {
		return [ 200, json_encode( [ 'status' => 'FINISHED', 'id' => 'THC1' ] ) ];
	}
	if ( strpos( $url, 'THM1' ) !== false ) {
		return [ 200, json_encode( [ 'permalink' => 'https://www.threads.net/@artaquest/post/abc' ] ) ];
	}
	return [ 500, '{}' ];
};

$resolver = static function ( $name ) {
	$map = [
		'THREADS_ACCESS_TOKEN' => 'th_secret_token_value',
		'THREADS_USER_ID'      => 'th_user_1',
	];
	return $map[ $name ] ?? '';
};
$th = LyricVideoPublisher::publish( 'threads', [
	'title'        => 'Public film',
	'caption'      => 'A public film on ArtaQuest',
	'url'          => 'https://artaquest.com/film/3/',
	'video_url'    => 'https://cdn.artaquest.com/film-3.mp4',
	'ai_generated' => true,
], $resolver );
$check( ( $th['status'] ?? '' ) === 'published' && ( $th['id'] ?? '' ) === 'THM1', 'Threads video container flow publishes' );
$create = null;
foreach ( $calls as $c ) {
	if ( $c[0] === 'POST' && strpos( $c[1], '/threads' ) !== false && strpos( $c[1], 'threads_publish' ) === false ) {
		$create = json_decode( (string) ( $c[2]['body'] ?? '' ), true );
	}
}
$check( is_array( $create ) && ( $create['media_type'] ?? '' ) === 'VIDEO' && ( $create['video_url'] ?? '' ) === 'https://cdn.artaquest.com/film-3.mp4', 'Threads video create uses media_type=VIDEO and a public video_url' );
$check( ! empty( $create['is_made_with_ai'] ), 'Threads AI items set is_made_with_ai' );

$calls = [];
$text = LyricVideoPublisher::publish( 'threads', [
	'title'   => 'Discussion',
	'caption' => 'A public discussion',
	'url'     => 'https://artaquest.com/discussions/?thread=9',
], $resolver );
$check( ( $text['status'] ?? '' ) === 'published', 'Threads text post publishes when no video URL is present' );

$nc = LyricVideoPublisher::publish( 'threads', [ 'title' => 'x' ], static function () { return ''; } );
$check( ( $nc['status'] ?? '' ) === 'not_connected', 'Threads returns not_connected without secrets' );

// Preflight never posts.
$posted = false;
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$posted ) {
	if ( strtoupper( (string) $method ) === 'POST' && strpos( $url, 'createSession' ) === false && strpos( $url, 'oauth2' ) === false && strpos( $url, 'creator_info' ) === false ) {
		$posted = true;
	}
	if ( strpos( $url, 'graph.threads.com/v1.0/me' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'th_user_1', 'username' => 'artaquest' ] ) ];
	}
	if ( strpos( $url, 'threads_publishing_limit' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ [ 'quota_usage' => 1, 'config' => [ 'quota_total' => 250 ] ] ] ] ) ];
	}
	if ( strpos( $url, 'users/me' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'id' => '99', 'username' => 'ArtaQuestMedia' ] ] ), [ 'x-access-level' => 'read-write' ] ];
	}
	if ( strpos( $url, 'createSession' ) !== false ) {
		return [ 200, json_encode( [ 'accessJwt' => 'jwt', 'did' => 'did:plc:x', 'handle' => 'artaquest.bsky.social' ] ) ];
	}
	if ( strpos( $url, '/me?' ) !== false || preg_match( '#/v25.0/[^/]+\?fields=id#', $url ) ) {
		return [ 200, json_encode( [ 'id' => '1', 'username' => 'artaquest', 'name' => 'ArtaQuest' ] ) ];
	}
	if ( strpos( $url, 'me/permissions' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ [ 'permission' => 'instagram_content_publish', 'status' => 'granted' ] ] ] ) ];
	}
	if ( strpos( $url, 'organizations/' ) !== false ) {
		return [ 200, json_encode( [ 'localizedName' => 'ArtaQuest' ] ) ];
	}
	if ( strpos( $url, 'api.soundcloud.com/me' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 5, 'username' => 'artaquest' ] ) ];
	}
	if ( strpos( $url, 'creator_info' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'creator_username' => 'artaquest', 'privacy_level_options' => [ 'SELF_ONLY' ] ] ] ) ];
	}
	if ( strpos( $url, 'oauth2.googleapis.com/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_live', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/youtube.upload' ] ) ];
	}
	if ( strpos( $url, 'youtube/v3/channels' ) !== false ) {
		return [ 200, json_encode( [ 'items' => [ [ 'id' => 'UC123', 'snippet' => [ 'title' => 'ArtaQuest' ] ] ] ] ) ];
	}
	return [ 200, '{}' ];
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
	'BLUESKY_APP_PASSWORD' => 'bsky-secret-pass',
	'TIKTOK_ACCESS_TOKEN' => 'tt',
	'SOUNDCLOUD_ACCESS_TOKEN' => 'sc',
	'LINKEDIN_PUBLISH_ACCESS_TOKEN' => 'li',
	'LINKEDIN_ORG_URN' => 'urn:li:organization:105555555',
	'THREADS_ACCESS_TOKEN' => 'th_secret_token_value',
	'THREADS_USER_ID' => 'th_user_1',
];
AutoPublishPreflight::$secret_resolver = static function ( $n ) use ( $secrets ) {
	return $secrets[ $n ] ?? '';
};
$report = AutoPublishPreflight::run();
$json   = json_encode( $report );
$check( ! empty( $report['ok'] ) && empty( $report['published'] ), 'preflight reports ok and published=false' );
$check( $posted === false, 'preflight never issues a publish POST' );
$check( strpos( $json, 'th_secret_token_value' ) === false && strpos( $json, 'bsky-secret-pass' ) === false, 'preflight never returns secret values' );
$by = [];
foreach ( $report['platforms'] as $p ) {
	$by[ $p['platform'] ] = $p;
}
$check( ( $by['threads']['status'] ?? '' ) === 'ready' && ( $by['threads']['account'] ?? '' ) === 'artaquest', 'Threads preflight identifies the connected account' );
$check( ( $by['tiktok']['status'] ?? '' ) === 'ready' && strpos( implode( ' ', $by['tiktok']['limits'] ?? [] ), 'SELF_ONLY' ) !== false, 'TikTok preflight reports unaudited private-only limit' );
$check( ( $by['x']['account'] ?? '' ) === 'ArtaQuestMedia', 'X preflight identifies @ArtaQuestMedia' );

AutoPublishPreflight::$secret_resolver = static function () { return ''; };
$empty = AutoPublishPreflight::run();
$needs = 0;
foreach ( $empty['platforms'] as $p ) {
	if ( ( $p['status'] ?? '' ) === 'needs_owner_oauth' ) {
		$needs++;
	}
}
$check( $needs === count( AutoPublishQueue::TARGET_PLATFORMS ), 'missing secrets report needs_owner_oauth for every platform' );

AutoPublishPreflight::$secret_resolver = static function ( $n ) use ( $secrets ) {
	return $secrets[ $n ] ?? '';
};
LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) {
	if ( strpos( $url, 'graph.threads.com' ) !== false ) {
		return [ 401, json_encode( [ 'error' => [ 'message' => 'Invalid token th_secret_token_value' ] ] ) ];
	}
	if ( strpos( $url, 'users/me' ) !== false ) {
		return [ 401, json_encode( [ 'detail' => 'Unauthorized xtok' ] ) ];
	}
	return [ 401, '{}' ];
};
$broken = AutoPublishPreflight::run();
$broken_json = json_encode( $broken );
$broken_by = [];
foreach ( $broken['platforms'] as $p ) {
	$broken_by[ $p['platform'] ] = $p;
}
$check( ( $broken_by['threads']['status'] ?? '' ) === 'broken', 'configured Threads token with failed identity probe reports broken' );
$check( ( $broken_by['x']['status'] ?? '' ) === 'broken', 'configured X token with failed identity probe reports broken' );
$check( strpos( $broken_json, 'th_secret_token_value' ) === false && strpos( $broken_json, 'xtok' ) === false, 'broken preflight errors scrub echoed token values' );

$GLOBALS['aq_pf_admin'] = false;
$denied = AutoPublishPreflight::rest_admin( null );
$check( $denied instanceof WP_REST_Response && $denied->get_status() === 403, 'preflight REST rejects non-admin with 403' );

LyricVideoPublisher::$http = null;
LyricVideoPublisher::$sleep_fn = null;
AutoPublishPreflight::$secret_resolver = null;

$total = $pass + $fail;
if ( $fail > 0 ) {
	echo "FAIL: {$pass}/{$total} checks passed ({$fail} failed)\n";
	exit( 1 );
}
echo "OK: {$pass}/{$total} checks passed\n";
exit( 0 );
