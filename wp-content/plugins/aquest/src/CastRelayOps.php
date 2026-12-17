<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ArtaCast relay VM operations over Azure Managed Run Command (ARM HTTPS).
 *
 * Uses a separate, optional service principal (CAST_RELAY_OPS_AZ_CLIENT_ID /
 * CAST_RELAY_OPS_AZ_CLIENT_SECRET) with the custom "ArtaCast Relay Ops" role on
 * rg-artacast-relay (read, instanceView/read, runCommands/read+write+delete).
 * The scheduler principal (CAST_RELAY_AZ_*) remains power-only.
 *
 * Only allowlisted, server-built commands are ever sent to the VM — never free-form
 * shell strings from callers. Output is scrubbed of vault secrets, relay.env values,
 * sealed tickets, bearer tokens, and RTMP(S) URLs.
 */
final class CastRelayOps {

	const ARM              = 'https://management.azure.com';
	const ARM_VERSION      = '2024-07-01';
	const DEFAULT_LOCATION = 'spaincentral';
	const DEPLOY_LOCK_OPT  = 'aq_cast_relay_ops_deploy_lock';
	const DEPLOY_LOCK_S    = 600;
	const MAX_OUTPUT_CHARS = 18000;
	const JOB_RE           = '/^aq-ops-[a-z0-9-]{4,56}$/';
	const SERVICES         = [ 'relay', 'caddy' ];
	const ACTIONS          = [ 'ps', 'disk', 'relay_version', 'restart_relay' ];

	private static $token    = null;
	private static $mem_lock = null;

	public static function reset() {
		self::$token    = null;
		self::$mem_lock = null;
	}

	public static function cfg() {
		$g = function ( $k ) { return trim( (string) Secrets::get( $k ) ); };
		return [
			'tenant' => $g( 'CAST_RELAY_AZ_TENANT' ),
			'sub'    => $g( 'CAST_RELAY_AZ_SUBSCRIPTION' ),
			'rg'     => $g( 'CAST_RELAY_AZ_RG' ) ?: 'rg-artacast-relay',
			'vm'     => $g( 'CAST_RELAY_AZ_VM' ) ?: 'artacast-relay',
			'client' => $g( 'CAST_RELAY_OPS_AZ_CLIENT_ID' ),
			'secret' => (string) Secrets::get( 'CAST_RELAY_OPS_AZ_CLIENT_SECRET' ),
		];
	}

	public static function configured() {
		$c = self::cfg();
		return '' !== $c['tenant']
			&& '' !== $c['sub']
			&& '' !== $c['client']
			&& '' !== trim( $c['secret'] );
	}

	public static function not_configured_error() {
		return [ 'error' => 'relay ops identity not configured (set CAST_RELAY_OPS_AZ_CLIENT_ID and CAST_RELAY_OPS_AZ_CLIENT_SECRET in wp-admin → AQ Security)' ];
	}

	private static function now() {
		if ( class_exists( '\\AQ\\CastRelay' ) && null !== CastRelay::$now ) {
			return (int) CastRelay::$now;
		}
		if ( class_exists( '\\AQ\\Mcp' ) && null !== Mcp::$now ) {
			return (int) Mcp::$now;
		}
		return time();
	}

	/** Derive Azure region from CAST_LIVE_RELAY_URL (*.<region>.cloudapp.azure.com) or default. */
	public static function location() {
		if ( class_exists( '\\AQ\\CastLive' ) && method_exists( '\\AQ\\CastLive', 'relay_url' ) ) {
			$u = parse_url( (string) CastLive::relay_url() );
			$h = is_array( $u ) ? strtolower( (string) ( $u['host'] ?? '' ) ) : '';
			if ( preg_match( '/\.([a-z0-9]+)\.cloudapp\.azure\.com$/', $h, $m ) ) {
				return $m[1];
			}
		}
		return self::DEFAULT_LOCATION;
	}

