<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Real server-side publishing to ArtaQuest's official social pages/channels (#349, #355, #450).
 *
 * Supported API platforms (ArtaQuest pages/channels ONLY — never @artafather YOUTUBE_LIVE_*
 * or personal accounts):
 *   - youtube / shorts : YouTube Data API v3 resumable upload using dedicated YOUTUBE_ARTAQUEST_*
 *   - instagram        : Instagram Graph API v25.0 Reels resumable upload + media_publish
 *                        (with optional Reels collaborator invite for the ArtaQuest author handle)
 *   - facebook         : Facebook Graph Video API v25.0 Page video upload (with optional thumbnail)
 *   - x                : X API v2 OAuth 2.0 refresh (offline.access + rotated token persistence) +
 *                        chunked media upload (INIT/APPEND/FINALIZE/STATUS) + POST /2/tweets
 *   - bsky             : AT Protocol session + PDS service auth + app.bsky.video.uploadVideo + createRecord
 *   - tiktok           : TikTok Content Posting API v2 (OAuth v2 token refresh + video/init + chunked PUT + status/fetch)
 *   - soundcloud       : SoundCloud POST /tracks multipart audio upload (with optional artwork)
 *   - linkedin         : LinkedIn organization-only Posts/Videos REST API (urn:li:organization:*)
 *   - threads          : Threads API container flow (create container, wait until FINISHED, publish)
 *                        for VIDEO (public video_url) and TEXT posts on the official ArtaQuest account
 *
 * Streaming & large media (#450):
 *   - Accepts either in-memory `video_bytes`/`audio_bytes` OR disk paths `video_path`/`audio_path`
 *     so >100 MiB master videos (up to 512 MiB) stream in chunks without PHP memory exhaustion.
 *
 * Author attribution & collaboration (#355):
 *   - Resolves the ArtaQuest author's per-platform handle (from explicit media overrides or the
 *     member's saved profile social links in AQ\Auth::socials() / aq_links user meta), falling back
 *     to their ArtaQuest @handle (user_nicename) when a platform-specific handle is not set.
 *   - Automatically includes the author @handle tag in every published post's caption/description
 *     while respecting platform character limits.
 *   - On Instagram Reels, sends a collaborator invite (`collaborators: [<handle>]`) alongside the
 *     caption tag so the author account can accept the collaboration, retrying cleanly without the
 *     collaborator parameter if Instagram rejects the invite.
 *
 * Security invariants:
 *   - Caller (AQ\LyricVideo::publish or distribution queue) enforces strict authorization.
 *   - Credentials are read exclusively from AQ\Secrets (or test seam), sent only in Authorization headers
 *     or POST request bodies (never query strings), and scrubbed (along with dynamically minted session/OAuth
 *     tokens and rotated refresh tokens) from every error string.
 *   - Never pretends app-only X_BEARER_TOKEN, read-only IG_ACCESS_TOKEN, or read-only LINKEDIN_ACCESS_TOKEN
 *     can publish, and never falls back to YOUTUBE_LIVE_* (@artafather).
 */
final class LyricVideoPublisher {

	const META_API               = 'https://graph.facebook.com/v25.0/';
	const META_VIDEO_API         = 'https://graph-video.facebook.com/v25.0/';
	const X_API                  = 'https://api.x.com/2/';
	const BSKY_PDS               = 'https://bsky.social/xrpc/';
	const BSKY_VIDEO             = 'https://video.bsky.app/xrpc/';
	const TIKTOK_API             = 'https://open.tiktokapis.com/v2/';
	const TIKTOK_VERIFY_PATH     = '/tiktokszd1SMiwZNtY1XF1sdnk3aZrbh5PzfiZ.txt';
	const TIKTOK_VERIFY_TOKEN    = 'tiktok-developers-site-verification=szd1SMiwZNtY1XF1sdnk3aZrbh5PzfiZ';
	const SOUNDCLOUD_API         = 'https://api.soundcloud.com/';
	const SOUNDCLOUD_OAUTH       = 'https://secure.soundcloud.com/oauth/token';
	const SOUNDCLOUD_LOCK_OPTION = 'aq_sc_oauth_refresh_lock';
	const SOUNDCLOUD_LOCK_TTL    = 30;
	const LINKEDIN_API           = 'https://api.linkedin.com/rest/';
	const LINKEDIN_VERSION       = '202611';
	const THREADS_API            = 'https://graph.threads.com/v1.0/';
	const THREADS_TEXT_MAX       = 500;
	const X_CHUNK_BYTES          = 4194304;  // 4 MiB per X APPEND chunk
	const TIKTOK_CHUNK_BYTES     = 10485760; // 10 MiB per TikTok upload chunk
	const TIKTOK_MIN_CHUNK_BYTES = 5242880;  // 5 MiB minimum trailing chunk before merge
	const MAX_POLLS              = 6;

	/** Map publisher platform keys to AQ\Auth::LINKS keys. */
	const AUTHOR_LINK_KEYS = [
		'youtube'    => 'youtube',
		'shorts'     => 'youtube',
		'instagram'  => 'instagram',
		'facebook'   => 'facebook',
		'x'          => 'x',
		'bsky'       => 'bluesky',
		'tiktok'     => 'tiktok',
		'soundcloud' => 'soundcloud',
		'linkedin'   => 'linkedin',
		'threads'    => 'threads',
	];

	/** Test seam: callable( $method, $url, $args ) => [ code, body, headers? ]. Null in production. */
	public static $http = null;

	/** Test seam: callable( $seconds ) => void. Null in production (uses sleep()). */
	public static $sleep_fn = null;

	/** Test seam: callable( $name, $value ) => bool. Null in production (uses AQ\Vault::set()). */
	public static $persist_secret = null;

	/** Test seam: callable( $user_id, $platform ) => string|array{handle?:string,aq_handle?:string}. Null in production. */
	public static $author_resolver = null;

	/**
	 * Build the HTTP response for the TikTok Developer URL prefix verification file (#437),
	 * or return null when the request does not match.
	 *
	 * @param string $request_uri Raw REQUEST_URI (may include query string).
	 * @param string $method      HTTP method (GET or HEAD).
	 * @return array{status:int,headers:array<string,string>,body:string}|null
	 */
	public static function tiktok_verification_response( $request_uri, $method = 'GET' ) {
		$verb = strtoupper( trim( (string) $method ) );
		if ( $verb !== 'GET' && $verb !== 'HEAD' ) {
			return null;
		}
		$path = function_exists( 'wp_parse_url' )
			? (string) wp_parse_url( (string) $request_uri, PHP_URL_PATH )
			: (string) parse_url( (string) $request_uri, PHP_URL_PATH );
		if ( $path !== self::TIKTOK_VERIFY_PATH ) {
			return null;
		}
		return [
			'status'  => 200,
			'headers' => [
				'Content-Type'           => 'text/plain; charset=utf-8',
				'Cache-Control'          => 'public, max-age=3600',
				'X-Content-Type-Options' => 'nosniff',
			],
			'body' => $verb === 'HEAD' ? '' : self::TIKTOK_VERIFY_TOKEN,
		];
	}

	/**
	 * Serve the TikTok Developer URL prefix verification file at the site root (#437).
	 * Hooked on `init` priority 0 before WordPress would 404 the path.
	 */
	public static function maybe_serve_tiktok_verification() {
		$uri    = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$method = (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
		if ( function_exists( 'wp_unslash' ) ) {
			$uri    = (string) wp_unslash( $uri );
			$method = (string) wp_unslash( $method );
		}
		$resp = self::tiktok_verification_response( $uri, $method );
		if ( null === $resp ) {
			return;
		}
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		if ( function_exists( 'status_header' ) ) {
			status_header( (int) $resp['status'] );
		} else {
			http_response_code( (int) $resp['status'] );
		}
		foreach ( $resp['headers'] as $hk => $hv ) {
			header( $hk . ': ' . $hv );
		}
		echo $resp['body'];
		exit;
	}

	/** Check whether a platform has all required posting credentials configured. */
	public static function is_configured( $platform, callable $get_secret ) {
		$has = static function ( $name ) use ( $get_secret ) {
			return trim( (string) $get_secret( $name ) ) !== '';
		};
		switch ( $platform ) {
			case 'youtube':
			case 'shorts':
				return $has( 'YOUTUBE_ARTAQUEST_CLIENT_ID' )
					&& $has( 'YOUTUBE_ARTAQUEST_CLIENT_SECRET' )
					&& $has( 'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' );
			case 'instagram':
				return $has( 'IG_PUBLISH_ACCESS_TOKEN' ) && $has( 'IG_USER_ID' );
			case 'facebook':
				return $has( 'FB_PAGE_ID' ) && $has( 'FB_PAGE_ACCESS_TOKEN' );
			case 'x':
				return ( $has( 'X_PUBLISH_REFRESH_TOKEN' ) && $has( 'X_PUBLISH_CLIENT_ID' ) )
					|| $has( 'X_PUBLISH_ACCESS_TOKEN' );
			case 'bsky':
				return $has( 'BLUESKY_HANDLE' ) && $has( 'BLUESKY_APP_PASSWORD' );
			case 'tiktok':
				return $has( 'TIKTOK_ACCESS_TOKEN' )
					|| ( $has( 'TIKTOK_REFRESH_TOKEN' ) && $has( 'TIKTOK_CLIENT_KEY' ) && $has( 'TIKTOK_CLIENT_SECRET' ) );
			case 'soundcloud':
				return $has( 'SOUNDCLOUD_ACCESS_TOKEN' )
					|| ( $has( 'SOUNDCLOUD_REFRESH_TOKEN' ) && $has( 'SOUNDCLOUD_CLIENT_ID' ) && $has( 'SOUNDCLOUD_CLIENT_SECRET' ) );
			case 'linkedin':
				return $has( 'LINKEDIN_PUBLISH_ACCESS_TOKEN' ) && $has( 'LINKEDIN_ORG_URN' );
			case 'threads':
				return $has( 'THREADS_ACCESS_TOKEN' ) && $has( 'THREADS_USER_ID' );
			default:
				return false;
		}
	}

	/** List the required secret names for a supported API platform. */
	public static function required_secrets( $platform ) {
		switch ( $platform ) {
			case 'youtube':
			case 'shorts':
				return [ 'YOUTUBE_ARTAQUEST_CLIENT_ID', 'YOUTUBE_ARTAQUEST_CLIENT_SECRET', 'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' ];
			case 'instagram':
				return [ 'IG_PUBLISH_ACCESS_TOKEN', 'IG_USER_ID' ];
			case 'facebook':
				return [ 'FB_PAGE_ID', 'FB_PAGE_ACCESS_TOKEN' ];
			case 'x':
				return [ 'X_PUBLISH_REFRESH_TOKEN', 'X_PUBLISH_CLIENT_ID' ];
			case 'bsky':
				return [ 'BLUESKY_HANDLE', 'BLUESKY_APP_PASSWORD' ];
			case 'tiktok':
				return [ 'TIKTOK_ACCESS_TOKEN' ];
			case 'soundcloud':
				return [ 'SOUNDCLOUD_ACCESS_TOKEN' ];
			case 'linkedin':
				return [ 'LINKEDIN_PUBLISH_ACCESS_TOKEN', 'LINKEDIN_ORG_URN' ];
			case 'threads':
				return [ 'THREADS_ACCESS_TOKEN', 'THREADS_USER_ID' ];
			default:
				return [];
		}
	}

	/** Whether a platform supports server-side API publishing. */
	public static function is_api_platform( $platform ) {
		return in_array(
			$platform,
			[ 'youtube', 'shorts', 'instagram', 'facebook', 'x', 'bsky', 'tiktok', 'soundcloud', 'linkedin', 'threads' ],
			true
		);
	}

	/** Default launch URL for a platform. */
	private static function default_launch_url( $platform ) {
		if ( class_exists( '\\AQ\\LyricVideo' ) && isset( LyricVideo::PLATFORMS[ $platform ]['launchUrl'] ) ) {
			return (string) LyricVideo::PLATFORMS[ $platform ]['launchUrl'];
		}
		if ( $platform === 'linkedin' ) {
			return 'https://www.linkedin.com/';
		}
		if ( $platform === 'threads' ) {
			return 'https://www.threads.net/';
		}
		return '';
	}

	/**
	 * Resolve the ArtaQuest author's bare handle (no leading '@') for a target platform.
	 *
	 * Precedence:
	 *   1. $media['author_handles'][ $platform ] or $media['author_handles'][ $link_key ]
	 *   2. $media['author_handle']
	 *   3. Platform-specific handle stored on the author's ArtaQuest profile (AQ\Auth::socials / aq_links)
	 *      or $author_resolver test seam
	 *   4. Fallback to the author's ArtaQuest @handle ($media['author_aq_handle'] or WP user_nicename)
	 */
	public static function resolve_author_handle( $platform, array $media ) {
		$link_key = self::AUTHOR_LINK_KEYS[ $platform ] ?? (string) $platform;

		if ( isset( $media['author_handles'] ) && is_array( $media['author_handles'] ) ) {
			foreach ( array_unique( [ (string) $platform, $link_key ] ) as $k ) {
				if ( isset( $media['author_handles'][ $k ] ) ) {
					$cand = self::sanitize_author_handle( $media['author_handles'][ $k ], $platform );
					if ( $cand !== '' ) {
						return $cand;
					}
				}
			}
		}

		if ( isset( $media['author_handle'] ) ) {
			$cand = self::sanitize_author_handle( $media['author_handle'], $platform );
			if ( $cand !== '' ) {
				return $cand;
			}
		}

		$uid = (int) ( $media['author_id'] ?? $media['creator_id'] ?? 0 );
		if ( $uid <= 0 && empty( $media['author_aq_handle'] ) && function_exists( 'get_current_user_id' ) ) {
			$uid = (int) get_current_user_id();
		}

		$seam_aq_fallback = '';
		if ( $uid > 0 ) {
			if ( is_callable( self::$author_resolver ) ) {
				$resolved = call_user_func( self::$author_resolver, $uid, (string) $platform );
				if ( is_string( $resolved ) ) {
					$cand = self::sanitize_author_handle( $resolved, $platform );
					if ( $cand !== '' ) {
						return $cand;
					}
				} elseif ( is_array( $resolved ) ) {
					if ( isset( $resolved['handle'] ) ) {
						$cand = self::sanitize_author_handle( $resolved['handle'], $platform );
						if ( $cand !== '' ) {
							return $cand;
						}
					}
					if ( isset( $resolved['aq_handle'] ) ) {
						$seam_aq_fallback = (string) $resolved['aq_handle'];
					}
				}
			} elseif ( function_exists( 'get_user_meta' ) ) {
				$found = '';
				if ( class_exists( '\\AQ\\Auth' ) && method_exists( '\\AQ\\Auth', 'socials' ) ) {
					$socials = Auth::socials( $uid );
					if ( is_array( $socials ) ) {
						foreach ( $socials as $row ) {
							if ( is_array( $row ) && ( (string) ( $row['key'] ?? '' ) ) === $link_key ) {
								$found = (string) ( $row['handle'] ?? '' );
								break;
							}
						}
					}
				}
				if ( $found === '' ) {
					$raw_links = get_user_meta( $uid, 'aq_links', true );
					$links     = is_string( $raw_links ) ? json_decode( $raw_links, true ) : ( is_array( $raw_links ) ? $raw_links : [] );
					if ( is_array( $links ) && isset( $links[ $link_key ] ) ) {
						$found = (string) $links[ $link_key ];
					}
				}
				$cand = self::sanitize_author_handle( $found, $platform );
				if ( $cand !== '' ) {
					return $cand;
				}
			}
		}

		foreach ( [ (string) ( $media['author_aq_handle'] ?? '' ), $seam_aq_fallback ] as $aq_raw ) {
			$cand = self::sanitize_author_handle( $aq_raw, '' );
			if ( $cand !== '' ) {
				return $cand;
			}
		}

		if ( $uid > 0 && function_exists( 'get_userdata' ) ) {
			$u = get_userdata( $uid );
			if ( is_object( $u ) && ! empty( $u->user_nicename ) ) {
				$cand = self::sanitize_author_handle( (string) $u->user_nicename, '' );
				if ( $cand !== '' ) {
					return $cand;
				}
			}
		}

		return '';
	}

	/**
	 * Append the author's @handle tag to a post caption/description without duplicating it
	 * and while preserving the tag under strict platform character limits.
	 */
	public static function apply_author_tag( $text, $author_tag, $max_chars ) {
		$text       = trim( (string) $text );
		$author_tag = trim( (string) $author_tag );
		$max_chars  = max( 1, (int) $max_chars );

		if ( $author_tag === '' ) {
			return self::clip_utf8( $text, $max_chars );
		}

		$pattern = '/(?<![A-Za-z0-9._-])' . preg_quote( $author_tag, '/' ) . '(?![A-Za-z0-9._-])/i';
		if ( $text !== '' && preg_match( $pattern, $text ) ) {
			$clipped = self::clip_utf8( $text, $max_chars );
			if ( preg_match( $pattern, $clipped ) ) {
				return $clipped;
			}
		}

		if ( $text === '' ) {
			return self::clip_utf8( $author_tag, $max_chars );
		}

		$suffix = ' ' . $author_tag;
		$avail  = $max_chars - self::utf8_len( $suffix );
		if ( $avail <= 0 ) {
			return self::clip_utf8( $author_tag, $max_chars );
		}

		$body = rtrim( self::clip_utf8( $text, $avail ) );
		return $body !== '' ? ( $body . $suffix ) : self::clip_utf8( $author_tag, $max_chars );
	}

	/** Sanitize a bare platform or ArtaQuest handle (without leading '@'). */
	private static function sanitize_author_handle( $raw, $platform = '' ) {
		$h = ltrim( trim( (string) $raw ), '@' );
		if ( $h === '' || strpos( $h, '://' ) !== false || strpos( $h, '/' ) !== false || preg_match( '/\s/', $h ) ) {
			return '';
		}
		if ( ( $platform === 'youtube' || $platform === 'shorts' ) && preg_match( '/^UC[A-Za-z0-9_-]{22}$/', $h ) ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z0-9._-]{1,64}$/', $h ) ) {
			return '';
		}
		return $h;
	}

	/**
	 * Publish rendered media to one official ArtaQuest platform account.
	 *
	 * @param string   $platform   Platform key (youtube|shorts|instagram|facebook|x|bsky|tiktok|soundcloud|linkedin|threads).
	 * @param array    $media      [ video_bytes, video_path, video_size, video_mime, video_name,
	 *                               audio_bytes, audio_path, audio_size, audio_mime, audio_name,
	 *                               thumb_bytes, thumb_mime, title, caption, privacy, url,
	 *                               creator_id, author_id, author_handle, author_handles, author_aq_handle,
	 *                               invite_collaborator ]
	 * @param callable $get_secret Secret resolver fn( string $name ): string
	 * @return array   Structured per-platform result.
	 */
	public static function publish( $platform, array $media, callable $get_secret ) {
		$launch_url = self::default_launch_url( $platform );
		if ( ! self::is_api_platform( $platform ) ) {
			return [
				'status'    => 'local_export_required',
				'mode'      => 'local_export',
				'launchUrl' => $launch_url,
				'message'   => 'This platform uses local video + release bundle export.',
			];
		}

		$missing = [];
		$secrets = [];

		if ( $platform === 'x' ) {
			$refresh = trim( (string) $get_secret( 'X_PUBLISH_REFRESH_TOKEN' ) );
			$cid     = trim( (string) $get_secret( 'X_PUBLISH_CLIENT_ID' ) );
			$csec    = trim( (string) $get_secret( 'X_PUBLISH_CLIENT_SECRET' ) );
			$access  = trim( (string) $get_secret( 'X_PUBLISH_ACCESS_TOKEN' ) );

			if ( $refresh !== '' && $cid !== '' ) {
				$secrets['X_PUBLISH_REFRESH_TOKEN'] = $refresh;
				$secrets['X_PUBLISH_CLIENT_ID']     = $cid;
				if ( $csec !== '' ) {
					$secrets['X_PUBLISH_CLIENT_SECRET'] = $csec;
				}
				if ( $access !== '' ) {
					$secrets['X_PUBLISH_ACCESS_TOKEN'] = $access;
				}
			} elseif ( $access !== '' ) {
				$secrets['X_PUBLISH_ACCESS_TOKEN'] = $access;
			} else {
				if ( $refresh === '' ) { $missing[] = 'X_PUBLISH_REFRESH_TOKEN'; }
				if ( $cid === '' ) { $missing[] = 'X_PUBLISH_CLIENT_ID'; }
			}
		} elseif ( $platform === 'tiktok' ) {
			$access            = trim( (string) $get_secret( 'TIKTOK_ACCESS_TOKEN' ) );
			$ckey              = trim( (string) $get_secret( 'TIKTOK_CLIENT_KEY' ) );
			$csec              = trim( (string) $get_secret( 'TIKTOK_CLIENT_SECRET' ) );
			$refresh           = trim( (string) $get_secret( 'TIKTOK_REFRESH_TOKEN' ) );
			$has_refresh_triad = ( $refresh !== '' && $ckey !== '' && $csec !== '' );

			if ( $access !== '' ) {
				$secrets['TIKTOK_ACCESS_TOKEN'] = $access;
			}
			if ( $has_refresh_triad ) {
				$secrets['TIKTOK_CLIENT_KEY']    = $ckey;
				$secrets['TIKTOK_CLIENT_SECRET'] = $csec;
				$secrets['TIKTOK_REFRESH_TOKEN'] = $refresh;
			}
			if ( $access === '' && ! $has_refresh_triad ) {
				$missing[] = 'TIKTOK_ACCESS_TOKEN';
			}
		} elseif ( $platform === 'soundcloud' ) {
			$access            = trim( (string) $get_secret( 'SOUNDCLOUD_ACCESS_TOKEN' ) );
			$cid               = trim( (string) $get_secret( 'SOUNDCLOUD_CLIENT_ID' ) );
			$csec              = trim( (string) $get_secret( 'SOUNDCLOUD_CLIENT_SECRET' ) );
			$refresh           = trim( (string) $get_secret( 'SOUNDCLOUD_REFRESH_TOKEN' ) );
			$has_refresh_triad = ( $refresh !== '' && $cid !== '' && $csec !== '' );

			if ( $access !== '' ) {
				$secrets['SOUNDCLOUD_ACCESS_TOKEN'] = $access;
			}
			if ( $has_refresh_triad ) {
				$secrets['SOUNDCLOUD_CLIENT_ID']     = $cid;
				$secrets['SOUNDCLOUD_CLIENT_SECRET'] = $csec;
				$secrets['SOUNDCLOUD_REFRESH_TOKEN'] = $refresh;
			}
			if ( $access === '' && ! $has_refresh_triad ) {
				$missing[] = 'SOUNDCLOUD_ACCESS_TOKEN';
			}
		} else {
			foreach ( self::required_secrets( $platform ) as $name ) {
				$val = trim( (string) $get_secret( $name ) );
				if ( $val === '' ) {
					$missing[] = $name;
				} else {
					$secrets[ $name ] = $val;
				}
			}
		}

		if ( ! empty( $missing ) ) {
			return [
				'status'    => 'not_connected',
				'mode'      => 'server_api',
				'launchUrl' => $launch_url,
				'missing'   => $missing,
				'error'     => 'Not connected: missing ' . implode( ', ', $missing ) . ' in AQ Security vault.',
			];
		}

		$bare_author = self::resolve_author_handle( $platform, $media );
		$author_tag  = $bare_author !== '' ? '@' . $bare_author : '';

		$extra_secrets = [];
		try {
			switch ( $platform ) {
				case 'youtube':
				case 'shorts':
					$res = self::publish_youtube( $platform, $media, $secrets, $extra_secrets, $author_tag );
					break;
				case 'instagram':
					$res = self::publish_instagram( $media, $secrets, $author_tag, $bare_author );
					break;
				case 'facebook':
					$res = self::publish_facebook( $media, $secrets, $author_tag );
					break;
				case 'x':
					$res = self::publish_x( $media, $secrets, $extra_secrets, $author_tag );
					break;
				case 'bsky':
					$res = self::publish_bsky( $media, $secrets, $extra_secrets, $author_tag );
					break;
				case 'tiktok':
					$res = self::publish_tiktok( $media, $secrets, $extra_secrets, $author_tag );
					break;
				case 'soundcloud':
					$res = self::publish_soundcloud( $media, $secrets, $extra_secrets, $author_tag );
					break;
				case 'linkedin':
					$res = self::publish_linkedin( $media, $secrets, $author_tag );
					break;
				case 'threads':
					$res = self::publish_threads( $media, $secrets, $author_tag );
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
		if ( isset( $res['collaborator_error'] ) ) {
			$res['collaborator_error'] = self::scrub_secrets( (string) $res['collaborator_error'], $all_secrets );
		}
		if ( ( $res['status'] ?? '' ) === 'published' && $author_tag !== '' ) {
			$res['author_tag'] = $author_tag;
			if ( ! isset( $res['collaborator_status'] ) && ( $media['invite_collaborator'] ?? true ) !== false ) {
				$res['collaborator_status'] = 'unsupported';
			}
		}
		$res['mode']      = 'server_api';
		$res['launchUrl'] = $res['url'] ?? $launch_url;
		return $res;
	}

	// ── Media source & streaming helpers (#450) ───────────────────────────────

	/**
	 * Resolve either in-memory bytes (`video_bytes`/`audio_bytes`) or a readable file path
	 * (`video_path`/`audio_path`) so large >100 MiB uploads stream in chunks without OOM.
	 *
	 * @return array{path:string,bytes:?string,size:int}
	 */
	private static function media_source( array $media, $prefix ) {
		if ( isset( $media[ $prefix . '_bytes' ] ) && is_string( $media[ $prefix . '_bytes' ] ) && $media[ $prefix . '_bytes' ] !== '' ) {
			return [
				'path'  => '',
				'bytes' => $media[ $prefix . '_bytes' ],
				'size'  => strlen( $media[ $prefix . '_bytes' ] ),
			];
		}
		$path = trim( (string) ( $media[ $prefix . '_path' ] ?? '' ) );
		if ( $path !== '' && is_file( $path ) && is_readable( $path ) ) {
			$size = @filesize( $path );
			if ( $size !== false && $size > 0 ) {
				return [
					'path'  => $path,
					'bytes' => null,
					'size'  => (int) $size,
				];
			}
		}
		return [
			'path'  => '',
			'bytes' => '',
			'size'  => 0,
		];
	}

	/** Read a byte slice from an in-memory buffer or disk file without loading the entire file. */
	private static function read_media_slice( array $src, $offset, $length ) {
		$offset = max( 0, (int) $offset );
		$length = max( 0, (int) $length );
		if ( $length === 0 ) {
			return '';
		}
		if ( $src['bytes'] !== null ) {
			return substr( $src['bytes'], $offset, $length );
		}
		$fh = @fopen( $src['path'], 'rb' );
		if ( ! is_resource( $fh ) ) {
			return '';
		}
		try {
			if ( fseek( $fh, $offset ) !== 0 ) {
				return '';
			}
			$buf = '';
			while ( strlen( $buf ) < $length && ! feof( $fh ) ) {
				$chunk = fread( $fh, min( 1048576, $length - strlen( $buf ) ) );
				if ( $chunk === false || $chunk === '' ) {
					break;
				}
				$buf .= $chunk;
			}
			return $buf;
		} finally {
			fclose( $fh );
		}
	}

	/**
	 * Stream a local file as a raw binary request body via cURL `CURLOPT_INFILE`,
	 * falling back to `http_full()` when a test `$http` seam is active or cURL is unavailable.
	 */
	private static function http_stream_file( $method, $url, $file_path, $file_size, array $headers, $timeout = 300 ) {
		if ( is_callable( self::$http ) || ! function_exists( 'curl_init' ) ) {
			$bytes = (string) @file_get_contents( $file_path );
			return self::http_full( $method, $url, [
				'headers' => $headers,
				'body'    => $bytes,
				'timeout' => $timeout,
			] );
		}
		$fh = @fopen( $file_path, 'rb' );
		if ( ! is_resource( $fh ) ) {
			return [ 0, null, 'Could not open local media file for streaming.', [] ];
		}
		$ch   = curl_init( $url );
		$hdrs = [];
		try {
			$curl_headers = [ 'Expect:' ];
			foreach ( $headers as $hk => $hv ) {
				$curl_headers[] = $hk . ': ' . $hv;
			}
			curl_setopt_array( $ch, [
				CURLOPT_CUSTOMREQUEST  => strtoupper( (string) $method ),
				CURLOPT_UPLOAD         => true,
				CURLOPT_INFILE         => $fh,
				CURLOPT_INFILESIZE     => (int) $file_size,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => (int) $timeout,
				CURLOPT_HTTPHEADER     => $curl_headers,
				CURLOPT_HEADERFUNCTION => static function ( $c, $line ) use ( &$hdrs ) {
					$pos = strpos( $line, ':' );
					if ( $pos !== false ) {
						$k          = strtolower( trim( substr( $line, 0, $pos ) ) );
						$v          = trim( substr( $line, $pos + 1 ) );
						$hdrs[ $k ] = $v;
					}
					return strlen( $line );
				},
			] );
			$raw = curl_exec( $ch );
			if ( $raw === false ) {
				return [ 0, null, (string) curl_error( $ch ), $hdrs ];
			}
			$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$json = json_decode( (string) $raw, true );
			return [ $code, is_array( $json ) ? $json : null, (string) $raw, $hdrs ];
		} finally {
			curl_close( $ch );
			fclose( $fh );
		}
	}

	/**
	 * Stream a multipart/form-data POST with disk-backed `CURLFile` entries, falling back to
	 * `build_multipart()` + `http_full()` when a test `$http` seam is active or cURL is unavailable.
	 */
	private static function http_stream_multipart( $url, array $fields, array $file_specs, array $headers, $timeout = 300 ) {
		if ( is_callable( self::$http ) || ! function_exists( 'curl_init' ) || ! class_exists( '\\CURLFile' ) ) {
			$mem_files = [];
			foreach ( $file_specs as $k => $f ) {
				$bytes = isset( $f['bytes'] )
					? (string) $f['bytes']
					: ( ! empty( $f['path'] ) ? (string) @file_get_contents( (string) $f['path'] ) : '' );
				$mem_files[ $k ] = [
					'filename' => (string) ( $f['filename'] ?? 'file.bin' ),
					'mime'     => (string) ( $f['mime'] ?? 'application/octet-stream' ),
					'bytes'    => $bytes,
				];
			}
			[ $boundary, $body ] = self::build_multipart( $fields, $mem_files );
			return self::http_full( 'POST', $url, [
				'headers' => $headers + [ 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ],
				'body'    => $body,
				'timeout' => $timeout,
			] );
		}

		$post      = $fields;
		$tmp_files = [];
		$ch        = curl_init( $url );
		$hdrs      = [];
		try {
			foreach ( $file_specs as $k => $f ) {
				$fname = (string) ( $f['filename'] ?? 'file.bin' );
				$mime  = (string) ( $f['mime'] ?? 'application/octet-stream' );
				if ( ! empty( $f['path'] ) && is_file( (string) $f['path'] ) ) {
					$post[ $k ] = new \CURLFile( (string) $f['path'], $mime, $fname );
				} elseif ( isset( $f['bytes'] ) ) {
					if ( class_exists( '\\CURLStringFile' ) ) {
						$post[ $k ] = new \CURLStringFile( (string) $f['bytes'], $fname, $mime );
					} else {
						$tmp = tempnam( sys_get_temp_dir(), 'aq_mp_' );
						if ( is_string( $tmp ) ) {
							@file_put_contents( $tmp, (string) $f['bytes'] );
							$tmp_files[] = $tmp;
							$post[ $k ]  = new \CURLFile( $tmp, $mime, $fname );
						}
					}
				}
			}
			$curl_headers = [ 'Expect:' ];
			foreach ( $headers as $hk => $hv ) {
				if ( strtolower( (string) $hk ) === 'content-type' ) {
					continue;
				}
				$curl_headers[] = $hk . ': ' . $hv;
			}
			curl_setopt_array( $ch, [
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $post,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => (int) $timeout,
				CURLOPT_HTTPHEADER     => $curl_headers,
				CURLOPT_HEADERFUNCTION => static function ( $c, $line ) use ( &$hdrs ) {
					$pos = strpos( $line, ':' );
					if ( $pos !== false ) {
						$k          = strtolower( trim( substr( $line, 0, $pos ) ) );
						$v          = trim( substr( $line, $pos + 1 ) );
						$hdrs[ $k ] = $v;
					}
					return strlen( $line );
				},
			] );
			$raw = curl_exec( $ch );
			if ( $raw === false ) {
				return [ 0, null, (string) curl_error( $ch ), $hdrs ];
			}
			$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$json = json_decode( (string) $raw, true );
			return [ $code, is_array( $json ) ? $json : null, (string) $raw, $hdrs ];
		} finally {
			curl_close( $ch );
			foreach ( $tmp_files as $tf ) {
				@unlink( $tf );
			}
		}
	}

	/**
	 * Build optimized per-platform copy/metadata/thread via AQ\ReleaseCopy when the
	 * `$media` payload carries release metadata (#451); returns null for legacy minimal payloads.
	 */
	private static function prepare_platform_copy( $platform, array $media, $author_tag = '' ) {
		if ( ! class_exists( '\\AQ\\ReleaseCopy' ) ) {
			return null;
		}
		return ReleaseCopy::build_share_caption( (string) $platform, $media, (string) $author_tag );
	}

	// ── YouTube / YouTube Shorts (official ArtaQuest channel ONLY, never @artafather) ──

	private static function publish_youtube( $platform, array $media, array $secrets, array &$extra_secrets = [], $author_tag = '' ) {
		$prev_http = CastLive::$http;
		if ( is_callable( self::$http ) && null === CastLive::$http ) {
			CastLive::$http = self::$http;
		}
		try {
			// 1. Exchange ArtaQuest channel refresh token via CastLive::TOKEN_URL + CastLive::http().
			[ $tc, $tj ] = CastLive::http( 'POST', CastLive::TOKEN_URL, [
				'body' => [
					'client_id'     => $secrets['YOUTUBE_ARTAQUEST_CLIENT_ID'],
					'client_secret' => $secrets['YOUTUBE_ARTAQUEST_CLIENT_SECRET'],
					'refresh_token' => $secrets['YOUTUBE_ARTAQUEST_REFRESH_TOKEN'],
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

			$copy = self::prepare_platform_copy( $platform, $media, $author_tag );
			if ( is_array( $copy ) ) {
				$title = (string) $copy['title'];
				$desc  = (string) $copy['text'];
			} else {
				$title = (string) ( $media['title'] ?? '' );
				if ( $platform === 'shorts' && stripos( $title, '#shorts' ) === false ) {
					$title = CastLive::yt_text( $title, 92 ) . ' #Shorts';
				} else {
					$title = CastLive::yt_text( $title, 100 );
				}
				$desc = self::apply_author_tag( CastLive::yt_text( (string) ( $media['caption'] ?? $title ), 5000 ), $author_tag, 5000 );
			}
			$privacy = (string) ( $media['privacy'] ?? 'unlisted' );
			if ( ! in_array( $privacy, CastLive::PRIVACIES, true ) ) {
				$privacy = 'unlisted';
			}

			$vsrc  = self::media_source( $media, 'video' );
			$total = $vsrc['size'];
			if ( $total <= 0 ) {
				return [
					'status' => 'failed',
					'error'  => 'YouTube publish requires rendered video media.',
				];
			}
			$mime = (string) ( $media['video_mime'] ?? 'video/mp4' );

			$snippet = [
				'title'       => $title,
				'description' => $desc,
				'categoryId'  => is_array( $copy ) ? (string) ( $copy['category_id'] ?? '10' ) : '10', // Music
			];
			if ( is_array( $copy ) ) {
				if ( ! empty( $copy['tags'] ) && is_array( $copy['tags'] ) ) {
					$snippet['tags'] = array_values( $copy['tags'] );
				}
				$lang_code = trim( (string) ( $copy['default_language'] ?? '' ) );
				if ( $lang_code !== '' ) {
					$snippet['defaultLanguage']      = $lang_code;
					$snippet['defaultAudioLanguage'] = $lang_code;
				}
			}

			$metadata = [
				'snippet' => $snippet,
				'status'  => [
					'privacyStatus'           => $privacy,
					'selfDeclaredMadeForKids' => false,
					'containsSyntheticMedia'  => ! empty( $media['ai_generated'] ),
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
				$chunk = self::read_media_slice( $vsrc, $off, $end - $off + 1 );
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

	// ── Instagram Reels (Graph API v25.0 resumable upload + Reels Collab) ────

	private static function publish_instagram( array $media, array $secrets, $author_tag = '', $bare_author = '' ) {
		$token   = $secrets['IG_PUBLISH_ACCESS_TOKEN'];
		$ig_user = $secrets['IG_USER_ID'];
		$vsrc    = self::media_source( $media, 'video' );
		if ( $vsrc['size'] <= 0 ) {
			return [
				'status' => 'failed',
				'error'  => 'Instagram publish requires rendered video media.',
			];
		}
		$copy    = self::prepare_platform_copy( 'instagram', $media, $author_tag );
		$caption = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $media['title'] ?? '' ), $author_tag, 2200 );

		// 1. Initialize resumable Reels media container (with optional Reels collaborator invite).
		$init_payload = [
			'media_type'  => 'REELS',
			'upload_type' => 'resumable',
			'caption'     => $caption,
		];
		if ( ! empty( $media['ai_generated'] ) ) {
			$init_payload['is_ai_generated'] = true;
		}
		$want_collab   = ( $media['invite_collaborator'] ?? true ) !== false;
		$collab_handle = '';
		$collab_status = '';
		$collab_error  = '';
		if ( $want_collab && $bare_author !== '' ) {
			if ( strtolower( $bare_author ) === 'artaquest' ) {
				$collab_status = 'skipped';
			} elseif ( preg_match( '/^[A-Za-z0-9._]{1,30}$/', $bare_author ) ) {
				$collab_handle                 = $bare_author;
				$init_payload['collaborators'] = [ $collab_handle ];
			}
		}

		$init_url     = self::META_API . rawurlencode( $ig_user ) . '/media';
		$init_headers = [
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		];
		[ $c1, $j1 ] = self::http_full( 'POST', $init_url, [
			'headers' => $init_headers,
			'body'    => wp_json_encode( $init_payload ),
		] );
		$container_id = (string) ( $j1['id'] ?? '' );
		$upload_uri   = (string) ( $j1['uri'] ?? '' );

		// If Instagram rejects container init with HTTP 400 while `collaborators` is set (e.g., private
		// account, collab permissions, or generic Meta code 100 "Invalid parameter"), retry once without
		// `collaborators` so the Reel still publishes with the @handle tag (auth 401/403 excluded).
		if (
			( $c1 < 200 || $c1 >= 300 || $container_id === '' || ! self::is_https_url( $upload_uri ) )
			&& $collab_handle !== ''
			&& $c1 === 400
		) {
			$collab_status = 'failed';
			$collab_error  = self::meta_error( $c1, $j1 );
			unset( $init_payload['collaborators'] );
			[ $c1, $j1 ] = self::http_full( 'POST', $init_url, [
				'headers' => $init_headers,
				'body'    => wp_json_encode( $init_payload ),
			] );
			$container_id = (string) ( $j1['id'] ?? '' );
			$upload_uri   = (string) ( $j1['uri'] ?? '' );
		}

		if ( $c1 < 200 || $c1 >= 300 || $container_id === '' || ! self::is_https_url( $upload_uri ) ) {
			return [
				'status' => 'failed',
				'error'  => 'Instagram container init failed: ' . self::meta_error( $c1, $j1 ),
			];
		}
		if ( $collab_handle !== '' && $collab_status === '' ) {
			$collab_status = 'invited';
		}

		// 2. Upload video to rupload endpoint (streams from disk when video_path is used).
		$upload_headers = [
			'Authorization' => 'OAuth ' . $token,
			'offset'        => '0',
			'file_size'     => (string) $vsrc['size'],
			'Content-Type'  => 'application/octet-stream',
		];
		if ( $vsrc['path'] !== '' ) {
			[ $c2, $j2 ] = self::http_stream_file( 'POST', $upload_uri, $vsrc['path'], $vsrc['size'], $upload_headers, 300 );
		} else {
			[ $c2, $j2 ] = self::http_full( 'POST', $upload_uri, [
				'headers' => $upload_headers,
				'body'    => (string) $vsrc['bytes'],
				'timeout' => 120,
			] );
		}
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

		$out = [
			'status'  => 'published',
			'id'      => $media_id,
			'url'     => $url,
			'message' => 'Published to Instagram Reels.',
		];
		if ( $collab_status !== '' ) {
			$out['collaborator_status'] = $collab_status;
			if ( $collab_status === 'invited' ) {
				$out['collaborator_invited'] = '@' . $collab_handle;
			} elseif ( $collab_status === 'failed' && $collab_error !== '' ) {
				$out['collaborator_error'] = $collab_error;
			}
		}
		return $out;
	}

	// ── Facebook Page Video (Graph Video API v25.0) ───────────────────────────

	private static function publish_facebook( array $media, array $secrets, $author_tag = '' ) {
		$page_id = $secrets['FB_PAGE_ID'];
		$token   = $secrets['FB_PAGE_ACCESS_TOKEN'];
		$copy  = self::prepare_platform_copy( 'facebook', $media, $author_tag );
		$title = self::clip_utf8( is_array( $copy ) ? (string) $copy['title'] : (string) ( $media['title'] ?? '' ), 255 );
		$desc  = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $title ), $author_tag, 5000 );
		$vsrc    = self::media_source( $media, 'video' );
		if ( $vsrc['size'] <= 0 ) {
			return self::publish_facebook_text( $page_id, $token, $desc, (string) ( $media['url'] ?? '' ) );
		}
		$mime = (string) ( $media['video_mime'] ?? 'video/mp4' );
		$name = (string) ( $media['video_name'] ?? 'lyric-video.mp4' );

		$fields = [
			'title'       => $title,
			'description' => $desc,
		];
		$files = [
			'source' => $vsrc['path'] !== ''
				? [ 'filename' => $name, 'mime' => $mime, 'path' => $vsrc['path'] ]
				: [ 'filename' => $name, 'mime' => $mime, 'bytes' => (string) $vsrc['bytes'] ],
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

		$fb_url = self::META_VIDEO_API . rawurlencode( $page_id ) . '/videos';
		if ( $vsrc['path'] !== '' ) {
			[ $code, $j ] = self::http_stream_multipart( $fb_url, $fields, $files, [
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			], 300 );
		} else {
			[ $boundary, $body ] = self::build_multipart( $fields, $files );
			[ $code, $j ] = self::http_full( 'POST', $fb_url, [
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
					'Accept'        => 'application/json',
				],
				'body'    => $body,
				'timeout' => 120,
			] );
		}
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

	// ── X (API v2 OAuth 2.0 refresh + chunked media upload + tweet) ───────────

	private static function publish_x( array $media, array $secrets, array &$extra_secrets = [], $author_tag = '' ) {
		$rotated = false;
		if ( ! empty( $secrets['X_PUBLISH_REFRESH_TOKEN'] ) && ! empty( $secrets['X_PUBLISH_CLIENT_ID'] ) ) {
			$refresh = $secrets['X_PUBLISH_REFRESH_TOKEN'];
			$cid     = $secrets['X_PUBLISH_CLIENT_ID'];
			$csec    = (string) ( $secrets['X_PUBLISH_CLIENT_SECRET'] ?? '' );
			$headers = [
				'Content-Type' => 'application/x-www-form-urlencoded',
				'Accept'       => 'application/json',
			];
			if ( $csec !== '' ) {
				$basic                    = base64_encode( $cid . ':' . $csec );
				$extra_secrets[]          = $basic;
				$headers['Authorization'] = 'Basic ' . $basic;
			}
			[ $rc, $rj ] = self::http_full( 'POST', self::X_API . 'oauth2/token', [
				'headers' => $headers,
				'body'    => http_build_query( [
					'grant_type'    => 'refresh_token',
					'refresh_token' => $refresh,
					'client_id'     => $cid,
				], '', '&' ),
			] );
			$token = ( $rc >= 200 && $rc < 300 && ! empty( $rj['access_token'] ) ) ? (string) $rj['access_token'] : '';
			if ( $token === '' ) {
				return [
					'status' => 'failed',
					'error'  => 'X OAuth token refresh failed: ' . self::x_error( $rc, $rj ),
				];
			}
			$extra_secrets[] = $token;
			$new_refresh     = trim( (string) ( $rj['refresh_token'] ?? '' ) );
			if ( $new_refresh !== '' ) {
				$extra_secrets[] = $new_refresh;
				if ( $new_refresh !== $refresh ) {
					$rotated = self::persist_secret( 'X_PUBLISH_REFRESH_TOKEN', $new_refresh );
				}
			}
		} else {
			$token = (string) ( $secrets['X_PUBLISH_ACCESS_TOKEN'] ?? '' );
		}

		$vsrc  = self::media_source( $media, 'video' );
		$total = $vsrc['size'];
		$mime   = (string) ( $media['video_mime'] ?? 'video/mp4' );
		$name   = (string) ( $media['video_name'] ?? 'lyric-video.mp4' );
		$copy   = self::prepare_platform_copy( 'x', $media, $author_tag );
		$text   = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $media['title'] ?? '' ), $author_tag, 280 );
		$thread = ( is_array( $copy ) && ! empty( $copy['thread'] ) && is_array( $copy['thread'] ) )
			? $copy['thread']
			: [];
		if ( $total <= 0 ) {
			if ( trim( $text ) === '' ) {
				return [
					'status' => 'failed',
					'error'  => 'X publish requires video media or caption text.',
				];
			}
			return self::publish_x_text( $token, $text, $thread, $rotated );
		}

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
			$chunk = self::read_media_slice( $vsrc, $off, self::X_CHUNK_BYTES );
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

		// 6. Publish full-lyrics reply thread (chained replies; root stays published if a reply fails).
		$thread_ids   = [];
		$thread_error = '';
		$prev_id      = $tweet_id;
		foreach ( $thread as $reply_text ) {
			$reply_text = trim( (string) $reply_text );
			if ( $reply_text === '' ) {
				continue;
			}
			[ $cr, $jr ] = self::http_full( 'POST', self::X_API . 'tweets', [
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				],
				'body' => wp_json_encode( [
					'text'  => $reply_text,
					'reply' => [ 'in_reply_to_tweet_id' => $prev_id ],
				] ),
			] );
			$rid = (string) ( $jr['data']['id'] ?? '' );
			if ( $cr < 200 || $cr >= 300 || $rid === '' ) {
				$thread_error = 'X lyrics thread reply failed: ' . self::x_error( $cr, $jr );
				break;
			}
			$thread_ids[] = $rid;
			$prev_id      = $rid;
		}

		$out = [
			'status'  => 'published',
			'id'      => $tweet_id,
			'url'     => 'https://x.com/i/status/' . rawurlencode( $tweet_id ),
			'message' => 'Published to X.',
		];
		if ( ! empty( $thread_ids ) ) {
			$out['thread_ids'] = $thread_ids;
		}
		if ( $thread_error !== '' ) {
			$out['thread_error'] = $thread_error;
		}
		if ( $rotated ) {
			$out['refresh_token_rotated'] = true;
		}
		return $out;
	}

	/** Text-only X post used when the source item has no video asset. */
	private static function publish_x_text( $token, $text, array $thread, $rotated ) {
		[ $ct, $jt ] = self::http_full( 'POST', self::X_API . 'tweets', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( [ 'text' => $text ] ),
		] );
		$tweet_id = (string) ( $jt['data']['id'] ?? '' );
		if ( $ct < 200 || $ct >= 300 || $tweet_id === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'X post creation failed: ' . self::x_error( $ct, $jt ),
			];
		}
		$thread_ids   = [];
		$thread_error = '';
		$prev_id      = $tweet_id;
		foreach ( $thread as $reply_text ) {
			$reply_text = trim( (string) $reply_text );
			if ( $reply_text === '' ) {
				continue;
			}
			[ $cr, $jr ] = self::http_full( 'POST', self::X_API . 'tweets', [
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				],
				'body' => wp_json_encode( [
					'text'  => $reply_text,
					'reply' => [ 'in_reply_to_tweet_id' => $prev_id ],
				] ),
			] );
			$rid = (string) ( $jr['data']['id'] ?? '' );
			if ( $cr < 200 || $cr >= 300 || $rid === '' ) {
				$thread_error = 'X lyrics thread reply failed: ' . self::x_error( $cr, $jr );
				break;
			}
			$thread_ids[] = $rid;
			$prev_id      = $rid;
		}
		$out = [
			'status'  => 'published',
			'id'      => $tweet_id,
			'url'     => 'https://x.com/i/status/' . rawurlencode( $tweet_id ),
			'message' => 'Published to X.',
		];
		if ( ! empty( $thread_ids ) ) {
			$out['thread_ids'] = $thread_ids;
		}
		if ( $thread_error !== '' ) {
			$out['thread_error'] = $thread_error;
		}
		if ( $rotated ) {
			$out['refresh_token_rotated'] = true;
		}
		return $out;
	}

	/** Facebook Page feed post used when the source item has no video asset. */
	private static function publish_facebook_text( $page_id, $token, $message, $link ) {
		$message = trim( (string) $message );
		if ( $message === '' && trim( (string) $link ) === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Facebook publish requires video media or caption text.',
			];
		}
		$fields = [ 'message' => $message ];
		if ( self::is_https_url( $link ) ) {
			$fields['link'] = $link;
		}
		[ $code, $j ] = self::http_full( 'POST', self::META_API . rawurlencode( (string) $page_id ) . '/feed', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( $fields ),
		] );
		$pid = (string) ( $j['id'] ?? '' );
		if ( $code < 200 || $code >= 300 || $pid === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Facebook feed post failed: ' . self::meta_error( $code, $j ),
			];
		}
		return [
			'status'  => 'published',
			'id'      => $pid,
			'url'     => 'https://www.facebook.com/' . rawurlencode( $pid ),
			'message' => 'Published to Facebook Page.',
		];
	}

	// ── Bluesky (AT Protocol video upload + createRecord) ─────────────────────

	private static function publish_bsky( array $media, array $secrets, array &$extra_secrets = [], $author_tag = '' ) {
		$handle   = $secrets['BLUESKY_HANDLE'];
		$password = $secrets['BLUESKY_APP_PASSWORD'];
		$vsrc     = self::media_source( $media, 'video' );
		$has_video = $vsrc['size'] > 0;
		$mime      = (string) ( $media['video_mime'] ?? 'video/mp4' );
		$name      = (string) ( $media['video_name'] ?? 'lyric-video.mp4' );
		$copy      = self::prepare_platform_copy( 'bsky', $media, $author_tag );
		$title     = self::clip_utf8( is_array( $copy ) ? (string) $copy['title'] : (string) ( $media['title'] ?? '' ), 160 );
		$text      = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $title ), $author_tag, 300 );
		$thread    = ( is_array( $copy ) && ! empty( $copy['thread'] ) && is_array( $copy['thread'] ) )
			? $copy['thread']
			: [];
		$bsky_lang = is_array( $copy ) ? trim( (string) ( $copy['default_language'] ?? '' ) ) : '';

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

		$blob = null;
		if ( $has_video ) {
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
		$up_url     = self::BSKY_VIDEO . 'app.bsky.video.uploadVideo?did=' . rawurlencode( $did ) . '&name=' . rawurlencode( $name );
		$up_headers = [
			'Authorization'  => 'Bearer ' . $svc_token,
			'Content-Type'   => $mime,
			'Content-Length' => (string) $vsrc['size'],
			'Accept'         => 'application/json',
		];
		if ( $vsrc['path'] !== '' ) {
			[ $c3, $j3 ] = self::http_stream_file( 'POST', $up_url, $vsrc['path'], $vsrc['size'], $up_headers, 300 );
		} else {
			[ $c3, $j3 ] = self::http_full( 'POST', $up_url, [
				'headers' => $up_headers,
				'body'    => (string) $vsrc['bytes'],
				'timeout' => 120,
			] );
		}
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
		}

		if ( ! $has_video && trim( $text ) === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Bluesky publish requires video media or caption text.',
			];
		}

		// 5. Create root post record (video embed when present; text/link otherwise).
		$root_record = [
			'$type'     => 'app.bsky.feed.post',
			'text'      => $text,
			'createdAt' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		];
		if ( $has_video ) {
			$root_record['embed'] = [
				'$type' => 'app.bsky.embed.video',
				'video' => $blob,
				'alt'   => $title,
			];
		} elseif ( ! empty( $media['url'] ) && self::is_https_url( $media['url'] ) ) {
			$root_record['embed'] = [
				'$type'    => 'app.bsky.embed.external',
				'external' => [
					'uri'         => (string) $media['url'],
					'title'       => $title !== '' ? $title : 'ArtaQuest',
					'description' => self::clip_utf8( $text, 300 ),
				],
			];
		}
		if ( is_array( $copy ) ) {
			$facets = ReleaseCopy::bsky_facets( $text );
			if ( ! empty( $facets ) ) {
				$root_record['facets'] = $facets;
			}
			if ( $bsky_lang !== '' ) {
				$root_record['langs'] = [ $bsky_lang ];
			}
		}
		[ $c4, $j4 ] = self::http_full( 'POST', $pds_xrpc . 'com.atproto.repo.createRecord', [
			'headers' => [
				'Authorization' => 'Bearer ' . $jwt,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			],
			'body' => wp_json_encode( [
				'repo'       => $did,
				'collection' => 'app.bsky.feed.post',
				'record'     => $root_record,
			] ),
		] );
		$uri      = (string) ( $j4['uri'] ?? '' );
		$root_cid = (string) ( $j4['cid'] ?? '' );
		if ( $c4 < 200 || $c4 >= 300 || $uri === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Bluesky post creation failed: ' . self::bsky_error( $c4, $j4 ),
			];
		}

		// 6. Publish chained full-lyrics reply thread (root stays published if a reply fails).
		$thread_uris  = [];
		$thread_error = '';
		if ( ! empty( $thread ) && $root_cid !== '' ) {
			$parent_uri = $uri;
			$parent_cid = $root_cid;
			foreach ( $thread as $reply_text ) {
				$reply_text = trim( (string) $reply_text );
				if ( $reply_text === '' ) {
					continue;
				}
				$reply_record = [
					'$type'     => 'app.bsky.feed.post',
					'text'      => $reply_text,
					'createdAt' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'reply'     => [
						'root'   => [ 'uri' => $uri, 'cid' => $root_cid ],
						'parent' => [ 'uri' => $parent_uri, 'cid' => $parent_cid ],
					],
				];
				$rfacets = ReleaseCopy::bsky_facets( $reply_text );
				if ( ! empty( $rfacets ) ) {
					$reply_record['facets'] = $rfacets;
				}
				if ( $bsky_lang !== '' ) {
					$reply_record['langs'] = [ $bsky_lang ];
				}
				[ $cr, $jr ] = self::http_full( 'POST', $pds_xrpc . 'com.atproto.repo.createRecord', [
					'headers' => [
						'Authorization' => 'Bearer ' . $jwt,
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json',
					],
					'body' => wp_json_encode( [
						'repo'       => $did,
						'collection' => 'app.bsky.feed.post',
						'record'     => $reply_record,
					] ),
				] );
				$ruri = (string) ( $jr['uri'] ?? '' );
				$rcid = (string) ( $jr['cid'] ?? '' );
				if ( $cr < 200 || $cr >= 300 || $ruri === '' || $rcid === '' ) {
					$thread_error = 'Bluesky lyrics thread reply failed: ' . self::bsky_error( $cr, $jr );
					break;
				}
				$thread_uris[] = $ruri;
				$parent_uri    = $ruri;
				$parent_cid    = $rcid;
			}
		}
		$parts = explode( '/', $uri );
		$rkey  = end( $parts );
		$url   = 'https://bsky.app/profile/' . rawurlencode( $resolved_handle ) . '/post/' . rawurlencode( (string) $rkey );

		$out = [
			'status'  => 'published',
			'id'      => $uri,
			'url'     => $url,
			'message' => 'Published to Bluesky.',
		];
		if ( ! empty( $thread_uris ) ) {
			$out['thread_uris'] = $thread_uris;
		}
		if ( $thread_error !== '' ) {
			$out['thread_error'] = $thread_error;
		}
		return $out;
	}

	// ── TikTok (OAuth v2 token refresh + Content Posting API v2 FILE_UPLOAD) ─

	/** Refresh a TikTok access token. Used by publish and by read-only preflight. */
	public static function refresh_tiktok_credentials( array $secrets, array &$extra_secrets = [] ) {
		return self::refresh_tiktok_token( $secrets, $extra_secrets );
	}

	/** Query Creator Info before a direct post. Read-only: does not publish. */
	private static function query_tiktok_creator( $token ) {
		[ $c, $j ] = self::http_full( 'POST', self::TIKTOK_API . 'post/publish/creator_info/query/', [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json; charset=UTF-8',
				'Accept'        => 'application/json',
			],
			'body' => '{}',
		] );
		$err = ( is_array( $j ) && isset( $j['error'] ) && is_array( $j['error'] ) )
			? strtolower( (string) ( $j['error']['code'] ?? '' ) )
			: '';
		$data = is_array( $j['data'] ?? null ) ? $j['data'] : [];
		if ( $c < 200 || $c >= 300 || ( $err !== '' && $err !== 'ok' ) || empty( $data['privacy_level_options'] ) ) {
			return [
				'ok'         => false,
				'code'       => $c,
				'error_code' => $err,
				'error'      => self::tiktok_error( $c, $j ),
			];
		}
		return [
			'ok'       => true,
			'options'  => array_values( array_map( 'strval', (array) $data['privacy_level_options'] ) ),
			'username' => (string) ( $data['creator_username'] ?? '' ),
		];
	}

	private static function refresh_tiktok_token( array $secrets, array &$extra_secrets = [] ) {
		$ckey    = (string) ( $secrets['TIKTOK_CLIENT_KEY'] ?? '' );
		$csec    = (string) ( $secrets['TIKTOK_CLIENT_SECRET'] ?? '' );
		$refresh = (string) ( $secrets['TIKTOK_REFRESH_TOKEN'] ?? '' );
		if ( $ckey === '' || $csec === '' || $refresh === '' ) {
			return [
				'ok'    => false,
				'error' => 'TikTok OAuth token refresh requires TIKTOK_CLIENT_KEY, TIKTOK_CLIENT_SECRET, and TIKTOK_REFRESH_TOKEN.',
			];
		}

		[ $rc, $rj ] = self::http_full( 'POST', self::TIKTOK_API . 'oauth/token/', [
			'headers' => [
				'Content-Type' => 'application/x-www-form-urlencoded',
				'Accept'       => 'application/json',
			],
			'body' => http_build_query( [
				'client_key'    => $ckey,
				'client_secret' => $csec,
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
			], '', '&' ),
		] );

		$new_access = ( $rc >= 200 && $rc < 300 && is_array( $rj ) && ! empty( $rj['access_token'] ) )
			? trim( (string) $rj['access_token'] )
			: '';
		if ( $new_access === '' ) {
			return [
				'ok'    => false,
				'error' => 'TikTok OAuth token refresh failed: ' . self::tiktok_error( $rc, $rj ),
			];
		}

		$extra_secrets[] = $new_access;
		self::persist_secret( 'TIKTOK_ACCESS_TOKEN', $new_access );

		$rotated     = false;
		$new_refresh = is_array( $rj ) ? trim( (string) ( $rj['refresh_token'] ?? '' ) ) : '';
		if ( $new_refresh !== '' ) {
			$extra_secrets[] = $new_refresh;
			if ( $new_refresh !== $refresh ) {
				$rotated = self::persist_secret( 'TIKTOK_REFRESH_TOKEN', $new_refresh );
			}
		}

		return [
			'ok'           => true,
			'access_token' => $new_access,
			'rotated'      => $rotated,
		];
	}

	private static function publish_tiktok( array $media, array $secrets, array &$extra_secrets = [], $author_tag = '' ) {
		$vsrc  = self::media_source( $media, 'video' );
		$total = $vsrc['size'];
		if ( $total <= 0 ) {
			return [
				'status' => 'failed',
				'error'  => 'TikTok publish requires rendered video bytes.',
			];
		}

		$token           = trim( (string) ( $secrets['TIKTOK_ACCESS_TOKEN'] ?? '' ) );
		$can_refresh     = ! empty( $secrets['TIKTOK_CLIENT_KEY'] )
			&& ! empty( $secrets['TIKTOK_CLIENT_SECRET'] )
			&& ! empty( $secrets['TIKTOK_REFRESH_TOKEN'] );
		$token_refreshed = false;
		$refresh_rotated = false;

		if ( $token === '' ) {
			if ( ! $can_refresh ) {
				return [
					'status' => 'failed',
					'error'  => 'TikTok publish requires TIKTOK_ACCESS_TOKEN or refresh credentials.',
				];
			}
			$rf = self::refresh_tiktok_token( $secrets, $extra_secrets );
			if ( empty( $rf['ok'] ) ) {
				return [
					'status' => 'failed',
					'error'  => (string) ( $rf['error'] ?? 'TikTok OAuth token refresh failed.' ),
				];
			}
			$token           = (string) $rf['access_token'];
			$token_refreshed = true;
			$refresh_rotated = ! empty( $rf['rotated'] );
		}

		$mime    = (string) ( $media['video_mime'] ?? 'video/mp4' );
		$copy    = self::prepare_platform_copy( 'tiktok', $media, $author_tag );
		$title   = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $media['title'] ?? '' ), $author_tag, 2200 );
		$title   = self::clip_utf8( $title, 2200 );
		$want_public = ( (string) ( $media['privacy'] ?? 'unlisted' ) === 'public' );

		$creator = self::query_tiktok_creator( $token );
		if ( empty( $creator['ok'] ) && ( 401 === (int) ( $creator['code'] ?? 0 ) || 'access_token_invalid' === (string) ( $creator['error_code'] ?? '' ) ) && ! $token_refreshed && $can_refresh ) {
			$rf = self::refresh_tiktok_token( $secrets, $extra_secrets );
			if ( empty( $rf['ok'] ) ) {
				return [
					'status' => 'failed',
					'error'  => (string) ( $rf['error'] ?? 'TikTok OAuth token refresh failed.' ),
				];
			}
			$token           = (string) $rf['access_token'];
			$token_refreshed = true;
			$refresh_rotated = ! empty( $rf['rotated'] );
			$creator         = self::query_tiktok_creator( $token );
		}
		if ( empty( $creator['ok'] ) ) {
			return [
				'status' => 'failed',
				'error'  => 'TikTok creator info query failed: ' . (string) ( $creator['error'] ?? 'unknown error' ),
			];
		}
		$options = is_array( $creator['options'] ?? null ) ? $creator['options'] : [];
		$privacy = 'SELF_ONLY';
		if ( $want_public && in_array( 'PUBLIC_TO_EVERYONE', $options, true ) ) {
			$privacy = 'PUBLIC_TO_EVERYONE';
		} elseif ( ! in_array( 'SELF_ONLY', $options, true ) && ! empty( $options[0] ) ) {
			$privacy = (string) $options[0];
		}

		// Build chunk slices (TikTok v2: single chunk <= 10 MiB, else 10 MiB chunks merging trailing < 5 MiB;
		// when merged into 1 slice, chunk_size MUST equal video_size).
		$slices = [];
		if ( $total <= self::TIKTOK_CHUNK_BYTES ) {
			$slices[] = [ 0, $total - 1 ];
		} else {
			$off = 0;
			while ( $off < $total ) {
				$rem = $total - $off;
				if ( $rem < self::TIKTOK_CHUNK_BYTES + self::TIKTOK_MIN_CHUNK_BYTES ) {
					$slices[] = [ $off, $total - 1 ];
					break;
				}
				$end      = $off + self::TIKTOK_CHUNK_BYTES - 1;
				$slices[] = [ $off, $end ];
				$off      = $end + 1;
			}
		}
		$chunk_size = count( $slices ) === 1 ? $total : self::TIKTOK_CHUNK_BYTES;

		// 1. Initialize direct-post upload session (refresh and retry once on 401 / access_token_invalid).
		$init_body = wp_json_encode( [
			'post_info' => [
				'title'                 => $title,
				'privacy_level'         => $privacy,
				'brand_content_toggle'  => false,
				'brand_organic_toggle'  => false,
				'is_aigc'               => ! empty( $media['ai_generated'] ),
			],
			'source_info' => [
				'source'            => 'FILE_UPLOAD',
				'video_size'        => $total,
				'chunk_size'        => $chunk_size,
				'total_chunk_count' => count( $slices ),
			],
		] );
		$do_init = static function ( $bearer ) use ( $init_body ) {
			return self::http_full( 'POST', self::TIKTOK_API . 'post/publish/video/init/', [
				'headers' => [
					'Authorization' => 'Bearer ' . $bearer,
					'Content-Type'  => 'application/json; charset=UTF-8',
					'Accept'        => 'application/json',
				],
				'body' => $init_body,
			] );
		};

		[ $c1, $j1 ] = $do_init( $token );
		$err_code    = ( is_array( $j1 ) && isset( $j1['error'] ) && is_array( $j1['error'] ) )
			? strtolower( (string) ( $j1['error']['code'] ?? '' ) )
			: '';

		if ( ( 401 === $c1 || 'access_token_invalid' === $err_code ) && ! $token_refreshed && $can_refresh ) {
			$rf = self::refresh_tiktok_token( $secrets, $extra_secrets );
			if ( empty( $rf['ok'] ) ) {
				return [
					'status' => 'failed',
					'error'  => (string) ( $rf['error'] ?? 'TikTok OAuth token refresh failed.' ),
				];
			}
			$token           = (string) $rf['access_token'];
			$token_refreshed = true;
			$refresh_rotated = ! empty( $rf['rotated'] );
			[ $c1, $j1 ]     = $do_init( $token );
			$err_code        = ( is_array( $j1 ) && isset( $j1['error'] ) && is_array( $j1['error'] ) )
				? strtolower( (string) ( $j1['error']['code'] ?? '' ) )
				: '';
		}
		$publish_id = (string) ( $j1['data']['publish_id'] ?? '' );
		$upload_url = trim( (string) ( $j1['data']['upload_url'] ?? '' ) );
		if (
			$c1 < 200 || $c1 >= 300
			|| ( $err_code !== '' && $err_code !== 'ok' )
			|| $publish_id === ''
			|| ! self::is_https_url( $upload_url )
		) {
			return [
				'status' => 'failed',
				'error'  => 'TikTok video init failed: ' . self::tiktok_error( $c1, $j1 ),
			];
		}

		// 2. Upload chunks with Content-Range.
		foreach ( $slices as $idx => $range ) {
			[ $start, $end ] = $range;
			$chunk           = self::read_media_slice( $vsrc, $start, $end - $start + 1 );
			[ $cu, $ju ]     = self::http_full( 'PUT', $upload_url, [
				'headers' => [
					'Content-Type'   => $mime,
					'Content-Length' => (string) strlen( $chunk ),
					'Content-Range'  => "bytes {$start}-{$end}/{$total}",
				],
				'body'    => $chunk,
				'timeout' => 120,
			] );
			if ( ! in_array( $cu, [ 200, 201, 206 ], true ) ) {
				return [
					'status' => 'failed',
					'error'  => 'TikTok chunk upload failed (chunk ' . $idx . '): ' . self::tiktok_error( $cu, $ju ),
				];
			}
		}

		// 3. Poll publish status until PUBLISH_COMPLETE (never report published before confirmation).
		$confirmed = false;
		$post_id   = '';
		$share_url = '';
		for ( $i = 0; $i < self::MAX_POLLS; $i++ ) {
			[ $cs, $js ] = self::http_full( 'POST', self::TIKTOK_API . 'post/publish/status/fetch/', [
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=UTF-8',
					'Accept'        => 'application/json',
				],
				'body' => wp_json_encode( [ 'publish_id' => $publish_id ] ),
			] );
			$serr = ( is_array( $js ) && isset( $js['error'] ) && is_array( $js['error'] ) )
				? strtolower( (string) ( $js['error']['code'] ?? '' ) )
				: '';
			if ( $cs < 200 || $cs >= 300 || ( $serr !== '' && $serr !== 'ok' ) ) {
				return [
					'status' => 'failed',
					'error'  => 'TikTok status check failed: ' . self::tiktok_error( $cs, $js ),
				];
			}
			$st = strtoupper( (string) ( $js['data']['status'] ?? '' ) );
			if ( $st === 'PUBLISH_COMPLETE' ) {
				$confirmed = true;
				$ids       = $js['data']['publicaly_available_post_id'] ?? $js['data']['publicly_available_post_id'] ?? [];
				if ( is_array( $ids ) && ! empty( $ids[0] ) ) {
					$post_id = (string) $ids[0];
				}
				if ( ! empty( $js['data']['share_url'] ) && self::is_https_url( $js['data']['share_url'] ) ) {
					$share_url = (string) $js['data']['share_url'];
				}
				break;
			}
			if ( $st === 'FAILED' ) {
				$reason = (string) ( $js['data']['fail_reason'] ?? 'processing failed' );
				return [
					'status' => 'failed',
					'error'  => 'TikTok video processing failed: ' . self::clip_err( $reason ),
				];
			}
			self::sleep_s( 2 );
		}
		if ( ! $confirmed ) {
			return [
				'status' => 'failed',
				'error'  => 'TikTok publish did not complete in time.',
			];
		}

		$id  = $post_id !== '' ? $post_id : $publish_id;
		$url = $share_url !== ''
			? $share_url
			: ( $post_id !== '' ? 'https://www.tiktok.com/@artaquest/video/' . rawurlencode( $post_id ) : 'https://www.tiktok.com/' );

		$out = [
			'status'  => 'published',
			'id'      => $id,
			'url'     => $url,
			'message' => 'Published to TikTok.',
		];
		if ( $token_refreshed ) {
			$out['token_refreshed'] = true;
		}
		if ( $refresh_rotated ) {
			$out['refresh_token_rotated'] = true;
		}
		return $out;
	}

	// ── SoundCloud (OAuth 2.1 auto-refresh + Track Upload API) ───────────────

	/**
	 * Acquire a short-lived lock before refreshing SoundCloud's single-use OAuth 2.1 refresh token
	 * so concurrent workers cannot burn the same refresh token in parallel (#448).
	 */
	private static function acquire_soundcloud_refresh_lock() {
		$now = time();
		if ( function_exists( 'add_option' ) && function_exists( 'get_option' ) && function_exists( 'delete_option' ) ) {
			if ( add_option( self::SOUNDCLOUD_LOCK_OPTION, $now + self::SOUNDCLOUD_LOCK_TTL, '', 'no' ) ) {
				return true;
			}
			$exp = (int) get_option( self::SOUNDCLOUD_LOCK_OPTION, 0 );
			if ( $exp > 0 && $exp < $now ) {
				delete_option( self::SOUNDCLOUD_LOCK_OPTION );
				return (bool) add_option( self::SOUNDCLOUD_LOCK_OPTION, $now + self::SOUNDCLOUD_LOCK_TTL, '', 'no' );
			}
			return false;
		}
		return true;
	}

	private static function release_soundcloud_refresh_lock() {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::SOUNDCLOUD_LOCK_OPTION );
		}
	}

	private static function refresh_soundcloud_token( array $secrets, array &$extra_secrets = [] ) {
		$cid     = trim( (string) ( $secrets['SOUNDCLOUD_CLIENT_ID'] ?? '' ) );
		$csec    = trim( (string) ( $secrets['SOUNDCLOUD_CLIENT_SECRET'] ?? '' ) );
		$refresh = trim( (string) ( $secrets['SOUNDCLOUD_REFRESH_TOKEN'] ?? '' ) );
		if ( $cid === '' || $csec === '' || $refresh === '' ) {
			return [
				'ok'    => false,
				'error' => 'SoundCloud OAuth token refresh requires SOUNDCLOUD_CLIENT_ID, SOUNDCLOUD_CLIENT_SECRET, and SOUNDCLOUD_REFRESH_TOKEN.',
			];
		}

		if ( ! self::acquire_soundcloud_refresh_lock() ) {
			return [
				'ok'    => false,
				'error' => 'SoundCloud OAuth token refresh is already in progress; retry shortly.',
			];
		}

		try {
			[ $rc, $rj ] = self::http_full( 'POST', self::SOUNDCLOUD_OAUTH, [
				'headers' => [
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json; charset=utf-8',
				],
				'body' => http_build_query( [
					'grant_type'    => 'refresh_token',
					'client_id'     => $cid,
					'client_secret' => $csec,
					'refresh_token' => $refresh,
				], '', '&' ),
				'timeout' => 30,
			] );

			$new_access = ( $rc >= 200 && $rc < 300 && is_array( $rj ) && ! empty( $rj['access_token'] ) )
				? trim( (string) $rj['access_token'] )
				: '';
			if ( $new_access === '' ) {
				return [
					'ok'    => false,
					'error' => 'SoundCloud OAuth token refresh failed: ' . self::soundcloud_error( $rc, $rj ),
				];
			}

			$extra_secrets[] = $new_access;
			self::persist_secret( 'SOUNDCLOUD_ACCESS_TOKEN', $new_access );

			$rotated     = false;
			$new_refresh = is_array( $rj ) ? trim( (string) ( $rj['refresh_token'] ?? '' ) ) : '';
			if ( $new_refresh !== '' ) {
				$extra_secrets[] = $new_refresh;
				if ( $new_refresh !== $refresh ) {
					$rotated = self::persist_secret( 'SOUNDCLOUD_REFRESH_TOKEN', $new_refresh );
				}
			}

			return [
				'ok'           => true,
				'access_token' => $new_access,
				'rotated'      => $rotated,
			];
		} finally {
			self::release_soundcloud_refresh_lock();
		}
	}

	private static function publish_soundcloud( array $media, array $secrets, array &$extra_secrets = [], $author_tag = '' ) {
		$asrc = self::media_source( $media, 'audio' );
		if ( $asrc['size'] <= 0 ) {
			return [
				'status' => 'failed',
				'error'  => 'SoundCloud publish requires audio media (audio_bytes or audio_path).',
			];
		}

		$token           = trim( (string) ( $secrets['SOUNDCLOUD_ACCESS_TOKEN'] ?? '' ) );
		$can_refresh     = ! empty( $secrets['SOUNDCLOUD_CLIENT_ID'] )
			&& ! empty( $secrets['SOUNDCLOUD_CLIENT_SECRET'] )
			&& ! empty( $secrets['SOUNDCLOUD_REFRESH_TOKEN'] );
		$token_refreshed = false;
		$refresh_rotated = false;

		if ( $token === '' ) {
			if ( ! $can_refresh ) {
				return [
					'status' => 'failed',
					'error'  => 'SoundCloud publish requires SOUNDCLOUD_ACCESS_TOKEN or OAuth refresh credentials.',
				];
			}
			$rf = self::refresh_soundcloud_token( $secrets, $extra_secrets );
			if ( empty( $rf['ok'] ) ) {
				return [
					'status' => 'failed',
					'error'  => (string) ( $rf['error'] ?? 'SoundCloud OAuth token refresh failed.' ),
				];
			}
			$token           = (string) $rf['access_token'];
			$token_refreshed = true;
			$refresh_rotated = ! empty( $rf['rotated'] );
		}

		$mime    = (string) ( $media['audio_mime'] ?? 'audio/mpeg' );
		$name    = (string) ( $media['audio_name'] ?? 'track.mp3' );
		$copy    = self::prepare_platform_copy( 'soundcloud', $media, $author_tag );
		$title   = self::clip_utf8( is_array( $copy ) && $copy['title'] !== '' ? (string) $copy['title'] : (string) ( $media['title'] ?? 'ArtaQuest Track' ), 255 );
		$desc    = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $title ), $author_tag, 4000 );
		$sharing = ( (string) ( $media['privacy'] ?? 'unlisted' ) === 'public' ) ? 'public' : 'private';

		$fields = [
			'track[title]'       => $title,
			'track[description]' => $desc,
			'track[sharing]'     => $sharing,
		];
		if ( is_array( $copy ) ) {
			if ( ! empty( $copy['genre'] ) ) {
				$fields['track[genre]'] = (string) $copy['genre'];
			}
			if ( ! empty( $copy['tag_list'] ) ) {
				$fields['track[tag_list]'] = (string) $copy['tag_list'];
			}
		}
		$files = [
			'track[asset_data]' => $asrc['path'] !== ''
				? [ 'filename' => $name, 'mime' => $mime, 'path' => $asrc['path'] ]
				: [ 'filename' => $name, 'mime' => $mime, 'bytes' => (string) $asrc['bytes'] ],
		];
		$thumb_bytes = (string) ( $media['thumb_bytes'] ?? '' );
		$thumb_mime  = (string) ( $media['thumb_mime'] ?? 'image/png' );
		if ( strlen( $thumb_bytes ) >= 64 ) {
			$ext = stripos( $thumb_mime, 'jpeg' ) !== false ? 'jpg' : 'png';
			$files['track[artwork_data]'] = [
				'filename' => 'artwork.' . $ext,
				'mime'     => $thumb_mime,
				'bytes'    => $thumb_bytes,
			];
		}

		$sc_url = self::SOUNDCLOUD_API . 'tracks';
		$upload = static function ( $tok ) use ( $asrc, $sc_url, $fields, $files ) {
			if ( $asrc['path'] !== '' ) {
				return self::http_stream_multipart( $sc_url, $fields, $files, [
					'Authorization' => 'OAuth ' . $tok,
					'Accept'        => 'application/json; charset=utf-8',
				], 300 );
			}
			[ $boundary, $body ] = self::build_multipart( $fields, $files );
			return self::http_full( 'POST', $sc_url, [
				'headers' => [
					'Authorization' => 'OAuth ' . $tok,
					'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
					'Accept'        => 'application/json; charset=utf-8',
				],
				'body'    => $body,
				'timeout' => 120,
			] );
		};

		[ $code, $j ] = $upload( $token );
		if ( $code === 401 && $can_refresh && ! $token_refreshed ) {
			$rf = self::refresh_soundcloud_token( $secrets, $extra_secrets );
			if ( empty( $rf['ok'] ) ) {
				return [
					'status' => 'failed',
					'error'  => (string) ( $rf['error'] ?? 'SoundCloud OAuth token refresh failed.' ),
				];
			}
			$token           = (string) $rf['access_token'];
			$token_refreshed = true;
			$refresh_rotated = ! empty( $rf['rotated'] );
			[ $code, $j ]    = $upload( $token );
		}

		$tid = (string) ( $j['id'] ?? $j['urn'] ?? '' );
		if ( $code < 200 || $code >= 300 || $tid === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'SoundCloud track upload failed: ' . self::soundcloud_error( $code, $j ),
			];
		}
		$url = ( ! empty( $j['permalink_url'] ) && self::is_https_url( $j['permalink_url'] ) )
			? (string) $j['permalink_url']
			: 'https://soundcloud.com/';

		$out = [
			'status'           => 'published',
			'id'               => $tid,
			'url'              => $url,
			'artwork_uploaded' => isset( $files['track[artwork_data]'] ),
			'message'          => 'Published to SoundCloud.',
		];
		if ( $token_refreshed ) {
			$out['token_refreshed'] = true;
		}
		if ( $refresh_rotated ) {
			$out['refresh_token_rotated'] = true;
		}
		return $out;
	}

	// ── LinkedIn (Organization-only Posts/Videos REST API) ────────────────────

	private static function publish_linkedin( array $media, array $secrets, $author_tag = '' ) {
		$token   = $secrets['LINKEDIN_PUBLISH_ACCESS_TOKEN'];
		$org_urn = trim( $secrets['LINKEDIN_ORG_URN'] );

		// Hard guard: ArtaQuest organization page ONLY — never personal urn:li:person:* profiles.
		if ( ! preg_match( '/^urn:li:organization:[0-9]+$/', $org_urn ) ) {
			return [
				'status' => 'failed',
				'error'  => 'LINKEDIN_ORG_URN must be an organization URN (urn:li:organization:<id>); personal profiles are forbidden.',
			];
		}

		$base_headers = [
			'Authorization'             => 'Bearer ' . $token,
			'LinkedIn-Version'          => self::LINKEDIN_VERSION,
			'X-Restli-Protocol-Version' => '2.0.0',
			'Accept'                    => 'application/json',
		];

		$copy       = self::prepare_platform_copy( 'linkedin', $media, $author_tag );
		$title      = self::clip_utf8( is_array( $copy ) ? (string) $copy['title'] : (string) ( $media['title'] ?? '' ), 200 );
		$commentary = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $title ), $author_tag, 3000 );
		$vsrc       = self::media_source( $media, 'video' );
		$total      = $vsrc['size'];
		$video_urn  = '';

		if ( $total > 0 ) {
			// 1. Initialize video upload owned by the organization URN.
			[ $c1, $j1 ] = self::http_full( 'POST', self::LINKEDIN_API . 'videos?action=initializeUpload', [
				'headers' => $base_headers + [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode( [
					'initializeUploadRequest' => [
						'owner'           => $org_urn,
						'fileSizeBytes'   => $total,
						'uploadCaptions'  => false,
						'uploadThumbnail' => false,
					],
				] ),
			] );
			$val          = is_array( $j1['value'] ?? null ) ? $j1['value'] : [];
			$video_urn    = (string) ( $val['video'] ?? '' );
			$upload_token = (string) ( $val['uploadToken'] ?? '' );
			$instructions = is_array( $val['uploadInstructions'] ?? null ) ? $val['uploadInstructions'] : [];
			if ( $c1 < 200 || $c1 >= 300 || $video_urn === '' || empty( $instructions ) ) {
				return [
					'status' => 'failed',
					'error'  => 'LinkedIn video init failed: ' . self::linkedin_error( $c1, $j1 ),
				];
			}

			// 2. Upload video parts and capture ETags.
			$etags = [];
			foreach ( $instructions as $idx => $part ) {
				$part_url = trim( (string) ( $part['uploadUrl'] ?? '' ) );
				$first    = (int) ( $part['firstByte'] ?? 0 );
				$last     = (int) ( $part['lastByte'] ?? ( $total - 1 ) );
				if ( ! self::is_https_url( $part_url ) || $first < 0 || $last < $first || $last >= $total ) {
					return [
						'status' => 'failed',
						'error'  => 'LinkedIn returned an invalid upload instruction (part ' . $idx . ').',
					];
				}
				$slice = self::read_media_slice( $vsrc, $first, $last - $first + 1 );
				[ $cu, $ju, , $uhdrs ] = self::http_full( 'PUT', $part_url, [
					'headers' => [
						'Content-Type'   => 'application/octet-stream',
						'Content-Length' => (string) strlen( $slice ),
					],
					'body'    => $slice,
					'timeout' => 120,
				] );
				if ( $cu < 200 || $cu >= 300 ) {
					return [
						'status' => 'failed',
						'error'  => 'LinkedIn video part upload failed (part ' . $idx . '): ' . self::linkedin_error( $cu, $ju ),
					];
				}
				$etag = trim( (string) ( $uhdrs['etag'] ?? '' ), "\" \t" );
				if ( $etag === '' ) {
					return [
						'status' => 'failed',
						'error'  => 'LinkedIn video part upload returned no ETag (part ' . $idx . ').',
					];
				}
				$etags[] = $etag;
			}

			// 3. Finalize video upload.
			[ $cf, $jf ] = self::http_full( 'POST', self::LINKEDIN_API . 'videos?action=finalizeUpload', [
				'headers' => $base_headers + [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode( [
					'finalizeUploadRequest' => [
						'video'           => $video_urn,
						'uploadToken'     => $upload_token,
						'uploadedPartIds' => $etags,
					],
				] ),
			] );
			if ( $cf < 200 || $cf >= 300 ) {
				return [
					'status' => 'failed',
					'error'  => 'LinkedIn video finalize failed: ' . self::linkedin_error( $cf, $jf ),
				];
			}

			// LinkedIn serves a video only after GET /rest/videos/{urn} reports AVAILABLE.
			$ready = false;
			for ( $i = 0; $i < 15; $i++ ) {
				[ $cs, $js ] = self::http_full(
					'GET',
					self::LINKEDIN_API . 'videos/' . rawurlencode( $video_urn ),
					[ 'headers' => $base_headers ]
				);
				$st = strtoupper( (string) ( is_array( $js ) ? ( $js['status'] ?? '' ) : '' ) );
				if ( $cs >= 200 && $cs < 300 && $st === 'AVAILABLE' ) {
					$ready = true;
					break;
				}
				if ( $st === 'PROCESSING_FAILED' ) {
					return [
						'status' => 'failed',
						'error'  => 'LinkedIn video processing failed: ' . self::clip_err( (string) ( $js['processingFailureReason'] ?? $st ) ),
					];
				}
				if ( $cs < 200 || $cs >= 300 ) {
					return [
						'status' => 'failed',
						'error'  => 'LinkedIn video status failed: ' . self::linkedin_error( $cs, $js ),
					];
				}
				self::sleep_s( 2 );
			}
			if ( ! $ready ) {
				return [
					'status' => 'failed',
					'error'  => 'LinkedIn video did not become AVAILABLE in time.',
				];
			}
		}

		// 4. Create organization post via /rest/posts.
		$post_payload = [
			'author'       => $org_urn,
			'commentary'   => $commentary,
			'visibility'   => 'PUBLIC',
			'distribution' => [
				'feedDistribution'               => 'MAIN_FEED',
				'targetEntities'                 => [],
				'thirdPartyDistributionChannels' => [],
			],
			'lifecycleState'            => 'PUBLISHED',
			'isReshareDisabledByAuthor' => false,
		];
		if ( $video_urn !== '' ) {
			$post_payload['content'] = [
				'media' => [
					'title' => $title !== '' ? $title : 'ArtaQuest Video',
					'id'    => $video_urn,
				],
			];
		} elseif ( ! empty( $media['url'] ) && self::is_https_url( $media['url'] ) ) {
			$post_payload['content'] = [
				'article' => [
					'source' => (string) $media['url'],
					'title'  => $title !== '' ? $title : 'ArtaQuest',
				],
			];
		}

		[ $cp, $jp, , $phdrs ] = self::http_full( 'POST', self::LINKEDIN_API . 'posts', [
			'headers' => $base_headers + [ 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( $post_payload ),
		] );
		$post_urn = trim( (string) ( $phdrs['x-restli-id'] ?? ( is_array( $jp ) ? ( $jp['id'] ?? '' ) : '' ) ) );
		if ( $cp < 200 || $cp >= 300 || $post_urn === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'LinkedIn post creation failed: ' . self::linkedin_error( $cp, $jp ),
			];
		}

		return [
			'status'  => 'published',
			'id'      => $post_urn,
			'url'     => 'https://www.linkedin.com/feed/update/' . rawurlencode( $post_urn ) . '/',
			'message' => 'Published to LinkedIn.',
		];
	}

	// ── Threads (container create → status poll → publish) ───────────────────

	/**
	 * Official Threads API flow: POST /{user-id}/threads, poll GET /{container-id}?fields=status,
	 * then POST /{user-id}/threads_publish. Video posts require a public https video_url.
	 * Text posts are used when no public video URL is available. Never posts during preflight.
	 */
	private static function publish_threads( array $media, array $secrets, $author_tag = '' ) {
		$token   = $secrets['THREADS_ACCESS_TOKEN'];
		$user_id = $secrets['THREADS_USER_ID'];
		$copy    = self::prepare_platform_copy( 'threads', $media, $author_tag );
		$text    = is_array( $copy )
			? (string) $copy['text']
			: self::apply_author_tag( (string) ( $media['caption'] ?? $media['title'] ?? '' ), $author_tag, self::THREADS_TEXT_MAX );
		$text    = self::clip_threads_text( self::limit_threads_urls( $text ) );

		$video_url = trim( (string) ( $media['video_url'] ?? $media['short_video_url'] ?? '' ) );
		if ( ! self::is_https_url( $video_url ) ) {
			$video_url = self::stage_public_video_url( $media );
		}
		$use_video = self::is_https_url( $video_url );
		if ( ! $use_video && trim( $text ) === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Threads publish requires a public video URL or caption text.',
			];
		}

		$payload = [
			'media_type' => $use_video ? 'VIDEO' : 'TEXT',
			'text'       => $text,
		];
		if ( $use_video ) {
			$payload['video_url'] = $video_url;
		} elseif ( ! empty( $media['url'] ) && self::is_https_url( $media['url'] ) ) {
			$payload['link_attachment'] = (string) $media['url'];
		}
		if ( ! empty( $media['ai_generated'] ) ) {
			$payload['is_made_with_ai'] = true;
		}

		$headers = [
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		];
		[ $c1, $j1 ] = self::http_full( 'POST', self::THREADS_API . rawurlencode( $user_id ) . '/threads', [
			'headers' => $headers,
			'body'    => wp_json_encode( $payload ),
		] );
		$container_id = (string) ( $j1['id'] ?? '' );
		if ( $c1 < 200 || $c1 >= 300 || $container_id === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Threads container create failed: ' . self::meta_error( $c1, $j1 ),
			];
		}

		$ready = false;
		$polls = $use_video ? 15 : self::MAX_POLLS;
		for ( $i = 0; $i < $polls; $i++ ) {
			[ $cs, $js ] = self::http_full(
				'GET',
				self::THREADS_API . rawurlencode( $container_id ) . '?fields=status,error_message',
				[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
			);
			$st = strtoupper( (string) ( $js['status'] ?? '' ) );
			if ( $cs >= 200 && $cs < 300 && ( $st === 'FINISHED' || $st === 'PUBLISHED' ) ) {
				$ready = true;
				break;
			}
			if ( $st === 'ERROR' || $st === 'EXPIRED' ) {
				return [
					'status' => 'failed',
					'error'  => 'Threads container processing failed (' . $st . '): ' . self::clip_err( (string) ( $js['error_message'] ?? '' ) ),
				];
			}
			if ( $cs < 200 || $cs >= 300 ) {
				return [
					'status' => 'failed',
					'error'  => 'Threads status poll failed: ' . self::meta_error( $cs, $js ),
				];
			}
			self::sleep_s( $use_video ? 2 : 2 );
		}
		if ( ! $ready ) {
			return [
				'status' => 'failed',
				'error'  => 'Threads container did not finish processing in time.',
			];
		}

		[ $c3, $j3 ] = self::http_full( 'POST', self::THREADS_API . rawurlencode( $user_id ) . '/threads_publish', [
			'headers' => $headers,
			'body'    => wp_json_encode( [ 'creation_id' => $container_id ] ),
		] );
		$media_id = (string) ( $j3['id'] ?? '' );
		if ( $c3 < 200 || $c3 >= 300 || $media_id === '' ) {
			return [
				'status' => 'failed',
				'error'  => 'Threads publish failed: ' . self::meta_error( $c3, $j3 ),
			];
		}

		$url = 'https://www.threads.net/';
		[ $cp, $jp ] = self::http_full(
			'GET',
			self::THREADS_API . rawurlencode( $media_id ) . '?fields=permalink,username',
			[ 'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ] ]
		);
		if ( $cp >= 200 && $cp < 300 && ! empty( $jp['permalink'] ) && self::is_https_url( $jp['permalink'] ) ) {
			$url = (string) $jp['permalink'];
		}

		return [
			'status'  => 'published',
			'id'      => $media_id,
			'url'     => $url,
			'message' => 'Published to Threads.',
		];
	}

	/**
	 * Threads VIDEO containers fetch a public URL. When the queue only has local bytes/path,
	 * stage a copy under uploads so Threads can retrieve it. Returns '' when staging is impossible.
	 */
	private static function stage_public_video_url( array $media ) {
		$src = self::media_source( $media, 'video' );
		if ( $src['size'] <= 0 ) {
			return '';
		}
		if ( $src['path'] !== '' && class_exists( '\\AQ\\AutoPublishQueue' ) ) {
			$url = AutoPublishQueue::upload_path_to_url( $src['path'] );
			if ( $url !== '' ) {
				return $url;
			}
		}
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return '';
		}
		$up = wp_upload_dir();
		if ( ! is_array( $up ) || empty( $up['basedir'] ) || empty( $up['baseurl'] ) ) {
			return '';
		}
		$dir = rtrim( (string) $up['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . 'aq-autopublish-tmp';
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return '';
		}
		$name = 'threads-' . substr( hash( 'sha256', (string) ( $src['path'] !== '' ? $src['path'] : $src['bytes'] ) ), 0, 16 ) . '.mp4';
		$dest = $dir . DIRECTORY_SEPARATOR . $name;
		if ( $src['path'] !== '' ) {
			if ( ! @copy( $src['path'], $dest ) ) {
				return '';
			}
		} elseif ( false === @file_put_contents( $dest, (string) $src['bytes'] ) ) {
			return '';
		}
		$url = rtrim( (string) $up['baseurl'], '/' ) . '/aq-autopublish-tmp/' . rawurlencode( $name );
		return self::is_https_url( $url ) ? $url : '';
	}

	/** Threads rejects posts with more than 5 unique URLs. Keep the first 5. */
	private static function limit_threads_urls( $text ) {
		$text = (string) $text;
		if ( ! preg_match_all( '#https?://[^\s]+#i', $text, $m ) ) {
			return $text;
		}
		$seen = [];
		foreach ( $m[0] as $url ) {
			$key = strtolower( $url );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( count( $seen ) > 5 ) {
				$text = str_replace( $url, '', $text );
			}
		}
		return trim( preg_replace( "/[ \t]{2,}/", ' ', $text ) );
	}

	/** Threads counts emoji as UTF-8 bytes; clip conservatively to the 500-character / byte budget. */
	private static function clip_threads_text( $text ) {
		$text = trim( (string) $text );
		if ( $text === '' ) {
			return '';
		}
		if ( strlen( $text ) <= self::THREADS_TEXT_MAX && self::utf8_len( $text ) <= self::THREADS_TEXT_MAX ) {
			return $text;
		}
		$out = '';
		$len = 0;
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return self::clip_utf8( $text, self::THREADS_TEXT_MAX );
		}
		foreach ( $chars as $ch ) {
			$cost = strlen( $ch ) > 1 ? strlen( $ch ) : 1;
			if ( $len + $cost > self::THREADS_TEXT_MAX ) {
				break;
			}
			$out .= $ch;
			$len += $cost;
		}
		return $out;
	}

	// ── Secret persistence helper (rotated OAuth refresh tokens) ──────────────

	private static function persist_secret( $name, $value ) {
		$value = trim( (string) $value );
		if ( $value === '' ) {
			return false;
		}
		if ( is_callable( self::$persist_secret ) ) {
			return (bool) call_user_func( self::$persist_secret, (string) $name, $value );
		}
		if ( class_exists( '\\AQ\\Vault' ) && Vault::available() ) {
			$saved = Vault::set( (string) $name, $value );
			if ( $saved && class_exists( '\\AQ\\Watchdog' ) ) {
				Watchdog::accept_vault_change( 'LyricVideoPublisher: rotated ' . (string) $name );
			}
			return (bool) $saved;
		}
		return false;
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
		$msg = (string) ( $j['error_description'] ?? $j['detail'] ?? $j['title'] ?? $j['errors'][0]['message'] ?? $j['error'] ?? '' );
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function bsky_error( $code, $j ) {
		$msg = (string) ( $j['message'] ?? $j['error'] ?? '' );
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function tiktok_error( $code, $j ) {
		$err_obj = ( is_array( $j ) && isset( $j['error'] ) && is_array( $j['error'] ) ) ? $j['error'] : null;
		$err_str = ( is_array( $j ) && isset( $j['error'] ) && is_string( $j['error'] ) ) ? $j['error'] : '';
		$msg     = (string) (
			( $err_obj['message'] ?? null )
			?? ( $err_obj['code'] ?? null )
			?? ( is_array( $j ) ? ( $j['error_description'] ?? $j['message'] ?? null ) : null )
			?? $err_str
		);
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function soundcloud_error( $code, $j ) {
		$msg = (string) ( $j['errors'][0]['error_message'] ?? $j['error_description'] ?? $j['error'] ?? $j['message'] ?? '' );
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function linkedin_error( $code, $j ) {
		$msg = (string) ( $j['message'] ?? $j['error_description'] ?? $j['error'] ?? '' );
		return self::clip_err( $msg !== '' ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
	}

	private static function clip_err( $s ) {
		$clean = trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
		return self::clip_utf8( $clean, 240 );
	}

	private static function utf8_len( $s ) {
		$s = (string) $s;
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $s, 'UTF-8' );
		}
		return strlen( $s );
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
