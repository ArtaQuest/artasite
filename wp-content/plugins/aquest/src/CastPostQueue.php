<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Idempotent CPU-only post-production job queue for ArtaCast (v2).
 * Replaces the legacy Kaggle GPU pipeline with an Azure relay VM worker
 * powered by Google AI Studio (Gemini) + CPU ffmpeg + YouTube Data API v3.
 */
final class CastPostQueue {

	const TABLE        = 'aq_cast_post_jobs';
	const MAX_ATTEMPTS = 5;

	/** Attempts are 1..MAX_ATTEMPTS. A caller cannot push the counter past the cap. */
	public static function clamp_attempts( $attempts ) {
		$n = (int) $attempts;
		if ( $n < 1 ) { return 1; }
		if ( $n > self::MAX_ATTEMPTS ) { return self::MAX_ATTEMPTS; }
		return $n;
	}
	const LEASE_S      = 1800; // 30 min lease, extended via /heartbeat every 5 min
	const SCHEMA_OPT   = 'aq_cast_post_jobs_v1';

	public static function boot() {
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	/** Idempotent table creation. */
	public static function ensure_table() {
		if ( get_option( self::SCHEMA_OPT ) ) {
			return;
		}
		global $wpdb;
		$t       = Data::t( self::TABLE );
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE IF NOT EXISTS {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			request_id BIGINT UNSIGNED NOT NULL,
			meet_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(16) NOT NULL DEFAULT 'queued',
			attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			lease_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
			claim_token VARCHAR(64) NOT NULL DEFAULT '',
			payload_json LONGTEXT NOT NULL,
			result_json LONGTEXT NULL,
			yt_video_id VARCHAR(32) NOT NULL DEFAULT '',
			yt_final_url VARCHAR(255) NOT NULL DEFAULT '',
			last_error TEXT NULL,
			created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			UNIQUE KEY uq_request_id (request_id),
			KEY idx_status_next (status, next_attempt_at)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( self::SCHEMA_OPT, 1, false );
	}

	/** Authenticate the artacast-relay VM via Bearer token from vault/env. */
	private static function relay_authorized( $req ) {
		$expected = class_exists( '\\AQ\\Secrets' )
			? (string) Secrets::get( 'ARTACAST_RELAY_TOKEN' )
			: (string) getenv( 'ARTACAST_RELAY_TOKEN' );
		if ( $expected === '' ) {
			return false;
		}
		$auth = (string) $req->get_header( 'authorization' );
		if ( stripos( $auth, 'Bearer ' ) !== 0 ) {
			return false;
		}
		$token = trim( substr( $auth, 7 ) );
		return $token !== '' && hash_equals( $expected, $token );
	}

	public static function register_routes() {
		$ns = 'aquest/v1';
		register_rest_route( $ns, '/cast/post/enqueue', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_enqueue' ],
			'permission_callback' => fn( $req ) => self::relay_authorized( $req ) || current_user_can( 'manage_options' ),
		] );
		register_rest_route( $ns, '/cast/post/claim', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_claim' ],
			'permission_callback' => fn( $req ) => self::relay_authorized( $req ),
		] );
		register_rest_route( $ns, '/cast/post/heartbeat', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_heartbeat' ],
			'permission_callback' => fn( $req ) => self::relay_authorized( $req ),
		] );
		register_rest_route( $ns, '/cast/post/checkpoint', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_checkpoint' ],
			'permission_callback' => fn( $req ) => self::relay_authorized( $req ),
		] );
		register_rest_route( $ns, '/cast/post/complete', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_complete' ],
			'permission_callback' => fn( $req ) => self::relay_authorized( $req ),
		] );
		register_rest_route( $ns, '/cast/post/fail', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'rest_fail' ],
			'permission_callback' => fn( $req ) => self::relay_authorized( $req ),
		] );
	}

	/**
	 * Idempotently enqueue a post-production job for a finished episode.
	 * Refreshes payload_json/meet_id if still queued/retry; never overwrites running/done.
	 */
	public static function enqueue( $request_id, $meet_id = 0, array $meta = [] ) {
		self::ensure_table();
		global $wpdb;
		$request_id = (int) $request_id;
		$meet_id    = (int) $meet_id;
		if ( $request_id <= 0 ) {
			return new \WP_Error( 'bad_request_id', 'Invalid request_id', [ 'status' => 400 ] );
		}

		$t        = Data::t( self::TABLE );
		$now      = Data::now();
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE request_id = %d", $request_id ), ARRAY_A );

		// Strictly whitelist public metadata only (never DOB, email, or private fields).
		$safe_meta = [
			'request_id'      => $request_id,
			'meet_id'         => $meet_id,
			'guest_name'      => sanitize_text_field( (string) ( $meta['guest_name'] ?? '' ) ),
			'university'      => sanitize_text_field( (string) ( $meta['university'] ?? '' ) ),
			'department'      => sanitize_text_field( (string) ( $meta['department'] ?? '' ) ),
			'honor'           => sanitize_text_field( (string) ( $meta['honor'] ?? '' ) ),
			'topic'           => mb_substr( sanitize_text_field( (string) ( $meta['topic'] ?? '' ) ), 0, 120, 'UTF-8' ),
			'recording_file'  => basename( (string) ( $meta['recording_file'] ?? "ep-{$request_id}.mp4" ) ),
			'transcript_file' => basename( (string) ( $meta['transcript_file'] ?? "ep-{$request_id}.jsonl" ) ),
		];
		$raw = esc_url_raw( (string) ( $meta['raw_url'] ?? '' ) );
		if ( str_starts_with( $raw, 'https://' ) && ! preg_match( '/[?&](key|token|sig)=/i', $raw ) ) {
			$safe_meta['raw_url'] = $raw;
		}
		$payload = wp_json_encode( $safe_meta );

		if ( $existing ) {
			if ( $existing['status'] === 'dead' ) {
				$wpdb->update(
					$t,
					[
						'meet_id'         => $meet_id ?: (int) $existing['meet_id'],
						'status'          => 'queued',
						'attempts'        => 0,
						'next_attempt_at' => $now,
						'lease_until'     => 0,
						'claim_token'     => '',
						'payload_json'    => $payload,
						'last_error'      => '',
						'updated_at'      => $now,
					],
					[ 'id' => (int) $existing['id'] ]
				);
				return [ 'ok' => true, 'job_id' => (int) $existing['id'], 'status' => 'queued', 'deduped' => false ];
			}
			if ( in_array( $existing['status'], [ 'queued', 'retry' ], true ) ) {
				$wpdb->update(
					$t,
					[
						'meet_id'      => $meet_id ?: (int) $existing['meet_id'],
						'payload_json' => $payload,
						'updated_at'   => $now,
					],
					[ 'id' => (int) $existing['id'] ]
				);
			}
			return [ 'ok' => true, 'job_id' => (int) $existing['id'], 'status' => $existing['status'], 'deduped' => true ];
		}

		$wpdb->insert( $t, [
			'request_id'      => $request_id,
			'meet_id'         => $meet_id,
			'status'          => 'queued',
			'attempts'        => 0,
			'next_attempt_at' => $now,
			'lease_until'     => 0,
			'claim_token'     => '',
			'payload_json'    => $payload,
			'created_at'      => $now,
			'updated_at'      => $now,
		] );

		self::sync_request_state( $request_id, 'running', 'Queued for AI Studio + CPU post-production' );

		return [ 'ok' => true, 'job_id' => (int) $wpdb->insert_id, 'status' => 'queued', 'deduped' => false ];
	}

	public static function rest_enqueue( $req ) {
		$body = $req->get_json_params() ?: [];
		$res  = self::enqueue( (int) ( $body['request_id'] ?? 0 ), (int) ( $body['meet_id'] ?? 0 ), $body );
		return is_wp_error( $res ) ? $res : new \WP_REST_Response( $res, 200 );
	}

	/** Atomically claim one ready job (or reclaim an expired lease) and increment attempts. */
	public static function rest_claim( $req ) {
		self::ensure_table();
		global $wpdb;
		$t     = Data::t( self::TABLE );
		$now   = Data::now();
		$token = bin2hex( random_bytes( 24 ) );
		$lease = $now + self::LEASE_S;

		$cand = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$t}
				 WHERE attempts < %d
				   AND ((status IN ('queued', 'retry') AND next_attempt_at <= %d)
				     OR (status = 'running' AND lease_until > 0 AND lease_until < %d))
				 ORDER BY id ASC
				 LIMIT 1",
				self::MAX_ATTEMPTS,
				$now,
				$now
			),
			ARRAY_A
		);
		if ( ! $cand ) {
			return new \WP_REST_Response( [ 'ok' => true, 'job' => null ], 200 );
		}

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET status = 'running',
				     attempts = attempts + 1,
				     claim_token = %s,
				     lease_until = %d,
				     updated_at = %d
				 WHERE id = %d
				   AND attempts < %d
				   AND ((status IN ('queued', 'retry') AND next_attempt_at <= %d)
				     OR (status = 'running' AND lease_until < %d))",
				$token,
				$lease,
				$now,
				(int) $cand['id'],
				self::MAX_ATTEMPTS,
				$now,
				$now
			)
		);
		if ( ! $updated ) {
			return new \WP_REST_Response( [ 'ok' => true, 'job' => null ], 200 );
		}

		$job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $cand['id'] ), ARRAY_A );
		return new \WP_REST_Response( [
			'ok'  => true,
			'job' => [
				'id'           => (int) $job['id'],
				'request_id'   => (int) $job['request_id'],
				'meet_id'      => (int) $job['meet_id'],
				'attempts'     => (int) $job['attempts'],
				'claim_token'  => $job['claim_token'],
				'yt_video_id'  => (string) $job['yt_video_id'],
				'yt_final_url' => (string) $job['yt_final_url'],
				'payload'      => json_decode( (string) $job['payload_json'], true ) ?: [],
			],
		], 200 );
	}

	/** Extend lease_until for an active claim_token during long ffmpeg/upload steps. */
	public static function rest_heartbeat( $req ) {
		self::ensure_table();
		global $wpdb;
		$body  = $req->get_json_params() ?: [];
		$id    = (int) ( $body['job_id'] ?? 0 );
		$token = sanitize_text_field( (string) ( $body['claim_token'] ?? '' ) );
		$t     = Data::t( self::TABLE );
		$now   = Data::now();

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET lease_until = %d, updated_at = %d
				 WHERE id = %d AND status = 'running' AND claim_token = %s",
				$now + self::LEASE_S,
				$now,
				$id,
				$token
			)
		);
		if ( ! $updated ) {
			return new \WP_Error( 'lease_lost', 'Claim token invalid or job no longer running', [ 'status' => 409 ] );
		}
		return new \WP_REST_Response( [ 'ok' => true, 'lease_until' => $now + self::LEASE_S ], 200 );
	}

	/** Checkpoint yt_video_id immediately after upload so a reclaimed lease never double-uploads. */
	public static function rest_checkpoint( $req ) {
		self::ensure_table();
		global $wpdb;
		$body     = $req->get_json_params() ?: [];
		$id       = (int) ( $body['job_id'] ?? 0 );
		$token    = sanitize_text_field( (string) ( $body['claim_token'] ?? '' ) );
		$video_id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $body['yt_video_id'] ?? '' ) );
		$url      = esc_url_raw( (string) ( $body['yt_final_url'] ?? ( $video_id ? 'https://youtu.be/' . $video_id : '' ) ) );
		$t        = Data::t( self::TABLE );
		$now      = Data::now();

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t}
				 SET yt_video_id = %s, yt_final_url = %s, lease_until = %d, updated_at = %d
				 WHERE id = %d AND status = 'running' AND claim_token = %s",
				$video_id,
				$url,
				$now + self::LEASE_S,
				$now,
				$id,
				$token
			)
		);
		if ( ! $updated ) {
			return new \WP_Error( 'lease_lost', 'Claim token invalid or job no longer running', [ 'status' => 409 ] );
		}
		return new \WP_REST_Response( [ 'ok' => true, 'yt_video_id' => $video_id, 'yt_final_url' => $url ], 200 );
	}

	/** Mark a claimed job complete and persist the unlisted YouTube master + metadata + pace telemetry. */
	public static function rest_complete( $req ) {
		self::ensure_table();
		global $wpdb;
		$body  = $req->get_json_params() ?: [];
		$id    = (int) ( $body['job_id'] ?? 0 );
		$token = sanitize_text_field( (string) ( $body['claim_token'] ?? '' ) );
		$t     = Data::t( self::TABLE );
		$job   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );

		if ( ! $job ) {
			return new \WP_Error( 'not_found', 'Job not found', [ 'status' => 404 ] );
		}
		if ( $job['status'] === 'done' ) {
			return new \WP_REST_Response( [ 'ok' => true, 'status' => 'done', 'idempotent' => true ], 200 );
		}
		if ( $job['claim_token'] === '' || ! hash_equals( $job['claim_token'], $token ) ) {
			return new \WP_Error( 'bad_token', 'Invalid or expired claim token', [ 'status' => 409 ] );
		}

		$now      = Data::now();
		$video_id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $body['yt_video_id'] ?? $job['yt_video_id'] ) );
		$url      = esc_url_raw( (string) ( $body['yt_final_url'] ?? ( $video_id ? 'https://youtu.be/' . $video_id : $job['yt_final_url'] ) ) );
		$result   = wp_json_encode( [
			'title'       => sanitize_text_field( (string) ( $body['title'] ?? '' ) ),
			'description' => sanitize_textarea_field( (string) ( $body['description'] ?? '' ) ),
			'chapters'    => is_array( $body['chapters'] ?? null ) ? $body['chapters'] : [],
			'vtt_bytes'   => (int) ( $body['vtt_bytes'] ?? 0 ),
			'wpm_summary' => is_array( $body['wpm_summary'] ?? null ) ? $body['wpm_summary'] : null,
			'privacy'     => 'unlisted',
		] );

		$wpdb->update(
			$t,
			[
				'status'       => 'done',
				'claim_token'  => '',
				'lease_until'  => 0,
				'yt_video_id'  => $video_id,
				'yt_final_url' => $url,
				'result_json'  => $result,
				'last_error'   => '',
				'updated_at'   => $now,
			],
			[ 'id' => $id ]
		);

		self::sync_request_state( (int) $job['request_id'], 'done', 'Mastered (CPU + AI Studio) and uploaded unlisted to YouTube', $url );

		return new \WP_REST_Response( [ 'ok' => true, 'status' => 'done', 'yt_final_url' => $url ], 200 );
	}

	/** Record a failure and schedule exponential backoff retry (or mark dead). */
	public static function rest_fail( $req ) {
		self::ensure_table();
		global $wpdb;
		$body  = $req->get_json_params() ?: [];
		$id    = (int) ( $body['job_id'] ?? 0 );
		$token = sanitize_text_field( (string) ( $body['claim_token'] ?? '' ) );
		$err   = mb_substr( sanitize_text_field( (string) ( $body['error'] ?? 'Unknown worker error' ) ), 0, 500, 'UTF-8' );
		$t     = Data::t( self::TABLE );
		$job   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );

		if ( ! $job ) {
			return new \WP_Error( 'not_found', 'Job not found', [ 'status' => 404 ] );
		}
		if ( $job['status'] === 'done' ) {
			return new \WP_REST_Response( [ 'ok' => true, 'status' => 'done' ], 200 );
		}
		if ( $job['claim_token'] === '' || ! hash_equals( $job['claim_token'], $token ) ) {
			return new \WP_Error( 'bad_token', 'Invalid or expired claim token', [ 'status' => 409 ] );
		}

		$now      = Data::now();
		$attempts = (int) $job['attempts'];
		if ( isset( $body['attempts'] ) ) {
			$attempts = max( $attempts, (int) $body['attempts'] );
		}
		$attempts = self::clamp_attempts( $attempts );
		$dead     = $attempts >= self::MAX_ATTEMPTS;
		$backoff  = min( 3600, 60 * ( 1 << ( $attempts - 1 ) ) ); // 1m, 2m, 4m, 8m...
		$status   = $dead ? 'dead' : 'retry';

		$wpdb->update(
			$t,
			[
				'status'          => $status,
				'next_attempt_at' => $dead ? 0 : ( $now + $backoff ),
				'lease_until'     => 0,
				'claim_token'     => '',
				'last_error'      => $err,
				'updated_at'      => $now,
			],
			[ 'id' => $id ]
		);

		self::sync_request_state(
			(int) $job['request_id'],
			$dead ? 'failed' : 'running',
			$dead ? "Post-production failed after {$attempts} attempts: {$err}" : "Retrying post-production (attempt {$attempts}/" . self::MAX_ATTEMPTS . ')'
		);

		return new \WP_REST_Response( [ 'ok' => true, 'status' => $status, 'attempts' => $attempts ], 200 );
	}

	/** Keep aq_cast_requests pipeline columns in sync for the existing UI.
	 *  The live table stores the YouTube video id in yt_final (32 chars), not a URL column. */
	private static function sync_request_state( $request_id, $pipe_state, $note, $final_url = '' ) {
		$note = mb_substr( (string) $note, 0, 250 );
		$upd  = [
			'pipe_state'  => substr( (string) $pipe_state, 0, 12 ),
			'pipe_note'   => $note,
			'pipe_kernel' => 'cpu-relay',
			'updated'     => Data::now(),
		];
		$vid = '';
		if ( preg_match( '/(?:youtu\.be\/|v=|\/live\/)([A-Za-z0-9_-]{6,})/', (string) $final_url, $m ) ) {
			$vid = $m[1];
		}
		if ( $vid !== '' ) {
			$upd['yt_final']       = substr( $vid, 0, 32 );
			$upd['yt_final_state'] = 'uploaded';
			$upd['yt_final_note']  = mb_substr( (string) $final_url, 0, 250 );
		}
		Data::update( 'aq_cast_requests', $upd, [ 'id' => (int) $request_id ] );
	}
}

