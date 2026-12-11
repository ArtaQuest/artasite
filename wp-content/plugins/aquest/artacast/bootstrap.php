<?php
/**
 * Artacast guest portal. Loaded by the ArtaQuest plugin. Not a separate plugin.
 *
 * Pages (they do not replace /artacast/, which is the existing show):
 *   /artacast/portal/            home
 *   /artacast/portal/apply/      application
 *   /artacast/portal/dashboard/  guest dashboard
 *   /artacast/portal/sign-up/    email, code, profile
 *   /artacast/portal/sign-in/    email, code
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AQUEST_VERSION', '2.0.0' );
define( 'AQUEST_DIR', __DIR__ . '/' );
define( 'AQUEST_URL', plugins_url( 'artacast/', dirname( __DIR__ ) . '/aquest.php' ) );

require_once AQUEST_DIR . 'class-aq-session.php';
require_once AQUEST_DIR . 'class-aq-auth-rest.php';
require_once AQUEST_DIR . 'class-aq-cast-rest.php';

AQ_Session::init();
AQ_Auth_REST::init();
AQ_Cast_REST::init();

add_action( 'phpmailer_init', static function ( $phpmailer ): void {
	if ( is_object( $phpmailer ) ) {
		$phpmailer->Timeout = 5;
	}
} );

/** @return array<string,string> path => view slug the shell's script switches on. */
function aq_artacast_portal_views(): array {
	return [
		'artacast/portal'            => 'artacast',
		'artacast/portal/apply'      => 'apply',
		'artacast/portal/dashboard'  => 'guest-dashboard',
		'artacast/portal/sign-up'    => 'sign-up',
		'artacast/portal/sign-in'    => 'sign-in',
	];
}

add_action( 'template_redirect', static function (): void {
	$path = trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
	$views = aq_artacast_portal_views();
	if ( ! isset( $views[ $path ] ) ) {
		return;
	}
	$GLOBALS['aq_artacast_view'] = $views[ $path ];
	status_header( 200 );
	nocache_headers();
	include AQUEST_DIR . 'templates/artacast-shell.php';
	exit;
}, 0 );

add_action( 'wp_enqueue_scripts', static function (): void {
	if ( empty( $GLOBALS['aq_artacast_view'] ) ) {
		return;
	}
	wp_enqueue_style(
		'aquest-google-fonts',
		'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Montserrat:wght@600;700;800&display=swap',
		[],
		null
	);
	wp_enqueue_style( 'aquest-artastyle', AQUEST_URL . 'assets/artastyle.css', [ 'aquest-google-fonts' ], AQUEST_VERSION );
	wp_enqueue_script( 'aquest-app', AQUEST_URL . 'assets/artacast-app.js', [], AQUEST_VERSION, true );

	$user         = wp_get_current_user();
	$is_logged_in = is_user_logged_in();
	$home         = home_url( '/artacast/portal/' );
	wp_localize_script( 'aquest-app', 'AQUEST_BOOT', [
		'restUrl'    => esc_url_raw( rest_url( 'aquest/v1' ) ),
		'nonce'      => wp_create_nonce( 'wp_rest' ),
		'loggedIn'   => $is_logged_in,
		'user'       => $is_logged_in ? [
			'id'          => (int) $user->ID,
			'displayName' => (string) $user->display_name,
			'handle'      => (string) get_user_meta( $user->ID, 'aq_handle', true ),
			'avatarUrl'   => esc_url_raw( get_avatar_url( $user->ID, [ 'size' => 64 ] ) ),
		] : null,
		'urls'       => [
			'home'      => esc_url_raw( $home ),
			'apply'     => esc_url_raw( home_url( '/artacast/portal/apply/' ) ),
			'dashboard' => esc_url_raw( home_url( '/artacast/portal/dashboard/' ) ),
			'signup'    => esc_url_raw( home_url( '/artacast/portal/sign-up/' ) ),
			'signin'    => esc_url_raw( home_url( '/artacast/portal/sign-in/' ) ),
			'live'      => esc_url_raw( home_url( '/artacast/live/' ) ),
		],
		'paceConfig' => [
			'episodeSeconds' => 900,
			'blockMinutes'   => 50,
			'wpmMean'        => 148,
			'wpmGreenMin'    => 120,
			'wpmGreenMax'    => 176,
			'wpmSdMin'       => 29,
			'wpmSdMax'       => 39,
		],
	] );
} );
