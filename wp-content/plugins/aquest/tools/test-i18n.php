<?php
/**
 * Standalone unit tests for AQ\I18n language helpers, /xx/ URL router, and DNT placeholder
 * masking in google() (with stubbed WordPress HTTP/filter helpers; no network).
 *
 *   php wp-content/plugins/aquest/tools/test-i18n.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_FILTERS']      = [];
	$GLOBALS['T_HTTP_CALLS']   = [];
	$GLOBALS['T_HTTP_HANDLER'] = null;

	final class T_WP_Error {
		public $code;
		public $message;
		public function __construct( $code = 'http_error', $message = 'stub error' ) {
			$this->code    = $code;
			$this->message = $message;
		}
	}

	function wp_unslash( $value ) {
		if ( is_string( $value ) ) {
			return stripslashes( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return $value;
	}

	function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['T_FILTERS'][] = [
			'hook'          => $hook_name,
			'callback'      => $callback,
			'priority'      => $priority,
			'accepted_args' => $accepted_args,
		];
		return true;
	}

	function wp_remote_get( $url, $args = [] ) {
		$GLOBALS['T_HTTP_CALLS'][] = [ 'url' => $url, 'args' => $args ];
		if ( is_callable( $GLOBALS['T_HTTP_HANDLER'] ) ) {
			return ( $GLOBALS['T_HTTP_HANDLER'] )( $url, $args, count( $GLOBALS['T_HTTP_CALLS'] ) );
		}
		return new T_WP_Error( 'no_handler', 'no stub HTTP handler configured' );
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

	function wp_remote_retrieve_body( $response ) {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return '';
		}
		return isset( $response['body'] ) ? (string) $response['body'] : '';
	}

	require_once dirname( __DIR__ ) . '/src/I18n.php';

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

	$reflect_method = static function ( $name ) {
		$rm = new \ReflectionMethod( \AQ\I18n::class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$rm->setAccessible( true );
		}
		return $rm;
	};

	$lang_fn         = $reflect_method( 'lang' );
	$strip_prefix_fn = $reflect_method( 'strip_prefix' );
	$google_fn       = $reflect_method( 'google' );

	$current_prop = new \ReflectionProperty( \AQ\I18n::class, 'current' );
	if ( PHP_VERSION_ID < 80100 ) {
		$current_prop->setAccessible( true );
	}

	$reset_router = static function ( $uri = null ) use ( $current_prop ) {
		$current_prop->setValue( null, null );
		$GLOBALS['T_FILTERS'] = [];
		$_COOKIE              = [];
		if ( $uri === null ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $uri;
		}
	};

	$reset_http = static function ( $handler = null ) {
		$GLOBALS['T_HTTP_CALLS']   = [];
		$GLOBALS['T_HTTP_HANDLER'] = $handler;
	};

	$http_json = static function ( $code, $body ) {
		return [
			'response' => [ 'code' => $code ],
			'body'     => $body,
		];
	};

	$query_params = static function ( $url ) {
		$q = (string) parse_url( $url, PHP_URL_QUERY );
		$p = [];
		parse_str( $q, $p );
		return $p;
	};

	// ── 1. language_code() and private lang() ─────────────────────────────────
	$eq( \AQ\I18n::language_code( 'en' ), 'en', 'language_code(en) returns en' );
	$eq( \AQ\I18n::language_code( 'fa' ), 'fa', 'language_code(fa) returns fa' );
	$eq( \AQ\I18n::language_code( 'zh-tw' ), 'zh-tw', 'language_code(zh-tw) returns zh-tw' );
	$eq( \AQ\I18n::language_code( 'mni-mtei' ), 'mni-mtei', 'language_code(mni-mtei) returns mni-mtei' );
	$eq( \AQ\I18n::language_code( '  FA  ' ), 'fa', 'language_code() trims spaces and lowercases' );
	$eq( \AQ\I18n::language_code( "\tEs\n" ), 'es', 'language_code() trims tabs/newlines and lowercases' );
	$eq( \AQ\I18n::language_code( 'ZH-TW' ), 'zh-tw', 'language_code() lowercases regional code ZH-TW' );
	$eq( \AQ\I18n::language_code( '  MNI-MTEI ' ), 'mni-mtei', 'language_code() normalises padded MNI-MTEI' );
	$eq( \AQ\I18n::language_code( 'xx' ), '', 'language_code() rejects unknown code xx' );
	$eq( \AQ\I18n::language_code( 'zz-yy' ), '', 'language_code() rejects unknown regional code zz-yy' );
	$eq( \AQ\I18n::language_code( 'en-us' ), '', 'language_code() rejects unregistered en-us' );
	$eq( \AQ\I18n::language_code( 'fa/foo' ), '', 'language_code() rejects path-like input fa/foo' );
	$eq( \AQ\I18n::language_code( '' ), '', 'language_code() returns empty string for empty input' );
	$eq( \AQ\I18n::language_code( '   ' ), '', 'language_code() returns empty string for whitespace-only input' );
	$eq( \AQ\I18n::language_code( null ), '', 'language_code(null) returns empty string without error' );
	$eq( \AQ\I18n::language_code( 0 ), '', 'language_code(0) returns empty string without error' );
	$eq( \AQ\I18n::language_code( 123 ), '', 'language_code(123) returns empty string without error' );
	$eq( \AQ\I18n::language_code( false ), '', 'language_code(false) returns empty string without error' );
	$eq( \AQ\I18n::language_code( true ), '', 'language_code(true) returns empty string without error' );
	$eq( \AQ\I18n::language_code( 3.14 ), '', 'language_code(3.14) returns empty string without error' );

	$eq( $lang_fn->invoke( null, '  FA ' ), 'fa', 'private lang() trims and lowercases registered code' );
	$eq( $lang_fn->invoke( null, 'unknown' ), '', 'private lang() returns empty string for unknown code' );
	$eq( $lang_fn->invoke( null, '' ), '', 'private lang() returns empty string for empty string' );

	// ── 2. codes(), is_locale(), lang_name() ──────────────────────────────────
	$codes = \AQ\I18n::codes();
	$ok( is_array( $codes ) && count( $codes ) > 100, sprintf( 'codes() returns non-empty registry (%d locales)', count( $codes ) ) );
	$eq( $codes[0], 'en', 'codes() lists English first' );
	$ok( count( $codes ) === count( array_unique( $codes ) ), 'codes() contains no duplicate locale codes' );
	$ok(
		in_array( 'fa', $codes, true )
		&& in_array( 'es', $codes, true )
		&& in_array( 'zh-tw', $codes, true )
		&& in_array( 'mni-mtei', $codes, true ),
		'codes() includes fa, es, zh-tw, and mni-mtei'
	);

	$eq( \AQ\I18n::is_locale( 'fa' ), true, 'is_locale(fa) is true' );
	$eq( \AQ\I18n::is_locale( 'FA' ), true, 'is_locale(FA) lowercases and returns true' );
	$eq( \AQ\I18n::is_locale( ' fa ' ), false, 'is_locale() does not trim surrounding spaces' );
	$eq( \AQ\I18n::is_locale( 'xx' ), false, 'is_locale(xx) is false' );
	$eq( \AQ\I18n::lang_name( 'fa' ), 'Persian', 'lang_name(fa) returns Persian' );
	$eq( \AQ\I18n::lang_name( 'FA' ), 'Persian', 'lang_name(FA) lowercases and returns Persian' );
	$eq( \AQ\I18n::lang_name( 'xx' ), 'xx', 'lang_name(xx) falls back to code itself' );

	// ── 3. language_meta() and RTL coverage ───────────────────────────────────
	$en_meta = \AQ\I18n::language_meta( 'en' );
	$eq(
		$en_meta,
		[ 'code' => 'en', 'name' => 'English', 'native' => 'English', 'dir' => 'ltr' ],
		'language_meta(en) returns exact shape with dir=ltr'
	);
	$fa_meta = \AQ\I18n::language_meta( '  FA  ' );
	$eq(
		$fa_meta,
		[ 'code' => 'fa', 'name' => 'Persian', 'native' => 'فارسی', 'dir' => 'rtl' ],
		'language_meta() normalises padded uppercase FA and returns dir=rtl'
	);
	$zhtw_meta = \AQ\I18n::language_meta( 'zh-tw' );
	$eq(
		$zhtw_meta,
		[ 'code' => 'zh-tw', 'name' => 'Chinese (Traditional)', 'native' => '繁體中文', 'dir' => 'ltr' ],
		'language_meta(zh-tw) returns exact shape with dir=ltr'
	);

	$rtl_checked = 0;
	$rtl_bad     = [];
	foreach ( \AQ\I18n::RTL as $rtl_code ) {
		if ( ! in_array( $rtl_code, $codes, true ) ) {
			continue;
		}
		$rtl_checked++;
		$m = \AQ\I18n::language_meta( $rtl_code );
		if (
			! is_array( $m )
			|| array_keys( $m ) !== [ 'code', 'name', 'native', 'dir' ]
			|| $m['code'] !== $rtl_code
			|| $m['dir'] !== 'rtl'
			|| $m['name'] === ''
			|| $m['native'] === ''
		) {
			$rtl_bad[] = $rtl_code;
		}
	}
	$ok(
		$rtl_checked === count( \AQ\I18n::RTL ) && $rtl_bad === [],
		sprintf( 'language_meta() returns exact shape and dir=rtl for all %d RTL codes in registry', $rtl_checked ),
		'bad=' . implode( ',', $rtl_bad )
	);

	$ltr_bad = [];
	foreach ( $codes as $c ) {
		if ( in_array( $c, \AQ\I18n::RTL, true ) ) {
			continue;
		}
		$m = \AQ\I18n::language_meta( $c );
		if ( ! is_array( $m ) || $m['dir'] !== 'ltr' ) {
			$ltr_bad[] = $c;
		}
	}
	$ok( $ltr_bad === [], 'language_meta() returns dir=ltr for every non-RTL registered locale', 'bad=' . implode( ',', $ltr_bad ) );

	$eq( \AQ\I18n::language_meta( 'xx' ), null, 'language_meta(xx) returns null' );
	$eq( \AQ\I18n::language_meta( '' ), null, 'language_meta("") returns null' );
	$eq( \AQ\I18n::language_meta( '   ' ), null, 'language_meta("   ") returns null' );
	$eq( \AQ\I18n::language_meta( null ), null, 'language_meta(null) returns null' );
	$eq( \AQ\I18n::language_meta( 42 ), null, 'language_meta(42) returns null' );

	// ── 4. strip_prefix(), boot_router(), current(), filter_home_url(), filter_canonical() ─
	$reset_router( '/fa/foo?x=1' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/foo?x=1', 'boot_router() strips /fa prefix and preserves query string' );
	$eq( $current_prop->getValue(), 'fa', 'boot_router() sets private $current to fa' );
	$eq( \AQ\I18n::current(), 'fa', 'current() returns stripped prefix fa' );
	$eq(
		$GLOBALS['T_FILTERS'],
		[
			[ 'hook' => 'home_url', 'callback' => [ \AQ\I18n::class, 'filter_home_url' ], 'priority' => 10, 'accepted_args' => 1 ],
			[ 'hook' => 'redirect_canonical', 'callback' => [ \AQ\I18n::class, 'filter_canonical' ], 'priority' => 10, 'accepted_args' => 1 ],
		],
		'boot_router() registers home_url and redirect_canonical filters at priority 10'
	);
	$eq( \AQ\I18n::filter_home_url( 'https://artaquest.com/foo' ), 'https://artaquest.com/fa/foo', 'filter_home_url() prefixes origin path with /fa/' );
	$eq( \AQ\I18n::filter_home_url( 'https://artaquest.com/foo/bar' ), 'https://artaquest.com/fa/foo/bar', 'filter_home_url() inserts /fa/ once at the origin boundary' );
	$eq( \AQ\I18n::filter_home_url( 'https://artaquest.com/' ), 'https://artaquest.com/fa/', 'filter_home_url() prefixes root slash URL' );
	$eq( \AQ\I18n::filter_home_url( 'https://artaquest.com' ), 'https://artaquest.com/fa/', 'filter_home_url() appends /fa/ when URL has no path' );
	$eq( \AQ\I18n::filter_home_url( 'http://localhost:8080/courses' ), 'http://localhost:8080/fa/courses', 'filter_home_url() handles http origin with port' );
	$eq( \AQ\I18n::filter_canonical( 'https://artaquest.com/foo' ), false, 'filter_canonical() returns false for non-English language (URL redirect)' );
	$eq( \AQ\I18n::filter_canonical( true ), false, 'filter_canonical() returns false for non-English language (bool redirect)' );

	// Bare prefix without trailing slash, and bare prefix with query string.
	$reset_router( '/fa' );
	$strip_prefix_fn->invoke( null );
	$eq( $_SERVER['REQUEST_URI'], '/', 'strip_prefix() rewrites bare /fa to /' );
	$eq( $current_prop->getValue(), 'fa', 'strip_prefix() sets $current=fa for bare /fa' );

	$reset_router( '/fa?a=1' );
	$strip_prefix_fn->invoke( null );
	$eq( $_SERVER['REQUEST_URI'], '/?a=1', 'strip_prefix() rewrites /fa?a=1 to /?a=1' );
	$eq( $current_prop->getValue(), 'fa', 'strip_prefix() sets $current=fa for /fa?a=1' );

	// Case-insensitive prefix and regional / hyphenated locale codes.
	$reset_router( '/FA/Foo?x=1' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/Foo?x=1', 'boot_router() strips uppercase /FA while keeping path case' );
	$eq( $current_prop->getValue(), 'fa', 'boot_router() lowercases stripped prefix FA -> fa' );

	$reset_router( '/zh-tw/about?tab=1' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/about?tab=1', 'boot_router() strips hyphenated locale /zh-tw' );
	$eq( $current_prop->getValue(), 'zh-tw', 'boot_router() sets $current=zh-tw' );

	$reset_router( '/mni-mtei/docs' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/docs', 'boot_router() strips 3-4 char hyphenated locale /mni-mtei' );
	$eq( $current_prop->getValue(), 'mni-mtei', 'boot_router() sets $current=mni-mtei' );

	// wp_unslash() runs before stripping.
	$reset_router( '/fa/foo\\/bar' );
	$strip_prefix_fn->invoke( null );
	$eq( $_SERVER['REQUEST_URI'], '/foo/bar', 'strip_prefix() unslashes REQUEST_URI via wp_unslash()' );
	$eq( $current_prop->getValue(), 'fa', 'strip_prefix() sets $current=fa on slashed URI' );

	// /en/..., unknown prefix, ordinary path, root, and unset REQUEST_URI are left alone.
	$reset_router( '/en/foo?x=1' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/en/foo?x=1', 'boot_router() leaves /en/foo?x=1 untouched' );
	$eq( $current_prop->getValue(), null, 'boot_router() leaves $current=null for /en/foo?x=1' );
	$eq( \AQ\I18n::filter_home_url( 'https://artaquest.com/foo' ), 'https://artaquest.com/foo', 'filter_home_url() leaves URL unchanged when $current is null' );
	$eq( \AQ\I18n::filter_canonical( 'https://artaquest.com/foo' ), 'https://artaquest.com/foo', 'filter_canonical() preserves redirect when $current is null' );

	$reset_router( '/zz/foo?x=1' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/zz/foo?x=1', 'boot_router() leaves unknown prefix /zz/foo?x=1 untouched' );
	$eq( $current_prop->getValue(), null, 'boot_router() leaves $current=null for unknown prefix' );

	$reset_router( '/courses/intro' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/courses/intro', 'boot_router() leaves non-locale path /courses/intro untouched' );
	$eq( $current_prop->getValue(), null, 'boot_router() leaves $current=null for /courses/intro' );

	$reset_router( '/' );
	\AQ\I18n::boot_router();
	$eq( $_SERVER['REQUEST_URI'], '/', 'boot_router() leaves root / untouched' );
	$eq( $current_prop->getValue(), null, 'boot_router() leaves $current=null for root /' );

	$reset_router( null );
	\AQ\I18n::boot_router();
	$ok( ! isset( $_SERVER['REQUEST_URI'] ) && $current_prop->getValue() === null, 'boot_router() handles unset REQUEST_URI without error' );

	// Explicit $current='en' keeps home_url and redirect_canonical unchanged.
	$reset_router( '/' );
	$current_prop->setValue( null, 'en' );
	$eq( \AQ\I18n::filter_home_url( 'https://artaquest.com/foo' ), 'https://artaquest.com/foo', 'filter_home_url() leaves URL unchanged when $current=en' );
	$eq( \AQ\I18n::filter_canonical( 'https://artaquest.com/foo' ), 'https://artaquest.com/foo', 'filter_canonical() preserves redirect when $current=en' );

	// current() falls back to ay_lang cookie only when $current is null.
	$reset_router( '/' );
	$eq( \AQ\I18n::current(), 'en', 'current() defaults to en with no prefix and no cookie' );
	$_COOKIE['ay_lang'] = '  ES ';
	$eq( \AQ\I18n::current(), 'es', 'current() reads normalised ay_lang cookie when no prefix' );
	$_COOKIE['ay_lang'] = 'xx';
	$eq( \AQ\I18n::current(), 'en', 'current() falls back to en for invalid ay_lang cookie' );
	$_COOKIE['ay_lang'] = 'es';
	$current_prop->setValue( null, 'fa' );
	$eq( \AQ\I18n::current(), 'fa', 'current() prefers stripped URL prefix over ay_lang cookie' );

	$reset_router( '/' );

	// ── 5. google() DNT masking, restoration, and unmasked retry ──────────────
	// 5a. Plain string (no DNT term) — single call, multi-segment concatenation.
	$reset_http(
		static fn() => $http_json( 200, json_encode( [ [ [ 'سلام ', 'Hello ' ], [ 'دنیا', 'world' ] ] ], JSON_UNESCAPED_UNICODE ) )
	);
	$res = $google_fn->invoke( null, 'Hello world', 'fa', 'en' );
	$eq( $res, 'سلام دنیا', 'google() concatenates multi-segment translation response' );
	$eq( count( $GLOBALS['T_HTTP_CALLS'] ), 1, 'google() issues one HTTP call when no DNT term matches' );
	$qp = $query_params( $GLOBALS['T_HTTP_CALLS'][0]['url'] );
	$eq( $qp['sl'] ?? '', 'en', 'google() sends requested source language sl=en' );
	$eq( $qp['tl'] ?? '', 'fa', 'google() sends target language tl=fa' );
	$eq( $qp['q'] ?? '', 'Hello world', 'google() sends unmodified query text' );
	$eq( $GLOBALS['T_HTTP_CALLS'][0]['args']['timeout'] ?? null, 8, 'google() sets 8s timeout' );

	// 5b. DNT masking and exact restoration.
	$reset_http(
		static fn() => $http_json( 200, json_encode( [ [ [ 'از AQ0X امروز حمایت کنید', 'Support AQ0X today' ] ] ], JSON_UNESCAPED_UNICODE ) )
	);
	$res = $google_fn->invoke( null, 'Support the ArtaQuest Foundation today', 'fa', 'en' );
	$eq( count( $GLOBALS['T_HTTP_CALLS'] ), 1, 'google() issues one HTTP call when placeholder survives' );
	$qp = $query_params( $GLOBALS['T_HTTP_CALLS'][0]['url'] );
	$ok(
		str_contains( $qp['q'] ?? '', 'AQ0X' ) && ! str_contains( $qp['q'] ?? '', 'ArtaQuest Foundation' ),
		'google() masks ArtaQuest Foundation as AQ0X in outbound request',
		'q=' . var_export( $qp['q'] ?? '', true )
	);
	$eq( $res, 'از ArtaQuest Foundation امروز حمایت کنید', 'google() restores AQ0X placeholder back to ArtaQuest Foundation' );

	// 5c. Case-insensitive DNT masking and lowercased placeholder restoration.
	$reset_http(
		static fn() => $http_json( 200, json_encode( [ [ [ 'La aq0x construye herramientas', 'The aq0x builds tools' ] ] ], JSON_UNESCAPED_UNICODE ) )
	);
	$res = $google_fn->invoke( null, 'The artaquest foundation builds tools', 'es', 'auto' );
	$eq( count( $GLOBALS['T_HTTP_CALLS'] ), 1, 'google() keeps single call when lowercased placeholder aq0x survives' );
	$eq( $res, 'La ArtaQuest Foundation construye herramientas', 'google() restores lowercased aq0x to canonical ArtaQuest Foundation' );

	// 5d. Dropped placeholder triggers unmasked retry.
	$reset_http(
		static function ( $url, $args, $call_num ) use ( $http_json ) {
			if ( $call_num === 1 ) {
				return $http_json( 200, json_encode( [ [ [ 'به بنیاد آرتاکوئست خوش آمدید', '...' ] ] ], JSON_UNESCAPED_UNICODE ) );
			}
			return $http_json( 200, json_encode( [ [ [ 'به بنیاد ArtaQuest خوش آمدید', '...' ] ] ], JSON_UNESCAPED_UNICODE ) );
		}
	);
	$res = $google_fn->invoke( null, 'Welcome to the ArtaQuest Foundation', 'fa', 'en' );
	$eq( count( $GLOBALS['T_HTTP_CALLS'] ), 2, 'google() retries unmasked when response drops AQ0X placeholder' );
	$q1 = $query_params( $GLOBALS['T_HTTP_CALLS'][0]['url'] )['q'] ?? '';
	$q2 = $query_params( $GLOBALS['T_HTTP_CALLS'][1]['url'] )['q'] ?? '';
	$ok(
		str_contains( $q1, 'AQ0X' ) && ! str_contains( $q1, 'ArtaQuest Foundation' ),
		'google() first attempt is masked with AQ0X',
		'q1=' . var_export( $q1, true )
	);
	$ok(
		str_contains( $q2, 'ArtaQuest Foundation' ) && ! str_contains( $q2, 'AQ0X' ),
		'google() retry sends original unmasked text',
		'q2=' . var_export( $q2, true )
	);
	$eq( $res, 'به بنیاد ArtaQuest خوش آمدید', 'google() returns unmasked retry response with no placeholder' );

	// 5e. Dropped placeholder whose unmasked retry fails returns null.
	$reset_http(
		static function ( $url, $args, $call_num ) use ( $http_json ) {
			if ( $call_num === 1 ) {
				return $http_json( 200, json_encode( [ [ [ 'dropped placeholder', '...' ] ] ] ) );
			}
			return $http_json( 503, 'Service Unavailable' );
		}
	);
	$eq( $google_fn->invoke( null, 'Welcome to the ArtaQuest Foundation', 'fa', 'en' ), null, 'google() returns null when unmasked retry gets HTTP 503' );
	$eq( count( $GLOBALS['T_HTTP_CALLS'] ), 2, 'google() attempted retry before returning null' );

	// 5f. Initial failure paths (no retry).
	$reset_http( static fn() => new T_WP_Error( 'http_request_failed', 'timeout' ) );
	$eq( $google_fn->invoke( null, 'ArtaQuest Foundation', 'fa', 'en' ), null, 'google() returns null on WP_Error without retry' );
	$eq( count( $GLOBALS['T_HTTP_CALLS'] ), 1, 'google() does not retry on WP_Error' );

	$reset_http( static fn() => $http_json( 500, 'error' ) );
	$eq( $google_fn->invoke( null, 'Hello', 'fa', 'en' ), null, 'google() returns null on HTTP 500' );

	$reset_http( static fn() => $http_json( 200, 'not-json' ) );
	$eq( $google_fn->invoke( null, 'Hello', 'fa', 'en' ), null, 'google() returns null on malformed JSON' );

	$reset_http( static fn() => $http_json( 200, '{}' ) );
	$eq( $google_fn->invoke( null, 'Hello', 'fa', 'en' ), null, 'google() returns null when response has no segments' );

	$reset_http( static fn() => $http_json( 200, '[[]]' ) );
	$eq( $google_fn->invoke( null, 'Hello', 'fa', 'en' ), null, 'google() returns null when segments array is empty' );

	// 5g. Source language validation and casing.
	$reset_http( static fn() => $http_json( 200, json_encode( [ [ [ 'Salut', 'Hi' ] ] ] ) ) );
	$google_fn->invoke( null, 'Hi', 'fr', 'not valid!' );
	$eq( $query_params( $GLOBALS['T_HTTP_CALLS'][0]['url'] )['sl'] ?? '', 'auto', 'google() falls back to sl=auto for invalid source code' );

	$reset_http( static fn() => $http_json( 200, json_encode( [ [ [ 'Salut', 'Hi' ] ] ] ) ) );
	$google_fn->invoke( null, 'Hi', 'fr', 'EN-US' );
	$eq( $query_params( $GLOBALS['T_HTTP_CALLS'][0]['url'] )['sl'] ?? '', 'en-us', 'google() lowercases valid regional source code EN-US' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
