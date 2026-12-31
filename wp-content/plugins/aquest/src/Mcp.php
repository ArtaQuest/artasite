<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ArtaSite MCP server — a Model Context Protocol endpoint for the six Neons (docs/MCP.md).
 *
 *   POST /wp-json/aq/v1/mcp            Authorization: Bearer <token>   (or X-AQ-MCP: <token>)
 *   POST /wp-json/aq/v1/mcp/<token>    the token in the path, for clients that only take a URL
 *                                      (Gemini's "Connect to an MCP server" asks for a URL and,
 *                                      optionally, OAuth client credentials — no header field)
 *
 * Transport: MCP Streamable HTTP, stateless, JSON responses only (no SSE): initialize, ping,
 * tools/list, tools/call, prompts/list, prompts/get and notifications. GET answers 405, as the
 * spec allows a server without a server-to-client stream to do.
 *
 * Auth: one token per Neon (A–F). Only SHA-256 hashes are stored, in the vault secret
 * MCP_NEON_TOKEN_HASHES ("A:<hex>,B:<hex>,…"). The plaintext tokens never reach this server's
 * storage; they are minted on the manager's machine (tools/mcp-tokens.sh). Unset = closed.
 *
 * Every call is audited through Watchdog::note (Neon letter, tool, ok/error — never arguments,
 * never a secret). Rate limits: 600 calls/hour per Neon, 20 failed logins/hour per IP.
 *
 * The tools act with the server's own credentials: GITHUB_MCP_TOKEN for ArtaQuest/artasite,
 * the CAST_RELAY_AZ_* service principal for the relay VM, MAIL_TITAN_PASSWORD for the Titan
 * mailboxes. Hard rules are enforced in code, not left to the caller: no commits to main, no
 * merge without green checks and the head SHA the caller reviewed, no trailer lines in a squash
 * body, no self-review in review_submit, no relay power-off during a live episode or inside an
 * episode window (T-35 … end+30).
 */
final class Mcp {

	const PROTOCOLS        = [ '2025-06-18', '2025-03-26', '2024-11-05' ];
	const REPO             = 'ArtaQuest/artasite';
	const GH               = 'https://api.github.com';
	const LETTERS          = [ 'A', 'B', 'C', 'D', 'E', 'F' ];
	/** Fixed Neon letters (B–F) => Google account email. Neon A is resolved from AQ Security (NEON_GOOGLE_U1_EMAIL). */
	const EMAILS           = [
		'B' => 'support@artaquest.org',
		'C' => 'arash.ashra@gmail.com',
		'D' => 'arash.asn94@gmail.com',
		'E' => 'artafather@gmail.com',
		'F' => 'arash.ashrafnejad@gmail.com',
	];
	/** Titan IMAP mailboxes, intentionally separate from the Neon Google account mapping. */
	const TITAN_MAILBOXES  = [
		'A' => 'arash@artaquest.org',
		'B' => 'support@artaquest.org',
	];
	const MAX_BATCH        = 20;    // max requests in a single JSON-RPC batch
	const MAX_TEXT         = 24000; // characters of tool output handed back in one call
	const MAX_PATCH        = 8000;  // characters per file patch before truncation
	const MAX_COMMENT      = 4000;  // characters per PR comment body before truncation
	const MAX_TASK_BODY    = 8000;  // characters of task issue body before truncation
	const DEFAULT_LOG_TAIL = 8000;  // default characters returned by gh_ci_log
	const LEAD_S           = 2100;  // the relay starts 35 min before an episode
	const TAIL_S           = 1800;  // and stays up 30 min after it
	const MAILBOX_SCHEMA_V = '1';
	const MAX_MSG_SUBJECT  = 200;
	const MAX_MSG_BODY     = 8000;
	const MAX_MSG_KEEP     = 2000;
	const MSG_RATE_LIMIT        = 30;
	const MSG_RATE_WIN          = 60;
	const DEFAULT_FILE_LINES    = 400;
	const MAX_BATCH_FILES       = 10;
	const MAX_PATCH_ITEMS       = 20;
	const CHECKPOINT_HINT_CALLS = 25;
	const CHECKPOINT_WINDOW_S   = 900;
	const GH_CACHE_TTL          = 30;
	const GH_CACHE_MAX_BYTES    = 262144; // skip persisting GitHub GET responses whose body exceeds 256 KB
	const GH_HEALTH_CACHE_TTL   = 60;
	// gh_search shares one GITHUB_MCP_TOKEN across all Neons. GitHub code search allows 10 requests/minute
	// per token and applies secondary (burst/concurrency) limits, so outbound searches are budgeted and serialized.
	const GH_SEARCH_GLOBAL_LIMIT  = 8;  // outbound searches per minute across all Neons (GitHub allows 10)
	const GH_SEARCH_NEON_LIMIT    = 4;  // outbound searches per minute per Neon
	const GH_SEARCH_WINDOW        = 60;
	const GH_SEARCH_LOCK_WAIT_MS  = 8000;

	// Stable machine-readable error codes
	const ERR_AUTH_INVALID        = 'MCP_AUTH_INVALID';
	const ERR_AUTH_NOT_CONFIGURED = 'MCP_AUTH_NOT_CONFIGURED';
	const ERR_RATE_LIMITED        = 'MCP_RATE_LIMITED';
	const ERR_SERVER_BUSY         = 'MCP_SERVER_BUSY';
	const ERR_GH_TOKEN_MISSING    = 'GITHUB_TOKEN_MISSING';
	const ERR_GH_TOKEN_EXPIRED    = 'GITHUB_TOKEN_EXPIRED';
	const ERR_GH_PERMISSION       = 'GITHUB_PERMISSION_DENIED';
	const ERR_GH_RATE_LIMITED     = 'GITHUB_RATE_LIMITED';
	const ERR_TOOL_LIST           = 'TOOL_LIST_UNAVAILABLE';

	/** Core tools that must always be present in tools/list (guards against silent empty/partial sets). */
	const CORE_TOOLS = [
		'neon_whoami', 'mcp_health', 'site_version', 'site_health',
		'task_context', 'task_checkpoint',
		'gh_get_file', 'gh_get_files', 'gh_patch_files', 'gh_commit_files',
		'gh_tree', 'gh_search', 'gh_list_issues', 'gh_issue_get', 'gh_issue_comments', 'gh_create_issue',
		'gh_list_prs', 'gh_get_pr', 'gh_pr_files', 'gh_pr_comments', 'gh_create_pr', 'gh_update_pr', 'gh_comment',
		'review_submit', 'task_next', 'task_claim', 'task_report', 'gh_ci', 'gh_ci_log', 'gh_merge_pr',
	];

	/** Test seams: HTTP fake, fixed clock, in-memory mailbox, rate limiter, tool override, GH cache toggle. */
	public static $http             = null;
	public static $now              = null;
	public static $mailbox          = null;
	public static $rate_limiter     = null;
	public static $tools_override   = null;
	public static $gh_cache_enabled = null;

	private static $letter       = '';
	private static $request_id   = '';
	private static $client_ip    = '';
	private static $last_rl      = [];
	private static $gh_cache     = [];
	private static $gh_search_cooldown_until = 0;
	private static $gh_cache_gen = '0';
	private static $last_gh_headers = [];
	private static $gh_meta      = [];
	private static $turn_calls   = [];

	// ── HTTP entry points (Rest::ROUTES) ─────────────────────────────────────

	public static function rest_get( $req ) {
		return self::reply( [ 'error' => 'method_not_allowed', 'message' => 'This MCP server is stateless JSON over POST; there is no SSE stream.' ], 405, [ 'Allow' => 'POST' ] );
	}

	public static function rest_post( $req ) {
		// The token comes from the route's path segment or a header — never get_param(), which would also
		// read ?token= (proxy/CDN query logs) and a "token" field in the JSON body (could override the header).
		$token = '';
		if ( is_object( $req ) && method_exists( $req, 'get_url_params' ) ) {
			$url_params = $req->get_url_params();
			$token = is_array( $url_params ) ? (string) ( $url_params['token'] ?? '' ) : '';
		}
		if ( '' === $token ) { $token = self::header_token( $req ); }
		$body = is_object( $req ) && method_exists( $req, 'get_body' ) ? (string) $req->get_body() : '';
		return self::serve( $token, $body );
	}

	/** Everything after the route: auth, rate limit, JSON-RPC. Pure enough to drive from tests. */
	public static function serve( $token, $body ) {
		self::$request_id = self::new_request_id();
		self::$client_ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
		try {
			return self::serve_inner( $token, $body );
		} finally {
			self::$letter     = ''; // never leak the caller's identity into the next in-process call
			self::$request_id = '';
			self::$client_ip  = '';
			self::$last_gh_headers = [];
		}
	}

	private static function new_request_id() {
		try {
			return 'mcp-' . bin2hex( random_bytes( 6 ) );
		} catch ( \Throwable $e ) {
			return 'mcp-' . substr( md5( uniqid( '', true ) ), 0, 12 );
		}
	}

	private static function request_id() {
		if ( '' === self::$request_id ) { self::$request_id = self::new_request_id(); }
		return self::$request_id;
	}

	private static function record_event( $event, $neon, $tool = '', $status = 'ok', $error_code = '' ) {
		if ( class_exists( '\\AQ\\McpEvents' ) ) {
			McpEvents::record( $event, $neon, $tool, $status, $error_code, self::request_id(), self::$client_ip );
		}
	}

	/**
	 * Check rate limit with optional caller identity (e.g. 'neon:A' for IP-independent per-Neon limits).
	 * Uses Rest::throttle_detailed() in production (real reset time + lock-contention 'busy' flag),
	 * and falls back cleanly to Rest::throttle() for minimal test stubs.
	 */
	private static function check_rate_limit( $bucket, $limit, $window, $identity = null ) {
		if ( is_callable( self::$rate_limiter ) ) {
			$r = (array) call_user_func( self::$rate_limiter, $bucket, $limit, $window, $identity );
			return $r + [
				'limited'     => false,
				'busy'        => false,
				'count'       => 0,
				'limit'       => (int) $limit,
				'remaining'   => (int) $limit,
				'reset_at'    => self::now() + (int) $window,
				'retry_after' => (int) $window,
			];
		}
		if ( class_exists( '\\AQ\\Rest' ) && method_exists( '\\AQ\\Rest', 'throttle_detailed' ) ) {
			return Rest::throttle_detailed( $bucket, $limit, $window, $identity );
		}
		$limited = class_exists( '\\AQ\\Rest' ) ? (bool) Rest::throttle( $bucket, $limit, $window ) : false;
		return [
			'limited'     => $limited,
			'busy'        => false,
			'count'       => $limited ? (int) $limit + 1 : 0,
			'limit'       => (int) $limit,
			'remaining'   => $limited ? 0 : (int) $limit,
			'reset_at'    => self::now() + (int) $window,
			'retry_after' => (int) $window,
		];
	}

