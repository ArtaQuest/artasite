<?php
/**
 * Standalone unit tests for AQ\Search:
 *   all() envelope, empty query, throttle, domains filter, limit clamp, cursors,
 *   notebook_card(), and grant_card().
 *
 *   php wp-content/plugins/aquest/tools/test-search.php   (exit 0 pass, 1 fail)
 */
namespace AQ {
	final class Rest {
		public static function p( $req, $key, $default = '' ) {
			return ( is_array( $req ) && array_key_exists( $key, $req ) ) ? $req[ $key ] : $default;
		}
		public static function pint( $req, $key, $default = 0 ) {
			return ( is_array( $req ) && array_key_exists( $key, $req ) ) ? (int) $req[ $key ] : (int) $default;
		}
		public static function throttle( $bucket, $max, $window ) {
			$GLOBALS['T_THROTTLE_CALLS'][] = [
				'bucket' => (string) $bucket,
				'max'    => (int) $max,
				'window' => (int) $window,
			];
			return (bool) $GLOBALS['T_THROTTLED'];
		}
		public static function err( $code, $msg, $status = 400 ) {
			return [
				'error'   => true,
				'code'    => (string) $code,
				'message' => (string) $msg,
				'status'  => (int) $status,
			];
		}
	}

	final class Data {
		public static function search_page( $table, $cols, $q, $where, $params, $cursor, $limit, $select = null ) {
			$GLOBALS['T_SEARCH_CALLS'][] = [
				'table'  => (string) $table,
				'cols'   => $cols,
				'q'      => (string) $q,
				'where'  => (string) $where,
				'params' => $params,
				'cursor' => (int) $cursor,
				'limit'  => (int) $limit,
				'select' => $select,
			];
			return $GLOBALS['T_SEARCH_RESULTS'][ $table ] ?? [ [], null ];
		}
		public static function dec( $json ) {
			if ( is_array( $json ) ) {
				return $json;
			}
			if ( ! is_string( $json ) || '' === $json ) {
				return null;
			}
			$d = json_decode( $json, true );
			return is_array( $d ) ? $d : null;
		}
	}

	final class Doi {
		public static function nb_link( $id ) {
			return 'https://artaquest.test/d/n' . (int) $id;
		}
	}

	final class Notebook {
		public static function author_card( $uid ) {
			return [
				'id'     => (int) $uid,
				'handle' => 'member_' . (int) $uid,
			];
		}
	}

