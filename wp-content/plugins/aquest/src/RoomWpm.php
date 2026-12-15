<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Server-side 60 s combined-speech WPM engine for room calls (ART-W1).
 *
 * Dual-ingest, single server algorithm (no PHP-FPM SSE):
 *   - POST /aq/v1/rooms/{id}/wpm-push  ('cast_relay' Bearer auth): stores authoritative relay
 *     snapshot and sets relay_active_until = now + STALE_MS (5 s).
 *   - POST /aq/v1/rooms/{id}/wpm-words ('user' + Rooms::is_member): accepts { seq, words, ts_ms, session? }
 *     from browsers when the relay VM is deallocated. Stamps server arrival time (clamping/ignoring
 *     client ts_ms), deduplicates by (uid, session, seq), enforces words cap (0..100), and is a no-op while
 *     relay_active_until > now.
 *   - GET  /aq/v1/rooms/{id}/wpm       ('user' + Rooms::is_member): returns latest snapshot
 *     { mean, std, meanZone, stdZone, bins, ts } for 1.5 s short-polling.
 *
 * Browser limitation note (for ART-W2):
 *   When the relay VM is deallocated, Firefox and Safari have no Web SpeechRecognition API, so a
 *   Firefox/Safari-only speaker cannot contribute words to wpm-words; those browsers only DISPLAY
 *   the server meter. When relay /room-audio is active, relay ASR hears all participants.
 */
final class RoomWpm {

	/** Byte-parity mirror of shared/wpm-constants.json (verified by tools/test-room-wpm.php). */
	const CONSTANTS = [
		'WINDOW_MS'          => 60000,
		'NEEDLE_WINDOW_S'    => 30,
		'DISPLAY_DELAY_S'    => 2,
		'WARMUP_SPEED_S'     => 30,
		'WARMUP_ACCEL_S'     => 40,
		'BIN_MS'             => 10000,
		'BINS'               => 6,
		'DENOM_FLOOR_MS'     => 4000,
		'MEAN_TARGET'        => 150,
		'MEAN_GREEN_MIN'     => 120,
		'MEAN_GREEN_MAX'     => 180,
		'STD_TARGET'         => 27,
		'STD_GREEN_MIN'      => 24,
		'STD_GREEN_MAX'      => 32,
		'ACCEL_CALM_MAX'     => 1,
		'ACCEL_ALERT_MIN'    => 2.5,
		'ACCEL_ALERT_HOLD_S' => 3,
		'STALE_MS'           => 5000,
		'PUSH_MS'            => 1500,
	];

	const MAX_WORDS_PER_POST = 100;
	const MAX_USERS_TRACKED  = 64;
	const STATE_TTL_S        = 180;

	/** Clock hook for deterministic tests; defaults to server microtime(true) * 1000. */
	public static $clock_ms = null;

	private static function now_ms() {
		if ( is_callable( self::$clock_ms ) ) {
			return (int) round( (float) call_user_func( self::$clock_ms ) );
		}
		return (int) round( microtime( true ) * 1000.0 );
	}

	private static function state_key( $rid ) {
		return 'aq_room_wpm_' . (int) $rid;
	}

	private static function with_lock( $rid, callable $fn ) {
		$lock = 'wpm_r_' . (int) $rid;
		$got  = false;
		for ( $i = 0; $i < 8 && ! $got; $i++ ) {
			$got = Economy::acquire_lock( $lock, 5 );
			if ( ! $got ) { usleep( 15000 ); }
		}
		if ( ! $got ) {
			return Rest::err( 'busy', 'Try again shortly.', 503 );
		}
		try {
			return $fn();
		} finally {
			if ( method_exists( Economy::class, 'release_lock' ) ) {
				Economy::release_lock( $lock );
			}
		}
	}

	private static function load_state( $rid ) {
		$st = get_transient( self::state_key( $rid ) );
		if ( ! is_array( $st ) ) {
			return [
				'started_at'         => null,
				'first_bucket'       => null,
				'samples'            => [],
				'buckets'            => [],
				'last_seq'           => [],
				'relay_active_until' => 0,
				'relay_snapshot'     => null,
			];
		}
		return $st;
	}

	private static function save_state( $rid, array $st ) {
		set_transient( self::state_key( $rid ), $st, self::STATE_TTL_S );
	}

	public static function mean_zone( $mean ) {
		if ( ! is_numeric( $mean ) || $mean <= 0 ) { return 'idle'; }
		if ( $mean < self::CONSTANTS['MEAN_GREEN_MIN'] ) { return 'low'; }
		if ( $mean <= self::CONSTANTS['MEAN_GREEN_MAX'] ) { return 'green'; }
		return 'high';
	}

