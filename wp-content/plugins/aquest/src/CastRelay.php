<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The ArtaCast live relay's power schedule: the Azure VM that runs tools/artacast-live-relay is ON
 * only around booked episodes, is TESTED before the host needs it, and is OFF otherwise.
 *
 *   START    35 minutes before every booked ArtaCast interview (the meeting's start in the DB, so a
 *            moved episode moves its start and a cancelled one never starts the VM). A tick at most
 *            five minutes apart therefore always lands it running by T-30. Already running = no-op.
 *   TEST     once the VM is up (by ~T-25): /healthz answers 200 with streams 0 and max 1; the TLS
 *            certificate verifies and has more than 7 days left; a wss handshake with a ticket
 *            sealed by OUR secret is refused with "does not forward" (only a relay holding the same
 *            secret can read the ticket to say so); and the relay's self-test runs a synthetic
 *            1080p30 encode to a local RTMP listener and must keep up in real time. Failure → one
 *            automatic VM restart → test again → still failing: email the host and the operator.
 *            The result is the badge the host sees before Go live and the table on the admin page.
 *   STOP     DEALLOCATE (not stop — a stopped VM still bills) when nothing is live and the last
 *            episode's booked end is 30 minutes past. Never while a stream is live (the relay's own
 *            /healthz count, and any episode marked starting/live in the DB). Episodes closer than
 *            30 minutes apart are one window — the VM stays on between them. A nightly pass (03:00
 *            Istanbul) also deallocates anything left running with nothing booked in the next 2 h.
 *
 * WHO CALLS tick(). WP-Cron (every minute — but on WordPress.com WP-Cron only fires on traffic and
 * the host's uptime monitor) AND an Azure Logic App that POSTs /aq/v1/artacast/relay/tick every
 * five minutes, so the schedule does not depend on visitors. The route is public on purpose: it
 * carries no input and only ever does what the schedule already says; ticks closer than 45 s apart
 * are dropped.
 *
 * AZURE ACCESS. A service principal with a custom role ("ArtaCast Relay Power": read, start, restart,
 * deallocate — nothing else) assigned on the relay's resource group only. Its secret lives in the
 * Vault (CAST_RELAY_AZ_*); the access token is minted per request and never stored. Unset = the
 * schedule is off and the relay is whatever an operator left it as.
 */
final class CastRelay {

	const OPTION     = 'aq_cast_relay';
	const LOCK       = 'aq_cast_relay_lock';
	const LEAD_S     = 2100;  // start 35 min before the booked start
	const TAIL_S     = 1800;  // stop 30 min after the booked end
	const MERGE_S    = 1800;  // windows closer than this are one
	const WARM_S     = 120;   // after a boot, before the first check (lets cold-boot OS/Docker settle)
	const SETTLE_S   = 300;   // a failure this soon after boot counts as "still booting"
	const RECHECK_S  = 600;   // a quick /healthz while waiting for Go live
	const RETEST_S   = 300;   // after an alert, keep re-testing this often
	const GRACE_S    = 3600;  // a VM found running that nothing scheduled
	const HOLD_S     = 7200;  // "Start relay now"
	const NIGHT_UTC_HOUR = 0; // 03:00 Europe/Istanbul
	const NIGHT_CLEAR_S  = 7200;
	const IDLE_POLL_S    = 1800;
	const MIN_GAP_S      = 45;
	const LOCK_S         = 180;   // a tick/operator lock older than this is a crashed run
	const ALERT_TRIES    = 3;     // mail attempts before the alert is given up on
	const ALERT_RETRY_S  = 120;   // between two attempts
	const HEALTH_UNKNOWN_S = 3600; // a running VM whose /healthz is silent counts as "maybe live" this long
	const STATUS_STALE_S = 900;   // a power reading older than this is not shown as the truth
	const CERT_MIN_DAYS  = 7;
	const EXPECT_MAX     = 1;
	const ORIGIN         = 'https://artaquest.com';
	const ALERT_TO       = 'arash@artaquest.org';
	const ARM            = 'https://management.azure.com';
	const ARM_VERSION    = '2024-07-01';
	const LOG_MAX        = 40;

	/** Test seams. $http: fn( method, url, args ) → [ code, raw ]. $ws: fn( url, origin, hello, timeout ) →
	 *  [ 'ok' => handshake?, 'msg' => first non-stats message|null, 'err' => '', 'cert_to' => unix ].
	 *  $now: int. $episodes: fn( now ) → [ [ start, end, request_id ], … ]. $live: fn( now ) → bool. */
	public static $http = null;
	public static $ws = null;
	public static $now = null;
	public static $episodes = null;
	public static $live = null;
	private static $token = null;

	// ── Configuration ───────────────────────────────────────────────────────

	public static function cfg() {
		$g = function ( $k ) { return trim( (string) Secrets::get( $k ) ); };
		return [
			'tenant' => $g( 'CAST_RELAY_AZ_TENANT' ),
			'client' => $g( 'CAST_RELAY_AZ_CLIENT_ID' ),
			'secret' => (string) Secrets::get( 'CAST_RELAY_AZ_CLIENT_SECRET' ),
			'sub'    => $g( 'CAST_RELAY_AZ_SUBSCRIPTION' ),
			'rg'     => $g( 'CAST_RELAY_AZ_RG' ) ?: 'rg-artacast-relay',
			'vm'     => $g( 'CAST_RELAY_AZ_VM' ) ?: 'artacast-relay',
		];
	}

	public static function managed() {
		$c = self::cfg();
		return '' !== $c['tenant'] && '' !== $c['client'] && '' !== trim( $c['secret'] ) && '' !== $c['sub'];
	}

	private static function now() { return null !== self::$now ? (int) self::$now : time(); }

	public static function state() {
		$s = get_option( self::OPTION, [] );
		return is_array( $s ) ? $s : [];
	}

	private static function save( array $s ) {
		if ( isset( $s['log'] ) && count( $s['log'] ) > self::LOG_MAX ) { $s['log'] = array_slice( $s['log'], -self::LOG_MAX ); }
		update_option( self::OPTION, $s, false );
	}

	private static function log( array &$s, $line ) {
		$s['log']   = isset( $s['log'] ) && is_array( $s['log'] ) ? $s['log'] : [];
		$s['log'][] = [ self::now(), mb_substr( (string) $line, 0, 300 ) ];
	}

	// ── The schedule (pure — tools/test-cast-relay.php) ─────────────────────

	/** Each episode needs the relay over [start − LEAD, end + TAIL]; spans closer than MERGE join. */
	public static function spans( array $episodes ) {
		$iv = [];
		foreach ( $episodes as $e ) {
			$a = (int) $e[0] - self::LEAD_S;
			$b = (int) $e[1] + self::TAIL_S;
			if ( (int) $e[0] <= 0 || $b <= $a ) { continue; }
			$iv[] = [ $a, $b ];
		}
		usort( $iv, function ( $x, $y ) { return $x[0] <=> $y[0]; } );
		$out = [];
		foreach ( $iv as $v ) {
			$n = count( $out );
			if ( $n && $v[0] - $out[ $n - 1 ][1] < self::MERGE_S ) { $out[ $n - 1 ][1] = max( $out[ $n - 1 ][1], $v[1] ); }
			else { $out[] = $v; }
		}
		return $out;
	}

	public static function span_at( array $spans, $now ) {
		foreach ( $spans as $v ) { if ( $now >= $v[0] && $now < $v[1] ) { return $v; } }
		return null;
	}

	public static function next_span( array $spans, $now ) {
		foreach ( $spans as $v ) { if ( $v[0] > $now ) { return $v; } }
		return null;
	}

	public static function night_due( $now, array $s ) {
		return self::NIGHT_UTC_HOUR === (int) gmdate( 'G', $now ) && gmdate( 'Y-m-d', $now ) !== (string) ( $s['night'] ?? '' );
	}

	/**
	 * What to do now: [ action, why ]. Actions: start · wait · test · recheck · restart · alert ·
	 * deallocate · grace · none. $unsure = the relay's /healthz is silent while the VM runs (it may be
	 * live): never deallocated on that. $s is the stored state (power, boot_at, test, restarts, alerted_at,
	 * hold_until, suppress_until, needed_at, grace_until, night); $live = a stream is on.
	 */
	public static function plan( $now, array $spans, array $s, $live, $unsure = false ) {
		$power   = (string) ( $s['power'] ?? 'unknown' );
		$span    = self::span_at( $spans, $now );
		$hold    = (int) ( $s['hold_until'] ?? 0 ) > $now;
		$quiet   = (int) ( $s['suppress_until'] ?? 0 ) > $now;
		$need    = ( $span && ! $quiet ) || $hold;
		$running = 'running' === $power;

		if ( $need ) {
			if ( in_array( $power, [ 'deallocated', 'stopped' ], true ) ) {
				return [ 'start', $span && ! $quiet ? 'an episode is booked — starting 35 minutes ahead' : 'started by hand' ];
			}
			if ( ! $running ) { return [ 'wait', 'the VM is ' . $power ]; }
			if ( $live ) { return [ 'none', 'a stream is live' ]; }
			$boot = (int) ( $s['boot_at'] ?? 0 );
			if ( $now - $boot < self::WARM_S ) { return [ 'wait', 'the VM is booting' ]; }
			$t  = isset( $s['test'] ) && is_array( $s['test'] ) ? $s['test'] : [];
			$st = (string) ( $t['state'] ?? '' );
			if ( (int) ( $t['boot_at'] ?? -1 ) !== $boot || '' === $st ) { return [ 'test', 'first check since the VM started' ]; }
			if ( 'pass' === $st ) {
				return $now - (int) ( $t['checked_at'] ?? $t['at'] ?? 0 ) >= self::RECHECK_S ? [ 'recheck', 'periodic check while waiting for Go live' ] : [ 'none', 'ready' ];
			}
			if ( 'warming' === $st ) {
				return $now - (int) ( $t['at'] ?? 0 ) >= 60 ? [ 'test', 'the relay was still starting — checking again' ] : [ 'wait', 'the relay is starting' ];
			}
			if ( 'stale' === $st ) { return [ 'test', 'the periodic check failed — full check' ]; }
			// 'fail'
			if ( (int) ( $s['restarts'] ?? 0 ) < 1 ) { return [ 'restart', 'the checks failed — one automatic restart' ]; }
			$told = (int) ( $s['alerted_at'] ?? 0 ) >= $boot;
			if ( ! $told && ( (int) ( $s['alert_tries'] ?? 0 ) < 1 || $now - (int) ( $s['alert_try_at'] ?? 0 ) >= self::ALERT_RETRY_S ) ) {
				return [ 'alert', 'the checks failed again after the restart' ];
			}
			return $now - (int) ( $t['at'] ?? 0 ) >= self::RETEST_S ? [ 'test', 'still failing — checking again' ] : [ 'none', $told ? 'not ready — the host was told' : 'not ready — the alert mail will be retried' ];
		}

		if ( 'starting' === $power ) { return [ 'wait', 'the VM is starting' ]; }
		if ( ! $running ) { return [ 'none', 'off' ]; }
		if ( $live ) { return [ 'none', 'a stream is live — never stopped mid-stream' ]; }
		if ( $unsure ) { return [ 'none', 'the relay did not answer /healthz — it may be live, so it is not stopped' ]; }
		$next = self::next_span( $spans, $now );
		if ( self::night_due( $now, $s ) && ( ! $next || $next[0] - $now > self::NIGHT_CLEAR_S ) ) {
			return [ 'deallocate', 'nightly safety stop — nothing booked in the next 2 hours' ];
		}
		$needed = (int) ( $s['needed_at'] ?? 0 );
		if ( $quiet || ( $needed > 0 && $needed >= (int) ( $s['boot_at'] ?? 0 ) ) ) {
			return [ 'deallocate', $quiet ? 'stopped by hand' : 'the episode window is over (booked end + 30 minutes)' ];
		}
		$grace = (int) ( $s['grace_until'] ?? 0 );
		if ( ! $grace ) { return [ 'grace', 'running, but nothing booked — kept for an hour, then deallocated' ]; }
		if ( $now >= $grace ) { return [ 'deallocate', 'started outside the schedule; an hour passed with nothing booked' ]; }
		return [ 'none', 'running outside the schedule until ' . gmdate( 'H:i', $grace ) . ' UTC' ];
	}

	// ── Inputs from the site ────────────────────────────────────────────────

	/** Booked ArtaCast interviews near now: [ [ start, end, request_id ], … ] from the meeting rows. */
	public static function episodes( $now ) {
		if ( is_callable( self::$episodes ) ) { return call_user_func( self::$episodes, $now ); }
		$rows = Data::all(
			'SELECT r.id, m.start_ts, m.end_ts FROM ' . Data::t( 'aq_cast_requests' ) . ' r JOIN ' . Data::t( 'aq_meets' ) . " m ON m.id = r.meet_id
			 WHERE r.format = %s AND r.status = 'scheduled' AND r.meet_id > 0 AND m.status IN ('scheduled','live')
			   AND m.end_ts > %d AND m.start_ts < %d ORDER BY m.start_ts ASC LIMIT 50",
			[ Cast::FORMAT, $now - self::TAIL_S - self::MERGE_S, $now + 2 * 86400 ]
		);
		$out = [];
		foreach ( (array) $rows as $r ) { $out[] = [ (int) $r['start_ts'], (int) $r['end_ts'], (int) $r['id'] ]; }
		return $out;
	}

	/** Any episode the site thinks is going live or live (the relay's own count is checked too). */
	public static function db_live( $now ) {
		if ( is_callable( self::$live ) ) { return (bool) call_user_func( self::$live, $now ); }
		return (bool) Data::one(
			'SELECT r.id FROM ' . Data::t( 'aq_cast_requests' ) . ' r JOIN ' . Data::t( 'aq_meets' ) . " m ON m.id = r.meet_id
			 WHERE r.yt_state IN ('starting','live') AND m.end_ts + %d > %d LIMIT 1",
			[ CastLive::LATE_S, $now ]
		);
	}

	// ── HTTP, Azure ─────────────────────────────────────────────────────────

	private static function http( $method, $url, $args = [] ) {
		if ( is_callable( self::$http ) ) {
			[ $code, $raw ] = call_user_func( self::$http, $method, $url, $args );
		} else {
			$res = wp_remote_request( $url, $args + [ 'method' => $method, 'timeout' => 15, 'sslverify' => true ] );
			if ( is_wp_error( $res ) ) { return [ 0, null, $res->get_error_message() ]; }
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = (string) wp_remote_retrieve_body( $res );
		}
		$j = json_decode( (string) $raw, true );
		return [ (int) $code, is_array( $j ) ? $j : null, (string) $raw ];
	}

	public static function reset_token() { self::$token = null; }

	private static function token() {
		if ( null !== self::$token ) { return self::$token; }
		self::$token = '';
		$c = self::cfg();
		if ( ! self::managed() ) { return ''; }
		[ $code, $j ] = self::http( 'POST', 'https://login.microsoftonline.com/' . rawurlencode( $c['tenant'] ) . '/oauth2/v2.0/token', [ 'body' => [
			'client_id'     => $c['client'],
			'client_secret' => trim( $c['secret'] ),
			'scope'         => self::ARM . '/.default',
			'grant_type'    => 'client_credentials',
		] ] );
		if ( 200 === $code && ! empty( $j['access_token'] ) ) { self::$token = (string) $j['access_token']; }
		return self::$token;
	}

	private static function vm_url( $op = '' ) {
		$c = self::cfg();
		return self::ARM . '/subscriptions/' . rawurlencode( $c['sub'] ) . '/resourceGroups/' . rawurlencode( $c['rg'] )
			. '/providers/Microsoft.Compute/virtualMachines/' . rawurlencode( $c['vm'] ) . $op . '?api-version=' . self::ARM_VERSION;
	}

	private static function arm( $method, $op ) {
		$tok = self::token();
		if ( '' === $tok ) { return [ 401, [ 'error' => [ 'message' => 'Azure refused the service principal (check CAST_RELAY_AZ_*)' ] ], '' ]; }
		return self::http( $method, self::vm_url( $op ), [ 'headers' => [ 'Authorization' => 'Bearer ' . $tok, 'Content-Type' => 'application/json' ], 'body' => 'POST' === $method ? '{}' : null ] );
	}

	private static function arm_error( $code, $j, $raw ) {
		$m = (string) ( $j['error']['message'] ?? '' );
		return mb_substr( '' !== $m ? $m : ( $code ? 'HTTP ' . $code : (string) $raw ), 0, 200 );
	}

	/** [ power, error ] — power is running · starting · stopping · stopped · deallocating · deallocated · unknown. */
	public static function power() {
		[ $code, $j, $raw ] = self::arm( 'GET', '/instanceView' );
		if ( 200 !== $code || ! is_array( $j ) ) { return [ 'unknown', self::arm_error( $code, $j, $raw ) ]; }
		foreach ( (array) ( $j['statuses'] ?? [] ) as $st ) {
			$c = (string) ( $st['code'] ?? '' );
			if ( 0 === strpos( $c, 'PowerState/' ) ) { return [ substr( $c, 11 ), '' ]; }
		}
		return [ 'unknown', '' ];
	}

	/** POST start | restart | deallocate → [ ok, error ]. Azure answers 202 and works in the background. */
	public static function power_op( $op ) {
		if ( ! in_array( $op, [ 'start', 'restart', 'deallocate' ], true ) ) { return [ false, 'bad op' ]; }
		[ $code, $j, $raw ] = self::arm( 'POST', '/' . $op );
		return ( $code >= 200 && $code < 300 ) ? [ true, '' ] : [ false, self::arm_error( $code, $j, $raw ) ];
	}

	// ── The checks ──────────────────────────────────────────────────────────

	/** wss://host/ingest → https://host */
	public static function base_of( $relay_url ) {
		$p = wp_parse_url( (string) $relay_url );
		if ( ! is_array( $p ) || empty( $p['host'] ) ) { return ''; }
		return 'https://' . $p['host'] . ( ! empty( $p['port'] ) && 443 !== (int) $p['port'] ? ':' . (int) $p['port'] : '' );
	}

	/** GET /healthz → [ ok, streams|-1, detail ]. */
	public static function healthz() {
		$base = self::base_of( CastLive::relay_url() );
		if ( '' === $base ) { return [ false, -1, 'CAST_LIVE_RELAY_URL is not set' ]; }
		[ $code, $j, $raw ] = self::http( 'GET', $base . '/healthz', [ 'timeout' => 8 ] );
		if ( 200 !== $code || ! is_array( $j ) ) { return [ false, -1, $code ? 'HTTP ' . $code : mb_substr( 'no answer: ' . $raw, 0, 160 ) ]; }
		$streams = (int) ( $j['streams'] ?? -1 );
		$ok = true === ( $j['ok'] ?? null ) && 0 === $streams && self::EXPECT_MAX === (int) ( $j['max'] ?? -1 );
		return [ $ok, $streams, 'HTTP 200 · streams ' . $streams . ' · max ' . (int) ( $j['max'] ?? -1 ) ];
	}

	/** Whether the relay currently reports at least one active browser → YouTube stream on /healthz. */
	public static function has_active_stream() {
		$s = self::state();
		if ( self::managed() && ! in_array( (string) ( $s['power'] ?? 'unknown' ), [ 'running', 'unknown' ], true ) ) {
			return false;
		}
		[ , $streams ] = self::healthz();
		// Silent (-1) on a VM that is not known to be off: maybe live — the same rule as the schedule's "maybe live".
		// CastLive::reconcile ends an idle broadcast only when this is false, so silence must not end one.
		return 0 !== $streams;
	}

	/** Every check, in order. [ 'state' => pass|fail, 'checks' => [ [ name, ok, detail ], … ] ]. */
	public static function run_checks() {
		$now    = self::now();
		$url    = CastLive::relay_url();
		$secret = CastLive::relay_secret();
		$out    = [];
		$add    = function ( $name, $ok, $detail ) use ( &$out ) { $out[] = [ $name, (bool) $ok, mb_substr( (string) $detail, 0, 200 ) ]; };
		if ( '' === $url || strlen( $secret ) < 32 ) {
			$add( 'Relay settings', false, 'CAST_LIVE_RELAY_URL and CAST_LIVE_RELAY_SECRET must be set in the Vault' );
			return [ 'state' => 'fail', 'checks' => $out ];
		}
		[ $hok, , $hdet ] = self::healthz();
		$add( 'Health (/healthz 200, streams 0, max ' . self::EXPECT_MAX . ')', $hok, $hdet );
		if ( ! $hok && 0 === strpos( $hdet, 'no answer' ) ) {
			return [ 'state' => 'fail', 'checks' => $out ];
		}
		// The secret: a ticket only the relay can open, naming an ingest it refuses. "does not forward"
		// is said only AFTER the ticket decrypted — a relay with another secret says "not valid".
		$probe = self::ws( $url, [ 't' => 'hello', 'mime' => 'check', 'ticket' => CastLive::seal( [ 'u' => 'rtmps://relay-check.invalid/live2/probe', 'r' => 0, 'e' => $now + 300 ], $secret ) ], 15 );
		$days = $probe['cert_to'] ? (int) floor( ( $probe['cert_to'] - $now ) / 86400 ) : -1;
		$add( 'TLS certificate', $probe['ok'] && $days >= self::CERT_MIN_DAYS,
			$probe['ok'] ? ( $probe['cert_to'] ? 'verified · valid until ' . gmdate( 'Y-m-d', $probe['cert_to'] ) . ' (' . $days . ' days)' : 'verified' ) : ( $probe['err'] ?: 'handshake failed' ) );
		$msg = is_array( $probe['msg'] ) ? (string) ( $probe['msg']['message'] ?? '' ) : '';
		$sok = $probe['ok'] && 'error' === ( $probe['msg']['t'] ?? '' ) && false !== stripos( $msg, 'does not forward' );
		$add( 'Secret (wss handshake with a signed ticket)', $sok, $sok ? 'the relay opened our ticket and refused its test ingest, as it should'
			: ( false !== stripos( $msg, 'not valid' ) ? 'the relay could not open our ticket — CAST_LIVE_RELAY_SECRET differs from the relay\'s' : ( '' !== $msg ? $msg : ( $probe['err'] ?: 'no answer' ) ) ) );
		if ( $probe['ok'] ) {
			// A cold boot can make the very first encode fall behind real time while the OS/page cache
			// settles; retry once on a selftest failure (not on a timeout or auth error) before failing.
			$st = null; $m = []; $tok = false;
			for ( $try = 0; $try < 2; $try++ ) {
				$st  = self::ws( $url, [ 't' => 'selftest', 'ticket' => CastLive::seal( [ 's' => 'selftest', 'e' => self::now() + 120 ], $secret ) ], 50 );
				$m   = is_array( $st['msg'] ) ? $st['msg'] : [];
				$tok = 'selftest' === ( $m['t'] ?? '' ) && true === ( $m['ok'] ?? null );
				if ( $tok || 'selftest' !== ( $m['t'] ?? '' ) ) { break; }
			}
			$add( 'Encode self-test (1080p30 → local RTMP)', $tok, 'selftest' === ( $m['t'] ?? '' )
				? sprintf( '%d/%d frames · encoded %ss of video in %ss · %s', (int) ( $m['frames'] ?? 0 ), (int) ( $m['expected'] ?? 0 ), (string) ( $m['seconds'] ?? '' ), (string) ( $m['encode_s'] ?? '' ), (string) ( $m['note'] ?? '' ) )
				: ( (string) ( $m['message'] ?? '' ) ?: ( $st['err'] ?: 'no answer' ) ) );
		}
		$all = ! empty( $out ) && ! in_array( false, array_column( $out, 1 ), true ) && count( $out ) >= 4;
		return [ 'state' => $all ? 'pass' : 'fail', 'checks' => $out ];
	}

	/**
	 * One WebSocket exchange over verified TLS: handshake (with our Origin), send one JSON text
	 * frame, return the first message that is not a stats line. Minimal RFC 6455 — enough for the
	 * relay's control channel; no extensions, no fragmentation from the server's short replies.
	 */
	public static function ws( $url, array $hello, $timeout ) {
		if ( is_callable( self::$ws ) ) { return call_user_func( self::$ws, $url, self::ORIGIN, $hello, $timeout ); }
		$res = [ 'ok' => false, 'msg' => null, 'err' => '', 'cert_to' => 0 ];
		$p   = wp_parse_url( (string) $url );
		if ( ! is_array( $p ) || 'wss' !== strtolower( (string) ( $p['scheme'] ?? '' ) ) || empty( $p['host'] ) ) { $res['err'] = 'the relay URL must be wss://'; return $res; }
		$host = (string) $p['host'];
		$port = (int) ( $p['port'] ?? 443 );
		$path = (string) ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
		$ssl  = [ 'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true, 'capture_peer_cert' => true ];
		$ca   = defined( 'ABSPATH' ) && defined( 'WPINC' ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : '';
		if ( '' !== $ca && is_readable( $ca ) ) { $ssl['cafile'] = $ca; }
		$ctx  = stream_context_create( [ 'ssl' => $ssl ] );
		$deadline = microtime( true ) + (float) $timeout;
		$errno = 0; $errstr = '';
		$sock = @stream_socket_client( 'ssl://' . $host . ':' . $port, $errno, $errstr, min( 10, (float) $timeout ), STREAM_CLIENT_CONNECT, $ctx );
		if ( ! $sock ) { $res['err'] = mb_substr( 'TLS connection failed: ' . ( $errstr ?: 'error ' . $errno ), 0, 200 ); return $res; }
		$params = stream_context_get_params( $sock );
		$cert   = $params['options']['ssl']['peer_certificate'] ?? null;
		if ( $cert ) { $info = openssl_x509_parse( $cert ); $res['cert_to'] = (int) ( $info['validTo_time_t'] ?? 0 ); }
		$key = base64_encode( random_bytes( 16 ) );
		fwrite( $sock, "GET $path HTTP/1.1\r\nHost: $host\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nOrigin: " . self::ORIGIN . "\r\nUser-Agent: ArtaQuest relay check\r\n\r\n" );
		$head = '';
		while ( false === strpos( $head, "\r\n\r\n" ) && microtime( true ) < $deadline && ! feof( $sock ) ) {
			stream_set_timeout( $sock, 2 );
			$chunk = fread( $sock, 1 );
			if ( false === $chunk || '' === $chunk ) {
				if ( feof( $sock ) ) { break; }
				if ( empty( stream_get_meta_data( $sock )['timed_out'] ) ) { usleep( 50000 ); }
				continue;
			}
			$head .= $chunk;
			if ( strlen( $head ) > 8192 ) { break; }
		}
		$accept = base64_encode( sha1( $key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true ) );
		if ( ! preg_match( '#^HTTP/1\.1 101#', $head ) || false === stripos( $head, $accept ) ) {
			fclose( $sock );
			$res['err'] = 'the relay refused the WebSocket: ' . mb_substr( strtok( $head, "\r\n" ) ?: 'no answer', 0, 120 );
			return $res;
		}
		$res['ok'] = true;
		$payload = (string) wp_json_encode( $hello );
		$len  = strlen( $payload );
		$mask = random_bytes( 4 );
		$frame = chr( 0x81 ) . ( $len < 126 ? chr( 0x80 | $len ) : ( $len < 65536 ? chr( 0x80 | 126 ) . pack( 'n', $len ) : chr( 0x80 | 127 ) . pack( 'J', $len ) ) ) . $mask;
		$masked = '';
		for ( $i = 0; $i < $len; $i++ ) { $masked .= $payload[ $i ] ^ $mask[ $i % 4 ]; }
		fwrite( $sock, $frame . $masked );
		$buf = '';
		$read = function ( $n ) use ( $sock, &$buf, $deadline ) {
			while ( strlen( $buf ) < $n && microtime( true ) < $deadline && ! feof( $sock ) ) {
				stream_set_timeout( $sock, 2 );
				$c = fread( $sock, 8192 );
				if ( false === $c || '' === $c ) {
					// A read timeout is not the end: over TLS, PHP 8 reports it as false. Only EOF is.
					if ( feof( $sock ) ) { break; }
					if ( empty( stream_get_meta_data( $sock )['timed_out'] ) ) { usleep( 50000 ); }
					continue;
				}
				$buf .= $c;
			}
			if ( strlen( $buf ) < $n ) { return null; }
			$out = substr( $buf, 0, $n ); $buf = (string) substr( $buf, $n ); return $out;
		};
		while ( microtime( true ) < $deadline ) {
			$h = $read( 2 );
			if ( null === $h ) { break; }
			$op = ord( $h[0] ) & 0x0f;
			$n  = ord( $h[1] ) & 0x7f;
			if ( 126 === $n ) { $x = $read( 2 ); if ( null === $x ) { break; } $n = unpack( 'n', $x )[1]; }
			elseif ( 127 === $n ) { $x = $read( 8 ); if ( null === $x ) { break; } $n = unpack( 'J', $x )[1]; }
			if ( $n > 1048576 ) { break; }
			$body = $n > 0 ? $read( $n ) : '';
			if ( null === $body ) { break; }
			if ( 0x8 === $op ) {
				if ( null === $res['msg'] && strlen( $body ) > 2 ) { $res['msg'] = [ 't' => 'close', 'message' => substr( $body, 2 ) ]; }
				break;
			}
			if ( 0x1 !== $op ) { continue; }
			$j = json_decode( $body, true );
			if ( is_array( $j ) && 'stats' !== ( $j['t'] ?? '' ) ) { $res['msg'] = $j; break; }
		}
		if ( null === $res['msg'] ) { $res['err'] = 'no answer from the relay in ' . (int) $timeout . ' s'; }
		@fclose( $sock );
		return $res;
	}

	// ── The tick ────────────────────────────────────────────────────────────

	/** WP-Cron and the outside ticker. $force = an operator's button (no 45 s gap). Returns the action. */
	public static function tick( $force = false ) {
		$now = self::now();
		if ( ! self::managed() ) { return 'unmanaged'; }
		if ( ! $force && $now - (int) ( self::state()['tick_at'] ?? 0 ) < self::MIN_GAP_S ) { return 'skip'; }
		$tok = self::lock( $now );
		if ( null === $tok ) { return 'busy'; }
		try { return self::tick_locked( $now, self::state(), (bool) $force ); } finally { self::unlock( $tok ); }
	}

	/** One run at a time across WP-Cron, the outside ticker and every operator button. A lock older than
	 *  LOCK_S is a crashed run, taken over by compare-and-swap so two late callers cannot both win.
	 *  Returns the token, or null (busy). */
	private static function lock( $now ) {
		$tok = $now . ':' . bin2hex( random_bytes( 4 ) );
		for ( $i = 0; $i < 2; $i++ ) {
			if ( self::insert_lock( $tok ) ) { return $tok; }
			$old = (string) self::read_lock();
			if ( '' === $old ) { continue; } // released between the two calls — insert again
			if ( $now - (int) $old < self::LOCK_S ) { return null; }
			return self::swap_lock( $old, $tok ) ? $tok : null;
		}
		return null;
	}

	/**
	 * Claim the lock only if nobody holds it. NOT add_option(): real WordPress checks get_option() first and
	 * then writes with INSERT … ON DUPLICATE KEY UPDATE, which overwrites a lock another run just took —
	 * both callers would "win". A plain INSERT on the unique option_name fails for the second caller
	 * (Economy::acquire_lock does the same). Returns true when this caller created the row.
	 */
	private static function insert_lock( $tok ) {
		global $wpdb;
		if ( self::has_db() ) {
			$prev = $wpdb->suppress_errors( true );
			$n    = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $tok ) );
			$wpdb->suppress_errors( $prev );
			if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::LOCK, 'options' ); wp_cache_delete( 'alloptions', 'options' ); }
			return 1 === (int) $n;
		}
		return add_option( self::LOCK, $tok, '', false ); // no database handle (the unit tests): the stub is an insert-if-absent
	}

	/** The lock's current value, read past the option cache (another process may have changed it). */
	private static function read_lock() {
		global $wpdb;
		if ( self::has_db() ) { return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); }
		return (string) get_option( self::LOCK, '' );
	}

	private static function has_db() {
		global $wpdb;
		return is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' );
	}

	private static function swap_lock( $old, $new ) {
		global $wpdb;
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) ) {
			$n = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new, self::LOCK, $old ) );
			if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::LOCK, 'options' ); wp_cache_delete( 'alloptions', 'options' ); }
			return 1 === (int) $n;
		}
		update_option( self::LOCK, $new, false ); // no database handle (the unit tests)
		return true;
	}

	private static function unlock( $tok ) {
		if ( (string) get_option( self::LOCK, '' ) === (string) $tok ) { delete_option( self::LOCK ); }
	}

	/** Run $fn under the lock; $busy is returned when somebody else holds it. */
	private static function locked( callable $fn, $busy ) {
		$tok = self::lock( self::now() );
		if ( null === $tok ) { return $busy; }
		try { return $fn(); } finally { self::unlock( $tok ); }
	}

	private static function tick_locked( $now, array $s, $force ) {
		$s['tick_at'] = $now;
		self::save( $s );
		$spans = self::spans( self::episodes( $now ) );
		$span  = self::span_at( $spans, $now );
		$power = (string) ( $s['power'] ?? 'unknown' );
		$poll  = $force || $span || (int) ( $s['hold_until'] ?? 0 ) > $now || 'deallocated' !== $power
			|| $now - (int) ( $s['power_at'] ?? 0 ) >= self::IDLE_POLL_S || self::night_due( $now, $s );
		if ( $poll ) {
			[ $p, $err ] = self::power();
			if ( '' !== $err ) {
				if ( (string) ( $s['azure_err'] ?? '' ) !== $err ) { self::log( $s, 'Azure: ' . $err ); }
				$s['azure_err'] = $err;
				self::save( $s );
				return 'azure_error';
			}
			$s['azure_err'] = '';
			if ( 'running' === $p && 'running' !== $power ) { $s['boot_at'] = $now; }
			if ( $p !== $power ) { self::log( $s, 'The VM is ' . $p . '.' ); }
			$s['power'] = $p; $s['power_at'] = $now;
		}
		$live = self::db_live( $now );
		$unsure = false;
		if ( $live ) { $s['health_unknown_since'] = 0; } // the site knows a stream is on: the silence clock starts afresh
		if ( 'running' === ( $s['power'] ?? '' ) && ! $live ) {
			[ , $streams ] = self::healthz();
			$live = $streams > 0;
			if ( $streams < 0 ) {
				// Silent /healthz on a running VM: a busy encoder can miss the 8 s timeout WHILE live, so this
				// is "maybe live" (never deallocated on it) — for an hour, after which a dead relay is not one.
				if ( empty( $s['health_unknown_since'] ) ) { $s['health_unknown_since'] = $now; }
				$unsure = $now - (int) $s['health_unknown_since'] < self::HEALTH_UNKNOWN_S;
			} else { $s['health_unknown_since'] = 0; }
		}
		if ( 'running' === ( $s['power'] ?? '' ) && ( ( $span && (int) ( $s['suppress_until'] ?? 0 ) <= $now ) || (int) ( $s['hold_until'] ?? 0 ) > $now ) ) {
			$s['needed_at'] = $now;
		}
		[ $act, $why ] = self::plan( $now, $spans, $s, $live, $unsure );
		$s['plan'] = [ $act, $why, $now ];
		switch ( $act ) {
			case 'start':
				[ $ok, $err ] = self::power_op( 'start' );
				self::log( $s, $ok ? 'Starting the VM — ' . $why . '.' : 'Could not start the VM: ' . $err );
				if ( $ok ) { $s['power'] = 'starting'; $s['restarts'] = 0; $s['restart_fails'] = 0; $s['alerted_at'] = 0; $s['alert_tries'] = 0; $s['alert_try_at'] = 0; $s['health_unknown_since'] = 0; $s['test'] = []; $s['grace_until'] = 0; }
				break;
			case 'test':
				$r = self::run_checks();
				$s['test'] = $r + [ 'at' => $now, 'checked_at' => $now, 'boot_at' => (int) ( $s['boot_at'] ?? 0 ) ];
				if ( 'fail' === $r['state'] && $now - (int) ( $s['boot_at'] ?? 0 ) < self::SETTLE_S ) { $s['test']['state'] = 'warming'; }
				self::log( $s, 'Checks: ' . $s['test']['state'] . ' — ' . self::summary( $r['checks'] ) );
				if ( 'pass' === $r['state'] ) { $s['restart_fails'] = 0; }
				break;
			case 'recheck':
				[ $hok, , $hdet ] = self::healthz();
				if ( $hok ) { $s['test']['checked_at'] = $now; }
				else { $s['test']['state'] = 'stale'; self::log( $s, 'Periodic check failed: ' . $hdet ); }
				break;
			case 'restart':
				[ $ok, $err ] = self::power_op( 'restart' );
				self::log( $s, $ok ? 'Restarting the VM — ' . $why . '.' : 'Could not restart the VM: ' . $err );
				if ( $ok ) { $s['restarts'] = (int) ( $s['restarts'] ?? 0 ) + 1; $s['restart_fails'] = 0; $s['boot_at'] = $now; $s['test'] = []; }
				else {
					// A restart Azure refused is not "the one restart": try once more next tick, then give up on it.
					$s['restart_fails'] = (int) ( $s['restart_fails'] ?? 0 ) + 1;
					if ( $s['restart_fails'] >= 2 ) { $s['restarts'] = (int) ( $s['restarts'] ?? 0 ) + 1; self::log( $s, 'Azure refused the restart twice — going on to the alert.' ); }
				}
				break;
			case 'alert':
				// "Told" only once somebody was actually emailed; a failed send is tried again (ALERT_TRIES, ALERT_RETRY_S apart).
				$sent = self::alert( $s, $spans, $now );
				$s['alert_tries'] = (int) ( $s['alert_tries'] ?? 0 ) + 1;
				$s['alert_try_at'] = $now;
				if ( '' !== $sent || $s['alert_tries'] >= self::ALERT_TRIES ) { $s['alerted_at'] = $now; }
				if ( '' === $sent && $s['alert_tries'] >= self::ALERT_TRIES ) {
					// Nobody was told and nothing will try again: say so where an operator will see it.
					$gave = 'ALERT NOT DELIVERED: the ArtaCast relay failed its pre-show checks and the alert mail failed ' . self::ALERT_TRIES . ' times — nobody was emailed. Check the relay and the mail settings now.';
					error_log( '[ArtaCast] ' . $gave );
					self::log( $s, '⚠ ' . $gave );
				} else {
					self::log( $s, 'Relay NOT ready after a restart — emailed ' . ( '' !== $sent ? $sent : 'nobody (mail failed, attempt ' . $s['alert_tries'] . ' of ' . self::ALERT_TRIES . ')' ) . '.' );
				}
				break;
			case 'deallocate':
				[ $ok, $err ] = self::power_op( 'deallocate' );
				self::log( $s, $ok ? 'Deallocating the VM — ' . $why . '.' : 'Could not deallocate the VM: ' . $err );
				if ( $ok ) {
					$s['power'] = 'deallocating'; $s['hold_until'] = 0; $s['grace_until'] = 0; $s['needed_at'] = 0; $s['test'] = []; $s['restarts'] = 0; $s['restart_fails'] = 0; $s['alert_tries'] = 0; $s['alert_try_at'] = 0; $s['health_unknown_since'] = 0;
					if ( self::night_due( $now, $s ) ) { $s['night'] = gmdate( 'Y-m-d', $now ); }
				}
				break;
			case 'grace':
				$s['grace_until'] = $now + self::GRACE_S;
				self::log( $s, 'The VM is running with nothing booked — it will be deallocated at ' . gmdate( 'H:i', $now + self::GRACE_S ) . ' UTC unless something is booked.' );
				break;
		}
		if ( self::night_due( $now, $s ) && 'running' !== ( $s['power'] ?? '' ) ) { $s['night'] = gmdate( 'Y-m-d', $now ); }
		self::save( $s );
		return $act;
	}

	private static function summary( array $checks ) {
		$bad = array_filter( $checks, function ( $c ) { return ! $c[1]; } );
		if ( ! $bad ) { return 'all ' . count( $checks ) . ' passed'; }
		return implode( '; ', array_map( function ( $c ) { return $c[0] . ': ' . $c[2]; }, $bad ) );
	}

	/** Email the operator and the hosts of the episodes in the CURRENT window. Returns who was emailed. */
	private static function alert( array $s, array $spans, $now ) {
		$span = self::span_at( $spans, $now );
		$tz   = new \DateTimeZone( 'Europe/Istanbul' );
		$to   = [ self::ALERT_TO ];
		$list = [];
		foreach ( self::episodes( $now ) as $e ) {
			// Only the episodes this window serves — not one that happens to be booked tomorrow.
			if ( ! $span || (int) $e[0] - self::LEAD_S < $span[0] || (int) $e[1] + self::TAIL_S > $span[1] ) { continue; }
			$r = class_exists( '\\AQ\\Cast' ) ? Cast::row( (int) $e[2] ) : null;
			$h = $r ? Cast::host_of( $r ) : null;
			if ( $h && ! empty( $h->user_email ) ) { $to[] = (string) $h->user_email; }
			$mid    = $r ? (int) ( $r['meet_id'] ?? 0 ) : 0;
			$list[] = '#' . (int) $e[2] . ' — ' . wp_date( 'D j M, H:i', (int) $e[0], $tz ) . ' Istanbul' . ( $mid > 0 ? ' — ' . home_url( '/meet/' . $mid ) : '' );
		}
		$to   = array_values( array_unique( array_map( 'strtolower', $to ) ) );
		$body = (int) ( $s['restart_fails'] ?? 0 ) >= 2
			? 'The ArtaCast live relay did not pass its pre-show checks, and the automatic restart was refused by Azure.'
			: 'The ArtaCast live relay did not pass its pre-show checks, even after an automatic restart.'
			. ( $list ? "\n\nEpisode" . ( count( $list ) > 1 ? 's' : '' ) . " (request number — start — meeting):\n" . implode( "\n", $list ) : '' )
			. "\n\nWhat failed:\n" . self::summary( (array) ( $s['test']['checks'] ?? [] ) )
			. "\n\nThe interview itself (the video call) does not need the relay — only the YouTube stream does. The operator can press Start relay now / Run checks now on the ArtaCast Live admin page. Go live has no manual stream key."
			. "\n\nThe checks keep running every 5 minutes; the badge in the meeting room turns green when the relay passes.";
		$sent = [];
		foreach ( $to as $addr ) {
			if ( Mailer::send( 'cast_relay_alert', $addr, [ 'head' => 'The ArtaCast live relay is not ready', 'body' => $body ] ) ) { $sent[] = $addr; }
		}
		return implode( ', ', $sent );
	}

	// ── What the host and the admin page see ────────────────────────────────

	/** The badge in the meeting room: [ state, label, at ]. state: ready · checking · off · failed · unknown · unmanaged.
	 *  "unknown" = Azure has not confirmed the VM's power state lately — a badge must not claim what it cannot see. */
	public static function badge() {
		if ( ! self::managed() ) { return [ 'state' => 'unmanaged', 'label' => '', 'at' => 0 ]; }
		$now   = self::now();
		$s     = self::state();
		$t     = isset( $s['test'] ) && is_array( $s['test'] ) ? $s['test'] : [];
		$power = (string) ( $s['power'] ?? 'unknown' );
		$st    = (string) ( $t['state'] ?? '' );
		$pat   = (int) ( $s['power_at'] ?? 0 );
		// The VM is polled on every tick while it is up or changing; an old reading means the ticker (or Azure) is not answering.
		$stale = in_array( $power, [ 'running', 'starting', 'stopping', 'deallocating' ], true ) && $now - $pat > self::STATUS_STALE_S;
		if ( 'unknown' === $power || ! empty( $s['azure_err'] ) || $stale ) {
			return [ 'state' => 'unknown', 'label' => 'Relay status unknown — Azure has not confirmed the VM' . ( $pat > 0 ? ' since ' . self::ago( $pat ) : '' ) . '; the schedule keeps trying', 'at' => $pat ];
		}
		if ( 'running' === $power && 'pass' === $st && (int) ( $t['boot_at'] ?? -1 ) === (int) ( $s['boot_at'] ?? 0 ) ) {
			return [ 'state' => 'ready', 'label' => 'Relay ready ✓ — checked ' . self::ago( (int) ( $t['checked_at'] ?? $t['at'] ?? 0 ) ), 'at' => (int) ( $t['checked_at'] ?? 0 ) ];
		}
		if ( 'running' === $power && 'fail' === $st ) {
			return [ 'state' => 'failed', 'label' => 'Relay not ready ✗ — ' . self::summary( (array) ( $t['checks'] ?? [] ) ), 'at' => (int) ( $t['at'] ?? 0 ) ];
		}
		if ( in_array( $power, [ 'running', 'starting' ], true ) ) {
			$again = 'running' === $power && in_array( $st, [ 'warming', 'stale' ], true );
			return [ 'state' => 'checking', 'label' => $again ? 'Relay checking again — the last check did not pass yet' : 'Relay starting — checks run before the show', 'at' => $pat ];
		}
		if ( (int) ( $s['suppress_until'] ?? 0 ) > $now ) {
			return [ 'state' => 'off', 'label' => 'Relay off — stopped by hand for this episode window', 'at' => $pat ];
		}
		return [ 'state' => 'off', 'label' => 'Relay off — it starts by itself 35 minutes before the booked time', 'at' => $pat ];
	}

	private static function ago( $ts ) {
		$d = max( 0, self::now() - (int) $ts );
		return $d < 90 ? 'just now' : ( $d < 5400 ? round( $d / 60 ) . ' min ago' : round( $d / 3600 ) . ' h ago' );
	}

	/** POST /aq/v1/artacast/relay/tick — the outside ticker (an Azure Logic App, every 5 minutes).
	 *  Also ticks CastLive (broadcast create retries, move/cancel sync, idle auto-end), Cast::pipeline_tick
	 *  (Kaggle finishing + automatic YouTube final upload), and AutoPublishQueue::tick (scheduled releases
	 *  & due distribution jobs) so none of them depend on visitor WP-Cron. */
	public static function rest_tick( $req ) {
		$act = self::tick( false );
		if ( class_exists( '\\AQ\\CastLive' ) && method_exists( '\\AQ\\CastLive', 'tick' ) ) {
			try { CastLive::tick(); } catch ( \Throwable $e ) {}
		}
		if ( class_exists( '\\AQ\\Cast' ) && method_exists( '\\AQ\\Cast', 'pipeline_tick' ) ) {
			try { Cast::pipeline_tick(); } catch ( \Throwable $e ) {}
		}
		if ( class_exists( '\\AQ\\AutoPublishQueue' ) && method_exists( '\\AQ\\AutoPublishQueue', 'is_enabled' ) && AutoPublishQueue::is_enabled() ) {
			$run_ap = static function () {
				AutoPublishQueue::tick( 3 );
			};
			if ( class_exists( '\\AQ\\Cron' ) && method_exists( '\\AQ\\Cron', 'guard' ) ) {
				Cron::guard( 'aq_autopublish_tick', $run_ap, 600 );
			} else {
				try { $run_ap(); } catch ( \Throwable $e ) {}
			}
		}
		return [ 'ok' => true, 'did' => $act ];
	}

	public static function cron() {
		if ( class_exists( '\\AQ\\Cron' ) ) { Cron::guard( 'aq_cast_relay_tick', function () { self::tick( false ); }, 150 ); }
		else { self::tick( false ); }
	}

	// ── Operator buttons ────────────────────────────────────────────────────

	/** "Start relay now": up for two hours (longer if an episode needs it), checks as usual.
	 *  Returns the tick's action, or 'busy' when another run holds the lock. */
	public static function start_now() {
		return self::locked( function () {
			$s = self::state();
			$s['hold_until'] = self::now() + self::HOLD_S;
			$s['suppress_until'] = 0;
			self::log( $s, 'Started by hand (kept up for 2 hours).' );
			self::save( $s );
			return self::tick_locked( self::now(), self::state(), true );
		}, 'busy' );
	}

	const BUSY_MSG = 'Another relay run is in progress — try again in a moment.';

	/** "Stop relay": deallocate now — refused while a stream is live (or while the relay is too silent to say).
	 *  Inside an episode window it stays off until that window ends (it would otherwise start again on the next tick). */
	public static function stop_now() {
		return self::locked( function () {
			$now = self::now();
			[ $p, $perr ] = self::power(); // the real state, not the last tick's
			if ( '' !== $perr ) { return [ false, 'Azure: ' . $perr ]; }
			if ( in_array( $p, [ 'deallocated', 'deallocating' ], true ) ) { return [ false, 'The VM is already ' . $p . '.' ]; }
			if ( self::db_live( $now ) ) { return [ false, 'A stream is live — end it first.' ]; }
			// Every state but 'stopped' can still be carrying a stream ('starting', 'stopping', 'unknown' included).
			if ( 'stopped' !== $p ) {
				[ , $streams ] = self::healthz();
				if ( $streams > 0 ) { return [ false, 'A stream is live — end it first.' ]; }
				if ( $streams < 0 ) { return [ false, 'The relay did not answer /healthz, so it might be live — try again in a minute (if it is really down, deallocate it in the Azure portal).' ]; }
			}
			$s    = self::state();
			$span = self::span_at( self::spans( self::episodes( $now ) ), $now );
			[ $ok, $err ] = self::power_op( 'deallocate' );
			if ( ! $ok ) { return [ false, 'Azure: ' . $err ]; }
			$s['suppress_until'] = $span ? $span[1] : 0;
			$s['hold_until'] = 0; $s['grace_until'] = 0; $s['needed_at'] = 0; $s['test'] = []; $s['restarts'] = 0; $s['restart_fails'] = 0;
			$s['alert_tries'] = 0; $s['alert_try_at'] = 0; $s['health_unknown_since'] = 0;
			$s['power'] = 'deallocating'; $s['power_at'] = $now;
			self::log( $s, 'Stopped by hand (deallocating)' . ( $span ? ' — it stays off for the rest of this episode window' : '' ) . '.' );
			self::save( $s );
			return [ true, '' ];
		}, [ false, self::BUSY_MSG ] );
	}

	/** "Run checks now" — only when the VM is running, and never while a stream is on (the self-test would steal its CPU). */
	public static function test_now() {
		return self::locked( function () {
			$now = self::now();
			$s   = self::state();
			[ $p, $err ] = self::power();
			if ( '' !== $err ) { return [ false, 'Azure: ' . $err ]; }
			if ( 'running' !== $p ) { return [ false, 'The VM is ' . $p . ' — start it first.' ]; }
			if ( self::db_live( $now ) ) { return [ false, 'A stream is live — the checks would compete with it. End it first.' ]; }
			[ , $streams ] = self::healthz();
			if ( $streams > 0 ) { return [ false, 'A stream is live — the checks would compete with it. End it first.' ]; }
			if ( $streams < 0 ) { return [ false, 'The relay did not answer /healthz, so it might be live — the checks would compete with it. Try again in a minute.' ]; }
			if ( 'running' !== ( $s['power'] ?? '' ) ) { $s['boot_at'] = $now; }
			$s['power'] = $p; $s['power_at'] = $now; $s['azure_err'] = '';
			$r = self::run_checks();
			$s['test'] = $r + [ 'at' => $now, 'checked_at' => $now, 'boot_at' => (int) ( $s['boot_at'] ?? 0 ) ];
			self::log( $s, 'Checks (by hand): ' . $r['state'] . ' — ' . self::summary( $r['checks'] ) );
			self::save( $s );
			return [ 'pass' === $r['state'], '' ];
		}, [ false, self::BUSY_MSG ] );
	}

	public static function admin_http() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', 403 ); }
		check_admin_referer( 'aq_cast_relay' );
		$do = sanitize_key( (string) ( $_POST['do'] ?? '' ) );
		$msg = 'Nothing to do.';
		if ( ! self::managed() ) { $msg = 'Set the CAST_RELAY_AZ_* keys in the Vault first.'; }
		elseif ( 'start' === $do ) {
			$a = self::start_now();
			$msg = 'busy' === $a ? self::BUSY_MSG : ( 'azure_error' === $a ? 'Azure: ' . (string) ( self::state()['azure_err'] ?? 'no answer' ) : 'Start requested (' . $a . ').' );
		}
		elseif ( 'stop' === $do ) { [ $ok, $why ] = self::stop_now(); $msg = $ok ? 'Deallocating the relay VM.' : $why; }
		elseif ( 'test' === $do ) { [ $ok, $why ] = self::test_now(); $msg = '' !== $why ? $why : ( $ok ? 'All checks passed.' : 'Some checks failed — see below.' ); }
		elseif ( 'tick' === $do ) { $a = self::tick( true ); $msg = 'busy' === $a ? self::BUSY_MSG : ( 'azure_error' === $a ? 'Azure: ' . (string) ( self::state()['azure_err'] ?? 'no answer' ) : 'Schedule evaluated: ' . $a . '.' ); }
		wp_safe_redirect( add_query_arg( [ 'page' => 'aq-cast-live', 'aq_msg' => rawurlencode( $msg ) ], admin_url( 'admin.php' ) ) . '#relay' );
		exit;
	}

	/** The admin page's section (inside CastLive::render_admin). */
	public static function render_admin() {
		$tz  = new \DateTimeZone( 'Europe/Istanbul' );
		$fmt = function ( $ts ) use ( $tz ) { return $ts > 0 ? wp_date( 'D j M H:i', (int) $ts, $tz ) : '—'; };
		echo '<h3 id="relay">Relay VM schedule (Azure)</h3>';
		if ( ! self::managed() ) {
			echo '<p>Off — set <code>CAST_RELAY_AZ_TENANT</code>, <code>CAST_RELAY_AZ_CLIENT_ID</code>, <code>CAST_RELAY_AZ_CLIENT_SECRET</code> and <code>CAST_RELAY_AZ_SUBSCRIPTION</code> in the Vault (resource group and VM default to <code>rg-artacast-relay</code> / <code>artacast-relay</code>). Until then the relay is not started or stopped automatically.</p>';
			return;
		}
		$s   = self::state();
		$now = self::now();
		$b   = self::badge();
		$t   = isset( $s['test'] ) && is_array( $s['test'] ) ? $s['test'] : [];
		$color = [ 'ready' => '#067647', 'failed' => '#b42318', 'checking' => '#b54708', 'unknown' => '#b54708', 'off' => '#475467' ][ $b['state'] ] ?? '#475467';
		echo '<p style="font-size:14px"><strong style="color:' . esc_attr( $color ) . '">' . esc_html( $b['label'] ) . '</strong></p>';
		echo '<table class="widefat striped" style="max-width:880px"><tbody>';
		echo '<tr><td>VM</td><td><code>' . esc_html( self::cfg()['rg'] . ' / ' . self::cfg()['vm'] ) . '</code> — <strong>' . esc_html( (string) ( $s['power'] ?? 'unknown' ) ) . '</strong> (seen ' . esc_html( $fmt( (int) ( $s['power_at'] ?? 0 ) ) ) . ')' . ( ! empty( $s['azure_err'] ) ? ' <span style="color:#b42318">' . esc_html( $s['azure_err'] ) . '</span>' : '' ) . '</td></tr>';
		$plan = (array) ( $s['plan'] ?? [] );
		echo '<tr><td>Last decision</td><td>' . esc_html( ( $plan[0] ?? '—' ) . ' — ' . ( $plan[1] ?? '' ) ) . ' (' . esc_html( $fmt( (int) ( $plan[2] ?? 0 ) ) ) . ')</td></tr>';
		$spans = self::spans( self::episodes( $now ) );
		$rows = array_map( function ( $v ) use ( $fmt ) { return esc_html( $fmt( $v[0] ) . ' → ' . $fmt( $v[1] ) ); }, $spans );
		echo '<tr><td>On windows (next 48 h)</td><td>' . ( $rows ? implode( '<br>', $rows ) : 'none booked' ) . '</td></tr>';
		if ( (int) ( $s['hold_until'] ?? 0 ) > $now ) { echo '<tr><td>Started by hand</td><td>kept up until ' . esc_html( $fmt( (int) $s['hold_until'] ) ) . '</td></tr>'; }
		if ( (int) ( $s['suppress_until'] ?? 0 ) > $now ) { echo '<tr><td>Stopped by hand</td><td>stays off until ' . esc_html( $fmt( (int) $s['suppress_until'] ) ) . '</td></tr>'; }
		echo '</tbody></table>';
		if ( ! empty( $t['checks'] ) ) {
			echo '<p><strong>Checks</strong> (' . esc_html( $fmt( (int) ( $t['at'] ?? 0 ) ) ) . ', ' . esc_html( (string) ( $t['state'] ?? '' ) ) . ')</p><table class="widefat striped" style="max-width:880px"><tbody>';
			foreach ( (array) $t['checks'] as $c ) { echo '<tr><td>' . ( $c[1] ? '✅' : '❌' ) . ' ' . esc_html( (string) $c[0] ) . '</td><td>' . esc_html( (string) $c[2] ) . '</td></tr>'; }
			echo '</tbody></table>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:10px 0"><input type="hidden" name="action" value="aq_cast_relay">' . wp_nonce_field( 'aq_cast_relay', '_wpnonce', true, false );
		echo '<button class="button button-primary" name="do" value="start">Start relay now</button> ';
		echo '<button class="button" name="do" value="test">Run checks now</button> ';
		echo '<button class="button" name="do" value="stop" onclick="return confirm(\'Deallocate the relay VM now?\')">Stop relay</button> ';
		echo '<button class="button" name="do" value="tick">Evaluate schedule</button></form>';
		$log = array_reverse( (array) ( $s['log'] ?? [] ) );
		if ( $log ) {
			echo '<details><summary>Recent events</summary><ul style="margin-left:1em">';
			foreach ( array_slice( $log, 0, 20 ) as $l ) { echo '<li>' . esc_html( $fmt( (int) $l[0] ) . ' — ' . (string) $l[1] ) . '</li>'; }
			echo '</ul></details>';
		}
		echo '<p class="description">Starts 35 minutes before each booked episode, checks the relay (health, TLS, secret, a real-time encode), restarts it once and emails the host + ' . esc_html( self::ALERT_TO ) . ' if it still fails, and deallocates it 30 minutes after the booked end — never while a stream is live. A nightly pass at 03:00 deallocates anything left on. Ticked by WP-Cron and by an Azure Logic App every 5 minutes.</p>';
	}
}
