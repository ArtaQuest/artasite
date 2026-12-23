<?php
/**
 * Standalone unit tests for AQ\ProfileNames (two names per profile, founder LTR seed,
 * direction selection, RTL fallback, auth guard, sanitisation/length cap).
 *
 *   php wp-content/plugins/aquest/tools/test-profile-names.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	if ( ! class_exists( '\\AQ\\Founder', false ) ) {
		final class Founder {
			public static $slug = 'artaceo';
			public static function slug() {
				return self::$slug;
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

	$GLOBALS['T_USERS']  = [];
	$GLOBALS['T_META']   = [];
	$GLOBALS['T_ADMINS'] = [];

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

	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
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
	function sanitize_text_field( $s ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $s ) ) );
	}

	require_once dirname( __DIR__ ) . '/src/ProfileNames.php';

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
		$GLOBALS['T_USERS']    = [];
		$GLOBALS['T_META']     = [];
		$GLOBALS['T_ADMINS']   = [];
		\AQ\Founder::$slug     = 'artaceo';
	};

	// ── 1. Legacy fallback chain (aq_full_name -> display_name -> user_nicename) ─
	$reset();
	$GLOBALS['T_USERS'][10] = (object) [
		'ID'            => 10,
		'user_login'    => 'ada',
		'user_nicename' => 'ada-lovelace',
		'display_name'  => 'Ada Display',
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
		'ID'            => 7,
		'user_login'    => 'artaceo',
		'user_nicename' => 'artaceo',
		'display_name'  => 'Arash',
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
	$GLOBALS['T_USERS'][20] = (object) [ 'ID' => 20, 'user_login' => 'alice', 'user_nicename' => 'alice', 'display_name' => 'Alice' ];
	$GLOBALS['T_USERS'][21] = (object) [ 'ID' => 21, 'user_login' => 'bob', 'user_nicename' => 'bob', 'display_name' => 'Bob' ];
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

	// ── 5. Sanitisation and 80-character cap ──────────────────────────────────
	$long = str_repeat( 'ش', 100 );
	$clean_long = \AQ\ProfileNames::clean( "  <b>{$long}</b>\n\t  " );
	$ok( mb_strlen( $clean_long, 'UTF-8' ) === \AQ\ProfileNames::MAX_LEN, 'clean() strips HTML/whitespace and caps multibyte names at 80 chars' );
	$ok( \AQ\ProfileNames::clean( "<script>alert(1)</script>  Jane   Doe  " ) === 'alert(1) Jane Doe' || false === strpos( \AQ\ProfileNames::clean( "<b>Jane</b>   Doe" ), '<' ), 'clean() strips HTML tags' );
	$ok( \AQ\ProfileNames::clean( "<b>Jane</b>\nDoe" ) === 'Jane Doe', 'clean() collapses newlines and strips tags' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
