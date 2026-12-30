<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * UI/UX presentation, key-name validation, status classification, attention breakdown,
 * and human-readable notices for wp-admin → AQ Security (issue #454).
 *
 * Strictly UI/UX only: never changes how secrets are stored, encrypted, resolved, or exposed,
 * and NEVER renders or echoes any secret value (only set/unset status and existing last-4 tail).
 * The Neon Google password rows get Copy / Reveal buttons, which fetch the value on request from
 * the audited admin-ajax read (Vault::ajax_neon_read); the page itself still never contains it.
 * The six paired Neon Google email addresses (not secret) are shown in full next to those buttons.
 */
final class VaultUx {

	/** All known secret names (registered, aliases, retired), sorted longest-first for duplicate detection. */
	public static function known_names() {
		static $names = null;
		if ( $names !== null ) { return $names; }
		$set = array_keys( SecretRegistry::KEYS );
		foreach ( SecretRegistry::ALIASES as $canon => $olds ) {
			$set[] = $canon;
			foreach ( $olds as $o ) { $set[] = $o; }
		}
		foreach ( array_keys( SecretRegistry::RETIRED ) as $r ) { $set[] = $r; }
		$set = array_values( array_unique( $set ) );
		usort( $set, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ) ?: strcmp( $a, $b ); } );
		return $names = $set;
	}

	/**
	 * Validate a secret key name before saving.
	 * Rejects invalid characters (no silent stripping), catches back-to-back or repeated pasted names
	 * (e.g. CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID), and flags unregistered custom
	 * keys, aliases, and existing entries that would be overwritten.
	 */
	public static function validate_key_name( $raw_name, ?array $meta = null ) {
		$trimmed = trim( (string) $raw_name );
		if ( $trimmed === '' ) {
			return [
				'ok' => false, 'name' => '', 'canonical' => '', 'error' => 'empty',
				'message' => 'Key name is required.', 'suggestion' => '',
				'warnings' => [], 'is_known' => false, 'exists' => false, 'in_vault' => false,
			];
		}

		$upper = strtoupper( $trimmed );
		if ( ! preg_match( '/^[A-Z][A-Z0-9_]*$/', $upper ) ) {
			return [
				'ok' => false, 'name' => $upper, 'canonical' => '', 'error' => 'invalid_chars',
				'message' => 'Key name must start with a letter and use only uppercase letters (A–Z), digits (0–9), and underscores (_).',
				'suggestion' => '', 'warnings' => [], 'is_known' => false, 'exists' => false, 'in_vault' => false,
			];
		}

		// Duplicate-segment guard (skip for exact registered keys so there are zero false positives).
		if ( ! isset( SecretRegistry::KEYS[ $upper ] ) ) {
			$len = strlen( $upper );
			// 1. Exact back-to-back concatenation: X + X
			if ( $len >= 6 && ( $len % 2 ) === 0 ) {
				$half = substr( $upper, 0, (int) ( $len / 2 ) );
				if ( $half === substr( $upper, (int) ( $len / 2 ) ) ) {
					return [
						'ok' => false, 'name' => $upper, 'canonical' => '', 'error' => 'duplicate_name',
						'message' => "Key name looks pasted twice ({$upper}). Did you mean {$half}?",
						'suggestion' => $half, 'warnings' => [], 'is_known' => false, 'exists' => false, 'in_vault' => false,
					];
				}
			}
			// 2. Underscore-joined repetition: X_X
			if ( $len >= 9 && ( $len % 2 ) === 1 ) {
				$mid = (int) floor( $len / 2 );
				if ( $upper[ $mid ] === '_' ) {
					$half = substr( $upper, 0, $mid );
					if ( $half === substr( $upper, $mid + 1 ) ) {
						return [
							'ok' => false, 'name' => $upper, 'canonical' => '', 'error' => 'duplicate_name',
							'message' => "Key name looks pasted twice ({$upper}). Did you mean {$half}?",
							'suggestion' => $half, 'warnings' => [], 'is_known' => false, 'exists' => false, 'in_vault' => false,
						];
					}
				}
			}
			// 3. Any known key name appearing twice inside the input
			foreach ( self::known_names() as $known ) {
				if ( strlen( $known ) >= 4 && substr_count( $upper, $known ) >= 2 ) {
					return [
						'ok' => false, 'name' => $upper, 'canonical' => '', 'error' => 'duplicate_name',
						'message' => "Key name contains {$known} twice. Did you mean {$known}?",
						'suggestion' => $known, 'warnings' => [], 'is_known' => false, 'exists' => false, 'in_vault' => false,
					];
				}
			}
		}

		if ( strlen( $upper ) > 128 ) {
			return [
				'ok' => false, 'name' => $upper, 'canonical' => '', 'error' => 'too_long',
				'message' => 'Key name is too long (maximum 128 characters).',
				'suggestion' => '', 'warnings' => [], 'is_known' => false, 'exists' => false, 'in_vault' => false,
			];
		}

		$canon    = SecretRegistry::names( $upper )[0];
		$is_known = isset( SecretRegistry::KEYS[ $canon ] );
		$warnings = [];
		if ( $canon !== $upper && $is_known ) {
			$warnings[] = "Alias of {$canon} — saving will store under {$canon}.";
		}
		if ( ! $is_known ) {
			$warnings[] = 'Custom key — not in SecretRegistry; no production code reads this unless you add it.';
		}

		$row      = ( is_array( $meta ) && isset( $meta[ $canon ] ) ) ? $meta[ $canon ] : null;
		$in_vault = ! empty( $row['in_vault'] );
		$exists   = $in_vault || ! empty( $row['set'] );
		if ( $in_vault ) {
			$warnings[] = "Already in vault — saving will overwrite the current value of {$canon}.";
		} elseif ( $exists ) {
			$src        = (string) ( $row['source'] ?? 'environment' );
			$warnings[] = "Currently active from {$src} — saving will store it in the vault and override {$src}.";
		}

		return [
			'ok' => true, 'name' => $upper, 'canonical' => $canon, 'error' => '', 'message' => '',
			'suggestion' => '', 'warnings' => $warnings, 'is_known' => $is_known, 'exists' => $exists, 'in_vault' => $in_vault,
		];
	}

	/** Consistent status badge descriptor for a Vault::meta() row. */
	public static function row_status( array $m ) {
		if ( ( $m['unused'] ?? '' ) !== '' ) {
			return [
				'code' => 'unused', 'label' => 'Unused', 'tone' => 'mute', 'attention' => false,
				'title' => 'Stored in the vault, but no production code reads it — safe to forget.',
			];
		}
		if ( ! empty( $m['compromised'] ) ) {
			return [
				'code' => 'compromised', 'label' => 'Compromised', 'tone' => 'bad', 'attention' => true,
				'title' => 'Flagged as potentially leaked — rotate at the issuer and save the new value here.',
			];
		}
		if ( ! empty( $m['set'] ) ) {
			if ( empty( $m['in_vault'] ) ) {
				$src = (string) ( $m['source'] ?? 'external source' );
				return [
					'code' => 'untracked', 'label' => 'Untracked', 'tone' => 'warn', 'attention' => false,
					'title' => "Active from {$src} (not stored in the vault) — click Import to track it in the vault.",
				];
			}
			return [
				'code' => 'set', 'label' => 'Set', 'tone' => 'ok', 'attention' => false,
				'title' => 'Stored encrypted in the vault.',
			];
		}

		$is_flag = ( $m['tier'] ?? '' ) === 'none';
		$alt     = (string) ( $m['alt'] ?? '' );
		$covered = ! empty( $m['covered'] );
		if ( ! empty( $m['optional'] ) ) {
			if ( $alt !== '' && ! $covered ) {
				return [
					'code' => 'missing', 'label' => 'Missing', 'tone' => 'bad', 'attention' => true,
					'title' => "Required pair — configure this secret or {$alt}.",
				];
			}
			if ( $alt !== '' && $covered ) {
				return [
					'code' => 'optional', 'label' => 'Optional', 'tone' => 'mute', 'attention' => false,
					'title' => "Covered by {$alt}.",
				];
			}
			return [
				'code' => $is_flag ? 'unset' : 'optional',
				'label' => $is_flag ? 'Unset' : 'Optional',
				'tone' => 'mute',
				'attention' => false,
				'title' => $is_flag ? 'Flag or non-credential setting — currently unset.' : 'Optional credential — feature stays dormant until set.',
			];
		}
		return [
			'code' => 'missing', 'label' => 'Missing', 'tone' => 'bad', 'attention' => true,
			'title' => 'Required by the platform — configure this secret.',
		];
	}

	/** Build the explicit list of items behind the hero "N needs attention" badge. */
	public static function attention_items( array $meta, array $tally, array $wd, $pw_hatch = null ) {
		$items = [];
		foreach ( (array) ( $tally['missing_names'] ?? [] ) as $label ) {
			$first   = preg_split( '/\s+or\s+/', (string) $label )[0];
			$items[] = [
				'kind'   => 'missing',
				'label'  => (string) $label,
				'reason' => 'Required secret is not configured',
				'target' => '#aq-row-' . $first,
			];
		}
		foreach ( (array) ( $tally['overdue_names'] ?? [] ) as $name ) {
			$items[] = [
				'kind'   => 'overdue',
				'label'  => (string) $name,
				'reason' => 'Exceeded rotation policy',
				'target' => '#aq-row-' . $name,
			];
		}
		foreach ( $meta as $name => $m ) {
			if ( ( $m['unused'] ?? '' ) !== '' || empty( $m['compromised'] ) ) { continue; }
			$items[] = [
				'kind'   => 'compromised',
				'label'  => (string) $name,
				'reason' => 'Flagged as leaked — rotate immediately',
				'target' => '#aq-row-' . $name,
			];
		}
		$hatch = $pw_hatch === null ? Secrets::has( 'FLAG_ALLOW_PASSWORD_LOGIN' ) : (bool) $pw_hatch;
		if ( $hatch ) {
			$items[] = [
				'kind'   => 'flag',
				'label'  => 'FLAG_ALLOW_PASSWORD_LOGIN',
				'reason' => 'Password-login recovery hatch is enabled',
				'target' => '#aq-row-FLAG_ALLOW_PASSWORD_LOGIN',
			];
		}
		$crit = (int) ( $wd['crit_7d'] ?? 0 );
		if ( $crit > 0 ) {
			$items[] = [
				'kind'   => 'watchdog',
				'label'  => $crit . ' critical watchdog alarm' . ( $crit === 1 ? '' : 's' ) . ' (7d)',
				'reason' => 'Review the Watchdog audit log below',
				'target' => '#aq-watchdog',
			];
		}
		return $items;
	}

	/**
	 * Convert a known `aq_msg` code into a human-readable, correctly-typed notice.
	 * Unrecognized codes or malformed key names return null (allowlist enforced).
	 */
	public static function format_notice( $raw_msg, $bad_name = '' ) {
		$msg = trim( (string) $raw_msg );
		if ( $msg === '' ) { return null; }

		if ( $msg === 'rebaselined' ) { return [ 'type' => 'success', 'text' => 'Watchdog baselines rebuilt and sweep completed.' ]; }
		if ( $msg === 'replanted' )   { return [ 'type' => 'success', 'text' => 'Watchdog honeytraps replanted.' ]; }
		if ( $msg === 'checked' )     { return [ 'type' => 'success', 'text' => 'Watchdog security sweep completed.' ]; }
		if ( $msg === 'empty' )       { return [ 'type' => 'warning', 'text' => 'Nothing saved: key name is required.' ]; }
		if ( $msg === 'too_long' )    { return [ 'type' => 'error',   'text' => 'Invalid key name: maximum length is 128 characters.' ]; }
		if ( $msg === 'invalid_chars' ) {
			$clean = substr( preg_replace( '/[^\x20-\x7E]/', '', trim( (string) $bad_name ) ), 0, 60 );
			$who   = $clean !== '' ? " ({$clean})" : '';
			return [ 'type' => 'error', 'text' => "Invalid key name{$who}: start with a letter and use only A–Z, 0–9, and underscores (_)." ];
		}
		if ( preg_match( '/^forgot (\d+) unused$/', $msg, $m ) ) {
			$n = (int) $m[1];
			return [ 'type' => 'success', 'text' => "Removed {$n} unused secret" . ( $n === 1 ? '' : 's' ) . ' from the vault.' ];
		}
		if ( preg_match( '/^test alert sent to ([\x20-\x7E]{1,120})$/', $msg, $m ) ) {
			return [ 'type' => 'info', 'text' => 'Test alert sent to ' . $m[1] . '.' ];
		}

		if ( preg_match( '/^(rotated|imported|forgot|flagged|unflagged|empty|fail|exists|duplicate_name|invalid_hashes|partial_hashes):([A-Z0-9_]{1,128})$/', $msg, $m ) ) {
			$code = $m[1];
			$key  = $m[2];
			switch ( $code ) {
				case 'rotated':        return [ 'type' => 'success', 'text' => "Saved {$key} in the encrypted vault." ];
				case 'imported':       return [ 'type' => 'success', 'text' => "Imported {$key} into the encrypted vault." ];
				case 'forgot':         return [ 'type' => 'success', 'text' => "Removed {$key} from the vault." ];
				case 'flagged':        return [ 'type' => 'warning', 'text' => "Flagged {$key} as compromised. Rotate it at the issuer and save the new value here." ];
				case 'unflagged':      return [ 'type' => 'success', 'text' => "Cleared the compromised flag on {$key}." ];
				case 'empty':          return [ 'type' => 'warning', 'text' => "Nothing saved for {$key}: the value was empty." ];
				case 'fail':           return [ 'type' => 'error',   'text' => "Save failed for {$key}. Check vault availability and file permissions." ];
				case 'exists':         return [ 'type' => 'warning', 'text' => "{$key} already exists in the vault. Use its Rotate button or confirm overwrite to replace it." ];
				case 'duplicate_name': return [ 'type' => 'error',   'text' => "Key name looks pasted twice. Did you mean {$key}?" ];
				case 'invalid_hashes': return [ 'type' => 'error',   'text' => "Refused {$key}: entries must be A–F:<64-char SHA-256 hex> with no duplicates." ];
				case 'partial_hashes': return [ 'type' => 'error',   'text' => "Refused {$key}: partial hash list would drop an already-configured Neon. Include all active Neon letters." ];
			}
		}

		return null;
	}

	/** Render the complete AQ Security admin page. Never renders any secret value. */
	public static function render_page( array $meta, array $tally, array $wd, $now, $available, $pw_hatch ) {
		[ $in_vault, $set_total, $missing, $overdue, $compromised ] = [
			$tally['in_vault'], $tally['set'], $tally['missing'], $tally['overdue'], $tally['compromised'],
		];
		$attention = $missing + $overdue + $compromised + (int) $wd['crit_7d'] + ( $pw_hatch ? 1 : 0 );
		$att_items = self::attention_items( $meta, $tally, $wd, $pw_hatch );

		$unused = array_filter( $meta, static function ( $m ) { return ( $m['unused'] ?? '' ) !== ''; } );
		$listed = array_filter( $meta, static function ( $m ) { return ( $m['unused'] ?? '' ) === ''; } );

		$order = [];
		foreach ( array_keys( SecretRegistry::GROUPS ) as $g ) { $order[ $g ] = count( $order ); }
		$order['Other'] = count( $order );
		$pos = array_flip( array_keys( SecretRegistry::KEYS ) );
		uksort( $listed, static function ( $a, $b ) use ( $listed, $order, $pos ) {
			$ga = $order[ $listed[ $a ]['group'] ] ?? 99;
			$gb = $order[ $listed[ $b ]['group'] ] ?? 99;
			if ( $ga !== $gb ) { return $ga <=> $gb; }
			return ( $pos[ $a ] ?? 999 ) <=> ( $pos[ $b ] ?? 999 ) ?: strcmp( $a, $b );
		} );

		// Precompute per-row status, filter counts, and group buckets.
		$counts = [
			'all' => count( $listed ), 'attention' => 0, 'missing' => 0, 'untracked' => 0,
			'set' => 0, 'optional' => 0, 'compromised' => 0, 'unused' => count( $unused ),
		];
		$untracked_names = [];
		$groups          = [];
		$row_meta        = [];
		$in_vault_names  = [];
		$is_set_names    = [];

		foreach ( $listed as $name => $m ) {
			$st = self::row_status( $m );
			if ( $name === 'FLAG_ALLOW_PASSWORD_LOGIN' && ! empty( $m['set'] ) ) { $st['attention'] = true; }
			$row_meta[ $name ] = $st;
			if ( $st['attention'] ) { $counts['attention']++; }
			if ( $st['code'] === 'missing' )     { $counts['missing']++; }
			if ( $st['code'] === 'untracked' )   { $counts['untracked']++; $untracked_names[] = $name; }
			if ( $st['code'] === 'set' )         { $counts['set']++; }
			if ( $st['code'] === 'optional' || $st['code'] === 'unset' ) { $counts['optional']++; }
			if ( $st['code'] === 'compromised' ) { $counts['compromised']++; }
			if ( ! empty( $m['in_vault'] ) )     { $in_vault_names[] = $name; }
			if ( ! empty( $m['set'] ) )          { $is_set_names[] = $name; }

			$g = $m['group'];
			if ( ! isset( $groups[ $g ] ) ) {
				$groups[ $g ] = [ 'rows' => [], 'set' => 0, 'total' => 0, 'missing' => 0, 'untracked' => 0, 'compromised' => 0 ];
			}
			$groups[ $g ]['rows'][ $name ] = $m;
			$groups[ $g ]['total']++;
			if ( ! empty( $m['set'] ) )          { $groups[ $g ]['set']++; }
			if ( $st['code'] === 'missing' )     { $groups[ $g ]['missing']++; }
			if ( $st['code'] === 'untracked' )   { $groups[ $g ]['untracked']++; }
			if ( $st['code'] === 'compromised' ) { $groups[ $g ]['compromised']++; }
		}

		$raw_msg  = isset( $_GET['aq_msg'] ) ? (string) wp_unslash( $_GET['aq_msg'] ) : '';
		$bad_name = isset( $_GET['aq_bad_name'] ) ? substr( trim( (string) wp_unslash( $_GET['aq_bad_name'] ) ), 0, 160 ) : '';
		$notice   = self::format_notice( $raw_msg, $bad_name );
		$init_f   = isset( $_GET['aq_filter'] ) ? sanitize_key( (string) wp_unslash( $_GET['aq_filter'] ) ) : 'all';
		$init_q   = isset( $_GET['aq_q'] ) ? substr( trim( sanitize_text_field( (string) wp_unslash( $_GET['aq_q'] ) ) ), 0, 80 ) : '';

		echo '<div class="wrap aq-sec">';
		echo self::styles();

		// Hero header
		echo '<div class="aq-hero"><div class="aq-mark" aria-hidden="true">A</div><div><h1 class="aq-title">ArtaQuest Security</h1>'
			. '<div class="aq-tag">The single place secrets are stored, rotated, and watched — never the public database</div></div>';
		if ( $attention > 0 ) {
			echo '<a href="#aq-attention-panel" class="aq-health warn" data-aq-jump-attention="1">⚠ ' . (int) $attention . ' need' . ( $attention === 1 ? 's' : '' ) . ' attention</a>';
		} else {
			echo '<span class="aq-health ok">✓ All clear</span>';
		}
		echo '</div>';

		if ( $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . esc_html( $notice['text'] ) . '</p></div>';
		}
		if ( ! $available ) {
			echo '<div class="notice notice-error"><p><strong>Vault unavailable:</strong> this site has no AUTH_KEY / AUTH_SALT constants in wp-config.php (or libsodium is missing). Add real salts to wp-config.php first — the vault refuses to derive its encryption key from database-stored salts, because the database is public.</p></div>';
		}

		// Explain "needs attention" + untracked callout
		if ( $att_items || $untracked_names ) {
			echo '<div id="aq-attention-panel" class="aq-callout ' . ( $att_items ? 'warn' : 'info' ) . '">';
			if ( $att_items ) {
				echo '<div class="aq-callout-head"><strong>Needs attention (' . count( $att_items ) . ')</strong> '
					. '<button type="button" class="button button-small aq-chip-btn" data-aq-set-filter="attention">Filter list to attention items</button></div>';
				echo '<ul class="aq-att-list">';
				foreach ( $att_items as $it ) {
					echo '<li><a href="' . esc_attr( $it['target'] ) . '" class="aq-jump-link"><code>' . esc_html( $it['label'] ) . '</code></a> — ' . esc_html( $it['reason'] ) . '</li>';
				}
				echo '</ul>';
			}
			if ( $untracked_names ) {
				echo '<div class="aq-untracked-note"><strong>' . count( $untracked_names ) . ' untracked</strong> (active via env/wp-config, not stored in the vault): ';
				$links = [];
				foreach ( array_slice( $untracked_names, 0, 5 ) as $un ) {
					$links[] = '<a href="#aq-row-' . esc_attr( $un ) . '" class="aq-jump-link"><code>' . esc_html( $un ) . '</code></a>';
				}
				echo implode( ', ', $links );
				if ( count( $untracked_names ) > 5 ) { echo ' +' . ( count( $untracked_names ) - 5 ) . ' more'; }
				echo ' — <button type="button" class="button-link aq-inline-filter" data-aq-set-filter="untracked">Show all untracked</button></div>';
			}
			echo '</div>';
		}

		// Status cards
		echo '<div class="aq-cards">';
		echo self::card( 'In vault', $in_vault . '<span class="aq-of">/' . $set_total . '</span>', 'of the configured values', $in_vault >= $set_total ? 'ok' : 'info' );
		echo self::card( 'Missing', (string) $missing, 'unconfigured', $missing ? 'bad' : 'ok' );
		echo self::card( 'Compromised', (string) $compromised, $compromised ? 'flagged leaked — rotate now' : 'no age alarms; annual T2 reminder is outside this page', $compromised ? 'bad' : 'ok' );
		echo self::card( 'Traps armed', $wd['traps_armed'] . '<span class="aq-of">/' . $wd['traps_total'] . '</span>', 'DB honeypots', $wd['traps_armed'] >= $wd['traps_total'] ? 'ok' : 'bad' );
		echo self::card( 'Alarms (7d)', (string) $wd['crit_7d'], 'critical events', $wd['crit_7d'] ? 'bad' : 'ok' );
		echo self::card( 'Last sweep', $wd['last_run'] ? esc_html( human_time_diff( $wd['last_run'] ) ) : '—', $wd['last_run'] ? 'ago' : 'never run', $wd['last_run'] && $now - $wd['last_run'] < 2 * HOUR_IN_SECONDS ? 'ok' : 'info' );
		echo '</div>';

		echo '<p class="aq-lead">Values are <strong>write-only</strong> here, encrypted on disk with the wp-config salts, and <strong>never touch the database</strong> (the whole DB is public at <code>/data/</code>). Saving takes effect immediately and overrides any environment variable or wp-config constant. '
			. 'The one exception: the six Neon Google password rows (<code>NEON_GOOGLE_U0_PASSWORD</code> &hellip; <code>NEON_GOOGLE_U5_PASSWORD</code>) can be read by an administrator with <strong>Copy</strong> (puts the password on the clipboard without showing it) or <strong>Reveal</strong> (shows it for up to 30 seconds). Every such read is audit-logged, and no password is ever part of this page when it loads.</p>';

		// Search + Filter Toolbar
		echo '<div id="aq-secrets" class="aq-toolbar">';
		echo '<div class="aq-search-row">';
		echo '<label for="aq-search" class="screen-reader-text">Search secrets</label>';
		echo '<input id="aq-search" type="search" class="aq-search-input" value="' . esc_attr( $init_q ) . '" placeholder="Search by name, alias, description, group, or used by…">';
		echo '<button type="button" id="aq-clear-filters" class="button" hidden>Clear filters</button>';
		echo '<div class="aq-group-toggles"><button type="button" id="aq-expand-all" class="button button-small">Expand all</button> '
			. '<button type="button" id="aq-collapse-all" class="button button-small">Collapse all</button></div>';
		echo '</div>';

		$chips = [
			'all'         => [ 'All', $counts['all'] ],
			'attention'   => [ 'Needs attention', $counts['attention'] ],
			'missing'     => [ 'Missing', $counts['missing'] ],
			'untracked'   => [ 'Untracked', $counts['untracked'] ],
			'set'         => [ 'Set', $counts['set'] ],
			'optional'    => [ 'Optional / unset', $counts['optional'] ],
			'compromised' => [ 'Compromised', $counts['compromised'] ],
		];
		if ( $counts['unused'] > 0 ) {
			$chips['unused'] = [ 'Unused', $counts['unused'] ];
		}
		echo '<div class="aq-chips" role="group" aria-label="Filter secrets by status">';
		foreach ( $chips as $fk => $info ) {
			$active = ( $init_f === $fk );
			echo '<button type="button" class="aq-chip' . ( $active ? ' is-active' : '' ) . '" data-filter="' . esc_attr( $fk ) . '" aria-pressed="' . ( $active ? 'true' : 'false' ) . '">'
				. esc_html( $info[0] ) . ' <span class="aq-chip-n">' . (int) $info[1] . '</span></button>';
		}
		echo '</div>';
		echo '<div id="aq-match-count" class="aq-match-count" aria-live="polite">Showing ' . (int) $counts['all'] . ' of ' . (int) $counts['all'] . ' secrets</div>';
		echo '</div>';

		echo '<div id="aq-empty-state" class="aq-empty" hidden><p>No secrets match the current search or filter.</p>'
			. '<button type="button" class="button" data-aq-reset-filters="1">Clear filters</button></div>';

		$neon_read_ui = false;

		// Grouped collapsible sections
		echo '<div id="aq-groups">';
		foreach ( $groups as $group => $gdata ) {
			$gdesc = SecretRegistry::GROUPS[ $group ] ?? '';
			$gslug = sanitize_key( $group );
			echo '<details class="aq-group-box" open data-group="' . esc_attr( $gslug ) . '">';
			echo '<summary class="aq-group-head">';
			echo '<span class="aq-group-title">' . esc_html( $group ) . '</span>';
			if ( $gdesc !== '' ) {
				echo ' <span class="aq-gdesc">— ' . esc_html( $gdesc ) . '</span>';
			}
			echo '<span class="aq-group-badges">';
			echo '<span class="aq-gpill">' . (int) $gdata['set'] . '/' . (int) $gdata['total'] . ' set</span>';
			if ( $gdata['missing'] > 0 )     { echo '<span class="aq-gpill bad">' . (int) $gdata['missing'] . ' missing</span>'; }
			if ( $gdata['compromised'] > 0 ) { echo '<span class="aq-gpill bad">' . (int) $gdata['compromised'] . ' leaked</span>'; }
			if ( $gdata['untracked'] > 0 )   { echo '<span class="aq-gpill warn">' . (int) $gdata['untracked'] . ' untracked</span>'; }
			echo '</span></summary>';

			echo '<table class="aq-table"><thead><tr><th>Secret</th><th>Status</th><th>Source</th><th>Rotation</th><th class="aq-act-col">Manage</th></tr></thead><tbody>';
			foreach ( $gdata['rows'] as $name => $m ) {
				$st      = $row_meta[ $name ];
				$is_flag = ( $m['tier'] ?? '' ) === 'none';
				$aliases = SecretRegistry::names( $name );
				$search  = strtolower( implode( ' ', array_merge( $aliases, [ $m['desc'], $m['group'], $m['used_by'] ] ) ) );

				$status_html = self::pill( $st['label'], $st['tone'], $st['title'] );
				$neon_row_email = Vault::is_neon_email_row( (string) $name ) ? Vault::neon_display_email( (string) $name ) : '';
				if ( $neon_row_email !== '' ) {
					$status_html .= ' <code class="aq-neon-email" title="Full email address">' . esc_html( $neon_row_email ) . '</code>';
				} elseif ( $m['set'] && $m['tail'] !== '' ) {
					$status_html .= ' <code class="aq-tail" title="Last 4 characters only">…' . esc_html( $m['tail'] ) . '</code>';
				}

				$neon_account_html = '';
				if ( Vault::is_neon_password_row( (string) $name ) ) {
					$neon_email  = Vault::neon_display_email( (string) $name );
					$neon_letter = $neon_email !== '' ? Vault::neon_letter_for_email( $neon_email ) : '';
					if ( $neon_email !== '' ) {
						$neon_account_html = '<div class="aq-neon-account">Password for <strong class="aq-neon-email">' . esc_html( $neon_email ) . '</strong>'
							. ( $neon_letter !== '' ? ' (Neon ' . esc_html( $neon_letter ) . ')' : '' ) . '</div>';
					} elseif ( $m['set'] ) {
						$neon_account_html = '<div class="aq-neon-account aq-warn">Password for an unknown account: check '
							. esc_html( str_replace( '_PASSWORD', '_EMAIL', (string) $name ) ) . ' before using this password.</div>';
					}
					if ( $neon_email !== '' ) {
						$search .= ' ' . strtolower( $neon_email ) . ( $neon_letter !== '' ? ' neon ' . strtolower( $neon_letter ) : '' );
					}
				} elseif ( $neon_row_email !== '' ) {
					$search .= ' ' . strtolower( $neon_row_email );
				}

				if ( $is_flag ) {
					$rot = '<span class="aq-muted">' . ( $m['group'] === 'Flags' ? 'flag' : 'not a credential' ) . ' — no rotation</span>';
				} elseif ( ! $m['set'] && $m['optional'] ) {
					$rot = '<span class="aq-muted">not required' . ( $m['covered'] ? ' — covered by ' . esc_html( $m['alt'] ) : '' ) . '</span>';
				} elseif ( $m['in_vault'] && $m['rotated'] ) {
					$age = (int) floor( ( $now - $m['rotated'] ) / DAY_IN_SECONDS );
					$rot = '<span class="aq-muted">' . esc_html( gmdate( 'Y-m-d', $m['rotated'] ) ) . ' · ' . $age . 'd'
						. ' · ' . esc_html( $m['tier'] ) . ', annual (T2 filing date)</span>';
				} elseif ( $m['set'] ) {
					$rot = '<span class="aq-warn">untracked — import to record when it was set</span>';
				} else {
					$rot = '<span class="aq-muted">—</span>';
				}
				$src = $m['source'] ? self::pill( $m['source'], $m['source'] === 'vault' ? 'brand' : 'mute', 'Resolved from ' . $m['source'] ) : '<span class="aq-muted">—</span>';

				$input_id = 'aq-val-' . preg_replace( '/[^A-Za-z0-9_]/', '_', $name );
				echo '<tr id="aq-row-' . esc_attr( $name ) . '" class="aq-row"'
					. ' data-name="' . esc_attr( $name ) . '"'
					. ' data-status="' . esc_attr( $st['code'] ) . '"'
					. ' data-attention="' . ( $st['attention'] ? '1' : '0' ) . '"'
					. ' data-search="' . esc_attr( $search ) . '">';
				echo '<td data-label="Secret"><code class="aq-name">' . esc_html( $name ) . '</code>'
					. '<div class="aq-desc">' . esc_html( $m['desc'] ) . '</div>'
					. ( $m['used_by'] !== '' ? '<div class="aq-desc aq-used">Used by: ' . esc_html( $m['used_by'] ) . '</div>' : '' )
					. '</td>';
				echo '<td data-label="Status">' . $status_html . '</td>';
				echo '<td data-label="Source">' . $src . '</td>';
				echo '<td data-label="Rotation">' . $rot . '</td>';
				echo '<td data-label="Manage" class="aq-act">';

				// Non-destructive inline editor (<details> works progressively even without JS)
				echo '<details class="aq-edit-wrap" data-in-vault="' . ( $m['in_vault'] ? '1' : '0' ) . '">';
				echo '<summary class="button button-primary button-small">' . ( $m['in_vault'] ? 'Rotate' : 'Set' ) . '</summary>';
				echo '<form method="post" class="aq-edit-form">' . wp_nonce_field( 'aq_vault', '_wpnonce', true, false )
					. '<input type="hidden" name="aq_vault_action" value="set">'
					. '<input type="hidden" name="name" value="' . esc_attr( $name ) . '">'
					. '<input type="hidden" name="aq_return_filter" value="' . esc_attr( $init_f ) . '">'
					. '<input type="hidden" name="aq_return_q" value="' . esc_attr( $init_q ) . '">'
					. '<label class="aq-edit-label" for="' . esc_attr( $input_id ) . '">New value for <code>' . esc_html( $name ) . '</code></label>'
					. '<div class="aq-edit-input-row">'
					. '<input id="' . esc_attr( $input_id ) . '" type="password" name="value" autocomplete="new-password" required placeholder="Enter new value">'
					. '<button type="button" class="button button-small aq-toggle-vis" aria-pressed="false">Show</button>'
					. '</div>';
				if ( $m['in_vault'] ) {
					echo '<label class="aq-overwrite-check"><input type="checkbox" name="aq_confirm_overwrite" value="1" required> This replaces the current value of ' . esc_html( $name ) . ' immediately</label>';
				}
				echo '<div class="aq-edit-btns"><button type="submit" class="button button-primary button-small">Save</button> '
					. '<button type="button" class="button button-small aq-cancel-edit">Cancel</button></div>';
				echo '</form></details>';

				// Neon Google password rows only: Copy / Reveal on request (never rendered on load).
				if ( ! $m['set'] && $neon_account_html !== '' ) { echo $neon_account_html; }
				if ( $m['set'] && Vault::is_neon_password_row( (string) $name ) ) {
					echo '<div class="aq-neon-read" data-name="' . esc_attr( $name ) . '">'
						. $neon_account_html
						. '<button type="button" class="button button-small aq-neon-copy" title="Copy the password to the clipboard without showing it">Copy</button> '
						. '<button type="button" class="button button-small aq-neon-reveal" aria-pressed="false" title="Show the password for up to 30 seconds">Reveal</button>'
						. '<code class="aq-neon-shown" hidden></code>'
						. '<span class="aq-neon-msg" role="status" aria-live="polite"></span>'
						. '</div>';
					$neon_read_ui = true;
				}

				$more = '';
				if ( $m['set'] && ! $m['in_vault'] ) { $more .= self::inline_action( $name, 'import', 'Import', false, $init_f, $init_q ); }
				if ( $m['in_vault'] ) { $more .= self::inline_action( $name, 'forget', 'Forget', true, $init_f, $init_q ); }
				$more .= $m['compromised']
					? self::inline_action( $name, 'clearflag', 'Clear flag', false, $init_f, $init_q )
					: self::inline_action( $name, 'compromised', 'Flag leaked', false, $init_f, $init_q );
				echo '<div class="aq-more">' . $more . '</div></td></tr>';
			}
			echo '</tbody></table></details>';
		}
		echo '</div>';

		// Unused section
		if ( $unused ) {
			echo '<section id="aq-unused" class="aq-unused-sec">';
			echo '<h2 class="aq-h">Unused — safe to forget <span class="aq-sub">stored values that no production code reads</span></h2>';
			echo '<form method="post" onsubmit="return confirm(\'Forget all ' . count( $unused ) . ' unused secrets? Each name is written to the audit log.\')">' . wp_nonce_field( 'aq_vault', '_wpnonce', true, false )
				. '<input type="hidden" name="aq_vault_action" value="forget_unused">'
				. '<button class="button">Forget all unused (' . count( $unused ) . ')</button></form>';
			echo '<table class="aq-table"><thead><tr><th>Secret</th><th>Status</th><th>Stored</th><th class="aq-act-col">Manage</th></tr></thead><tbody>';
			foreach ( $unused as $name => $m ) {
				$ust = self::row_status( $m );
				echo '<tr id="aq-row-' . esc_attr( $name ) . '" class="aq-unused-row" data-search="' . esc_attr( strtolower( $name . ' ' . $m['unused'] ) ) . '">'
					. '<td data-label="Secret"><code class="aq-name">' . esc_html( $name ) . '</code><div class="aq-desc">' . esc_html( $m['unused'] ) . '</div></td>'
					. '<td data-label="Status">' . self::pill( $ust['label'], $ust['tone'], $ust['title'] ) . '</td>'
					. '<td data-label="Stored">' . ( $m['rotated'] ? '<span class="aq-muted">' . esc_html( gmdate( 'Y-m-d', $m['rotated'] ) ) . '</span>' : '<span class="aq-muted">—</span>' ) . '</td>'
					. '<td data-label="Manage" class="aq-act">' . self::inline_action( $name, 'forget', 'Forget', true, $init_f, $init_q ) . '</td></tr>';
			}
			echo '</tbody></table></section>';
		}

		// Add custom secret form with inline key-name validation
		echo '<section id="aq-add-secret" class="aq-add-card">';
		echo '<h2 class="aq-h" style="margin-top:0">Add secret <span class="aq-sub">store a new or custom key in the encrypted vault</span></h2>';
		echo '<form method="post" class="aq-add" id="aq-add-form" novalidate>' . wp_nonce_field( 'aq_vault', '_wpnonce', true, false )
			. '<input type="hidden" name="aq_vault_action" value="set">'
			. '<input type="hidden" name="aq_custom_add" value="1">'
			. '<input type="hidden" name="aq_return_filter" value="' . esc_attr( $init_f ) . '">'
			. '<input type="hidden" name="aq_return_q" value="' . esc_attr( $init_q ) . '">'
			. '<div class="aq-add-fields">'
			. '<div class="aq-field"><label for="aq-add-name">Key name</label>'
			. '<input id="aq-add-name" type="text" name="name" value="' . esc_attr( $bad_name ) . '" placeholder="NEW_SECRET_NAME" class="aq-newname" pattern="[A-Za-z][A-Za-z0-9_]{0,127}" maxlength="128" autocomplete="off" required></div>'
			. '<div class="aq-field"><label for="aq-add-val">Secret value</label>'
			. '<div class="aq-edit-input-row"><input id="aq-add-val" type="password" name="value" placeholder="value" autocomplete="new-password" class="aq-newval" required>'
			. '<button type="button" class="button button-small aq-toggle-vis" aria-pressed="false">Show</button></div></div>'
			. '<div class="aq-field aq-field-btn"><button type="submit" id="aq-add-submit" class="button button-primary">Add secret</button></div>'
			. '</div>'
			. '<div id="aq-add-feedback" class="aq-feedback" aria-live="polite"></div>'
			. '<label id="aq-add-overwrite-wrap" class="aq-overwrite-check" hidden><input id="aq-add-overwrite" type="checkbox" name="aq_confirm_overwrite" value="1"> Confirm overwriting the existing vault value</label>'
			. '</form></section>';

		echo '<div id="aq-watchdog">';
		Watchdog::render_status();
		echo '</div>';

		// Client-side metadata (key names & booleans ONLY — never any secret values or tails)
		$alias_map = [];
		foreach ( SecretRegistry::ALIASES as $canon => $olds ) {
			foreach ( $olds as $o ) { $alias_map[ $o ] = $canon; }
		}
		$js_meta = [
			'known'   => array_keys( SecretRegistry::KEYS ),
			'allNames'=> self::known_names(),
			'aliases' => $alias_map,
			'inVault' => $in_vault_names,
			'isSet'   => $is_set_names,
		];
		echo '<script type="application/json" id="aq-vault-meta">'
			. wp_json_encode( $js_meta, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES )
			. '</script>';
		if ( $neon_read_ui ) {
			// Endpoint + nonce only (never a value).
			echo '<div id="aq-neon-read-cfg" hidden data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( Vault::NEON_READ_ACTION ) ) . '" data-action="' . esc_attr( Vault::NEON_READ_ACTION ) . '"></div>';
			echo self::neon_read_script();
		}
		echo self::script();
		echo '</div>';
	}

	/** JS for the Neon password Copy / Reveal buttons. The value lives only in the fetch response and, for Reveal, in the DOM until hidden or 30 s pass. */
	private static function neon_read_script() {
		return <<<'JS'
<script>
(function(){
	var cfg = document.getElementById('aq-neon-read-cfg');
	if (!cfg || !window.fetch) return;
	var HIDE_MS = 30000;
	function fetchValue(name, purpose) {
		var body = new URLSearchParams();
		body.set('action', cfg.getAttribute('data-action'));
		body.set('nonce', cfg.getAttribute('data-nonce'));
		body.set('name', name);
		body.set('purpose', purpose);
		return fetch(cfg.getAttribute('data-ajax'), {method: 'POST', credentials: 'same-origin', cache: 'no-store', body: body})
			.then(function(r){ return r.json().catch(function(){ return null; }).then(function(j){
				if (r.ok && j && j.success && j.data && typeof j.data.value === 'string') return j.data.value;
				var e = (j && j.data && j.data.error) ? j.data.error : ('http_' + r.status);
				throw new Error(e);
			}); });
	}
	function say(box, text) { var m = box.querySelector('.aq-neon-msg'); if (m) m.textContent = text; }
	function fallbackCopy(text) {
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.setAttribute('readonly', '');
		ta.style.position = 'fixed'; ta.style.left = '-9999px'; ta.style.top = '0';
		document.body.appendChild(ta);
		ta.select();
		var ok = false;
		try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
		ta.value = '';
		document.body.removeChild(ta);
		return ok;
	}
	function copyText(text) {
		if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
			return navigator.clipboard.writeText(text).then(function(){ return true; }, function(){ return fallbackCopy(text); });
		}
		return Promise.resolve(fallbackCopy(text));
	}
	function hide(box) {
		var out = box.querySelector('.aq-neon-shown');
		if (out) { out.textContent = ''; out.hidden = true; }
		var b = box.querySelector('.aq-neon-reveal');
		if (b) { b.textContent = 'Reveal'; b.setAttribute('aria-pressed', 'false'); }
		if (box._aqTimer) { clearTimeout(box._aqTimer); box._aqTimer = null; }
	}
	function hideAll() { Array.prototype.forEach.call(document.querySelectorAll('.aq-neon-read'), hide); }
	document.addEventListener('click', function(ev){
		var btn = ev.target && ev.target.closest ? ev.target.closest('.aq-neon-copy, .aq-neon-reveal') : null;
		if (!btn) return;
		var box = btn.closest('.aq-neon-read');
		if (!box) return;
		var name = box.getAttribute('data-name');
		if (btn.classList.contains('aq-neon-reveal') && btn.getAttribute('aria-pressed') === 'true') { hide(box); say(box, ''); return; }
		var purpose = btn.classList.contains('aq-neon-copy') ? 'copy' : 'reveal';
		btn.disabled = true;
		say(box, '');
		fetchValue(name, purpose).then(function(v){
			if (purpose === 'copy') {
				return copyText(v).then(function(ok){ say(box, ok ? 'Copied to clipboard' : 'Copy failed: clipboard unavailable'); });
			}
			var out = box.querySelector('.aq-neon-shown');
			out.textContent = v;
			out.hidden = false;
			btn.textContent = 'Hide';
			btn.setAttribute('aria-pressed', 'true');
			if (box._aqTimer) clearTimeout(box._aqTimer);
			box._aqTimer = setTimeout(function(){ hide(box); }, HIDE_MS);
		}).catch(function(err){
			say(box, err && err.message === 'rate_limited' ? 'Too many reads this hour' : 'Could not read the password');
		}).then(function(){ btn.disabled = false; });
	});
	window.addEventListener('pagehide', hideAll);
	document.addEventListener('visibilitychange', function(){ if (document.hidden) hideAll(); });
})();
</script>
JS;
	}

	private static function card( $label, $value, $sub, $tone = 'info' ) {
		return '<div class="aq-card ' . esc_attr( $tone ) . '"><div class="aq-card-l">' . esc_html( $label ) . '</div>'
			. '<div class="aq-card-v">' . $value . '</div><div class="aq-card-s">' . esc_html( $sub ) . '</div></div>';
	}

	private static function pill( $text, $tone = 'mute', $title = '' ) {
		$t = $title !== '' ? ' title="' . esc_attr( $title ) . '"' : '';
		return '<span class="aq-pill ' . esc_attr( $tone ) . '"' . $t . '>' . esc_html( $text ) . '</span>';
	}

	private static function inline_action( $name, $action, $label, $confirm = false, $ret_f = 'all', $ret_q = '' ) {
		$js = $confirm ? ' onsubmit="return confirm(\'Remove ' . esc_js( $name ) . ' from the vault?\')"' : '';
		return '<form method="post"' . $js . '>' . wp_nonce_field( 'aq_vault', '_wpnonce', true, false )
			. '<input type="hidden" name="aq_vault_action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="name" value="' . esc_attr( $name ) . '">'
			. '<input type="hidden" name="aq_return_filter" value="' . esc_attr( $ret_f ) . '">'
			. '<input type="hidden" name="aq_return_q" value="' . esc_attr( $ret_q ) . '">'
			. '<button class="button button-small button-link aq-link">' . esc_html( $label ) . '</button></form>';
	}

	/** Scoped CSS with accessible focus rings and responsive narrow-screen layout. */
	private static function styles() {
		return '<style>
		.aq-sec{max-width:1180px}
		.aq-sec :focus-visible{outline:2px solid #42A6FF;outline-offset:2px;border-radius:4px}
		.aq-hero{display:flex;align-items:center;gap:16px;background:linear-gradient(120deg,#010C17,#0C1E32);border:1px solid #16324f;border-radius:12px;padding:18px 22px;margin:14px 0 18px;color:#eaf1f9;flex-wrap:wrap}
		.aq-mark{width:44px;height:44px;border-radius:50%;border:3px solid #42A6FF;color:#FFA642;font:700 24px/38px Georgia,serif;text-align:center;flex:none}
		.aq-title{font-size:20px;font-weight:700;letter-spacing:.2px;margin:0;padding:0;color:#eaf1f9;line-height:1.25}
		.aq-tag{font-size:13px;color:#9db4cc;margin-top:2px}
		.aq-health{margin-left:auto;font-weight:700;font-size:13px;padding:7px 14px;border-radius:999px;text-decoration:none;display:inline-block}
		.aq-health.ok{background:rgba(66,166,255,.18);color:#6EB9FF;border:1px solid #42A6FF}
		.aq-health.warn{background:rgba(255,166,66,.16);color:#FFA642;border:1px solid #FFA642}
		.aq-health.warn:hover{background:rgba(255,166,66,.26);color:#ffd299}
		.aq-callout{background:#fff;border:1px solid #dcdfe4;border-left:4px solid #FFA642;border-radius:8px;padding:12px 16px;margin:0 0 16px}
		.aq-callout.info{border-left-color:#42A6FF}
		.aq-callout-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px}
		.aq-att-list{margin:4px 0 0 18px;padding:0;list-style:disc}
		.aq-att-list li{margin:3px 0;font-size:13px}
		.aq-untracked-note{margin-top:8px;padding-top:8px;border-top:1px solid #eef0f2;font-size:13px;color:#50575e}
		.aq-callout.info .aq-untracked-note{margin-top:0;padding-top:0;border-top:0}
		.aq-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:0 0 18px}
		.aq-card{background:#fff;border:1px solid #dcdfe4;border-left-width:4px;border-radius:8px;padding:12px 14px}
		.aq-card-l{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:#6a7280;font-weight:600}
		.aq-card-v{font-size:26px;font-weight:700;line-height:1.1;margin:2px 0;color:#0C1E32}
		.aq-card-v .aq-of{font-size:15px;color:#9aa3ad;font-weight:600}
		.aq-card-s{font-size:12px;color:#6a7280}
		.aq-card.ok{border-left-color:#42A6FF}.aq-card.bad{border-left-color:#b32d2e}.aq-card.info{border-left-color:#FFA642}
		.aq-lead{max-width:880px;color:#3c434a;font-size:13.5px}
		.aq-toolbar{background:#fff;border:1px solid #dcdfe4;border-radius:10px;padding:14px 16px;margin:16px 0 14px}
		.aq-search-row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
		.aq-search-input{flex:1 1 280px;min-height:34px;padding:4px 10px}
		.aq-group-toggles{margin-left:auto;display:flex;gap:6px}
		.aq-chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:10px}
		.aq-chip{background:#f6f7f8;border:1px solid #d0d5dd;border-radius:999px;padding:4px 11px;font-size:12px;font-weight:600;color:#2c3338;cursor:pointer;display:inline-flex;align-items:center;gap:5px}
		.aq-chip:hover{border-color:#42A6FF;color:#0C1E32}
		.aq-chip.is-active{background:#0C1E32;border-color:#0C1E32;color:#fff}
		.aq-chip-n{font-size:11px;opacity:.8;background:rgba(0,0,0,.08);padding:0 6px;border-radius:999px}
		.aq-chip.is-active .aq-chip-n{background:rgba(255,255,255,.2)}
		.aq-match-count{margin-top:8px;font-size:12px;color:#6a7280}
		.aq-empty{background:#fff;border:1px dashed #c3c4c7;border-radius:8px;padding:24px;text-align:center;margin:12px 0;color:#50575e}
		.aq-group-box{background:#fff;border:1px solid #dcdfe4;border-radius:8px;margin-bottom:12px;overflow:hidden}
		.aq-group-head{list-style:none;cursor:pointer;padding:10px 14px;background:#f6f7f8;display:flex;align-items:center;gap:8px;flex-wrap:wrap;border-bottom:1px solid #dcdfe4}
		.aq-group-box:not([open]) .aq-group-head{border-bottom:0}
		.aq-group-head::-webkit-details-marker{display:none}
		.aq-group-head::before{content:"▸";font-size:12px;color:#6a7280;transition:transform .15s}
		.aq-group-box[open] .aq-group-head::before{transform:rotate(90deg)}
		.aq-group-title{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#0C1E32}
		.aq-gdesc{font-size:12px;color:#50575e;font-weight:400}
		.aq-group-badges{margin-left:auto;display:flex;gap:6px;flex-wrap:wrap}
		.aq-gpill{font-size:11px;font-weight:600;padding:1px 8px;border-radius:999px;background:#e8ecef;color:#3c434a}
		.aq-gpill.bad{background:rgba(179,45,46,.12);color:#b32d2e}
		.aq-gpill.warn{background:rgba(255,166,66,.22);color:#7A4400}
		.aq-h{font-size:16px;margin:24px 0 8px}.aq-h .aq-sub{font-weight:400;font-size:13px;color:#6a7280}
		.aq-h3{font-size:14px;margin:20px 0 8px}
		.aq-table{width:100%;border-collapse:collapse;background:#fff}
		.aq-unused-sec .aq-table{border:1px solid #dcdfe4;border-radius:8px;overflow:hidden;margin-top:8px}
		.aq-table th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.4px;color:#6a7280;background:#fafbfc;padding:8px 12px;border-bottom:1px solid #dcdfe4}
		.aq-table td{padding:11px 12px;border-bottom:1px solid #eef0f2;vertical-align:top}
		.aq-table tr:last-child td{border-bottom:0}
		.aq-row.is-highlight{background:#fff8eb}
		.aq-name{font-size:13px;font-weight:600;background:none;padding:0;color:#0C1E32;word-break:break-word}
		.aq-desc{font-size:12px;color:#6a7280;margin-top:3px;max-width:360px}
		.aq-used{font-size:11px;color:#8a919a}
		.aq-neon-read{margin:6px 0;display:flex;flex-wrap:wrap;gap:4px;align-items:center}
		.aq-neon-shown{background:#fff8eb;border:1px dashed #b8860b;border-radius:4px;padding:2px 6px;font-size:13px;word-break:break-all;user-select:all}
		.aq-neon-msg{font-size:12px;color:#50575e}
		.aq-neon-account{flex-basis:100%;font-size:13px;overflow-wrap:anywhere}
		.aq-neon-email{overflow-wrap:anywhere;user-select:all}
		.aq-tail{background:#f0f2f4;border-radius:4px;padding:1px 5px;font-size:12px;white-space:nowrap}
		.aq-pill{display:inline-block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;padding:2px 9px;border-radius:999px;white-space:nowrap}
		.aq-pill.ok{background:rgba(66,166,255,.14);color:#0b5cab}
		.aq-pill.brand{background:rgba(255,166,66,.2);color:#7A4400}
		.aq-pill.warn{background:rgba(255,166,66,.24);color:#7A4400;border:1px solid rgba(255,166,66,.6)}
		.aq-pill.bad{background:rgba(179,45,46,.12);color:#b32d2e}
		.aq-pill.mute{background:#eef0f2;color:#50575e}
		.aq-muted{color:#6a7280;font-size:12.5px}.aq-bad{color:#b32d2e;font-weight:600;font-size:12.5px}.aq-warn{color:#7A4400;font-size:12.5px}
		.aq-act-col{min-width:210px}
		.aq-act form{display:inline-block}
		.aq-edit-wrap{display:inline-block;vertical-align:top}
		.aq-edit-wrap summary{list-style:none;cursor:pointer}
		.aq-edit-wrap summary::-webkit-details-marker{display:none}
		.aq-edit-wrap[open] summary{display:none}
		.aq-edit-form{display:block!important;background:#f8f9fa;border:1px solid #d0d5dd;border-radius:8px;padding:10px;min-width:240px;max-width:320px}
		.aq-edit-label{display:block;font-size:12px;font-weight:600;margin-bottom:5px;color:#0C1E32}
		.aq-edit-input-row{display:flex;gap:5px;align-items:center}
		.aq-edit-input-row input{flex:1 1 auto;min-width:0}
		.aq-overwrite-check{display:flex;gap:6px;align-items:flex-start;font-size:11.5px;color:#7A4400;margin-top:6px}
		.aq-edit-btns{display:flex;gap:6px;margin-top:8px}
		.aq-more{margin-top:6px;display:flex;gap:2px;flex-wrap:wrap}
		.aq-link{color:#0b5cab!important;text-decoration:none;padding:0 6px!important}
		.aq-add-card{background:#fff;border:1px solid #dcdfe4;border-radius:10px;padding:16px;margin:20px 0 8px}
		.aq-add-fields{display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap}
		.aq-field{display:flex;flex-direction:column;gap:4px}
		.aq-field label{font-size:12px;font-weight:600;color:#2c3338}
		.aq-newname{width:260px;text-transform:uppercase}.aq-newval{width:260px}
		.aq-feedback{margin-top:8px;font-size:12.5px}
		.aq-fb-err{color:#b32d2e;font-weight:600;margin:4px 0}
		.aq-fb-warn{color:#7A4400;margin:4px 0}
		.aq-actions{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 4px}.aq-actions form{display:inline-block}
		.aq-log{width:100%;border-collapse:collapse;background:#fff;border:1px solid #dcdfe4;border-radius:8px;overflow:hidden;font-size:13px}
		.aq-log td{padding:8px 12px;border-bottom:1px solid #eef0f2}.aq-log tr:last-child td{border-bottom:0}
		.aq-when{white-space:nowrap;color:#6a7280;font-size:12px;width:160px}
		.aq-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:8px;vertical-align:middle}
		.aq-dot.crit{background:#b32d2e}.aq-dot.ok{background:#42A6FF}.aq-dot.info{background:#FFA642}
		@media (max-width:960px){
			.aq-table thead{display:none}
			.aq-table,.aq-table tbody,.aq-table tr,.aq-table td{display:block;width:100%;box-sizing:border-box}
			.aq-table tr{border-bottom:2px solid #dcdfe4;padding:8px 0}
			.aq-table td{border-bottom:0;padding:5px 12px}
			.aq-table td::before{content:attr(data-label);display:block;font-size:10px;text-transform:uppercase;letter-spacing:.4px;color:#6a7280;font-weight:700;margin-bottom:2px}
			.aq-act-col{min-width:0}
			.aq-desc{max-width:none}
		}
		@media (max-width:680px){
			.aq-hero{padding:14px 16px}
			.aq-health{margin-left:0}
			.aq-newname,.aq-newval{width:100%}
			.aq-field{flex:1 1 100%}
		}
		</style>';
	}

	/** Progressive-enhancement vanilla JS for search/filter, collapsible groups, inline edit, and key validation. */
	private static function script() {
		return <<<'JS'
<script>
(function(){
	var root = document.querySelector('.aq-sec');
	if (!root) return;
	var searchEl = document.getElementById('aq-search');
	var clearBtn = document.getElementById('aq-clear-filters');
	var matchEl = document.getElementById('aq-match-count');
	var emptyEl = document.getElementById('aq-empty-state');
	var unusedSec = document.getElementById('aq-unused');
	var chips = Array.prototype.slice.call(root.querySelectorAll('.aq-chip'));
	var groups = Array.prototype.slice.call(root.querySelectorAll('.aq-group-box'));
	var rows = Array.prototype.slice.call(root.querySelectorAll('.aq-row'));
	var unusedRows = Array.prototype.slice.call(root.querySelectorAll('.aq-unused-row'));
	var activeFilter = 'all';

	function readHash() {
		var h = (location.hash || '').replace(/^#/, '');
		if (!h || h.indexOf('filter=') === -1 && h.indexOf('q=') === -1) return;
		var params = new URLSearchParams(h);
		var f = params.get('filter');
		var q = params.get('q');
		if (f && chips.some(function(c){ return c.getAttribute('data-filter') === f; })) activeFilter = f;
		if (q !== null && searchEl && !searchEl.value) searchEl.value = q;
	}

	var initActive = root.querySelector('.aq-chip.is-active');
	if (initActive) activeFilter = initActive.getAttribute('data-filter') || 'all';
	readHash();

	function syncReturnFields(f, q) {
		root.querySelectorAll('input[name="aq_return_filter"]').forEach(function(el){ el.value = f; });
		root.querySelectorAll('input[name="aq_return_q"]').forEach(function(el){ el.value = q; });
	}

	function applyFilters(updateUrl) {
		var q = searchEl ? searchEl.value.trim().toLowerCase() : '';
		var shown = 0;
		var total = activeFilter === 'unused' ? unusedRows.length : rows.length;

		chips.forEach(function(c){
			var on = c.getAttribute('data-filter') === activeFilter;
			c.classList.toggle('is-active', on);
			c.setAttribute('aria-pressed', on ? 'true' : 'false');
		});

		if (activeFilter === 'unused') {
			groups.forEach(function(g){ g.hidden = true; });
			if (unusedSec) {
				unusedSec.hidden = false;
				unusedRows.forEach(function(r){
					var ok = !q || (r.getAttribute('data-search') || '').indexOf(q) !== -1;
					r.hidden = !ok;
					if (ok) shown++;
				});
			}
		} else {
			if (unusedSec) unusedSec.hidden = (activeFilter !== 'all' || q !== '');
			groups.forEach(function(g){
				var gShown = 0;
				var gRows = g.querySelectorAll('.aq-row');
				gRows.forEach(function(r){
					var st = r.getAttribute('data-status') || '';
					var att = r.getAttribute('data-attention') === '1';
					var fOk = activeFilter === 'all'
						|| (activeFilter === 'attention' && att)
						|| (activeFilter === 'optional' && (st === 'optional' || st === 'unset'))
						|| st === activeFilter;
					var qOk = !q || (r.getAttribute('data-search') || '').indexOf(q) !== -1;
					var vis = fOk && qOk;
					r.hidden = !vis;
					if (vis) { gShown++; shown++; }
				});
				g.hidden = gShown === 0;
				if (gShown > 0 && (q !== '' || activeFilter !== 'all')) g.open = true;
			});
		}

		if (matchEl) {
			matchEl.textContent = 'Showing ' + shown + ' of ' + total + (activeFilter === 'unused' ? ' unused secrets' : ' secrets');
		}
		if (emptyEl) emptyEl.hidden = shown > 0;
		if (clearBtn) clearBtn.hidden = (activeFilter === 'all' && q === '');
		syncReturnFields(activeFilter, q);

		if (updateUrl && history.replaceState) {
			var p = new URLSearchParams();
			if (activeFilter !== 'all') p.set('filter', activeFilter);
			if (q) p.set('q', q);
			var s = p.toString();
			history.replaceState(null, '', s ? ('#' + s) : (location.pathname + location.search));
		}
	}

	chips.forEach(function(c){
		c.addEventListener('click', function(){
			activeFilter = c.getAttribute('data-filter') || 'all';
			applyFilters(true);
		});
	});
	if (searchEl) searchEl.addEventListener('input', function(){ applyFilters(true); });
	function resetFilters() {
		activeFilter = 'all';
		if (searchEl) searchEl.value = '';
		applyFilters(true);
	}
	if (clearBtn) clearBtn.addEventListener('click', resetFilters);
	root.querySelectorAll('[data-aq-reset-filters]').forEach(function(b){ b.addEventListener('click', resetFilters); });
	root.querySelectorAll('[data-aq-set-filter]').forEach(function(b){
		b.addEventListener('click', function(){
			activeFilter = b.getAttribute('data-aq-set-filter') || 'all';
			applyFilters(true);
			var sec = document.getElementById('aq-secrets');
			if (sec) sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
		});
	});

	var expAll = document.getElementById('aq-expand-all');
	var colAll = document.getElementById('aq-collapse-all');
	if (expAll) expAll.addEventListener('click', function(){ groups.forEach(function(g){ if (!g.hidden) g.open = true; }); });
	if (colAll) colAll.addEventListener('click', function(){ groups.forEach(function(g){ g.open = false; }); });

	// Jump links open parent group and highlight target row
	root.querySelectorAll('.aq-jump-link').forEach(function(a){
		a.addEventListener('click', function(ev){
			var href = a.getAttribute('href') || '';
			if (href.charAt(0) !== '#') return;
			var target = document.getElementById(href.slice(1));
			if (!target) return;
			if (target.hidden) resetFilters();
			var det = target.closest('details.aq-group-box');
			if (det) det.open = true;
			target.classList.add('is-highlight');
			setTimeout(function(){ target.classList.remove('is-highlight'); }, 2200);
		});
	});

	// Non-destructive inline editors: focus on open, show/hide toggle, cancel, Esc
	root.querySelectorAll('.aq-edit-wrap').forEach(function(det){
		det.addEventListener('toggle', function(){
			if (det.open) {
				var inp = det.querySelector('input[name="value"]');
				if (inp) inp.focus();
			}
		});
		var cancel = det.querySelector('.aq-cancel-edit');
		function closeEditor() {
			var inp = det.querySelector('input[name="value"]');
			if (inp) { inp.value = ''; inp.type = 'password'; }
			var chk = det.querySelector('input[name="aq_confirm_overwrite"]');
			if (chk) chk.checked = false;
			det.open = false;
		}
		if (cancel) cancel.addEventListener('click', closeEditor);
		det.addEventListener('keydown', function(ev){
			if (ev.key === 'Escape') { ev.preventDefault(); closeEditor(); }
		});
	});

	root.querySelectorAll('.aq-toggle-vis').forEach(function(btn){
		btn.addEventListener('click', function(){
			var inp = btn.parentNode && btn.parentNode.querySelector('input');
			if (!inp) return;
			var show = inp.type === 'password';
			inp.type = show ? 'text' : 'password';
			btn.textContent = show ? 'Hide' : 'Show';
			btn.setAttribute('aria-pressed', show ? 'true' : 'false');
		});
	});

	// Add-secret inline key-name validation
	var metaEl = document.getElementById('aq-vault-meta');
	var addForm = document.getElementById('aq-add-form');
	var nameEl = document.getElementById('aq-add-name');
	var fbEl = document.getElementById('aq-add-feedback');
	var owWrap = document.getElementById('aq-add-overwrite-wrap');
	var owCheck = document.getElementById('aq-add-overwrite');
	if (metaEl && addForm && nameEl && fbEl) {
		var meta = {};
		try { meta = JSON.parse(metaEl.textContent || '{}'); } catch (e) {}
		var knownSet = Object.create(null);
		(meta.known || []).forEach(function(k){ knownSet[k] = true; });
		var inVaultSet = Object.create(null);
		(meta.inVault || []).forEach(function(k){ inVaultSet[k] = true; });
		var isSetMap = Object.create(null);
		(meta.isSet || []).forEach(function(k){ isSetMap[k] = true; });
		var aliases = meta.aliases || {};
		var allNames = meta.allNames || [];

		function validateAddName() {
			var raw = (nameEl.value || '').trim();
			fbEl.textContent = '';
			if (owWrap) owWrap.hidden = true;
			if (!raw) return { ok: false, error: 'Key name is required.' };
			var upper = raw.toUpperCase();
			if (!/^[A-Z][A-Z0-9_]*$/.test(upper)) {
				return { ok: false, error: 'Invalid characters: start with a letter and use only A–Z, 0–9, and underscores (_).' };
			}
			if (!knownSet[upper]) {
				var len = upper.length;
				if (len >= 6 && len % 2 === 0 && upper.slice(0, len / 2) === upper.slice(len / 2)) {
					var half = upper.slice(0, len / 2);
					return { ok: false, error: 'Key name looks pasted twice. Did you mean ' + half + '?', suggestion: half };
				}
				if (len >= 9 && len % 2 === 1 && upper.charAt((len - 1) / 2) === '_') {
					var h2 = upper.slice(0, (len - 1) / 2);
					if (h2 === upper.slice((len + 1) / 2)) {
						return { ok: false, error: 'Key name looks pasted twice. Did you mean ' + h2 + '?', suggestion: h2 };
					}
				}
				for (var i = 0; i < allNames.length; i++) {
					var kn = allNames[i];
					if (kn.length >= 4 && upper.split(kn).length - 1 >= 2) {
						return { ok: false, error: 'Key name contains ' + kn + ' twice. Did you mean ' + kn + '?', suggestion: kn };
					}
				}
			}
			if (upper.length > 128) return { ok: false, error: 'Key name is too long (maximum 128 characters).' };
			var canon = aliases[upper] || upper;
			var warns = [];
			if (canon !== upper && knownSet[canon]) warns.push('Alias of ' + canon + ' — saving will store under ' + canon + '.');
			if (!knownSet[canon]) warns.push('Custom key — not in SecretRegistry; no production code reads this unless you add it.');
			var inV = !!inVaultSet[canon];
			if (inV) warns.push('Already in vault — saving will overwrite the current value of ' + canon + '.');
			else if (isSetMap[canon]) warns.push('Currently active from environment/wp-config — saving will override it in the vault.');
			return { ok: true, warns: warns, inVault: inV, canon: canon };
		}

		function renderAddFeedback(showEmpty) {
			var res = validateAddName();
			fbEl.textContent = '';
			if (!res.ok) {
				if (!showEmpty && !(nameEl.value || '').trim()) return res;
				var p = document.createElement('div');
				p.className = 'aq-fb-err';
				p.textContent = res.error + ' ';
				if (res.suggestion) {
					var fix = document.createElement('button');
					fix.type = 'button';
					fix.className = 'button button-small';
					fix.textContent = 'Use ' + res.suggestion;
					fix.addEventListener('click', function(){
						nameEl.value = res.suggestion;
						renderAddFeedback(true);
					});
					p.appendChild(fix);
				}
				fbEl.appendChild(p);
				return res;
			}
			(res.warns || []).forEach(function(w){
				var d = document.createElement('div');
				d.className = 'aq-fb-warn';
				d.textContent = '⚠ ' + w;
				fbEl.appendChild(d);
			});
			if (owWrap) owWrap.hidden = !res.inVault;
			return res;
		}

		nameEl.addEventListener('input', function(){ renderAddFeedback(false); });
		nameEl.addEventListener('blur', function(){ renderAddFeedback(false); });
		if ((nameEl.value || '').trim()) renderAddFeedback(true);

		addForm.addEventListener('submit', function(ev){
			var res = renderAddFeedback(true);
			var valEl = document.getElementById('aq-add-val');
			if (!res.ok) { ev.preventDefault(); nameEl.focus(); return; }
			if (res.inVault && owCheck && !owCheck.checked) {
				ev.preventDefault();
				owCheck.focus();
				var p = document.createElement('div');
				p.className = 'aq-fb-err';
				p.textContent = 'Please confirm overwriting the existing vault value before saving.';
				fbEl.appendChild(p);
				return;
			}
			if (valEl && !valEl.value) {
				ev.preventDefault();
				valEl.focus();
				var pe = document.createElement('div');
				pe.className = 'aq-fb-err';
				pe.textContent = 'Secret value is required.';
				fbEl.appendChild(pe);
			}
		});
	}

	applyFilters(false);
})();
</script>
JS;
	}
}
