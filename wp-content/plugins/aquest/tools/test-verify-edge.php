<?php
/**
 * Standalone unit tests for AQ\Verify edge-assisted ID verification (#371):
 *   - sanitize_edge_face_check() whitelist, bounds, and stripping of embeddings/images/verdicts
 *   - format_edge_audit_summary() formatting
 *   - verify_identity() server-side authority: forged client edge scores NEVER grant aq_verified
 *   - advisory telemetry logged in aq_verify_edge_note + Watchdog::note while keeping aq_verify_note user-facing
 *   - graceful handling of malformed or absent edge_face_check payloads
 *
 *   php wp-content/plugins/aquest/tools/test-verify-edge.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class Rest {
		public static $uid = 0;
		public static function uid() { return self::$uid; }
		public static function throttle( $key, $max, $win ) { return false; }
		public static function p( $req, $key, $default = '' ) {
			return is_array( $req ) && array_key_exists( $key, $req ) ? $req[ $key ] : $default;
		}
		public static function err( $code, $msg, $status = 400 ) {
			return [ 'ok' => false, 'error' => $code, 'message' => $msg, 'status' => $status ];
		}
	}

	final class Relay {
		const BUSY = 'BUSY';
		public static $avail = true;
		public static function available() { return self::$avail; }
		public static function ask( $msgs, $sys = '', $model = '', $max = 1024, $effort = '' ) {
			return self::BUSY;
		}
	}

	final class Notify {
		public static $pushed = [];
		public static function push( $uid, $kind, $title, $body, $url = '' ) {
			self::$pushed[] = [ 'uid' => $uid, 'kind' => $kind, 'title' => $title, 'body' => $body, 'url' => $url ];
		}
	}

	final class Watchdog {
		public static $notes = [];
		public static function note( $msg ) {
			self::$notes[] = (string) $msg;
		}
	}

	final class Arta {
		public static function is_arta( $uid ) { return false; }
		public static function avatar_url() { return ''; }
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_META']    = [];
	$GLOBALS['T_USERS']   = [];
	$GLOBALS['T_UPLOADS'] = [];
	$GLOBALS['T_VERDICT'] = null;

	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
	}

	function update_user_meta( $uid, $key, $val ) {
		$GLOBALS['T_META'][ (int) $uid ][ $key ] = $val;
		return true;
	}

	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['T_META'][ (int) $uid ][ $key ] );
		return true;
	}

	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
	}

	function sanitize_text_field( $str ) {
		$str = (string) $str;
		$str = preg_replace( '/[\r\n\t]+/', ' ', $str );
		return trim( strip_tags( (string) $str ) );
	}

	function esc_url_raw( $url ) {
		return trim( (string) $url );
	}

	function wp_upload_bits( $name, $deprecated, $bits ) {
		$GLOBALS['T_UPLOADS'][] = [ 'name' => $name, 'len' => strlen( (string) $bits ) ];
		return [
			'file'  => '/tmp/' . $name,
			'url'   => 'https://example.test/uploads/' . $name,
			'error' => false,
		];
	}

	function apply_filters( $tag, $value ) {
		if ( $tag === 'aq_verify_verdict' ) {
			return $GLOBALS['T_VERDICT'];
		}
		return $value;
	}

	function get_stylesheet_directory_uri() {
		return 'https://example.test/wp-content/themes/artaquest-theme';
	}

	function get_avatar_url( $uid, $args = [] ) {
		return 'https://gravatar.example/avatar/' . (int) $uid;
	}

	require_once dirname( __DIR__ ) . '/src/Seasons.php';
	require_once dirname( __DIR__ ) . '/src/Verify.php';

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

	// Valid >= 64-byte dummy JPEG data URL for parse_image().
	$dummy_img = 'data:image/jpeg;base64,' . base64_encode( str_repeat( "\xFF\xD8\xFF\xE0", 32 ) );

	$make_user = function ( $uid, $name, $nicename, $bday = '1994-05-12' ) {
		$u                = new \stdClass();
		$u->ID            = (int) $uid;
		$u->display_name  = $name;
		$u->user_nicename = $nicename;
		$GLOBALS['T_USERS'][ $uid ] = $u;
		$GLOBALS['T_META'][ $uid ]  = [
			'aq_full_name' => $name,
			'aq_birthday'  => $bday,
		];
	};

	// ── 1. sanitize_edge_face_check() whitelist & bounds ──────────────────────
	$clean = \AQ\Verify::sanitize_edge_face_check( [
		'id_vs_selfie'      => 0.71234,
		'selfie_vs_profile' => 0.68456,
		'model'             => 'yunet-2023mar+sface-2021dec',
		'liveness_passed'   => true,
		'embedding'         => [ 0.1, 0.2, 0.3 ],
		'selfie'            => 'data:image/jpeg;base64,SECRET',
		'verified'          => true,
		'approved'          => true,
	] );
	$ok( is_array( $clean ), 'sanitize_edge_face_check() accepts valid payload' );
	$ok( $clean['id_vs_selfie'] === 0.7123, 'sanitize_edge_face_check() rounds id_vs_selfie to 4 decimals' );
	$ok( $clean['selfie_vs_profile'] === 0.6846, 'sanitize_edge_face_check() rounds selfie_vs_profile to 4 decimals' );
	$ok( $clean['model'] === 'yunet-2023mar+sface-2021dec', 'sanitize_edge_face_check() preserves clean model id' );
	$ok( $clean['liveness_passed'] === true, 'sanitize_edge_face_check() preserves boolean liveness_passed' );
	$ok( count( $clean ) === 4, 'sanitize_edge_face_check() strips all extra/forged/embedding keys' );
	$ok( ! array_key_exists( 'embedding', $clean ) && ! array_key_exists( 'verified', $clean ) && ! array_key_exists( 'selfie', $clean ),
		'sanitize_edge_face_check() never retains embedding, image, or verdict keys' );

	$oob = \AQ\Verify::sanitize_edge_face_check( [
		'id_vs_selfie'      => 2.5,
		'selfie_vs_profile' => -1.5,
		'model'             => "bad model\n<script>alert(1)</script>" . str_repeat( 'a', 80 ),
		'liveness_passed'   => 'yes',
	] );
	$ok( is_array( $oob ) && $oob['id_vs_selfie'] === null && $oob['selfie_vs_profile'] === null,
		'sanitize_edge_face_check() drops out-of-range similarity scores' );
	$ok( $oob['liveness_passed'] === false, 'sanitize_edge_face_check() rejects non-boolean liveness_passed' );
	$ok( strlen( $oob['model'] ) <= 64 && strpos( $oob['model'], '<' ) === false && strpos( $oob['model'], "\n" ) === false,
		'sanitize_edge_face_check() strips unsafe characters and caps model length to 64' );

	$ok( \AQ\Verify::sanitize_edge_face_check( null ) === null, 'sanitize_edge_face_check() returns null for null' );
	$ok( \AQ\Verify::sanitize_edge_face_check( 'not-an-array' ) === null, 'sanitize_edge_face_check() returns null for string' );
	$ok( \AQ\Verify::sanitize_edge_face_check( [] ) === null, 'sanitize_edge_face_check() returns null for empty array' );
	$ok( \AQ\Verify::sanitize_edge_face_check( [ 'embedding' => [ 0.5 ], 'verified' => true ] ) === null,
		'sanitize_edge_face_check() returns null when only disallowed keys are present' );

	// ── 2. format_edge_audit_summary() ────────────────────────────────────────
	$summary = \AQ\Verify::format_edge_audit_summary( $clean );
	$ok( strpos( $summary, 'id_vs_selfie=0.7123' ) !== false
		&& strpos( $summary, 'selfie_vs_profile=0.6846' ) !== false
		&& strpos( $summary, 'liveness=1' ) !== false
		&& strpos( $summary, 'model=yunet-2023mar+sface-2021dec' ) !== false,
		'format_edge_audit_summary() renders all sanitized advisory fields' );
	$ok( \AQ\Verify::format_edge_audit_summary( null ) === '', 'format_edge_audit_summary() returns empty string for null' );

	// ── 3. Server authority: forged client approval MUST NOT grant aq_verified ─
	$make_user( 101, 'Ada Lovelace', 'ada' );
	\AQ\Rest::$uid       = 101;
	\AQ\Watchdog::$notes = [];
	$GLOBALS['T_UPLOADS'] = [];
	$GLOBALS['T_VERDICT'] = [
		'genuine_id'        => true,
		'name_match'        => true,
		'dob_match'         => true,
		'selfie_matches_id' => false, // server rejects
		'profile_matches'   => true,
		'name_on_id'        => 'Ada Lovelace',
		'dob_on_id'         => '1994-05-12',
		'confidence'        => 0.92,
		'reason'            => 'The selfie does not match the ID portrait.',
	];

	$res_fail = \AQ\Verify::verify_identity( [
		'profile_pic'     => $dummy_img,
		'id_front'        => $dummy_img,
		'id_back'         => $dummy_img,
		'selfie'          => $dummy_img,
		'edge_face_check' => [
			'id_vs_selfie'      => 0.99,
			'selfie_vs_profile' => 0.99,
			'model'             => 'yunet-2023mar+sface-2021dec',
			'liveness_passed'   => true,
			'verified'          => true,
			'approved'          => true,
			'embedding'         => [ 0.123456, 0.654321 ],
		],
	] );

	$ok( $res_fail['ok'] === true && $res_fail['verified'] === false,
		'verify_identity() rejects when server vision fails even with forged client edge approval' );
	$ok( \AQ\Verify::is_verified( 101 ) === false,
		'aq_verified is NOT granted when server vision rejects' );
	$ok( $res_fail['reason'] === 'The selfie does not match the ID portrait.',
		'response reason stays clean and human-readable on failure' );
	$note_101 = (string) get_user_meta( 101, 'aq_verify_note', true );
	$edge_101 = (string) get_user_meta( 101, 'aq_verify_edge_note', true );
	$ok( $note_101 === 'The selfie does not match the ID portrait.',
		'aq_verify_note stays clean user-facing reason without raw edge(...) telemetry' );
	$ok( strpos( $edge_101, 'id_vs_selfie=0.99' ) !== false && strpos( $edge_101, 'liveness=1' ) !== false,
		'aq_verify_edge_note captures sanitized advisory telemetry on failure' );
	$ok( strpos( $edge_101, '0.123456' ) === false && strpos( $edge_101, 'embedding' ) === false,
		'aq_verify_edge_note never persists embeddings or raw images' );
	$ok( count( \AQ\Watchdog::$notes ) === 1 && strpos( \AQ\Watchdog::$notes[0], 'ID verify failed for @ada' ) !== false,
		'Watchdog::note records advisory telemetry on verification failure' );
	$ok( count( $GLOBALS['T_UPLOADS'] ) === 0,
		'no ID, selfie, or avatar file is uploaded on failed verification' );

	// ── 4. Server approval with advisory telemetry ──────────────────────────────
	$make_user( 102, 'Grace Hopper', 'grace' );
	\AQ\Rest::$uid       = 102;
	\AQ\Watchdog::$notes = [];
	\AQ\Notify::$pushed  = [];
	$GLOBALS['T_UPLOADS'] = [];
	$GLOBALS['T_VERDICT'] = [
		'genuine_id'        => true,
		'name_match'        => true,
		'dob_match'         => true,
		'selfie_matches_id' => true,
		'profile_matches'   => true,
		'name_on_id'        => 'Grace Hopper',
		'dob_on_id'         => '1994-05-12',
		'confidence'        => 0.96,
		'reason'            => 'All checks passed.',
	];

	$res_ok = \AQ\Verify::verify_identity( [
		'profile_pic'     => $dummy_img,
		'id_front'        => $dummy_img,
		'id_back'         => $dummy_img,
		'selfie'          => $dummy_img,
		'edge_face_check' => [
			'id_vs_selfie'      => 0.7812,
			'selfie_vs_profile' => 0.8123,
			'model'             => 'yunet-2023mar+sface-2021dec',
			'liveness_passed'   => true,
			'embedding'         => [ 0.999999 ],
			'id_front'          => 'SECRET_ID_BYTES',
		],
	] );

	$ok( $res_ok['ok'] === true && $res_ok['verified'] === true,
		'verify_identity() grants verification when server vision approves' );
	$ok( \AQ\Verify::is_verified( 102 ) === true,
		'aq_verified meta is set on server approval' );
	$note_102 = (string) get_user_meta( 102, 'aq_verify_note', true );
	$edge_102 = (string) get_user_meta( 102, 'aq_verify_edge_note', true );
	$ok( $note_102 === '',
		'aq_verify_note stays clean on approval without raw edge(...) strings' );
	$ok( strpos( $edge_102, 'id_vs_selfie=0.7812' ) !== false && strpos( $edge_102, 'selfie_vs_profile=0.8123' ) !== false,
		'aq_verify_edge_note logs sanitized advisory telemetry on approval' );
	$meta_dump_102 = json_encode( $GLOBALS['T_META'][102] );
	$ok( strpos( (string) $meta_dump_102, '0.999999' ) === false && strpos( (string) $meta_dump_102, 'SECRET_ID_BYTES' ) === false,
		'no embedding or ID bytes are persisted in user meta' );
	$ok( count( $GLOBALS['T_UPLOADS'] ) === 1 && strpos( $GLOBALS['T_UPLOADS'][0]['name'], 'aq-avatar-102-' ) === 0,
		'only the public profile avatar is saved; ID and selfie images are never stored' );
	$ok( count( \AQ\Watchdog::$notes ) === 1 && strpos( \AQ\Watchdog::$notes[0], 'ID verify passed for @grace' ) !== false,
		'Watchdog::note records advisory telemetry on verification approval' );

	// ── 5. Malformed or absent edge_face_check degrades cleanly ───────────────
	$make_user( 103, 'Alan Turing', 'alan' );
	\AQ\Rest::$uid       = 103;
	\AQ\Watchdog::$notes = [];
	$GLOBALS['T_UPLOADS'] = [];
	$res_malformed = \AQ\Verify::verify_identity( [
		'profile_pic'     => $dummy_img,
		'id_front'        => $dummy_img,
		'id_back'         => $dummy_img,
		'selfie'          => $dummy_img,
		'edge_face_check' => 'corrupted-string',
	] );
	$ok( $res_malformed['ok'] === true && $res_malformed['verified'] === true,
		'malformed edge_face_check does not break verification' );
	$ok( get_user_meta( 103, 'aq_verify_note', true ) === '' && get_user_meta( 103, 'aq_verify_edge_note', true ) === '',
		'aq_verify_note and aq_verify_edge_note stay empty on approval when edge_face_check is malformed/ignored' );
	$ok( count( \AQ\Watchdog::$notes ) === 0,
		'Watchdog::note is not called when no valid advisory telemetry is present' );

	echo "\n{$passes} passed, {$fails} failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
