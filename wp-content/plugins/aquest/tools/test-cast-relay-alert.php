<?php
/**
 * The ArtaCast relay ALERT path and ADMIN surface, end to end with the REAL Mailer, Cast and CastRelay
 * classes (test-cast-relay.php stubs the Mailer and Cast; this one does not):
 *   · the 'cast_relay_alert' template: registered, its vars, its sample, the rendered subject / HTML / CTA,
 *     HTML-escaping of whatever a check reported, no secret in the letter, delivery through wp_mail with the
 *     branded From, and the reserved-domain rule (example.org is never really mailed);
 *   · recipient resolution through the real Cast::host_of (chosen volunteer host, barred host → primary,
 *     nobody → operator only, de-duplication, only this window's episodes);
 *   · a whole failing pre-show sequence (start → checks fail → one restart → fail → alert) mailing through it;
 *   · the wp-admin section: the four buttons, the nonce, every badge state, admin_http routing / capability.
 *
 *   php wp-content/plugins/aquest/tools/test-cast-relay-alert.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! function_exists( 'openssl_encrypt' ) ) { echo "SKIP  openssl is not installed\n"; exit( 2 ); }
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['T_OPT'] = []; $GLOBALS['T_MAIL'] = []; $GLOBALS['T_USERS'] = []; $GLOBALS['T_META'] = []; $GLOBALS['T_CAN'] = []; $GLOBALS['T_REDIR'] = '';
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['T_OPT'] ) ? $GLOBALS['T_OPT'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function add_option( $k, $v, $d = '', $a = null ) { if ( array_key_exists( $k, $GLOBALS['T_OPT'] ) ) { return false; } $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['T_OPT'][ $k ] ); return true; }
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f | JSON_UNESCAPED_SLASHES ); }
	function home_url( $p = '' ) { return 'https://artaquest.com' . $p; }
	function admin_url( $p = '' ) { return 'https://artaquest.com/wp-admin/' . $p; }
	function wp_date( $f, $ts, $tz = null ) { $d = new DateTime( '@' . (int) $ts ); if ( $tz ) { $d->setTimezone( $tz ); } return $d->format( $f ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $s ) { return esc_html( $s ); }
	function esc_url( $s ) { return esc_html( $s ); }
	function is_email( $e ) { return false !== filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false; }
	function apply_filters( $tag, $v ) { return $v; }
	function wp_mail( $to, $subject, $html, $headers = [] ) { $GLOBALS['T_MAIL'][] = [ $to, $subject, $html, $headers ]; return true; }
	function wp_specialchars_decode( $s, $f = 0 ) { return htmlspecialchars_decode( (string) $s, $f ); }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-z0-9-]+/i', '-', trim( (string) $s ) ) ); }
	function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
	function get_user_by( $f, $v ) { foreach ( $GLOBALS['T_USERS'] as $u ) { if ( 'slug' === $f && $u->slug === $v ) { return $u; } } return false; }
	function get_userdata( $id ) { return $GLOBALS['T_USERS'][ (int) $id ] ?? false; }
	function get_user_meta( $id, $k, $single = false ) { return $GLOBALS['T_META'][ (int) $id ][ $k ] ?? ''; }
	function user_can( $id, $cap ) { return ! empty( $GLOBALS['T_CAN'][ (int) $id ] ); }
	function current_user_can( $cap ) { return ! empty( $GLOBALS['T_CAN']['me'] ); }
	function check_admin_referer( $a ) { return true; }
	function wp_nonce_field( $a, $n = '_wpnonce', $r = true, $echo = true ) { return '<input type="hidden" name="' . $n . '" value="nonce-' . $a . '">'; }
	function add_query_arg( $args, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ); }
	class T_Redirect extends Exception {}
	function wp_safe_redirect( $u ) { $GLOBALS['T_REDIR'] = $u; throw new T_Redirect( $u ); }
	function wp_die( $m, $c = 0 ) { throw new Exception( 'wp_die ' . $c ); }
}
namespace AQ {
	final class Secrets { public static function get( $k, $d = '' ) { return $GLOBALS['T_SECRETS'][ $k ] ?? $d; } }
	final class Data {
		public static function t( $n ) { return $n; }
		public static function now() { return time(); }
		public static function one( $sql, $a = [] ) { return $GLOBALS['T_ROWS'][ (int) ( $a[0] ?? 0 ) ] ?? null; }
		public static function all( $sql, $a = [] ) { return []; }
	}
	require dirname( __DIR__ ) . '/src/Mailer.php';
	require dirname( __DIR__ ) . '/src/Cast.php';
	require dirname( __DIR__ ) . '/src/CastLive.php';
	require dirname( __DIR__ ) . '/src/CastRelay.php';
}
namespace {
	use AQ\CastRelay as R;
	use AQ\Mailer as M;
	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }
	function user( $id, $slug, $email ) { return $GLOBALS['T_USERS'][ $id ] = (object) [ 'ID' => $id, 'slug' => $slug, 'user_email' => $email ]; }
	function mails() { return $GLOBALS['T_MAIL']; }

	$RELAY_SECRET = str_repeat( 'relay-secret-', 4 );
	$GLOBALS['T_SECRETS'] = [
		'CAST_RELAY_AZ_TENANT' => 'tenant-1', 'CAST_RELAY_AZ_CLIENT_ID' => 'client-1', 'CAST_RELAY_AZ_CLIENT_SECRET' => 'sp-secret-value',
		'CAST_RELAY_AZ_SUBSCRIPTION' => 'sub-1', 'CAST_LIVE_RELAY_URL' => 'wss://relay.test/ingest', 'CAST_LIVE_RELAY_SECRET' => $RELAY_SECRET,
	];
	$T = 1797325200; $M = 60; $E = $T + 90 * $M; // 2026-12-15 09:00 UTC (12:00 Istanbul)

	// ── the template ────────────────────────────────────────────────────────
	$tpl = M::template( 'cast_relay_alert' );
	t_ok( is_array( $tpl ) && [ 'head', 'body' ] === $tpl['vars'] && 'operator' === $tpl['audience'], "template 'cast_relay_alert' is registered with vars head, body" );
	t_ok( false !== strpos( $tpl['subject'], '{{head}}' ) && false !== strpos( $tpl['body'], '{{body}}' ) && ! empty( $tpl['cta'] ) && '/wp-admin/admin.php?page=aq-cast-live#relay' === $tpl['cta'][1], 'subject and body use only its own vars; the button opens the ArtaCast Live admin page, #relay' );
	$unknown = []; preg_match_all( '/\{\{(\w+)\}\}/', $tpl['subject'] . $tpl['body'], $mm );
	foreach ( $mm[1] as $v ) { if ( ! in_array( $v, array_merge( $tpl['vars'], [ 'site_url', 'security_url' ] ), true ) ) { $unknown[] = $v; } }
	t_ok( [] === $unknown, 'no placeholder in the template that nothing fills' );
	$sample_ok = true; foreach ( $tpl['vars'] as $v ) { $sample_ok = $sample_ok && ! empty( $tpl['sample'][ $v ] ); }
	t_ok( $sample_ok, 'the admin "Send me a test" sample fills every var' );

	// ── rendering and delivery through the real Mailer::send ────────────────
	$GLOBALS['T_MAIL'] = [];
	$checks = [ [ 'Health (/healthz 200, streams 0, max 1)', true, 'HTTP 200 · streams 0 · max 1' ], [ 'Encode self-test (1080p30 → local RTMP)', false, '201/240 frames · <b>fell behind</b> real time & more' ] ];
	$state = [ 'test' => [ 'checks' => $checks ] ];
	$body = "The relay is not ready.\n\nWhat failed:\nEncode self-test: <b>fell behind</b> https://artacast-live.example/healthz";
	t_ok( true === M::send( 'cast_relay_alert', 'arash@artaquest.org', [ 'head' => 'The ArtaCast live relay is not ready', 'body' => $body ] ), 'Mailer::send accepts the operator address' );
	$m = mails()[0] ?? null;
	t_ok( $m && 'arash@artaquest.org' === $m[0] && '⚠️ [ArtaCast] The ArtaCast live relay is not ready' === $m[1], 'wp_mail got the operator, subject "⚠️ [ArtaCast] The ArtaCast live relay is not ready"' );
	t_ok( $m && in_array( 'Content-Type: text/html; charset=UTF-8', $m[3], true ) && in_array( 'From: ArtaQuest <support@artaquest.org>', $m[3], true ), 'HTML mail from ArtaQuest <support@artaquest.org>' );
	t_ok( $m && false !== strpos( $m[2], '&lt;b&gt;fell behind&lt;/b&gt;' ) && false === strpos( $m[2], '<b>fell behind' ), 'whatever a check reported is HTML-escaped (a relay message cannot inject markup)' );
	t_ok( $m && false !== strpos( $m[2], 'href="https://artaquest.com/wp-admin/admin.php?page=aq-cast-live#relay"' ) && false !== strpos( $m[2], 'Open ArtaCast Live' ), 'the "Open ArtaCast Live" button links to wp-admin → ArtaCast Live → #relay' );
	t_ok( $m && false !== strpos( $m[2], '<a href="https://artacast-live.example/healthz"' ), 'URLs in the body become links' );
	t_ok( $m && false === strpos( $m[1] . $m[2], '{{' ) && false !== strpos( strip_tags( $m[2] ), 'ArtaCast relay scheduler on https://artaquest.com' ), 'no unfilled placeholder; signed "ArtaCast relay scheduler on <site>"' );
	$GLOBALS['T_MAIL'] = [];
	t_ok( true === M::send( 'cast_relay_alert', 'host@example.org', [ 'head' => 'x', 'body' => 'y' ] ) && [] === mails(), 'a reserved domain (example.org) is answered "sent" but never leaves the box — tests must not expect a mail there' );
	t_ok( false === M::send( 'cast_relay_alert', 'not-an-address', [ 'head' => 'x', 'body' => 'y' ] ) && false === M::send( 'no_such_template', 'a@b.org', [] ), 'a bad address or template key is a clean false, not a fatal' );
	$GLOBALS['T_OPT']['aq_email_templates'] = [ 'cast_relay_alert' => [ 'subject' => 'Custom {{head}}', 'body' => '{{body}} — custom' ] ];
	$GLOBALS['T_MAIL'] = []; M::send( 'cast_relay_alert', 'arash@artaquest.org', [ 'head' => 'H', 'body' => 'B' ] );
	t_ok( 'Custom H' === ( mails()[0][1] ?? '' ) && false !== strpos( mails()[0][2], 'B — custom' ), 'an operator\'s reworded template (wp-admin → Emails) is what is sent' );
	unset( $GLOBALS['T_OPT']['aq_email_templates'] );

	// ── recipient resolution through the real Cast::host_of ─────────────────
	$GLOBALS['T_USERS'] = []; $GLOBALS['T_META'] = []; $GLOBALS['T_CAN'] = [];
	user( 1, 'arash', 'Arash@ArtaQuest.org' ); user( 7, 'volunteer', 'vol@artaquest.org' ); user( 8, 'barred', 'barred@artaquest.org' ); user( 9, 'stranger', 'stranger@artaquest.org' );
	$GLOBALS['T_META'][7]['aq_cast_host'] = '1'; $GLOBALS['T_CAN'][7] = true; // an operator who volunteered
	$GLOBALS['T_META'][8]['aq_cast_host'] = '1'; $GLOBALS['T_CAN'][8] = true; $GLOBALS['T_OPT']['aq_artacast_host_block'] = [ 8 ];
	$GLOBALS['T_ROWS'] = [
		11 => [ 'id' => 11, 'host_id' => 0, 'meet_id' => 110 ], 12 => [ 'id' => 12, 'host_id' => 7, 'meet_id' => 120 ],
		13 => [ 'id' => 13, 'host_id' => 8, 'meet_id' => 130 ], 14 => [ 'id' => 14, 'host_id' => 9, 'meet_id' => 140 ],
	];
	$spans_for = function ( $eps ) { return R::spans( $eps ); };
	$alert = new ReflectionMethod( 'AQ\CastRelay', 'alert' ); $alert->setAccessible( true );
	$run_alert = function ( array $eps, $now ) use ( $alert, $state, $spans_for ) { $GLOBALS['T_MAIL'] = []; R::$episodes = function () use ( $eps ) { return $eps; }; R::$now = $now; return [ $alert->invoke( null, $state, $spans_for( $eps ), $now ), array_column( mails(), 0 ) ]; };
	$now = $T - 22 * $M;
	[ , $to ] = $run_alert( [ [ $T, $E, 11 ] ], $now );
	t_ok( [ 'arash@artaquest.org' ] === $to, 'the primary host IS the operator address: one mail, not two (case-insensitive de-dup)' );
	user( 1, 'arash', 'arash-personal@artaquest.org' );
	[ , $to ] = $run_alert( [ [ $T, $E, 11 ] ], $now );
	t_ok( [ 'arash@artaquest.org', 'arash-personal@artaquest.org' ] === $to, 'no host chosen → the primary host (slug "arash") and the operator' );
	[ , $to ] = $run_alert( [ [ $T, $E, 12 ] ], $now );
	t_ok( [ 'arash@artaquest.org', 'vol@artaquest.org' ] === $to, 'the guest chose a volunteer host who still hosts → that host and the operator (not the primary)' );
	[ , $to ] = $run_alert( [ [ $T, $E, 13 ] ], $now );
	t_ok( [ 'arash@artaquest.org', 'arash-personal@artaquest.org' ] === $to, 'a barred volunteer falls back to the primary host' );
	[ , $to ] = $run_alert( [ [ $T, $E, 14 ] ], $now );
	t_ok( [ 'arash@artaquest.org', 'arash-personal@artaquest.org' ] === $to, 'a "host" who is not one (no volunteer flag) falls back to the primary host' );
	[ , $to ] = $run_alert( [ [ $T, $E, 12 ], [ $E + 40 * $M, $E + 100 * $M, 11 ] ], $now );
	t_ok( [ 'arash@artaquest.org', 'vol@artaquest.org', 'arash-personal@artaquest.org' ] === $to, 'back-to-back episodes (one window), two hosts: both are told, once each' );
	[ , $to ] = $run_alert( [ [ $T, $E, 12 ], [ $T + 86400, $E + 86400, 11 ] ], $now );
	t_ok( [ 'arash@artaquest.org', 'vol@artaquest.org' ] === $to, 'an episode tomorrow is not this alert\'s business' );
	unset( $GLOBALS['T_USERS'][1] );
	[ , $to ] = $run_alert( [ [ $T, $E, 11 ] ], $now );
	t_ok( [ 'arash@artaquest.org' ] === $to, 'no primary host account at all: still the operator, no fatal' );
	user( 1, 'arash', 'arash-personal@artaquest.org' );
	$GLOBALS['T_MAIL'] = []; R::$episodes = function () use ( $T, $E ) { return [ [ $T, $E, 12 ] ]; };
	$alert->invoke( null, $state, R::spans( [ [ $T, $E, 12 ] ] ), $now );
	$one = mails()[1] ?? [ '', '', '' ];
	t_ok( false !== strpos( $one[2], '#12' ) && false !== strpos( $one[2], 'https://artaquest.com/meet/120' ) && false !== strpos( $one[2], 'Tue 15 Dec, 12:00 Istanbul' ) && false !== strpos( $one[2], 'fell behind' ), 'the letter names request #12, its start in Istanbul time, the meeting link and what failed' );
	t_ok( false === strpos( json_encode( mails() ), 'relay-secret' ) && false === strpos( json_encode( mails() ), 'sp-secret' ), 'no secret in any letter' );

	// ── a whole failing pre-show sequence mails through the real classes ────
	$GLOBALS['T_OPT'] = [ 'aq_artacast_host_block' => [ 8 ] ]; $GLOBALS['T_MAIL'] = [];
	$az = [ 'power' => 'deallocated', 'calls' => [] ];
	R::$http = function ( $m, $u, $a ) use ( &$az ) {
		if ( false !== strpos( $u, 'login.microsoftonline.com' ) ) { return [ 200, '{"access_token":"tok"}' ]; }
		if ( 'https://relay.test/healthz' === $u ) { return [ 0, 'connection refused' ]; }
		if ( 'GET' === $m ) { return [ 200, json_encode( [ 'statuses' => [ [ 'code' => 'PowerState/' . $az['power'] ] ] ] ) ]; }
		foreach ( [ 'start' => 'starting', 'restart' => 'running', 'deallocate' => 'deallocating' ] as $op => $to_ ) { if ( preg_match( '#/' . $op . '\?#', $u ) ) { $az['calls'][] = $op; $az['power'] = $to_; return [ 202, '' ]; } }
		return [ 404, '{}' ];
	};
	R::$ws = function () { return [ 'ok' => false, 'msg' => null, 'err' => 'no answer', 'cert_to' => 0 ]; };
	R::$live = function () { return false; };
	R::$episodes = function () use ( $T, $E ) { return [ [ $T, $E, 12 ] ]; };
	$step = function ( $at ) { R::$now = $at; R::reset_token(); return R::tick(); };
	$step( $T - 35 * $M ); $az['power'] = 'running';
	$acts = [];
	foreach ( [ 34, 33, 32, 31, 30, 29, 28, 27, 26, 25, 24, 23, 22 ] as $i ) { $acts[] = $step( $T - $i * $M ); }
	t_ok( 'alert' === end( $acts ) && in_array( 'restart', $acts, true ) && 'start' === $az['calls'][0] && 1 === count( array_keys( $az['calls'], 'restart', true ) ), 'start → checks fail → exactly one restart → alert' );
	t_ok( [ 'arash@artaquest.org', 'vol@artaquest.org' ] === array_column( mails(), 0 ), 'the real Mailer delivered the alert to the operator and the chosen host' );
	t_ok( false !== strpos( mails()[0][2], 'Health (/healthz 200, streams 0, max 1): no answer' ) && false !== strpos( mails()[0][1], 'The ArtaCast live relay is not ready' ), 'the letter carries the failing check and its reason' );
	t_ok( 'failed' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'Relay not ready ✗ — Health' ), 'meanwhile the host\'s badge says: Relay not ready ✗ — and why' );
	for ( $i = 21; $i >= 5; $i-- ) { $step( $T - $i * $M ); }
	t_ok( 2 === count( mails() ) && 1 === count( array_keys( $az['calls'], 'restart', true ) ), 'and it stays at one mail, one restart for the rest of the window' );

	// ── the admin surface ───────────────────────────────────────────────────
	$render = function ( array $st, $now ) { $GLOBALS['T_OPT'][ R::OPTION ] = $st; R::$now = $now; R::$episodes = function () { return []; }; ob_start(); R::render_admin(); return ob_get_clean(); };
	$html = $render( [ 'power' => 'running', 'power_at' => $T, 'boot_at' => $T - 600, 'test' => [ 'state' => 'pass', 'at' => $T, 'checked_at' => $T, 'boot_at' => $T - 600, 'checks' => [ [ 'Health', true, 'ok' ], [ 'Secret', false, 'bad <x>' ] ] ], 'plan' => [ 'none', 'ready', $T ], 'log' => [ [ $T, 'Checks: pass <b>' ] ] ], $T );
	foreach ( [ 'start' => 'Start relay now', 'test' => 'Run checks now', 'stop' => 'Stop relay', 'tick' => 'Evaluate schedule' ] as $val => $label ) {
		t_ok( 1 === preg_match( '#<button[^>]*name="do" value="' . $val . '"[^>]*>' . preg_quote( $label, '#' ) . '</button>#', $html ), "admin page: the \"$label\" button posts do=$val" );
	}
	t_ok( false !== strpos( $html, 'name="action" value="aq_cast_relay"' ) && false !== strpos( $html, 'value="nonce-aq_cast_relay"' ) && false !== strpos( $html, 'admin-post.php' ), 'the form posts to admin-post.php as aq_cast_relay with its nonce' );
	t_ok( false !== strpos( $html, 'Relay ready ✓' ) && false !== strpos( $html, '#067647' ) && false !== strpos( $html, '✅ Health' ) && false !== strpos( $html, '❌ Secret' ) && false !== strpos( $html, 'bad &lt;x&gt;' ) && false !== strpos( $html, 'Checks: pass &lt;b&gt;' ), 'ready badge in green, ✅/❌ per check, every detail and log line escaped' );
	foreach ( [ [ [ 'power' => 'deallocated', 'power_at' => $T ], 'Relay off', '#475467' ], [ [ 'power' => 'starting', 'power_at' => $T ], 'Relay starting', '#b54708' ], [ [ 'power' => 'running', 'power_at' => $T, 'boot_at' => 5, 'test' => [ 'state' => 'fail', 'at' => $T, 'boot_at' => 5, 'checks' => [ [ 'Secret', false, 'differs' ] ] ] ], 'Relay not ready ✗ — Secret: differs', '#b42318' ], [ [ 'power' => 'running', 'power_at' => $T - 3600, 'boot_at' => 5 ], 'Relay status unknown', '#b54708' ] ] as [ $st, $needle, $col ] ) {
		$h = $render( $st, $T );
		t_ok( false !== strpos( $h, $needle ) && false !== strpos( $h, $col ), "admin page badge: $needle ($col)" );
	}
	$GLOBALS['T_SECRETS']['CAST_RELAY_AZ_CLIENT_SECRET'] = '';
	t_ok( false !== strpos( $render( [], $T ), 'Off — set <code>CAST_RELAY_AZ_TENANT</code>' ) && null !== R::badge() && 'unmanaged' === R::badge()['state'], 'no service principal: the page says the schedule is off; the host sees no badge' );
	$GLOBALS['T_SECRETS']['CAST_RELAY_AZ_CLIENT_SECRET'] = 'sp-secret-value';

	// admin_http: capability, routing, messages
	$post = function ( $do ) { $_POST = [ 'do' => $do ]; $GLOBALS['T_REDIR'] = ''; try { R::admin_http(); } catch ( T_Redirect $e ) { parse_str( (string) parse_url( $GLOBALS['T_REDIR'], PHP_URL_QUERY ), $q ); return [ rawurldecode( $q['aq_msg'] ?? '' ), $GLOBALS['T_REDIR'] ]; } return [ 'no redirect', '' ]; };
	$GLOBALS['T_CAN']['me'] = false;
	try { R::admin_http(); $denied = false; } catch ( Exception $e ) { $denied = 'wp_die 403' === $e->getMessage(); }
	t_ok( $denied, 'admin_http: a non-operator is refused (403) before anything runs' );
	$GLOBALS['T_CAN']['me'] = true;
	$GLOBALS['T_OPT'] = []; $az = [ 'power' => 'deallocated', 'calls' => [] ]; R::$now = $T - 3 * 3600; R::reset_token(); R::$episodes = function () { return []; };
	[ $msg, $url ] = $post( 'start' );
	t_ok( 'Start requested (start).' === $msg && [ 'start' ] === $az['calls'] && false !== strpos( $url, 'page=aq-cast-live' ) && '#relay' === substr( $url, -6 ), 'Start relay now: asks Azure to start, returns to the page at #relay' );
	$az['power'] = 'running'; R::$now = $T - 3 * 3600 + 120; R::reset_token();
	[ $msg ] = $post( 'tick' );
	t_ok( 0 === strpos( $msg, 'Schedule evaluated: ' ), 'Evaluate schedule: reports what it decided' );
	R::$now = $T - 3 * 3600 + 240; R::reset_token();
	[ $msg ] = $post( 'test' );
	t_ok( false !== strpos( $msg, 'did not answer /healthz' ) && empty( R::state()['test'] ), 'Run checks now (relay unreachable in the test): refused — a silent relay might be live, so the checks are not run' );
	R::$now = $T - 3 * 3600 + 300; R::reset_token();
	R::$http = function ( $m, $u, $a ) use ( &$az ) { if ( false !== strpos( $u, 'login.microsoftonline' ) ) { return [ 200, '{"access_token":"tok"}' ]; } if ( 'https://relay.test/healthz' === $u ) { return [ 200, '{"ok":true,"streams":0,"max":1}' ]; } if ( 'GET' === $m ) { return [ 200, json_encode( [ 'statuses' => [ [ 'code' => 'PowerState/' . $az['power'] ] ] ] ) ]; } if ( preg_match( '#/deallocate\?#', $u ) ) { $az['calls'][] = 'deallocate'; $az['power'] = 'deallocating'; return [ 202, '' ]; } return [ 404, '{}' ]; };
	[ $msg ] = $post( 'stop' );
	t_ok( 'Deallocating the relay VM.' === $msg && 'deallocate' === end( $az['calls'] ), 'Stop relay: deallocates (nothing live) and says so' );
	$GLOBALS['T_OPT'][ R::LOCK ] = ( $T - 3 * 3600 + 300 ) . ':abcd';
	t_ok( R::BUSY_MSG === $post( 'start' )[0] && R::BUSY_MSG === $post( 'stop' )[0] && R::BUSY_MSG === $post( 'test' )[0] && R::BUSY_MSG === $post( 'tick' )[0], 'while a tick holds the lock every button says "try again in a moment"' );
	unset( $GLOBALS['T_OPT'][ R::LOCK ] );
	R::$http = function ( $m, $u, $a ) { if ( false !== strpos( $u, 'login.microsoftonline' ) ) { return [ 401, '{}' ]; } return [ 403, '{}' ]; };
	R::$now = $T - 3 * 3600 + 900; R::reset_token();
	t_ok( 0 === strpos( $post( 'start' )[0], 'Azure: ' ), 'Start relay now with Azure refusing the service principal: the page says "Azure: …", not "Start requested"' );
	$GLOBALS['T_SECRETS']['CAST_RELAY_AZ_CLIENT_SECRET'] = '';
	t_ok( 'Set the CAST_RELAY_AZ_* keys in the Vault first.' === $post( 'start' )[0], 'unmanaged: "Set the CAST_RELAY_AZ_* keys in the Vault first."' );

	echo "\n" . ( $fails ? "✗ $fails FAILED, $passes passed" : "✓ ALL PASS — $passes relay-alert/admin checks" ) . "\n";
	exit( $fails ? 1 : 0 );
}
