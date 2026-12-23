<?php
/**
 * Standalone unit tests for AQ\Founder (live /about/ founder byline payload, caching,
 * invalidation hooks, fallback when user is missing, and no private fields).
 *
 *   php wp-content/plugins/aquest/tools/test-founder.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	if ( ! class_exists( '\\AQ\\Verify', false ) ) {
		final class Verify {
			public static $calls = [];
			public static $avatars = [];
			public static function avatar_url( $uid, $size = 96 ) {
				self::$calls[] = [ (int) $uid, (int) $size ];
				return self::$avatars[ (int) $uid ] ?? '';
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

	$GLOBALS['T_OPTIONS']    = [];
	$GLOBALS['T_TRANSIENTS'] = [];
	$GLOBALS['T_USERS']      = [];
	$GLOBALS['T_ACTIONS']    = [];
	$GLOBALS['T_ROUTES']     = [];
	$GLOBALS['T_UID']        = 0;

	if ( ! class_exists( '\\WP_REST_Response', false ) ) {
		class WP_REST_Response {
			public $data;
			public $status;
			public $headers = [];
			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = $status;
			}
			public function header( $key, $val ) {
				$this->headers[ $key ] = $val;
			}
		}
	}

	function add_action( $hook, $cb, $priority = 10, $args = 1 ) {
		$GLOBALS['T_ACTIONS'][ $hook ][] = [ $cb, $priority, $args ];
	}
	function register_rest_route( $ns, $route, $args ) {
		$GLOBALS['T_ROUTES'][ $ns . $route ] = $args;
	}
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $name ] : $default;
	}
	function sanitize_title( $s ) {
		return strtolower( trim( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ), '-' ) );
	}
	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['T_TRANSIENTS'] ) ? $GLOBALS['T_TRANSIENTS'][ $key ] : false;
	}
	function set_transient( $key, $val, $ttl = 0 ) {
		$GLOBALS['T_TRANSIENTS'][ $key ] = $val;
		return true;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['T_TRANSIENTS'][ $key ] );
		return true;
	}
	function get_current_user_id() {
		return (int) $GLOBALS['T_UID'];
	}
	function get_userdata( $uid ) {
		return $GLOBALS['T_USERS'][ (int) $uid ] ?? false;
	}
	function get_user_by( $field, $value ) {
		$needle = strtolower( (string) $value );
		foreach ( $GLOBALS['T_USERS'] as $u ) {
			if ( 'slug' === $field && strtolower( (string) $u->user_nicename ) === $needle ) {
				return $u;
			}
			if ( 'login' === $field && strtolower( (string) $u->user_login ) === $needle ) {
				return $u;
			}
		}
		return false;
	}

	require_once dirname( __DIR__ ) . '/src/Founder.php';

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
		$GLOBALS['T_OPTIONS']    = [];
		$GLOBALS['T_TRANSIENTS'] = [];
		$GLOBALS['T_USERS']      = [];
		$GLOBALS['T_UID']        = 0;
		\AQ\Verify::$calls       = [];
		\AQ\Verify::$avatars     = [];
	};

	// ── 1. Hooks & REST route registration ────────────────────────────────────
	\AQ\Founder::hooks();
	$ok( ! empty( $GLOBALS['T_ACTIONS']['profile_update'] ), 'hooks() registers profile_update invalidation' );
	$ok( ! empty( $GLOBALS['T_ACTIONS']['added_user_meta'] ), 'hooks() registers added_user_meta invalidation' );
	$ok( ! empty( $GLOBALS['T_ACTIONS']['updated_user_meta'] ), 'hooks() registers updated_user_meta invalidation' );
	$ok( ! empty( $GLOBALS['T_ACTIONS']['deleted_user_meta'] ), 'hooks() registers deleted_user_meta invalidation' );
	$ok( ! empty( $GLOBALS['T_ACTIONS']['deleted_user'] ), 'hooks() registers deleted_user invalidation' );
	$ok( ! empty( $GLOBALS['T_ACTIONS']['rest_api_init'] ), 'hooks() registers rest_api_init' );

	\AQ\Founder::register_route();
	$route = $GLOBALS['T_ROUTES']['aq/v1/about/founder'] ?? null;
	$ok(
		is_array( $route ) && 'GET' === ( $route['methods'] ?? '' ) && '__return_true' === ( $route['permission_callback'] ?? '' ),
		'register_route() exposes public read-only GET aq/v1/about/founder'
	);

	// ── 2. Default slug and option override ───────────────────────────────────
	$reset();
	$ok( \AQ\Founder::slug() === 'artaceo', 'slug() defaults to artaceo' );
	$GLOBALS['T_OPTIONS'][ \AQ\Founder::SLUG_OPTION ] = '  Custom-Founder  ';
	$ok( \AQ\Founder::slug() === 'custom-founder', 'slug() honours aq_founder_slug option' );
	$GLOBALS['T_OPTIONS'][ \AQ\Founder::SLUG_OPTION ] = '   ';
	$ok( \AQ\Founder::slug() === 'artaceo', 'slug() falls back to artaceo when option is blank' );

	// ── 3. Fallback when user is missing ──────────────────────────────────────
	$reset();
	$missing = \AQ\Founder::payload();
	$ok(
		$missing === [ 'found' => false, 'name' => '', 'name_ltr' => '', 'name_rtl' => '', 'avatar' => '', 'url' => '' ],
		'payload() returns clean fallback shape when artaceo user is missing'
	);
	$ok(
		array_keys( $missing ) === [ 'found', 'name', 'name_ltr', 'name_rtl', 'avatar', 'url' ],
		'missing-user payload exposes only the 6 public keys'
	);

	// ── 4. Live resolution by user_nicename + 2x avatar size + no private fields
	$reset();
	$GLOBALS['T_USERS'][7] = (object) [
		'ID'            => 7,
		'user_login'    => 'artaceo',
		'user_nicename' => 'artaceo',
		'display_name'  => 'Arash Ashrafnejad',
		'user_email'    => 'private@example.test',
		'user_pass'     => '$P$secret_hash',
		'roles'         => [ 'administrator' ],
	];
	\AQ\Verify::$avatars[7] = 'https://artaquest.com/wp-content/uploads/aq-avatar-7.webp';

	$p = \AQ\Founder::payload();
	$ok(
		$p === [
			'found'    => true,
			'name'     => 'Arash Ashrafnejad',
			'name_ltr' => 'Arash Ashrafnejad',
			'name_rtl' => '',
			'avatar'   => 'https://artaquest.com/wp-content/uploads/aq-avatar-7.webp',
			'url'      => '/u/artaceo/',
		],
		'payload() resolves live avatar, display_name, name_ltr/name_rtl, and /u/<nicename>/ for artaceo'
	);
	$ok(
		\AQ\Verify::$calls === [ [ 7, 96 ] ],
		'payload() requests Verify::avatar_url at 96px (2x 48px)'
	);
	$ok(
		array_keys( $p ) === [ 'found', 'name', 'name_ltr', 'name_rtl', 'avatar', 'url' ]
			&& ! array_key_exists( 'email', $p )
			&& ! array_key_exists( 'user_email', $p )
			&& ! array_key_exists( 'user_login', $p )
			&& ! array_key_exists( 'id', $p )
			&& false === strpos( json_encode( $p ), 'private@example.test' )
			&& false === strpos( json_encode( $p ), 'secret_hash' ),
		'payload() never exposes email, login, password hash, or private fields'
	);

	// ── 5. Cache hit, then invalidation on profile_update & avatar/name meta ──
	\AQ\Verify::$calls = [];
	$p_cached = \AQ\Founder::payload();
	$ok( $p_cached === $p && count( \AQ\Verify::$calls ) === 0, 'second payload() call is served from transient cache' );

	// Non-founder update must not bust the cache.
	$GLOBALS['T_USERS'][99] = (object) [
		'ID'            => 99,
		'user_login'    => 'otheruser',
		'user_nicename' => 'otheruser',
		'display_name'  => 'Other User',
	];
	\AQ\Founder::on_profile_update( 99 );
	\AQ\Founder::on_meta( 1, 99, 'aq_avatar_url' );
	$ok( array_key_exists( \AQ\Founder::CACHE_KEY, $GLOBALS['T_TRANSIENTS'] ), 'non-founder edits do not invalidate founder cache' );

	// Unrelated meta key on founder must not bust the cache.
	\AQ\Founder::on_meta( 2, 7, 'session_tokens' );
	$ok( array_key_exists( \AQ\Founder::CACHE_KEY, $GLOBALS['T_TRANSIENTS'] ), 'unrelated meta key on founder does not invalidate cache' );

	// LTR/RTL name meta updates on founder invalidate the cache.
	\AQ\Founder::on_meta( 21, 7, 'aq_name_ltr' );
	$ok( ! array_key_exists( \AQ\Founder::CACHE_KEY, $GLOBALS['T_TRANSIENTS'] ), 'aq_name_ltr meta update invalidates transient cache' );
	\AQ\Founder::payload();
	\AQ\Founder::on_meta( 22, 7, 'aq_name_rtl' );
	$ok( ! array_key_exists( \AQ\Founder::CACHE_KEY, $GLOBALS['T_TRANSIENTS'] ), 'aq_name_rtl meta update invalidates transient cache' );

	// Founder profile update (including slug change) invalidates cache and login fallback still finds user.
	\AQ\Founder::payload();
	$old = clone $GLOBALS['T_USERS'][7];
	$GLOBALS['T_USERS'][7]->display_name  = 'Arash A.';
	$GLOBALS['T_USERS'][7]->user_nicename = 'arash-live';
	\AQ\Founder::on_profile_update( 7, $old );
	$ok( ! array_key_exists( \AQ\Founder::CACHE_KEY, $GLOBALS['T_TRANSIENTS'] ), 'profile_update on founder invalidates transient cache' );

	$p2 = \AQ\Founder::payload();
	$ok(
		$p2['found'] === true && $p2['name'] === 'Arash A.' && $p2['url'] === '/u/arash-live/',
		'login fallback keeps resolving founder after user_nicename change and emits new /u/<nicename>/'
	);

	// Avatar meta update invalidates cache and refreshes avatar URL.
	\AQ\Verify::$avatars[7] = 'https://artaquest.com/wp-content/uploads/aq-avatar-7-new.webp';
	\AQ\Founder::on_meta( 3, 7, 'aq_avatar_url' );
	$ok( ! array_key_exists( \AQ\Founder::CACHE_KEY, $GLOBALS['T_TRANSIENTS'] ), 'aq_avatar_url meta update invalidates transient cache' );
	$p3 = \AQ\Founder::payload();
	$ok(
		$p3['avatar'] === 'https://artaquest.com/wp-content/uploads/aq-avatar-7-new.webp',
		'payload() returns updated avatar URL after aq_avatar_url invalidation'
	);

	// deleted_user invalidates cache.
	\AQ\Founder::on_user_deleted( 7 );
	$ok( ! array_key_exists( \AQ\Founder::CACHE_KEY, $GLOBALS['T_TRANSIENTS'] ), 'deleted_user invalidates transient cache' );

	// ── 6. REST response Cache-Control headers ────────────────────────────────
	$GLOBALS['T_UID'] = 0;
	$anon_res = \AQ\Founder::rest_get();
	$ok(
		$anon_res instanceof \WP_REST_Response
			&& 200 === $anon_res->status
			&& false !== strpos( $anon_res->headers['Cache-Control'] ?? '', 'public' ),
		'rest_get() sets public Cache-Control for anonymous visitors'
	);

	$GLOBALS['T_UID'] = 7;
	$auth_res = \AQ\Founder::rest_get();
	$ok(
		$auth_res instanceof \WP_REST_Response
			&& 'private, no-store' === ( $auth_res->headers['Cache-Control'] ?? '' ),
		'rest_get() sets private, no-store Cache-Control for signed-in users'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
