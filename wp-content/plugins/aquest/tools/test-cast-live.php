<?php
/**
 * test-cast-live.php — ArtaCast Live (YouTube broadcast) and the audience room (Q&A), without WordPress.
 *
 *   php wp-content/plugins/aquest/tools/test-cast-live.php        # exit 0 = green
 *
 * Part 1 (pure): what the broadcast says (no angle brackets, YouTube's length limits, the audience
 * link in the description), the broadcast settings, the relay ticket (sealed, opened, refused when
 * tampered with or under the wrong secret), and the Q&A text cleaning, ranking and duplicate check.
 *
 * Part 2 (database): the real CastLive, CastQA and Data classes over an in-memory SQLite database,
 * with YouTube answered by a stub. It proves: a booking without a connected channel still stands
 * ('off'); a booking creates broadcast + stream + bind and stores the ids; a partial failure is
 * finished later without creating a second broadcast; a moved meeting moves the broadcast; a
 * cancelled one is deleted; a forgotten live broadcast is completed; Go live hands back a sealed
 * ticket the relay can open and never the stream key to a non-operator. In the room: one vote per
 * member (the primary key decides), the asker's own vote, duplicates refused, the open-question
 * cap, ranking by votes, moderation only by the host, one question on air at a time, hidden rows
 * hidden from everyone but the host, sign-in required to write, and the room closing a day after.
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	$GLOBALS['T_OPTS'] = []; $GLOBALS['T_SECRETS'] = []; $GLOBALS['T_NOTIFY'] = []; $GLOBALS['T_ADMIN'] = false; $GLOBALS['T_TRANS'] = [];
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['T_OPTS'] ) ? $GLOBALS['T_OPTS'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['T_OPTS'][ $k ] = $v; return true; }
	function get_transient( $k ) { return $GLOBALS['T_TRANS'][ $k ] ?? false; }
	function set_transient( $k, $v, $t = 0 ) { $GLOBALS['T_TRANS'][ $k ] = $v; return true; }
	function home_url( $p = '' ) { return 'https://artaquest.com' . $p; }
	function admin_url( $p = '' ) { return 'https://artaquest.com/wp-admin/' . $p; }
	function wp_json_encode( $v ) { return json_encode( $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
	function current_user_can( $cap ) { return (bool) $GLOBALS['T_ADMIN']; }
	function is_wp_error( $x ) { return false; }

	class WP_REST_Response {
		public $data; public $status; public $headers = [];
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
	}

	/** $wpdb over SQLite: just the calls Data, CastLive and CastQA make. */
	final class T_Wpdb {
		public $prefix = 'wp_'; public $insert_id = 0; private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0; $pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		private function fix( $sql ) { return preg_replace( '/^\s*INSERT IGNORE/i', 'INSERT OR IGNORE', $sql ); }
		public function query( $sql ) { $n = $this->pdo->exec( $this->fix( $sql ) ); return $n === false ? false : $n; }
		public function get_row( $sql, $o = null ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_ASSOC ); return $r ?: null; }
		public function get_results( $sql, $o = null ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC ); }
		public function get_var( $sql ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_NUM ); return $r ? $r[0] : null; }
		public function insert( $t, $d ) {
			$st = $this->pdo->prepare( "INSERT INTO $t (" . implode( ',', array_keys( $d ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $d ), '?' ) ) . ')' );
			$ok = $st->execute( array_values( $d ) ); $this->insert_id = (int) $this->pdo->lastInsertId(); return $ok ? 1 : false;
		}
		public function update( $t, $d, $w ) {
			$set = implode( ',', array_map( fn( $k ) => "$k = ?", array_keys( $d ) ) );
			$wh  = implode( ' AND ', array_map( fn( $k ) => "$k = ?", array_keys( $w ) ) );
			$st  = $this->pdo->prepare( "UPDATE $t SET $set WHERE $wh" ); $st->execute( array_merge( array_values( $d ), array_values( $w ) ) );
			return $st->rowCount();
		}
		public function suppress_errors( $s = true ) { return false; }
	}
}

