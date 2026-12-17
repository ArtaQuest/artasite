<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Guest Life Path — a smooth curve of "degrees of freedom" over the years from birth until today.
 *
 * Guests enter ONLY the years of their lows (1–10, each with an optional short label) and may
 * optionally add high years (total entered points capped at 12). Points alternate low/high:
 * wherever two consecutive points share a type, the missing opposite is inserted at their midpoint
 * year, and the same rule applies at the ends (birth to first point, last point to today).
 *
 * Values sit on a 0–10 scale:
 *   - Birth: neutral (4.0)
 *   - Lows:  constant (2.0)
 *   - Highs: strictly increasing from 6.0, evenly spaced, capped at 9.5 (< 10)
 *
 * Stored in user meta as JSON `{ points, visibility }`:
 *   - `public` (default): stored under `aq_life_path` (visible in Public DB Explorer)
 *   - `hosts_only`:       stored under `aq_life_path_private` (automatically masked by
 *                         `Extra::REDACT_NAME_RE` in Public DB Explorer / `/offline/db/wp_usermeta`)
 */
final class LifePath {

	const META_KEY         = 'aq_life_path';
	const META_KEY_PRIVATE = 'aq_life_path_private';
	const MIN_LOWS         = 1;
	const MAX_LOWS         = 10;
	const MAX_POINTS       = 12;
	const LABEL_MAX        = 40;
	const VIS_PUBLIC       = 'public';
	const VIS_HOSTS        = 'hosts_only';

	const BIRTH_VALUE = 4.0;
	const LOW_VALUE   = 2.0;
	const HIGH_START  = 6.0;
	const HIGH_CAP    = 9.5;

