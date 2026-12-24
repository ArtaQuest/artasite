<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Real server-side video publishing to ArtaQuest's official social accounts (#349).
 *
 * Supported API platforms:
 *   - youtube / shorts : YouTube Data API v3 resumable upload via AQ\CastLive
 *   - instagram        : Instagram Graph API v21.0 Reels resumable upload + media_publish
 *   - facebook         : Facebook Graph Video API v21.0 Page video upload (with optional thumbnail)
 *   - x                : X API v2 chunked media upload (INIT/APPEND/FINALIZE/STATUS) + POST /2/tweets
 *   - bsky             : AT Protocol session + PDS service auth + app.bsky.video.uploadVideo + createRecord
 *
 * Security invariants:
 *   - Caller (AQ\LyricVideo::publish) enforces strict admin-only gating (manage_options, no API tokens).
 *   - Credentials are read exclusively from AQ\Secrets (or test seam), sent only in Authorization headers
 *     or POST request bodies (never query strings), and scrubbed (along with dynamically minted session/OAuth
 *     tokens) from every error string.
 *   - Never pretends app-only X_BEARER_TOKEN or read-only IG_ACCESS_TOKEN can publish.
 */
final class LyricVideoPublisher {

	const META_API       = 'https://graph.facebook.com/v21.0/';
	const META_VIDEO_API = 'https://graph-video.facebook.com/v21.0/';
	const X_API          = 'https://api.x.com/2/';
	const BSKY_PDS       = 'https://bsky.social/xrpc/';
	const BSKY_VIDEO     = 'https://video.bsky.app/xrpc/';
	const X_CHUNK_BYTES  = 4194304; // 4 MiB per X APPEND chunk
	const MAX_POLLS      = 6;

	/** Test seam: callable( $method, $url, $args ) => [ code, body, headers? ]. Null in production. */
	public static $http = null;

	/** Test seam: callable( $seconds ) => void. Null in production (uses sleep()). */
	public static $sleep_fn = null;

	/** Check whether a platform has all required posting credentials configured. */
	public static function is_configured( $platform, callable $get_secret ) {
		$has = static function ( $name ) use ( $get_secret ) {
			return trim( (string) $get_secret( $name ) ) !== '';
		};
		switch ( $platform ) {
			case 'youtube':
			case 'shorts':
				return $has( 'YOUTUBE_LIVE_CLIENT_ID' )
					&& $has( 'YOUTUBE_LIVE_CLIENT_SECRET' )
					&& $has( 'YOUTUBE_LIVE_REFRESH_TOKEN' );
			case 'instagram':
				return $has( 'IG_PUBLISH_ACCESS_TOKEN' ) && $has( 'IG_USER_ID' );
			case 'facebook':
				return $has( 'FB_PAGE_ID' ) && $has( 'FB_PAGE_ACCESS_TOKEN' );
			case 'x':
				return $has( 'X_PUBLISH_ACCESS_TOKEN' );
			case 'bsky':
				return $has( 'BLUESKY_HANDLE' ) && $has( 'BLUESKY_APP_PASSWORD' );
			default:
				return false;
		}
	}

	/** List the required secret names for a supported API platform. */
	public static function required_secrets( $platform ) {
		switch ( $platform ) {
			case 'youtube':
			case 'shorts':
				return [ 'YOUTUBE_LIVE_CLIENT_ID', 'YOUTUBE_LIVE_CLIENT_SECRET', 'YOUTUBE_LIVE_REFRESH_TOKEN' ];
			case 'instagram':
				return [ 'IG_PUBLISH_ACCESS_TOKEN', 'IG_USER_ID' ];
			case 'facebook':
				return [ 'FB_PAGE_ID', 'FB_PAGE_ACCESS_TOKEN' ];
			case 'x':
				return [ 'X_PUBLISH_ACCESS_TOKEN' ];
			case 'bsky':
				return [ 'BLUESKY_HANDLE', 'BLUESKY_APP_PASSWORD' ];
			default:
				return [];
		}
	}

	/** Whether a platform supports server-side API publishing. */
	public static function is_api_platform( $platform ) {
		return in_array( $platform, [ 'youtube', 'shorts', 'instagram', 'facebook', 'x', 'bsky' ], true );
	}

