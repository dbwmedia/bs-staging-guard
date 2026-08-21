<?php
/**
 * Harness für den Mail-Schutz: baut ein Mini-Hook-System nach und prüft,
 * dass wp_mail() tatsächlich nie durchgeht — auch dann nicht, wenn ein
 * anderes Plugin sich ebenfalls auf pre_wp_mail hängt.
 *
 * Aufruf:  php test-mail.php            (Block-Modus)
 *          php test-mail.php redirect   (Redirect-Modus)
 */

define( 'ABSPATH', '/tmp/wp/' );
define( 'WP_CONTENT_DIR', '/tmp/wp/wp-content' );

$mode = isset( $argv[1] ) ? $argv[1] : 'block';

if ( 'redirect' === $mode ) {
	define( 'BS_STAGING_GUARD_MAIL_REDIRECT', 'technik@dbw-media.de' );
}

$_SERVER['HTTP_HOST']    = 'staging.berlin-bootsschule.de';
$GLOBALS['hooks']        = array();
$GLOBALS['really_sent']  = array();

function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['hooks'][ $tag ][ $prio ][] = $cb;
	return true;
}
function add_action( ...$a ) { return call_user_func_array( 'add_filter', $a ); }

function has_filter( $tag, $cb = false ) {
	if ( empty( $GLOBALS['hooks'][ $tag ] ) ) { return false; }
	if ( false === $cb ) { return true; }
	foreach ( $GLOBALS['hooks'][ $tag ] as $prio => $cbs ) {
		foreach ( $cbs as $registered ) {
			if ( $registered == $cb ) { return $prio; } // phpcs:ignore
		}
	}
	return false;
}
function has_action( $tag, $cb = false ) { return has_filter( $tag, $cb ); }

function apply_filters( $tag, $value, ...$args ) {
	if ( empty( $GLOBALS['hooks'][ $tag ] ) ) { return $value; }
	$prios = array_keys( $GLOBALS['hooks'][ $tag ] );
	sort( $prios );
	foreach ( $prios as $prio ) {
		foreach ( $GLOBALS['hooks'][ $tag ][ $prio ] as $cb ) {
			$value = call_user_func_array( $cb, array_merge( array( $value ), $args ) );
			// pre_wp_mail bricht beim ersten Nicht-Null-Wert ab (wie in WP-Core).
			if ( 'pre_wp_mail' === $tag && null !== $value ) { return $value; }
		}
	}
	return $value;
}

/** Nachbau von wp_mail() inkl. pre_wp_mail-Kurzschluss. */
function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
	$atts = compact( 'to', 'subject', 'message', 'headers', 'attachments' );
	$pre  = apply_filters( 'pre_wp_mail', null, $atts );
	if ( null !== $pre ) { return $pre; }
	$GLOBALS['really_sent'][] = $atts;   // <- das hier darf NIE passieren
	return true;
}

