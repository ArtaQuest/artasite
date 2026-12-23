<?php
/**
 * Standalone unit tests for AQ\ProfileAd (per-member ad button, URL scheme validation,
 * label sanitisation/cap, @artaceo founder default via Founder::slug(), explicit clearing,
 * and self/admin edit authorisation).
 *
 *   php wp-content/plugins/aquest/tools/test-profile-ad.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	if ( ! class_exists( '\\AQ\\Rest', false ) ) {
		final class Rest {
			public static function err( $code, $msg, $status = 400 ) {
				return new \WP_Error( $code, $msg, [ 'status' => $status ] );
			}
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_OPTIONS']   = [];
	$GLOBALS['T_USERS']     = [];
	$GLOBALS['T_USER_META'] = [];
	$GLOBALS['T_ADMINS']    = [];

	if ( ! class_exists( '\\WP_Error', false ) ) {
		class WP_Error {
			public $code;
			public $message;
			public $data;
			public function __construct( $code = '', $message = '', $data = null ) {
				$this->code    = (string) $code;
				$this->message = (string) $message;
				$this->data    = $data;
			}
			public function get_error_code() {
				return $this->code;
			}
			public function get_error_message() {
				return $this->message;
			}
		}
	}

	function is_wp_error( $thing ) {
		return $thing instanceof \WP_Error;
	}
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $name ] : $default;
	}
	function sanitize_title( $s ) {
		return strtolower( trim( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ), '-' ) );
	}
	function sanitize_text_field( $s ) {
		return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
	function esc_url_raw( $url, $protocols = null ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$allowed = is_array( $protocols ) ? $protocols : [ 'http', 'https' ];
		$scheme  = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, $allowed, true ) ) {
			return '';
		}
		return preg_replace( '/[\x00-\x20\x7f]/', '', $url );
	}
	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
	}
	function user_can( $uid, $cap ) {
		return 'manage_options' === $cap && ! empty( $GLOBALS['T_ADMINS'][ (int) $uid ] );
	}
	function metadata_exists( $type, $uid, $key ) {
		return 'user' === $type && isset( $GLOBALS['T_USER_META'][ (int) $uid ] )
			&& array_key_exists( (string) $key, $GLOBALS['T_USER_META'][ (int) $uid ] );
	}
	function get_user_meta( $uid, $key = '', $single = false ) {
		$uid = (int) $uid;
		if ( ! isset( $GLOBALS['T_USER_META'][ $uid ] ) || ! array_key_exists( (string) $key, $GLOBALS['T_USER_META'][ $uid ] ) ) {
			return $single ? '' : [];
		}
		$val = $GLOBALS['T_USER_META'][ $uid ][ (string) $key ];
		return $single ? $val : [ $val ];
	}
	function update_user_meta( $uid, $key, $value ) {
		$GLOBALS['T_USER_META'][ (int) $uid ][ (string) $key ] = $value;
		return true;
	}

	require_once dirname( __DIR__ ) . '/src/Founder.php';
	require_once dirname( __DIR__ ) . '/src/ProfileAd.php';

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
		$GLOBALS['T_OPTIONS']   = [];
		$GLOBALS['T_USERS']     = [];
		$GLOBALS['T_USER_META'] = [];
		$GLOBALS['T_ADMINS']    = [];
	};

	// ── 1. Label sanitisation & 40-char cap ──────────────────────────────────
	$ok( \AQ\ProfileAd::clean_label( '  <b>Dating   Coach</b>  ' ) === 'Dating Coach', 'clean_label() strips HTML and collapses whitespace' );
	$long_ascii = str_repeat( 'a', 60 );
	$ok( strlen( \AQ\ProfileAd::clean_label( $long_ascii ) ) === 40, 'clean_label() caps ASCII labels at 40 chars' );
	$long_utf8 = str_repeat( 'é', 50 );
	$ok( mb_strlen( \AQ\ProfileAd::clean_label( $long_utf8 ), 'UTF-8' ) === 40, 'clean_label() caps UTF-8 labels at 40 characters' );
	$ok( \AQ\ProfileAd::clean_label( '   ' ) === '', 'clean_label() collapses blank input to empty string' );

	// ── 2. URL scheme validation (http/https only) ───────────────────────────
	$ok( \AQ\ProfileAd::clean_url( '' ) === '', 'clean_url() returns empty string for blank input' );
	$ok(
		\AQ\ProfileAd::clean_url( 'https://www.superprof.ca/social-network-founder-and-ceo-teaches-you-influence-maximization-and-online-dating.html' )
			=== \AQ\ProfileAd::FOUNDER_URL,
		'clean_url() accepts valid https:// URL'
	);
	$ok( \AQ\ProfileAd::clean_url( 'http://example.com/offer?x=1' ) === 'http://example.com/offer?x=1', 'clean_url() accepts valid http:// URL' );
	foreach ( [
		'javascript:alert(1)',
		'JAVASCRIPT:alert(1)',
		'javaScript:void(0)',
		'data:text/html,<script>alert(1)</script>',
		'vbscript:msgbox(1)',
		'ftp://example.com/file',
		'mailto:test@example.com',
		'//evil.example/path',
		'https:///no-host',
		'http://',
		"https://example.com/a\nb",
		'https://example.com/has space',
		'https://example.com/' . str_repeat( 'x', 500 ),
	] as $bad_url ) {
		$ok( false === \AQ\ProfileAd::clean_url( $bad_url ), 'clean_url() rejects invalid URL: ' . substr( str_replace( "\n", '\n', $bad_url ), 0, 40 ) );
	}

	// ── 3. @artaceo founder default without manual DB edits ──────────────────
	$reset();
	$GLOBALS['T_USERS'][7] = (object) [
		'ID'            => 7,
		'user_login'    => 'artaceo',
		'user_nicename' => 'artaceo',
		'display_name'  => 'Arash Ashrafnejad',
	];
	$GLOBALS['T_USERS'][42] = (object) [
		'ID'            => 42,
		'user_login'    => 'alice',
		'user_nicename' => 'alice',
		'display_name'  => 'Alice',
	];

	$founder_ad = \AQ\ProfileAd::get( 7 );
	$ok(
		$founder_ad === [
			'label' => 'Dating Coach',
			'url'   => 'https://www.superprof.ca/social-network-founder-and-ceo-teaches-you-influence-maximization-and-online-dating.html',
		],
		'@artaceo returns Dating Coach + Superprof URL by default with no saved meta'
	);

	$ok(
		\AQ\ProfileAd::get( 42 ) === [ 'label' => '', 'url' => '' ],
		'non-founder member without saved meta returns empty ad pair'
	);

	// Honours aq_founder_slug option override via Founder::slug().
	$GLOBALS['T_OPTIONS'][ \AQ\Founder::SLUG_OPTION ] = 'alice';
	$ok( \AQ\ProfileAd::get( 42 )['label'] === 'Dating Coach', 'founder default follows Founder::slug() option override' );
	$ok( \AQ\ProfileAd::get( 7 ) === [ 'label' => '', 'url' => '' ], 'former slug no longer gets founder default when option changes' );
	$GLOBALS['T_OPTIONS'] = [];

	// ── 4. Save, edit, clear, partial & scheme errors ────────────────────────
	$ok( null === \AQ\ProfileAd::prepare_update( 42, null, null ), 'prepare_update() returns null when both params omitted' );

	$err_js = \AQ\ProfileAd::prepare_update( 42, 'Click', 'javascript:alert(1)' );
	$ok( is_wp_error( $err_js ) && 'bad_ad_url' === $err_js->get_error_code(), 'prepare_update() rejects javascript: URL with bad_ad_url' );

	$err_half1 = \AQ\ProfileAd::prepare_update( 42, 'My Course', '' );
	$ok( is_wp_error( $err_half1 ) && 'incomplete_ad' === $err_half1->get_error_code(), 'prepare_update() rejects label without URL' );

	$err_half2 = \AQ\ProfileAd::prepare_update( 42, '', 'https://example.com' );
	$ok( is_wp_error( $err_half2 ) && 'incomplete_ad' === $err_half2->get_error_code(), 'prepare_update() rejects URL without label' );

	$clean = \AQ\ProfileAd::prepare_update( 42, '  Book <b>Coaching</b>  ', 'https://example.com/coach' );
	$ok( is_array( $clean ) && 'Book Coaching' === $clean['label'] && 'https://example.com/coach' === $clean['url'], 'prepare_update() sanitises valid pair' );
	\AQ\ProfileAd::save( 42, $clean );
	$ok( \AQ\ProfileAd::get( 42 ) === [ 'label' => 'Book Coaching', 'url' => 'https://example.com/coach' ], 'saved ad button reads back for member' );

	// Founder can override and later explicitly clear without reverting to default.
	$founder_custom = \AQ\ProfileAd::prepare_update( 7, 'Office Hours', 'https://artaquest.com/book/artaceo' );
	\AQ\ProfileAd::save( 7, $founder_custom );
	$ok( \AQ\ProfileAd::get( 7 ) === [ 'label' => 'Office Hours', 'url' => 'https://artaquest.com/book/artaceo' ], 'founder can override default ad button' );

	$founder_clear = \AQ\ProfileAd::prepare_update( 7, '', '' );
	$ok( is_array( $founder_clear ) && '' === $founder_clear['label'] && '' === $founder_clear['url'], 'prepare_update() accepts empty pair to clear' );
	\AQ\ProfileAd::save( 7, $founder_clear );
	$ok( \AQ\ProfileAd::get( 7 ) === [ 'label' => '', 'url' => '' ], 'cleared founder ad stays hidden and does not revert to default' );

	// ── 5. Read-time defence against corrupted DB meta ───────────────────────
	update_user_meta( 42, \AQ\ProfileAd::LABEL_META, 'Bad' );
	update_user_meta( 42, \AQ\ProfileAd::URL_META, 'javascript:evil()' );
	$ok( \AQ\ProfileAd::get( 42 ) === [ 'label' => '', 'url' => '' ], 'get() drops non-http(s) URL even if stored directly in user meta' );

	// ── 6. Edit authorisation (self or admin only) ───────────────────────────
	$GLOBALS['T_ADMINS'][7] = true;
	$ok( \AQ\ProfileAd::can_edit( 42, 42 ) === true, 'can_edit() allows member to edit their own ad button' );
	$ok( \AQ\ProfileAd::can_edit( 7, 42 ) === true, 'can_edit() allows admin (manage_options) to edit another member' );
	$ok( \AQ\ProfileAd::can_edit( 42, 7 ) === false, 'can_edit() denies non-admin editing another member' );
	$ok( \AQ\ProfileAd::can_edit( 0, 42 ) === false, 'can_edit() denies logged-out actor' );

	// ── 7. Source wiring checks ──────────────────────────────────────────────
	$aquest_src = (string) file_get_contents( dirname( __DIR__ ) . '/aquest.php' );
	$auth_src   = (string) file_get_contents( dirname( __DIR__ ) . '/src/Auth.php' );
	$social_src = (string) file_get_contents( dirname( __DIR__ ) . '/src/Social.php' );
	$ok( false !== strpos( $aquest_src, "'ProfileAd'" ), 'aquest.php eagerly loads ProfileAd' );
	$ok( false !== strpos( $social_src, 'ProfileAd::get' ) && false !== strpos( $social_src, "'ad_label'" ) && false !== strpos( $social_src, "'ad_url'" ), 'Social::profile() exposes ad_label and ad_url via ProfileAd::get()' );
	$ok( false !== strpos( $auth_src, 'ProfileAd::prepare_update' ) && false !== strpos( $auth_src, 'ProfileAd::save' ), 'Auth::profile_update() validates and saves ad button via ProfileAd' );

	echo "\nProfileAd tests: {$passes} passed, {$fails} failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
