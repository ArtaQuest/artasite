<?php
/**
 * Standalone unit tests for AQ\AboutI18n (pairs shape, verbatim drift check against
 * artaquest-web/src/pages/About.tsx, and seed() option gating / insert / force-update /
 * idempotency with in-memory stubs and no database or network).
 *
 *   php wp-content/plugins/aquest/tools/test-about-i18n.php   (exit 0 pass, 1 fail)
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}

	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_OPTIONS']      = [];
	$GLOBALS['T_OPTION_CALLS'] = [];

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['T_OPTIONS'] ) ? $GLOBALS['T_OPTIONS'][ $name ] : $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['T_OPTIONS'][ $name ] = $value;
		$GLOBALS['T_OPTION_CALLS'][]   = [
			'name'     => $name,
			'value'    => $value,
			'autoload' => $autoload,
		];
		return true;
	}

	final class T_AboutI18n_Wpdb {
		/** @var string */
		public $prefix = 'wp_';

		/** @var array<string, array<string, mixed>> Keyed by "$lang:$source_hash" */
		public $rows = [];

		/** @var int */
		public $inserts = 0;

		/** @var int */
		public $updates = 0;

		/** @var array<int, array<string, mixed>> */
		public $queries = [];

		public function reset_counts() {
			$this->inserts = 0;
			$this->updates = 0;
			$this->queries = [];
		}

		public function reset_all() {
			$this->rows = [];
			$this->reset_counts();
		}

		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			return json_encode( [ 'sql' => $sql, 'args' => $args ], JSON_UNESCAPED_UNICODE );
		}

		public function get_var( $prepared ) {
			$q = json_decode( (string) $prepared, true );
			$this->queries[] = [ 'op' => 'get_var', 'q' => $q ];
			if ( ! is_array( $q ) || ! isset( $q['sql'], $q['args'] ) ) {
				return '0';
			}
			if ( strpos( $q['sql'], 'SELECT COUNT(*) FROM ' . $this->prefix . 'aq_translations' ) !== false ) {
				$hash = (string) ( $q['args'][0] ?? '' );
				$lang = (string) ( $q['args'][1] ?? '' );
				return isset( $this->rows[ $lang . ':' . $hash ] ) ? '1' : '0';
			}
			return '0';
		}

		public function insert( $table, $data ) {
			$this->queries[] = [ 'op' => 'insert', 'table' => $table, 'data' => $data ];
			if ( $table !== $this->prefix . 'aq_translations' ) {
				return false;
			}
			$key = (string) $data['lang'] . ':' . (string) $data['source_hash'];
			$this->rows[ $key ] = $data;
			$this->inserts++;
			return 1;
		}

		public function query( $prepared ) {
			$q = json_decode( (string) $prepared, true );
			$this->queries[] = [ 'op' => 'query', 'q' => $q ];
			if ( ! is_array( $q ) || ! isset( $q['sql'], $q['args'] ) ) {
				return 0;
			}
			if ( strpos( $q['sql'], 'UPDATE ' . $this->prefix . 'aq_translations SET translated_text = %s, status = \'human\', updated_at = %s' ) !== false ) {
				$txt        = (string) ( $q['args'][0] ?? '' );
				$updated_at = (string) ( $q['args'][1] ?? '' );
				$hash       = (string) ( $q['args'][2] ?? '' );
				$lang       = (string) ( $q['args'][3] ?? '' );
				$key        = $lang . ':' . $hash;
				if ( isset( $this->rows[ $key ] ) ) {
					$this->rows[ $key ]['translated_text'] = $txt;
					$this->rows[ $key ]['status']          = 'human';
					$this->rows[ $key ]['updated_at']      = $updated_at;
					$this->updates++;
					return 1;
				}
			}
			return 0;
		}
	}

	$GLOBALS['wpdb'] = new T_AboutI18n_Wpdb();
}

