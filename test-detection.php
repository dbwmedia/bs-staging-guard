<?php
/**
 * Mini-Harness: prüft ausschliesslich die Umgebungserkennung.
 * Ruft das MU-Plugin mit gestubbten WP-Funktionen auf.
 */

define( 'ABSPATH', '/tmp/wp/' );
define( 'WP_CONTENT_DIR', '/tmp/wp/wp-content' );

$GLOBALS['stub_siteurl'] = '';
$GLOBALS['stub_env']     = 'production';

function wp_unslash( $v ) { return $v; }
function get_option( $k, $d = false ) { return 'siteurl' === $k ? $GLOBALS['stub_siteurl'] : $d; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function add_filter( ...$a ) { return true; }
function add_action( ...$a ) { return true; }
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function wp_get_environment_type() { return $GLOBALS['stub_env']; }
function wp_mkdir_p( $d ) { return true; }
function esc_html( $s ) { return $s; }
function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
function __return_true() { return true; }
function __return_false() { return false; }
function __return_zero() { return 0; }
function __return_null() { return null; }
function wp_robots_no_robots( $r ) { return $r; }

require __DIR__ . '/bs-staging-guard.php';

$reflection = new ReflectionClass( 'BS_Staging_Guard' );
$detect     = $reflection->getMethod( 'detect_staging' );
$detect->setAccessible( true );

$cases = array(
	// host,                                 siteurl,                                   env,           erwartet
	array( 'www.berlin-bootsschule.de',      '',                                        'production',  false ),
	array( 'berlin-bootsschule.de',          '',                                        'production',  false ),
	array( 'BERLIN-BOOTSSCHULE.DE',          '',                                        'staging',     false ), // Live schlägt alles
	array( 'staging.berlin-bootsschule.de',  '',                                        'production',  true ),
	array( 'staging.berlin-bootsschule.de:8080', '',                                    'production',  true ),
	array( 'localhost',                      '',                                        'production',  true ),
	array( 'bootsschule.local',              '',                                        'production',  true ),
	array( 'irgendwas.de',                   '',                                        'staging',     true ),
	array( 'irgendwas.de',                   '',                                        'production',  false ), // unklar -> aus
	array( '',                               '',                                        'production',  false ), // kein Host -> aus
	array( '',                               'https://www.berlin-bootsschule.de',       'production',  false ), // CLI live
	array( '',                               'https://staging.berlin-bootsschule.de',   'production',  true ),  // CLI staging
);

$fail = 0;

foreach ( $cases as $i => $case ) {
	list( $host, $siteurl, $env, $expected ) = $case;

	if ( '' === $host ) {
		unset( $_SERVER['HTTP_HOST'] );
	} else {
		$_SERVER['HTTP_HOST'] = $host;
	}

	$GLOBALS['stub_siteurl'] = $siteurl;
	$GLOBALS['stub_env']     = $env;

	$result = $detect->invoke( null );
	$ok     = ( $result === $expected );

	if ( ! $ok ) {
		$fail++;
	}

	printf(
		"%s  host=%-38s siteurl=%-40s env=%-11s => %s (erwartet %s)\n",
		$ok ? 'OK  ' : 'FAIL',
		'' === $host ? '(leer)' : $host,
		'' === $siteurl ? '(leer)' : $siteurl,
		$env,
		$result ? 'STAGING' : 'aus',
		$expected ? 'STAGING' : 'aus'
	);
}

echo $fail ? "\n>>> $fail Fehler\n" : "\n>>> Alle Fälle korrekt\n";
exit( $fail ? 1 : 0 );
