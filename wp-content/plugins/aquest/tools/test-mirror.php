<?php
/**
 * Standalone unit tests for AQ\Mirror (notebook mirror path, raw/Colab/Kaggle URLs,
 * and cached HEAD probe with no network).
 *
 *   php wp-content/plugins/aquest/tools/test-mirror.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['T_TRANSIENTS']     = [];
	$GLOBALS['T_TRANSIENT_TTLS'] = [];
	$GLOBALS['T_HEAD_CALLS']     = [];
	$GLOBALS['T_HEAD_HANDLER']   = null;

	final class T_WP_Error {
		public $code;
		public $message;
		public function __construct( $code = 'http_request_failed', $message = 'stub error' ) {
			$this->code    = $code;
			$this->message = $message;
		}
	}

	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['T_TRANSIENTS'] ) ? $GLOBALS['T_TRANSIENTS'][ $key ] : false;
	}

	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['T_TRANSIENTS'][ $key ]     = $value;
		$GLOBALS['T_TRANSIENT_TTLS'][ $key ] = (int) $expiration;
		return true;
	}

	function wp_remote_head( $url, $args = [] ) {
		$GLOBALS['T_HEAD_CALLS'][] = [ 'url' => $url, 'args' => $args ];
		if ( is_callable( $GLOBALS['T_HEAD_HANDLER'] ) ) {
			return ( $GLOBALS['T_HEAD_HANDLER'] )( $url, $args );
		}
		return new T_WP_Error( 'no_handler', 'no stub HEAD handler configured' );
	}

	function is_wp_error( $thing ) {
		return $thing instanceof T_WP_Error;
	}

	function wp_remote_retrieve_response_code( $response ) {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return '';
		}
		return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : '';
	}

	require_once dirname( __DIR__ ) . '/src/Mirror.php';

	$passes = 0;
	$fails  = 0;
	$ok     = static function ( $cond, $label, $detail = '' ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label" . ( $detail !== '' ? " — $detail" : '' ) . "\n";
		}
	};

	$eq = static function ( $actual, $expected, $label ) use ( $ok ) {
		$ok(
			$actual === $expected,
			$label,
			sprintf( 'got %s, expected %s', var_export( $actual, true ), var_export( $expected, true ) )
		);
	};

	$reset = static function ( $handler = null ) {
		$GLOBALS['T_TRANSIENTS']     = [];
		$GLOBALS['T_TRANSIENT_TTLS'] = [];
		$GLOBALS['T_HEAD_CALLS']     = [];
		$GLOBALS['T_HEAD_HANDLER']   = $handler;
	};

	$http_status = static function ( $code ) {
		return [ 'response' => [ 'code' => (int) $code ] ];
	};

	// ── 1. Constants & Mirror::path() ─────────────────────────────────────────
	$eq( \AQ\Mirror::REPO, 'ArtaQuest/artabooks', 'REPO constant is ArtaQuest/artabooks' );
	$eq( \AQ\Mirror::BRANCH, 'main', 'BRANCH constant is main' );

	$eq(
		\AQ\Mirror::path( [ 'id' => 42, 'slug' => 'lunar-cycles' ] ),
		'nb/42/lunar-cycles.ipynb',
		'path() formats standard lowercase slug and int id'
	);
	$eq(
		\AQ\Mirror::path( [ 'id' => 7, 'slug' => '  Hello, World! (2026)  ' ] ),
		'nb/7/hello-world-2026.ipynb',
		'path() folds capitals, spaces, and punctuation into dashes and trims ends'
	);
	$eq(
		\AQ\Mirror::path( [ 'id' => 8, 'slug' => 'Café_Über — 100% Pure!' ] ),
		'nb/8/caf-ber-100-pure.ipynb',
		'path() folds non-ASCII and symbols to [a-z0-9-]'
	);
	$eq(
		\AQ\Mirror::path( [ 'id' => 9, 'slug' => '---alpha---beta---' ] ),
		'nb/9/alpha---beta.ipynb',
		'path() trims leading/trailing dashes while keeping internal dashes'
	);
	$eq(
		\AQ\Mirror::path( [ 'id' => 10, 'slug' => '!!!alpha   beta!!!' ] ),
		'nb/10/alpha-beta.ipynb',
		'path() trims punctuation-derived leading/trailing dashes'
	);

	// 60-character cut with NO re-trim after substr().
	$exact60 = str_repeat( 'a', 60 );
	$eq(
		\AQ\Mirror::path( [ 'id' => 11, 'slug' => $exact60 ] ),
		'nb/11/' . $exact60 . '.ipynb',
		'path() keeps a 60-character slug intact'
	);
	$over60 = str_repeat( 'a', 65 );
	$eq(
		\AQ\Mirror::path( [ 'id' => 12, 'slug' => $over60 ] ),
		'nb/12/' . str_repeat( 'a', 60 ) . '.ipynb',
		'path() cuts slugs longer than 60 characters to 60 characters'
	);
	$dash_at_60 = str_repeat( 'a', 59 ) . '-bcde';
	$eq(
		\AQ\Mirror::path( [ 'id' => 13, 'slug' => $dash_at_60 ] ),
		'nb/13/' . str_repeat( 'a', 59 ) . '-.ipynb',
		'path() does not re-trim a trailing dash left by the 60-character cut'
	);

	// Empty / punctuation-only / non-ASCII-only / missing slug falls back to "notebook".
	$eq( \AQ\Mirror::path( [ 'id' => 14, 'slug' => '' ] ), 'nb/14/notebook.ipynb', 'path() uses notebook for empty slug' );
	$eq( \AQ\Mirror::path( [ 'id' => 15, 'slug' => '---!!!   ---' ] ), 'nb/15/notebook.ipynb', 'path() uses notebook for punctuation-only slug' );
	$eq( \AQ\Mirror::path( [ 'id' => 16, 'slug' => 'سلام دنیا' ] ), 'nb/16/notebook.ipynb', 'path() uses notebook for non-ASCII-only slug' );
	$eq( \AQ\Mirror::path( [ 'id' => 17 ] ), 'nb/17/notebook.ipynb', 'path() uses notebook when slug key is missing' );

	// id int-cast behaviour.
	$eq( \AQ\Mirror::path( [ 'id' => '99', 'slug' => 'test' ] ), 'nb/99/test.ipynb', 'path() int-casts numeric string id' );
	$eq( \AQ\Mirror::path( [ 'id' => '15abc', 'slug' => 'test' ] ), 'nb/15/test.ipynb', 'path() int-casts leading-digits id' );
	$eq( \AQ\Mirror::path( [ 'id' => 'nope', 'slug' => 'test' ] ), 'nb/0/test.ipynb', 'path() int-casts non-numeric id to 0' );
	$eq( \AQ\Mirror::path( [ 'slug' => 'test' ] ), 'nb/0/test.ipynb', 'path() defaults missing id to 0' );
	$eq( \AQ\Mirror::path( [ 'id' => 3.9, 'slug' => 'test' ] ), 'nb/3/test.ipynb', 'path() truncates float id via int cast' );

	// ── 2. raw_url(), colab_url(), kaggle_import_url() exact strings ──────────
	$pub = [ 'id' => 42, 'slug' => 'lunar-cycles', 'status' => 'published' ];
	$expected_raw = 'https://raw.githubusercontent.com/ArtaQuest/artabooks/main/nb/42/lunar-cycles.ipynb';
	$eq( \AQ\Mirror::raw_url( $pub ), $expected_raw, 'raw_url() returns exact raw.githubusercontent.com URL' );

	$cache_key = 'aq_mirror_' . md5( 'nb/42/lunar-cycles.ipynb' );
	$reset();
	$GLOBALS['T_TRANSIENTS'][ $cache_key ] = 'y';
	$eq(
		\AQ\Mirror::colab_url( $pub ),
		'https://colab.research.google.com/github/ArtaQuest/artabooks/blob/main/nb/42/lunar-cycles.ipynb',
		'colab_url() returns exact Colab /github/ blob URL when mirror has file'
	);
	$eq(
		\AQ\Mirror::kaggle_import_url( $pub ),
		'https://www.kaggle.com/kernels/welcome?src=https%3A%2F%2Fraw.githubusercontent.com%2FArtaQuest%2Fartabooks%2Fmain%2Fnb%2F42%2Flunar-cycles.ipynb',
		'kaggle_import_url() returns exact Kaggle welcome URL with rawurlencoded src'
	);
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 0, 'colab_url() and kaggle_import_url() use cached y without HEAD calls' );

	// ── 3. has(): status gate, cache hits, $probe=false, 200/404/WP_Error ─────
	// 3a. Non-published works return false with zero HEAD calls (even if cache has 'y').
	foreach ( [ 'draft', 'archived', 'pending', '', 'PUBLISHED', null ] as $st ) {
		$reset( static fn() => $http_status( 200 ) );
		$row = [ 'id' => 42, 'slug' => 'lunar-cycles' ];
		if ( null !== $st ) {
			$row['status'] = $st;
		}
		$GLOBALS['T_TRANSIENTS'][ $cache_key ] = 'y';
		$label = null === $st ? 'missing status' : var_export( $st, true );
		$ok(
			\AQ\Mirror::has( $row, true ) === false && count( $GLOBALS['T_HEAD_CALLS'] ) === 0,
			"has() returns false without HEAD call for non-published status ($label)"
		);
	}

	// 3b. Cached 'y' and 'n' answered without HEAD calls.
	$reset( static fn() => $http_status( 404 ) );
	$GLOBALS['T_TRANSIENTS'][ $cache_key ] = 'y';
	$ok(
		\AQ\Mirror::has( $pub, true ) === true && count( $GLOBALS['T_HEAD_CALLS'] ) === 0,
		'has() returns true from cached y without HEAD call'
	);

	$reset( static fn() => $http_status( 200 ) );
	$GLOBALS['T_TRANSIENTS'][ $cache_key ] = 'n';
	$ok(
		\AQ\Mirror::has( $pub, true ) === false && count( $GLOBALS['T_HEAD_CALLS'] ) === 0,
		'has() returns false from cached n without HEAD call'
	);

	// 3c. $probe=false with no cache returns false, makes no HEAD call, and caches nothing.
	$reset( static fn() => $http_status( 200 ) );
	$ok(
		\AQ\Mirror::has( $pub, false ) === false
			&& count( $GLOBALS['T_HEAD_CALLS'] ) === 0
			&& $GLOBALS['T_TRANSIENTS'] === [],
		'has($r, false) with no cache returns false without HEAD call or caching'
	);

	// 3d. $probe=false with cached 'y' still returns true without HEAD call.
	$reset( static fn() => $http_status( 404 ) );
	$GLOBALS['T_TRANSIENTS'][ $cache_key ] = 'y';
	$ok(
		\AQ\Mirror::has( $pub, false ) === true && count( $GLOBALS['T_HEAD_CALLS'] ) === 0,
		'has($r, false) returns true when cached y is present'
	);

	// 3e. HTTP 200 caches 'y' for DAY_IN_SECONDS and sends expected HEAD options.
	$reset( static fn() => $http_status( 200 ) );
	$res_200 = \AQ\Mirror::has( $pub, true );
	$ok( $res_200 === true, 'has() returns true on HTTP 200 probe' );
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 1, 'has() issues one HEAD call on cache miss (200)' );
	$eq( $GLOBALS['T_HEAD_CALLS'][0]['url'], $expected_raw, 'has() probes raw_url()' );
	$eq(
		$GLOBALS['T_HEAD_CALLS'][0]['args'],
		[ 'timeout' => 4, 'redirection' => 0, 'user-agent' => 'ArtaQuest-Notebooks' ],
		'has() passes timeout=4, redirection=0, and ArtaQuest-Notebooks user-agent'
	);
	$eq( $GLOBALS['T_TRANSIENTS'][ $cache_key ] ?? null, 'y', 'has() caches y on HTTP 200' );
	$eq( $GLOBALS['T_TRANSIENT_TTLS'][ $cache_key ] ?? 0, DAY_IN_SECONDS, 'has() caches 200 for DAY_IN_SECONDS (86400s)' );
	$ok(
		\AQ\Mirror::has( $pub, true ) === true && count( $GLOBALS['T_HEAD_CALLS'] ) === 1,
		'subsequent has() after 200 hits cache without another HEAD call'
	);

	// 3f. HTTP 404 caches 'n' for 10 * MINUTE_IN_SECONDS.
	$reset( static fn() => $http_status( 404 ) );
	$res_404 = \AQ\Mirror::has( $pub, true );
	$ok( $res_404 === false, 'has() returns false on HTTP 404 probe' );
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 1, 'has() issues one HEAD call on cache miss (404)' );
	$eq( $GLOBALS['T_TRANSIENTS'][ $cache_key ] ?? null, 'n', 'has() caches n on HTTP 404' );
	$eq( $GLOBALS['T_TRANSIENT_TTLS'][ $cache_key ] ?? 0, 10 * MINUTE_IN_SECONDS, 'has() caches 404 for 10 * MINUTE_IN_SECONDS (600s)' );
	$ok(
		\AQ\Mirror::has( $pub, true ) === false && count( $GLOBALS['T_HEAD_CALLS'] ) === 1,
		'subsequent has() after 404 hits cache without another HEAD call'
	);

	// 3g. WP_Error returns false and caches nothing (outage is not cached as absent).
	$reset( static fn() => new T_WP_Error( 'http_request_failed', 'cURL timeout' ) );
	$res_err = \AQ\Mirror::has( $pub, true );
	$ok( $res_err === false, 'has() returns false on WP_Error' );
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 1, 'has() issues one HEAD call before WP_Error' );
	$ok(
		! array_key_exists( $cache_key, $GLOBALS['T_TRANSIENTS'] ),
		'has() caches nothing on WP_Error (GitHub outage not cached as absent)'
	);

	// ── 4. colab_url() and kaggle_import_url() return '' when absent ──────────
	// 4a. Cached 'n'.
	$reset( static fn() => $http_status( 200 ) );
	$GLOBALS['T_TRANSIENTS'][ $cache_key ] = 'n';
	$eq( \AQ\Mirror::colab_url( $pub ), '', 'colab_url() returns empty string when cached n' );
	$eq( \AQ\Mirror::kaggle_import_url( $pub ), '', 'kaggle_import_url() returns empty string when cached n' );
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 0, 'cached n link builders make no HEAD call' );

	// 4b. Uncached with $probe=false.
	$reset( static fn() => $http_status( 200 ) );
	$eq( \AQ\Mirror::colab_url( $pub, false ), '', 'colab_url($r, false) returns empty string when uncached' );
	$eq( \AQ\Mirror::kaggle_import_url( $pub, false ), '', 'kaggle_import_url($r, false) returns empty string when uncached' );
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 0, 'link builders with $probe=false make no HEAD call' );

	// 4c. 404 probe.
	$reset( static fn() => $http_status( 404 ) );
	$eq( \AQ\Mirror::colab_url( $pub, true ), '', 'colab_url() returns empty string on 404' );
	$eq( \AQ\Mirror::kaggle_import_url( $pub, true ), '', 'kaggle_import_url() returns empty string on cached 404' );
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 1, 'second link builder reuses cached n from first 404 probe' );

	// 4d. Draft work.
	$draft = [ 'id' => 42, 'slug' => 'lunar-cycles', 'status' => 'draft' ];
	$reset( static fn() => $http_status( 200 ) );
	$eq( \AQ\Mirror::colab_url( $draft ), '', 'colab_url() returns empty string for draft work' );
	$eq( \AQ\Mirror::kaggle_import_url( $draft ), '', 'kaggle_import_url() returns empty string for draft work' );
	$eq( count( $GLOBALS['T_HEAD_CALLS'] ), 0, 'link builders make no HEAD call for draft work' );

	// 4e. WP_Error.
	$reset( static fn() => new T_WP_Error( 'http_request_failed', 'network down' ) );
	$eq( \AQ\Mirror::colab_url( $pub ), '', 'colab_url() returns empty string on WP_Error' );
	$eq( \AQ\Mirror::kaggle_import_url( $pub ), '', 'kaggle_import_url() returns empty string on WP_Error' );
	$ok( ! array_key_exists( $cache_key, $GLOBALS['T_TRANSIENTS'] ), 'WP_Error during link building caches nothing' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
