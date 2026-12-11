<?php
/**
 * Telemetry args must accept fractional WPM. WordPress rejects a float when
 * the REST arg type is integer (400 rest_invalid_param).
 *
 *   php wp-content/plugins/aquest/tools/test-cast-telemetry-schema.php
 */
$src = file_get_contents( dirname( __DIR__ ) . '/artacast/class-aq-cast-rest.php' );
if ( $src === false ) {
	fwrite( STDERR, "FAIL could not read class-aq-cast-rest.php\n" );
	exit( 1 );
}

$fail = 0;
foreach ( array( 'wpmCurrent', 'wpmStd' ) as $field ) {
	$ok = (bool) preg_match(
		"/'" . $field . "'\\s*=>\\s*\\[[^\\]]*?'type'\\s*=>\\s*'number'/s",
		$src
	);
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL {$field} schema type is not number\n" );
		$fail++;
	}
}

if ( preg_match( "/'wpmCurrent'\\s*=>[^\\n]*\\(int\\)/", $src ) ) {
	fwrite( STDERR, "FAIL wpmCurrent is still cast to int\n" );
	$fail++;
}
if ( ! preg_match( "/'wpmCurrent'\\s*=>[^\\n]*\\(float\\)/", $src ) ) {
	fwrite( STDERR, "FAIL wpmCurrent ingest does not keep a float\n" );
	$fail++;
}
if ( ! preg_match( "/'wpmCurrent'\\s*=>\\s*148\\.0\\s*,/", $src ) ) {
	fwrite( STDERR, "FAIL idle wpmCurrent fallback is not a float\n" );
	$fail++;
}

if ( $fail ) {
	exit( 1 );
}
echo "cast telemetry schema ok (wpmCurrent and wpmStd are number)\n";
