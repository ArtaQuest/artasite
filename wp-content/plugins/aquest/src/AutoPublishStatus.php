<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Auto-publish status, earnings, and admin overview endpoints (#357, #450).
 *
 * Step 5 of auto-publish:
 *   - Creator view (`GET /autopublish/mine`): strictly owner-scoped to the signed-in user.
 *     Returns each of the creator's AI-published items from `aq_autopublish_outbox` (#353),
 *     including any scheduled `publish_at` timestamp, joined with per-platform distribution
 *     status and live URLs from `aq_autopublish_jobs` (#354) and creator earnings (credited
 *     ArtaCoins, tier, tier share) from `aq_external_revenue` (#356).
 *   - Admin overview (`GET /autopublish/admin`, `manage_options` only): queue overview,
 *     upcoming scheduled releases, per-platform connection state (configured / not connected,
 *     secret NAMES only — NEVER secret values), kill switch state (`aq_autopublish_enabled`,
 *     default OFF), and external revenue import summary.
 *   - Admin kill switch (`POST /autopublish/admin/toggle`, `manage_options` only): toggles
 *     `aq_autopublish_enabled` ON or OFF.
 *
 * Graceful degradation: if the downstream queue (#354) or revenue (#356) tables have not been
 * installed yet, reads degrade cleanly to stubbed defaults and flag `stubbed.queue` /
 * `stubbed.revenue` so the Studio & Admin UI remain functional without errors.
 */
final class AutoPublishStatus {

	const KILL_SWITCH_OPTION = 'aq_autopublish_enabled';
	const JOBS_TABLE         = 'aq_autopublish_jobs';
	const REVENUE_TABLE      = 'aq_external_revenue';

	const PLATFORMS = [
		'youtube',
		'shorts',
		'instagram',
		'facebook',
		'x',
		'bsky',
		'tiktok',
		'soundcloud',
		'linkedin',
		'threads',
	];

	const ALLOWED_KINDS = [
		'track',
		'film',
		'animation',
		'illustration',
		'book',
		'notebook',
		'lyric_video',
		'discussion',
	];

	/** Test seam for secret lookup (callable(string $name): string). Null in production (uses Secrets::get). */
	public static $secret_getter = null;

	/** Register owner-scoped creator and admin-only REST routes on rest_api_init. */
	public static function register_rest() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		$no_store = static function ( $out ) {
			if ( $out instanceof \WP_REST_Response ) {
				$out->header( 'Cache-Control', 'private, no-store' );
				return $out;
			}
			$res = new \WP_REST_Response( $out, 200 );
			$res->header( 'Cache-Control', 'private, no-store' );
			return $res;
		};
		$is_cookie_user = static function () {
			if ( class_exists( 'AQ\\Api' ) && method_exists( 'AQ\\Api', 'via_token' ) && Api::via_token() ) {
				return false;
			}
			return function_exists( 'is_user_logged_in' ) && is_user_logged_in();
		};
		$is_admin = static function () {
			if ( class_exists( 'AQ\\Api' ) && method_exists( 'AQ\\Api', 'via_token' ) && Api::via_token() ) {
				return false;
			}
			return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
		};

		register_rest_route( 'aq/v1', '/autopublish/mine', [
			'methods'             => 'GET',
			'callback'            => static function ( $req ) use ( $no_store ) {
				return $no_store( self::mine( $req ) );
			},
			'permission_callback' => $is_cookie_user,
		] );

		register_rest_route( 'aq/v1', '/autopublish/admin', [
			'methods'             => 'GET',
			'callback'            => static function ( $req ) use ( $no_store ) {
				return $no_store( self::admin_overview( $req ) );
			},
			'permission_callback' => $is_admin,
		] );

		register_rest_route( 'aq/v1', '/autopublish/admin/toggle', [
			'methods'             => 'POST',
			'callback'            => static function ( $req ) use ( $no_store ) {
				return $no_store( self::admin_toggle( $req ) );
			},
			'permission_callback' => $is_admin,
		] );

		register_rest_route( 'aq/v1', '/autopublish/admin/preflight', [
			'methods'             => 'GET',
			'callback'            => static function ( $req ) use ( $no_store ) {
				return $no_store( AutoPublishPreflight::rest_admin( $req ) );
			},
			'permission_callback' => $is_admin,
		] );
	}

	/** Whether auto-publish distribution is enabled (kill switch defaults OFF). */
	public static function is_enabled() {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		$raw = get_option( self::KILL_SWITCH_OPTION, '0' );
		return in_array( $raw, [ true, 1, '1', 'true', 'yes', 'on' ], true );
	}

	/** Normalize raw queue/outbox status to the canonical 5 UI statuses. */
	public static function normalize_status( $raw ) {
		$s = strtolower( trim( (string) $raw ) );
		switch ( $s ) {
			case 'published':
				return 'published';
			case 'failed':
			case 'dead':
			case 'error':
				return 'failed';
			case 'not_connected':
			case 'unconfigured':
				return 'not_connected';
			case 'skipped':
			case 'unpublished':
			case 'local_export_required':
				return 'skipped';
			case 'queued':
			case 'running':
			case 'retry':
			case 'pending':
			default:
				return 'pending';
		}
	}

	/** Check whether a prefixed AQ table exists in the active DB (MySQL + SQLite safe). */
	public static function table_exists( $table_key ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = Data::t( $table_key );
		$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		$prev_err = property_exists( $wpdb, 'last_error' ) ? (string) $wpdb->last_error : '';
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		$ok = false;
		try {
			$res = $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" );
			$err = property_exists( $wpdb, 'last_error' ) ? (string) $wpdb->last_error : '';
			$ok  = ( $err === '' && $res !== false );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = $prev_err;
		}
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
		return $ok;
	}

	/** Resolve a secret value using the test seam or AQ\Secrets (used ONLY for presence checks & scrubbing). */
	private static function read_secret( $name ) {
		if ( is_callable( self::$secret_getter ) ) {
			return (string) call_user_func( self::$secret_getter, (string) $name );
		}
		if ( class_exists( 'AQ\\Secrets' ) && method_exists( 'AQ\\Secrets', 'get' ) ) {
			return (string) Secrets::get( (string) $name );
		}
		return '';
	}

	/** Collect all currently configured platform secret values strictly for scrubbing error strings. */
	private static function configured_secret_values() {
		$vals = [];
		foreach ( self::PLATFORMS as $p ) {
			foreach ( LyricVideoPublisher::required_secrets( $p ) as $name ) {
				$v = trim( self::read_secret( $name ) );
				if ( $v !== '' ) {
					$vals[] = $v;
				}
			}
		}
		// Include optional X secrets that may exist.
		foreach ( [ 'X_PUBLISH_CLIENT_SECRET', 'X_PUBLISH_ACCESS_TOKEN' ] as $extra ) {
			$v = trim( self::read_secret( $extra ) );
			if ( $v !== '' ) {
				$vals[] = $v;
			}
		}
		return array_values( array_unique( $vals ) );
	}

	/** Scrub any secret values out of an error message before returning it in an API response. */
	public static function safe_error( $raw, array $secret_values = [] ) {
		$s = trim( (string) $raw );
		if ( $s === '' ) {
			return '';
		}
		if ( class_exists( 'AQ\\LyricVideoPublisher' ) && method_exists( 'AQ\\LyricVideoPublisher', 'scrub_secrets' ) ) {
			$s = LyricVideoPublisher::scrub_secrets( $s, $secret_values );
		}
		if ( strlen( $s ) > 240 ) {
			$s = substr( $s, 0, 237 ) . '...';
		}
		return $s;
	}

	/** Validate a platform live URL so only http(s) URLs are ever returned. */
	public static function safe_url( $raw ) {
		$u = trim( (string) $raw );
		if ( $u === '' ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $u ) ) {
			return '';
		}
		return $u;
	}

	/**
	 * Per-platform connection state: configured vs not_connected, with required secret NAMES only.
	 * Never returns secret values.
	 */
	public static function platform_connections() {
		$getter = static function ( $name ) {
			return self::read_secret( $name );
		};
		$out = [];
		foreach ( self::PLATFORMS as $p ) {
			$configured = class_exists( 'AQ\\LyricVideoPublisher' )
				? LyricVideoPublisher::is_configured( $p, $getter )
				: false;
			$required   = class_exists( 'AQ\\LyricVideoPublisher' )
				? LyricVideoPublisher::required_secrets( $p )
				: [];
			$missing    = [];
			foreach ( $required as $name ) {
				if ( trim( $getter( $name ) ) === '' ) {
					$missing[] = $name;
				}
			}
			// X supports either (refresh + client_id) OR direct access token.
			if ( $p === 'x' && $configured ) {
				$missing = [];
			}
			$out[] = [
				'platform'         => $p,
				'configured'       => (bool) $configured,
				'status'           => $configured ? 'configured' : 'not_connected',
				'required_secrets' => array_values( $required ),
				'missing_secrets'  => array_values( $missing ),
			];
		}
		return $out;
	}

	/** Resolve the creator's tier name and revenue share ratio from Economy.php. */
	private static function creator_tier_info( $uid ) {
		$tier  = 'Quester';
		$share = 0.0;
		if ( class_exists( 'AQ\\Economy' ) ) {
			try {
				$pts   = Economy::points_balance( (int) $uid );
				$tier  = Economy::tier( $pts );
				$share = (float) ( Economy::TIER_SHARE[ $tier ] ?? 0.0 );
			} catch ( \Throwable $e ) {
				$tier  = 'Quester';
				$share = 0.0;
			}
		}
		return [ $tier, $share ];
	}

	/**
	 * GET /autopublish/mine (auth: 'user', strictly owner-scoped).
	 * Optional query params: kind, item_id, limit (1..100).
	 */
	public static function mine( $req ) {
		$uid = Rest::uid();
		if ( $uid <= 0 ) {
			return Rest::err( 'unauthorized', 'Sign in to view your auto-publish status.', 401 );
		}

		$kind_raw = strtolower( trim( (string) Rest::p( $req, 'kind', '' ) ) );
		$kind     = '';
		if ( $kind_raw !== '' ) {
			if ( ! in_array( $kind_raw, self::ALLOWED_KINDS, true ) ) {
				return Rest::err( 'bad_kind', 'Unsupported content kind.', 400 );
			}
			$kind = $kind_raw;
		}
		$item_id = max( 0, Rest::pint( $req, 'item_id', 0 ) );
		$limit   = max( 1, min( 100, Rest::pint( $req, 'limit', 50 ) ) );

		$has_outbox  = self::table_exists( AutoPublishOutbox::TABLE );
		$has_queue   = self::table_exists( self::JOBS_TABLE );
		$has_revenue = self::table_exists( self::REVENUE_TABLE );

		[ $tier, $tier_share ] = self::creator_tier_info( $uid );
		$connections           = self::platform_connections();
		$conn_by_platform      = [];
		foreach ( $connections as $c ) {
			$conn_by_platform[ $c['platform'] ] = $c['configured'];
		}

		$outbox_rows = [];
		if ( $has_outbox ) {
			$t     = Data::t( AutoPublishOutbox::TABLE );
			$where = [ 'creator_id = %d' ];
			$args  = [ $uid ];
			if ( $kind !== '' ) {
				$where[] = 'kind = %s';
				$args[]  = $kind;
			}
			if ( $item_id > 0 ) {
				$where[] = 'item_id = %d';
				$args[]  = $item_id;
			}
			$args[]      = $limit;
			$sql         = "SELECT id, kind, item_id, creator_id, studio, ai_model, public_url, meta_json, status, created, updated FROM {$t} WHERE "
				. implode( ' AND ', $where ) . ' ORDER BY updated DESC, id DESC LIMIT %d';
			$outbox_rows = Data::all( $sql, $args );
		}

		// Load queue jobs for this creator in a single owner-scoped query if the queue table exists.
		$jobs_by_item = [];
		if ( $has_queue && ! empty( $outbox_rows ) ) {
			$jt            = Data::t( self::JOBS_TABLE );
			$secret_values = self::configured_secret_values();
			$jwhere        = [ 'creator_id = %d' ];
			$jargs         = [ $uid ];
			if ( $kind !== '' ) {
				$jwhere[] = 'kind = %s';
				$jargs[]  = $kind;
			}
			if ( $item_id > 0 ) {
				$jwhere[] = 'item_id = %d';
				$jargs[]  = $item_id;
			}
			$jrows = Data::all(
				"SELECT kind, item_id, platform, status, published_url, platform_post_id, attempts, next_attempt_at, last_error, updated_at FROM {$jt} WHERE "
					. implode( ' AND ', $jwhere ) . ' ORDER BY id ASC',
				$jargs
			);
			foreach ( $jrows as $jr ) {
				$k   = (string) ( $jr['kind'] ?? '' );
				$iid = (int) ( $jr['item_id'] ?? 0 );
				$pf  = strtolower( trim( (string) ( $jr['platform'] ?? '' ) ) );
				if ( $k === '' || $iid <= 0 || $pf === '' ) {
					continue;
				}
				$key                         = $k . ':' . $iid;
				$raw_st                      = strtolower( trim( (string) ( $jr['status'] ?? 'pending' ) ) );
				$jobs_by_item[ $key ][ $pf ] = [
					'platform'         => $pf,
					'status'           => self::normalize_status( $raw_st ),
					'raw_status'       => $raw_st,
					'url'              => self::safe_url( $jr['published_url'] ?? '' ),
					'external_post_id' => (string) ( $jr['platform_post_id'] ?? '' ),
					'attempts'         => (int) ( $jr['attempts'] ?? 0 ),
					'next_attempt_at'  => (int) ( $jr['next_attempt_at'] ?? 0 ),
					'updated_at'       => (int) ( $jr['updated_at'] ?? 0 ),
					'error'            => self::safe_error( $jr['last_error'] ?? '', $secret_values ),
				];
			}
		}

		// Load creator-scoped revenue rows if the revenue table exists.
		$rev_by_item        = [];
		$total_credited_rev = 0;
		$total_net_rev      = 0;
		if ( $has_revenue ) {
			$rt    = Data::t( self::REVENUE_TABLE );
			$where = [ 'creator_id = %d' ];
			$args  = [ $uid ];
			if ( $kind !== '' ) {
				$where[] = 'kind = %s';
				$args[]  = $kind;
			}
			if ( $item_id > 0 ) {
				$where[] = 'item_id = %d';
				$args[]  = $item_id;
			}
			$rrows = Data::all(
				"SELECT kind, item_id, platform, period, tier, creator_share, net_coins, credited_coins, created FROM {$rt} WHERE "
					. implode( ' AND ', $where ) . ' ORDER BY id DESC',
				$args
			);
			foreach ( $rrows as $rr ) {
				$k    = (string) ( $rr['kind'] ?? '' );
				$iid  = (int) ( $rr['item_id'] ?? 0 );
				$pf   = strtolower( trim( (string) ( $rr['platform'] ?? '' ) ) );
				$cred = (int) ( $rr['credited_coins'] ?? 0 );
				$net  = (int) ( $rr['net_coins'] ?? 0 );
				$total_credited_rev += $cred;
				$total_net_rev      += $net;
				$key                 = $k . ':' . $iid;
				if ( ! isset( $rev_by_item[ $key ] ) ) {
					$rev_by_item[ $key ] = [
						'credited_coins' => 0,
						'net_coins'      => 0,
						'entries'        => 0,
						'tier'           => (string) ( $rr['tier'] ?? $tier ),
						'tier_share'     => isset( $rr['creator_share'] ) ? (float) $rr['creator_share'] : $tier_share,
						'by_platform'    => [],
					];
				}
				$rev_by_item[ $key ]['credited_coins'] += $cred;
				$rev_by_item[ $key ]['net_coins']      += $net;
				$rev_by_item[ $key ]['entries']++;
				if ( $pf !== '' ) {
					$rev_by_item[ $key ]['by_platform'][ $pf ] = ( $rev_by_item[ $key ]['by_platform'][ $pf ] ?? 0 ) + $cred;
				}
			}
		}

		$items           = [];
		$published_posts = 0;
		$pending_posts   = 0;
		$failed_posts    = 0;

		foreach ( $outbox_rows as $orow ) {
			$k    = (string) ( $orow['kind'] ?? '' );
			$iid  = (int) ( $orow['item_id'] ?? 0 );
			$key  = $k . ':' . $iid;
			$meta = json_decode( (string) ( $orow['meta_json'] ?? '{}' ), true );
			if ( ! is_array( $meta ) ) {
				$meta = [];
			}
			$title         = trim( (string) ( $meta['title'] ?? '' ) );
			$publish_at    = trim( (string) ( $meta['publish_at'] ?? '' ) );
			$outbox_status = strtolower( trim( (string) ( $orow['status'] ?? 'pending' ) ) );

			$platforms = [];
			if ( isset( $jobs_by_item[ $key ] ) && ! empty( $jobs_by_item[ $key ] ) ) {
				foreach ( $jobs_by_item[ $key ] as $entry ) {
					$platforms[] = $entry;
				}
			} else {
				// Stubbed per-platform statuses when #354 queue table is not yet installed or has not expanded jobs.
				$target_list = ( isset( $meta['platforms'] ) && is_array( $meta['platforms'] ) && ! empty( $meta['platforms'] ) )
					? array_values( array_intersect( array_map( 'strtolower', $meta['platforms'] ), self::PLATFORMS ) )
					: self::PLATFORMS;
				if ( empty( $target_list ) ) {
					$target_list = self::PLATFORMS;
				}
				foreach ( $target_list as $pf ) {
					if ( $outbox_status === AutoPublishOutbox::STATUS_UNPUBLISHED ) {
						$st = 'skipped';
					} elseif ( ! empty( $conn_by_platform[ $pf ] ) ) {
						$st = 'pending';
					} else {
						$st = 'not_connected';
					}
					$platforms[] = [
						'platform'         => $pf,
						'status'           => $st,
						'raw_status'       => $st,
						'url'              => '',
						'external_post_id' => '',
						'attempts'         => 0,
						'next_attempt_at'  => 0,
						'updated_at'       => (int) ( $orow['updated'] ?? 0 ),
						'error'            => '',
					];
				}
			}

			foreach ( $platforms as $pe ) {
				if ( $pe['status'] === 'published' ) {
					$published_posts++;
				} elseif ( $pe['status'] === 'pending' ) {
					$pending_posts++;
				} elseif ( $pe['status'] === 'failed' ) {
					$failed_posts++;
				}
			}

			$earnings = $rev_by_item[ $key ] ?? [
				'credited_coins' => 0,
				'net_coins'      => 0,
				'entries'        => 0,
				'tier'           => $tier,
				'tier_share'     => $tier_share,
				'by_platform'    => [],
			];

			$items[] = [
				'kind'          => $k,
				'item_id'       => $iid,
				'studio'        => (string) ( $orow['studio'] ?? $k ),
				'title'         => $title !== '' ? $title : ucfirst( str_replace( '_', ' ', $k ) ) . ' #' . $iid,
				'public_url'    => self::safe_url( $orow['public_url'] ?? '' ),
				'outbox_status' => $outbox_status,
				'publish_at'    => $publish_at !== '' ? $publish_at : null,
				'created'       => (int) ( $orow['created'] ?? 0 ),
				'updated'       => (int) ( $orow['updated'] ?? 0 ),
				'platforms'     => $platforms,
				'earnings'      => $earnings,
			];
		}

		return [
			'ok'         => true,
			'tier'       => $tier,
			'tier_share' => $tier_share,
			'enabled'    => self::is_enabled(),
			'totals'     => [
				'items'           => count( $items ),
				'published_posts' => $published_posts,
				'pending_posts'   => $pending_posts,
				'failed_posts'    => $failed_posts,
				'credited_coins'  => $total_credited_rev,
				'net_coins'       => $total_net_rev,
			],
			'items'      => $items,
			'stubbed'    => [
				'outbox'  => ! $has_outbox,
				'queue'   => ! $has_queue,
				'revenue' => ! $has_revenue,
			],
		];
	}

	/**
	 * GET /autopublish/admin (auth: 'admin', manage_options only).
	 * Queue overview, upcoming scheduled releases, per-platform connection state (names only),
	 * kill switch, and revenue import status.
	 */
	public static function admin_overview( $req ) {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Administrator access required.', 403 );
		}

		$has_outbox  = self::table_exists( AutoPublishOutbox::TABLE );
		$has_queue   = self::table_exists( self::JOBS_TABLE );
		$has_revenue = self::table_exists( self::REVENUE_TABLE );

		$outbox_stats = [
			'total'       => 0,
			'pending'     => 0,
			'unpublished' => 0,
		];
		$scheduled    = [];
		if ( $has_outbox ) {
			$ot   = Data::t( AutoPublishOutbox::TABLE );
			$rows = Data::all( "SELECT status, COUNT(*) AS n FROM {$ot} GROUP BY status" );
			foreach ( $rows as $r ) {
				$st = strtolower( trim( (string) ( $r['status'] ?? '' ) ) );
				$n  = (int) ( $r['n'] ?? 0 );
				$outbox_stats['total'] += $n;
				if ( $st === AutoPublishOutbox::STATUS_PENDING ) {
					$outbox_stats['pending'] += $n;
				} elseif ( $st === AutoPublishOutbox::STATUS_UNPUBLISHED ) {
					$outbox_stats['unpublished'] += $n;
				}
			}

			$now        = time();
			$has_tracks = self::table_exists( 'aq_tracks' );
			if ( $has_tracks ) {
				$tt    = Data::t( 'aq_tracks' );
				$srows = Data::all(
					"SELECT o.kind, o.item_id, o.public_url, o.meta_json
					 FROM {$ot} o
					 LEFT JOIN {$tt} t ON o.kind = 'track' AND t.id = o.item_id
					 WHERE o.status = %s
					   AND o.meta_json LIKE %s
					   AND ( o.kind != 'track' OR ( t.id IS NOT NULL AND t.status = %s AND t.track_state = %s ) )
					 ORDER BY o.id DESC
					 LIMIT 100",
					[ AutoPublishOutbox::STATUS_PENDING, '%publish_at%', 'draft', 'scheduled' ]
				);
			} else {
				$srows = Data::all(
					"SELECT kind, item_id, public_url, meta_json FROM {$ot} WHERE status = %s AND meta_json LIKE %s ORDER BY id DESC LIMIT 100",
					[ AutoPublishOutbox::STATUS_PENDING, '%publish_at%' ]
				);
			}
			foreach ( $srows as $sr ) {
				$meta = json_decode( (string) ( $sr['meta_json'] ?? '{}' ), true );
				if ( ! is_array( $meta ) || empty( $meta['publish_at'] ) ) {
					continue;
				}
				$pub_iso = trim( (string) $meta['publish_at'] );
				$pub_ts  = strtotime( $pub_iso );
				if ( $pub_ts === false || $pub_ts <= $now ) {
					continue;
				}
				$k     = (string) ( $sr['kind'] ?? '' );
				$iid   = (int) ( $sr['item_id'] ?? 0 );
				$title = trim( (string) ( $meta['title'] ?? '' ) );
				$scheduled[] = [
					'kind'          => $k,
					'item_id'       => $iid,
					'title'         => $title !== '' ? $title : ucfirst( str_replace( '_', ' ', $k ) ) . ' #' . $iid,
					'publish_at'    => $pub_iso,
					'publish_at_ts' => (int) $pub_ts,
					'public_url'    => self::safe_url( $sr['public_url'] ?? '' ),
				];
			}
			usort( $scheduled, static fn( $a, $b ) => (int) $a['publish_at_ts'] <=> (int) $b['publish_at_ts'] );
			$scheduled = array_slice( $scheduled, 0, 25 );
		}

		$queue_counts = [
			'queued'        => 0,
			'running'       => 0,
			'retry'         => 0,
			'published'     => 0,
			'failed'        => 0,
			'dead'          => 0,
			'not_connected' => 0,
			'skipped'       => 0,
		];
		$queue_total  = 0;
		$recent_jobs  = [];
		if ( $has_queue ) {
			$jt            = Data::t( self::JOBS_TABLE );
			$secret_values = self::configured_secret_values();
			$crows         = Data::all( "SELECT status, COUNT(*) AS n FROM {$jt} GROUP BY status" );
			foreach ( $crows as $r ) {
				$st = strtolower( trim( (string) ( $r['status'] ?? '' ) ) );
				$n  = (int) ( $r['n'] ?? 0 );
				$queue_total += $n;
				if ( array_key_exists( $st, $queue_counts ) ) {
					$queue_counts[ $st ] += $n;
				}
			}
			$jrows = Data::all(
				"SELECT id, kind, item_id, platform, status, published_url, attempts, next_attempt_at, last_error, updated_at FROM {$jt} ORDER BY updated_at DESC, id DESC LIMIT 25"
			);
			foreach ( $jrows as $jr ) {
				$raw_st        = strtolower( trim( (string) ( $jr['status'] ?? '' ) ) );
				$recent_jobs[] = [
					'id'              => (int) ( $jr['id'] ?? 0 ),
					'kind'            => (string) ( $jr['kind'] ?? '' ),
					'item_id'         => (int) ( $jr['item_id'] ?? 0 ),
					'platform'        => strtolower( trim( (string) ( $jr['platform'] ?? '' ) ) ),
					'status'          => self::normalize_status( $raw_st ),
					'raw_status'      => $raw_st,
					'url'             => self::safe_url( $jr['published_url'] ?? '' ),
					'attempts'        => (int) ( $jr['attempts'] ?? 0 ),
					'next_attempt_at' => (int) ( $jr['next_attempt_at'] ?? 0 ),
					'error'           => self::safe_error( $jr['last_error'] ?? '', $secret_values ),
					'updated_at'      => (int) ( $jr['updated_at'] ?? 0 ),
				];
			}
		}

		$revenue = [
			'available'        => $has_revenue,
			'rows'             => 0,
			'total_net_coins'  => 0,
			'credited_coins'   => 0,
			'foundation_coins' => 0,
			'last_import_at'   => 0,
			'last_period'      => '',
			'by_platform'      => [],
		];
		if ( $has_revenue ) {
			$rt  = Data::t( self::REVENUE_TABLE );
			$agg = Data::one(
				"SELECT COUNT(*) AS n, COALESCE(SUM(net_coins), 0) AS net_coins, COALESCE(SUM(credited_coins), 0) AS credited_coins, COALESCE(SUM(foundation_coins), 0) AS foundation_coins, COALESCE(MAX(created), 0) AS last_import_at, COALESCE(MAX(period), '') AS last_period FROM {$rt}"
			);
			if ( is_array( $agg ) ) {
				$revenue['rows']             = (int) ( $agg['n'] ?? 0 );
				$revenue['total_net_coins']  = (int) ( $agg['net_coins'] ?? 0 );
				$revenue['credited_coins']   = (int) ( $agg['credited_coins'] ?? 0 );
				$revenue['foundation_coins'] = (int) ( $agg['foundation_coins'] ?? 0 );
				$revenue['last_import_at']   = (int) ( $agg['last_import_at'] ?? 0 );
				$revenue['last_period']      = (string) ( $agg['last_period'] ?? '' );
			}
			$byp = Data::all(
				"SELECT platform, COUNT(*) AS n, COALESCE(SUM(credited_coins), 0) AS credited_coins FROM {$rt} GROUP BY platform ORDER BY credited_coins DESC, platform ASC"
			);
			foreach ( $byp as $row ) {
				$pf = strtolower( trim( (string) ( $row['platform'] ?? '' ) ) );
				if ( $pf === '' ) {
					continue;
				}
				$revenue['by_platform'][] = [
					'platform'       => $pf,
					'rows'           => (int) ( $row['n'] ?? 0 ),
					'credited_coins' => (int) ( $row['credited_coins'] ?? 0 ),
				];
			}
		}

		$enabled = self::is_enabled();

		return [
			'ok'          => true,
			'enabled'     => $enabled,
			'kill_switch' => [
				'option'  => self::KILL_SWITCH_OPTION,
				'enabled' => $enabled,
				'paused'  => ! $enabled,
			],
			'outbox'      => $outbox_stats,
			'scheduled'   => $scheduled,
			'queue'       => [
				'available' => $has_queue,
				'total'     => $queue_total,
				'counts'    => $queue_counts,
				'recent'    => $recent_jobs,
			],
			'platforms'   => self::platform_connections(),
			'revenue'     => $revenue,
			'stubbed'     => [
				'outbox'  => ! $has_outbox,
				'queue'   => ! $has_queue,
				'revenue' => ! $has_revenue,
			],
		];
	}

	/**
	 * POST /autopublish/admin/toggle (auth: 'admin', manage_options only).
	 * Body: { enabled: boolean }
	 */
	public static function admin_toggle( $req ) {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return Rest::err( 'forbidden', 'Administrator access required.', 403 );
		}
		$raw = Rest::p( $req, 'enabled', null );
		if ( $raw === null ) {
			return Rest::err( 'missing_enabled', 'Provide boolean `enabled` to toggle auto-publish.', 400 );
		}
		if ( is_bool( $raw ) ) {
			$enabled = $raw;
		} elseif ( in_array( $raw, [ 1, '1', 'true', 'yes', 'on' ], true ) ) {
			$enabled = true;
		} elseif ( in_array( $raw, [ 0, '0', 'false', 'no', 'off' ], true ) ) {
			$enabled = false;
		} else {
			return Rest::err( 'invalid_enabled', 'Invalid `enabled` value; expected boolean.', 400 );
		}

		if ( function_exists( 'update_option' ) ) {
			update_option( self::KILL_SWITCH_OPTION, $enabled ? '1' : '0', false );
		}

		return [
			'ok'      => true,
			'option'  => self::KILL_SWITCH_OPTION,
			'enabled' => $enabled,
			'paused'  => ! $enabled,
		];
	}
}
