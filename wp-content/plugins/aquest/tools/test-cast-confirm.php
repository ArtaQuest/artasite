<?php
/**
 * ArtaCast confirm gating & silent archive guard (ART-A1).
 *
 *   php wp-content/plugins/aquest/tools/test-cast-confirm.php   (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	function current_user_can( $cap ) { return false; }
	function get_option( $k, $d = false ) { return $d; }
}

namespace {
	use AQ\Cast;

	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Cast.php';

	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) {
		global $fails, $passes;
		if ( $c ) { $passes++; echo "PASS  $l\n"; }
		else { $fails++; echo "FAIL  $l\n"; }
	}

	$complete_academic = [
		'id'           => 101,
		'format'       => 'academic',
		'a_name'       => 'Ayse Yilmaz',
		'a_photo'      => 'https://example.com/p.jpg',
		'g_university' => 'Bilkent University',
		'g_department' => 'Mathematics',
		'g_honor'      => 'high_honor',
		'g_topic'      => 'Topology and proofs',
		'story'        => 'Short bio text.',
		'confirmed_at' => 0,
	];

	$incomplete_academic = $complete_academic;
	$incomplete_academic['a_photo'] = '';

	$incomplete_academic_honor = $complete_academic;
	$incomplete_academic_honor['g_honor'] = '';

	$legacy_empty = [
		'id'      => 102,
		'format'  => '',
		'a_name'  => 'Arash Ashrafnejad',
		'a_photo' => 'https://example.com/a.jpg',
	];

	$legacy_couple = [
		'id'     => 103,
		'format' => 'couple',
		'a_name' => 'Legacy Guest',
	];

	// 1. confirm_guard rejects legacy rows with 409 legacy_format
	$g1 = Cast::confirm_guard( $legacy_empty );
	t_ok( is_array( $g1 ) && $g1[0] === 'legacy_format' && $g1[2] === 409, 'test_confirm_rejects_legacy_empty_format' );

	$g2 = Cast::confirm_guard( $legacy_couple );
	t_ok( is_array( $g2 ) && $g2[0] === 'legacy_format' && $g2[2] === 409, 'test_confirm_rejects_legacy_couple_format' );

	// 2. confirm_guard rejects incomplete academic rows with 409 incomplete
	$g3 = Cast::confirm_guard( $incomplete_academic );
	t_ok( is_array( $g3 ) && $g3[0] === 'incomplete' && $g3[2] === 409, 'test_confirm_rejects_incomplete_missing_photo' );

	$g4 = Cast::confirm_guard( $incomplete_academic_honor );
	t_ok( is_array( $g4 ) && $g4[0] === 'incomplete' && $g4[2] === 409, 'test_confirm_rejects_incomplete_missing_honor' );

	// 3. confirm_guard allows complete academic row
	$g5 = Cast::confirm_guard( $complete_academic );
	t_ok( null === $g5, 'test_confirm_allows_complete_academic' );

	// 4. silent archive allowed ONLY for legacy rows with silent=1; ignored for academic rows
	t_ok( Cast::should_silent_archive( $legacy_empty, 1 ) === true, 'test_silent_archive_allowed_for_legacy_empty' );
	t_ok( Cast::should_silent_archive( $legacy_couple, 1 ) === true, 'test_silent_archive_allowed_for_legacy_couple' );
	t_ok( Cast::should_silent_archive( $legacy_empty, 0 ) === false, 'test_decline_without_silent_sends_mail_for_legacy' );
	t_ok( Cast::should_silent_archive( $complete_academic, 1 ) === false, 'test_silent_ignored_for_academic_row' );
	t_ok( Cast::should_silent_archive( $incomplete_academic, 1 ) === false, 'test_silent_ignored_for_incomplete_academic_row' );
	t_ok( Cast::should_silent_archive( $complete_academic, 0 ) === false, 'test_decline_allowed_for_academic_row' );

	echo "\nTotal: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
