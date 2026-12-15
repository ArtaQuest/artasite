<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ArtaSite MCP server — a Model Context Protocol endpoint for the five Neons (docs/MCP.md).
 *
 *   POST /wp-json/aq/v1/mcp            Authorization: Bearer <token>   (or X-AQ-MCP: <token>)
 *   POST /wp-json/aq/v1/mcp/<token>    the token in the path, for clients that only take a URL
 *                                      (Gemini's "Connect to an MCP server" asks for a URL and,
 *                                      optionally, OAuth client credentials — no header field)
 *
 * Transport: MCP Streamable HTTP, stateless, JSON responses only (no SSE): initialize, ping,
 * tools/list, tools/call and notifications. GET answers 405, as the spec allows a server without
 * a server-to-client stream to do.
 *
 * Auth: one token per Neon (A–E). Only SHA-256 hashes are stored, in the vault secret
 * MCP_NEON_TOKEN_HASHES ("A:<hex>,B:<hex>,…"). The plaintext tokens never reach this server's
 * storage; they are minted on the manager's machine (tools/mcp-tokens.sh). Unset = closed.
 *
 * Every call is audited through Watchdog::note (Neon letter, tool, ok/error — never arguments,
 * never a secret). Rate limits: 600 calls/hour per caller IP, 20 failed logins/hour per IP.
 *
 * The tools act with the server's own credentials: GITHUB_MCP_TOKEN for ArtaQuest/artasite,
 * the CAST_RELAY_AZ_* service principal for the relay VM, MAIL_TITAN_PASSWORD for the Titan
 * mailboxes. Hard rules are enforced in code, not left to the caller: no commits to main, no
 * merge without green checks and the head SHA the caller reviewed, no trailer lines in a squash
 * body, no relay power-off during a live episode or inside an episode window (T-35 … end+30).
 */
final class Mcp {

	const PROTOCOLS = [ '2025-06-18', '2025-03-26', '2024-11-05' ];
	const REPO      = 'ArtaQuest/artasite';
	const GH        = 'https://api.github.com';
	const LETTERS   = [ 'A', 'B', 'C', 'D', 'E' ];
	const EMAILS    = [
		'A' => 'arash@artaquest.org',
		'B' => 'support@artaquest.org',
		'C' => 'arash.ashra@gmail.com',
		'D' => 'arash.asn94@gmail.com',
		'E' => 'artafather@gmail.com',
	];
	const MAX_TEXT  = 120000; // characters of tool output handed back in one call
	const LEAD_S    = 2100;   // the relay starts 35 min before an episode
	const TAIL_S    = 1800;   // and stays up 30 min after it

	/** Test seams: callable( $method, $url, $args ) → [ code, body ]; fixed clock. */
	public static $http = null;
	public static $now  = null;

