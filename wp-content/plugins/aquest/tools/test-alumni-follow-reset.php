<?php
// php wp-content/plugins/aquest/tools/test-alumni-follow-reset.php — pf_clear_ids / pf_restore_ids / legacy maps, no WordPress needed.
namespace AQ;
define( 'ABSPATH', __DIR__ );
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
require __DIR__ . '/../src/AlumniSearch.php';
$ok = 0; $n = 0;
$t = function ( $name, $c ) use ( &$ok, &$n ) { $n++; $ok += $c ? 1 : 0; echo ( $c ? 'PASS ' : 'FAIL ' ) . $name . "\n"; };

$map = [
	1 => [ 'instagram' => '2026-10-01 10:00:00', 'x' => '2026-10-01 10:00:00', 'linkedin' => '2026-10-30 12:00:00' ],
	2 => [ 'instagram' => '2026-10-02 11:00:00' ],
	3 => [ 'github' => '2026-10-03 09:00:00' ],
];

$c = AlumniSearch::pf_clear_ids( $map, [ 1, 2, 99 ], 'instagram' );
$t( 'clears instagram on 1 and 2', ! isset( $c[1]['instagram'] ) && ! isset( $c[2] ) );
$t( 'keeps x and linkedin on 1', ( $c[1]['x'] ?? '' ) === '2026-10-01 10:00:00' && ( $c[1]['linkedin'] ?? '' ) === '2026-10-30 12:00:00' );
$t( 'leaves person 3 and original map alone', ( $c[3]['github'] ?? '' ) === '2026-10-03 09:00:00' && isset( $map[1]['instagram'] ) && isset( $map[2] ) );

$t( 'refuses linkedin clear', AlumniSearch::pf_clear_ids( $map, [ 1 ], 'linkedin' ) === $map );
$t( 'refuses empty/unknown platform clear', AlumniSearch::pf_clear_ids( $map, [ 1 ], '' ) === $map );

$r = AlumniSearch::pf_restore_ids( $c, [ [ 'id' => 1, 'followed_at' => '2026-10-01 10:00:00' ], [ 'id' => 2, 'followed_at' => '2026-10-02 11:00:00' ] ], 'instagram' );
$t( 'restore keeps original instagram timestamps', ( $r[1]['instagram'] ?? '' ) === '2026-10-01 10:00:00' && ( $r[2]['instagram'] ?? '' ) === '2026-10-02 11:00:00' );
$t( 'restore does not drop x/linkedin', ( $r[1]['x'] ?? '' ) === '2026-10-01 10:00:00' && ( $r[1]['linkedin'] ?? '' ) === '2026-10-30 12:00:00' );
$t( 'refuses linkedin restore', AlumniSearch::pf_restore_ids( $c, [ 1 => '2026-10-01 10:00:00' ], 'linkedin' ) === $c );

$skip = AlumniSearch::pf_restore_ids( $c, [ [ 'id' => 2, 'followed_at' => 'not-a-date' ], [ 'id' => 0, 'followed_at' => '2026-10-02 11:00:00' ] ], 'instagram' );
$t( 'invalid timestamps and ids are skipped', $skip === $c );

$pairs = AlumniSearch::follows_item_pairs( [ 4 => '2026-11-01 08:00:00', 5 => [ 'followed_at' => '2026-11-02 08:00:00' ], 6 => 'nope' ] );
$t( 'pairs from map + nested followed_at', ( $pairs[4] ?? '' ) === '2026-11-01 08:00:00' && ( $pairs[5] ?? '' ) === '2026-11-02 08:00:00' && ! isset( $pairs[6] ) );

$leg = AlumniSearch::legacy_clear_ids( [ 1 => '2026-10-01 10:00:00', 2 => '2026-10-02 11:00:00', 3 => '2026-10-03 09:00:00' ], [ 1, 2 ] );
$t( 'legacy clear drops only named ids', ! isset( $leg[1] ) && ! isset( $leg[2] ) && ( $leg[3] ?? '' ) === '2026-10-03 09:00:00' );
$back = AlumniSearch::legacy_restore_ids( $leg, [ [ 'id' => 1, 'followed_at' => '2026-10-01 10:00:00' ] ] );
$t( 'legacy restore uses original timestamp', ( $back[1] ?? '' ) === '2026-10-01 10:00:00' && ( $back[3] ?? '' ) === '2026-10-03 09:00:00' );

echo "$ok/$n passed\n"; exit( $ok === $n ? 0 : 1 );
