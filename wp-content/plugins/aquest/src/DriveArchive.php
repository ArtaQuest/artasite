<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Google Drive account archive (issue #383).
 *
 * Before a member's account is purged from live ArtaQuest (KVKK immediate deletion or admin
 * takedown), exports a complete archive bundle — profile fields, user meta, Instagram onboarding
 * metadata, posts/comments/follows footprint, and the local avatar file bytes if present — to a
 * dedicated Google Drive folder.
 *
 * Credentials and destination folder are read through Secrets::get():
 *   - DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON : Google service account JSON (scope: drive.file)
 *   - DRIVE_ARCHIVE_FOLDER_ID            : destination Google Drive folder ID
 *   - DRIVE_ARCHIVE_FAIL_MODE            : 'fail_open' (default; alias 'log': log error and
 *                                          proceed with purge) or 'fail_closed' (alias 'strict':
 *                                          abort deletion with HTTP 503)
 *
 * Both the HTTP transport ($http) and token minting ($token_provider) are injectable for offline
 * unit testing in tools/test-seed-profiles.php.
 */
final class DriveArchive {

	const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	const UPLOAD_URL = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name';
	const SCOPE      = 'https://www.googleapis.com/auth/drive.file';

	/** Optional test hook: callable( string $method, string $url, array $args ): array|\WP_Error */
	public static $http = null;

	/** Optional test hook: callable( array $sa ): string|\WP_Error */
	public static $token_provider = null;

	/** Meta keys explicitly snapshotted when get_user_meta($uid) bulk read is unavailable. */
	const META_KEYS = [
		'description',
		'aq_claim_status',
		'aq_claim_owner_verified',
		'aq_claim_verified_via',
		'aq_claim_verified_at',
		'aq_claim_pending_dob',
		'aq_claimed_at',
		'aq_ig_handle',
		'aq_ig_id',
		'aq_seed_source',
		'aq_ig_followers',
		'aq_ig_following',
		'aq_ig_posts',
		'aq_ig_imported_follows',
		'aq_links',
		'aq_full_name',
		'aq_birthday',
		'_aq_birthday',
		'aq_avatar_url',
		'aq_avatar_file',
		'aq_palm_url',
		'aq_banner_url',
		'aq_happy_score',
		'aq_happy_meta',
		'aq_face_print',
		'aq_face_prints',
	];

	public static function is_configured() {
		$sa     = trim( (string) Secrets::get( 'DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON' ) );
		$folder = trim( (string) Secrets::get( 'DRIVE_ARCHIVE_FOLDER_ID' ) );
		return $sa !== '' && $folder !== '';
	}

	/**
	 * Failure mode when Drive archival is unavailable: 'fail_open' (default; alias 'log')
	 * logs the failure and lets deletion proceed; 'fail_closed' (alias 'strict') aborts with 503.
	 */
	public static function fail_mode() {
		$mode = strtolower( trim( (string) Secrets::get( 'DRIVE_ARCHIVE_FAIL_MODE' ) ) );
		if ( $mode === 'fail_closed' || $mode === 'strict' ) {
			return 'fail_closed';
		}
		return 'fail_open';
	}

