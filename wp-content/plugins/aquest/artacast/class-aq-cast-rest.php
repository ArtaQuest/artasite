<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AQ_Cast_REST {
	public const TELEMETRY_TRANSIENT = 'artacast_live_telemetry';
	public const STALE_AFTER_S       = 30;

	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	public static function register_routes(): void {
		register_rest_route( 'aquest/v1', '/cast/state', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ self::class, 'get_state' ],
		] );

		register_rest_route( 'aquest/v1', '/cast/telemetry', [
			'methods'             => 'POST',
			'permission_callback' => [ self::class, 'relay_authorized' ],
			'callback'            => [ self::class, 'ingest_telemetry' ],
			'args'                => [
				'active'     => [ 'required' => true, 'type' => 'boolean' ],
				'topic'      => [ 'required' => false, 'type' => 'string' ],
				'hostName'   => [ 'required' => false, 'type' => 'string' ],
				'guestName'  => [ 'required' => false, 'type' => 'string' ],
				'elapsedSec' => [ 'required' => false, 'type' => 'integer' ],
				'wpmCurrent' => [ 'required' => false, 'type' => 'number' ],
				'wpmStd'     => [ 'required' => false, 'type' => 'number' ],
			],
		] );

		register_rest_route( 'aquest/v1', '/cast/rooms/(?P<room_id>[A-Za-z0-9_-]+)/questions', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ self::class, 'room_questions' ],
		] );

		register_rest_route( 'aquest/v1', '/cast/apply', [
			'methods'             => 'POST',
			'permission_callback' => static function ( \WP_REST_Request $request ) {
				if ( ! is_user_logged_in() ) {
					return new \WP_Error( 'rest_forbidden', 'Authentication required.', [ 'status' => 401 ] );
				}
				return AQ_Auth_REST::verify_rest_nonce( $request );
			},
			'callback'            => [ self::class, 'submit_application' ],
			'args'                => [
				'topic'      => [ 'required' => true, 'type' => 'string' ],
				'bio'        => [ 'required' => true, 'type' => 'string' ],
				'roleFocus'  => [ 'required' => false, 'type' => 'string' ],
				'slotWindow' => [ 'required' => false, 'type' => 'string' ],
			],
		] );
	}

	public static function relay_authorized( \WP_REST_Request $request ) {
		$expected = class_exists( '\\AQ\\Secrets' )
			? (string) \AQ\Secrets::get( 'ARTACAST_RELAY_TOKEN' )
			: (string) ( getenv( 'ARTACAST_RELAY_TOKEN' ) ?: '' );
		if ( $expected === '' ) {
			return new \WP_Error( 'relay_unconfigured', 'Relay authentication not configured.', [ 'status' => 503 ] );
		}
		$auth = (string) $request->get_header( 'authorization' );
		if ( stripos( $auth, 'Bearer ' ) !== 0 ) {
			return new \WP_Error( 'unauthorized', 'Bearer token required.', [ 'status' => 401 ] );
		}
		$token = trim( substr( $auth, 7 ) );
		if ( $token === '' || ! hash_equals( $expected, $token ) ) {
			return new \WP_Error( 'forbidden', 'Invalid relay token.', [ 'status' => 403 ] );
		}
		return true;
	}

	public static function ingest_telemetry( \WP_REST_Request $request ): \WP_REST_Response {
		$now     = time();
		$active  = (bool) $request->get_param( 'active' );
		$topic   = mb_substr( sanitize_text_field( (string) ( $request->get_param( 'topic' ) ?: '' ) ), 0, 140, 'UTF-8' );
		$payload = [
			'active'     => $active,
			'topic'      => $topic ?: (string) get_option( 'artacast_next_topic', 'Scheduled Audio-Only Episode' ),
			'hostName'   => sanitize_text_field( (string) ( $request->get_param( 'hostName' ) ?: 'Host Voice' ) ),
			'guestName'  => sanitize_text_field( (string) ( $request->get_param( 'guestName' ) ?: 'Guest Voice' ) ),
			'elapsedSec' => min( 900, max( 0, (int) ( $request->get_param( 'elapsedSec' ) ?? 0 ) ) ),
			'wpmCurrent' => round( min( 300.0, max( 0.0, (float) ( $request->get_param( 'wpmCurrent' ) ?? 148 ) ) ), 1 ),
			'wpmStd'     => round( min( 120.0, max( 0.0, (float) ( $request->get_param( 'wpmStd' ) ?? 34.0 ) ) ), 1 ),
			'updatedAt'  => $now,
		];

		set_transient( self::TELEMETRY_TRANSIENT, $payload, self::STALE_AFTER_S * 4 );
		if ( $topic !== '' ) {
			update_option( 'artacast_next_topic', $topic, false );
		}

		return new \WP_REST_Response( [ 'ok' => true, 'updatedAt' => $now ], 200 );
	}

	public static function get_state(): \WP_REST_Response {
		$user_id     = get_current_user_id();
		$application = $user_id ? get_user_meta( $user_id, 'aq_cast_application', true ) : null;
		$now         = time();
		$raw_live    = get_transient( self::TELEMETRY_TRANSIENT );
		$is_fresh    = is_array( $raw_live ) && ! empty( $raw_live['updatedAt'] ) && ( $now - (int) $raw_live['updatedAt'] ) <= self::STALE_AFTER_S;

		$room_url  = self::live_room_url();
		$live_show = ( $is_fresh && ! empty( $raw_live['active'] ) ) ? [
			'active'     => true,
			'roomUrl'    => (string) ( $raw_live['roomUrl'] ?? $room_url ),
			'topic'      => (string) ( $raw_live['topic'] ?? 'Scheduled Audio-Only Episode' ),
			'hostName'   => (string) ( $raw_live['hostName'] ?? 'Host Voice' ),
			'guestName'  => (string) ( $raw_live['guestName'] ?? 'Guest Voice' ),
			'elapsedSec' => (int) ( $raw_live['elapsedSec'] ?? 0 ),
			'episodeSec' => 900,
			'wpmCurrent' => (float) ( $raw_live['wpmCurrent'] ?? 148 ),
			'wpmStd'     => (float) ( $raw_live['wpmStd'] ?? 34.0 ),
		] : [
			'active'     => false,
			'roomUrl'    => $room_url,
			'topic'      => (string) get_option( 'artacast_next_topic', 'Scheduled Audio-Only Episode' ),
			'hostName'   => 'Host Voice',
			'guestName'  => 'Guest Voice',
			'elapsedSec' => 0,
			'episodeSec' => 900,
			'wpmCurrent' => 148.0,
			'wpmStd'     => 34.0,
		];

		if ( is_array( $application ) ) {
			$starts_at     = (int) ( $application['slotStartTs'] ?? 0 );
			$ends_at       = (int) ( $application['slotEndTs'] ?? 0 );
			$can_enter     = ( $starts_at > 0 && $ends_at > 0 ) && ( $now >= ( $starts_at - 900 ) ) && ( $now <= $ends_at );
			$application['roomOpen']  = $can_enter;
			$application['opensText'] = $can_enter ? 'Enter live room' : 'Opens 15 min before';
		}

		return new \WP_REST_Response( [
			'liveShow'    => $live_show,
			'application' => is_array( $application ) ? $application : null,
		], 200 );
	}

	/** Ranked audience questions for one room. room_id is the episode live_key. */
	public static function room_questions( \WP_REST_Request $request ): \WP_REST_Response {
		$room = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $request->get_param( 'room_id' ) );
		$out  = [];
		if ( $room !== '' && class_exists( '\\AQ\\Data' ) && class_exists( '\\AQ\\Cast' ) ) {
			$row = \AQ\Data::one(
				'SELECT id FROM ' . \AQ\Data::t( 'aq_cast_requests' ) . " WHERE live_key = %s AND status <> 'cancelled' LIMIT 1",
				[ $room ]
			);
			if ( is_array( $row ) ) {
				$qs = \AQ\Data::all(
					'SELECT id, user_id, name, body, votes FROM ' . \AQ\Data::t( 'aq_cast_questions' ) . " WHERE request_id = %d AND state <> 'hidden' ORDER BY votes DESC, id ASC LIMIT 50",
					[ (int) $row['id'] ]
				);
				foreach ( (array) $qs as $q ) {
					$card   = \AQ\Cast::card( (int) $q['user_id'] );
					$handle = is_array( $card ) ? (string) ( $card['slug'] ?? '' ) : '';
					$votes  = (int) $q['votes'];
					$out[]  = [
						'id'            => (int) $q['id'],
						'votes'         => $votes,
						'votes_count'   => $votes,
						'author_handle' => $handle,
						'author_name'   => (string) $q['name'],
						'asker_name'    => (string) $q['name'],
						'question_text' => (string) $q['body'],
					];
				}
			}
		}
		$res = new \WP_REST_Response( $out, 200 );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	private static function live_room_url(): string {
		$fallback = home_url( '/artacast/live/' );
		if ( ! class_exists( '\\AQ\\Data' ) ) {
			return $fallback;
		}
		$row = \AQ\Data::one(
			'SELECT live_key FROM ' . \AQ\Data::t( 'aq_cast_requests' ) . " WHERE live_key <> '' AND status <> 'cancelled' ORDER BY id DESC LIMIT 1"
		);
		if ( ! is_array( $row ) ) {
			return $fallback;
		}
		$key = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $row['live_key'] ?? '' ) );
		return $key !== '' ? home_url( '/artacast/live/' . $key . '/' ) : $fallback;
	}

	public static function submit_application( \WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		$user    = wp_get_current_user();

		$topic       = mb_substr( trim( sanitize_text_field( (string) $request->get_param( 'topic' ) ) ), 0, 120, 'UTF-8' );
		$bio         = mb_substr( trim( sanitize_textarea_field( (string) $request->get_param( 'bio' ) ) ), 0, 600, 'UTF-8' );
		$role_focus  = sanitize_text_field( (string) ( $request->get_param( 'roleFocus' ) ?: 'Research & Projects' ) );
		$slot_window = sanitize_text_field( (string) ( $request->get_param( 'slotWindow' ) ?: 'Next open 50-minute block (15-min live episode)' ) );

		if ( $topic === '' || $bio === '' ) {
			return new \WP_Error( 'missing_fields', 'Add a topic and short bio before submitting.', [ 'status' => 400 ] );
		}

		$now      = time();
		$start_ts = $now + ( 3 * HOUR_IN_SECONDS );
		$end_ts   = $start_ts + ( 50 * MINUTE_IN_SECONDS );

		$record = [
			'status'      => 'scheduled',
			'guestName'   => (string) $user->display_name,
			'handle'      => (string) get_user_meta( $user_id, 'aq_handle', true ),
			'roleFocus'   => $role_focus,
			'topic'       => $topic,
			'bio'         => $bio,
			'slotWindow'  => $slot_window,
			'slotStartTs' => $start_ts,
			'slotEndTs'   => $end_ts,
			'roomOpen'    => false,
			'opensText'   => 'Opens 15 min before',
			'updatedAt'   => gmdate( 'c', $now ),
		];

		update_user_meta( $user_id, 'aq_cast_application', $record );

		return new \WP_REST_Response( [ 'ok' => true, 'application' => $record ], 200 );
	}
}

