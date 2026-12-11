<?php
/**
 * Sign-up handle + birthday display. No WordPress.
 *
 *   php wp-content/plugins/aquest/tools/test-identity-handle.php
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['META'] = [];
	$GLOBALS['USERS'] = [];

	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['META'][ (int) $uid ][ $key ] ?? '';
	}
	function update_user_meta( $uid, $key, $val ) {
		$GLOBALS['META'][ (int) $uid ][ $key ] = $val;
		return true;
	}
	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['META'][ (int) $uid ][ $key ] );
		return true;
	}
	function get_userdata( $uid ) {
		return $GLOBALS['USERS'][ (int) $uid ] ?? null;
	}
	function get_user_by( $field, $value ) {
		foreach ( $GLOBALS['USERS'] as $u ) {
			if ( $field === 'slug' && $u->user_nicename === $value ) { return $u; }
			if ( $field === 'login' && $u->user_login === $value ) { return $u; }
		}
		return false;
	}
	function username_exists( $login ) {
		$u = get_user_by( 'login', $login );
		return $u ? (int) $u->ID : false;
	}
	function wp_update_user( $fields ) {
		$u = get_userdata( $fields['ID'] );
		if ( ! $u ) { return new WP_Error( 'missing', 'no user' ); }
		if ( isset( $fields['display_name'] ) ) { $u->display_name = $fields['display_name']; }
		if ( isset( $fields['user_nicename'] ) ) { $u->user_nicename = $fields['user_nicename']; }
		return (int) $u->ID;
	}
	function wp_rand( $a, $b ) { return (int) $a; }
	function remove_accents( $s ) { return $s; }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function is_wp_error( $x ) { return $x instanceof WP_Error; }
	class WP_Error {
		public function __construct( public $code, public $message ) {}
		public function get_error_message() { return $this->message; }
	}
}

namespace AQ {
	final class Rest {
		public static $uid = 1;
		public static $params = [];
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = '' ) { return self::$params[ $k ] ?? $d; }
		public static function err( $code, $msg, $status = 400, $extra = [] ) {
			return array_merge( (array) $extra, [ 'error' => $code, 'message' => $msg ] );
		}
	}
	final class Data {
		public static function now() { return 1700000000; }
	}

	require dirname( __DIR__ ) . '/src/Verify.php';

	$fail = 0;
	$ok = function ( $cond, $label ) use ( &$fail ) {
		echo ( $cond ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
		if ( ! $cond ) { $fail++; }
	};

	$ok( Verify::clean_handle_base( 'arash.asn94+emre@gmail.com' ) === 'arash-asn', 'plus-alias drops the tag and the digits (not arash-asn94emre)' );
	$ok( Verify::clean_handle_base( 'Emre Karahan' ) === 'emre-karahan', 'a display name becomes a hyphenated handle' );
	$ok( Verify::clean_handle_base( 'Şelin Demirsoy' ) === 'selin-demirsoy', 'Turkish ş transliterates' );
	$ok( Verify::clean_handle_base( 'İzmir' ) === 'izmir', 'Turkish İ transliterates before lowercasing' );
	$ok( Verify::clean_handle_base( 'first.last' ) === 'first-last', 'a dot becomes a hyphen — handles cannot contain dots' );
	$ok( Verify::clean_handle_base( 'ab' ) === 'ab', 'two letters stay two letters for the caller to reject' );

	$GLOBALS['USERS'][7] = (object) [ 'ID' => 7, 'user_nicename' => 'emre-karahan', 'user_login' => 'emre-karahan', 'display_name' => 'Taken' ];
	$ok( Verify::unique_handle( 'Emre Karahan', 0 ) === 'emre-karahan-2', 'a taken handle gains a numeric suffix' );
	$ok( Verify::unique_handle( 'Emre Karahan', 7 ) === 'emre-karahan', 'the owner keeps their own handle' );
	$ok( Verify::unique_handle( 'ab' ) === 'quester', 'a one- or two-letter seed falls back to quester' );

	$GLOBALS['META'][3] = [ '_aq_birthday' => '2004-03-14' ];
	$ok( Verify::birthday( 3 ) === '2004-03-14', 'a legacy _aq_birthday still displays when aq_birthday is empty' );
	$GLOBALS['META'][3]['aq_birthday'] = '2003-10-08';
	$ok( Verify::birthday( 3 ) === '2003-10-08', 'aq_birthday wins when both keys are set' );

	$GLOBALS['USERS'][3] = (object) [ 'ID' => 3, 'user_nicename' => 'old-handle', 'user_login' => 'old-login', 'display_name' => 'Old' ];
	Rest::$uid = 3;
	Rest::$params = [ 'birthday' => '2004-03-14', 'display_name' => 'Selin Demirsoy', 'handle' => 'selin.demirsoy' ];
	$saved = Verify::set_identity( null );
	$ok( ( $saved['ok'] ?? false ) === true, 'set_identity accepts the sign-up payload' );
	$ok( ( $saved['birthday'] ?? '' ) === '2004-03-14', 'the saved birthday is returned' );
	$ok( get_user_meta( 3, 'aq_birthday', true ) === '2004-03-14', 'aq_birthday is written' );
	$ok( get_user_meta( 3, '_aq_birthday', true ) === '2004-03-14', '_aq_birthday stays in sync' );
	$ok( $GLOBALS['USERS'][3]->user_nicename === 'selin-demirsoy', 'the handle is stored without the dot' );
	$ok( $GLOBALS['USERS'][3]->display_name === 'Selin Demirsoy', 'the display name is stored' );
	$ok( ( $saved['slug'] ?? '' ) === 'selin-demirsoy', 'the response reports the stored handle' );

	Rest::$params = [ 'handle' => 'emre-karahan', 'birthday' => '2004-03-14', 'display_name' => 'Selin Demirsoy' ];
	$taken = Verify::set_identity( null );
	$ok( ( $taken['error'] ?? '' ) === 'handle_taken', 'a handle owned by someone else is refused' );

	Rest::$params = [ 'handle' => 'em', 'birthday' => '2004-03-14' ];
	$check = Verify::check_handle( null );
	$ok( $check['available'] === false && $check['handle'] === 'em', 'two letters are not available' );

	if ( $fail ) { echo "$fail failed\n"; exit( 1 ); }
	echo "identity handle tests passed\n";
}
