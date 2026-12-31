<?php
/**
 * Standalone regression tests for #511:
 *   AQ_Auth_REST::complete_profile() must enforce case-insensitive aq_handle
 *   uniqueness across aq_handle user meta, user_nicename, user_login, and
 *   reserved ArtaCast agent handles, returning HTTP 409 (handle_taken) on
 *   collision without mutating the caller's profile.
 *
 *   php wp-content/plugins/aquest/tools/test-auth-rest-handle.php   (exit 0 pass, 1 fail)
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_UID']   = 0;
	$GLOBALS['T_USERS'] = array();
	$GLOBALS['T_META']  = array();

	class WP_User {
		public $ID;
		public $display_name;
		public $user_nicename;
		public $user_login;
		public function __construct( int $id, string $login, string $nicename = '', string $display_name = '' ) {
			$this->ID            = $id;
			$this->user_login    = $login;
			$this->user_nicename = $nicename !== '' ? $nicename : $login;
			$this->display_name  = $display_name !== '' ? $display_name : $login;
		}
	}

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}
		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}
		public function get_status() {
			return $this->status;
		}
		public function get_data() {
			return $this->data;
		}
	}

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

	class WP_REST_Request {
		private $params = array();
		public function __construct( $method = 'POST', $route = '' ) {}
		public function set_body_params( $params ) {
			$this->params = is_array( $params ) ? $params : array();
		}
		public function get_param( $key ) {
			return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
		}
	}

	function get_current_user_id() {
		return (int) $GLOBALS['T_UID'];
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function esc_url_raw( $url ) {
		return (string) $url;
	}
	function get_avatar_url( $uid, $args = array() ) {
		return 'https://artaquest.com/avatar/' . (int) $uid . '.png';
	}
	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
	}
	function update_user_meta( $uid, $key, $value ) {
		$GLOBALS['T_META'][ (int) $uid ][ $key ] = $value;
		return true;
	}
	function wp_update_user( $fields ) {
		$uid = (int) ( $fields['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['T_USERS'][ $uid ] ) ) {
			return new WP_Error( 'invalid_user_id', 'User not found.' );
		}
		if ( isset( $fields['display_name'] ) ) {
			$GLOBALS['T_USERS'][ $uid ]->display_name = (string) $fields['display_name'];
		}
		return $uid;
	}
	function get_user_by( $field, $value ) {
		$needle = strtolower( (string) $value );
		foreach ( $GLOBALS['T_USERS'] as $u ) {
			if ( $field === 'id' && (int) $u->ID === (int) $value ) {
				return $u;
			}
			if ( $field === 'slug' && strtolower( (string) $u->user_nicename ) === $needle ) {
				return $u;
			}
			if ( $field === 'login' && strtolower( (string) $u->user_login ) === $needle ) {
				return $u;
			}
		}
		return false;
	}
	function get_users( $args = array() ) {
		$exclude = array_map( 'intval', (array) ( $args['exclude'] ?? array() ) );
		$limit   = isset( $args['number'] ) ? (int) $args['number'] : 0;
		$fields  = $args['fields'] ?? 'all';
		$out     = array();

		$uids = array_keys( $GLOBALS['T_USERS'] );
		sort( $uids, SORT_NUMERIC );

		foreach ( $uids as $uid ) {
			if ( in_array( (int) $uid, $exclude, true ) ) {
				continue;
			}
			$matched = true;
			if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
				foreach ( $args['meta_query'] as $clause ) {
					$key     = (string) ( $clause['key'] ?? '' );
					$compare = strtoupper( (string) ( $clause['compare'] ?? '=' ) );
					$actual  = strtolower( (string) ( $GLOBALS['T_META'][ $uid ][ $key ] ?? '' ) );
					if ( $compare === 'IN' ) {
						$vals = array_map( static function ( $v ) { return strtolower( (string) $v ); }, (array) ( $clause['value'] ?? array() ) );
						if ( $actual === '' || ! in_array( $actual, $vals, true ) ) {
							$matched = false;
							break;
						}
					} else {
						if ( $actual !== strtolower( (string) ( $clause['value'] ?? '' ) ) ) {
							$matched = false;
							break;
						}
					}
				}
			} elseif ( isset( $args['meta_key'] ) ) {
				$actual = strtolower( (string) ( $GLOBALS['T_META'][ $uid ][ $args['meta_key'] ] ?? '' ) );
				if ( $actual !== strtolower( (string) ( $args['meta_value'] ?? '' ) ) ) {
					$matched = false;
				}
			}
			if ( $matched ) {
				$out[] = ( $fields === 'ID' ) ? (int) $uid : $GLOBALS['T_USERS'][ $uid ];
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	require_once dirname( __DIR__ ) . '/artacast/class-aq-auth-rest.php';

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

	$make_req = function ( string $display_name, string $handle, string $dob = '1998-05-10' ): WP_REST_Request {
		$req = new WP_REST_Request( 'POST', '/aquest/v1/auth/complete-profile' );
		$req->set_body_params( array(
			'displayName' => $display_name,
			'handle'      => $handle,
			'dob'         => $dob,
		) );
		return $req;
	};

	// Seed users: User A (ID 2) and User B (ID 10)
	$GLOBALS['T_USERS'][2]  = new WP_User( 2, 'user_a', 'user_a', 'User A' );
	$GLOBALS['T_USERS'][10] = new WP_User( 10, 'user_b', 'user_b', 'User B' );
	$GLOBALS['T_META'][2]   = array( 'aq_handle' => '@original_a', 'aq_dob' => '1995-01-01' );

	// 1. User B claims @alice -> 200 OK
	$GLOBALS['T_UID'] = 10;
	$res_b = \AQ_Auth_REST::complete_profile( $make_req( 'Alice B', '@alice' ) );
	$ok(
		$res_b instanceof WP_REST_Response
		&& $res_b->get_status() === 200
		&& ( $res_b->get_data()['user']['handle'] ?? '' ) === '@alice'
		&& get_user_meta( 10, 'aq_handle', true ) === '@alice',
		'User B (ID 10) claims unused @alice -> 200 OK'
	);

	// 2. User A (lower ID 2) tries to claim @alice -> 409 handle_taken, no mutation
	$GLOBALS['T_UID'] = 2;
	$res_a = \AQ_Auth_REST::complete_profile( $make_req( 'Attacker A', '@alice', '1999-09-09' ) );
	$ok(
		$res_a instanceof WP_Error
		&& $res_a->get_error_code() === 'handle_taken'
		&& ( $res_a->get_error_data()['status'] ?? 0 ) === 409
		&& get_user_meta( 2, 'aq_handle', true ) === '@original_a'
		&& $GLOBALS['T_USERS'][2]->display_name === 'User A'
		&& get_user_meta( 2, 'aq_dob', true ) === '1995-01-01',
		'User A (ID 2) claiming @alice returns 409 handle_taken without mutating profile'
	);

	// 3. Case-insensitive collision (@ALICE and bare Alice)
	$res_ci1 = \AQ_Auth_REST::complete_profile( $make_req( 'Attacker A', '@ALICE' ) );
	$res_ci2 = \AQ_Auth_REST::complete_profile( $make_req( 'Attacker A', 'Alice' ) );
	$ok(
		$res_ci1 instanceof WP_Error && $res_ci1->get_error_code() === 'handle_taken' && ( $res_ci1->get_error_data()['status'] ?? 0 ) === 409
		&& $res_ci2 instanceof WP_Error && $res_ci2->get_error_code() === 'handle_taken' && ( $res_ci2->get_error_data()['status'] ?? 0 ) === 409,
		'Case-insensitive collisions (@ALICE, Alice) return 409 handle_taken'
	);

	// 4. Legacy mixed-case or bare aq_handle in DB still blocks collision
	$GLOBALS['T_USERS'][11] = new WP_User( 11, 'legacy_u', 'legacy_u', 'Legacy' );
	$GLOBALS['T_META'][11]  = array( 'aq_handle' => '@MixedCase' );
	$GLOBALS['T_USERS'][12] = new WP_User( 12, 'bare_u', 'bare_u', 'Bare' );
	$GLOBALS['T_META'][12]  = array( 'aq_handle' => 'barehandle' );
	$res_mc   = \AQ_Auth_REST::complete_profile( $make_req( 'User A', '@mixedcase' ) );
	$res_bare = \AQ_Auth_REST::complete_profile( $make_req( 'User A', '@barehandle' ) );
	$ok(
		$res_mc instanceof WP_Error && $res_mc->get_error_code() === 'handle_taken' && ( $res_mc->get_error_data()['status'] ?? 0 ) === 409
		&& $res_bare instanceof WP_Error && $res_bare->get_error_code() === 'handle_taken' && ( $res_bare->get_error_data()['status'] ?? 0 ) === 409,
		'Legacy mixed-case (@MixedCase) and bare (barehandle) aq_handle meta block collisions'
	);

	// 5. Owner can re-submit their own handle -> 200 OK
	$GLOBALS['T_UID'] = 10;
	$res_self = \AQ_Auth_REST::complete_profile( $make_req( 'Alice Updated', '@ALICE' ) );
	$ok(
		$res_self instanceof WP_REST_Response
		&& $res_self->get_status() === 200
		&& ( $res_self->get_data()['user']['handle'] ?? '' ) === '@alice'
		&& $GLOBALS['T_USERS'][10]->display_name === 'Alice Updated',
		'Existing owner (ID 10) can re-submit own handle -> 200 OK'
	);

	// 6. Matching user_nicename on another user blocks claim -> 409 handle_taken
	$GLOBALS['T_USERS'][13] = new WP_User( 13, 'other_login', 'nicename_owner', 'Nicename Owner' );
	$GLOBALS['T_UID'] = 2;
	$res_slug = \AQ_Auth_REST::complete_profile( $make_req( 'User A', '@nicename_owner' ) );
	$ok(
		$res_slug instanceof WP_Error
		&& $res_slug->get_error_code() === 'handle_taken'
		&& ( $res_slug->get_error_data()['status'] ?? 0 ) === 409,
		'Matching user_nicename on another user returns 409 handle_taken'
	);

	// 7. Matching user_login on another user blocks claim -> 409 handle_taken
	$GLOBALS['T_USERS'][14] = new WP_User( 14, 'login_owner', 'different_slug', 'Login Owner' );
	$res_login = \AQ_Auth_REST::complete_profile( $make_req( 'User A', '@login_owner' ) );
	$ok(
		$res_login instanceof WP_Error
		&& $res_login->get_error_code() === 'handle_taken'
		&& ( $res_login->get_error_data()['status'] ?? 0 ) === 409,
		'Matching user_login on another user returns 409 handle_taken'
	);

	// 8. Reserved ArtaCast agent handles blocked for non-agent users even before agent account exists
	$agent_blocked = true;
	foreach ( array( '@canerylmz', '@duruaksoy', '@mertozdemir' ) as $agent_handle ) {
		$r = \AQ_Auth_REST::complete_profile( $make_req( 'User A', $agent_handle ) );
		if ( ! ( $r instanceof WP_Error && $r->get_error_code() === 'handle_taken' && ( $r->get_error_data()['status'] ?? 0 ) === 409 ) ) {
			$agent_blocked = false;
		}
	}
	$ok( $agent_blocked, 'Non-agent user cannot hijack @canerylmz, @duruaksoy, or @mertozdemir (409)' );

	// 9. Agent account itself can keep its own handle
	$GLOBALS['T_USERS'][50] = new WP_User( 50, 'canerylmz', 'canerylmz', 'Caner' );
	$GLOBALS['T_UID'] = 50;
	$res_agent_self = \AQ_Auth_REST::complete_profile( $make_req( 'Caner Yilmaz', '@canerylmz' ) );
	$ok(
		$res_agent_self instanceof WP_REST_Response
		&& $res_agent_self->get_status() === 200
		&& get_user_meta( 50, 'aq_handle', true ) === '@canerylmz',
		'Agent account (ID 50) can save its own @canerylmz handle -> 200 OK'
	);

	// 10. Lower-ID user still blocked after agent account exists
	$GLOBALS['T_UID'] = 2;
	$res_hijack = \AQ_Auth_REST::complete_profile( $make_req( 'Attacker A', '@canerylmz' ) );
	$ok(
		$res_hijack instanceof WP_Error
		&& $res_hijack->get_error_code() === 'handle_taken'
		&& ( $res_hijack->get_error_data()['status'] ?? 0 ) === 409,
		'Lower-ID user (ID 2) blocked from hijacking existing agent @canerylmz (ID 50)'
	);

	// 11. Valid unused handle succeeds for User A
	$res_fresh = \AQ_Auth_REST::complete_profile( $make_req( 'User A', '@fresh_member' ) );
	$ok(
		$res_fresh instanceof WP_REST_Response
		&& $res_fresh->get_status() === 200
		&& get_user_meta( 2, 'aq_handle', true ) === '@fresh_member',
		'User A can claim unused @fresh_member -> 200 OK'
	);

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