	private static function serve_inner( $token, $body ) {
		$ip = self::$client_ip;
		$https = function_exists( 'is_ssl' ) && is_ssl();
		if ( ! $https && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return self::reply( self::rpc_error( null, -32001, 'HTTPS is required.', self::ERR_AUTH_INVALID, false ), 403 );
		}
		$letter = self::letter_for( $token );
		if ( '' === $letter ) {
			$auth_rl = self::check_rate_limit( 'mcp_auth', 20, 3600, null );
			if ( ! empty( $auth_rl['busy'] ) ) {
				$ra = max( 1, (int) ( $auth_rl['retry_after'] ?? 2 ) );
				self::audit( '-', 'auth', 'busy', $ip );
				self::record_event( 'busy', '-', 'auth', 'busy', self::ERR_SERVER_BUSY );
				return self::reply( self::rpc_error( null, -32029, 'Server busy; retry shortly.', self::ERR_SERVER_BUSY, true, $ra ), 503, [ 'Retry-After' => (string) $ra ] );
			}
			if ( ! empty( $auth_rl['limited'] ) ) {
				$ra = max( 1, (int) ( $auth_rl['retry_after'] ?? 3600 ) );
				self::record_event( 'rate', '-', 'auth', 'limited', self::ERR_RATE_LIMITED );
				return self::reply( self::rpc_error( null, -32029, 'Too many failed logins.', self::ERR_RATE_LIMITED, true, $ra ), 429, [ 'Retry-After' => (string) $ra ] );
			}
			$not_cfg  = [] === self::hashes();
			$err_code = $not_cfg ? self::ERR_AUTH_NOT_CONFIGURED : self::ERR_AUTH_INVALID;
			$reason   = $not_cfg ? 'not-configured' : ( '' === $token ? 'no-token' : 'bad-token' );
			self::audit( '-', 'auth', '' === $token ? 'no-token' : 'bad-token', $ip );
			self::record_event( 'auth', '-', '', $reason, $err_code );
			return self::reply( self::rpc_error( null, -32001, '' === $token ? 'Missing access token.' : 'Invalid access token.', $err_code, false ), 401, [ 'WWW-Authenticate' => 'Bearer realm="artasite-mcp"' ] );
		}
		$rl = self::check_rate_limit( 'mcp_calls_' . $letter, 600, 3600, 'neon:' . $letter );
		self::$last_rl[ $letter ] = $rl;
		if ( ! empty( $rl['busy'] ) ) {
			$ra = max( 1, (int) ( $rl['retry_after'] ?? 2 ) );
			self::audit( $letter, 'rate', 'busy', $ip );
			self::record_event( 'busy', $letter, '', 'busy', self::ERR_SERVER_BUSY );
			return self::reply( self::rpc_error( null, -32029, 'Rate-limit lock busy; retry shortly.', self::ERR_SERVER_BUSY, true, $ra ), 503, [ 'Retry-After' => (string) $ra ] );
		}
		if ( ! empty( $rl['limited'] ) ) {
			$ra = max( 1, (int) ( $rl['retry_after'] ?? 3600 ) );
			self::audit( $letter, 'rate', 'limited', $ip );
			self::record_event( 'rate', $letter, '', 'limited', self::ERR_RATE_LIMITED );
			return self::reply( self::rpc_error( null, -32029, 'Rate limited (600 calls/hour).', self::ERR_RATE_LIMITED, true, $ra ), 429, [ 'Retry-After' => (string) $ra ] );
		}
		self::$letter = $letter;
		$msg = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) { return self::reply( self::rpc_error( null, -32700, 'Parse error' ), 400 ); }
		if ( ! is_array( $msg ) || [] === $msg ) { return self::reply( self::rpc_error( null, -32600, 'Invalid Request' ), 400 ); }
		$batch = array_keys( $msg ) === range( 0, count( $msg ) - 1 );
		if ( $batch && count( $msg ) > self::MAX_BATCH ) {
			return self::reply( self::rpc_error( null, -32600, 'Batch too large (max ' . self::MAX_BATCH . ' requests).' ), 400 );
		}
		$out = [];
		foreach ( $batch ? $msg : [ $msg ] as $m ) {
			$r = self::handle( is_array( $m ) ? $m : [] );
			if ( null !== $r ) { $out[] = $r; }
		}
		if ( ! $out ) { return self::empty_202(); } // notifications / responses only
		return self::reply( $batch ? $out : $out[0], 200 );
	}

	/** Neon letter whose token hash matches, or ''. Constant-time compare against every stored hash. */
	public static function letter_for( $token ) {
		$token = (string) $token;
		if ( strlen( $token ) < 32 ) { return ''; }
		$got = hash( 'sha256', $token );
		$hit = '';
		foreach ( self::hashes() as $l => $want ) {
			if ( hash_equals( $want, $got ) && '' === $hit ) { $hit = $l; }
		}
		return $hit;
	}

	/** MCP_NEON_TOKEN_HASHES → [ letter => hex ]. Malformed entries are ignored. */
	public static function hashes() {
		return self::parse_hash_string( (string) Secrets::get( 'MCP_NEON_TOKEN_HASHES' ) );
	}

	private static function parse_hash_string( $raw ) {
		$out = [];
		foreach ( preg_split( '/[\s,;]+/', (string) $raw ) as $pair ) {
			if ( preg_match( '/^([A-F]):([0-9a-fA-F]{64})$/', trim( $pair ), $m ) ) { $out[ $m[1] ] = strtolower( $m[2] ); }
		}
		return $out;
	}

	/**
	 * Save-time validator for MCP_NEON_TOKEN_HASHES: rejects malformed entries, duplicate letters,
	 * and partial lists that would drop any Neon letter already present in $existing_value.
	 */
	public static function validate_token_hashes( $new_value, $existing_value = '' ) {
		$raw = trim( (string) $new_value );
		if ( '' === $raw ) {
			return [ 'ok' => false, 'code' => 'malformed_hashes', 'letters' => [], 'missing' => [], 'error' => 'MCP_NEON_TOKEN_HASHES cannot be empty' ];
		}
		$tokens = preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		$parsed = [];
		foreach ( (array) $tokens as $pair ) {
			if ( ! preg_match( '/^([A-F]):([0-9a-fA-F]{64})$/', $pair, $m ) ) {
				return [ 'ok' => false, 'code' => 'malformed_hashes', 'letters' => array_keys( $parsed ), 'missing' => [], 'error' => 'invalid hash entry (expected A-F:<64-char sha256 hex>)' ];
			}
			if ( isset( $parsed[ $m[1] ] ) ) {
				return [ 'ok' => false, 'code' => 'malformed_hashes', 'letters' => array_keys( $parsed ), 'missing' => [], 'error' => 'duplicate Neon letter ' . $m[1] ];
			}
			$parsed[ $m[1] ] = strtolower( $m[2] );
		}
		if ( ! $parsed ) {
			return [ 'ok' => false, 'code' => 'malformed_hashes', 'letters' => [], 'missing' => [], 'error' => 'no valid Neon token hashes found' ];
		}
		$existing = self::parse_hash_string( (string) $existing_value );
		$missing  = [];
		foreach ( array_keys( $existing ) as $letter ) {
			if ( ! isset( $parsed[ $letter ] ) ) { $missing[] = $letter; }
		}
		if ( $missing ) {
			return [
				'ok'      => false,
				'code'    => 'partial_hashes',
				'letters' => array_keys( $parsed ),
				'missing' => $missing,
				'error'   => 'partial hash list would drop active Neon(s): ' . implode( ', ', $missing ),
			];
		}
		return [ 'ok' => true, 'code' => '', 'letters' => array_keys( $parsed ), 'missing' => [], 'error' => '' ];
	}

	/**
	 * Read a request header (case-insensitive) across WP_REST_Request::get_header(),
	 * $_SERVER (HTTP_* and REDIRECT_HTTP_*), and getallheaders().
	 */
	public static function get_header( $req, $name ) {
		$name = trim( (string) $name );
		if ( '' === $name ) { return ''; }
		if ( is_object( $req ) && method_exists( $req, 'get_header' ) ) {
			$val = $req->get_header( $name );
			if ( is_string( $val ) && '' !== trim( $val ) ) { return trim( $val ); }
		}
		$key = strtoupper( str_replace( '-', '_', $name ) );
		foreach ( [ 'HTTP_' . $key, 'REDIRECT_HTTP_' . $key ] as $sk ) {
			if ( isset( $_SERVER[ $sk ] ) && is_string( $_SERVER[ $sk ] ) && '' !== trim( $_SERVER[ $sk ] ) ) {
				return trim( $_SERVER[ $sk ] );
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			$all = getallheaders();
			if ( is_array( $all ) ) {
				foreach ( $all as $hk => $hv ) {
					if ( 0 === strcasecmp( (string) $hk, $name ) && is_string( $hv ) && '' !== trim( $hv ) ) {
						return trim( $hv );
					}
				}
			}
		}
		return '';
	}

	private static function header_token( $req = null ) {
		$x = self::get_header( $req, 'X-AQ-MCP' );
		if ( '' !== $x ) { return $x; }
		$auth = self::get_header( $req, 'Authorization' );
		if ( '' !== $auth && preg_match( '/^Bearer\s+(\S+)$/i', $auth, $m ) ) { return $m[1]; }
		return '';
	}

	private static function reply( $data, $status, array $headers = [] ) {
		$res = new \WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store' );
		foreach ( $headers as $k => $v ) { $res->header( $k, $v ); }
		return $res;
	}

	/** Response objects that must go out with an empty body (WP would serialise null as the text "null"). */
	private static $empty = null;

	private static function empty_202() {
		$res = self::reply( null, 202 );
		self::$empty = $res;
		if ( function_exists( 'add_filter' ) ) { add_filter( 'rest_pre_serve_request', [ __CLASS__, 'serve_empty' ], 10, 2 ); }
		return $res;
	}

	/** rest_pre_serve_request: true = "already served" — headers and status went out, no body is echoed. */
	public static function serve_empty( $served, $result ) {
		if ( null !== self::$empty && $result === self::$empty ) { self::$empty = null; return true; }
		return $served;
	}

	private static function audit( $letter, $what, $result, $ip = '' ) {
		if ( class_exists( '\\AQ\\Watchdog' ) ) {
			Watchdog::note( 'mcp neon=' . $letter . ' ' . $what . ' ' . mb_substr( (string) $result, 0, 80 ) . ( '' !== $ip ? ' ip=' . $ip : '' ) );
		}
	}

	// ── JSON-RPC ─────────────────────────────────────────────────────────────

	public static function rpc_error( $id, $code, $message, $error_code = '', $retryable = false, $retry_after = null ) {
		$err = [ 'code' => $code, 'message' => $message ];
		if ( '' !== $error_code ) {
			$err['data'] = [
				'error_code'  => $error_code,
				'retryable'   => (bool) $retryable,
				'retry_after' => null !== $retry_after ? (int) $retry_after : null,
				'request_id'  => self::request_id(),
			];
		}
		return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => $err ];
	}

	/** Structured tool error payload (backward-compatible 'error' string + stable code/retryable/retry_after/request_id). */
	private static function tool_err( $code, $message, $retryable = false, $retry_after = null ) {
		return [
			'error'       => (string) $message,
			'code'        => (string) $code,
			'message'     => (string) $message,
			'retryable'   => (bool) $retryable,
			'retry_after' => null !== $retry_after ? (int) $retry_after : null,
			'request_id'  => self::request_id(),
		];
	}

	/** One JSON-RPC message → a response array, or null for a notification / client response. */
	public static function handle( array $m ) {
		$has_id = array_key_exists( 'id', $m );
		$id     = $has_id ? $m['id'] : null;
		if ( null !== $id && ! is_int( $id ) && ! is_string( $id ) && ! is_float( $id ) ) { $id = null; }
		if ( ! array_key_exists( 'method', $m ) && $has_id && ( array_key_exists( 'result', $m ) || array_key_exists( 'error', $m ) ) ) { return null; } // a client response
		if ( '2.0' !== ( $m['jsonrpc'] ?? null ) || ! is_string( $m['method'] ?? null ) || '' === $m['method'] ) { return self::rpc_error( $id, -32600, 'Invalid Request' ); }
		$method = $m['method'];
		if ( ! $has_id ) { return null; } // notifications/initialized, notifications/cancelled, …
		$p = isset( $m['params'] ) && is_array( $m['params'] ) ? $m['params'] : [];
		switch ( $method ) {
			case 'initialize':
				$want = (string) ( $p['protocolVersion'] ?? '' );
				self::record_event( 'initialize', self::$letter, '', 'ok', '' );
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [
					'protocolVersion' => in_array( $want, self::PROTOCOLS, true ) ? $want : self::PROTOCOLS[0],
					'capabilities'    => [
						'tools'   => [ 'listChanged' => false ],
						'prompts' => [ 'listChanged' => false ],
					],
					'serverInfo'      => [ 'name' => 'artasite', 'title' => 'ArtaSite (ArtaQuest/artasite)', 'version' => defined( 'AQ_VERSION' ) ? (string) AQ_VERSION : '0' ],
					'instructions'    => self::instructions(),
				] ];
			case 'ping':
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => (object) [] ];
			case 'tools/list':
				$vt = self::validated_tool_list();
				if ( ! $vt['ok'] ) {
					self::audit( self::$letter, 'tools/list', 'error:' . $vt['reason'] );
					self::record_event( 'tool_list_error', self::$letter, '', 'error', self::ERR_TOOL_LIST );
					if ( class_exists( '\\AQ\\Watchdog' ) && method_exists( '\\AQ\\Watchdog', 'alert' ) ) {
						Watchdog::alert( 'mcp_tool_list_unavailable', 'ArtaSite MCP tools/list validation failed', 'Reason: ' . $vt['reason'] . ' (request_id=' . self::request_id() . ')', true );
					}
					return self::rpc_error( $id, -32050, 'MCP tool list unavailable: ' . $vt['reason'], self::ERR_TOOL_LIST, true, 10 );
				}
				self::record_event( 'tools_list', self::$letter, '', 'ok', '' );
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [ 'tools' => $vt['tools'] ] ];
			case 'tools/call':
				// Protocol errors (MCP tools spec): an unknown tool or a missing/ill-typed argument is -32602;
				// failures while running a known tool are CallToolResults with isError.
				$name = $p['name'] ?? null;
				$args = $p['arguments'] ?? [];
				if ( ! is_string( $name ) || ! is_array( $args ) || ( $args && array_keys( $args ) === range( 0, count( $args ) - 1 ) ) ) {
					return self::rpc_error( $id, -32602, 'Invalid params: "name" must be a string and "arguments" an object.' );
				}
				if ( '' !== ( $why = self::bad_call( $name, $args ) ) ) { return self::rpc_error( $id, -32602, 'Invalid params: ' . $why ); }
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => self::call( $name, $args ) ];
			case 'resources/list':
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [ 'resources' => [] ] ];
			case 'prompts/list':
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [ 'prompts' => self::prompt_list() ] ];
			case 'prompts/get':
				$name = $p['name'] ?? null;
				$args = $p['arguments'] ?? [];
				if ( ! is_string( $name ) || ! is_array( $args ) ) { return self::rpc_error( $id, -32602, 'Invalid params: "name" must be a string and "arguments" an object.' ); }
				$res = self::get_prompt( $name, $args );
				if ( isset( $res['rpc_error'] ) ) { return self::rpc_error( $id, $res['rpc_error'][0], $res['rpc_error'][1] ); }
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => $res ];
		}
		return self::rpc_error( $id, -32601, 'Method not found: ' . $method );
	}

	private static function instructions() {
		return 'You are a Neon working on ArtaQuest/artasite under PROTOCOL.md (actor-critic). '
			. 'Call neon_whoami first (or mcp_health if diagnosing errors). Prefer task_context and gh_get_files to save tool calls; '
			. 'use gh_patch_files (with expected_head_sha) for targeted edits on large files. Work on a branch, never on main; '
			. 'open PRs as drafts (gh_create_pr) with Manager, Actor, Critic, verdict and "All MUSTs fixed" in the body. '
			. 'Around ~25 tool calls (or when _advisory appears), call task_checkpoint and end with "Continue needed — checkpoint saved." '
			. 'so the manager sends Continue. If any call fails, report the exact error code (e.g. MCP_RATE_LIMITED, GITHUB_RATE_LIMITED, '
			. 'MCP_SERVER_BUSY) verbatim and never describe a server error as Gemini quota. '
			. 'The critic must be a different Neon from the actor and submits via review_submit. Merges (gh_merge_pr) need green checks '
			. 'and the exact head SHA reviewed. Deploy = merge to main; confirm with site_version. Relay: relay_guard before power actions; '
			. 'never stop while live or within T-35; audio enhancer stays OFF.';
	}

	// ── Prompts (served from docs/neon-prompts/*.md via GitHub API) ──────────

	private static function prompts() {
		return [
			'actor'  => [
				'description' => 'Actor template: implement a task on a branch and open a draft PR.',
				'arguments'   => [
					[ 'name' => 'task', 'description' => 'Task specification', 'required' => true ],
					[ 'name' => 'neon', 'description' => 'Actor Neon (defaults to caller)', 'required' => false ],
					[ 'name' => 'pr', 'description' => 'Existing PR number, if any', 'required' => false ],
				],
			],
			'critic' => [
				'description' => 'Critic template: review a PR adversarially and call review_submit.',
				'arguments'   => [
					[ 'name' => 'pr', 'description' => 'PR number to review', 'required' => true ],
					[ 'name' => 'task', 'description' => 'Optional review context', 'required' => false ],
					[ 'name' => 'neon', 'description' => 'Critic Neon (defaults to caller)', 'required' => false ],
				],
			],
			'fix'    => [
				'description' => 'Actor fix-round template: resolve critic MUST/SHOULD findings.',
				'arguments'   => [
					[ 'name' => 'pr', 'description' => 'PR number to fix', 'required' => true ],
					[ 'name' => 'task', 'description' => 'Optional fix notes', 'required' => false ],
					[ 'name' => 'neon', 'description' => 'Actor Neon (defaults to caller)', 'required' => false ],
				],
			],
			'next'   => [
				'description' => 'Task-board template: pick, claim, execute, and report your next neon-task.',
				'arguments'   => [
					[ 'name' => 'neon', 'description' => 'Calling Neon (defaults to caller)', 'required' => false ],
				],
			],
		];
	}

	public static function prompt_list() {
		$out = [];
		foreach ( self::prompts() as $name => $meta ) {
			$out[] = [ 'name' => $name, 'description' => $meta['description'], 'arguments' => $meta['arguments'] ];
		}
		return $out;
	}

	public static function get_prompt( $name, array $args ) {
		$all = self::prompts();
		if ( ! isset( $all[ $name ] ) ) {
			return [ 'rpc_error' => [ -32602, 'Invalid params: unknown prompt ' . mb_substr( $name, 0, 60 ) ] ];
		}
		if ( $args && array_keys( $args ) === range( 0, count( $args ) - 1 ) ) {
			return [ 'rpc_error' => [ -32602, 'Invalid params: "arguments" must be an object of string values.' ] ];
		}
		foreach ( $args as $k => $v ) {
			if ( null !== $v && ! is_scalar( $v ) ) {
				return [ 'rpc_error' => [ -32602, 'Invalid params: argument ' . mb_substr( (string) $k, 0, 60 ) . ' must be a scalar value.' ] ];
			}
		}
		$meta = $all[ $name ];
		foreach ( $meta['arguments'] as $arg ) {
			if ( ! empty( $arg['required'] ) && ( ! isset( $args[ $arg['name'] ] ) || '' === trim( (string) $args[ $arg['name'] ] ) ) ) {
				return [ 'rpc_error' => [ -32602, 'Invalid params: missing argument: ' . $arg['name'] ] ];
			}
		}
		// Read from docs/neon-prompts/<name>.md on main via GitHub API so docs/ stays the single
		// source of truth (docs/ is not deployed inside wp-content/plugins/aquest/). Cached 5 min
		// in WordPress transients when running live; bypassed under the test seam Mcp::$http.
		$cache_key = 'aq_mcp_prompt_' . $name;
		$tpl = ( null === self::$http && function_exists( 'get_transient' ) ) ? get_transient( $cache_key ) : false;
		if ( ! is_string( $tpl ) || '' === $tpl ) {
			[ $code, $j ] = self::gh( 'GET', '/contents/docs/neon-prompts/' . $name . '.md?ref=main' );
			if ( 200 !== $code || ! isset( $j['content'] ) ) {
				self::audit( self::$letter, 'prompt:' . $name, 'error' );
				return [ 'rpc_error' => [ -32603, 'Could not load prompt template (GitHub HTTP ' . $code . ')' ] ];
			}
			$tpl = (string) base64_decode( (string) $j['content'] );
			if ( null === self::$http && function_exists( 'set_transient' ) ) {
				set_transient( $cache_key, $tpl, 300 );
			}
		}
		$neon = trim( (string) ( $args['neon'] ?? '' ) );
		if ( '' === $neon && '' !== self::$letter ) { $neon = 'Neon ' . self::$letter; }
		$text = self::redact( strtr( $tpl, [
			'{{pr}}'   => (string) ( $args['pr'] ?? '' ),
			'{{task}}' => (string) ( $args['task'] ?? '' ),
			'{{neon}}' => $neon,
		] ) );
		self::audit( self::$letter, 'prompt:' . $name, 'ok' );
		return [
			'description' => $meta['description'],
			'messages'    => [
				[ 'role' => 'user', 'content' => [ 'type' => 'text', 'text' => $text ] ],
			],
		];
	}

	// ── Tools ────────────────────────────────────────────────────────────────

	/** name => [ handler, description (<= 120 chars), properties, required ] */
	private static function tools() {
		$s  = function ( $d ) { return [ 'type' => 'string', 'description' => $d ]; };
		$i  = function ( $d ) { return [ 'type' => 'integer', 'description' => $d ]; };
		$b  = function ( $d ) { return [ 'type' => 'boolean', 'description' => $d ]; };
		$sa = function ( $d ) { return [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => $d ]; };
		if ( ! class_exists( '\\AQ\\McpCreateIssue', false ) && is_readable( __DIR__ . '/McpCreateIssue.php' ) ) { require_once __DIR__ . '/McpCreateIssue.php'; }
		return [
			'neon_whoami'       => [ 'whoami', 'Your Neon identity, team roster, protocol rules, and cached MCP health summary.', [], [] ],
			'mcp_health'        => [ 'mcp_health', 'MCP server health: version, tool schema hash, vault, GitHub auth, token expiry, rate limits.', [ 'refresh' => $b( 'Bypass cached GitHub rate_limit probe (default false)' ) ], [] ],
			'neon_send'         => [ 'neon_send', 'Send a message to one Neon (A-F), a list, or "all" (excludes sender).', [ 'to' => [ 'type' => [ 'string', 'array' ], 'items' => [ 'type' => 'string' ], 'description' => 'Recipient letter A-F, list, or "all"' ], 'subject' => $s( 'Subject (<= 200 chars)' ), 'body' => $s( 'Body (<= 8000 chars)' ), 'reply_to' => $i( 'Optional message id to reply to' ) ], [ 'to', 'subject', 'body' ] ],
			'neon_inbox'        => [ 'neon_inbox', 'Read messages addressed to you or broadcast, oldest first; marks read.', [ 'since' => $s( 'ISO-8601 timestamp or YYYY-MM-DD' ), 'unread_only' => $b( 'Only unread messages' ), 'limit' => $i( 'Max messages (default 20, max 100)' ) ], [] ],
			'neon_reply'        => [ 'neon_reply', 'Reply to sender or thread of message id if you are a recipient.', [ 'id' => $i( 'Message id to reply to' ), 'body' => $s( 'Reply body (<= 8000 chars)' ), 'to_thread' => $b( 'Post to full thread (default false)' ) ], [ 'id', 'body' ] ],
			'neon_sent'         => [ 'neon_sent', 'List messages you sent so you can inspect replies in context.', [ 'since' => $s( 'ISO-8601 timestamp or YYYY-MM-DD' ), 'limit' => $i( 'Max messages (default 20, max 100)' ) ], [] ],
			'site_version'      => [ 'site_version', 'Live plugin/theme version vs AQ_VERSION on main (equal = deployed).', [], [] ],
			'site_health'       => [ 'site_health', 'Site Health self-check: pass/warn/fail totals and non-passing checks.', [], [] ],
			'gh_get_file'       => [ 'gh_get_file', 'Read a repo file or list a directory at a ref; defaults to 400 lines on large files.', [ 'path' => $s( 'Repo path, e.g. PROTOCOL.md' ), 'ref' => $s( 'Branch, tag or SHA (default main)' ), 'start_line' => $i( 'First line, 1-based' ), 'end_line' => $i( 'Last line' ) ], [ 'path' ] ],
			'gh_get_files'      => [ 'gh_get_files', 'Read up to 10 repo files (optional line ranges) in one call to save tool turns.', [
				'files' => [ 'type' => 'array', 'description' => '1-10 file requests: { path, start_line?, end_line? }', 'items' => [ 'type' => 'object', 'properties' => [ 'path' => $s( 'Repo path' ), 'start_line' => $i( 'First line, 1-based' ), 'end_line' => $i( 'Last line' ) ], 'required' => [ 'path' ] ] ],
				'ref'   => $s( 'Branch, tag or SHA (default main)' ),
			], [ 'files' ] ],
			'gh_tree'           => [ 'gh_tree', 'List repo files recursively under a path prefix at a ref.', [ 'prefix' => $s( 'Path prefix' ), 'ref' => $s( 'Default main' ) ], [] ],
			'gh_search'         => [ 'gh_search', 'Search code in ArtaQuest/artasite on the default branch.', [ 'query' => $s( 'Search terms' ) ], [ 'query' ] ],
			'gh_branches'       => [ 'gh_branches', 'List repository branches with their head SHA.', [], [] ],
			'gh_compare'        => [ 'gh_compare', 'Diff two refs: commits and per-file patches.', [ 'base' => $s( 'Default main' ), 'head' => $s( 'Branch or SHA' ), 'include_generated' => $b( 'Include lockfiles, minified and generated files' ) ], [ 'head' ] ],
			'gh_create_branch'  => [ 'gh_create_branch', 'Create a branch from a ref (default main).', [ 'branch' => $s( 'New branch name' ), 'from' => $s( 'Default main' ) ], [ 'branch' ] ],
			'gh_patch_files'    => [ 'gh_patch_files', 'Apply targeted search/replace edits on a branch with expected_head_sha and full guards.', [
				'branch'            => $s( 'Target branch (never main)' ),
				'expected_head_sha' => $s( 'Expected 40-char branch head SHA (prevents clobbering)' ),
				'message'           => $s( 'Commit message (no Co-authored-by)' ),
				'patches'           => [ 'type' => 'array', 'description' => '1-20 edits: { path, find, replace, replace_all? }', 'items' => [ 'type' => 'object', 'properties' => [ 'path' => $s( 'Repo path' ), 'find' => $s( 'Exact substring to replace' ), 'replace' => $s( 'Replacement text' ), 'replace_all' => $b( 'Replace all matches (default false = require unique match)' ) ], 'required' => [ 'path', 'find', 'replace' ] ] ],
			], [ 'branch', 'expected_head_sha', 'message', 'patches' ] ],
			'gh_commit_files'   => [ 'gh_commit_files', 'Commit 1-100 file edits/deletes to a non-main branch; blocks secrets and trailers.', [ 'branch' => $s( 'Target branch' ), 'message' => $s( 'Commit message' ), 'files' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'properties' => [ 'path' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'delete' => [ 'type' => 'boolean' ], 'executable' => [ 'type' => 'boolean', 'description' => 'Set +x (default keeps current mode)' ] ], 'required' => [ 'path' ] ] ] ], [ 'branch', 'message', 'files' ] ],
			'gh_list_issues'    => [ 'gh_list_issues', 'List repository issues compactly (excludes pull requests).', [ 'labels' => $s( 'Comma-separated label filter' ), 'state' => $s( 'open (default), closed or all' ), 'since' => $s( 'ISO-8601 timestamp or YYYY-MM-DD' ) ], [] ],
			'gh_issue_get'      => [ 'gh_issue_get', 'Get issue title, body, state, labels, author, timestamps, and PR flag.', [ 'number' => $i( 'Issue number' ) ], [ 'number' ] ],
			'gh_issue_comments' => [ 'gh_issue_comments', 'List issue comments chronologically with since/limit and truncation caps.', [ 'number' => $i( 'Issue number' ), 'since' => $s( 'ISO-8601 timestamp or YYYY-MM-DD' ), 'limit' => $i( 'Max comments (default 20, max 100)' ) ], [ 'number' ] ],
			'gh_create_issue'   => McpCreateIssue::tool_spec(),
			'gh_list_prs'       => [ 'gh_list_prs', 'List pull requests (open, closed, or all).', [ 'state' => $s( 'open (default), closed or all' ) ], [] ],
			'gh_get_pr'         => [ 'gh_get_pr', 'Get PR body, head SHA, draft/mergeable state, and check runs.', [ 'number' => $i( 'PR number' ) ], [ 'number' ] ],
			'gh_pr_files'       => [ 'gh_pr_files', 'List PR changed files and patches (paginated; skips lock/minified/generated by default).', [ 'number' => $i( 'PR number' ), 'page' => $i( 'Page (default 1)' ), 'per_page' => $i( 'Files per page (default 20, max 100)' ), 'include_generated' => $b( 'Include lockfiles, minified and generated files' ) ], [ 'number' ] ],
			'gh_pr_comments'    => [ 'gh_pr_comments', 'List PR issue comments and review comments compactly (author, created_at, body).', [ 'pr' => $i( 'PR number' ), 'limit' => $i( 'Max comments returned (default 20, max 100)' ), 'since' => $s( 'ISO-8601 timestamp or YYYY-MM-DD lower bound' ) ], [ 'pr' ] ],
			'gh_create_pr'      => [ 'gh_create_pr', 'Open a PR into main (draft by default) following PROTOCOL.md.', [ 'head' => $s( 'Branch' ), 'title' => $s( 'Title' ), 'body' => $s( 'Body' ), 'draft' => $b( 'Default true' ) ], [ 'head', 'title', 'body' ] ],
			'gh_update_pr'      => [ 'gh_update_pr', 'Update a PR title, body, state, or mark ready for review.', [ 'number' => $i( 'PR number' ), 'title' => $s( 'New title' ), 'body' => $s( 'New body' ), 'ready' => $b( 'true = mark ready' ), 'state' => $s( 'open or closed' ) ], [ 'number' ] ],
			'gh_comment'        => [ 'gh_comment', 'Post a Markdown comment on a PR or issue.', [ 'number' => $i( 'PR/issue number' ), 'body' => $s( 'Markdown' ) ], [ 'number', 'body' ] ],
			'review_submit'     => [ 'review_submit', 'Submit a critic review comment and update PR protocol fields; blocks self-review.', [ 'number' => $i( 'PR number' ), 'verdict' => [ 'type' => 'string', 'enum' => [ 'APPROVE', 'REQUEST_CHANGES' ], 'description' => 'APPROVE or REQUEST_CHANGES' ], 'score' => [ 'type' => 'number', 'description' => 'Score 1-10' ], 'must' => $sa( 'Blocking MUST findings' ), 'should' => $sa( 'Recommended SHOULD findings' ), 'nit' => $sa( 'Minor NIT findings' ), 'model_fallback' => $b( 'True if fallback model used' ), 'chat_url' => $s( 'Review chat URL' ) ], [ 'number', 'verdict', 'score' ] ],
			'task_next'         => [ 'task_next', 'Return the oldest open neon-task issue for the calling Neon (derived from token) or unassigned.', [ 'neon' => $s( 'Optional; must match caller Neon from token if provided' ) ], [] ],
			'task_claim'        => [ 'task_claim', 'Claim an open neon-task issue with your Neon label and comment; refuses if claimed by another Neon.', [ 'issue' => $i( 'GitHub issue number' ) ], [ 'issue' ] ],
			'task_report'       => [ 'task_report', 'Post a terse status comment on your claimed neon-task issue and close it on done.', [ 'issue' => $i( 'GitHub issue number' ), 'status' => [ 'type' => 'string', 'enum' => [ 'in_progress', 'blocked', 'done' ], 'description' => 'in_progress, blocked, or done' ], 'summary' => $s( 'Terse status summary' ), 'pr' => $i( 'Optional PR number' ) ], [ 'issue', 'status', 'summary' ] ],
			'task_context'      => [ 'task_context', 'Fetch issue, recent comments, matching open PR, and optional repo file index in one call.', [ 'issue' => $i( 'Issue number' ), 'comments_limit' => $i( 'Recent comments (default 10, max 50)' ), 'path_prefix' => $s( 'Optional repo path prefix for file index' ), 'include_pr' => $b( 'Include matching open PR (default true)' ) ], [ 'issue' ] ],
			'task_checkpoint'   => [ 'task_checkpoint', 'Save findings and next step to a GitHub issue before hitting turn limits; resets call hint.', [ 'issue' => $i( 'Issue number' ), 'summary' => $s( 'Findings / progress so far' ), 'next_step' => $s( 'Exact next step after Continue' ), 'branch' => $s( 'Optional branch name' ), 'pr' => $i( 'Optional PR number' ), 'status' => $s( 'in_progress | blocked | ready_for_review' ) ], [ 'issue', 'summary', 'next_step' ] ],
			'gh_ci'             => [ 'gh_ci', 'Get CI check runs (status, conclusion, job id) and workflow runs for a ref.', [ 'ref' => $s( 'Branch or SHA' ) ], [ 'ref' ] ],
			'gh_ci_log'         => [ 'gh_ci_log', 'Get the failing step tail of an Actions job log (default 8000 chars).', [ 'job_id' => $i( 'Job id from gh_ci' ), 'tail' => $i( 'Max chars from end (default 8000)' ), 'full' => $b( 'Return full log tail instead of failing step only' ) ], [ 'job_id' ] ],
			'gh_rerun'          => [ 'gh_rerun', 'Re-run failed jobs of a GitHub Actions workflow run.', [ 'run_id' => $i( 'Workflow run id' ) ], [ 'run_id' ] ],
			'gh_update_branch'  => [ 'gh_update_branch', 'Sync a PR branch with main (triggers CI on the new head).', [ 'number' => $i( 'PR number' ) ], [ 'number' ] ],
			'gh_merge_pr'       => [ 'gh_merge_pr', 'Squash-merge a ready, green PR matching expected_head_sha with a clean body.', [ 'number' => $i( 'PR number' ), 'expected_head_sha' => $s( 'Reviewed head SHA' ), 'body' => $s( 'Plain-prose body (no Key: value lines)' ) ], [ 'number', 'expected_head_sha' ] ],
			'relay_status'      => [ 'relay_status', 'Relay VM power, /healthz, live flag, 48h episode windows, and scheduler log.', [], [] ],
			'relay_guard'       => [ 'relay_guard', 'Check if relay shutdown is safe (blocks if live, silent, or in T-35..end+30).', [ 'margin_min' => $i( 'Extra buffer minutes before next window (default 0)' ) ], [] ],
			'relay_start'       => [ 'relay_start', 'Start the relay VM now (held up 2h, checked as usual).', [], [] ],
			'relay_checks'      => [ 'relay_checks', 'Run relay pre-show checks now (refused while live).', [], [] ],
			'relay_stop'        => [ 'relay_stop', 'Deallocate the relay VM if relay_guard allows it.', [], [] ],
			'relay_logs'        => [ 'relay_logs', 'Start a job that tails relay or caddy docker logs on the relay VM; poll relay_job.', [ 'service' => $s( 'relay (default) or caddy' ), 'lines' => $i( 'Tail lines 1-500 (default 200)' ) ], [] ],
			'relay_exec'        => [ 'relay_exec', 'Start an allowlisted relay VM action: ps, disk, relay_version, restart_relay (guarded).', [ 'action' => $s( 'ps, disk, relay_version or restart_relay' ) ], [ 'action' ] ],
			'relay_deploy'      => [ 'relay_deploy', 'Deploy the relay at a GitHub-verified commit to the VM (relay_guard, one at a time).', [ 'ref' => $s( 'Branch, tag or SHA (default main)' ) ], [] ],
			'relay_rollback'    => [ 'relay_rollback', 'Roll the relay VM back to the previous deploy (relay_guard, one at a time).', [], [] ],
			'relay_job'         => [ 'relay_job', 'Poll a relay ops job: state, exit code, scrubbed output; cleans up when done.', [ 'job' => $s( 'Job id (aq-ops-...) from relay_logs/exec/deploy/rollback' ) ], [ 'job' ] ],
			'mail_list'         => [ 'mail_list', 'List recent messages in Titan mailbox A (arash@) or B (support@).', [ 'mailbox' => $s( 'A or B (default A)' ), 'limit' => $i( 'Default 10, max 50' ), 'since_min' => $i( 'Last N minutes' ) ], [] ],
			'mail_read'         => [ 'mail_read', 'Read one plain-text message from Titan mailbox A or B by UID.', [ 'mailbox' => $s( 'A or B' ), 'uid' => $i( 'Message UID from mail_list' ) ], [ 'uid' ] ],
			'mail_codes'        => [ 'mail_codes', 'Extract 6-8 digit or G-xxxxxx verification codes from recent Titan mail.', [ 'mailbox' => $s( 'A or B (default A)' ), 'since_min' => $i( 'Default 30' ) ], [] ],
		];
	}

	public static function tool_list() {
		if ( null !== self::$tools_override ) {
			return is_callable( self::$tools_override ) ? (array) call_user_func( self::$tools_override ) : (array) self::$tools_override;
		}
		$out = [];
		foreach ( self::tools() as $name => [ , $desc, $props, $req ] ) {
			$schema = [ 'type' => 'object', 'properties' => $props ? $props : (object) [] ];
			if ( $req ) { $schema['required'] = $req; }
			$out[] = [ 'name' => $name, 'description' => $desc, 'inputSchema' => $schema ];
		}
		return $out;
	}

	/** Validate tool_list() so tools/list can never silently return an empty, partial, or broken set. */
	public static function validated_tool_list() {
		$tools = self::tool_list();
		if ( ! is_array( $tools ) || ! $tools ) {
			return [ 'ok' => false, 'tools' => [], 'reason' => 'tool list is empty' ];
		}
		$seen = [];
		foreach ( $tools as $idx => $t ) {
			if ( ! is_array( $t ) ) {
				return [ 'ok' => false, 'tools' => [], 'reason' => 'tool entry #' . $idx . ' is not an object' ];
			}
			$name = $t['name'] ?? '';
			$desc = $t['description'] ?? '';
			$sch  = $t['inputSchema'] ?? null;
			if ( ! is_string( $name ) || '' === trim( $name ) ) {
				return [ 'ok' => false, 'tools' => [], 'reason' => 'tool entry #' . $idx . ' missing name' ];
			}
			if ( isset( $seen[ $name ] ) ) {
				return [ 'ok' => false, 'tools' => [], 'reason' => 'duplicate tool ' . $name ];
			}
			if ( ! is_string( $desc ) || '' === trim( $desc ) || mb_strlen( $desc ) > 120 ) {
				return [ 'ok' => false, 'tools' => [], 'reason' => 'invalid description on tool ' . $name ];
			}
			if ( ! is_array( $sch ) || 'object' !== ( $sch['type'] ?? '' ) || ! array_key_exists( 'properties', $sch ) ) {
				return [ 'ok' => false, 'tools' => [], 'reason' => 'invalid inputSchema on tool ' . $name ];
			}
			$seen[ $name ] = true;
		}
		$missing = [];
		foreach ( self::CORE_TOOLS as $req_name ) {
			if ( ! isset( $seen[ $req_name ] ) ) { $missing[] = $req_name; }
		}
		if ( $missing ) {
			return [ 'ok' => false, 'tools' => [], 'reason' => 'missing core tool(s): ' . implode( ', ', $missing ) ];
		}
		return [ 'ok' => true, 'tools' => $tools, 'reason' => '' ];
	}

	/** Short SHA-256 fingerprint of the canonical tool list for health & drift checks. */
	public static function tool_schema_hash() {
		$enc = wp_json_encode( self::tool_list(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return substr( hash( 'sha256', (string) $enc ), 0, 16 );
	}

	/** Strict JSON-Schema type check for one tool argument; '' = ok. */
	private static function check_arg_type( $field, $val, array $schema ) {
		$types = isset( $schema['type'] ) ? ( is_array( $schema['type'] ) ? $schema['type'] : [ $schema['type'] ] ) : [];
		if ( ! $types ) { return ''; }
		foreach ( $types as $type ) {
			if ( 'string' === $type && is_string( $val ) ) { return ''; }
			if ( 'integer' === $type && is_int( $val ) ) { return ''; }
			if ( 'number' === $type && ( is_int( $val ) || is_float( $val ) ) ) { return ''; }
			if ( 'boolean' === $type && is_bool( $val ) ) { return ''; }
			if ( 'array' === $type && is_array( $val ) && ( ! $val || array_keys( $val ) === range( 0, count( $val ) - 1 ) ) ) {
				$item_type = $schema['items']['type'] ?? '';
				if ( 'string' === $item_type ) {
					$bad = false;
					foreach ( $val as $item ) {
						if ( ! is_string( $item ) ) { $bad = true; break; }
					}
					if ( ! $bad ) { return ''; }
					return 'argument ' . $field . ' must be an array of strings';
				} elseif ( 'object' === $item_type ) {
					$item_props = is_array( $schema['items']['properties'] ?? null ) ? $schema['items']['properties'] : [];
					foreach ( $val as $idx => $item ) {
						if ( ! is_array( $item ) || ( $item && array_keys( $item ) === range( 0, count( $item ) - 1 ) ) ) {
							return 'argument ' . $field . ' must be an array of objects';
						}
						foreach ( $item_props as $pk => $pschema ) {
							if ( ! array_key_exists( $pk, $item ) ) { continue; }
							if ( 'boolean' === ( $pschema['type'] ?? '' ) && ! is_bool( $item[ $pk ] ) ) {
								return 'argument ' . $field . '[' . $idx . '].' . $pk . ' must be a boolean';
							}
						}
					}
					return '';
				} else {
					return '';
				}
			}
		}
		$joined = implode( ' or ', $types );
		return 'argument ' . $field . ' must be ' . ( in_array( $joined[0] ?? '', [ 'a', 'e', 'i', 'o', 'u' ], true ) ? 'an ' : 'a ' ) . $joined;
	}

	/** Why a tools/call can't be dispatched (unknown tool, missing required argument, wrong type), or ''. */
	private static function bad_call( $name, array $args ) {
		$tools = self::tools();
		if ( ! isset( $tools[ $name ] ) ) { return 'unknown tool ' . mb_substr( $name, 0, 60 ); }
		foreach ( $tools[ $name ][3] as $r ) {
			if ( ! array_key_exists( $r, $args ) || null === $args[ $r ] ) { return 'missing argument: ' . $r; }
		}
		foreach ( $tools[ $name ][2] as $k => $schema ) {
			if ( ! array_key_exists( $k, $args ) ) { continue; }
			$err = self::check_arg_type( $k, $args[ $k ], $schema );
			if ( '' !== $err ) { return $err; }
		}
		foreach ( $tools[ $name ][3] as $r ) {
			if ( is_string( $args[ $r ] ) && '' === $args[ $r ] ) { return 'missing argument: ' . $r; }
		}
		return '';
	}

	/** Run a tool → MCP CallToolResult. Errors are tool results (isError), not protocol errors. */
	public static function call( $name, array $args ) {
		if ( '' !== ( $why = self::bad_call( $name, $args ) ) ) { return self::result( [ 'error' => $why ], true, $name ); }
		$tools = self::tools();
		try {
			$out = call_user_func( [ __CLASS__, 't_' . $tools[ $name ][0] ], $args );
		} catch ( \InvalidArgumentException $e ) {
			$out = [ 'error' => 'invalid argument: ' . mb_substr( $e->getMessage(), 0, 200 ) ];
		} catch ( \Throwable $e ) {
			$out = [ 'error' => 'internal error: ' . mb_substr( $e->getMessage(), 0, 200 ) ];
		}
		$err = is_array( $out ) && isset( $out['error'] );
		if ( $err || ! in_array( $tools[ $name ][0], [ 'neon_send', 'neon_reply' ], true ) ) {
			self::audit( self::$letter, $name, $err ? 'error' : 'ok' );
		}
		if ( $err ) {
			$ec = is_array( $out ) && isset( $out['code'] ) ? (string) $out['code'] : '';
			self::record_event( 'tool_call', self::$letter, $name, 'error', $ec );
		}
		if ( '' !== self::$letter && 'task_checkpoint' !== $name ) {
			$tc = self::bump_turn_calls( self::$letter );
			if ( ! $err && is_array( $out ) && $tc >= self::CHECKPOINT_HINT_CALLS ) {
				$out['_advisory'] = [
					'calls_since_checkpoint' => $tc,
					'recommended_max'        => self::CHECKPOINT_HINT_CALLS,
					'action'                 => 'Call task_checkpoint and end with "Continue needed — checkpoint saved." so the manager can send Continue.',
				];
			}
		}
		$res = self::result( $out, $err, $name );
		if ( class_exists( '\\AQ\\NeonActivity' ) ) {
			NeonActivity::record( self::$letter, $name, ! $err, $args, (string) ( $res['content'][0]['text'] ?? '' ) );
		}
		return $res;
	}

	/** Rolling 15-minute per-Neon tool call counter since last task_checkpoint (advisory only). */
	private static function turn_call_count( $letter ) {
		if ( '' === $letter ) { return 0; }
		$now = self::now();
		if ( isset( self::$turn_calls[ $letter ] ) && ( $now - (int) self::$turn_calls[ $letter ]['since'] ) <= self::CHECKPOINT_WINDOW_S ) {
			return (int) self::$turn_calls[ $letter ]['n'];
		}
		if ( function_exists( 'get_transient' ) ) {
			$tr = get_transient( 'aq_mcp_turn_' . $letter );
			if ( is_array( $tr ) && ( $now - (int) ( $tr['since'] ?? 0 ) ) <= self::CHECKPOINT_WINDOW_S ) {
				self::$turn_calls[ $letter ] = [ 'n' => (int) ( $tr['n'] ?? 0 ), 'since' => (int) $tr['since'] ];
				return self::$turn_calls[ $letter ]['n'];
			}
		}
		return 0;
	}

	private static function bump_turn_calls( $letter ) {
		$now   = self::now();
		$cur   = self::turn_call_count( $letter );
		$since = isset( self::$turn_calls[ $letter ]['since'] ) && $cur > 0 ? (int) self::$turn_calls[ $letter ]['since'] : $now;
		$next  = [ 'n' => $cur + 1, 'since' => $since ];
		self::$turn_calls[ $letter ] = $next;
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'aq_mcp_turn_' . $letter, $next, self::CHECKPOINT_WINDOW_S );
		}
		return $next['n'];
	}

	public static function reset_turn_calls( $letter = '' ) {
		if ( '' === $letter ) {
			self::$turn_calls = [];
			return;
		}
		unset( self::$turn_calls[ $letter ] );
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'aq_mcp_turn_' . $letter );
		}
	}

	private static function truncation_hint( $tool ) {
		$hints = [
			'gh_get_file'       => 'start_line/end_line',
			'gh_pr_files'       => 'page/per_page',
			'gh_pr_comments'    => 'limit or since',
			'gh_issue_comments' => 'limit or since',
			'gh_ci_log'         => 'tail or full:true',
			'gh_tree'           => 'a narrower prefix',
			'gh_search'         => 'a narrower query',
			'gh_compare'        => 'gh_get_file on specific paths',
			'mail_read'         => 'mail_codes or a shorter message',
			'neon_inbox'        => 'limit or since',
			'neon_sent'         => 'limit or since',
		];
		return $hints[ $tool ] ?? 'narrower arguments or pagination';
	}

	private static function result( $out, $err, $tool = '' ) {
		$text = is_string( $out ) ? $out : wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( false === $text ) { $text = '[the result could not be encoded as JSON]'; }
		$text = self::redact( (string) $text );
		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			$text = mb_substr( $text, 0, self::MAX_TEXT ) . "\n…[truncated, ask for more with " . self::truncation_hint( $tool ) . ']';
		}
		return [ 'content' => [ [ 'type' => 'text', 'text' => $text ] ], 'isError' => (bool) $err ];
	}

	/** Belt and braces: the server's own credentials never leave in a tool result. */
	public static function redact( $text ) {
		foreach ( [ 'GITHUB_MCP_TOKEN', 'CAST_RELAY_AZ_CLIENT_SECRET', 'CAST_RELAY_OPS_AZ_CLIENT_SECRET', 'MAIL_TITAN_PASSWORD', 'CAST_LIVE_RELAY_SECRET' ] as $k ) {
			$v = (string) Secrets::get( $k );
			if ( strlen( $v ) >= 8 ) { $text = str_replace( $v, '[redacted]', $text ); }
		}
		$text = (string) preg_replace_callback( '#(wp-json/aq/v1/mcp/)([A-Za-z0-9_-]{32,})#', function ( $m ) { return $m[1] . '[redacted]'; }, $text );
		return $text;
	}

	private static function now() { return null !== self::$now ? (int) self::$now : time(); }

	private static function parse_since_ts( $since ) {
		$s = trim( (string) $since );
		if ( '' === $s ) { return [ null, '' ]; }
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $s ) ) {
			$s .= 'T00:00:00Z';
		} elseif ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/i', $s ) ) {
			return [ null, 'since must be an ISO-8601 timestamp' ];
		}
		$ts = strtotime( $s );
		if ( false === $ts ) { return [ null, 'since must be a valid ISO-8601 timestamp' ]; }
		return [ (int) $ts, '' ];
	}

	// ── Neon mailbox (aq_mcp_msgs + aq_mcp_reads) ──────────────────────────

	private static function use_mem_mailbox() {
		return is_array( self::$mailbox ) || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] );
	}

	/** Self-install aq_mcp_msgs and aq_mcp_reads (idempotent, version-gated; same pattern as Notify/Api). */
	public static function ensure_mailbox_tables() {
		if ( self::use_mem_mailbox() ) { return; }
		if ( function_exists( 'get_option' ) && get_option( 'aq_mcp_table_version' ) === self::MAILBOX_SCHEMA_V ) { return; }
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) { return; }
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$p       = $wpdb->prefix;
		dbDelta( "CREATE TABLE {$p}aq_mcp_msgs (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			thread_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			reply_to BIGINT UNSIGNED NOT NULL DEFAULT 0,
			from_letter CHAR(1) NOT NULL DEFAULT '',
			to_letters VARCHAR(32) NOT NULL DEFAULT '',
			subject VARCHAR(200) NOT NULL DEFAULT '',
			body MEDIUMTEXT NULL,
			created_at INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY thread_id (thread_id, id),
			KEY from_id (from_letter, id),
			KEY created_id (created_at, id)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$p}aq_mcp_reads (
			letter CHAR(1) NOT NULL DEFAULT '',
			last_read_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_at INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (letter)
		) {$charset};" );
		if ( function_exists( 'update_option' ) ) {
			update_option( 'aq_mcp_table_version', self::MAILBOX_SCHEMA_V, true );
		}
	}

	private static function &mailbox_ref() {
		if ( ! is_array( self::$mailbox ) ) {
			self::$mailbox = [ 'msgs' => [], 'next_id' => 1, 'reads' => [], 'rate' => [] ];
		}
		return self::$mailbox;
	}

	private static function normalize_recipients( $to, $sender ) {
		if ( is_string( $to ) && 0 === strcasecmp( trim( $to ), 'all' ) ) {
			$out = [];
			foreach ( self::LETTERS as $l ) {
				if ( $l !== $sender ) { $out[] = $l; }
			}
			return [ $out, '' ];
		}
		$raw_list = is_array( $to ) ? $to : ( is_string( $to ) ? preg_split( '/[\s,;]+/', trim( $to ) ) : [] );
		if ( ! is_array( $raw_list ) || ! $raw_list ) {
			return [ [], 'to must be a Neon letter A-F, an array of letters, or "all"' ];
		}
		$out = [];
		foreach ( $raw_list as $item ) {
			if ( ! is_string( $item ) ) { return [ [], 'to must contain Neon letters A-F' ]; }
			$trimmed = trim( $item );
			if ( '' === $trimmed ) { continue; }
			if ( 0 === strcasecmp( $trimmed, 'all' ) ) {
				foreach ( self::LETTERS as $l ) {
					if ( $l !== $sender && ! in_array( $l, $out, true ) ) { $out[] = $l; }
				}
				continue;
			}
			$parsed = self::parse_neon_arg( $trimmed );
			if ( '' === $parsed ) { return [ [], 'invalid recipient "' . mb_substr( $trimmed, 0, 20 ) . '" — expected A-F or "all"' ]; }
			if ( $parsed !== $sender && ! in_array( $parsed, $out, true ) ) {
				$out[] = $parsed;
			}
		}
		if ( ! $out ) {
			return [ [], 'to must include at least one recipient other than sender ' . $sender ];
		}
		return [ $out, '' ];
	}

	private static function check_msg_rate( $letter ) {
		$now = self::now();
		if ( self::use_mem_mailbox() ) {
			$st = &self::mailbox_ref();
			$bucket = $st['rate'][ $letter ] ?? [];
			$kept = [];
			foreach ( (array) $bucket as $ts ) {
				if ( (int) $ts > $now - self::MSG_RATE_WIN ) { $kept[] = (int) $ts; }
			}
			if ( count( $kept ) >= self::MSG_RATE_LIMIT ) {
				$st['rate'][ $letter ] = $kept;
				return 'rate limit exceeded (' . self::MSG_RATE_LIMIT . ' sends per ' . self::MSG_RATE_WIN . 's)';
			}
			$kept[] = $now;
			$st['rate'][ $letter ] = $kept;
			return '';
		}
		if ( class_exists( '\\AQ\\Rest' ) ) {
			// Per-Neon identity key (neon:<letter>), IP-independent like mcp_calls_<letter>.
			$msg_rl = self::check_rate_limit( 'mcp_msg_send_' . $letter, self::MSG_RATE_LIMIT, self::MSG_RATE_WIN, 'neon:' . $letter );
			if ( ! empty( $msg_rl['limited'] ) ) {
				return 'rate limit exceeded (' . self::MSG_RATE_LIMIT . ' sends per ' . self::MSG_RATE_WIN . 's)';
			}
		}
		return '';
	}

	private static function find_msg( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) { return null; }
		if ( self::use_mem_mailbox() ) {
			$st = &self::mailbox_ref();
			foreach ( (array) ( $st['msgs'] ?? [] ) as $m ) {
				if ( (int) ( $m['id'] ?? 0 ) === $id ) { return $m; }
			}
			return null;
		}
		global $wpdb;
		self::ensure_mailbox_tables();
		$tbl = $wpdb->prefix . 'aq_mcp_msgs';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tbl}` WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	private static function insert_msg( $from, array $to_list, $subject, $body, $reply_to = 0, $thread_id = 0 ) {
		$now        = self::now();
		$to_letters = implode( ',', $to_list );
		$reply_to   = max( 0, (int) $reply_to );
		$thread_id  = max( 0, (int) $thread_id );

		if ( self::use_mem_mailbox() ) {
			$st  = &self::mailbox_ref();
			$id  = (int) ( $st['next_id'] ?? 1 );
			$st['next_id'] = $id + 1;
			$tid = $thread_id > 0 ? $thread_id : $id;
			$row = [
				'id'          => $id,
				'thread_id'   => $tid,
				'reply_to'    => $reply_to,
				'from_letter' => $from,
				'to_letters'  => $to_letters,
				'subject'     => $subject,
				'body'        => $body,
				'created_at'  => $now,
			];
			$st['msgs'][] = $row;
			if ( count( $st['msgs'] ) > self::MAX_MSG_KEEP ) {
				$st['msgs'] = array_slice( $st['msgs'], -self::MAX_MSG_KEEP );
			}
			return $row;
		}

		global $wpdb;
		self::ensure_mailbox_tables();
		$tbl = $wpdb->prefix . 'aq_mcp_msgs';
		$ok  = $wpdb->insert(
			$tbl,
			[
				'thread_id'   => $thread_id,
				'reply_to'    => $reply_to,
				'from_letter' => $from,
				'to_letters'  => $to_letters,
				'subject'     => $subject,
				'body'        => $body,
				'created_at'  => $now,
			],
			[ '%d', '%d', '%s', '%s', '%s', '%s', '%d' ]
		);
		$id = (int) $wpdb->insert_id;
		if ( false === $ok || $id <= 0 ) {
			return null;
		}
		$tid = $thread_id > 0 ? $thread_id : $id;
		if ( 0 === $thread_id ) {
			$wpdb->update( $tbl, [ 'thread_id' => $tid ], [ 'id' => $id ], [ '%d' ], [ '%d' ] );
		}
		if ( self::MAX_MSG_KEEP > 0 ) {
			$cutoff = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM `{$tbl}` ORDER BY id DESC LIMIT 1 OFFSET %d",
				self::MAX_MSG_KEEP
			) );
			if ( $cutoff > 0 ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM `{$tbl}` WHERE id <= %d", $cutoff ) );
			}
		}
		return [
			'id'          => $id,
			'thread_id'   => $tid,
			'reply_to'    => $reply_to,
			'from_letter' => $from,
			'to_letters'  => $to_letters,
			'subject'     => $subject,
			'body'        => $body,
			'created_at'  => $now,
		];
	}

	private static function format_msg_row( array $m, $last_read_id = 0 ) {
		$id = (int) ( $m['id'] ?? 0 );
		$to = array_values( array_filter( explode( ',', (string) ( $m['to_letters'] ?? '' ) ), 'strlen' ) );
		return [
			'id'         => $id,
			'from'       => (string) ( $m['from_letter'] ?? '' ),
			'to'         => $to,
			'subject'    => (string) ( $m['subject'] ?? '' ),
			'body'       => (string) ( $m['body'] ?? '' ),
			'reply_to'   => (int) ( $m['reply_to'] ?? 0 ),
			'thread'     => (int) ( $m['thread_id'] ?? $id ),
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $m['created_at'] ?? 0 ) ),
			'unread'     => $id > (int) $last_read_id,
		];
	}

	private static function get_last_read( $letter ) {
		if ( self::use_mem_mailbox() ) {
			$st = &self::mailbox_ref();
			return (int) ( $st['reads'][ $letter ] ?? 0 );
		}
		global $wpdb;
		self::ensure_mailbox_tables();
		$tbl = $wpdb->prefix . 'aq_mcp_reads';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT last_read_id FROM `{$tbl}` WHERE letter = %s", $letter ) );
	}

	private static function set_last_read( $letter, $max_id ) {
		$max_id = (int) $max_id;
		if ( $max_id <= 0 ) { return; }
		if ( self::use_mem_mailbox() ) {
			$st = &self::mailbox_ref();
			$cur = (int) ( $st['reads'][ $letter ] ?? 0 );
			if ( $max_id > $cur ) { $st['reads'][ $letter ] = $max_id; }
			return;
		}
		global $wpdb;
		self::ensure_mailbox_tables();
		$tbl = $wpdb->prefix . 'aq_mcp_reads';
		$cur = self::get_last_read( $letter );
		if ( $max_id <= $cur ) { return; }
		$now = self::now();
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO `{$tbl}` (letter, last_read_id, updated_at) VALUES (%s, %d, %d)
			 ON DUPLICATE KEY UPDATE last_read_id = GREATEST(last_read_id, VALUES(last_read_id)), updated_at = VALUES(updated_at)",
			$letter, $max_id, $now
		) );
	}

	private static function t_neon_send( $a ) {
		if ( '' === self::$letter || ! in_array( self::$letter, self::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		if ( array_key_exists( 'from', $a ) && null !== $a['from'] && ( ! is_string( $a['from'] ) || '' !== trim( $a['from'] ) ) ) {
			return [ 'error' => 'refused: from argument is not allowed — sender is always derived from the auth token' ];
		}
		$subject = (string) ( $a['subject'] ?? '' );
		$body    = (string) ( $a['body'] ?? '' );
		if ( '' === trim( $subject ) ) { return [ 'error' => 'subject must not be empty' ]; }
		if ( '' === trim( $body ) ) { return [ 'error' => 'body must not be empty' ]; }
		if ( mb_strlen( $subject ) > self::MAX_MSG_SUBJECT ) {
			return [ 'error' => 'subject exceeds maximum length of ' . self::MAX_MSG_SUBJECT . ' characters' ];
		}
		if ( mb_strlen( $body ) > self::MAX_MSG_BODY ) {
			return [ 'error' => 'body exceeds maximum length of ' . self::MAX_MSG_BODY . ' characters' ];
		}
		if ( '' !== ( $w = self::looks_secret( $subject ) ) ) {
			return [ 'error' => 'refused: subject contains what looks like ' . $w ];
		}
		if ( '' !== ( $w = self::looks_secret( $body ) ) ) {
			return [ 'error' => 'refused: body contains what looks like ' . $w ];
		}
		[ $to_list, $to_err ] = self::normalize_recipients( $a['to'] ?? null, self::$letter );
		if ( '' !== $to_err ) { return [ 'error' => $to_err ]; }

		$reply_to  = max( 0, (int) ( $a['reply_to'] ?? 0 ) );
		$thread_id = 0;
		if ( $reply_to > 0 ) {
			$parent = self::find_msg( $reply_to );
			if ( ! is_array( $parent ) ) { return [ 'error' => 'reply_to message #' . $reply_to . ' not found' ]; }
			$p_from = (string) ( $parent['from_letter'] ?? '' );
			$p_to   = array_values( array_filter( explode( ',', (string) ( $parent['to_letters'] ?? '' ) ), 'strlen' ) );
			if ( self::$letter !== $p_from && ! in_array( self::$letter, $p_to, true ) ) {
				return [ 'error' => 'refused: Neon ' . self::$letter . ' is not a participant of message #' . $reply_to ];
			}
			$thread_id = (int) ( $parent['thread_id'] ?? $reply_to );
		}

		$rl_err = self::check_msg_rate( self::$letter );
		if ( '' !== $rl_err ) { return [ 'error' => $rl_err ]; }

		$row = self::insert_msg( self::$letter, $to_list, $subject, $body, $reply_to, $thread_id );
		if ( ! is_array( $row ) ) {
			return [ 'error' => 'failed to store message' ];
		}
		self::audit( self::$letter, 'neon_send', 'ok to=' . implode( ',', $to_list ) );
		return [
			'sent'    => true,
			'message' => self::format_msg_row( $row, (int) $row['id'] ),
		];
	}

	private static function t_neon_inbox( $a ) {
		if ( '' === self::$letter || ! in_array( self::$letter, self::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		[ $since_ts, $serr ] = self::parse_since_ts( $a['since'] ?? '' );
		if ( '' !== $serr ) { return [ 'error' => $serr ]; }
		$unread_only = ! empty( $a['unread_only'] );
		$limit       = max( 1, min( 100, (int) ( $a['limit'] ?? 20 ) ) );
		$last_read   = self::get_last_read( self::$letter );

		$sliced = [];
		$total  = 0;
		if ( self::use_mem_mailbox() ) {
			$rows = [];
			$st = &self::mailbox_ref();
			foreach ( (array) ( $st['msgs'] ?? [] ) as $m ) {
				if ( ! is_array( $m ) ) { continue; }
				$from = (string) ( $m['from_letter'] ?? '' );
				if ( $from === self::$letter ) { continue; }
				$to = explode( ',', (string) ( $m['to_letters'] ?? '' ) );
				if ( ! in_array( self::$letter, $to, true ) ) { continue; }
				$id = (int) ( $m['id'] ?? 0 );
				$ts = (int) ( $m['created_at'] ?? 0 );
				if ( null !== $since_ts && $ts < $since_ts ) { continue; }
				if ( $unread_only && $id <= $last_read ) { continue; }
				$rows[] = $m;
			}
			usort( $rows, function ( $x, $y ) { return ( (int) ( $x['id'] ?? 0 ) ) <=> ( (int) ( $y['id'] ?? 0 ) ); } );
			$total  = count( $rows );
			$sliced = $total > $limit
				? ( $unread_only ? array_slice( $rows, 0, $limit ) : array_slice( $rows, -$limit ) )
				: $rows;
		} else {
			global $wpdb;
			self::ensure_mailbox_tables();
			$tbl    = $wpdb->prefix . 'aq_mcp_msgs';
			$where  = 'from_letter <> %s AND FIND_IN_SET(%s, to_letters)';
			$params = [ self::$letter, self::$letter ];
			if ( null !== $since_ts ) {
				$where   .= ' AND created_at >= %d';
				$params[] = $since_ts;
			}
			if ( $unread_only ) {
				$where   .= ' AND id > %d';
				$params[] = $last_read;
			}
			$total   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tbl}` WHERE {$where}", ...$params ) );
			$order   = $unread_only ? 'ASC' : 'DESC';
			$qparams = array_merge( $params, [ $limit ] );
			$found   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$tbl}` WHERE {$where} ORDER BY id {$order} LIMIT %d", ...$qparams ), ARRAY_A );
			if ( is_array( $found ) ) {
				$sliced = $unread_only ? $found : array_reverse( $found );
			}
			$total = max( $total, count( $sliced ) );
		}

		$max_seen = $last_read;
		$out_msgs = [];
		foreach ( $sliced as $m ) {
			$mid = (int) ( $m['id'] ?? 0 );
			if ( $mid > $max_seen ) { $max_seen = $mid; }
			$out_msgs[] = self::format_msg_row( $m, $last_read );
		}
		if ( $max_seen > $last_read ) {
			self::set_last_read( self::$letter, $max_seen );
		}
		return [
			'neon'         => 'Neon ' . self::$letter,
			'count'        => count( $out_msgs ),
			'total'        => $total,
			'last_read_id' => max( $last_read, $max_seen ),
			'messages'     => $out_msgs,
		];
	}

	private static function t_neon_reply( $a ) {
		if ( '' === self::$letter || ! in_array( self::$letter, self::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		if ( array_key_exists( 'from', $a ) && null !== $a['from'] && ( ! is_string( $a['from'] ) || '' !== trim( $a['from'] ) ) ) {
			return [ 'error' => 'refused: from argument is not allowed — sender is always derived from the auth token' ];
		}
		$id   = (int) ( $a['id'] ?? 0 );
		$body = (string) ( $a['body'] ?? '' );
		if ( $id <= 0 ) { return [ 'error' => 'id must be a positive message id' ]; }
		if ( '' === trim( $body ) ) { return [ 'error' => 'body must not be empty' ]; }
		if ( mb_strlen( $body ) > self::MAX_MSG_BODY ) {
			return [ 'error' => 'body exceeds maximum length of ' . self::MAX_MSG_BODY . ' characters' ];
		}
		if ( '' !== ( $w = self::looks_secret( $body ) ) ) {
			return [ 'error' => 'refused: body contains what looks like ' . $w ];
		}
		$orig = self::find_msg( $id );
		if ( ! is_array( $orig ) ) {
			return [ 'error' => 'message #' . $id . ' not found' ];
		}
		$from       = (string) ( $orig['from_letter'] ?? '' );
		$recipients = array_values( array_filter( explode( ',', (string) ( $orig['to_letters'] ?? '' ) ), 'strlen' ) );
		if ( ! in_array( self::$letter, $recipients, true ) ) {
			return [ 'error' => 'refused: Neon ' . self::$letter . ' is not a recipient of message #' . $id ];
		}
		if ( ! empty( $a['to_thread'] ) ) {
			$targets = [];
			foreach ( array_merge( [ $from ], $recipients ) as $l ) {
				if ( in_array( $l, self::LETTERS, true ) && $l !== self::$letter && ! in_array( $l, $targets, true ) ) {
					$targets[] = $l;
				}
			}
		} else {
			$targets = in_array( $from, self::LETTERS, true ) && $from !== self::$letter ? [ $from ] : [];
		}
		if ( ! $targets ) {
			return [ 'error' => 'no valid recipient to reply to' ];
		}
		$rl_err = self::check_msg_rate( self::$letter );
		if ( '' !== $rl_err ) { return [ 'error' => $rl_err ]; }

		$orig_subj = (string) ( $orig['subject'] ?? '' );
		$subj = 0 === stripos( $orig_subj, 'Re:' ) ? $orig_subj : 'Re: ' . $orig_subj;
		$subj = mb_substr( $subj, 0, self::MAX_MSG_SUBJECT );
		$tid  = (int) ( $orig['thread_id'] ?? $id );
		$row  = self::insert_msg( self::$letter, $targets, $subj, $body, $id, $tid );
		if ( ! is_array( $row ) ) {
			return [ 'error' => 'failed to store reply' ];
		}
		self::audit( self::$letter, 'neon_send', 'ok to=' . implode( ',', $targets ) );
		return [
			'sent'    => true,
			'message' => self::format_msg_row( $row, (int) $row['id'] ),
		];
	}

	private static function t_neon_sent( $a ) {
		if ( '' === self::$letter || ! in_array( self::$letter, self::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		[ $since_ts, $serr ] = self::parse_since_ts( $a['since'] ?? '' );
		if ( '' !== $serr ) { return [ 'error' => $serr ]; }
		$limit = max( 1, min( 100, (int) ( $a['limit'] ?? 20 ) ) );

		$sliced = [];
		$total  = 0;
		if ( self::use_mem_mailbox() ) {
			$rows = [];
			$st = &self::mailbox_ref();
			foreach ( (array) ( $st['msgs'] ?? [] ) as $m ) {
				if ( ! is_array( $m ) ) { continue; }
				if ( (string) ( $m['from_letter'] ?? '' ) !== self::$letter ) { continue; }
				$ts = (int) ( $m['created_at'] ?? 0 );
				if ( null !== $since_ts && $ts < $since_ts ) { continue; }
				$rows[] = $m;
			}
			usort( $rows, function ( $x, $y ) { return ( (int) ( $x['id'] ?? 0 ) ) <=> ( (int) ( $y['id'] ?? 0 ) ); } );
			$total  = count( $rows );
			$sliced = $total > $limit ? array_slice( $rows, -$limit ) : $rows;
		} else {
			global $wpdb;
			self::ensure_mailbox_tables();
			$tbl    = $wpdb->prefix . 'aq_mcp_msgs';
			$where  = 'from_letter = %s';
			$params = [ self::$letter ];
			if ( null !== $since_ts ) {
				$where   .= ' AND created_at >= %d';
				$params[] = $since_ts;
			}
			$total   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tbl}` WHERE {$where}", ...$params ) );
			$qparams = array_merge( $params, [ $limit ] );
			$found   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$tbl}` WHERE {$where} ORDER BY id DESC LIMIT %d", ...$qparams ), ARRAY_A );
			if ( is_array( $found ) ) {
				$sliced = array_reverse( $found );
			}
			$total = max( $total, count( $sliced ) );
		}

		$out = array_map( function ( $m ) { return self::format_msg_row( $m, (int) ( $m['id'] ?? 0 ) ); }, $sliced );
		return [
			'neon'     => 'Neon ' . self::$letter,
			'count'    => count( $out ),
			'total'    => $total,
			'messages' => $out,
		];
	}

	// ── neon / site ──────────────────────────────────────────────────────────

	private static function local_health_summary() {
		$vt    = self::validated_tool_list();
		$vault = class_exists( '\\AQ\\Vault' ) && method_exists( '\\AQ\\Vault', 'available' ) ? (bool) Vault::available() : true;
		$rl    = self::$last_rl[ self::$letter ] ?? null;
		$gh_m  = self::$gh_meta;
		return [
			'version'    => defined( 'AQ_VERSION' ) ? (string) AQ_VERSION : '0',
			'tools'      => [
				'ok'          => $vt['ok'],
				'count'       => count( $vt['tools'] ),
				'schema_hash' => self::tool_schema_hash(),
			],
			'vault'      => [
				'readable'          => $vault,
				'hashes_configured' => count( self::hashes() ),
				'github_token_set'  => '' !== trim( (string) Secrets::get( 'GITHUB_MCP_TOKEN' ) ),
			],
			'github'     => [
				'token_expires_at' => (string) ( $gh_m['token_expires_at'] ?? '' ),
				'rate_limit'       => [
					'limit'     => isset( $gh_m['limit'] ) ? (int) $gh_m['limit'] : null,
					'remaining' => isset( $gh_m['remaining'] ) ? (int) $gh_m['remaining'] : null,
					'reset_at'  => isset( $gh_m['reset_at'] ) ? (int) $gh_m['reset_at'] : null,
				],
			],
			'neon_limit' => is_array( $rl ) ? [
				'limit'       => (int) ( $rl['limit'] ?? 600 ),
				'remaining'   => (int) ( $rl['remaining'] ?? 600 ),
				'reset_at'    => (int) ( $rl['reset_at'] ?? 0 ),
				'retry_after' => (int) ( $rl['retry_after'] ?? 0 ),
			] : [ 'limit' => 600, 'remaining' => null, 'reset_at' => null, 'retry_after' => null ],
			'advisory'   => [
				'calls_since_checkpoint' => self::turn_call_count( self::$letter ),
				'checkpoint_threshold'   => self::CHECKPOINT_HINT_CALLS,
			],
		];
	}

	/** Resolve Neon A's Google account email from AQ Security (NEON_GOOGLE_U1_EMAIL), or '' when unset/retired/colliding. */
	public static function neon_a_email() {
		if ( class_exists( '\\AQ\\Vault' ) && method_exists( '\\AQ\\Vault', 'neon_a_email' ) ) {
			return Vault::neon_a_email();
		}
		$raw = trim( (string) Secrets::get( 'NEON_GOOGLE_U1_EMAIL' ) );
		if ( '' === $raw || false === filter_var( $raw, FILTER_VALIDATE_EMAIL ) ) { return ''; }
		$email = strtolower( $raw );
		if ( self::TITAN_MAILBOXES['A'] === $email ) { return ''; }
		foreach ( self::EMAILS as $known ) {
			if ( strtolower( $known ) === $email ) { return ''; }
		}
		return $email;
	}

	/** Current Neon letter => Google account email map (A resolved from AQ Security; B–F fixed). */
	public static function neon_emails() {
		$out = [ 'A' => self::neon_a_email() ];
		foreach ( self::EMAILS as $l => $e ) { $out[ $l ] = $e; }
		return $out;
	}

	/** Current Google account email for one Neon letter (A–F), or ''. */
	public static function neon_email( $letter ) {
		$l = strtoupper( trim( (string) $letter ) );
		if ( 'A' === $l ) { return self::neon_a_email(); }
		return self::EMAILS[ $l ] ?? '';
	}

	/** Resolve Titan IMAP mailbox address ('A' => arash@artaquest.org, 'B' => support@artaquest.org). */
	public static function titan_mailbox( $box = 'A' ) {
		return 'B' === strtoupper( trim( (string) $box ) ) ? self::TITAN_MAILBOXES['B'] : self::TITAN_MAILBOXES['A'];
	}

	private static function t_whoami( $a ) {
		$emails = self::neon_emails();
		$team   = [];
		foreach ( $emails as $l => $e ) {
			$team[] = 'Neon ' . $l . ' — ' . ( '' !== $e ? $e : '(unconfigured)' );
		}
		return [
			'you'      => 'Neon ' . self::$letter,
			'account'  => $emails[ self::$letter ] ?? '',
			'team'     => $team,
			'health'   => self::local_health_summary(),
			'protocol' => [
				'Every assignment has an ACTOR (builds) and a CRITIC (reviews): different Neons, never the same one.',
				'Critic: MUST and SHOULD findings with exact fixes, then a verdict (Approve, Approve with fixes, Reject) and a score out of 10.',
				'Nothing ships until the critic approves and every MUST is fixed; the same critic re-verifies the fix round.',
				'PR body: Manager, Actor "Neon X (Gemini)", Critic, verdict, "All MUSTs fixed: yes" — CI checks it.',
				'Checkpoint around ~25 tool calls via task_checkpoint and end with "Continue needed — checkpoint saved." so the manager sends Continue.',
				'Never commit secrets. Never push to main. Production enhancer stays OFF. Never stop the relay while live or within T-35.',
				'Bump Version: and AQ_VERSION together in wp-content/plugins/aquest/aquest.php whenever plugin PHP or the web bundle changes.',
			],
			'docs'     => [ 'PROTOCOL.md', 'docs/NEON-TEAM.md', 'docs/MCP.md', 'DEPLOYING.md', 'CONTRIBUTING.md' ],
		];
	}

	private static function t_mcp_health( $a ) {
		$refresh = ! empty( $a['refresh'] );
		$base    = self::local_health_summary();
		$gh_ok   = false;
		$gh_code = 0;
		$gh_err  = '';
		$gh_ec   = '';
		$tok_set = ! empty( $base['vault']['github_token_set'] );

		if ( ! $tok_set ) {
			$gh_ec  = self::ERR_GH_TOKEN_MISSING;
			$gh_err = 'GITHUB_MCP_TOKEN is not set (wp-admin → AQ Security)';
		} else {
			$probe = null;
			$now   = self::now();
			if ( ! $refresh && isset( self::$gh_meta['probe_at'] ) && ( $now - (int) self::$gh_meta['probe_at'] ) < self::GH_HEALTH_CACHE_TTL ) {
				$probe = self::$gh_meta['probe'] ?? null;
			}
			if ( null === $probe ) {
				[ $code, $j, $raw, $hdr ] = self::gh( 'GET', '/rate_limit', null, 'application/vnd.github+json', $refresh );
				$gh_code = (int) $code;
				$gh_ok   = 200 === $gh_code;
				if ( $gh_ok && is_array( $j ) ) {
					$core = is_array( $j['resources']['core'] ?? null ) ? $j['resources']['core'] : ( is_array( $j['rate'] ?? null ) ? $j['rate'] : [] );
					if ( isset( $core['limit'] ) )     { self::$gh_meta['limit']     = (int) $core['limit']; }
					if ( isset( $core['remaining'] ) ) { self::$gh_meta['remaining'] = (int) $core['remaining']; }
					if ( isset( $core['reset'] ) )     { self::$gh_meta['reset_at']  = (int) $core['reset']; }
				} elseif ( ! $gh_ok ) {
					$e = self::gh_err( $gh_code, $j, $raw, '/rate_limit', $hdr );
					$gh_ec  = (string) ( $e['code'] ?? '' );
					$gh_err = (string) ( $e['error'] ?? '' );
				}
				$probe = [ 'ok' => $gh_ok, 'status' => $gh_code, 'error_code' => $gh_ec, 'error' => $gh_err ];
				self::$gh_meta['probe']    = $probe;
				self::$gh_meta['probe_at'] = $now;
			} else {
				$gh_ok   = ! empty( $probe['ok'] );
				$gh_code = (int) ( $probe['status'] ?? 0 );
				$gh_ec   = (string) ( $probe['error_code'] ?? '' );
				$gh_err  = (string) ( $probe['error'] ?? '' );
			}
		}

		$base['github']['ok']               = $gh_ok;
		$base['github']['status']           = $gh_code;
		$base['github']['token_expires_at'] = (string) ( self::$gh_meta['token_expires_at'] ?? '' );
		$base['github']['rate_limit']       = [
			'limit'     => isset( self::$gh_meta['limit'] ) ? (int) self::$gh_meta['limit'] : null,
			'remaining' => isset( self::$gh_meta['remaining'] ) ? (int) self::$gh_meta['remaining'] : null,
			'reset_at'  => isset( self::$gh_meta['reset_at'] ) ? (int) self::$gh_meta['reset_at'] : null,
		];
		if ( '' !== $gh_ec )  { $base['github']['error_code'] = $gh_ec; }
		if ( '' !== $gh_err ) { $base['github']['error'] = $gh_err; }

		return [
			'ok'         => ! empty( $base['tools']['ok'] ) && ! empty( $base['vault']['readable'] ) && $gh_ok,
			'neon'       => self::$letter,
			'request_id' => self::request_id(),
		] + $base;
	}

	private static function t_site_version( $a ) {
		$theme = function_exists( 'wp_get_theme' ) ? wp_get_theme( 'artaquest-theme' ) : null;
		$live  = [ 'plugin' => defined( 'AQ_VERSION' ) ? (string) AQ_VERSION : '', 'theme' => $theme && $theme->exists() ? (string) $theme->get( 'Version' ) : '' ];
		$main  = '';
		[ $code, $j ] = self::gh( 'GET', '/contents/wp-content/plugins/aquest/aquest.php?ref=main' );
		if ( 200 === $code && isset( $j['content'] ) && preg_match( "/define\(\s*'AQ_VERSION',\s*'([^']+)'/", (string) base64_decode( (string) $j['content'] ), $m ) ) { $main = $m[1]; }
		[ $c2, $h ] = self::gh( 'GET', '/commits/main' );
		return [ 'live' => $live, 'main_aq_version' => $main, 'main_sha' => 200 === $c2 ? (string) ( $h['sha'] ?? '' ) : '', 'deployed' => '' !== $main && $main === $live['plugin'] ];
	}

	private static function t_site_health( $a ) {
		if ( ! class_exists( '\\AQ\\Health' ) ) { return [ 'error' => 'Health is not loaded' ]; }
		$rows = Health::run();
		$bad  = [];
		$n    = [ 'pass' => 0, 'warn' => 0, 'fail' => 0 ];
		$ok   = defined( '\\AQ\\Health::OK' ) ? (string) Health::OK : 'ok';
		foreach ( (array) $rows as $r ) {
			$st = (string) ( $r['status'] ?? '' );
			if ( $ok === $st || 'pass' === $st ) {
				$n['pass']++;
				continue;
			}
			if ( isset( $n[ $st ] ) ) { $n[ $st ]++; }
			$bad[] = [ 'id' => $r['id'] ?? '', 'group' => $r['group'] ?? '', 'label' => $r['label'] ?? '', 'status' => $st, 'detail' => mb_substr( (string) ( $r['detail'] ?? '' ), 0, 300 ) ];
		}
		return [ 'counts' => $n, 'not_passing' => $bad ];
	}

	// ── GitHub ───────────────────────────────────────────────────────────────

	/** Clear the short GitHub GET cache and cached rate-limit metadata (used on writes and in tests). */
	public static function clear_gh_cache() {
		self::$gh_cache = [];
		// A fresh, unique generation token on every write. The old counter started at 0 in every PHP-FPM
		// worker, so each new worker's write rewrote aq_mcp_gh_gen to 1 and left stale entries live.
		// A random token also cannot collide when two workers write at the same moment.
		try {
			$gen = bin2hex( random_bytes( 8 ) );
		} catch ( \Throwable $e ) {
			$gen = substr( md5( uniqid( '', true ) . mt_rand() ), 0, 16 );
		}
		self::$gh_cache_gen = $gen;
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'aq_mcp_gh_gen', $gen, 3600 );
		}
	}

	/** Current cache generation: the persisted token when present (shared across PHP-FPM workers), else this process's. */
	private static function gh_cache_generation() {
		$gen = (string) self::$gh_cache_gen;
		if ( function_exists( 'get_transient' ) ) {
			$tgen = get_transient( 'aq_mcp_gh_gen' );
			if ( false !== $tgen && '' !== (string) $tgen ) { $gen = (string) $tgen; }
		}
		self::$gh_cache_gen = $gen;
		return $gen;
	}

	private static function gh_cache_active() {
		if ( null !== self::$gh_cache_enabled ) { return (bool) self::$gh_cache_enabled; }
		return null === self::$http;
	}

	private static function capture_gh_headers( array $hdr ) {
		if ( isset( $hdr['x-ratelimit-limit'] ) )     { self::$gh_meta['limit']     = (int) $hdr['x-ratelimit-limit']; }
		if ( isset( $hdr['x-ratelimit-remaining'] ) ) { self::$gh_meta['remaining'] = (int) $hdr['x-ratelimit-remaining']; }
		if ( isset( $hdr['x-ratelimit-reset'] ) )     { self::$gh_meta['reset_at']  = (int) $hdr['x-ratelimit-reset']; }
		if ( isset( $hdr['github-authentication-token-expiration'] ) ) {
			self::$gh_meta['token_expires_at'] = trim( (string) $hdr['github-authentication-token-expiration'] );
		}
	}

	/** GitHub REST on this repo only (a repo-relative path "/…", or /graphql, /search/…, /rate_limit). → [ code, json|null, raw, headers ] */
	private static function gh( $method, $path, $body = null, $accept = 'application/vnd.github+json', $bypass_cache = false ) {
		self::$last_gh_headers = [];
		$tok = trim( (string) Secrets::get( 'GITHUB_MCP_TOKEN' ) );
		if ( '' === $tok ) { return [ 0, [ 'message' => 'GITHUB_MCP_TOKEN is not set (wp-admin → AQ Security)' ], '', [] ]; }
		$method = strtoupper( (string) $method );
		$is_get = 'GET' === $method;
		$use_c  = $is_get && ! $bypass_cache && self::gh_cache_active();
		if ( ! $is_get ) {
			self::clear_gh_cache();
		}
		$ck = '';
		if ( $use_c ) {
			$gen = self::gh_cache_generation();
			$ck  = 'aq_mcp_gh_' . md5( $gen ) . '_' . md5( $path . '|' . $accept );
			$now = self::now();
			if ( isset( self::$gh_cache[ $ck ] ) && ( $now - (int) self::$gh_cache[ $ck ]['at'] ) < self::GH_CACHE_TTL ) {
				$hit = self::$gh_cache[ $ck ]['val'];
				self::$last_gh_headers = is_array( $hit[3] ?? null ) ? $hit[3] : [];
				self::capture_gh_headers( self::$last_gh_headers );
				return $hit;
			}
			if ( function_exists( 'get_transient' ) ) {
				$hit = get_transient( $ck );
				if ( is_array( $hit ) && count( $hit ) === 4 ) {
					self::$gh_cache[ $ck ] = [ 'at' => $now, 'val' => $hit ];
					// Cached responses carry their headers too, so mcp_health still sees token expiry etc.
					self::$last_gh_headers = is_array( $hit[3] ?? null ) ? $hit[3] : [];
					self::capture_gh_headers( self::$last_gh_headers );
					return $hit;
				}
			}
		}
		$url  = ( 0 === strpos( $path, '/graphql' ) || 0 === strpos( $path, '/search/' ) || '/rate_limit' === $path )
			? self::GH . $path
			: self::GH . '/repos/' . self::REPO . $path;
		// Never follow redirects: WordPress would carry the Authorization header to wherever GitHub points
		// (e.g. the pre-signed blob URL of an Actions log). Callers that expect a redirect read Location themselves.
		$args = [ 'method' => $method, 'timeout' => 25, 'redirection' => 0, 'headers' => [
			'Authorization'        => 'Bearer ' . $tok,
			'Accept'               => $accept,
			'User-Agent'           => 'artasite-mcp',
			'X-GitHub-Api-Version' => '2022-11-28',
		] ];
		if ( null !== $body ) { $args['body'] = wp_json_encode( $body ); $args['headers']['Content-Type'] = 'application/json'; }
		[ $code, $raw, $hdr ] = array_pad( self::http( $method, $url, $args ), 3, [] );
		$hdr = is_array( $hdr ) ? $hdr : [];
		self::$last_gh_headers = $hdr;
		self::capture_gh_headers( $hdr );
		$j   = json_decode( (string) $raw, true );
		$out = [ (int) $code, is_array( $j ) ? $j : null, (string) $raw, $hdr ];
		if ( $use_c && 200 === (int) $code ) {
			if ( count( self::$gh_cache ) >= 100 ) { self::$gh_cache = array_slice( self::$gh_cache, -50, null, true ); }
			self::$gh_cache[ $ck ] = [ 'at' => self::now(), 'val' => $out ];
			if ( function_exists( 'set_transient' ) && strlen( (string) $raw ) <= self::GH_CACHE_MAX_BYTES ) {
				set_transient( $ck, $out, self::GH_CACHE_TTL );
			}
		}
		return $out;
	}

	/** Test seams may return [ code, body ] or [ code, body, headers ]; real calls return all three. → [ code, body, headers ] */
	private static function http( $method, $url, array $args ) {
		if ( is_callable( self::$http ) ) {
			$r = (array) call_user_func( self::$http, $method, $url, $args );
			$h = [];
			foreach ( (array) ( $r[2] ?? [] ) as $k => $v ) { $h[ strtolower( (string) $k ) ] = $v; }
			return [ (int) ( $r[0] ?? 0 ), (string) ( $r[1] ?? '' ), $h ];
		}
		$res = function_exists( 'wp_safe_remote_request' ) ? wp_safe_remote_request( $url, $args ) : wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) { return [ 0, $res->get_error_message(), [] ]; }
		$h = wp_remote_retrieve_headers( $res );
		$h = is_object( $h ) && method_exists( $h, 'getAll' ) ? $h->getAll() : (array) $h;
		$low = [];
		foreach ( $h as $k => $v ) { $low[ strtolower( (string) $k ) ] = is_array( $v ) ? end( $v ) : $v; }
		return [ (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ), $low ];
	}

	/** An https URL on a host GitHub serves Actions logs from. */
	public static function log_url_ok( $url ) {
		$u = parse_url( (string) $url );
		if ( ! is_array( $u ) || 'https' !== strtolower( (string) ( $u['scheme'] ?? '' ) ) || isset( $u['user'] ) || isset( $u['pass'] ) || isset( $u['port'] ) ) { return false; }
		$host = strtolower( rtrim( (string) ( $u['host'] ?? '' ), '.' ) );
		foreach ( [ '.githubusercontent.com', '.blob.core.windows.net' ] as $suffix ) {
			if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) { return true; }
		}
		return false;
	}

	private static function gh_err( $code, $j, $raw, $path = '', array $headers = [] ) {
		$code     = (int) $code;
		// Most callers unpack only [ code, json, raw ]; fall back to the headers of the latest gh() call,
		// which is the call whose failure is being reported.
		if ( ! $headers ) { $headers = self::$last_gh_headers; }
		$body_msg = (string) ( $j['message'] ?? $raw );
		$msg      = 'GitHub HTTP ' . $code . ': ' . mb_substr( $body_msg, 0, 300 );
		$err_code    = 'GITHUB_API_ERROR';
		$retryable   = $code >= 500 || 0 === $code;
		$retry_after = null;

		if ( 0 === $code && false !== strpos( $body_msg, 'GITHUB_MCP_TOKEN is not set' ) ) {
			$err_code  = self::ERR_GH_TOKEN_MISSING;
			$retryable = false;
		} elseif ( 401 === $code ) {
			$err_code  = self::ERR_GH_TOKEN_EXPIRED;
			$retryable = false;
		} elseif (
			429 === $code
			|| ( 403 === $code && (
				( isset( $headers['x-ratelimit-remaining'] ) && '0' === trim( (string) $headers['x-ratelimit-remaining'] ) )
				|| 1 === preg_match( '/rate limit|secondary rate|abuse detection/i', $body_msg )
			) )
		) {
			$err_code  = self::ERR_GH_RATE_LIMITED;
			$retryable = true;
			$retry_after = self::gh_retry_after( $headers );
		} elseif ( 403 === $code ) {
			$err_code  = self::ERR_GH_PERMISSION;
			$retryable = false;
			if ( '' !== $path && 1 === preg_match( '#/issues(?:/|$)#', (string) $path ) ) {
				$msg .= ' — GITHUB_MCP_TOKEN lacks Issues: write';
			}
		}

		return self::tool_err( $err_code, $msg, $retryable, $retry_after );
	}

	/**
	 * Seconds to wait after a GitHub rate-limit response. Retry-After (seconds or HTTP-date) wins; otherwise
	 * X-RateLimit-Reset, but only when the primary quota is exhausted (remaining 0) or unknown — a secondary
	 * limit leaves remaining > 0 and its reset can be up to an hour away. Falls back to 60.
	 */
	private static function gh_retry_after( array $headers ) {
		if ( isset( $headers['retry-after'] ) ) {
			$ra = trim( (string) $headers['retry-after'] );
			if ( is_numeric( $ra ) ) { return max( 1, (int) $ra ); }
			$ts = strtotime( $ra );
			if ( false !== $ts && $ts > self::now() ) { return max( 1, $ts - self::now() ); }
		}
		$remaining = isset( $headers['x-ratelimit-remaining'] ) ? trim( (string) $headers['x-ratelimit-remaining'] ) : null;
		if ( isset( $headers['x-ratelimit-reset'] ) && is_numeric( $headers['x-ratelimit-reset'] ) && ( null === $remaining || '0' === $remaining ) ) {
			return max( 1, min( 3600, (int) $headers['x-ratelimit-reset'] - self::now() ) );
		}
		return 60;
	}

	/** Is this gh() result a GitHub rate-limit failure (429, or 403 with quota 0 / rate-limit wording)? */
	private static function gh_is_rate_limited( $code, $j, $raw, array $headers ) {
		$code = (int) $code;
		if ( 429 === $code ) { return true; }
		if ( 403 !== $code ) { return false; }
		if ( isset( $headers['x-ratelimit-remaining'] ) && '0' === trim( (string) $headers['x-ratelimit-remaining'] ) ) { return true; }
		if ( isset( $headers['retry-after'] ) ) { return true; }
		$msg = (string) ( is_array( $j ) ? ( $j['message'] ?? $raw ) : $raw );
		return 1 === preg_match( '/rate limit|secondary rate|abuse detection/i', $msg );
	}

	/** A ref argument (branch, tag or SHA), validated: '.'/'..' would climb out of the /commits/<ref> URL segment. */
	private static function ref( $a, $k = 'ref', $def = 'main' ) {
		$r = trim( (string) ( $a[ $k ] ?? '' ) );
		$r = '' === $r ? $def : $r;
		if ( ! self::valid_ref( $r ) ) { throw new \InvalidArgumentException( 'bad ' . $k . ' (a branch, tag or SHA)' ); }
		return $r;
	}

	/** Encode a validated ref segment by segment so slash-containing branches work in URL paths. */
	private static function enc_ref( $ref ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', (string) $ref ) ) );
	}

	/** A ref name git and GitHub accept, and nothing that could change meaning inside a URL or an API path. */
	public static function valid_ref( $r ) {
		if ( ! is_string( $r ) || '' === $r || strlen( $r ) > 200 ) { return false; }
		if ( preg_match( '/[\x00-\x20\x7f~^:?*\[\\\\]/', $r ) ) { return false; } // control chars, space, ~ ^ : ? * [ \
		if ( false !== strpos( $r, '..' ) || false !== strpos( $r, '@{' ) || false !== strpos( $r, '//' ) ) { return false; }
		if ( '/' === $r[0] || '-' === $r[0] || '/' === substr( $r, -1 ) || '.' === substr( $r, -1 ) ) { return false; }
		foreach ( explode( '/', $r ) as $seg ) {
			if ( '' === $seg || '.' === $seg[0] || '.lock' === substr( $seg, -5 ) ) { return false; } // also rejects "." and ".."
		}
		return 1 === preg_match( '#^[A-Za-z0-9._/-]+$#', $r );
	}

	/** A branch we may create, commit to or open a PR from: a plain name, not a ref spelling (refs/…, heads/…). */
	public static function valid_branch( $b ) {
		return is_string( $b ) && strlen( $b ) <= 100 && self::valid_ref( $b ) && 1 !== preg_match( '#^(refs|heads|remotes|tags)/#i', $b );
	}

	/** A path inside the repo, '' when unsafe: no "." / ".." / empty segments, no leading "/", no NUL or control characters, not .git. */
	public static function clean_repo_path( $p ) {
		if ( ! is_string( $p ) ) { return ''; }
		if ( '' === $p || strlen( $p ) > 500 || preg_match( '/[\x00-\x1f\x7f\\\\]/', $p ) ) { return ''; }
		if ( '/' === $p[0] || false !== strpos( $p, '//' ) ) { return ''; }
		if ( '/' === substr( $p, -1 ) ) { $p = substr( $p, 0, -1 ); } // "dir/" is fine for a listing
		$segs = explode( '/', $p );
		foreach ( $segs as $s ) { if ( '' === $s || '.' === $s || '..' === $s ) { return ''; } }
		if ( '.git' === strtolower( $segs[0] ) ) { return ''; }
		return $p;
	}

	private static function enc_path( $p ) {
		$c = self::clean_repo_path( $p );
		if ( '' === $c ) { throw new \InvalidArgumentException( 'bad path' ); }
		return implode( '/', array_map( 'rawurlencode', explode( '/', $c ) ) );
	}

	private static function t_gh_get_file( $a ) {
		$ref = self::ref( $a );
		[ $code, $j, $raw, $hdr ] = self::gh( 'GET', '/contents/' . self::enc_path( $a['path'] ) . '?ref=' . rawurlencode( $ref ) );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw, '', $hdr ); }
		if ( isset( $j[0] ) || [] === $j ) {
			return [ 'dir' => $a['path'], 'ref' => $ref, 'entries' => array_map( function ( $e ) { return ( 'dir' === ( $e['type'] ?? '' ) ? 'dir  ' : 'file ' ) . ( $e['path'] ?? '' ); }, (array) $j ) ];
		}
		$text = isset( $j['content'] ) ? (string) base64_decode( (string) $j['content'] ) : '';
		// Files over 1 MB come back without content: fetch the raw URL, only from raw.githubusercontent.com, with no token.
		$dl = (string) ( $j['download_url'] ?? '' );
		if ( '' === $text && (int) ( $j['size'] ?? 0 ) > 0 && 0 === strpos( $dl, 'https://raw.githubusercontent.com/' ) ) {
			[ $dc, $db ] = self::http( 'GET', $dl, [ 'timeout' => 25, 'redirection' => 0, 'headers' => [ 'User-Agent' => 'artasite-mcp' ] ] );
			if ( 200 !== (int) $dc ) { return [ 'error' => 'could not download ' . $a['path'] . ' (HTTP ' . (int) $dc . ')' ]; }
			$text = (string) $db;
		}
		$lines       = explode( "\n", (string) $text );
		$total_lines = count( $lines );
		$has_start   = isset( $a['start_line'] ) && is_numeric( $a['start_line'] );
		$has_end     = isset( $a['end_line'] ) && is_numeric( $a['end_line'] );
		$from        = $has_start ? max( 1, (int) $a['start_line'] ) : 1;
		$truncated   = false;
		if ( $has_end ) {
			$to = min( $total_lines, (int) $a['end_line'] ?: $total_lines );
		} elseif ( ! $has_start && $total_lines > self::DEFAULT_FILE_LINES ) {
			$to        = self::DEFAULT_FILE_LINES;
			$truncated = true;
		} elseif ( $has_start && $total_lines > $from + self::DEFAULT_FILE_LINES - 1 ) {
			// start_line without end_line: page forward in DEFAULT_FILE_LINES chunks.
			$to        = $from + self::DEFAULT_FILE_LINES - 1;
			$truncated = true;
		} else {
			$to = $total_lines;
		}
		$res = [
			'path'    => $a['path'],
			'ref'     => $ref,
			'sha'     => $j['sha'] ?? '',
			'lines'   => $total_lines,
			'from'    => $from,
			'to'      => $to,
			'content' => implode( "\n", array_slice( $lines, $from - 1, max( 0, $to - $from + 1 ) ) ),
		];
		if ( $truncated ) {
			$res['truncated']       = true;
			$res['next_start_line'] = $to + 1;
			$res['note']            = 'default ' . self::DEFAULT_FILE_LINES . '-line slice; pass start_line/end_line to read further';
		}
		return $res;
	}

	private static function t_gh_get_files( $a ) {
		$ref   = self::ref( $a );
		$items = is_array( $a['files'] ?? null ) ? $a['files'] : [];
		if ( ! $items || count( $items ) > self::MAX_BATCH_FILES ) {
			return [ 'error' => 'files: 1–' . self::MAX_BATCH_FILES . ' entries' ];
		}
		$out = [];
		foreach ( $items as $it ) {
			$p = is_array( $it ) ? self::clean_repo_path( $it['path'] ?? '' ) : '';
			if ( '' === $p ) {
				$out[] = [ 'path' => (string) ( $it['path'] ?? '' ), 'error' => 'bad path' ];
				continue;
			}
			$sub = [ 'path' => $p, 'ref' => $ref ];
			if ( isset( $it['start_line'] ) && is_numeric( $it['start_line'] ) ) { $sub['start_line'] = (int) $it['start_line']; }
			if ( isset( $it['end_line'] ) && is_numeric( $it['end_line'] ) )     { $sub['end_line']   = (int) $it['end_line']; }
			$r = self::t_gh_get_file( $sub );
			if ( isset( $r['error'] ) ) {
				$out[] = [ 'path' => $p, 'error' => $r['error'] ] + ( isset( $r['code'] ) ? [ 'code' => $r['code'] ] : [] );
			} else {
				$out[] = $r;
			}
		}
		return [ 'ref' => $ref, 'count' => count( $out ), 'files' => $out ];
	}

	private static function t_gh_tree( $a ) {
		$ref = self::ref( $a );
		[ $code, $j, $raw ] = self::gh( 'GET', '/git/trees/' . self::enc_ref( $ref ) . '?recursive=1' );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$pre = ltrim( (string) ( $a['prefix'] ?? '' ), '/' );
		$out = [];
		foreach ( (array) ( $j['tree'] ?? [] ) as $e ) {
			if ( 'blob' === ( $e['type'] ?? '' ) && ( '' === $pre || 0 === strpos( (string) $e['path'], $pre ) ) ) { $out[] = $e['path']; }
		}
		$cap = 500;
		$res = [ 'ref' => $ref, 'count' => count( $out ), 'files' => array_slice( $out, 0, $cap ), 'truncated' => count( $out ) > $cap || ! empty( $j['truncated'] ) ];
		if ( $res['truncated'] ) { $res['note'] = 'truncated, ask for more with a narrower prefix'; }
		return $res;
	}

	/** Cached successful gh_search result for this exact GitHub path, from the 30s GitHub GET cache (shared across workers). */
	private static function gh_search_cached( $path, $accept ) {
		if ( ! self::gh_cache_active() ) { return null; }
		$ck  = 'aq_mcp_gh_' . md5( self::gh_cache_generation() ) . '_' . md5( $path . '|' . $accept );
		$now = self::now();
		if ( isset( self::$gh_cache[ $ck ] ) && ( $now - (int) self::$gh_cache[ $ck ]['at'] ) < self::GH_CACHE_TTL ) {
			return self::$gh_cache[ $ck ]['val'];
		}
		if ( function_exists( 'get_transient' ) ) {
			$hit = get_transient( $ck );
			if ( is_array( $hit ) && count( $hit ) === 4 ) { return $hit; }
		}
		return null;
	}

	private static function gh_search_cooldown_key() {
		return 'aq_mcp_ghs_cooldown';
	}

	/** Seconds left of a shared gh_search cooldown set by an earlier GitHub rate-limit response, else 0. */
	private static function gh_search_cooldown_left() {
		$until = 0;
		if ( function_exists( 'get_transient' ) ) { $until = (int) get_transient( self::gh_search_cooldown_key() ); }
		if ( ! $until && isset( self::$gh_search_cooldown_until ) ) { $until = (int) self::$gh_search_cooldown_until; }
		return max( 0, $until - self::now() );
	}

	private static function gh_search_set_cooldown( $seconds ) {
		$seconds = max( 1, min( 3600, (int) $seconds ) );
		$until   = self::now() + $seconds;
		self::$gh_search_cooldown_until = $until;
		if ( function_exists( 'set_transient' ) ) { set_transient( self::gh_search_cooldown_key(), $until, $seconds ); }
	}

	private static function gh_search_limit_err( $why, $retry_after ) {
		$retry_after = max( 1, (int) $retry_after );
		$e = self::tool_err(
			self::ERR_GH_RATE_LIMITED,
			'gh_search rate limited: ' . $why . '. Retry in ' . $retry_after . 's, or read files directly with gh_get_file / gh_get_files / gh_tree.',
			true,
			$retry_after
		);
		$e['retry_after_seconds'] = $retry_after;
		return $e;
	}

	private static function gh_search_format( $j ) {
		$out = [];
		foreach ( (array) ( $j['items'] ?? [] ) as $it ) {
			$frag = [];
			foreach ( (array) ( $it['text_matches'] ?? [] ) as $tm ) { $frag[] = mb_substr( (string) ( $tm['fragment'] ?? '' ), 0, 200 ); }
			$out[] = [ 'path' => $it['path'] ?? '', 'fragments' => $frag ];
		}
		return [ 'total' => (int) ( $j['total_count'] ?? 0 ), 'items' => $out ];
	}

	/**
	 * gh_search: code search on the shared GITHUB_MCP_TOKEN.
	 *  - identical queries within 30s are served from the GitHub GET cache (no GitHub call, no budget spent);
	 *  - after a GitHub rate-limit response, all Neons get a fast local GITHUB_RATE_LIMITED until the cooldown ends;
	 *  - outbound searches are serialized through one lock (GitHub secondary limits punish concurrency) and
	 *    budgeted per minute, globally (8) and per Neon (4), under GitHub's 10/minute code-search quota.
	 */
	private static function t_gh_search( $a ) {
		$query  = trim( (string) $a['query'] );
		$path   = '/search/code?per_page=25&q=' . rawurlencode( $query . ' repo:' . self::REPO );
		$accept = 'application/vnd.github.text-match+json';

		$hit = self::gh_search_cached( $path, $accept );
		if ( is_array( $hit ) && 200 === (int) $hit[0] ) {
			$res = self::gh_search_format( $hit[1] );
			$res['cached'] = true;
			return $res;
		}

		$left = self::gh_search_cooldown_left();
		if ( $left > 0 ) {
			return self::gh_search_limit_err( 'GitHub asked the shared token to back off', $left );
		}

		$locked = false;
		if ( class_exists( '\\AQ\\Economy' ) ) {
			$deadline = microtime( true ) + self::GH_SEARCH_LOCK_WAIT_MS / 1000;
			do {
				$locked = (bool) Economy::acquire_lock( 'mcp_gh_search', 30 );
				if ( ! $locked ) { usleep( 150000 ); }
			} while ( ! $locked && microtime( true ) < $deadline );
			if ( ! $locked ) {
				return self::gh_search_limit_err( 'another gh_search is still running on the shared token; searches run one at a time', 3 );
			}
		}
		try {
			// A concurrent identical search may have filled the cache while we waited for the lock.
			$hit = self::gh_search_cached( $path, $accept );
			if ( is_array( $hit ) && 200 === (int) $hit[0] ) {
				$res = self::gh_search_format( $hit[1] );
				$res['cached'] = true;
				return $res;
			}
			$left = self::gh_search_cooldown_left();
			if ( $left > 0 ) {
				return self::gh_search_limit_err( 'GitHub asked the shared token to back off', $left );
			}

			$letter = '' !== self::$letter ? self::$letter : '-';
			$n = self::check_rate_limit( 'mcp_gh_search_neon_' . $letter, self::GH_SEARCH_NEON_LIMIT, self::GH_SEARCH_WINDOW, 'neon:' . $letter );
			if ( ! empty( $n['limited'] ) || ! empty( $n['busy'] ) ) {
				return self::gh_search_limit_err( 'your gh_search budget of ' . self::GH_SEARCH_NEON_LIMIT . ' per minute used up', (int) ( $n['retry_after'] ?? 10 ) );
			}
			$g = self::check_rate_limit( 'mcp_gh_search_global', self::GH_SEARCH_GLOBAL_LIMIT, self::GH_SEARCH_WINDOW, 'shared' );
			if ( ! empty( $g['limited'] ) || ! empty( $g['busy'] ) ) {
				return self::gh_search_limit_err( 'shared search budget of ' . self::GH_SEARCH_GLOBAL_LIMIT . ' per minute used up', (int) ( $g['retry_after'] ?? 10 ) );
			}

			[ $code, $j, $raw, $hdr ] = array_pad( self::gh( 'GET', $path, null, $accept ), 4, [] );
			$hdr = is_array( $hdr ) ? $hdr : [];
			if ( 200 !== (int) $code ) {
				if ( self::gh_is_rate_limited( $code, $j, $raw, $hdr ) ) {
					$ra = self::gh_retry_after( $hdr );
					self::gh_search_set_cooldown( $ra );
					$msg = (string) ( is_array( $j ) ? ( $j['message'] ?? $raw ) : $raw );
					return self::gh_search_limit_err( 'GitHub HTTP ' . (int) $code . ': ' . mb_substr( $msg, 0, 200 ), $ra );
				}
				return self::gh_err( $code, $j, $raw, $path, $hdr );
			}
			return self::gh_search_format( $j );
		} finally {
			if ( $locked ) { Economy::release_lock( 'mcp_gh_search' ); }
		}
	}

	private static function t_gh_branches( $a ) {
		[ $code, $j, $raw ] = self::gh( 'GET', '/branches?per_page=100' );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'branches' => array_map( function ( $b ) { return [ 'name' => $b['name'] ?? '', 'sha' => $b['commit']['sha'] ?? '' ]; }, (array) $j ) ];
	}

	/** Lockfiles, minified bundles, source maps and generated assets skipped by default in gh_pr_files. */
	public static function is_noisy_file( $path ) {
		$p = (string) $path;
		if ( preg_match( '#(^|/)(package-lock\.json|yarn\.lock|pnpm-lock\.yaml|composer\.lock|Gemfile\.lock|poetry\.lock|Cargo\.lock|Pipfile\.lock|go\.sum)$#i', $p ) ) { return true; }
		if ( preg_match( '#\.lock$#i', $p ) ) { return true; }
		if ( preg_match( '#\.(min|bundle)\.(js|css|mjs|cjs)$#i', $p ) ) { return true; }
		if ( preg_match( '#\.(js|css)\.map$#i', $p ) ) { return true; }
		if ( preg_match( '#(^|/)(generated|dist|build)/#i', $p ) ) { return true; }
		if ( 0 === strpos( $p, 'wp-content/themes/artaquest-theme/app/assets/' ) ) { return true; }
		return false;
	}

	private static function files_out( $files ) {
		return array_map( function ( $f ) {
			$patch = (string) ( $f['patch'] ?? '' );
			if ( mb_strlen( $patch ) > self::MAX_PATCH ) {
				$patch = mb_substr( $patch, 0, self::MAX_PATCH ) . "\n…[truncated, ask for more with gh_get_file]";
			}
			return [ 'file' => $f['filename'] ?? '', 'status' => $f['status'] ?? '', 'additions' => $f['additions'] ?? 0, 'deletions' => $f['deletions'] ?? 0, 'patch' => $patch ];
		}, (array) $files );
	}

	private static function t_gh_compare( $a ) {
		$base    = self::ref( $a, 'base' );
		$inc_gen = ! empty( $a['include_generated'] );
		[ $code, $j, $raw ] = self::gh( 'GET', '/compare/' . self::enc_ref( $base ) . '...' . self::enc_ref( self::ref( $a, 'head' ) ) );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$commits = array_map( function ( $c ) { return substr( (string) ( $c['sha'] ?? '' ), 0, 10 ) . ' ' . strtok( (string) ( $c['commit']['message'] ?? '' ), "\n" ); }, (array) ( $j['commits'] ?? [] ) );
		$kept = []; $skipped = [];
		foreach ( (array) ( $j['files'] ?? [] ) as $f ) {
			$fn = (string) ( $f['filename'] ?? '' );
			if ( ! $inc_gen && self::is_noisy_file( $fn ) ) { $skipped[] = $fn; } else { $kept[] = $f; }
		}
		$res = [ 'status' => $j['status'] ?? '', 'ahead_by' => $j['ahead_by'] ?? 0, 'behind_by' => $j['behind_by'] ?? 0, 'commits' => $commits, 'files' => self::files_out( $kept ) ];
		if ( $skipped ) {
			$res['skipped'] = $skipped;
			$res['skipped_note'] = 'Pass include_generated:true to inspect skipped lockfiles/minified/generated files.';
		}
		return $res;
	}

	/** Branch names we refuse to write to directly. */
	public static function protected_branch( $b ) {
		// Canonicalise the way git would resolve it: case, "/", ".", ".." and the refs/ heads/ prefixes — "/main",
		// "foo/../main", "refs/heads/main", "heads/main", "MAIN" … are all main.
		$segs = [];
		foreach ( explode( '/', strtolower( str_replace( '\\', '/', trim( (string) $b ) ) ) ) as $s ) {
			$s = trim( $s );
			if ( '' === $s || '.' === $s ) { continue; }
			if ( '..' === $s ) { array_pop( $segs ); continue; }
			$segs[] = $s;
		}
		while ( $segs && in_array( $segs[0], [ 'refs', 'heads' ], true ) ) { array_shift( $segs ); }
		return in_array( implode( '/', $segs ), [ 'main', 'master' ], true );
	}

	private static function t_gh_create_branch( $a ) {
		$br = trim( (string) $a['branch'] );
		if ( self::protected_branch( $br ) || ! self::valid_branch( $br ) ) { return [ 'error' => 'bad branch name' ]; }
		[ $code, $j, $raw ] = self::gh( 'GET', '/commits/' . self::enc_ref( self::ref( $a, 'from' ) ) );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$sha = (string) $j['sha'];
		[ $code, $j, $raw ] = self::gh( 'POST', '/git/refs', [ 'ref' => 'refs/heads/' . $br, 'sha' => $sha ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'branch' => $br, 'sha' => $sha ];
	}

	/** A commit message CI would reject (main is protected against force-push, so it would stay forever). '' = fine. */
	public static function bad_message( $msg ) {
		$msg = (string) $msg;
		if ( '' === trim( $msg ) ) { return 'empty commit message'; }
		if ( preg_match( '/^\s*Co-authored-by:/mi', $msg ) ) { return 'no Co-authored-by trailer (CONTRIBUTING.md)'; }
		if ( preg_match( '/generated (with|by)/i', $msg ) ) { return 'no "generated with" line (CONTRIBUTING.md)'; }
		return '';
	}

	/** Exact key-shaped values allowed by tools/preflight.sh (YouTube's public InnerTube Android key). */
	private static function allowed_key_values() {
		return [ 'AIza' . 'SyA8eiZmM1FaDVjRy-df2KTyQ_vz_yYM39w' ];
	}

	/** Content that looks like a credential. '' = fine. */
	public static function looks_secret( $text ) {
		$text = (string) $text;
		$allow_google = self::allowed_key_values();
		$pats = [
			'/-----BEGIN [A-Z ]*PRIVATE KEY-----/' => 'a private key',
			'/\b(ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}/' => 'a GitHub token',
			'/\bgithub_pat_[A-Za-z0-9_]{40,}/' => 'a GitHub token',
			'/\b[rs]k_live_[A-Za-z0-9]{16,}/' => 'a Stripe live key',
			'/\bAKIA[0-9A-Z]{16}\b/' => 'an AWS key',
			'/\bxox[abprs]-[A-Za-z0-9-]{10,}/' => 'a Slack token',
			'#wp-json/aq/v1/mcp/[A-Za-z0-9_-]{32,}#i' => 'an MCP path-token URL',
		];
		foreach ( $pats as $re => $what ) { if ( preg_match( $re, $text ) ) { return $what; } }
		if ( preg_match_all( '/\bAIza[0-9A-Za-z_\-]{35}\b/', $text, $gm ) ) {
			foreach ( $gm[0] as $gkey ) {
				if ( ! in_array( $gkey, $allow_google, true ) ) {
					return 'a Google API key';
				}
			}
		}
		foreach ( [ 'GITHUB_MCP_TOKEN', 'CAST_RELAY_AZ_CLIENT_SECRET', 'CAST_RELAY_OPS_AZ_CLIENT_SECRET', 'MAIL_TITAN_PASSWORD', 'CAST_LIVE_RELAY_SECRET' ] as $k ) {
			$v = (string) Secrets::get( $k );
			if ( strlen( $v ) >= 8 && false !== strpos( $text, $v ) ) { return 'a vault secret'; }
		}
		return '';
	}

	private static function t_gh_patch_files( $a ) {
		$br = trim( (string) $a['branch'] );
		if ( self::protected_branch( $br ) ) { return [ 'error' => 'refused: never commit to main — use a branch and a PR' ]; }
		if ( ! self::valid_branch( $br ) ) { return [ 'error' => 'bad branch name' ]; }
		$want_sha = strtolower( trim( (string) ( $a['expected_head_sha'] ?? '' ) ) );
		if ( ! preg_match( '/^[0-9a-f]{40}$/', $want_sha ) ) { return [ 'error' => 'expected_head_sha must be a 40-character lowercase hex SHA' ]; }
		if ( '' !== ( $why = self::bad_message( $a['message'] ) ) ) { return [ 'error' => 'refused: ' . $why ]; }
		if ( '' !== ( $w = self::looks_secret( $a['message'] ) ) ) { return [ 'error' => 'refused: the commit message contains what looks like ' . $w ]; }

		$patches = is_array( $a['patches'] ?? null ) ? $a['patches'] : [];
		if ( ! $patches || count( $patches ) > self::MAX_PATCH_ITEMS ) {
			return [ 'error' => 'patches: 1–' . self::MAX_PATCH_ITEMS . ' entries' ];
		}
		$grouped = [];
		foreach ( $patches as $idx => $p ) {
			$rp = is_array( $p ) ? self::clean_repo_path( $p['path'] ?? '' ) : '';
			if ( '' === $rp ) { return [ 'error' => 'bad path in patches[' . $idx . ']' ]; }
			if ( preg_match( '#(^|/)(\.env($|\.)|id_rsa|id_ed25519|id_ecdsa|id_dsa)|\.(pem|key|p12|pfx)$#i', $rp ) ) {
				return [ 'error' => 'refused: ' . $rp . ' looks like a credential file' ];
			}
			if ( ! array_key_exists( 'find', $p ) || ! is_string( $p['find'] ) || '' === $p['find'] ) {
				return [ 'error' => 'patches[' . $idx . '].find must be a non-empty string' ];
			}
			if ( ! array_key_exists( 'replace', $p ) || ! is_string( $p['replace'] ) ) {
				return [ 'error' => 'patches[' . $idx . '].replace must be a string' ];
			}
			if ( '' !== ( $w = self::looks_secret( $p['replace'] ) ) ) {
				return [ 'error' => 'refused: patches[' . $idx . '].replace contains what looks like ' . $w ];
			}
			$grouped[ $rp ][] = [
				'find'        => $p['find'],
				'replace'     => $p['replace'],
				'replace_all' => ! empty( $p['replace_all'] ),
			];
		}

		[ $code, $j, $raw, $hdr ] = self::gh( 'GET', '/git/ref/heads/' . self::enc_path( $br ), null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw, '', $hdr ); }
		if ( ! isset( $j['object']['sha'] ) || 'refs/heads/' . $br !== (string) ( $j['ref'] ?? '' ) ) {
			return [ 'error' => 'branch ' . $br . ' does not exist (or the name is only a prefix of other branches)' ];
		}
		$parent = strtolower( (string) $j['object']['sha'] );
		if ( $parent !== $want_sha ) {
			return [ 'error' => 'refused: branch head SHA mismatch (expected ' . $want_sha . ', actual ' . $parent . ')' ];
		}

		[ $code, $j, $raw, $hdr ] = self::gh( 'GET', '/git/commits/' . $parent, null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw, '', $hdr ); }
		$base_tree = (string) $j['tree']['sha'];
		[ $code, $bt, $raw, $hdr ] = self::gh( 'GET', '/git/trees/' . rawurlencode( $base_tree ) . '?recursive=1', null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $bt, $raw, '', $hdr ); }
		$modes = [];
		foreach ( (array) ( $bt['tree'] ?? [] ) as $e ) {
			if ( isset( $e['path'], $e['mode'] ) ) { $modes[ (string) $e['path'] ] = (string) $e['mode']; }
		}

		$tree = [];
		$edits_applied = 0;
		foreach ( $grouped as $rp => $edits ) {
			$cur_mode = $modes[ $rp ] ?? '';
			if ( in_array( $cur_mode, [ '120000', '160000' ], true ) ) {
				return [ 'error' => 'refused: ' . $rp . ' is a symlink or submodule' ];
			}
			[ $fc, $fj, $fraw, $fhdr ] = self::gh( 'GET', '/contents/' . self::enc_path( $rp ) . '?ref=' . rawurlencode( $parent ), null, 'application/vnd.github+json', true );
			if ( 200 !== $fc || ! is_array( $fj ) || isset( $fj[0] ) ) {
				return 200 !== $fc ? self::gh_err( $fc, $fj, $fraw, '', $fhdr ) : [ 'error' => $rp . ' is not a file' ];
			}
			$text = isset( $fj['content'] ) ? (string) base64_decode( (string) $fj['content'] ) : '';
			$dl   = (string) ( $fj['download_url'] ?? '' );
			if ( '' === $text && (int) ( $fj['size'] ?? 0 ) > 0 && 0 === strpos( $dl, 'https://raw.githubusercontent.com/' ) ) {
				[ $dc, $db ] = self::http( 'GET', $dl, [ 'timeout' => 25, 'redirection' => 0, 'headers' => [ 'User-Agent' => 'artasite-mcp' ] ] );
				if ( 200 !== (int) $dc ) { return [ 'error' => 'could not download ' . $rp . ' (HTTP ' . (int) $dc . ')' ]; }
				$text = (string) $db;
			}
			foreach ( $edits as $e ) {
				$hits = substr_count( $text, $e['find'] );
				if ( 0 === $hits ) {
					return [ 'error' => 'patch failed on ' . $rp . ': find string not found' ];
				}
				if ( $hits > 1 && ! $e['replace_all'] ) {
					return [ 'error' => 'patch failed on ' . $rp . ': find string matched ' . $hits . ' times (provide more context or set replace_all: true)' ];
				}
				$text = str_replace( $e['find'], $e['replace'], $text );
				$edits_applied += $e['replace_all'] ? $hits : 1;
			}
			if ( '' !== ( $w = self::looks_secret( $text ) ) ) {
				return [ 'error' => 'refused: ' . $rp . ' contains what looks like ' . $w ];
			}
			$mode   = '100755' === $cur_mode ? '100755' : '100644';
			$tree[] = [ 'path' => $rp, 'mode' => $mode, 'type' => 'blob', 'content' => $text ];
		}

		[ $code, $t, $raw, $hdr ] = self::gh( 'POST', '/git/trees', [ 'base_tree' => $base_tree, 'tree' => $tree ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $t, $raw, '', $hdr ); }
		[ $code, $c, $raw, $hdr ] = self::gh( 'POST', '/git/commits', [ 'message' => (string) $a['message'], 'tree' => (string) $t['sha'], 'parents' => [ $parent ] ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $c, $raw, '', $hdr ); }
		[ $code, $u, $raw, $hdr ] = self::gh( 'PATCH', '/git/refs/heads/' . self::enc_path( $br ), [ 'sha' => (string) $c['sha'], 'force' => false ] );
		if ( 200 !== $code ) { return self::gh_err( $code, $u, $raw, '', $hdr ); }
		return [
			'branch'        => $br,
			'commit'        => (string) $c['sha'],
			'parent'        => $parent,
			'files_patched' => count( $tree ),
			'edits_applied' => $edits_applied,
		];
	}

	private static function t_gh_commit_files( $a ) {
		$br = trim( (string) $a['branch'] );
		if ( self::protected_branch( $br ) ) { return [ 'error' => 'refused: never commit to main — use a branch and a PR' ]; }
		if ( ! self::valid_branch( $br ) ) { return [ 'error' => 'bad branch name' ]; }
		if ( '' !== ( $why = self::bad_message( $a['message'] ) ) ) { return [ 'error' => 'refused: ' . $why ]; }
		if ( '' !== ( $w = self::looks_secret( $a['message'] ) ) ) { return [ 'error' => 'refused: the commit message contains what looks like ' . $w ]; }
		$files = is_array( $a['files'] ) ? $a['files'] : [];
		if ( ! $files || count( $files ) > 100 ) { return [ 'error' => 'files: 1–100 entries' ]; }
		$want = [];
		foreach ( $files as $f ) {
			$p = is_array( $f ) ? self::clean_repo_path( $f['path'] ?? '' ) : '';
			if ( '' === $p ) { return [ 'error' => 'bad path in files' ]; }
			$del = ! empty( $f['delete'] );
			if ( preg_match( '#(^|/)(\.env($|\.)|id_rsa|id_ed25519|id_ecdsa|id_dsa)|\.(pem|key|p12|pfx)$#i', $p ) && ! $del ) { return [ 'error' => 'refused: ' . $p . ' looks like a credential file' ]; }
			if ( ! $del ) {
				if ( ! array_key_exists( 'content', $f ) || ! is_string( $f['content'] ) ) { return [ 'error' => 'refused: ' . $p . ' needs a string "content" (or "delete": true)' ]; }
				if ( '' !== ( $w = self::looks_secret( $f['content'] ) ) ) { return [ 'error' => 'refused: ' . $p . ' contains what looks like ' . $w ]; }
			}
			$want[] = [ 'path' => $p, 'delete' => $del, 'content' => $del ? '' : $f['content'], 'exec' => array_key_exists( 'executable', $f ) ? (bool) $f['executable'] : null ];
		}
		[ $code, $j, $raw ] = self::gh( 'GET', '/git/ref/heads/' . self::enc_path( $br ), null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		// /git/ref/heads/<x> answers with an ARRAY of prefix matches when <x> itself is not a branch.
		if ( ! isset( $j['object']['sha'] ) || 'refs/heads/' . $br !== (string) ( $j['ref'] ?? '' ) ) { return [ 'error' => 'branch ' . $br . ' does not exist (or the name is only a prefix of other branches)' ]; }
		$parent = (string) $j['object']['sha'];
		[ $code, $j, $raw ] = self::gh( 'GET', '/git/commits/' . $parent, null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$base_tree = (string) $j['tree']['sha'];
		// Keep each existing file's mode (an edit to tools/*.sh must not drop its +x); new files are 100644.
		[ $code, $bt, $raw ] = self::gh( 'GET', '/git/trees/' . rawurlencode( $base_tree ) . '?recursive=1', null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $bt, $raw ); }
		$modes = [];
		foreach ( (array) ( $bt['tree'] ?? [] ) as $e ) { if ( isset( $e['path'], $e['mode'] ) ) { $modes[ (string) $e['path'] ] = (string) $e['mode']; } }
		$tree = [];
		foreach ( $want as $w ) {
			$cur = $modes[ $w['path'] ] ?? '';
			if ( $w['delete'] ) { $tree[] = [ 'path' => $w['path'], 'mode' => '100755' === $cur ? '100755' : '100644', 'type' => 'blob', 'sha' => null ]; continue; }
			if ( in_array( $cur, [ '120000', '160000' ], true ) ) { return [ 'error' => 'refused: ' . $w['path'] . ' is a symlink or submodule' ]; }
			$mode = true === $w['exec'] ? '100755' : ( false === $w['exec'] ? '100644' : ( '100755' === $cur ? '100755' : '100644' ) );
			$tree[] = [ 'path' => $w['path'], 'mode' => $mode, 'type' => 'blob', 'content' => $w['content'] ];
		}
		[ $code, $t, $raw ] = self::gh( 'POST', '/git/trees', [ 'base_tree' => $base_tree, 'tree' => $tree ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $t, $raw ); }
		[ $code, $c, $raw ] = self::gh( 'POST', '/git/commits', [ 'message' => (string) $a['message'], 'tree' => (string) $t['sha'], 'parents' => [ $parent ] ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $c, $raw ); }
		[ $code, $u, $raw ] = self::gh( 'PATCH', '/git/refs/heads/' . self::enc_path( $br ), [ 'sha' => (string) $c['sha'], 'force' => false ] );
		if ( 200 !== $code ) { return self::gh_err( $code, $u, $raw ); }
		return [ 'branch' => $br, 'commit' => (string) $c['sha'], 'parent' => $parent, 'files' => count( $tree ) ];
	}

	private static function t_gh_list_issues( $a ) {
		$state  = in_array( ( $a['state'] ?? '' ), [ 'open', 'closed', 'all' ], true ) ? (string) $a['state'] : 'open';
		$labels = trim( (string) ( $a['labels'] ?? '' ) );
		[ $since_ts, $serr ] = self::parse_since_ts( $a['since'] ?? '' );
		if ( '' !== $serr ) { return [ 'error' => $serr ]; }
		$qs = '?per_page=100&state=' . rawurlencode( $state );
		if ( '' !== $labels ) { $qs .= '&labels=' . rawurlencode( $labels ); }
		if ( null !== $since_ts ) {
			$raw_since  = trim( (string) ( $a['since'] ?? '' ) );
			$norm_since = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw_since ) ? $raw_since . 'T00:00:00Z' : $raw_since;
			$qs .= '&since=' . rawurlencode( $norm_since );
		}
		[ $code, $j, $raw ] = self::gh( 'GET', '/issues' . $qs );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$rows       = is_array( $j ) ? $j : [];
		$api_capped = count( $rows ) >= 100;
		$out = [];
		foreach ( $rows as $it ) {
			if ( ! is_array( $it ) || ! empty( $it['pull_request'] ) ) { continue; }
			$lbls = [];
			foreach ( (array) ( $it['labels'] ?? [] ) as $lbl ) {
				$ln = is_array( $lbl ) ? (string) ( $lbl['name'] ?? '' ) : (string) $lbl;
				if ( '' !== $ln ) { $lbls[] = $ln; }
			}
			$out[] = [
				'number'     => (int) ( $it['number'] ?? 0 ),
				'title'      => (string) ( $it['title'] ?? '' ),
				'state'      => (string) ( $it['state'] ?? '' ),
				'labels'     => $lbls,
				'author'     => (string) ( $it['user']['login'] ?? '' ),
				'created_at' => (string) ( $it['created_at'] ?? '' ),
				'updated_at' => (string) ( $it['updated_at'] ?? '' ),
				'url'        => (string) ( $it['html_url'] ?? '' ),
			];
		}
		$res = [ 'count' => count( $out ), 'truncated' => $api_capped, 'issues' => $out ];
		if ( $api_capped ) {
			$res['note'] = 'truncated (GitHub 100-item page limit reached), ask for more with labels or since';
		}
		return $res;
	}

	private static function t_gh_issue_get( $a ) {
		$n = (int) ( $a['number'] ?? 0 );
		if ( $n <= 0 ) { return [ 'error' => 'number must be a positive issue number' ]; }
		[ $code, $it, $raw ] = self::gh( 'GET', '/issues/' . $n );
		if ( 200 !== $code ) { return self::gh_err( $code, $it, $raw ); }
		$lbls = [];
		foreach ( (array) ( $it['labels'] ?? [] ) as $lbl ) {
			$ln = is_array( $lbl ) ? (string) ( $lbl['name'] ?? '' ) : (string) $lbl;
			if ( '' !== $ln ) { $lbls[] = $ln; }
		}
		$body = (string) ( $it['body'] ?? '' );
		if ( mb_strlen( $body ) > self::MAX_TASK_BODY ) {
			$body = mb_substr( $body, 0, self::MAX_TASK_BODY ) . "\n…[truncated]";
		}
		return [
			'number'     => (int) ( $it['number'] ?? $n ),
			'title'      => (string) ( $it['title'] ?? '' ),
			'body'       => $body,
			'state'      => (string) ( $it['state'] ?? '' ),
			'labels'     => $lbls,
			'author'     => (string) ( $it['user']['login'] ?? '' ),
			'created_at' => (string) ( $it['created_at'] ?? '' ),
			'updated_at' => (string) ( $it['updated_at'] ?? '' ),
			'is_pr'      => ! empty( $it['pull_request'] ),
			'url'        => (string) ( $it['html_url'] ?? '' ),
		];
	}

	private static function t_gh_issue_comments( $a ) {
		$n = (int) ( $a['number'] ?? 0 );
		if ( $n <= 0 ) { return [ 'error' => 'number must be a positive issue number' ]; }
		$limit = max( 1, min( 100, (int) ( $a['limit'] ?? 20 ) ) );
		$since = trim( (string) ( $a['since'] ?? '' ) );
		[ $since_ts, $serr ] = self::parse_since_ts( $since );
		if ( '' !== $serr ) { return [ 'error' => $serr ]; }
		$norm_since = '';
		if ( '' !== $since ) {
			$norm_since = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ? $since . 'T00:00:00Z' : $since;
		}
		$qs = '?per_page=100' . ( '' !== $norm_since ? '&since=' . rawurlencode( $norm_since ) : '' );
		[ $ic, $ij, $iraw ] = self::gh( 'GET', '/issues/' . $n . '/comments' . $qs );
		if ( 200 !== $ic ) { return self::gh_err( $ic, $ij, $iraw ); }
		$rows       = is_array( $ij ) ? $ij : [];
		$api_capped = count( $rows ) >= 100;
		$all = [];
		foreach ( $rows as $c ) {
			if ( ! is_array( $c ) ) { continue; }
			$created = (string) ( $c['created_at'] ?? '' );
			$cts     = '' !== $created ? strtotime( $created ) : false;
			if ( null !== $since_ts && false !== $cts && $cts < $since_ts ) { continue; }
			$body = (string) ( $c['body'] ?? '' );
			if ( mb_strlen( $body ) > self::MAX_COMMENT ) {
				$body = mb_substr( $body, 0, self::MAX_COMMENT ) . "\n…[truncated]";
			}
			$all[] = [
				'type'       => 'issue',
				'author'     => (string) ( $c['user']['login'] ?? '' ),
				'created_at' => $created,
				'body'       => $body,
				'_ts'        => false !== $cts ? $cts : 0,
				'_id'        => (int) ( $c['id'] ?? 0 ),
			];
		}
		usort( $all, function ( $x, $y ) {
			if ( $x['_ts'] !== $y['_ts'] ) { return $x['_ts'] <=> $y['_ts']; }
			$c = strcmp( $x['created_at'], $y['created_at'] );
			return 0 !== $c ? $c : ( $x['_id'] <=> $y['_id'] );
		} );
		$total     = count( $all );
		$sliced    = $total > $limit ? array_slice( $all, -$limit ) : $all;
		$sliced    = array_map( function ( $r ) { unset( $r['_ts'], $r['_id'] ); return $r; }, $sliced );
		$truncated = $total > $limit || $api_capped;
		$out = [
			'number'    => $n,
			'count'     => count( $sliced ),
			'total'     => $total,
			'truncated' => $truncated,
			'comments'  => $sliced,
		];
		if ( $api_capped ) {
			$out['note'] = 'truncated (GitHub 100-comment page limit reached), ask for more with since';
		} elseif ( $truncated ) {
			$out['note'] = 'truncated, ask for more with limit or since';
		}
		return $out;
	}

	private static function t_gh_create_issue( $a ) {
		if ( ! class_exists( '\\AQ\\McpCreateIssue', false ) && is_readable( __DIR__ . '/McpCreateIssue.php' ) ) { require_once __DIR__ . '/McpCreateIssue.php'; }
		return McpCreateIssue::handle(
			$a,
			function ( $method, $path, $body = null ) { return self::gh( $method, $path, $body ); },
			function ( $code, $j, $raw, $path = '' ) { return self::gh_err( $code, $j, $raw, $path ); }
		);
	}

	private static function t_gh_list_prs( $a ) {
		$state = in_array( ( $a['state'] ?? '' ), [ 'open', 'closed', 'all' ], true ) ? $a['state'] : 'open';
		[ $code, $j, $raw ] = self::gh( 'GET', '/pulls?per_page=30&state=' . $state );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'prs' => array_map( function ( $p ) {
			$row = [ 'number' => $p['number'] ?? 0, 'title' => $p['title'] ?? '', 'state' => $p['state'] ?? '', 'draft' => (bool) ( $p['draft'] ?? false ), 'head' => $p['head']['ref'] ?? '', 'head_sha' => $p['head']['sha'] ?? '' ];
			if ( ! empty( $p['merged_at'] ) ) { $row['merged_at'] = $p['merged_at']; }
			return $row;
		}, (array) $j ) ];
	}

	private static function checks_for( $sha, $bypass_cache = false ) {
		[ $code, $j ] = self::gh( 'GET', '/commits/' . rawurlencode( $sha ) . '/check-runs?per_page=100', null, 'application/vnd.github+json', $bypass_cache );
		if ( 200 !== $code ) { return null; }
		return array_map( function ( $c ) {
			return [ 'name' => $c['name'] ?? '', 'status' => $c['status'] ?? '', 'conclusion' => $c['conclusion'] ?? null, 'job_id' => $c['id'] ?? 0 ];
		}, (array) ( $j['check_runs'] ?? [] ) );
	}

	/** [ green, why ] — every check completed as success/neutral/skipped, and at least one succeeded. */
	public static function checks_green( $checks ) {
		if ( ! is_array( $checks ) ) { return [ false, 'could not read the checks' ]; }
		if ( ! $checks ) { return [ false, 'no checks have run on the head commit' ]; }
		$won = 0;
		foreach ( $checks as $c ) {
			if ( 'completed' !== $c['status'] ) { return [ false, 'check still running: ' . $c['name'] ]; }
			if ( ! in_array( $c['conclusion'], [ 'success', 'neutral', 'skipped' ], true ) ) { return [ false, 'check not green: ' . $c['name'] . ' (' . $c['conclusion'] . ')' ]; }
			if ( 'success' === $c['conclusion'] ) { $won++; }
		}
		if ( ! $won ) { return [ false, 'no check succeeded (all were skipped or neutral)' ]; }
		return [ true, '' ];
	}

	private static function t_gh_get_pr( $a ) {
		$n = (int) $a['number'];
		[ $code, $p, $raw ] = self::gh( 'GET', '/pulls/' . $n );
		if ( 200 !== $code ) { return self::gh_err( $code, $p, $raw ); }
		$checks = self::checks_for( (string) $p['head']['sha'] );
		[ $green, $why ] = self::checks_green( $checks );
		$out = [
			'number' => $n, 'title' => $p['title'] ?? '', 'state' => $p['state'] ?? '', 'draft' => (bool) ( $p['draft'] ?? false ),
			'merged' => (bool) ( $p['merged'] ?? false ), 'mergeable' => $p['mergeable'] ?? null,
			'head' => $p['head']['ref'] ?? '', 'head_sha' => $p['head']['sha'] ?? '', 'base' => $p['base']['ref'] ?? '',
			'url' => $p['html_url'] ?? '', 'body' => (string) ( $p['body'] ?? '' ),
			'checks_green' => $green, 'checks' => $checks,
		];
		if ( '' !== $why ) { $out['checks_note'] = $why; }
		return $out;
	}

	private static function t_gh_pr_files( $a ) {
		$page     = max( 1, (int) ( $a['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $a['per_page'] ?? 20 ) ) );
		$inc_gen  = ! empty( $a['include_generated'] );
		[ $code, $j, $raw ] = self::gh( 'GET', '/pulls/' . (int) $a['number'] . '/files?per_page=' . $per_page . '&page=' . $page );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$rows = is_array( $j ) ? $j : [];
		$kept = []; $skipped = [];
		foreach ( $rows as $f ) {
			$fn = (string) ( $f['filename'] ?? '' );
			if ( ! $inc_gen && self::is_noisy_file( $fn ) ) { $skipped[] = $fn; } else { $kept[] = $f; }
		}
		$out = [
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => count( $rows ) >= $per_page,
			'files'    => self::files_out( $kept ),
		];
		if ( $skipped ) {
			$out['skipped'] = $skipped;
			$out['skipped_note'] = 'Pass include_generated:true to inspect skipped lockfiles/minified/generated files.';
		}
		return $out;
	}

	private static function t_gh_pr_comments( $a ) {
		$pr = (int) ( $a['pr'] ?? 0 );
		if ( $pr <= 0 ) { return [ 'error' => 'pr must be a positive PR number' ]; }
		$limit = max( 1, min( 100, (int) ( $a['limit'] ?? 20 ) ) );
		$since = trim( (string) ( $a['since'] ?? '' ) );
		[ $since_ts, $serr ] = self::parse_since_ts( $since );
		if ( '' !== $serr ) { return [ 'error' => $serr ]; }
		$norm_since = '';
		if ( '' !== $since ) {
			$norm_since = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ? $since . 'T00:00:00Z' : $since;
		}
		$qs = '?per_page=100' . ( '' !== $norm_since ? '&since=' . rawurlencode( $norm_since ) : '' );
		[ $ic, $ij, $iraw ] = self::gh( 'GET', '/issues/' . $pr . '/comments' . $qs );
		if ( 200 !== $ic ) { return self::gh_err( $ic, $ij, $iraw ); }
		[ $rc, $rj, $rraw ] = self::gh( 'GET', '/pulls/' . $pr . '/comments' . $qs );
		if ( 200 !== $rc ) { return self::gh_err( $rc, $rj, $rraw ); }
		$issue_rows  = is_array( $ij ) ? $ij : [];
		$review_rows = is_array( $rj ) ? $rj : [];
		$api_capped  = count( $issue_rows ) >= 100 || count( $review_rows ) >= 100;
		$all = [];
		foreach ( [ [ 'issue', $issue_rows ], [ 'review', $review_rows ] ] as [ $type, $rows ] ) {
			foreach ( $rows as $c ) {
				if ( ! is_array( $c ) ) { continue; }
				$created = (string) ( $c['created_at'] ?? '' );
				$cts     = '' !== $created ? strtotime( $created ) : false;
				if ( null !== $since_ts && false !== $cts && $cts < $since_ts ) { continue; }
				$body = (string) ( $c['body'] ?? '' );
				if ( mb_strlen( $body ) > self::MAX_COMMENT ) {
					$body = mb_substr( $body, 0, self::MAX_COMMENT ) . "\n…[truncated]";
				}
				$row = [
					'type'       => $type,
					'author'     => (string) ( $c['user']['login'] ?? '' ),
					'created_at' => $created,
					'body'       => $body,
					'_ts'        => false !== $cts ? $cts : 0,
					'_id'        => (int) ( $c['id'] ?? 0 ),
				];
				if ( 'review' === $type && ! empty( $c['path'] ) ) {
					$row['path'] = (string) $c['path'];
					if ( isset( $c['line'] ) && is_numeric( $c['line'] ) ) { $row['line'] = (int) $c['line']; }
				}
				$all[] = $row;
			}
		}
		usort( $all, function ( $x, $y ) {
			if ( $x['_ts'] !== $y['_ts'] ) { return $x['_ts'] <=> $y['_ts']; }
			$c = strcmp( $x['created_at'], $y['created_at'] );
			return 0 !== $c ? $c : ( $x['_id'] <=> $y['_id'] );
		} );
		$total     = count( $all );
		$sliced    = $total > $limit ? array_slice( $all, -$limit ) : $all;
		$sliced    = array_map( function ( $r ) { unset( $r['_ts'], $r['_id'] ); return $r; }, $sliced );
		$truncated = $total > $limit || $api_capped;
		$out = [
			'pr'        => $pr,
			'count'     => count( $sliced ),
			'total'     => $total,
			'truncated' => $truncated,
			'comments'  => $sliced,
		];
		if ( $api_capped ) {
			$out['note'] = 'truncated (GitHub 100-comment page limit reached), ask for more with since';
		} elseif ( $truncated ) {
			$out['note'] = 'truncated, ask for more with limit or since';
		}
		return $out;
	}

	private static function t_gh_create_pr( $a ) {
		$head = trim( (string) $a['head'] );
		if ( self::protected_branch( $head ) || ! self::valid_branch( $head ) ) { return [ 'error' => 'head must be a valid branch name, not main' ]; }
		foreach ( [ 'title', 'body' ] as $k ) {
			if ( '' !== ( $w = self::looks_secret( $a[ $k ] ) ) ) { return [ 'error' => 'refused: the ' . $k . ' contains what looks like ' . $w ]; }
		}
		[ $code, $j, $raw ] = self::gh( 'POST', '/pulls', [ 'title' => (string) $a['title'], 'head' => $head, 'base' => 'main', 'body' => (string) $a['body'], 'draft' => ! isset( $a['draft'] ) || (bool) $a['draft'] ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'number' => $j['number'] ?? 0, 'url' => $j['html_url'] ?? '', 'draft' => (bool) ( $j['draft'] ?? false ) ];
	}

	private static function t_gh_update_pr( $a ) {
		$n = (int) $a['number'];
		$patch = [];
		foreach ( [ 'title', 'body' ] as $k ) { if ( isset( $a[ $k ] ) && '' !== $a[ $k ] ) { $patch[ $k ] = (string) $a[ $k ]; } }
		foreach ( $patch as $k => $v ) {
			if ( '' !== ( $w = self::looks_secret( $v ) ) ) { return [ 'error' => 'refused: the ' . $k . ' contains what looks like ' . $w ]; }
		}
		if ( isset( $a['state'] ) && in_array( $a['state'], [ 'open', 'closed' ], true ) ) { $patch['state'] = $a['state']; }
		$out = [ 'number' => $n ];
		if ( $patch ) {
			[ $code, $j, $raw ] = self::gh( 'PATCH', '/pulls/' . $n, $patch );
			if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
			$out['updated'] = array_keys( $patch );
		}
		if ( ! empty( $a['ready'] ) ) {
			[ $code, $p, $raw ] = self::gh( 'GET', '/pulls/' . $n, null, 'application/vnd.github+json', true );
			if ( 200 !== $code ) { return self::gh_err( $code, $p, $raw ); }
			[ $code, $g, $raw ] = self::gh( 'POST', '/graphql', [ 'query' => 'mutation($id:ID!){markPullRequestReadyForReview(input:{pullRequestId:$id}){pullRequest{isDraft}}}', 'variables' => [ 'id' => (string) $p['node_id'] ] ] );
			if ( 200 !== $code || ! empty( $g['errors'] ) ) { return [ 'error' => 'could not mark ready: ' . mb_substr( wp_json_encode( $g['errors'] ?? $raw ), 0, 300 ) ]; }
			$out['ready'] = true;
		}
		return $out;
	}

	private static function t_gh_comment( $a ) {
		if ( '' !== ( $w = self::looks_secret( $a['body'] ) ) ) { return [ 'error' => 'refused: the comment contains what looks like ' . $w ]; }
		$path = '/issues/' . (int) $a['number'] . '/comments';
		[ $code, $j, $raw ] = self::gh( 'POST', $path, [ 'body' => (string) $a['body'] ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $j, $raw, $path ); }
		return [ 'url' => $j['html_url'] ?? '' ];
	}

	// ── Critic review submission ─────────────────────────────────────────────

	/** Extract the Actor field value from a PR body (mirrors tools/pr-protocol-check.py). */
	public static function pr_body_actor( $body ) {
		$text = (string) preg_replace( '/<!--.*?-->/s', '', (string) $body );
		if ( preg_match( '/^[ \t]*[-*]*[ \t]*\*+[ \t]*actor\b[ \t]*\*+[ \t]*:[ \t]*(.*?)\s*$/im', $text, $m )
			|| preg_match( '/^[ \t]*[-*]*[ \t]*\**[ \t]*actor\b[ \t]*\**[ \t]*:[ \t]*(.*?)\s*$/im', $text, $m ) ) {
			return trim( (string) preg_replace( '/\*+/', '', $m[1] ) );
		}
		return '';
	}

	private static function same_neon_party( $actor, $letter ) {
		$norm_actor = strtolower( (string) preg_replace( '/\s+/', ' ', trim( (string) $actor ) ) );
		if ( $norm_actor === strtolower( 'neon ' . $letter ) ) { return true; }
		if ( 1 === preg_match( '/\bneon\s+' . preg_quote( $letter, '/' ) . '\b/i', (string) $actor ) ) { return true; }
		$email = self::neon_email( $letter );
		if ( '' !== $email && false !== stripos( (string) $actor, $email ) ) { return true; }
		return false;
	}

	/** Update Critic, Critic verdict / score, and All MUSTs fixed lines in a PR body (ignores HTML comments, preserves CRLF, appends missing). */
	public static function update_pr_review_body( $body, $critic, $verdict_val, $musts_val ) {
		$out   = (string) $body;
		$eol   = false !== strpos( $out, "\r\n" ) ? "\r\n" : "\n";
		$saved = [];
		$out   = (string) preg_replace_callback( '/<!--.*?-->/s', function ( $m ) use ( &$saved ) {
			$tok = "\x00AQCMT" . count( $saved ) . "\x00";
			$saved[ $tok ] = $m[0];
			return $tok;
		}, $out );
		$fields = [
			[ '/^([ \t]*[-*]*[ \t]*\**[ \t]*critic\b(?![ \t]+verdict\b)[ \t]*\**[ \t]*:\**)[^\r\n]*(\r?)$/im', $critic, '- **Critic:** ' . $critic ],
			[ '/^([ \t]*[-*]*[ \t]*\**[ \t]*critic[ \t]+verdict(?:[ \t]*\/[ \t]*|[ \t]+)score\b[ \t]*\**[ \t]*:\**)[^\r\n]*(\r?)$/im', $verdict_val, '- **Critic verdict / score:** ' . $verdict_val ],
			[ '/^([ \t]*[-*]*[ \t]*\**[ \t]*all[ \t]+musts[ \t]+fixed\b[ \t]*\**[ \t]*:\**)[^\r\n]*(\r?)$/im', $musts_val, '- **All MUSTs fixed:** ' . $musts_val ],
		];
		$missing = [];
		foreach ( $fields as [ $re, $val, $fallback_line ] ) {
			$count = 0;
			$out = (string) preg_replace_callback( $re, function ( $m ) use ( $val ) { return $m[1] . ' ' . $val . $m[2]; }, $out, 1, $count );
			if ( 0 === $count ) { $missing[] = $fallback_line; }
		}
		if ( $saved ) { $out = strtr( $out, $saved ); }
		if ( $missing ) {
			$out = rtrim( $out ) . ( '' === trim( $out ) ? '' : $eol . $eol ) . implode( $eol, $missing ) . $eol;
		}
		return $out;
	}

	private static function t_review_submit( $a ) {
		if ( '' === self::$letter ) { return [ 'error' => 'cannot identify calling Neon' ]; }
		$n = (int) ( $a['number'] ?? 0 );
		if ( $n <= 0 ) { return [ 'error' => 'number must be a positive PR number' ]; }
		$verdict = strtoupper( trim( (string) ( $a['verdict'] ?? '' ) ) );
		if ( ! in_array( $verdict, [ 'APPROVE', 'REQUEST_CHANGES' ], true ) ) {
			return [ 'error' => 'verdict must be APPROVE or REQUEST_CHANGES' ];
		}
		if ( ! isset( $a['score'] ) || ! is_numeric( $a['score'] ) ) { return [ 'error' => 'score must be a number from 1 to 10' ]; }
		$score = (float) $a['score'];
		if ( $score < 1 || $score > 10 ) { return [ 'error' => 'score must be between 1 and 10' ]; }
		$score_str = floor( $score ) == $score ? (string) (int) $score : rtrim( rtrim( number_format( $score, 1, '.', '' ), '0' ), '.' );

		$lists = [];
		foreach ( [ 'must', 'should', 'nit' ] as $k ) {
			$v = $a[ $k ] ?? [];
			if ( ! is_array( $v ) ) { return [ 'error' => $k . ' must be an array of strings' ]; }
			$items = [];
			foreach ( $v as $item ) {
				$s = trim( (string) $item );
				if ( '' !== $s ) {
					if ( '' !== ( $w = self::looks_secret( $s ) ) ) { return [ 'error' => 'refused: ' . $k . ' contains what looks like ' . $w ]; }
					$items[] = $s;
				}
			}
			$lists[ $k ] = $items;
		}
		$fallback = ! empty( $a['model_fallback'] );
		$chat_url = trim( (string) ( $a['chat_url'] ?? '' ) );
		if ( '' !== $chat_url ) {
			if ( 1 !== preg_match( '#^https://\S+$#i', $chat_url ) ) {
				return [ 'error' => 'chat_url must be a valid https:// URL with no whitespace' ];
			}
			if ( '' !== ( $w = self::looks_secret( $chat_url ) ) ) {
				return [ 'error' => 'refused: chat_url contains what looks like ' . $w ];
			}
		}

		[ $code, $pr, $raw ] = self::gh( 'GET', '/pulls/' . $n, null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $pr, $raw ); }
		if ( ! empty( $pr['merged'] ) ) { return [ 'error' => 'refused: PR #' . $n . ' is already merged' ]; }
		if ( 'open' !== ( $pr['state'] ?? '' ) ) { return [ 'error' => 'refused: PR #' . $n . ' is not open (state: ' . (string) ( $pr['state'] ?? 'unknown' ) . ')' ]; }
		$body   = (string) ( $pr['body'] ?? '' );
		$critic = 'Neon ' . self::$letter;
		$actor  = self::pr_body_actor( $body );
		if ( '' === $actor ) {
			return [ 'error' => 'refused: PR body has no Actor field — cannot verify critic differs from actor' ];
		}
		if ( self::same_neon_party( $actor, self::$letter ) ) {
			return [ 'error' => 'refused: self-review forbidden — Critic (' . $critic . ') matches PR Actor (' . $actor . ')' ];
		}

		$verdict_label = 'APPROVE' === $verdict ? 'APPROVE' : 'REQUEST CHANGES';
		$lines = [
			'<!-- neon-review -->',
			'**Critic:** ' . $critic,
			'**Verdict:** ' . $verdict_label . ' (' . $score_str . '/10)',
			'**Model fallback:** ' . ( $fallback ? 'yes' : 'no' ),
		];
		if ( '' !== $chat_url ) { $lines[] = '**Chat:** ' . $chat_url; }
		foreach ( [ 'must' => 'MUST', 'should' => 'SHOULD', 'nit' => 'NIT' ] as $k => $hdr ) {
			$lines[] = '';
			$lines[] = '### ' . $hdr;
			if ( ! $lists[ $k ] ) { $lines[] = '- (none)'; }
			else { foreach ( $lists[ $k ] as $it ) { $lines[] = '- ' . $it; } }
		}
		$comment_body = implode( "\n", $lines ) . "\n";

		$cpath = '/issues/' . $n . '/comments';
		[ $c_code, $cj, $c_raw ] = self::gh( 'POST', $cpath, [ 'body' => $comment_body ] );
		if ( 201 !== $c_code ) { return self::gh_err( $c_code, $cj, $c_raw, $cpath ); }
		$comment_url = (string) ( $cj['html_url'] ?? '' );

		$pr_verdict = ( 'APPROVE' === $verdict ? 'Approve' : 'Request changes' ) . ', ' . $score_str . '/10';
		$musts_val  = ( 'APPROVE' === $verdict && ! $lists['must'] ) ? 'yes' : 'no';
		$new_body   = self::update_pr_review_body( $body, $critic, $pr_verdict, $musts_val );
		[ $u_code, $uj, $u_raw ] = self::gh( 'PATCH', '/pulls/' . $n, [ 'body' => $new_body ] );
		if ( 200 !== $u_code ) {
			return [
				'error'       => 'review comment was posted (' . $comment_url . '), but updating the PR body failed (GitHub HTTP ' . $u_code . '): ' . mb_substr( (string) ( $uj['message'] ?? $u_raw ), 0, 200 ),
				'comment_url' => $comment_url,
				'partial'     => true,
			];
		}

		return [
			'number'          => $n,
			'critic'          => $critic,
			'verdict'         => $verdict,
			'score'           => $score,
			'all_musts_fixed' => $musts_val,
			'comment_url'     => $comment_url,
			'body_updated'    => true,
		];
	}

	// ── Task board (GitHub issues labeled neon-task) ─────────────────────────

	/** Neon letters present as neon:<A-F> labels on an issue. */
	public static function issue_neon_labels( array $issue ) {
		$found = [];
		foreach ( (array) ( $issue['labels'] ?? [] ) as $lbl ) {
			$name = is_array( $lbl ) ? (string) ( $lbl['name'] ?? '' ) : (string) $lbl;
			if ( 1 === preg_match( '/^neon:([A-F])$/i', trim( $name ), $m ) ) {
				$found[] = strtoupper( $m[1] );
			}
		}
		return array_values( array_unique( $found ) );
	}

	/** Whether an issue carries a given label (case-insensitive). */
	public static function issue_has_label( array $issue, $want ) {
		foreach ( (array) ( $issue['labels'] ?? [] ) as $lbl ) {
			$name = is_array( $lbl ) ? (string) ( $lbl['name'] ?? '' ) : (string) $lbl;
			if ( 0 === strcasecmp( trim( $name ), (string) $want ) ) { return true; }
		}
		return false;
	}

	/** Sanitize a task_report summary: strip HTML comments, control chars, and collapse newlines/tabs/spaces. */
	public static function sanitize_task_summary( $summary ) {
		$s = (string) preg_replace( '/<!--.*?-->/s', ' ', (string) $summary );
		$s = str_replace( [ '<!--', '-->' ], '', $s );
		$s = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $s );
		$s = (string) preg_replace( '/[\r\n\t]+/', ' ', $s );
		$s = (string) preg_replace( '/ {2,}/', ' ', $s );
		return trim( $s );
	}

	/** Extract a Neon letter A-F from a caller-supplied string ("B", "Neon B", "neon:B"), or ''. */
	private static function parse_neon_arg( $raw ) {
		$s = trim( (string) $raw );
		if ( 1 === preg_match( '/^(?:neon[:\s]+)?([A-F])$/i', $s, $m ) ) {
			return strtoupper( $m[1] );
		}
		return '';
	}

	private static function t_task_next( $a ) {
		if ( '' === self::$letter || ! in_array( self::$letter, self::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		$arg_neon = trim( (string) ( $a['neon'] ?? '' ) );
		if ( '' !== $arg_neon && self::parse_neon_arg( $arg_neon ) !== self::$letter ) {
			return [ 'error' => 'refused: neon argument does not match calling Neon ' . self::$letter . ' — identity is always derived from the token' ];
		}
		[ $code, $rows, $raw ] = self::gh( 'GET', '/issues?labels=neon-task&state=open&sort=created&direction=asc&per_page=100' );
		if ( 200 !== $code ) { return self::gh_err( $code, $rows, $raw ); }
		$candidates = [];
		foreach ( (array) $rows as $it ) {
			if ( ! is_array( $it ) || ! empty( $it['pull_request'] ) ) { continue; }
			if ( 'open' !== ( $it['state'] ?? 'open' ) ) { continue; }
			if ( ! self::issue_has_label( $it, 'neon-task' ) ) { continue; }
			$neons = self::issue_neon_labels( $it );
			if ( ! $neons || [ self::$letter ] === $neons ) {
				$candidates[] = $it;
			}
		}
		usort( $candidates, function ( $x, $y ) {
			$xa = in_array( self::$letter, self::issue_neon_labels( $x ), true ) ? 0 : 1;
			$ya = in_array( self::$letter, self::issue_neon_labels( $y ), true ) ? 0 : 1;
			if ( $xa !== $ya ) { return $xa <=> $ya; }
			$xt = strtotime( (string) ( $x['created_at'] ?? '' ) );
			$yt = strtotime( (string) ( $y['created_at'] ?? '' ) );
			if ( false !== $xt && false !== $yt && $xt !== $yt ) { return $xt <=> $yt; }
			$c = strcmp( (string) ( $x['created_at'] ?? '' ), (string) ( $y['created_at'] ?? '' ) );
			return 0 !== $c ? $c : ( (int) ( $x['number'] ?? 0 ) <=> (int) ( $y['number'] ?? 0 ) );
		} );
		if ( ! $candidates ) {
			return [ 'neon' => 'Neon ' . self::$letter, 'task' => null, 'message' => 'No open neon-task issues available for Neon ' . self::$letter ];
		}
		$hit = $candidates[0];
		$labels = [];
		foreach ( (array) ( $hit['labels'] ?? [] ) as $lbl ) {
			$ln = is_array( $lbl ) ? (string) ( $lbl['name'] ?? '' ) : (string) $lbl;
			if ( '' !== $ln ) { $labels[] = $ln; }
		}
		$body = (string) ( $hit['body'] ?? '' );
		if ( mb_strlen( $body ) > self::MAX_TASK_BODY ) {
			$body = mb_substr( $body, 0, self::MAX_TASK_BODY ) . "\n…[truncated]";
		}
		return [
			'neon' => 'Neon ' . self::$letter,
			'task' => [
				'number'     => (int) ( $hit['number'] ?? 0 ),
				'title'      => (string) ( $hit['title'] ?? '' ),
				'body'       => $body,
				'labels'     => $labels,
				'assigned'   => in_array( self::$letter, self::issue_neon_labels( $hit ), true ),
				'created_at' => (string) ( $hit['created_at'] ?? '' ),
				'url'        => (string) ( $hit['html_url'] ?? '' ),
			],
		];
	}

	private static function t_task_claim( $a ) {
		if ( '' === self::$letter || ! in_array( self::$letter, self::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		$n = (int) ( $a['issue'] ?? 0 );
		if ( $n <= 0 ) { return [ 'error' => 'issue must be a positive issue number' ]; }
		[ $code, $it, $raw ] = self::gh( 'GET', '/issues/' . $n, null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $it, $raw ); }
		if ( ! empty( $it['pull_request'] ) ) { return [ 'error' => 'refused: #' . $n . ' is a pull request, not a task issue' ]; }
		if ( 'open' !== ( $it['state'] ?? '' ) ) { return [ 'error' => 'refused: issue #' . $n . ' is not open (state: ' . (string) ( $it['state'] ?? 'unknown' ) . ')' ]; }
		if ( ! self::issue_has_label( $it, 'neon-task' ) ) { return [ 'error' => 'refused: issue #' . $n . ' is not labeled neon-task' ]; }
		$neons  = self::issue_neon_labels( $it );
		$others = array_values( array_diff( $neons, [ self::$letter ] ) );
		if ( $others ) {
			return [ 'error' => 'refused: issue #' . $n . ' is already claimed by Neon ' . implode( ', Neon ', $others ) ];
		}
		$label = 'neon:' . self::$letter;
		if ( in_array( self::$letter, $neons, true ) ) {
			return [
				'issue'           => $n,
				'claimed_by'      => 'Neon ' . self::$letter,
				'label'           => $label,
				'already_claimed' => true,
			];
		}
		$lpath = '/issues/' . $n . '/labels';
		[ $lc, $lj, $lraw ] = self::gh( 'POST', $lpath, [ 'labels' => [ $label ] ] );
		if ( 200 !== $lc && 201 !== $lc ) { return self::gh_err( $lc, $lj, $lraw, $lpath ); }
		$after_neons = self::issue_neon_labels( [ 'labels' => is_array( $lj ) ? $lj : [] ] );
		$race_others = array_values( array_diff( $after_neons, [ self::$letter ] ) );
		if ( $race_others ) {
			self::gh( 'DELETE', '/issues/' . $n . '/labels/' . rawurlencode( $label ) );
			return [ 'error' => 'refused: issue #' . $n . ' was concurrently claimed by Neon ' . implode( ', Neon ', $race_others ) ];
		}
		$cpath = '/issues/' . $n . '/comments';
		[ $cc, $cj, $craw ] = self::gh( 'POST', $cpath, [ 'body' => 'Claimed by Neon ' . self::$letter . '.' ] );
		if ( 201 !== $cc ) { return self::gh_err( $cc, $cj, $craw, $cpath ); }
		return [
			'issue'       => $n,
			'claimed_by'  => 'Neon ' . self::$letter,
			'label'       => $label,
			'comment_url' => (string) ( $cj['html_url'] ?? '' ),
		];
	}

	private static function t_task_report( $a ) {
		if ( '' === self::$letter || ! in_array( self::$letter, self::LETTERS, true ) ) {
			return [ 'error' => 'cannot identify calling Neon' ];
		}
		$n = (int) ( $a['issue'] ?? 0 );
		if ( $n <= 0 ) { return [ 'error' => 'issue must be a positive issue number' ]; }
		$status = strtolower( trim( (string) ( $a['status'] ?? '' ) ) );
		if ( ! in_array( $status, [ 'in_progress', 'blocked', 'done' ], true ) ) {
			return [ 'error' => 'status must be in_progress, blocked, or done' ];
		}
		$raw_summary = (string) ( $a['summary'] ?? '' );
		if ( '' !== ( $w = self::looks_secret( $raw_summary ) ) ) {
			return [ 'error' => 'refused: summary contains what looks like ' . $w ];
		}
		$summary = self::sanitize_task_summary( $raw_summary );
		if ( '' === $summary ) { return [ 'error' => 'summary must not be empty' ]; }
		if ( '' !== ( $w = self::looks_secret( $summary ) ) ) {
			return [ 'error' => 'refused: summary contains what looks like ' . $w ];
		}
		$pr = 0;
		if ( isset( $a['pr'] ) && '' !== (string) $a['pr'] ) {
			$pr = (int) $a['pr'];
			if ( $pr <= 0 ) { return [ 'error' => 'pr must be a positive PR number' ]; }
		}
		[ $code, $it, $raw ] = self::gh( 'GET', '/issues/' . $n, null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $it, $raw ); }
		if ( ! empty( $it['pull_request'] ) ) { return [ 'error' => 'refused: #' . $n . ' is a pull request, not a task issue' ]; }
		if ( 'open' !== ( $it['state'] ?? '' ) ) { return [ 'error' => 'refused: issue #' . $n . ' is not open (state: ' . (string) ( $it['state'] ?? 'unknown' ) . ')' ]; }
		if ( ! self::issue_has_label( $it, 'neon-task' ) ) { return [ 'error' => 'refused: issue #' . $n . ' is not labeled neon-task' ]; }
		$neons  = self::issue_neon_labels( $it );
		$others = array_values( array_diff( $neons, [ self::$letter ] ) );
		if ( $others ) {
			return [ 'error' => 'refused: issue #' . $n . ' is claimed by Neon ' . implode( ', Neon ', $others ) . ' — only the claiming Neon may report on it' ];
		}
		if ( ! in_array( self::$letter, $neons, true ) ) {
			return [ 'error' => 'refused: issue #' . $n . ' is not claimed by Neon ' . self::$letter . ' — call task_claim first' ];
		}
		$body = '**Neon ' . self::$letter . '** `' . $status . '`' . ( $pr > 0 ? ' (PR #' . $pr . ')' : '' ) . ': ' . mb_substr( $summary, 0, 2000 );
		$cpath = '/issues/' . $n . '/comments';
		[ $cc, $cj, $craw ] = self::gh( 'POST', $cpath, [ 'body' => $body ] );
		if ( 201 !== $cc ) { return self::gh_err( $cc, $cj, $craw, $cpath ); }
		$comment_url = (string) ( $cj['html_url'] ?? '' );
		$closed = false;
		if ( 'done' === $status ) {
			$ipath = '/issues/' . $n;
			[ $uc, $uj, $uraw ] = self::gh( 'PATCH', $ipath, [ 'state' => 'closed' ] );
			if ( 200 !== $uc ) {
				$err_msg = 'report comment was posted (' . $comment_url . '), but closing issue #' . $n . ' failed (GitHub HTTP ' . $uc . '): ' . mb_substr( (string) ( $uj['message'] ?? $uraw ), 0, 200 );
				if ( 403 === (int) $uc ) { $err_msg .= ' — GITHUB_MCP_TOKEN lacks Issues: write'; }
				return [
					'error'       => $err_msg,
					'comment_url' => $comment_url,
					'partial'     => true,
				];
			}
			$closed = true;
		}
		$out = [
			'issue'       => $n,
			'neon'        => 'Neon ' . self::$letter,
			'status'      => $status,
			'closed'      => $closed,
			'comment_url' => $comment_url,
		];
		if ( $pr > 0 ) { $out['pr'] = $pr; }
		return $out;
	}

	private static function t_task_context( $a ) {
		$n = (int) ( $a['issue'] ?? 0 );
		if ( $n <= 0 ) { return [ 'error' => 'issue must be a positive issue number' ]; }
		$climit     = max( 1, min( 50, (int) ( $a['comments_limit'] ?? 10 ) ) );
		$include_pr = ! array_key_exists( 'include_pr', $a ) || (bool) $a['include_pr'];
		$prefix     = trim( (string) ( $a['path_prefix'] ?? '' ) );

		$issue = self::t_gh_issue_get( [ 'number' => $n ] );
		if ( isset( $issue['error'] ) ) { return $issue; }

		$comments_res = self::t_gh_issue_comments( [ 'number' => $n, 'limit' => $climit ] );
		$comments     = isset( $comments_res['comments'] ) && is_array( $comments_res['comments'] ) ? $comments_res['comments'] : [];
		$c_trunc      = ! empty( $comments_res['truncated'] );

		$pr_match = null;
		if ( $include_pr ) {
			[ $pc, $pj ] = self::gh( 'GET', '/pulls?state=open&per_page=50' );
			if ( 200 === $pc && is_array( $pj ) ) {
				$re = '/#' . $n . '(?!\d)/';
				foreach ( $pj as $p ) {
					if ( ! is_array( $p ) ) { continue; }
					$hay = (string) ( $p['title'] ?? '' ) . ' ' . (string) ( $p['body'] ?? '' ) . ' ' . (string) ( $p['head']['ref'] ?? '' );
					$branch_re = '/(?<!\d)' . $n . '(?!\d)/';
					if ( 1 === preg_match( $re, $hay ) || 1 === preg_match( $branch_re, (string) ( $p['head']['ref'] ?? '' ) ) ) {
						$pr_match = [
							'number'   => (int) ( $p['number'] ?? 0 ),
							'title'    => (string) ( $p['title'] ?? '' ),
							'draft'    => ! empty( $p['draft'] ),
							'head'     => (string) ( $p['head']['ref'] ?? '' ),
							'head_sha' => (string) ( $p['head']['sha'] ?? '' ),
							'url'      => (string) ( $p['html_url'] ?? '' ),
						];
						break;
					}
				}
			}
		}

		$files   = [];
		$f_trunc = false;
		if ( '' !== $prefix ) {
			$tr = self::t_gh_tree( [ 'prefix' => $prefix ] );
			if ( isset( $tr['files'] ) && is_array( $tr['files'] ) ) {
				$files   = array_slice( $tr['files'], 0, 100 );
				$f_trunc = count( $tr['files'] ) > 100 || ! empty( $tr['truncated'] );
			}
		}

		return [
			'issue'              => $issue,
			'comments'           => $comments,
			'comments_truncated' => $c_trunc,
			'pr'                 => $pr_match,
			'files'              => $files,
			'files_truncated'    => $f_trunc,
		];
	}

	private static function t_task_checkpoint( $a ) {
		$n = (int) ( $a['issue'] ?? 0 );
		if ( $n <= 0 ) { return [ 'error' => 'issue must be a positive issue number' ]; }
		$summary   = self::sanitize_task_summary( (string) ( $a['summary'] ?? '' ) );
		$next_step = self::sanitize_task_summary( (string) ( $a['next_step'] ?? '' ) );
		if ( '' === $summary )   { return [ 'error' => 'summary must be non-empty' ]; }
		if ( '' === $next_step ) { return [ 'error' => 'next_step must be non-empty' ]; }
		$status = trim( (string) ( $a['status'] ?? 'in_progress' ) );
		if ( ! in_array( $status, [ 'in_progress', 'blocked', 'ready_for_review' ], true ) ) {
			return [ 'error' => 'status must be in_progress, blocked, or ready_for_review' ];
		}
		$branch = self::sanitize_task_summary( (string) ( $a['branch'] ?? '' ) );
		if ( '' !== $branch && ! self::valid_branch( $branch ) ) { return [ 'error' => 'branch must be a plain branch name' ]; }
		$pr     = isset( $a['pr'] ) ? (int) $a['pr'] : 0;

		foreach ( [ 'summary' => $summary, 'next_step' => $next_step, 'branch' => $branch ] as $fld => $val ) {
			if ( '' !== $val && '' !== ( $w = self::looks_secret( $val ) ) ) {
				return [ 'error' => 'refused: ' . $fld . ' contains what looks like ' . $w ];
			}
		}

		$lines = [
			'<!-- neon-checkpoint -->',
			'**Checkpoint (Neon ' . self::$letter . ', ' . $status . ')**',
			'- **Summary:** ' . mb_substr( $summary, 0, 2000 ),
			'- **Next step:** ' . mb_substr( $next_step, 0, 1000 ),
		];
		if ( '' !== $branch ) { $lines[] = '- **Branch:** ' . $branch; }
		if ( $pr > 0 )        { $lines[] = '- **PR:** #' . $pr; }
		$body = implode( "\n", $lines );

		[ $code, $j, $raw, $hdr ] = self::gh( 'POST', '/issues/' . $n . '/comments', [ 'body' => $body ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $j, $raw, '/issues/' . $n . '/comments', $hdr ); }

		self::reset_turn_calls( self::$letter );
		return [
			'issue'            => $n,
			'comment_id'       => (int) ( $j['id'] ?? 0 ),
			'status'           => $status,
			'continue_message' => 'Continue needed — checkpoint saved.',
		];
	}

	private static function t_gh_ci( $a ) {
		$ref = self::ref( $a, 'ref' );
		[ $code, $c, $raw ] = self::gh( 'GET', '/commits/' . self::enc_ref( $ref ), null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $c, $raw ); }
		$sha = (string) $c['sha'];
		$checks = self::checks_for( $sha, true );
		[ $green, $why ] = self::checks_green( $checks );
		[ $code, $r ] = self::gh( 'GET', '/actions/runs?per_page=10&head_sha=' . rawurlencode( $sha ), null, 'application/vnd.github+json', true );
		$runs = 200 === $code ? array_map( function ( $x ) { return [ 'run_id' => $x['id'] ?? 0, 'workflow' => $x['name'] ?? '', 'event' => $x['event'] ?? '', 'status' => $x['status'] ?? '', 'conclusion' => $x['conclusion'] ?? null ]; }, (array) ( $r['workflow_runs'] ?? [] ) ) : [];
		$out = [ 'sha' => $sha, 'checks_green' => $green, 'checks' => $checks, 'runs' => $runs ];
		if ( '' !== $why ) { $out['checks_note'] = $why; }
		return $out;
	}

	/** Extract only the failing step from a GitHub Actions job log; falls back to full log when no error marker is found. */
	public static function extract_failing_step( $raw, &$matched = false ) {
		$matched = false;
		$lines = preg_split( '/\r?\n/', (string) $raw );
		if ( ! is_array( $lines ) || ! $lines ) { return (string) $raw; }
		$err_idx = -1;
		for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
			if ( false !== strpos( $lines[ $i ], '##[error]' ) || preg_match( '/Process completed with exit code [1-9]/', $lines[ $i ] ) ) {
				$err_idx = $i;
				break;
			}
		}
		if ( $err_idx < 0 ) {
			for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
				if ( preg_match( '/(?:^|\s)(?:FAIL |::error::|Fatal error:)/', $lines[ $i ] ) ) {
					$err_idx = $i;
					break;
				}
			}
		}
		if ( $err_idx < 0 ) { return (string) $raw; }
		$matched = true;
		$start = -1;
		for ( $i = $err_idx; $i >= 0; $i-- ) {
			if ( false !== strpos( $lines[ $i ], '##[group]' ) ) { $start = $i; break; }
		}
		if ( $start < 0 ) { $start = max( 0, $err_idx - 500 ); }
		$end = min( count( $lines ) - 1, $err_idx + 40 );
		for ( $i = $err_idx + 1; $i <= $end; $i++ ) {
			if ( false !== strpos( $lines[ $i ], '##[group]' ) || false !== strpos( $lines[ $i ], 'Post job cleanup' ) ) {
				$end = $i - 1;
				break;
			}
		}
		return implode( "\n", array_slice( $lines, $start, max( 1, $end - $start + 1 ) ) );
	}

	private static function t_gh_ci_log( $a ) {
		[ $code, , $raw, $hdr ] = array_pad( self::gh( 'GET', '/actions/jobs/' . (int) $a['job_id'] . '/logs', null, 'application/vnd.github+json' ), 4, [] );
		if ( in_array( $code, [ 301, 302, 303, 307, 308 ], true ) ) {
			$loc = $hdr['location'] ?? '';
			$loc = is_array( $loc ) ? (string) end( $loc ) : (string) $loc;
			if ( ! self::log_url_ok( $loc ) ) { return [ 'error' => 'refused: GitHub redirected the log to an unexpected location' ]; }
			// The pre-signed log URL is fetched WITHOUT the GitHub token (it would leak, and blob storage rejects it).
			[ $code, $raw ] = self::http( 'GET', $loc, [ 'timeout' => 25, 'redirection' => 0, 'headers' => [ 'User-Agent' => 'artasite-mcp' ] ] );
			if ( 200 !== (int) $code ) { return [ 'error' => 'HTTP ' . (int) $code . ' downloading the log' ]; }
		} elseif ( 200 !== $code ) { return [ 'error' => 'GitHub HTTP ' . $code . ' reading the log' ]; }
		$full    = ! empty( $a['full'] );
		$matched = false;
		$src     = $full ? (string) $raw : self::extract_failing_step( (string) $raw, $matched );
		$tail    = max( 500, min( 22000, (int) ( $a['tail'] ?? self::DEFAULT_LOG_TAIL ) ) );
		$truncated = mb_strlen( $src ) > $tail;
		$out = [
			'job_id' => (int) $a['job_id'],
			'bytes'  => strlen( (string) $raw ),
			'scope'  => ( $full || ! $matched ) ? 'full' : 'failing_step',
			'tail'   => $truncated ? mb_substr( $src, -$tail ) : $src,
		];
		if ( $truncated ) { $out['note'] = 'truncated, ask for more with tail or full:true'; }
		return $out;
	}

	private static function t_gh_rerun( $a ) {
		[ $code, $j, $raw ] = self::gh( 'POST', '/actions/runs/' . (int) $a['run_id'] . '/rerun-failed-jobs', (object) [] );
		if ( $code < 200 || $code >= 300 ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'rerun' => (int) $a['run_id'] ];
	}

	private static function t_gh_update_branch( $a ) {
		[ $code, $j, $raw ] = self::gh( 'PUT', '/pulls/' . (int) $a['number'] . '/update-branch', (object) [] );
		if ( 202 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'queued' => true, 'note' => 'GitHub is merging main into the branch; CI runs again on the new head.' ];
	}

	/** A squash body git would read trailers from (the #167 lesson): any "Key: value" line. '' = clean. */
	public static function bad_body( $body ) {
		foreach ( preg_split( '/\R/', (string) $body ) as $line ) {
			if ( preg_match( '/^\s*https?:\/\//i', $line ) ) { continue; }
			if ( preg_match( '/^\s*[A-Za-z][A-Za-z0-9-]*:\s*\S/', $line ) ) { return 'the body has a Key: value line git would read as a trailer: "' . mb_substr( trim( $line ), 0, 60 ) . '"'; }
		}
		return self::bad_message( 'x' . "\n\n" . $body );
	}

	private static function t_gh_merge_pr( $a ) {
		$n    = (int) $a['number'];
		$want = strtolower( trim( (string) $a['expected_head_sha'] ) );
		$body = isset( $a['body'] ) && '' !== trim( (string) $a['body'] ) ? trim( (string) $a['body'] ) : 'Reviewed and approved under PROTOCOL.md; the actor and critic record is in the pull request.';
		if ( '' !== ( $why = self::bad_body( $body ) ) ) { return [ 'error' => 'refused: ' . $why ]; }
		if ( '' !== ( $w = self::looks_secret( $body ) ) ) { return [ 'error' => 'refused: the merge body contains what looks like ' . $w ]; }
		[ $code, $p, $raw ] = self::gh( 'GET', '/pulls/' . $n, null, 'application/vnd.github+json', true );
		if ( 200 !== $code ) { return self::gh_err( $code, $p, $raw ); }
		if ( 'open' !== ( $p['state'] ?? '' ) ) { return [ 'error' => 'PR #' . $n . ' is not open' ]; }
		if ( ! empty( $p['draft'] ) ) { return [ 'error' => 'PR #' . $n . ' is a draft — mark it ready (gh_update_pr ready:true) once CI is green' ]; }
		if ( 'main' !== ( $p['base']['ref'] ?? '' ) ) { return [ 'error' => 'PR #' . $n . ' does not target main' ]; }
		$head = strtolower( (string) $p['head']['sha'] );
		if ( strlen( $want ) < 7 || 0 !== strpos( $head, $want ) ) { return [ 'error' => 'refused: head is ' . $head . ', not the reviewed ' . $want ]; }
		[ $green, $why ] = self::checks_green( self::checks_for( $head, true ) );
		if ( ! $green ) { return [ 'error' => 'refused: ' . $why ]; }
		$ptitle = trim( (string) $p['title'] );
		if ( '' !== ( $why = self::bad_message( $ptitle ) ) ) { return [ 'error' => 'refused: the PR title: ' . $why ]; }
		if ( '' !== ( $w = self::looks_secret( $ptitle ) ) ) { return [ 'error' => 'refused: the PR title contains what looks like ' . $w ]; }
		$title = preg_match( '/\(#' . $n . '\)$/', $ptitle ) ? $ptitle : $ptitle . ' (#' . $n . ')';
		[ $code, $m, $raw ] = self::gh( 'PUT', '/pulls/' . $n . '/merge', [ 'merge_method' => 'squash', 'sha' => $head, 'commit_title' => $title, 'commit_message' => $body ] );
		if ( 200 !== $code ) { return self::gh_err( $code, $m, $raw ); }
		$sha = (string) ( $m['sha'] ?? '' );
		$trailers = '';
		[ $code, $c ] = self::gh( 'GET', '/git/commits/' . $sha );
		$verified = 200 === $code && is_array( $c ) && isset( $c['message'] );
		if ( $verified ) { $trailers = self::bad_body( preg_replace( '/^[^\n]*\n?/', '', (string) $c['message'] ) ); }
		else { $trailers = 'could not re-read the merge commit (GitHub HTTP ' . $code . ') — check it by hand with gh_compare / git log'; }
		return [
			'merged' => true, 'sha' => $sha, 'subject' => $title, 'trailers_clean' => $verified && '' === $trailers, 'trailers_verified' => $verified, 'trailer_note' => $trailers,
			'next' => 'The push to main deploys. Wait for the main workflow (gh_ci ref=main), then site_version until deployed is true. A green check is not a deploy.',
		];
	}

	// ── Relay (AQ\CastRelay, service principal "ArtaCast Relay Power") ───────────

	/**
	 * Pure guard: may the relay be powered down at $now? $episodes = [ [ start, end, id ], … ],
	 * $live = the DB says starting/live, $streams = /healthz count (-1 silent), $power = VM state.
	 * → [ ok, reason ].
	 */
	public static function guard( $now, array $episodes, $live, $streams, $power, $margin_s = 0, $healthz_ok = true ) {
		if ( ! $healthz_ok ) { $streams = -1; } // a failed /healthz is "silent", never "0 streams"
		if ( $live ) { return [ false, 'an episode is live (or starting) in the database' ]; }
		if ( $streams > 0 ) { return [ false, 'the relay reports ' . $streams . ' active stream(s)' ]; }
		if ( $streams < 0 && ! in_array( $power, [ 'deallocated', 'deallocating', 'stopped' ], true ) ) { return [ false, 'the relay did not answer /healthz while the VM is ' . $power . ' — it might be live' ]; }
		foreach ( $episodes as $e ) {
			$from = (int) $e[0] - self::LEAD_S - (int) $margin_s;
			$to   = (int) $e[1] + self::TAIL_S;
			if ( $now >= $from && $now < $to ) {
				return [ false, 'inside the window of episode ' . (int) ( $e[2] ?? 0 ) . ' (T-35 at ' . gmdate( 'Y-m-d H:i', (int) $e[0] - self::LEAD_S ) . ' UTC, ends ' . gmdate( 'H:i', $to ) . ' UTC)' ];
			}
		}
		return [ true, 'no live episode and no episode window now' . ( $margin_s ? ' or in the next ' . round( $margin_s / 60 ) . ' min' : '' ) ];
	}

	private static function relay_facts() {
		$now = self::now();
		[ $power, $perr ] = CastRelay::power();
		[ $hok, $streams, $hdetail ] = CastRelay::healthz();
		return [ 'now' => $now, 'power' => $power, 'azure_error' => $perr, 'healthz_ok' => $hok, 'streams' => $streams, 'healthz' => $hdetail, 'live' => CastRelay::db_live( $now ), 'episodes' => CastRelay::episodes( $now ) ];
	}

	private static function t_relay_status( $a ) {
		if ( ! class_exists( '\\AQ\\CastRelay' ) || ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		$f = self::relay_facts();
		$s = CastRelay::state();
		$ep = array_map( function ( $e ) { return [ 'id' => $e[2], 'start_utc' => gmdate( 'Y-m-d H:i', $e[0] ), 'end_utc' => gmdate( 'Y-m-d H:i', $e[1] ), 'relay_on_utc' => gmdate( 'Y-m-d H:i', $e[0] - self::LEAD_S ) ]; }, $f['episodes'] );
		$log = array_slice( (array) ( $s['log'] ?? [] ), -8 );
		[ $ok, $why ] = self::guard( $f['now'], $f['episodes'], $f['live'], $f['streams'], $f['power'], 0, (bool) $f['healthz_ok'] );
		return [ 'power' => $f['power'], 'azure_error' => $f['azure_error'], 'healthz' => $f['healthz'], 'streams' => $f['streams'], 'live' => $f['live'], 'episodes_48h' => $ep,
			'may_power_down_now' => $ok, 'guard' => $why, 'last_decision' => $s['decision'] ?? ( $s['last'] ?? '' ),
			'log' => array_map( function ( $l ) { return gmdate( 'Y-m-d H:i', (int) ( $l[0] ?? 0 ) ) . ' UTC ' . ( $l[1] ?? '' ); }, $log ),
			'enhancer' => 'stays OFF in production (CAST_AUDIO_ENHANCER_ENABLED is set on the VM, not here)' ];
	}

	private static function t_relay_guard( $a ) {
		if ( ! class_exists( '\\AQ\\CastRelay' ) || ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		$f = self::relay_facts();
		[ $ok, $why ] = self::guard( $f['now'], $f['episodes'], $f['live'], $f['streams'], $f['power'], 60 * max( 0, (int) ( $a['margin_min'] ?? 0 ) ), (bool) $f['healthz_ok'] );
		return [ 'ok' => $ok, 'reason' => $why, 'power' => $f['power'], 'streams' => $f['streams'], 'live' => $f['live'] ];
	}

	private static function t_relay_start( $a ) {
		if ( ! class_exists( '\\AQ\\CastRelay' ) || ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		return [ 'did' => CastRelay::start_now(), 'note' => 'Kept up for 2 hours, then the schedule deallocates it; relay_stop earlier when done.' ];
	}

	private static function t_relay_checks( $a ) {
		if ( ! class_exists( '\\AQ\\CastRelay' ) || ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		[ $ok, $err ] = CastRelay::test_now();
		$t = CastRelay::state()['test'] ?? [];
		return $ok || '' === $err ? [ 'pass' => (bool) $ok, 'test' => $t ] : [ 'error' => $err ];
	}

	private static function t_relay_stop( $a ) {
		if ( ! class_exists( '\\AQ\\CastRelay' ) || ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		$f = self::relay_facts();
		[ $ok, $why ] = self::guard( $f['now'], $f['episodes'], $f['live'], $f['streams'], $f['power'], 0, (bool) $f['healthz_ok'] );
		if ( ! $ok ) { return [ 'error' => 'refused: ' . $why ]; }
		[ $done, $err ] = CastRelay::stop_now(); // re-checks power, live and /healthz under the scheduler lock
		return $done ? [ 'deallocating' => true ] : [ 'error' => $err ];
	}

	// ── Relay ops (AQ\CastRelayOps, service principal "ArtaCast Relay Ops", Azure Run Command) ──

	/** Null when relay ops can run, else the error result. Checked before any Azure or GitHub call. */
	private static function ops_ready() {
		if ( ! class_exists( '\\AQ\\CastRelayOps' ) ) { return [ 'error' => 'relay ops are not installed here (AQ\\CastRelayOps missing)' ]; }
		if ( ! CastRelayOps::configured() ) { return CastRelayOps::not_configured_error(); }
		return null;
	}

	/** relay_guard for disruptive ops (restart, deploy, rollback): '' = allowed, else the refusal. */
	private static function ops_guard() {
		if ( ! class_exists( '\\AQ\\CastRelay' ) || ! CastRelay::managed() ) { return 'refused: relay_guard cannot run here (CAST_RELAY_AZ_* unset), so no restart, deploy or rollback'; }
		$f = self::relay_facts();
		[ $ok, $why ] = self::guard( $f['now'], $f['episodes'], $f['live'], $f['streams'], $f['power'], 0, (bool) $f['healthz_ok'] );
		return $ok ? '' : 'refused by relay_guard: ' . $why;
	}

	private static function t_relay_logs( $a ) {
		if ( null !== ( $e = self::ops_ready() ) ) { return $e; }
		$service = strtolower( trim( (string) ( $a['service'] ?? '' ) ) );
		$service = '' === $service ? 'relay' : $service;
		if ( ! in_array( $service, CastRelayOps::SERVICES, true ) ) { return [ 'error' => 'unknown service (use ' . implode( ' or ', CastRelayOps::SERVICES ) . ')' ]; }
		$lines = array_key_exists( 'lines', $a ) ? (int) $a['lines'] : 200;
		$lines = max( 1, min( 500, $lines ) );
		return CastRelayOps::start_job( 'logs-' . $service, CastRelayOps::logs_script( $service, $lines ), 120 );
	}

	private static function t_relay_exec( $a ) {
		if ( null !== ( $e = self::ops_ready() ) ) { return $e; }
		$action = strtolower( trim( (string) $a['action'] ) );
		if ( ! in_array( $action, CastRelayOps::ACTIONS, true ) ) { return [ 'error' => 'unknown action (use ' . implode( ', ', CastRelayOps::ACTIONS ) . ')' ]; }
		if ( 'restart_relay' === $action && '' !== ( $why = self::ops_guard() ) ) { return [ 'error' => $why ]; }
		return CastRelayOps::start_job( $action, CastRelayOps::exec_script( $action ), 'restart_relay' === $action ? 300 : 120 );
	}

	private static function t_relay_deploy( $a ) {
		if ( null !== ( $e = self::ops_ready() ) ) { return $e; }
		$ref = self::ref( $a, 'ref' );
		if ( '' !== ( $why = self::ops_guard() ) ) { return [ 'error' => $why ]; }
		[ $code, $c, $raw ] = self::gh( 'GET', '/commits/' . self::enc_ref( $ref ) );
		if ( 200 !== $code || ! is_array( $c ) ) { return self::gh_err( $code, $c, $raw ); }
		$sha = strtolower( (string) ( $c['sha'] ?? '' ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{40}$/', $sha ) ) { return [ 'error' => 'refused: GitHub did not resolve ' . $ref . ' to a 40-char commit SHA' ]; }
		if ( 1 === preg_match( '/^[0-9a-f]{7,40}$/i', $ref ) && 0 !== strpos( $sha, strtolower( $ref ) ) ) { return [ 'error' => 'refused: GitHub resolved ' . $ref . ' to a different commit (' . $sha . ')' ]; }
		$out = CastRelayOps::start_job( 'deploy', CastRelayOps::deploy_script( $sha ), 600, $sha );
		if ( is_array( $out ) && ! isset( $out['error'] ) ) { $out['ref'] = $ref; $out['sha'] = $sha; }
		return $out;
	}

	private static function t_relay_rollback( $a ) {
		if ( null !== ( $e = self::ops_ready() ) ) { return $e; }
		if ( '' !== ( $why = self::ops_guard() ) ) { return [ 'error' => $why ]; }
		return CastRelayOps::start_job( 'rollback', CastRelayOps::rollback_script(), 600, 'rollback' );
	}

	private static function t_relay_job( $a ) {
		if ( null !== ( $e = self::ops_ready() ) ) { return $e; }
		$job = trim( (string) $a['job'] );
		if ( ! CastRelayOps::valid_job_id( $job ) ) { return [ 'error' => 'invalid job id (expected aq-ops-...)' ]; }
		return CastRelayOps::get_job( $job );
	}

	// ── Titan mail (IMAP) ────────────────────────────────────────────────────

	private static function imap( $box ) {
		if ( ! function_exists( 'imap_open' ) ) { return [ null, 'this PHP has no imap extension, so the Titan mailboxes cannot be read here' ]; }
		$pw = (string) Secrets::get( 'MAIL_TITAN_PASSWORD' );
		if ( '' === $pw ) { return [ null, 'MAIL_TITAN_PASSWORD is not set' ]; }
		$user = self::titan_mailbox( $box );
		$h = @imap_open( '{imap.titan.email:993/imap/ssl}INBOX', $user, $pw, OP_READONLY, 1 );
		if ( ! $h ) {
			$e = imap_last_error();
			imap_errors();
			if ( function_exists( 'imap_alerts' ) ) { imap_alerts(); }
			return [ null, 'IMAP login failed' . ( $e ? ': ' . mb_substr( $e, 0, 120 ) : '' ) ];
		}
		return [ $h, '' ];
	}

	private static function decode_header( $s ) {
		$s = (string) $s;
		return function_exists( 'iconv_mime_decode' ) ? (string) @iconv_mime_decode( $s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8' ) : $s;
	}

	private static function recent( $h, $limit, $since_min ) {
		$since_min = max( 0, (int) $since_min );
		$n = imap_num_msg( $h );
		$out = [];
		for ( $i = $n; $i >= 1 && count( $out ) < $limit; $i-- ) {
			$o = imap_headerinfo( $h, $i );
			if ( ! $o ) { continue; }
			$t = strtotime( (string) ( $o->date ?? '' ) ) ?: 0;
			if ( $since_min && $t && $t < self::now() - 60 * $since_min ) { break; }
			$out[] = [ 'uid' => imap_uid( $h, $i ), 'n' => $i, 'date' => gmdate( 'Y-m-d H:i', $t ) . ' UTC', 'from' => self::decode_header( $o->fromaddress ?? '' ), 'subject' => self::decode_header( $o->subject ?? '' ) ];
		}
		return $out;
	}

	private static function body_text( $h, $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) { return ''; }
		$st = imap_fetchstructure( $h, $uid, FT_UID );
		if ( ! $st ) { return ''; }
		$found = self::walk_parts( $h, $uid, $st, '' );
		$raw = null !== $found['plain'] ? $found['plain'] : ( null !== $found['html'] ? $found['html'] : '' );
		return trim( preg_replace( '/[ \t]+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $raw ) ) ) );
	}

	/** Depth-first search of a MIME tree (multipart/mixed > multipart/alternative > …) for text/plain, else text/html. */
	private static function walk_parts( $h, $uid, $part, $section, $depth = 0 ) {
		$out = [ 'plain' => null, 'html' => null ];
		if ( $depth > 8 || ! $part ) { return $out; }
		$type = (int) ( $part->type ?? 0 );
		if ( ! empty( $part->parts ) && 1 === $type ) {
			foreach ( $part->parts as $k => $sub ) {
				$sec = '' === $section ? (string) ( $k + 1 ) : $section . '.' . ( $k + 1 );
				$r = self::walk_parts( $h, $uid, $sub, $sec, $depth + 1 );
				if ( null === $out['plain'] && null !== $r['plain'] ) { $out['plain'] = $r['plain']; }
				if ( null === $out['html'] && null !== $r['html'] ) { $out['html'] = $r['html']; }
				if ( null !== $out['plain'] ) { break; }
			}
			return $out;
		}
		if ( 1 === (int) ( $part->ifdisposition ?? 0 ) && 'ATTACHMENT' === strtoupper( (string) ( $part->disposition ?? '' ) ) ) { return $out; }
		$sub = strtoupper( (string) ( $part->subtype ?? '' ) );
		if ( 0 !== $type || ! in_array( $sub, [ 'PLAIN', 'HTML' ], true ) ) { return $out; }
		$raw = '' === $section ? imap_body( $h, $uid, FT_UID | FT_PEEK ) : imap_fetchbody( $h, $uid, $section, FT_UID | FT_PEEK );
		$enc = (int) ( $part->encoding ?? 0 );
		$raw = 3 === $enc ? base64_decode( $raw ) : ( 4 === $enc ? quoted_printable_decode( $raw ) : $raw );
		$charset = '';
		foreach ( (array) ( $part->parameters ?? [] ) as $pp ) { if ( 'CHARSET' === strtoupper( (string) ( $pp->attribute ?? '' ) ) ) { $charset = strtoupper( (string) ( $pp->value ?? '' ) ); } }
		if ( '' !== $charset && ! in_array( $charset, [ 'UTF-8', 'US-ASCII', 'ASCII' ], true ) && function_exists( 'mb_convert_encoding' ) ) { $raw = @mb_convert_encoding( (string) $raw, 'UTF-8', $charset ); }
		$out[ 'PLAIN' === $sub ? 'plain' : 'html' ] = (string) $raw;
		return $out;
	}

	/** Close an IMAP handle after flushing queued errors/alerts, so PHP raises no shutdown notices. */
	private static function imap_done( $h ) {
		if ( $h ) {
			if ( function_exists( 'imap_errors' ) ) { imap_errors(); }
			if ( function_exists( 'imap_alerts' ) ) { imap_alerts(); }
			imap_close( $h );
		}
	}

	private static function t_mail_list( $a ) {
		[ $h, $err ] = self::imap( $a['mailbox'] ?? 'A' );
		if ( ! $h ) { return [ 'error' => $err ]; }
		try {
			$out = self::recent( $h, max( 1, min( 50, (int) ( $a['limit'] ?? 10 ) ) ), max( 0, (int) ( $a['since_min'] ?? 0 ) ) );
		} finally { self::imap_done( $h ); }
		return [ 'messages' => $out ];
	}

	private static function t_mail_read( $a ) {
		[ $h, $err ] = self::imap( $a['mailbox'] ?? 'A' );
		if ( ! $h ) { return [ 'error' => $err ]; }
		try { $text = self::body_text( $h, (int) $a['uid'] ); } finally { self::imap_done( $h ); }
		return [ 'uid' => (int) $a['uid'], 'text' => mb_substr( $text, 0, 20000 ) ];
	}

	/** Codes in a message text: Google's G-123456, and 6–8 digit codes next to "code"/"verification". */
	public static function codes_in( $text ) {
		$out = [];
		if ( preg_match_all( '/\bG-(\d{6})\b/', (string) $text, $m ) ) { $out = array_merge( $out, $m[1] ); }
		if ( preg_match_all( '/(?:code|kod|verification|verify|one-time|OTP)[^0-9]{0,40}(\d{6,8})\b/i', (string) $text, $m ) ) { $out = array_merge( $out, $m[1] ); }
		if ( preg_match_all( '/\b(\d{6,8})\b[^0-9]{0,40}(?:is your|verification|code)/i', (string) $text, $m ) ) { $out = array_merge( $out, $m[1] ); }
		return array_values( array_unique( $out ) );
	}

	private static function t_mail_codes( $a ) {
		[ $h, $err ] = self::imap( $a['mailbox'] ?? 'A' );
		if ( ! $h ) { return [ 'error' => $err ]; }
		$out = [];
		try {
			foreach ( self::recent( $h, 20, max( 1, (int) ( $a['since_min'] ?? 30 ) ) ) as $msg ) {
				$codes = self::codes_in( $msg['subject'] . "\n" . self::body_text( $h, (int) $msg['uid'] ) );
				if ( $codes ) { $out[] = $msg + [ 'codes' => $codes ]; }
			}
		} finally { self::imap_done( $h ); }
		return [ 'found' => $out ];
	}
}