	private static $letter = '';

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
		if ( '' === $token ) { $token = self::header_token(); }
		$body = is_object( $req ) && method_exists( $req, 'get_body' ) ? (string) $req->get_body() : '';
		return self::serve( $token, $body );
	}

	/** Everything after the route: auth, rate limit, JSON-RPC. Pure enough to drive from tests. */
	public static function serve( $token, $body ) {
		try {
			return self::serve_inner( $token, $body );
		} finally {
			self::$letter = ''; // never leak the caller's identity into the next in-process call
		}
	}

	private static function serve_inner( $token, $body ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
		$https = function_exists( 'is_ssl' ) && is_ssl();
		if ( ! $https && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return self::reply( self::rpc_error( null, -32001, 'HTTPS is required.' ), 403 );
		}
		$letter = self::letter_for( $token );
		if ( '' === $letter ) {
			if ( Rest::throttle( 'mcp_auth', 20, 3600 ) ) { return self::reply( self::rpc_error( null, -32029, 'Too many failed logins.' ), 429 ); }
			self::audit( '-', 'auth', '' === $token ? 'no-token' : 'bad-token', $ip );
			return self::reply( self::rpc_error( null, -32001, '' === $token ? 'Missing access token.' : 'Invalid access token.' ), 401, [ 'WWW-Authenticate' => 'Bearer realm="artasite-mcp"' ] );
		}
		if ( Rest::throttle( 'mcp_calls', 600, 3600 ) ) {
			self::audit( $letter, 'rate', 'limited', $ip );
			return self::reply( self::rpc_error( null, -32029, 'Rate limited (600 calls/hour).' ), 429 );
		}
		self::$letter = $letter;
		$msg = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) { return self::reply( self::rpc_error( null, -32700, 'Parse error' ), 400 ); }
		if ( ! is_array( $msg ) ) { return self::reply( self::rpc_error( null, -32600, 'Invalid Request' ), 400 ); }
		$batch = array_keys( $msg ) === range( 0, count( $msg ) - 1 ) && count( $msg ) > 0;
		$out   = [];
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
		$out = [];
		foreach ( preg_split( '/[\s,;]+/', (string) Secrets::get( 'MCP_NEON_TOKEN_HASHES' ) ) as $pair ) {
			if ( preg_match( '/^([A-E]):([0-9a-f]{64})$/', trim( $pair ), $m ) ) { $out[ $m[1] ] = $m[2]; }
		}
		return $out;
	}

	private static function header_token() {
		if ( ! empty( $_SERVER['HTTP_X_AQ_MCP'] ) ) { return trim( (string) $_SERVER['HTTP_X_AQ_MCP'] ); }
		foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ] as $k ) {
			if ( isset( $_SERVER[ $k ] ) && preg_match( '/^Bearer\s+(\S+)$/i', (string) $_SERVER[ $k ], $m ) ) { return $m[1]; }
		}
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

	public static function rpc_error( $id, $code, $message ) {
		return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => [ 'code' => $code, 'message' => $message ] ];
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
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [
					'protocolVersion' => in_array( $want, self::PROTOCOLS, true ) ? $want : self::PROTOCOLS[0],
					'capabilities'    => [ 'tools' => [ 'listChanged' => false ] ],
					'serverInfo'      => [ 'name' => 'artasite', 'title' => 'ArtaSite (ArtaQuest/artasite)', 'version' => defined( 'AQ_VERSION' ) ? (string) AQ_VERSION : '0' ],
					'instructions'    => self::instructions(),
				] ];
			case 'ping':
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => (object) [] ];
			case 'tools/list':
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [ 'tools' => self::tool_list() ] ];
			case 'tools/call':
				// Protocol errors (MCP tools spec): an unknown tool or a missing/ill-typed argument is -32602;
				// failures while running a known tool are CallToolResults with isError.
				$name = $p['name'] ?? null;
				$args = $p['arguments'] ?? [];
				if ( ! is_string( $name ) || ! is_array( $args ) ) { return self::rpc_error( $id, -32602, 'Invalid params: "name" must be a string and "arguments" an object.' ); }
				if ( '' !== ( $why = self::bad_call( $name, $args ) ) ) { return self::rpc_error( $id, -32602, 'Invalid params: ' . $why ); }
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => self::call( $name, $args ) ];
			case 'resources/list':
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [ 'resources' => [] ] ];
			case 'prompts/list':
				return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => [ 'prompts' => [] ] ];
		}
		return self::rpc_error( $id, -32601, 'Method not found: ' . $method );
	}

	private static function instructions() {
		return 'You are a Neon working on ArtaQuest/artasite under PROTOCOL.md (actor-critic). '
			. 'Call neon_whoami first. Read before you write (gh_get_file, gh_tree, gh_search). Work on a branch '
			. '(gh_create_branch, gh_commit_files), never on main; open PRs as drafts (gh_create_pr) with Manager, Actor, '
			. 'Critic, verdict and "All MUSTs fixed" in the body. The critic of an assignment must be a different Neon '
			. 'from its actor. Merges (gh_merge_pr) need green checks and the exact head SHA you reviewed. Deploy = merge '
			. 'to main; confirm with site_version, never from CI alone. Relay: relay_guard before any power action; '
			. 'never stop the relay during a live episode or within T-35; the audio enhancer stays OFF.';
	}

	// ── Tools ────────────────────────────────────────────────────────────────

	/** name => [ handler, description, properties, required ] */
	private static function tools() {
		$s = function ( $d ) { return [ 'type' => 'string', 'description' => $d ]; };
		$i = function ( $d ) { return [ 'type' => 'integer', 'description' => $d ]; };
		$b = function ( $d ) { return [ 'type' => 'boolean', 'description' => $d ]; };
		return [
			'neon_whoami'     => [ 'whoami', 'Which Neon you are (letter, Google account), the team table and the protocol rules you work under.', [], [] ],
			'site_version'    => [ 'site_version', 'Live plugin/theme version on artaquest.com and the AQ_VERSION on GitHub main — equal means main is deployed.', [], [] ],
			'site_health'     => [ 'site_health', 'The site self-check (Health): totals plus every failing or warning check.', [], [] ],
			'gh_get_file'     => [ 'gh_get_file', 'Read a file (or list a directory) of ArtaQuest/artasite at a ref. Optional line range.', [ 'path' => $s( 'Repo path, e.g. PROTOCOL.md' ), 'ref' => $s( 'Branch, tag or SHA (default main)' ), 'start_line' => $i( 'First line, 1-based' ), 'end_line' => $i( 'Last line' ) ], [ 'path' ] ],
			'gh_tree'         => [ 'gh_tree', 'List files under a path prefix at a ref (recursive).', [ 'prefix' => $s( 'Path prefix, e.g. wp-content/plugins/aquest/src/' ), 'ref' => $s( 'Default main' ) ], [] ],
			'gh_search'       => [ 'gh_search', 'GitHub code search in ArtaQuest/artasite (default branch).', [ 'query' => $s( 'Search terms' ) ], [ 'query' ] ],
			'gh_branches'     => [ 'gh_branches', 'List branches with their head SHA.', [], [] ],
			'gh_compare'      => [ 'gh_compare', 'Diff between two refs: commits and per-file patches.', [ 'base' => $s( 'Default main' ), 'head' => $s( 'Branch or SHA' ) ], [ 'head' ] ],
			'gh_create_branch'=> [ 'gh_create_branch', 'Create a branch from a ref (default main).', [ 'branch' => $s( 'New branch name' ), 'from' => $s( 'Default main' ) ], [ 'branch' ] ],
			'gh_commit_files' => [ 'gh_commit_files', 'Commit files to a branch (never main) in one commit. Each file: {path, content} to write or {path, delete:true}. No Co-authored-by / "generated with" lines; secrets are refused.', [ 'branch' => $s( 'Target branch' ), 'message' => $s( 'Commit message' ), 'files' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'properties' => [ 'path' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'delete' => [ 'type' => 'boolean' ], 'executable' => [ 'type' => 'boolean', 'description' => 'Set the executable bit; default keeps the current mode (new files 644)' ] ], 'required' => [ 'path' ] ] ] ], [ 'branch', 'message', 'files' ] ],
			'gh_list_prs'     => [ 'gh_list_prs', 'List pull requests.', [ 'state' => $s( 'open (default), closed or all' ) ], [] ],
			'gh_get_pr'       => [ 'gh_get_pr', 'One pull request: body, head SHA, draft/mergeable state and its check runs.', [ 'number' => $i( 'PR number' ) ], [ 'number' ] ],
			'gh_pr_files'     => [ 'gh_pr_files', 'Files changed by a pull request, with patches.', [ 'number' => $i( 'PR number' ) ], [ 'number' ] ],
			'gh_create_pr'    => [ 'gh_create_pr', 'Open a pull request into main (draft by default). Body follows PROTOCOL.md.', [ 'head' => $s( 'Branch' ), 'title' => $s( 'Title' ), 'body' => $s( 'Body' ), 'draft' => $b( 'Default true' ) ], [ 'head', 'title', 'body' ] ],
			'gh_update_pr'    => [ 'gh_update_pr', 'Edit a pull request: title, body, mark ready for review, or close.', [ 'number' => $i( 'PR number' ), 'title' => $s( 'New title' ), 'body' => $s( 'New body' ), 'ready' => $b( 'true = mark ready for review' ), 'state' => $s( 'open or closed' ) ], [ 'number' ] ],
			'gh_comment'      => [ 'gh_comment', 'Comment on a pull request or issue (e.g. a critic review).', [ 'number' => $i( 'PR/issue number' ), 'body' => $s( 'Markdown' ) ], [ 'number', 'body' ] ],
			'gh_ci'           => [ 'gh_ci', 'CI for a ref: check runs (name, status, conclusion, job id) and workflow runs.', [ 'ref' => $s( 'Branch or SHA' ) ], [ 'ref' ] ],
			'gh_ci_log'       => [ 'gh_ci_log', 'The tail of one Actions job log.', [ 'job_id' => $i( 'Job id (from gh_ci)' ), 'tail' => $i( 'Characters from the end (default 30000)' ) ], [ 'job_id' ] ],
			'gh_rerun'        => [ 'gh_rerun', 'Re-run the failed jobs of a workflow run.', [ 'run_id' => $i( 'Workflow run id' ) ], [ 'run_id' ] ],
			'gh_update_branch'=> [ 'gh_update_branch', 'Bring a PR branch up to date with main (GitHub merges main into it; the squash merge flattens it).', [ 'number' => $i( 'PR number' ) ], [ 'number' ] ],
			'gh_merge_pr'     => [ 'gh_merge_pr', 'Squash-merge a PR the handoff way: not draft, every check green (incl. the protocol check), --match-head-commit, subject "<title> (#N)", a clean body with no Key: value trailers. Merging main deploys production.', [ 'number' => $i( 'PR number' ), 'expected_head_sha' => $s( 'The head SHA that was reviewed' ), 'body' => $s( 'Squash commit body (plain sentences, no Key: value lines)' ) ], [ 'number', 'expected_head_sha' ] ],
			'relay_status'    => [ 'relay_status', 'Relay VM power state, /healthz, live flag, episode windows in the next 48 h and the scheduler\'s last decisions.', [], [] ],
			'relay_guard'     => [ 'relay_guard', 'Is it safe to power the relay down now? Refuses while live, while /healthz is silent on a running VM, or inside an episode window (T-35 … end+30).', [ 'margin_min' => $i( 'Extra minutes before the next window to keep clear (default 0)' ) ], [] ],
			'relay_start'     => [ 'relay_start', 'Start the relay VM now (kept up 2 h, checked as usual) — the admin page\'s "Start relay now".', [], [] ],
			'relay_checks'    => [ 'relay_checks', 'Run the relay checks now (refused while live) — the admin page\'s "Run checks now".', [], [] ],
			'relay_stop'      => [ 'relay_stop', 'Deallocate the relay VM, only if relay_guard allows it.', [], [] ],
			'mail_list'       => [ 'mail_list', 'Latest messages in a Titan mailbox (A = arash@artaquest.org, B = support@artaquest.org).', [ 'mailbox' => $s( 'A or B (default A)' ), 'limit' => $i( 'Default 10, max 50' ), 'since_min' => $i( 'Only the last N minutes' ) ], [] ],
			'mail_read'       => [ 'mail_read', 'One message (plain text) from a Titan mailbox.', [ 'mailbox' => $s( 'A or B' ), 'uid' => $i( 'Message UID from mail_list' ) ], [ 'uid' ] ],
			'mail_codes'      => [ 'mail_codes', 'Verification codes (Google G-123456, 6–8 digit codes) from recent mail.', [ 'mailbox' => $s( 'A or B (default A)' ), 'since_min' => $i( 'Default 30' ) ], [] ],
		];
	}

	public static function tool_list() {
		$out = [];
		foreach ( self::tools() as $name => [ , $desc, $props, $req ] ) {
			$schema = [ 'type' => 'object', 'properties' => $props ? $props : (object) [] ];
			if ( $req ) { $schema['required'] = $req; }
			$out[] = [ 'name' => $name, 'description' => $desc, 'inputSchema' => $schema ];
		}
		return $out;
	}

	/** Why a tools/call can't be dispatched (unknown tool, missing required argument), or ''. */
	private static function bad_call( $name, array $args ) {
		$tools = self::tools();
		if ( ! isset( $tools[ $name ] ) ) { return 'unknown tool ' . mb_substr( $name, 0, 60 ); }
		foreach ( $tools[ $name ][3] as $r ) {
			if ( ! isset( $args[ $r ] ) || '' === $args[ $r ] ) { return 'missing argument: ' . $r; }
		}
		return '';
	}

	/** Run a tool → MCP CallToolResult. Errors are tool results (isError), not protocol errors. */
	public static function call( $name, array $args ) {
		$tools = self::tools();
		if ( ! isset( $tools[ $name ] ) ) { return self::result( [ 'error' => 'unknown tool ' . $name ], true ); }
		foreach ( $tools[ $name ][3] as $r ) {
			if ( ! isset( $args[ $r ] ) || '' === $args[ $r ] ) { return self::result( [ 'error' => 'missing argument: ' . $r ], true ); }
		}
		try {
			$out = call_user_func( [ __CLASS__, 't_' . $tools[ $name ][0] ], $args );
		} catch ( \InvalidArgumentException $e ) {
			$out = [ 'error' => 'invalid argument: ' . mb_substr( $e->getMessage(), 0, 200 ) ];
		} catch ( \Throwable $e ) {
			$out = [ 'error' => 'internal error: ' . mb_substr( $e->getMessage(), 0, 200 ) ];
		}
		$err = is_array( $out ) && isset( $out['error'] );
		self::audit( self::$letter, $name, $err ? 'error' : 'ok' );
		return self::result( $out, $err );
	}

	private static function result( $out, $err ) {
		$text = is_string( $out ) ? $out : wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( false === $text ) { $text = '[the result could not be encoded as JSON]'; }
		$text = self::redact( (string) $text );
		if ( mb_strlen( $text ) > self::MAX_TEXT ) { $text = mb_substr( $text, 0, self::MAX_TEXT ) . "\n…[truncated]"; }
		$r = [ 'content' => [ [ 'type' => 'text', 'text' => $text ] ], 'isError' => (bool) $err ];
		return $r;
	}

	/** Belt and braces: the server's own credentials never leave in a tool result. */
	public static function redact( $text ) {
		foreach ( [ 'GITHUB_MCP_TOKEN', 'CAST_RELAY_AZ_CLIENT_SECRET', 'MAIL_TITAN_PASSWORD', 'CAST_LIVE_RELAY_SECRET' ] as $k ) {
			$v = (string) Secrets::get( $k );
			if ( strlen( $v ) >= 8 ) { $text = str_replace( $v, '[redacted]', $text ); }
		}
		$text = (string) preg_replace_callback( '#(wp-json/aq/v1/mcp/)([A-Za-z0-9_-]{32,})#', function ( $m ) { return $m[1] . '[redacted]'; }, $text );
		return $text;
	}

	private static function now() { return null !== self::$now ? (int) self::$now : time(); }

	// ── neon / site ──────────────────────────────────────────────────────────

	private static function t_whoami( $a ) {
		$team = [];
		foreach ( self::EMAILS as $l => $e ) { $team[] = 'Neon ' . $l . ' — ' . $e; }
		return [
			'you'      => 'Neon ' . self::$letter,
			'account'  => self::EMAILS[ self::$letter ] ?? '',
			'team'     => $team,
			'protocol' => [
				'Every assignment has an ACTOR (builds) and a CRITIC (reviews): different Neons, never the same one.',
				'Critic: MUST and SHOULD findings with exact fixes, then a verdict (Approve, Approve with fixes, Reject) and a score out of 10.',
				'Nothing ships until the critic approves and every MUST is fixed; the same critic re-verifies the fix round.',
				'PR body: Manager, Actor "Neon X (Gemini)", Critic, verdict, "All MUSTs fixed: yes" — CI checks it.',
				'Never commit secrets. Never push to main. Production enhancer stays OFF. Never stop the relay while live or within T-35.',
				'Bump Version: and AQ_VERSION together in wp-content/plugins/aquest/aquest.php whenever plugin PHP or the web bundle changes.',
			],
			'docs'     => [ 'PROTOCOL.md', 'docs/NEON-TEAM.md', 'docs/MCP.md', 'DEPLOYING.md', 'CONTRIBUTING.md' ],
		];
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
		foreach ( (array) $rows as $r ) {
			$st = (string) ( $r['status'] ?? '' );
			if ( isset( $n[ $st ] ) ) { $n[ $st ]++; }
			if ( 'pass' !== $st ) { $bad[] = [ 'id' => $r['id'] ?? '', 'group' => $r['group'] ?? '', 'label' => $r['label'] ?? '', 'status' => $st, 'detail' => mb_substr( (string) ( $r['detail'] ?? '' ), 0, 300 ) ]; }
		}
		return [ 'counts' => $n, 'not_passing' => $bad ];
	}

	// ── GitHub ───────────────────────────────────────────────────────────────

	/** GitHub REST on this repo only (a repo-relative path "/…", or /graphql, /search/…). → [ code, json|null, raw, headers ] */
	private static function gh( $method, $path, $body = null, $accept = 'application/vnd.github+json' ) {
		$tok = trim( (string) Secrets::get( 'GITHUB_MCP_TOKEN' ) );
		if ( '' === $tok ) { return [ 0, [ 'message' => 'GITHUB_MCP_TOKEN is not set (wp-admin → AQ Security)' ], '' ]; }
		$url  = 0 === strpos( $path, '/graphql' ) || 0 === strpos( $path, '/search/' ) ? self::GH . $path : self::GH . '/repos/' . self::REPO . $path;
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
		$j = json_decode( (string) $raw, true );
		return [ (int) $code, is_array( $j ) ? $j : null, (string) $raw, is_array( $hdr ) ? $hdr : [] ];
	}

	/** Test seams may return [ code, body ] or [ code, body, headers ]; real calls return all three. → [ code, body, headers ] */
	private static function http( $method, $url, array $args ) {
		if ( is_callable( self::$http ) ) {
			$r = (array) call_user_func( self::$http, $method, $url, $args );
			$h = [];
			foreach ( (array) ( $r[2] ?? [] ) as $k => $v ) { $h[ strtolower( (string) $k ) ] = $v; }
			return [ (int) ( $r[0] ?? 0 ), (string) ( $r[1] ?? '' ), $h ];
		}
		$res = wp_remote_request( $url, $args );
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

	private static function gh_err( $code, $j, $raw ) {
		return [ 'error' => 'GitHub HTTP ' . $code . ': ' . mb_substr( (string) ( $j['message'] ?? $raw ), 0, 300 ) ];
	}

	/** A ref argument (branch, tag or SHA), validated: '.'/'..' would climb out of the /commits/<ref> URL segment. */
	private static function ref( $a, $k = 'ref', $def = 'main' ) {
		$r = trim( (string) ( $a[ $k ] ?? '' ) );
		$r = '' === $r ? $def : $r;
		if ( ! self::valid_ref( $r ) ) { throw new \InvalidArgumentException( 'bad ' . $k . ' (a branch, tag or SHA)' ); }
		return $r;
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
		$p = (string) $p;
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
		[ $code, $j, $raw ] = self::gh( 'GET', '/contents/' . self::enc_path( $a['path'] ) . '?ref=' . rawurlencode( $ref ) );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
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
		$lines = explode( "\n", (string) $text );
		$from  = max( 1, (int) ( $a['start_line'] ?? 1 ) );
		$to    = min( count( $lines ), (int) ( $a['end_line'] ?? count( $lines ) ) ?: count( $lines ) );
		return [ 'path' => $a['path'], 'ref' => $ref, 'sha' => $j['sha'] ?? '', 'lines' => count( $lines ), 'from' => $from, 'to' => $to, 'content' => implode( "\n", array_slice( $lines, $from - 1, max( 0, $to - $from + 1 ) ) ) ];
	}

	private static function t_gh_tree( $a ) {
		$ref = self::ref( $a );
		[ $code, $j, $raw ] = self::gh( 'GET', '/git/trees/' . rawurlencode( $ref ) . '?recursive=1' );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$pre = ltrim( (string) ( $a['prefix'] ?? '' ), '/' );
		$out = [];
		foreach ( (array) ( $j['tree'] ?? [] ) as $e ) {
			if ( 'blob' === ( $e['type'] ?? '' ) && ( '' === $pre || 0 === strpos( (string) $e['path'], $pre ) ) ) { $out[] = $e['path']; }
		}
		return [ 'ref' => $ref, 'count' => count( $out ), 'files' => array_slice( $out, 0, 3000 ), 'truncated' => count( $out ) > 3000 || ! empty( $j['truncated'] ) ];
	}

	private static function t_gh_search( $a ) {
		[ $code, $j, $raw ] = self::gh( 'GET', '/search/code?per_page=50&q=' . rawurlencode( (string) $a['query'] . ' repo:' . self::REPO ), null, 'application/vnd.github.text-match+json' );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$out = [];
		foreach ( (array) ( $j['items'] ?? [] ) as $it ) {
			$frag = [];
			foreach ( (array) ( $it['text_matches'] ?? [] ) as $tm ) { $frag[] = mb_substr( (string) ( $tm['fragment'] ?? '' ), 0, 300 ); }
			$out[] = [ 'path' => $it['path'] ?? '', 'fragments' => $frag ];
		}
		return [ 'total' => (int) ( $j['total_count'] ?? 0 ), 'items' => $out ];
	}

	private static function t_gh_branches( $a ) {
		[ $code, $j, $raw ] = self::gh( 'GET', '/branches?per_page=100' );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'branches' => array_map( function ( $b ) { return [ 'name' => $b['name'] ?? '', 'sha' => $b['commit']['sha'] ?? '' ]; }, (array) $j ) ];
	}

	private static function files_out( $files ) {
		return array_map( function ( $f ) {
			return [ 'file' => $f['filename'] ?? '', 'status' => $f['status'] ?? '', 'additions' => $f['additions'] ?? 0, 'deletions' => $f['deletions'] ?? 0, 'patch' => mb_substr( (string) ( $f['patch'] ?? '' ), 0, 20000 ) ];
		}, (array) $files );
	}

	private static function t_gh_compare( $a ) {
		$base = self::ref( $a, 'base' );
		[ $code, $j, $raw ] = self::gh( 'GET', '/compare/' . rawurlencode( $base ) . '...' . rawurlencode( self::ref( $a, 'head' ) ) );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$commits = array_map( function ( $c ) { return substr( (string) ( $c['sha'] ?? '' ), 0, 10 ) . ' ' . strtok( (string) ( $c['commit']['message'] ?? '' ), "\n" ); }, (array) ( $j['commits'] ?? [] ) );
		return [ 'status' => $j['status'] ?? '', 'ahead_by' => $j['ahead_by'] ?? 0, 'behind_by' => $j['behind_by'] ?? 0, 'commits' => $commits, 'files' => self::files_out( $j['files'] ?? [] ) ];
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
		[ $code, $j, $raw ] = self::gh( 'GET', '/commits/' . rawurlencode( self::ref( $a, 'from' ) ) );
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

	/** Content that looks like a credential. '' = fine. */
	public static function looks_secret( $text ) {
		$pats = [
			'/-----BEGIN [A-Z ]*PRIVATE KEY-----/' => 'a private key',
			'/\b(ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}/' => 'a GitHub token',
			'/\bgithub_pat_[A-Za-z0-9_]{40,}/' => 'a GitHub token',
			'/\b[rs]k_live_[A-Za-z0-9]{16,}/' => 'a Stripe live key',
			'/\bAKIA[0-9A-Z]{16}\b/' => 'an AWS key',
			'/\bAIza[0-9A-Za-z_\-]{35}\b/' => 'a Google API key',
			'/\bxox[abprs]-[A-Za-z0-9-]{10,}/' => 'a Slack token',
			'#wp-json/aq/v1/mcp/[A-Za-z0-9_-]{32,}#i' => 'an MCP path-token URL',
		];
		foreach ( $pats as $re => $what ) { if ( preg_match( $re, (string) $text ) ) { return $what; } }
		foreach ( [ 'GITHUB_MCP_TOKEN', 'CAST_RELAY_AZ_CLIENT_SECRET', 'MAIL_TITAN_PASSWORD', 'CAST_LIVE_RELAY_SECRET' ] as $k ) {
			$v = (string) Secrets::get( $k );
			if ( strlen( $v ) >= 8 && false !== strpos( (string) $text, $v ) ) { return 'a vault secret'; }
		}
		return '';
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
		[ $code, $j, $raw ] = self::gh( 'GET', '/git/ref/heads/' . self::enc_path( $br ) );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		// /git/ref/heads/<x> answers with an ARRAY of prefix matches when <x> itself is not a branch.
		if ( ! isset( $j['object']['sha'] ) || 'refs/heads/' . $br !== (string) ( $j['ref'] ?? '' ) ) { return [ 'error' => 'branch ' . $br . ' does not exist (or the name is only a prefix of other branches)' ]; }
		$parent = (string) $j['object']['sha'];
		[ $code, $j, $raw ] = self::gh( 'GET', '/git/commits/' . $parent );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		$base_tree = (string) $j['tree']['sha'];
		// Keep each existing file's mode (an edit to tools/*.sh must not drop its +x); new files are 100644.
		[ $code, $bt, $raw ] = self::gh( 'GET', '/git/trees/' . rawurlencode( $base_tree ) . '?recursive=1' );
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

	private static function t_gh_list_prs( $a ) {
		$state = in_array( ( $a['state'] ?? '' ), [ 'open', 'closed', 'all' ], true ) ? $a['state'] : 'open';
		[ $code, $j, $raw ] = self::gh( 'GET', '/pulls?per_page=30&state=' . $state );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'prs' => array_map( function ( $p ) {
			return [ 'number' => $p['number'] ?? 0, 'title' => $p['title'] ?? '', 'state' => $p['state'] ?? '', 'draft' => (bool) ( $p['draft'] ?? false ), 'head' => $p['head']['ref'] ?? '', 'head_sha' => $p['head']['sha'] ?? '', 'merged_at' => $p['merged_at'] ?? null, 'url' => $p['html_url'] ?? '' ];
		}, (array) $j ) ];
	}

	private static function checks_for( $sha ) {
		[ $code, $j ] = self::gh( 'GET', '/commits/' . rawurlencode( $sha ) . '/check-runs?per_page=100' );
		if ( 200 !== $code ) { return null; }
		return array_map( function ( $c ) {
			return [ 'name' => $c['name'] ?? '', 'status' => $c['status'] ?? '', 'conclusion' => $c['conclusion'] ?? null, 'job_id' => $c['id'] ?? 0, 'url' => $c['html_url'] ?? '' ];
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
		return [
			'number' => $n, 'title' => $p['title'] ?? '', 'state' => $p['state'] ?? '', 'draft' => (bool) ( $p['draft'] ?? false ),
			'merged' => (bool) ( $p['merged'] ?? false ), 'mergeable' => $p['mergeable'] ?? null, 'mergeable_state' => $p['mergeable_state'] ?? '',
			'head' => $p['head']['ref'] ?? '', 'head_sha' => $p['head']['sha'] ?? '', 'base' => $p['base']['ref'] ?? '',
			'author' => $p['user']['login'] ?? '', 'url' => $p['html_url'] ?? '', 'body' => (string) ( $p['body'] ?? '' ),
			'checks_green' => $green, 'checks_note' => $why, 'checks' => $checks,
		];
	}

	private static function t_gh_pr_files( $a ) {
		[ $code, $j, $raw ] = self::gh( 'GET', '/pulls/' . (int) $a['number'] . '/files?per_page=100' );
		if ( 200 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'files' => self::files_out( $j ) ];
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
			[ $code, $p, $raw ] = self::gh( 'GET', '/pulls/' . $n );
			if ( 200 !== $code ) { return self::gh_err( $code, $p, $raw ); }
			[ $code, $g, $raw ] = self::gh( 'POST', '/graphql', [ 'query' => 'mutation($id:ID!){markPullRequestReadyForReview(input:{pullRequestId:$id}){pullRequest{isDraft}}}', 'variables' => [ 'id' => (string) $p['node_id'] ] ] );
			if ( 200 !== $code || ! empty( $g['errors'] ) ) { return [ 'error' => 'could not mark ready: ' . mb_substr( wp_json_encode( $g['errors'] ?? $raw ), 0, 300 ) ]; }
			$out['ready'] = true;
		}
		return $out;
	}

	private static function t_gh_comment( $a ) {
		if ( '' !== ( $w = self::looks_secret( $a['body'] ) ) ) { return [ 'error' => 'refused: the comment contains what looks like ' . $w ]; }
		[ $code, $j, $raw ] = self::gh( 'POST', '/issues/' . (int) $a['number'] . '/comments', [ 'body' => (string) $a['body'] ] );
		if ( 201 !== $code ) { return self::gh_err( $code, $j, $raw ); }
		return [ 'url' => $j['html_url'] ?? '' ];
	}

	private static function t_gh_ci( $a ) {
		$ref = self::ref( $a, 'ref' );
		[ $code, $c, $raw ] = self::gh( 'GET', '/commits/' . rawurlencode( $ref ) );
		if ( 200 !== $code ) { return self::gh_err( $code, $c, $raw ); }
		$sha = (string) $c['sha'];
		$checks = self::checks_for( $sha );
		[ $green, $why ] = self::checks_green( $checks );
		[ $code, $r ] = self::gh( 'GET', '/actions/runs?per_page=10&head_sha=' . rawurlencode( $sha ) );
		$runs = 200 === $code ? array_map( function ( $x ) { return [ 'run_id' => $x['id'] ?? 0, 'workflow' => $x['name'] ?? '', 'event' => $x['event'] ?? '', 'status' => $x['status'] ?? '', 'conclusion' => $x['conclusion'] ?? null, 'url' => $x['html_url'] ?? '' ]; }, (array) ( $r['workflow_runs'] ?? [] ) ) : [];
		return [ 'sha' => $sha, 'checks_green' => $green, 'checks_note' => $why, 'checks' => $checks, 'runs' => $runs ];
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
		$tail = max( 1000, min( 100000, (int) ( $a['tail'] ?? 30000 ) ) );
		return [ 'job_id' => (int) $a['job_id'], 'bytes' => strlen( $raw ), 'tail' => mb_substr( $raw, -$tail ) ];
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
		[ $code, $p, $raw ] = self::gh( 'GET', '/pulls/' . $n );
		if ( 200 !== $code ) { return self::gh_err( $code, $p, $raw ); }
		if ( 'open' !== ( $p['state'] ?? '' ) ) { return [ 'error' => 'PR #' . $n . ' is not open' ]; }
		if ( ! empty( $p['draft'] ) ) { return [ 'error' => 'PR #' . $n . ' is a draft — mark it ready (gh_update_pr ready:true) once CI is green' ]; }
		if ( 'main' !== ( $p['base']['ref'] ?? '' ) ) { return [ 'error' => 'PR #' . $n . ' does not target main' ]; }
		$head = strtolower( (string) $p['head']['sha'] );
		if ( strlen( $want ) < 7 || 0 !== strpos( $head, $want ) ) { return [ 'error' => 'refused: head is ' . $head . ', not the reviewed ' . $want ]; }
		[ $green, $why ] = self::checks_green( self::checks_for( $head ) );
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
		if ( ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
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
		if ( ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		$f = self::relay_facts();
		[ $ok, $why ] = self::guard( $f['now'], $f['episodes'], $f['live'], $f['streams'], $f['power'], 60 * max( 0, (int) ( $a['margin_min'] ?? 0 ) ), (bool) $f['healthz_ok'] );
		return [ 'ok' => $ok, 'reason' => $why, 'power' => $f['power'], 'streams' => $f['streams'], 'live' => $f['live'] ];
	}

	private static function t_relay_start( $a ) {
		if ( ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		return [ 'did' => CastRelay::start_now(), 'note' => 'Kept up for 2 hours, then the schedule deallocates it; relay_stop earlier when done.' ];
	}

	private static function t_relay_checks( $a ) {
		if ( ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		[ $ok, $err ] = CastRelay::test_now();
		$t = CastRelay::state()['test'] ?? [];
		return $ok || '' === $err ? [ 'pass' => (bool) $ok, 'test' => $t ] : [ 'error' => $err ];
	}

	private static function t_relay_stop( $a ) {
		if ( ! CastRelay::managed() ) { return [ 'error' => 'the relay is not managed here (CAST_RELAY_AZ_* unset)' ]; }
		$f = self::relay_facts();
		[ $ok, $why ] = self::guard( $f['now'], $f['episodes'], $f['live'], $f['streams'], $f['power'], 0, (bool) $f['healthz_ok'] );
		if ( ! $ok ) { return [ 'error' => 'refused: ' . $why ]; }
		[ $done, $err ] = CastRelay::stop_now(); // re-checks power, live and /healthz under the scheduler lock
		return $done ? [ 'deallocating' => true ] : [ 'error' => $err ];
	}

	// ── Titan mail (IMAP) ────────────────────────────────────────────────────

	private static function imap( $box ) {
		if ( ! function_exists( 'imap_open' ) ) { return [ null, 'this PHP has no imap extension, so the Titan mailboxes cannot be read here' ]; }
		$pw = (string) Secrets::get( 'MAIL_TITAN_PASSWORD' );
		if ( '' === $pw ) { return [ null, 'MAIL_TITAN_PASSWORD is not set' ]; }
		$user = 'B' === strtoupper( (string) $box ) ? self::EMAILS['B'] : self::EMAILS['A'];
		$h = @imap_open( '{imap.titan.email:993/imap/ssl}INBOX', $user, $pw, OP_READONLY, 1 );
		if ( ! $h ) { $e = imap_last_error(); imap_errors(); return [ null, 'IMAP login failed' . ( $e ? ': ' . mb_substr( $e, 0, 120 ) : '' ) ]; }
		return [ $h, '' ];
	}

	private static function decode_header( $s ) {
		$s = (string) $s;
		return function_exists( 'iconv_mime_decode' ) ? (string) @iconv_mime_decode( $s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8' ) : $s;
	}

	private static function recent( $h, $limit, $since_min ) {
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
			$out = self::recent( $h, max( 1, min( 50, (int) ( $a['limit'] ?? 10 ) ) ), (int) ( $a['since_min'] ?? 0 ) );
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
