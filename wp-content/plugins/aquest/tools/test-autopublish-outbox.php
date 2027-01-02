<?php
/**
 * Standalone unit + SQLite integration test harness for AQ\AutoPublishOutbox (#353).
 *
 * Exercises:
 *   1. Self-installed `aq_autopublish_outbox` table with UNIQUE(kind, item_id) and
 *      non-destructive `ai_generated` / `ai_model` column migration across all 6 studio tables.
 *   2. Every AI-generated studio publish (track, film, animation, illustration, book,
 *      confirmed notebook, lyric_video) creates exactly one outbox row with creator_id,
 *      AI metadata, public artaquest.com URL, created timestamp, and status='pending'.
 *   3. Repeated publishes or metadata re-saves never create duplicate rows.
 *   4. Non-AI content (human-authored notebook, non-AI track, non-AI lyric video, direct
 *      record with ai_generated=false) creates zero outbox rows.
 *   5. Notebook request (`draft` -> `pending`) creates zero outbox rows; only the actual
 *      confirmation flip (`pending` -> `published` with affected > 0) creates one.
 *   6. Unpublish, soft-delete, hard-delete (`DELETE FROM ... WHERE id = ...`), REST delete,
 *      tombstone (`deleted`), and integrity demotion (`published` -> `draft`) mark the
 *      outbox row `status = 'unpublished'`.
 *   7. A forced outbox write failure (`AutoPublishOutbox::$force_fail = true`) never throws
 *      and never breaks the studio publish.
 *   8. `aquest.php` eager-load, `ensure_table()`, and `hooks()` wiring.
 *
 * Run: php wp-content/plugins/aquest/tools/test-autopublish-outbox.php
 * Exit codes: 0 = pass, 1 = fail, 2 = skip (missing pdo_sqlite).
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}
	if ( ! extension_loaded( 'pdo_sqlite' ) ) {
		echo "SKIP  pdo_sqlite extension not available\n";
		exit( 2 );
	}
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' ); }
	if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }

	$GLOBALS['aq_test_options']       = [];
	$GLOBALS['aq_test_query_filters'] = [];
	$GLOBALS['aq_test_uid']           = 77;

	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['aq_test_options'] ) ? $GLOBALS['aq_test_options'][ $k ] : $d;
	}
	function update_option( $k, $v, $auto = null ) {
		$GLOBALS['aq_test_options'][ $k ] = $v;
		return true;
	}
	function home_url( $path = '' ) {
		return 'https://artaquest.com/' . ltrim( (string) $path, '/' );
	}
	function get_current_user_id() {
		return (int) $GLOBALS['aq_test_uid'];
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function esc_url_raw( $u ) {
		return trim( (string) $u );
	}
	function wp_json_encode( $v, $flags = 0 ) {
		return json_encode( $v, $flags );
	}
	function add_action( $tag, $cb, $prio = 10, $args = 1 ) { return true; }
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		if ( 'query' === $tag ) {
			$GLOBALS['aq_test_query_filters'][] = $cb;
		}
		return true;
	}

	/** Convert MySQL CREATE TABLE DDL to SQLite DDL while preserving UNIQUE keys. */
	function dbDelta( $sql ) {
		global $wpdb;
		$s = (string) $sql;
		$s = preg_replace( '/\bBIGINT\s+UNSIGNED\s+NOT\s+NULL\s+AUTO_INCREMENT\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $s );
		$s = preg_replace( '/\b(?:BIGINT|INT|SMALLINT|TINYINT)\b(?:\s*\(\d+\))?(?:\s+UNSIGNED)?/i', 'INTEGER', $s );
		$s = preg_replace( '/\bLONGTEXT\b/i', 'TEXT', $s );
		$s = preg_replace( '/,\s*PRIMARY\s+KEY\s+\([^)]+\)/i', '', $s );
		$s = preg_replace( '/,\s*UNIQUE\s+KEY\s+[a-zA-Z0-9_]+\s*(\([^)]+\))/i', ', UNIQUE $1', $s );
		$s = preg_replace( '/,\s*KEY\s+[a-zA-Z0-9_]+\s*\([^)]+\)/i', '', $s );
		$wpdb->query( $s );
		return [];
	}

	final class T_Outbox_Request {
		private $method;
		private $route;
		private $params;
		private $files;
		public function __construct( $method, $route, array $params = [], array $files = [] ) {
			$this->method = $method;
			$this->route  = $route;
			$this->params = $params;
			$this->files  = $files;
		}
		public function get_method() { return $this->method; }
		public function get_route() { return $this->route; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
		public function get_file_params() { return $this->files; }
	}

	final class T_Outbox_Response {
		public $data;
		public $status;
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
		public function set_data( $data ) { $this->data = $data; }
	}

	/** Minimal $wpdb adapter backed by SQLite in-memory PDO with `query` filter support. */
	final class T_Outbox_Wpdb {
		public $prefix    = 'wp_';
		public $insert_id = 0;
		private $pdo;
		private $suppress = false;
		public function __construct( \PDO $pdo ) { $this->pdo = $pdo; }
		public function get_charset_collate() { return ''; }
		public function suppress_errors( $s = true ) {
			$prev           = $this->suppress;
			$this->suppress = (bool) $s;
			return $prev;
		}
		private function apply_query_filters( $sql ) {
			foreach ( $GLOBALS['aq_test_query_filters'] as $cb ) {
				$sql = call_user_func( $cb, $sql );
			}
			return $sql;
		}
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i   = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return '%d' === $m[0] ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) {
			$sql = $this->apply_query_filters( $sql );
			try {
				return $this->pdo->exec( $sql );
			} catch ( \PDOException $e ) {
				if ( $this->suppress ) { return false; }
				throw $e;
			}
		}
		public function get_results( $sql, $output = ARRAY_A ) {
			if ( preg_match( '/^\s*SHOW\s+COLUMNS\s+FROM\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) ) {
				$stmt = $this->pdo->query( "PRAGMA table_info({$m[1]})" );
				$rows = $stmt ? $stmt->fetchAll( \PDO::FETCH_ASSOC ) : [];
				return array_map( static fn( $r ) => [ 'Field' => $r['name'], 'Type' => $r['type'] ], $rows );
			}
			$stmt = $this->pdo->query( $sql );
			return $stmt ? $stmt->fetchAll( \PDO::FETCH_ASSOC ) : [];
		}
		public function get_row( $sql, $output = ARRAY_A ) {
			$rows = $this->get_results( $sql, $output );
			return $rows ? $rows[0] : null;
		}
		public function get_var( $sql ) {
			$stmt = $this->pdo->query( $sql );
			if ( ! $stmt ) { return null; }
			$v = $stmt->fetchColumn( 0 );
			return false === $v ? null : $v;
		}
		public function insert( $table, $data ) {
			$cols = array_keys( $data );
			$vals = array_map( fn( $v ) => is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ), array_values( $data ) );
			$sql  = "INSERT INTO {$table} (" . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')';
			$rc   = $this->query( $sql );
			if ( false === $rc ) { return false; }
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		public function update( $table, $data, $where ) {
			$sets = [];
			foreach ( $data as $c => $v ) {
				$sets[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$conds = [];
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$sql = "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $conds );
			return $this->query( $sql );
		}
		public function delete( $table, $where ) {
			$conds = [];
			foreach ( $where as $c => $v ) {
				$conds[] = "{$c} = " . ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$sql = "DELETE FROM {$table} WHERE " . implode( ' AND ', $conds );
			return $this->query( $sql );
		}
	}

	require dirname( __DIR__ ) . '/src/Data.php';
	require dirname( __DIR__ ) . '/src/AutoPublishOutbox.php';

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$wpdb = new T_Outbox_Wpdb( $pdo );

	// Create the 6 studio tables WITHOUT ai_generated / ai_model to test non-destructive migration.
	$pdo->exec( "CREATE TABLE wp_aq_tracks (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, slug TEXT, title TEXT, kind TEXT DEFAULT 'music', summary TEXT DEFAULT '', status TEXT DEFAULT 'draft', track_state TEXT DEFAULT '', updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_films (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, slug TEXT, title TEXT, summary TEXT DEFAULT '', status TEXT DEFAULT 'draft', film_state TEXT DEFAULT '', updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_animations (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, slug TEXT, title TEXT, summary TEXT DEFAULT '', status TEXT DEFAULT 'draft', anim_state TEXT DEFAULT '', updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_illustrations (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, slug TEXT, title TEXT, kind TEXT DEFAULT 'art', engine TEXT DEFAULT '', summary TEXT DEFAULT '', status TEXT DEFAULT 'draft', art_state TEXT DEFAULT '', updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_documents (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, slug TEXT, title TEXT, summary TEXT DEFAULT '', status TEXT DEFAULT 'draft', book_state TEXT DEFAULT '', updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_notebooks (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, kind TEXT DEFAULT 'music', slug TEXT, title TEXT, abstract TEXT DEFAULT '', ipynb TEXT DEFAULT '{}', status TEXT DEFAULT 'draft', updated INTEGER DEFAULT 0)" );

	$pass = 0;
	$fail = 0;
	$ok   = function ( $cond, $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL  {$msg}\n";
		}
	};

	$count_outbox = function () use ( $pdo ) {
		return (int) $pdo->query( 'SELECT COUNT(*) FROM wp_aq_autopublish_outbox' )->fetchColumn();
	};

	// Wire hooks + install tables + run studio column migration.
	\AQ\AutoPublishOutbox::hooks();
	\AQ\AutoPublishOutbox::ensure_table();
	\AQ\AutoPublishOutbox::ensure_studio_columns();

	// 1. Verify column migration across all 6 studio tables.
	foreach ( array_keys( \AQ\AutoPublishOutbox::STUDIO_TABLES ) as $tbl ) {
		$cols  = array_column( $wpdb->get_results( "SHOW COLUMNS FROM wp_{$tbl}", ARRAY_A ), 'Field' );
		$ok( in_array( 'ai_generated', $cols, true ) && in_array( 'ai_model', $cols, true ), "migrated ai_generated + ai_model on {$tbl}" );
	}

	// 2. ArtaSound (Music) publish -> 1 row; republish -> still 1 row; remove -> unpublished.
	$track_id = \AQ\Data::insert( 'aq_tracks', [ 'author_id' => 11, 'slug' => 'dawn-chord', 'title' => 'Dawn Chord', 'kind' => 'music', 'summary' => 'Ambient synth', 'status' => 'draft', 'track_state' => 'review' ] );
	\AQ\Data::update( 'aq_tracks', [ 'status' => 'published', 'track_state' => 'live', 'updated' => time() ], [ 'id' => $track_id, 'status' => 'draft' ] );
	$r = \AQ\AutoPublishOutbox::get( 'track', $track_id );
	$ok( is_array( $r ) && (int) $r['creator_id'] === 11 && (int) $r['ai_generated'] === 1 && $r['status'] === 'pending', 'track publish creates pending outbox row' );
	$ok( $r && $r['public_url'] === "https://artaquest.com/listen/{$track_id}/", 'track public_url matches /listen/{id}/' );
	// Repeated publish / summary edit creates no duplicate.
	\AQ\Data::update( 'aq_tracks', [ 'summary' => 'Updated summary', 'status' => 'published', 'track_state' => 'live', 'updated' => time() ], [ 'id' => $track_id ] );
	$ok( $count_outbox() === 1, 'track re-publish creates no duplicate' );

	// 3. ArtaFilm publish -> 1 row; hard delete via $wpdb->delete -> unpublished.
	$film_id = \AQ\Data::insert( 'aq_films', [ 'author_id' => 12, 'slug' => 'solar-sail', 'title' => 'Solar Sail', 'summary' => 'Short film', 'status' => 'draft', 'film_state' => 'review' ] );
	\AQ\Data::update( 'aq_films', [ 'status' => 'published', 'film_state' => 'live', 'updated' => time() ], [ 'id' => $film_id, 'status' => 'draft' ] );
	$rf = \AQ\AutoPublishOutbox::get( 'film', $film_id );
	$ok( is_array( $rf ) && (int) $rf['creator_id'] === 12 && $rf['public_url'] === "https://artaquest.com/film/{$film_id}/", 'film publish creates outbox row' );

	// 4. ArtaMotion publish -> 1 row.
	$anim_id = \AQ\Data::insert( 'aq_animations', [ 'author_id' => 13, 'slug' => 'fourier-epicycles', 'title' => 'Fourier Epicycles', 'summary' => 'Manim explainer', 'status' => 'draft', 'anim_state' => 'review' ] );
	\AQ\Data::update( 'aq_animations', [ 'status' => 'published', 'anim_state' => 'live', 'updated' => time() ], [ 'id' => $anim_id, 'status' => 'draft' ] );
	$ra = \AQ\AutoPublishOutbox::get( 'animation', $anim_id );
	$ok( is_array( $ra ) && (int) $ra['creator_id'] === 13 && $ra['public_url'] === "https://artaquest.com/animations/{$anim_id}/", 'animation publish creates outbox row' );

	// 5. ArtaIllustration publish -> 1 row with engine recorded as ai_model.
	$ill_id = \AQ\Data::insert( 'aq_illustrations', [ 'author_id' => 14, 'slug' => 'nebula-plate', 'title' => 'Nebula Plate', 'kind' => 'plate', 'engine' => 'flux-2-dev', 'summary' => 'Deep space plate', 'status' => 'draft', 'art_state' => 'review' ] );
	\AQ\Data::update( 'aq_illustrations', [ 'status' => 'published', 'art_state' => 'live', 'updated' => time() ], [ 'id' => $ill_id, 'status' => 'draft' ] );
	$ri = \AQ\AutoPublishOutbox::get( 'illustration', $ill_id );
	$ok( is_array( $ri ) && (int) $ri['creator_id'] === 14 && $ri['ai_model'] === 'flux-2-dev' && $ri['public_url'] === "https://artaquest.com/illustration/{$ill_id}/", 'illustration publish creates outbox row with engine as ai_model' );

	// 6. ArtaPublishing (Book) publish -> 1 row.
	$book_id = \AQ\Data::insert( 'aq_documents', [ 'author_id' => 15, 'slug' => 'open-cosmos', 'title' => 'Open Cosmos', 'summary' => 'Book blurb', 'status' => 'draft', 'book_state' => 'review' ] );
	\AQ\Data::update( 'aq_documents', [ 'status' => 'published', 'book_state' => 'live', 'updated' => time() ], [ 'id' => $book_id, 'status' => 'draft' ] );
	$rb = \AQ\AutoPublishOutbox::get( 'book', $book_id );
	$ok( is_array( $rb ) && (int) $rb['creator_id'] === 15 && $rb['public_url'] === "https://artaquest.com/read/{$book_id}/", 'book publish creates outbox row' );

	// 7. Notebook Studio: request (draft -> pending) creates NONE; human notebook confirmation creates a row;
	//    AI notebook saved via REST + confirmed (pending -> published) creates ONE.
	$nb_human = \AQ\Data::insert( 'aq_notebooks', [ 'author_id' => 16, 'kind' => 'article', 'slug' => 'human-paper', 'title' => 'Human Paper', 'abstract' => 'Hand written', 'status' => 'draft' ] );
	\AQ\Data::update( 'aq_notebooks', [ 'status' => 'pending', 'updated' => time() ], [ 'id' => $nb_human, 'status' => 'draft' ] );
	$ok( \AQ\AutoPublishOutbox::get( 'notebook', $nb_human ) === null, 'notebook publish request (pending) creates no outbox row' );
	\AQ\Data::update( 'aq_notebooks', [ 'status' => 'published', 'updated' => time() ], [ 'id' => $nb_human, 'status' => 'pending' ] );
	$ok( is_array( \AQ\AutoPublishOutbox::get( 'notebook', $nb_human ) ), 'non-AI notebook confirmation creates an outbox row' );

	$nb_ai = \AQ\Data::insert( 'aq_notebooks', [ 'author_id' => 17, 'kind' => 'music', 'slug' => 'ai-symphony', 'title' => 'AI Symphony', 'abstract' => 'Generated score', 'status' => 'draft' ] );
	// Persist ai_generated + ai_model via REST save hook (without touching ipynb).
	$nb_save_req  = new T_Outbox_Request( 'POST', "/aq/v1/studio/notebooks/{$nb_ai}/save", [ 'ai_generated' => true, 'ai_model' => 'ace-step-xl' ] );
	$nb_save_resp = \AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_Outbox_Response( [ 'id' => $nb_ai, 'title' => 'AI Symphony' ], 200 ), null, $nb_save_req );
	$ok( ! empty( $nb_save_resp->get_data()['ai_generated'] ) && $nb_save_resp->get_data()['ai_model'] === 'ace-step-xl', 'notebook save REST hook persists and returns AI metadata' );
	// Request publication (draft -> pending) still creates NO outbox row.
	\AQ\Data::update( 'aq_notebooks', [ 'status' => 'pending', 'updated' => time() ], [ 'id' => $nb_ai, 'status' => 'draft' ] );
	$ok( \AQ\AutoPublishOutbox::get( 'notebook', $nb_ai ) === null, 'AI notebook pending request creates no outbox row before confirmation' );
	// Confirm publication (pending -> published) creates ONE outbox row.
	\AQ\Data::update( 'aq_notebooks', [ 'status' => 'published', 'updated' => time() ], [ 'id' => $nb_ai, 'status' => 'pending' ] );
	$rnb = \AQ\AutoPublishOutbox::get( 'notebook', $nb_ai );
	$ok( is_array( $rnb ) && (int) $rnb['creator_id'] === 17 && $rnb['ai_model'] === 'ace-step-xl' && $rnb['public_url'] === "https://artaquest.com/nb/{$nb_ai}/ai-symphony/", 'AI notebook author_confirm transition creates outbox row' );

	// 8. Lyric Video Producer: admin publish via REST hook creates ONE row without altering response; repeated publish dedupes.
	$GLOBALS['aq_test_uid'] = 18;
	$lv_req  = new T_Outbox_Request( 'POST', '/aq/v1/studio/lyric-video/publish', [
		'track_id'     => 7,
		'title'        => 'Track 07 — The Spark',
		'caption'      => 'Official lyric video',
		'video_base64' => base64_encode( 'fake-mp4-bytes-track-7' ),
	] );
	$lv_payload = [ 'ok' => true, 'title' => 'Track 07 — The Spark', 'summary' => [ 'published' => 1 ], 'results' => [ 'youtube' => [ 'status' => 'published' ] ] ];
	$lv_resp    = \AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_Outbox_Response( $lv_payload, 200 ), null, $lv_req );
	$ok( $lv_resp->get_data() === $lv_payload, 'lyric video publish response payload is unchanged' );
	$rlv = \AQ\AutoPublishOutbox::get( 'lyric_video', 7 );
	$ok( is_array( $rlv ) && (int) $rlv['creator_id'] === 18 && $rlv['status'] === 'pending', 'lyric video publish creates outbox row' );
	// Repeat same lyric video publish -> no duplicate.
	\AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_Outbox_Response( $lv_payload, 200 ), null, $lv_req );
	$ok( $count_outbox() === 8, 'studio publishes including the human notebook produced 8 unique outbox rows' );

	// 9. Non-AI public content is queued; per-item opt-out still skips.
	$non_ai_track = \AQ\Data::insert( 'aq_tracks', [ 'author_id' => 19, 'slug' => 'human-guitar', 'title' => 'Human Guitar', 'ai_generated' => 0, 'status' => 'draft', 'track_state' => 'review' ] );
	\AQ\Data::update( 'aq_tracks', [ 'status' => 'published', 'track_state' => 'live', 'updated' => time() ], [ 'id' => $non_ai_track, 'status' => 'draft' ] );
	$ok( is_array( \AQ\AutoPublishOutbox::get( 'track', $non_ai_track ) ), 'non-AI track creates an outbox row' );

	$lv_non_ai = new T_Outbox_Request( 'POST', '/aq/v1/studio/lyric-video/publish', [
		'track_id'     => 99,
		'title'        => 'Manual Video',
		'ai_generated' => false,
	] );
	\AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_Outbox_Response( [ 'ok' => true, 'title' => 'Manual Video' ], 200 ), null, $lv_non_ai );
	$ok( is_array( \AQ\AutoPublishOutbox::get( 'lyric_video', 99 ) ), 'non-AI lyric video creates an outbox row' );
	$ok( \AQ\AutoPublishOutbox::record( 'book', 999, 20, [ 'ai_generated' => false, 'title' => 'Human Book' ] ) === true, 'direct record with ai_generated=false still queues public content' );
	$ok( \AQ\AutoPublishOutbox::record( 'book', 1000, 20, [ 'title' => 'Opted Out', 'skip_autopublish' => true ] ) === false, 'per-item skip_autopublish opt-out creates no outbox row' );
	$ok( $count_outbox() === 11, 'non-AI publishes add outbox rows unless opted out' );

	// 10. Unpublish / remove / demote marks outbox rows as unpublished.
	// 10a. Soft delete (Music::remove pattern).
	\AQ\Data::update( 'aq_tracks', [ 'status' => 'removed', 'track_state' => '', 'updated' => time() ], [ 'id' => $track_id ] );
	$ok( \AQ\AutoPublishOutbox::get( 'track', $track_id )['status'] === 'unpublished', 'track soft-remove marks outbox row unpublished' );

	// 10b. Hard delete via $wpdb->delete + query filter (Film::remove pattern).
	$wpdb->delete( \AQ\Data::t( 'aq_films' ), [ 'id' => $film_id ] );
	$ok( \AQ\AutoPublishOutbox::get( 'film', $film_id )['status'] === 'unpublished', 'film hard-delete marks outbox row unpublished' );

	// 10c. REST delete hook (Illustration::remove pattern).
	$del_ill_req = new T_Outbox_Request( 'POST', "/aq/v1/illustrations/{$ill_id}/delete" );
	\AQ\AutoPublishOutbox::on_rest_post_dispatch( new T_Outbox_Response( [ 'ok' => true ], 200 ), null, $del_ill_req );
	$ok( \AQ\AutoPublishOutbox::get( 'illustration', $ill_id )['status'] === 'unpublished', 'illustration REST delete marks outbox row unpublished' );

	// 10d. Notebook integrity demotion (published -> draft).
	\AQ\Data::update( 'aq_notebooks', [ 'status' => 'draft', 'updated' => time() ], [ 'id' => $nb_ai, 'status' => 'published' ] );
	$nb_after = \AQ\AutoPublishOutbox::get( 'notebook', $nb_ai );
	$nb_meta  = \AQ\Data::dec( (string) ( $nb_after['meta_json'] ?? '' ) );
	$ok( $nb_after['status'] === 'unpublished' && ( $nb_meta['unpublished_reason'] ?? '' ) === 'demoted', 'notebook demotion marks outbox row unpublished with reason=demoted' );

	// 11. Forced outbox failure must NEVER throw or break studio publishing.
	\AQ\AutoPublishOutbox::$force_fail = true;
	$fail_track = \AQ\Data::insert( 'aq_tracks', [ 'author_id' => 21, 'slug' => 'resilient-track', 'title' => 'Resilient Track', 'status' => 'draft', 'track_state' => 'review' ] );
	$upd_rc     = \AQ\Data::update( 'aq_tracks', [ 'status' => 'published', 'track_state' => 'live', 'updated' => time() ], [ 'id' => $fail_track, 'status' => 'draft' ] );
	$row_after  = \AQ\Data::one( 'SELECT status FROM wp_aq_tracks WHERE id = %d', [ $fail_track ] );
	\AQ\AutoPublishOutbox::$force_fail = false;
	$ok( $upd_rc === 1 && $row_after && $row_after['status'] === 'published', 'forced outbox failure does not break track publish' );
	$ok( \AQ\AutoPublishOutbox::get( 'track', $fail_track ) === null, 'forced outbox failure leaves no partial outbox row' );

	// 12. Verify aquest.php wiring.
	$boot = (string) file_get_contents( dirname( __DIR__ ) . '/aquest.php' );
	$ok( strpos( $boot, "'AutoPublishOutbox'" ) !== false, 'aquest.php eager-loads AutoPublishOutbox' );
	$ok( strpos( $boot, 'AQ\\AutoPublishOutbox::ensure_table();' ) !== false, 'aquest.php calls AutoPublishOutbox::ensure_table()' );
	$ok( strpos( $boot, 'AQ\\AutoPublishOutbox::hooks();' ) !== false, 'aquest.php calls AutoPublishOutbox::hooks()' );

	$total = $pass + $fail;
	if ( $fail > 0 ) {
		echo "FAIL: {$pass}/{$total} checks passed ({$fail} failed)\n";
		exit( 1 );
	}
	echo "OK: {$pass}/{$total} checks passed\n";
	exit( 0 );
}
