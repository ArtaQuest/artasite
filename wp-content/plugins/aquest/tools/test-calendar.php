<?php
/**
 * Standalone unit tests for AQ\Calendar (agenda window/span bounds, multi-source
 * collection and deterministic sorting, subscription cal() URLs, day_start(),
 * RFC 5545 VEVENT generation/delegation, and Google Calendar template URLs).
 *
 * No WordPress, no database, no network: stubs only home_url() and the small
 * AQ\Rest, AQ\Data, AQ\Meetings, and AQ\Extra collaborators over in-memory arrays.
 *
 *   php wp-content/plugins/aquest/tools/test-calendar.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}

	$GLOBALS['T_HOME_URL']       = 'https://artaquest.com';
	$GLOBALS['T_UID']            = 42;
	$GLOBALS['T_NOW']            = 1770000000; // 2026-02-02 02:40:00 UTC
	$GLOBALS['T_MEET_TICKS']     = 0;
	$GLOBALS['T_MEET_GCAL_IDS']  = [];
	$GLOBALS['T_MEET_CAL']       = [ 'rev' => 2, 'ics' => 'https://artaquest.com/meet.ics?u=42&k=stub' ];
	$GLOBALS['T_MEET_ROWS']      = [];
	$GLOBALS['T_GRANT_ROWS']     = [];
	$GLOBALS['T_CHALLENGE_ROWS'] = [];
	$GLOBALS['T_MEET_ONE']       = [];
	$GLOBALS['T_QUERIES']        = [];

	function home_url( $path = '' ) {
		return rtrim( (string) $GLOBALS['T_HOME_URL'], '/' ) . (string) $path;
	}

	class WP_REST_Response {
		public $data;
		public $status;
		public function __construct( $data, $status = 200 ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}
	}

	class FakeReq {
		private $params;
		public function __construct( array $params = [] ) {
			$this->params = $params;
		}
		public function get_param( $key ) {
			return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
		}
	}
}

namespace AQ {
	final class Rest {
		public static function uid() {
			return (int) $GLOBALS['T_UID'];
		}
		public static function pint( $req, $key, $default = 0 ) {
			$v = $req ? $req->get_param( $key ) : null;
			return null === $v ? (int) $default : (int) $v;
		}
		public static function err( $code, $msg, $status = 400, $extra = [] ) {
			return new \WP_REST_Response( array_merge( (array) $extra, [ 'error' => $code, 'message' => $msg ] ), $status );
		}
	}

	final class Data {
		public static function now() {
			return (int) $GLOBALS['T_NOW'];
		}
		public static function t( $name ) {
			return 'wp_' . $name;
		}
		public static function all( $sql, $args = [] ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'all', 'sql' => $sql, 'args' => $args ];
			if ( false !== strpos( $sql, 'wp_aq_meets' ) ) {
				return $GLOBALS['T_MEET_ROWS'];
			}
			if ( false !== strpos( $sql, 'wp_aq_grants' ) ) {
				return $GLOBALS['T_GRANT_ROWS'];
			}
			if ( false !== strpos( $sql, 'wp_aq_challenges' ) ) {
				return $GLOBALS['T_CHALLENGE_ROWS'];
			}
			return [];
		}
		public static function one( $sql, $args = [] ) {
			$GLOBALS['T_QUERIES'][] = [ 'fn' => 'one', 'sql' => $sql, 'args' => $args ];
			$id = (int) ( $args[0] ?? 0 );
			return $GLOBALS['T_MEET_ONE'][ $id ] ?? null;
		}
	}

	final class Meetings {
		const ICS_PAST_S   = 2592000;
		const ICS_FUTURE_S = 15552000;

		public static function tick() {
			$GLOBALS['T_MEET_TICKS']++;
		}
		public static function cal_key( $uid ) {
			return substr( hash( 'sha256', 'cal-key-' . (int) $uid ), 0, 32 );
		}
		public static function cal( $req ) {
			return $GLOBALS['T_MEET_CAL'];
		}
		public static function gcal_url( $m ) {
			$id = (int) ( $m['id'] ?? 0 );
			$GLOBALS['T_MEET_GCAL_IDS'][] = $id;
			return 'https://calendar.google.com/calendar/render?meet_stub=' . $id;
		}
		public static function vevent( $row ) {
			return [
				'BEGIN:VEVENT',
				'UID:artameet-' . (int) $row['id'] . '@artaquest.org',
				'SUMMARY:Delegated:' . (string) $row['title'],
				'END:VEVENT',
			];
		}
	}

	final class Extra {
		const CLAIM_ACTIVE = "('claimed','submitted','verified')";

		public static function ics_esc( $s ) {
			return str_replace( [ "\\", "\r\n", "\r", "\n", ',', ';' ], [ "\\\\", '\\n', '\\n', '\\n', '\\,', '\\;' ], (string) $s );
		}
		public static function ics_fold( $line ) {
			if ( strlen( $line ) <= 75 ) {
				return $line;
			}
			$out = substr( $line, 0, 75 );
			$rem = substr( $line, 75 );
			while ( strlen( $rem ) > 0 ) {
				$out .= "\r\n " . substr( $rem, 0, 74 );
				$rem  = substr( $rem, 74 );
			}
			return $out;
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Calendar.php';

	use AQ\Calendar;
	use AQ\Meetings;

	$passes = 0;
	$fails  = 0;
	$ok     = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	$reset = static function () {
		$GLOBALS['T_HOME_URL']       = 'https://artaquest.com';
		$GLOBALS['T_UID']            = 42;
		$GLOBALS['T_NOW']            = 1770000000;
		$GLOBALS['T_MEET_TICKS']     = 0;
		$GLOBALS['T_MEET_GCAL_IDS']  = [];
		$GLOBALS['T_MEET_CAL']       = [ 'rev' => 2, 'ics' => 'https://artaquest.com/meet.ics?u=42&k=stub' ];
		$GLOBALS['T_MEET_ROWS']      = [];
		$GLOBALS['T_GRANT_ROWS']     = [];
		$GLOBALS['T_CHALLENGE_ROWS'] = [];
		$GLOBALS['T_MEET_ONE']       = [];
		$GLOBALS['T_QUERIES']        = [];
	};

	$call_private = static function ( $method, ...$args ) {
		$m = new \ReflectionMethod( Calendar::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, ...$args );
	};

	// ── 0. Constants ──────────────────────────────────────────────────────────
	$ok( Calendar::BACK_S === 86400, 'BACK_S is 86400 (1 day)' );
	$ok( Calendar::FORWARD_S === 7776000, 'FORWARD_S is 7776000 (90 days)' );
	$ok( Calendar::SPAN_MAX_S === 34560000, 'SPAN_MAX_S is 34560000 (400 days)' );
	$ok( Calendar::PER_SOURCE === 200, 'PER_SOURCE is 200' );

	// ── 1. Auth gates on agenda() and cal() ───────────────────────────────────
	$reset();
	$GLOBALS['T_UID'] = 0;

	$res = Calendar::agenda( new \FakeReq() );
	$ok(
		$res instanceof \WP_REST_Response
		&& 401 === $res->status
		&& 'auth' === ( $res->data['error'] ?? null )
		&& 0 === $GLOBALS['T_MEET_TICKS']
		&& [] === $GLOBALS['T_QUERIES'],
		'agenda() returns 401 auth when signed out without ticking meetings or querying DB'
	);

	$res_cal = Calendar::cal( new \FakeReq() );
	$ok(
		$res_cal instanceof \WP_REST_Response
		&& 401 === $res_cal->status
		&& 'auth' === ( $res_cal->data['error'] ?? null ),
		'cal() returns 401 auth when signed out'
	);

	// ── 2. agenda() window defaults, inverted bounds, and SPAN_MAX_S cap ──────
	$reset();
	$now = $GLOBALS['T_NOW'];
	$out = Calendar::agenda( new \FakeReq() );
	$ok(
		1 === $GLOBALS['T_MEET_TICKS']
		&& $out['from'] === $now - Calendar::BACK_S
		&& $out['to'] === $now + Calendar::FORWARD_S
		&& $out['now'] === $now
		&& 42 === $out['me']
		&& $out['counts'] === [ 'meeting' => 0, 'grant' => 0, 'challenge' => 0 ]
		&& [] === $out['items']
		&& 3 === count( $GLOBALS['T_QUERIES'] ),
		'agenda() defaults from/to around now, ticks meetings, queries all 3 sources'
	);

	// Inverted/equal bounds ($to <= $from) expand to $from + FORWARD_S.
	$reset();
	$out_inv = Calendar::agenda( new \FakeReq( [ 'from' => 1770000000, 'to' => 1769990000 ] ) );
	$ok(
		1770000000 === $out_inv['from']
		&& 1770000000 + Calendar::FORWARD_S === $out_inv['to'],
		'agenda() resets to = from + FORWARD_S when to <= from'
	);

	// Excessive span is clamped to from + SPAN_MAX_S.
	$reset();
	$out_cap = Calendar::agenda( new \FakeReq( [ 'from' => 1770000000, 'to' => 1999999999 ] ) );
	$ok(
		1770000000 === $out_cap['from']
		&& 1770000000 + Calendar::SPAN_MAX_S === $out_cap['to'],
		'agenda() clamps span to SPAN_MAX_S'
	);

	// ── 3. Multi-source collection, normalization, filtering, and tie-breaks ──
	$reset();
	$from    = strtotime( '2026-03-01 00:00:00 UTC' );
	$to      = strtotime( '2026-03-31 23:59:59 UTC' );
	$tie_ts  = strtotime( '2026-03-10 00:00:00 UTC' );

	$GLOBALS['T_MEET_ROWS'] = [
		[
			'id'       => 10,
			'title'    => 'Design Sync',
			'start_ts' => $tie_ts,
			'end_ts'   => $tie_ts + 3600,
			'agenda'   => "  Review spec  \n",
			'status'   => 'scheduled',
			'seq'      => 2,
			'updated'  => 1770000100,
			'created'  => 1770000050,
		],
		[
			'id'       => 5,
			'title'    => 'Cancelled Call',
			'start_ts' => $tie_ts,
			'end_ts'   => $tie_ts + 1800,
			'agenda'   => '',
			'status'   => 'cancelled',
			'seq'      => 3,
			'updated'  => 0,
			'created'  => 0,
		],
	];

	$GLOBALS['T_GRANT_ROWS'] = [
		[
			'id'         => 7,
			'slug'       => 'open-science_2026!!',
			'title'      => 'Open Science Fund',
			'funder'     => 'NSF',
			'url'        => 'https://example.org/grant',
			'deadline'   => '2026-03-10',
			'summary'    => '  Core research support  ',
			'updated_ts' => 1770000200,
		],
		[
			'id'         => 8,
			'slug'       => 'rolling-grant',
			'title'      => 'Rolling Grant',
			'funder'     => 'Acme',
			'url'        => '',
			'deadline'   => 'rolling',
			'summary'    => 'No date',
			'updated_ts' => 0,
		],
		[
			'id'         => 9,
			'slug'       => 'too-early',
			'title'      => 'Expired Before Window',
			'funder'     => 'Old',
			'url'        => '',
			'deadline'   => '2026-02-28',
			'summary'    => '',
			'updated_ts' => 0,
		],
		[
			'id'         => 11,
			'slug'       => 'url-only-grant',
			'title'      => 'URL Only',
			'funder'     => 'FunderX',
			'url'        => 'https://example.org/only',
			'deadline'   => '2026-03-20',
			'summary'    => '   ',
			'updated_ts' => 0,
		],
	];

	$GLOBALS['T_CHALLENGE_ROWS'] = [
		[
			'id'         => 3,
			'kind'       => 'essay',
			'title'      => 'Spring Essay',
			'season_key' => $tie_ts,
			'status'     => 'open',
			'created'    => 1770000010,
			'owner_uid'  => 1,
		],
		[
			'id'         => 2,
			'kind'       => 'essay',
			'title'      => 'Settled Challenge',
			'season_key' => $tie_ts,
			'status'     => 'settled',
			'created'    => 0,
			'owner_uid'  => 1,
		],
		[
			'id'         => 99,
			'kind'       => 'essay',
			'title'      => 'Invalid Zero Key',
			'season_key' => 0,
			'status'     => 'open',
			'created'    => 0,
			'owner_uid'  => 1,
		],
	];

	$agenda = Calendar::agenda( new \FakeReq( [ 'from' => $from, 'to' => $to ] ) );
	$keys   = array_column( $agenda['items'], 'key' );

	// At $tie_ts, sort order is (start_ts, kind, id): challenge:2, challenge:3, grant:7, meeting:5, meeting:10; then grant:11.
	$ok(
		$keys === [ 'challenge:2', 'challenge:3', 'grant:7', 'meeting:5', 'meeting:10', 'grant:11' ],
		'agenda() merges all 3 sources and tie-breaks deterministically by (start_ts, kind, id)'
	);
	$ok(
		$agenda['counts'] === [ 'meeting' => 2, 'grant' => 2, 'challenge' => 2 ],
		'agenda() counts reflect filtered items per kind (skipping rolling, out-of-window, zero season_key)'
	);

	$by_key = [];
	foreach ( $agenda['items'] as $it ) {
		$by_key[ $it['key'] ] = $it;
	}

	// Verify meeting item fields & delegation.
	$m10 = $by_key['meeting:10'];
	$m5  = $by_key['meeting:5'];
	$ok(
		'confirmed' === $m10['status']
		&& 'Review spec' === $m10['detail']
		&& '/meet/10' === $m10['url']
		&& false === $m10['all_day']
		&& 2 === $m10['seq']
		&& 1770000100 === $m10['stamp_ts']
		&& 'artameet-10' === $m10['uid_tag']
		&& 'https://calendar.google.com/calendar/render?meet_stub=10' === $m10['gcal_url'],
		'meeting item maps confirmed fields, trims agenda, and delegates gcal_url to Meetings::gcal_url'
	);
	$ok(
		'cancelled' === $m5['status']
		&& $tie_ts === $m5['stamp_ts']
		&& 'artameet-5' === $m5['uid_tag'],
		'cancelled meeting sets status=cancelled and falls back stamp_ts to start_ts when updated/created are 0'
	);

	// Verify grant item fields & SQL args.
	$g7  = $by_key['grant:7'];
	$g11 = $by_key['grant:11'];
	$ok(
		true === $g7['all_day']
		&& $g7['end_ts'] === $g7['start_ts'] + 86400
		&& 'Grant deadline: Open Science Fund (NSF)' === $g7['title']
		&& '/sponsors' === $g7['url']
		&& "Core research support\nhttps://example.org/grant" === $g7['detail']
		&& 'grant-open-science2026' === $g7['uid_tag']
		&& 1770000200 === $g7['stamp_ts'],
		'grant item formats title/detail/all-day exclusive end and strips unsafe chars from uid_tag slug'
	);
	$ok(
		'https://example.org/only' === $g11['detail']
		&& $g11['start_ts'] === $g11['stamp_ts'],
		'grant item with empty summary uses bare URL as detail and falls back stamp_ts to start_ts'
	);
	$grant_q = $GLOBALS['T_QUERIES'][1];
	$ok(
		false !== strpos( $grant_q['sql'], "('claimed','submitted','verified')" )
		&& '2026-03-01' === $grant_q['args'][1]
		&& '2026-03-31' === $grant_q['args'][2]
		&& Calendar::PER_SOURCE === $grant_q['args'][3],
		'grant SQL filters by Extra::CLAIM_ACTIVE, UTC Y-m-d window bounds, and PER_SOURCE limit'
	);

	// Verify challenge item fields.
	$c2 = $by_key['challenge:2'];
	$c3 = $by_key['challenge:3'];
	$ok(
		false === $c3['all_day']
		&& $c3['end_ts'] === $tie_ts + 900
		&& 'Challenge closes: Spring Essay' === $c3['title']
		&& '/challenges' === $c3['url']
		&& 'The most-hearted entry takes the pool at this moment.' === $c3['detail']
		&& 'artachallenge-3' === $c3['uid_tag']
		&& 1770000010 === $c3['stamp_ts'],
		'open challenge item uses +900s nominal end, open detail copy, and artachallenge-<id> uid_tag'
	);
	$ok(
		'The most-hearted entry takes the pool at this moment. This one has been settled.' === $c2['detail']
		&& $tie_ts === $c2['stamp_ts'],
		'settled challenge appends settled note and falls back stamp_ts to start_ts'
	);

	// ── 4. cal() subscription URLs ────────────────────────────────────────────
	$reset();
	$cal = Calendar::cal( new \FakeReq() );
	$expected_key = Meetings::cal_key( 42 );
	$expected_ics = 'https://artaquest.com/calendar.ics?u=42&k=' . $expected_key;
	$ok(
		true === $cal['ok']
		&& $expected_ics === $cal['url']
		&& $expected_ics === $cal['ics']
		&& 'webcal://artaquest.com/calendar.ics?u=42&k=' . $expected_key === $cal['webcal']
		&& 2 === $cal['rev']
		&& 'https://artaquest.com/meet.ics?u=42&k=stub' === $cal['meet'],
		'cal() returns signed ics/url/webcal plus rev and meet feed from Meetings::cal()'
	);

	// HTTP home_url also converts to webcal://; non-array Meetings::cal() falls back cleanly.
	$reset();
	$GLOBALS['T_HOME_URL'] = 'http://local.test';
	$GLOBALS['T_MEET_CAL'] = new \WP_REST_Response( [ 'error' => 'oops' ], 500 );
	$cal_http = Calendar::cal( new \FakeReq() );
	$ok(
		0 === strpos( $cal_http['webcal'], 'webcal://local.test/calendar.ics?u=42&k=' )
		&& 1 === $cal_http['rev']
		&& '' === $cal_http['meet'],
		'cal() converts http:// to webcal:// and defaults rev=1, meet="" when Meetings::cal() is non-array'
	);

	// ── 5. day_start() private helper ─────────────────────────────────────────
	$ok(
		$call_private( 'day_start', '2026-06-15' ) === strtotime( '2026-06-15 00:00:00 UTC' ),
		'day_start() parses valid YYYY-MM-DD as UTC midnight'
	);
	foreach ( [ '', 'rolling', '2026/06/15', '2026-6-5', '2026-06-15T00:00:00Z' ] as $bad_date ) {
		$ok( 0 === $call_private( 'day_start', $bad_date ), "day_start() returns 0 for invalid date '$bad_date'" );
	}

	// ── 6. vevent() RFC 5545 output & meeting delegation ──────────────────────
	$reset();
	// 6a. All-day confirmed event (grant)
	$grant_vevent = $call_private( 'vevent', $g7 );
	$gv_text      = implode( "\r\n", $grant_vevent );
	$ok(
		'BEGIN:VEVENT' === $grant_vevent[0]
		&& 'END:VEVENT' === $grant_vevent[ count( $grant_vevent ) - 1 ]
		&& in_array( 'DTSTART;VALUE=DATE:20260310', $grant_vevent, true )
		&& in_array( 'DTEND;VALUE=DATE:20260311', $grant_vevent, true )
		&& in_array( 'STATUS:CONFIRMED', $grant_vevent, true )
		&& in_array( 'UID:grant-open-science2026@artaquest.org', $grant_vevent, true )
		&& in_array( 'ORGANIZER;CN=ArtaQuest:mailto:support@artaquest.org', $grant_vevent, true )
		&& false !== strpos( $gv_text, 'TRIGGER:-P7D' )
		&& false !== strpos( $gv_text, 'TRIGGER:-P1D' )
		&& false === strpos( $gv_text, 'TRIGGER:-PT30M' ),
		'vevent() emits VALUE=DATE exclusive bounds and -P7D/-P1D alarms for all-day confirmed events'
	);

	// 6b. Timed confirmed event (challenge)
	$chal_vevent = $call_private( 'vevent', $c3 );
	$cv_text     = implode( "\r\n", $chal_vevent );
	$ok(
		in_array( 'DTSTART:20260310T000000Z', $chal_vevent, true )
		&& in_array( 'DTEND:20260310T001500Z', $chal_vevent, true )
		&& in_array( 'STATUS:CONFIRMED', $chal_vevent, true )
		&& false !== strpos( $cv_text, 'TRIGGER:-P1D' )
		&& false !== strpos( $cv_text, 'TRIGGER:-PT30M' )
		&& false === strpos( $cv_text, 'TRIGGER:-P7D' ),
		'vevent() emits UTC DATE-TIME bounds and -P1D/-PT30M alarms for timed confirmed events'
	);

	// 6c. Cancelled meeting fallback (Data::one returns null -> Calendar renders cancelled VEVENT with no VALARMs)
	$canc_vevent = $call_private( 'vevent', $m5 );
	$canc_text   = implode( "\r\n", $canc_vevent );
	$ok(
		in_array( 'STATUS:CANCELLED', $canc_vevent, true )
		&& in_array( 'SUMMARY:Cancelled: Cancelled Call', $canc_vevent, true )
		&& in_array( 'SEQUENCE:3', $canc_vevent, true )
		&& false === strpos( $canc_text, 'BEGIN:VALARM' )
		&& false !== strpos( $canc_text, 'DESCRIPTION:Open: https://artaquest.com/meet/5' ),
		'vevent() prefixes Cancelled:, omits VALARMs, and omits leading blank line when detail is empty'
	);

	// 6d. Meeting delegation to Meetings::vevent() when Data::one finds the row
	$GLOBALS['T_MEET_ONE'][10] = [ 'id' => 10, 'title' => 'Design Sync' ];
	$del_vevent = $call_private( 'vevent', $m10 );
	$ok(
		in_array( 'SUMMARY:Delegated:Design Sync', $del_vevent, true ),
		'vevent() delegates meeting items to Meetings::vevent() when row exists'
	);

	// 6e. Escaping commas/semicolons/newlines in SUMMARY and DESCRIPTION
	$esc_item = [
		'kind'     => 'challenge',
		'id'       => 55,
		'title'    => 'Alpha, Beta; Gamma',
		'start_ts' => $tie_ts,
		'end_ts'   => $tie_ts + 900,
		'all_day'  => false,
		'url'      => '/challenges',
		'detail'   => "Line 1, with; punctuation\nLine 2",
		'status'   => 'confirmed',
		'seq'      => 0,
		'stamp_ts' => $tie_ts,
		'uid_tag'  => 'artachallenge-55',
	];
	$esc_text = implode( "\r\n", $call_private( 'vevent', $esc_item ) );
	$ok(
		false !== strpos( $esc_text, 'SUMMARY:Alpha\\, Beta\\; Gamma' )
		&& false !== strpos( $esc_text, 'Line 1\\, with\\; punctuation\\nLine 2' ),
		'vevent() escapes RFC 5545 commas, semicolons, and newlines via Extra::ics_esc()'
	);

	// ── 7. gcal_url() ─────────────────────────────────────────────────────────
	$reset();
	$ok( '' === Calendar::gcal_url( [ 'start_ts' => 0 ] ), 'gcal_url() returns empty string when start_ts <= 0' );
	$ok( '' === Calendar::gcal_url( [ 'start_ts' => -5 ] ), 'gcal_url() returns empty string when start_ts < 0' );

	// Timed event with valid end_ts
	$url_timed = Calendar::gcal_url( [
		'title'    => 'Challenge closes: Demo',
		'start_ts' => strtotime( '2026-04-01 12:00:00 UTC' ),
		'end_ts'   => strtotime( '2026-04-01 13:30:00 UTC' ),
		'all_day'  => false,
		'detail'   => '  Bring notes  ',
		'url'      => '/challenges',
	] );
	parse_str( (string) parse_url( $url_timed, PHP_URL_QUERY ), $q_timed );
	$ok(
		0 === strpos( $url_timed, 'https://calendar.google.com/calendar/render?' )
		&& 'TEMPLATE' === ( $q_timed['action'] ?? null )
		&& 'Challenge closes: Demo' === ( $q_timed['text'] ?? null )
		&& '20260401T120000Z/20260401T133000Z' === ( $q_timed['dates'] ?? null )
		&& "Bring notes\n\nhttps://artaquest.com/challenges" === ( $q_timed['details'] ?? null )
		&& 'https://artaquest.com/challenges' === ( $q_timed['location'] ?? null ),
		'gcal_url() builds UTC TEMPLATE link for timed events with details and location'
	);

	// Timed event with end_ts <= start_ts defaults to +900s
	$url_timed_def = Calendar::gcal_url( [
		'title'    => 'Instant',
		'start_ts' => strtotime( '2026-04-01 12:00:00 UTC' ),
		'end_ts'   => strtotime( '2026-04-01 12:00:00 UTC' ),
		'all_day'  => false,
		'detail'   => 'Just text',
		'url'      => '',
	] );
	parse_str( (string) parse_url( $url_timed_def, PHP_URL_QUERY ), $q_timed_def );
	$ok(
		'20260401T120000Z/20260401T121500Z' === ( $q_timed_def['dates'] ?? null )
		&& 'Just text' === ( $q_timed_def['details'] ?? null )
		&& '' === ( $q_timed_def['location'] ?? null ),
		'gcal_url() defaults timed end_ts to +900s when end <= start and omits link when url is empty'
	);

	// All-day event with missing/equal end_ts defaults to +86400s (exclusive next day)
	$url_allday = Calendar::gcal_url( [
		'title'    => 'Grant deadline',
		'start_ts' => strtotime( '2026-04-01 00:00:00 UTC' ),
		'end_ts'   => 0,
		'all_day'  => true,
		'detail'   => 'Apply',
		'url'      => '/sponsors',
	] );
	parse_str( (string) parse_url( $url_allday, PHP_URL_QUERY ), $q_allday );
	$ok(
		'20260401/20260402' === ( $q_allday['dates'] ?? null )
		&& 'https://artaquest.com/sponsors' === ( $q_allday['location'] ?? null ),
		'gcal_url() emits YYYYMMDD/YYYYMMDD exclusive dates and +86400s default for all-day events'
	);

	$total = $passes + $fails;
	if ( $fails > 0 ) {
		echo "FAIL: $fails/$total assertions failed\n";
		exit( 1 );
	}
	echo "OK: $passes/$total assertions passed\n";
	exit( 0 );
}
