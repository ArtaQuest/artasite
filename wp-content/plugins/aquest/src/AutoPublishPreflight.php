<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Read-only auto-publish preflight (#647).
 *
 * Admin-only. Never publishes, never creates media containers, never posts.
 * For each platform it checks required secret NAMES, then calls a harmless
 * identity/scope API so operators can tell a non-empty vault slot from a
 * working token. Secret values and minted tokens are scrubbed from errors.
 */
final class AutoPublishPreflight {

	/** Test seam: callable( $name ): string. Null uses Secrets::get. */
	public static $secret_resolver = null;

	/** GET /admin/autopublish/preflight and /autopublish/admin/preflight. */
	public static function rest_admin( $req ) {
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return Rest::err( 'forbidden', 'Admin browser session required (API tokens are not permitted).', 403 );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Administrator privileges required.', 403 );
		}
		return self::run();
	}

	/** Full preflight report. Safe to call from tests with LyricVideoPublisher::$http mocked. */
	public static function run() {
		$get_secret = self::secret_getter();
		$platforms  = [];
		foreach ( AutoPublishQueue::TARGET_PLATFORMS as $pf ) {
			$platforms[] = self::check_platform( $pf, $get_secret );
		}

		$ready = 0;
		$broken = 0;
		$oauth = 0;
		foreach ( $platforms as $p ) {
			$st = (string) ( $p['status'] ?? '' );
			if ( $st === 'ready' ) {
				$ready++;
			} elseif ( $st === 'needs_owner_oauth' ) {
				$oauth++;
			} else {
				$broken++;
			}
		}

		return [
			'ok'        => true,
			'published' => false,
			'global'    => self::global_readiness(),
			'platforms' => $platforms,
			'summary'   => [
				'ready'              => $ready,
				'broken'             => $broken,
				'needs_owner_oauth'  => $oauth,
				'total'              => count( $platforms ),
			],
		];
	}

	private static function secret_getter() {
		if ( is_callable( self::$secret_resolver ) ) {
			return self::$secret_resolver;
		}
		return static function ( $name ) {
			if ( class_exists( '\\AQ\\Secrets' ) ) {
				return (string) Secrets::get( (string) $name );
			}
			return '';
		};
	}

	private static function global_readiness() {
		$enabled = class_exists( '\\AQ\\AutoPublishQueue' ) ? AutoPublishQueue::is_enabled() : false;
		$next    = 0;
		if ( function_exists( 'wp_next_scheduled' ) ) {
			$n = wp_next_scheduled( 'aq_autopublish_tick' );
			$next = $n ? (int) $n : 0;
		}
		$stats = [];
		if ( class_exists( '\\AQ\\Cron' ) && method_exists( '\\AQ\\Cron', 'stats' ) ) {
			$all   = Cron::stats();
			$stats = is_array( $all ) ? ( $all['aq_autopublish_tick'] ?? [] ) : [];
		}

		$writable = false;
		$releases = '';
		if ( function_exists( 'wp_upload_dir' ) ) {
			$up = wp_upload_dir();
			if ( is_array( $up ) && ! empty( $up['basedir'] ) ) {
				$releases = rtrim( (string) $up['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . 'aq-releases';
				if ( ! is_dir( $releases ) ) {
					$writable = is_dir( (string) $up['basedir'] ) && is_writable( (string) $up['basedir'] );
				} else {
					$writable = is_writable( $releases );
				}
			}
		}

		$dk = [
			'available'          => false,
			'pending'            => 0,
			'oldest_pending_age' => 0,
			'last_claimed_at'    => 0,
			'worker_configured'  => false,
		];
		if ( class_exists( '\\AQ\\DistroKid' ) ) {
			global $wpdb;
			$dk['worker_configured'] = trim( (string) call_user_func( self::secret_getter(), 'BOT_WORKER_TOKEN' ) ) !== '';
			if ( isset( $wpdb ) && is_object( $wpdb ) ) {
				$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
				try {
					$t = Data::t( DistroKid::TABLE );
					$dk['available'] = true;
					$dk['pending']   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status IN ('pending','processing')" );
					$oldest          = (int) $wpdb->get_var( "SELECT MIN(created) FROM {$t} WHERE status = 'pending'" );
					$dk['oldest_pending_age'] = $oldest > 0 ? max( 0, time() - $oldest ) : 0;
					$dk['last_claimed_at']    = (int) $wpdb->get_var( "SELECT MAX(claimed_at) FROM {$t}" );
				} catch ( \Throwable $e ) {
					$dk['available'] = false;
				}
				if ( method_exists( $wpdb, 'suppress_errors' ) ) {
					$wpdb->suppress_errors( $prev );
				}
			}
		}

		return [
			'kill_switch' => [
				'option'  => 'aq_autopublish_enabled',
				'enabled' => $enabled,
				'paused'  => ! $enabled,
			],
			'cron'        => [
				'hook'           => 'aq_autopublish_tick',
				'next_scheduled' => $next,
				'last_ok'        => (int) ( $stats['ok'] ?? 0 ),
				'last_err'       => (string) ( $stats['err'] ?? '' ),
				'last_run'       => (int) ( $stats['t'] ?? $stats['last'] ?? 0 ),
			],
			'uploads'     => [
				'aq_releases_writable' => $writable,
			],
			'distrokid'   => $dk,
			'site'        => [
				'channel' => 'artaquest.com',
				'status'  => 'ready',
				'detail'  => 'Site publish is independent of social tokens.',
			],
		];
	}

	private static function check_platform( $platform, callable $get_secret ) {
		$required = LyricVideoPublisher::required_secrets( $platform );
		$missing  = [];
		foreach ( $required as $name ) {
			if ( trim( (string) $get_secret( $name ) ) === '' ) {
				$missing[] = $name;
			}
		}
		$configured = LyricVideoPublisher::is_configured( $platform, $get_secret );
		$base       = [
			'platform'         => $platform,
			'configured'       => $configured,
			'required_secrets' => $required,
			'missing_secrets'  => $configured ? [] : $missing,
			'status'           => $configured ? 'broken' : 'needs_owner_oauth',
			'account'          => '',
			'account_id'       => '',
			'scopes'           => [],
			'limits'           => [],
			'expires_at'       => 0,
			'detail'           => $configured ? '' : 'Required AQ Security secrets are missing.',
			'error'            => '',
		];
		if ( ! $configured ) {
			return $base;
		}

		try {
			$live = self::probe( $platform, $get_secret );
		} catch ( \Throwable $e ) {
			$live = [ 'ok' => false, 'error' => $e->getMessage() ];
		}

		$secrets = [];
		foreach ( array_unique( array_merge( $required, [ 'X_PUBLISH_ACCESS_TOKEN', 'X_PUBLISH_CLIENT_SECRET', 'TIKTOK_ACCESS_TOKEN', 'TIKTOK_REFRESH_TOKEN', 'TIKTOK_CLIENT_SECRET' ] ) ) as $n ) {
			$v = trim( (string) $get_secret( $n ) );
			if ( $v !== '' ) {
				$secrets[] = $v;
			}
		}
		if ( ! empty( $live['minted'] ) && is_array( $live['minted'] ) ) {
			$secrets = array_merge( $secrets, $live['minted'] );
		}

		$base['account']    = (string) ( $live['account'] ?? '' );
		$base['account_id'] = (string) ( $live['account_id'] ?? '' );
		$base['scopes']     = is_array( $live['scopes'] ?? null ) ? array_values( $live['scopes'] ) : [];
		$base['limits']     = is_array( $live['limits'] ?? null ) ? array_values( $live['limits'] ) : [];
		$base['expires_at'] = (int) ( $live['expires_at'] ?? 0 );
		$base['detail']     = LyricVideoPublisher::scrub_secrets( (string) ( $live['detail'] ?? '' ), $secrets );
		$base['error']      = LyricVideoPublisher::scrub_secrets( (string) ( $live['error'] ?? '' ), $secrets );
		if ( ! empty( $live['ok'] ) ) {
			$base['status'] = ! empty( $live['needs_owner_oauth'] ) ? 'needs_owner_oauth' : 'ready';
		} elseif ( ! empty( $live['needs_owner_oauth'] ) ) {
			$base['status'] = 'needs_owner_oauth';
		} else {
			$base['status'] = 'broken';
		}
		return $base;
	}

	private static function probe( $platform, callable $get_secret ) {
		switch ( $platform ) {
			case 'youtube':
			case 'shorts':
				return self::probe_youtube( $get_secret );
			case 'instagram':
				return self::probe_instagram( $get_secret );
			case 'facebook':
				return self::probe_facebook( $get_secret );
			case 'x':
				return self::probe_x( $get_secret );
			case 'bsky':
				return self::probe_bsky( $get_secret );
			case 'tiktok':
				return self::probe_tiktok( $get_secret );
			case 'soundcloud':
				return self::probe_soundcloud( $get_secret );
			case 'linkedin':
				return self::probe_linkedin( $get_secret );
			case 'threads':
				return self::probe_threads( $get_secret );
			default:
				return [ 'ok' => false, 'error' => 'Unknown platform.' ];
		}
	}

	private static function probe_youtube( callable $get_secret ) {
		$prev = CastLive::$http;
		if ( is_callable( LyricVideoPublisher::$http ) && null === CastLive::$http ) {
			CastLive::$http = LyricVideoPublisher::$http;
		}
		try {
			[ $tc, $tj ] = CastLive::http( 'POST', CastLive::TOKEN_URL, [
				'body' => [
					'client_id'     => trim( (string) $get_secret( 'YOUTUBE_ARTAQUEST_CLIENT_ID' ) ),
					'client_secret' => trim( (string) $get_secret( 'YOUTUBE_ARTAQUEST_CLIENT_SECRET' ) ),
					'refresh_token' => trim( (string) $get_secret( 'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' ) ),
					'grant_type'    => 'refresh_token',
				],
			] );
			$token = ( 200 === $tc && ! empty( $tj['access_token'] ) ) ? (string) $tj['access_token'] : '';
			if ( $token === '' ) {
				return [ 'ok' => false, 'error' => 'YouTube refresh failed: ' . (string) ( $tj['error_description'] ?? $tj['error'] ?? 'no token' ) ];
			}
			$minted = [ $token ];
			$scopes = [];
			$exp    = time() + (int) ( $tj['expires_in'] ?? 0 );
			if ( ! empty( $tj['scope'] ) ) {
				$scopes = preg_split( '/\s+/', trim( (string) $tj['scope'] ) ) ?: [];
			}
			[ $cc, $cj ] = LyricVideoPublisher::http_full(
				'GET',
				'https://www.googleapis.com/youtube/v3/channels?part=snippet,status&mine=true',
				[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
			);
			$item = is_array( $cj['items'][0] ?? null ) ? $cj['items'][0] : [];
			if ( $cc < 200 || $cc >= 300 || empty( $item['id'] ) ) {
				return [ 'ok' => false, 'minted' => $minted, 'error' => 'YouTube channels.list failed.', 'scopes' => $scopes, 'expires_at' => $exp ];
			}
			$limits = [];
			if ( $scopes && ! in_array( 'https://www.googleapis.com/auth/youtube.upload', $scopes, true ) && ! in_array( 'https://www.googleapis.com/auth/youtube', $scopes, true ) ) {
				$limits[] = 'Refresh token is missing youtube.upload scope.';
			}
			$limits[] = 'Unverified Google apps can be restricted to private uploads until app verification.';
			return [
				'ok'         => true,
				'minted'     => $minted,
				'account'    => (string) ( $item['snippet']['title'] ?? '' ),
				'account_id' => (string) $item['id'],
				'scopes'     => $scopes,
				'limits'     => $limits,
				'expires_at' => $exp,
				'detail'     => 'YouTube channel identity confirmed.',
			];
		} finally {
			CastLive::$http = $prev;
		}
	}

	private static function probe_instagram( callable $get_secret ) {
		$token = trim( (string) $get_secret( 'IG_PUBLISH_ACCESS_TOKEN' ) );
		$user  = trim( (string) $get_secret( 'IG_USER_ID' ) );
		[ $c, $j ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::META_API . rawurlencode( $user ) . '?fields=id,username,name',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $c < 200 || $c >= 300 || empty( $j['id'] ) ) {
			return [ 'ok' => false, 'error' => 'Instagram identity probe failed: ' . (string) ( $j['error']['message'] ?? 'HTTP ' . $c ) ];
		}
		$scopes = self::meta_permissions( $token );
		$limits = [];
		if ( $scopes && ! in_array( 'instagram_content_publish', $scopes, true ) ) {
			$limits[] = 'instagram_content_publish is not granted.';
		}
		return [
			'ok'         => true,
			'account'    => (string) ( $j['username'] ?? $j['name'] ?? '' ),
			'account_id' => (string) $j['id'],
			'scopes'     => $scopes,
			'limits'     => $limits,
			'detail'     => 'Instagram account identity confirmed.',
		];
	}

	private static function probe_facebook( callable $get_secret ) {
		$token = trim( (string) $get_secret( 'FB_PAGE_ACCESS_TOKEN' ) );
		$page  = trim( (string) $get_secret( 'FB_PAGE_ID' ) );
		[ $c, $j ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::META_API . rawurlencode( $page ) . '?fields=id,name',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $c < 200 || $c >= 300 || empty( $j['id'] ) ) {
			return [ 'ok' => false, 'error' => 'Facebook Page probe failed: ' . (string) ( $j['error']['message'] ?? 'HTTP ' . $c ) ];
		}
		$scopes = self::meta_permissions( $token );
		$limits = [];
		foreach ( [ 'pages_manage_posts', 'pages_read_engagement', 'pages_show_list' ] as $need ) {
			if ( $scopes && ! in_array( $need, $scopes, true ) ) {
				$limits[] = $need . ' is not granted.';
			}
		}
		return [
			'ok'         => true,
			'account'    => (string) ( $j['name'] ?? '' ),
			'account_id' => (string) $j['id'],
			'scopes'     => $scopes,
			'limits'     => $limits,
			'detail'     => 'Facebook Page identity confirmed.',
		];
	}

	private static function meta_permissions( $token ) {
		[ $c, $j ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::META_API . 'me/permissions',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		$out = [];
		if ( $c >= 200 && $c < 300 && is_array( $j['data'] ?? null ) ) {
			foreach ( $j['data'] as $row ) {
				if ( is_array( $row ) && ( (string) ( $row['status'] ?? '' ) ) === 'granted' && ! empty( $row['permission'] ) ) {
					$out[] = (string) $row['permission'];
				}
			}
		}
		return $out;
	}

	private static function probe_x( callable $get_secret ) {
		$token  = trim( (string) $get_secret( 'X_PUBLISH_ACCESS_TOKEN' ) );
		$minted = [];
		$refresh = trim( (string) $get_secret( 'X_PUBLISH_REFRESH_TOKEN' ) );
		$cid     = trim( (string) $get_secret( 'X_PUBLISH_CLIENT_ID' ) );
		if ( $refresh !== '' && $cid !== '' ) {
			$headers = [ 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json' ];
			$csec    = trim( (string) $get_secret( 'X_PUBLISH_CLIENT_SECRET' ) );
			if ( $csec !== '' ) {
				$headers['Authorization'] = 'Basic ' . base64_encode( $cid . ':' . $csec );
			}
			[ $rc, $rj ] = LyricVideoPublisher::http_full( 'POST', LyricVideoPublisher::X_API . 'oauth2/token', [
				'headers' => $headers,
				'body'    => http_build_query( [
					'grant_type'    => 'refresh_token',
					'refresh_token' => $refresh,
					'client_id'     => $cid,
				], '', '&' ),
			] );
			if ( $rc >= 200 && $rc < 300 && ! empty( $rj['access_token'] ) ) {
				$token    = (string) $rj['access_token'];
				$minted[] = $token;
			} elseif ( $token === '' ) {
				return [ 'ok' => false, 'error' => 'X token refresh failed.' ];
			}
		}
		[ $c, $j, , $hdrs ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::X_API . 'users/me?user.fields=id,name,username',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $c < 200 || $c >= 300 || empty( $j['data']['id'] ) ) {
			return [ 'ok' => false, 'minted' => $minted, 'error' => 'X users/me failed.' ];
		}
		$limits = [];
		$level  = strtolower( (string) ( $hdrs['x-access-level'] ?? '' ) );
		if ( $level !== '' ) {
			$limits[] = 'X access level: ' . $level;
			if ( $level === 'read' ) {
				$limits[] = 'Token is read-only and cannot publish.';
			}
		}
		return [
			'ok'         => $level !== 'read',
			'minted'     => $minted,
			'account'    => (string) ( $j['data']['username'] ?? $j['data']['name'] ?? '' ),
			'account_id' => (string) $j['data']['id'],
			'limits'     => $limits,
			'detail'     => 'X account identity confirmed.',
		];
	}

	private static function probe_bsky( callable $get_secret ) {
		[ $c, $j ] = LyricVideoPublisher::http_full( 'POST', LyricVideoPublisher::BSKY_PDS . 'com.atproto.server.createSession', [
			'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
			'body'    => wp_json_encode( [
				'identifier' => trim( (string) $get_secret( 'BLUESKY_HANDLE' ) ),
				'password'   => trim( (string) $get_secret( 'BLUESKY_APP_PASSWORD' ) ),
			] ),
		] );
		$jwt = (string) ( $j['accessJwt'] ?? '' );
		if ( $c < 200 || $c >= 300 || $jwt === '' ) {
			return [ 'ok' => false, 'error' => 'Bluesky session failed.' ];
		}
		return [
			'ok'         => true,
			'minted'     => [ $jwt, (string) ( $j['refreshJwt'] ?? '' ) ],
			'account'    => (string) ( $j['handle'] ?? '' ),
			'account_id' => (string) ( $j['did'] ?? '' ),
			'detail'     => 'Bluesky session identity confirmed (no post created).',
		];
	}

	private static function probe_tiktok( callable $get_secret ) {
		$secrets = [
			'TIKTOK_ACCESS_TOKEN'  => trim( (string) $get_secret( 'TIKTOK_ACCESS_TOKEN' ) ),
			'TIKTOK_CLIENT_KEY'    => trim( (string) $get_secret( 'TIKTOK_CLIENT_KEY' ) ),
			'TIKTOK_CLIENT_SECRET' => trim( (string) $get_secret( 'TIKTOK_CLIENT_SECRET' ) ),
			'TIKTOK_REFRESH_TOKEN' => trim( (string) $get_secret( 'TIKTOK_REFRESH_TOKEN' ) ),
		];
		$token   = $secrets['TIKTOK_ACCESS_TOKEN'];
		$minted  = [];
		$can_refresh = $secrets['TIKTOK_CLIENT_KEY'] !== '' && $secrets['TIKTOK_CLIENT_SECRET'] !== '' && $secrets['TIKTOK_REFRESH_TOKEN'] !== '';
		$refreshed = false;
		if ( $token === '' ) {
			if ( ! $can_refresh ) {
				return [ 'ok' => false, 'needs_owner_oauth' => true, 'error' => 'TikTok access token missing.' ];
			}
			$rf = LyricVideoPublisher::refresh_tiktok_credentials( $secrets, $minted );
			if ( empty( $rf['ok'] ) ) {
				return [ 'ok' => false, 'minted' => $minted, 'error' => (string) ( $rf['error'] ?? 'TikTok token refresh failed.' ) ];
			}
			$token     = (string) $rf['access_token'];
			$refreshed = true;
		}
		$query = static function ( $bearer ) {
			return LyricVideoPublisher::http_full(
				'POST',
				LyricVideoPublisher::TIKTOK_API . 'post/publish/creator_info/query/',
				[
					'headers' => [
						'Authorization' => 'Bearer ' . $bearer,
						'Content-Type'  => 'application/json; charset=UTF-8',
						'Accept'        => 'application/json',
					],
					'body' => '{}',
				]
			);
		};
		[ $c, $j ] = $query( $token );
		$err = ( is_array( $j ) && isset( $j['error'] ) && is_array( $j['error'] ) ) ? strtolower( (string) ( $j['error']['code'] ?? '' ) ) : '';
		if ( ( 401 === $c || 'access_token_invalid' === $err ) && $can_refresh && ! $refreshed ) {
			$rf = LyricVideoPublisher::refresh_tiktok_credentials( $secrets, $minted );
			if ( empty( $rf['ok'] ) ) {
				return [ 'ok' => false, 'minted' => $minted, 'error' => (string) ( $rf['error'] ?? 'TikTok token refresh failed.' ) ];
			}
			$token = (string) $rf['access_token'];
			[ $c, $j ] = $query( $token );
		}
		$data = is_array( $j['data'] ?? null ) ? $j['data'] : [];
		if ( $c < 200 || $c >= 300 || empty( $data['privacy_level_options'] ) ) {
			return [ 'ok' => false, 'minted' => $minted, 'error' => 'TikTok creator info probe failed.' ];
		}
		$privacy = is_array( $data['privacy_level_options'] ?? null ) ? $data['privacy_level_options'] : [];
		$limits  = [];
		if ( $privacy === [ 'SELF_ONLY' ] || ( count( $privacy ) === 1 && ( $privacy[0] ?? '' ) === 'SELF_ONLY' ) ) {
			$limits[] = 'TikTok app is unaudited: posts are private-only (SELF_ONLY).';
		}
		return [
			'ok'         => true,
			'minted'     => $minted,
			'account'    => (string) ( $data['creator_username'] ?? $data['creator_nickname'] ?? '' ),
			'account_id' => (string) ( $data['creator_username'] ?? '' ),
			'limits'     => $limits,
			'detail'     => 'TikTok creator info confirmed (query only, no publish).',
		];
	}

	private static function probe_soundcloud( callable $get_secret ) {
		$token = trim( (string) $get_secret( 'SOUNDCLOUD_ACCESS_TOKEN' ) );
		if ( $token === '' ) {
			return [ 'ok' => false, 'needs_owner_oauth' => true, 'error' => 'SoundCloud access token missing.' ];
		}
		[ $c, $j ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::SOUNDCLOUD_API . 'me',
			[ 'headers' => [ 'Authorization' => 'OAuth ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $c < 200 || $c >= 300 || empty( $j['id'] ) ) {
			return [ 'ok' => false, 'error' => 'SoundCloud /me failed.' ];
		}
		return [
			'ok'         => true,
			'account'    => (string) ( $j['username'] ?? $j['permalink'] ?? '' ),
			'account_id' => (string) $j['id'],
			'detail'     => 'SoundCloud account identity confirmed.',
		];
	}

	private static function probe_linkedin( callable $get_secret ) {
		$token = trim( (string) $get_secret( 'LINKEDIN_PUBLISH_ACCESS_TOKEN' ) );
		$urn   = trim( (string) $get_secret( 'LINKEDIN_ORG_URN' ) );
		if ( ! preg_match( '/^urn:li:organization:([0-9]+)$/', $urn, $m ) ) {
			return [ 'ok' => false, 'error' => 'LINKEDIN_ORG_URN is not an organization URN.' ];
		}
		[ $c, $j ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::LINKEDIN_API . 'organizations/' . rawurlencode( $m[1] ),
			[
				'headers' => [
					'Authorization'             => 'Bearer ' . $token,
					'LinkedIn-Version'          => LyricVideoPublisher::LINKEDIN_VERSION,
					'X-Restli-Protocol-Version' => '2.0.0',
					'Accept'                    => 'application/json',
				],
			]
		);
		if ( $c < 200 || $c >= 300 ) {
			return [ 'ok' => false, 'error' => 'LinkedIn organization probe failed.' ];
		}
		$name = (string) ( $j['localizedName'] ?? $j['name']['localized']['en_US'] ?? '' );
		return [
			'ok'         => true,
			'account'    => $name,
			'account_id' => $urn,
			'scopes'     => [ 'w_organization_social' ],
			'detail'     => 'LinkedIn organization identity confirmed.',
		];
	}

	private static function probe_threads( callable $get_secret ) {
		$token = trim( (string) $get_secret( 'THREADS_ACCESS_TOKEN' ) );
		$user  = trim( (string) $get_secret( 'THREADS_USER_ID' ) );
		[ $c, $j ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::THREADS_API . 'me?fields=id,username,name',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $c < 200 || $c >= 300 || empty( $j['id'] ) ) {
			return [ 'ok' => false, 'error' => 'Threads identity probe failed: ' . (string) ( $j['error']['message'] ?? 'HTTP ' . $c ) ];
		}
		$limits = [];
		[ $qc, $qj ] = LyricVideoPublisher::http_full(
			'GET',
			LyricVideoPublisher::THREADS_API . rawurlencode( $user !== '' ? $user : (string) $j['id'] ) . '/threads_publishing_limit?fields=quota_usage,config',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $qc >= 200 && $qc < 300 && is_array( $qj['data'][0] ?? null ) ) {
			$usage = (int) ( $qj['data'][0]['quota_usage'] ?? 0 );
			$total = (int) ( $qj['data'][0]['config']['quota_total'] ?? 0 );
			if ( $total > 0 ) {
				$limits[] = 'Threads publishing quota ' . $usage . '/' . $total . ' in the current window.';
			}
		}
		$limits[] = 'Until the Meta app is approved for threads_content_publish, only app testers can publish.';
		$id_ok = ( $user === '' || (string) $j['id'] === $user );
		return [
			'ok'         => $id_ok,
			'account'    => (string) ( $j['username'] ?? $j['name'] ?? '' ),
			'account_id' => (string) $j['id'],
			'scopes'     => [ 'threads_basic', 'threads_content_publish' ],
			'limits'     => $limits,
			'detail'     => $id_ok ? 'Threads account identity confirmed.' : 'THREADS_USER_ID does not match the token identity.',
			'error'      => $id_ok ? '' : 'THREADS_USER_ID does not match /me.',
		];
	}
}