	final class Social {
		public static function thread_card( $row ) {
			return [
				'id'    => (int) ( $row['id'] ?? 0 ),
				'title' => (string) ( $row['title'] ?? '' ),
				'_via'  => 'thread_card',
			];
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_THROTTLED']      = false;
	$GLOBALS['T_THROTTLE_CALLS'] = [];
	$GLOBALS['T_SEARCH_CALLS']   = [];
	$GLOBALS['T_SEARCH_RESULTS'] = [];

	$reset = static function () {
		$GLOBALS['T_THROTTLED']      = false;
		$GLOBALS['T_THROTTLE_CALLS'] = [];
		$GLOBALS['T_SEARCH_CALLS']   = [];
		$GLOBALS['T_SEARCH_RESULTS'] = [];
	};

	require_once dirname( __DIR__ ) . '/src/Search.php';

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

	$all_keys = [ 'notebooks', 'courses', 'topics', 'groups', 'grants', 'discussions', 'causes' ];
	$empty    = [ 'items' => [], 'next' => null ];

	// ── 1. Envelope & empty query ─────────────────────────────────────────────
	$reset();
	$r_empty = \AQ\Search::all( [] );
	$ok( $r_empty['q'] === '', 'empty request echoes empty q' );
	$ok( array_keys( $r_empty['results'] ) === $all_keys, 'empty request has all seven results keys' );
	$all_empty = true;
	foreach ( $all_keys as $k ) {
		if ( $r_empty['results'][ $k ] !== $empty ) {
			$all_empty = false;
		}
	}
	$ok( $all_empty, 'empty request populates every domain with { items: [], next: null }' );
	$ok( count( $GLOBALS['T_SEARCH_CALLS'] ) === 0 && count( $GLOBALS['T_THROTTLE_CALLS'] ) === 0, 'empty request makes no Data or throttle calls' );

	$reset();
	$r_ws = \AQ\Search::all( [ 'q' => "  \t\n  " ] );
	$ok( $r_ws['q'] === '' && array_keys( $r_ws['results'] ) === $all_keys, 'whitespace-only q trims to empty and returns 7-key envelope' );
	$ok( count( $GLOBALS['T_SEARCH_CALLS'] ) === 0 && count( $GLOBALS['T_THROTTLE_CALLS'] ) === 0, 'whitespace-only q makes no Data or throttle calls' );

	// ── 2. Throttle ───────────────────────────────────────────────────────────
	$reset();
	$GLOBALS['T_THROTTLED'] = true;
	$r_lim = \AQ\Search::all( [ 'q' => 'gravity' ] );
	$ok(
		is_array( $r_lim )
			&& ( $r_lim['code'] ?? null ) === 'rate_limited'
			&& ( $r_lim['status'] ?? null ) === 429,
		'throttled request returns 429 rate_limited error'
	);
	$ok(
		count( $GLOBALS['T_THROTTLE_CALLS'] ) === 1
			&& $GLOBALS['T_THROTTLE_CALLS'][0] === [ 'bucket' => 'search', 'max' => 60, 'window' => 60 ],
		'throttle called with bucket=search, max=60, window=60'
	);
	$ok( count( $GLOBALS['T_SEARCH_CALLS'] ) === 0, 'throttled request makes no Data::search_page calls' );

	// ── 3. domains filter & default server domains ────────────────────────────
	$reset();
	$r_def = \AQ\Search::all( [ 'q' => '  gravity  ' ] );
	$ok( $r_def['q'] === 'gravity', 'non-empty q is echoed trimmed' );
	$ok( array_keys( $r_def['results'] ) === $all_keys, 'non-empty search preserves all seven results keys' );
	$tables = array_column( $GLOBALS['T_SEARCH_CALLS'], 'table' );
	$ok( $tables === [ 'aq_notebooks', 'aq_threads', 'aq_grants' ], 'default domains query notebooks, discussions, grants in order' );
	$ok(
		$GLOBALS['T_SEARCH_CALLS'][0]['cols'] === [ 'title', 'slug', 'abstract' ]
			&& $GLOBALS['T_SEARCH_CALLS'][0]['where'] === "status = 'published'"
			&& is_array( $GLOBALS['T_SEARCH_CALLS'][0]['select'] )
			&& $GLOBALS['T_SEARCH_CALLS'][0]['q'] === 'gravity',
		'notebooks query searches title/slug/abstract on published rows with trimmed q'
	);
	$ok(
		$GLOBALS['T_SEARCH_CALLS'][1]['cols'] === [ 'title' ]
			&& $GLOBALS['T_SEARCH_CALLS'][1]['where'] === "status = 'publish'",
		'discussions query searches title on publish rows'
	);
	$ok(
		$GLOBALS['T_SEARCH_CALLS'][2]['cols'] === [ 'title', 'funder', 'summary' ]
			&& $GLOBALS['T_SEARCH_CALLS'][2]['where'] === 'active = 1',
		'grants query searches title/funder/summary on active = 1 rows'
	);

	// Single requested server domain
	$reset();
	$r_grants = \AQ\Search::all( [ 'q' => 'climate', 'domains' => 'grants' ] );
	$ok( array_column( $GLOBALS['T_SEARCH_CALLS'], 'table' ) === [ 'aq_grants' ], 'domains=grants queries only aq_grants' );
	$ok( array_keys( $r_grants['results'] ) === $all_keys && $r_grants['results']['notebooks'] === $empty && $r_grants['results']['discussions'] === $empty, 'unrequested domains stay present and empty' );

	// Mixed whitespace, unknown, and client-side domains
	$reset();
	\AQ\Search::all( [ 'q' => 'orbit', 'domains' => ' notebooks , bogus , topics , courses ' ] );
	$ok( array_column( $GLOBALS['T_SEARCH_CALLS'], 'table' ) === [ 'aq_notebooks' ], 'unknown and client-side domains are ignored; only requested server domain queried' );

	// Only unknown / client-side domains
	$reset();
	$r_none = \AQ\Search::all( [ 'q' => 'orbit', 'domains' => 'courses,topics,unknown' ] );
	$ok( count( $GLOBALS['T_SEARCH_CALLS'] ) === 0 && array_keys( $r_none['results'] ) === $all_keys, 'only unknown/client-side domains queries no tables and returns 7-key envelope' );

	// ── 4. limit clamp & per-domain cursors ───────────────────────────────────
	$reset();
	\AQ\Search::all( [ 'q' => 'test', 'domains' => 'grants' ] );
	$ok( $GLOBALS['T_SEARCH_CALLS'][0]['limit'] === 8, 'default limit is 8' );

	$reset();
	\AQ\Search::all( [ 'q' => 'test', 'domains' => 'grants', 'limit' => 0 ] );
	$ok( $GLOBALS['T_SEARCH_CALLS'][0]['limit'] === 1, 'limit 0 clamps to 1' );

	$reset();
	\AQ\Search::all( [ 'q' => 'test', 'domains' => 'grants', 'limit' => -10 ] );
	$ok( $GLOBALS['T_SEARCH_CALLS'][0]['limit'] === 1, 'negative limit clamps to 1' );

	$reset();
	\AQ\Search::all( [ 'q' => 'test', 'domains' => 'grants', 'limit' => 100 ] );
	$ok( $GLOBALS['T_SEARCH_CALLS'][0]['limit'] === 24, 'limit 100 clamps to 24' );

	$reset();
	\AQ\Search::all( [ 'q' => 'test', 'domains' => 'grants', 'limit' => 15 ] );
	$ok( $GLOBALS['T_SEARCH_CALLS'][0]['limit'] === 15, 'in-range limit 15 passes through unchanged' );

	$reset();
	$GLOBALS['T_SEARCH_RESULTS']['aq_notebooks'] = [
		[
			[
				'id'           => '5',
				'kind'         => 'paper',
				'slug'         => 'alpha',
				'title'        => 'Alpha',
				'abstract'     => 'Short',
				'thumb'        => '/t.png',
				'hearts'       => '2',
				'comments'     => '1',
				'view_count'   => '9',
				'doi'          => '10.5281/zenodo.5',
				'author_id'    => '11',
				'kg_owner'     => 'ada',
				'kg_facts'     => '{"author":"Ada"}',
				'kg_url'       => 'https://kaggle.com/ada/alpha',
				'published_at' => '1700000000',
			],
		],
		50,
	];
	$GLOBALS['T_SEARCH_RESULTS']['aq_threads'] = [
		[ [ 'id' => '8', 'title' => 'Thread Eight' ] ],
		80,
	];
	$GLOBALS['T_SEARCH_RESULTS']['aq_grants'] = [
		[
			[
				'id'             => '3',
				'slug'           => 'nsf-3',
				'title'          => 'NSF Grant',
				'funder'         => 'NSF',
				'url'            => 'https://nsf.example/3',
				'country'        => 'US',
				'category'       => 'science',
				'amount_display' => '$50k',
				'amount_cad'     => '68000',
				'deadline'       => '2027-01-15',
				'deadline_type'  => 'fixed',
				'estimated'      => '1',
				'fit'            => '92',
				'summary'        => 'Funding for research.',
			],
		],
		30,
	];
	$r_cur = \AQ\Search::all( [
		'q'                  => 'alpha',
		'cursor_notebooks'   => 42,
		'cursor_discussions' => 17,
		'cursor_grants'      => 9,
	] );
	$ok(
		$GLOBALS['T_SEARCH_CALLS'][0]['cursor'] === 42
			&& $GLOBALS['T_SEARCH_CALLS'][1]['cursor'] === 17
			&& $GLOBALS['T_SEARCH_CALLS'][2]['cursor'] === 9,
		'per-domain cursors pass through to Data::search_page'
	);
	$ok(
		$r_cur['results']['notebooks']['next'] === 50
			&& $r_cur['results']['discussions']['next'] === 80
			&& $r_cur['results']['grants']['next'] === 30,
		'per-domain next cursors propagate to response envelope'
	);
	$ok(
		count( $r_cur['results']['notebooks']['items'] ) === 1
			&& $r_cur['results']['notebooks']['items'][0]['doi_link'] === 'https://artaquest.test/d/n5'
			&& count( $r_cur['results']['discussions']['items'] ) === 1
			&& $r_cur['results']['discussions']['items'][0]['_via'] === 'thread_card'
			&& count( $r_cur['results']['grants']['items'] ) === 1
			&& $r_cur['results']['grants']['items'][0]['estimated'] === true,
		'all() shapes rows via notebook_card, Social::thread_card, and grant_card'
	);

	// ── 5. notebook_card() ────────────────────────────────────────────────────
	$mb_abstract = str_repeat( 'é', 310 );
	$nb_with_doi = \AQ\Search::notebook_card( [
		'id'           => '42',
		'kind'         => 'notebook',
		'slug'         => 'wave-sim',
		'title'        => 'Wave Simulation',
		'abstract'     => $mb_abstract,
		'thumb'        => '/img/42.webp',
		'hearts'       => '19',
		'comments'     => '4',
		'view_count'   => '305',
		'doi'          => '10.5281/zenodo.99999',
		'author_id'    => '7',
		'kg_owner'     => 'euler',
		'kg_facts'     => '{"author":"Leonhard Euler","votes":12}',
		'kg_url'       => 'https://www.kaggle.com/code/euler/wave-sim',
		'published_at' => '1700001234',
	] );
	$ok(
		$nb_with_doi['id'] === 42
			&& $nb_with_doi['hearts'] === 19
			&& $nb_with_doi['comments'] === 4
			&& $nb_with_doi['views'] === 305
			&& $nb_with_doi['published_at'] === 1700001234,
		'notebook_card() casts id, hearts, comments, views, and published_at to int'
	);
	$ok(
		mb_strlen( $nb_with_doi['abstract'] ) === 280
			&& $nb_with_doi['abstract'] === str_repeat( 'é', 280 ),
		'notebook_card() cuts abstract to 280 multibyte characters safely'
	);
	$ok(
		$nb_with_doi['doi_link'] === \AQ\Doi::nb_link( 42 )
			&& false === strpos( $nb_with_doi['doi_link'], 'zenodo' ),
		'notebook_card() emits Doi::nb_link(id) when doi is set (never provider URL)'
	);
	$ok(
		$nb_with_doi['kaggle'] === [
			'owner'  => 'euler',
			'author' => 'Leonhard Euler',
			'url'    => 'https://www.kaggle.com/code/euler/wave-sim',
		],
		'notebook_card() extracts kaggle author from kg_facts JSON'
	);
	$ok(
		$nb_with_doi['author'] === [ 'id' => 7, 'handle' => 'member_7' ],
		'notebook_card() delegates author to Notebook::author_card()'
	);

	$nb_no_doi = \AQ\Search::notebook_card( [
		'id'           => 9,
		'kind'         => 'notebook',
		'slug'         => 'no-doi',
		'title'        => 'No DOI',
		'hearts'       => 0,
		'doi'          => '',
		'author_id'    => 3,
		'kg_facts'     => 'not-json',
		'published_at' => 1700000000,
	] );
	$ok( $nb_no_doi['doi_link'] === '', 'notebook_card() returns empty doi_link when doi is empty' );
	$ok(
		$nb_no_doi['abstract'] === ''
			&& $nb_no_doi['thumb'] === ''
			&& $nb_no_doi['comments'] === 0
			&& $nb_no_doi['views'] === 0
			&& $nb_no_doi['kaggle']['author'] === '',
		'notebook_card() defaults missing optional fields and invalid kg_facts cleanly'
	);

	// ── 6. grant_card() ───────────────────────────────────────────────────────
	$g_est = \AQ\Search::grant_card( [
		'id'             => '12',
		'slug'           => 'erc-starting',
		'title'          => 'ERC Starting Grant',
		'funder'         => 'ERC',
		'url'            => 'https://erc.example/starting',
		'country'        => 'EU',
		'category'       => 'frontier',
		'amount_display' => '€1.5M',
		'amount_cad'     => '2200000',
		'deadline'       => '2027-10-15',
		'deadline_type'  => 'annual',
		'estimated'      => '1',
		'fit'            => '88',
		'summary'        => 'Early-career investigators.',
	] );
	$ok(
		$g_est['id'] === 12
			&& $g_est['amount_cad'] === 2200000
			&& $g_est['fit'] === 88
			&& $g_est['estimated'] === true
			&& $g_est['slug'] === 'erc-starting'
			&& $g_est['funder'] === 'ERC'
			&& $g_est['summary'] === 'Early-career investigators.',
		'grant_card() casts int/string fields and sets estimated=true for truthy value'
	);

	$g_exact = \AQ\Search::grant_card( [
		'id'             => 13,
		'slug'           => 'exact-grant',
		'title'          => 'Exact Grant',
		'funder'         => 'NSERC',
		'url'            => 'https://nserc.example/13',
		'country'        => 'CA',
		'category'       => 'discovery',
		'amount_display' => '$40k',
		'amount_cad'     => 40000,
		'deadline'       => '2027-11-01',
		'deadline_type'  => 'fixed',
		'estimated'      => '0',
		'fit'            => 75,
		'summary'        => 'Known deadline.',
	] );
	$ok( $g_exact['estimated'] === false, 'grant_card() sets estimated=false for "0"' );

	$g_missing_est = $g_exact;
	unset( $g_missing_est['estimated'] );
	$ok( \AQ\Search::grant_card( $g_missing_est )['estimated'] === false, 'grant_card() sets estimated=false when key is absent' );

	echo $fails ? "✗ $fails FAILED ($passes passed)\n" : "✓ $passes/$passes passed\n";
	exit( $fails ? 1 : 0 );
}
