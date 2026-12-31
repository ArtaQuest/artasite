<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AQ_Auth_REST {
	private const OTP_TTL = 600;
	private const RESERVED_AGENT_HANDLES = [
		'canerylmz',
		'duruaksoy',
		'mertozdemir',
	];

	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	public static function verify_rest_nonce( \WP_REST_Request $request ) {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error(
				'rest_cookie_invalid_nonce',
				'Invalid or expired security token.',
				[ 'status' => 403 ]
			);
		}
		return true;
	}

	public static function register_routes(): void {
		register_rest_route( 'aquest/v1', '/auth/nonce', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ self::class, 'get_nonce' ],
		] );

		register_rest_route( 'aquest/v1', '/auth/send-code', [
			'methods'             => 'POST',
			'permission_callback' => [ self::class, 'verify_rest_nonce' ],
			'callback'            => [ self::class, 'send_code' ],
			'args'                => [
				'email'        => [ 'required' => true, 'type' => 'string' ],
				'mode'         => [ 'required' => true, 'type' => 'string' ],
				'keepSignedIn' => [ 'required' => false, 'type' => 'boolean', 'default' => true ],
			],
		] );

		register_rest_route( 'aquest/v1', '/auth/verify-code', [
			'methods'             => 'POST',
			'permission_callback' => [ self::class, 'verify_rest_nonce' ],
			'callback'            => [ self::class, 'verify_code' ],
			'args'                => [
				'email' => [ 'required' => true, 'type' => 'string' ],
				'code'  => [ 'required' => true, 'type' => 'string' ],
				'mode'  => [ 'required' => true, 'type' => 'string' ],
			],
		] );

		register_rest_route( 'aquest/v1', '/auth/complete-profile', [
			'methods'             => 'POST',
			'permission_callback' => static function ( \WP_REST_Request $request ) {
				if ( ! is_user_logged_in() ) {
					return new \WP_Error( 'rest_forbidden', 'Authentication required.', [ 'status' => 401 ] );
				}
				return self::verify_rest_nonce( $request );
			},
			'callback'            => [ self::class, 'complete_profile' ],
			'args'                => [
				'displayName' => [ 'required' => true, 'type' => 'string' ],
				'handle'      => [ 'required' => true, 'type' => 'string' ],
				'dob'         => [ 'required' => true, 'type' => 'string' ],
			],
		] );

		register_rest_route( 'aquest/v1', '/auth/sign-out', [
			'methods'             => 'POST',
			'permission_callback' => [ self::class, 'verify_rest_nonce' ],
			'callback'            => [ self::class, 'sign_out' ],
		] );
	}

	public static function get_nonce( \WP_REST_Request $request ): \WP_REST_Response {
		nocache_headers();
		$user      = wp_get_current_user();
		$logged_in = is_user_logged_in();

		$res = new \WP_REST_Response( [
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'loggedIn' => $logged_in,
			'user'     => $logged_in ? [
				'id'          => (int) $user->ID,
				'displayName' => (string) $user->display_name,
				'handle'      => (string) get_user_meta( $user->ID, 'aq_handle', true ),
				'avatarUrl'   => esc_url_raw( get_avatar_url( $user->ID, [ 'size' => 64 ] ) ),
			] : null,
		], 200 );
		$res->header( 'Cache-Control', 'private, no-store' );
		return $res;
	}

	public static function send_code( \WP_REST_Request $request ) {
		$email          = sanitize_email( (string) $request->get_param( 'email' ) );
		$mode           = sanitize_key( (string) $request->get_param( 'mode' ) );
		$keep_signed_in = (bool) $request->get_param( 'keepSignedIn' );

		if ( ! is_email( $email ) || ! in_array( $mode, [ 'signup', 'signin' ], true ) ) {
			return new \WP_Error( 'invalid_request', 'Enter a valid email address.', [ 'status' => 400 ] );
		}

		$caller_burst    = class_exists( '\AQ\Auth' ) ? \AQ\Auth::CALLER_BURST : 30;
		$caller_per_hour = class_exists( '\AQ\Auth' ) ? \AQ\Auth::CALLER_PER_HOUR : 300;
		if ( class_exists( '\AQ\Rest' ) ) {
			if ( \AQ\Rest::throttle( 'code_caller_burst', $caller_burst, 60 ) || \AQ\Rest::throttle( 'code_caller', $caller_per_hour, 3600 ) ) {
				return new \WP_Error( 'rate_limited', 'Too many sign-in codes requested from here. Try again later.', [ 'status' => 429 ] );
			}
		}

		$rate_key = 'aq_otp_send_rl_' . md5( self::client_ip() . '|' . strtolower( $email ) );
		$attempts = (int) get_transient( $rate_key );
		if ( $attempts >= 5 ) {
			return new \WP_Error( 'rate_limited', 'Too many code requests. Try again in a few minutes.', [ 'status' => 429 ] );
		}
		set_transient( $rate_key, $attempts + 1, 15 * MINUTE_IN_SECONDS );

		$known_user = get_user_by( 'email', $email );
		if ( $known_user && class_exists( '\AQ\SeedProfiles' ) && \AQ\SeedProfiles::is_unclaimed( $known_user->ID ) ) {
			return new \WP_Error(
				'unclaimed_profile',
				'This profile has not been claimed yet. Claim it by signing in with Instagram.',
				[ 'status' => 403 ]
			);
		}
		$known = (bool) $known_user;

		if ( ! $known && class_exists( '\AQ\Auth' ) && \AQ\Auth::over_global_send_cap() ) {
			if ( class_exists( '\AQ\Watchdog' ) ) {
				\AQ\Watchdog::alert(
					'auth_mail_ceiling',
					'Sign-in mail ceiling hit',
					'The sitewide cap of ' . \AQ\Auth::GLOBAL_SENDS . ' sign-in emails per hour was reached, so further codes are being refused. '
						. 'Honest traffic does not approach this: check for a caller rotating IPs to bomb third-party inboxes.',
					true
				);
			}
			return new \WP_Error( 'rate_limited', 'Sign-in email is busy right now. Please try again shortly.', [ 'status' => 429 ] );
		}

		if ( class_exists( '\AQ\Auth' ) && \AQ\Auth::over_send_cap( $email ) ) {
			return new \WP_Error( 'send_cap', 'Too many codes requested for this address in the last hour. Please try again later.', [ 'status' => 429 ] );
		}

		// The HTTP body is the same whether or not an account exists. A 409 versus a 404
		// would tell a stranger which addresses are members. The code itself is what
		// signs the person in; verify creates the account on first use.
		$code    = (string) random_int( 100000, 999999 );
		$otp_key = 'aq_otp_' . md5( strtolower( $email ) );
		set_transient( $otp_key, [
			'hash'         => wp_hash_password( $code ),
			'mode'         => $mode,
			'keepSignedIn' => $keep_signed_in,
			'tries'        => 0,
		], self::OTP_TTL );
		delete_transient( self::otp_tries_key( $email ) );

		if ( class_exists( '\AQ\Auth' ) ) {
			\AQ\Auth::note_send( $email );
			if ( ! $known ) {
				\AQ\Auth::note_global_send();
			}
		}

		$from_env   = getenv( 'AQUEST_AUTH_FROM_EMAIL' );
		$from_email = ( is_string( $from_env ) && $from_env !== '' ) ? $from_env : 'support@artaquest.org';
		$from_name  = getenv( 'AQUEST_AUTH_FROM_NAME' ) ?: 'ArtaQuest';
		$headers    = [
			'Content-Type: text/plain; charset=UTF-8',
			sprintf( 'From: %s <%s>', sanitize_text_field( $from_name ), sanitize_email( $from_email ) ),
		];

		$sent = wp_mail(
			$email,
			'Your ArtaQuest 6-digit verification code',
			sprintf( "Your ArtaQuest verification code is: %s\n\nThis code expires in 10 minutes.", $code ),
			$headers
		);

		if ( ! $sent ) {
			return new \WP_Error( 'mail_failed', 'Could not send verification email. Please try again.', [ 'status' => 500 ] );
		}

		return new \WP_REST_Response( [
			'ok'            => true,
			'email'         => $email,
			'resendSeconds' => 45,
		], 200 );
	}

	public static function verify_code( \WP_REST_Request $request ) {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$code  = preg_replace( '/\D/', '', (string) $request->get_param( 'code' ) );
		$mode  = sanitize_key( (string) $request->get_param( 'mode' ) );

		if ( ! is_email( $email ) || strlen( $code ) !== 6 ) {
			return new \WP_Error( 'invalid_code', 'Enter a valid 6-digit code.', [ 'status' => 400 ] );
		}

		$existing = get_user_by( 'email', $email );
		if ( $existing && class_exists( '\AQ\SeedProfiles' ) && \AQ\SeedProfiles::is_unclaimed( $existing->ID ) ) {
			return new \WP_Error(
				'unclaimed_profile',
				'This profile has not been claimed yet. Claim it by signing in with Instagram.',
				[ 'status' => 403 ]
			);
		}

		$verify_ip_limit = class_exists( '\AQ\Auth' ) ? \AQ\Auth::VERIFY_IP_PER_10M : 400;
		if ( class_exists( '\AQ\Rest' ) && \AQ\Rest::throttle( 'verify_ip', $verify_ip_limit, 600 ) ) {
			return new \WP_Error( 'rate_limited', 'Too many verification attempts. Try again later.', [ 'status' => 429 ] );
		}

		$verify_rl_key = 'aq_otp_ver_rl_' . md5( self::client_ip() . '|' . strtolower( $email ) );
		$v_attempts    = (int) get_transient( $verify_rl_key );
		if ( $v_attempts >= 10 ) {
			return new \WP_Error( 'rate_limited', 'Too many verification attempts. Try again later.', [ 'status' => 429 ] );
		}
		set_transient( $verify_rl_key, $v_attempts + 1, 15 * MINUTE_IN_SECONDS );

		$otp_key = 'aq_otp_' . md5( strtolower( $email ) );
		$record  = get_transient( $otp_key );
		if ( ! is_array( $record ) || empty( $record['hash'] ) ) {
			return new \WP_Error( 'code_expired', 'This code has expired. Request a new 6-digit code.', [ 'status' => 400 ] );
		}

		if ( self::otp_tries( $email ) >= 5 ) {
			delete_transient( $otp_key );
			delete_transient( self::otp_tries_key( $email ) );
			if ( class_exists( '\AQ\Auth' ) ) {
				\AQ\Auth::register_fail( $email );
			}
			return new \WP_Error( 'too_many_tries', 'Too many incorrect attempts. Request a new code.', [ 'status' => 400 ] );
		}

		if ( ! wp_check_password( $code, (string) $record['hash'] ) ) {
			if ( class_exists( '\AQ\Auth' ) ) {
				$rem = \AQ\Auth::lock_remaining( $email );
				if ( $rem > 0 ) {
					$mins = max( 1, (int) ceil( $rem / 60 ) );
					return new \WP_Error(
						'locked',
						sprintf( 'Too many attempts. Try again in about %d minute%s.', $mins, $mins === 1 ? '' : 's' ),
						[ 'status' => 429 ]
					);
				}
			}
			$tries = self::bump_otp_tries( $email );
			if ( class_exists( '\AQ\Auth' ) ) {
				\AQ\Auth::register_fail( $email );
			}
			if ( $tries >= 5 ) {
				delete_transient( $otp_key );
				delete_transient( self::otp_tries_key( $email ) );
				return new \WP_Error( 'too_many_tries', 'Too many incorrect attempts. Request a new code.', [ 'status' => 400 ] );
			}
			return new \WP_Error( 'wrong_code', 'That code does not match. Check your email and try again.', [ 'status' => 400 ] );
		}

		delete_transient( $otp_key );
		delete_transient( self::otp_tries_key( $email ) );
		if ( class_exists( '\AQ\Auth' ) ) {
			\AQ\Auth::clear_failures( $email );
		}

		$user          = get_user_by( 'email', $email );
		$needs_profile = false;

		if ( ! ( $user instanceof \WP_User ) ) {
			$local      = strstr( $email, '@', true ) ?: 'member';
			$clean_base = sanitize_user( preg_replace( '/[^a-zA-Z0-9._-]/', '', $local ), true ) ?: 'member';
			if ( class_exists( '\AQ\Auth' ) ) {
				$username = \AQ\Auth::unique_login( $email );
			} else {
				if ( self::is_reserved_handle( $clean_base ) ) {
					$clean_base = 'quester';
				}
				$username = $clean_base;
				for ( $i = 1; username_exists( $username ) || self::is_reserved_handle( $username ); $i++ ) {
					$username = $clean_base . $i;
					if ( $i > 40 ) { $username = $clean_base . wp_generate_password( 4, false, false ); break; }
				}
			}
			$display_base = self::is_reserved_handle( $clean_base ) ? 'quester' : $clean_base;
			$user_id      = wp_insert_user( [
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24, true, true ),
				'display_name' => ucwords( str_replace( [ '.', '_', '-' ], ' ', $display_base ) ),
				'role'         => 'subscriber',
			] );

			if ( is_wp_error( $user_id ) ) {
				return new \WP_Error( 'user_create_failed', 'Could not create your account.', [ 'status' => 500 ] );
			}

			$suggested_handle = self::unique_aq_handle( $display_base, (int) $user_id );
			update_user_meta( $user_id, 'aq_handle', $suggested_handle );
			$user          = get_user_by( 'id', (int) $user_id );
			$needs_profile = true;
		} else {
			$has_dob       = (bool) get_user_meta( $user->ID, 'aq_dob', true );
			$needs_profile = ( $mode === 'signup' ) || ! $has_dob;
		}

		AQ_Session::issue_session( (int) $user->ID, (bool) ( $record['keepSignedIn'] ?? true ) );

		return new \WP_REST_Response( [
			'ok'           => true,
			'needsProfile' => $needs_profile,
			'nonce'        => wp_create_nonce( 'wp_rest' ),
			'user'         => [
				'id'              => (int) $user->ID,
				'displayName'     => (string) $user->display_name,
				'handle'          => (string) get_user_meta( $user->ID, 'aq_handle', true ),
				'suggestedHandle' => self::safe_suggested_handle( $email, (string) $user->user_login ),
				'avatarUrl'       => esc_url_raw( get_avatar_url( $user->ID, [ 'size' => 64 ] ) ),
			],
		], 200 );
	}

	public static function complete_profile( \WP_REST_Request $request ) {
		$user_id      = get_current_user_id();
		$display_name = sanitize_text_field( (string) $request->get_param( 'displayName' ) );
		$raw_handle   = strtolower( trim( (string) $request->get_param( 'handle' ) ) );
		$handle       = '@' . preg_replace( '/[^a-z0-9_]/', '', ltrim( $raw_handle, '@' ) );
		$dob          = sanitize_text_field( (string) $request->get_param( 'dob' ) );

		if ( mb_strlen( $display_name ) < 1 || mb_strlen( $display_name ) > 80 ) {
			return new \WP_Error( 'invalid_name', 'Enter a display name.', [ 'status' => 400 ] );
		}

		if ( ! preg_match( '/^@[a-z0-9_]{2,24}$/', $handle ) ) {
			return new \WP_Error( 'invalid_handle', 'Handle must be 2–24 letters, numbers, or underscores.', [ 'status' => 400 ] );
		}

		if ( self::is_reserved_handle( $handle ) ) {
			return new \WP_Error( 'reserved_handle', 'That handle is reserved.', [ 'status' => 400 ] );
		}

		if ( ! self::is_valid_age_13_plus( $dob ) ) {
			return new \WP_Error( 'invalid_dob', 'You must be at least 13 years old to use ArtaQuest.', [ 'status' => 400 ] );
		}

		$slug    = ltrim( $handle, '@' );
		$lock_fh = @fopen( self::handle_lock_path( $slug ), 'c' );
		if ( $lock_fh ) {
			flock( $lock_fh, LOCK_EX );
		}
		try {
			if ( self::is_handle_taken( $handle, (int) $user_id ) ) {
				return new \WP_Error(
					'handle_taken',
					'That handle is already taken. Choose another.',
					[ 'status' => 409 ]
				);
			}

			wp_update_user( [
				'ID'           => $user_id,
				'display_name' => $display_name,
			] );

			update_user_meta( $user_id, 'aq_dob', $dob );
			update_user_meta( $user_id, 'aq_birthday', $dob );
			update_user_meta( $user_id, '_aq_birthday', $dob );
			update_user_meta( $user_id, 'aq_handle', $handle );
		} finally {
			if ( $lock_fh ) {
				flock( $lock_fh, LOCK_UN );
				fclose( $lock_fh );
			}
		}

		return new \WP_REST_Response( [
			'ok'   => true,
			'user' => [
				'id'          => $user_id,
				'displayName' => $display_name,
				'handle'      => $handle,
				'avatarUrl'   => esc_url_raw( get_avatar_url( $user_id, [ 'size' => 64 ] ) ),
			],
		], 200 );
	}

	public static function sign_out( \WP_REST_Request $request ): \WP_REST_Response {
		$uid = (int) get_current_user_id();
		if ( $uid > 0 ) {
			AQ_Session::rotate_device_gen( $uid );
		}
		wp_destroy_current_session();
		wp_clear_auth_cookie();
		AQ_Session::clear_device_cookie();

		return new \WP_REST_Response( [
			'ok'    => true,
			'nonce' => wp_create_nonce( 'wp_rest' ),
		], 200 );
	}

	public static function is_handle_taken( string $handle, int $exclude_user_id = 0 ): bool {
		$slug = strtolower( ltrim( trim( $handle ), '@' ) );
		if ( $slug === '' ) {
			return false;
		}
		$canonical = '@' . $slug;

		$query_args = [
			'number'     => 1,
			'fields'     => 'ID',
			'meta_query' => [
				[
					'key'     => 'aq_handle',
					'value'   => [ $canonical, $slug ],
					'compare' => 'IN',
				],
			],
		];
		if ( $exclude_user_id > 0 ) {
			$query_args['exclude'] = [ $exclude_user_id ];
		}
		$existing = get_users( $query_args );
		if ( ! empty( $existing ) ) {
			foreach ( $existing as $uid ) {
				if ( (int) $uid !== $exclude_user_id ) {
					return true;
				}
			}
		}

		$by_slug = get_user_by( 'slug', $slug );
		if ( $by_slug && (int) $by_slug->ID !== $exclude_user_id ) {
			return true;
		}
		$by_login = get_user_by( 'login', $slug );
		if ( $by_login && (int) $by_login->ID !== $exclude_user_id ) {
			return true;
		}

		if ( in_array( $slug, self::RESERVED_AGENT_HANDLES, true ) ) {
			if ( $exclude_user_id <= 0 ) {
				return true;
			}
			$self_user  = get_user_by( 'id', $exclude_user_id );
			$self_meta  = strtolower( ltrim( (string) get_user_meta( $exclude_user_id, 'aq_handle', true ), '@' ) );
			$self_slug  = $self_user ? strtolower( (string) ( $self_user->user_nicename ?? '' ) ) : '';
			$self_login = $self_user ? strtolower( (string) ( $self_user->user_login ?? '' ) ) : '';
			if ( $self_meta !== $slug && $self_slug !== $slug && $self_login !== $slug ) {
				return true;
			}
		}

		return false;
	}

	private static function unique_aq_handle( string $base, int $exclude_user_id = 0 ): string {
		$clean = strtolower( preg_replace( '/[^a-z0-9_]/', '_', $base ) );
		$clean = trim( $clean, '_' );
		if ( strlen( $clean ) < 2 ) {
			$clean = 'member';
		}
		if ( self::is_reserved_handle( $clean ) ) {
			$clean = 'quester';
		}
		$clean = substr( $clean, 0, 24 );
		$cand  = '@' . $clean;
		if ( ! self::is_reserved_handle( $cand ) && ! self::is_handle_taken( $cand, $exclude_user_id ) ) {
			return $cand;
		}
		for ( $i = 1; $i <= 40; $i++ ) {
			$suffix = (string) $i;
			$cand   = '@' . substr( $clean, 0, 24 - strlen( $suffix ) ) . $suffix;
			if ( ! self::is_reserved_handle( $cand ) && ! self::is_handle_taken( $cand, $exclude_user_id ) ) {
				return $cand;
			}
		}
		return '@' . substr( $clean, 0, 20 ) . strtolower( wp_generate_password( 4, false, false ) );
	}

	private static function is_reserved_handle( string $candidate ): bool {
		$c = strtolower( trim( ltrim( $candidate, '@' ) ) );
		if ( $c === '' ) {
			return false;
		}
		$normalized = str_replace( [ '.', '_' ], '-', $c );
		$trimmed    = trim( $normalized, '-' );
		if ( class_exists( '\AQ\Auth' ) ) {
			if (
				in_array( $c, \AQ\Auth::RESERVED_USERNAMES, true )
				|| in_array( $normalized, \AQ\Auth::RESERVED_USERNAMES, true )
				|| ( $trimmed !== '' && in_array( $trimmed, \AQ\Auth::RESERVED_USERNAMES, true ) )
			) {
				return true;
			}
		}
		if ( class_exists( '\AQ\Arta' ) ) {
			if (
				\AQ\Arta::is_reserved( $c )
				|| \AQ\Arta::is_reserved( $normalized )
				|| ( $trimmed !== '' && \AQ\Arta::is_reserved( $trimmed ) )
			) {
				return true;
			}
		}
		return false;
	}

	private static function safe_suggested_handle( string $email, string $fallback_login = '' ): string {
		$local = strstr( $email, '@', true ) ?: 'member';
		$slug  = strtolower( preg_replace( '/[^a-z0-9_]/', '_', $local ) );
		$slug  = trim( $slug, '_' );
		if ( $slug === '' || self::is_reserved_handle( $slug ) ) {
			$fb   = strtolower( preg_replace( '/[^a-z0-9_]/', '_', $fallback_login ) );
			$fb   = trim( $fb, '_' );
			$slug = ( $fb !== '' && ! self::is_reserved_handle( $fb ) ) ? $fb : 'quester';
		}
		return '@' . substr( $slug, 0, 24 );
	}

	private static function handle_lock_path( string $slug ): string {
		return sys_get_temp_dir() . '/aq-handle-' . md5( strtolower( $slug ) ) . '.lock';
	}

	private static function is_valid_age_13_plus( string $dob ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $dob, $m ) ) {
			return false;
		}
		$y     = (int) $m[1];
		$month = (int) $m[2];
		$day   = (int) $m[3];
		if ( ! checkdate( $month, $day, $y ) ) {
			return false;
		}
		$birth = \DateTimeImmutable::createFromFormat( 'Y-m-d', sprintf( '%04d-%02d-%02d', $y, $month, $day ) );
		$today = new \DateTimeImmutable( 'today' );
		if ( ! $birth || $birth > $today ) {
			return false;
		}
		return $birth->diff( $today )->y >= 13;
	}

	/** Atomic wrong-code counter. A read-modify-write on the transient races two requests into the same count. */
	private static function otp_tries_key( string $email ): string {
		return 'aq_otp_tries_' . md5( strtolower( $email ) );
	}

	private static function otp_lock_path( string $email ): string {
		return sys_get_temp_dir() . '/aq-otp-' . md5( strtolower( $email ) ) . '.lock';
	}

	private static function otp_tries( string $email ): int {
		return (int) get_transient( self::otp_tries_key( $email ) );
	}

	private static function bump_otp_tries( string $email ): int {
		$path = self::otp_lock_path( $email );
		$fh   = fopen( $path, 'c' );
		if ( ! $fh ) {
			$n = self::otp_tries( $email ) + 1;
			set_transient( self::otp_tries_key( $email ), $n, self::OTP_TTL );
			return $n;
		}
		try {
			flock( $fh, LOCK_EX );
			$n = self::otp_tries( $email ) + 1;
			set_transient( self::otp_tries_key( $email ), $n, self::OTP_TTL );
			return $n;
		} finally {
			flock( $fh, LOCK_UN );
			fclose( $fh );
		}
	}

	private static function client_ip(): string {
		$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}
}

