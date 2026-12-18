<?php
/**
 * Standalone unit tests for AQ\Houses (operator Studio "Houses" list, field queue
 * add/remove/unqueue, queue normalisation, and drain()).
 *
 * No WordPress, no database, no network: stubs only the small WP helpers,
 * AQ\Rest, and AQ\Topics over in-memory arrays.
 *
 *   php wp-content/plugins/aquest/tools/test-houses.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	}

	$GLOBALS['T_OPTS']        = [];
	$GLOBALS['T_AUTOLOADS']   = [];
	$GLOBALS['T_WRITES']      = 0;
	$GLOBALS['T_IS_OPERATOR'] = true;
	$GLOBALS['T_LAST_CAP']    = '';
	$GLOBALS['T_DISCIPLINES'] = [];
	$GLOBALS['T_HOUSE_LABEL'] = [];

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTS'] ) ? $GLOBALS['T_OPTS'][ $name ] : $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['T_OPTS'][ $name ]      = $value;
		$GLOBALS['T_AUTOLOADS'][ $name ] = $autoload;
		$GLOBALS['T_WRITES']++;
		return true;
	}

	function current_user_can( $cap ) {
		$GLOBALS['T_LAST_CAP'] = (string) $cap;
		return 'manage_options' === $cap && ! empty( $GLOBALS['T_IS_OPERATOR'] );
	}

	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	function sanitize_text_field( $str ) {
		$str = strip_tags( (string) $str );
		return trim( preg_replace( '/[\r\n\t]+/', ' ', $str ) );
	}

	function wp_json_encode( $data ) {
		return json_encode( $data );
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
		public static function p( $req, $key, $default = '' ) {
			$v = $req ? $req->get_param( $key ) : null;
			return null === $v ? $default : $v;
		}
		public static function err( $code, $msg, $status = 400, $extra = [] ) {
			return new \WP_REST_Response( array_merge( (array) $extra, [ 'error' => $code, 'message' => $msg ] ), $status );
		}
	}

	final class Topics {
		const ALL = [
			'psychology' => [ 'label' => 'Psychology' ],
			'economics'  => [ 'label' => 'Economics' ],
			'arts'       => [ 'label' => 'Arts' ],
			'theology'   => [ 'label' => 'Theology' ],
		];

		public static function disciplines() {
			return $GLOBALS['T_DISCIPLINES'];
		}

		public static function is_valid( $house ) {
			return is_string( $house ) && isset( self::ALL[ $house ] );
		}

		public static function house_label( $house ) {
			$house = (string) $house;
			if ( isset( $GLOBALS['T_HOUSE_LABEL'][ $house ] ) ) {
				return (string) $GLOBALS['T_HOUSE_LABEL'][ $house ];
			}
			return (string) ( self::ALL[ $house ]['label'] ?? '' );
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Houses.php';

	use AQ\Houses;
	use AQ\Topics;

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
		$GLOBALS['T_OPTS']        = [];
		$GLOBALS['T_AUTOLOADS']   = [];
		$GLOBALS['T_WRITES']      = 0;
		$GLOBALS['T_IS_OPERATOR'] = true;
		$GLOBALS['T_LAST_CAP']    = '';
		$GLOBALS['T_DISCIPLINES'] = [];
		$GLOBALS['T_HOUSE_LABEL'] = [];
	};

	$call_queue = static function () {
		$m = new \ReflectionMethod( Houses::class, 'queue' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null );
	};

	// ── 0. Constant ───────────────────────────────────────────────────────────
	$ok( Houses::QUEUE === 'aq_fields_queue', 'QUEUE constant is aq_fields_queue' );

	// ── 1. Non-operator 403 forbidden gate on every REST handler ──────────────
	$reset();
	$seeded = json_encode( [ 'add' => [ 'optics' ], 'remove' => [ 'alchemy' ] ] );
	$GLOBALS['T_OPTS'][ Houses::QUEUE ] = $seeded;
	$GLOBALS['T_IS_OPERATOR']           = false;

	$res_list = Houses::list_rest( new \FakeReq() );
	$ok(
		$res_list instanceof \WP_REST_Response
		&& 403 === $res_list->status
		&& 'forbidden' === ( $res_list->data['error'] ?? null )
		&& 'Operators only' === ( $res_list->data['message'] ?? null )
		&& 'manage_options' === $GLOBALS['T_LAST_CAP']
		&& 0 === $GLOBALS['T_WRITES']
		&& $seeded === $GLOBALS['T_OPTS'][ Houses::QUEUE ],
		'list_rest() returns 403 forbidden for non-operator and changes nothing'
	);

	$res_field = Houses::field_rest( new \FakeReq( [ 'action' => 'add', 'value' => 'acoustics' ] ) );
	$ok(
		$res_field instanceof \WP_REST_Response
		&& 403 === $res_field->status
		&& 'forbidden' === ( $res_field->data['error'] ?? null )
		&& 0 === $GLOBALS['T_WRITES']
		&& $seeded === $GLOBALS['T_OPTS'][ Houses::QUEUE ],
		'field_rest() returns 403 forbidden for non-operator and changes nothing'
	);

	$res_unq = Houses::unqueue_rest( new \FakeReq( [ 'action' => 'add', 'value' => 'optics' ] ) );
	$ok(
		$res_unq instanceof \WP_REST_Response
		&& 403 === $res_unq->status
		&& 'forbidden' === ( $res_unq->data['error'] ?? null )
		&& 0 === $GLOBALS['T_WRITES']
		&& $seeded === $GLOBALS['T_OPTS'][ Houses::QUEUE ],
		'unqueue_rest() returns 403 forbidden for non-operator and changes nothing'
	);

	// ── 2. field_rest(): normalisation, length bounds, action validation, dedup
	$reset();

	// Rejects empty, whitespace, < 2 chars (ASCII and multibyte), > 60 chars (ASCII and multibyte).
	$bad_values = [
		'empty string'        => '',
		'whitespace only'     => "  \t\n  ",
		'1 ASCII char'        => 'a',
		'1 multibyte char'    => 'آ',
		'61 ASCII chars'      => str_repeat( 'a', 61 ),
		'61 multibyte chars'  => str_repeat( 'آ', 61 ),
		'markup stripped <2'  => '<b>x</b>',
	];
	foreach ( $bad_values as $desc => $val ) {
		$writes_before = $GLOBALS['T_WRITES'];
		$r             = Houses::field_rest( new \FakeReq( [ 'action' => 'add', 'value' => $val ] ) );
		$ok(
			$r instanceof \WP_REST_Response
			&& 400 === $r->status
			&& 'bad_input' === ( $r->data['error'] ?? null )
			&& $GLOBALS['T_WRITES'] === $writes_before,
			"field_rest() rejects invalid value ($desc) with 400 bad_input and no write"
		);
	}

	// Rejects actions other than add/remove.
	foreach ( [ '', 'delete', 'update', 'purge', 'add_extra' ] as $bad_action ) {
		$writes_before = $GLOBALS['T_WRITES'];
		$r             = Houses::field_rest( new \FakeReq( [ 'action' => $bad_action, 'value' => 'acoustics' ] ) );
		$ok(
			$r instanceof \WP_REST_Response
			&& 400 === $r->status
			&& 'bad_input' === ( $r->data['error'] ?? null )
			&& $GLOBALS['T_WRITES'] === $writes_before,
			"field_rest() rejects invalid action '$bad_action' with 400 bad_input and no write"
		);
	}

	// Lowercases, collapses internal/surrounding whitespace, appends to 'add', saves autoload=false.
	$r_add1 = Houses::field_rest( new \FakeReq( [ 'action' => 'ADD', 'value' => "  Quantum   Field \t Theory  " ] ) );
	$ok(
		is_array( $r_add1 )
		&& true === ( $r_add1['ok'] ?? null )
		&& [ 'add' => [ 'quantum field theory' ], 'remove' => [] ] === ( $r_add1['queue'] ?? null )
		&& false === ( $GLOBALS['T_AUTOLOADS'][ Houses::QUEUE ] ?? null ),
		'field_rest(ADD) lowercases, collapses whitespace, appends to add, and saves autoload=false'
	);

	// Exact boundary lengths accepted: 2 ASCII, 2 multibyte, 60 ASCII, 60 multibyte (120 UTF-8 bytes).
	$val_2_mb  = 'آآ';
	$val_60_ac = str_repeat( 'b', 60 );
	$val_60_mb = str_repeat( 'آ', 60 );

	$r_b1 = Houses::field_rest( new \FakeReq( [ 'action' => 'add', 'value' => 'AI' ] ) );
	$r_b2 = Houses::field_rest( new \FakeReq( [ 'action' => 'add', 'value' => $val_2_mb ] ) );
	$r_b3 = Houses::field_rest( new \FakeReq( [ 'action' => 'add', 'value' => $val_60_ac ] ) );
	$r_b4 = Houses::field_rest( new \FakeReq( [ 'action' => 'add', 'value' => $val_60_mb ] ) );
	$ok(
		is_array( $r_b1 ) && true === ( $r_b1['ok'] ?? null )
		&& is_array( $r_b2 ) && true === ( $r_b2['ok'] ?? null )
		&& is_array( $r_b3 ) && true === ( $r_b3['ok'] ?? null )
		&& is_array( $r_b4 ) && true === ( $r_b4['ok'] ?? null )
		&& [ 'quantum field theory', 'ai', $val_2_mb, $val_60_ac, $val_60_mb ] === ( $r_b4['queue']['add'] ?? null ),
		'field_rest() accepts exact 2-char and 60-char ASCII and multibyte values (mb_strlen)'
	);

	// Duplicates in the same bucket are removed in the returned queue.
	$r_dup = Houses::field_rest( new \FakeReq( [ 'action' => 'add', 'value' => '  QUANTUM   field theory ' ] ) );
	$ok(
		is_array( $r_dup )
		&& true === ( $r_dup['ok'] ?? null )
		&& [ 'quantum field theory', 'ai', $val_2_mb, $val_60_ac, $val_60_mb ] === ( $r_dup['queue']['add'] ?? null ),
		'field_rest() deduplicates repeated normalised values in returned queue'
	);

	// Appends to 'remove' bucket without altering 'add' bucket, and deduplicates remove too.
	$r_rem1 = Houses::field_rest( new \FakeReq( [ 'action' => 'REMOVE', 'value' => '  Old_Key  ' ] ) );
	$r_rem2 = Houses::field_rest( new \FakeReq( [ 'action' => 'remove', 'value' => 'old_key' ] ) );
	$ok(
		is_array( $r_rem1 ) && is_array( $r_rem2 )
		&& [ 'old_key' ] === ( $r_rem2['queue']['remove'] ?? null )
		&& 5 === count( $r_rem2['queue']['add'] ?? [] ),
		'field_rest(remove) appends to remove bucket, deduplicates, and leaves add untouched'
	);

	// ── 3. unqueue_rest() ─────────────────────────────────────────────────────
	$reset();
	$GLOBALS['T_OPTS'][ Houses::QUEUE ] = json_encode( [
		'add'    => [ 'optics', 'acoustics', 'thermodynamics' ],
		'remove' => [ 'optics', 'alchemy' ],
	] );

	// Removes only matching value from 'add' (case-insensitive + trimmed), leaving 'remove' copy intact.
	$u1 = Houses::unqueue_rest( new \FakeReq( [ 'action' => 'ADD', 'value' => '  OPTICS  ' ] ) );
	$ok(
		is_array( $u1 )
		&& true === ( $u1['ok'] ?? null )
		&& [ 'acoustics', 'thermodynamics' ] === ( $u1['queue']['add'] ?? null )
		&& [ 'optics', 'alchemy' ] === ( $u1['queue']['remove'] ?? null ),
		'unqueue_rest(add) removes only matching item from add and keeps remove bucket intact'
	);

	// Action 'remove' removes only from 'remove' bucket.
	$u2 = Houses::unqueue_rest( new \FakeReq( [ 'action' => 'remove', 'value' => 'optics' ] ) );
	$ok(
		is_array( $u2 )
		&& [ 'acoustics', 'thermodynamics' ] === ( $u2['queue']['add'] ?? null )
		&& [ 'alchemy' ] === ( $u2['queue']['remove'] ?? null ),
		'unqueue_rest(remove) removes only matching item from remove bucket'
	);

	// Anything other than 'add' (e.g. 'other', '') maps to the 'remove' bucket.
	$u3 = Houses::unqueue_rest( new \FakeReq( [ 'action' => 'something_else', 'value' => 'alchemy' ] ) );
	$ok(
		is_array( $u3 )
		&& [ 'acoustics', 'thermodynamics' ] === ( $u3['queue']['add'] ?? null )
		&& [] === ( $u3['queue']['remove'] ?? null ),
		'unqueue_rest() treats any action other than add as remove bucket'
	);

	// Non-matching value leaves queue intact.
	$u4 = Houses::unqueue_rest( new \FakeReq( [ 'action' => 'add', 'value' => 'missing_item' ] ) );
	$ok(
		is_array( $u4 )
		&& true === ( $u4['ok'] ?? null )
		&& [ 'acoustics', 'thermodynamics' ] === ( $u4['queue']['add'] ?? null )
		&& [] === ( $u4['queue']['remove'] ?? null ),
		'unqueue_rest() leaves queue unchanged when value is not present'
	);

	// ── 4. Queue normalisation (private queue() via reflection) ───────────────
	$reset();
	$ok(
		[ 'add' => [], 'remove' => [] ] === $call_queue(),
		'queue() returns empty buckets when option is missing'
	);

	foreach ( [
		'malformed JSON' => '{not valid json',
		'JSON string'    => '"just a string"',
		'JSON int'       => '12345',
		'JSON null'      => 'null',
		'JSON bool'      => 'true',
		'empty string'   => '',
	] as $desc => $stored ) {
		$GLOBALS['T_OPTS'][ Houses::QUEUE ] = $stored;
		$ok(
			[ 'add' => [], 'remove' => [] ] === $call_queue(),
			"queue() returns empty buckets for $desc"
		);
	}

	// Drops empty strings / nulls, coerces scalars to strings, deduplicates, reindexes keys.
	$GLOBALS['T_OPTS'][ Houses::QUEUE ] = json_encode( [
		'add'    => [ '', 'ethics', null, 42, 'ethics', '', 'logic' ],
		'remove' => [ 99, '', 'legacy', 'legacy', false ],
	] );
	$norm = $call_queue();
	$ok(
		[ 'add' => [ 'ethics', '42', 'logic' ], 'remove' => [ '99', 'legacy' ] ] === $norm,
		'queue() drops empty values, converts items to strings, deduplicates, and reindexes'
	);

	// Partial JSON (only 'add' present, scalar 'remove') still normalises both keys cleanly.
	$GLOBALS['T_OPTS'][ Houses::QUEUE ] = json_encode( [ 'add' => 'single_word' ] );
	$ok(
		[ 'add' => [ 'single_word' ], 'remove' => [] ] === $call_queue(),
		'queue() normalises scalar bucket and missing sibling bucket into string arrays'
	);

	// ── 5. drain() ────────────────────────────────────────────────────────────
	$reset();
	$GLOBALS['T_IS_OPERATOR']           = false; // wp-cli context — no logged-in operator required
	$GLOBALS['T_OPTS'][ Houses::QUEUE ] = json_encode( [
		'add'    => [ 'astronomy', '', 'astronomy', 'botany' ],
		'remove' => [ 'old_field' ],
	] );
	$drained = Houses::drain();
	$ok(
		[ 'add' => [ 'astronomy', 'botany' ], 'remove' => [ 'old_field' ] ] === $drained,
		'drain() returns the current normalised queue'
	);
	$ok(
		[ 'add' => [], 'remove' => [] ] === $call_queue()
		&& '{"add":[],"remove":[]}' === ( $GLOBALS['T_OPTS'][ Houses::QUEUE ] ?? null )
		&& false === ( $GLOBALS['T_AUTOLOADS'][ Houses::QUEUE ] ?? null ),
		'drain() stores an empty queue with autoload=false'
	);
	$ok(
		[ 'add' => [], 'remove' => [] ] === Houses::drain(),
		'second drain() returns an empty queue'
	);

	// ── 6. list_rest(): grouping, valid houses only, sorting, defaults, rounding
	$reset();
	$GLOBALS['T_OPTS'][ Houses::QUEUE ] = json_encode( [ 'add' => [ 'semiotics' ], 'remove' => [] ] );
	$GLOBALS['T_HOUSE_LABEL']           = [ 'arts' => 'Visual & Performing Arts' ];
	$GLOBALS['T_DISCIPLINES']           = [
		// Valid house: psychology (intentionally out of score order; tests defaults & rounding)
		[
			'house'   => 'psychology',
			'key'     => 'memory',
			'label'   => 'Memory',
			'pos'     => 'verb', // unknown pos -> defaults to noun
			'score'   => 40,
			'ratio'   => 1.2344,
			'central' => 0,
		],
		[
			'house'   => 'psychology',
			'key'     => 'cognitive',
			'label'   => 'Cognitive',
			'pos'     => 'adj',
			'score'   => 95,
			'ratio'   => 1.66666,
			'central' => 1,
		],
		[
			'house' => 'psychology',
			'key'   => 'minimal',
			// label, pos, score, ratio, central omitted -> defaults tested
		],
		[
			'house'   => 'psychology',
			'key'     => 'clinical',
			'label'   => 'Clinical',
			'pos'     => 'ADJ', // case-sensitive check: only exact 'adj' stays 'adj'
			'score'   => '70',  // numeric string cast to int
			'ratio'   => 2.5,
			'central' => '1',
		],
		// Valid house: arts
		[
			'house'   => 'arts',
			'key'     => 'sculpture',
			'label'   => 'Sculpture',
			'pos'     => 'noun',
			'score'   => 60,
			'ratio'   => 1.8888,
			'central' => 1,
		],
		// Invalid / missing houses — must be skipped
		[ 'house' => 'other', 'key' => 'skip_other', 'label' => 'Other', 'score' => 999 ],
		[ 'house' => 'nonexistent', 'key' => 'skip_bad', 'label' => 'Bad', 'score' => 888 ],
		[ 'key' => 'skip_missing', 'label' => 'Missing', 'score' => 777 ],
	];

	$list = Houses::list_rest( new \FakeReq() );
	$ok(
		is_array( $list )
		&& isset( $list['houses'], $list['queue'] )
		&& [ 'add' => [ 'semiotics' ], 'remove' => [] ] === $list['queue'],
		'list_rest() returns houses array and current normalised queue'
	);

	$house_keys = array_map( static fn( $h ) => $h['key'], $list['houses'] );
	$ok(
		array_keys( Topics::ALL ) === $house_keys,
		'list_rest() includes every Topics::ALL house in order even when empty'
	);

	$by_key = [];
	foreach ( $list['houses'] as $h ) {
		$by_key[ $h['key'] ] = $h;
	}

	// Empty houses present with empty fields array and house_label().
	$ok(
		'Economics' === ( $by_key['economics']['label'] ?? null )
		&& [] === ( $by_key['economics']['fields'] ?? null )
		&& 'Theology' === ( $by_key['theology']['label'] ?? null )
		&& [] === ( $by_key['theology']['fields'] ?? null ),
		'list_rest() keeps empty houses (economics, theology) with empty fields arrays'
	);

	// Custom house_label() used for arts and only valid disciplines included.
	$ok(
		'Visual & Performing Arts' === ( $by_key['arts']['label'] ?? null )
		&& 1 === count( $by_key['arts']['fields'] )
		&& 'sculpture' === $by_key['arts']['fields'][0]['key']
		&& 1.889 === $by_key['arts']['fields'][0]['ratio'],
		'list_rest() uses Topics::house_label() and rounds ratio to 3 decimal places'
	);

	// Psychology fields sorted by score descending, pos defaults to noun, ratio rounded to 3 decimals, rep cast to int.
	$psy = $by_key['psychology']['fields'];
	$ok(
		4 === count( $psy )
		&& [ 'cognitive', 'clinical', 'memory', 'minimal' ] === array_map( static fn( $f ) => $f['key'], $psy ),
		'list_rest() sorts house fields by score descending (95, 70, 40, 0)'
	);
	$ok(
		[
			'key'   => 'cognitive',
			'label' => 'Cognitive',
			'pos'   => 'adj',
			'score' => 95,
			'ratio' => 1.667,
			'rep'   => 1,
		] === $psy[0],
		'list_rest() preserves pos=adj, int score/rep, and rounds 1.66666 -> 1.667'
	);
	$ok(
		[
			'key'   => 'clinical',
			'label' => 'Clinical',
			'pos'   => 'noun',
			'score' => 70,
			'ratio' => 2.5,
			'rep'   => 1,
		] === $psy[1],
		'list_rest() normalises non-adj pos (ADJ) to noun and casts string score/central to int'
	);
	$ok(
		[
			'key'   => 'memory',
			'label' => 'Memory',
			'pos'   => 'noun',
			'score' => 40,
			'ratio' => 1.234,
			'rep'   => 0,
		] === $psy[2],
		'list_rest() defaults unknown pos (verb) to noun and rounds 1.2344 -> 1.234'
	);
	$ok(
		[
			'key'   => 'minimal',
			'label' => '',
			'pos'   => 'noun',
			'score' => 0,
			'ratio' => 0.0,
			'rep'   => 0,
		] === $psy[3],
		'list_rest() applies defaults (label="", pos="noun", score=0, ratio=0.0, rep=0) for omitted fields'
	);

	// Confirm skipped invalid houses never appear anywhere in output.
	$all_field_keys = [];
	foreach ( $list['houses'] as $h ) {
		foreach ( $h['fields'] as $f ) {
			$all_field_keys[] = $f['key'];
		}
	}
	$ok(
		! in_array( 'skip_other', $all_field_keys, true )
		&& ! in_array( 'skip_bad', $all_field_keys, true )
		&& ! in_array( 'skip_missing', $all_field_keys, true ),
		'list_rest() skips disciplines with invalid or missing house keys'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
