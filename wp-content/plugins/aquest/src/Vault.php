<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The secrets VAULT — every operational secret, manageable from ONE place: wp-admin →
 * ArtaQuest Security (operators only, `manage_options`). This is the authoritative store:
 * Secrets::get() checks the vault FIRST, so a value rotated here wins over any leftover
 * environment variable or wp-config constant immediately.
 *
 * Storage — never the database (the whole DB is public, see Extra::db):
 *   - One gitignored file per environment: wp-content/aq-vault.php. `studio push` excludes
 *     gitignored files, so a deploy can never ship or overwrite a vault.
 *   - Values are ENCRYPTED at rest (libsodium secretbox) with a key derived from the
 *     wp-config AUTH_KEY/AUTH_SALT constants — which live outside both the DB and this file.
 *     Someone who somehow obtains the file still can't read it without wp-config.
 *   - The file is a PHP script whose first line 404s and exits on any direct web hit; the
 *     JSON payload after it is reached only via file_get_contents (never include → the
 *     reader is immune to stale opcache across WP.com Atomic containers).
 *
 * WHICH secrets exist, what each is for, who reads it and how often it rotates is defined ONCE in
 * SecretRegistry (and generated into docs/SECRETS.md). This class only stores and shows them.
 *
 * The admin page is WRITE-ONLY for values: it shows existence, source, age and the last 4
 * characters — never a full secret.
 * The one exception is the six Neon Google password rows (NEON_GOOGLE_U0..U5 _PASSWORD), which an
 * administrator can Copy or Reveal on request through the audited, rate-limited admin-ajax read
 * below; the value is still never in the page HTML. The six paired Neon email addresses (not secret) are shown in full on that page. Rotation metadata (rotated-at, compromised flag) lives in
 * the vault file too. Age never raises a rotation-due alarm (annual T2 reminder is outside this page);
 * Watchdog::check_rotation still alarms on compromised flags and the password-login hatch.
 */
final class Vault {

	const FILE = 'aq-vault.php'; // under WP_CONTENT_DIR
	const GUARD = "<?php http_response_code(404); exit; // ArtaQuest vault — managed from wp-admin → ArtaQuest Security ?>\n";

	/** [ new name, ...old names ] — see SecretRegistry::names (kept here for callers that use the vault directly). */
	public static function names( $name ) { return SecretRegistry::names( $name ); }

	/** The vault row a name resolves to (new name first, then each old name) → [ stored name, row ] or [ '', null ]. */
	private static function row( $name ) {
		$all = self::load()['secrets'];
		foreach ( self::names( $name ) as $n ) {
			if ( isset( $all[ $n ] ) && ! empty( $all[ $n ]['ct'] ) ) { return [ $n, $all[ $n ] ]; }
		}
		$canon = self::names( $name )[0];
		return isset( $all[ $canon ] ) ? [ $canon, $all[ $canon ] ] : [ '', null ];
	}

	/**
	 * Move vault entries stored under an OLD name to the NEW one. The ciphertext is copied as-is (the
	 * encryption key does not depend on the name), with its rotated-at, tail and compromised flag, so
	 * no value is decrypted, re-entered or written anywhere else. When both names hold a value the new
	 * one wins and the old one is left alone, listed as unused. Logged to the Watchdog audit log
	 * (names only), and the vault-file baseline is advanced so the move does not read as tampering.
	 */
	public static function migrate_names() {
		$data = self::load();
		if ( empty( $data['secrets'] ) || ! is_array( $data['secrets'] ) ) { return 0; }
		$moved = [];
		foreach ( array_keys( $data['secrets'] ) as $stored ) {
			$canon = self::names( $stored )[0];
			if ( $canon === $stored ) { continue; }
			if ( isset( $data['secrets'][ $canon ] ) && ! empty( $data['secrets'][ $canon ]['ct'] ) ) { continue; }
			$data['secrets'][ $canon ] = $data['secrets'][ $stored ];
			unset( $data['secrets'][ $stored ] );
			$moved[] = $stored . ' → ' . $canon;
		}
		if ( ! $moved ) { return 0; }
		if ( ! self::persist( $data ) ) { return 0; }
		if ( class_exists( '\\AQ\\Watchdog' ) ) {
			Watchdog::accept_vault_change( 'Vault: renamed ' . count( $moved ) . ' secret(s) to their new names — ' . implode( ', ', $moved ) );
		}
		return count( $moved );
	}

	private static $cache = null;    // parsed vault file (this request)
	private static $plain = [];      // per-request decrypted values

	public static function path() { return WP_CONTENT_DIR . '/' . self::FILE; }