	public static function std_zone( $std ) {
		if ( $std === null || ! is_numeric( $std ) ) { return 'idle'; }
		if ( $std < self::CONSTANTS['STD_GREEN_MIN'] ) { return 'low'; }
		if ( $std <= self::CONSTANTS['STD_GREEN_MAX'] ) { return 'green'; }
		return 'high';
	}

	public static function prune_state( array &$st, $now_ms ) {
		$cutoff = $now_ms - self::CONSTANTS['WINDOW_MS'];
		if ( ! empty( $st['samples'] ) ) {
			$kept = [];
			foreach ( $st['samples'] as $s ) {
				if ( isset( $s['at'] ) && $s['at'] >= $cutoff ) {
					$kept[] = $s;
				}
			}
			$st['samples'] = $kept;
		}
		$min_b = (int) floor( $now_ms / self::CONSTANTS['BIN_MS'] ) - self::CONSTANTS['BINS'] - 2;
		if ( ! empty( $st['buckets'] ) ) {
			foreach ( array_keys( $st['buckets'] ) as $bk ) {
				if ( (int) $bk < $min_b ) {
					unset( $st['buckets'][ $bk ] );
				}
			}
		}
		if ( isset( $st['last_seq'] ) && count( $st['last_seq'] ) > self::MAX_USERS_TRACKED ) {
			$st['last_seq'] = array_slice( $st['last_seq'], -self::MAX_USERS_TRACKED, null, true );
		}
	}

	public static function add_words_to_state( array &$st, $words, $at_ms ) {
		$w = (int) $words;
		if ( $w <= 0 ) { return; }
		if ( $st['started_at'] === null ) {
			$st['started_at'] = $at_ms;
		}
		$b = (int) floor( $at_ms / self::CONSTANTS['BIN_MS'] );
		if ( $st['first_bucket'] === null || $b < $st['first_bucket'] ) {
			$st['first_bucket'] = $b;
		}
		$st['samples'][] = [ 'at' => $at_ms, 'w' => $w ];
		$st['buckets'][ $b ] = (int) ( $st['buckets'][ $b ] ?? 0 ) + $w;
		self::prune_state( $st, $at_ms );
	}

	public static function compute_snapshot( array &$st, $now_ms ) {
		self::prune_state( $st, $now_ms );
		if ( $st['started_at'] === null ) {
			return [
				'mean'     => 0,
				'std'      => null,
				'meanZone' => 'idle',
				'stdZone'  => 'idle',
				'bins'     => [],
				'ts'       => (int) round( $now_ms ),
			];
		}
		$window_words = 0;
		foreach ( $st['samples'] as $s ) {
			$window_words += (int) $s['w'];
		}
		$elapsed = min(
			self::CONSTANTS['WINDOW_MS'],
			max( self::CONSTANTS['DENOM_FLOOR_MS'], $now_ms - $st['started_at'] )
		);
		$mean = $window_words > 0 ? max( 0, (int) round( ( $window_words * 60000.0 ) / $elapsed ) ) : 0;

		$cur_b = (int) floor( $now_ms / self::CONSTANTS['BIN_MS'] );
		$bins  = [];
		if ( $st['first_bucket'] !== null && $cur_b > $st['first_bucket'] ) {
			$start_b = max( $st['first_bucket'], $cur_b - self::CONSTANTS['BINS'] );
			$mult    = 60000.0 / self::CONSTANTS['BIN_MS'];
			for ( $b = $start_b; $b < $cur_b; $b++ ) {
				$bins[] = (int) round( ( (int) ( $st['buckets'][ $b ] ?? 0 ) ) * $mult );
			}
		}

		$std = null;
		$n   = count( $bins );
		if ( $n >= 2 ) {
			$avg = array_sum( $bins ) / $n;
			$sq  = 0.0;
			foreach ( $bins as $v ) {
				$d   = $v - $avg;
				$sq += $d * $d;
			}
			$std = round( sqrt( $sq / ( $n - 1 ) ), 1 );
		}

		return [
			'mean'     => $mean,
			'std'      => $std,
			'meanZone' => self::mean_zone( $mean ),
			'stdZone'  => self::std_zone( $std ),
			'bins'     => $bins,
			'ts'       => (int) round( $now_ms ),
		];
	}

