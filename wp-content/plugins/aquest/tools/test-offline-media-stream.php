<?php
/**
 * Standalone regression tests for issue #557:
 *   AQ\Offline::media_stream() must allow valid googlevideo.com subdomains and the bare apex
 *   while rejecting spoofed suffix hosts, unrelated domains, and hostless URLs with HTTP 503.
 *
 *   php wp-content/plugins/aquest/tools/test-offline-media-stream.php   (exit 0 pass, 1 fail)
 */

namespace AQ {
	class Rest {
		public static function throttle( $bucket, $limit, $window ) {
			return false;
		}

		public static function pint( $req, $key ) {
			return (int) $req->get_param( $key );
		}

		public static function err( $code, $message, $status = 400 ) {
			return new \WP_REST_Response(
				[
					'code'    => $code,
					'message' => $message,
				],
				(int) $status
			);
		}
	}

	class Data {
		/** @var array|null */
		public static $lesson = null;

		public static function t( $name ) {
			return 'wp_' . $name;
		}

		public static function one( $sql, $params = [] ) {
			return self::$lesson;
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
	}
	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
		define( 'MINUTE_IN_SECONDS', 60 );
	}

	$GLOBALS['T_TRANSIENTS'] = [];

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = [];

		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}

		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}

		public function get_headers() {
			return $this->headers;
		}
	}

	class WP_REST_Request {
		private $params;

		public function __construct( $params = [] ) {
			$this->params = $params;
		}

		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}
	}

	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}

	function get_transient( $key ) {
		return $GLOBALS['T_TRANSIENTS'][ $key ] ?? false;
	}

	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['T_TRANSIENTS'][ $key ] = $value;
		return true;
	}

	require_once dirname( __DIR__ ) . '/src/Offline.php';

	$passes = 0;
	$fails  = 0;
	$ok     = static function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$case_idx = 0;
	$run      = static function ( $url ) use ( &$case_idx ) {
		$case_idx++;
		$vid = 'vid_case_' . $case_idx;
		\AQ\Data::$lesson = [
			'video'      => $vid,
			'video_type' => 'youtube',
		];
		$GLOBALS['T_TRANSIENTS'][ 'aq_yt_player_' . md5( $vid ) ] = [
			'streamingData' => [
				'formats' => [
					[
						'itag' => 18,
						'url'  => $url,
					],
				],
			],
		];
		return \AQ\Offline::media_stream(
			new WP_REST_Request(
				[
					'lesson_id' => $case_idx,
					'itag'      => 18,
				]
			)
		);
	};

	// 1. Valid googlevideo.com hosts must return 302 with Location and Cache-Control.
	$allowed = [
		'shard subdomain'       => 'https://rr1---sn-example.googlevideo.com/videoplayback?itag=18',
		'multi-level subdomain' => 'https://a.b.googlevideo.com/videoplayback?itag=18',
		'bare apex'             => 'https://googlevideo.com/videoplayback?itag=18',
		'uppercase host'        => 'https://RR2---SN-TEST.GOOGLEVIDEO.COM/videoplayback?itag=18',
		'subdomain with port'   => 'https://rr3---sn-test.googlevideo.com:443/videoplayback?itag=18',
	];

	foreach ( $allowed as $desc => $url ) {
		$res     = $run( $url );
		$headers = $res instanceof WP_REST_Response ? $res->get_headers() : [];
		$ok(
			$res instanceof WP_REST_Response
				&& $res->status === 302
				&& ( $headers['Location'] ?? '' ) === $url
				&& ( $headers['Cache-Control'] ?? '' ) === 'private, max-age=60',
			"allows $desc ($url) with 302 redirect"
		);
	}

	// 2. Spoofed, unrelated, degenerate, and hostless URLs must return 503 unavailable.
	$rejected = [
		'hyphenated suffix spoof'   => 'https://evil-googlevideo.com/videoplayback?itag=18',
		'concatenated suffix spoof' => 'https://notgooglevideo.com/videoplayback?itag=18',
		'attacker subdomain spoof'  => 'https://googlevideo.com.evil.example/videoplayback?itag=18',
		'leading-dot degenerate'    => 'https://.googlevideo.com/videoplayback?itag=18',
		'unrelated domain'          => 'https://example.com/videoplayback?itag=18',
		'relative URL (no host)'    => '/relative/path/videoplayback?itag=18',
		'non-http scheme (no host)' => 'javascript:alert(1)',
	];

	foreach ( $rejected as $desc => $url ) {
		$res     = $run( $url );
		$headers = $res instanceof WP_REST_Response ? $res->get_headers() : [];
		$ok(
			$res instanceof WP_REST_Response
				&& $res->status === 503
				&& ( $res->data['code'] ?? '' ) === 'unavailable'
				&& ! isset( $headers['Location'] ),
			"rejects $desc ($url) with 503 unavailable"
		);
	}

	$total = $passes + $fails;
	if ( $fails > 0 ) {
		echo "FAIL: $fails/$total offline media_stream tests failed\n";
		exit( 1 );
	}
	echo "OK: $passes/$total offline media_stream tests passed\n";
	exit( 0 );
}