	/** Vault is usable only when real wp-config salts exist — never derive a key from DB-stored salts. */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' )
			&& defined( 'AUTH_KEY' ) && defined( 'AUTH_SALT' )
			&& strlen( (string) AUTH_KEY ) >= 32 && strlen( (string) AUTH_SALT ) >= 32;
	}

	private static function key() {
		return hash( 'sha256', AUTH_KEY . '|' . AUTH_SALT . '|aq-vault-v1', true ); // 32 bytes
	}

	private static function load() {
		if ( self::$cache !== null ) { return self::$cache; }
		self::$cache = [ 'v' => 1, 'secrets' => [] ];
		$raw = @file_get_contents( self::path() );
		if ( is_string( $raw ) && ( $pos = strpos( $raw, "\n" ) ) !== false ) {
			$data = json_decode( substr( $raw, $pos + 1 ), true );
			if ( is_array( $data ) && isset( $data['secrets'] ) ) { self::$cache = $data; }
		}
		return self::$cache;
	}

	private static function persist( $data ) {
		$path = self::path();
		$tmp  = $path . '.tmp.' . getmypid();
		$body = self::GUARD . wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( file_put_contents( $tmp, $body, LOCK_EX ) === false ) { return false; }
		@chmod( $tmp, 0600 );
		$ok = @rename( $tmp, $path );
		if ( ! $ok ) { @unlink( $tmp ); }
		self::$cache = $data;
		self::$plain = [];
		return $ok;
	}

	/** Decrypted vault value, or '' when absent/undecryptable. Called by Secrets::get on every lookup. */
	public static function get( $name ) {
		if ( array_key_exists( $name, self::$plain ) ) { return self::$plain[ $name ]; }
		$out = '';
		[ , $row ] = self::row( $name ); // the new name first, then each old one
		if ( $row && ! empty( $row['ct'] ) && self::available() ) {
			$blob = base64_decode( (string) $row['ct'], true );
			if ( $blob !== false && strlen( $blob ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				$nonce = substr( $blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$ct    = substr( $blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$pt    = @sodium_crypto_secretbox_open( $ct, $nonce, self::key() );
				if ( $pt !== false ) { $out = $pt; }
			}
		}
		return self::$plain[ $name ] = $out;
	}

	/** Store/rotate a secret. Records rotated-at and clears any compromised flag. */
	public static function set( $name, $value ) {
		// CAST BEFORE THE GUARD: a caller passing a non-string falsy — `getenv()` returns FALSE for an
		// unset variable, and that is exactly how a wp-cli one-liner supplies a value — is not `=== ''`,
		// so it slipped past, encrypted an empty string, and returned TRUE. The secret then read back
		// empty while the admin page showed it as freshly rotated: a silent no-op that looks like a save.
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( ! self::available() || $value === '' ) { return false; }
		$name  = self::names( $name )[0];               // always store under the NEW name
		if ( 'MCP_NEON_TOKEN_HASHES' === $name && class_exists( '\AQ\Mcp' ) && method_exists( '\AQ\Mcp', 'validate_token_hashes' ) ) {
			$hv = Mcp::validate_token_hashes( $value, self::get( 'MCP_NEON_TOKEN_HASHES' ) );
			if ( empty( $hv['ok'] ) ) { return false; }
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ct    = sodium_crypto_secretbox( (string) $value, $nonce, self::key() );
		$data  = self::load();
		foreach ( array_slice( self::names( $name ), 1 ) as $old ) { unset( $data['secrets'][ $old ] ); } // superseded by this value
		$data['secrets'][ $name ] = [
			'ct'          => base64_encode( $nonce . $ct ),
			'tail'        => strlen( $value ) > 8 ? substr( $value, -4 ) : '', // masked preview only
			'rotated'     => time(),
			'compromised' => 0,
		];
		return self::persist( $data );
	}

	public static function forget( $name ) {
		$data = self::load();
		unset( $data['secrets'][ $name ] );
		return self::persist( $data );
	}

	/** Flag a secret as known-leaked → Watchdog alarms daily until it is rotated. */
	public static function mark_compromised( $name, $flag = true ) {
		$data = self::load();
		[ $stored ] = self::row( $name );
		$name = $stored !== '' ? $stored : self::names( $name )[0];
		if ( ! isset( $data['secrets'][ $name ] ) ) {
			$data['secrets'][ $name ] = [ 'ct' => '', 'tail' => '', 'rotated' => 0, 'compromised' => 0 ];
		}
		$data['secrets'][ $name ]['compromised'] = $flag ? 1 : 0;
		return self::persist( $data );
	}

	/**
	 * Headline numbers for the AQ Security cards, from meta() (so they use the CURRENT names and the
	 * registry's tiers — the same rule Watchdog::check_rotation alarms on). Unused rows never count.
	 *   in_vault    — configured values stored encrypted in the vault
	 *   set         — configured values from any source (vault, env, wp-config)
	 *   missing     — required keys unset, plus either/or pairs with neither side set (counted once)
	 *   overdue     — always 0 for age (rotation clock off); kept for API shape / compromised exclusivity
	 *   compromised — values flagged leaked
	 */
	public static function tally( array $meta, $now ) {
		$t = [ 'in_vault' => 0, 'set' => 0, 'missing' => 0, 'overdue' => 0, 'compromised' => 0, 'overdue_names' => [], 'missing_names' => [] ];
		foreach ( $meta as $name => $m ) {
			if ( ( $m['unused'] ?? '' ) !== '' ) { continue; }
			if ( $m['in_vault'] ) { $t['in_vault']++; }
			if ( $m['set'] ) { $t['set']++; }
			if ( $m['compromised'] ) { $t['compromised']++; }
			if ( ! $m['set'] ) {
				$alt = (string) ( $m['alt'] ?? '' );
				if ( ! $m['optional'] || ( $alt !== '' && ! $m['covered'] && strcmp( $name, $alt ) < 0 ) ) {
					$t['missing']++; $t['missing_names'][] = $alt !== '' ? "$name or $alt" : $name;
				}
			}
			if ( $m['in_vault'] && $m['max_days'] > 0 && $m['rotated'] > 0 && ! $m['compromised']
				&& $now - $m['rotated'] > $m['max_days'] * DAY_IN_SECONDS ) {
				$t['overdue']++; $t['overdue_names'][] = $name;
			}
		}
		return $t;
	}

	/**
	 * Remove every vault row that no code reads (meta() marks them `unused`). Names only are returned
	 * for the audit log; nothing registered, and nothing a current name resolves to, is touched.
	 */
	public static function forget_unused() {
		$gone = [];
		foreach ( self::meta() as $name => $m ) {
			if ( $m['unused'] === '' ) { continue; }
			self::forget( $name );
			$gone[] = $name;
		}
		return $gone;
	}

	/**
	 * Metadata for every known secret (registry ∪ vault), with live source resolution. Never values.
	 * A vault row stored under an OLD name is reported under its NEW name. A row no code reads
	 * (RETIRED, or an old-name copy shadowed by a newer value) comes back with `unused` set, so the
	 * page lists it under "Unused — safe to forget" and nothing alarms on it.
	 */
	public static function meta() {
		$stored = self::load()['secrets'];
		$names  = array_keys( SecretRegistry::KEYS );
		$unused = [];
		foreach ( array_keys( $stored ) as $n ) {
			if ( isset( SecretRegistry::RETIRED[ $n ] ) ) { $unused[ $n ] = SecretRegistry::RETIRED[ $n ]; continue; }
			$canon = self::names( $n )[0];
			if ( $canon !== $n ) {
				[ $resolved ] = self::row( $canon );
				if ( $resolved !== $n ) { $unused[ $n ] = 'Old name of ' . $canon . ', which holds its own value — this copy is no longer read.'; continue; }
			}
			$names[] = $canon;
		}
		$names = array_values( array_unique( $names ) );
		$out = [];
		foreach ( $names as $name ) {
			[ , $row ] = self::row( $name );
			$sp   = SecretRegistry::spec( $name );
			$out[ $name ] = [
				'desc'        => $sp['desc'],
				'max_days'    => $sp['days'],
				'tier'        => $sp['tier'],
				'optional'    => $sp['need'] !== 'required',
				'group'       => $sp['group'],
				'used_by'     => $sp['used_by'],
				'alt'         => $sp['alt'],                     // the secret that covers this one, if any
				'covered'     => $sp['alt'] !== '' && Secrets::has( $sp['alt'] ), // alternative is configured
				'in_vault'    => $row && ! empty( $row['ct'] ),
				'tail'        => $row['tail'] ?? '',
				'rotated'     => (int) ( $row['rotated'] ?? 0 ),
				'compromised' => (int) ( $row['compromised'] ?? 0 ) === 1,
				'source'      => Secrets::source( $name ),
				'set'         => Secrets::has( $name ),
				'unused'      => '',
			];
		}
		foreach ( $unused as $name => $why ) {
			$row = $stored[ $name ];
			$out[ $name ] = [
				'desc' => $why, 'max_days' => 0, 'tier' => 'none', 'optional' => true, 'group' => 'Unused', 'used_by' => '', 'alt' => '', 'covered' => false,
				'in_vault' => ! empty( $row['ct'] ), 'tail' => $row['tail'] ?? '', 'rotated' => (int) ( $row['rotated'] ?? 0 ),
				'compromised' => false, 'source' => 'vault', 'set' => ! empty( $row['ct'] ), 'unused' => $why,
			];
		}
		return $out;
	}

	// ── ArtaMail Titan secret endpoint ──────────────────────────────────────
	//
	// GET /wp-json/aq/v1/secret/titan — hands ArtaMail (and its live e2e test) the ONE Titan mailbox
	// password and nothing else. There is deliberately no generic secret/{name} route. The secret stays
	// write-only in wp-admin; this is the only way it leaves the server, and only to a holder of the
	// dedicated token.

	/** The ArtaMail token the caller presented: `X-AQ-ArtaMail: <t>` or `Authorization: Bearer <t>`. '' when absent. */
	private static function presented_token() {
		if ( isset( $_SERVER['HTTP_X_AQ_ARTAMAIL'] ) && $_SERVER['HTTP_X_AQ_ARTAMAIL'] !== '' ) {
			return (string) $_SERVER['HTTP_X_AQ_ARTAMAIL'];
		}
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) && preg_match( '/^Bearer\\s+(\\S+)$/', (string) $_SERVER['HTTP_AUTHORIZATION'], $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Serve ONLY the Titan password, to a holder of BOT_ARTAMAIL_TOKEN. HTTPS required (plain HTTP
	 * allowed only for local WP_DEBUG dev); response is Cache-Control: no-store; 10 requests/hour/IP;
	 * every hit audited (timestamp via Watchdog, IP, result — never the value). 401 missing token,
	 * 403 bad token / insecure, 404 when the secret is not configured, 429 when rate-limited.
	 */
	public static function rest_titan( $req ) {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
		$audit = function ( $result ) use ( $ip ) {
			if ( class_exists( '\\AQ\\Watchdog' ) ) { Watchdog::note( "secret/titan {$result} ip={$ip}" ); }
		};
		$reply = function ( $body, $status ) {
			$res = new \WP_REST_Response( $body, $status );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		};

		// HTTPS only (allow plain HTTP solely for local WP_DEBUG development).
		$https = is_ssl() || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) === 'https' );
		if ( ! $https && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			$audit( 'fail:insecure' );
			return $reply( [ 'error' => 'https_required', 'message' => 'HTTPS is required.' ], 403 );
		}

		// Rate limit (per IP, fixed hourly window) — also caps brute-forcing the token.
		if ( Rest::throttle( 'secret_titan', 10, HOUR_IN_SECONDS ) ) {
			$audit( 'fail:rate' );
			return $reply( [ 'error' => 'rate_limited', 'message' => 'Too many requests.' ], 429 );
		}

		// Dedicated token, constant-time compared. Missing -> 401, present-but-wrong -> 403.
		$want = (string) Secrets::get( 'BOT_ARTAMAIL_TOKEN' );
		$got  = self::presented_token();
		if ( $got === '' ) {
			$audit( 'fail:no-token' );
			return $reply( [ 'error' => 'unauthorized', 'message' => 'Missing access token.' ], 401 );
		}
		if ( strlen( $want ) < 32 || ! hash_equals( $want, $got ) ) {
			$audit( 'fail:bad-token' );
			return $reply( [ 'error' => 'forbidden', 'message' => 'Invalid access token.' ], 403 );
		}

		// The secret itself — 404 when an operator has not set it yet.
		$password = (string) Secrets::get( 'MAIL_TITAN_PASSWORD' );
		if ( $password === '' ) {
			$audit( 'fail:unset' );
			return $reply( [ 'error' => 'not_found', 'message' => 'Titan password is not configured.' ], 404 );
		}

		$audit( 'ok' );
		return $reply( [ 'password' => $password ], 200 );
	}

	// ── Neon Google logins endpoint ─────────────────────────────────────────
	//
	// GET /wp-json/aq/v1/secret/neon — hands a GitHub-authenticated bot machine the six Neon Google
	// logins (docs/HANDOFF-ARTACAST.md §7.1) so a fresh box can rebuild its credentials file without
	// asking the owner. Like rest_titan this is a dedicated route: there is still NO generic
	// secret/{name} route. Instead of a token we mint, the caller proves who it is with its own GitHub
	// token, which the server checks against the GitHub API and never stores or logs.

	/** AQ Security key holding Neon A's replacement Google account email (paired with NEON_GOOGLE_U1_PASSWORD). */
	const NEON_A_EMAIL_KEY = 'NEON_GOOGLE_U1_EMAIL';

	/** Retired Neon A Google account (still Titan mailbox A); must never be returned or identified as Neon A. */
	const RETIRED_NEON_A_EMAIL = 'arash@artaquest.org';

	/** Fixed Neon letters (B–F) => the Google account it signs in to. Neon A is resolved from AQ Security. */
	const NEON_EMAILS = [
		'B' => 'support@artaquest.org',
		'C' => 'arash.ashra@gmail.com',
		'D' => 'arash.asn94@gmail.com',
		'E' => 'artafather@gmail.com',
		'F' => 'arash.ashrafnejad@gmail.com',
	];

	/**
	 * Resolve Neon A's Google account email from AQ Security (NEON_GOOGLE_U1_EMAIL), or '' when
	 * unset, invalid, equal to the retired Neon A address, or colliding with Neons B–F.
	 */
	public static function neon_a_email() {
		$raw = trim( (string) Secrets::get( self::NEON_A_EMAIL_KEY ) );
		if ( '' === $raw || false === filter_var( $raw, FILTER_VALIDATE_EMAIL ) ) { return ''; }
		$email = strtolower( $raw );
		if ( $email === self::RETIRED_NEON_A_EMAIL ) { return ''; }
		foreach ( self::NEON_EMAILS as $known ) {
			if ( strtolower( $known ) === $email ) { return ''; }
		}
		return $email;
	}

	/** Active Neon letter => Google account email map (A from AQ Security when configured; B–F fixed). */
	public static function neon_emails() {
		$emails = [];
		$a      = self::neon_a_email();
		if ( '' !== $a ) { $emails['A'] = $a; }
		foreach ( self::NEON_EMAILS as $letter => $known ) {
			$emails[ $letter ] = $known;
		}
		return $emails;
	}

	/** The repository a caller must hold write (or admin) access to. */
	const NEON_REPO = 'ArtaQuest/artasite';

	/** How many vault slots (NEON_GOOGLE_U0 … U<n-1>) are scanned for a matching email. */
	const NEON_SLOTS = 6;

	/** Filename under WP_CONTENT_DIR for the durable append-only Neon audit log, and its rotation cap. */
	const NEON_AUDIT_FILE      = 'aq-neon-audit.log.php';
	const NEON_AUDIT_MAX_BYTES = 262144;

	/** Optional override path for the durable Neon audit log (used by tests; '' disables writes). */
	public static $neon_audit_path = null;

	/** One authenticated GitHub API GET. Returns [ http status (0 = unreachable), decoded body array ]. The token is only ever put in the request header. */
	private static function neon_github( $path, $token ) {
		$res = wp_remote_get( 'https://api.github.com' . $path, [
			'timeout'     => 5,
			'redirection' => 0,
			'headers'     => [
				'Authorization'        => 'Bearer ' . $token,
				'Accept'               => 'application/vnd.github+json',
				'X-GitHub-Api-Version' => '2022-11-28',
				'User-Agent'           => 'artaquest-vault',
			],
		] );
		if ( is_wp_error( $res ) ) { return [ 0, [] ]; }
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return [ (int) wp_remote_retrieve_response_code( $res ), is_array( $body ) ? $body : [] ];
	}

	/** The Authorization: Bearer value ('' when absent). Only this header: no second, quieter way in. */
	private static function neon_bearer() {
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) && preg_match( '/^Bearer\s+(\S+)$/i', (string) $_SERVER['HTTP_AUTHORIZATION'], $m ) ) {
			return $m[1];
		}
		return '';
	}

	/** Append one durable audit line (timestamp, result, IP, GitHub login — never tokens or passwords). Best-effort: never breaks the route. */
	private static function neon_audit_write( $result, $ip, $login ) {
		if ( self::$neon_audit_path === '' ) { return; }
		$path = is_string( self::$neon_audit_path )
			? self::$neon_audit_path
			: ( defined( 'WP_CONTENT_DIR' ) ? rtrim( WP_CONTENT_DIR, '/\\' ) . '/' . self::NEON_AUDIT_FILE : '' );
		if ( $path === '' ) { return; }
		$clean = static function ( $s ) {
			return preg_replace( '/[\x00-\x1f\x7f]+/', ' ', trim( (string) $s ) );
		};
		$line = gmdate( 'c' ) . ' secret/neon ' . $clean( $result ) . ' ip=' . $clean( $ip ) . ' github=' . $clean( $login ) . "\n";
		try {
			$fh = @fopen( $path, 'ab' );
			if ( ! $fh ) { return; }
			if ( @flock( $fh, LOCK_EX ) ) {
				$st = @fstat( $fh );
				if ( is_array( $st ) && (int) $st['size'] >= self::NEON_AUDIT_MAX_BYTES ) {
					clearstatcache( true, $path );
					$cur = @stat( $path );
					$need_new = true;
					if ( is_array( $cur ) && $cur['ino'] === $st['ino'] && $cur['dev'] === $st['dev'] ) {
						$rotated = ( substr( $path, -4 ) === '.php' ) ? substr( $path, 0, -4 ) . '.1.php' : $path . '.1';
						$need_new = @rename( $path, $rotated );
					}
					if ( $need_new ) {
						$nfh = @fopen( $path, 'ab' );
						if ( $nfh ) {
							if ( @flock( $nfh, LOCK_EX ) ) {
								$nst = @fstat( $nfh );
								if ( is_array( $nst ) && (int) $nst['size'] === 0 ) {
									@fwrite( $nfh, "<?php exit; ?>\n" );
									@chmod( $path, 0600 );
								}
								@fwrite( $nfh, $line );
								@flock( $nfh, LOCK_UN );
							}
							@fclose( $nfh );
						}
					} else {
						@fwrite( $fh, $line );
					}
				} else {
					if ( is_array( $st ) && (int) $st['size'] === 0 ) {
						@fwrite( $fh, "<?php exit; ?>\n" );
						@chmod( $path, 0600 );
					}
					@fwrite( $fh, $line );
				}
				@flock( $fh, LOCK_UN );
			}
			@fclose( $fh );
		} catch ( \Throwable $e ) {
			// Best-effort audit log: never break the route or alter its response.
		}
	}

	/**
	 * Take one slot of the overall (not per-IP) hourly budget for secret/neon. True when the budget of
	 * $limit is already spent. Atomic as far as WordPress allows: an object-cache increment when there
	 * is an external object cache, otherwise read-then-write under the same DB lock Rest::throttle uses.
	 * If the lock cannot be had, refuse (fail closed).
	 */
	private static function neon_global_take( $limit = 20 ) {
		$w   = HOUR_IN_SECONDS;
		$g   = 'aq_neon_g_' . (int) floor( time() / $w );
		$lim = (int) $limit;
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $g, 0, 'aq_rl', $w );
			$n = wp_cache_incr( $g, 1, 'aq_rl' );
			if ( false !== $n ) { return (int) $n > $lim; }
		}
		if ( ! class_exists( '\AQ\Economy' ) ) { return true; }
		$lock = 'rl_' . $g;
		$got  = false;
		for ( $i = 0; $i < 8 && ! $got; $i++ ) {
			$got = Economy::acquire_lock( $lock, 10 );
			if ( ! $got ) { usleep( 25000 ); }
		}
		if ( ! $got ) { return true; }
		try {
			$n = get_transient( $g );
			if ( false === $n ) { set_transient( $g, 1, $w ); return 1 > $lim; }
			$n = (int) $n;
			if ( $n >= $lim ) { return true; }
			if ( function_exists( 'update_option' ) ) { update_option( '_transient_' . $g, $n + 1, false ); }
			else { set_transient( $g, $n + 1, $w ); }
			return false;
		} finally {
			Economy::release_lock( $lock );
		}
	}

	/**
	 * Serve ONLY the six Neon Google logins, to a caller holding a GitHub token whose user is on the
	 * allowlist (NEON_GITHUB_LOGINS, default artafather and ArtaCEO) AND has write/admin on ArtaQuest/artasite.
	 * HTTPS required; Cache-Control: no-store; 5 requests/hour/IP (every attempt) and 20/hour overall
	 * (only requests carrying a shape-valid token, so token-less traffic cannot lock the owner out); every attempt is
	 * audited (result, ip, GitHub login — never the token or a password). 401 no token, 403 bad token /
	 * not allowed / insecure, 404 when no Neon login is stored, 429 rate limited, 503 GitHub unreachable.
	 * Body: { neons: { A: { email, password }, … } } — only the letters whose pair is stored.
	 */
	public static function rest_neon( $req ) {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
		$login = '-';
		$audit = function ( $result ) use ( $ip, &$login ) {
			if ( class_exists( '\\AQ\\Watchdog' ) ) { Watchdog::note( "secret/neon {$result} ip={$ip} github={$login}" ); }
			self::neon_audit_write( $result, $ip, $login );
		};
		$reply = function ( $body, $status ) {
			$res = new \WP_REST_Response( $body, $status );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		};

		$https = is_ssl() || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) === 'https' );
		if ( ! $https ) {
			$audit( 'fail:insecure' );
			return $reply( [ 'error' => 'https_required', 'message' => 'HTTPS is required.' ], 403 );
		}

		// Per-IP limit before anything else: every attempt (good or bad) costs a slot, so one address
		// cannot hammer the route. The overall budget is taken only AFTER the token is present and
		// shape-valid, so requests with no or junk token cannot spend it and lock the owner out.
		if ( Rest::throttle( 'secret_neon', 5, HOUR_IN_SECONDS ) ) {
			$audit( 'fail:rate' );
			return $reply( [ 'error' => 'rate_limited', 'message' => 'Too many requests.' ], 429 );
		}

		$token = self::neon_bearer();
		if ( $token === '' ) {
			$audit( 'fail:no-token' );
			return $reply( [ 'error' => 'unauthorized', 'message' => 'Missing GitHub token.' ], 401 );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{20,255}$/', $token ) ) { // not even shaped like a GitHub token: no outbound call
			$audit( 'fail:bad-token' );
			return $reply( [ 'error' => 'forbidden', 'message' => 'Not allowed.' ], 403 );
		}

		if ( self::neon_global_take( 20 ) ) {
			$audit( 'fail:rate-global' );
			return $reply( [ 'error' => 'rate_limited', 'message' => 'Too many requests.' ], 429 );
		}

		// Who does GitHub say this token belongs to?
		[ $code, $user ] = self::neon_github( '/user', $token );
		if ( $code === 0 ) {
			$audit( 'fail:github-unreachable' );
			return $reply( [ 'error' => 'github_unavailable', 'message' => 'GitHub could not be reached.' ], 503 );
		}
		$who = isset( $user['login'] ) && is_string( $user['login'] ) ? strtolower( $user['login'] ) : '';
		if ( $code !== 200 || ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,38})$/', $who ) ) {
			$audit( 'fail:bad-token' );
			return $reply( [ 'error' => 'forbidden', 'message' => 'Not allowed.' ], 403 );
		}
		$login = $who;

		// Allowlist: NEON_GITHUB_LOGINS (comma/space separated) or, when unset, artafather and ArtaCEO.
		$list    = (string) Secrets::get( 'NEON_GITHUB_LOGINS' );
		$allowed = array_values( array_filter( array_map( 'strtolower', preg_split( '/[\s,]+/', $list ) ?: [] ) ) );
		if ( ! $allowed ) { $allowed = [ 'artafather', 'artaceo' ]; }
		if ( ! in_array( $who, $allowed, true ) ) {
			$audit( 'fail:not-allowlisted' );
			return $reply( [ 'error' => 'forbidden', 'message' => 'Not allowed.' ], 403 );
		}

		// And that user must be able to push to the repository. Decided on the legacy permission field
		// only (it already maps maintain to write); role_name is not consulted, so no custom role can match.
		[ $pcode, $perm ] = self::neon_github( '/repos/' . self::NEON_REPO . '/collaborators/' . rawurlencode( $who ) . '/permission', $token );
		$level = isset( $perm['permission'] ) && is_string( $perm['permission'] ) ? $perm['permission'] : '';
		if ( $pcode !== 200 || ! in_array( $level, [ 'admin', 'write' ], true ) ) {
			$audit( 'fail:no-repo-access' );
			return $reply( [ 'error' => 'forbidden', 'message' => 'Not allowed.' ], 403 );
		}

		// The secrets themselves: match each stored pair to its Neon letter by email.
		// Neon A is resolved from NEON_GOOGLE_U1_EMAIL and stays paired with NEON_GOOGLE_U1_PASSWORD.
		$emails  = self::neon_emails();
		$byemail = array_change_key_case( array_flip( $emails ), CASE_LOWER );
		$neons   = [];
		for ( $i = 0; $i < self::NEON_SLOTS; $i++ ) {
			$email  = trim( (string) Secrets::get( "NEON_GOOGLE_U{$i}_EMAIL" ) );
			$pass   = (string) Secrets::get( "NEON_GOOGLE_U{$i}_PASSWORD" );
			$letter = $byemail[ strtolower( $email ) ] ?? '';
			if ( $letter === '' || $pass === '' ) { continue; }
			if ( $letter === 'A' && $i !== 1 ) { continue; }
			$neons[ $letter ] = [ 'email' => $emails[ $letter ], 'password' => $pass ];
		}
		if ( ! $neons ) {
			$audit( 'fail:unset' );
			return $reply( [ 'error' => 'not_found', 'message' => 'The Neon logins are not configured.' ], 404 );
		}
		ksort( $neons );

		$audit( 'ok n=' . count( $neons ) );
		return $reply( [ 'neons' => $neons ], 200 );
	}

	// ── Neon password read from wp-admin (AQ Security, Neon login rows only) ──
	//
	// Managers (AI agents driving a browser, logged in to wp-admin as an administrator) need the Neon
	// Google passwords to sign the Neons back in. For the six NEON_GOOGLE_U0..U5 _PASSWORD rows ONLY,
	// the AQ Security page offers Copy and Reveal buttons that POST here (admin-ajax) and get the
	// plaintext back in the JSON response. Every other secret stays write-only on the page. The value
	// is never rendered into the page HTML, never put in a URL, and never written to a log.

	const NEON_READ_ACTION = 'aq_vault_neon_read';
	const NEON_READ_LIMIT  = 30; // reads per hour per user

	/** Exact email rows NEON_GOOGLE_U0_EMAIL … NEON_GOOGLE_U5_EMAIL. */
	public static function is_neon_email_row( $name ) {
		return is_string( $name ) && (bool) preg_match( '/\ANEON_GOOGLE_U[0-5]_EMAIL\z/', $name );
	}

	/**
	 * The (non-secret) Google account email paired with one Neon email or password row, for display on
	 * the administrator-only AQ Security page. Reads ONLY the six exact email names, never a password.
	 * Returns '' for any other row, for a missing email, or when the stored value is not an email address
	 * (for example if a password was entered in the wrong field).
	 */
	public static function neon_display_email( $name ) {
		if ( ! is_string( $name ) || ! preg_match( '/\ANEON_GOOGLE_U([0-5])_(EMAIL|PASSWORD)\z/', $name, $m ) ) { return ''; }
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) { return ''; }
		$email = trim( (string) Secrets::get( 'NEON_GOOGLE_U' . $m[1] . '_EMAIL' ) );
		if ( $email === '' || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) { return ''; }
		return $email;
	}

	/** Neon letter for an email (A from AQ Security, B–F fixed), or ''. Never matches the retired Neon A address. */
	public static function neon_letter_for_email( $email ) {
		$target = strtolower( trim( (string) $email ) );
		if ( '' === $target ) { return ''; }
		foreach ( self::neon_emails() as $letter => $known ) {
			if ( $target === strtolower( $known ) ) { return (string) $letter; }
		}
		return '';
	}

	/** True only for NEON_GOOGLE_U0_PASSWORD … NEON_GOOGLE_U5_PASSWORD (exact, canonical names). */
	public static function is_neon_password_row( $name ) {
		return is_string( $name ) && (bool) preg_match( '/^NEON_GOOGLE_U[0-5]_PASSWORD$/', $name );
	}

	/**
	 * Decide one read. Pure apart from the rate-limit counter, the audit log and the vault read, so the
	 * tests can drive it directly. $in: method, logged_in, can_manage, user_id, user_login, nonce,
	 * nonce_ok (result of wp_verify_nonce), name, purpose (copy|reveal), ip.
	 * Returns [ http status, body array ]. Every attempt by a logged-in administrator is audited
	 * (user, row name, purpose, result, IP — never the value).
	 */
	public static function neon_read_decide( array $in ) {
		$method = strtoupper( (string) ( $in['method'] ?? '' ) );
		if ( 'POST' !== $method ) {
			return [ 405, [ 'success' => false, 'data' => [ 'error' => 'method_not_allowed' ] ] ];
		}
		if ( empty( $in['logged_in'] ) || empty( $in['can_manage'] ) ) {
			return [ 403, [ 'success' => false, 'data' => [ 'error' => 'forbidden' ] ] ];
		}
		$uid     = (int) ( $in['user_id'] ?? 0 );
		$login   = (string) ( $in['user_login'] ?? '' );
		$ip      = (string) ( $in['ip'] ?? '0' );
		$raw     = is_string( $in['name'] ?? null ) ? (string) $in['name'] : '';
		$purpose = in_array( $in['purpose'] ?? '', [ 'copy', 'reveal' ], true ) ? (string) $in['purpose'] : 'read';
		// Audit names: keep only a short, safe form so a crafted name cannot forge log lines.
		$safe    = substr( preg_replace( '/[^A-Za-z0-9_]/', '', $raw ), 0, 64 );
		$audit   = function ( $result ) use ( $login, $uid, $safe, $purpose, $ip ) {
			$row  = $safe !== '' ? $safe : '-';
			$line = "aq-security neon-read {$result} row={$row} purpose={$purpose} user={$login}#{$uid} ip={$ip}";
			if ( class_exists( '\\AQ\\Watchdog' ) ) { Watchdog::note( $line ); }
			self::neon_audit_write( "admin {$result} row={$row} purpose={$purpose} user={$login}#{$uid}", $ip, '-' );
		};

		$nonce = is_string( $in['nonce'] ?? null ) ? (string) $in['nonce'] : '';
		if ( $nonce === '' || empty( $in['nonce_ok'] ) ) {
			$audit( 'fail:bad-nonce' );
			return [ 403, [ 'success' => false, 'data' => [ 'error' => 'bad_nonce' ] ] ];
		}
		if ( ! self::is_neon_password_row( $raw ) ) {
			$audit( 'fail:not-neon-password' );
			return [ 403, [ 'success' => false, 'data' => [ 'error' => 'not_readable', 'message' => 'Only the Neon Google password rows can be read here.' ] ] ];
		}
		if ( self::neon_read_take( $uid ) ) {
			$audit( 'fail:rate' );
			return [ 429, [ 'success' => false, 'data' => [ 'error' => 'rate_limited', 'message' => 'Too many reads this hour.' ] ] ];
		}
		$value = (string) Secrets::get( $raw );
		if ( $value === '' ) {
			$audit( 'fail:unset' );
			return [ 404, [ 'success' => false, 'data' => [ 'error' => 'not_found' ] ] ];
		}
		$audit( 'ok' );
		return [ 200, [ 'success' => true, 'data' => [ 'name' => $raw, 'value' => $value ] ] ];
	}

	/** Count one read against the per-user hourly budget. True when the budget is already spent. */
	private static function neon_read_take( $uid ) {
		$w = HOUR_IN_SECONDS;
		$k = 'aq_neon_rd_' . (int) $uid . '_' . (int) floor( time() / $w );
		$n = get_transient( $k );
		if ( false === $n ) { set_transient( $k, 1, $w ); return 1 > self::NEON_READ_LIMIT; }
		$n = (int) $n;
		if ( $n >= self::NEON_READ_LIMIT ) { return true; }
		set_transient( $k, $n + 1, $w );
		return false;
	}

	/** admin-ajax entry point (wp_ajax_aq_vault_neon_read; no nopriv hook, so logged-out callers get 0). */
	public static function ajax_neon_read() {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'Pragma: no-cache' );
		}
		$user  = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? (string) wp_unslash( $_POST['nonce'] ) : '';
		[ $status, $body ] = self::neon_read_decide( [
			'method'     => $_SERVER['REQUEST_METHOD'] ?? '',
			'logged_in'  => is_user_logged_in(),
			'can_manage' => current_user_can( 'manage_options' ),
			'user_id'    => get_current_user_id(),
			'user_login' => $user && isset( $user->user_login ) ? (string) $user->user_login : '',
			'nonce'      => $nonce,
			'nonce_ok'   => $nonce !== '' && (bool) wp_verify_nonce( $nonce, self::NEON_READ_ACTION ),
			'name'       => isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? (string) wp_unslash( $_POST['name'] ) : '',
			'purpose'    => isset( $_POST['purpose'] ) && is_string( $_POST['purpose'] ) ? (string) $_POST['purpose'] : '',
			'ip'         => isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '0',
		] );
		wp_send_json( $body, $status );
	}

	// ── wp-admin page (operators only) ──────────────────────────────────────

	public static function admin_menu() {
		add_menu_page(
			'ArtaQuest Security', 'AQ Security', 'manage_options', 'aq-security',
			[ self::class, 'render_page' ], 'dashicons-shield', 59
		);
	}

	/** Handle the page's POST actions (nonce + capability checked), then redirect back. */
	public static function handle_actions() {
		if ( empty( $_POST['aq_vault_action'] ) || ! current_user_can( 'manage_options' ) ) { return; }
		check_admin_referer( 'aq_vault' );
		$action = sanitize_key( (string) $_POST['aq_vault_action'] );
		$raw    = (string) wp_unslash( $_POST['name'] ?? '' );
		$name   = strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '', $raw ) );
		$ret_f  = isset( $_POST['aq_return_filter'] ) ? sanitize_key( (string) wp_unslash( $_POST['aq_return_filter'] ) ) : '';
		$ret_q  = isset( $_POST['aq_return_q'] ) ? substr( trim( sanitize_text_field( (string) wp_unslash( $_POST['aq_return_q'] ) ) ), 0, 80 ) : '';
		$msg    = '';
		$extra  = [];
		$anchor = '';
		if ( $name === '' && ! in_array( $action, [ 'set', 'rebaseline', 'replant', 'runcheck', 'testalert', 'forget_unused' ], true ) ) { return; }
		$who = wp_get_current_user()->user_login;
		switch ( $action ) {
			case 'set': // set / rotate — value is read raw (secrets may contain anything) and never logged
				$is_custom = ! empty( $_POST['aq_custom_add'] );
				$v         = VaultUx::validate_key_name( $raw, self::meta() );
				if ( ! $v['ok'] ) {
					$msg = $v['error'] === 'duplicate_name' ? 'duplicate_name:' . $v['suggestion'] : $v['error'];
					if ( $v['name'] !== '' ) {
						$extra['aq_bad_name'] = substr( $v['name'], 0, 160 );
					} elseif ( trim( $raw ) !== '' ) {
						$extra['aq_bad_name'] = substr( trim( $raw ), 0, 160 );
					}
					$anchor = $is_custom ? '#aq-add-secret' : '';
					break;
				}
				$name = $v['canonical'];
				if ( $is_custom && $v['in_vault'] && empty( $_POST['aq_confirm_overwrite'] ) ) {
					$msg                  = 'exists:' . $name;
					$extra['aq_bad_name'] = $name;
					$anchor               = '#aq-add-secret';
					break;
				}
				$value = (string) wp_unslash( $_POST['value'] ?? '' );
				if ( 'MCP_NEON_TOKEN_HASHES' === $name && '' !== $value && class_exists( '\AQ\Mcp' ) && method_exists( '\AQ\Mcp', 'validate_token_hashes' ) ) {
					$hv = Mcp::validate_token_hashes( $value, Secrets::get( 'MCP_NEON_TOKEN_HASHES' ) );
					if ( empty( $hv['ok'] ) ) {
						$msg    = ( 'partial_hashes' === ( $hv['code'] ?? '' ) ? 'partial_hashes:' : 'invalid_hashes:' ) . $name;
						$anchor = '#aq-row-' . $name;
						break;
					}
				}
				$msg = $value === '' ? 'empty:' . $name
					: ( self::set( $name, $value ) ? 'rotated:' . $name : 'fail:' . $name );
				if ( strpos( $msg, 'rotated' ) === 0 ) { Watchdog::note( "Secret {$name} rotated via wp-admin by " . wp_get_current_user()->user_login ); }
				$anchor = '#aq-row-' . $name;
				break;
			case 'import': // copy the live env/constant value into the vault so rotation tracking starts
				$cur = Secrets::get( $name );
				$msg = $cur === '' ? 'empty:' . $name
					: ( self::set( $name, $cur ) ? 'imported:' . $name : 'fail:' . $name );
				$anchor = '#aq-row-' . $name;
				break;
			case 'forget':
				self::forget( $name );
				Watchdog::accept_vault_change( "Secret {$name} forgotten via wp-admin by {$who}" );
				$msg = 'forgot:' . $name;
				break;
			case 'forget_unused': // one click: every row NO code reads (RETIRED, or an old name shadowed by its new one)
				$gone = self::forget_unused();
				if ( $gone ) { Watchdog::accept_vault_change( 'Vault: forgot ' . count( $gone ) . " unused secret(s) via wp-admin by {$who} — " . implode( ', ', $gone ) ); }
				$msg = 'forgot ' . count( $gone ) . ' unused';
				break;
			case 'compromised':
				self::mark_compromised( $name, true );
				$msg    = 'flagged:' . $name;
				$anchor = '#aq-row-' . $name;
				break;
			case 'clearflag':
				self::mark_compromised( $name, false );
				$msg    = 'unflagged:' . $name;
				$anchor = '#aq-row-' . $name;
				break;
			case 'rebaseline': Watchdog::rebaseline(); $msg = 'rebaselined'; $anchor = '#aq-watchdog'; break;
			case 'replant':    Watchdog::plant_traps( true ); $msg = 'replanted'; $anchor = '#aq-watchdog'; break;
			case 'runcheck':   Watchdog::run(); $msg = 'checked'; $anchor = '#aq-watchdog'; break;
			case 'testalert':  $msg = 'test alert sent to ' . Watchdog::send_test(); $anchor = '#aq-watchdog'; break;
		}
		$qargs = [ 'page' => 'aq-security', 'aq_msg' => rawurlencode( $msg ) ];
		if ( $ret_f !== '' && $ret_f !== 'all' ) { $qargs['aq_filter'] = $ret_f; }
		if ( $ret_q !== '' ) { $qargs['aq_q'] = rawurlencode( $ret_q ); }
		foreach ( $extra as $ek => $ev ) { $qargs[ $ek ] = rawurlencode( $ev ); }
		wp_safe_redirect( add_query_arg( $qargs, admin_url( 'admin.php' ) ) . $anchor );
		exit;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$meta = self::meta();
		$now  = time();
		$t    = self::tally( $meta, $now );
		$wd   = Watchdog::summary();
		VaultUx::render_page( $meta, $t, $wd, $now, self::available(), Secrets::has( 'FLAG_ALLOW_PASSWORD_LOGIN' ) );
	}
}
