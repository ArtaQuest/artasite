<?php
/**
 * Schema 1.91.1 — Cast::migrate_rule_copy(): the hosts' 'artacast' booking rules that still carry
 * the couples-era title/blurb get the academic ones; a host's own wording, and any other rule, is
 * left alone; a second run changes nothing. Real Cast.php over SQLite.
 *
 *   php wp-content/plugins/aquest/tools/test-cast-migrate.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) { echo "SKIP  pdo_sqlite is not installed (CI has it)\n"; exit( 2 ); }
	define( 'ABSPATH', __DIR__ . '/' );
	final class T_Wpdb {
		public $prefix = 'wp_'; private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0; $pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) { $n = $this->pdo->exec( $sql ); return $n === false ? false : $n; }
	}
	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );
	require dirname( __DIR__ ) . '/src/Cast.php';

	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }

	$pdo->exec( "CREATE TABLE wp_aq_meet_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, slug TEXT, title TEXT, blurb TEXT, updated INTEGER DEFAULT 0)" );
	$ins = $pdo->prepare( 'INSERT INTO wp_aq_meet_rules (user_id, slug, title, blurb) VALUES (?, ?, ?, ?)' );
	$ins->execute( [ 1, 'artacast', \AQ\Cast::OLD_RULE_TITLE, \AQ\Cast::OLD_RULE_BLURB ] );       // couples defaults
	$ins->execute( [ 2, 'artacast', 'My own show hours', 'Written by the host.' ] );               // a host's edit
	$ins->execute( [ 3, 'office', \AQ\Cast::OLD_RULE_TITLE, \AQ\Cast::OLD_RULE_BLURB ] );        // not the show's rule
	$ins->execute( [ 4, 'artacast', 'Kept title', \AQ\Cast::OLD_RULE_BLURB ] );                   // blurb only
	$get = fn( $id ) => $pdo->query( "SELECT * FROM wp_aq_meet_rules WHERE id = $id" )->fetch( \PDO::FETCH_ASSOC );

	t_ok( \AQ\Cast::migrate_rule_copy() === 3, 'three values replaced' );
	t_ok( $get( 1 )['title'] === \AQ\Cast::RULE_DEFAULTS['title'] && $get( 1 )['blurb'] === \AQ\Cast::RULE_DEFAULTS['blurb'] && (int) $get( 1 )['updated'] > 0, 'the couples defaults become the academic ones' );
	t_ok( $get( 2 )['title'] === 'My own show hours' && $get( 2 )['blurb'] === 'Written by the host.', "a host's own wording is untouched" );
	t_ok( $get( 3 )['blurb'] === \AQ\Cast::OLD_RULE_BLURB, 'other rules are untouched' );
	t_ok( $get( 4 )['title'] === 'Kept title' && $get( 4 )['blurb'] === \AQ\Cast::RULE_DEFAULTS['blurb'], 'title and blurb are matched separately' );
	t_ok( strpos( \AQ\Cast::RULE_DEFAULTS['blurb'], 'couple' ) === false, 'the new blurb is not about couples' );
	t_ok( \AQ\Cast::migrate_rule_copy() === 0, 'idempotent: a second run changes nothing' );

	echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
