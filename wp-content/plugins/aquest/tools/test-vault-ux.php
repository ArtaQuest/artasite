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

	// ── 6. AQ Security stays write-only; Neon Google logins are not on this page ──
	$ok( strpos( $html, 'write-only</strong> here' ) !== false, 'lead text says values are write-only' );
	$ok( strpos( $html, 'aq-neon-read' ) === false && strpos( $html, 'aq-neon-copy' ) === false && strpos( $html, 'aq-neon-reveal' ) === false, 'no Neon Copy/Reveal controls on the page' );
	$ok( strpos( $html, 'aq-row-NEON_GOOGLE_' ) === false && strpos( $html, 'data-group="neon-logins"' ) === false && strpos( $html, '>Neon logins<' ) === false, 'Neon Google login rows are not listed' );
	$ok( strpos( file_get_contents( __DIR__ . '/../aquest.php' ), 'ajax_neon_read' ) === false && strpos( file_get_contents( __DIR__ . '/../aquest.php' ), 'aq_vault_neon_read' ) === false, 'Neon password ajax action is not registered' );
	$ok( strpos( file_get_contents( __DIR__ . '/../src/Rest.php' ), 'secret/neon' ) === false, 'secret/neon route is gone' );
	$ok( strpos( file_get_contents( __DIR__ . '/../src/Rest.php' ), 'secret/titan' ) !== false, 'secret/titan route remains' );

	// Pre-existing malformed key can still be forgotten cleanly.
	$ok( Vault::forget( 'CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID' ) === true, 'existing malformed doubled key can still be forgotten' );

	@unlink( Vault::path() );
	@rmdir( WP_CONTENT_DIR );
	echo $fail ? "FAILED: $fail\n" : "vault ux: all assertions passed\n";
	exit( $fail ? 1 : 0 );
}