	/**
	 * Build the full JSON-serializable account archive payload plus optional local avatar bytes.
	 *
	 * @return array{payload: array, avatar: array{bytes: string, mime: string, ext: string}|null, slug: string}
	 */
	public static function build_bundle( $uid, array $context = [] ) {
		$uid = (int) $uid;
		$u   = get_userdata( $uid );
		$slug = $u && ! empty( $u->user_nicename ) ? (string) $u->user_nicename : 'user-' . $uid;

		$meta = [];
		$all_meta = get_user_meta( $uid );
		if ( is_array( $all_meta ) && $all_meta ) {
			foreach ( $all_meta as $k => $vals ) {
				if ( strpos( (string) $k, 'session_tokens' ) !== false ) { continue; }
				$meta[ $k ] = is_array( $vals ) && count( $vals ) === 1 ? $vals[0] : $vals;
			}
		} else {
			foreach ( self::META_KEYS as $k ) {
				$v = get_user_meta( $uid, $k, true );
				if ( $v !== '' && $v !== false && $v !== null ) {
					$meta[ $k ] = $v;
				}
			}
		}

		$footprint = [ 'posts' => [], 'comments' => [], 'followers' => [], 'following' => [] ];
		if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && class_exists( '\\AQ\\Data' ) ) {
			$wpdb = $GLOBALS['wpdb'];
			try {
				$pt = Data::t( 'aq_posts' );
				if ( self::table_exists( $wpdb, $pt ) ) {
					$footprint['posts'] = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $pt WHERE author_id = %d", $uid ), ARRAY_A );
				}
				$ct = Data::t( 'aq_comments' );
				if ( self::table_exists( $wpdb, $ct ) ) {
					$footprint['comments'] = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $ct WHERE author_id = %d", $uid ), ARRAY_A );
				}
				$ft = Data::t( 'aq_follows' );
				if ( self::table_exists( $wpdb, $ft ) ) {
					$footprint['followers'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT follower_id FROM $ft WHERE target_id = %d", $uid ) ) );
					$footprint['following'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT target_id FROM $ft WHERE follower_id = %d", $uid ) ) );
				}
			} catch ( \Throwable $e ) {
				$footprint['query_warning'] = $e->getMessage();
			}
		}

		$avatar = null;
		$avatar_file = (string) get_user_meta( $uid, 'aq_avatar_file', true );
		if ( $avatar_file !== '' && @is_readable( $avatar_file ) ) {
			$bytes = @file_get_contents( $avatar_file );
			if ( is_string( $bytes ) && $bytes !== '' ) {
				$ext  = strtolower( pathinfo( $avatar_file, PATHINFO_EXTENSION ) );
				$mime = $ext === 'png' ? 'image/png' : ( $ext === 'webp' ? 'image/webp' : 'image/jpeg' );
				$ext  = in_array( $ext, [ 'jpg', 'jpeg', 'png', 'webp' ], true ) ? $ext : 'jpg';
				$avatar = [ 'bytes' => $bytes, 'mime' => $mime, 'ext' => $ext ];
			}
		}

		$payload = [
			'schema_version' => 1,
			'archived_at'    => gmdate( 'c' ),
			'reason'         => (string) ( $context['reason'] ?? 'user_delete' ),
			'user'           => $u ? [
				'id'              => $uid,
				'user_login'      => (string) ( $u->user_login ?? '' ),
				'user_nicename'   => $slug,
				'display_name'    => (string) ( $u->display_name ?? '' ),
				'user_email'      => (string) ( $u->user_email ?? '' ),
				'user_registered' => (string) ( $u->user_registered ?? '' ),
			] : [ 'id' => $uid ],
			'meta'           => $meta,
			'footprint'      => $footprint,
			'has_avatar_file' => $avatar !== null,
		];

		return [ 'payload' => $payload, 'avatar' => $avatar, 'slug' => $slug ];
	}

	/**
	 * Archive the user's account bundle (and avatar bytes if on disk) to Google Drive.
	 *
	 * @return array{ok: bool, archived: bool, skipped?: bool, file_id?: string, avatar_file_id?: string, error?: string}|\WP_Error
	 */
	public static function archive_user( $uid, array $context = [] ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return [ 'ok' => false, 'archived' => false, 'error' => 'invalid_uid' ];
		}
		if ( ! self::is_configured() ) {
			if ( self::fail_mode() === 'fail_closed' ) {
				return self::handle_failure( $uid, 'not_configured' );
			}
			return [ 'ok' => true, 'archived' => false, 'skipped' => true, 'reason' => 'not_configured' ];
		}

		$folder = trim( (string) Secrets::get( 'DRIVE_ARCHIVE_FOLDER_ID' ) );
		$sa_raw = trim( (string) Secrets::get( 'DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON' ) );
		$sa     = json_decode( $sa_raw, true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return self::handle_failure( $uid, 'invalid_service_account_json' );
		}

		$token = self::mint_access_token( $sa );
		if ( is_wp_error( $token ) ) {
			return self::handle_failure( $uid, $token->get_error_message() );
		}

		$bundle = self::build_bundle( $uid, $context );
		$safe_slug = preg_replace( '/[^a-z0-9._-]/', '_', strtolower( $bundle['slug'] ) );
		$stamp     = gmdate( 'Ymd-His' );
		$base_name = 'aq-archive-' . $safe_slug . '-' . $uid . '-' . $stamp;

		$json_bytes = wp_json_encode( $bundle['payload'] );
		if ( ! is_string( $json_bytes ) || $json_bytes === '' ) {
			return self::handle_failure( $uid, 'json_encode_failed' );
		}

		$json_up = self::upload_multipart( $token, $folder, $base_name . '.json', 'application/json', $json_bytes );
		if ( is_wp_error( $json_up ) ) {
			return self::handle_failure( $uid, $json_up->get_error_message() );
		}

		$avatar_id = '';
		if ( is_array( $bundle['avatar'] ) ) {
			$av    = $bundle['avatar'];
			$av_up = self::upload_multipart( $token, $folder, $base_name . '-avatar.' . $av['ext'], $av['mime'], $av['bytes'] );
			if ( is_wp_error( $av_up ) ) {
				return self::handle_failure( $uid, 'avatar_upload_failed: ' . $av_up->get_error_message() );
			}
			$avatar_id = (string) ( $av_up['id'] ?? '' );
		}

		return [
			'ok'             => true,
			'archived'       => true,
			'file_id'        => (string) ( $json_up['id'] ?? '' ),
			'avatar_file_id' => $avatar_id,
		];
	}

