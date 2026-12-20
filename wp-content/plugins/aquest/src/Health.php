<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Platform-wide health checks — "is the app the browser gets the app we built?"
 *
 * Groups:
 *   build   — Vite manifest, entry chunk, asset count, theme/plugin version sync
 *   api     — every Rest::ROUTES handler resolves, token allow-list, no open writes
 *   data    — schema version + every aq_* table exists
 *   brand   — Orbit v2 design tokens (#FFA642 / #42A6FF / #A642FF)
 *   ops     — cron schedules/freshness/errors, credentials presence, password-login flag
 *
 * Safe to read from GET /aq/v1/health (admin) and GET /aq/v1/health/pulse (public counts).
 */
final class Health {

	const OK   = 'ok';
	const WARN = 'warn';
	const FAIL = 'fail';

	/** Critical cron hooks and their maximum tolerated age in seconds (0 = no age gate). */
	const CRONS = [
		'aq_watchdog'           => 7200,
		'aq_video_refresh'      => 7200,
		'aq_trend_sweep'        => 7200,
		'aq_meet_tick'          => 1800,
		'aq_cast_relay_tick'    => 900,
		'aq_arta_reconcile'     => 1800,
		'aq_moderate'           => 1800,
		'aq_nb_settle'          => 7200,
		'aq_season_reset'       => 172800,
		'aq_dataset'            => 172800,
	];

	public static function report( $req = null ) {
		$checks = array_merge(
			self::check_build(),
			self::check_api(),
			self::check_data(),
			self::check_brand(),
			self::check_ops()
		);
		$summary = self::summarise( $checks );
		return [
			'ok'      => $summary['status'] !== self::FAIL,
			'status'  => $summary['status'],
			'summary' => $summary,
			'checks'  => $checks,
			'checked' => gmdate( 'c' ),
		];
	}

	public static function pulse( $req = null ) {
		$rep = self::report( $req );
		return [
			'ok'         => $rep['ok'],
			'status'     => $rep['status'],
			'summary'    => $rep['summary'],
			'checked'    => $rep['checked'],
			'aq_version' => defined( 'AQ_VERSION' ) ? AQ_VERSION : '',
		];
	}

	private static function summarise( $checks ) {
		$ok = $warn = $fail = 0;
		foreach ( $checks as $c ) {
			if ( $c['status'] === self::FAIL ) { $fail++; }
			elseif ( $c['status'] === self::WARN ) { $warn++; }
			else { $ok++; }
		}
		$status = $fail ? self::FAIL : ( $warn ? self::WARN : self::OK );
		return [ 'total' => count( $checks ), 'ok' => $ok, 'warn' => $warn, 'fail' => $fail, 'status' => $status ];
	}

	private static function c( $id, $group, $label, $status, $detail, $evidence = '' ) {
		return [
			'id'       => $id,
			'group'    => $group,
			'label'    => $label,
			'status'   => $status,
			'detail'   => (string) $detail,
			'evidence' => is_string( $evidence ) ? $evidence : wp_json_encode( $evidence ),
		];
	}

	/** BUILD — manifest, entry bundle, and plugin/theme version agreement. */
	private static function check_build() {
		$out      = [];
		$themeDir = get_stylesheet_directory();
		$appDir   = $themeDir . '/app';
		$manifest = $appDir . '/.vite/manifest.json';

		if ( ! is_file( $manifest ) ) {
			$out[] = self::c( 'build.manifest', 'build', 'Vite manifest', self::FAIL, 'app/.vite/manifest.json is missing', $manifest );
			return $out;
		}
		$m = json_decode( (string) file_get_contents( $manifest ), true );
		if ( ! is_array( $m ) || empty( $m ) ) {
			$out[] = self::c( 'build.manifest', 'build', 'Vite manifest', self::FAIL, 'manifest is empty or invalid JSON', '' );
			return $out;
		}
		$entry = $m['index.html']['file'] ?? '';
		$entryOk = $entry !== '' && is_file( $appDir . '/' . ltrim( $entry, '/' ) );
		$out[] = $entryOk
			? self::c( 'build.entry', 'build', 'SPA entry bundle', self::OK, $entry, self::kb( $appDir . '/' . ltrim( $entry, '/' ) ) )
			: self::c( 'build.entry', 'build', 'SPA entry bundle', self::FAIL, 'entry chunk missing on disk', $entry );

		$pluginHdr = '';
		if ( is_file( AQ_DIR . '/aquest.php' ) && preg_match( '/^\s*\*\s*Version:\s*([^\r\n]+)/m', (string) file_get_contents( AQ_DIR . '/aquest.php' ), $hm ) ) {
			$pluginHdr = trim( $hm[1] );
		}
		$verMatch = ( $pluginHdr !== '' && $pluginHdr === AQ_VERSION );
		$out[] = $verMatch
			? self::c( 'build.version', 'build', 'Plugin version sync', self::OK, AQ_VERSION, '' )
			: self::c( 'build.version', 'build', 'Plugin version sync', self::FAIL, "header={$pluginHdr} != AQ_VERSION=" . AQ_VERSION, '' );

		return $out;
	}

	/** API — every Rest::ROUTES handler resolves, token routes exist, no unauthenticated writes. */
	private static function check_api() {
		$out     = [];
		$missing = [];
		$seen    = [];
		foreach ( Rest::ROUTES as $row ) {
			[ $method, $path, $handler, $auth ] = $row;
			$key = $method . ' ' . $path;
			if ( isset( $seen[ $key ] ) ) { continue; }
			$seen[ $key ] = true;
			if ( strpos( $handler, '::' ) === false ) { $missing[] = $handler; continue; }
			[ $cls, $fn ] = explode( '::', $handler, 2 );
			$fq = 'AQ\\' . $cls;
			if ( ! class_exists( $fq ) || ! method_exists( $fq, $fn ) ) { $missing[] = $handler; }
		}
		$out[] = $missing
			? self::c( 'api.handlers', 'api', 'Route handlers', self::FAIL, count( $missing ) . ' missing handlers', implode( ', ', $missing ) )
			: self::c( 'api.handlers', 'api', 'Route handlers', self::OK, count( $seen ) . ' routes resolve', '' );

		$badTokens = [];
		foreach ( Api::TOKEN_ROUTES as $path => $methods ) {
			$found = false;
			foreach ( Rest::ROUTES as $row ) {
				if ( $row[1] === $path && isset( $methods[ $row[0] ] ) ) { $found = true; break; }
			}
			if ( ! $found ) { $badTokens[] = $path; }
		}
		$out[] = $badTokens
			? self::c( 'api.tokens', 'api', 'Token allow-list', self::FAIL, count( $badTokens ) . ' stale entries', implode( ', ', $badTokens ) )
			: self::c( 'api.tokens', 'api', 'Token allow-list', self::OK, count( Api::TOKEN_ROUTES ) . ' entries valid', '' );

		$open = [];
		$exempt = [
			'POST mcp',
			'POST mcp/(?P<token>[A-Za-z0-9_-]{32,128})',
			'POST relay/job/complete',
			'POST relay/job/stream',
			'POST shell/close',
			'POST stripe/webhook',
			'POST artacast/relay/tick',
			'POST outreach/alumni/ingest',
			'POST studio/lyric-video/stt',
			'POST studio/lyric-video/render-spec',
		];
		foreach ( Rest::ROUTES as $row ) {
			[ $method, $path, , $auth ] = $row;
			if ( $method === 'GET' ) { continue; }
			if ( $auth !== 'public' ) { continue; }
			$key = $method . ' ' . $path;
			if ( in_array( $key, $exempt, true ) ) { continue; }
			$open[] = $key;
		}
		$out[] = $open
			? self::c( 'api.open_writes', 'api', 'Unauthenticated writes', self::FAIL, count( $open ) . ' mutating routes are declared public', implode( ' · ', $open ) )
			: self::c( 'api.open_writes', 'api', 'Unauthenticated writes', self::OK, 'no unexpected public writes', '' );

		return $out;
	}

	/** DATA — the migration ran, and every table the code writes to actually exists. */
	private static function check_data() {
		global $wpdb;
		$out       = [];
		$installed = (string) get_option( 'aq_schema_version', '' );
		$out[]     = $installed === Schema::VERSION
			? self::c( 'data.schema', 'data', 'Schema version', self::OK, 'v' . Schema::VERSION, '' )
			: self::c( 'data.schema', 'data', 'Schema version', self::FAIL, 'code wants v' . Schema::VERSION . ', database is at v' . ( $installed ?: 'none' ) . ' — the migration has not run on this environment', '' );

		$want    = array_keys( Schema::tables() );
		$missing = [];
		foreach ( $want as $t ) {
			$name = $wpdb->prefix . $t;
			$got  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) );
			if ( $got !== $name ) { $missing[] = $t; }
		}
		$out[] = $missing
			? self::c( 'data.tables', 'data', 'Tables', self::FAIL, count( $missing ) . ' of ' . count( $want ) . ' aq_ tables are missing', implode( ', ', array_slice( $missing, 0, 8 ) ) )
			: self::c( 'data.tables', 'data', 'Tables', self::OK, count( $want ) . ' aq_ tables present', '' );

		return $out;
	}

	/**
	 * BRAND — Orbit v2 palette invariant: Yang Orange (#FFA642), Yin Blue (#42A6FF), and Rare Purple
	 * (#A642FF) emitted by aq_brand_css_vars() must match the canonical RGB values.
	 */
	private static function check_brand() {
		if ( ! function_exists( 'aq_brand_css_vars' ) ) {
			return [ self::c( 'brand.tokens', 'brand', 'Orbit v2 palette', self::WARN, 'aq_brand_css_vars() is not loaded — cannot read the theme tokens', 'the SPA tokens are measured by tools/ui-health.mjs' ) ];
		}
		$css  = (string) aq_brand_css_vars();
		$yang = self::hex_of( $css, 'yang' );
		$yin  = self::hex_of( $css, 'yin' );
		$rare = self::hex_of( $css, 'rare' );
		if ( ! $yang || ! $yin ) {
			return [ self::c( 'brand.tokens', 'brand', 'Orbit v2 palette', self::WARN, 'could not parse --yang / --yin out of the theme CSS', '' ) ];
		}
		$hex = function ( $c ) { return '#' . strtoupper( implode( '', array_map( function ( $v ) { return str_pad( dechex( max( 0, min( 255, (int) $v ) ) ), 2, '0', STR_PAD_LEFT ); }, $c ) ) ); };
		$ok  = ( $yang === [ 255, 166, 66 ] && $yin === [ 66, 166, 255 ] && ( ! $rare || $rare === [ 166, 66, 255 ] ) );
		return [ $ok
			? self::c( 'brand.tokens', 'brand', 'Orbit v2 palette', self::OK, $hex( $yang ) . ' · ' . $hex( $yin ) . ( $rare ? ' · ' . $hex( $rare ) : '' ), 'canonical Orbit v2 tokens match' )
			: self::c( 'brand.tokens', 'brand', 'Orbit v2 palette', self::WARN, 'theme brand tokens drifted: ' . $hex( $yang ) . ' / ' . $hex( $yin ) . ( $rare ? ' / ' . $hex( $rare ) : '' ), 'expected #FFA642 / #42A6FF / #A642FF' ),
		];
	}

	/** OPS — the background jobs still fire, and the credentials the platform needs are configured. */
	private static function check_ops() {
		$out   = [];
		$stats = get_option( Cron::STATS_OPT, [] );
		$stats = is_array( $stats ) ? $stats : [];

		$unscheduled = [];
		$stalled     = [];
		$erroring    = [];
		foreach ( self::CRONS as $hook => $maxAge ) {
			if ( ! wp_next_scheduled( $hook ) ) { $unscheduled[] = $hook; }
			$s  = isset( $stats[ $hook ] ) && is_array( $stats[ $hook ] ) ? $stats[ $hook ] : [];
			$at = (int) ( $s['at'] ?? 0 );
			if ( $at && ( time() - $at ) > $maxAge ) { $stalled[] = $hook . ' (' . self::ago( $at ) . ' ago)'; }
			if ( ! empty( $s['err'] ) ) { $erroring[] = $hook . ': ' . substr( (string) $s['err'], 0, 60 ); }
		}
		if ( $unscheduled ) {
			$out[] = self::c( 'ops.cron', 'ops', 'Scheduled jobs', self::FAIL, count( $unscheduled ) . ' of ' . count( self::CRONS ) . ' jobs are not scheduled at all', implode( ', ', $unscheduled ) );
		} elseif ( $stalled ) {
			$out[] = self::c( 'ops.cron', 'ops', 'Scheduled jobs', self::WARN, count( $stalled ) . ' jobs are scheduled but have not run recently', implode( ' · ', $stalled ) );
		} else {
			$out[] = self::c( 'ops.cron', 'ops', 'Scheduled jobs', self::OK, count( self::CRONS ) . ' jobs scheduled and running', '' );
		}
		if ( $erroring ) {
			$out[] = self::c( 'ops.cron_errors', 'ops', 'Job errors', self::WARN, count( $erroring ) . ' jobs recorded an error on their last run', implode( ' · ', array_slice( $erroring, 0, 4 ) ) );
		}

		// Credentials: PRESENCE only. Never a value, never a prefix, never a length — this response
		// is JSON on a platform whose database is public, and a shape is a search key.
		$missing  = [];
		$optional = 0;
		foreach ( array_keys( SecretRegistry::KEYS ) as $name ) {
			$sp = SecretRegistry::spec( $name );
			if ( $sp['days'] === 0 ) { continue; } // an identifier, endpoint or flag — not a credential
			if ( Secrets::has( $name ) ) { continue; }
			if ( $sp['need'] === 'optional' ) { $optional++; continue; }
			if ( $sp['alt'] !== '' && Secrets::has( $sp['alt'] ) ) { continue; } // an alternative satisfies it
			if ( $sp['alt'] !== '' ) { $optional++; continue; }
			$missing[] = $name;
		}
		$out[] = $missing
			? self::c( 'ops.secrets', 'ops', 'Credentials', self::FAIL, count( $missing ) . ' required credentials are not configured', implode( ', ', $missing ) )
			: self::c( 'ops.secrets', 'ops', 'Credentials', self::OK, 'every required credential is configured' . ( $optional ? ' (' . $optional . ' optional unset)' : '' ), '' );

		// The documented recovery flag. Password logins on a platform whose password hashes are
		// public is the one setting that must never be left on after an incident.
		$out[] = Secrets::has( 'FLAG_ALLOW_PASSWORD_LOGIN' )
			? self::c( 'ops.password_login', 'ops', 'Password logins', self::FAIL, 'FLAG_ALLOW_PASSWORD_LOGIN is SET — password sign-in is open while the hashes are public', 'unset it in the vault' )
			: self::c( 'ops.password_login', 'ops', 'Password logins', self::OK, 'disabled — email code and Google only', '' );

		// ArtaCast primary host: warn when the configured user id / handle does not resolve and the
		// show had to fall back to an operator, volunteer, or nobody.
		if ( class_exists( '\\AQ\\Cast' ) ) {
			$hs = Cast::host_status();
			if ( ! $hs['user'] ) {
				$out[] = self::c( 'ops.cast_host', 'ops', 'ArtaCast host', self::WARN, 'No show host resolved — applications will fail until aq_artacast_host_id is set', $hs['warning'] );
			} elseif ( '' !== $hs['warning'] ) {
				$out[] = self::c( 'ops.cast_host', 'ops', 'ArtaCast host', self::WARN, $hs['warning'], 'wp option update ' . Cast::HOST_ID_OPTION . ' ' . (int) $hs['user']->ID );
			} else {
				$out[] = self::c( 'ops.cast_host', 'ops', 'ArtaCast host', self::OK, 'Host #' . (int) $hs['user']->ID . ' (via ' . $hs['source'] . ')', '' );
			}
		}

		return $out;
	}

	// ── Small helpers ────────────────────────────────────────────────────────

	/** [r,g,b] of a `--<name>: #rrggbb` declaration in a CSS blob, or null. */
	private static function hex_of( $css, $name ) {
		if ( ! preg_match( '/--' . preg_quote( $name, '/' ) . '\\s*:\\s*#([0-9a-fA-F]{6})/', $css, $m ) ) { return null; }
		return [ hexdec( substr( $m[1], 0, 2 ) ), hexdec( substr( $m[1], 2, 2 ) ), hexdec( substr( $m[1], 4, 2 ) ) ];
	}

	private static function ago( $ts ) {
		$d = max( 0, time() - (int) $ts );
		if ( $d < 90 ) { return $d . 's'; }
		if ( $d < 5400 ) { return round( $d / 60 ) . 'm'; }
		if ( $d < 172800 ) { return round( $d / 3600 ) . 'h'; }
		return round( $d / 86400 ) . 'd';
	}

	private static function kb( $path ) {
		$b = @filesize( $path );
		return $b ? round( $b / 1024 ) . ' KB' : '?';
	}
}