	/** POST /aq/v1/rooms/{id}/wpm-push ('cast_relay' auth). */
	public static function push( $req ) {
		$rid = Rest::pint( $req, 'id', 0 );
		if ( $rid <= 0 ) { return Rest::err( 'bad_request', 'Invalid room id.', 400 ); }
		$now = self::now_ms();
		$mean = max( 0, Rest::pint( $req, 'mean', 0 ) );
		$raw_std = Rest::p( $req, 'std', null );
		$std = ( $raw_std === null || $raw_std === '' ) ? null : round( (float) $raw_std, 1 );
		$raw_bins = Rest::p( $req, 'bins', [] );
		$bins = [];
		if ( is_array( $raw_bins ) ) {
			foreach ( array_slice( $raw_bins, 0, self::CONSTANTS['BINS'] ) as $b ) {
				$bins[] = max( 0, (int) round( (float) $b ) );
			}
		}
		$snap = [
			'mean'     => $mean,
			'std'      => $std,
			'meanZone' => self::mean_zone( $mean ),
			'stdZone'  => self::std_zone( $std ),
			'bins'     => $bins,
			'ts'       => $now,
			'relay'    => true,
		];
		return self::with_lock( $rid, function () use ( $rid, $now, $snap ) {
			$st = self::load_state( $rid );
			$st['relay_active_until'] = $now + self::CONSTANTS['STALE_MS'];
			$st['relay_snapshot']     = $snap;
			self::save_state( $rid, $st );
			return [ 'ok' => true, 'relay_active_until' => $st['relay_active_until'] ];
		} );
	}

	/** POST /aq/v1/rooms/{id}/wpm-words ('user' auth + Rooms::is_member). */
	public static function words( $req ) {
		$uid = Rest::uid();
		$rid = Rest::pint( $req, 'id', 0 );
		if ( $rid <= 0 || ! Rooms::is_member( $rid, $uid ) ) {
			return Rest::err( 'not_found', 'No such room.', 404 );
		}
		if ( Rest::throttle( 'aq_wpm_words_' . $rid . '_' . $uid, 60, 60 ) ) {
			return Rest::err( 'rate_limited', 'Slow down', 429 );
		}
		$raw_seq   = Rest::p( $req, 'seq', null );
		$raw_words = Rest::p( $req, 'words', null );
		if ( ! is_numeric( $raw_seq ) || (int) $raw_seq < 1 || (string) (int) $raw_seq !== (string) $raw_seq ) {
			return Rest::err( 'bad_seq', 'Valid positive integer seq required.', 400 );
		}
		if ( ! is_numeric( $raw_words ) || (float) $raw_words < 0 || (float) $raw_words > self::MAX_WORDS_PER_POST || floor( (float) $raw_words ) !== (float) $raw_words ) {
			return Rest::err( 'bad_words', 'words must be an integer between 0 and ' . self::MAX_WORDS_PER_POST . '.', 400 );
		}
		$seq   = (int) $raw_seq;
		$words = (int) $raw_words;
		// Server arrival time is authoritative; client ts_ms is intentionally ignored so skewed clocks cannot mis-bucket words.
		$now = self::now_ms();
		$raw_session = Rest::p( $req, 'session', '' );
		if ( ! is_scalar( $raw_session ) ) {
			return Rest::err( 'bad_session', 'session must be a scalar value.', 400 );
		}
		$session     = preg_replace( '/[^A-Za-z0-9_.-]/', '', substr( (string) $raw_session, 0, 32 ) );
		$dedup_key   = $session !== '' ? ( $uid . ':' . $session ) : (string) $uid;

		return self::with_lock( $rid, function () use ( $rid, $dedup_key, $seq, $words, $now ) {
			$st = self::load_state( $rid );
			if ( (int) ( $st['relay_active_until'] ?? 0 ) > $now ) {
				return [ 'ok' => true, 'ignored' => 'relay_active' ];
			}
			$prev_seq = (int) ( $st['last_seq'][ $dedup_key ] ?? 0 );
			if ( $seq <= $prev_seq ) {
				return [ 'ok' => true, 'ignored' => 'duplicate_seq' ];
			}
			$st['last_seq'][ $dedup_key ] = $seq;
			self::add_words_to_state( $st, $words, $now );
			$snap = self::compute_snapshot( $st, $now );
			self::save_state( $rid, $st );
			return [ 'ok' => true, 'snapshot' => $snap ];
		} );
	}

	/** GET /aq/v1/rooms/{id}/wpm ('user' auth + Rooms::is_member). */
	public static function snapshot( $req ) {
		$uid = Rest::uid();
		$rid = Rest::pint( $req, 'id', 0 );
		if ( $rid <= 0 || ! Rooms::is_member( $rid, $uid ) ) {
			return Rest::err( 'not_found', 'No such room.', 404 );
		}
		$now = self::now_ms();
		$st  = self::load_state( $rid );
		if ( (int) ( $st['relay_active_until'] ?? 0 ) > $now && is_array( $st['relay_snapshot'] ) ) {
			return $st['relay_snapshot'];
		}
		$snap = self::compute_snapshot( $st, $now );
		$snap['relay'] = false;
		return $snap;
	}
}