	/**
	 * Publish rendered video media to one platform.
	 *
	 * @param string   $platform   Platform key (youtube|shorts|instagram|facebook|x|bsky).
	 * @param array    $media      [ video_bytes, video_mime, video_name, thumb_bytes, thumb_mime, title, caption, privacy ]
	 * @param callable $get_secret Secret resolver fn( string $name ): string
	 * @return array   Structured per-platform result.
	 */
	public static function publish( $platform, array $media, callable $get_secret ) {
		$meta = LyricVideo::PLATFORMS[ $platform ] ?? [ 'launchUrl' => '' ];
		if ( ! self::is_api_platform( $platform ) ) {
			return [
				'status'    => 'local_export_required',
				'mode'      => 'local_export',
				'launchUrl' => $meta['launchUrl'],
				'message'   => 'This platform uses local video + release bundle export.',
			];
		}

		$missing = [];
		$secrets = [];
		foreach ( self::required_secrets( $platform ) as $name ) {
			$val = trim( (string) $get_secret( $name ) );
			if ( $val === '' ) {
				$missing[] = $name;
			} else {
				$secrets[ $name ] = $val;
			}
		}
		if ( ! empty( $missing ) ) {
			return [
				'status'    => 'not_connected',
				'mode'      => 'server_api',
				'launchUrl' => $meta['launchUrl'],
				'missing'   => $missing,
				'error'     => 'Not connected: missing ' . implode( ', ', $missing ) . ' in AQ Security vault.',
			];
		}

		$extra_secrets = [];
		try {
			switch ( $platform ) {
				case 'youtube':
				case 'shorts':
					$res = self::publish_youtube( $platform, $media, $secrets, $extra_secrets );
					break;
				case 'instagram':
					$res = self::publish_instagram( $media, $secrets );
					break;
				case 'facebook':
					$res = self::publish_facebook( $media, $secrets );
					break;
				case 'x':
					$res = self::publish_x( $media, $secrets );
					break;
				case 'bsky':
					$res = self::publish_bsky( $media, $secrets, $extra_secrets );
					break;
				default:
					$res = [ 'status' => 'failed', 'error' => 'Unsupported platform.' ];
			}
		} catch ( \Throwable $e ) {
			$res = [ 'status' => 'failed', 'error' => $e->getMessage() ];
		}

		$all_secrets = array_merge( array_values( $secrets ), $extra_secrets );
		if ( isset( $res['error'] ) ) {
			$res['error'] = self::scrub_secrets( (string) $res['error'], $all_secrets );
		}
		if ( isset( $res['message'] ) ) {
			$res['message'] = self::scrub_secrets( (string) $res['message'], $all_secrets );
		}
		$res['mode']      = 'server_api';
		$res['launchUrl'] = $res['url'] ?? $meta['launchUrl'];
		return $res;
	}

	// ── YouTube / YouTube Shorts (reusing AQ\CastLive resumable upload) ───────

