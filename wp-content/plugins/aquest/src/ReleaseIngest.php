<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Finished release ingest and one-click distribution endpoints (#416, #450).
 *
 * Lets a logged-in creator upload a finished release package (audio WAV/MP3, optional video MP4,
 * optional vertical 9:16 short_video MP4, optional cover JPG/PNG, optional notebook .ipynb/URL)
 * into `wp-content/uploads/aq-releases/{track_id}/`, creates the `aq_tracks` row (and optional
 * `aq_notebooks` row), supports server-side scheduled releases (`publish_at`, >=24h advance window),
 * and exposes `POST /wp-json/aq/v1/releases/{id}/distribute` to publish (or schedule) the track,
 * write full local media paths & release metadata into `aq_autopublish_outbox`, and enqueue both
 * social platform jobs (`aq_autopublish_jobs`) and the DistroKid release job (`aq_distrokid_jobs`).
 */
final class ReleaseIngest {

	const SUBDIR              = 'aq-releases';
	const META_FILENAME       = 'release-meta.json';
	const MAX_MEDIA_BYTES     = 536870912; // 512 MiB
	const MAX_COVER_BYTES     = 10485760;  // 10 MiB
	const MAX_NOTEBOOK_BYTES  = 10485760;  // 10 MiB
	const MIN_SCHEDULE_LEAD_S = 86400;     // 24 hours minimum advance scheduling window

	/** Test seam: override `wp_upload_dir()['basedir']`. */
	public static $uploads_dir = null;

	/** Test seam: override `wp_upload_dir()['baseurl']`. */
	public static $uploads_url = null;

	/** Test seam: allow local temp files (not `is_uploaded_file`) during CLI unit tests only. */
	public static $allow_local_tmp_files = false;

	/** Test seam: optional callable(): int returning current Unix timestamp. */
	public static $now_fn = null;

	/** Current Unix timestamp (supports deterministic tests via `$now_fn`). */
	public static function now() {
		return is_callable( self::$now_fn ) ? (int) call_user_func( self::$now_fn ) : time();
	}

	/** Reset all test seams. */
	public static function reset_seams() {
		self::$uploads_dir           = null;
		self::$uploads_url           = null;
		self::$allow_local_tmp_files = false;
		self::$now_fn                = null;
	}

	/**
	 * Parse and validate an optional ISO-8601 UTC `publish_at` timestamp.
	 * When `$enforce_min_lead` is true, requires at least 24 hours of advance notice so
	 * DistroKid (~24-28h Spotify/Apple Music ingestion) and social platforms publish in synchrony.
	 *
	 * @return array{ts:int,iso:string}|\WP_REST_Response
	 */
	public static function parse_publish_at( $raw, $enforce_min_lead = true ) {
		$str = trim( (string) $raw );
		if ( $str === '' ) {
			return [ 'ts' => 0, 'iso' => '' ];
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/i', $str ) ) {
			return Rest::err(
				'invalid_publish_at',
				'publish_at must be a valid ISO-8601 UTC timestamp (for example, 2026-12-30T15:00:00Z).',
				400
			);
		}
		try {
			$dt = new \DateTimeImmutable( $str );
		} catch ( \Throwable $e ) {
			return Rest::err(
				'invalid_publish_at',
				'publish_at could not be parsed as a valid ISO-8601 timestamp.',
				400
			);
		}
		$ts = (int) $dt->getTimestamp();
		if ( $ts <= 0 ) {
			return Rest::err( 'invalid_publish_at', 'publish_at must be a valid future timestamp.', 400 );
		}
		if ( $enforce_min_lead && $ts < ( self::now() + self::MIN_SCHEDULE_LEAD_S ) ) {
			return Rest::err(
				'publish_at_too_soon',
				'Scheduled releases must be submitted at least 24 hours in advance (next day at earliest) so DistroKid (~24-28h Spotify/Apple Music ingestion) and social platforms publish in synchrony.',
				400
			);
		}
		return [
			'ts'  => $ts,
			'iso' => gmdate( 'Y-m-d\TH:i:s\Z', $ts ),
		];
	}

	/** Self-register REST routes on `rest_api_init`. */
	public static function register_rest() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		$no_store = static function ( $out ) {
			if ( $out instanceof \WP_REST_Response ) {
				$out->header( 'Cache-Control', 'private, no-store' );
				return $out;
			}
			$res = new \WP_REST_Response( $out, 200 );
			$res->header( 'Cache-Control', 'private, no-store' );
			return $res;
		};
		register_rest_route(
			'aq/v1',
			'/releases/ingest',
			[
				'methods'             => 'POST',
				'permission_callback' => [ self::class, 'session_user_ok' ],
				'callback'            => static function ( $req ) use ( $no_store ) {
					return $no_store( self::rest_ingest( $req ) );
				},
			]
		);

		register_rest_route(
			'aq/v1',
			'/releases/(?P<id>[0-9]+)/distribute',
			[
				'methods'             => 'POST',
				'permission_callback' => [ self::class, 'session_user_ok' ],
				'callback'            => static function ( $req ) use ( $no_store ) {
					return $no_store( self::rest_distribute( $req ) );
				},
			]
		);
	}

	/**
	 * Session-only member gate: release uploads and distribution are never reachable
	 * via personal access tokens (consistent with Api::TOKEN_ROUTES and AutoPublishStatus).
	 */
	public static function session_user_ok() {
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return false;
		}
		return function_exists( 'is_user_logged_in' ) && is_user_logged_in();
	}

	/**
	 * POST /wp-json/aq/v1/releases/ingest (logged-in creator; multipart/form-data).
	 */
	public static function rest_ingest( $req ) {
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return Rest::err( 'session_only', 'Release ingest requires a signed-in browser session, never an API token.', 403 );
		}
		$uid = self::current_uid();
		if ( $uid <= 0 ) {
			return Rest::err( 'unauthorized', 'Sign in to ingest a release.', 401 );
		}

		$title = self::clip_text( (string) self::param( $req, 'title', '' ), 255 );
		if ( $title === '' ) {
			return Rest::err( 'missing_title', 'A release title is required.', 400 );
		}

		$artist_name = self::clip_text( (string) self::param( $req, 'artist_name', '' ), 160 );
		if ( $artist_name === '' ) {
			$artist_name = self::default_artist_name( $uid );
		}
		$language = self::clip_text( (string) self::param( $req, 'language', 'English' ), 64 );
		if ( $language === '' ) {
			$language = 'English';
		}
		$genre = self::clip_text( (string) self::param( $req, 'genre', 'Electronic' ), 64 );
		if ( $genre === '' ) {
			$genre = 'Electronic';
		}
		$max_caption        = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::MAX_CAPTION_STORE : 20000;
		$max_lyrics         = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::MAX_LYRICS_STORE : 20000;
		$caption            = self::clip_textarea( (string) self::param( $req, 'caption', '' ), $max_caption );
		$lyrics             = self::clip_textarea( (string) self::param( $req, 'lyrics', '' ), $max_lyrics );
		$lore               = self::clip_textarea( (string) ( self::param( $req, 'lore', null ) ?? self::param( $req, 'sources', '' ) ), 1000 );
		$bpm                = self::clip_text( (string) self::param( $req, 'bpm', '' ), 32 );
		$musical_key        = self::clip_text( (string) ( self::param( $req, 'musical_key', null ) ?? self::param( $req, 'key', '' ) ), 32 );
		$tags_raw           = self::param( $req, 'tags', [] );
		$tags               = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::normalize_tags( $tags_raw ) : [];
		$overrides_raw      = self::param( $req, 'platform_overrides', [] );
		$platform_overrides = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::normalize_platform_overrides( $overrides_raw ) : [];

		$ai_param     = self::param( $req, 'ai_generated', null );
		$ai_generated = ( null === $ai_param || $ai_param === '' ) ? true : AutoPublishOutbox::is_truthy_flag( $ai_param );
		$publish_now  = AutoPublishOutbox::is_truthy_flag( self::param( $req, 'publish_now', false ) );

		$sched = self::parse_publish_at( self::param( $req, 'publish_at', '' ), true );
		if ( $sched instanceof \WP_REST_Response ) {
			return $sched;
		}
		$publish_at_ts  = (int) $sched['ts'];
		$publish_at_iso = (string) $sched['iso'];
		$is_scheduled   = ( $publish_at_ts > 0 );

		$notebook_url = trim( (string) self::param( $req, 'notebook_url', '' ) );
		if ( $notebook_url !== '' ) {
			$notebook_url = self::clean_http_url( $notebook_url, 300 );
			if ( $notebook_url === '' ) {
				return Rest::err( 'invalid_notebook_url', 'notebook_url must be a valid http(s) URL.', 400 );
			}
		}

		// Collect & validate multipart files BEFORE inserting any DB rows.
		$files = self::collect_files( $req );

		$audio_file = $files['audio'] ?? null;
		if ( ! is_array( $audio_file ) || empty( $audio_file['tmp_name'] ) ) {
			return Rest::err( 'missing_audio', 'An audio file (WAV or MP3) is required.', 400 );
		}
		$audio_spec = self::validate_audio_file( $audio_file );
		if ( $audio_spec instanceof \WP_REST_Response ) {
			return $audio_spec;
		}

		$video_spec = null;
		if ( isset( $files['video'] ) && is_array( $files['video'] ) && ! empty( $files['video']['tmp_name'] ) ) {
			$video_spec = self::validate_video_file( $files['video'] );
			if ( $video_spec instanceof \WP_REST_Response ) {
				return $video_spec;
			}
		}

		$short_video_spec = null;
		if ( isset( $files['short_video'] ) && is_array( $files['short_video'] ) && ! empty( $files['short_video']['tmp_name'] ) ) {
			$short_video_spec = self::validate_video_file( $files['short_video'] );
			if ( $short_video_spec instanceof \WP_REST_Response ) {
				return $short_video_spec;
			}
		}

		$cover_spec = null;
		if ( isset( $files['cover'] ) && is_array( $files['cover'] ) && ! empty( $files['cover']['tmp_name'] ) ) {
			$cover_spec = self::validate_cover_file( $files['cover'] );
			if ( $cover_spec instanceof \WP_REST_Response ) {
				return $cover_spec;
			}
		}

		$nb_spec = null;
		if ( isset( $files['notebook_file'] ) && is_array( $files['notebook_file'] ) && ! empty( $files['notebook_file']['tmp_name'] ) ) {
			$nb_spec = self::validate_notebook_file( $files['notebook_file'] );
			if ( $nb_spec instanceof \WP_REST_Response ) {
				return $nb_spec;
			}
		}

		[ $basedir, $baseurl ] = self::uploads_base();
		if ( $basedir === '' || $baseurl === '' ) {
			return Rest::err( 'uploads_unavailable', 'Uploads directory is not configured.', 500 );
		}

		// Ensure tables & studio columns.
		if ( class_exists( '\\AQ\\Music' ) && method_exists( '\\AQ\\Music', 'ensure_tables' ) ) {
			Music::ensure_tables();
		}
		AutoPublishOutbox::ensure_table();
		AutoPublishOutbox::ensure_columns_for( 'aq_tracks', 1 );

		$now  = Data::now();
		$slug = self::unique_track_slug( $title );
		if ( $is_scheduled ) {
			$track_state  = 'scheduled';
			$track_status = 'draft';
		} else {
			$track_state  = $publish_now ? 'live' : 'review';
			$track_status = $publish_now ? 'published' : 'draft';
		}

		$track_id = (int) Data::insert(
			'aq_tracks',
			[
				'author_id'   => $uid,
				'slug'        => $slug,
				'title'       => $title,
				'kind'        => 'music',
				'voice'       => '',
				'seconds'     => 0,
				'brief'       => $caption !== '' ? $caption : ( $lore !== '' ? $lore : 'Finished release ingest' ),
				'manuscript'  => '',
				'summary'     => $caption !== '' ? $caption : $lyrics,
				'lyrics'      => $lyrics,
				'audio_url'   => '',
				'audio_mime'  => $audio_spec['mime'],
				'cover'       => '',
				'rights_ok'   => 1,
				'status'      => $track_status,
				'track_state' => $track_state,
				'created'     => $now,
				'updated'     => $now,
			]
		);
		if ( $track_id <= 0 ) {
			return Rest::err( 'insert_failed', 'Could not create the track record.', 500 );
		}

		$release_dir = rtrim( $basedir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . self::SUBDIR . DIRECTORY_SEPARATOR . $track_id;
		$release_url = rtrim( $baseurl, '/' ) . '/' . self::SUBDIR . '/' . $track_id;
		if ( ! self::mkdir_p( $release_dir ) ) {
			self::cleanup_failed_ingest( $track_id, $release_dir );
			return Rest::err( 'storage_failed', 'Could not create release upload directory.', 500 );
		}

		$audio_name = 'audio.' . $audio_spec['ext'];
		$audio_path = $release_dir . DIRECTORY_SEPARATOR . $audio_name;
		$audio_url  = $release_url . '/' . $audio_name;
		if ( ! self::store_file( $audio_spec['tmp_name'], $audio_path ) ) {
			self::cleanup_failed_ingest( $track_id, $release_dir );
			return Rest::err( 'audio_store_failed', 'Could not store uploaded audio file.', 500 );
		}

		$video_path = '';
		$video_mime = '';
		if ( is_array( $video_spec ) ) {
			$video_name = 'video.' . $video_spec['ext'];
			$video_path = $release_dir . DIRECTORY_SEPARATOR . $video_name;
			$video_mime = $video_spec['mime'];
			if ( ! self::store_file( $video_spec['tmp_name'], $video_path ) ) {
				self::cleanup_failed_ingest( $track_id, $release_dir );
				return Rest::err( 'video_store_failed', 'Could not store uploaded video file.', 500 );
			}
		}

		$short_video_path = '';
		$short_video_mime = '';
		if ( is_array( $short_video_spec ) ) {
			$short_video_name = 'short_video.' . $short_video_spec['ext'];
			$short_video_path = $release_dir . DIRECTORY_SEPARATOR . $short_video_name;
			$short_video_mime = $short_video_spec['mime'];
			if ( ! self::store_file( $short_video_spec['tmp_name'], $short_video_path ) ) {
				self::cleanup_failed_ingest( $track_id, $release_dir );
				return Rest::err( 'short_video_store_failed', 'Could not store uploaded short video file.', 500 );
			}
		}

		$thumb_path = '';
		$thumb_mime = '';
		$cover_url  = '';
		if ( is_array( $cover_spec ) ) {
			$cover_name = 'cover.' . $cover_spec['ext'];
			$thumb_path = $release_dir . DIRECTORY_SEPARATOR . $cover_name;
			$thumb_mime = $cover_spec['mime'];
			$cover_url  = $release_url . '/' . $cover_name;
			if ( ! self::store_file( $cover_spec['tmp_name'], $thumb_path ) ) {
				self::cleanup_failed_ingest( $track_id, $release_dir );
				return Rest::err( 'cover_store_failed', 'Could not store uploaded cover image.', 500 );
			}
		}

		$nb_stored_path = '';
		$nb_contents    = '';
		if ( is_array( $nb_spec ) ) {
			$nb_stored_path = $release_dir . DIRECTORY_SEPARATOR . 'notebook.ipynb';
			$nb_contents    = (string) $nb_spec['contents'];
			if ( @file_put_contents( $nb_stored_path, $nb_contents ) === false ) {
				self::cleanup_failed_ingest( $track_id, $release_dir );
				return Rest::err( 'notebook_store_failed', 'Could not store uploaded notebook file.', 500 );
			}
			@chmod( $nb_stored_path, 0644 );
		}

		// Update track row with stored media URLs + AI metadata.
		global $wpdb;
		$wpdb->update(
			Data::t( 'aq_tracks' ),
			[
				'audio_url'  => $audio_url,
				'audio_mime' => $audio_spec['mime'],
				'cover'      => $cover_url,
				'updated'    => Data::now(),
			],
			[ 'id' => $track_id ]
		);
		AutoPublishOutbox::set_ai_metadata( 'track', $track_id, $ai_generated, 'release-ingest' );

		// Optionally create & link an `aq_notebooks` row with `ai_generated`.
		$notebook_id = 0;
		if ( $nb_contents !== '' || $notebook_url !== '' ) {
			$notebook_id = self::create_linked_notebook(
				$uid,
				$title,
				$caption,
				$nb_contents,
				$notebook_url,
				$cover_url,
				$ai_generated,
				$now
			);
		}

		$release_meta = [
			'track_id'           => $track_id,
			'title'              => $title,
			'slug'               => $slug,
			'artist_name'        => $artist_name,
			'language'           => $language,
			'genre'              => $genre,
			'caption'            => $caption,
			'lyrics'             => $lyrics,
			'lore'               => $lore,
			'bpm'                => $bpm,
			'musical_key'        => $musical_key,
			'tags'               => $tags,
			'platform_overrides' => $platform_overrides,
			'ai_generated'       => $ai_generated,
			'notebook_id'      => $notebook_id,
			'notebook_url'     => $notebook_url,
			'audio_path'       => $audio_path,
			'audio_mime'       => $audio_spec['mime'],
			'audio_url'        => $audio_url,
			'video_path'       => $video_path,
			'video_mime'       => $video_mime,
			'short_video_path' => $short_video_path,
			'short_video_mime' => $short_video_mime,
			'thumb_path'       => $thumb_path,
			'thumb_mime'       => $thumb_mime,
			'cover_url'        => $cover_url,
			'publish_at'       => $publish_at_iso,
		];
		self::write_release_meta( $release_dir, $release_meta );

		if ( $publish_now || $is_scheduled ) {
			AutoPublishOutbox::record(
				'track',
				$track_id,
				$uid,
				self::build_outbox_meta( $track_id, $release_meta )
			);
		}

		return [
			'ok'          => true,
			'track_id'    => $track_id,
			'public_url'  => '/listen/' . $track_id . '/',
			'notebook_id' => $notebook_id > 0 ? $notebook_id : null,
			'media'       => [
				'audio_path'       => $audio_path,
				'video_path'       => $video_path !== '' ? $video_path : null,
				'short_video_path' => $short_video_path !== '' ? $short_video_path : null,
				'thumb_path'       => $thumb_path !== '' ? $thumb_path : null,
			],
			'publish_at'  => $publish_at_iso !== '' ? $publish_at_iso : null,
			'state'       => $is_scheduled ? 'scheduled' : ( $publish_now ? 'published' : 'review' ),
		];
	}

	/**
	 * POST /wp-json/aq/v1/releases/{id}/distribute (logged-in track owner or admin).
	 */
	public static function rest_distribute( $req ) {
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return Rest::err( 'session_only', 'Release distribution requires a signed-in browser session, never an API token.', 403 );
		}
		$uid = self::current_uid();
		if ( $uid <= 0 ) {
			return Rest::err( 'unauthorized', 'Sign in to distribute a release.', 401 );
		}

		$track_id = (int) self::param( $req, 'id', 0 );
		if ( $track_id <= 0 ) {
			return Rest::err( 'invalid_id', 'A positive release track id is required.', 400 );
		}

		if ( class_exists( '\\AQ\\Music' ) && method_exists( '\\AQ\\Music', 'ensure_tables' ) ) {
			Music::ensure_tables();
		}
		AutoPublishOutbox::ensure_table();
		AutoPublishQueue::ensure_table();

		$track = Data::one(
			'SELECT * FROM ' . Data::t( 'aq_tracks' ) . ' WHERE id = %d LIMIT 1',
			[ $track_id ]
		);
		if ( ! is_array( $track ) || (string) ( $track['status'] ?? '' ) === 'removed' ) {
			return Rest::err( 'not_found', 'Track not found.', 404 );
		}

		$creator_id = (int) ( $track['author_id'] ?? 0 );
		$is_admin   = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
		if ( $uid !== $creator_id && ! $is_admin ) {
			return Rest::err( 'forbidden', 'Only the track owner or an administrator can distribute this release.', 403 );
		}

		$stored_meta = self::read_release_meta( $track_id );
		$ai_flag     = array_key_exists( 'ai_generated', $track )
			? AutoPublishOutbox::is_truthy_flag( $track['ai_generated'] )
			: ( array_key_exists( 'ai_generated', $stored_meta ) ? AutoPublishOutbox::is_truthy_flag( $stored_meta['ai_generated'] ) : true );
		if ( AutoPublishOutbox::is_opted_out( 'track', [ 'ai_generated' => $ai_flag ] ) ) {
			return Rest::err( 'opted_out', 'This release is opted out of auto-publish.', 400 );
		}

		// Resolve optional `publish_at`: enforce >=24h lead when supplied on request;
		// honor an already-stored future `publish_at` from ingest without re-failing if <24h remains.
		$req_publish_at = trim( (string) self::param( $req, 'publish_at', '' ) );
		$publish_at_ts  = 0;
		$publish_at_iso = '';
		if ( $req_publish_at !== '' ) {
			$sched = self::parse_publish_at( $req_publish_at, true );
			if ( $sched instanceof \WP_REST_Response ) {
				return $sched;
			}
			$publish_at_ts  = (int) $sched['ts'];
			$publish_at_iso = (string) $sched['iso'];
		} elseif ( ! empty( $stored_meta['publish_at'] ) ) {
			$sched = self::parse_publish_at( (string) $stored_meta['publish_at'], false );
			if ( is_array( $sched ) && (int) $sched['ts'] > self::now() ) {
				$publish_at_ts  = (int) $sched['ts'];
				$publish_at_iso = (string) $sched['iso'];
			}
		}
		$is_scheduled = ( $publish_at_ts > self::now() );

		if ( $is_scheduled ) {
			// Keep track non-public (`draft` / `scheduled`) until `publish_at` is reached by AutoPublishQueue::tick().
			if ( (string) ( $track['status'] ?? '' ) !== 'draft' || (string) ( $track['track_state'] ?? '' ) !== 'scheduled' ) {
				Data::update(
					'aq_tracks',
					[
						'status'      => 'draft',
						'track_state' => 'scheduled',
						'updated'     => Data::now(),
					],
					[ 'id' => $track_id ]
				);
				$track['status']      = 'draft';
				$track['track_state'] = 'scheduled';
			}
		} elseif ( (string) ( $track['status'] ?? '' ) !== 'published' ) {
			// Publish immediately when no future schedule is active.
			Data::update(
				'aq_tracks',
				[
					'status'      => 'published',
					'track_state' => 'live',
					'updated'     => Data::now(),
				],
				[ 'id' => $track_id ]
			);
			$track['status']      = 'published';
			$track['track_state'] = 'live';
		}

		// Merge stored ingest metadata, DB track fields, and any optional request overrides.
		$artist_name = self::clip_text(
			(string) self::param( $req, 'artist_name', (string) ( $stored_meta['artist_name'] ?? self::default_artist_name( $creator_id ) ) ),
			160
		);
		$language = self::clip_text(
			(string) self::param( $req, 'language', (string) ( $stored_meta['language'] ?? 'English' ) ),
			64
		);
		$genre = self::clip_text(
			(string) self::param( $req, 'genre', (string) ( $stored_meta['genre'] ?? 'Electronic' ) ),
			64
		);
		$max_caption = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::MAX_CAPTION_STORE : 20000;
		$max_lyrics  = class_exists( '\\AQ\\ReleaseCopy' ) ? ReleaseCopy::MAX_LYRICS_STORE : 20000;
		$caption     = self::clip_textarea(
			(string) self::param( $req, 'caption', (string) ( $stored_meta['caption'] ?? $track['summary'] ?? '' ) ),
			$max_caption
		);
		$fallback_lyrics = (string) ( $stored_meta['lyrics'] ?? '' );
		if ( $fallback_lyrics === '' ) {
			$fallback_lyrics = (string) ( $track['lyrics'] ?? '' );
		}
		if ( $fallback_lyrics === '' ) {
			$fallback_lyrics = (string) ( $track['manuscript'] ?? '' );
		}
		$lyrics = self::clip_textarea(
			(string) self::param( $req, 'lyrics', $fallback_lyrics ),
			$max_lyrics
		);
		$lore = self::clip_textarea(
			(string) ( self::param( $req, 'lore', null ) ?? self::param( $req, 'sources', (string) ( $stored_meta['lore'] ?? '' ) ) ),
			1000
		);
		$bpm = self::clip_text(
			(string) self::param( $req, 'bpm', (string) ( $stored_meta['bpm'] ?? '' ) ),
			32
		);
		$musical_key = self::clip_text(
			(string) ( self::param( $req, 'musical_key', null ) ?? self::param( $req, 'key', (string) ( $stored_meta['musical_key'] ?? '' ) ) ),
			32
		);
		$tags_param = self::param( $req, 'tags', null );
		$tags       = class_exists( '\\AQ\\ReleaseCopy' )
			? ReleaseCopy::normalize_tags( null !== $tags_param ? $tags_param : ( $stored_meta['tags'] ?? [] ) )
			: [];
		$ov_param           = self::param( $req, 'platform_overrides', null );
		$platform_overrides = class_exists( '\\AQ\\ReleaseCopy' )
			? ReleaseCopy::normalize_platform_overrides( null !== $ov_param ? $ov_param : ( $stored_meta['platform_overrides'] ?? [] ) )
			: [];
		$notebook_id = (int) self::param( $req, 'notebook_id', (int) ( $stored_meta['notebook_id'] ?? 0 ) );

		$audio_path = trim( (string) ( $stored_meta['audio_path'] ?? '' ) );
		if ( $audio_path === '' && ! empty( $track['audio_url'] ) ) {
			$audio_path = AutoPublishQueue::upload_url_to_path( (string) $track['audio_url'] );
		}
		$audio_mime = trim( (string) ( $stored_meta['audio_mime'] ?? $track['audio_mime'] ?? '' ) );

		$video_path       = trim( (string) ( $stored_meta['video_path'] ?? '' ) );
		$video_mime       = trim( (string) ( $stored_meta['video_mime'] ?? '' ) );
		$short_video_path = trim( (string) ( $stored_meta['short_video_path'] ?? '' ) );
		$short_video_mime = trim( (string) ( $stored_meta['short_video_mime'] ?? '' ) );

		$thumb_path = trim( (string) ( $stored_meta['thumb_path'] ?? '' ) );
		if ( $thumb_path === '' && ! empty( $track['cover'] ) ) {
			$thumb_path = AutoPublishQueue::upload_url_to_path( (string) $track['cover'] );
		}
		$thumb_mime = trim( (string) ( $stored_meta['thumb_mime'] ?? '' ) );

		$merged_meta = [
			'title'              => (string) ( $track['title'] ?? $stored_meta['title'] ?? '' ),
			'slug'               => (string) ( $track['slug'] ?? $stored_meta['slug'] ?? '' ),
			'artist_name'        => $artist_name,
			'language'           => $language !== '' ? $language : 'English',
			'genre'              => $genre !== '' ? $genre : 'Electronic',
			'caption'            => $caption,
			'lyrics'             => $lyrics,
			'lore'               => $lore,
			'bpm'                => $bpm,
			'musical_key'        => $musical_key,
			'tags'               => $tags,
			'platform_overrides' => $platform_overrides,
			'ai_generated'       => $ai_flag,
			'notebook_id'      => $notebook_id,
			'audio_path'       => $audio_path,
			'audio_mime'       => $audio_mime,
			'audio_url'        => (string) ( $track['audio_url'] ?? $stored_meta['audio_url'] ?? '' ),
			'video_path'       => $video_path,
			'video_mime'       => $video_mime,
			'short_video_path' => $short_video_path,
			'short_video_mime' => $short_video_mime,
			'thumb_path'       => $thumb_path,
			'thumb_mime'       => $thumb_mime,
			'cover_url'        => (string) ( $track['cover'] ?? $stored_meta['cover_url'] ?? '' ),
			'publish_at'       => $publish_at_iso,
		];

		if ( $publish_at_iso !== '' ) {
			[ $basedir ] = self::uploads_base();
			if ( $basedir !== '' ) {
				$release_dir = rtrim( $basedir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . self::SUBDIR . DIRECTORY_SEPARATOR . $track_id;
				if ( is_dir( $release_dir ) ) {
					self::write_release_meta( $release_dir, array_merge( $stored_meta, $merged_meta ) );
				}
			}
		}

		$outbox_meta = self::build_outbox_meta( $track_id, $merged_meta );
		$recorded    = AutoPublishOutbox::record( 'track', $track_id, $creator_id, $outbox_meta );
		if ( ! $recorded ) {
			return Rest::err( 'outbox_failed', 'Could not record release in auto-publish outbox.', 500 );
		}

		$outbox    = AutoPublishOutbox::get( 'track', $track_id );
		$outbox_id = is_array( $outbox ) ? (int) ( $outbox['id'] ?? 0 ) : 0;

		// Determine applicable social platforms (#416, #431, #450):
		// - Video-bearing tracks target all social platforms (`shorts` skips cleanly if no dedicated `short_video`).
		// - Audio-only tracks target SoundCloud plus X, Instagram, and LinkedIn (LinkedIn posts without video;
		//   video-only X and Instagram record `skipped` with an explicit reason instead of dropping silently).
		$target_platforms = [];
		if ( $video_path !== '' || $short_video_path !== '' ) {
			$target_platforms = AutoPublishQueue::TARGET_PLATFORMS;
		} elseif ( $audio_path !== '' || ! empty( $track['audio_url'] ) ) {
			$target_platforms = array_values( array_unique( array_merge(
				AutoPublishQueue::AUDIO_PLATFORMS,
				[ 'x', 'instagram', 'linkedin', 'facebook', 'bsky', 'threads' ]
			) ) );
		}
		$queued_platforms = ! empty( $target_platforms )
			? AutoPublishQueue::expand_item( 'track', $track_id, $target_platforms )
			: [];

		$distrokid_job_id = self::find_distrokid_job_id( $track_id );

		return [
			'ok'               => true,
			'outbox_id'        => $outbox_id,
			'queued_platforms' => $queued_platforms,
			'distrokid_job_id' => $distrokid_job_id > 0 ? $distrokid_job_id : null,
			'queue_enabled'    => AutoPublishQueue::is_enabled(),
			'publish_at'       => $publish_at_iso !== '' ? $publish_at_iso : null,
			'scheduled'        => $is_scheduled,
		];
	}

	// ── Internal helpers ───────────────────────────────────────────────────────

	private static function build_outbox_meta( $track_id, array $m ) {
		$ai_generated = array_key_exists( 'ai_generated', $m ) ? (bool) $m['ai_generated'] : true;
		$meta = [
			'ai_generated' => $ai_generated,
			'studio'       => 'artasound',
			'ai_model'     => $ai_generated ? 'release-ingest' : '',
			'public_url'   => AutoPublishOutbox::public_url( '/listen/' . (int) $track_id . '/' ),
			'title'        => (string) ( $m['title'] ?? '' ),
			'slug'         => (string) ( $m['slug'] ?? '' ),
			'subkind'      => 'music',
			'caption'      => (string) ( $m['caption'] ?? '' ),
			'artist_name'  => (string) ( $m['artist_name'] ?? '' ),
			'language'     => (string) ( $m['language'] ?? 'English' ),
			'genre'        => (string) ( $m['genre'] ?? 'Electronic' ),
		];
		foreach ( [ 'video_path', 'video_mime', 'short_video_path', 'short_video_mime', 'audio_path', 'audio_mime', 'thumb_path', 'thumb_mime' ] as $k ) {
			if ( ! empty( $m[ $k ] ) ) {
				$meta[ $k ] = (string) $m[ $k ];
			}
		}
		if ( ! empty( $m['publish_at'] ) ) {
			$meta['publish_at'] = (string) $m['publish_at'];
		}
		if ( ! empty( $m['notebook_id'] ) && (int) $m['notebook_id'] > 0 ) {
			$meta['notebook_id'] = (int) $m['notebook_id'];
		}
		if ( ! empty( $m['audio_url'] ) ) {
			$meta['audio_url'] = (string) $m['audio_url'];
		}
		if ( ! empty( $m['cover_url'] ) ) {
			$meta['cover_url'] = (string) $m['cover_url'];
		}
		foreach ( [ 'lyrics', 'lore', 'bpm', 'musical_key' ] as $tk ) {
			if ( ! empty( $m[ $tk ] ) && is_string( $m[ $tk ] ) ) {
				$meta[ $tk ] = $m[ $tk ];
			}
		}
		if ( ! empty( $m['tags'] ) && is_array( $m['tags'] ) ) {
			$meta['tags'] = $m['tags'];
		}
		if ( ! empty( $m['platform_overrides'] ) && is_array( $m['platform_overrides'] ) ) {
			$meta['platform_overrides'] = $m['platform_overrides'];
		}
		return $meta;
	}

	private static function find_distrokid_job_id( $track_id ) {
		if ( ! class_exists( '\\AQ\\DistroKid' ) ) {
			return 0;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$row  = Data::one(
			'SELECT id FROM ' . Data::t( DistroKid::TABLE ) . ' WHERE track_id = %d LIMIT 1',
			[ (int) $track_id ]
		);
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
		return is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
	}

	private static function create_linked_notebook( $uid, $title, $caption, $ipynb, $notebook_url, $cover_url, $ai_generated, $now ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		if ( class_exists( '\\AQ\\Notebook' ) && method_exists( '\\AQ\\Notebook', 'ensure_tables' ) ) {
			Notebook::ensure_tables();
		}
		AutoPublishOutbox::ensure_columns_for( 'aq_notebooks', 0 );

		$colab_url  = stripos( $notebook_url, 'colab.research.google.com' ) !== false ? $notebook_url : '';
		$kaggle_url = stripos( $notebook_url, 'kaggle.com' ) !== false ? $notebook_url : '';
		$slug       = self::unique_notebook_slug( $title );

		$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$nb_id = (int) Data::insert(
			'aq_notebooks',
			[
				'author_id'  => (int) $uid,
				'kind'       => 'music',
				'slug'       => $slug,
				'title'      => self::clip_text( $title, 200 ),
				'abstract'   => self::clip_textarea( $caption, 2000 ),
				'ipynb'      => $ipynb,
				'thumb'      => self::clip_text( $cover_url, 600 ),
				'size_bytes' => strlen( $ipynb ),
				'status'     => 'draft',
				'record_url' => $notebook_url,
				'colab_url'  => $colab_url,
				'kaggle_url' => $kaggle_url,
				'created'    => (int) $now,
				'updated'    => (int) $now,
			]
		);
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
		if ( $nb_id > 0 ) {
			AutoPublishOutbox::set_ai_metadata( 'notebook', $nb_id, $ai_generated, 'release-ingest' );
		}
		return $nb_id;
	}

	private static function collect_files( $req ) {
		if ( is_object( $req ) && method_exists( $req, 'get_file_params' ) ) {
			$fp = $req->get_file_params();
			if ( is_array( $fp ) && ! empty( $fp ) ) {
				return $fp;
			}
		}
		return is_array( $_FILES ) ? $_FILES : [];
	}

	private static function validate_audio_file( array $file ) {
		$check = self::check_upload_basics( $file, self::MAX_MEDIA_BYTES, 'audio' );
		if ( $check instanceof \WP_REST_Response ) {
			return $check;
		}
		$ext = strtolower( (string) pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'wav', 'mp3' ], true ) ) {
			return Rest::err( 'invalid_audio_type', 'Audio file must be a .wav or .mp3 file.', 400 );
		}
		$h = (string) @file_get_contents( $check['tmp_name'], false, null, 0, 16 );
		if ( $ext === 'wav' ) {
			if ( strncmp( $h, 'RIFF', 4 ) !== 0 || substr( $h, 8, 4 ) !== 'WAVE' ) {
				return Rest::err( 'invalid_audio_bytes', 'Uploaded WAV file failed audio header validation.', 400 );
			}
			$mime = 'audio/wav';
		} else {
			$is_id3  = ( strncmp( $h, 'ID3', 3 ) === 0 );
			$is_sync = ( strlen( $h ) >= 2 && ord( $h[0] ) === 0xFF && ( ord( $h[1] ) & 0xE0 ) === 0xE0 );
			if ( ! $is_id3 && ! $is_sync ) {
				return Rest::err( 'invalid_audio_bytes', 'Uploaded MP3 file failed audio header validation.', 400 );
			}
			$mime = 'audio/mpeg';
		}
		return [
			'tmp_name' => $check['tmp_name'],
			'ext'      => $ext,
			'mime'     => $mime,
		];
	}

	private static function validate_video_file( array $file ) {
		$check = self::check_upload_basics( $file, self::MAX_MEDIA_BYTES, 'video' );
		if ( $check instanceof \WP_REST_Response ) {
			return $check;
		}
		$ext = strtolower( (string) pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
		if ( $ext !== 'mp4' ) {
			return Rest::err( 'invalid_video_type', 'Video file must be an .mp4 file.', 400 );
		}
		$h = (string) @file_get_contents( $check['tmp_name'], false, null, 0, 16 );
		if ( strlen( $h ) < 8 || substr( $h, 4, 4 ) !== 'ftyp' ) {
			return Rest::err( 'invalid_video_bytes', 'Uploaded MP4 file failed video header validation.', 400 );
		}
		return [
			'tmp_name' => $check['tmp_name'],
			'ext'      => 'mp4',
			'mime'     => 'video/mp4',
		];
	}

	private static function validate_cover_file( array $file ) {
		$check = self::check_upload_basics( $file, self::MAX_COVER_BYTES, 'cover' );
		if ( $check instanceof \WP_REST_Response ) {
			return $check;
		}
		$ext = strtolower( (string) pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'jpg', 'jpeg', 'png' ], true ) ) {
			return Rest::err( 'invalid_cover_type', 'Cover image must be a .jpg, .jpeg, or .png file.', 400 );
		}
		$h = (string) @file_get_contents( $check['tmp_name'], false, null, 0, 8 );
		if ( $ext === 'png' ) {
			if ( strncmp( $h, "\x89PNG", 4 ) !== 0 ) {
				return Rest::err( 'invalid_cover_bytes', 'Uploaded PNG cover failed image header validation.', 400 );
			}
			$mime = 'image/png';
		} else {
			if ( strncmp( $h, "\xFF\xD8\xFF", 3 ) !== 0 ) {
				return Rest::err( 'invalid_cover_bytes', 'Uploaded JPEG cover failed image header validation.', 400 );
			}
			$ext  = 'jpg';
			$mime = 'image/jpeg';
		}
		return [
			'tmp_name' => $check['tmp_name'],
			'ext'      => $ext,
			'mime'     => $mime,
		];
	}

	private static function validate_notebook_file( array $file ) {
		$check = self::check_upload_basics( $file, self::MAX_NOTEBOOK_BYTES, 'notebook_file' );
		if ( $check instanceof \WP_REST_Response ) {
			return $check;
		}
		$ext = strtolower( (string) pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
		if ( $ext !== 'ipynb' ) {
			return Rest::err( 'invalid_notebook_type', 'Notebook file must have a .ipynb extension.', 400 );
		}
		$raw = @file_get_contents( $check['tmp_name'] );
		if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
			return Rest::err( 'invalid_notebook_bytes', 'Uploaded notebook file is empty.', 400 );
		}
		$dec = json_decode( $raw, true );
		if ( ! is_array( $dec ) ) {
			return Rest::err( 'invalid_notebook_json', 'Uploaded notebook file is not valid JSON.', 400 );
		}
		return [
			'tmp_name' => $check['tmp_name'],
			'contents' => $raw,
		];
	}

	private static function check_upload_basics( array $file, $max_bytes, $label ) {
		$err = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_OK;
		if ( $err !== UPLOAD_ERR_OK ) {
			return Rest::err( 'upload_error', "Upload failed for {$label} (error code {$err}).", 400 );
		}
		$tmp = (string) ( $file['tmp_name'] ?? '' );
		if ( $tmp === '' || ! is_file( $tmp ) || ! is_readable( $tmp ) ) {
			return Rest::err( 'upload_missing', "Uploaded {$label} file could not be read.", 400 );
		}
		if ( ! is_uploaded_file( $tmp ) && ! self::$allow_local_tmp_files ) {
			return Rest::err( 'invalid_upload', "File {$label} is not a valid HTTP upload.", 400 );
		}
		$size = @filesize( $tmp );
		if ( $size === false || $size <= 0 ) {
			return Rest::err( 'empty_file', "Uploaded {$label} file is empty.", 400 );
		}
		if ( $size > (int) $max_bytes ) {
			return Rest::err( 'file_too_large', "Uploaded {$label} file exceeds the maximum allowed size.", 413 );
		}
		return [ 'tmp_name' => $tmp, 'size' => $size ];
	}

	private static function store_file( $tmp, $dest ) {
		if ( is_uploaded_file( $tmp ) ) {
			$ok = @move_uploaded_file( $tmp, $dest );
		} elseif ( self::$allow_local_tmp_files ) {
			$ok = @copy( $tmp, $dest );
		} else {
			$ok = false;
		}
		if ( $ok ) {
			@chmod( $dest, 0644 );
		}
		return (bool) $ok;
	}

	private static function write_release_meta( $release_dir, array $meta ) {
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $meta ) : json_encode( $meta );
		if ( is_string( $json ) ) {
			@file_put_contents( $release_dir . DIRECTORY_SEPARATOR . self::META_FILENAME, $json );
			@chmod( $release_dir . DIRECTORY_SEPARATOR . self::META_FILENAME, 0644 );
		}
	}

	private static function read_release_meta( $track_id ) {
		[ $basedir ] = self::uploads_base();
		if ( $basedir === '' ) {
			return [];
		}
		$path = rtrim( $basedir, DIRECTORY_SEPARATOR )
			. DIRECTORY_SEPARATOR . self::SUBDIR
			. DIRECTORY_SEPARATOR . (int) $track_id
			. DIRECTORY_SEPARATOR . self::META_FILENAME;
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return [];
		}
		$raw = @file_get_contents( $path );
		if ( ! is_string( $raw ) || $raw === '' ) {
			return [];
		}
		$dec = json_decode( $raw, true );
		return is_array( $dec ) ? $dec : [];
	}

	private static function cleanup_failed_ingest( $track_id, $release_dir ) {
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && $track_id > 0 ) {
			$wpdb->delete( Data::t( 'aq_tracks' ), [ 'id' => (int) $track_id ] );
		}
		if ( is_dir( $release_dir ) ) {
			foreach ( glob( $release_dir . DIRECTORY_SEPARATOR . '*' ) ?: [] as $f ) {
				if ( is_file( $f ) ) {
					@unlink( $f );
				}
			}
			@rmdir( $release_dir );
		}
	}

	private static function uploads_base() {
		$basedir = is_string( self::$uploads_dir ) && self::$uploads_dir !== '' ? self::$uploads_dir : '';
		$baseurl = is_string( self::$uploads_url ) && self::$uploads_url !== '' ? self::$uploads_url : '';
		if ( ( $basedir === '' || $baseurl === '' ) && function_exists( 'wp_upload_dir' ) ) {
			$u = wp_upload_dir();
			if ( is_array( $u ) && empty( $u['error'] ) ) {
				if ( $basedir === '' ) {
					$basedir = (string) ( $u['basedir'] ?? '' );
				}
				if ( $baseurl === '' ) {
					$baseurl = (string) ( $u['baseurl'] ?? '' );
				}
			}
		}
		return [ $basedir, $baseurl ];
	}

	private static function mkdir_p( $dir ) {
		if ( is_dir( $dir ) ) {
			return true;
		}
		if ( function_exists( 'wp_mkdir_p' ) ) {
			return (bool) wp_mkdir_p( $dir );
		}
		return @mkdir( $dir, 0755, true );
	}

	private static function current_uid() {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	private static function default_artist_name( $uid ) {
		if ( $uid > 0 && function_exists( 'get_userdata' ) ) {
			$u = get_userdata( (int) $uid );
			if ( is_object( $u ) && ! empty( $u->display_name ) ) {
				return self::clip_text( (string) $u->display_name, 160 );
			}
		}
		return '';
	}

	private static function param( $req, $key, $default = null ) {
		if ( is_object( $req ) && method_exists( $req, 'get_param' ) ) {
			$v = $req->get_param( $key );
			return null !== $v ? $v : $default;
		}
		return $default;
	}

	private static function unique_track_slug( $title ) {
		$base = self::slugify( $title, 'release' );
		$slug = $base;
		$n    = 2;
		while ( Data::col( 'SELECT 1 FROM ' . Data::t( 'aq_tracks' ) . ' WHERE slug = %s LIMIT 1', [ $slug ] ) ) {
			$slug = $base . '-' . $n;
			$n++;
		}
		return $slug;
	}

	private static function unique_notebook_slug( $title ) {
		$base = self::slugify( $title, 'release-nb' );
		$slug = $base;
		$n    = 2;
		while ( Data::col( 'SELECT 1 FROM ' . Data::t( 'aq_notebooks' ) . ' WHERE slug = %s LIMIT 1', [ $slug ] ) ) {
			$slug = $base . '-' . $n;
			$n++;
		}
		return $slug;
	}

	private static function slugify( $text, $fallback ) {
		if ( function_exists( 'sanitize_title' ) ) {
			$s = sanitize_title( (string) $text );
		} else {
			$s = strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $text ), '-' ) );
		}
		$s = substr( $s ?: $fallback, 0, 175 );
		return $s !== '' ? $s : $fallback;
	}

	private static function clip_text( $text, $max ) {
		$s = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $text ) : trim( strip_tags( (string) $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}

	private static function clip_textarea( $text, $max ) {
		$s = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( (string) $text ) : trim( strip_tags( (string) $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}

	private static function clean_http_url( $url, $max ) {
		$u = trim( (string) $url );
		if ( $u === '' ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $u ) ) {
			return '';
		}
		if ( function_exists( 'esc_url_raw' ) ) {
			$u = esc_url_raw( $u );
		}
		if ( ! preg_match( '#^https?://#i', $u ) ) {
			return '';
		}
		return substr( $u, 0, $max );
	}
}
