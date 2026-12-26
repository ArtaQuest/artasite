<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * External platform revenue ledger and creator ArtaCoin split (#356).
 *
 * Step 4 of auto-publish: revenue earned by auto-published content on external platforms
 * (YouTube, Shorts, Instagram, Facebook, X, Bluesky, TikTok, SoundCloud, etc.) is recorded
 * idempotently per (kind, item_id, period, platform) in `aq_external_revenue` and credited
 * to the item's content creator using the canonical `Economy::TIER_SHARE` ladder:
 *
 *   - Quester :   0%
 *   - Creator :  50%
 *   - Expert  :  70%
 *   - Pioneer :  90%
 *   - Legend  : 100%
 *
 * Net-revenue -> ArtaCoins conversion (no invented rate, always round down):
 *   1 ₳ = 1 mg gold, 1 troy oz = 31,103.477 mg (`Economy::gold_oz_usd()`).
 *   For non-USD statements, `aq_fx_rates` (USD-base, matching `Economy::reserve_data()`)
 *   converts local currency to USD: `net_usd = (net_cents / 100) / fx_rate[currency]`.
 *   Then:
 *     net_coins        = floor( ( net_usd * 31103.477 ) / Economy::gold_oz_usd() )
 *     credited_coins   = intdiv( net_coins * round( Economy::creator_share(creator_id) * 10000 ), 10000 )
 *     foundation_coins = net_coins - credited_coins
 *
 * Economy & reserve invariants:
 *   - Creator coins are credited through `Economy::credit_coins()` with reason `'ext_rev'` and
 *     ref `'extrev:<kind>:<item_id>:<period>:<platform>'`.
 *   - Gold backing grows by `net_coins` via `Economy::add_backing( $net_coins )` so the
 *     foundation's unminted share stays in reserve and `Economy::verify_projections()` +
 *     `Economy::verify_reserve()` (`backing_mg >= coins_issued`) remain intact.
 *   - Cash-out uses the existing Stripe Connect Express flow (`Economy::payout_*`, `Stripe.php`);
 *     this class never adds a second payout rail.
 *   - Never invents revenue: statements enter only via admin-only CSV/JSON import or manual
 *     admin entry.
 */
final class ExternalRevenue {

	const TABLE          = 'aq_external_revenue';
	const TABLE_VERSION  = '1';
	const VERSION_OPTION = 'aq_external_revenue_version';
	const LEDGER_REASON  = 'ext_rev';
	const MG_PER_TROY_OZ = 31103.477;

	const MAX_IMPORT_ROWS = 500;
	const MAX_CSV_BYTES   = 2097152; // 2 MiB

	const ALLOWED_KINDS = [
		'track',
		'film',
		'animation',
		'illustration',
		'book',
		'notebook',
		'lyric_video',
		'course',
	];

	/** Map content kinds to [ table_key, creator_column ] for authoritative fallback attribution. */
	const KIND_TABLES = [
		'track'        => [ 'aq_tracks', 'author_id' ],
		'film'         => [ 'aq_films', 'author_id' ],
		'animation'    => [ 'aq_animations', 'author_id' ],
		'illustration' => [ 'aq_illustrations', 'author_id' ],
		'book'         => [ 'aq_documents', 'author_id' ],
		'notebook'     => [ 'aq_notebooks', 'author_id' ],
		'course'       => [ 'aq_courses', 'author_id' ],
	];

	/** Explicit allowlist of optional table keys probed by table_exists(). */
	const ALLOWED_LOOKUP_TABLES = [
		'aq_autopublish_jobs',
		'aq_autopublish_outbox',
		'aq_tracks',
		'aq_films',
		'aq_animations',
		'aq_illustrations',
		'aq_documents',
		'aq_notebooks',
		'aq_courses',
		'aq_external_revenue',
	];

	/** Test seams (null in production). */
	public static $clock_fn               = null;
	public static $distribution_lookup_fn = null;

	/** Current unix timestamp (respects test seam). */
	public static function now() {
		if ( is_callable( self::$clock_fn ) ) {
			return (int) call_user_func( self::$clock_fn );
		}
		return class_exists( 'AQ\\Data' ) ? Data::now() : time();
	}

	/** Self-installed storage — isolated from Schema::VERSION. */
	public static function ensure_table() {
		if ( function_exists( 'get_option' ) && get_option( self::VERSION_OPTION ) === self::TABLE_VERSION ) {
			return;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$t       = Data::t( self::TABLE );
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$sql     = "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			platform VARCHAR(32) NOT NULL DEFAULT '',
			kind VARCHAR(32) NOT NULL DEFAULT '',
			item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			creator_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			period VARCHAR(16) NOT NULL DEFAULT '',
			gross_cents BIGINT NOT NULL DEFAULT 0,
			fees_cents BIGINT NOT NULL DEFAULT 0,
			net_cents BIGINT NOT NULL DEFAULT 0,
			currency CHAR(3) NOT NULL DEFAULT 'USD',
			source_ref VARCHAR(191) NOT NULL DEFAULT '',
			external_post_id VARCHAR(191) NOT NULL DEFAULT '',
			gold_oz_usd DECIMAL(12,4) NOT NULL DEFAULT 0,
			fx_rate DECIMAL(14,6) NOT NULL DEFAULT 1,
			tier VARCHAR(20) NOT NULL DEFAULT 'Quester',
			creator_share DECIMAL(5,4) NOT NULL DEFAULT 0,
			net_coins BIGINT UNSIGNED NOT NULL DEFAULT 0,
			credited_coins BIGINT UNSIGNED NOT NULL DEFAULT 0,
			foundation_coins BIGINT UNSIGNED NOT NULL DEFAULT 0,
			ledger_ref VARCHAR(191) NOT NULL DEFAULT '',
			coin_ledger_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY uq_item_period_platform (kind, item_id, period, platform),
			KEY idx_creator_created (creator_id, id),
			KEY idx_period_platform (period, platform),
			KEY idx_ext_post (platform, external_post_id)
		) {$charset};";
		if ( function_exists( 'dbDelta' ) ) {
			dbDelta( $sql );
		} else {
			$wpdb->query( $sql );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::VERSION_OPTION, self::TABLE_VERSION, false );
		}
	}

	/** Canonical coin-ledger reference for one (kind, item_id, period, platform) revenue row. */
	public static function ledger_ref( $kind, $item_id, $period, $platform ) {
		return substr(
			'extrev:' . self::clean_kind( $kind ) . ':' . (int) $item_id . ':' . self::clean_period( $period ) . ':' . self::clean_platform( $platform ),
			0,
			191
		);
	}

	/** Normalize platform slug: lowercase [a-z0-9_-], length 2..32. */
	public static function clean_platform( $raw ) {
		$p = strtolower( trim( (string) $raw ) );
		$p = preg_replace( '/[^a-z0-9_-]/', '', $p );
		if ( strlen( $p ) < 2 || strlen( $p ) > 32 ) {
			return '';
		}
		return $p;
	}

	/** Normalize content kind against ALLOWED_KINDS. */
	public static function clean_kind( $raw ) {
		$k = strtolower( trim( (string) $raw ) );
		return in_array( $k, self::ALLOWED_KINDS, true ) ? $k : '';
	}

	/** Normalize accounting period: strict YYYY-MM (months 01..12). */
	public static function clean_period( $raw ) {
		$p = trim( (string) $raw );
		if ( preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $p ) ) {
			return $p;
		}
		return '';
	}

	/** Normalize 3-letter ISO currency code (default USD). */
	public static function clean_currency( $raw ) {
		$c = strtoupper( trim( (string) $raw ) );
		if ( $c === '' ) {
			return 'USD';
		}
		return preg_match( '/^[A-Z]{3}$/', $c ) ? $c : '';
	}

	/**
	 * Convert net revenue cents in `$currency` to whole ArtaCoins (1 ₳ = 1 mg gold),
	 * always rounding DOWN via floor(). Never invents a gold or FX rate.
	 *
	 * @return array [ ok, coins, gold_oz_usd, fx_rate, net_usd, error, message ]
	 */
	public static function net_to_coins( $net_cents, $currency = 'USD', $gold_oz_usd = null, $fx_rates = null ) {
		$net_cents = (int) $net_cents;
		$currency  = self::clean_currency( $currency );
		if ( $currency === '' ) {
			return [ 'ok' => false, 'error' => 'bad_currency', 'message' => 'Currency must be a 3-letter ISO code (e.g. USD).' ];
		}
		if ( $net_cents < 0 ) {
			return [ 'ok' => false, 'error' => 'negative_net', 'message' => 'Net revenue cannot be negative.' ];
		}

		$oz = $gold_oz_usd !== null ? (float) $gold_oz_usd : (float) Economy::gold_oz_usd();
		if ( ! is_finite( $oz ) || $oz <= 0.0 ) {
			return [ 'ok' => false, 'error' => 'gold_price_unavailable', 'message' => 'Gold spot price (Economy::gold_oz_usd) is unavailable; refusing to invent a conversion rate.' ];
		}

		$fx_rate = 1.0;
		if ( $currency !== 'USD' ) {
			$rates   = is_array( $fx_rates ) ? $fx_rates : get_option( 'aq_fx_rates', [] );
			$fx_rate = ( is_array( $rates ) && isset( $rates[ $currency ] ) && is_numeric( $rates[ $currency ] ) )
				? (float) $rates[ $currency ]
				: 0.0;
			if ( ! is_finite( $fx_rate ) || $fx_rate <= 0.0 ) {
				return [ 'ok' => false, 'error' => 'unsupported_currency', 'message' => 'No USD FX rate available in aq_fx_rates for ' . $currency . '.' ];
			}
		}

		if ( $net_cents === 0 ) {
			return [
				'ok'          => true,
				'coins'       => 0,
				'gold_oz_usd' => $oz,
				'fx_rate'     => $fx_rate,
				'net_usd'     => 0.0,
			];
		}

		$net_usd = ( $net_cents / 100.0 ) / $fx_rate;
		$coins   = (int) floor( ( $net_usd * self::MG_PER_TROY_OZ ) / $oz );
		if ( $coins < 0 ) {
			$coins = 0;
		}
		return [
			'ok'          => true,
			'coins'       => $coins,
			'gold_oz_usd' => $oz,
			'fx_rate'     => $fx_rate,
			'net_usd'     => $net_usd,
		];
	}

	/**
	 * Split whole net coins between the creator (by Economy::creator_share) and the foundation.
	 * Uses integer basis-point arithmetic (`intdiv`) so floor rounding is exact (no float drift).
	 *
	 * @return array [ tier, creator_share, credited_coins, foundation_coins ]
	 */
	public static function split_coins( $net_coins, $creator_id ) {
		$net_coins  = max( 0, (int) $net_coins );
		$creator_id = (int) $creator_id;
		$points     = $creator_id > 0 ? Economy::points_balance( $creator_id ) : 0;
		$tier       = Economy::tier( $points );
		$share      = $creator_id > 0 ? (float) Economy::creator_share( $creator_id ) : 0.0;
		$share      = max( 0.0, min( 1.0, $share ) );
		$share_bps  = (int) round( $share * 10000 );
		$credited   = $net_coins > 0 && $share_bps > 0 ? intdiv( $net_coins * $share_bps, 10000 ) : 0;
		$foundation = $net_coins - $credited;
		return [
			'tier'             => $tier,
			'creator_share'    => $share,
			'credited_coins'   => $credited,
			'foundation_coins' => $foundation,
		];
	}

	/**
	 * Map an external platform post (or explicit kind+item_id) to its authoritative
	 * (kind, item_id, creator_id, external_post_id) via the #354 distribution log
	 * (`aq_autopublish_jobs`), falling back to #353 outbox (`aq_autopublish_outbox`)
	 * and studio content tables when kind+item_id are provided directly.
	 */
	public static function resolve_attribution( array $input ) {
		$platform         = self::clean_platform( $input['platform'] ?? '' );
		$kind             = self::clean_kind( $input['kind'] ?? '' );
		$item_id          = (int) ( $input['item_id'] ?? 0 );
		$external_post_id = self::clip_text( (string) ( $input['external_post_id'] ?? $input['platform_post_id'] ?? '' ), 191 );
		$given_creator_id = (int) ( $input['creator_id'] ?? 0 );

		$resolved_kind    = $kind;
		$resolved_item_id = $item_id;
		$resolved_creator = 0;
		$resolved_post_id = $external_post_id;

		// 1. Distribution log lookup (#354: aq_autopublish_jobs) by (platform, external_post_id).
		if ( $external_post_id !== '' && $platform !== '' ) {
			$job = self::lookup_distribution_by_post( $platform, $external_post_id );
			if ( is_array( $job ) && ! empty( $job['kind'] ) && (int) ( $job['item_id'] ?? 0 ) > 0 ) {
				$job_kind    = self::clean_kind( $job['kind'] );
				$job_item_id = (int) $job['item_id'];
				$job_creator = (int) ( $job['creator_id'] ?? 0 );
				if ( $resolved_kind !== '' && $resolved_kind !== $job_kind ) {
					return [ 'ok' => false, 'error' => 'item_mismatch', 'message' => 'Provided kind disagrees with distribution log for this external_post_id.' ];
				}
				if ( $resolved_item_id > 0 && $resolved_item_id !== $job_item_id ) {
					return [ 'ok' => false, 'error' => 'item_mismatch', 'message' => 'Provided item_id disagrees with distribution log for this external_post_id.' ];
				}
				$resolved_kind    = $job_kind;
				$resolved_item_id = $job_item_id;
				if ( $job_creator > 0 ) {
					$resolved_creator = $job_creator;
				}
			}
		}

		// 2. If (kind, item_id) are known, check #354 distribution log by (kind, item_id, platform).
		if ( $resolved_kind !== '' && $resolved_item_id > 0 && ( $resolved_creator <= 0 || $resolved_post_id === '' ) ) {
			$job = self::lookup_distribution_by_item( $resolved_kind, $resolved_item_id, $platform );
			if ( is_array( $job ) ) {
				if ( $resolved_creator <= 0 && (int) ( $job['creator_id'] ?? 0 ) > 0 ) {
					$resolved_creator = (int) $job['creator_id'];
				}
				if ( $resolved_post_id === '' && ! empty( $job['platform_post_id'] ) ) {
					$resolved_post_id = self::clip_text( (string) $job['platform_post_id'], 191 );
				}
			}
		}

		// 3. Fallback to #353 outbox (`aq_autopublish_outbox`) if present.
		if ( $resolved_kind !== '' && $resolved_item_id > 0 && $resolved_creator <= 0 ) {
			$resolved_creator = self::lookup_outbox_creator( $resolved_kind, $resolved_item_id );
		}

		// 4. Fallback to studio content tables (`aq_tracks`, `aq_films`, etc.).
		if ( $resolved_kind !== '' && $resolved_item_id > 0 && $resolved_creator <= 0 ) {
			$resolved_creator = self::lookup_item_creator( $resolved_kind, $resolved_item_id );
		}

		if ( $resolved_kind === '' || $resolved_item_id <= 0 ) {
			return [
				'ok'      => false,
				'error'   => 'unmapped_post',
				'message' => 'Could not map revenue row to an ArtaQuest item (provide a mapped external_post_id or valid kind + item_id).',
			];
		}

		if ( $resolved_creator > 0 && $given_creator_id > 0 && $given_creator_id !== $resolved_creator ) {
			return [
				'ok'      => false,
				'error'   => 'creator_mismatch',
				'message' => 'Provided creator_id does not match the item owner.',
			];
		}

		$final_creator = $resolved_creator > 0 ? $resolved_creator : $given_creator_id;
		if ( $final_creator <= 0 ) {
			return [
				'ok'      => false,
				'error'   => 'unattributed_item',
				'message' => 'Could not determine content creator for ' . $resolved_kind . '#' . $resolved_item_id . '.',
			];
		}

		return [
			'ok'               => true,
			'kind'             => $resolved_kind,
			'item_id'          => $resolved_item_id,
			'creator_id'       => $final_creator,
			'external_post_id' => $resolved_post_id,
		];
	}

	/**
	 * Record one external revenue row idempotently and credit the creator's tier-ladder share.
	 *
	 * @param array $row Row fields (platform, period, gross/gross_cents, fees/fees_cents, net/net_cents,
	 *                   currency, source_ref, external_post_id | kind+item_id, optional creator_id).
	 * @return array Structured result: [ ok, status ('recorded'|'duplicate'|'error'), ... ]
	 */
	public static function record_row( array $row ) {
		self::ensure_table();

		$platform = self::clean_platform( $row['platform'] ?? '' );
		if ( $platform === '' ) {
			return [ 'ok' => false, 'status' => 'error', 'error' => 'bad_platform', 'message' => 'Invalid platform.' ];
		}

		$period = self::clean_period( $row['period'] ?? '' );
		if ( $period === '' ) {
			return [ 'ok' => false, 'status' => 'error', 'error' => 'bad_period', 'message' => 'Period must be YYYY-MM.' ];
		}

		$amounts = self::parse_amounts( $row );
		if ( ! $amounts['ok'] ) {
			return array_merge( [ 'status' => 'error' ], $amounts );
		}
		$gross_cents = $amounts['gross_cents'];
		$fees_cents  = $amounts['fees_cents'];
		$net_cents   = $amounts['net_cents'];

		$currency = self::clean_currency( $row['currency'] ?? 'USD' );
		if ( $currency === '' ) {
			return [ 'ok' => false, 'status' => 'error', 'error' => 'bad_currency', 'message' => 'Invalid currency.' ];
		}

		$source_ref = self::clip_text( (string) ( $row['source_ref'] ?? '' ), 191 );

		$attr = self::resolve_attribution( array_merge( $row, [ 'platform' => $platform ] ) );
		if ( ! $attr['ok'] ) {
			return array_merge( [ 'status' => 'error' ], $attr );
		}
		$kind             = $attr['kind'];
		$item_id          = (int) $attr['item_id'];
		$creator_id       = (int) $attr['creator_id'];
		$external_post_id = (string) $attr['external_post_id'];

		$conv = self::net_to_coins( $net_cents, $currency );
		if ( ! $conv['ok'] ) {
			return array_merge( [ 'status' => 'error' ], $conv );
		}
		$net_coins   = (int) $conv['coins'];
		$gold_oz_usd = (float) $conv['gold_oz_usd'];
		$fx_rate     = (float) $conv['fx_rate'];

		$split            = self::split_coins( $net_coins, $creator_id );
		$tier             = (string) $split['tier'];
		$creator_share    = (float) $split['creator_share'];
		$credited_coins   = (int) $split['credited_coins'];
		$foundation_coins = (int) $split['foundation_coins'];

		$ledger_ref = self::ledger_ref( $kind, $item_id, $period, $platform );
		$t          = Data::t( self::TABLE );

		// 1. Fast idempotency check on (kind, item_id, period, platform).
		$existing = Data::one(
			"SELECT * FROM {$t} WHERE kind = %s AND item_id = %d AND period = %s AND platform = %s LIMIT 1",
			[ $kind, $item_id, $period, $platform ]
		);
		if ( $existing ) {
			return [
				'ok'               => true,
				'status'           => 'duplicate',
				'id'               => (int) $existing['id'],
				'platform'         => $platform,
				'kind'             => $kind,
				'item_id'          => $item_id,
				'creator_id'       => (int) $existing['creator_id'],
				'period'           => $period,
				'net_coins'        => (int) $existing['net_coins'],
				'credited_coins'   => (int) $existing['credited_coins'],
				'foundation_coins' => (int) $existing['foundation_coins'],
				'ledger_ref'       => (string) $existing['ledger_ref'],
				'coin_ledger_id'   => (int) $existing['coin_ledger_id'],
			];
		}

		// 2. Belt-and-braces check against aq_coin_ledger before inserting.
		$existing_ledger = (int) Data::col(
			'SELECT id FROM ' . Data::t( 'aq_coin_ledger' ) . ' WHERE reason = %s AND ref = %s LIMIT 1',
			[ self::LEDGER_REASON, $ledger_ref ]
		);
		if ( $existing_ledger > 0 ) {
			return [
				'ok'               => true,
				'status'           => 'duplicate',
				'id'               => 0,
				'platform'         => $platform,
				'kind'             => $kind,
				'item_id'          => $item_id,
				'creator_id'       => $creator_id,
				'period'           => $period,
				'net_coins'        => $net_coins,
				'credited_coins'   => 0,
				'foundation_coins' => 0,
				'ledger_ref'       => $ledger_ref,
				'coin_ledger_id'   => $existing_ledger,
			];
		}

		// 3. Claim the UNIQUE slot in aq_external_revenue FIRST so concurrent imports cannot double-credit.
		global $wpdb;
		$now  = self::now();
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$ok   = $wpdb->insert(
			$t,
			[
				'platform'         => $platform,
				'kind'             => $kind,
				'item_id'          => $item_id,
				'creator_id'       => $creator_id,
				'period'           => $period,
				'gross_cents'      => $gross_cents,
				'fees_cents'       => $fees_cents,
				'net_cents'        => $net_cents,
				'currency'         => $currency,
				'source_ref'       => $source_ref,
				'external_post_id' => $external_post_id,
				'gold_oz_usd'      => round( $gold_oz_usd, 4 ),
				'fx_rate'          => round( $fx_rate, 6 ),
				'tier'             => $tier,
				'creator_share'    => round( $creator_share, 4 ),
				'net_coins'        => $net_coins,
				'credited_coins'   => $credited_coins,
				'foundation_coins' => $foundation_coins,
				'ledger_ref'       => $ledger_ref,
				'coin_ledger_id'   => 0,
				'created'          => $now,
			]
		);
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}

		if ( ! $ok ) {
			$race = Data::one(
				"SELECT * FROM {$t} WHERE kind = %s AND item_id = %d AND period = %s AND platform = %s LIMIT 1",
				[ $kind, $item_id, $period, $platform ]
			);
			if ( $race ) {
				return [
					'ok'               => true,
					'status'           => 'duplicate',
					'id'               => (int) $race['id'],
					'platform'         => $platform,
					'kind'             => $kind,
					'item_id'          => $item_id,
					'creator_id'       => (int) $race['creator_id'],
					'period'           => $period,
					'net_coins'        => (int) $race['net_coins'],
					'credited_coins'   => (int) $race['credited_coins'],
					'foundation_coins' => (int) $race['foundation_coins'],
					'ledger_ref'       => (string) $race['ledger_ref'],
					'coin_ledger_id'   => (int) $race['coin_ledger_id'],
				];
			}
			return [ 'ok' => false, 'status' => 'error', 'error' => 'db_insert_failed', 'message' => 'Could not record external revenue row.' ];
		}

		$row_id         = (int) $wpdb->insert_id;
		$coin_ledger_id = 0;

		// 4. Credit the creator via Economy::credit_coins() and grow the gold reserve by net_coins.
		if ( $credited_coins > 0 ) {
			$coin_ledger_id = Economy::credit_coins( $creator_id, $credited_coins, self::LEDGER_REASON, $ledger_ref );
			if ( $coin_ledger_id <= 0 ) {
				// Roll back the ledger claim so a retry can succeed cleanly.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE id = %d", $row_id ) );
				return [ 'ok' => false, 'status' => 'error', 'error' => 'coin_credit_failed', 'message' => 'Coin ledger credit failed; revenue row rolled back.' ];
			}
			Data::update( self::TABLE, [ 'coin_ledger_id' => $coin_ledger_id ], [ 'id' => $row_id ] );
		}

		// External net revenue brings fiat into the Foundation covering all `net_coins` mg of gold:
		// `credited_coins` go to the creator (`coins_issued`), `foundation_coins` stay unminted in reserve.
		if ( $net_coins > 0 ) {
			Economy::add_backing( $net_coins );
		}

		return [
			'ok'               => true,
			'status'           => 'recorded',
			'id'               => $row_id,
			'platform'         => $platform,
			'kind'             => $kind,
			'item_id'          => $item_id,
			'creator_id'       => $creator_id,
			'period'           => $period,
			'gross_cents'      => $gross_cents,
			'fees_cents'       => $fees_cents,
			'net_cents'        => $net_cents,
			'currency'         => $currency,
			'source_ref'       => $source_ref,
			'external_post_id' => $external_post_id,
			'tier'             => $tier,
			'creator_share'    => $creator_share,
			'net_coins'        => $net_coins,
			'credited_coins'   => $credited_coins,
			'foundation_coins' => $foundation_coins,
			'ledger_ref'       => $ledger_ref,
			'coin_ledger_id'   => $coin_ledger_id,
			'created'          => $now,
		];
	}

	/** Import a batch of revenue row arrays (up to MAX_IMPORT_ROWS). */
	public static function import_rows( array $rows ) {
		if ( count( $rows ) > self::MAX_IMPORT_ROWS ) {
			return [
				'ok'      => false,
				'error'   => 'too_many_rows',
				'message' => 'Maximum ' . self::MAX_IMPORT_ROWS . ' rows per import.',
			];
		}

		$imported             = 0;
		$duplicates           = 0;
		$errors               = [];
		$items                = [];
		$total_net_coins      = 0;
		$total_credited_coins = 0;
		$total_foundation     = 0;

		foreach ( array_values( $rows ) as $idx => $row ) {
			if ( ! is_array( $row ) ) {
				$errors[] = [ 'row' => $idx + 1, 'error' => 'bad_row', 'message' => 'Row must be an object.' ];
				continue;
			}
			$res = self::record_row( $row );
			if ( ! empty( $res['ok'] ) && ( $res['status'] ?? '' ) === 'recorded' ) {
				$imported++;
				$total_net_coins      += (int) $res['net_coins'];
				$total_credited_coins += (int) $res['credited_coins'];
				$total_foundation     += (int) $res['foundation_coins'];
				$items[]               = $res;
			} elseif ( ! empty( $res['ok'] ) && ( $res['status'] ?? '' ) === 'duplicate' ) {
				$duplicates++;
				$items[] = $res;
			} else {
				$errors[] = [
					'row'     => $idx + 1,
					'error'   => (string) ( $res['error'] ?? 'error' ),
					'message' => (string) ( $res['message'] ?? 'Failed to record row.' ),
				];
			}
		}

		return [
			'ok'                     => empty( $errors ) || $imported > 0 || $duplicates > 0,
			'imported'               => $imported,
			'duplicates'             => $duplicates,
			'error_count'            => count( $errors ),
			'errors'                 => $errors,
			'total_net_coins'        => $total_net_coins,
			'total_credited_coins'   => $total_credited_coins,
			'total_foundation_coins' => $total_foundation,
			'items'                  => $items,
		];
	}

	/**
	 * Parse a CSV statement into row associative arrays.
	 * Expected header columns (case-insensitive, flexible order):
	 *   platform, period, kind, item_id, external_post_id, creator_id,
	 *   gross | gross_cents, fees | fees_cents, net | net_cents, currency, source_ref
	 */
	public static function parse_csv( $csv ) {
		$csv = (string) $csv;
		if ( strlen( $csv ) > self::MAX_CSV_BYTES ) {
			return [ 'ok' => false, 'error' => 'csv_too_large', 'message' => 'CSV exceeds 2 MB limit.' ];
		}
		// Strip UTF-8 BOM if present.
		if ( substr( $csv, 0, 3 ) === "\xEF\xBB\xBF" ) {
			$csv = substr( $csv, 3 );
		}
		$csv = trim( $csv );
		if ( $csv === '' ) {
			return [ 'ok' => false, 'error' => 'empty_csv', 'message' => 'CSV payload is empty.' ];
		}

		$fh = fopen( 'php://temp', 'r+' );
		if ( ! $fh ) {
			return [ 'ok' => false, 'error' => 'csv_parse_failed', 'message' => 'Could not open CSV buffer.' ];
		}
		fwrite( $fh, $csv );
		rewind( $fh );

		$header = fgetcsv( $fh, 0, ',', '"', '' );
		if ( ! is_array( $header ) || count( $header ) < 2 ) {
			fclose( $fh );
			return [ 'ok' => false, 'error' => 'bad_csv_header', 'message' => 'CSV must include a header row.' ];
		}
		$keys = array_map( static function ( $h ) {
			return strtolower( trim( (string) $h ) );
		}, $header );

		$rows = [];
		while ( ( $cols = fgetcsv( $fh, 0, ',', '"', '' ) ) !== false ) {
			if ( count( $cols ) === 1 && trim( (string) $cols[0] ) === '' ) {
				continue; // blank line
			}
			if ( count( $rows ) >= self::MAX_IMPORT_ROWS ) {
				fclose( $fh );
				return [ 'ok' => false, 'error' => 'too_many_rows', 'message' => 'CSV exceeds ' . self::MAX_IMPORT_ROWS . ' row limit.' ];
			}
			$item = [];
			foreach ( $keys as $i => $k ) {
				if ( $k === '' ) {
					continue;
				}
				$item[ $k ] = isset( $cols[ $i ] ) ? trim( (string) $cols[ $i ] ) : '';
			}
			$rows[] = $item;
		}
		fclose( $fh );

		if ( empty( $rows ) ) {
			return [ 'ok' => false, 'error' => 'empty_csv', 'message' => 'CSV contains no data rows.' ];
		}
		return [ 'ok' => true, 'rows' => $rows ];
	}

	// ── REST endpoints ─────────────────────────────────────────────────────────

	/** Defense-in-depth admin check: cookie session with manage_options (never API tokens). */
	private static function is_admin() {
		if ( class_exists( 'AQ\\Api' ) && method_exists( 'AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return false;
		}
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	/**
	 * POST /external-revenue/import (admin-only, cookie session).
	 * Accepts:
	 *   - { csv: "..." }
	 *   - { rows: [ { ... }, ... ] }
	 *   - single manual entry { platform, period, ... }
	 */
	public static function rest_import( $req ) {
		if ( ! self::is_admin() ) {
			return Rest::err( 'forbidden', 'Administrator cookie session required.', 403 );
		}
		if ( Rest::throttle( 'ext_rev_import', 60, 3600 ) ) {
			return Rest::err( 'rate_limited', 'Too many imports — try again shortly.', 429 );
		}
		if ( (float) Economy::gold_oz_usd() <= 0.0 ) {
			return Rest::err( 'gold_price_unavailable', 'Gold spot price (Economy::gold_oz_usd) is unavailable.', 503 );
		}

		$csv  = Rest::p( $req, 'csv', null );
		$rows = Rest::p( $req, 'rows', null );

		if ( is_string( $csv ) && trim( $csv ) !== '' ) {
			$parsed = self::parse_csv( $csv );
			if ( ! $parsed['ok'] ) {
				return Rest::err( $parsed['error'], $parsed['message'], 400 );
			}
			$rows = $parsed['rows'];
		} elseif ( is_array( $rows ) ) {
			if ( empty( $rows ) ) {
				return Rest::err( 'empty_rows', 'Provide at least one revenue row.', 400 );
			}
		} else {
			// Manual single-row entry.
			$single = [];
			foreach ( [ 'platform', 'period', 'kind', 'item_id', 'external_post_id', 'platform_post_id', 'creator_id', 'gross', 'gross_cents', 'fees', 'fees_cents', 'net', 'net_cents', 'currency', 'source_ref' ] as $field ) {
				$v = Rest::p( $req, $field, null );
				if ( $v !== null ) {
					$single[ $field ] = $v;
				}
			}
			if ( empty( $single['platform'] ) && empty( $single['period'] ) ) {
				return Rest::err( 'bad_input', 'Provide csv, rows[], or a single revenue entry.', 400 );
			}
			$rows = [ $single ];
		}

		$res = self::import_rows( $rows );
		if ( isset( $res['error'] ) ) {
			return Rest::err( $res['error'], $res['message'], 400 );
		}
		return $res;
	}

	/**
	 * GET /external-revenue (admin-only, cookie session).
	 * Cursor-paginated ledger rows with optional platform, period, kind, creator_id filters.
	 */
	public static function rest_list( $req ) {
		if ( ! self::is_admin() ) {
			return Rest::err( 'forbidden', 'Administrator cookie session required.', 403 );
		}
		self::ensure_table();

		$where = [];
		$args  = [];

		$platform = self::clean_platform( Rest::p( $req, 'platform', '' ) );
		if ( $platform !== '' ) {
			$where[] = 'platform = %s';
			$args[]  = $platform;
		}
		$period = self::clean_period( Rest::p( $req, 'period', '' ) );
		if ( $period !== '' ) {
			$where[] = 'period = %s';
			$args[]  = $period;
		}
		$kind = self::clean_kind( Rest::p( $req, 'kind', '' ) );
		if ( $kind !== '' ) {
			$where[] = 'kind = %s';
			$args[]  = $kind;
		}
		$creator_id = Rest::pint( $req, 'creator_id', 0 );
		if ( $creator_id > 0 ) {
			$where[] = 'creator_id = %d';
			$args[]  = $creator_id;
		}

		$cursor = max( 0, Rest::pint( $req, 'cursor', 0 ) );
		$limit  = max( 1, min( 100, Rest::pint( $req, 'limit', 50 ) ) );
		$w_sql  = implode( ' AND ', $where );

		$page = Data::page( self::TABLE, $w_sql, $args, $cursor, $limit, 'DESC', 'id', [ '*' ] );
		$t    = Data::t( self::TABLE );
		$tot  = Data::one(
			"SELECT COUNT(*) AS row_count, COALESCE(SUM(net_coins),0) AS net_coins, COALESCE(SUM(credited_coins),0) AS credited_coins, COALESCE(SUM(foundation_coins),0) AS foundation_coins FROM {$t}" . ( $w_sql ? " WHERE {$w_sql}" : '' ),
			$args
		);

		return [
			'items'  => array_map( [ self::class, 'format_row' ], $page['items'] ),
			'next'   => $page['next'],
			'totals' => [
				'rows'             => (int) ( $tot['row_count'] ?? 0 ),
				'net_coins'        => (int) ( $tot['net_coins'] ?? 0 ),
				'credited_coins'   => (int) ( $tot['credited_coins'] ?? 0 ),
				'foundation_coins' => (int) ( $tot['foundation_coins'] ?? 0 ),
			],
		];
	}

	/**
	 * GET /external-revenue/mine (signed-in creator).
	 * Returns only the authenticated member's own external revenue rows + summary totals.
	 * Supports optional platform, period, kind, and item_id filters.
	 */
	public static function rest_mine( $req ) {
		$uid = Rest::uid();
		if ( $uid <= 0 ) {
			return Rest::err( 'auth', 'Please sign in.', 401 );
		}
		self::ensure_table();

		$where = [ 'creator_id = %d' ];
		$args  = [ $uid ];

		$platform = self::clean_platform( Rest::p( $req, 'platform', '' ) );
		if ( $platform !== '' ) {
			$where[] = 'platform = %s';
			$args[]  = $platform;
		}
		$period = self::clean_period( Rest::p( $req, 'period', '' ) );
		if ( $period !== '' ) {
			$where[] = 'period = %s';
			$args[]  = $period;
		}
		$kind = self::clean_kind( Rest::p( $req, 'kind', '' ) );
		if ( $kind !== '' ) {
			$where[] = 'kind = %s';
			$args[]  = $kind;
		}
		$item_id = Rest::pint( $req, 'item_id', 0 );
		if ( $item_id > 0 ) {
			$where[] = 'item_id = %d';
			$args[]  = $item_id;
		}

		$cursor = max( 0, Rest::pint( $req, 'cursor', 0 ) );
		$limit  = max( 1, min( 100, Rest::pint( $req, 'limit', 50 ) ) );
		$w_sql  = implode( ' AND ', $where );

		$page = Data::page( self::TABLE, $w_sql, $args, $cursor, $limit, 'DESC', 'id', [ '*' ] );
		$t    = Data::t( self::TABLE );
		$tot  = Data::one(
			"SELECT COUNT(*) AS row_count, COALESCE(SUM(net_coins),0) AS net_coins, COALESCE(SUM(credited_coins),0) AS credited_coins FROM {$t} WHERE {$w_sql}",
			$args
		);
		$points = Economy::points_balance( $uid );

		return [
			'items'  => array_map( [ self::class, 'format_row' ], $page['items'] ),
			'next'   => $page['next'],
			'totals' => [
				'rows'           => (int) ( $tot['row_count'] ?? 0 ),
				'net_coins'      => (int) ( $tot['net_coins'] ?? 0 ),
				'credited_coins' => (int) ( $tot['credited_coins'] ?? 0 ),
			],
			'tier'          => Economy::tier( $points ),
			'creator_share' => Economy::creator_share( $uid ),
			'coin_balance'  => Economy::coin_balance( $uid ),
		];
	}

	// ── Internal helpers ───────────────────────────────────────────────────────

	/** Format a DB row for REST responses with explicit scalar types. */
	private static function format_row( array $r ) {
		return [
			'id'               => (int) ( $r['id'] ?? 0 ),
			'platform'         => (string) ( $r['platform'] ?? '' ),
			'kind'             => (string) ( $r['kind'] ?? '' ),
			'item_id'          => (int) ( $r['item_id'] ?? 0 ),
			'creator_id'       => (int) ( $r['creator_id'] ?? 0 ),
			'period'           => (string) ( $r['period'] ?? '' ),
			'gross_cents'      => (int) ( $r['gross_cents'] ?? 0 ),
			'fees_cents'       => (int) ( $r['fees_cents'] ?? 0 ),
			'net_cents'        => (int) ( $r['net_cents'] ?? 0 ),
			'currency'         => (string) ( $r['currency'] ?? 'USD' ),
			'source_ref'       => (string) ( $r['source_ref'] ?? '' ),
			'external_post_id' => (string) ( $r['external_post_id'] ?? '' ),
			'gold_oz_usd'      => (float) ( $r['gold_oz_usd'] ?? 0 ),
			'fx_rate'          => (float) ( $r['fx_rate'] ?? 1 ),
			'tier'             => (string) ( $r['tier'] ?? 'Quester' ),
			'creator_share'    => (float) ( $r['creator_share'] ?? 0 ),
			'net_coins'        => (int) ( $r['net_coins'] ?? 0 ),
			'credited_coins'   => (int) ( $r['credited_coins'] ?? 0 ),
			'foundation_coins' => (int) ( $r['foundation_coins'] ?? 0 ),
			'ledger_ref'       => (string) ( $r['ledger_ref'] ?? '' ),
			'coin_ledger_id'   => (int) ( $r['coin_ledger_id'] ?? 0 ),
			'created'          => (int) ( $r['created'] ?? 0 ),
		];
	}

	/**
	 * Parse gross, fees, and net amounts from either *_cents integer fields or decimal currency strings/floats.
	 */
	private static function parse_amounts( array $row ) {
		$has_gross = self::has_value( $row, 'gross_cents' ) || self::has_value( $row, 'gross' );
		$has_fees  = self::has_value( $row, 'fees_cents' ) || self::has_value( $row, 'fees' );
		$has_net   = self::has_value( $row, 'net_cents' ) || self::has_value( $row, 'net' );

		if ( ! $has_gross && ! $has_net ) {
			return [ 'ok' => false, 'error' => 'missing_amount', 'message' => 'Provide net (or gross and fees) amount.' ];
		}

		$gross = $has_gross ? self::parse_money_cents( $row, 'gross_cents', 'gross' ) : null;
		$fees  = $has_fees ? self::parse_money_cents( $row, 'fees_cents', 'fees' ) : 0;
		$net   = $has_net ? self::parse_money_cents( $row, 'net_cents', 'net' ) : null;

		if ( ( $has_gross && $gross === null ) || ( $has_fees && $fees === null ) || ( $has_net && $net === null ) ) {
			return [ 'ok' => false, 'error' => 'bad_amount', 'message' => 'Monetary amounts must be valid non-negative numbers.' ];
		}

		if ( $gross === null ) {
			$gross = $net + $fees;
		}
		if ( $net === null ) {
			$net = $gross - $fees;
		}
		if ( $gross < 0 || $fees < 0 || $net < 0 ) {
			return [ 'ok' => false, 'error' => 'negative_net', 'message' => 'Gross, fees, and net amounts cannot be negative.' ];
		}
		if ( $has_gross && $has_net && ( $gross - $fees ) !== $net ) {
			return [ 'ok' => false, 'error' => 'amount_mismatch', 'message' => 'Net amount must equal gross minus fees.' ];
		}

		return [
			'ok'          => true,
			'gross_cents' => $gross,
			'fees_cents'  => $fees,
			'net_cents'   => $net,
		];
	}

	private static function has_value( array $row, $key ) {
		return array_key_exists( $key, $row ) && $row[ $key ] !== null && $row[ $key ] !== '';
	}

	private static function parse_money_cents( array $row, $cents_key, $major_key ) {
		if ( self::has_value( $row, $cents_key ) ) {
			$raw = $row[ $cents_key ];
			if ( is_int( $raw ) ) {
				return $raw >= 0 ? $raw : null;
			}
			if ( is_float( $raw ) && is_finite( $raw ) && $raw >= 0.0 && $raw <= 10000000000.0 && floor( $raw ) === $raw ) {
				return (int) $raw;
			}
			if ( is_string( $raw ) && preg_match( '/^\d+$/', trim( $raw ) ) ) {
				return (int) trim( $raw );
			}
			return null;
		}
		if ( self::has_value( $row, $major_key ) ) {
			$raw = is_string( $row[ $major_key ] ) ? trim( $row[ $major_key ] ) : $row[ $major_key ];
			if ( ! is_numeric( $raw ) ) {
				return null;
			}
			$f = (float) $raw;
			if ( ! is_finite( $f ) || $f < 0.0 || $f > 100000000.0 ) {
				return null;
			}
			return (int) round( $f * 100 );
		}
		return null;
	}

	private static function lookup_distribution_by_post( $platform, $external_post_id ) {
		if ( is_callable( self::$distribution_lookup_fn ) ) {
			return call_user_func( self::$distribution_lookup_fn, 'by_post', $platform, $external_post_id, '', 0 );
		}
		if ( ! self::table_exists( 'aq_autopublish_jobs' ) ) {
			return null;
		}
		$t = Data::t( 'aq_autopublish_jobs' );
		return Data::one(
			"SELECT kind, item_id, creator_id, platform_post_id FROM {$t} WHERE platform = %s AND platform_post_id = %s ORDER BY published_at DESC, id DESC LIMIT 1",
			[ $platform, $external_post_id ]
		);
	}

	private static function lookup_distribution_by_item( $kind, $item_id, $platform ) {
		if ( is_callable( self::$distribution_lookup_fn ) ) {
			return call_user_func( self::$distribution_lookup_fn, 'by_item', $platform, '', $kind, $item_id );
		}
		if ( ! self::table_exists( 'aq_autopublish_jobs' ) ) {
			return null;
		}
		$t = Data::t( 'aq_autopublish_jobs' );
		return Data::one(
			"SELECT kind, item_id, creator_id, platform_post_id FROM {$t} WHERE kind = %s AND item_id = %d AND platform = %s LIMIT 1",
			[ $kind, (int) $item_id, $platform ]
		);
	}

	private static function lookup_outbox_creator( $kind, $item_id ) {
		if ( ! self::table_exists( 'aq_autopublish_outbox' ) ) {
			return 0;
		}
		$t = Data::t( 'aq_autopublish_outbox' );
		return (int) Data::col(
			"SELECT creator_id FROM {$t} WHERE kind = %s AND item_id = %d LIMIT 1",
			[ $kind, (int) $item_id ]
		);
	}

	private static function lookup_item_creator( $kind, $item_id ) {
		if ( ! isset( self::KIND_TABLES[ $kind ] ) ) {
			return 0;
		}
		list( $table, $col ) = self::KIND_TABLES[ $kind ];
		if ( ! self::table_exists( $table ) ) {
			return 0;
		}
		$t = Data::t( $table );
		return (int) Data::col(
			"SELECT {$col} FROM {$t} WHERE id = %d LIMIT 1",
			[ (int) $item_id ]
		);
	}

	/** Check whether an optional allowlisted table exists without erroring on MySQL or SQLite. */
	private static function table_exists( $key ) {
		if ( ! in_array( (string) $key, self::ALLOWED_LOOKUP_TABLES, true ) ) {
			return false;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$t    = Data::t( $key );
		$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$hit  = false;
		try {
			$res = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t} WHERE 1 = %d LIMIT 1", 1 ) );
			// In MySQL/SQLite, a valid empty table returns null with no error; a missing table throws or sets last_error.
			$err = property_exists( $wpdb, 'last_error' ) ? (string) $wpdb->last_error : '';
			$hit = ( $err === '' && $res !== false );
		} catch ( \Throwable $e ) {
			$hit = false;
		} finally {
			if ( property_exists( $wpdb, 'last_error' ) ) {
				$wpdb->last_error = '';
			}
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev );
			}
		}
		return $hit;
	}

	private static function clip_text( $text, $max ) {
		$clean = trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $text ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $clean, 0, (int) $max );
		}
		return substr( $clean, 0, (int) $max );
	}
}
