<?php
/**
 * Standalone unit tests for AQ\Cron (overlap lock, error isolation, job stats).
 *
 * No WordPress, no database, no network: stubs only get_option(), update_option(),
 * delete_option() over in-memory arrays and AQ\error_log().
 *
 *   php wp-content/plugins/aquest/tools/test-cron.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	function error_log( $message ) {
		$GLOBALS['T_LOGS'][] = (string) $message;
		return true;
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}

	$GLOBALS['T_OPTS']         = [];
	$GLOBALS['T_AUTOLOADS']    = [];
	$GLOBALS['T_DELETED']      = [];
	$GLOBALS['T_LOGS']         = [];
	$GLOBALS['T_UPDATE_THROW'] = null;

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTS'] ) ? $GLOBALS['T_OPTS'][ $name ] : $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		if ( null !== $GLOBALS['T_UPDATE_THROW'] && $name === $GLOBALS['T_UPDATE_THROW'] ) {
			throw new \RuntimeException( 'simulated update_option failure for ' . $name );
		}
		$GLOBALS['T_OPTS'][ $name ]      = $value;
		$GLOBALS['T_AUTOLOADS'][ $name ] = $autoload;
		return true;
	}

	function delete_option( $name ) {
		$GLOBALS['T_DELETED'][] = $name;
		unset( $GLOBALS['T_OPTS'][ $name ] );
		return true;
	}

	require_once dirname( __DIR__ ) . '/src/Cron.php';

	use AQ\Cron;

	$passes = 0;
	$fails  = 0;
	$ok     = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$reset = static function () {
		$GLOBALS['T_OPTS']         = [];
		$GLOBALS['T_AUTOLOADS']    = [];
		$GLOBALS['T_DELETED']      = [];
		$GLOBALS['T_LOGS']         = [];
		$GLOBALS['T_UPDATE_THROW'] = null;
	};

	$call_record = static function ( $key, $ms, $err, $skipped ) {
		$m = new \ReflectionMethod( Cron::class, 'record' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invokeArgs( null, [ $key, $ms, $err, $skipped ] );
	};

	// ── 1. Constant & basic guard() success path ──────────────────────────────
	$ok( Cron::STATS_OPT === 'aq_cron_stats', 'STATS_OPT constant is aq_cron_stats' );

	$reset();
	$runs          = 0;
	$lock_in_cb    = null;
	$t_before      = time();
	Cron::guard( 'sample_job', function () use ( &$runs, &$lock_in_cb ) {
		$runs++;
		$lock_in_cb = $GLOBALS['T_OPTS']['aq_cron_lock_sample_job'] ?? null;
	} );
	$t_after = time();
	$stats   = Cron::stats();
	$entry   = $stats['sample_job'] ?? null;

	$ok( $runs === 1, 'guard() invokes the callback once on unlocked job' );
	$ok(
		is_int( $lock_in_cb ) && $lock_in_cb >= $t_before && $lock_in_cb <= $t_after,
		'guard() writes current timestamp to lock option while callback is running'
	);
	$ok(
		! array_key_exists( 'aq_cron_lock_sample_job', $GLOBALS['T_OPTS'] )
		&& in_array( 'aq_cron_lock_sample_job', $GLOBALS['T_DELETED'], true ),
		'guard() deletes the lock option after callback completes'
	);
	$ok(
		false === ( $GLOBALS['T_AUTOLOADS']['aq_cron_lock_sample_job'] ?? null )
		&& false === ( $GLOBALS['T_AUTOLOADS'][ Cron::STATS_OPT ] ?? null ),
		'guard() writes lock and stats options with autoload=false'
	);
	$ok(
		is_array( $entry )
		&& 1 === $entry['ok']
		&& 0 === $entry['fail']
		&& 0 === $entry['skip']
		&& '' === $entry['err']
		&& is_int( $entry['at'] ) && $entry['at'] >= $t_before && $entry['at'] <= $t_after
		&& is_int( $entry['ms'] ) && $entry['ms'] >= 0,
		'guard() records ok=1, fail=0, skip=0, empty err, valid at timestamp, and non-negative ms'
	);
	$ok( [] === $GLOBALS['T_LOGS'], 'guard() emits no error_log entry on success' );

	// Second run increments ok to 2.
	Cron::guard( 'sample_job', function () use ( &$runs ) {
		$runs++;
	} );
	$entry2 = Cron::stats()['sample_job'] ?? [];
	$ok(
		2 === $runs && 2 === ( $entry2['ok'] ?? null ) && 0 === ( $entry2['fail'] ?? null ) && 0 === ( $entry2['skip'] ?? null ) && '' === ( $entry2['err'] ?? null ),
		'second guard() run increments ok to 2 and keeps fail/skip at 0'
	);

	// ── 2. Overlap lock: held < TTL skips, re-entrant skips, stale >= TTL runs ─
	$reset();
	$now        = time();
	$fresh_lock = $now - 10;
	$GLOBALS['T_OPTS']['aq_cron_lock_slow_job'] = $fresh_lock;
	$skipped_runs = 0;
	Cron::guard( 'slow_job', function () use ( &$skipped_runs ) {
		$skipped_runs++;
	}, 60 );

	$slow_stats = Cron::stats()['slow_job'] ?? null;
	$ok( 0 === $skipped_runs, 'held lock younger than TTL skips the callback' );
	$ok(
		( $GLOBALS['T_OPTS']['aq_cron_lock_slow_job'] ?? null ) === $fresh_lock
		&& [] === $GLOBALS['T_DELETED'],
		'skipped run leaves the active lock untouched and does not delete it'
	);
	$ok(
		is_array( $slow_stats )
		&& 0 === $slow_stats['ok']
		&& 0 === $slow_stats['fail']
		&& 1 === $slow_stats['skip']
		&& ! array_key_exists( 'at', $slow_stats )
		&& ! array_key_exists( 'ms', $slow_stats )
		&& ! array_key_exists( 'err', $slow_stats ),
		'skipped run on a new job records skip=1 only (ok=0, fail=0, no at/ms/err)'
	);

	// Skip after a prior ok run preserves prior at/ms/err/ok/fail and only bumps skip.
	$reset();
	$GLOBALS['T_OPTS'][ Cron::STATS_OPT ] = [
		'steady_job' => [ 'ok' => 4, 'fail' => 1, 'skip' => 2, 'at' => 1700000000, 'ms' => 42, 'err' => 'prev' ],
	];
	$GLOBALS['T_OPTS']['aq_cron_lock_steady_job'] = time() - 5;
	Cron::guard( 'steady_job', function () use ( &$skipped_runs ) {
		$skipped_runs++;
	}, 60 );
	$steady = Cron::stats()['steady_job'] ?? [];
	$ok(
		0 === $skipped_runs
		&& 4 === $steady['ok']
		&& 1 === $steady['fail']
		&& 3 === $steady['skip']
		&& 1700000000 === $steady['at']
		&& 42 === $steady['ms']
		&& 'prev' === $steady['err'],
		'skipped run after prior runs increments skip only and preserves ok/fail/at/ms/err'
	);

	// Re-entrant overlap: inner guard() while outer is running skips without clearing outer lock.
	$reset();
	$outer_runs = 0;
	$inner_runs = 0;
	$lock_after_inner = null;
	Cron::guard( 'reentrant_job', function () use ( &$outer_runs, &$inner_runs, &$lock_after_inner ) {
		$outer_runs++;
		Cron::guard( 'reentrant_job', function () use ( &$inner_runs ) {
			$inner_runs++;
		}, 1800 );
		$lock_after_inner = $GLOBALS['T_OPTS']['aq_cron_lock_reentrant_job'] ?? null;
	}, 1800 );
	$re_stats = Cron::stats()['reentrant_job'] ?? [];
	$ok(
		1 === $outer_runs
		&& 0 === $inner_runs
		&& is_int( $lock_after_inner )
		&& ! array_key_exists( 'aq_cron_lock_reentrant_job', $GLOBALS['T_OPTS'] )
		&& 1 === ( $re_stats['ok'] ?? null )
		&& 1 === ( $re_stats['skip'] ?? null ),
		're-entrant guard() skips inner call, keeps outer lock intact, and records skip=1 + ok=1'
	);

	// Stale lock strictly older than TTL runs the job and deletes the lock.
	$reset();
	$GLOBALS['T_OPTS']['aq_cron_lock_stale_job'] = time() - 120;
	$stale_runs = 0;
	Cron::guard( 'stale_job', function () use ( &$stale_runs ) {
		$stale_runs++;
	}, 60 );
	$stale_stats = Cron::stats()['stale_job'] ?? [];
	$ok(
		1 === $stale_runs
		&& ! array_key_exists( 'aq_cron_lock_stale_job', $GLOBALS['T_OPTS'] )
		&& 1 === ( $stale_stats['ok'] ?? null )
		&& 0 === ( $stale_stats['skip'] ?? null ),
		'lock older than TTL (120s > 60s) is treated as stale and runs the job'
	);

	// Exact TTL boundary ($now - $held === $ttl is NOT < $ttl) also runs the job.
	$reset();
	$GLOBALS['T_OPTS']['aq_cron_lock_edge_job'] = time() - 60;
	$edge_runs = 0;
	Cron::guard( 'edge_job', function () use ( &$edge_runs ) {
		$edge_runs++;
	}, 60 );
	$ok(
		1 === $edge_runs
		&& ! array_key_exists( 'aq_cron_lock_edge_job', $GLOBALS['T_OPTS'] )
		&& 1 === ( Cron::stats()['edge_job']['ok'] ?? null ),
		'lock exactly at TTL boundary ($now - $held === $ttl) runs the job'
	);

	// Zero-value lock option does not block execution.
	$reset();
	$GLOBALS['T_OPTS']['aq_cron_lock_zero_job'] = 0;
	$zero_runs = 0;
	Cron::guard( 'zero_job', function () use ( &$zero_runs ) {
		$zero_runs++;
	}, 60 );
	$ok( 1 === $zero_runs && 1 === ( Cron::stats()['zero_job']['ok'] ?? null ), 'zero lock timestamp does not skip the job' );

	// ── 3. Error isolation: Throwable caught, lock removed, fail +1, err saved ─
	$reset();
	$threw = false;
	try {
		Cron::guard( 'flaky_job', function () {
			throw new \RuntimeException( 'upstream timeout 504' );
		} );
	} catch ( \Throwable $e ) {
		$threw = true;
	}
	$flaky = Cron::stats()['flaky_job'] ?? [];
	$ok( false === $threw, 'guard() catches RuntimeException and does not rethrow' );
	$ok(
		! array_key_exists( 'aq_cron_lock_flaky_job', $GLOBALS['T_OPTS'] )
		&& in_array( 'aq_cron_lock_flaky_job', $GLOBALS['T_DELETED'], true ),
		'guard() deletes lock even when callback throws'
	);
	$ok(
		0 === ( $flaky['ok'] ?? null )
		&& 1 === ( $flaky['fail'] ?? null )
		&& 0 === ( $flaky['skip'] ?? null )
		&& 'upstream timeout 504' === ( $flaky['err'] ?? null )
		&& is_int( $flaky['at'] ?? null )
		&& is_int( $flaky['ms'] ?? null ) && $flaky['ms'] >= 0,
		'throwing callback records fail=1, err message, at, and ms'
	);
	$ok(
		[ '[aq_cron] flaky_job failed: upstream timeout 504' ] === $GLOBALS['T_LOGS'],
		'throwing callback logs "[aq_cron] <key> failed: <message>" via error_log'
	);

	// Also catches PHP \Error (not just \Exception).
	$threw_err = false;
	try {
		Cron::guard( 'flaky_job', function () {
			throw new \Error( 'fatal type error' );
		} );
	} catch ( \Throwable $e ) {
		$threw_err = true;
	}
	$flaky2 = Cron::stats()['flaky_job'] ?? [];
	$ok(
		false === $threw_err
		&& ! array_key_exists( 'aq_cron_lock_flaky_job', $GLOBALS['T_OPTS'] )
		&& 2 === ( $flaky2['fail'] ?? null )
		&& 'fatal type error' === ( $flaky2['err'] ?? null )
		&& '[aq_cron] flaky_job failed: fatal type error' === ( $GLOBALS['T_LOGS'][1] ?? null ),
		'guard() catches PHP Error (Throwable), increments fail to 2, removes lock, and logs'
	);

	// Subsequent success clears err back to '' while preserving historical fail count.
	Cron::guard( 'flaky_job', function () {} );
	$flaky3 = Cron::stats()['flaky_job'] ?? [];
	$ok(
		1 === ( $flaky3['ok'] ?? null ) && 2 === ( $flaky3['fail'] ?? null ) && '' === ( $flaky3['err'] ?? null ),
		'subsequent successful run increments ok, preserves fail count, and clears err'
	);

	// ── 4. Lock key sanitising ────────────────────────────────────────────────
	$reset();
	$raw_key          = 'Aq_Video:Sync/Daily-Job! 2026';
	$expected_lock    = 'aq_cron_lock_aq_video_sync_daily_job__2026';
	$seen_lock_keys   = [];
	Cron::guard( $raw_key, function () use ( &$seen_lock_keys ) {
		foreach ( array_keys( $GLOBALS['T_OPTS'] ) as $k ) {
			if ( 0 === strpos( $k, 'aq_cron_lock_' ) ) {
				$seen_lock_keys[] = $k;
			}
		}
	} );
	$ok(
		[ $expected_lock ] === $seen_lock_keys
		&& in_array( $expected_lock, $GLOBALS['T_DELETED'], true )
		&& ! array_key_exists( $expected_lock, $GLOBALS['T_OPTS'] ),
		'lock key sanitises capitals and punctuation to aq_cron_lock_ + lowercase [a-z0-9_]'
	);
	$ok(
		isset( Cron::stats()[ $raw_key ] ) && 1 === Cron::stats()[ $raw_key ]['ok'],
		'stats map preserves the original unsanitised job key'
	);

	// Real colon-scoped job key pattern (e.g. aq_season_reset:challenges).
	$reset();
	$colon_lock = '';
	Cron::guard( 'aq_season_reset:challenges', function () use ( &$colon_lock ) {
		foreach ( array_keys( $GLOBALS['T_OPTS'] ) as $k ) {
			if ( 0 === strpos( $k, 'aq_cron_lock_' ) ) {
				$colon_lock = $k;
			}
		}
	} );
	$ok(
		'aq_cron_lock_aq_season_reset_challenges' === $colon_lock
		&& isset( Cron::stats()['aq_season_reset:challenges'] ),
		'colon-scoped key sanitises ":" to "_" in lock name while keeping ":" in stats key'
	);

	// Keys that sanitise to the same lock share overlap protection.
	$reset();
	$GLOBALS['T_OPTS']['aq_cron_lock_job_a'] = time() - 5;
	$collided_runs = 0;
	Cron::guard( 'Job-A', function () use ( &$collided_runs ) {
		$collided_runs++;
	}, 60 );
	$ok(
		0 === $collided_runs && 1 === ( Cron::stats()['Job-A']['skip'] ?? null ),
		'pre-held sanitised lock aq_cron_lock_job_a skips mixed-case/punctuated key Job-A'
	);

	// ── 5. stats() & record() recovery on missing / non-array stored values ───
	$reset();
	$ok( [] === Cron::stats(), 'stats() returns [] when aq_cron_stats option is missing' );

	foreach ( [
		'string' => 'corrupt',
		'int'    => 42,
		'null'   => null,
		'bool'   => false,
		'object' => new \stdClass(),
	] as $kind => $bad_val ) {
		$GLOBALS['T_OPTS'][ Cron::STATS_OPT ] = $bad_val;
		$ok( [] === Cron::stats(), "stats() returns [] when stored option is $kind" );
	}

	// Valid array returned verbatim by stats().
	$valid_map = [ 'job_x' => [ 'ok' => 3, 'fail' => 0, 'skip' => 1, 'at' => 1700000001, 'ms' => 15, 'err' => '' ] ];
	$GLOBALS['T_OPTS'][ Cron::STATS_OPT ] = $valid_map;
	$ok( $valid_map === Cron::stats(), 'stats() returns valid stored stats array verbatim' );

	// record() recovers from a non-array stored option (via ReflectionMethod and via guard()).
	$reset();
	$GLOBALS['T_OPTS'][ Cron::STATS_OPT ] = 'not-an-array';
	$call_record( 'recovered_direct', 12, '', false );
	$rec_direct = Cron::stats();
	$ok(
		is_array( $rec_direct )
		&& 1 === count( $rec_direct )
		&& 1 === ( $rec_direct['recovered_direct']['ok'] ?? null )
		&& 12 === ( $rec_direct['recovered_direct']['ms'] ?? null )
		&& '' === ( $rec_direct['recovered_direct']['err'] ?? null ),
		'record() recovers cleanly from a non-array aq_cron_stats option'
	);

	$reset();
	$GLOBALS['T_OPTS'][ Cron::STATS_OPT ] = 999;
	Cron::guard( 'recovered_guard', function () {} );
	$rec_guard = Cron::stats();
	$ok(
		1 === ( $rec_guard['recovered_guard']['ok'] ?? null )
		&& ! array_key_exists( 'aq_cron_lock_recovered_guard', $GLOBALS['T_OPTS'] ),
		'guard() recovers cleanly when aq_cron_stats holds a non-array integer'
	);

	// record() recovers from a non-array per-job entry while keeping sibling jobs intact.
	$reset();
	$GLOBALS['T_OPTS'][ Cron::STATS_OPT ] = [
		'corrupt_job' => 'broken-entry',
		'sibling_job' => [ 'ok' => 7, 'fail' => 0, 'skip' => 0, 'at' => 1700000010, 'ms' => 5, 'err' => '' ],
	];
	$call_record( 'corrupt_job', 25, 'boom', false );
	$rec_sub = Cron::stats();
	$ok(
		0 === ( $rec_sub['corrupt_job']['ok'] ?? null )
		&& 1 === ( $rec_sub['corrupt_job']['fail'] ?? null )
		&& 25 === ( $rec_sub['corrupt_job']['ms'] ?? null )
		&& 'boom' === ( $rec_sub['corrupt_job']['err'] ?? null )
		&& 7 === ( $rec_sub['sibling_job']['ok'] ?? null ),
		'record() resets a corrupt per-job entry while preserving sibling jobs'
	);

	// record() swallows its own storage exceptions so guard() still finishes and deletes the lock.
	$reset();
	$GLOBALS['T_UPDATE_THROW'] = Cron::STATS_OPT;
	$obs_threw = false;
	$obs_runs  = 0;
	try {
		Cron::guard( 'obs_fail_job', function () use ( &$obs_runs ) {
			$obs_runs++;
		} );
	} catch ( \Throwable $e ) {
		$obs_threw = true;
	}
	$ok(
		false === $obs_threw
		&& 1 === $obs_runs
		&& ! array_key_exists( 'aq_cron_lock_obs_fail_job', $GLOBALS['T_OPTS'] )
		&& in_array( 'aq_cron_lock_obs_fail_job', $GLOBALS['T_DELETED'], true ),
		'record() swallows update_option failures and guard() still removes the lock'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