	private static function publish_youtube( $platform, array $media, array $secrets, array &$extra_secrets = [] ) {
		$prev_http = CastLive::$http;
		if ( is_callable( self::$http ) && null === CastLive::$http ) {
			CastLive::$http = self::$http;
		}
		try {
			// 1. Exchange refresh token via CastLive::TOKEN_URL + CastLive::http().
			[ $tc, $tj ] = CastLive::http( 'POST', CastLive::TOKEN_URL, [
				'body' => [
					'client_id'     => $secrets['YOUTUBE_LIVE_CLIENT_ID'],
					'client_secret' => $secrets['YOUTUBE_LIVE_CLIENT_SECRET'],
					'refresh_token' => $secrets['YOUTUBE_LIVE_REFRESH_TOKEN'],
					'grant_type'    => 'refresh_token',
				],
			] );
			$access_token = ( 200 === $tc && ! empty( $tj['access_token'] ) ) ? (string) $tj['access_token'] : '';
			if ( $access_token === '' ) {
				$err = (string) ( $tj['error_description'] ?? $tj['error'] ?? ( $tc ? 'HTTP ' . $tc : 'no answer' ) );
				return [
					'status' => 'failed',
					'error'  => 'YouTube OAuth token refresh failed: ' . self::clip_err( $err ),
				];
			}
			$extra_secrets[] = $access_token;

			$title = (string) ( $media['title'] ?? '' );
			if ( $platform === 'shorts' && stripos( $title, '#shorts' ) === false ) {
				$title = CastLive::yt_text( $title, 92 ) . ' #Shorts';
			} else {
				$title = CastLive::yt_text( $title, 100 );
			}
			$desc    = CastLive::yt_text( (string) ( $media['caption'] ?? $title ), 4900 );
			$privacy = (string) ( $media['privacy'] ?? 'unlisted' );
			if ( ! in_array( $privacy, CastLive::PRIVACIES, true ) ) {
				$privacy = 'unlisted';
			}

			$bytes = (string) ( $media['video_bytes'] ?? '' );
			$total = strlen( $bytes );
			$mime  = (string) ( $media['video_mime'] ?? 'video/mp4' );

			$metadata = [
				'snippet' => [
					'title'       => $title,
					'description' => $desc,
					'categoryId'  => '10', // Music
				],
				'status' => [
					'privacyStatus'           => $privacy,
					'selfDeclaredMadeForKids' => false,
				],
			];

			// 2. Initiate resumable upload session (same endpoint & headers as CastLive::init_resumable_upload).
			$init_url = CastLive::UPLOAD_API . 'videos?uploadType=resumable&part=snippet,status';
			[ $ic, $ij, , $ihdrs ] = CastLive::http_full( 'POST', $init_url, [
				'headers' => [
					'Authorization'           => 'Bearer ' . $access_token,
					'Content-Type'            => 'application/json; charset=UTF-8',
					'Accept'                  => 'application/json',
					'X-Upload-Content-Type'   => $mime,
					'X-Upload-Content-Length' => (string) $total,
				],
				'body' => wp_json_encode( $metadata ),
			] );
			$upload_uri = trim( (string) ( $ihdrs['location'] ?? ( is_array( $ij ) ? ( $ij['location'] ?? '' ) : '' ) ) );
			if ( $ic < 200 || $ic >= 300 || ! self::is_https_url( $upload_uri ) ) {
				return [
					'status' => 'failed',
					'error'  => 'YouTube resumable upload init failed: ' . self::clip_err( CastLive::api_error( $ic, $ij ) ),
				];
			}

			// 3. Upload video bytes in CastLive::FINAL_CHUNK (8 MB) slices.
			$vid = '';
			$off = 0;
			while ( $off < $total ) {
				$end   = min( $total - 1, $off + CastLive::FINAL_CHUNK - 1 );
				$chunk = substr( $bytes, $off, $end - $off + 1 );
				[ $uc, $uj, , $uhdrs ] = CastLive::http_full( 'PUT', $upload_uri, [
					'headers' => [
						'Content-Type'   => $mime,
						'Content-Length' => (string) strlen( $chunk ),
						'Content-Range'  => "bytes {$off}-{$end}/{$total}",
					],
					'body'    => $chunk,
					'timeout' => 120,
				] );
				if ( ( 200 === $uc || 201 === $uc ) && ! empty( $uj['id'] ) ) {
					$vid = (string) $uj['id'];
					break;
				}
				if ( 308 === $uc ) {
					$next = $end + 1;
					if ( ! empty( $uhdrs['range'] ) && preg_match( '/bytes=0-(\d+)/i', (string) $uhdrs['range'], $rm ) ) {
						$next = (int) $rm[1] + 1;
					}
					if ( $next <= $off ) {
						return [
							'status' => 'failed',
							'error'  => 'YouTube video upload stalled (non-advancing 308 Range offset).',
						];
					}
					$off = $next;
					continue;
				}
				return [
					'status' => 'failed',
					'error'  => 'YouTube video upload failed: ' . self::clip_err( CastLive::api_error( $uc, $uj ) ),
				];
			}
			if ( $vid === '' ) {
				return [
					'status' => 'failed',
					'error'  => 'YouTube upload completed without returning a video id.',
				];
			}

			// 4. Optional thumbnail upload (same endpoint as CastLive::upload_thumbnail_bytes).
			$thumb_ok    = false;
			$thumb_bytes = (string) ( $media['thumb_bytes'] ?? '' );
			$thumb_mime  = (string) ( $media['thumb_mime'] ?? 'image/png' );
			if ( strlen( $thumb_bytes ) >= 64 && strlen( $thumb_bytes ) <= 4 * 1024 * 1024 ) {
				$turl = CastLive::UPLOAD_API . 'thumbnails/set?videoId=' . rawurlencode( $vid ) . '&uploadType=media';
				[ $thc ] = CastLive::http( 'POST', $turl, [
					'headers' => [
						'Authorization' => 'Bearer ' . $access_token,
						'Content-Type'  => $thumb_mime,
					],
					'body' => $thumb_bytes,
				] );
				$thumb_ok = ( $thc >= 200 && $thc < 300 );
			}

			$url = $platform === 'shorts'
				? 'https://www.youtube.com/shorts/' . rawurlencode( $vid )
				: 'https://www.youtube.com/watch?v=' . rawurlencode( $vid );

			return [
				'status'             => 'published',
				'id'                 => $vid,
				'url'                => $url,
				'thumbnail_uploaded' => $thumb_ok,
				'message'            => 'Published to ' . ( $platform === 'shorts' ? 'YouTube Shorts' : 'YouTube' ) . '.',
			];
		} finally {
			CastLive::$http = $prev_http;
		}
	}

	// ── Instagram Reels (Graph API v21.0 resumable upload) ────────────────────

