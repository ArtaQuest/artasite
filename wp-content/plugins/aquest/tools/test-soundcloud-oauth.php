<?php
/**
 * Standalone unit tests for SoundCloud OAuth 2.1 auto-refresh (#448):
 *   - SecretRegistry declares SOUNDCLOUD_CLIENT_ID, SOUNDCLOUD_CLIENT_SECRET, SOUNDCLOUD_REFRESH_TOKEN
 *   - is_configured('soundcloud', ...) returns true for access token OR full refresh triad
 *   - Pre-publish refresh when only refresh triad is configured (form-urlencoded POST to
 *     https://secure.soundcloud.com/oauth/token, Authorization: OAuth <token>, single-use
 *     refresh token rotation persisted via persist_secret)
 *   - Automatic refresh + single retry on 401 when existing access token has expired
 *   - Atomic refresh lock prevents concurrent runs from burning a single-use refresh token
 *   - Failure responses scrub client_secret, refresh_token, and access_token
 *
 *   php wp-content/plugins/aquest/tools/test-soundcloud-oauth.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_OPTIONS'] = array();
	function add_option( $key, $val, $dep = '', $autoload = 'yes' ) {
		if ( array_key_exists( $key, $GLOBALS['T_OPTIONS'] ) ) {
			return false;
		}
		$GLOBALS['T_OPTIONS'][ $key ] = $val;
		return true;
	}
	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $key ] : $default;
	}
	function delete_option( $key ) {
		unset( $GLOBALS['T_OPTIONS'][ $key ] );
		return true;
	}

	require_once dirname( __DIR__ ) . '/src/SecretRegistry.php';
	require_once dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';

	use AQ\LyricVideoPublisher;
	use AQ\SecretRegistry;

	$passes = 0;
	$fails  = 0;
	$ok = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$make_res = function ( array $map ) {
		return function ( $k ) use ( $map ) {
			return (string) ( $map[ $k ] ?? '' );
		};
	};

	// 1. SecretRegistry contains all 4 SoundCloud OAuth keys
	$all_keys = SecretRegistry::KEYS;
	foreach ( array( 'SOUNDCLOUD_ACCESS_TOKEN', 'SOUNDCLOUD_CLIENT_ID', 'SOUNDCLOUD_CLIENT_SECRET', 'SOUNDCLOUD_REFRESH_TOKEN' ) as $k ) {
		$ok( isset( $all_keys[ $k ] ), "SecretRegistry declares $k" );
	}

	// 2. is_configured('soundcloud', ...)
	$ok( LyricVideoPublisher::is_configured( 'soundcloud', $make_res( array() ) ) === false, 'is_configured false when empty' );
	$ok( LyricVideoPublisher::is_configured( 'soundcloud', $make_res( array( 'SOUNDCLOUD_ACCESS_TOKEN' => 'tok' ) ) ) === true, 'is_configured true with access token only' );
	$ok(
		LyricVideoPublisher::is_configured( 'soundcloud', $make_res( array(
			'SOUNDCLOUD_CLIENT_ID'     => 'cid_1',
			'SOUNDCLOUD_CLIENT_SECRET' => 'csec_1',
			'SOUNDCLOUD_REFRESH_TOKEN' => 'rtok_1',
		) ) ) === true,
		'is_configured true with refresh triad only'
	);
	$ok(
		LyricVideoPublisher::is_configured( 'soundcloud', $make_res( array(
			'SOUNDCLOUD_CLIENT_ID'     => 'cid_1',
			'SOUNDCLOUD_REFRESH_TOKEN' => 'rtok_1',
		) ) ) === false,
		'is_configured false when SOUNDCLOUD_CLIENT_SECRET is missing'
	);

	// 3. Pre-publish refresh + single-use refresh token rotation + OAuth header
	$persisted = array();
	LyricVideoPublisher::$persist_secret = function ( $name, $val ) use ( &$persisted ) {
		$persisted[ $name ] = $val;
		return true;
	};
	$oauth_calls  = 0;
	$upload_auth  = '';
	$oauth_params = array();
	LyricVideoPublisher::$http = function ( $method, $url, $args = array() ) use ( &$oauth_calls, &$upload_auth, &$oauth_params ) {
		if ( $url === 'https://secure.soundcloud.com/oauth/token' ) {
			$oauth_calls++;
			parse_str( (string) ( $args['body'] ?? '' ), $oauth_params );
			return array(
				200,
				json_encode( array(
					'access_token'  => 'sc_new_access_448',
					'refresh_token' => 'sc_rotated_refresh_448',
					'expires_in'    => 3599,
				) ),
				array(),
			);
		}
		if ( strpos( $url, 'api.soundcloud.com/tracks' ) !== false ) {
			$upload_auth = (string) ( $args['headers']['Authorization'] ?? '' );
			return array(
				201,
				json_encode( array(
					'id'            => 55501,
					'permalink_url' => 'https://soundcloud.com/artaquest/refreshed-track',
				) ),
				array(),
			);
		}
		return array( 500, '{}', array() );
	};

	$triad_res = $make_res( array(
		'SOUNDCLOUD_CLIENT_ID'     => 'pjC629biXHAYUAZ9IExcsAvrsy5UyFWu',
		'SOUNDCLOUD_CLIENT_SECRET' => 'sc_secret_client_448',
		'SOUNDCLOUD_REFRESH_TOKEN' => 'sc_initial_refresh_448',
	) );
	$r_pre = LyricVideoPublisher::publish( 'soundcloud', array(
		'audio_bytes' => 'MP3DATA',
		'title'       => 'Refreshed Track',
	), $triad_res );

	$ok( ( $r_pre['status'] ?? '' ) === 'published' && ( $r_pre['id'] ?? '' ) === '55501', 'publish succeeds via pre-publish OAuth refresh' );
	$ok( ! empty( $r_pre['token_refreshed'] ) && ! empty( $r_pre['refresh_token_rotated'] ), 'result flags token_refreshed and refresh_token_rotated' );
	$ok( $oauth_calls === 1 && ( $oauth_params['grant_type'] ?? '' ) === 'refresh_token' && ( $oauth_params['client_id'] ?? '' ) === 'pjC629biXHAYUAZ9IExcsAvrsy5UyFWu', 'OAuth refresh sends grant_type=refresh_token and client_id' );
	$ok( $upload_auth === 'OAuth sc_new_access_448', 'SoundCloud upload uses Authorization: OAuth <ACCESS_TOKEN>' );
	$ok( ( $persisted['SOUNDCLOUD_ACCESS_TOKEN'] ?? '' ) === 'sc_new_access_448', 'persists refreshed SOUNDCLOUD_ACCESS_TOKEN' );
	$ok( ( $persisted['SOUNDCLOUD_REFRESH_TOKEN'] ?? '' ) === 'sc_rotated_refresh_448', 'persists rotated single-use SOUNDCLOUD_REFRESH_TOKEN' );
	$ok( ! isset( $GLOBALS['T_OPTIONS'][ LyricVideoPublisher::SOUNDCLOUD_LOCK_OPTION ] ), 'refresh lock is released after refresh' );

	// 4. Expired access token (401) triggers refresh + retry
	$persisted    = array();
	$upload_tries = 0;
	LyricVideoPublisher::$http = function ( $method, $url, $args = array() ) use ( &$upload_tries ) {
		if ( strpos( $url, 'api.soundcloud.com/tracks' ) !== false ) {
			$upload_tries++;
			if ( $upload_tries === 1 ) {
				return array( 401, json_encode( array( 'errors' => array( array( 'error_message' => 'Expired token' ) ) ) ), array() );
			}
			return array( 201, json_encode( array( 'id' => 55502, 'permalink_url' => 'https://soundcloud.com/artaquest/retried-track' ) ), array() );
		}
		if ( $url === 'https://secure.soundcloud.com/oauth/token' ) {
			return array( 200, json_encode( array( 'access_token' => 'sc_retry_tok_448', 'refresh_token' => 'sc_retry_ref_448' ) ), array() );
		}
		return array( 500, '{}', array() );
	};

	$both_res = $make_res( array(
		'SOUNDCLOUD_ACCESS_TOKEN'  => 'sc_expired_tok_448',
		'SOUNDCLOUD_CLIENT_ID'     => 'cid_448',
		'SOUNDCLOUD_CLIENT_SECRET' => 'csec_448',
		'SOUNDCLOUD_REFRESH_TOKEN' => 'ref_old_448',
	) );
	$r_retry = LyricVideoPublisher::publish( 'soundcloud', array(
		'audio_bytes' => 'MP3DATA',
		'title'       => 'Retried Track',
	), $both_res );

	$ok( ( $r_retry['status'] ?? '' ) === 'published' && $upload_tries === 2, '401 triggers token refresh and succeeds on retry' );
	$ok( ( $persisted['SOUNDCLOUD_REFRESH_TOKEN'] ?? '' ) === 'sc_retry_ref_448', '401 retry persists rotated refresh token' );

	// 5. Active lock blocks concurrent refresh (protects single-use refresh token)
	$GLOBALS['T_OPTIONS'][ LyricVideoPublisher::SOUNDCLOUD_LOCK_OPTION ] = time() + 60;
	$locked_http_calls = 0;
	LyricVideoPublisher::$http = function () use ( &$locked_http_calls ) {
		$locked_http_calls++;
		return array( 200, '{}', array() );
	};
	$r_locked = LyricVideoPublisher::publish( 'soundcloud', array(
		'audio_bytes' => 'MP3DATA',
		'title'       => 'Locked Track',
	), $triad_res );
	unset( $GLOBALS['T_OPTIONS'][ LyricVideoPublisher::SOUNDCLOUD_LOCK_OPTION ] );

	$ok( ( $r_locked['status'] ?? '' ) === 'failed' && $locked_http_calls === 0 && stripos( (string) ( $r_locked['error'] ?? '' ), 'already in progress' ) !== false, 'active refresh lock prevents concurrent single-use token burn' );

	// 6. Refresh failure scrubs secrets from returned error
	LyricVideoPublisher::$http = function () {
		return array( 400, json_encode( array( 'error_description' => 'invalid_grant for sc_secret_client_448 and sc_initial_refresh_448' ) ), array() );
	};
	$r_fail = LyricVideoPublisher::publish( 'soundcloud', array(
		'audio_bytes' => 'MP3DATA',
		'title'       => 'Fail Track',
	), $triad_res );
	$fail_json = json_encode( $r_fail );
	$ok(
		( $r_fail['status'] ?? '' ) === 'failed'
		&& strpos( $fail_json, 'sc_secret_client_448' ) === false
		&& strpos( $fail_json, 'sc_initial_refresh_448' ) === false,
		'refresh failure scrubs client_secret and refresh_token from error output'
	);

	LyricVideoPublisher::$http           = null;
	LyricVideoPublisher::$persist_secret = null;

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
