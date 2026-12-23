<?php
/**
 * Standalone unit tests for AQ\ProfileAd and its Auth::me / Auth::profile_update wiring (#336).
 *
 *   php wp-content/plugins/aquest/tools/test-profile-ad.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	if ( ! class_exists( '\\AQ\\Rest', false ) ) {
		final class Rest {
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
	if ( ! class_exists( '\\AQ\\Learn', false ) ) {
		final class Learn {
			public static function completed_count( $uid ) { return 0; }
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
			public static function full_name( $uid ) { return ''; }
			public static function birthday( $uid ) { return ''; }
			public static function palm_url( $uid ) { return ''; }
			public static function banner_url( $uid ) { return ''; }
		}
	}
	if ( ! class_exists( '\\AQ\\I18n', false ) ) {
		final class I18n {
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

	$GLOBALS['T_OPTIONS'] = [];
	$GLOBALS['T_USERS']   = [];
	$GLOBALS['T_META']    = [];
	$GLOBALS['T_CAPS']    = [];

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
	function sanitize_title( $s ) {
		return strtolower( trim( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ), '-' ) );
	}
	function sanitize_text_field( $s ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) );
	}
	function sanitize_textarea_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
	function esc_url_raw( $url, $protocols = null ) {
		$url = trim( (string) $url );
		if ( '' === $url ) { return ''; }
		$allowed = is_array( $protocols ) ? $protocols : [ 'http', 'https' ];
		$scheme  = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( '' === $scheme || ! in_array( $scheme, $allowed, true ) ) { return ''; }
		return $url;
	}
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function get_userdata( $uid ) { return $GLOBALS['T_USERS'][ (int) $uid ] ?? false; }
	function wp_get_current_user() { return $GLOBALS['T_USERS'][ \AQ\Rest::$uid ] ?? (object) [ 'ID' => 0, 'display_name' => '', 'user_nicename' => '', 'user_registered' => '' ]; }
	function get_user_by( $field, $value ) {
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
		$has = array_key_exists( (string) $key, $GLOBALS['T_META'][ $uid ] ?? [] );
		if ( $single ) {
			return $has ? $GLOBALS['T_META'][ $uid ][ $key ] : '';
		}
		return $has ? [ $GLOBALS['T_META'][ $uid ][ $key ] ] : [];
	}
	function update_user_meta( $uid, $key, $val ) {
		$GLOBALS['T_META'][ (int) $uid ][ (string) $key ] = $val;
		return true;
	}
	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['T_META'][ (int) $uid ][ (string) $key ] );
		return true;
	}
	function user_can( $uid, $cap ) {
		return ! empty( $GLOBALS['T_CAPS'][ (int) $uid ][ (string) $cap ] );
	}

	require_once dirname( __DIR__ ) . '/src/Founder.php';
	require_once dirname( __DIR__ ) . '/src/ProfileAd.php';
	require_once dirname( __DIR__ ) . '/src/Auth.php';

	$passes = 0;
	$fails  = 0;
	$ok = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) { $passes++; echo "PASS  $label\n"; }
		else         { $fails++;  echo "FAIL  $label\n"; }
	};

	$reset = function () {
		$GLOBALS['T_OPTIONS'] = [];
		$GLOBALS['T_USERS']   = [
			1 => (object) [ 'ID' => 1, 'user_login' => 'artaceo', 'user_nicename' => 'artaceo', 'display_name' => 'Arash', 'user_registered' => '2026-01-01 00:00:00' ],
			2 => (object) [ 'ID' => 2, 'user_login' => 'alice',   'user_nicename' => 'alice',   'display_name' => 'Alice', 'user_registered' => '2026-02-01 00:00:00' ],
			3 => (object) [ 'ID' => 3, 'user_login' => 'bob',     'user_nicename' => 'bob',     'display_name' => 'Bob',   'user_registered' => '2026-03-01 00:00:00' ],
		];
		$GLOBALS['T_META']    = [];
		$GLOBALS['T_CAPS']    = [ 1 => [ 'manage_options' => true ] ];
		\AQ\Rest::$uid        = 0;
		\AQ\Notify::$pushes   = [];
	};

	// ── 1. Label sanitisation and 40-char cap ─────────────────────────────────
	$reset();
	$ok( \AQ\ProfileAd::clean_label( '  <b>Dating Coach</b>  ' ) === 'Dating Coach', 'clean_label strips HTML tags and trims whitespace' );
	$long = str_repeat( 'é', 55 );
	$ok( mb_strlen( \AQ\ProfileAd::clean_label( $long ), 'UTF-8' ) === 40, 'clean_label caps UTF-8 labels at 40 characters' );
	$ok( \AQ\ProfileAd::clean_label( '   ' ) === '', 'clean_label collapses blank strings to empty' );

	// ── 2. URL validation (http/https only) ───────────────────────────────────
	$ok( \AQ\ProfileAd::clean_url( '' ) === '', 'clean_url treats empty string as clear' );
	$ok( \AQ\ProfileAd::clean_url( 'https://example.com/offer?a=1#top' ) === 'https://example.com/offer?a=1#top', 'clean_url accepts https:// URL with query and fragment' );
	$ok( \AQ\ProfileAd::clean_url( 'http://example.com/path' ) === 'http://example.com/path', 'clean_url accepts http:// URL' );
	foreach ( [
		'javascript:alert(1)',
		'JAVASCRIPT:alert(1)',
		'data:text/html,<script>alert(1)</script>',
		'vbscript:msgbox(1)',
		'ftp://example.com/file',
		'mailto:test@example.com',
		'//evil.example.com/phish',
		'example.com/no-scheme',
		'https://',
		"https://example.com/bad\nline",
		'https://example.com/' . str_repeat( 'a', 500 ),
	] as $bad_url ) {
		$ok( false === \AQ\ProfileAd::clean_url( $bad_url ), 'clean_url rejects invalid URL: ' . substr( str_replace( "\n", '\\n', $bad_url ), 0, 40 ) );
	}

	// ── 2b. Non-scalar JSON inputs (arrays, objects, booleans, null) ──────────
	$warnings = [];
	set_error_handler( function ( $errno, $errstr ) use ( &$warnings ) {
		$warnings[] = $errstr;
		return true;
	} );
	$non_scalars = [
		'array'  => [ 'Dating Coach' ],
		'object' => (object) [ 'url' => 'https://example.com' ],
		'null'   => null,
		'true'   => true,
		'false'  => false,
	];
	foreach ( $non_scalars as $kind => $val ) {
		$ok( '' === \AQ\ProfileAd::clean_label( $val ), "clean_label returns '' for non-scalar/bool {$kind}" );
		$ok( false === \AQ\ProfileAd::clean_url( $val ), "clean_url returns false for non-scalar/bool {$kind}" );
	}
	$reset();
	\AQ\Rest::$uid = 2;
	$arr_url = \AQ\Auth::profile_update( [ 'name' => 'Alice', 'bio' => 'Hi', 'ad_label' => 'Offer', 'ad_url' => [ 'https://example.com' ] ] );
	$ok( is_wp_error( $arr_url ) && $arr_url->get_error_code() === 'bad_ad_url', 'profile_update rejects array ad_url with bad_ad_url' );
	$arr_lbl = \AQ\Auth::profile_update( [ 'name' => 'Alice', 'bio' => 'Hi', 'ad_label' => [ 'Offer' ], 'ad_url' => 'https://example.com' ] );
	$ok( is_wp_error( $arr_lbl ) && $arr_lbl->get_error_code() === 'incomplete_ad', 'profile_update rejects array ad_label (never coerces to "Array")' );
	update_user_meta( 2, \AQ\ProfileAd::LABEL_META, [ 'Corrupt' ] );
	update_user_meta( 2, \AQ\ProfileAd::URL_META, (object) [ 'bad' => 1 ] );
	$ok( \AQ\ProfileAd::get( 2 ) === [ 'label' => '', 'url' => '' ], 'get() safely drops non-scalar DB meta' );
	restore_error_handler();
	$ok( count( $warnings ) === 0, 'non-scalar inputs emit zero PHP warnings/notices' );

	// ── 3. @artaceo founder default, option override, and explicit clearing ───
	$reset();
	$founder_ad = \AQ\ProfileAd::get( 1 );
	$ok(
		$founder_ad['label'] === 'Dating Coach'
			&& $founder_ad['url'] === 'https://www.superprof.ca/social-network-founder-and-ceo-teaches-you-influence-maximization-and-online-dating.html',
		'@artaceo defaults to Dating Coach linking to Superprof without DB edits'
	);
	$alice_ad = \AQ\ProfileAd::get( 2 );
	$ok( $alice_ad === [ 'label' => '', 'url' => '' ], 'non-founder defaults to no ad button' );

	// Founder can change it to a custom button
	\AQ\ProfileAd::save( 1, [ 'label' => 'Mentoring', 'url' => 'https://example.com/mentor' ] );
	$ok( \AQ\ProfileAd::get( 1 ) === [ 'label' => 'Mentoring', 'url' => 'https://example.com/mentor' ], 'founder can override default ad button' );

	// Founder can explicitly clear it and it stays cleared (does not snap back to default)
	\AQ\ProfileAd::save( 1, [ 'label' => '', 'url' => '' ] );
	$ok( \AQ\ProfileAd::get( 1 ) === [ 'label' => '', 'url' => '' ], 'founder explicit clear hides button instead of reverting to default' );

	// Custom aq_founder_slug option moves the default to that account
	$reset();
	$GLOBALS['T_OPTIONS'][ \AQ\Founder::SLUG_OPTION ] = 'alice';
	$ok( \AQ\ProfileAd::get( 2 )['label'] === 'Dating Coach', 'founder default follows Founder::slug() option override' );
	$ok( \AQ\ProfileAd::get( 1 ) === [ 'label' => '', 'url' => '' ], 'previous slug no longer gets founder default when option changes' );

	// ── 4. Re-validation on read (malformed DB meta) ──────────────────────────
	$reset();
	update_user_meta( 2, \AQ\ProfileAd::LABEL_META, 'Click me' );
	update_user_meta( 2, \AQ\ProfileAd::URL_META, 'javascript:alert(1)' );
	$ok( \AQ\ProfileAd::get( 2 ) === [ 'label' => '', 'url' => '' ], 'get() drops dangerous URL stored directly in user meta' );

	// ── 5. Authorization helper (self or admin only) ──────────────────────────
	$reset();
	$ok( \AQ\ProfileAd::can_edit( 2, 2 ) === true, 'member can edit their own ad button' );
	$ok( \AQ\ProfileAd::can_edit( 1, 2 ) === true, 'admin can edit another member ad button' );
	$ok( \AQ\ProfileAd::can_edit( 2, 3 ) === false, 'non-admin cannot edit another member ad button' );
	$ok( \AQ\ProfileAd::can_edit( 0, 2 ) === false, 'unauthenticated user cannot edit ad button' );

	// ── 6. Auth::profile_update() & Auth::me() integration ────────────────────
	$reset();
	$unauth = \AQ\Auth::profile_update( [ 'name' => 'Alice', 'bio' => 'Hi', 'ad_label' => 'Book', 'ad_url' => 'https://example.com' ] );
	$ok( is_wp_error( $unauth ) && $unauth->get_error_code() === 'auth', 'profile_update rejects unauthenticated caller' );

	// Signed-in Alice saves ad button
	\AQ\Rest::$uid = 2;
	$res = \AQ\Auth::profile_update( [ 'name' => 'Alice', 'bio' => 'Researcher', 'ad_label' => 'My Book', 'ad_url' => 'https://example.com/book' ] );
	$ok( ! is_wp_error( $res ) && $res['ad_label'] === 'My Book' && $res['ad_url'] === 'https://example.com/book', 'profile_update saves and returns valid ad_label and ad_url' );

	// Omitting ad_label and ad_url preserves existing ad button
	$res2 = \AQ\Auth::profile_update( [ 'name' => 'Alice A.', 'bio' => 'Updated bio' ] );
	$ok( ! is_wp_error( $res2 ) && $res2['ad_label'] === 'My Book' && $res2['ad_url'] === 'https://example.com/book', 'omitting ad fields in profile_update preserves saved ad button' );

	// Rejecting javascript: URL aborts before writing name or bio
	$bad = \AQ\Auth::profile_update( [ 'name' => 'ShouldNotSave', 'bio' => 'Nope', 'ad_label' => 'Evil', 'ad_url' => 'javascript:alert(1)' ] );
	$ok( is_wp_error( $bad ) && $bad->get_error_code() === 'bad_ad_url', 'profile_update rejects javascript: ad_url with bad_ad_url' );
	$ok( $GLOBALS['T_USERS'][2]->display_name === 'Alice A.' && \AQ\ProfileAd::get( 2 )['url'] === 'https://example.com/book', 'failed ad_url validation does not partially mutate display_name or ad meta' );

	// Rejecting half-filled ad button (label without url)
	$half = \AQ\Auth::profile_update( [ 'name' => 'Alice A.', 'bio' => 'Updated bio', 'ad_label' => 'Only label', 'ad_url' => '' ] );
	$ok( is_wp_error( $half ) && $half->get_error_code() === 'incomplete_ad', 'profile_update rejects label without url with incomplete_ad' );

	// Clearing both removes the ad button
	$clr = \AQ\Auth::profile_update( [ 'name' => 'Alice A.', 'bio' => 'Updated bio', 'ad_label' => '', 'ad_url' => '' ] );
	$ok( ! is_wp_error( $clr ) && $clr['ad_label'] === '' && $clr['ad_url'] === '', 'profile_update clears ad button when both fields are empty' );

	// Auth::me() returns founder default for @artaceo
	\AQ\Rest::$uid = 1;
	$me = \AQ\Auth::me( [] );
	$ok(
		( $me['user']['ad_label'] ?? '' ) === 'Dating Coach'
			&& ( $me['user']['ad_url'] ?? '' ) === \AQ\ProfileAd::FOUNDER_URL,
		'Auth::me() exposes founder default ad_label and ad_url for @artaceo'
	);

	// ── 7. Social::profile() wiring check ─────────────────────────────────────
	$social_src = file_get_contents( dirname( __DIR__ ) . '/src/Social.php' );
	$ok(
		is_string( $social_src )
			&& false !== strpos( $social_src, 'ProfileAd::get( $id )' )
			&& false !== strpos( $social_src, "'ad_label'" )
			&& false !== strpos( $social_src, "'ad_url'" ),
		'Social::profile() wires ProfileAd::get($id) into public profile REST payload'
	);

	echo "\n{$passes} passed, {$fails} failed\n";
	exit( $fails === 0 ? 0 : 1 );
}