	private static function publish_instagram( array $media, array $secrets ) {
		$token   = $secrets['IG_PUBLISH_ACCESS_TOKEN'];
		$ig_user = $secrets['IG_USER_ID'];
		$bytes   = (string) ( $media['video_bytes'] ?? '' );
		$caption = self::clip_utf8( (string) ( $media['caption'] ?? $media['title'] ?? '' ), 2200 );

		// 1. Initialize resumable Reels media container.
		[ $c1, $j1 ] = self::http_full( 'POST', self::META_API . rawurlencode( $ig_user ) . '/media', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( [
				'media_type'  => 'REELS',
				'upload_type' => 'resumable',
				'caption'     => $caption,
			] ),
		] );
		$container_id = (string) ( $j1['id'] ?? '' );
		$upload_uri   = (string) ( $j1['uri'] ?? '' );
		if ( $c1 < 200 || $c1 >= 300 || $container_id === '' || ! self::is_https_url( $upload_uri ) ) {
			return [
				'status' => 'failed',
				'error'  => 'Instagram container init failed: ' . self::meta_error( $c1, $j1 ),
			];
		}

		// 2. Upload video bytes to rupload endpoint.
		[ $c2, $j2 ] = self::http_full( 'POST', $upload_uri, [
			'headers' => [
				'Authorization' => 'OAuth ' . $token,
				'offset'        => '0',
				'file_size'     => (string) strlen( $bytes ),
				'Content-Type'  => 'application/octet-stream',
			],
			'body'    => $bytes,
			'timeout' => 120,
		] );
		if ( $c2 < 200 || $c2 >= 300 ) {
			return [
				'status' => 'failed',
				'error'  => 'Instagram video upload failed: ' . self::meta_error( $c2, $j2 ),
			];
		}