namespace AQ {
	// Collaborators, reduced to what the assertions observe. Cast is stubbed to the few helpers the
	// two classes read; its own paths are covered by the room and the build.
	final class Secrets { public static function get( $k ) { return (string) ( $GLOBALS['T_SECRETS'][ $k ] ?? '' ); } }
	final class Notify { public static function push( $uid, $type, $title, $body = '', $url = '', $key = '' ) { $GLOBALS['T_NOTIFY'][] = compact( 'uid', 'type', 'title', 'url' ); } }
	final class Mailer { public static function safe_var( $s, $n ) { return mb_substr( (string) $s, 0, $n ); } }
	final class Rest {
		public static $uid = 0;
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = null ) { return $req[ $k ] ?? $d; }
		public static function pint( $req, $k, $d = 0 ) { return (int) ( $req[ $k ] ?? $d ); }
		public static function err( $code, $msg, $status = 400, $extra = [] ) { return array_merge( (array) $extra, [ 'error' => $code, 'message' => $msg, 'status' => $status ] ); }
		public static function throttle( $b, $l = 30, $w = 60 ) { return false; }
	}
	final class Cast {
		const FORMAT = 'academic';
		const HONORS = [ 'honor' => 'Honor', 'high_honor' => 'High Honor' ];
		const PUBLIC_OPTION = 'aq_artacast_public';
		public static function row( $id ) { return Data::one( 'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . ' WHERE id = %d', [ (int) $id ] ); }
		public static function is_academic( $r ) { return self::FORMAT === (string) ( $r['format'] ?? '' ); }
		public static function label( $r ) { return (string) $r['a_name']; }
		public static function host_of( $r ) { return (object) [ 'ID' => (int) $r['host_id'] ]; }
		public static function card( $uid ) { return [ 'id' => (int) $uid, 'name' => 'Member ' . (int) $uid, 'slug' => '', 'avatar' => '' ]; }
		public static function by_live_key( $k ) { return Data::one( 'SELECT * FROM ' . Data::t( 'aq_cast_requests' ) . " WHERE live_key = %s AND status <> 'cancelled'", [ (string) $k ] ); }
		public static function ensure_live_key( $r ) { if ( '' === (string) $r['live_key'] ) { Data::update( 'aq_cast_requests', [ 'live_key' => 'k' . (int) $r['id'] . 'abcdefgh' ], [ 'id' => (int) $r['id'] ] ); } return 'k' . (int) $r['id'] . 'abcdefgh'; }
		public static $kaggle = [ 200, [], '' ];
		public static function kaggle_files_of( $r ) { return self::$kaggle; }
		public static function can_moderate( $r, $uid ) { return $uid > 0 && ( $GLOBALS['T_ADMIN'] || (int) $r['host_id'] === (int) $uid ); }
	}
}

namespace {
	use AQ\CastLive;
	use AQ\CastQA;
	use AQ\Data;
	use AQ\Rest;

	$fails = 0; $passes = 0;
	function t_ok( $cond, $label ) { global $fails, $passes; if ( $cond ) { $passes++; echo "PASS  $label\n"; } else { $fails++; echo "FAIL  $label\n"; } }

	if ( ! function_exists( 'mb_substr' ) || ! function_exists( 'openssl_encrypt' ) ) { echo "SKIP  everything — mbstring/openssl is not installed (production and CI have them)\n"; exit( 2 ); }
	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'CastLive.php';
	require $src . 'CastQA.php';

	// ── Part 1: pure ───────────────────────────────────────────────────────────────────────────
	$r = [ 'id' => 7, 'a_name' => 'Ayşe <b>Yılmaz</b>', 'g_topic' => str_repeat( 'Topology & <script>proofs</script> ', 10 ), 'g_department' => 'Mathematics', 'g_honor' => 'high_honor', 'g_university' => 'Bilkent University', 'story' => str_repeat( 'I like <lemmas> and ', 600 ), 'live_key' => 'abcDEF123xyz' ];
	$title = CastLive::title_for( $r );
	t_ok( mb_strlen( $title ) <= 100 && strpos( $title, '<' ) === false && strpos( $title, '>' ) === false, 'title: ≤100 characters, no angle brackets' );
	t_ok( str_starts_with( $title, 'ArtaCast · Ayşe Yılmaz' ), 'title names the guest, markup stripped' );
	$desc = CastLive::description_for( $r );
	t_ok( mb_strlen( $desc ) <= 4900 && strpos( $desc, '<' ) === false && strpos( $desc, '>' ) === false, 'description: ≤4900 characters, no angle brackets' );
	t_ok( strpos( $desc, 'https://artaquest.com/artacast/live/abcDEF123xyz/' ) !== false, 'description links the audience room' );
	t_ok( strpos( $desc, 'Mathematics, High Honor student, Bilkent University' ) !== false, 'description says who the guest is' );
	t_ok( strpos( $desc, 'https://www.youtube.com/@artafather' ) !== false, 'description links the channel' );
	t_ok( CastLive::privacy() === 'unlisted', 'default channel privacy is unlisted' );
	$b = CastLive::broadcast_body( $r, 1798761600, 'nonsense' );
	t_ok( $b['status']['privacyStatus'] === 'unlisted' && $b['snippet']['scheduledStartTime'] === '2027-01-01T00:00:00Z', 'broadcast: unknown privacy falls back to unlisted; ISO start time' );
	t_ok( false === $b['contentDetails']['enableAutoStart'] && false === $b['contentDetails']['enableAutoStop'] && false === $b['contentDetails']['monitorStream']['enableMonitorStream'], 'broadcast: the host starts and stops it; no monitor stream' );
	t_ok( CastLive::broadcast_body( $r, 0, 'unlisted' )['status']['privacyStatus'] === 'unlisted', 'broadcast: unlisted is honoured' );
	t_ok( CastLive::broadcast_body( $r, time() + 600 )['status']['privacyStatus'] === 'unlisted', 'broadcast_body defaults to unlisted' );
	$fb = CastLive::final_video_body( $r, 'unlisted' );
	t_ok( ( $fb['status']['containsSyntheticMedia'] ?? false ) === true && $fb['status']['privacyStatus'] === 'unlisted', 'final upload declares synthetic media and keeps the chosen privacy' );
	t_ok( 'normal' === $b['contentDetails']['latencyPreference'] && true === $b['contentDetails']['enableEmbed'] && true === $b['contentDetails']['recordFromStart'], 'broadcast: normal latency (full quality), embeddable for the audience room, recorded' );
	$sb = CastLive::stream_body( $r );
	t_ok( 'variable' === $sb['cdn']['resolution'] && 'variable' === $sb['cdn']['frameRate'], 'stream: variable resolution/frame rate (YouTube takes the 1080p30 the relay sends)' );
	t_ok( CastLive::stream_body( $r )['cdn']['ingestionType'] === 'rtmp', 'stream: RTMP ingestion' );

	$secret = str_repeat( 's3cr3t-', 6 );
	$tk = CastLive::seal( [ 'u' => 'rtmps://a.rtmps.youtube.com/live2/abcd-efgh', 'r' => 7, 'e' => 2000000000 ], $secret );
	t_ok( (bool) preg_match( '/^[A-Za-z0-9_-]+$/', $tk ) && strpos( $tk, 'abcd-efgh' ) === false, 'ticket is base64url and does not show the stream key' );
	t_ok( CastLive::open( $tk, $secret ) === [ 'u' => 'rtmps://a.rtmps.youtube.com/live2/abcd-efgh', 'r' => 7, 'e' => 2000000000 ], 'ticket opens under the same secret' );
	t_ok( null === CastLive::open( $tk, $secret . 'x' ), 'ticket refuses the wrong secret' );
	$bad = $tk; $bad[ 40 ] = $bad[ 40 ] === 'A' ? 'B' : 'A';
	t_ok( null === CastLive::open( $bad, $secret ), 'ticket refuses tampering (GCM tag)' );
	t_ok( null === CastLive::open( 'short', $secret ), 'ticket refuses junk' );

	t_ok( CastQA::clean( "  <i>What</i>\n\n is   a\tgroup? ", 280 ) === 'What is a group?', 'clean: tags, controls and runs of space go' );
	t_ok( mb_strlen( CastQA::clean( str_repeat( 'ğ', 400 ), 280 ) ) === 280, 'clean: clipped by characters, not bytes' );
	t_ok( CastQA::fingerprint( 'How did you study?' ) === CastQA::fingerprint( 'how did you  study' ), 'fingerprint ignores case, spacing and punctuation' );
	$ranked = array_column( CastQA::rank( [
		[ 'id' => 1, 'votes' => 3, 'state' => 'open' ], [ 'id' => 2, 'votes' => 9, 'state' => 'answered' ],
		[ 'id' => 3, 'votes' => 5, 'state' => 'open' ], [ 'id' => 4, 'votes' => 5, 'state' => 'open' ],
		[ 'id' => 5, 'votes' => 0, 'state' => 'onair' ], [ 'id' => 6, 'votes' => 99, 'state' => 'hidden' ],
	] ), 'id' );
	t_ok( $ranked === [ 5, 3, 4, 1, 2, 6 ], 'rank: on air first, then votes, ties to the earlier question; answered and hidden last' );

	// ── Part 2: the database ───────────────────────────────────────────────────────────────────
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  database cases — pdo_sqlite is not installed (CI has it)\n";
		echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ pure cases pass' ) . "  $passes passed, database cases SKIPPED\n";
		exit( $fails ? 1 : 2 );
	}
	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new \T_Wpdb( $pdo );
	$pdo->exec( "CREATE TABLE wp_aq_meets (id INTEGER PRIMARY KEY AUTOINCREMENT, host_id INTEGER, room_id INTEGER DEFAULT 0, start_ts INTEGER, end_ts INTEGER, tz TEXT DEFAULT 'Europe/Istanbul', status TEXT DEFAULT 'scheduled')" );
	$pdo->exec( "CREATE TABLE wp_aq_cast_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, requester_id INTEGER DEFAULT 0, host_id INTEGER DEFAULT 0, status TEXT DEFAULT 'scheduled',
		format TEXT DEFAULT 'academic', a_name TEXT DEFAULT '', a_photo TEXT DEFAULT '', story TEXT DEFAULT '', g_university TEXT DEFAULT '', g_department TEXT DEFAULT '', g_honor TEXT DEFAULT '',
		g_level TEXT DEFAULT '', g_topic TEXT DEFAULT '', meet_id INTEGER DEFAULT 0, start_ts INTEGER DEFAULT 0, confirmed_at INTEGER DEFAULT 0, live_key TEXT DEFAULT '',
		yt_broadcast TEXT DEFAULT '', yt_stream TEXT DEFAULT '', yt_state TEXT DEFAULT '', yt_note TEXT DEFAULT '', yt_start INTEGER DEFAULT 0, yt_tries INTEGER DEFAULT 0,
		yt_at INTEGER DEFAULT 0, live_at INTEGER DEFAULT 0, live_end INTEGER DEFAULT 0, onair_q INTEGER DEFAULT 0, yt_privacy TEXT DEFAULT '',
		yt_final TEXT DEFAULT '', yt_final_state TEXT DEFAULT '', yt_final_note TEXT DEFAULT '', pipe_state TEXT DEFAULT '', pipe_kernel TEXT DEFAULT '', thumb_url TEXT DEFAULT '',
		wpm_avg INTEGER DEFAULT 0, transcript TEXT DEFAULT '', transcript_vtt TEXT DEFAULT '', updated INTEGER DEFAULT 0)" );
	$pdo->exec( 'CREATE TABLE wp_aq_cast_chat (id INTEGER PRIMARY KEY AUTOINCREMENT, request_id INTEGER, user_id INTEGER, name TEXT, body TEXT, hidden INTEGER DEFAULT 0, created INTEGER)' );
	$pdo->exec( "CREATE TABLE wp_aq_cast_questions (id INTEGER PRIMARY KEY AUTOINCREMENT, request_id INTEGER, user_id INTEGER, name TEXT, body TEXT, votes INTEGER DEFAULT 0, state TEXT DEFAULT 'open', created INTEGER, updated INTEGER)" );
	$pdo->exec( 'CREATE TABLE wp_aq_cast_votes (question_id INTEGER, user_id INTEGER, created INTEGER, PRIMARY KEY (question_id, user_id))' );

	// YouTube, answered by a script: each call is logged; answers come from $yt[ "METHOD path" ].
	$calls = []; $yt = [];
	CastLive::$http = function ( $method, $url, $args ) use ( &$calls, &$yt ) {
		$path = preg_replace( '#^https://(oauth2\.googleapis\.com/token|www\.googleapis\.com/(?:upload/)?youtube/v3/)#', '', strtok( $url, '?' ) );
		$path = $path === '' ? 'token' : $path;
		$calls[] = "$method $path";
		$a = $yt[ "$method $path" ] ?? [ 200, [] ];
		if ( is_callable( $a ) ) { $a = $a( $url, $args ); }
		$raw = is_string( $a[1] ?? null ) ? $a[1] : json_encode( $a[1] ?? [] );
		return isset( $a[2] ) ? [ $a[0], $raw, $a[2] ] : [ $a[0], $raw ];
	};
	$count = function ( $what ) use ( &$calls ) { return count( array_filter( $calls, fn( $c ) => $c === $what ) ); }; // by reference: an arrow fn would freeze $calls
	$now = time();
	$HOST = 50; $GUEST = 60;
	$pdo->exec( "INSERT INTO wp_aq_meets (host_id, start_ts, end_ts) VALUES ($HOST, " . ( $now + 86400 ) . ', ' . ( $now + 86400 + 3600 ) . ')' );
	$pdo->exec( "INSERT INTO wp_aq_cast_requests (requester_id, host_id, a_name, g_department, g_honor, g_university, g_topic, meet_id, start_ts, confirmed_at) VALUES ($GUEST, $HOST, 'Ayşe Yılmaz', 'Mathematics', 'high_honor', 'Bilkent University', 'Proofs', 1, " . ( $now + 86400 ) . ", $now)" );
	$row = fn() => Data::one( 'SELECT * FROM wp_aq_cast_requests WHERE id = 1' );

	// Not connected: the booking stands, the state says why.
	CastLive::on_scheduled( $row() );
	t_ok( $row()['yt_state'] === 'off' && $row()['live_key'] !== '' && $calls === [], 'not connected: no call to YouTube, state off, the room has a key' );
	t_ok( CastLive::reconcile( $row(), $now ) === 'skip', 'tick skips while not connected' );

	// Connected: broadcast + stream + bind.
	$GLOBALS['T_SECRETS'] = [ 'YOUTUBE_LIVE_CLIENT_ID' => 'cid.apps.googleusercontent.com', 'YOUTUBE_LIVE_CLIENT_SECRET' => 'csecret', 'YOUTUBE_LIVE_REFRESH_TOKEN' => 'rtok' ];
	CastLive::reset_token();
	$yt['POST token'] = [ 200, [ 'access_token' => 'AT', 'expires_in' => 3600 ] ];
	$yt['POST liveBroadcasts'] = [ 200, [ 'id' => 'BID1' ] ];
	$yt['POST liveStreams'] = [ 403, [ 'error' => [ 'message' => 'x', 'errors' => [ [ 'reason' => 'liveStreamingNotEnabled' ] ] ] ] ];
	t_ok( CastLive::reconcile( $row(), $now ) === 'failed', 'stream refused → failed' );
	t_ok( $row()['yt_state'] === 'failed' && $row()['yt_broadcast'] === 'BID1' && strpos( $row()['yt_note'], 'live streaming is not enabled' ) !== false, 'the broadcast id is kept and the host is told why, in words' );
	t_ok( (int) $row()['yt_tries'] === 1, 'the failure counts toward the retry limit' );
	$yt['POST liveStreams'] = [ 200, [ 'id' => 'SID1' ] ];
	t_ok( CastLive::reconcile( $row(), $now ) === 'created', 'the next tick finishes the job' );
	t_ok( $count( 'POST liveBroadcasts' ) === 1, 'no second broadcast is created' );
	t_ok( $count( 'POST liveBroadcasts/bind' ) === 1 && $row()['yt_stream'] === 'SID1' && $row()['yt_state'] === 'ready' && (int) $row()['yt_tries'] === 0, 'bound, ready, retries reset' );
	t_ok( $count( 'PUT videos' ) >= 1, 'creating a broadcast sets the YouTube AI disclosure' );
	t_ok( $count( 'POST token' ) === 1, 'the access token is fetched once per request' );
	t_ok( count( $GLOBALS['T_NOTIFY'] ) === 1 && $GLOBALS['T_NOTIFY'][0]['uid'] === $HOST, 'the host is notified once it is scheduled' );
	t_ok( CastLive::reconcile( $row(), $now ) === 'ok', 'a ready, unmoved broadcast needs nothing' );

	// The meeting moves → the broadcast moves.
	$pdo->exec( 'UPDATE wp_aq_meets SET start_ts = start_ts + 7200, end_ts = end_ts + 7200 WHERE id = 1' );
	t_ok( CastLive::reconcile( $row(), $now ) === 'moved' && $count( 'PUT liveBroadcasts' ) === 1 && (int) $row()['yt_start'] === $now + 86400 + 7200, 'a moved meeting moves the broadcast' );

	// Go live: a ticket for the relay, never the key to a volunteer host.
	$yt['GET liveStreams'] = [ 200, [ 'items' => [ [ 'cdn' => [ 'ingestionInfo' => [ 'streamName' => 'abcd-efgh-ijkl', 'ingestionAddress' => 'rtmp://a.rtmp.youtube.com/live2', 'rtmpsIngestionAddress' => 'rtmps://a.rtmps.youtube.com/live2' ] ], 'status' => [ 'streamStatus' => 'ready' ] ] ] ] ];
	Rest::$uid = $GUEST;
	t_ok( ( CastLive::start( [ 'id' => 1 ] )['error'] ?? '' ) === 'forbidden', 'only the host goes live' );
	Rest::$uid = $HOST;
	t_ok( ( CastLive::start( [ 'id' => 1 ] )['error'] ?? '' ) === 'too_early', 'Go live opens 30 minutes before' );
	$pdo->exec( 'UPDATE wp_aq_meets SET start_ts = ' . ( $now + 600 ) . ', end_ts = ' . ( $now + 4200 ) . ' WHERE id = 1' );
	$out = CastLive::start( [ 'id' => 1 ] );
	t_ok( ( $out['error'] ?? '' ) === 'relay_not_configured' && empty( $out['relay'] ) && empty( $out['obs'] ) && $row()['yt_state'] === 'ready', 'no relay: Go live is refused and no stream address is handed out' );
	$GLOBALS['T_SECRETS']['CAST_LIVE_RELAY_URL'] = 'wss://relay.example/ingest';
	$GLOBALS['T_SECRETS']['CAST_LIVE_RELAY_SECRET'] = $secret;
	$out = CastLive::start( [ 'id' => 1 ] );
	$opened = CastLive::open( $out['relay']['ticket'] ?? '', $secret );
	t_ok( ( $out['relay']['url'] ?? '' ) === 'wss://relay.example/ingest' && isset( $opened['r'], $opened['e'] ) && ! array_key_exists( 'u', $opened ) && (int) $opened['r'] === 1 && ! array_key_exists( 'obs', $out ), 'the relay ticket names only the request and expiry' );
	t_ok( strpos( json_encode( $out ), 'abcd-efgh-ijkl' ) === false && strpos( json_encode( $opened ), 'rtmps://' ) === false, 'the stream key and ingest URL never appear in the host\'s answer' );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $secret;
	t_ok( CastLive::relay_auth() === true, 'relay bearer secret is accepted' );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat( 'x', strlen( $secret ) );
	t_ok( CastLive::relay_auth() === false, 'a wrong relay bearer of the same length is refused' );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer short';
	t_ok( CastLive::relay_auth() === false, 'a short relay bearer is refused without throwing' );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . $secret;
	t_ok( CastLive::relay_auth() === false, 'a non-bearer relay header is refused' );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	$ingest = CastLive::relay_ingest( [ 'id' => 1 ] );
	t_ok( $ingest instanceof \WP_REST_Response && $ingest->status === 200, 'relay ingest of a starting episode returns the RTMPS URL' );
	t_ok( str_contains( (string) ( $ingest->headers['Cache-Control'] ?? '' ), 'no-store' ) && str_contains( (string) ( $ingest->headers['Cache-Control'] ?? '' ), 'private' ) && ( $ingest->headers['Pragma'] ?? '' ) === 'no-cache', 'relay ingest is not cached' );
	t_ok( is_string( $ingest->data['rtmps_url'] ?? null ) && str_starts_with( $ingest->data['rtmps_url'], 'rtmps://' ), 'relay ingest URL is RTMPS' );
	$r1 = $row();
	$req_uid = (int) ( $r1['requester_id'] ?? 0 );
	$cols = $pdo->query( 'PRAGMA table_info(wp_aq_cast_requests)' )->fetchAll( \PDO::FETCH_COLUMN, 1 );
	if ( ! in_array( 'partner_id', $cols, true ) ) {
		$pdo->exec( 'ALTER TABLE wp_aq_cast_requests ADD COLUMN partner_id INTEGER NOT NULL DEFAULT 0' );
	}
	$orig_partner = (int) ( $r1['partner_id'] ?? 0 );
	$pdo->exec( 'UPDATE wp_aq_cast_requests SET partner_id = 0 WHERE id = 1' );
	$ingest_solo = CastLive::relay_ingest( [ 'id' => 1 ] );
	t_ok( $ingest_solo instanceof \WP_REST_Response && $ingest_solo->status === 200 && ( $ingest_solo->data['expected_speaker_uids'] ?? null ) === [ $req_uid ], 'relay ingest returns host uid alone in expected_speaker_uids when no guest has accepted' );
	$partner_uid = ( $req_uid === $GUEST ) ? $HOST : $GUEST;
	$pdo->exec( "UPDATE wp_aq_cast_requests SET partner_id = $partner_uid WHERE id = 1" );
	$ingest_duo = CastLive::relay_ingest( [ 'id' => 1 ] );
	t_ok( $ingest_duo instanceof \WP_REST_Response && $ingest_duo->status === 200 && ( $ingest_duo->data['expected_speaker_uids'] ?? null ) === [ $req_uid, $partner_uid ], 'relay ingest returns [host, guest] in expected_speaker_uids when partner_id > 0' );
	t_ok( is_string( $ingest_duo->data['rtmps_url'] ?? null ) && str_starts_with( $ingest_duo->data['rtmps_url'], 'rtmps://' ) && str_contains( (string) ( $ingest_duo->headers['Cache-Control'] ?? '' ), 'no-store' ), 'relay ingest preserves RTMPS URL and no-store header with expected_speaker_uids' );
	$pdo->exec( "UPDATE wp_aq_cast_requests SET partner_id = $orig_partner WHERE id = 1" );
	$saved_http = CastLive::$http;
	CastLive::$http = function ( $method, $url ) {
		if ( str_contains( $url, 'oauth2.googleapis.com/token' ) ) { return [ 200, json_encode( [ 'access_token' => 'tok' ] ) ]; }
		return [ 200, json_encode( [ 'items' => [ [ 'cdn' => [ 'ingestionInfo' => [
			'ingestionAddress' => 'rtmp://a.rtmp.youtube.com/live2',
			'streamName'       => 'secret-key',
		] ] ] ] ] ) ];
	};
	CastLive::reset_token();
	[ $rtmp_ok, $rtmp_err ] = CastLive::stream_rtmps_url( [ 'yt_stream' => 's1' ] );
	t_ok( $rtmp_ok === false && str_contains( $rtmp_err, 'RTMPS' ), 'stream_rtmps_url rejects a non-RTMPS ingestion address' );
	CastLive::$http = $saved_http;
	CastLive::reset_token();
	$far = $now + 7 * 86400;
	$pdo->exec( "INSERT INTO wp_aq_meets (host_id, start_ts, end_ts, status) VALUES ($HOST, $far, " . ( $far + 3600 ) . ", 'scheduled')" );
	$meet_far = (int) $pdo->lastInsertId();
	$pdo->exec( "INSERT INTO wp_aq_cast_requests (requester_id, host_id, status, format, meet_id, live_key, yt_broadcast, yt_stream, yt_state) VALUES ($GUEST, $HOST, 'scheduled', 'academic', $meet_far, 'far-future-key', 'BID-FAR', 'SID-FAR', 'ready')" );
	$far_id = (int) $pdo->lastInsertId();
	$far_res = CastLive::relay_ingest( [ 'id' => $far_id ] );
	t_ok( ( $far_res['status'] ?? 0 ) === 409 && ( $far_res['error'] ?? '' ) === 'outside_window', 'relay ingest refuses an episode outside its live window' );
	$pdo->exec( "UPDATE wp_aq_cast_requests SET yt_state = 'complete' WHERE id = $far_id" );
	$done = CastLive::relay_ingest( [ 'id' => $far_id ] );
	t_ok( ( $done['status'] ?? 0 ) === 409 && ( $done['error'] ?? '' ) === 'invalid_state', 'relay ingest refuses a completed broadcast' );
	$pdo->exec( "UPDATE wp_aq_cast_requests SET yt_state = 'deleted' WHERE id = $far_id" );
	$deleted = CastLive::relay_ingest( [ 'id' => $far_id ] );
	t_ok( ( $deleted['status'] ?? 0 ) === 409 && ( $deleted['error'] ?? '' ) === 'invalid_state', 'relay ingest refuses a deleted broadcast' );
	t_ok( CastLive::advance_start( $row() ) === 'waiting', 'starting: waits until YouTube sees the picture' );
	$yt['GET liveStreams'] = [ 200, [ 'items' => [ [ 'status' => [ 'streamStatus' => 'active' ] ] ] ] ];
	$yt['POST liveBroadcasts/transition'] = [ 200, [ 'id' => 'BID1' ] ];
	t_ok( CastLive::advance_start( $row() ) === 'live' && $row()['yt_state'] === 'live' && (int) $row()['live_at'] > 0, 'active stream → transitioned to live' );
	$yt['POST liveBroadcasts/transition'] = [ 403, [ 'error' => [ 'errors' => [ [ 'reason' => 'redundantTransition' ] ] ] ] ];
	t_ok( CastLive::transition( $row(), 'live' ) === [ true, '' ], 'a redundant transition counts as done' );
	$yt['POST liveBroadcasts/transition'] = [ 200, [] ];
	$yt['PUT liveBroadcasts'] = [ 200, [ 'id' => 'BID1' ] ];
	$yt['POST thumbnails/set'] = [ 200, [ 'items' => [ [ 'default' => [ 'url' => 'https://i.ytimg.com/vi/BID1/default.jpg' ] ] ] ] ];
	$yt['POST captions'] = [ 200, [ 'id' => 'CAP1' ] ];
	$tinyPng = 'data:image/png;base64,' . base64_encode( str_repeat( 'P', 120 ) );
	$vttSample = "WEBVTT\n\n00:00:01.000 --> 00:00:05.000\n<v Host>Welcome to ArtaCast at 150 words per minute.\n";
	t_ok( CastLive::set_privacy( $row(), 'unlisted' )[0] && $row()['yt_privacy'] === 'unlisted', 'host can set per-episode YouTube privacy to unlisted' );
	$ai_called = false;
	$privacy_http = CastLive::$http;
	CastLive::$http = function ( $method, $url ) use ( &$ai_called ) {
		if ( str_contains( $url, 'oauth2.googleapis.com/token' ) ) { return [ 200, json_encode( [ 'access_token' => 'tok' ] ) ]; }
		if ( str_contains( $url, 'videos?part=status' ) ) { $ai_called = true; return [ 200, '{}' ]; }
		return [ 500, json_encode( [ 'error' => [ 'message' => 'boom' ] ] ) ];
	};
	CastLive::reset_token();
	[ $p_ok ] = CastLive::set_privacy( $row(), 'unlisted' );
	t_ok( $p_ok === false && $ai_called === false, 'apply_ai_disclosure must not run if the liveBroadcasts update fails' );
	CastLive::$http = $privacy_http;
	CastLive::reset_token();
	t_ok( ! empty( CastLive::thumb( [ 'id' => 1, 'thumb' => $tinyPng ] )['ok'] ) && $count( 'POST thumbnails/set' ) === 1, 'custom 1280x720 thumbnail uploads to YouTube thumbnails/set' );
	$stopOut = CastLive::stop( [ 'id' => 1, 'wpm_avg' => 152, 'transcript' => '[00:01] Host: Welcome to ArtaCast.', 'vtt' => $vttSample ] );
	t_ok( $row()['yt_state'] === 'complete' && (int) $row()['live_end'] > 0, 'End live completes the broadcast' );
	t_ok( (int) $row()['wpm_avg'] === 152 && ! empty( $stopOut['captions_uploaded'] ) && $count( 'POST captions' ) === 1, 'End live persists wpm_avg + transcript and attaches WebVTT captions to YouTube' );
	Rest::$uid = $GUEST;
	$trOut = CastLive::transcript_get( [ 'id' => 1 ] );
	t_ok( ( $trOut['wpm_avg'] ?? 0 ) === 152 && strpos( $trOut['transcript'] ?? '', 'Welcome to ArtaCast' ) !== false, 'guest can read the saved episode transcript and average WPM' );
	Rest::$uid = 999;
	t_ok( ( CastLive::transcript_get( [ 'id' => 1 ] )['error'] ?? '' ) === 'forbidden', 'non-participant cannot read a private transcript' );
	Rest::$uid = $HOST;
	t_ok( ( CastLive::start( [ 'id' => 1 ] )['error'] ?? '' ) === 'complete', 'a completed broadcast cannot go live again' );

	// Forgotten live broadcast → completed by the tick.
	$pdo->exec( "UPDATE wp_aq_cast_requests SET yt_state = 'live' WHERE id = 1" );
	$pdo->exec( 'UPDATE wp_aq_meets SET start_ts = ' . ( $now - 20000 ) . ', end_ts = ' . ( $now - 16000 ) . ' WHERE id = 1' );
	t_ok( CastLive::reconcile( $row(), $now ) === 'closed' && $row()['yt_state'] === 'complete', 'live three hours past the end → completed' );

	// A stale "starting" goes back to ready.
	$pdo->exec( "UPDATE wp_aq_cast_requests SET yt_state = 'starting', yt_at = " . ( $now - 3600 ) . ' WHERE id = 1' );
	t_ok( CastLive::reconcile( $row(), $now ) === 'reset' && $row()['yt_state'] === 'ready', 'a Go live left half-done is reset' );

	// Cancelled → deleted on YouTube; an aired one is left alone.
	$pdo->exec( "UPDATE wp_aq_meets SET status = 'cancelled' WHERE id = 1" );
	CastLive::on_cancelled( $row() );
	t_ok( $count( 'DELETE liveBroadcasts' ) === 1 && $count( 'DELETE liveStreams' ) === 1 && $row()['yt_state'] === 'deleted', 'a called-off episode loses its broadcast and stream' );
	$pdo->exec( "UPDATE wp_aq_cast_requests SET yt_state = 'complete' WHERE id = 1" );
	CastLive::on_cancelled( $row() );
	t_ok( $count( 'DELETE liveBroadcasts' ) === 1, 'an aired broadcast is never deleted' );

	// Google revoked the token: no exception, the admin page learns why.
	CastLive::reset_token();
	$yt['POST token'] = [ 400, [ 'error' => 'invalid_grant' ] ];
	t_ok( CastLive::access_token() === '' && ! empty( $GLOBALS['T_OPTS'][ CastLive::CHANNEL_OPTION ]['revoked_at'] ), 'a revoked refresh token is recorded, not thrown' );
	t_ok( ! array_key_exists( 'by', (array) ( $GLOBALS['T_OPTS'][ CastLive::CHANNEL_OPTION ] ?? [] ) ), 'the public options table carries no login name' );

	// ── The audience room ─────────────────────────────────────────────────────────────────────
	$pdo->exec( "UPDATE wp_aq_meets SET status = 'scheduled', start_ts = " . ( $now + 3600 ) . ', end_ts = ' . ( $now + 7200 ) . ' WHERE id = 1' );
	$key = $row()['live_key'];
	Rest::$uid = 0;
	t_ok( ( CastQA::ask( [ 'key' => $key, 'body' => 'What made you choose maths?' ] )['error'] ?? '' ) === 'auth', 'writing needs a signed-in member' );
	$feed = CastQA::feed( [ 'key' => $key ] );
	t_ok( $feed instanceof \WP_REST_Response && strpos( $feed->headers['Cache-Control'] ?? '', 'no-store' ) !== false, 'the feed is never cached' );
	t_ok( ( CastQA::feed( [ 'key' => 'nope-nope-nope' ] )['error'] ?? '' ) === 'not_found', 'an unknown room is 404' );

	Rest::$uid = 101;
	t_ok( ! empty( CastQA::chat( [ 'key' => $key, 'body' => 'Hello from Ankara! <b>hi</b>' ] )['ok'] ), 'a member chats' );
	t_ok( ( CastQA::chat( [ 'key' => $key, 'body' => '   ' ] )['error'] ?? '' ) === 'empty', 'an empty line is refused' );
	$q1 = CastQA::ask( [ 'key' => $key, 'body' => 'What made you choose maths?' ] )['id'] ?? 0;
	t_ok( $q1 > 0 && (int) Data::col( 'SELECT votes FROM wp_aq_cast_questions WHERE id = %d', [ $q1 ] ) === 1, 'a question starts with its asker\'s vote' );
	t_ok( ( CastQA::ask( [ 'key' => $key, 'body' => 'what made you CHOOSE maths' ] )['error'] ?? '' ) === 'duplicate', 'the same question twice is refused' );
	t_ok( ( CastQA::ask( [ 'key' => $key, 'body' => 'Why?' ] )['error'] ?? '' ) === 'short', 'a too-short question is refused' );
	t_ok( ( CastQA::vote( [ 'key' => $key, 'id' => $q1 ] )['error'] ?? '' ) === 'own', 'the asker cannot vote twice for their own' );
	CastQA::ask( [ 'key' => $key, 'body' => 'How many hours a day do you study?' ] );
	CastQA::ask( [ 'key' => $key, 'body' => 'Which course was the hardest one?' ] );
	t_ok( ( CastQA::ask( [ 'key' => $key, 'body' => 'One more question from the same member' ] )['error'] ?? '' ) === 'too_many', 'at most three open questions per member' );

	Rest::$uid = 102;
	$q4 = CastQA::ask( [ 'key' => $key, 'body' => 'What would you tell a first-year student?' ] )['id'];
	CastQA::vote( [ 'key' => $key, 'id' => $q4 ] );
	t_ok( (int) Data::col( 'SELECT votes FROM wp_aq_cast_questions WHERE id = %d', [ $q4 ] ) === 1, 'voting for your own again changes nothing (refused)' );
	foreach ( [ 103, 104, 105 ] as $u ) { Rest::$uid = $u; CastQA::vote( [ 'key' => $key, 'id' => $q4 ] ); }
	Rest::$uid = 103; $again = CastQA::vote( [ 'key' => $key, 'id' => $q4 ] );
	t_ok( $again['votes'] === 4, 'one vote per member: a second vote is not counted' );
	CastQA::vote( [ 'key' => $key, 'id' => $q4, 'on' => 0 ] );
	t_ok( (int) Data::col( 'SELECT votes FROM wp_aq_cast_questions WHERE id = %d', [ $q4 ] ) === 3, 'a vote can be taken back' );
	CastQA::vote( [ 'key' => $key, 'id' => $q4, 'on' => 0 ] );
	t_ok( (int) Data::col( 'SELECT votes FROM wp_aq_cast_questions WHERE id = %d', [ $q4 ] ) === 3, 'taking it back twice changes nothing' );
	t_ok( (int) Data::col( 'SELECT COUNT(*) FROM wp_aq_cast_votes WHERE question_id = %d', [ $q4 ] ) === 3, 'the counter matches the vote rows' );

	$f = CastQA::feed( [ 'key' => $key ] )->data;
	t_ok( $f['questions'][0]['id'] === $q4 && $f['questions'][0]['votes'] === 3 && $f['questions'][0]['voted'] === false, 'the most-voted question is first; my own vote shows' );
	t_ok( count( $f['chat'] ) === 1 && $f['chat'][0]['body'] === 'Hello from Ankara! hi', 'chat comes through, cleaned' );

	// Moderation.
	t_ok( ( CastQA::moderate( [ 'id' => $q4, 'action' => 'hide' ] )['error'] ?? '' ) === 'forbidden', 'a viewer cannot moderate' );
	Rest::$uid = $HOST;
	CastQA::moderate( [ 'id' => $q4, 'action' => 'onair' ] );
	t_ok( (int) $row()['onair_q'] === $q4 && Data::col( 'SELECT state FROM wp_aq_cast_questions WHERE id = %d', [ $q4 ] ) === 'onair', 'the host puts a question on air' );
	CastQA::moderate( [ 'id' => $q1, 'action' => 'onair' ] );
	t_ok( Data::col( 'SELECT state FROM wp_aq_cast_questions WHERE id = %d', [ $q4 ] ) === 'answered' && (int) $row()['onair_q'] === $q1, 'one on air at a time: the previous becomes answered' );
	CastQA::moderate( [ 'id' => $q1, 'action' => 'answered' ] );
	t_ok( (int) $row()['onair_q'] === 0, 'answering the on-air question clears it' );
	$q2 = (int) Data::col( "SELECT id FROM wp_aq_cast_questions WHERE body LIKE 'How many%'" );
	CastQA::moderate( [ 'id' => $q2, 'action' => 'hide' ] );
	CastQA::moderate( [ 'id' => 1, 'kind' => 'chat', 'action' => 'hide' ] );
	Rest::$uid = 103;
	$f = CastQA::feed( [ 'key' => $key ] )->data;
	t_ok( ! in_array( $q2, array_column( $f['questions'], 'id' ), true ) && count( $f['chat'] ) === 0, 'hidden rows are hidden from viewers' );
	t_ok( ( CastQA::vote( [ 'key' => $key, 'id' => $q2 ] )['error'] ?? '' ) === 'not_found', 'a hidden question cannot be voted for' );
	t_ok( ( CastQA::feed( [ 'key' => $key, 'mod' => 1 ] )->data['moderator'] ) === false, 'a viewer asking for the host view gets the public one' );
	Rest::$uid = $HOST;
	$f = CastQA::feed( [ 'id' => 1, 'mod' => 1 ] )->data;
	t_ok( $f['moderator'] && in_array( $q2, array_column( $f['questions'], 'id' ), true ) && count( $f['chat'] ) === 1 && $f['chat'][0]['hidden'], 'the host sees hidden rows, marked' );
	t_ok( ( CastQA::feed( [ 'key' => $key, 'after' => 1 ] )->data['chat'] ?? null ) === [], 'after= returns only newer chat' );

	// The room closes a day after the booked end.
	$pdo->exec( 'UPDATE wp_aq_meets SET start_ts = ' . ( $now - 200000 ) . ', end_ts = ' . ( $now - 190000 ) . ' WHERE id = 1' );
	Rest::$uid = 101;
	t_ok( ( CastQA::chat( [ 'key' => $key, 'body' => 'late' ] )['error'] ?? '' ) === 'closed', 'the room closes a day after the episode' );
	$pdo->exec( 'UPDATE wp_aq_cast_requests SET confirmed_at = 0 WHERE id = 1' );
	t_ok( ! CastQA::writable( $row(), null, $now )[0], 'an unconfirmed episode takes no questions' );

	// ── Auto-shutdown on meeting end + 30-min idle & YouTube final master upload ──────────────
	CastLive::reset_token();
	$yt['POST token'] = [ 200, [ 'access_token' => 'AT2', 'expires_in' => 3600 ] ];
	$yt['POST liveBroadcasts/transition'] = [ 200, [ 'id' => 'BID1' ] ];
	$pdo->exec( "UPDATE wp_aq_cast_requests SET confirmed_at = $now, yt_state = 'live' WHERE id = 1" );
	CastLive::on_meeting_ended( 1 );
	t_ok( $row()['yt_state'] === 'complete', 'closing the meeting (Meetings::end) immediately completes any active YouTube broadcast' );

	$pdo->exec( "UPDATE wp_aq_cast_requests SET yt_state = 'live' WHERE id = 1" );
	$pdo->exec( "UPDATE wp_aq_meets SET status = 'scheduled', start_ts = " . ( $now - 5400 ) . ', end_ts = ' . ( $now - 1860 ) . ' WHERE id = 1' );
	t_ok( CastLive::reconcile( $row(), $now ) === 'closed' && $row()['yt_state'] === 'complete', '30+ minutes past booked end with no active relay stream completes the broadcast so the VM can deallocate' );

	$synthVtt = CastLive::vtt_from_transcript( "[00:02] Host: Welcome to ArtaCast.\n[00:08] Ayşe: Thank you for having me!" );
	t_ok( str_starts_with( $synthVtt, 'WEBVTT' ) && strpos( $synthVtt, '00:00:02.000 --> 00:00:08.000' ) !== false && strpos( $synthVtt, '<v Host>Welcome to ArtaCast.' ) !== false, 'plain transcript lines convert cleanly into timestamped WebVTT cues' );

	// Resumable YouTube final master upload (two slices: 308 -> 200 + automatic thumbnail + WebVTT captions).
	$fakeMp4   = str_repeat( 'M', CastLive::FINAL_CHUNK + 2048 );
	$fakeThumb = str_repeat( 'T', 256 );
	$yt['POST videos'] = fn( $url, $args ) => [ 200, [], [ 'Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=UP123' ] ];
	$yt['GET https://kaggle.test/ep1.mp4'] = function ( $url, $args ) use ( $fakeMp4 ) {
		$rng = $args['headers']['Range'] ?? '';
		if ( preg_match( '/bytes=(\d+)-(\d+)/', $rng, $m ) ) {
			$s = (int) $m[1]; $e = min( strlen( $fakeMp4 ) - 1, (int) $m[2] );
			return [ 206, substr( $fakeMp4, $s, $e - $s + 1 ), [ 'Content-Range' => "bytes {$s}-{$e}/" . strlen( $fakeMp4 ) ] ];
		}
		return [ 200, $fakeMp4, [ 'Content-Length' => (string) strlen( $fakeMp4 ) ] ];
	};
	$yt['GET https://kaggle.test/ep1-thumbnail.png'] = [ 200, $fakeThumb, [ 'Content-Type' => 'image/png' ] ];
	$putRanges = [];
	$yt['PUT videos'] = function ( $url, $args ) use ( &$putRanges, $fakeMp4 ) {
		$cr = $args['headers']['Content-Range'] ?? '';
		$putRanges[] = $cr;
		if ( preg_match( '/bytes (\d+)-(\d+)\/(\d+)/', $cr, $m ) && (int) $m[2] + 1 < (int) $m[3] ) {
			return [ 308, '', [ 'Range' => 'bytes=0-' . $m[2] ] ];
		}
		return [ 200, [ 'id' => 'FINAL_VID_1' ] ];
	};
	$pdo->exec( "UPDATE wp_aq_cast_requests SET pipe_state = 'done', pipe_kernel = 'artacast-episode-1', transcript_vtt = '', transcript = '[00:02] Host: Clean -14 LUFS master.' WHERE id = 1" );
	\AQ\Cast::$kaggle = [ 200, [
		[ 'name' => 'ISO-guest.webm', 'url' => 'https://kaggle.test/iso.webm' ],
		[ 'name' => 'ArtaCast-Ayse-2026-12-10.mp4', 'url' => 'https://kaggle.test/ep1.mp4' ],
		[ 'name' => 'ArtaCast-Ayse-2026-12-10-thumbnail.png', 'url' => 'https://kaggle.test/ep1-thumbnail.png' ],
	], '' ];
	Rest::$uid = $HOST;
	$thumbsBefore = $count( 'POST thumbnails/set' );
	$capsBefore   = $count( 'POST captions' );
	$p1 = CastLive::final_youtube( [ 'id' => 1, 'privacy' => 'unlisted' ] );
	t_ok( ( $p1['state'] ?? '' ) === 'uploading' && count( $putRanges ) === 1 && $row()['yt_final_state'] === 'uploading', 'first final_youtube slice starts resumable upload and advances 8 MB (HTTP 308)' );
	$p2 = CastLive::final_youtube( [ 'id' => 1 ] );
	t_ok( ( $p2['state'] ?? '' ) === 'uploaded' && ( $p2['video_id'] ?? '' ) === 'FINAL_VID_1' && count( $putRanges ) === 2, 'second final_youtube slice finishes upload and records FINAL_VID_1' );
	t_ok( $row()['yt_final'] === 'FINAL_VID_1' && $row()['yt_final_state'] === 'uploaded' && ( $p2['live']['final_url'] ?? '' ) === 'https://www.youtube.com/watch?v=FINAL_VID_1', 'final YouTube watch URL and uploaded state are persisted on the episode' );
	t_ok( $count( 'POST thumbnails/set' ) === $thumbsBefore + 1 && $count( 'POST captions' ) === $capsBefore + 1, 'final YouTube upload automatically sets the Orbit v2 thumbnail and attaches WebVTT captions' );

	echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
