<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ArtaCast Live — every booked interview is also a YouTube live broadcast on @artafather.
 *
 * WHAT HAPPENS, IN ORDER.
 *
 *   1. A guest books a slot (Cast::schedule). The meeting is written first; THEN this class creates
 *      a liveBroadcast scheduled for the same instant (title and description from the application,
 *      the audience-room link in the description), a liveStream to carry it, and binds the two.
 *      The ids are kept on the guest's row (aq_cast_requests.yt_*). Any failure leaves the booking
 *      standing and the row marked 'failed' with the reason; the five-minute tick retries, and the
 *      host sees the state on the show page and in the meeting room.
 *   2. A meeting moved or called off moves or deletes the broadcast on the next tick.
 *   3. In the meeting room the host presses "Go live". The browser composes the call (host + guest
 *      on the ArtaCast frame) on a canvas and streams it to the live RELAY over a WebSocket; the
 *      relay (tools/artacast-live-relay — Node + ffmpeg, run anywhere with a public wss:// address)
 *      re-encodes it to H.264/AAC and pushes RTMPS to YouTube. While the host's page polls, this
 *      class watches the stream turn 'active' and transitions the broadcast to 'live'. "End live"
 *      transitions it to 'complete'.
 *
 * WHY A RELAY, AND WHY THE BROWSER COMPOSES. YouTube ingests RTMP(S), HLS and DASH only (no WebRTC
 * or WHIP as of 2026), a browser cannot speak RTMP, and WordPress.com cannot run a long ffmpeg
 * process. The call is peer-to-peer WebRTC, so no server sees the guests' video unless a
 * participant's browser hands it over — the host's browser already composites the call for the
 * recorder, so it composites it for the stream too and sends ONE finished picture. The relay sees
 * exactly what YouTube is about to publish, nothing more.
 *
 * SECRETS. The channel is authorised by OAuth2 (scope youtube) through the admin page
 * wp-admin → AQ Security → ArtaCast Live → Connect YouTube. The refresh token goes into the Vault
 * (YOUTUBE_LIVE_REFRESH_TOKEN) and never the database, which is public; access tokens are minted
 * per request and held only in memory. The stream key never reaches a browser: the browser sends
 * a ticket sealed with CAST_LIVE_RELAY_SECRET (AES-256-GCM) naming only the request id and expiry,
 * and the relay fetches the RTMPS ingest URL server-to-server from WordPress using its relay secret.
 */
final class CastLive {

	const CHANNEL_HANDLE = '@artafather';
	const CHANNEL_URL    = 'https://www.youtube.com/@artafather';
	/** Public facts about the connected channel (id, title, handle, when) — never a credential. */
	const CHANNEL_OPTION = 'aq_artacast_yt_channel';
	const PRIVACY_OPTION = 'aq_artacast_yt_privacy';
	const PRIVACIES      = [ 'public', 'unlisted', 'private' ];
	const SCOPE          = 'https://www.googleapis.com/auth/youtube';
	const API            = 'https://www.googleapis.com/youtube/v3/';
	const UPLOAD_API     = 'https://www.googleapis.com/upload/youtube/v3/';
	const TOKEN_URL      = 'https://oauth2.googleapis.com/token';
	const AUTH_URL       = 'https://accounts.google.com/o/oauth2/v2/auth';
	const REVOKE_URL     = 'https://oauth2.googleapis.com/revoke';
	/** Creation is retried this many times by the tick before the host is told it is stuck. */
	const TRIES = 5;
	/** The host may press Go live from 30 minutes before the slot until 3 hours after it began. */
	const EARLY_S = 1800;
	const LATE_S  = 10800;
	/** Once 30 minutes past the booked end with 0 active streams on the relay, complete an unended broadcast. */
	const IDLE_END_S = 1800;
	/** Resumable YouTube video upload chunk size: 8 MB (an exact multiple of YouTube's 256 KB quantum). */
	const FINAL_CHUNK = 8388608;
	/** A relay ticket is good for one evening. */
	const TICKET_TTL_S = 6 * 3600;

	/** Test seam: callable( $method, $url, $args ) → [ code, body-string ]. Null in production. */
	public static $http = null;
	/** Memoised access token for this request only (never persisted — the DB is public). */
	private static $token = null;

	// ── Credentials ─────────────────────────────────────────────────────────

	public static function client_id()     { return trim( (string) Secrets::get( 'YOUTUBE_LIVE_CLIENT_ID' ) ); }
	public static function client_secret() { return trim( (string) Secrets::get( 'YOUTUBE_LIVE_CLIENT_SECRET' ) ); }
	public static function refresh_token() { return trim( (string) Secrets::get( 'YOUTUBE_LIVE_REFRESH_TOKEN' ) ); }
	public static function relay_url()     { return trim( (string) Secrets::get( 'CAST_LIVE_RELAY_URL' ) ); }
	public static function relay_secret()  { return (string) Secrets::get( 'CAST_LIVE_RELAY_SECRET' ); }

	public static function configured() { return '' !== self::client_id() && '' !== self::client_secret(); }
	public static function connected()  { return self::configured() && '' !== self::refresh_token(); }
	public static function relay_ready() { return '' !== self::relay_url() && strlen( self::relay_secret() ) >= 32; }

	public static function redirect_uri() { return admin_url( 'admin-post.php?action=aq_cast_yt_oauth' ); }

	public static function privacy() {
		$p = (string) get_option( self::PRIVACY_OPTION, 'unlisted' );
		return in_array( $p, self::PRIVACIES, true ) ? $p : 'unlisted';
	}

	/** Effective privacy for one request row (per-episode override if set, else the channel default). */
	public static function row_privacy( $r ) {
		$p = (string) ( $r['yt_privacy'] ?? '' );
		return in_array( $p, self::PRIVACIES, true ) ? $p : self::privacy();
	}

	public static function clean_transcript( $s ) {
		$s = str_replace( [ "\r\n", "\r" ], "\n", wp_strip_all_tags( (string) $s ) );
		$s = preg_replace( "/\n{3,}/u", "\n\n", $s );
		return mb_substr( trim( (string) $s ), 0, 200000 );
	}

	/** What the show page may say about the channel. */
	public static function channel_public() {
		$c = get_option( self::CHANNEL_OPTION, [] );
		$c = is_array( $c ) ? $c : [];
		return [
			'url'       => self::CHANNEL_URL,
			'handle'    => self::CHANNEL_HANDLE,
			'connected' => self::connected(),
			'title'     => (string) ( $c['title'] ?? '' ),
		];
	}

	// ── HTTP ────────────────────────────────────────────────────────────────

	/** [ code, decoded-json-or-null, raw, lowercase-headers ] — never throws. */
	public static function http_full( $method, $url, $args = [] ) {
		$hdrs = [];
		if ( is_callable( self::$http ) ) {
			$ans  = call_user_func( self::$http, $method, $url, $args );
			$code = (int) ( $ans[0] ?? 0 );
			$raw  = (string) ( $ans[1] ?? '' );
			if ( isset( $ans[2] ) && is_array( $ans[2] ) ) {
				foreach ( $ans[2] as $hk => $hv ) { $hdrs[ strtolower( (string) $hk ) ] = is_array( $hv ) ? (string) reset( $hv ) : (string) $hv; }
			}
		} else {
			$res = wp_remote_request( $url, $args + [ 'method' => $method, 'timeout' => 45 ] );
			if ( is_wp_error( $res ) ) { return [ 0, null, $res->get_error_message(), [] ]; }
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = (string) wp_remote_retrieve_body( $res );
			$rh   = wp_remote_retrieve_headers( $res );
			if ( is_array( $rh ) || $rh instanceof \Traversable ) {
				foreach ( $rh as $hk => $hv ) { $hdrs[ strtolower( (string) $hk ) ] = is_array( $hv ) ? (string) reset( $hv ) : (string) $hv; }
			}
		}
		$json = json_decode( (string) $raw, true );
		return [ (int) $code, is_array( $json ) ? $json : null, (string) $raw, $hdrs ];
	}

	/** [ code, decoded-json-or-null, raw ] — never throws. */
	public static function http( $method, $url, $args = [] ) {
		[ $code, $json, $raw ] = self::http_full( $method, $url, $args );
		return [ $code, $json, $raw ];
	}

	/** A short access token from the refresh token. '' when not connected or Google refuses. */
	public static function access_token() {
		if ( null !== self::$token ) { return self::$token; }
		self::$token = '';
		if ( ! self::connected() ) { return ''; }
		[ $code, $j ] = self::http( 'POST', self::TOKEN_URL, [ 'body' => [
			'client_id'     => self::client_id(),
			'client_secret' => self::client_secret(),
			'refresh_token' => self::refresh_token(),
			'grant_type'    => 'refresh_token',
		] ] );
		if ( 200 === $code && ! empty( $j['access_token'] ) ) { self::$token = (string) $j['access_token']; }
		elseif ( 'invalid_grant' === (string) ( $j['error'] ?? '' ) ) {
			// Revoked at Google, or the consent screen is still in Testing (refresh tokens then expire
			// after 7 days). Remember it so the admin page says so instead of a generic failure.
			$c = get_option( self::CHANNEL_OPTION, [] );
			$c = is_array( $c ) ? $c : [];
			$c['revoked_at'] = time();
			update_option( self::CHANNEL_OPTION, $c, false );
		}
		return self::$token;
	}

	/** Forget the memoised token (tests, and after a reconnect). */
	public static function reset_token() { self::$token = null; }

	/** One YouTube Data API call: [ code, json ]. */
	public static function api( $method, $path, $query = [], $body = null ) {
		$tok = self::access_token();
		if ( '' === $tok ) { return [ 401, [ 'error' => [ 'message' => 'YouTube is not connected' ] ] ]; }
		$url  = self::API . ltrim( $path, '/' ) . ( $query ? '?' . http_build_query( $query ) : '' );
		$args = [ 'headers' => [ 'Authorization' => 'Bearer ' . $tok, 'Accept' => 'application/json' ] ];
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode( $body );
		}
		[ $code, $j ] = self::http( $method, $url, $args );
		return [ $code, $j ];
	}

	/** The reason YouTube gave, in a line a host can act on. */
	public static function api_error( $code, $j ) {
		$reason = (string) ( $j['error']['errors'][0]['reason'] ?? '' );
		$msg    = (string) ( $j['error']['message'] ?? '' );
		$hint = [
			'liveStreamingNotEnabled' => 'live streaming is not enabled on the channel (YouTube Studio → Go live, then wait 24 hours)',
			'insufficientLivePermissions' => 'the connected account cannot stream on this channel',
			'quotaExceeded' => 'the YouTube API quota for today is used up',
			'invalidScheduledStartTime' => 'YouTube refused the start time (it must be in the future)',
			'userRequestsExceedRateLimit' => 'YouTube asked us to slow down',
		][ $reason ] ?? '';
		$out = '' !== $hint ? $hint : ( '' !== $msg ? $msg : ( $code ? 'HTTP ' . $code : 'no answer' ) );
		return mb_substr( wp_strip_all_tags( $out ), 0, 200 );
	}

	// ── What the broadcast says (pure — exercised by tools/test-cast-live.php) ─

	/** YouTube refuses titles and descriptions with angle brackets, and a title over 100 characters. */
	public static function yt_text( $s, $max ) {
		$s = str_replace( [ '<', '>' ], [ '‹', '›' ], wp_strip_all_tags( (string) $s ) );
		$s = trim( preg_replace( "/[ \t]+/u", ' ', $s ) );
		return mb_substr( $s, 0, (int) $max );
	}

	public static function audience_url( $r ) {
		return home_url( '/artacast/live/' . rawurlencode( (string) ( $r['live_key'] ?? '' ) ) . '/' );
	}

	public static function title_for( $r ) {
		$name  = trim( (string) ( $r['a_name'] ?? '' ) ) ?: 'Guest';
		$topic = trim( (string) ( $r['g_topic'] ?? '' ) );
		$t = 'ArtaCast · ' . $name . ( '' !== $topic ? ' — ' . $topic : '' );
		return self::yt_text( $t, 100 );
	}

	public static function description_for( $r ) {
		$name  = trim( (string) ( $r['a_name'] ?? '' ) ) ?: 'our guest';
		$honor = Cast::HONORS[ (string) ( $r['g_honor'] ?? '' ) ] ?? '';
		$who   = implode( ', ', array_filter( [
			trim( (string) ( $r['g_department'] ?? '' ) ),
			'' !== $honor ? $honor . ' student' : '',
			trim( (string) ( $r['g_university'] ?? '' ) ),
		] ) );
		$lines = [
			'ArtaCast — conversations with successful people in academia.',
			'',
			'Live with ' . $name . ( '' !== $who ? ' (' . $who . ')' : '' ) . '.',
		];
		$topic = trim( (string) ( $r['g_topic'] ?? '' ) );
		if ( '' !== $topic ) { $lines[] = 'Topic: ' . $topic; }
		$lines[] = '';
		$lines[] = 'Ask the guest a question and vote for the ones you want asked — the most popular questions go to the host:';
		$lines[] = self::audience_url( $r );
		$tail = [ '', 'Apply to be a guest: ' . home_url( '/artacast/' ), 'Channel: ' . self::CHANNEL_URL ];
		// The bio is the only open-ended part, so IT is what gets clipped — never the links after it.
		$room = 4900 - mb_strlen( self::yt_text( implode( "\n", array_merge( $lines, $tail ) ), 9999 ) ) - mb_strlen( "\n\nAbout " . $name . ":\n" ) - 1;
		$bio  = self::yt_text( (string) ( $r['story'] ?? '' ), max( 0, $room ) );
		if ( '' !== $bio ) { $lines[] = ''; $lines[] = 'About ' . $name . ':'; $lines[] = $bio; }
		return self::yt_text( implode( "\n", array_merge( $lines, $tail ) ), 4900 );
	}

	public static function iso( $ts ) { return gmdate( 'Y-m-d\TH:i:s\Z', (int) $ts ); }

	/** liveBroadcasts.insert body. Monitor stream off, so the broadcast can go ready → live directly
	 *  when the host presses Go live; auto-start/stop off, so the HOST decides both moments. */
	public static function broadcast_body( $r, $start_ts, $privacy = 'unlisted' ) {
		return [
			'snippet' => [
				'title'              => self::title_for( $r ),
				'description'        => self::description_for( $r ),
				'scheduledStartTime' => self::iso( $start_ts ),
			],
			'status' => [
				'privacyStatus'           => in_array( $privacy, self::PRIVACIES, true ) ? $privacy : 'unlisted',
				'selfDeclaredMadeForKids' => false,
			],
			'contentDetails' => [
				'enableAutoStart'   => false,
				'enableAutoStop'    => false,
				'enableDvr'         => true,
				'recordFromStart'   => true,
				// The audience room needs the player embedded on artaquest.com.
				'enableEmbed'       => true,
				// 'normal', not 'low' or 'ultraLow': normal is the only mode YouTube serves at full
				// quality with its full buffer (and the only one allowing 1440p/4K, should the frame
				// ever grow). It costs ~15–20 s of delay to viewers — harmless here, because questions
				// arrive through the audience room, not the YouTube chat, and the host reads them live.
				'latencyPreference' => 'normal',
				'monitorStream'     => [ 'enableMonitorStream' => false ],
			],
		];
	}

	public static function stream_body( $r ) {
		return [
			'snippet' => [ 'title' => self::yt_text( 'ArtaCast request #' . (int) $r['id'], 100 ) ],
			'cdn'     => [ 'ingestionType' => 'rtmp', 'resolution' => 'variable', 'frameRate' => 'variable' ],
			'contentDetails' => [ 'isReusable' => false ],
		];
	}

	// ── The relay ticket (pure) ─────────────────────────────────────────────

	private static function b64u( $b ) { return rtrim( strtr( base64_encode( $b ), '+/', '-_' ), '=' ); }
	private static function unb64u( $s ) { return base64_decode( strtr( (string) $s, '-_', '+/' ), true ); }

	/** Seal a JSON payload for the relay: base64url( iv[12] | tag[16] | ciphertext ), AES-256-GCM,
	 *  key = sha256(secret). The relay (Node crypto) opens it the same way. */
	public static function seal( array $payload, $secret ) {
		$key = hash( 'sha256', (string) $secret, true );
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( (string) wp_json_encode( $payload ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ct ) { return ''; }
		return self::b64u( $iv . $tag . $ct );
	}

	/** The inverse — used by the tests to prove the relay can read what we write. */
	public static function open( $ticket, $secret ) {
		$raw = self::unb64u( $ticket );
		if ( false === $raw || strlen( $raw ) < 29 ) { return null; }
		$key = hash( 'sha256', (string) $secret, true );
		$pt  = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		if ( false === $pt ) { return null; }
		$j = json_decode( $pt, true );
		return is_array( $j ) ? $j : null;
	}

	// ── Row state ───────────────────────────────────────────────────────────

	public static function mark( $r, $state, $note = '', $extra = [] ) {
		if ( ! $r ) { return; }
		Data::update( 'aq_cast_requests', array_merge( [
			'yt_state' => mb_substr( (string) $state, 0, 12 ),
			'yt_note'  => mb_substr( (string) $note, 0, 250 ),
			'yt_at'    => Data::now(),
		], $extra ), [ 'id' => (int) $r['id'] ] );
	}

	private static function meet_of( $r ) {
		return (int) ( $r['meet_id'] ?? 0 ) > 0
			? Data::one( 'SELECT id, host_id, room_id, start_ts, end_ts, status FROM ' . Data::t( 'aq_meets' ) . ' WHERE id = %d', [ (int) $r['meet_id'] ] )
			: null;
	}

	/**
	 * Resolve episode participant roles and expected speaker UIDs by format.
	 * Academic interviews: host = linked meeting host_id (falling back to Cast::host_of($r)->ID),
	 * guest = requester_id. Legacy couples format: meeting host_id (if present) + requester_id + partner_id.
	 *
	 * @return array{roles:array<int,string>,expected_uids:int[]}
	 */
	public static function resolve_participants( array $r, $m = null ): array {
		if ( null === $m && (int) ( $r['meet_id'] ?? 0 ) > 0 ) {
			$m = self::meet_of( $r );
		}
		$meeting_host_uid = is_array( $m ) ? (int) ( $m['host_id'] ?? 0 ) : 0;
		$roles            = [];
		if ( Cast::is_academic( $r ) ) {
			$host_uid = $meeting_host_uid;
			if ( $host_uid <= 0 ) {
				$host_user = Cast::host_of( $r );
				$host_uid  = ( $host_user && isset( $host_user->ID ) ) ? (int) $host_user->ID : (int) ( $r['host_id'] ?? 0 );
			}
			$guest_uid = (int) ( $r['requester_id'] ?? 0 );
			if ( $host_uid > 0 ) {
				$roles[ $host_uid ] = 'host';
			}
			if ( $guest_uid > 0 && ! isset( $roles[ $guest_uid ] ) ) {
				$roles[ $guest_uid ] = 'guest';
			}
			$expected_uids = array_values( array_unique( array_filter( [ $host_uid, $guest_uid ], static fn( $id ) => $id > 0 ) ) );
			return [ 'roles' => $roles, 'expected_uids' => $expected_uids ];
		}
		$requester_id = (int) ( $r['requester_id'] ?? 0 );
		$partner_id   = (int) ( $r['partner_id'] ?? 0 );
		if ( $meeting_host_uid > 0 ) {
			$roles[ $meeting_host_uid ] = 'host';
			if ( $requester_id > 0 && ! isset( $roles[ $requester_id ] ) ) {
				$roles[ $requester_id ] = 'guest';
			}
			if ( $partner_id > 0 && ! isset( $roles[ $partner_id ] ) ) {
				$roles[ $partner_id ] = 'guest';
			}
			$expected_uids = array_values( array_unique( array_filter( [ $meeting_host_uid, $requester_id, $partner_id ], static fn( $id ) => $id > 0 ) ) );
		} else {
			if ( $requester_id > 0 ) {
				$roles[ $requester_id ] = 'host';
			}
			if ( $partner_id > 0 && ! isset( $roles[ $partner_id ] ) ) {
				$roles[ $partner_id ] = 'guest';
			}
			$expected_uids = array_values( array_unique( array_filter( [ $requester_id, $partner_id ], static fn( $id ) => $id > 0 ) ) );
		}
		return [ 'roles' => $roles, 'expected_uids' => $expected_uids ];
	}

	/** The live block of a request's API payload. Notes are for the people party to it. */
	public static function payload( $r, $role = '' ) {
		$key = (string) ( $r['live_key'] ?? '' );
		$bid = (string) ( $r['yt_broadcast'] ?? '' );
		$fid = (string) ( $r['yt_final'] ?? '' );
		$party = '' !== (string) $role;
		return [
			'key'              => $key,
			'audience'         => '' !== $key ? '/artacast/live/' . $key . '/' : '',
			'state'            => (string) ( $r['yt_state'] ?? '' ),
			'privacy'          => self::row_privacy( $r ),
			'note'             => $party ? (string) ( $r['yt_note'] ?? '' ) : '',
			'video_id'         => $bid,
			'watch_url'        => '' !== $bid ? 'https://www.youtube.com/watch?v=' . rawurlencode( $bid ) : '',
			'final_id'         => $fid,
			'final_url'        => '' !== $fid ? 'https://www.youtube.com/watch?v=' . rawurlencode( $fid ) : '',
			'final_studio_url' => '' !== $fid ? 'https://studio.youtube.com/video/' . rawurlencode( $fid ) . '/edit' : '',
			'final_state'      => (string) ( $r['yt_final_state'] ?? '' ),
			'final_note'       => $party ? (string) ( $r['yt_final_note'] ?? '' ) : '',
			'channel'          => self::CHANNEL_URL,
			'live_at'          => (int) ( $r['live_at'] ?? 0 ),
			'live_end'         => (int) ( $r['live_end'] ?? 0 ),
			'wpm_avg'          => (int) ( $r['wpm_avg'] ?? 0 ),
			'has_transcript'   => '' !== trim( (string) ( $r['transcript'] ?? '' ) ),
		];
	}

	// ── Lifecycle ───────────────────────────────────────────────────────────

	/** Booking written → make the broadcast. Never throws upward (Cast::schedule wraps it anyway). */
	public static function on_scheduled( $r ) {
		if ( ! $r || ! Cast::is_academic( $r ) ) { return; }
		Cast::ensure_live_key( $r );
		$r = Cast::row( (int) $r['id'] );
		if ( ! self::connected() ) {
			self::mark( $r, 'off', 'YouTube is not connected yet — an operator connects it at wp-admin → AQ Security → ArtaCast Live. The booking stands.' );
			return;
		}
		self::create( $r );
	}

	/** Set YouTube's altered/synthetic media (AI) disclosure on a broadcast or uploaded video. */
	public static function apply_ai_disclosure( $video_id, $privacy = 'unlisted' ) {
		$vid = trim( (string) $video_id );
		if ( '' === $vid ) { return [ false, 'no video id' ]; }
		$priv = in_array( $privacy, self::PRIVACIES, true ) ? $privacy : 'unlisted';
		[ $code, $j ] = self::api( 'PUT', 'videos', [ 'part' => 'status' ], [
			'id'     => $vid,
			'status' => [
				'privacyStatus'           => $priv,
				'selfDeclaredMadeForKids' => false,
				'containsSyntheticMedia'  => true,
			],
		] );
		if ( $code >= 200 && $code < 300 ) { return [ true, '' ]; }
		return [ false, self::api_error( $code, $j ) ];
	}

	/**
	 * Create (or finish creating) the broadcast + stream + binding. Idempotent across partial
	 * failures: a row that already has a broadcast only gets the stream, a row with both only the bind.
	 */
	public static function create( $r ) {
		$m = self::meet_of( $r );
		if ( ! $m || 'cancelled' === (string) $m['status'] ) { return false; }
		$start = max( (int) $m['start_ts'], Data::now() + 120 );
		$tries = (int) ( $r['yt_tries'] ?? 0 ) + 1;
		$bid = (string) ( $r['yt_broadcast'] ?? '' );
		$sid = (string) ( $r['yt_stream'] ?? '' );
		$priv = self::row_privacy( $r );
		if ( '' === $bid ) {
			[ $code, $j ] = self::api( 'POST', 'liveBroadcasts', [ 'part' => 'snippet,status,contentDetails' ], self::broadcast_body( $r, $start, $priv ) );
			if ( $code < 200 || $code >= 300 || empty( $j['id'] ) ) {
				self::mark( $r, 'failed', 'Could not create the YouTube broadcast: ' . self::api_error( $code, $j ), [ 'yt_tries' => min( 255, $tries ) ] );
				return false;
			}
			$bid = (string) $j['id'];
			Data::update( 'aq_cast_requests', [ 'yt_broadcast' => $bid, 'yt_start' => $start ], [ 'id' => (int) $r['id'] ] );
		}
		[ $ai_ok, $ai_err ] = self::apply_ai_disclosure( $bid, $priv );
		if ( ! $ai_ok ) {
			self::mark( $r, 'failed', 'Could not set YouTube AI disclosure: ' . $ai_err, [ 'yt_tries' => min( 255, $tries ) ] );
			return false;
		}
		if ( '' === $sid ) {
			[ $code, $j ] = self::api( 'POST', 'liveStreams', [ 'part' => 'snippet,cdn,contentDetails' ], self::stream_body( $r ) );
			if ( $code < 200 || $code >= 300 || empty( $j['id'] ) ) {
				self::mark( $r, 'failed', 'The broadcast exists but its stream could not be created: ' . self::api_error( $code, $j ), [ 'yt_tries' => min( 255, $tries ) ] );
				return false;
			}
			$sid = (string) $j['id'];
			Data::update( 'aq_cast_requests', [ 'yt_stream' => $sid ], [ 'id' => (int) $r['id'] ] );
		}
		[ $code, $j ] = self::api( 'POST', 'liveBroadcasts/bind', [ 'id' => $bid, 'part' => 'id,contentDetails', 'streamId' => $sid ] );
		if ( $code < 200 || $code >= 300 ) {
			self::mark( $r, 'failed', 'Could not bind the stream to the broadcast: ' . self::api_error( $code, $j ), [ 'yt_tries' => min( 255, $tries ) ] );
			return false;
		}
		self::mark( $r, 'ready', 'Scheduled on YouTube.', [ 'yt_tries' => 0, 'yt_start' => $start ] );
		$h = Cast::host_of( $r );
		if ( $h ) {
			Notify::push( (int) $h->ID, 'artacast', 'ArtaCast · ' . Mailer::safe_var( Cast::label( $r ), 60 ) . ' is scheduled on YouTube', '', 'https://www.youtube.com/watch?v=' . rawurlencode( $bid ), 'castyt' . (int) $r['id'] );
		}
		return true;
	}

	/** The meeting moved: move the broadcast's scheduled start (the snippet must be sent whole). */
	public static function sync_time( $r, $start ) {
		$bid = (string) ( $r['yt_broadcast'] ?? '' );
		if ( '' === $bid ) { return false; }
		$body = self::broadcast_body( $r, $start, self::row_privacy( $r ) );
		[ $code, $j ] = self::api( 'PUT', 'liveBroadcasts', [ 'part' => 'snippet' ], [ 'id' => $bid, 'snippet' => $body['snippet'] ] );
		if ( $code < 200 || $code >= 300 ) {
			self::mark( $r, (string) $r['yt_state'], 'Could not move the YouTube broadcast: ' . self::api_error( $code, $j ) );
			return false;
		}
		Data::update( 'aq_cast_requests', [ 'yt_start' => (int) $start, 'yt_note' => 'Moved on YouTube.', 'yt_at' => Data::now() ], [ 'id' => (int) $r['id'] ] );
		return true;
	}

	/** Withdrawn, declined or called off: take the broadcast down unless it already aired. */
	public static function on_cancelled( $r ) {
		if ( ! $r ) { return; }
		$st = (string) ( $r['yt_state'] ?? '' );
		if ( in_array( $st, [ 'live', 'complete', 'deleted' ], true ) ) { return; }
		$bid = (string) ( $r['yt_broadcast'] ?? '' );
		$sid = (string) ( $r['yt_stream'] ?? '' );
		if ( '' === $bid && '' === $sid ) { if ( '' !== $st ) { self::mark( $r, 'deleted', 'The episode was called off.' ); } return; }
		if ( ! self::connected() ) { self::mark( $r, $st, 'The episode was called off — delete its YouTube broadcast by hand (YouTube is not connected).' ); return; }
		if ( '' !== $bid ) { self::api( 'DELETE', 'liveBroadcasts', [ 'id' => $bid ] ); }
		if ( '' !== $sid ) { self::api( 'DELETE', 'liveStreams', [ 'id' => $sid ] ); }
		self::mark( $r, 'deleted', 'The episode was called off; its YouTube broadcast was deleted.' );
	}

	/** Every five minutes (aq_meet_tick): retry what failed, follow moved and cancelled meetings,
	 *  and close a broadcast somebody forgot to end. Bounded; self-gated. */
	public static function tick() {
		if ( get_transient( 'aq_cast_live_tick' ) ) { return; }
		set_transient( 'aq_cast_live_tick', 1, 240 );
		$now  = Data::now();
		$rows = Data::all(
			'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . " WHERE format = %s AND meet_id > 0 AND yt_state IN ('off','pending','failed','ready','starting','live') AND start_ts > %d ORDER BY start_ts ASC LIMIT 20",
			[ Cast::FORMAT, $now - 2 * 86400 ]
		);
		foreach ( $rows as $r ) {
			try { self::reconcile( $r, $now ); } catch ( \Throwable $e ) { self::mark( $r, (string) $r['yt_state'], 'YouTube: ' . $e->getMessage() ); }
		}
	}

	/** Called when the host explicitly closes the meeting (Meetings::end): complete any active broadcast. */
	public static function on_meeting_ended( $meet_id ) {
		$mid = (int) $meet_id;
		if ( $mid <= 0 ) { return; }
		$r = Data::one( 'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . " WHERE meet_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [ $mid ] );
		if ( ! $r ) { return; }
		$st = (string) ( $r['yt_state'] ?? '' );
		if ( 'starting' === $st ) {
			self::mark( $r, 'ready', 'The meeting closed before the live stream started.' );
		} elseif ( 'live' === $st ) {
			if ( self::connected() ) { self::transition( $r, 'complete' ); }
			self::mark( $r, 'complete', 'Ended automatically when the host closed the meeting.', [ 'live_end' => Data::now() ] );
		}
	}

	/** One row's step of the tick. Public for the tests. */
	public static function reconcile( $r, $now ) {
		$m  = self::meet_of( $r );
		$st = (string) $r['yt_state'];
		if ( ! $m || 'cancelled' === (string) $m['status'] || 'cancelled' === (string) $r['status'] ) { self::on_cancelled( $r ); return 'cancelled'; }
		if ( 'starting' === $st && ( (int) $r['yt_at'] < $now - 600 || 'ended' === (string) $m['status'] ) ) {
			// The host pressed Go live and left before the picture arrived.
			self::mark( $r, 'ready', 'Go live did not finish — press it again from the meeting room.' );
			return 'reset';
		}
		if ( 'live' === $st ) {
			$hard = (int) $m['end_ts'] + self::LATE_S < $now;
			$idle = ( 'ended' === (string) $m['status'] || (int) $m['end_ts'] + self::IDLE_END_S < $now )
				&& ( ! class_exists( '\\AQ\\CastRelay' ) || ! CastRelay::has_active_stream() );
			if ( $hard || $idle ) {
				self::transition( $r, 'complete' );
				self::mark( $r, 'complete', $hard ? 'Ended automatically three hours after the booked end.' : 'Ended automatically after the interview finished and the stream stopped.', [ 'live_end' => $now ] );
				return 'closed';
			}
			return 'live';
		}
		if ( in_array( $st, [ 'off', 'pending', 'failed' ], true ) ) {
			if ( ! self::connected() || (int) $m['start_ts'] <= $now ) { return 'skip'; }
			if ( (int) $r['yt_tries'] >= self::TRIES ) { return 'gave_up'; }
			return self::create( $r ) ? 'created' : 'failed';
		}
		if ( 'ready' === $st && (int) $r['yt_start'] !== (int) $m['start_ts'] && (int) $m['start_ts'] > $now ) {
			return self::sync_time( $r, (int) $m['start_ts'] ) ? 'moved' : 'move_failed';
		}
		return 'ok';
	}

	/** liveBroadcasts.transition — [ ok, note ]. 'redundantTransition' (already there) counts as ok. */
	public static function transition( $r, $to ) {
		$bid = (string) ( $r['yt_broadcast'] ?? '' );
		if ( '' === $bid ) { return [ false, 'no broadcast' ]; }
		[ $code, $j ] = self::api( 'POST', 'liveBroadcasts/transition', [ 'broadcastStatus' => $to, 'id' => $bid, 'part' => 'id,status' ] );
		if ( $code >= 200 && $code < 300 ) { return [ true, '' ]; }
		$reason = (string) ( $j['error']['errors'][0]['reason'] ?? '' );
		if ( 'redundantTransition' === $reason ) { return [ true, '' ]; }
		return [ false, self::api_error( $code, $j ) ];
	}

	/** Update per-episode YouTube visibility (public | unlisted | private). */
	public static function set_privacy( $r, $privacy ) {
		if ( ! $r || ! in_array( $privacy, self::PRIVACIES, true ) ) { return [ false, 'bad privacy' ]; }
		Data::update( 'aq_cast_requests', [ 'yt_privacy' => $privacy ], [ 'id' => (int) $r['id'] ] );
		$bid = (string) ( $r['yt_broadcast'] ?? '' );
		if ( '' === $bid || ! self::connected() ) { return [ true, '' ]; }
		[ $code, $j ] = self::api( 'PUT', 'liveBroadcasts', [ 'part' => 'status' ], [
			'id'     => $bid,
			'status' => [ 'privacyStatus' => $privacy, 'selfDeclaredMadeForKids' => false ],
		] );
		if ( $code < 200 || $code >= 300 ) {
			return [ false, self::api_error( $code, $j ) ];
		}
		[ $ai_ok, $ai_err ] = self::apply_ai_disclosure( $bid, $privacy );
		return $ai_ok ? [ true, '' ] : [ false, $ai_err ];
	}

	/** Upload raw PNG/JPEG bytes directly to YouTube thumbnails/set for a given video id. */
	public static function upload_thumbnail_bytes( $vid, $bytes, $mime = 'image/jpeg' ) {
		$vid = trim( (string) $vid );
		if ( '' === $vid ) { return [ false, 'no video id' ]; }
		if ( ! is_string( $bytes ) || strlen( $bytes ) < 64 || strlen( $bytes ) > 4 * 1024 * 1024 ) {
			return [ false, 'thumbnail must be between 64 B and 4 MB' ];
		}
		$tok = self::access_token();
		if ( '' === $tok ) { return [ false, 'YouTube is not connected' ]; }
		$url = self::UPLOAD_API . 'thumbnails/set?videoId=' . rawurlencode( $vid ) . '&uploadType=media';
		[ $code, $j ] = self::http( 'POST', $url, [
			'headers' => [ 'Authorization' => 'Bearer ' . $tok, 'Content-Type' => $mime ],
			'body'    => $bytes,
		] );
		if ( $code >= 200 && $code < 300 ) { return [ true, '' ]; }
		return [ false, self::api_error( $code, $j ) ];
	}

	/** Upload a 1280×720 PNG/JPEG data URL directly to YouTube thumbnails/set. */
	public static function upload_thumbnail( $r, $data_url, $video_id = '' ) {
		$bid = '' !== trim( (string) $video_id ) ? trim( (string) $video_id ) : (string) ( $r['yt_broadcast'] ?? '' );
		if ( '' === $bid ) { return [ false, 'no broadcast yet' ]; }
		if ( ! preg_match( '#^data:(image/(?:png|jpeg|jpg));base64,([A-Za-z0-9+/=\s]+)$#', trim( (string) $data_url ), $m ) ) {
			return [ false, 'invalid thumbnail data' ];
		}
		$mime  = 'image/jpg' === strtolower( $m[1] ) ? 'image/jpeg' : strtolower( $m[1] );
		$bytes = base64_decode( preg_replace( '/\s+/', '', $m[2] ), true );
		if ( false === $bytes ) { return [ false, 'invalid thumbnail base64' ]; }
		return self::upload_thumbnail_bytes( $bid, $bytes, $mime );
	}

	/** Synthesize a valid WebVTT caption track from plain "[MM:SS] Speaker: text" lines when needed. */
	public static function vtt_from_transcript( $plain ) {
		$plain = trim( str_replace( [ "\r\n", "\r" ], "\n", (string) $plain ) );
		if ( '' === $plain ) { return ''; }
		if ( str_starts_with( $plain, 'WEBVTT' ) ) { return $plain; }
		$lines  = array_values( array_filter( array_map( 'trim', explode( "\n", $plain ) ), fn( $l ) => '' !== $l ) );
		$parsed = [];
		$cursor = 0;
		foreach ( $lines as $line ) {
			if ( preg_match( '/^\[(?:(\d+):)?(\d{1,2}):(\d{2})\]\s*(?:([^:]{1,40}):\s*)?(.+)$/u', $line, $m ) ) {
				$sec = ( '' !== $m[1] ? (int) $m[1] * 3600 : 0 ) + (int) $m[2] * 60 + (int) $m[3];
				$cursor = max( $cursor, $sec );
				$parsed[] = [ $cursor, trim( (string) $m[4] ), trim( (string) $m[5] ) ];
				$cursor += 4;
			} else {
				$parsed[] = [ $cursor, '', $line ];
				$cursor += 4;
			}
		}
		if ( ! $parsed ) { return ''; }
		$fmt = function ( $s ) {
			$s = max( 0, (int) $s );
			return sprintf( '%02d:%02d:%02d.000', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 );
		};
		$out = [ 'WEBVTT', '' ];
		$cnt = count( $parsed );
		for ( $i = 0; $i < $cnt; $i++ ) {
			[ $st, $spk, $txt ] = $parsed[ $i ];
			$end = ( $i + 1 < $cnt && $parsed[ $i + 1 ][0] > $st ) ? min( $st + 12, $parsed[ $i + 1 ][0] ) : ( $st + 5 );
			$clean = str_replace( [ '-->', '<', '>' ], [ '→', '‹', '›' ], $txt );
			$voice = '' !== $spk ? '<v ' . str_replace( [ '<', '>' ], '', $spk ) . '>' : '';
			$out[] = $fmt( $st ) . ' --> ' . $fmt( max( $st + 1, $end ) );
			$out[] = $voice . $clean;
			$out[] = '';
		}
		return trim( implode( "\n", $out ) ) . "\n";
	}

	/** Attach a WebVTT caption track to any YouTube video id. */
	public static function upload_captions_to_video( $vid, $vtt, $lang = 'en' ) {
		$vid = trim( (string) $vid );
		if ( '' === $vid ) { return [ false, 'no video id' ]; }
		$vtt = trim( str_replace( [ "\r\n", "\r" ], "\n", (string) $vtt ) );
		if ( ! str_starts_with( $vtt, 'WEBVTT' ) || strlen( $vtt ) < 12 || strlen( $vtt ) > 512000 ) {
			return [ false, 'invalid WebVTT track' ];
		}
		$lang = preg_match( '/^[a-z]{2}(?:-[A-Z]{2})?$/', (string) $lang ) ? (string) $lang : 'en';
		$tok  = self::access_token();
		if ( '' === $tok ) { return [ false, 'YouTube is not connected' ]; }
		$boundary = 'aq_vtt_' . bin2hex( random_bytes( 10 ) );
		$meta = wp_json_encode( [
			'snippet' => [
				'videoId'  => $vid,
				'language' => $lang,
				'name'     => 'Auto-transcript',
				'isDraft'  => false,
			],
		] );
		$body = "--{$boundary}\r\n"
			. "Content-Type: application/json; charset=UTF-8\r\n\r\n"
			. "{$meta}\r\n"
			. "--{$boundary}\r\n"
			. "Content-Type: text/vtt; charset=UTF-8\r\n\r\n"
			. "{$vtt}\r\n"
			. "--{$boundary}--";
		$url = self::UPLOAD_API . 'captions?part=snippet&uploadType=multipart';
		[ $code, $j ] = self::http( 'POST', $url, [
			'headers' => [
				'Authorization' => 'Bearer ' . $tok,
				'Content-Type'  => 'multipart/related; boundary=' . $boundary,
			],
			'body'    => $body,
		] );
		if ( $code >= 200 && $code < 300 ) { return [ true, '' ]; }
		return [ false, self::api_error( $code, $j ) ];
	}

	/** Attach a WebVTT caption track to the episode's YouTube live video. */
	public static function upload_captions( $r, $vtt, $lang = 'en' ) {
		$bid = (string) ( $r['yt_broadcast'] ?? '' );
		if ( '' === $bid ) { return [ false, 'no broadcast yet' ]; }
		return self::upload_captions_to_video( $bid, $vtt, $lang );
	}

	/** Persist spoken transcript, optional WebVTT track, and/or average WPM onto a request row. */
	private static function persist_transcript_row( $r, $transcript, $wpm_avg, $vtt = '' ) {
		if ( ! $r ) { return; }
		$upd = [];
		if ( '' !== $transcript ) { $upd['transcript'] = $transcript; }
		$vtt_clean = trim( str_replace( [ "\r\n", "\r" ], "\n", (string) $vtt ) );
		if ( str_starts_with( $vtt_clean, 'WEBVTT' ) && strlen( $vtt_clean ) <= 512000 ) {
			$upd['transcript_vtt'] = $vtt_clean;
		}
		if ( (int) $wpm_avg > 0 ) { $upd['wpm_avg'] = min( 999, max( 1, (int) $wpm_avg ) ); }
		if ( $upd ) { Data::update( 'aq_cast_requests', $upd, [ 'id' => (int) $r['id'] ] ); }
	}

	// ── Final mastered episode upload (videos.insert resumable) ─────────────

	public static function final_video_body( $r, $privacy = '' ) {
		$priv = in_array( $privacy, self::PRIVACIES, true ) ? $privacy : self::row_privacy( $r );
		return [
			'snippet' => [
				'title'       => self::title_for( $r ),
				'description' => self::description_for( $r ),
				'categoryId'  => '27', // Education
			],
			'status' => [
				'privacyStatus'           => $priv,
				'selfDeclaredMadeForKids' => false,
				'containsSyntheticMedia'  => true,
			],
		];
	}

	/**
	 * Mint a single-video YouTube Resumable Upload Session URI (valid for 7 days, carries NO OAuth
	 * credential, and can only write bytes to this one video). Returns [ ok, upload_url_or_error ].
	 */
	public static function init_resumable_upload( $r, $mime = 'video/mp4', $total_bytes = 0, $privacy = '' ) {
		$tok = self::access_token();
		if ( '' === $tok ) { return [ false, 'YouTube is not connected' ]; }
		$headers = [
			'Authorization'         => 'Bearer ' . $tok,
			'Content-Type'          => 'application/json; charset=UTF-8',
			'Accept'                => 'application/json',
			'X-Upload-Content-Type' => $mime ?: 'video/mp4',
		];
		if ( (int) $total_bytes > 0 ) {
			$headers['X-Upload-Content-Length'] = (string) (int) $total_bytes;
		}
		$url = self::UPLOAD_API . 'videos?uploadType=resumable&part=snippet,status';
		[ $code, $j, , $hdrs ] = self::http_full( 'POST', $url, [
			'headers' => $headers,
			'body'    => wp_json_encode( self::final_video_body( $r, $privacy ) ),
		] );
		$loc = trim( (string) ( $hdrs['location'] ?? ( is_array( $j ) ? ( $j['location'] ?? '' ) : '' ) ) );
		if ( $code >= 200 && $code < 300 && '' !== $loc ) { return [ true, $loc ]; }
		return [ false, self::api_error( $code, $j ) ];
	}

	/** After the final mastered video finishes uploading (from Kaggle or the chunk pump), record its
	 *  video id and attach the 1280×720 Orbit v2 thumbnail + WebVTT captions. */
	public static function finalize_uploaded_video( $r, $video_id, array $files = [] ) {
		$vid = trim( (string) $video_id );
		if ( ! $r || ! preg_match( '/^[A-Za-z0-9_-]{6,32}$/', $vid ) ) { return false; }
		$rid = (int) $r['id'];
		$notes = [ 'Final mastered episode uploaded to YouTube.' ];
		if ( self::connected() ) {
			$thumb_url = '';
			foreach ( $files as $f ) {
				$fn = (string) ( $f['name'] ?? '' );
				if ( preg_match( '/thumbnail.*\.(png|jpe?g)$/i', $fn ) && ! empty( $f['url'] ) ) {
					$thumb_url = (string) $f['url'];
					break;
				}
			}
			if ( '' === $thumb_url && ! empty( $r['thumb_url'] ) ) { $thumb_url = (string) $r['thumb_url']; }
			if ( '' !== $thumb_url ) {
				[ $tc, , $tbytes, $th ] = self::http_full( 'GET', $thumb_url );
				if ( $tc >= 200 && $tc < 300 && strlen( $tbytes ) >= 64 ) {
					$tmime = str_contains( strtolower( (string) ( $th['content-type'] ?? '' ) ), 'png' ) || str_ends_with( strtolower( strtok( $thumb_url, '?' ) ), '.png' ) ? 'image/png' : 'image/jpeg';
					[ $tok_ok ] = self::upload_thumbnail_bytes( $vid, $tbytes, $tmime );
					if ( $tok_ok ) { $notes[] = 'Thumbnail set.'; }
				}
			}
			$vtt = trim( (string) ( $r['transcript_vtt'] ?? '' ) );
			if ( '' === $vtt && '' !== trim( (string) ( $r['transcript'] ?? '' ) ) ) {
				$vtt = self::vtt_from_transcript( (string) $r['transcript'] );
			}
			if ( '' !== $vtt ) {
				[ $cap_ok ] = self::upload_captions_to_video( $vid, $vtt );
				if ( $cap_ok ) { $notes[] = 'Captions attached.'; }
			}
		}
		Data::update( 'aq_cast_requests', [
			'yt_final'       => $vid,
			'yt_final_state' => 'uploaded',
			'yt_final_note'  => mb_substr( implode( ' ', $notes ), 0, 250 ),
			'updated'        => Data::now(),
		], [ 'id' => $rid ] );
		set_transient( 'aq_cast_yt_up_' . $rid, '', 1 );
		$h = Cast::host_of( $r );
		if ( $h ) {
			Notify::push( (int) $h->ID, 'artacast', 'ArtaCast · ' . Mailer::safe_var( Cast::label( $r ), 60 ) . ' final master is on YouTube', '', 'https://www.youtube.com/watch?v=' . rawurlencode( $vid ), 'castytfin' . $rid );
		}
		return true;
	}

	private static function upload_seal_key() {
		$s = self::client_secret() . '|' . self::relay_secret() . '|' . ( function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ABSPATH );
		return hash( 'sha256', $s );
	}

	/** Pick the finished master video file from Kaggle's output listing (never an ISO-* camera track). */
	public static function pick_final_video_file( array $files ) {
		foreach ( $files as $f ) {
			$name = (string) ( $f['name'] ?? '' );
			$url  = (string) ( $f['url'] ?? '' );
			if ( '' === $url || str_starts_with( $name, 'ISO-' ) ) { continue; }
			if ( preg_match( '/\.(mp4|webm|mov|mkv)$/i', $name ) ) { return [ 'name' => $name, 'url' => $url ]; }
		}
		return null;
	}

	/**
	 * Stream 8 MB byte-range slices from Kaggle's signed output URL into YouTube's Resumable Upload
	 * Session URI. Safe across multiple HTTP requests or 5-minute cron ticks until 100% uploaded.
	 */
	public static function pump_final_upload( $r, array $files, $max_chunks = 1, $privacy = '' ) {
		if ( ! $r ) { return [ 'ok' => false, 'error' => 'not_found', 'message' => 'No such episode.' ]; }
		$rid = (int) $r['id'];
		$existing = trim( (string) ( $r['yt_final'] ?? '' ) );
		if ( '' !== $existing ) {
			return [ 'ok' => true, 'state' => 'uploaded', 'video_id' => $existing, 'watch_url' => 'https://www.youtube.com/watch?v=' . rawurlencode( $existing ), 'frac' => 1.0 ];
		}
		if ( ! self::connected() ) {
			return [ 'ok' => false, 'error' => 'not_connected', 'message' => 'YouTube is not connected.' ];
		}
		$vf = self::pick_final_video_file( $files );
		if ( ! $vf ) {
			Data::update( 'aq_cast_requests', [ 'yt_final_state' => 'failed', 'yt_final_note' => 'No finished video file was found in the Kaggle outputs.' ], [ 'id' => $rid ] );
			return [ 'ok' => false, 'error' => 'no_video', 'message' => 'No finished video file was found in the Kaggle outputs.' ];
		}
		$mime = str_ends_with( strtolower( $vf['name'] ), '.webm' ) ? 'video/webm' : 'video/mp4';
		$tkey = 'aq_cast_yt_up_' . $rid;
		$key  = self::upload_seal_key();
		$raw_sess = (string) ( get_transient( $tkey ) ?: '' );
		$sess = '' !== $raw_sess ? self::open( $raw_sess, $key ) : null;
		if ( ! is_array( $sess ) || empty( $sess['u'] ) || (int) ( $sess['total'] ?? 0 ) <= 0 ) {
			// Probe total size via a 1-byte Range GET (works on every GCS/S3 signed URL even when HEAD is not signed).
			[ $pc, , $pbody, $ph ] = self::http_full( 'GET', $vf['url'], [ 'headers' => [ 'Range' => 'bytes=0-0' ] ] );
			$total = 0;
			if ( ! empty( $ph['content-range'] ) && preg_match( '#/(\d+)\s*$#', (string) $ph['content-range'], $m ) ) {
				$total = (int) $m[1];
			} elseif ( $pc === 200 && strlen( $pbody ) > 0 ) {
				$total = strlen( $pbody );
			} elseif ( ! empty( $ph['content-length'] ) && $pc === 200 ) {
				$total = (int) $ph['content-length'];
			}
			if ( $total <= 0 ) {
				$msg = 'Could not read the finished file size from Kaggle (HTTP ' . $pc . ').';
				Data::update( 'aq_cast_requests', [ 'yt_final_state' => 'failed', 'yt_final_note' => $msg ], [ 'id' => $rid ] );
				return [ 'ok' => false, 'error' => 'kaggle_size', 'message' => $msg ];
			}
			[ $ok, $loc ] = self::init_resumable_upload( $r, $mime, $total, $privacy );
			if ( ! $ok ) {
				$msg = 'Could not start YouTube upload: ' . $loc;
				Data::update( 'aq_cast_requests', [ 'yt_final_state' => 'failed', 'yt_final_note' => mb_substr( $msg, 0, 250 ) ], [ 'id' => $rid ] );
				return [ 'ok' => false, 'error' => 'youtube', 'message' => $msg ];
			}
			$sess = [ 'u' => $loc, 'off' => 0, 'total' => $total, 'mime' => $mime ];
		}

		$total = (int) $sess['total'];
		$off   = max( 0, (int) $sess['off'] );
		$steps = max( 1, (int) $max_chunks );
		for ( $step = 0; $step < $steps && $off < $total; $step++ ) {
			$end = min( $total - 1, $off + self::FINAL_CHUNK - 1 );
			[ $gc, , $chunk, $gh ] = self::http_full( 'GET', $vf['url'], [ 'headers' => [ 'Range' => "bytes={$off}-{$end}" ] ] );
			$want = $end - $off + 1;
			if ( ( 206 !== $gc && 200 !== $gc ) || strlen( $chunk ) < $want ) {
				$msg = 'Could not fetch video slice from Kaggle (HTTP ' . $gc . ').';
				Data::update( 'aq_cast_requests', [ 'yt_final_state' => 'failed', 'yt_final_note' => $msg ], [ 'id' => $rid ] );
				return [ 'ok' => false, 'error' => 'kaggle_slice', 'message' => $msg ];
			}
			if ( strlen( $chunk ) > $want ) { $chunk = substr( $chunk, $off, $want ); }
			[ $uc, $uj, , $uh ] = self::http_full( 'PUT', (string) $sess['u'], [
				'headers' => [
					'Content-Type'   => $mime,
					'Content-Length' => (string) strlen( $chunk ),
					'Content-Range'  => "bytes {$off}-{$end}/{$total}",
				],
				'body' => $chunk,
			] );
			if ( ( 200 === $uc || 201 === $uc ) && ! empty( $uj['id'] ) ) {
				$vid = (string) $uj['id'];
				self::finalize_uploaded_video( Cast::row( $rid ) ?: $r, $vid, $files );
				return [
					'ok'        => true,
					'state'     => 'uploaded',
					'video_id'  => $vid,
					'watch_url' => 'https://www.youtube.com/watch?v=' . rawurlencode( $vid ),
					'offset'    => $total,
					'total'     => $total,
					'frac'      => 1.0,
				];
			}
			if ( 308 === $uc ) {
				if ( ! empty( $uh['range'] ) && preg_match( '/bytes=0-(\d+)/i', (string) $uh['range'], $rm ) ) {
					$off = (int) $rm[1] + 1;
				} else {
					$off = $end + 1;
				}
				$sess['off'] = $off;
				set_transient( $tkey, self::seal( $sess, $key ), 6 * 3600 );
				$pct = (int) round( ( $off / max( 1, $total ) ) * 100 );
				Data::update( 'aq_cast_requests', [
					'yt_final_state' => 'uploading',
					'yt_final_note'  => "Uploading final mastered episode to YouTube ({$pct}%)…",
				], [ 'id' => $rid ] );
				continue;
			}
			set_transient( $tkey, '', 1 );
			$msg = 'YouTube upload failed: ' . self::api_error( $uc, $uj );
			Data::update( 'aq_cast_requests', [ 'yt_final_state' => 'failed', 'yt_final_note' => mb_substr( $msg, 0, 250 ) ], [ 'id' => $rid ] );
			return [ 'ok' => false, 'error' => 'youtube', 'message' => $msg ];
		}

		$frac = min( 0.99, $off / max( 1, $total ) );
		return [
			'ok'     => true,
			'state'  => 'uploading',
			'offset' => $off,
			'total'  => $total,
			'frac'   => round( $frac, 4 ),
			'note'   => (string) ( Cast::row( $rid )['yt_final_note'] ?? 'Uploading…' ),
		];
	}

	/** POST artacast/final/youtube {id, privacy?, reset?} — upload (or advance) the finished Kaggle master onto YouTube. */
	public static function final_youtube( $req ) {
		if ( Rest::throttle( 'aq_cast_final_yt', 240, 3600 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		[ $r, $err ] = self::controlled( $req );
		if ( $err ) { return $err; }
		if ( 'done' !== (string) ( $r['pipe_state'] ?? '' ) ) {
			return Rest::err( 'not_ready', 'Finish the episode on Kaggle first — YouTube final upload runs once the mastered file is ready.', 409 );
		}
		if ( ! self::connected() ) {
			return Rest::err( 'not_connected', 'YouTube is not connected — connect the channel at wp-admin → AQ Security → ArtaCast Live.', 409 );
		}
		$priv = sanitize_key( (string) Rest::p( $req, 'privacy', '' ) );
		if ( in_array( $priv, self::PRIVACIES, true ) && $priv !== self::row_privacy( $r ) ) {
			Data::update( 'aq_cast_requests', [ 'yt_privacy' => $priv ], [ 'id' => (int) $r['id'] ] );
			$r = Cast::row( (int) $r['id'] );
		}
		if ( Rest::pint( $req, 'reset', 0 ) === 1 ) {
			set_transient( 'aq_cast_yt_up_' . (int) $r['id'], '', 1 );
			Data::update( 'aq_cast_requests', [ 'yt_final' => '', 'yt_final_state' => '', 'yt_final_note' => '' ], [ 'id' => (int) $r['id'] ] );
			$r = Cast::row( (int) $r['id'] );
		}
		[ $code, $files ] = Cast::kaggle_files_of( $r );
		if ( $code < 200 || $code >= 300 || empty( $files ) ) {
			return Rest::err( 'kaggle', 'Kaggle did not return the finished files (HTTP ' . $code . ') — try again in a moment.', 502 );
		}
		$res = self::pump_final_upload( $r, $files, 1, $priv );
		if ( empty( $res['ok'] ) ) {
			return Rest::err( (string) ( $res['error'] ?? 'youtube' ), (string) ( $res['message'] ?? 'Could not upload to YouTube.' ), 502 );
		}
		return $res + [ 'live' => self::payload( Cast::row( (int) $r['id'] ), 'host' ) ];
	}

	// ── The host's controls (REST) ──────────────────────────────────────────

	/** The request a host control names (?id= request, or ?meet=), if the caller may drive it. */
	private static function controlled( $req ) {
		$uid = Rest::uid();
		$r = null;
		$rid = Rest::pint( $req, 'id', 0 );
		if ( $rid > 0 ) { $r = Cast::row( $rid ); }
		if ( ! $r && Rest::pint( $req, 'meet', 0 ) > 0 ) {
			$r = Data::one( 'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . " WHERE meet_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [ Rest::pint( $req, 'meet', 0 ) ] );
		}
		if ( ! $r || 'cancelled' === (string) $r['status'] ) { return [ null, Rest::err( 'not_found', 'No such episode.', 404 ) ]; }
		if ( ! Cast::can_moderate( $r, $uid ) ) { return [ null, Rest::err( 'forbidden', 'Only the host controls the live stream.', 403 ) ]; }
		return [ $r, null ];
	}

	/** Shape the host's panel reads. */
	private static function host_state( $r, $extra = [] ) {
		$m = self::meet_of( $r );
		return array_merge( [
			'ok'         => true,
			'request_id' => (int) $r['id'],
			'connected'  => self::connected(),
			'relay_ready' => self::relay_ready(),
			// The pre-show checks on the relay VM (AQ\CastRelay): the badge before Go live.
			'relay_check' => class_exists( '\\AQ\\CastRelay' ) ? CastRelay::badge() : null,
			'live'       => self::payload( $r, 'host' ),
			'start_ts'   => $m ? (int) $m['start_ts'] : 0,
			'end_ts'     => $m ? (int) $m['end_ts'] : 0,
			'window'     => $m ? [ (int) $m['start_ts'] - self::EARLY_S, (int) $m['end_ts'] + self::LATE_S ] : [ 0, 0 ],
		], $extra );
	}

	/**
	 * GET artacast/live/state?id=|meet= — the host's panel poll. While the host is going live it
	 * also asks YouTube whether the stream has arrived and, once it is 'active', transitions the
	 * broadcast to live. Cheap otherwise: no YouTube call unless something is in flight.
	 */
	public static function state( $req ) {
		if ( Rest::throttle( 'aq_cast_live_state', 120, 300 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		[ $r, $err ] = self::controlled( $req );
		if ( $err ) { return $err; }
		if ( 'starting' === (string) $r['yt_state'] ) {
			self::advance_start( $r );
			$r = Cast::row( (int) $r['id'] );
		}
		return self::host_state( $r );
	}

	/** Starting → live, once YouTube sees the stream. Public for the tests. */
	public static function advance_start( $r ) {
		$sid = (string) $r['yt_stream'];
		if ( '' === $sid ) { return 'no_stream'; }
		[ $code, $j ] = self::api( 'GET', 'liveStreams', [ 'part' => 'status', 'id' => $sid ] );
		$status = (string) ( $j['items'][0]['status']['streamStatus'] ?? '' );
		if ( 'active' !== $status ) {
			// Still waiting: give the host a number to look at, and give up after five minutes.
			if ( (int) $r['yt_at'] > 0 && (int) $r['yt_at'] < Data::now() - 300 ) {
				self::mark( $r, 'ready', 'No picture reached YouTube within five minutes — check the relay, then press Go live again.' );
				return 'timeout';
			}
			return 'waiting';
		}
		[ $ok, $why ] = self::transition( $r, 'live' );
		if ( ! $ok ) {
			// The usual reason is a broadcast still settling ("invalidTransition"); the next poll retries.
			Data::update( 'aq_cast_requests', [ 'yt_note' => mb_substr( 'Stream received; going live… (' . $why . ')', 0, 250 ) ], [ 'id' => (int) $r['id'] ] );
			return 'retry';
		}
		self::mark( $r, 'live', 'Live on YouTube.', [ 'live_at' => Data::now() ] );
		return 'live';
	}

	/**
	 * Resolve the strict RTMPS ingest URL for a request's bound YouTube liveStream.
	 * Fails closed if rtmpsIngestionAddress is missing or not rtmps://.
	 * Returns [ ok, rtmps_url_or_error ].
	 */
	public static function stream_rtmps_url( $r ) {
		$sid = (string) ( $r['yt_stream'] ?? '' );
		if ( '' === $sid ) { return [ false, 'no bound YouTube stream' ]; }
		[ $code, $j ] = self::api( 'GET', 'liveStreams', [ 'part' => 'cdn', 'id' => $sid ] );
		$ing = $j['items'][0]['cdn']['ingestionInfo'] ?? null;
		if ( $code < 200 || $code >= 300 || ! is_array( $ing ) || empty( $ing['streamName'] ) ) {
			return [ false, 'YouTube did not hand over the stream address: ' . self::api_error( $code, $j ) ];
		}
		$base = trim( (string) ( $ing['rtmpsIngestionAddress'] ?? '' ) );
		if ( '' === $base || ! str_starts_with( strtolower( $base ), 'rtmps://' ) ) {
			return [ false, 'YouTube did not return an RTMPS ingestion address' ];
		}
		return [ true, rtrim( $base, '/' ) . '/' . (string) $ing['streamName'] ];
	}

	/** Permission callback for POST artacast/live/ingest: constant-time Bearer CAST_LIVE_RELAY_SECRET check. */
	public static function relay_auth( $req = null ) {
		if ( ! self::relay_ready() ) { return false; }
		$auth = $req && method_exists( $req, 'get_header' )
			? (string) $req->get_header( 'authorization' )
			: (string) ( $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' );
		$tok = preg_match( '/^Bearer\s+(.+)$/i', trim( $auth ), $m ) ? trim( $m[1] ) : '';
		$secret = self::relay_secret();
		return '' !== $tok && strlen( $tok ) === strlen( $secret ) && hash_equals( $secret, $tok );
	}

	/**
	 * POST artacast/live/ingest {id|meet} — server-to-server endpoint for the relay VM.
	 * Authenticated in Rest::can() via relay_auth(). Enforces active live state, live window,
	 * strict RTMPS, and non-cacheable response headers.
	 */
	public static function relay_ingest( $req ) {
		if ( Rest::throttle( 'aq_cast_live_ingest', 60, 300 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$rid = Rest::pint( $req, 'id', 0 );
		$mid = Rest::pint( $req, 'meet', 0 );
		$r   = $rid > 0 ? Cast::row( $rid ) : null;
		if ( ! $r && $mid > 0 ) {
			$r = Data::one( 'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . " WHERE meet_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [ $mid ] );
		}
		if ( ! $r || 'cancelled' === (string) $r['status'] ) { return Rest::err( 'not_found', 'No such episode.', 404 ); }
		if ( ! in_array( (string) ( $r['yt_state'] ?? '' ), [ 'ready', 'starting', 'live' ], true ) ) {
			return Rest::err( 'invalid_state', 'Broadcast is not in a streamable state.', 409 );
		}
		$m = self::meet_of( $r );
		if ( ! $m || 'cancelled' === (string) $m['status'] ) { return Rest::err( 'no_meeting', 'This episode has no booked meeting.', 409 ); }
		$now = Data::now();
		if ( $now < (int) $m['start_ts'] - self::EARLY_S || $now > (int) $m['end_ts'] + self::LATE_S ) {
			return Rest::err( 'outside_window', 'Episode is outside its live window.', 409 );
		}
		if ( ! self::connected() ) { return Rest::err( 'not_connected', 'YouTube is not connected.', 409 ); }
		if ( '' === (string) ( $r['yt_stream'] ?? '' ) ) { return Rest::err( 'not_ready', 'YouTube stream is not provisioned yet.', 409 ); }
		[ $ok, $target ] = self::stream_rtmps_url( $r );
		if ( ! $ok ) { return Rest::err( 'youtube', $target, 502 ); }
		$participants          = self::resolve_participants( $r, $m );
		$expected_speaker_uids = $participants['expected_uids'];
		$res = new \WP_REST_Response( [
			'ok'                    => true,
			'request_id'            => (int) $r['id'],
			'room_id'               => (int) ( $m['room_id'] ?? 0 ),
			'broadcast_id'          => (string) ( $r['yt_broadcast'] ?? '' ),
			'stream_id'             => (string) ( $r['yt_stream'] ?? '' ),
			'rtmps_url'             => $target,
			'expected_speaker_uids' => $expected_speaker_uids,
		], 200 );
		$res->header( 'Cache-Control', 'no-store, private' );
		$res->header( 'Pragma', 'no-cache' );
		return $res;
	}

	/**
	 * POST artacast/live/start {id|meet} — the host's Go live. Makes sure the broadcast exists (a
	 * failed creation is retried right here, so the host never has to wait for the tick), then
	 * hands the host's browser a sealed relay ticket ({r, e} — no stream key).
	 */
	public static function start( $req ) {
		if ( Rest::throttle( 'aq_cast_live_start', 20, 3600 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		[ $r, $err ] = self::controlled( $req );
		if ( $err ) { return $err; }
		if ( ! Cast::is_academic( $r ) ) { return Rest::err( 'not_live', 'Only ArtaCast interviews stream live.', 400 ); }
		$m = self::meet_of( $r );
		if ( ! $m || 'cancelled' === (string) $m['status'] ) { return Rest::err( 'no_meeting', 'This episode has no booked meeting.', 409 ); }
		$now = Data::now();
		if ( $now < (int) $m['start_ts'] - self::EARLY_S ) { return Rest::err( 'too_early', 'Go live opens 30 minutes before the booked time.', 409 ); }
		if ( $now > (int) $m['end_ts'] + self::LATE_S ) { return Rest::err( 'too_late', 'This episode’s live window has closed.', 409 ); }
		if ( ! self::connected() ) { return Rest::err( 'not_connected', 'YouTube is not connected — an operator connects the channel at wp-admin → AQ Security → ArtaCast Live.', 409 ); }
		if ( ! self::relay_ready() ) { return Rest::err( 'relay_not_configured', 'Live relay is not configured.', 409, self::host_state( $r ) ); }
		if ( 'complete' === (string) $r['yt_state'] ) { return Rest::err( 'complete', 'This broadcast has ended on YouTube.', 409 ); }
		$priv = sanitize_key( (string) Rest::p( $req, 'privacy', '' ) );
		if ( in_array( $priv, self::PRIVACIES, true ) && $priv !== self::row_privacy( $r ) ) {
			self::set_privacy( $r, $priv );
			$r = Cast::row( (int) $r['id'] );
		}
		if ( 'ready' !== (string) $r['yt_state'] && 'starting' !== (string) $r['yt_state'] && 'live' !== (string) $r['yt_state'] ) {
			Data::update( 'aq_cast_requests', [ 'yt_tries' => 0 ], [ 'id' => (int) $r['id'] ] );
			self::create( Cast::row( (int) $r['id'] ) );
			$r = Cast::row( (int) $r['id'] );
			if ( 'ready' !== (string) $r['yt_state'] ) { return Rest::err( 'youtube', (string) $r['yt_note'] ?: 'The YouTube broadcast could not be created.', 502, self::host_state( $r ) ); }
		}
		$extra = [];
		$thumb = (string) Rest::p( $req, 'thumb', '' );
		if ( '' !== $thumb ) {
			[ $tok_ok ] = self::upload_thumbnail( $r, $thumb );
			$extra['thumb_uploaded'] = $tok_ok;
		}
		if ( '' === (string) ( $r['yt_stream'] ?? '' ) ) {
			return Rest::err( 'not_ready', 'YouTube stream is not provisioned yet.', 409, self::host_state( $r ) );
		}
		if ( 'live' !== (string) $r['yt_state'] ) { self::mark( $r, 'starting', 'Waiting for the picture to reach YouTube…' ); }
		$r = Cast::row( (int) $r['id'] );
		$extra['relay'] = [
			'url'    => self::relay_url(),
			'ticket' => self::seal( [ 'r' => (int) $r['id'], 'e' => $now + self::TICKET_TTL_S ], self::relay_secret() ),
		];
		return self::host_state( $r, $extra );
	}

	/**
	 * Mint a per-participant sealed ticket for Channel 2 (raw audio -> relay /audio).
	 * Gated by CAST_RAW_AUDIO_ENABLED (default OFF). Only the host or booked guest of an
	 * active (starting|live) ArtaCast episode may obtain a ticket.
	 */
	public static function audio_ticket( \WP_REST_Request $req ) {
		$raw_flag = defined( 'CAST_RAW_AUDIO_ENABLED' ) ? constant( 'CAST_RAW_AUDIO_ENABLED' ) : getenv( 'CAST_RAW_AUDIO_ENABLED' );
		$enabled  = filter_var( $raw_flag, FILTER_VALIDATE_BOOLEAN );
		if ( ! $enabled ) {
			return new \WP_Error( 'cast_raw_audio_disabled', 'Server raw audio is disabled.', [ 'status' => 403 ] );
		}
		$rid = (int) $req->get_param( 'id' );
		$uid = (int) get_current_user_id();
		if ( $rid <= 0 || $uid <= 0 ) {
			return new \WP_Error( 'cast_bad_request', 'Missing episode id.', [ 'status' => 400 ] );
		}
		$r = Cast::row( $rid );
		if ( ! $r ) {
			return new \WP_Error( 'cast_not_found', 'Episode not found.', [ 'status' => 404 ] );
		}
		$state = (string) ( $r['yt_state'] ?? '' );
		if ( ! in_array( $state, [ 'starting', 'live' ], true ) ) {
			return new \WP_Error( 'cast_not_live', 'Episode is not live.', [ 'status' => 409 ] );
		}
		$participants = self::resolve_participants( $r );
		$role         = $participants['roles'][ $uid ] ?? '';
		if ( '' === $role ) {
			return new \WP_Error( 'cast_forbidden', 'Not a participant of this episode.', [ 'status' => 403 ] );
		}
		$secret = (string) self::relay_secret();
		$relay  = (string) self::relay_url();
		if ( '' === $secret || '' === $relay ) {
			return new \WP_Error( 'cast_relay_unconfigured', 'Live relay is not configured.', [ 'status' => 503 ] );
		}
		$audio_url = preg_replace( '#/ingest/?$#', '/audio', $relay );
		if ( ! is_string( $audio_url ) || '' === $audio_url ) {
			return new \WP_Error( 'cast_relay_unconfigured', 'Live relay URL is invalid.', [ 'status' => 503 ] );
		}
		$now     = time();
		$payload = [ 'r' => $rid, 'uid' => $uid, 'role' => $role, 'e' => $now + self::TICKET_TTL_S, 'kind' => 'raw-audio' ];
		return rest_ensure_response( [
			'url'    => $audio_url,
			'ticket' => self::seal( $payload, $secret ),
			'role'   => $role,
		] );
	}

	/** POST artacast/live/stop {id|meet, wpm_avg?, transcript?, vtt?, lang?, thumb?} — End live. */
	public static function stop( $req ) {
		if ( Rest::throttle( 'aq_cast_live_stop', 20, 3600 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		[ $r, $err ] = self::controlled( $req );
		if ( $err ) { return $err; }
		$txt = self::clean_transcript( Rest::p( $req, 'transcript', '' ) );
		$wpm = Rest::pint( $req, 'wpm_avg', 0 );
		$vtt = (string) Rest::p( $req, 'vtt', '' );
		self::persist_transcript_row( $r, $txt, $wpm, $vtt );
		$extra = [];
		$thumb = (string) Rest::p( $req, 'thumb', '' );
		if ( '' !== $thumb && self::connected() && '' !== (string) ( $r['yt_broadcast'] ?? '' ) ) {
			[ $tok_ok ] = self::upload_thumbnail( $r, $thumb );
			$extra['thumb_uploaded'] = $tok_ok;
		}
		if ( '' !== $vtt && self::connected() && '' !== (string) ( $r['yt_broadcast'] ?? '' ) ) {
			[ $cap_ok ] = self::upload_captions( $r, $vtt, (string) Rest::p( $req, 'lang', 'en' ) );
			$extra['captions_uploaded'] = $cap_ok;
		}
		$r  = Cast::row( (int) $r['id'] );
		$st = (string) $r['yt_state'];
		if ( 'starting' === $st ) {
			// Never reached YouTube: go back to ready, nothing to complete.
			self::mark( $r, 'ready', 'Go live was cancelled before the picture arrived.' );
			return self::host_state( Cast::row( (int) $r['id'] ), $extra );
		}
		if ( 'live' !== $st ) { return self::host_state( $r, array_merge( [ 'already' => true ], $extra ) ); }
		[ $ok, $why ] = self::transition( $r, 'complete' );
		if ( ! $ok ) {
			Data::update( 'aq_cast_requests', [ 'yt_note' => mb_substr( 'Could not end the broadcast: ' . $why . ' — end it in YouTube Studio.', 0, 250 ) ], [ 'id' => (int) $r['id'] ] );
			return Rest::err( 'youtube', 'YouTube did not end the broadcast: ' . $why, 502, self::host_state( Cast::row( (int) $r['id'] ), $extra ) );
		}
		self::mark( $r, 'complete', 'The live stream has ended; YouTube keeps the recording.', [ 'live_end' => Data::now() ] );
		return self::host_state( Cast::row( (int) $r['id'] ), $extra );
	}

	/** POST artacast/live/thumb {id|meet, thumb} — upload custom 1280×720 thumbnail to YouTube. */
	public static function thumb( $req ) {
		if ( Rest::throttle( 'aq_cast_live_thumb', 30, 3600 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		[ $r, $err ] = self::controlled( $req );
		if ( $err ) { return $err; }
		[ $ok, $why ] = self::upload_thumbnail( $r, (string) Rest::p( $req, 'thumb', '' ) );
		if ( ! $ok ) { return Rest::err( 'youtube', 'Could not upload thumbnail: ' . $why, 400 ); }
		return [ 'ok' => true, 'video_id' => (string) ( $r['yt_broadcast'] ?? '' ) ];
	}

	/** GET artacast/live/transcript?id=|meet= — read saved transcript + average WPM for an episode or meeting. */
	public static function transcript_get( $req ) {
		if ( Rest::throttle( 'aq_cast_live_tr_get', 120, 300 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid = Rest::uid();
		$rid = Rest::pint( $req, 'id', 0 );
		$mid = Rest::pint( $req, 'meet', 0 );
		$r   = $rid > 0 ? Cast::row( $rid ) : null;
		if ( ! $r && $mid > 0 ) {
			$r = Data::one( 'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . " WHERE meet_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [ $mid ] );
		}
		if ( $r ) {
			$party = $uid > 0 && (
				(int) ( $r['requester_id'] ?? 0 ) === $uid
				|| (int) ( $r['partner_id'] ?? 0 ) === $uid
				|| Cast::can_moderate( $r, $uid )
			);
			if ( ! $party ) { return Rest::err( 'forbidden', 'Only participants may read this transcript.', 403 ); }
			return [
				'ok'         => true,
				'kind'       => 'cast',
				'wpm_avg'    => (int) ( $r['wpm_avg'] ?? 0 ),
				'transcript' => (string) ( $r['transcript'] ?? '' ),
			];
		}
		if ( $mid > 0 && class_exists( '\\AQ\\Record' ) ) {
			if ( ! Record::can_read( $mid, $uid ) ) { return Rest::err( 'forbidden', 'Only meeting participants may read this transcript.', 403 ); }
			$mr = Record::by_meet( $mid );
			return [
				'ok'         => true,
				'kind'       => 'meet',
				'wpm_avg'    => (int) ( $mr['wpm_avg'] ?? 0 ),
				'transcript' => (string) ( $mr['transcript'] ?? '' ),
			];
		}
		return Rest::err( 'not_found', 'No such episode or meeting.', 404 );
	}

	/** POST artacast/live/transcript {id?, meet?, transcript?, wpm_avg?, vtt?, lang?} — save transcript & WPM. */
	public static function transcript_save( $req ) {
		if ( Rest::throttle( 'aq_cast_live_tr_save', 60, 3600 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid = Rest::uid();
		$rid = Rest::pint( $req, 'id', 0 );
		$mid = Rest::pint( $req, 'meet', 0 );
		$txt = self::clean_transcript( Rest::p( $req, 'transcript', '' ) );
		$wpm = Rest::pint( $req, 'wpm_avg', 0 );
		$r   = $rid > 0 ? Cast::row( $rid ) : null;
		if ( ! $r && $mid > 0 ) {
			$r = Data::one( 'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . " WHERE meet_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [ $mid ] );
		}
		if ( $r ) {
			if ( ! Cast::can_moderate( $r, $uid ) ) { return Rest::err( 'forbidden', 'Only the host saves the episode transcript.', 403 ); }
			$vtt = (string) Rest::p( $req, 'vtt', '' );
			self::persist_transcript_row( $r, $txt, $wpm, $vtt );
			$cap_ok = false;
			if ( '' !== $vtt && self::connected() ) {
				$target_vid = '' !== (string) ( $r['yt_final'] ?? '' ) ? (string) $r['yt_final'] : (string) ( $r['yt_broadcast'] ?? '' );
				if ( '' !== $target_vid ) {
					[ $cap_ok ] = self::upload_captions_to_video( $target_vid, $vtt, (string) Rest::p( $req, 'lang', 'en' ) );
				}
			}
			return [ 'ok' => true, 'kind' => 'cast', 'wpm_avg' => $wpm, 'captions_uploaded' => $cap_ok ];
		}
		if ( $mid > 0 && class_exists( '\\AQ\\Record' ) ) {
			if ( ! Record::can_write( $mid, $uid ) ) { return Rest::err( 'forbidden', 'Only the meeting host saves the transcript.', 403 ); }
			if ( ! Record::save_transcript( $mid, $txt, $wpm ) ) { return Rest::err( 'not_found', 'No such meeting.', 404 ); }
			return [ 'ok' => true, 'kind' => 'meet', 'wpm_avg' => $wpm, 'captions_uploaded' => false ];
		}
		return Rest::err( 'not_found', 'No such episode or meeting.', 404 );
	}

	// ── wp-admin: Connect YouTube ───────────────────────────────────────────

	public static function admin_menu() {
		add_submenu_page( 'aq-security', 'ArtaCast Live', 'ArtaCast Live', 'manage_options', 'aq-cast-live', [ self::class, 'render_admin' ] );
	}

	private static function back( $msg ) {
		wp_safe_redirect( add_query_arg( [ 'page' => 'aq-cast-live', 'aq_msg' => rawurlencode( $msg ) ], admin_url( 'admin.php' ) ) );
		exit;
	}

	/** admin-post.php?action=aq_cast_yt_connect — off to Google's consent screen. */
	public static function connect_http() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', 403 ); }
		check_admin_referer( 'aq_cast_yt_connect' );
		if ( ! self::configured() ) { self::back( 'Set YOUTUBE_LIVE_CLIENT_ID and YOUTUBE_LIVE_CLIENT_SECRET in AQ Security first.' ); }
		if ( ! Vault::available() ) { self::back( 'The vault is unavailable on this site, so the channel token would have nowhere safe to go.' ); }
		$url = add_query_arg( [
			'client_id'              => self::client_id(),
			'redirect_uri'           => self::redirect_uri(),
			'response_type'          => 'code',
			'scope'                  => self::SCOPE,
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'true',
			// A nonce bound to this admin's session: the callback refuses any other.
			'state'                  => wp_create_nonce( 'aq_cast_yt_state' ),
		], self::AUTH_URL );
		wp_redirect( $url ); // external by design: Google's consent screen
		exit;
	}

	/** admin-post.php?action=aq_cast_yt_oauth — Google sends the admin back here with a code. */
	public static function oauth_http() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', 403 ); }
		$state = (string) wp_unslash( $_GET['state'] ?? '' );
		if ( ! wp_verify_nonce( $state, 'aq_cast_yt_state' ) ) { self::back( 'That sign-in link was not started from this page (or it expired). Press Connect again.' ); }
		if ( ! empty( $_GET['error'] ) ) { self::back( 'Google said: ' . sanitize_text_field( wp_unslash( (string) $_GET['error'] ) ) ); }
		$code = (string) wp_unslash( $_GET['code'] ?? '' );
		if ( '' === $code ) { self::back( 'Google sent no authorisation code.' ); }
		[ $c, $j ] = self::http( 'POST', self::TOKEN_URL, [ 'body' => [
			'code'          => $code,
			'client_id'     => self::client_id(),
			'client_secret' => self::client_secret(),
			'redirect_uri'  => self::redirect_uri(),
			'grant_type'    => 'authorization_code',
		] ] );
		if ( 200 !== $c || empty( $j['access_token'] ) ) { self::back( 'Google refused the code: ' . sanitize_text_field( (string) ( $j['error_description'] ?? $j['error'] ?? ( 'HTTP ' . $c ) ) ) ); }
		if ( empty( $j['refresh_token'] ) ) { self::back( 'Google returned no refresh token. Remove ArtaQuest from myaccount.google.com → Security → Third-party access, then Connect again.' ); }
		if ( ! Vault::set( 'YOUTUBE_LIVE_REFRESH_TOKEN', (string) $j['refresh_token'] ) ) { self::back( 'Could not write the token to the vault.' ); }
		Watchdog::accept_vault_change( 'YOUTUBE_LIVE_REFRESH_TOKEN stored by the ArtaCast Live connect flow, by ' . wp_get_current_user()->user_login );
		self::$token = (string) $j['access_token'];
		[ $cc, $cj ] = self::api( 'GET', 'channels', [ 'part' => 'snippet', 'mine' => 'true' ] );
		$ch = $cj['items'][0] ?? [];
		$facts = [
			'id'           => sanitize_text_field( (string) ( $ch['id'] ?? '' ) ),
			'title'        => sanitize_text_field( (string) ( $ch['snippet']['title'] ?? '' ) ),
			'handle'       => sanitize_text_field( (string) ( $ch['snippet']['customUrl'] ?? '' ) ),
			'connected_at' => time(),
		];
		update_option( self::CHANNEL_OPTION, $facts, false );
		$want = strtolower( self::CHANNEL_HANDLE );
		$got  = strtolower( (string) $facts['handle'] );
		self::back( $cc >= 200 && $cc < 300 && '' !== $facts['id']
			? ( $got === $want ? 'Connected to ' . $facts['title'] . ' (' . $facts['handle'] . ').' : 'Connected — but to ' . ( $facts['handle'] ?: $facts['title'] ) . ', not ' . self::CHANNEL_HANDLE . '. If that is wrong, Disconnect and choose the @artafather channel on Google\'s account picker.' )
			: 'Connected, but the channel could not be read: ' . self::api_error( $cc, $cj ) );
	}

	/** admin-post.php?action=aq_cast_yt_disconnect — revoke at Google and forget the token. */
	public static function disconnect_http() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', 403 ); }
		check_admin_referer( 'aq_cast_yt_disconnect' );
		$rt = self::refresh_token();
		if ( '' !== $rt ) { self::http( 'POST', self::REVOKE_URL, [ 'body' => [ 'token' => $rt ] ] ); }
		Vault::forget( 'YOUTUBE_LIVE_REFRESH_TOKEN' );
		Watchdog::accept_vault_change( 'YOUTUBE_LIVE_REFRESH_TOKEN forgotten by ArtaCast Live disconnect, by ' . wp_get_current_user()->user_login );
		delete_option( self::CHANNEL_OPTION );
		self::back( 'Disconnected. Broadcasts already created stay on YouTube.' );
	}

	/** admin-post.php?action=aq_cast_yt_settings — privacy of new broadcasts; applications open/closed. */
	public static function settings_http() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', 403 ); }
		check_admin_referer( 'aq_cast_yt_settings' );
		$p = sanitize_key( (string) wp_unslash( $_POST['privacy'] ?? 'unlisted' ) );
		update_option( self::PRIVACY_OPTION, in_array( $p, self::PRIVACIES, true ) ? $p : 'unlisted', false );
		update_option( Cast::PUBLIC_OPTION, empty( $_POST['public'] ) ? '0' : '1', false );
		update_option( Cast::VOLUNTEERS_OPTION, empty( $_POST['volunteers'] ) ? '0' : '1', false );
		self::back( 'Saved.' );
	}

	public static function render_admin() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$c = get_option( self::CHANNEL_OPTION, [] );
		$c = is_array( $c ) ? $c : [];
		$ok = function ( $b ) { return $b ? '<span style="color:#1a7f37;font-weight:600">✓</span>' : '<span style="color:#b42318;font-weight:600">✗</span>'; };
		echo '<div class="wrap"><h1>ArtaCast Live</h1>';
		if ( ! empty( $_GET['aq_msg'] ) ) { echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( (string) wp_unslash( $_GET['aq_msg'] ) ) . '</p></div>'; }
		echo '<p>Every booked ArtaCast interview becomes a live broadcast on <a href="' . esc_url( self::CHANNEL_URL ) . '" target="_blank" rel="noopener">' . esc_html( self::CHANNEL_HANDLE ) . '</a>. The host presses <strong>Go live</strong> in the meeting room.</p>';
		echo '<h2>1. Google Cloud OAuth client</h2><table class="widefat striped" style="max-width:880px"><tbody>';
		echo '<tr><td>YOUTUBE_LIVE_CLIENT_ID</td><td>' . $ok( '' !== self::client_id() ) . '</td></tr>';
		echo '<tr><td>YOUTUBE_LIVE_CLIENT_SECRET</td><td>' . $ok( '' !== self::client_secret() ) . '</td></tr>';
		echo '<tr><td>Authorised redirect URI (add it to the OAuth client)</td><td><code>' . esc_html( self::redirect_uri() ) . '</code></td></tr>';
		echo '</tbody></table><p>Set the two values on <a href="' . esc_url( admin_url( 'admin.php?page=aq-security' ) ) . '">AQ Security</a>. Enable “YouTube Data API v3” in the same Google Cloud project, and publish the OAuth consent screen (a consent screen left in Testing expires the token after 7 days).</p>';
		echo '<h2>2. The channel</h2>';
		if ( self::connected() ) {
			echo '<p>' . $ok( true ) . ' Connected' . ( ! empty( $c['title'] ) ? ' to <strong>' . esc_html( (string) $c['title'] ) . '</strong>' : '' ) . ( ! empty( $c['handle'] ) ? ' (' . esc_html( (string) $c['handle'] ) . ')' : '' ) . ( ! empty( $c['connected_at'] ) ? ' on ' . esc_html( wp_date( 'j M Y H:i', (int) $c['connected_at'] ) ) : '' ) . '.</p>';
			if ( ! empty( $c['revoked_at'] ) ) { echo '<p style="color:#b42318">Google refused the stored token on ' . esc_html( wp_date( 'j M Y H:i', (int) $c['revoked_at'] ) ) . ' — connect again.</p>'; }
			if ( ! empty( $c['handle'] ) && strtolower( (string) $c['handle'] ) !== strtolower( self::CHANNEL_HANDLE ) ) { echo '<p style="color:#b42318">This is not ' . esc_html( self::CHANNEL_HANDLE ) . '.</p>'; }
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px"><input type="hidden" name="action" value="aq_cast_yt_connect">' . wp_nonce_field( 'aq_cast_yt_connect', '_wpnonce', true, false ) . '<button class="button">Reconnect</button></form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block" onsubmit="return confirm(\'Disconnect YouTube?\')"><input type="hidden" name="action" value="aq_cast_yt_disconnect">' . wp_nonce_field( 'aq_cast_yt_disconnect', '_wpnonce', true, false ) . '<button class="button">Disconnect</button></form>';
		} else {
			echo '<p>' . $ok( false ) . ' Not connected.</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aq_cast_yt_connect">' . wp_nonce_field( 'aq_cast_yt_connect', '_wpnonce', true, false ) . '<button class="button button-primary"' . ( self::configured() ? '' : ' disabled' ) . '>Connect YouTube</button></form>';
			echo '<p>Sign in with the Google account that owns ' . esc_html( self::CHANNEL_HANDLE ) . ' and pick that channel. Live streaming must already be enabled on it (YouTube Studio → Go live; the first time takes up to 24 hours).</p>';
		}
		echo '<h2>3. The live relay</h2><table class="widefat striped" style="max-width:880px"><tbody>';
		echo '<tr><td>CAST_LIVE_RELAY_URL</td><td>' . $ok( '' !== self::relay_url() ) . ' <code>' . esc_html( self::relay_url() ) . '</code></td></tr>';
		echo '<tr><td>CAST_LIVE_RELAY_SECRET (32+ characters)</td><td>' . $ok( strlen( self::relay_secret() ) >= 32 ) . '</td></tr>';
		echo '</tbody></table><p>The relay turns the host\'s browser stream into RTMPS for YouTube — see <code>tools/artacast-live-relay/README.md</code>. A configured relay is required to go live.</p>';
		if ( class_exists( '\\AQ\\CastRelay' ) ) { CastRelay::render_admin(); }
		echo '<h2>4. Settings</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aq_cast_yt_settings">' . wp_nonce_field( 'aq_cast_yt_settings', '_wpnonce', true, false );
		echo '<p><label>New broadcasts are <select name="privacy">';
		foreach ( self::PRIVACIES as $p ) { echo '<option value="' . esc_attr( $p ) . '"' . selected( self::privacy(), $p, false ) . '>' . esc_html( $p ) . '</option>'; }
		echo '</select></label></p>';
		echo '<p><label><input type="checkbox" name="public" value="1"' . checked( '0' !== (string) get_option( Cast::PUBLIC_OPTION, '1' ), true, false ) . '> ArtaCast takes applications from members (off = operators only)</label></p>';
		echo '<p><label><input type="checkbox" name="volunteers" value="1"' . checked( Cast::volunteers_open(), true, false ) . '> Any member may volunteer to host (off = only the primary host and operators — a host can put the show on air)</label></p>';
		echo '<p><button class="button button-primary">Save</button></p></form></div>';
	}
}