	private static function handle_failure( $uid, $reason ) {
		error_log( '[aq] DriveArchive failed for uid=' . (int) $uid . ': ' . $reason );
		if ( self::fail_mode() === 'fail_closed' ) {
			return new \WP_Error( 'archive_failed', 'Could not archive your account data before deletion. Please try again later.', 503 );
		}
		return [ 'ok' => true, 'archived' => false, 'error' => $reason ];
	}

	private static function mint_access_token( array $sa ) {
		if ( is_callable( self::$token_provider ) ) {
			return call_user_func( self::$token_provider, $sa );
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			return new \WP_Error( 'no_openssl', 'OpenSSL extension is required for Google Drive archiving.' );
		}
		$now    = time();
		$header = self::b64url( wp_json_encode( [ 'alg' => 'RS256', 'typ' => 'JWT' ] ) );
		$claims = self::b64url( wp_json_encode( [
			'iss'   => (string) $sa['client_email'],
			'scope' => self::SCOPE,
			'aud'   => self::TOKEN_URL,
			'iat'   => $now,
			'exp'   => $now + 3600,
		] ) );
		$signing_input = $header . '.' . $claims;
		$sig = '';
		if ( ! @openssl_sign( $signing_input, $sig, (string) $sa['private_key'], OPENSSL_ALGO_SHA256 ) ) {
			return new \WP_Error( 'jwt_sign_failed', 'Could not sign Google service account JWT.' );
		}
		$jwt  = $signing_input . '.' . self::b64url( $sig );
		$resp = self::request( 'POST', self::TOKEN_URL, [
			'timeout' => 12,
			'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
			'body'    => http_build_query( [
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $jwt,
			] ),
		] );
		if ( is_wp_error( $resp ) ) { return $resp; }
		$code = (int) ( $resp['response']['code'] ?? 0 );
		$body = json_decode( (string) ( $resp['body'] ?? '' ), true );
		if ( $code < 200 || $code >= 300 || empty( $body['access_token'] ) ) {
			return new \WP_Error( 'token_exchange_failed', 'Drive token exchange failed (HTTP ' . $code . ').' );
		}
		return (string) $body['access_token'];
	}

	private static function upload_multipart( $token, $folder_id, $filename, $mime, $bytes ) {
		$boundary = 'aq_drive_' . md5( $filename . '|' . strlen( $bytes ) . '|' . microtime( true ) );
		$meta     = wp_json_encode( [
			'name'    => $filename,
			'parents' => [ $folder_id ],
		] );
		$body  = "--{$boundary}\r\n";
		$body .= "Content-Type: application/json; charset=UTF-8\r\n\r\n";
		$body .= $meta . "\r\n";
		$body .= "--{$boundary}\r\n";
		$body .= "Content-Type: {$mime}\r\n\r\n";
		$body .= $bytes . "\r\n";
		$body .= "--{$boundary}--\r\n";

		$resp = self::request( 'POST', self::UPLOAD_URL, [
			'timeout' => 20,
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'multipart/related; boundary=' . $boundary,
			],
			'body'    => $body,
		] );
		if ( is_wp_error( $resp ) ) { return $resp; }
		$code = (int) ( $resp['response']['code'] ?? 0 );
		$data = json_decode( (string) ( $resp['body'] ?? '' ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) || empty( $data['id'] ) ) {
			return new \WP_Error( 'drive_upload_failed', 'Drive upload failed (HTTP ' . $code . ').' );
		}
		return $data;
	}

	private static function request( $method, $url, array $args ) {
		if ( is_callable( self::$http ) ) {
			return call_user_func( self::$http, $method, $url, $args );
		}
		$args['method'] = $method;
		return wp_remote_request( $url, $args );
	}

	private static function b64url( $s ) {
		return rtrim( strtr( base64_encode( (string) $s ), '+/', '-_' ), '=' );
	}

	private static function table_exists( $wpdb, $table ) {
		if ( ! method_exists( $wpdb, 'get_var' ) ) { return false; }
		$sqlite = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM sqlite_master WHERE type='table' AND name = %s", $table ) );
		if ( is_string( $sqlite ) && $sqlite === $table ) { return true; }
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}
}