function wp_unslash( $v ) { return $v; }
function get_option( $k, $d = false ) { return 'siteurl' === $k ? '' : ( 'blog_public' === $k ? 0 : $d ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function wp_get_environment_type() { return 'production'; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function esc_html( $s ) { return $s; }
function esc_attr( $s ) { return $s; }
function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
function __return_true() { return true; }
function __return_false() { return false; }
function __return_zero() { return 0; }
function wp_robots_no_robots( $r ) { return $r; }
function is_user_logged_in() { return false; }
function auth_redirect() {}
function wp_add_dashboard_widget( ...$a ) {}

// Aufräumen, damit jeder Lauf sauber startet.
@unlink( WP_CONTENT_DIR . '/bs-staging-guard/mail.log' );

require __DIR__ . '/bs-staging-guard.php';

$fail = 0;
$t    = function ( $label, $condition, $info = '' ) use ( &$fail ) {
	if ( ! $condition ) { $fail++; }
	printf( "%s  %s%s\n", $condition ? 'OK  ' : 'FAIL', $label, $info ? "  ($info)" : '' );
};

echo "== Modus: $mode ==\n";

// 1. Plugin ist aktiv
$t( 'Plugin hat sich aktiviert', BS_Staging_Guard::is_staging() );

// 2. Ein Konkurrenz-Plugin hängt sich mit Standardpriorität ebenfalls rein.
add_filter(
	'pre_wp_mail',
	function ( $sc, $atts ) {
		$GLOBALS['competitor_ran']  = true;
		$GLOBALS['competitor_atts'] = $atts;
		return true; // würde ohne uns den Versand an sich reissen
	},
	10,
	2
);

// 3. Typischer Aufruf aus bs-custom-mail (Gutschein-Mail an Kunden)
$GLOBALS['competitor_ran'] = false;
$result = wp_mail(
	'kunde@example.com',
	'Ihr Gutschein für das Skippertraining',
	'<html><body><p>Anbei Ihr Gutschein.</p></body></html>',
	array( 'Content-Type: text/html; charset=UTF-8', 'Bcc: buchhaltung@example.com' ),
	array( '/tmp/gutschein.pdf' )
);

$t( 'wp_mail() meldet Erfolg an den Aufrufer', true === $result );
$t( 'Die Kundenmail ging nicht raus', 0 === count( $GLOBALS['really_sent'] ), count( $GLOBALS['really_sent'] ) . ' Versand(e)' );

if ( 'block' === $mode ) {
	$t( 'Konkurrenz-Filter kam nicht zum Zug', false === $GLOBALS['competitor_ran'] );
} else {
	// Im Redirect-Modus MUSS der Relay-Aufruf durch den normalen Mailstack
	// laufen (z. B. ein SMTP-Plugin) — aber nur mit der Testadresse.
	$relay = isset( $GLOBALS['competitor_atts'] ) ? $GLOBALS['competitor_atts'] : array();
	$t( 'Relay läuft durch den normalen Mailstack', true === $GLOBALS['competitor_ran'] );
	$t( 'Relay geht an die Testadresse', 'technik@dbw-media.de' === ( $relay['to'] ?? '' ), (string) ( $relay['to'] ?? '' ) );
	$t( 'Betreff ist als STAGING markiert', 0 === strpos( (string) ( $relay['subject'] ?? '' ), '[STAGING]' ), (string) ( $relay['subject'] ?? '' ) );

	$relay_headers = implode( "\n", (array) ( $relay['headers'] ?? array() ) );
	$t( 'Bcc an Buchhaltung wurde entfernt', false === stripos( $relay_headers, 'bcc:' ), $relay_headers );
	$t( 'Content-Type bleibt erhalten', false !== stripos( $relay_headers, 'text/html' ) );
	$t( 'Originalempfänger steht im Mailtext', false !== strpos( (string) ( $relay['message'] ?? '' ), 'kunde@example.com' ) );
	$t( 'Hinweisbox sitzt hinter <body>', false !== strpos( (string) ( $relay['message'] ?? '' ), '<body><div style=' ) );
	$t( 'Anhang bleibt erhalten', array( '/tmp/gutschein.pdf' ) === ( $relay['attachments'] ?? array() ) );
}

// 4. Log
$log = WP_CONTENT_DIR . '/bs-staging-guard/mail.log';
$t( 'Mail-Log wurde geschrieben', file_exists( $log ) );

if ( file_exists( $log ) ) {
	$content = file_get_contents( $log );
	$t( 'Empfängeradresse ist maskiert', false === strpos( $content, 'kunde@example.com' ), trim( $content ) );
	$t( 'Domain bleibt lesbar', false !== strpos( $content, '@example.com' ) );
	$t( 'Betreff wird protokolliert', false !== strpos( $content, 'Skippertraining' ) );
}

$t( '.htaccess-Schutz angelegt', file_exists( WP_CONTENT_DIR . '/bs-staging-guard/.htaccess' ) );

// 5. Selbsttest
$ref   = new ReflectionClass( 'BS_Staging_Guard' );
$check = $ref->getMethod( 'check_mail' );
$check->setAccessible( true );
$mail_check = $check->invoke( null );

$t( 'Selbsttest meldet Mailversand als ok', 'ok' === $mail_check['status'], $mail_check['detail'] );
$t( 'Selbsttest hat selbst nichts versendet', 0 === count( $GLOBALS['really_sent'] ) );
$t( 'Selbsttest hat das Log nicht verschmutzt', 1 === count( file( $log ) ) );

// 6. Redirect-Modus: Relay muss beim Redirect-Empfänger landen, ohne Bcc/To des Kunden
if ( 'redirect' === $mode ) {
	$t( 'Redirect ist konfiguriert', false !== strpos( $mail_check['detail'], 'technik@dbw-media.de' ), $mail_check['detail'] );
}

echo $fail ? "\n>>> $fail Fehler\n" : "\n>>> Alles korrekt\n";
exit( $fail ? 1 : 0 );
