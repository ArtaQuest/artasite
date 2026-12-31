<?php
/**
 * AQ Security UI/UX upgrade (#454) — key-name validation (including duplicated concatenated keys),
 * consistent status badges, attention item explanations, human-readable typed notices, and HTML
 * rendering safety (never leaking secret values).
 *
 * No WordPress: a temp WP_CONTENT_DIR, real SecretRegistry + Vault + Secrets + VaultUx, stub WP helpers.
 * Run: php wp-content/plugins/aquest/tools/test-vault-ux.php — exits non-zero on any failure.
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'AUTH_KEY', str_repeat( 'K', 64 ) );
	define( 'AUTH_SALT', str_repeat( 'S', 64 ) );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/aq-vault-ux-test-' . getmypid() );
	@mkdir( WP_CONTENT_DIR );

	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_js( $s ) { return addslashes( (string) $s ); }
	function wp_unslash( $s ) { return is_string( $s ) ? stripslashes( $s ) : $s; }
	function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		$html = '<input type="hidden" name="' . esc_attr( $name ) . '" value="test-nonce">';
		if ( $display ) { echo $html; }
		return $html;
	}
	function human_time_diff( $from, $to = 0 ) {
		$to = $to ?: time();
		$d  = max( 1, (int) abs( $to - $from ) );
		return $d < 3600 ? (int) round( $d / 60 ) . ' mins' : (int) round( $d / 3600 ) . ' hours';
	}
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
	function wp_create_nonce( $a = -1 ) { return 'nonce-for-' . $a; }
	$GLOBALS['aq_transients'] = [];
	function get_transient( $k ) { return $GLOBALS['aq_transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['aq_transients'][ $k ] = $v; return true; }
	$GLOBALS['aq_test_admin'] = true;
	function current_user_can( $cap ) { return $cap === 'manage_options' && ! empty( $GLOBALS['aq_test_admin'] ); }
	// Simulate an untracked wp-config constant (active, not in vault).
	define( 'ARTA_RELAY_SECRET', 'untracked-relay-secret-value-9999' );
}
namespace AQ {
	final class Watchdog {
		public static $log = [];
		public static function accept_vault_change( $why ) { self::$log[] = $why; }
		public static function note( $l ) { self::$log[] = $l; }
		public static function render_status() { echo '<section id="aq-watchdog-stub">Watchdog stub</section>'; }
	}
	require __DIR__ . '/../src/SecretRegistry.php';
	require __DIR__ . '/../src/Vault.php';
	require __DIR__ . '/../src/Secrets.php';
	require __DIR__ . '/../src/VaultUx.php';

	$fail = 0;
	$ok = function ( $c, $m ) use ( &$fail ) {
		echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n";
		if ( ! $c ) { $fail++; }
	};

	// Seed a temp vault with a known key, a compromised key, a retired key, and a pre-existing doubled key.
	$sentinel_secret = 'SUPER_SECRET_SENTINEL_VALUE_NEVER_RENDER_987654';
	Vault::set( 'STRIPE_SECRET_KEY', $sentinel_secret );
	Vault::set( 'MAIL_TITAN_PASSWORD', 'titan-secret-sentinel-123456' );
	Vault::mark_compromised( 'MAIL_TITAN_PASSWORD', true );
	Vault::set( 'HF_TOKEN', 'retired-sentinel-value' );
	Vault::set( 'CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID', 'bad-doubled-value-xyz' );

	$meta  = Vault::meta();
	$now   = time();
	$tally = Vault::tally( $meta, $now );

	// ── 1. Key-name validation ──────────────────────────────────────────────
	$v_empty = VaultUx::validate_key_name( '   ', $meta );
	$ok( ! $v_empty['ok'] && $v_empty['error'] === 'empty', 'rejects empty/whitespace key name' );

	$v_bad_chars = VaultUx::validate_key_name( 'STRIPE-SECRET KEY!', $meta );
	$ok( ! $v_bad_chars['ok'] && $v_bad_chars['error'] === 'invalid_chars', 'rejects invalid characters instead of silently stripping them' );

	$v_digit_start = VaultUx::validate_key_name( '9_BAD_KEY', $meta );
	$ok( ! $v_digit_start['ok'] && $v_digit_start['error'] === 'invalid_chars', 'rejects key name starting with a digit' );

	$v_doubled = VaultUx::validate_key_name( 'CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID', $meta );
	$ok( ! $v_doubled['ok'] && $v_doubled['error'] === 'duplicate_name' && $v_doubled['suggestion'] === 'CAST_RELAY_OPS_AZ_CLIENT_ID',
		'catches back-to-back concatenated duplicate key CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID and suggests single name' );

	$v_doubled_sep = VaultUx::validate_key_name( 'STRIPE_SECRET_KEY_STRIPE_SECRET_KEY', $meta );
	$ok( ! $v_doubled_sep['ok'] && $v_doubled_sep['error'] === 'duplicate_name' && $v_doubled_sep['suggestion'] === 'STRIPE_SECRET_KEY',
		'catches underscore-joined duplicate key STRIPE_SECRET_KEY_STRIPE_SECRET_KEY' );

	$v_doubled_embed = VaultUx::validate_key_name( 'PREFIX_MAIL_TITAN_PASSWORD_MAIL_TITAN_PASSWORD', $meta );
	$ok( ! $v_doubled_embed['ok'] && $v_doubled_embed['error'] === 'duplicate_name' && $v_doubled_embed['suggestion'] === 'MAIL_TITAN_PASSWORD',
		'catches known key name appearing twice inside a longer input' );

	$v_long = VaultUx::validate_key_name( 'A' . str_repeat( 'B', 130 ), $meta );
	$ok( ! $v_long['ok'] && $v_long['error'] === 'too_long', 'rejects key name longer than 128 chars' );

	$v_known_existing = VaultUx::validate_key_name( '  stripe_secret_key  ', $meta );
	$ok( $v_known_existing['ok'] && $v_known_existing['canonical'] === 'STRIPE_SECRET_KEY' && $v_known_existing['is_known'] && $v_known_existing['in_vault'],
		'accepts valid known key (trimmed + uppercased) and detects existing vault entry' );
	$ok( count( $v_known_existing['warnings'] ) >= 1 && strpos( implode( ' ', $v_known_existing['warnings'] ), 'overwrite' ) !== false,
		'warns when key already exists in vault' );

	$v_alias = VaultUx::validate_key_name( 'AQ_CF_API_TOKEN', $meta );
	$ok( $v_alias['ok'] && $v_alias['canonical'] === 'CLOUDFLARE_API_TOKEN' && $v_alias['is_known'],
		'resolves alias to canonical name' );
	$ok( strpos( implode( ' ', $v_alias['warnings'] ), 'CLOUDFLARE_API_TOKEN' ) !== false,
		'warns when input is an old alias' );

	$v_custom = VaultUx::validate_key_name( 'MY_CUSTOM_INTEGRATION_KEY', $meta );
	$ok( $v_custom['ok'] && ! $v_custom['is_known'] && ! $v_custom['exists'],
		'accepts well-formed custom key name' );
	$ok( strpos( implode( ' ', $v_custom['warnings'] ), 'Custom key' ) !== false,
		'warns when key is not in SecretRegistry' );

	$v_untracked = VaultUx::validate_key_name( 'ARTA_RELAY_SECRET', $meta );
	$ok( $v_untracked['ok'] && $v_untracked['exists'] && ! $v_untracked['in_vault'],
		'detects untracked key (set via wp-config, not in vault)' );

	// Every registered key in SecretRegistry::KEYS must pass validation with ok=true (zero false positives).
	$reg_fail = [];
	foreach ( array_keys( SecretRegistry::KEYS ) as $k ) {
		$rv = VaultUx::validate_key_name( $k, $meta );
		if ( ! $rv['ok'] ) { $reg_fail[] = $k . ':' . $rv['error']; }
	}
	$ok( $reg_fail === [], 'every registered key in SecretRegistry::KEYS passes validation' . ( $reg_fail ? ' (' . implode( ', ', $reg_fail ) . ')' : '' ) );

	// ── 2. Consistent status badges ─────────────────────────────────────────
	$st_set = VaultUx::row_status( $meta['STRIPE_SECRET_KEY'] );
	$ok( $st_set['code'] === 'set' && $st_set['label'] === 'Set' && $st_set['tone'] === 'ok' && ! $st_set['attention'],
		'in-vault key gets Set status badge' );

	$st_comp = VaultUx::row_status( $meta['MAIL_TITAN_PASSWORD'] );
	$ok( $st_comp['code'] === 'compromised' && $st_comp['label'] === 'Compromised' && $st_comp['tone'] === 'bad' && $st_comp['attention'],
		'compromised key gets Compromised badge with attention=true' );

	$st_untracked = VaultUx::row_status( $meta['ARTA_RELAY_SECRET'] );
	$ok( $st_untracked['code'] === 'untracked' && $st_untracked['label'] === 'Untracked' && $st_untracked['tone'] === 'warn',
		'wp-config key not in vault gets Untracked badge' );

	$st_missing = VaultUx::row_status( $meta['STRIPE_WEBHOOK_SECRET'] );
	$ok( $st_missing['code'] === 'missing' && $st_missing['label'] === 'Missing' && $st_missing['tone'] === 'bad' && $st_missing['attention'],
		'unset required key gets Missing badge with attention=true' );

	$st_alt_missing = VaultUx::row_status( $meta['MAIL_ACS_CONNECTION'] );
	$ok( $st_alt_missing['code'] === 'missing' && $st_alt_missing['attention'],
		'uncovered either/or required pair gets Missing badge' );

	$st_opt = VaultUx::row_status( $meta['KAGGLE_API_KEY'] );
	$ok( $st_opt['code'] === 'optional' && $st_opt['label'] === 'Optional' && $st_opt['tone'] === 'mute' && ! $st_opt['attention'],
		'unset optional credential gets Optional badge' );

	$st_flag = VaultUx::row_status( $meta['FLAG_CASHOUT_FROZEN'] );
	$ok( $st_flag['code'] === 'unset' && $st_flag['label'] === 'Unset' && $st_flag['tone'] === 'mute' && ! $st_flag['attention'],
		'unset flag gets Unset badge' );

	$st_unused = VaultUx::row_status( $meta['HF_TOKEN'] );
	$ok( $st_unused['code'] === 'unused' && $st_unused['label'] === 'Unused' && $st_unused['tone'] === 'mute',
		'retired key gets Unused badge' );

	// ── 3. Attention items explanation ──────────────────────────────────────
	$wd = [ 'last_run' => $now - 600, 'traps_armed' => 3, 'traps_total' => 3, 'ledgers' => 4, 'crit_7d' => 2 ];
	$att = VaultUx::attention_items( $meta, $tally, $wd, true );
	$kinds = array_column( $att, 'kind' );
	$ok( in_array( 'missing', $kinds, true ), 'attention list includes missing required keys' );
	$ok( in_array( 'compromised', $kinds, true ), 'attention list includes compromised keys' );
	$ok( in_array( 'flag', $kinds, true ), 'attention list includes FLAG_ALLOW_PASSWORD_LOGIN when active' );
	$ok( in_array( 'watchdog', $kinds, true ), 'attention list includes critical watchdog alarms' );

	// ── 4. Human-readable, correctly-typed notices (allowlist only) ─────────
	$n_rot = VaultUx::format_notice( 'rotated:STRIPE_SECRET_KEY' );
	$ok( $n_rot && $n_rot['type'] === 'success' && strpos( $n_rot['text'], 'STRIPE_SECRET_KEY' ) !== false, 'rotated notice is success' );

	$n_empty = VaultUx::format_notice( 'empty:STRIPE_SECRET_KEY' );
	$ok( $n_empty && $n_empty['type'] === 'warning' && strpos( $n_empty['text'], 'empty' ) !== false, 'empty notice is warning (not success)' );

	$n_fail = VaultUx::format_notice( 'fail:STRIPE_SECRET_KEY' );
	$ok( $n_fail && $n_fail['type'] === 'error' && strpos( $n_fail['text'], 'failed' ) !== false, 'fail notice is error (not success)' );

	$n_dup = VaultUx::format_notice( 'duplicate_name:CAST_RELAY_OPS_AZ_CLIENT_ID' );
	$ok( $n_dup && $n_dup['type'] === 'error' && strpos( $n_dup['text'], 'CAST_RELAY_OPS_AZ_CLIENT_ID' ) !== false, 'duplicate_name notice is error with suggestion' );

	$n_inv = VaultUx::format_notice( 'invalid_chars', 'bad-key!' );
	$ok( $n_inv && $n_inv['type'] === 'error' && strpos( $n_inv['text'], 'bad-key!' ) !== false, 'invalid_chars notice is error' );

	$n_exists = VaultUx::format_notice( 'exists:STRIPE_SECRET_KEY' );
	$ok( $n_exists && $n_exists['type'] === 'warning' && strpos( $n_exists['text'], 'STRIPE_SECRET_KEY' ) !== false, 'exists notice is warning' );

	$n_unused = VaultUx::format_notice( 'forgot 3 unused' );
	$ok( $n_unused && $n_unused['type'] === 'success' && strpos( $n_unused['text'], '3 unused' ) !== false, 'forgot N unused notice parses cleanly' );

	$n_bogus = VaultUx::format_notice( 'arbitrary_injected_text:<b>bad</b>' );
	$ok( $n_bogus === null, 'unrecognized aq_msg is ignored (allowlist enforced)' );

	$n_bad_key_inject = VaultUx::format_notice( 'rotated:bad-key-with-spaces and tags' );
	$ok( $n_bad_key_inject === null, 'malformed key name in aq_msg is rejected' );

	// ── 5. Full page render: structure, progressive enhancement, zero secret leaks ──
	$_GET = [ 'aq_msg' => 'duplicate_name:CAST_RELAY_OPS_AZ_CLIENT_ID', 'aq_bad_name' => 'CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID' ];
	ob_start();
	VaultUx::render_page( $meta, $tally, $wd, $now, true, false );
	$html = ob_get_clean();

	$ok( strpos( $html, $sentinel_secret ) === false, 'rendered HTML NEVER contains vault secret value' );
	$ok( strpos( $html, 'titan-secret-sentinel-123456' ) === false, 'rendered HTML NEVER contains compromised secret value' );
	$ok( strpos( $html, 'untracked-relay-secret-value-9999' ) === false, 'rendered HTML NEVER contains untracked wp-config secret value' );
	$ok( strpos( $html, '…7654' ) !== false, 'rendered HTML keeps existing last-4 tail display' );
	$ok( strpos( $html, 'id="aq-search"' ) !== false, 'rendered HTML includes search input' );
	$ok( strpos( $html, 'data-filter="untracked"' ) !== false && strpos( $html, 'data-filter="attention"' ) !== false,
		'rendered HTML includes filter chips for untracked and needs attention' );
	$ok( strpos( $html, '<details class="aq-group-box"' ) !== false, 'rendered HTML uses collapsible <details> groups' );
	$ok( strpos( $html, '<details class="aq-edit-wrap"' ) !== false, 'rendered HTML uses non-destructive inline editor' );
	$ok( strpos( $html, '@media' ) !== false, 'rendered CSS includes responsive @media rules' );
	$ok( strpos( $html, ':focus-visible' ) !== false, 'rendered CSS includes visible :focus-visible styles' );
	$ok( strpos( $html, 'notice-error' ) !== false, 'error notice uses notice-error class' );

	// ── 6. Neon Google password Copy / Reveal (admin-ajax read, Neon password rows only) ──
	$neon_pw = 'neon-b-sentinel-pw-ZX81Q';
	Vault::set( 'NEON_GOOGLE_U2_EMAIL', 'support@artaquest.org' );
	Vault::set( 'NEON_GOOGLE_U2_PASSWORD', $neon_pw );
	Vault::set( 'NEON_GOOGLE_U4_PASSWORD', 'neon-e-sentinel-pw-77' );
	Watchdog::$log = [];
	Vault::$neon_audit_path = WP_CONTENT_DIR . '/neon-audit-test.log';
	$meta  = Vault::meta();
	$tally = Vault::tally( $meta, time() );
	ob_start();
	VaultUx::render_page( $meta, $tally, $wd, time(), true, false );
	$html = ob_get_clean();
	$ok( strpos( $html, $neon_pw ) === false && strpos( $html, 'neon-e-sentinel-pw-77' ) === false, 'rendered HTML never contains a Neon password' );
	$ok( substr_count( $html, '<div class="aq-neon-read"' ) === 2 && substr_count( $html, 'button-small aq-neon-copy"' ) === 2 && substr_count( $html, 'button-small aq-neon-reveal"' ) === 2, 'Copy and Reveal buttons render on the set Neon password rows only' );
	$ok( strpos( $html, 'aq-neon-read" data-name="NEON_GOOGLE_U2_PASSWORD"' ) !== false && strpos( $html, 'aq-neon-read" data-name="NEON_GOOGLE_U4_PASSWORD"' ) !== false, 'buttons carry the Neon password row names' );
	$ok( strpos( $html, 'aq-neon-read" data-name="NEON_GOOGLE_U2_EMAIL"' ) === false && strpos( $html, 'aq-neon-read" data-name="MAIL_TITAN_PASSWORD"' ) === false && strpos( $html, 'aq-neon-read" data-name="STRIPE_SECRET_KEY"' ) === false, 'no Copy/Reveal on email rows or any other secret' );
	$ok( strpos( $html, 'aq-neon-read" data-name="NEON_GOOGLE_U0_PASSWORD"' ) === false, 'unset Neon password rows get no buttons' );
	$ok( strpos( $html, 'id="aq-neon-read-cfg"' ) !== false && strpos( $html, 'nonce-for-aq_vault_neon_read' ) !== false, 'page carries the ajax endpoint config and nonce' );
	$ok( strpos( $html, 'write-only</strong> here' ) !== false && strpos( $html, 'The one exception: the six Neon Google password rows' ) !== false, 'lead text explains the Neon password exception' );

	$base = [ 'method' => 'POST', 'logged_in' => true, 'can_manage' => true, 'user_id' => 7, 'user_login' => 'artaceo', 'nonce' => 'good', 'nonce_ok' => true, 'name' => 'NEON_GOOGLE_U2_PASSWORD', 'purpose' => 'copy', 'ip' => '203.0.113.9' ];
	$call = function ( array $over ) use ( $base ) { return Vault::neon_read_decide( array_merge( $base, $over ) ); };
	$has  = function ( $body ) use ( $neon_pw ) { return strpos( json_encode( $body ), $neon_pw ) !== false; };

	[ $st, $b ] = $call( [] );
	$ok( $st === 200 && ( $b['data']['value'] ?? '' ) === $neon_pw, 'administrator with a valid nonce reads a Neon password (copy)' );
	[ $st, $b ] = $call( [ 'purpose' => 'reveal', 'name' => 'NEON_GOOGLE_U4_PASSWORD' ] );
	$ok( $st === 200 && ( $b['data']['value'] ?? '' ) === 'neon-e-sentinel-pw-77', 'administrator with a valid nonce reads a Neon password (reveal)' );

	[ $st, $b ] = $call( [ 'can_manage' => false ] );
	$ok( $st === 403 && ! $has( $b ), 'non-admin is refused (403) and gets no value' );
	[ $st, $b ] = $call( [ 'logged_in' => false, 'can_manage' => false ] );
	$ok( $st === 403 && ! $has( $b ), 'logged-out caller is refused' );
	[ $st, $b ] = $call( [ 'nonce' => '' ] );
	$ok( $st === 403 && ( $b['data']['error'] ?? '' ) === 'bad_nonce' && ! $has( $b ), 'missing nonce is refused' );
	[ $st, $b ] = $call( [ 'nonce' => 'bad', 'nonce_ok' => false ] );
	$ok( $st === 403 && ( $b['data']['error'] ?? '' ) === 'bad_nonce' && ! $has( $b ), 'invalid nonce is refused' );
	[ $st, $b ] = $call( [ 'method' => 'GET' ] );
	$ok( $st === 405 && ! $has( $b ), 'GET is refused (POST only)' );

	foreach ( [ 'MAIL_TITAN_PASSWORD', 'STRIPE_SECRET_KEY', 'NEON_GOOGLE_U2_EMAIL', 'NEON_GOOGLE_U6_PASSWORD', 'neon_google_u2_password', 'NEON_GOOGLE_U2_PASSWORD ', 'ARTA_RELAY_SECRET' ] as $other ) {
		[ $st, $b ] = $call( [ 'name' => $other ] );
		$enc = json_encode( $b );
		$ok( $st === 403 && ( $b['data']['error'] ?? '' ) === 'not_readable' && strpos( $enc, 'titan-secret' ) === false && strpos( $enc, $sentinel_secret ) === false && strpos( $enc, 'untracked-relay' ) === false && strpos( $enc, 'support@' ) === false,
			"non-Neon-password row is not readable: " . trim( $other ) );
	}
	[ $st, $b ] = $call( [ 'name' => 'NEON_GOOGLE_U1_PASSWORD' ] );
	$ok( $st === 404, 'unset Neon password row returns 404' );

	$log = implode( "\n", Watchdog::$log );
	$file_log = (string) @file_get_contents( Vault::$neon_audit_path );
	$ok( strpos( $log, 'aq-security neon-read ok row=NEON_GOOGLE_U2_PASSWORD purpose=copy user=artaceo#7 ip=203.0.113.9' ) !== false, 'audit log records a successful read (user, row, purpose, IP)' );
	$ok( strpos( $log, 'fail:bad-nonce' ) !== false && strpos( $log, 'fail:not-neon-password row=MAIL_TITAN_PASSWORD' ) !== false, 'audit log records refused reads' );
	$ok( strpos( $file_log, 'admin ok row=NEON_GOOGLE_U2_PASSWORD' ) !== false, 'durable Neon audit file records the read' );
	$ok( strpos( $log, $neon_pw ) === false && strpos( $file_log, $neon_pw ) === false && strpos( $log, 'neon-e-sentinel' ) === false && strpos( $file_log, 'neon-e-sentinel' ) === false, 'audit logs never contain a password' );

	// Rate limit: 30 reads per hour per user (user 7 already made some reads above).
	$GLOBALS['aq_transients'] = [];
	$codes = [];
	for ( $i = 0; $i < 31; $i++ ) { [ $st ] = $call( [] ); $codes[] = $st; }
	$ok( array_slice( $codes, 0, 30 ) === array_fill( 0, 30, 200 ) && $codes[30] === 429, 'rate limit: 30 reads per hour per user, the 31st is 429' );
	[ $st, $b ] = $call( [ 'user_id' => 8, 'user_login' => 'other-admin' ] );
	$ok( $st === 200, 'rate limit is per user' );
	$ok( strpos( implode( "\n", Watchdog::$log ), 'fail:rate' ) !== false, 'rate-limited read is audited' );

	// ── 7. Neon account emails shown next to the matching password rows ──
	$pair_letters = [ 0 => 'F', 1 => 'A', 2 => 'B', 3 => 'D', 4 => 'C', 5 => 'E' ];
	$pair_emails = [];
	$pair_passwords = [];
	foreach ( $pair_letters as $i => $letter ) {
		$pair_emails[ $i ]    = $letter === 'A' ? 'neon-a-replacement@example.test' : Vault::NEON_EMAILS[ $letter ];
		$pair_passwords[ $i ] = 'neon-pair-sentinel-password-' . $i . '-Q' . $i . 'Z' . $i;
		Vault::set( "NEON_GOOGLE_U{$i}_EMAIL", $pair_emails[ $i ] );
		Vault::set( "NEON_GOOGLE_U{$i}_PASSWORD", $pair_passwords[ $i ] );
	}
	$other_secrets = [
		'STRIPE_SECRET_KEY'       => $sentinel_secret,
		'MAIL_TITAN_PASSWORD'     => 'titan-secret-sentinel-123456',
		'CUSTOM_NEON_EMAIL'       => 'other-person@example.test',
		'NEON_GOOGLE_U6_EMAIL'    => 'outside-six@example.test',
		'NEON_GOOGLE_U6_PASSWORD' => 'outside-six-password-sentinel',
		'test_lowercase'          => 'unused',
	];
	unset( $other_secrets['test_lowercase'] );
	foreach ( $other_secrets as $k => $v ) { Vault::set( $k, $v ); }
	Vault::set( 'neon_google_u0_email', 'lowercase-custom@example.test' );

	$render_now = function () use ( $wd ) {
		$m = Vault::meta();
		ob_start();
		VaultUx::render_page( $m, Vault::tally( $m, time() ), $wd, time(), true, false );
		return ob_get_clean();
	};
	$row_of = function ( $page, $name ) {
		return preg_match( '/<tr id="aq-row-' . preg_quote( $name, '/' ) . '".*?<\/tr>/s', $page, $mm ) ? $mm[0] : '';
	};
	$page = $render_now();
	foreach ( $pair_emails as $i => $email ) {
		$pw_row = $row_of( $page, "NEON_GOOGLE_U{$i}_PASSWORD" );
		$em_row = $row_of( $page, "NEON_GOOGLE_U{$i}_EMAIL" );
		$found  = [];
		preg_match_all( '/class="aq-neon-email"[^>]*>([^<]*)</', $pw_row, $found );
		$box_pos   = strpos( $pw_row, '<div class="aq-neon-read"' );
		$label_pos = strpos( $pw_row, '<div class="aq-neon-account">Password for <strong class="aq-neon-email">' . $email . '</strong> (Neon ' . $pair_letters[ $i ] . ')</div>' );
		$copy_pos  = strpos( $pw_row, 'aq-neon-copy' );
		$ok( $found[1] === [ $email ] && $box_pos !== false && $label_pos !== false && $copy_pos !== false && $box_pos < $label_pos && $label_pos < $copy_pos
				&& substr_count( substr( $pw_row, (int) strpos( $pw_row, '<td' ) ), '@' ) === 1,
			"NEON_GOOGLE_U{$i}_PASSWORD shows its own full email and Neon letter next to Copy/Reveal" );
		$ok( strpos( $em_row, '<code class="aq-neon-email" title="Full email address">' . $email . '</code>' ) !== false
				&& strpos( $em_row, 'class="aq-tail"' ) === false && strpos( $em_row, 'aq-neon-copy' ) === false,
			"NEON_GOOGLE_U{$i}_EMAIL shows its full value without Copy/Reveal" );
	}
	$leaks = [];
	foreach ( array_merge( $pair_passwords, $other_secrets, [ 'untracked-relay-secret-value-9999', 'lowercase-custom@example.test' ] ) as $secret ) {
		if ( strpos( $page, $secret ) !== false ) { $leaks[] = 1; }
	}
	$ok( $leaks === [], 'rendered HTML contains no Neon password and no full value of any other secret' );
	foreach ( $other_secrets as $k => $v ) {
		$other_row = $row_of( $page, $k );
		$ok( strpos( $other_row, '<code class="aq-tail" title="Last 4 characters only">…' . substr( $v, -4 ) . '</code>' ) !== false
				&& strpos( $other_row, 'aq-neon-email' ) === false && Vault::neon_display_email( $k ) === '',
			"other secret stays masked: {$k}" );
	}
	$ok( strpos( $row_of( $page, 'NEON_GOOGLE_U0_PASSWORD' ), '…' . substr( $pair_passwords[0], -4 ) ) !== false, 'Neon password row itself still shows only its masked tail' );

	// Values set only in the environment are the same effective values the sign-in endpoint uses.
	Vault::forget( 'NEON_GOOGLE_U1_EMAIL' );
	putenv( 'NEON_GOOGLE_U1_EMAIL=env-account@example.test' );
	$page = $render_now();
	$ok( strpos( $row_of( $page, 'NEON_GOOGLE_U1_PASSWORD' ), 'Password for <strong class="aq-neon-email">env-account@example.test</strong> (Neon A)</div>' ) !== false
			&& strpos( $row_of( $page, 'NEON_GOOGLE_U1_EMAIL' ), 'env-account@example.test' ) !== false,
		'an email resolved from the environment is shown in full' );
	putenv( 'NEON_GOOGLE_U1_EMAIL' );

	// A missing email warns instead of borrowing another account's email.
	$page = $render_now();
	$u1 = $row_of( $page, 'NEON_GOOGLE_U1_PASSWORD' );
	$ok( strpos( $u1, 'unknown account' ) !== false && strpos( $u1, '@' ) === false, 'a password row without an email warns and shows no other email' );

	// A non-email value entered into an email field (e.g. a misplaced password) stays masked.
	Vault::set( 'NEON_GOOGLE_U1_EMAIL', 'misplaced-<script>-sentinel-5521' );
	$page = $render_now();
	$ok( strpos( $page, 'misplaced-<script>-sentinel-5521' ) === false && strpos( $page, 'misplaced-&lt;script&gt;-sentinel-5521' ) === false,
		'a non-email value stored in a Neon email field is not rendered in full' );
	Vault::set( 'NEON_GOOGLE_U1_EMAIL', $pair_emails[1] );

	// Emails are shown only to administrators.
	foreach ( $pair_emails as $i => $email ) { Vault::set( "NEON_GOOGLE_U{$i}_EMAIL", "private-admin-check-{$i}@example.test" ); }
	$GLOBALS['aq_test_admin'] = false;
	$page = $render_now();
	$ok( strpos( $page, 'private-admin-check-' ) === false, 'a non-administrator does not see the full Neon emails' );
	$GLOBALS['aq_test_admin'] = true;
	foreach ( $pair_emails as $i => $email ) { Vault::set( "NEON_GOOGLE_U{$i}_EMAIL", $email ); }

	$ok( strpos( json_encode( Watchdog::$log ), 'neon-pair-sentinel' ) === false && strpos( (string) @file_get_contents( Vault::$neon_audit_path ), 'neon-pair-sentinel' ) === false,
		'rendering account emails writes no password to the audit logs' );

	// The ajax wrapper sends no-store and the JSON status.
	$ok( strpos( file_get_contents( __DIR__ . '/../src/Vault.php' ), "header( 'Cache-Control: no-store" ) !== false, 'ajax read sends Cache-Control: no-store' );
	$ok( strpos( file_get_contents( __DIR__ . '/../aquest.php' ), "'wp_ajax_' . \\AQ\\Vault::NEON_READ_ACTION" ) !== false && strpos( file_get_contents( __DIR__ . '/../aquest.php' ), 'wp_ajax_nopriv_aq_vault_neon_read' ) === false, 'ajax action is registered for logged-in users only' );

	// Pre-existing malformed key can still be forgotten cleanly.
	$ok( Vault::forget( 'CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID' ) === true, 'existing malformed doubled key can still be forgotten' );

	@unlink( Vault::path() );
	@rmdir( WP_CONTENT_DIR );
	echo $fail ? "FAILED: $fail\n" : "vault ux: all assertions passed\n";
	exit( $fail ? 1 : 0 );
}
