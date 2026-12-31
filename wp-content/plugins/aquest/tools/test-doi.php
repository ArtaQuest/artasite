<?php
/**
 * Standalone unit tests for AQ\Doi (/d/p, /d/a, /d/n short-link builders and maybe_redirect()).
 *
 *   php wp-content/plugins/aquest/tools/test-doi.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	class Data {
		/** @var array<int, array{sql: string, params: array}> */
		public static $queries = [];

		/** @var array<string, array|null> Map of "table:id" => row or null */
		public static $rows = [];

		/** @var array<int, string> Captured AQ\header() calls */
		public static $headers = [];

		/** @var array<int, array{tag: string, cb: mixed}> Captured add_filter() calls */
		public static $filters = [];

		public static function reset() {
			self::$queries = [];
			self::$rows    = [];
			self::$headers = [];
			self::$filters = [];
		}

		public static function t( $name ) {
			return 'wp_' . $name;
		}

		public static function one( $sql, $params = [] ) {
			self::$queries[] = [
				'sql'    => $sql,
				'params' => $params,
			];
			if ( preg_match( '/FROM\s+wp_([a-z0-9_]+)/', $sql, $m ) ) {
				$key = $m[1] . ':' . (int) ( $params[0] ?? 0 );
				return self::$rows[ $key ] ?? null;
			}
			return null;
		}
	}

	function header( $hdr, $replace = true, $response_code = 0 ) {
		Data::$headers[] = (string) $hdr;
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	class DoiRedirectIntercepted extends \RuntimeException {
		/** @var string */
		public $kind;
		/** @var string */
		public $location;
		/** @var int */
		public $status;

		public function __construct( $kind, $location, $status ) {
			parent::__construct( "$kind $status $location" );
			$this->kind     = $kind;
			$this->location = $location;
			$this->status   = $status;
		}
	}

	function home_url( $path = '' ) {
		return 'https://artaquest.test' . $path;
	}

	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}

	function wp_redirect( $location, $status = 302 ) {
		throw new DoiRedirectIntercepted( 'wp_redirect', $location, (int) $status );
	}

	function wp_safe_redirect( $location, $status = 302 ) {
		throw new DoiRedirectIntercepted( 'wp_safe_redirect', $location, (int) $status );
	}

	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		\AQ\Data::$filters[] = [
			'tag' => (string) $tag,
			'cb'  => $cb,
		];
	}

	require_once dirname( __DIR__ ) . '/src/Doi.php';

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

	$run_redirect = static function ( $uri, array $rows = [] ) {
		\AQ\Data::reset();
		\AQ\Data::$rows = $rows;
		if ( $uri === null ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $uri;
		}
		try {
			\AQ\Doi::maybe_redirect();
			return null;
		} catch ( \DoiRedirectIntercepted $e ) {
			return $e;
		}
	};

	// ── 1. Short-link builders ────────────────────────────────────────────────
	$ok( \AQ\Doi::paper_link( 24 ) === 'https://artaquest.test/d/p24', 'paper_link(24) builds /d/p24' );
	$ok( \AQ\Doi::demo_link( 7 ) === 'https://artaquest.test/d/a7', 'demo_link(7) builds /d/a7' );
	$ok( \AQ\Doi::nb_link( 99 ) === 'https://artaquest.test/d/n99', 'nb_link(99) builds /d/n99' );

	$ok( \AQ\Doi::paper_link( '42' ) === 'https://artaquest.test/d/p42', 'paper_link casts numeric string to int' );
	$ok( \AQ\Doi::demo_link( '15abc' ) === 'https://artaquest.test/d/a15', 'demo_link casts leading-digits string to int' );
	$ok( \AQ\Doi::nb_link( 'not-a-number' ) === 'https://artaquest.test/d/n0', 'nb_link casts non-numeric string to 0' );
	$ok( \AQ\Doi::paper_link( 3.9 ) === 'https://artaquest.test/d/p3', 'paper_link truncates float via int cast' );
	$ok( \AQ\Doi::demo_link( 0 ) === 'https://artaquest.test/d/a0', 'demo_link(0) builds /d/a0' );
	$ok( \AQ\Doi::nb_link( null ) === 'https://artaquest.test/d/n0', 'nb_link(null) casts null to 0' );

	// ── 2. Non-matching paths do nothing (no query, no redirect) ──────────────
	$non_matching = [
		'missing REQUEST_URI' => null,
		'empty REQUEST_URI'   => '',
		'root path /'         => '/',
		'other page'          => '/research/papers/',
		'unknown code /d/x1'  => '/d/x1',
		'missing digits /d/p' => '/d/p',
		'11 digits'           => '/d/p12345678901',
		'extra segment'       => '/d/p1/extra',
		'uppercase code'      => '/d/P1',
		'negative id'         => '/d/p-1',
		'prefixed path'       => '/prefix/d/p1',
		'double slash'        => '/d/p1//',
	];
	foreach ( $non_matching as $desc => $uri ) {
		$res = $run_redirect( $uri, [ 'aq_submissions:1' => [ 'doi' => '10.5281/zenodo.1' ] ] );
		$ok(
			$res === null && count( \AQ\Data::$queries ) === 0 && \AQ\Data::$headers === [] && \AQ\Data::$filters === [],
			"maybe_redirect() ignores non-matching path ($desc)"
		);
	}

	// ── 3. Matching p / a / n query the right table and 301 to doi.org ───────
	$res_p = $run_redirect( '/d/p24', [ 'aq_submissions:24' => [ 'doi' => '10.5281/zenodo.123' ] ] );
	$ok(
		$res_p instanceof \DoiRedirectIntercepted
		&& $res_p->kind === 'wp_redirect'
		&& $res_p->status === 301
		&& $res_p->location === 'https://doi.org/10.5281/zenodo.123'
		&& \AQ\Data::$headers === [ 'Cache-Control: public, max-age=86400' ]
		&& count( \AQ\Data::$queries ) === 1
		&& strpos( \AQ\Data::$queries[0]['sql'], 'FROM wp_aq_submissions WHERE id = %d AND doi <>' ) !== false
		&& \AQ\Data::$queries[0]['params'] === [ 24 ],
		'p code queries aq_submissions, sends Cache-Control, and 301s to https://doi.org/10.5281/zenodo.123'
	);

	$res_a = $run_redirect( '/d/a7', [ 'aq_demo_subs:7' => [ 'doi' => '10.5281/zenodo.456' ] ] );
	$ok(
		$res_a instanceof \DoiRedirectIntercepted
		&& $res_a->kind === 'wp_redirect'
		&& $res_a->status === 301
		&& $res_a->location === 'https://doi.org/10.5281/zenodo.456'
		&& \AQ\Data::$headers === [ 'Cache-Control: public, max-age=86400' ]
		&& count( \AQ\Data::$queries ) === 1
		&& strpos( \AQ\Data::$queries[0]['sql'], 'FROM wp_aq_demo_subs WHERE id = %d AND doi <>' ) !== false
		&& \AQ\Data::$queries[0]['params'] === [ 7 ],
		'a code queries aq_demo_subs, sends Cache-Control, and 301s to https://doi.org/10.5281/zenodo.456'
	);

	$res_n = $run_redirect( '/d/n99', [ 'aq_notebooks:99' => [ 'doi' => '10.5281/zenodo.789' ] ] );
	$ok(
		$res_n instanceof \DoiRedirectIntercepted
		&& $res_n->kind === 'wp_redirect'
		&& $res_n->status === 301
		&& $res_n->location === 'https://doi.org/10.5281/zenodo.789'
		&& \AQ\Data::$headers === [ 'Cache-Control: public, max-age=86400' ]
		&& count( \AQ\Data::$queries ) === 1
		&& strpos( \AQ\Data::$queries[0]['sql'], 'FROM wp_aq_notebooks WHERE id = %d AND doi <>' ) !== false
		&& \AQ\Data::$queries[0]['params'] === [ 99 ],
		'n code queries aq_notebooks, sends Cache-Control, and 301s to https://doi.org/10.5281/zenodo.789'
	);

	// Trailing slash and query string still resolve cleanly.
	$res_slash_q = $run_redirect( '/d/p24/?utm_source=citation', [ 'aq_submissions:24' => [ 'doi' => '10.5281/zenodo.123' ] ] );
	$ok(
		$res_slash_q instanceof \DoiRedirectIntercepted
		&& $res_slash_q->status === 301
		&& $res_slash_q->location === 'https://doi.org/10.5281/zenodo.123',
		'trailing slash and query string on /d/p24/?utm_source=citation still 301'
	);

	// Leading zeros and 10-digit upper boundary cast to int cleanly.
	$res_lz = $run_redirect( '/d/p007', [ 'aq_submissions:7' => [ 'doi' => '10.5281/zenodo.7' ] ] );
	$ok(
		$res_lz instanceof \DoiRedirectIntercepted
		&& $res_lz->status === 301
		&& \AQ\Data::$queries[0]['params'] === [ 7 ],
		'leading-zero id /d/p007 queries int 7'
	);

	$res_10d = $run_redirect( '/d/a1234567890', [ 'aq_demo_subs:1234567890' => [ 'doi' => '10.5281/zenodo.10d' ] ] );
	$ok(
		$res_10d instanceof \DoiRedirectIntercepted
		&& $res_10d->status === 301
		&& \AQ\Data::$queries[0]['params'] === [ 1234567890 ],
		'10-digit id boundary /d/a1234567890 matches and redirects'
	);

	// Per-segment rawurlencode keeps slashes intact and encodes spaces, <, >, #, ?, +.
	$res_enc = $run_redirect( '/d/p5', [ 'aq_submissions:5' => [ 'doi' => '10.1000/foo bar<1>' ] ] );
	$ok(
		$res_enc instanceof \DoiRedirectIntercepted
		&& $res_enc->kind === 'wp_redirect'
		&& $res_enc->status === 301
		&& $res_enc->location === 'https://doi.org/10.1000/foo%20bar%3C1%3E',
		'per-segment rawurlencode keeps / and encodes space as %20 and < > as %3C %3E'
	);

	$res_multi = $run_redirect( '/d/n6', [ 'aq_notebooks:6' => [ 'doi' => '10.1000/182/sub#frag?q=a+b' ] ] );
	$ok(
		$res_multi instanceof \DoiRedirectIntercepted
		&& $res_multi->status === 301
		&& $res_multi->location === 'https://doi.org/10.1000/182/sub%23frag%3Fq%3Da%2Bb',
		'per-segment rawurlencode preserves multiple slashes and encodes #, ?, +'
	);

	// ── 4. Missing or empty DOI falls through to WordPress 404 (no redirect) ──
	$expected_no_guess = [
		[
			'tag' => 'do_redirect_guess_404_permalink',
			'cb'  => '__return_false',
		],
	];

	$res_miss_p = $run_redirect( '/d/p404', [] );
	$ok(
		$res_miss_p === null
		&& \AQ\Data::$headers === []
		&& \AQ\Data::$filters === $expected_no_guess
		&& count( \AQ\Data::$queries ) === 1
		&& strpos( \AQ\Data::$queries[0]['sql'], 'FROM wp_aq_submissions ' ) !== false,
		'missing paper row falls through to 404 (no redirect, no Cache-Control, disables 404 permalink guess)'
	);

	$res_empty_a = $run_redirect( '/d/a8', [ 'aq_demo_subs:8' => [ 'doi' => '' ] ] );
	$ok(
		$res_empty_a === null
		&& \AQ\Data::$headers === []
		&& \AQ\Data::$filters === $expected_no_guess
		&& count( \AQ\Data::$queries ) === 1
		&& strpos( \AQ\Data::$queries[0]['sql'], 'FROM wp_aq_demo_subs ' ) !== false,
		'empty demo DOI falls through to 404 (no redirect, no Cache-Control, disables 404 permalink guess)'
	);

	$res_ws_p = $run_redirect( '/d/p9', [ 'aq_submissions:9' => [ 'doi' => '   ' ] ] );
	$ok(
		$res_ws_p === null
		&& \AQ\Data::$headers === []
		&& \AQ\Data::$filters === $expected_no_guess
		&& count( \AQ\Data::$queries ) === 1
		&& strpos( \AQ\Data::$queries[0]['sql'], 'FROM wp_aq_submissions ' ) !== false,
		'whitespace-only paper DOI falls through to 404 (no redirect, no Cache-Control, disables 404 permalink guess)'
	);

	$res_miss_n = $run_redirect( '/d/n404', [] );
	$ok(
		$res_miss_n === null
		&& \AQ\Data::$headers === []
		&& \AQ\Data::$filters === $expected_no_guess
		&& count( \AQ\Data::$queries ) === 1
		&& strpos( \AQ\Data::$queries[0]['sql'], 'FROM wp_aq_notebooks ' ) !== false,
		'missing notebook row falls through to 404 (no redirect, no Cache-Control, disables 404 permalink guess)'
	);

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
