<?php
/**
 * Standalone unit tests for AQ\ProfileNames, AQ\ProfileNamesSurfaces, and their
 * Auth::me / Auth::profile_update / Social::profile / Learn / REST surface wiring
 * (two names per profile, founder LTR seed, direction selection, RTL fallback,
 * auth guard, non-scalar safety, sanitisation/length cap, feed/notebook/rankings/
 * leaderboard/search/title enrichment) (#338, #343).
 *
 *   php wp-content/plugins/aquest/tools/test-profile-names.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	if ( ! class_exists( '\\AQ\\Data', false ) ) {
		final class Data {
			public static function t( $name ) { return 'wp_' . $name; }
			public static function col( $sql, $args = [] ) { return 0; }
		}
	}
	if ( ! class_exists( '\\AQ\\Rest', false ) ) {
		final class Rest {
			const NS = 'aq/v1';
			public static $uid = 0;
			public static function uid() { return (int) self::$uid; }
			public static function p( $req, $key, $default = null ) {
				return is_array( $req ) && array_key_exists( $key, $req ) ? $req[ $key ] : $default;
			}
			public static function err( $code, $msg, $status = 400 ) {
				return new \WP_Error( $code, $msg, [ 'status' => $status ] );
			}
			public static function throttle( $key, $max, $window ) { return false; }
		}
	}
	if ( ! class_exists( '\\AQ\\Notify', false ) ) {
		final class Notify {
			public static $pushes = [];
			public static function push( $uid, $type, $title, $body = '', $url = '', $ref = '' ) {
				self::$pushes[] = [ $uid, $type, $title, $body, $url, $ref ];
			}
		}
	}
	if ( ! class_exists( '\\AQ\\Economy', false ) ) {
		final class Economy {
			public static function points_balance( $uid ) { return 10; }
			public static function coin_balance( $uid ) { return 5; }
			public static function tier( $pts ) { return 'Quester'; }
			public static function tier_progress( $pts ) { return [ 'label' => 'Quester', 'next' => null, 'pct' => 0, 'remaining' => 0 ]; }
			public static function points_by_track( $uid ) { return [ 'learn' => 10, 'donate' => 0, 'volunteer' => 0, 'outreach' => 0 ]; }
		}
	}
	if ( ! class_exists( '\\AQ\\Assistant', false ) ) {
		final class Assistant {
			public static function bot_user_id() { return 0; }
		}
	}
	if ( ! class_exists( '\\AQ\\Notebook', false ) ) {
		final class Notebook {
			public static function published_count( $uid ) { return 0; }
		}
	}
	if ( ! class_exists( '\\AQ\\Verify', false ) ) {
		final class Verify {
			public static function avatar_url( $uid, $size = 96 ) { return ''; }
			public static function joined_label( $reg ) { return '2026'; }
			public static function is_verified( $uid ) { return false; }
			public static function has_badge( $uid ) { return false; }
			public static function has_identity( $uid ) { return true; }
			public static function full_name( $uid ) { return trim( (string) \get_user_meta( (int) $uid, 'aq_full_name', true ) ); }
			public static function birthday( $uid ) { return ''; }
			public static function palm_url( $uid ) { return ''; }
			public static function banner_url( $uid ) { return ''; }
		}
	}
	if ( ! class_exists( '\\AQ\\I18n', false ) ) {
		final class I18n {
			public static $lang = 'en';
			public static function current() { return self::$lang; }
			public static function language_code( $c ) { return $c === 'en' ? 'en' : ''; }
		}
	}
	if ( ! class_exists( '\\AQ\\Arta', false ) ) {
		final class Arta {
			public static function is_reserved( $u ) { return false; }
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }

	$GLOBALS['T_OPTIONS']      = [];
	$GLOBALS['T_USERS']        = [];
	$GLOBALS['T_META']         = [];
	$GLOBALS['T_ADMINS']       = [];
	$GLOBALS['T_QUERY_VAR']    = [];
	$GLOBALS['T_FEED_POST']    = null;
	$GLOBALS['T_USER_BY_CALLS'] = 0;

	if ( ! class_exists( '\\WP_Error', false ) ) {
		class WP_Error {
			public $code;
			public $message;
			public $data;
			public function __construct( $code = '', $message = '', $data = '' ) {
				$this->code    = $code;
				$this->message = $message;
				$this->data    = $data;
			}
			public function get_error_code() { return $this->code; }
			public function get_error_message() { return $this->message; }
			public function get_error_data() { return $this->data; }
		}
	}
	function is_wp_error( $thing ) { return $thing instanceof \WP_Error; }
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $name ] : $default;
	}
	function get_query_var( $key, $default = '' ) {
		return array_key_exists( $key, $GLOBALS['T_QUERY_VAR'] ) ? $GLOBALS['T_QUERY_VAR'][ $key ] : $default;
	}
	function aq_app_current_feed_post() {
		return $GLOBALS['T_FEED_POST'];
	}
	function sanitize_title( $s ) {
		return strtolower( trim( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ), '-' ) );
	}
	function sanitize_text_field( $s ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $s ) ) );
	}
	function sanitize_textarea_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function esc_url_raw( $url, $protocols = null ) {
		$url = trim( (string) $url );
		if ( '' === $url ) { return ''; }
		$allowed = is_array( $protocols ) ? $protocols : [ 'http', 'https' ];
		$scheme  = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		return ( '' !== $scheme && in_array( $scheme, $allowed, true ) ) ? $url : '';
	}
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
	}
	function wp_get_current_user() {
		return $GLOBALS['T_USERS'][ \AQ\Rest::$uid ] ?? (object) [ 'ID' => 0, 'display_name' => '', 'user_nicename' => '', 'user_registered' => '' ];
	}
	function get_user_by( $field, $value ) {
		$GLOBALS['T_USER_BY_CALLS']++;
		$needle = strtolower( (string) $value );
		foreach ( $GLOBALS['T_USERS'] as $u ) {
			if ( 'slug' === $field && strtolower( (string) $u->user_nicename ) === $needle ) { return $u; }
			if ( 'login' === $field && strtolower( (string) $u->user_login ) === $needle ) { return $u; }
		}
		return false;
	}
	function username_exists( $u ) {
		$m = get_user_by( 'login', $u );
		return $m ? (int) $m->ID : false;
	}
	function wp_update_user( $data ) {
		$id = (int) ( $data['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['T_USERS'][ $id ] ) ) { return new \WP_Error( 'missing', 'missing' ); }
		foreach ( $data as $k => $v ) {
			if ( 'ID' !== $k ) { $GLOBALS['T_USERS'][ $id ]->$k = $v; }
		}
		return $id;
	}
	function metadata_exists( $type, $uid, $key ) {
		return array_key_exists( (string) $key, $GLOBALS['T_META'][ (int) $uid ] ?? [] );
	}
	function get_user_meta( $uid, $key = '', $single = false ) {
		$uid = (int) $uid;
		if ( '' === $key ) {
			return $GLOBALS['T_META'][ $uid ] ?? [];
		}
		if ( ! isset( $GLOBALS['T_META'][ $uid ] ) || ! array_key_exists( $key, $GLOBALS['T_META'][ $uid ] ) ) {
			return $single ? '' : [];
		}
		$val = $GLOBALS['T_META'][ $uid ][ $key ];
		return $single ? $val : [ $val ];
	}
	function update_user_meta( $uid, $key, $value ) {
		$GLOBALS['T_META'][ (int) $uid ][ (string) $key ] = $value;
		return true;
	}
	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['T_META'][ (int) $uid ][ (string) $key ] );
		return true;
	}
	function user_can( $uid, $cap ) {
		return 'manage_options' === $cap && ! empty( $GLOBALS['T_ADMINS'][ (int) $uid ] );
	}

	class AQ_Test_Rest_Request {
		private $route;
		public function __construct( $route ) { $this->route = $route; }
		public function get_route() { return $this->route; }
	}
	class AQ_Test_Rest_Response {
		private $data;
		private $status;
		public function __construct( $data, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function get_data() { return $this->data; }
		public function set_data( $data ) { $this->data = $data; }
		public function get_status() { return $this->status; }
	}

	require_once dirname( __DIR__ ) . '/src/Founder.php';
	require_once dirname( __DIR__ ) . '/src/ProfileAd.php';
	require_once dirname( __DIR__ ) . '/src/ProfileNames.php';
	require_once dirname( __DIR__ ) . '/src/ProfileNamesSurfaces.php';
	require_once dirname( __DIR__ ) . '/src/Auth.php';
	require_once dirname( __DIR__ ) . '/src/Learn.php';

	$passes = 0;
	$fails  = 0;
	$ok = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$reset = function () {
		$GLOBALS['T_OPTIONS']       = [];
		$GLOBALS['T_USERS']         = [];
		$GLOBALS['T_META']          = [];
		$GLOBALS['T_ADMINS']        = [];
		$GLOBALS['T_QUERY_VAR']     = [];
		$GLOBALS['T_FEED_POST']     = null;
		$GLOBALS['T_USER_BY_CALLS'] = 0;
		\AQ\Rest::$uid              = 0;
		\AQ\I18n::$lang             = 'en';
		\AQ\Notify::$pushes         = [];
		\AQ\ProfileNamesSurfaces::reset_cache();
	};

	// ── 1. Legacy fallback chain (aq_full_name -> display_name -> user_nicename) ─
	$reset();
	$GLOBALS['T_USERS'][10] = (object) [
		'ID'              => 10,
		'user_login'      => 'ada',
		'user_nicename'   => 'ada-lovelace',
		'display_name'    => 'Ada Display',
		'user_registered' => '2026-06-01 00:00:00',
	];
	$GLOBALS['T_META'][10] = [ 'aq_full_name' => 'Ada Lovelace' ];

	$ok( \AQ\ProfileNames::ltr( 10 ) === 'Ada Lovelace', 'ltr() falls back to aq_full_name when aq_name_ltr is unset' );
	$ok( \AQ\ProfileNames::rtl( 10 ) === '', 'rtl() returns empty string when aq_name_rtl is unset' );
	$ok(
		\AQ\ProfileNames::pair( 10 ) === [ 'name_ltr' => 'Ada Lovelace', 'name_rtl' => '' ],
		'pair() exposes both name_ltr and name_rtl'
	);

	unset( $GLOBALS['T_META'][10]['aq_full_name'] );
	$ok( \AQ\ProfileNames::ltr( 10 ) === 'Ada Display', 'ltr() falls back to display_name when aq_full_name is empty' );
	$GLOBALS['T_USERS'][10]->display_name = '';
	$ok( \AQ\ProfileNames::ltr( 10 ) === 'ada-lovelace', 'ltr() falls back to user_nicename when display_name is empty' );

	// ── 2. Founder (@artaceo) LTR seed without DB edits and no invented RTL ────
	$reset();
	$GLOBALS['T_USERS'][7] = (object) [
		'ID'              => 7,
		'user_login'      => 'artaceo',
		'user_nicename'   => 'artaceo',
		'display_name'    => 'Arash',
		'user_registered' => '2026-05-15 00:00:00',
	];
	$GLOBALS['T_META'][7] = [ 'aq_full_name' => 'Arash A.' ];

	$ok( \AQ\ProfileNames::is_founder_uid( 7 ) === true, 'is_founder_uid() matches Founder::slug() artaceo' );
	$ok( \AQ\ProfileNames::ltr( 7 ) === 'Arash Ashrafnejad', 'founder ltr() seeds Arash Ashrafnejad without DB edits' );
	$ok( \AQ\ProfileNames::rtl( 7 ) === '', 'founder rtl() does not invent an RTL spelling' );
	$ok( \AQ\ProfileNames::for_lang( 7, 'en' ) === 'Arash Ashrafnejad', 'founder for_lang(en) returns Arash Ashrafnejad' );
	$ok( \AQ\ProfileNames::for_lang( 7, 'fr' ) === 'Arash Ashrafnejad', 'founder for_lang(fr) returns identical LTR name' );
	$ok( \AQ\ProfileNames::for_lang( 7, 'es' ) === 'Arash Ashrafnejad', 'founder for_lang(es) returns identical LTR name' );
	$ok( \AQ\ProfileNames::for_lang( 7, 'fa' ) === 'Arash Ashrafnejad', 'founder for_lang(fa) falls back to LTR unchanged when RTL is empty' );
	$ok( \AQ\ProfileNames::for_lang( 7, 'ar' ) === 'Arash Ashrafnejad', 'founder for_lang(ar) falls back to LTR unchanged when RTL is empty' );

	// Custom aq_founder_slug option moves the seed cleanly.
	$GLOBALS['T_USERS'][8] = (object) [ 'ID' => 8, 'user_login' => 'customfounder', 'user_nicename' => 'customfounder', 'display_name' => 'CF', 'user_registered' => '2026-05-15 00:00:00' ];
	$GLOBALS['T_OPTIONS'][ \AQ\Founder::SLUG_OPTION ] = 'customfounder';
	$ok( \AQ\ProfileNames::ltr( 8 ) === 'Arash Ashrafnejad', 'founder LTR seed follows Founder::slug() option override' );
	$ok( \AQ\ProfileNames::ltr( 7 ) === 'Arash A.', 'previous founder slug uses normal fallback when option changes' );
	$GLOBALS['T_OPTIONS'] = [];

	// ── 3. Saving & reading both names + direction selection across all RTL langs
	$saved = \AQ\ProfileNames::save( 7, 'Arash Ashrafnejad', 'آرش اشرف‌نژاد', 7 );
	$ok(
		$saved === [ 'name_ltr' => 'Arash Ashrafnejad', 'name_rtl' => 'آرش اشرف‌نژاد' ],
		'save() persists both LTR and RTL names for self'
	);
	foreach ( [ 'en', 'fr', 'es', 'de', 'tr', 'zh', 'ja' ] as $ltr_lang ) {
		$ok(
			\AQ\ProfileNames::for_lang( 7, $ltr_lang ) === 'Arash Ashrafnejad',
			"for_lang($ltr_lang) returns identical LTR name"
		);
	}
	foreach ( [ 'ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ckb', 'dv', 'ug', 'yi', 'fa-IR', 'ar_EG' ] as $rtl_lang ) {
		$ok(
			\AQ\ProfileNames::for_lang( 7, $rtl_lang ) === 'آرش اشرف‌نژاد',
			"for_lang($rtl_lang) returns identical RTL name"
		);
	}

	// Clearing RTL reverts RTL languages to LTR fallback without touching LTR.
	$cleared = \AQ\ProfileNames::save( 7, null, '', 7 );
	$ok(
		$cleared === [ 'name_ltr' => 'Arash Ashrafnejad', 'name_rtl' => '' ],
		'save(null, "") clears RTL while preserving LTR'
	);
	$ok( \AQ\ProfileNames::for_lang( 7, 'fa' ) === 'Arash Ashrafnejad', 'cleared RTL falls back to LTR in Persian' );

	// ── 4. Permission checks: only self or admin may edit ─────────────────────
	$reset();
	$GLOBALS['T_USERS'][20] = (object) [ 'ID' => 20, 'user_login' => 'alice', 'user_nicename' => 'alice', 'display_name' => 'Alice', 'user_registered' => '2026-06-01 00:00:00' ];
	$GLOBALS['T_USERS'][21] = (object) [ 'ID' => 21, 'user_login' => 'bob', 'user_nicename' => 'bob', 'display_name' => 'Bob', 'user_registered' => '2026-06-01 00:00:00' ];
	$GLOBALS['T_ADMINS'][99] = true;

	$ok( \AQ\ProfileNames::can_edit( 20, 20 ) === true, 'member can edit their own names' );
	$ok( \AQ\ProfileNames::can_edit( 21, 20 ) === false, 'other member cannot edit someone else names' );
	$ok( \AQ\ProfileNames::can_edit( 99, 20 ) === true, 'admin (manage_options) can edit another member names' );
	$ok( \AQ\ProfileNames::can_edit( 0, 20 ) === false, 'signed-out actor cannot edit names' );

	$denied = \AQ\ProfileNames::save( 20, 'Hijacked', 'مخرب', 21 );
	$ok( $denied instanceof \WP_Error && 'forbidden' === $denied->get_error_code(), 'save() refuses non-owner non-admin with forbidden WP_Error' );
	$ok( \AQ\ProfileNames::ltr( 20 ) === 'Alice' && \AQ\ProfileNames::rtl( 20 ) === '', 'refused save() leaves stored meta untouched' );

	$admin_ok = \AQ\ProfileNames::save( 20, 'Alice Admin-Edited', 'آلیس', 99 );
	$ok(
		$admin_ok === [ 'name_ltr' => 'Alice Admin-Edited', 'name_rtl' => 'آلیس' ],
		'admin can save names for another member'
	);

	// ── 5. Sanitisation, 80-char cap, and non-scalar JSON safety ──────────────
	$long = str_repeat( 'ش', 100 );
	$clean_long = \AQ\ProfileNames::clean( "  <b>{$long}</b>\n\t  " );
	$ok( mb_strlen( $clean_long, 'UTF-8' ) === \AQ\ProfileNames::MAX_LEN, 'clean() strips HTML/whitespace and caps multibyte names at 80 chars' );
	$ok( \AQ\ProfileNames::clean( "<b>Jane</b>\nDoe" ) === 'Jane Doe', 'clean() collapses newlines and strips tags' );

	$warnings = [];
	set_error_handler( function ( $errno, $errstr ) use ( &$warnings ) {
		$warnings[] = $errstr;
		return true;
	} );
	foreach ( [ [ 'arr' ], (object) [ 'k' => 'v' ], true, false ] as $bad ) {
		$ok( '' === \AQ\ProfileNames::clean( $bad ), 'clean() returns empty string for non-scalar/bool input' );
		$ok( false === \AQ\ProfileNames::is_rtl_lang( $bad ), 'is_rtl_lang() returns false for non-scalar/bool input' );
		$prep_err = \AQ\ProfileNames::prepare_update( $bad, null );
		$ok( is_wp_error( $prep_err ) && 'bad_profile_name' === $prep_err->get_error_code(), 'prepare_update() rejects non-scalar/bool name_ltr' );
	}
	restore_error_handler();
	$ok( count( $warnings ) === 0, 'non-scalar inputs emit zero PHP warnings/notices' );

	// ── 6. Auth::me() & Auth::profile_update() integration ────────────────────
	$reset();
	$GLOBALS['T_USERS'][1] = (object) [ 'ID' => 1, 'user_login' => 'artaceo', 'user_nicename' => 'artaceo', 'display_name' => 'Arash', 'user_registered' => '2026-05-15 00:00:00' ];
	$GLOBALS['T_USERS'][2] = (object) [ 'ID' => 2, 'user_login' => 'alice', 'user_nicename' => 'alice', 'display_name' => 'Alice', 'user_registered' => '2026-06-01 00:00:00' ];

	\AQ\Rest::$uid = 1;
	$me_founder = \AQ\Auth::me( [] );
	$ok(
		( $me_founder['user']['name_ltr'] ?? '' ) === 'Arash Ashrafnejad'
			&& ( $me_founder['user']['name_rtl'] ?? null ) === '',
		'Auth::me() exposes seeded name_ltr and empty name_rtl for @artaceo'
	);

	\AQ\Rest::$uid = 2;
	$upd = \AQ\Auth::profile_update( [ 'name' => 'Alice', 'bio' => 'Explorer', 'name_ltr' => 'Alice Liddell', 'name_rtl' => 'آلیس لیدل' ] );
	$ok(
		! is_wp_error( $upd ) && $upd['name_ltr'] === 'Alice Liddell' && $upd['name_rtl'] === 'آلیس لیدل',
		'Auth::profile_update() persists and returns name_ltr and name_rtl'
	);

	// Omitting name_ltr and name_rtl leaves them intact.
	$upd2 = \AQ\Auth::profile_update( [ 'name' => 'Alice', 'bio' => 'New bio' ] );
	$ok(
		! is_wp_error( $upd2 ) && $upd2['name_ltr'] === 'Alice Liddell' && $upd2['name_rtl'] === 'آلیس لیدل',
		'omitting name_ltr/name_rtl in Auth::profile_update() preserves saved values'
	);

	// Malformed non-scalar name_rtl aborts atomically before mutating display_name/bio.
	$bad_upd = \AQ\Auth::profile_update( [ 'name' => 'Mutated', 'bio' => 'Mutated bio', 'name_rtl' => [ 'bad' ] ] );
	$ok( is_wp_error( $bad_upd ) && 'bad_profile_name' === $bad_upd->get_error_code(), 'Auth::profile_update() rejects array name_rtl with bad_profile_name' );
	$ok( $GLOBALS['T_USERS'][2]->display_name === 'Alice', 'rejected profile_update() does not partially mutate display_name' );

	// Clearing name_rtl reverts RTL to empty while keeping name_ltr.
	$clr_upd = \AQ\Auth::profile_update( [ 'name' => 'Alice', 'bio' => 'New bio', 'name_rtl' => '' ] );
	$ok( ! is_wp_error( $clr_upd ) && $clr_upd['name_ltr'] === 'Alice Liddell' && $clr_upd['name_rtl'] === '', 'Auth::profile_update() clears name_rtl when empty string is sent' );

	// ── 7. Social::profile() wiring check ─────────────────────────────────────
	$social_src = file_get_contents( dirname( __DIR__ ) . '/src/Social.php' );
	$ok(
		is_string( $social_src )
			&& false !== strpos( $social_src, 'ProfileNames::pair(' )
			&& false !== strpos( $social_src, "'name_ltr'" )
			&& false !== strpos( $social_src, "'name_rtl'" ),
		'Social::profile() exposes name_ltr and name_rtl in the public profile payload'
	);

	// ── 8. ProfileNamesSurfaces REST enrichment & title filtering (#343) ──────
	$reset();
	$GLOBALS['T_USERS'][1] = (object) [
		'ID'              => 1,
		'user_login'      => 'artaceo',
		'user_nicename'   => 'artaceo',
		'display_name'    => '𝙰𝚛𝚊𝚜𝚑',
		'user_registered' => '2026-05-15 00:00:00',
	];
	$GLOBALS['T_USERS'][2] = (object) [
		'ID'              => 2,
		'user_login'      => 'sara',
		'user_nicename'   => 'sara',
		'display_name'    => 'Sara',
		'user_registered' => '2026-06-01 00:00:00',
	];
	$GLOBALS['T_META'][2] = [
		'aq_name_ltr' => 'Sara Ahmadi',
		'aq_name_rtl' => 'سارا احمدی',
	];

	// Feed posts list: author, attached nb.author, media[].work.author, repost.author
	$feed_resp = new AQ_Test_Rest_Response( [
		'items' => [
			[
				'id'     => 101,
				'author' => [ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑', 'slug' => 'artaceo' ],
				'nb'     => [ 'id' => 55, 'author' => [ 'id' => 2, 'name' => 'Sara', 'slug' => 'sara' ] ],
				'media'  => [ [ 'id' => 9, 'work' => [ 'id' => 55, 'author' => [ 'slug' => 'artaceo', 'name' => '𝙰𝚛𝚊𝚜𝚑' ] ] ] ],
				'repost' => [ 'id' => 88, 'author' => [ 'id' => 2, 'name' => 'Sara', 'slug' => 'sara' ] ],
			],
		],
	] );
	$feed_out = \AQ\ProfileNamesSurfaces::enrich_rest_response( $feed_resp, null, new AQ_Test_Rest_Request( '/aq/v1/posts' ) )->get_data();
	$p0 = $feed_out['items'][0];
	$ok(
		$p0['author']['name'] === '𝙰𝚛𝚊𝚜𝚑'
			&& $p0['author']['name_ltr'] === 'Arash Ashrafnejad'
			&& $p0['author']['name_rtl'] === '',
		'GET /posts enriches @artaceo author with name_ltr=Arash Ashrafnejad while keeping name'
	);
	$ok(
		$p0['nb']['author']['name_ltr'] === 'Sara Ahmadi'
			&& $p0['nb']['author']['name_rtl'] === 'سارا احمدی',
		'GET /posts enriches attached notebook author with LTR/RTL pair'
	);
	$ok(
		$p0['media'][0]['work']['author']['name_ltr'] === 'Arash Ashrafnejad',
		'GET /posts enriches media[].work.author via slug lookup'
	);
	$ok(
		$p0['repost']['author']['name_ltr'] === 'Sara Ahmadi'
			&& $p0['repost']['author']['name_rtl'] === 'سارا احمدی',
		'GET /posts enriches repost author recursively'
	);

	// Slug miss memoisation: repeated unknown slug does not re-query get_user_by()
	$before_calls = $GLOBALS['T_USER_BY_CALLS'];
	$miss1 = \AQ\ProfileNamesSurfaces::pair_for( 0, 'deleted-user' );
	$after_first = $GLOBALS['T_USER_BY_CALLS'];
	$miss2 = \AQ\ProfileNamesSurfaces::pair_for( 0, 'deleted-user' );
	$ok(
		null === $miss1 && null === $miss2 && $after_first > $before_calls && $GLOBALS['T_USER_BY_CALLS'] === $after_first,
		'pair_for() memoises slug misses so unknown slugs do not re-query get_user_by()'
	);

	// Notebook comments (nested replies + single-comment POST response)
	$nbc_resp = new AQ_Test_Rest_Response( [
		'items' => [
			[
				'id'      => 1,
				'author'  => [ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑', 'slug' => 'artaceo' ],
				'replies' => [
					[ 'id' => 2, 'author' => [ 'id' => 2, 'name' => 'Sara', 'slug' => 'sara' ] ],
				],
			],
		],
	] );
	$nbc_out = \AQ\ProfileNamesSurfaces::enrich_rest_response( $nbc_resp, null, new AQ_Test_Rest_Request( '/aq/v1/notebooks/55/comments' ) )->get_data();
	$ok(
		$nbc_out['items'][0]['author']['name_ltr'] === 'Arash Ashrafnejad'
			&& $nbc_out['items'][0]['replies'][0]['author']['name_rtl'] === 'سارا احمدی',
		'GET /notebooks/{id}/comments enriches top-level and nested reply authors'
	);

	$nbc_single = new AQ_Test_Rest_Response( [
		'id'     => 3,
		'author' => [ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑', 'slug' => 'artaceo' ],
	] );
	$nbc_single_out = \AQ\ProfileNamesSurfaces::enrich_rest_response( $nbc_single, null, new AQ_Test_Rest_Request( '/aq/v1/notebooks/55/comments' ) )->get_data();
	$ok(
		$nbc_single_out['author']['name_ltr'] === 'Arash Ashrafnejad',
		'POST /notebooks/{id}/comments single-comment response is enriched with name_ltr'
	);

	// Challenge rankings (Rankings.tsx) + Economy leaderboard + suggest/follow
	$ch_resp = new AQ_Test_Rest_Response( [
		'id'    => 3,
		'board' => [
			[ 'rank' => 1, 'nb_id' => 55, 'author' => [ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑', 'slug' => 'artaceo' ] ],
		],
	] );
	$ch_out = \AQ\ProfileNamesSurfaces::enrich_rest_response( $ch_resp, null, new AQ_Test_Rest_Request( '/aq/v1/challenges' ) )->get_data();
	$ok(
		$ch_out['board'][0]['author']['name_ltr'] === 'Arash Ashrafnejad'
			&& $ch_out['board'][0]['author']['name'] === '𝙰𝚛𝚊𝚜𝚑',
		'GET /challenges enriches board[].author for Rankings.tsx'
	);

	$lb_resp = new AQ_Test_Rest_Response( [
		'items' => [
			[ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑', 'slug' => 'artaceo', 'points' => 100 ],
			[ 'id' => 2, 'name' => 'Sara', 'slug' => 'sara', 'points' => 90 ],
		],
	] );
	$lb_out = \AQ\ProfileNamesSurfaces::enrich_rest_response( $lb_resp, null, new AQ_Test_Rest_Request( '/aq/v1/leaderboard' ) )->get_data();
	$ok(
		$lb_out['items'][0]['name_ltr'] === 'Arash Ashrafnejad'
			&& $lb_out['items'][1]['name_rtl'] === 'سارا احمدی',
		'GET /leaderboard enriches member cards with name_ltr and name_rtl'
	);

	$sf_resp = new AQ_Test_Rest_Response( [
		'items' => [
			[ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑', 'slug' => 'artaceo' ],
		],
	] );
	$sf_out = \AQ\ProfileNamesSurfaces::enrich_rest_response( $sf_resp, null, new AQ_Test_Rest_Request( '/aq/v1/suggest/follow' ) )->get_data();
	$ok(
		$sf_out['items'][0]['name_ltr'] === 'Arash Ashrafnejad',
		'GET /suggest/follow enriches WhoToFollow cards with name_ltr'
	);

	// 4xx error responses and non-aq/v1 routes are untouched
	$err_resp = new AQ_Test_Rest_Response( [ 'author' => [ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑' ] ], 404 );
	$err_out  = \AQ\ProfileNamesSurfaces::enrich_rest_response( $err_resp, null, new AQ_Test_Rest_Request( '/aq/v1/posts/999' ) )->get_data();
	$ok( ! isset( $err_out['author']['name_ltr'] ), '4xx REST responses are not mutated' );

	$other_resp = new AQ_Test_Rest_Response( [ 'items' => [ [ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑' ] ] ], 200 );
	$other_out  = \AQ\ProfileNamesSurfaces::enrich_rest_response( $other_resp, null, new AQ_Test_Rest_Request( '/wp/v2/users' ) )->get_data();
	$ok( ! isset( $other_out['items'][0]['name_ltr'] ), 'non-aq/v1 routes are not mutated' );

	// Document title filter for profile & focused post in LTR and RTL languages
	$GLOBALS['T_QUERY_VAR']['aq_profile'] = 'sara';
	\AQ\I18n::$lang = 'fa';
	$tp_rtl = \AQ\ProfileNamesSurfaces::filter_document_title_parts( [ 'title' => 'Sara' ] );
	$ok( $tp_rtl['title'] === 'سارا احمدی', 'filter_document_title_parts() uses RTL name on /fa/ profile' );

	\AQ\I18n::$lang = 'fr';
	$tp_ltr = \AQ\ProfileNamesSurfaces::filter_document_title_parts( [ 'title' => 'Sara' ] );
	$ok( $tp_ltr['title'] === 'Sara Ahmadi', 'filter_document_title_parts() uses LTR name on /fr/ profile' );

	$GLOBALS['T_QUERY_VAR'] = [];
	$GLOBALS['T_FEED_POST'] = [ 'id' => 101, 'author' => [ 'id' => 1, 'name' => '𝙰𝚛𝚊𝚜𝚑' ] ];
	\AQ\I18n::$lang = 'es';
	$tp_post = \AQ\ProfileNamesSurfaces::filter_document_title_parts( [ 'title' => '𝙰𝚛𝚊𝚜𝚑: “Hello world”' ] );
	$ok( $tp_post['title'] === 'Arash Ashrafnejad: “Hello world”', 'filter_document_title_parts() replaces raw author prefix on focused post' );

	// ── 9. Learn::shape_comment() & Learn::course_rankings() (#343) ───────────
	$comment_row = [
		'id'          => 11,
		'parent_id'   => 0,
		'author_id'   => 1,
		'body'        => 'Great question',
		'votes'       => 3,
		'reply_count' => 0,
		'flagged'     => 0,
		'appealed'    => 0,
		'anchor'      => 0,
		'created'     => 1700000000,
		'ref'         => '',
	];
	$shaped_founder = \AQ\Learn::shape_comment( $comment_row, 2, [] );
	$ok(
		$shaped_founder['author'] === '𝙰𝚛𝚊𝚜𝚑'
			&& $shaped_founder['author_ltr'] === 'Arash Ashrafnejad'
			&& $shaped_founder['author_rtl'] === '',
		'Learn::shape_comment() adds author_ltr/author_rtl for @artaceo while keeping author'
	);
	$comment_row['author_id'] = 2;
	$shaped_sara = \AQ\Learn::shape_comment( $comment_row, 1, [] );
	$ok(
		$shaped_sara['author_ltr'] === 'Sara Ahmadi'
			&& $shaped_sara['author_rtl'] === 'سارا احمدی',
		'Learn::shape_comment() adds saved LTR/RTL pair for regular member'
	);

	$learn_src = file_get_contents( dirname( __DIR__ ) . '/src/Learn.php' );
	$ok(
		is_string( $learn_src )
			&& substr_count( $learn_src, "'name_ltr'" ) >= 2
			&& substr_count( $learn_src, "'name_rtl'" ) >= 2,
		'Learn::course_rankings() exposes name_ltr and name_rtl on archived and live boards'
	);

	// ── 10. aquest.php eager-load & hooks wiring check ────────────────────────
	$aquest_src = file_get_contents( dirname( __DIR__ ) . '/aquest.php' );
	$ok(
		is_string( $aquest_src )
			&& false !== strpos( $aquest_src, "'FeedHide'" )
			&& false !== strpos( $aquest_src, 'AQ\\FeedHide::hooks();' )
			&& false !== strpos( $aquest_src, "'ProfileNamesSurfaces'" )
			&& false !== strpos( $aquest_src, 'AQ\\ProfileNamesSurfaces::hooks();' ),
		'aquest.php eagerly loads and hooks both AQ\\FeedHide and AQ\\ProfileNamesSurfaces'
	);

	// ── 11. Theme SSR / schema / window.AQ_USER name resolution (#345) ─────────
	$aq_theme_dir   = dirname( __DIR__, 3 ) . '/themes/artaquest-theme';
	$aq_app_src     = (string) @file_get_contents( $aq_theme_dir . '/includes/aq-app.php' );
	$aq_tpl_src     = (string) @file_get_contents( $aq_theme_dir . '/template-aq-app.php' );
	$aq_schema_src  = (string) @file_get_contents( $aq_theme_dir . '/includes/aq-seo-schema.php' );
	$ok(
		'' !== $aq_app_src && false !== strpos( $aq_app_src, '\\AQ\\ProfileNames::for_lang( (int) $u->ID, $aq_lang, $u )' ),
		'theme aq_profile_name() resolves through AQ\\ProfileNames::for_lang() for the active language'
	);
	$ok(
		false === strpos( $aq_app_src, "esc_html( \$author->display_name ) . '</p>'" )
			&& false === strpos( $aq_app_src, "esc_html( \$ca->display_name )" )
			&& false !== strpos( $aq_app_src, '$saname = aq_notebook_citation_author( $nb );' )
			&& false !== strpos( $aq_app_src, 'function_exists( \'aq_profile_name\' ) ? trim( (string) aq_profile_name( $sauthor ) ) : \'\'' ),
		'theme crawler thread authors, replies and citation_author use aq_profile_name()'
	);
	$ok(
		false !== strpos( $aq_tpl_src, "'name_ltr' => class_exists( '\\AQ\\ProfileNames' )" )
			&& false !== strpos( $aq_tpl_src, "'name_rtl' => class_exists( '\\AQ\\ProfileNames' )" ),
		'window.AQ_USER carries name_ltr and name_rtl'
	);
	$ok(
		false !== strpos( $aq_tpl_src, 'aq_profile_name( $aq_sa_author )' ),
		'server-rendered journal article byline uses aq_profile_name()'
	);
	$ok(
		false !== strpos( $aq_schema_src, '$fu = get_user_by( \'slug\', $nice );' )
			&& false !== strpos( $aq_schema_src, 'aq_profile_name( $author ) ) ? aq_profile_name( $author )' ),
		'schema forum authors and work submitter fall back to aq_profile_name()'
	);

	$aq_public_src = (string) @file_get_contents( $aq_theme_dir . '/includes/aq-public-profile.php' );
	$ok(
		false !== strpos( $aq_app_src, '$fpost_author_name = (string) ( $fpost[\'author\'][\'name\'] ?? \'a member\' );' )
			&& false !== strpos( $aq_app_src, "'A post by ' . \$fpost_author_name . ' on ArtaQuest.'" )
			&& false !== strpos( $aq_app_src, "'A post by ' . \$fpost_author_name . ' on ArtaQuest'" )
			&& false === strpos( $aq_app_src, "'A post by ' . ( \$fpost['author']['name'] ?? 'a member' )" ),
		'focused feed post description and image alt use the resolved profile name'
	);
	$ok(
		false !== strpos( $aq_public_src, '$published = trim( (string) aq_profile_name( $user ) );' ),
		'profile pre_get_document_title filter publishes aq_profile_name()'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