namespace AQ {
	final class Data {
		public static function t( $name ) {
			return $GLOBALS['wpdb']->prefix . (string) $name;
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/AboutI18n.php';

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

	$wpdb  = $GLOBALS['wpdb'];
	$pairs = \AQ\AboutI18n::pairs();

	// ── 1. Constants & pairs() shape ──────────────────────────────────────────
	$eq( \AQ\AboutI18n::SEEDED, 'aq_about_i18n_seeded_v1', 'SEEDED option name is aq_about_i18n_seeded_v1' );
	$ok( is_array( $pairs ) && count( $pairs ) >= 11, sprintf( 'pairs() returns non-empty map (%d entries)', count( $pairs ) ) );

	$bad_shape = [];
	$hashes    = [];
	foreach ( $pairs as $en => $tr ) {
		if ( ! is_string( $en ) || trim( $en ) === '' ) {
			$bad_shape[] = 'empty-key';
			continue;
		}
		if (
			! is_array( $tr )
			|| count( $tr ) !== 2
			|| ! array_key_exists( 0, $tr )
			|| ! array_key_exists( 1, $tr )
			|| ! is_string( $tr[0] )
			|| ! is_string( $tr[1] )
			|| trim( $tr[0] ) === ''
			|| trim( $tr[1] ) === ''
			|| $tr[0] === $en
			|| $tr[1] === $en
		) {
			$bad_shape[] = mb_substr( $en, 0, 40 );
		}
		$hashes[ md5( $en ) ] = true;
	}
	$ok(
		$bad_shape === [],
		'every pairs() value is [fa, ar], both non-empty strings, neither equal to English key',
		'bad: ' . implode( ', ', $bad_shape )
	);
	$eq( count( $hashes ), count( $pairs ), 'every pairs() English key hashes to a unique md5' );
	$ok(
		array_key_exists( 'Tehran, 1994', $pairs ) && array_key_exists( 'From the founder', $pairs ),
		'pairs() includes founder-note landmark labels'
	);

	// ── 2. Drift check: every English key appears verbatim in About.tsx ───────
	$about_path = dirname( __DIR__, 4 ) . '/artaquest-web/src/pages/About.tsx';
	$about_src  = is_readable( $about_path ) ? file_get_contents( $about_path ) : false;
	$ok( is_string( $about_src ) && $about_src !== '', 'artaquest-web/src/pages/About.tsx is readable' );

	$missing_keys = [];
	if ( is_string( $about_src ) && $about_src !== '' ) {
		$hay = str_replace( [ '\\"', "\\'" ], [ '"', "'" ], $about_src );
		foreach ( array_keys( $pairs ) as $en ) {
			if ( strpos( $hay, $en ) === false ) {
				$missing_keys[] = mb_substr( $en, 0, 60 );
			}
		}
	}
	$ok(
		$missing_keys === [],
		sprintf( 'all %d English keys in pairs() appear verbatim in About.tsx', count( $pairs ) ),
		'missing: ' . implode( ' | ', $missing_keys )
	);

	// ── 3. seed() behaviour ───────────────────────────────────────────────────
	$expected_rows = count( $pairs ) * 2;

	// 3a. Already seeded option short-circuits with zero DB/option writes.
	$wpdb->reset_all();
	$GLOBALS['T_OPTIONS']      = [ \AQ\AboutI18n::SEEDED => '2026-01-01' ];
	$GLOBALS['T_OPTION_CALLS'] = [];
	$eq( \AQ\AboutI18n::seed(), 'already seeded', 'seed() returns "already seeded" when SEEDED option is set' );
	$eq( $wpdb->inserts, 0, 'seed() does zero inserts when already seeded' );
	$eq( $wpdb->updates, 0, 'seed() does zero updates when already seeded' );
	$eq( count( $wpdb->queries ), 0, 'seed() issues zero DB queries when already seeded' );
	$eq( count( $GLOBALS['T_OPTION_CALLS'] ), 0, 'seed() does not call update_option when already seeded' );
	$eq( count( $wpdb->rows ), 0, 'seed() leaves table untouched when already seeded' );

	// 3b. Fresh seed writes one human row per pair and language (fa + ar) and sets SEEDED option.
	$wpdb->reset_all();
	$GLOBALS['T_OPTIONS']      = [];
	$GLOBALS['T_OPTION_CALLS'] = [];
	$eq( \AQ\AboutI18n::seed(), "seeded $expected_rows rows", "seed() inserts $expected_rows rows on fresh DB" );
	$eq( $wpdb->inserts, $expected_rows, 'seed() inserts one row per (pair, lang)' );
	$eq( $wpdb->updates, 0, 'seed() performs zero updates on fresh DB' );
	$eq( count( $wpdb->rows ), $expected_rows, 'table holds exact expected row count after fresh seed' );

	$rows_ok = true;
	foreach ( $pairs as $en => $tr ) {
		$hash = md5( $en );
		foreach ( [ 'fa' => $tr[0], 'ar' => $tr[1] ] as $lang => $txt ) {
			$row = $wpdb->rows[ $lang . ':' . $hash ] ?? null;
			if (
				! is_array( $row )
				|| $row['lang'] !== $lang
				|| $row['source_hash'] !== $hash
				|| $row['source_text'] !== $en
				|| $row['translated_text'] !== $txt
				|| $row['status'] !== 'human'
				|| ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $row['updated_at'] )
			) {
				$rows_ok = false;
			}
		}
	}
	$ok( $rows_ok, 'every seeded row has exact lang, md5(en), source_text, translated_text, status=human, and UTC timestamp' );
	$ok(
		preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) get_option( \AQ\AboutI18n::SEEDED ) ) === 1,
		'seed() sets SEEDED option to YYYY-MM-DD'
	);
	$eq( count( $GLOBALS['T_OPTION_CALLS'] ), 1, 'seed() calls update_option once' );
	$eq( $GLOBALS['T_OPTION_CALLS'][0]['autoload'], true, 'seed() sets SEEDED option with autoload=true' );

	// 3c. Subsequent non-forced call returns immediately without touching DB.
	$wpdb->reset_counts();
	$GLOBALS['T_OPTION_CALLS'] = [];
	$eq( \AQ\AboutI18n::seed(), 'already seeded', 'second seed() call short-circuits after option is set' );
	$eq( count( $wpdb->queries ), 0, 'second seed() call issues zero DB queries' );
	$eq( count( $GLOBALS['T_OPTION_CALLS'] ), 0, 'second seed() call does not re-write option' );

	// 3d. $force=true re-seeds existing rows via UPDATE, overwrites auto rows, preserves extra columns, no duplicates.
	$sample_en   = 'Tehran, 1994';
	$sample_key  = 'fa:' . md5( $sample_en );
	$wpdb->rows[ $sample_key ]['translated_text'] = 'machine-translated placeholder';
	$wpdb->rows[ $sample_key ]['status']          = 'auto';
	$wpdb->rows[ $sample_key ]['demand']          = 42;
	$wpdb->rows[ $sample_key ]['read_at']         = 1700000000;

	$wpdb->reset_counts();
	$GLOBALS['T_OPTION_CALLS'] = [];
	$eq( \AQ\AboutI18n::seed( true ), "seeded $expected_rows rows", 'seed(true) re-seeds all rows even when SEEDED option is set' );
	$eq( $wpdb->inserts, 0, 'seed(true) performs zero inserts when all rows already exist (idempotent)' );
	$eq( $wpdb->updates, $expected_rows, 'seed(true) updates every existing row in place' );
	$eq( count( $wpdb->rows ), $expected_rows, 'seed(true) creates no duplicate rows' );
	$eq( $wpdb->rows[ $sample_key ]['translated_text'], $pairs[ $sample_en ][0], 'seed(true) restores hand-written translation over auto row' );
	$eq( $wpdb->rows[ $sample_key ]['status'], 'human', 'seed(true) resets status back to human' );
	$eq( $wpdb->rows[ $sample_key ]['demand'], 42, 'seed(true) preserves demand counter on existing row' );
	$eq( $wpdb->rows[ $sample_key ]['read_at'], 1700000000, 'seed(true) preserves read_at timestamp on existing row' );
	$eq( count( $GLOBALS['T_OPTION_CALLS'] ), 1, 'seed(true) refreshes SEEDED option' );

	// 3e. Idempotent upsert on mixed DB (one missing row + rest existing) when option is cleared.
	unset( $wpdb->rows[ $sample_key ] );
	$GLOBALS['T_OPTIONS']      = [];
	$GLOBALS['T_OPTION_CALLS'] = [];
	$wpdb->reset_counts();
	$eq( \AQ\AboutI18n::seed(), "seeded $expected_rows rows", 'seed() succeeds on partially populated table' );
	$eq( $wpdb->inserts, 1, 'seed() inserts only the missing row' );
	$eq( $wpdb->updates, $expected_rows - 1, 'seed() updates the remaining existing rows' );
	$eq( count( $wpdb->rows ), $expected_rows, 'table ends with exact expected row count after partial re-seed' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