	/** HTTP helper sharing CastRelay::$http seam so tests drive ARM calls without network. */
	private static function http( $method, $url, array $args = [] ) {
		if ( class_exists( '\\AQ\\CastRelay' ) && is_callable( CastRelay::$http ) ) {
			[ $code, $raw ] = call_user_func( CastRelay::$http, $method, $url, $args );
		} else {
			$res = wp_remote_request( $url, $args + [ 'method' => $method, 'timeout' => 15, 'sslverify' => true ] );
			if ( is_wp_error( $res ) ) {
				return [ 0, null, $res->get_error_message() ];
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = (string) wp_remote_retrieve_body( $res );
		}
		$j = json_decode( (string) $raw, true );
		return [ (int) $code, is_array( $j ) ? $j : null, (string) $raw ];
	}

	private static function token() {
		if ( null !== self::$token ) {
			return self::$token;
		}
		self::$token = '';
		$c = self::cfg();
		if ( ! self::configured() ) {
			return '';
		}
		[ $code, $j ] = self::http(
			'POST',
			'https://login.microsoftonline.com/' . rawurlencode( $c['tenant'] ) . '/oauth2/v2.0/token',
			[
				'body' => [
					'client_id'     => $c['client'],
					'client_secret' => trim( $c['secret'] ),
					'scope'         => self::ARM . '/.default',
					'grant_type'    => 'client_credentials',
				],
			]
		);
		if ( 200 === $code && ! empty( $j['access_token'] ) ) {
			self::$token = (string) $j['access_token'];
		}
		return self::$token;
	}

	private static function run_command_url( $job, $query = '' ) {
		$c = self::cfg();
		return self::ARM
			. '/subscriptions/' . rawurlencode( $c['sub'] )
			. '/resourceGroups/' . rawurlencode( $c['rg'] )
			. '/providers/Microsoft.Compute/virtualMachines/' . rawurlencode( $c['vm'] )
			. '/runCommands/' . rawurlencode( $job )
			. '?api-version=' . self::ARM_VERSION
			. ( '' !== $query ? '&' . $query : '' );
	}

	private static function arm( $method, $job, $body = null, $query = '' ) {
		$tok = self::token();
		if ( '' === $tok ) {
			return [ 401, [ 'error' => [ 'message' => 'Azure refused the relay ops service principal (check CAST_RELAY_OPS_AZ_*)' ] ], '' ];
		}
		$args = [
			'headers' => [
				'Authorization' => 'Bearer ' . $tok,
				'Content-Type'  => 'application/json',
			],
		];
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return self::http( $method, self::run_command_url( $job, $query ), $args );
	}

	private static function arm_error( $code, $j, $raw ) {
		$m = (string) ( $j['error']['message'] ?? '' );
		return self::scrub_output( mb_substr( '' !== $m ? $m : ( $code ? 'HTTP ' . $code : (string) $raw ), 0, 240 ) );
	}

	public static function valid_job_id( $job ) {
		return is_string( $job ) && 1 === preg_match( self::JOB_RE, $job );
	}

	private static function make_job_id( $tag ) {
		$clean = preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $tag ) );
		$clean = trim( (string) $clean, '-' );
		if ( '' === $clean ) {
			$clean = 'job';
		}
		$clean = substr( $clean, 0, 16 );
		$rand  = bin2hex( random_bytes( 3 ) );
		return 'aq-ops-' . $clean . '-' . gmdate( 'YmdHis', self::now() ) . '-' . $rand;
	}

	// ── Deploy lock ─────────────────────────────────────────────────────────

	private static function read_deploy_lock() {
		$lock = function_exists( 'get_option' ) ? get_option( self::DEPLOY_LOCK_OPT, null ) : self::$mem_lock;
		if ( ! is_array( $lock ) || empty( $lock['job'] ) || empty( $lock['at'] ) ) {
			return null;
		}
		if ( self::now() - (int) $lock['at'] >= self::DEPLOY_LOCK_S ) {
			return null;
		}
		return $lock;
	}

	private static function write_deploy_lock( array $lock ) {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::DEPLOY_LOCK_OPT, $lock, false );
		} else {
			self::$mem_lock = $lock;
		}
	}

	private static function clear_deploy_lock( $job = '' ) {
		if ( '' !== $job ) {
			$cur = self::read_deploy_lock();
			if ( ! is_array( $cur ) || (string) ( $cur['job'] ?? '' ) !== $job ) {
				return;
			}
		}
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::DEPLOY_LOCK_OPT );
		} else {
			self::$mem_lock = null;
		}
	}

	// ── Scrubbing ───────────────────────────────────────────────────────────

	/**
	 * Scrub vault secrets, relay.env assignments, sealed tickets, bearer tokens,
	 * MCP path-token URLs, and RTMP(S) stream URLs from VM command output.
	 */
	public static function scrub_output( $text ) {
		$text = (string) $text;
		foreach ( [
			'CAST_RELAY_OPS_AZ_CLIENT_SECRET',
			'CAST_RELAY_AZ_CLIENT_SECRET',
			'CAST_LIVE_RELAY_SECRET',
			'GITHUB_MCP_TOKEN',
			'MAIL_TITAN_PASSWORD',
			'YOUTUBE_LIVE_REFRESH_TOKEN',
			'YOUTUBE_LIVE_CLIENT_SECRET',
		] as $k ) {
			$v = (string) Secrets::get( $k );
			if ( strlen( $v ) >= 8 ) {
				$text = str_replace( $v, '[redacted]', $text );
			}
		}
		// relay.env-style secret/key/token/password assignments
		$text = (string) preg_replace(
			'/(^|[\r\n])([ \t]*(?:export[ \t]+)?[A-Z0-9_]*(?:SECRET|TOKEN|PASSWORD|PASS|PRIVATE_KEY|API_KEY|CLIENT_SECRET)[A-Z0-9_]*[ \t]*=)([^\r\n]*)/i',
			'$1$2[redacted]',
			$text
		);
		// Sealed relay tickets in JSON or query/log text
		$text = (string) preg_replace( '/("ticket"\s*:\s*")([^"]+)(")/i', '$1[redacted]$3', $text );
		$text = (string) preg_replace( '/(\bticket=)([^\s&"\']+)/i', '$1[redacted]', $text );
		// RTMPS / RTMP ingest URLs (carry YouTube stream keys)
		$text = (string) preg_replace( '#\brtmps?://[^\s"\'<>]+#i', '[redacted-rtmp-url]', $text );
		// Authorization Bearer headers
		$text = (string) preg_replace( '/(Authorization\s*:\s*Bearer\s+)\S+/i', '$1[redacted]', $text );
		// MCP path-token URLs
		$text = (string) preg_replace( '#(wp-json/aq/v1/mcp/)([A-Za-z0-9_-]{32,})#i', '$1[redacted]', $text );
		return $text;
	}

	// ── Allowlisted script builders ─────────────────────────────────────────

	public static function logs_script( $service, $lines ) {
		if ( ! is_string( $service ) || ! in_array( $service, self::SERVICES, true ) ) {
			return '';
		}
		$lines = max( 1, min( 500, (int) $lines ) );
		return implode( "\n", [
			'set -euo pipefail',
			'cd /opt/artacast-relay',
			'docker compose ps',
			'docker compose logs --no-color --tail=' . $lines . ' ' . $service,
		] );
	}

	public static function exec_script( $action ) {
		switch ( $action ) {
			case 'ps':
				return "set -euo pipefail\ncd /opt/artacast-relay\ndocker compose ps";
			case 'disk':
				return "set -euo pipefail\ndf -h / /opt/artacast-relay\ndocker system df";
			case 'relay_version':
				return implode( "\n", [
					'set -euo pipefail',
					'cd /opt/artacast-relay',
					'test -f relay/server.mjs',
					'sha256sum relay/server.mjs relay/package.json',
					'(cat relay/.deployed-ref 2>/dev/null || echo "ref: unknown")',
				] );
			case 'restart_relay':
				return implode( "\n", [
					'set -euo pipefail',
					'cd /opt/artacast-relay',
					'docker compose up -d --force-recreate relay',
					'docker compose ps relay',
				] );
		}
		return '';
	}

	public static function deploy_script( $sha ) {
		if ( ! is_string( $sha ) || 1 !== preg_match( '/^[0-9a-f]{40}$/', $sha ) ) {
			return '';
		}
		return implode( "\n", [
			'set -euo pipefail',
			'SHA=' . $sha,
			'cd /opt/artacast-relay',
			'TMP=$(mktemp -d /tmp/aq-relay-deploy.XXXXXX)',
			'trap \'rm -rf "$TMP"\' EXIT',
			'curl -fsSL "https://github.com/ArtaQuest/artasite/archive/${SHA}.tar.gz" -o "$TMP/src.tar.gz"',
			'tar -xzf "$TMP/src.tar.gz" -C "$TMP"',
			'SRC="$TMP/artasite-${SHA}/tools/artacast-live-relay"',
			'test -f "$SRC/server.mjs"',
			'printf \'%s\n\' "$SHA" > "$SRC/.deployed-ref"',
			'if [ -d relay ]; then rm -rf relay.prev && mv relay relay.prev; fi',
			'mv "$SRC" relay',
			'chown -R relay:relay relay',
			'docker compose up -d --build',
			'sleep 3',
			'curl -fsS http://127.0.0.1:8787/healthz || curl -fsS https://artacast-live.spaincentral.cloudapp.azure.com/healthz',
		] );
	}

	public static function rollback_script() {
		return implode( "\n", [
			'set -euo pipefail',
			'cd /opt/artacast-relay',
			'test -d relay.prev && test -f relay.prev/server.mjs',
			'rm -rf relay.failed',
			'if [ -d relay ]; then mv relay relay.failed; fi',
			'mv relay.prev relay',
			'if [ -d relay.failed ]; then mv relay.failed relay.prev; fi',
			'chown -R relay:relay relay',
			'docker compose up -d --build',
			'sleep 3',
			'curl -fsS http://127.0.0.1:8787/healthz || curl -fsS https://artacast-live.spaincentral.cloudapp.azure.com/healthz',
		] );
	}

	// ── Operations ──────────────────────────────────────────────────────────

	public static function start_job( $tag, $script, $timeout_s = 120, $deploy_lock_ref = null ) {
		if ( ! self::configured() ) {
			return self::not_configured_error();
		}
		if ( ! is_string( $script ) || '' === trim( $script ) ) {
			return [ 'error' => 'refused: empty or invalid relay ops script' ];
		}
		if ( null !== $deploy_lock_ref ) {
			$existing = self::read_deploy_lock();
			if ( is_array( $existing ) ) {
				return [
					'error' => 'refused: another relay deploy/rollback is already in progress (job ' . $existing['job'] . ')',
					'job'   => (string) $existing['job'],
				];
			}
		}
		$job = self::make_job_id( $tag );
		if ( null !== $deploy_lock_ref ) {
			self::write_deploy_lock( [ 'job' => $job, 'at' => self::now(), 'ref' => (string) $deploy_lock_ref ] );
		}
		$payload = [
			'location'   => self::location(),
			'properties' => [
				'source'           => [ 'script' => $script ],
				'asyncExecution'   => true,
				'timeoutInSeconds' => max( 30, min( 900, (int) $timeout_s ) ),
			],
		];
		[ $code, $j, $raw ] = self::arm( 'PUT', $job, $payload );
		if ( $code < 200 || $code >= 300 ) {
			if ( null !== $deploy_lock_ref ) {
				self::clear_deploy_lock( $job );
			}
			return [ 'error' => 'Azure Run Command failed: ' . self::arm_error( $code, $j, $raw ) ];
		}
		$state = is_array( $j ) ? (string) ( $j['properties']['provisioningState'] ?? 'Creating' ) : 'Creating';
		return [
			'job'    => $job,
			'action' => $tag,
			'state'  => $state,
			'note'   => 'Job started asynchronously. Poll with relay_job(job: "' . $job . '") for status and output.',
		];
	}

	public static function get_job( $job ) {
		if ( ! self::configured() ) {
			return self::not_configured_error();
		}
		$job = trim( (string) $job );
		if ( ! self::valid_job_id( $job ) ) {
			return [ 'error' => 'invalid job id (expected aq-ops-...)' ];
		}
		[ $code, $j, $raw ] = self::arm( 'GET', $job, null, '$expand=instanceView' );
		if ( 200 !== $code || ! is_array( $j ) ) {
			return [ 'error' => 'Azure Run Command status failed: ' . self::arm_error( $code, $j, $raw ) ];
		}
		$props = is_array( $j['properties'] ?? null ) ? $j['properties'] : [];
		$prov  = (string) ( $props['provisioningState'] ?? '' );
		$iv    = is_array( $props['instanceView'] ?? null ) ? $props['instanceView'] : [];
		$exec  = (string) ( $iv['executionState'] ?? '' );
		$exit  = array_key_exists( 'exitCode', $iv ) && null !== $iv['exitCode'] ? (int) $iv['exitCode'] : null;

		$terminal_exec = [ 'Succeeded', 'Failed', 'TimedOut', 'Canceled' ];
		$done = '' !== $exec
			? in_array( $exec, $terminal_exec, true )
			: in_array( $prov, [ 'Failed', 'Canceled' ], true );

		$cleaned = false;
		if ( $done ) {
			self::clear_deploy_lock( $job );
			[ $dc ] = self::arm( 'DELETE', $job );
			$cleaned = $dc >= 200 && $dc < 300;
		}

		$stdout = self::scrub_output( (string) ( $iv['output'] ?? '' ) );
		$stderr = self::scrub_output( (string) ( $iv['error'] ?? '' ) );
		$trunc  = false;
		if ( mb_strlen( $stdout ) > self::MAX_OUTPUT_CHARS ) {
			$stdout = mb_substr( $stdout, -self::MAX_OUTPUT_CHARS );
			$trunc  = true;
		}
		if ( mb_strlen( $stderr ) > 4000 ) {
			$stderr = mb_substr( $stderr, -4000 );
			$trunc  = true;
		}

		$out = [
			'job'                => $job,
			'done'               => $done,
			'provisioning_state' => $prov,
			'execution_state'    => $exec,
			'exit_code'          => $exit,
			'output'             => $stdout,
			'error_output'       => $stderr,
			'cleaned_up'         => $cleaned,
		];
		if ( ! empty( $iv['startTime'] ) ) { $out['start_time'] = (string) $iv['startTime']; }
		if ( ! empty( $iv['endTime'] ) ) { $out['end_time'] = (string) $iv['endTime']; }
		if ( $trunc ) { $out['truncated'] = true; }
		return $out;
	}
}