		// 3. Poll container status until FINISHED.
		$ready = false;
		for ( $i = 0; $i < self::MAX_POLLS; $i++ ) {
			[ $cs, $js ] = self::http_full(
				'GET',
				self::META_API . rawurlencode( $container_id ) . '?fields=status_code,status',
				[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
			);
			$sc = strtoupper( (string) ( $js['status_code'] ?? '' ) );
			if ( $cs >= 200 && $cs < 300 && ( $sc === 'FINISHED' || $sc === 'PUBLISHED' ) ) {
				$ready = true;
				break;
			}
			if ( $sc === 'ERROR' || $sc === 'EXPIRED' ) {
				return [
					'status' => 'failed',
					'error'  => 'Instagram media processing failed (' . $sc . '): ' . self::clip_err( (string) ( $js['status'] ?? '' ) ),
				];
			}
			if ( $cs < 200 || $cs >= 300 ) {
				return [
					'status' => 'failed',
					'error'  => 'Instagram status poll failed: ' . self::meta_error( $cs, $js ),
				];
			}
			self::sleep_s( 2 );
		}
		if ( ! $ready ) {
			return [
				'status' => 'failed',
				'error'  => 'Instagram Reel container did not finish processing in time.',
			];
		}

		// 4. Publish container.
		[ $c3, $j3 ] = self::http_full( 'POST', self::META_API . rawurlencode( $ig_user ) . '/media_publish', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( [ 'creation_id' => $container_id ] ),
		] );
		$media_id = (string) ( $j3['id'] ?? '' );
		if ( $c3 < 200 || $c3 >= 300 || $media_id === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Instagram media publish failed: ' . self::meta_error( $c3, $j3 ),
			];
		}

		// 5. Fetch live permalink (best-effort; numeric Graph IDs are not valid Reel shortcodes).
		$url = 'https://www.instagram.com/';
		[ $cp, $jp ] = self::http_full(
			'GET',
			self::META_API . rawurlencode( $media_id ) . '?fields=permalink',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $cp >= 200 && $cp < 300 && ! empty( $jp['permalink'] ) && self::is_https_url( $jp['permalink'] ) ) {
			$url = (string) $jp['permalink'];
		}

		return [
			'status'  => 'published',
			'id'      => $media_id,
			'url'     => $url,
			'message' => 'Published to Instagram Reels.',
		];
	}

	// ── Facebook Page Video (Graph Video API v21.0) ───────────────────────────

	private static function publish_facebook( array $media, array $secrets ) {
		$page_id = $secrets['FB_PAGE_ID'];
		$token   = $secrets['FB_PAGE_ACCESS_TOKEN'];
		$title   = self::clip_utf8( (string) ( $media['title'] ?? '' ), 255 );
		$desc    = self::clip_utf8( (string) ( $media['caption'] ?? $title ), 5000 );
		$bytes   = (string) ( $media['video_bytes'] ?? '' );
		$mime    = (string) ( $media['video_mime'] ?? 'video/mp4' );
		$name    = (string) ( $media['video_name'] ?? 'lyric-video.mp4' );

		$fields = [
			'title'       => $title,
			'description' => $desc,
		];
		$files = [
			'source' => [
				'filename' => $name,
				'mime'     => $mime,
				'bytes'    => $bytes,
			],
		];
		$thumb_bytes = (string) ( $media['thumb_bytes'] ?? '' );
		$thumb_mime  = (string) ( $media['thumb_mime'] ?? 'image/png' );
		if ( strlen( $thumb_bytes ) >= 64 ) {
			$ext = stripos( $thumb_mime, 'jpeg' ) !== false ? 'jpg' : 'png';
			$files['thumb'] = [
				'filename' => 'thumbnail.' . $ext,
				'mime'     => $thumb_mime,
				'bytes'    => $thumb_bytes,
			];
		}

		[ $boundary, $body ] = self::build_multipart( $fields, $files );
		[ $code, $j ] = self::http_full( 'POST', self::META_VIDEO_API . rawurlencode( $page_id ) . '/videos', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
				'Accept'        => 'application/json',
			],
			'body'    => $body,
			'timeout' => 120,
		] );
		$vid = (string) ( $j['id'] ?? '' );
		if ( $code < 200 || $code >= 300 || $vid === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Facebook video upload failed: ' . self::meta_error( $code, $j ),
			];
		}
		$url = ( ! empty( $j['permalink_url'] ) && self::is_https_url( $j['permalink_url'] ) )
			? (string) $j['permalink_url']
			: 'https://www.facebook.com/' . rawurlencode( $page_id ) . '/videos/' . rawurlencode( $vid ) . '/';

		return [
			'status'             => 'published',
			'id'                 => $vid,
			'url'                => $url,
			'thumbnail_uploaded' => isset( $files['thumb'] ),
			'message'            => 'Published to Facebook Page.',
		];
	}

	// ── X (API v2 chunked media upload + tweet) ───────────────────────────────

	private static function publish_x( array $media, array $secrets ) {
		$token = $secrets['X_PUBLISH_ACCESS_TOKEN'];
		$bytes = (string) ( $media['video_bytes'] ?? '' );
		$total = strlen( $bytes );
		$mime  = (string) ( $media['video_mime'] ?? 'video/mp4' );
		$name  = (string) ( $media['video_name'] ?? 'lyric-video.mp4' );
		$text  = self::clip_utf8( (string) ( $media['caption'] ?? $media['title'] ?? '' ), 280 );

		// 1. INIT
		[ $c1, $j1 ] = self::http_full( 'POST', self::X_API . 'media/upload/initialize', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( [
				'media_type'     => $mime,
				'total_bytes'    => $total,
				'media_category' => 'tweet_video',
			] ),
		] );
		$media_id = (string) ( $j1['data']['id'] ?? $j1['media_id_string'] ?? '' );
		if ( $c1 < 200 || $c1 >= 300 || $media_id === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'X media initialize failed: ' . self::x_error( $c1, $j1 ),
			];
		}

		// 2. APPEND chunks
		$seg = 0;
		for ( $off = 0; $off < $total; $off += self::X_CHUNK_BYTES ) {
			$chunk = substr( $bytes, $off, self::X_CHUNK_BYTES );
			[ $boundary, $body ] = self::build_multipart(
				[ 'segment_index' => (string) $seg ],
				[ 'media' => [ 'filename' => $name, 'mime' => $mime, 'bytes' => $chunk ] ]
			);
			[ $ca, $ja ] = self::http_full( 'POST', self::X_API . 'media/upload/' . rawurlencode( $media_id ) . '/append', [
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
				],
				'body'    => $body,
				'timeout' => 120,
			] );
			if ( $ca < 200 || $ca >= 300 ) {
				return [
					'status' => 'failed',
					'error'  => 'X media append failed (segment ' . $seg . '): ' . self::x_error( $ca, $ja ),
				];
			}
			$seg++;
		}

		// 3. FINALIZE
		[ $cf, $jf ] = self::http_full( 'POST', self::X_API . 'media/upload/' . rawurlencode( $media_id ) . '/finalize', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			],
		] );
		if ( $cf < 200 || $cf >= 300 ) {
			return [
				'status' => 'failed',
				'error'  => 'X media finalize failed: ' . self::x_error( $cf, $jf ),
			];
		}

		// 4. Optional STATUS polling if async video processing is pending/in_progress.
		$proc  = $jf['data']['processing_info'] ?? $jf['processing_info'] ?? null;
		$state = is_array( $proc ) ? (string) ( $proc['state'] ?? '' ) : '';
		for ( $i = 0; $i < self::MAX_POLLS && in_array( $state, [ 'pending', 'in_progress' ], true ); $i++ ) {
			$wait = min( 5, max( 1, (int) ( $proc['check_after_secs'] ?? 2 ) ) );
			self::sleep_s( $wait );
			[ $cs, $js ] = self::http_full(
				'GET',
				self::X_API . 'media/upload?command=STATUS&media_id=' . rawurlencode( $media_id ),
				[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
			);
			if ( $cs < 200 || $cs >= 300 ) {
				return [
					'status' => 'failed',
					'error'  => 'X media status check failed: ' . self::x_error( $cs, $js ),
				];
			}
			$proc  = $js['data']['processing_info'] ?? $js['processing_info'] ?? null;
			$state = is_array( $proc ) ? (string) ( $proc['state'] ?? 'succeeded' ) : 'succeeded';
		}
		if ( $state === 'failed' ) {
			$pe = (string) ( $proc['error']['message'] ?? 'processing failed' );
			return [
				'status' => 'failed',
				'error'  => 'X media processing failed: ' . self::clip_err( $pe ),
			];
		}
		if ( in_array( $state, [ 'pending', 'in_progress' ], true ) ) {
			return [
				'status' => 'failed',
				'error'  => 'X media did not finish processing in time.',
			];
		}

		// 5. Create post with attached video.
		[ $ct, $jt ] = self::http_full( 'POST', self::X_API . 'tweets', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( [
				'text'  => $text,
				'media' => [ 'media_ids' => [ $media_id ] ],
			] ),
		] );
		$tweet_id = (string) ( $jt['data']['id'] ?? '' );
		if ( $ct < 200 || $ct >= 300 || $tweet_id === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'X post creation failed: ' . self::x_error( $ct, $jt ),
			];
		}

		return [
			'status'  => 'published',
			'id'      => $tweet_id,
			'url'     => 'https://x.com/i/status/' . rawurlencode( $tweet_id ),
			'message' => 'Published to X.',
		];
	}

	// ── Bluesky (AT Protocol video upload + createRecord) ─────────────────────

	private static function publish_bsky( array $media, array $secrets, array &$extra_secrets = [] ) {
		$handle   = $secrets['BLUESKY_HANDLE'];
		$password = $secrets['BLUESKY_APP_PASSWORD'];
		$bytes    = (string) ( $media['video_bytes'] ?? '' );
		$mime     = (string) ( $media['video_mime'] ?? 'video/mp4' );
		$name     = (string) ( $media['video_name'] ?? 'lyric-video.mp4' );
		$title    = self::clip_utf8( (string) ( $media['title'] ?? '' ), 160 );
		$text     = self::clip_utf8( (string) ( $media['caption'] ?? $title ), 300 );

		// 1. Authenticate session.
		[ $c1, $j1 ] = self::http_full( 'POST', self::BSKY_PDS . 'com.atproto.server.createSession', [
			'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
			'body'    => wp_json_encode( [
				'identifier' => $handle,
				'password'   => $password,
			] ),
		] );
		$jwt             = (string) ( $j1['accessJwt'] ?? '' );
		$did             = (string) ( $j1['did'] ?? '' );
		$resolved_handle = (string) ( $j1['handle'] ?? $handle );
		if ( $jwt !== '' ) {
			$extra_secrets[] = $jwt;
		}
		if ( $c1 < 200 || $c1 >= 300 || $jwt === '' || $did === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Bluesky login failed: ' . self::bsky_error( $c1, $j1 ),
			];
		}

		// Resolve the user's PDS serviceEndpoint from didDoc (falling back to https://bsky.social if absent).
		$pds_endpoint = 'https://bsky.social';
		if ( isset( $j1['didDoc']['service'] ) && is_array( $j1['didDoc']['service'] ) ) {
			foreach ( $j1['didDoc']['service'] as $svc ) {
				if (
					is_array( $svc )
					&& ( (string) ( $svc['id'] ?? '' ) === '#atproto_pds' || (string) ( $svc['type'] ?? '' ) === 'AtprotoPersonalDataServer' )
					&& ! empty( $svc['serviceEndpoint'] )
					&& is_string( $svc['serviceEndpoint'] )
				) {
					$cand = rtrim( trim( $svc['serviceEndpoint'] ), '/' );
					if ( self::is_https_url( $cand ) ) {
						$pds_endpoint = $cand;
						break;
					}
				}
			}
		}
		$pds_host = strtolower( (string) parse_url( $pds_endpoint, PHP_URL_HOST ) );
		if ( $pds_host === '' ) {
			$pds_endpoint = 'https://bsky.social';
			$pds_host     = 'bsky.social';
		}
		$pds_xrpc = $pds_endpoint . '/xrpc/';

		// 2. Request service auth token for com.atproto.repo.uploadBlob targeting the user's PDS.
		$exp = time() + 1800;
		[ $c2, $j2 ] = self::http_full(
			'GET',
			$pds_xrpc . 'com.atproto.server.getServiceAuth?aud=' . rawurlencode( 'did:web:' . $pds_host ) . '&lxm=com.atproto.repo.uploadBlob&exp=' . $exp,
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $jwt, 'Accept' => 'application/json' ] ]
		);
		$svc_token = (string) ( $j2['token'] ?? '' );
		if ( $svc_token !== '' ) {
			$extra_secrets[] = $svc_token;
		}
		if ( $c2 < 200 || $c2 >= 300 || $svc_token === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Bluesky video service auth failed: ' . self::bsky_error( $c2, $j2 ),
			];
		}

		// 3. Upload video to Bluesky video service (HTTP 409 already_exists with jobStatus/jobId is reusable).
		$up_url = self::BSKY_VIDEO . 'app.bsky.video.uploadVideo?did=' . rawurlencode( $did ) . '&name=' . rawurlencode( $name );
		[ $c3, $j3 ] = self::http_full( 'POST', $up_url, [
			'headers' => [
				'Authorization'  => 'Bearer ' . $svc_token,
				'Content-Type'   => $mime,
				'Content-Length' => (string) strlen( $bytes ),
				'Accept'         => 'application/json',
			],
			'body'    => $bytes,
			'timeout' => 120,
		] );
		$is_already_exists = ( 409 === $c3 )
			&& is_array( $j3 )
			&& (
				( isset( $j3['jobStatus'] ) && is_array( $j3['jobStatus'] ) )
				|| ! empty( $j3['jobId'] )
			);
		if ( ( $c3 < 200 || $c3 >= 300 ) && ! $is_already_exists ) {
			return [
				'status' => 'failed',
				'error'  => 'Bluesky video upload failed: ' . self::bsky_error( $c3, $j3 ),
			];
		}

		$job    = is_array( $j3['jobStatus'] ?? null ) ? $j3['jobStatus'] : ( is_array( $j3 ) ? $j3 : [] );
		$job_id = (string) ( $job['jobId'] ?? ( is_array( $j3 ) ? ( $j3['jobId'] ?? '' ) : '' ) );
		$blob   = is_array( $job['blob'] ?? null ) ? $job['blob'] : null;
		$state  = (string) ( $job['state'] ?? '' );

		// 4. Poll job status until blob is ready (getJobStatus is unauthenticated; do not send uploadBlob-scoped JWT).
		for ( $i = 0; $i < self::MAX_POLLS && null === $blob && $job_id !== ''; $i++ ) {
			if ( $state === 'JOB_STATE_FAILED' ) {
				return [
					'status' => 'failed',
					'error'  => 'Bluesky video processing failed: ' . self::clip_err( (string) ( $job['error'] ?? $job['message'] ?? 'job failed' ) ),
				];
			}
			self::sleep_s( 2 );
			[ $cs, $js ] = self::http_full(
				'GET',
				self::BSKY_VIDEO . 'app.bsky.video.getJobStatus?jobId=' . rawurlencode( $job_id ),
				[ 'headers' => [ 'Accept' => 'application/json' ] ]
			);
			if ( $cs < 200 || $cs >= 300 ) {
				return [
					'status' => 'failed',
					'error'  => 'Bluesky video status check failed: ' . self::bsky_error( $cs, $js ),
				];
			}
			$job   = is_array( $js['jobStatus'] ?? null ) ? $js['jobStatus'] : ( is_array( $js ) ? $js : [] );
			$blob  = is_array( $job['blob'] ?? null ) ? $job['blob'] : null;
			$state = (string) ( $job['state'] ?? '' );
		}
		if ( null === $blob ) {
			return [
				'status' => 'failed',
				'error'  => 'Bluesky video job did not return a processed video blob.',
			];
		}

		// 5. Create post record with embedded video against the user's PDS.
		[ $c4, $j4 ] = self::http_full( 'POST', $pds_xrpc . 'com.atproto.repo.createRecord', [
			'headers' => [
				'Authorization' => 'Bearer ' . $jwt,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( [
				'repo'       => $did,
				'collection' => 'app.bsky.feed.post',
				'record'     => [
					'$type'     => 'app.bsky.feed.post',
					'text'      => $text,
					'createdAt' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'embed'     => [
						'$type' => 'app.bsky.embed.video',
						'video' => $blob,
						'alt'   => $title,
					],
				],
			] ),
		] );
		$uri = (string) ( $j4['uri'] ?? '' );
		if ( $c4 < 200 || $c4 >= 300 || $uri === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Bluesky post creation failed: ' . self::bsky_error( $c4, $j4 ),
			];
		}
		$parts = explode( '/', $uri );
		$rkey  = end( $parts );
		$url   = 'https://bsky.app/profile/' . rawurlencode( $resolved_handle ) . '/post/' . rawurlencode( (string) $rkey );

		return [
			'status'  => 'published',
			'id'      => $uri,
			'url'     => $url,
			'message' => 'Published to Bluesky.',
		];
	}

	// ── Transport & formatting helpers ────────────────────────────────────────

	private static function is_https_url( $url ) {
		$u = trim( (string) $url );
		return $u !== ''
			&& stripos( $u, 'https://' ) === 0
			&& (string) parse_url( $u, PHP_URL_HOST ) !== '';
	}

	/** [ code, decoded-json-or-null, raw, lowercase-headers ] — never throws. */
	public static function http_full( $method, $url, $args = [] ) {
		$hdrs = [];
		if ( is_callable( self::$http ) ) {
			$ans  = call_user_func( self::$http, $method, $url, $args );
			$code = (int) ( $ans[0] ?? 0 );
			$raw  = (string) ( $ans[1] ?? '' );
			if ( isset( $ans[2] ) && is_array( $ans[2] ) ) {
				foreach ( $ans[2] as $hk => $hv ) {
					$hdrs[ strtolower( (string) $hk ) ] = is_array( $hv ) ? (string) reset( $hv ) : (string) $hv;
				}
			}
		} elseif ( function_exists( 'wp_remote_request' ) ) {
			$res = wp_remote_request( $url, $args + [ 'method' => $method, 'timeout' => 60 ] );
			if ( is_wp_error( $res ) ) {
				return [ 0, null, $res->get_error_message(), [] ];
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = (string) wp_remote_retrieve_body( $res );
			$rh   = wp_remote_retrieve_headers( $res );
			if ( is_array( $rh ) || $rh instanceof \Traversable ) {
				foreach ( $rh as $hk => $hv ) {
					$hdrs[ strtolower( (string) $hk ) ] = is_array( $hv ) ? (string) reset( $hv ) : (string) $hv;
				}
			}
		} else {
			return [ 503, null, 'HTTP transport unavailable', [] ];
		}
		$json = json_decode( (string) $raw, true );
		return [ $code, is_array( $json ) ? $json : null, (string) $raw, $hdrs ];
	}

	private static function sleep_s( $seconds ) {
		$s = max( 0, (int) $seconds );
		if ( is_callable( self::$sleep_fn ) ) {
			call_user_func( self::$sleep_fn, $s );
		} elseif ( $s > 0 ) {
			sleep( $s );
		}
	}

	private static function build_multipart( array $fields, array $files ) {
		$boundary = 'aq_lv_' . bin2hex( random_bytes( 12 ) );
		$parts    = [];
		foreach ( $fields as $k => $v ) {
			$safe_k  = str_replace( [ '"', "\r", "\n" ], '', (string) $k );
			$parts[] = "--{$boundary}\r\n"
				. "Content-Disposition: form-data; name=\"{$safe_k}\"\r\n\r\n"
				. (string) $v . "\r\n";
		}
		foreach ( $files as $k => $f ) {
			$safe_k = str_replace( [ '"', "\r", "\n" ], '', (string) $k );
			$fname  = str_replace( [ '"', "\r", "\n" ], '', (string) ( $f['filename'] ?? 'file.bin' ) );
			$mime   = str_replace( [ "\r", "\n" ], '', (string) ( $f['mime'] ?? 'application/octet-stream' ) );
			$parts[] = "--{$boundary}\r\n"
				. "Content-Disposition: form-data; name=\"{$safe_k}\"; filename=\"{$fname}\"\r\n"
				. "Content-Type: {$mime}\r\n\r\n"
				. (string) ( $f['bytes'] ?? '' ) . "\r\n";
		}
		$parts[] = "--{$boundary}--\r\n";
		return [ $boundary, implode( '', $parts ) ];
	}

	private static function meta_error( $code, $j ) {
		$msg = (string) ( $j['error']['error_user_msg'] ?? $j['error']['message'] ?? '' );
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function x_error( $code, $j ) {
		$msg = (string) ( $j['detail'] ?? $j['title'] ?? $j['errors'][0]['message'] ?? $j['error'] ?? '' );
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function bsky_error( $code, $j ) {
		$msg = (string) ( $j['message'] ?? $j['error'] ?? '' );
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function clip_err( $s ) {
		$clean = trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
		return self::clip_utf8( $clean, 240 );
	}

	private static function clip_utf8( $s, $max ) {
		$s = (string) $s;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, (int) $max, 'UTF-8' );
		}
		return substr( $s, 0, (int) $max );
	}

	public static function scrub_secrets( $msg, array $secrets ) {
		$out = (string) $msg;
		foreach ( $secrets as $s ) {
			$s = (string) $s;
			if ( $s !== '' && strlen( $s ) >= 4 ) {
				$out = str_replace( $s, '[REDACTED]', $out );
			}
		}
		return $out;
	}
}