	/** Wire REST routes and response augmentation for Profile and ArtaCast endpoints. */
	public static function boot() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ], 100 );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'before_cast_save' ], 10, 3 );
		add_filter( 'rest_post_dispatch', [ __CLASS__, 'augment_rest' ], 10, 3 );
	}

	/** Register dedicated GET/POST /wp-json/aq/v1/life-path endpoints. */
	public static function register_routes() {
		register_rest_route( 'aq/v1', '/life-path', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'rest_get' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => static function () {
					return Rest::uid() > 0;
				},
				'callback'            => [ __CLASS__, 'rest_save' ],
			],
		] );
	}

	/** GET /aq/v1/life-path?user=<slug|id> — read a member's life path (respecting hosts_only). */
	public static function rest_get( $req ) {
		$viewer = Rest::uid();
		$who    = trim( (string) Rest::p( $req, 'user', '' ) );
		$target = null;
		if ( '' === $who ) {
			$target = $viewer > 0 ? get_userdata( $viewer ) : null;
		} elseif ( ctype_digit( $who ) ) {
			$target = get_userdata( (int) $who );
		} else {
			$target = get_user_by( 'slug', sanitize_title( $who ) );
		}
		if ( ! $target ) {
			return Rest::err( 'not_found', 'Member not found.', 404 );
		}
		$tid     = (int) $target->ID;
		$is_host = $viewer > 0 && class_exists( '\\AQ\\Cast' ) && Cast::is_host_uid( $viewer );
		return [
			'ok'         => true,
			'user_id'    => $tid,
			'birth_date' => class_exists( '\\AQ\\Verify' ) ? Verify::birthday( $tid ) : '',
			'life_path'  => self::for_viewer( $tid, $viewer, $is_host ),
		];
	}

	/** POST /aq/v1/life-path {points|lows|highs, visibility} — validate and save the caller's life path. */
	public static function rest_save( $req ) {
		if ( Rest::throttle( 'aq_life_path_save', 60, 300 ) ) {
			return Rest::err( 'rate_limited', 'Slow down.', 429 );
		}
		$uid = Rest::uid();
		if ( ! $uid ) {
			return Rest::err( 'auth', 'Please sign in.', 401 );
		}
		$payload = Rest::p( $req, 'life_path', null );
		if ( ! is_array( $payload ) ) {
			$payload = [
				'points'     => Rest::p( $req, 'points', null ),
				'lows'       => Rest::p( $req, 'lows', null ),
				'highs'      => Rest::p( $req, 'highs', null ),
				'visibility' => Rest::p( $req, 'visibility', self::VIS_PUBLIC ),
			];
			if ( null === $payload['points'] ) { unset( $payload['points'] ); }
			if ( null === $payload['lows'] )   { unset( $payload['lows'] ); }
			if ( null === $payload['highs'] )  { unset( $payload['highs'] ); }
		}
		$res = self::save( $uid, $payload );
		if ( ! $res['ok'] ) {
			return Rest::err( $res['code'], $res['message'], 400 );
		}
		return [
			'ok'        => true,
			'life_path' => self::for_viewer( $uid, $uid, true ),
		];
	}

	/** Persist `life_path` when carried on POST /aq/v1/artacast/save before Cast::save runs. */
	public static function before_cast_save( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $response;
		}
		if ( '/aq/v1/artacast/save' !== (string) $request->get_route() || 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return $response;
		}
		$lp = Rest::p( $request, 'life_path', null );
		if ( null === $lp ) {
			return $response;
		}
		$uid = Rest::uid();
		if ( ! $uid ) {
			return $response;
		}
		$res = self::save( $uid, $lp );
		if ( ! $res['ok'] ) {
			return Rest::err( $res['code'], $res['message'], 400 );
		}
		return $response;
	}

	/** Attach viewer-scoped `life_path` (and `birth_date` on ArtaCast payloads) to existing REST reads. */
	public static function augment_rest( $response, $server, $request ) {
		if ( ! ( $response instanceof \WP_REST_Response ) || $response->get_status() >= 400 ) {
			return $response;
		}
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		$data  = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		$viewer  = Rest::uid();
		$is_host = $viewer > 0 && class_exists( '\\AQ\\Cast' ) && Cast::is_host_uid( $viewer );

		if ( '/aq/v1/profile' === $route && ! empty( $data['id'] ) ) {
			$data['life_path'] = self::for_viewer( (int) $data['id'], $viewer, $is_host );
			$response->set_data( $data );
			return $response;
		}

		if ( in_array( $route, [ '/aq/v1/artacast/page', '/aq/v1/artacast/save', '/aq/v1/artacast/schedule', '/aq/v1/artacast/confirm' ], true ) ) {
			if ( isset( $data['request'] ) && is_array( $data['request'] ) ) {
				$data['request'] = self::augment_cast_request( $data['request'], $viewer, $is_host );
				$response->set_data( $data );
			}
			return $response;
		}

		if ( '/aq/v1/artacast/inbox' === $route && isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$inbox_host = $is_host || ( $viewer > 0 && function_exists( 'user_can' ) && user_can( $viewer, 'manage_options' ) );
			foreach ( $data['items'] as $idx => $item ) {
				if ( is_array( $item ) ) {
					$data['items'][ $idx ] = self::augment_cast_request( $item, $viewer, $inbox_host );
				}
			}
			$response->set_data( $data );
			return $response;
		}

		if ( '/aq/v1/artacast/episode' === $route && isset( $data['a']['uid'] ) ) {
			$req_uid = (int) $data['a']['uid'];
			$ep_host = ( (int) ( $data['host_id'] ?? 0 ) === $viewer ) || $is_host;
			$data['life_path'] = self::for_viewer( $req_uid, $viewer, $ep_host );
			$response->set_data( $data );
			return $response;
		}

		return $response;
	}

	private static function augment_cast_request( array $req_row, $viewer, $is_host ) {
		$req_uid = (int) ( $req_row['requester']['id'] ?? 0 );
		if ( $req_uid <= 0 ) {
			return $req_row;
		}
		$host_view = $is_host || 'host' === (string) ( $req_row['role'] ?? '' );
		$req_row['birth_date'] = class_exists( '\\AQ\\Verify' ) ? Verify::birthday( $req_uid ) : '';
		$req_row['life_path']  = self::for_viewer( $req_uid, $viewer, $host_view );
		return $req_row;
	}

	/** Parse YYYY-MM-DD into a fractional calendar year (e.g. 1994-02-15 -> 1994.1233), or null. */
	public static function parse_birth_year( $birth_date ) {
		$s = trim( (string) $birth_date );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m ) ) {
			return null;
		}
		$y = (int) $m[1];
		$mo = (int) $m[2];
		$d = (int) $m[3];
		if ( ! checkdate( $mo, $d, $y ) || $y < 1900 ) {
			return null;
		}
		$leap = ( 0 === $y % 4 && ( 0 !== $y % 100 || 0 === $y % 400 ) );
		$days_in_month = [ 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
		$doy = $d - 1;
		for ( $i = 0; $i < $mo - 1; $i++ ) {
			$doy += $days_in_month[ $i ];
		}
		return round( $y + ( $doy / ( $leap ? 366.0 : 365.0 ) ), 4 );
	}

	/** Clean a single short label (strip tags, collapse spaces, clip). */
	private static function clean_label( $raw ) {
		$s = wp_strip_all_tags( (string) $raw );
		$s = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $s );
		$s = trim( preg_replace( '/\s+/u', ' ', (string) $s ) );
		return mb_substr( $s, 0, self::LABEL_MAX );
	}

	/**
	 * Validate and normalize guest life-path input.
	 *
	 * Accepts `{ points: [{year, type, label?}], visibility? }` or `{ lows: [...], highs?: [...], visibility? }`.
	 * Returns `[ 'ok' => true, 'data' => [ 'points' => [...], 'visibility' => 'public'|'hosts_only' ] ]`
	 * or `[ 'ok' => false, 'code' => string, 'message' => string ]`.
	 */
	public static function validate( $input, $birth_date = '', $current_year = null ) {
		if ( ! is_array( $input ) ) {
			return [ 'ok' => false, 'code' => 'bad_life_path', 'message' => 'Life path must be an object.' ];
		}
		$now_y = null !== $current_year ? (int) $current_year : (int) gmdate( 'Y' );
		$birth_frac = self::parse_birth_year( $birth_date );
		$min_y = null !== $birth_frac ? (int) floor( $birth_frac ) : 1900;

		$vis_raw = strtolower( trim( (string) ( $input['visibility'] ?? self::VIS_PUBLIC ) ) );
		if ( ! in_array( $vis_raw, [ self::VIS_PUBLIC, self::VIS_HOSTS ], true ) ) {
			return [ 'ok' => false, 'code' => 'bad_visibility', 'message' => 'Visibility must be public or hosts_only.' ];
		}

		$raw_points = [];
		if ( array_key_exists( 'points', $input ) && is_array( $input['points'] ) ) {
			$raw_points = $input['points'];
		} else {
			if ( isset( $input['lows'] ) && is_array( $input['lows'] ) ) {
				foreach ( $input['lows'] as $item ) {
					$raw_points[] = is_array( $item )
						? [ 'year' => $item['year'] ?? null, 'type' => 'low', 'label' => $item['label'] ?? '' ]
						: [ 'year' => $item, 'type' => 'low', 'label' => '' ];
				}
			}
			if ( isset( $input['highs'] ) && is_array( $input['highs'] ) ) {
				foreach ( $input['highs'] as $item ) {
					$raw_points[] = is_array( $item )
						? [ 'year' => $item['year'] ?? null, 'type' => 'high', 'label' => $item['label'] ?? '' ]
						: [ 'year' => $item, 'type' => 'high', 'label' => '' ];
				}
			}
		}

		if ( empty( $raw_points ) ) {
			return [ 'ok' => true, 'data' => [ 'points' => [], 'visibility' => $vis_raw ] ];
		}

		if ( count( $raw_points ) > self::MAX_POINTS ) {
			return [
				'ok'      => false,
				'code'    => 'too_many_points',
				'message' => 'You can mark at most ' . self::MAX_POINTS . ' points in total.',
			];
		}

		$clean = [];
		$seen_years = [];
		$low_count = 0;

		foreach ( $raw_points as $pt ) {
			if ( ! is_array( $pt ) ) {
				return [ 'ok' => false, 'code' => 'bad_point', 'message' => 'Each life-path point must include a year and type.' ];
			}
			$yr_raw = $pt['year'] ?? null;
			if ( is_string( $yr_raw ) ) { $yr_raw = trim( $yr_raw ); }
			if ( null === $yr_raw || '' === $yr_raw || ! is_numeric( $yr_raw ) || (string) (int) $yr_raw !== (string) (int) round( (float) $yr_raw ) || (float) $yr_raw !== (float) (int) $yr_raw ) {
				return [ 'ok' => false, 'code' => 'bad_year', 'message' => 'Each life-path year must be a whole four-digit year.' ];
			}
			$yr = (int) $yr_raw;
			if ( $yr < $min_y || $yr > $now_y ) {
				return [
					'ok'      => false,
					'code'    => 'year_out_of_range',
					'message' => sprintf( 'Years must be between %d and %d.', $min_y, $now_y ),
				];
			}
			if ( isset( $seen_years[ $yr ] ) ) {
				return [ 'ok' => false, 'code' => 'duplicate_year', 'message' => 'Each marked year can only appear once.' ];
			}
			$seen_years[ $yr ] = true;

			$type = strtolower( trim( (string) ( $pt['type'] ?? 'low' ) ) );
			if ( ! in_array( $type, [ 'low', 'high' ], true ) ) {
				return [ 'ok' => false, 'code' => 'bad_type', 'message' => 'Each point must be a low or a high.' ];
			}
			if ( 'low' === $type ) { $low_count++; }

			$clean[] = [
				'year'  => $yr,
				'type'  => $type,
				'label' => self::clean_label( $pt['label'] ?? '' ),
			];
		}

		if ( $low_count < self::MIN_LOWS ) {
			return [ 'ok' => false, 'code' => 'need_low', 'message' => 'Add at least one low year.' ];
		}
		if ( $low_count > self::MAX_LOWS ) {
			return [ 'ok' => false, 'code' => 'too_many_lows', 'message' => 'You can add at most ' . self::MAX_LOWS . ' low years.' ];
		}

		usort( $clean, static function ( $a, $b ) {
			return $a['year'] <=> $b['year'];
		} );

		return [
			'ok'   => true,
			'data' => [
				'points'     => $clean,
				'visibility' => $vis_raw,
			],
		];
	}

	/**
	 * Derive the alternating life-path knots from entered points, birth date, and current year.
	 *
	 * @return array{birth_date:string, birth_year:float, current_year:int, knots:array<int,array{year:float,value:float,type:string,derived:bool,label:string}>}
	 */
	public static function derive( array $points, $birth_date = '', $current_year = null ) {
		$now_y = null !== $current_year ? (int) $current_year : (int) gmdate( 'Y' );
		$birth_x = self::parse_birth_year( $birth_date );

		$sorted = [];
		foreach ( $points as $pt ) {
			if ( ! is_array( $pt ) ) { continue; }
			$y = (int) ( $pt['year'] ?? 0 );
			$t = ( 'high' === (string) ( $pt['type'] ?? '' ) ) ? 'high' : 'low';
			if ( $y < 1900 || $y > $now_y ) { continue; }
			$sorted[ $y ] = [
				'year'  => (float) $y,
				'type'  => $t,
				'label' => self::clean_label( $pt['label'] ?? '' ),
			];
		}
		ksort( $sorted, SORT_NUMERIC );
		$entered = array_values( $sorted );

		if ( null === $birth_x ) {
			$birth_x = ! empty( $entered ) ? max( 1900.0, $entered[0]['year'] - 5.0 ) : (float) ( $now_y - 25 );
		}
		$birth_int = (int) floor( $birth_x );

		if ( empty( $entered ) ) {
			return [
				'birth_date'   => (string) $birth_date,
				'birth_year'   => $birth_x,
				'current_year' => $now_y,
				'knots'        => [
					[ 'year' => $birth_x, 'value' => self::BIRTH_VALUE, 'type' => 'birth', 'derived' => false, 'label' => 'Birth' ],
				],
			];
		}

		// Build alternating sequence of typed points (excluding birth).
		$seq = [];
		$first = $entered[0];
		$first_x = $first['year'];
		if ( (int) $first_x <= $birth_int ) {
			// Edge case: a point marked in the birth year sits just after birth with no midpoint before it.
			$first_x = round( max( $birth_x + 0.25, $first['year'] + 0.5 ), 4 );
		} elseif ( 'low' === $first['type'] ) {
			$seq[] = [
				'year'    => round( ( $birth_x + $first_x ) / 2.0, 4 ),
				'type'    => 'high',
				'derived' => true,
				'label'   => '',
			];
		}

		$seq[] = [
			'year'    => $first_x,
			'type'    => $first['type'],
			'derived' => false,
			'label'   => $first['label'],
		];

		$prev_x = $first_x;
		$prev_type = $first['type'];

		for ( $i = 1, $n = count( $entered ); $i < $n; $i++ ) {
			$cur = $entered[ $i ];
			$cur_x = $cur['year'];
			if ( $cur_x <= $prev_x ) {
				$cur_x = round( $prev_x + 0.25, 4 );
			}
			if ( $cur['type'] === $prev_type ) {
				$opp = ( 'low' === $prev_type ) ? 'high' : 'low';
				$seq[] = [
					'year'    => round( ( $prev_x + $cur_x ) / 2.0, 4 ),
					'type'    => $opp,
					'derived' => true,
					'label'   => '',
				];
			}
			$seq[] = [
				'year'    => $cur_x,
				'type'    => $cur['type'],
				'derived' => false,
				'label'   => $cur['label'],
			];
			$prev_x = $cur_x;
			$prev_type = $cur['type'];
		}

		// End rule: if the last entered point is before today, extend cleanly to today.
		if ( $prev_x < (float) $now_y - 0.01 ) {
			if ( 'low' === $prev_type ) {
				$seq[] = [
					'year'    => (float) $now_y,
					'type'    => 'high',
					'derived' => true,
					'label'   => '',
				];
			} else {
				$seq[] = [
					'year'    => round( ( $prev_x + (float) $now_y ) / 2.0, 4 ),
					'type'    => 'low',
					'derived' => true,
					'label'   => '',
				];
				$seq[] = [
					'year'    => (float) $now_y,
					'type'    => 'high',
					'derived' => true,
					'label'   => '',
				];
			}
		}

		// Assign values: lows constant, highs strictly increasing and capped below 10.
		$high_count = 0;
		foreach ( $seq as $item ) {
			if ( 'high' === $item['type'] ) { $high_count++; }
		}
		$high_step = $high_count <= 1
			? 0.0
			: min( 1.0, ( self::HIGH_CAP - self::HIGH_START ) / ( $high_count - 1 ) );

		$knots = [
			[
				'year'    => $birth_x,
				'value'   => self::BIRTH_VALUE,
				'type'    => 'birth',
				'derived' => false,
				'label'   => 'Birth',
			],
		];

		$high_idx = 0;
		foreach ( $seq as $item ) {
			if ( 'high' === $item['type'] ) {
				$val = round( self::HIGH_START + ( $high_idx * $high_step ), 2 );
				$high_idx++;
			} else {
				$val = self::LOW_VALUE;
			}
			$knots[] = [
				'year'    => $item['year'],
				'value'   => $val,
				'type'    => $item['type'],
				'derived' => $item['derived'],
				'label'   => $item['label'],
			];
		}

		return [
			'birth_date'   => (string) $birth_date,
			'birth_year'   => $birth_x,
			'current_year' => $now_y,
			'knots'        => $knots,
		];
	}

	/** Read raw stored life path for a user id, or null when unset. */
	public static function get_raw( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) { return null; }
		$raw = get_user_meta( $uid, self::META_KEY_PRIVATE, true );
		$from_private = false;
		if ( is_string( $raw ) && '' !== $raw ) {
			$dec = json_decode( $raw, true );
			if ( is_array( $dec ) ) {
				$raw = $dec;
				$from_private = true;
			} else {
				$raw = null;
			}
		} elseif ( is_array( $raw ) && ! empty( $raw ) ) {
			$from_private = true;
		} else {
			$raw = get_user_meta( $uid, self::META_KEY, true );
			if ( is_string( $raw ) && '' !== $raw ) {
				$dec = json_decode( $raw, true );
				$raw = is_array( $dec ) ? $dec : null;
			}
		}
		if ( ! is_array( $raw ) ) { return null; }
		$pts = isset( $raw['points'] ) && is_array( $raw['points'] ) ? array_values( $raw['points'] ) : [];
		$vis = ( $from_private || self::VIS_HOSTS === (string) ( $raw['visibility'] ?? '' ) ) ? self::VIS_HOSTS : self::VIS_PUBLIC;
		return [ 'points' => $pts, 'visibility' => $vis ];
	}

	/** Validate and persist a member's life path to user meta. */
	public static function save( $uid, $input, $current_year = null ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return [ 'ok' => false, 'code' => 'auth', 'message' => 'Please sign in.' ];
		}
		$birth_date = class_exists( '\\AQ\\Verify' ) ? Verify::birthday( $uid ) : '';
		$v = self::validate( $input, $birth_date, $current_year );
		if ( ! $v['ok'] ) { return $v; }
		$data = $v['data'];
		if ( empty( $data['points'] ) ) {
			delete_user_meta( $uid, self::META_KEY );
			delete_user_meta( $uid, self::META_KEY_PRIVATE );
		} elseif ( self::VIS_HOSTS === $data['visibility'] ) {
			update_user_meta( $uid, self::META_KEY_PRIVATE, wp_json_encode( $data ) );
			delete_user_meta( $uid, self::META_KEY );
		} else {
			update_user_meta( $uid, self::META_KEY, wp_json_encode( $data ) );
			delete_user_meta( $uid, self::META_KEY_PRIVATE );
		}
		return [ 'ok' => true, 'data' => $data ];
	}

	/** May `$viewer_uid` see `$target_uid`'s life path? */
	public static function can_view( $target_uid, $viewer_uid, $is_host = false ) {
		$target_uid = (int) $target_uid;
		$viewer_uid = (int) $viewer_uid;
		$raw = self::get_raw( $target_uid );
		if ( ! $raw || empty( $raw['points'] ) ) { return false; }
		if ( self::VIS_PUBLIC === $raw['visibility'] ) { return true; }
		if ( $viewer_uid > 0 && $viewer_uid === $target_uid ) { return true; }
		if ( $is_host ) { return true; }
		if ( $viewer_uid > 0 && function_exists( 'user_can' ) && user_can( $viewer_uid, 'manage_options' ) ) { return true; }
		return false;
	}

	/**
	 * Public/viewer-scoped payload for REST responses (Profile, ArtaCast, ArtaCastLive).
	 * Returns null when the user has no life path or the viewer cannot see it.
	 */
	public static function for_viewer( $target_uid, $viewer_uid, $is_host = false, $current_year = null ) {
		$target_uid = (int) $target_uid;
		if ( ! self::can_view( $target_uid, $viewer_uid, $is_host ) ) {
			return null;
		}
		$raw = self::get_raw( $target_uid );
		$birth_date = class_exists( '\\AQ\\Verify' ) ? Verify::birthday( $target_uid ) : '';
		$derived = self::derive( $raw['points'], $birth_date, $current_year );
		return [
			'birth_date'   => $birth_date,
			'birth_year'   => $derived['birth_year'],
			'current_year' => $derived['current_year'],
			'visibility'   => $raw['visibility'],
			'points'       => $raw['points'],
			'knots'        => $derived['knots'],
		];
	}
}
