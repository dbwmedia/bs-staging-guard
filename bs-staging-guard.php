<?php
/**
 * Plugin Name:  BS Staging Guard
 * Description:  Sicherheitsnetz für Staging-Kopien des Bootsschule-Shops. Blockiert Mailversand, Live-Zahlungsarten, WP-Cron, Webhooks und Suchmaschinen — greift ausschliesslich auf Nicht-Live-Hosts.
 * Version:      2.0.0
 * Author:       DBW Media
 * License:      GPL-2.0-or-later
 *
 * WICHTIG: Diese Datei gehört nach wp-content/mu-plugins/ (Must-Use).
 * Sie ist bewusst als EINE Datei gebaut, weil WordPress in mu-plugins
 * nur Dateien auf oberster Ebene automatisch lädt.
 *
 * Fail-Safe-Prinzip: Das Plugin aktiviert sich NUR bei positiver
 * Staging-Erkennung. Kann die Umgebung nicht eindeutig als Staging
 * identifiziert werden, passiert gar nichts. Ein versehentliches
 * Mitkopieren auf die Live-Seite ist damit harmlos.
 *
 * @package BS_Staging_Guard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Doppel-Ladung verhindern. Bewusst über eine Konstante und NICHT über
// class_exists(): PHP bindet Klassendeklarationen auf oberster Ebene bereits
// beim Kompilieren (Early Binding), die Klasse existiert also schon, bevor
// die erste Zeile läuft — ein class_exists()-Guard würde die Datei immer
// sofort verlassen und das Plugin niemals starten.
if ( defined( 'BS_STAGING_GUARD_LOADED' ) ) {
	return;
}

define( 'BS_STAGING_GUARD_LOADED', true );

final class BS_Staging_Guard {

	const VERSION = '2.0.0';

	/**
	 * Hosts der PRODUKTIVEN Installation. Auf diesen Hosts schaltet sich
	 * das Plugin unter allen Umständen ab — auch wenn andere Marker
	 * (z. B. WP_ENVIRONMENT_TYPE) etwas anderes behaupten.
	 */
	const LIVE_HOSTS = array(
		'berlin-bootsschule.de',
		'www.berlin-bootsschule.de',
	);

	/**
	 * Zahlungsarten, die auf Staging niemals verfügbar sein dürfen.
	 * Vergleich erfolgt als Präfix auf der Gateway-ID.
	 */
	const BLOCKED_GATEWAY_PREFIXES = array(
		'ppcp',                  // WooCommerce PayPal Payments (PPCP)
		'paypal',                // PayPal Standard / Express
		'woocommerce_payments',  // WooPayments
		'stripe',                // Payment Plugins for Stripe u. a.
		'klarna',
		'amazon_payments',
		'mollie',
		'sofort',
	);

	/** @var bool|null */
	private static $is_staging = null;

	/** @var bool Re-Entry-Schutz für den Mail-Redirect. */
	private static $mail_relay_running = false;

	/** @var string[] Was in dieser Session registriert wurde. */
	private static $active = array();

	/** @var string Begründung der Umgebungserkennung (für den Selbsttest). */
	private static $reason = '';

	/** @var bool Läuft gerade der Mail-Selbsttest? */
	private static $selftest_running = false;

	/** @var bool Hat der Selbsttest-Aufruf unseren Filter erreicht? */
	private static $selftest_caught = false;

	/** @var array|null Ergebniscache des Selbsttests. */
	private static $checks = null;

	/* ---------------------------------------------------------------------
	 * Bootstrap
	 * ------------------------------------------------------------------- */

	public static function boot() {
		if ( ! self::is_staging() ) {
			return;
		}

		self::stop_cron();
		self::stop_mail();
		self::stop_gateways();
		self::stop_webhooks();
		self::stop_search_engines();
		self::stop_outbound_http();
		self::maybe_require_login();
		self::add_visual_markers();
	}

	/* ---------------------------------------------------------------------
	 * Umgebungserkennung
	 * ------------------------------------------------------------------- */

	public static function is_staging() {
		if ( null !== self::$is_staging ) {
			return self::$is_staging;
		}

		self::$is_staging = self::detect_staging();

		return self::$is_staging;
	}

	private static function detect_staging() {
		// Harter Override aus der wp-config.php (true erzwingt Staging, false erzwingt Aus).
		if ( defined( 'BS_STAGING_GUARD_FORCE' ) ) {
			self::$reason = 'Konstante BS_STAGING_GUARD_FORCE';

			return (bool) BS_STAGING_GUARD_FORCE;
		}

		$host = self::current_host();

		// Ohne erkennbaren Host: nichts tun (Fail-Safe).
		if ( '' === $host ) {
			self::$reason = 'kein Host ermittelbar — Fail-Safe, Plugin bleibt aus';

			return false;
		}

		// Produktivhost: unter allen Umständen abschalten.
		if ( in_array( $host, self::live_hosts(), true ) ) {
			self::$reason = 'Produktivhost — Plugin bleibt aus';

			return false;
		}

		// Ab hier: positive Staging-Marker.
		foreach ( self::extra_staging_hosts() as $staging_host ) {
			if ( $host === $staging_host ) {
				self::$reason = 'Host steht in BS_STAGING_GUARD_HOSTS';

				return true;
			}
		}

		if ( 0 === strpos( $host, 'staging.' ) || 0 === strpos( $host, 'stage.' ) || 0 === strpos( $host, 'dev.' ) || 0 === strpos( $host, 'test.' ) ) {
			self::$reason = 'Host-Präfix (staging./stage./dev./test.)';

			return true;
		}

		if ( false !== strpos( $host, '.staging.' ) || false !== strpos( $host, 'staging-' ) ) {
			self::$reason = 'Host enthält Staging-Marker';

			return true;
		}

		if ( 'localhost' === $host || self::ends_with( $host, '.local' ) || self::ends_with( $host, '.test' ) || self::ends_with( $host, '.ddev.site' ) ) {
			self::$reason = 'lokale Entwicklungs-TLD';

			return true;
		}

		if ( function_exists( 'wp_get_environment_type' ) ) {
			if ( in_array( wp_get_environment_type(), array( 'staging', 'development', 'local' ), true ) ) {
				self::$reason = 'WP_ENVIRONMENT_TYPE = ' . wp_get_environment_type();

				return true;
			}
		}

		self::$reason = 'kein Staging-Marker gefunden — Fail-Safe, Plugin bleibt aus';

		return false;
	}

	private static function current_host() {
		$host = '';

		if ( ! empty( $_SERVER['HTTP_HOST'] ) ) {
			$host = strtolower( (string) wp_unslash( $_SERVER['HTTP_HOST'] ) );
		}

		// WP-CLI, Cron, CLI-Skripte: aus der Datenbank ableiten.
		if ( '' === $host ) {
			$siteurl = get_option( 'siteurl' );
			if ( $siteurl ) {
				$host = strtolower( (string) wp_parse_url( $siteurl, PHP_URL_HOST ) );
			}
		}

		$host = preg_replace( '/:\d+$/', '', $host );

		return is_string( $host ) ? trim( $host ) : '';
	}

	private static function live_hosts() {
		$hosts = self::LIVE_HOSTS;

		if ( defined( 'BS_STAGING_GUARD_LIVE_HOSTS' ) && is_array( BS_STAGING_GUARD_LIVE_HOSTS ) ) {
			$hosts = array_merge( $hosts, BS_STAGING_GUARD_LIVE_HOSTS );
		}

		return array_map( 'strtolower', $hosts );
	}

	private static function extra_staging_hosts() {
		if ( defined( 'BS_STAGING_GUARD_HOSTS' ) && is_array( BS_STAGING_GUARD_HOSTS ) ) {
			return array_map( 'strtolower', BS_STAGING_GUARD_HOSTS );
		}

		return array();
	}

	private static function ends_with( $haystack, $needle ) {
		$len = strlen( $needle );

		return $len > 0 && substr( $haystack, -$len ) === $needle;
	}

	/* ---------------------------------------------------------------------
	 * 1. WP-Cron stoppen
	 * ------------------------------------------------------------------- */

	private static function stop_cron() {
		if ( defined( 'BS_STAGING_GUARD_ALLOW_CRON' ) && BS_STAGING_GUARD_ALLOW_CRON ) {
			return;
		}

		if ( ! defined( 'DISABLE_WP_CRON' ) ) {
			define( 'DISABLE_WP_CRON', true );
		}

		self::$active[] = 'WP-Cron deaktiviert (keine zeitgesteuerten Mails, Erinnerungen, Action Scheduler)';
	}

	/* ---------------------------------------------------------------------
	 * 2. Mailversand abfangen
	 * ------------------------------------------------------------------- */

	private static function stop_mail() {
		// PHP_INT_MIN: pre_wp_mail bricht beim ERSTEN Nicht-Null-Rückgabewert ab.
		// Wir müssen deshalb vor allen anderen Filtern laufen, sonst könnte ein
		// anderes Plugin den Versand vorher an sich ziehen und tatsächlich senden.
		add_filter( 'pre_wp_mail', array( __CLASS__, 'intercept_mail' ), PHP_INT_MIN, 2 );

		$redirect = self::mail_redirect();

		self::$active[] = $redirect
			? sprintf( 'Mailversand umgeleitet an %s', $redirect )
			: 'Mailversand vollständig blockiert (nichts verlässt den Server)';
	}

	private static function mail_redirect() {
		if ( defined( 'BS_STAGING_GUARD_MAIL_REDIRECT' ) && is_email( BS_STAGING_GUARD_MAIL_REDIRECT ) ) {
			return BS_STAGING_GUARD_MAIL_REDIRECT;
		}

		return '';
	}

	/**
	 * Kurzschluss für wp_mail(). Greift für alles, was über wp_mail läuft —
	 * WooCommerce, Germanized, Amelia, bs-custom-mail, bs-bootsschule-booking.
	 *
	 * @param null|bool $short_circuit Rückgabewert, der wp_mail() ersetzt.
	 * @param array     $atts          Argumente von wp_mail().
	 * @return null|bool
	 */
	public static function intercept_mail( $short_circuit, $atts ) {
		// Selbsttest: nur quittieren, nichts loggen, nichts weiterleiten.
		if ( self::$selftest_running ) {
			self::$selftest_caught = true;

			return true;
		}

		// Der Relay-Aufruf weiter unten darf nicht wieder abgefangen werden.
		if ( self::$mail_relay_running ) {
			return $short_circuit;
		}

		$to          = isset( $atts['to'] ) ? $atts['to'] : '';
		$subject     = isset( $atts['subject'] ) ? (string) $atts['subject'] : '';
		$message     = isset( $atts['message'] ) ? $atts['message'] : '';
		$headers     = isset( $atts['headers'] ) ? $atts['headers'] : array();
		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();

		$recipients = self::normalize_recipients( $to );

		self::log_mail( $recipients, $subject, $attachments );

		$redirect = self::mail_redirect();

		if ( '' === $redirect ) {
			// Blockieren und wp_mail() einen Erfolg vortäuschen, damit
			// aufrufender Code (z. B. bs-custom-mail Statistik) normal weiterläuft.
			return true;
		}

		$relay_subject = '[STAGING] ' . $subject;
		$relay_message = self::prefix_message( $message, $recipients, $headers );
		$relay_headers = self::strip_recipient_headers( $headers );

		self::$mail_relay_running = true;
		$sent                     = wp_mail( $redirect, $relay_subject, $relay_message, $relay_headers, $attachments );
		self::$mail_relay_running = false;

		return (bool) $sent;
	}

	private static function normalize_recipients( $to ) {
		if ( is_array( $to ) ) {
			$list = $to;
		} else {
			$list = explode( ',', (string) $to );
		}

		$list = array_map( 'trim', $list );

		return array_values( array_filter( $list, 'strlen' ) );
	}

	private static function is_html_mail( $headers ) {
		$flat = is_array( $headers ) ? implode( "\n", $headers ) : (string) $headers;

		return false !== stripos( $flat, 'text/html' );
	}

	private static function prefix_message( $message, $recipients, $headers ) {
		$line = 'Diese Mail wurde auf der STAGING-Umgebung erzeugt und umgeleitet. Ursprünglicher Empfänger: ' . implode( ', ', $recipients );

		if ( self::is_html_mail( $headers ) ) {
			$box = '<div style="background:#fff3cd;border:1px solid #ffc107;padding:12px;margin:0 0 16px;font-family:sans-serif;font-size:13px;">'
				. esc_html( $line ) . '</div>';

			// Wenn ein <body> existiert, direkt dahinter einsetzen, sonst voranstellen.
			if ( false !== stripos( (string) $message, '<body' ) ) {
				return preg_replace( '/(<body[^>]*>)/i', '$1' . $box, (string) $message, 1 );
			}

			return $box . $message;
		}

		return $line . "\n" . str_repeat( '-', 60 ) . "\n\n" . $message;
	}

	private static function strip_recipient_headers( $headers ) {
		if ( empty( $headers ) ) {
			return array();
		}

		if ( is_string( $headers ) ) {
			$headers = explode( "\n", str_replace( "\r\n", "\n", $headers ) );
		}

		$clean = array();

		foreach ( (array) $headers as $header ) {
			$header = trim( (string) $header );

			if ( '' === $header ) {
				continue;
			}

			// To/Cc/Bcc entfernen, damit der Redirect nicht doch an Kunden geht.
			if ( preg_match( '/^(to|cc|bcc)\s*:/i', $header ) ) {
				continue;
			}

			$clean[] = $header;
		}

		return $clean;
	}

	/* ---------------------------------------------------------------------
	 * Mail-Log
	 * ------------------------------------------------------------------- */

	private static function log_dir() {
		return WP_CONTENT_DIR . '/bs-staging-guard';
	}

	private static function ensure_log_dir() {
		$dir = self::log_dir();

		if ( is_dir( $dir ) ) {
			return $dir;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		// Verzeichnis gegen Webzugriff absichern (Apache 2.2 + 2.4).
		$htaccess = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

		@file_put_contents( $dir . '/.htaccess', $htaccess ); // phpcs:ignore
		@file_put_contents( $dir . '/index.html', '' );       // phpcs:ignore

		return $dir;
	}

	private static function log_mail( $recipients, $subject, $attachments ) {
		if ( defined( 'BS_STAGING_GUARD_LOG' ) && ! BS_STAGING_GUARD_LOG ) {
			return;
		}

		$dir = self::ensure_log_dir();

		if ( '' === $dir ) {
			return;
		}

		$masked = array_map( array( __CLASS__, 'mask_email' ), $recipients );

		$entry = sprintf(
			"[%s] to=%s | subject=%s | attachments=%d%s",
			gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			implode( ';', $masked ),
			str_replace( array( "\r", "\n" ), ' ', (string) $subject ),
			is_array( $attachments ) ? count( $attachments ) : ( $attachments ? 1 : 0 ),
			PHP_EOL
		);

		@file_put_contents( $dir . '/mail.log', $entry, FILE_APPEND | LOCK_EX ); // phpcs:ignore
	}

	/**
	 * Adressen werden maskiert geloggt, damit im Log keine vollständigen
	 * Kundendaten liegen. Über BS_STAGING_GUARD_LOG_FULL_EMAIL abschaltbar.
	 */
	public static function mask_email( $email ) {
		$email = (string) $email;

		if ( defined( 'BS_STAGING_GUARD_LOG_FULL_EMAIL' ) && BS_STAGING_GUARD_LOG_FULL_EMAIL ) {
			return $email;
		}

		if ( false === strpos( $email, '@' ) ) {
			return '***';
		}

		list( $local, $domain ) = explode( '@', $email, 2 );

		$first = substr( $local, 0, 1 );
		$stars = str_repeat( '*', max( 2, strlen( $local ) - 1 ) );

		return $first . $stars . '@' . $domain;
	}

	/* ---------------------------------------------------------------------
	 * 3. Live-Zahlungsarten sperren
	 * ------------------------------------------------------------------- */

	private static function stop_gateways() {
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filter_gateways' ), PHP_INT_MAX );

		// WooPayments in den Entwicklermodus zwingen (nutzt automatisch Testkarten).
		add_filter( 'wcpay_dev_mode', '__return_true' );

		self::$active[] = 'Live-Zahlungsarten deaktiviert (PayPal/PPCP, WooPayments, Stripe & Co.)';
	}

	/**
	 * @param array $gateways Verfügbare Gateways.
	 * @return array
	 */
	public static function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) ) {
			return $gateways;
		}

		$allowed = array();

		if ( defined( 'BS_STAGING_GUARD_ALLOW_GATEWAYS' ) && is_array( BS_STAGING_GUARD_ALLOW_GATEWAYS ) ) {
			$allowed = array_map( 'strtolower', BS_STAGING_GUARD_ALLOW_GATEWAYS );
		}

		// Zusätzlich per Option (vom „PPCP-Sandbox testen"-Button auf der Werkzeug-Seite gesetzt).
		$opt = get_option( 'bs_staging_guard_allow_gateways' );
		if ( is_array( $opt ) ) {
			$allowed = array_merge( $allowed, array_map( 'strtolower', $opt ) );
		}

		foreach ( array_keys( $gateways ) as $id ) {
			$key = strtolower( (string) $id );

			if ( in_array( $key, $allowed, true ) ) {
				continue;
			}

			foreach ( self::BLOCKED_GATEWAY_PREFIXES as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					unset( $gateways[ $id ] );
					break;
				}
			}
		}

		return $gateways;
	}

	/* ---------------------------------------------------------------------
	 * 4. Webhooks / ausgehende Benachrichtigungen
	 * ------------------------------------------------------------------- */

	private static function stop_webhooks() {
		add_filter( 'woocommerce_webhook_should_deliver', '__return_false', PHP_INT_MAX );

		self::$active[] = 'WooCommerce-Webhooks werden nicht ausgeliefert';
	}

	/* ---------------------------------------------------------------------
	 * 5. Suchmaschinen aussperren
	 * ------------------------------------------------------------------- */

	private static function stop_search_engines() {
		add_filter( 'pre_option_blog_public', '__return_zero', PHP_INT_MAX );
		add_filter( 'wp_robots', 'wp_robots_no_robots', PHP_INT_MAX );
		add_action( 'send_headers', array( __CLASS__, 'send_noindex_header' ) );

		self::$active[] = 'Suchmaschinen ausgesperrt (noindex + X-Robots-Tag)';
	}

	public static function send_noindex_header() {
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
		}
	}

	/* ---------------------------------------------------------------------
	 * 6. Ausgehende HTTP-Requests (optional)
	 * ------------------------------------------------------------------- */

	private static function stop_outbound_http() {
		if ( ! defined( 'BS_STAGING_GUARD_HTTP_BLOCK' ) || ! is_array( BS_STAGING_GUARD_HTTP_BLOCK ) || ! BS_STAGING_GUARD_HTTP_BLOCK ) {
			return;
		}

		add_filter( 'pre_http_request', array( __CLASS__, 'block_http_request' ), PHP_INT_MAX, 3 );

		self::$active[] = 'Ausgehende HTTP-Requests an ' . count( BS_STAGING_GUARD_HTTP_BLOCK ) . ' Host(s) blockiert';
	}

	public static function block_http_request( $preempt, $args, $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' === $host ) {
			return $preempt;
		}

		foreach ( BS_STAGING_GUARD_HTTP_BLOCK as $blocked ) {
			$blocked = strtolower( trim( (string) $blocked ) );

			if ( '' !== $blocked && false !== strpos( $host, $blocked ) ) {
				return new WP_Error(
					'bs_staging_guard_blocked',
					sprintf( 'Request an %s wurde vom BS Staging Guard blockiert.', $host )
				);
			}
		}

		return $preempt;
	}

	/* ---------------------------------------------------------------------
	 * 7. Optionaler Login-Zwang
	 * ------------------------------------------------------------------- */

	private static function maybe_require_login() {
		if ( ! defined( 'BS_STAGING_GUARD_REQUIRE_LOGIN' ) || ! BS_STAGING_GUARD_REQUIRE_LOGIN ) {
			return;
		}

		add_action( 'template_redirect', array( __CLASS__, 'force_login' ) );

		self::$active[] = 'Frontend nur für eingeloggte Benutzer sichtbar';
	}

	public static function force_login() {
		if ( is_user_logged_in() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		auth_redirect();
	}

	/* ---------------------------------------------------------------------
	 * 8. Sichtbare Kennzeichnung im Backend
	 * ------------------------------------------------------------------- */

	private static function add_visual_markers() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar_node' ), 0 );
		add_action( 'admin_head', array( __CLASS__, 'marker_styles' ) );
		add_action( 'wp_head', array( __CLASS__, 'marker_styles' ) );
		add_action( 'login_head', array( __CLASS__, 'marker_styles' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_action( 'admin_notices', array( __CLASS__, 'failure_notice' ) );
		add_filter( 'admin_footer_text', array( __CLASS__, 'admin_footer_text' ), PHP_INT_MAX );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
	}

	public static function admin_bar_node( $bar ) {
		$bar->add_node(
			array(
				'id'    => 'bs-staging-guard',
				'title' => '⚠ STAGING',
				'href'  => admin_url(),
				'meta'  => array( 'title' => 'Diese Installation ist eine Testumgebung. Mailversand und Zahlungen sind gesperrt.' ),
			)
		);
	}

	public static function marker_styles() {
		echo '<style id="bs-staging-guard">'
			. '#wpadminbar{background:#8b1a1a!important}'
			. '#wp-admin-bar-bs-staging-guard>.ab-item{background:#d63638!important;color:#fff!important;font-weight:700!important}'
			. 'body.login #login h1 a{filter:hue-rotate(140deg)}'
			. '</style>';
	}

	public static function admin_footer_text( $text ) {
		return '<strong style="color:#d63638;">BS Staging Guard aktiv</strong> — Testumgebung. Mailversand und Live-Zahlungsarten sind gesperrt.';
	}

	public static function dashboard_widget() {
		wp_add_dashboard_widget(
			'bs_staging_guard',
			'⚠ Staging-Umgebung — Selbsttest',
			array( __CLASS__, 'render_dashboard_widget' )
		);
	}

	/* ---------------------------------------------------------------------
	 * 9. Selbsttest
	 * ------------------------------------------------------------------- */

	/**
	 * Prüft jeden Schutzmechanismus zur Laufzeit — nicht "wurde registriert",
	 * sondern "wirkt tatsächlich". Ergebnis wird pro Request gecacht.
	 *
	 * @return array<int,array{label:string,status:string,detail:string}>
	 */
	public static function run_checks() {
		if ( null !== self::$checks ) {
			return self::$checks;
		}

		$checks = array();

		// --- Umgebungserkennung -----------------------------------------
		$checks[] = array(
			'label'  => 'Umgebungserkennung',
			'status' => 'ok',
			'detail' => sprintf( '%s → Staging (%s)', self::current_host(), self::$reason ),
		);

		// --- Mailversand -------------------------------------------------
		$checks[] = self::check_mail();

		// --- Zahlungsarten ------------------------------------------------
		$checks[] = self::check_gateways();

		// --- WP-Cron ------------------------------------------------------
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$checks[] = array(
			'label'  => 'WP-Cron',
			'status' => $cron_off ? 'ok' : 'warn',
			'detail' => $cron_off
				? 'DISABLE_WP_CRON aktiv — keine zeitgesteuerten Mails oder Action-Scheduler-Läufe. Achtung: ein Server-Cronjob auf wp-cron.php würde das umgehen.'
				: 'DISABLE_WP_CRON ist NICHT gesetzt — zeitgesteuerte Jobs laufen.',
		);

		// --- Webhooks -----------------------------------------------------
		$webhooks_off = false !== has_filter( 'woocommerce_webhook_should_deliver', '__return_false' );
		$checks[]     = array(
			'label'  => 'WooCommerce-Webhooks',
			'status' => $webhooks_off ? 'ok' : 'fail',
			'detail' => $webhooks_off ? 'Auslieferung unterbunden' : 'Filter nicht registriert',
		);

		// --- Suchmaschinen -------------------------------------------------
		$blog_public = (int) get_option( 'blog_public' );
		$checks[]    = array(
			'label'  => 'Suchmaschinen',
			'status' => 0 === $blog_public ? 'ok' : 'fail',
			'detail' => 0 === $blog_public
				? 'blog_public = 0, noindex-Meta und X-Robots-Tag werden ausgeliefert'
				: 'blog_public = ' . $blog_public . ' — Seite ist indexierbar!',
		);

		// --- Mail-Log -------------------------------------------------------
		$checks[] = self::check_log_dir();

		// --- Zugriffsschutz --------------------------------------------------
		$checks[] = self::check_access_protection();

		// --- Optionale Schalter ----------------------------------------------
		if ( defined( 'BS_STAGING_GUARD_HTTP_BLOCK' ) && is_array( BS_STAGING_GUARD_HTTP_BLOCK ) && BS_STAGING_GUARD_HTTP_BLOCK ) {
			$checks[] = array(
				'label'  => 'Ausgehende HTTP-Requests',
				'status' => false !== has_filter( 'pre_http_request', array( __CLASS__, 'block_http_request' ) ) ? 'ok' : 'fail',
				'detail' => 'Blockliste: ' . implode( ', ', array_map( 'strval', BS_STAGING_GUARD_HTTP_BLOCK ) ),
			);
		}

		if ( defined( 'BS_STAGING_GUARD_REQUIRE_LOGIN' ) && BS_STAGING_GUARD_REQUIRE_LOGIN ) {
			$checks[] = array(
				'label'  => 'Login-Zwang im Frontend',
				'status' => false !== has_action( 'template_redirect', array( __CLASS__, 'force_login' ) ) ? 'ok' : 'fail',
				'detail' => 'Frontend nur für eingeloggte Benutzer',
			);
		}

		self::$checks = $checks;

		return $checks;
	}

	/**
	 * Echter End-to-End-Test: ruft wp_mail() auf und prüft, ob der Aufruf
	 * bei unserem Filter landet. Es wird dabei garantiert nichts versendet —
	 * der Selbsttest-Zweig in intercept_mail() bricht sofort ab.
	 */
	private static function check_mail() {
		$hooked = false !== has_filter( 'pre_wp_mail', array( __CLASS__, 'intercept_mail' ) );

		if ( ! $hooked ) {
			return array(
				'label'  => 'Mailversand',
				'status' => 'fail',
				'detail' => 'Filter auf pre_wp_mail ist NICHT registriert — Mails würden rausgehen. Kein Testversand durchgeführt.',
			);
		}

		self::$selftest_running = true;
		self::$selftest_caught  = false;

		$returned = wp_mail(
			'selftest@bs-staging-guard.invalid',
			'BS Staging Guard Selbsttest',
			'Dieser Aufruf wird intern abgefangen und niemals versendet.'
		);

		self::$selftest_running = false;

		$redirect = self::mail_redirect();

		if ( ! self::$selftest_caught ) {
			return array(
				'label'  => 'Mailversand',
				'status' => 'fail',
				'detail' => 'Testaufruf hat unseren Filter NICHT erreicht — ein anderes Plugin greift vorher zu. Mailversand ist nicht sicher blockiert!',
			);
		}

		return array(
			'label'  => 'Mailversand',
			'status' => $returned ? 'ok' : 'warn',
			'detail' => $redirect
				? sprintf( 'Testaufruf abgefangen. Alle Mails werden an %s umgeleitet.', $redirect )
				: 'Testaufruf abgefangen. Alle Mails werden verworfen (kein Redirect konfiguriert).',
		);
	}

	/**
	 * Schickt die real registrierten, aktivierten Gateways durch den eigenen
	 * Filter und zeigt, was tatsächlich übrig bliebe.
	 */
	private static function check_gateways() {
		if ( ! function_exists( 'WC' ) || ! method_exists( 'WooCommerce', 'payment_gateways' ) ) {
			return array(
				'label'  => 'Zahlungsarten',
				'status' => 'warn',
				'detail' => 'WooCommerce nicht geladen — Prüfung nicht möglich.',
			);
		}

		$container = WC()->payment_gateways();

		if ( ! $container || ! method_exists( $container, 'payment_gateways' ) ) {
			return array(
				'label'  => 'Zahlungsarten',
				'status' => 'warn',
				'detail' => 'Gateway-Registry nicht verfügbar.',
			);
		}

		$enabled = array();

		foreach ( (array) $container->payment_gateways() as $gateway ) {
			if ( is_object( $gateway ) && isset( $gateway->id ) && isset( $gateway->enabled ) && 'yes' === $gateway->enabled ) {
				$enabled[ $gateway->id ] = $gateway;
			}
		}

		if ( ! $enabled ) {
			return array(
				'label'  => 'Zahlungsarten',
				'status' => 'warn',
				'detail' => 'Keine aktivierten Zahlungsarten gefunden.',
			);
		}

		$surviving = self::filter_gateways( $enabled );
		$blocked   = array_diff( array_keys( $enabled ), array_keys( $surviving ) );
		$remaining = array_keys( $surviving );

		$detail = $blocked
			? 'Blockiert: ' . implode( ', ', $blocked ) . '. '
			: 'Keine Live-Zahlungsart aktiviert. ';

		$detail .= $remaining
			? 'Im Checkout verfügbar: ' . implode( ', ', $remaining ) . '.'
			: 'Im Checkout verfügbar: keine — Bestellvorgang lässt sich so nicht durchtesten. Vorkasse (bacs) oder Nachnahme (cod) aktivieren.';

		$status = 'ok';

		if ( ! $remaining ) {
			$status = 'warn';
		}

		return array(
			'label'  => 'Zahlungsarten',
			'status' => $status,
			'detail' => $detail,
		);
	}

	private static function check_log_dir() {
		if ( defined( 'BS_STAGING_GUARD_LOG' ) && ! BS_STAGING_GUARD_LOG ) {
			return array(
				'label'  => 'Mail-Log',
				'status' => 'warn',
				'detail' => 'Per Konstante abgeschaltet.',
			);
		}

		$dir = self::log_dir();

		if ( ! is_dir( $dir ) ) {
			return array(
				'label'  => 'Mail-Log',
				'status' => 'ok',
				'detail' => 'Noch keine Mail abgefangen — Verzeichnis wird beim ersten Mal angelegt.',
			);
		}

		$writable = is_writable( $dir );
		$secured  = file_exists( $dir . '/.htaccess' );
		$lines    = file_exists( $dir . '/mail.log' ) ? count( file( $dir . '/mail.log' ) ) : 0;

		$status = ( $writable && $secured ) ? 'ok' : 'warn';

		return array(
			'label'  => 'Mail-Log',
			'status' => $status,
			'detail' => sprintf(
				'%d abgefangene Mail(s) protokolliert · schreibbar: %s · .htaccess-Schutz: %s · Empfänger maskiert',
				$lines,
				$writable ? 'ja' : 'NEIN',
				$secured ? 'ja' : 'NEIN'
			),
		);
	}

	private static function check_access_protection() {
		$user = '';

		if ( ! empty( $_SERVER['PHP_AUTH_USER'] ) ) {
			$user = (string) wp_unslash( $_SERVER['PHP_AUTH_USER'] );
		} elseif ( ! empty( $_SERVER['REMOTE_USER'] ) ) {
			$user = (string) wp_unslash( $_SERVER['REMOTE_USER'] );
		} elseif ( ! empty( $_SERVER['REDIRECT_REMOTE_USER'] ) ) {
			$user = (string) wp_unslash( $_SERVER['REDIRECT_REMOTE_USER'] );
		}

		if ( '' !== $user ) {
			return array(
				'label'  => 'Zugriffsschutz (HTTP-Auth)',
				'status' => 'ok',
				'detail' => 'Basic-Auth greift, angemeldet als ' . $user . '.',
			);
		}

		return array(
			'label'  => 'Zugriffsschutz (HTTP-Auth)',
			'status' => 'warn',
			'detail' => 'Kein Basic-Auth nachweisbar. Entweder nicht eingerichtet, oder PHP bekommt die Auth-Info über FastCGI nicht durchgereicht — bitte einmal im privaten Fenster gegenprüfen. In der Staging-DB liegen echte Kundendaten.',
		);
	}

	public static function render_dashboard_widget() {
		$checks = self::run_checks();
		$colors = array(
			'ok'   => array( '#00a32a', '●' ),
			'warn' => array( '#dba617', '●' ),
			'fail' => array( '#d63638', '●' ),
		);

		echo '<p style="margin-top:0;"><strong>Das ist NICHT der Live-Shop.</strong></p>';
		echo '<table style="width:100%;border-collapse:collapse;">';

		foreach ( $checks as $check ) {
			$style = isset( $colors[ $check['status'] ] ) ? $colors[ $check['status'] ] : $colors['warn'];

			echo '<tr style="border-top:1px solid #f0f0f1;">';
			echo '<td style="padding:8px 8px 8px 0;vertical-align:top;width:1%;font-size:16px;line-height:1.2;color:' . esc_attr( $style[0] ) . ';">' . esc_html( $style[1] ) . '</td>';
			echo '<td style="padding:8px 8px 8px 0;vertical-align:top;white-space:nowrap;"><strong>' . esc_html( $check['label'] ) . '</strong></td>';
			echo '<td style="padding:8px 0;vertical-align:top;color:#50575e;">' . esc_html( $check['detail'] ) . '</td>';
			echo '</tr>';
		}

		echo '</table>';
		echo '<p style="margin:12px 0 0;"><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=bs-staging-guard' ) ) . '">Staging-Werkzeuge &amp; Playbook öffnen</a></p>';
		echo '<p style="color:#787c82;margin-bottom:0;">BS Staging Guard ' . esc_html( self::VERSION ) . ' · Selbsttest bei jedem Aufruf des Dashboards</p>';
	}

	/* ---------------------------------------------------------------------
	 * 10. Admin-Seite: Werkzeuge + Playbook
	 * ------------------------------------------------------------------- */

	public static function register_admin_page() {
		add_menu_page(
			'Staging',
			'⚠ Staging',
			'manage_options',
			'bs-staging-guard',
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-shield',
			2
		);
	}

	private static function admin_url_tab( $tab ) {
		return admin_url( 'admin.php?page=bs-staging-guard&tab=' . $tab );
	}

	/**
	 * Verarbeitet die Button-Klicks (POST). Alle Aktionen wirken NUR auf die
	 * Staging-Datenbank/-Installation. Nonce + Capability zwingend.
	 */
	public static function handle_actions() {
		if ( empty( $_POST['bsg_action'] ) || ! is_admin() ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['bsg_action'] ) );
		check_admin_referer( 'bsg_' . $action );

		$msg = '';

		switch ( $action ) {
			case 'cleanup':
				$plugins = array(
					'facebook-for-woocommerce/facebook-for-woocommerce.php',
					'woocommerce-trusted-shops/woocommerce-trusted-shops.php',
					'trusted-shops-easy-integration-for-woocommerce/main.php',
					'wp-fastest-cache/wpFastestCache.php',
					'maintenance/maintenance.php',
				);
				if ( function_exists( 'deactivate_plugins' ) ) {
					deactivate_plugins( $plugins, true );
				}
				update_option( 'woocommerce_force_ssl_checkout', 'no' );
				update_option( 'blog_public', 0 );
				if ( function_exists( 'wp_cache_flush' ) ) {
					wp_cache_flush();
				}
				$msg = 'Aufgeräumt: Live-Plugins deaktiviert, Checkout-SSL-Zwang aus, Suchmaschinen aus, Cache geleert.';
				break;

			case 'bacs_on':
				self::set_gateway_enabled( 'bacs', true );
				$msg = 'Vorkasse (Überweisung) im Checkout aktiviert — jetzt kannst du eine Testbestellung durchklicken.';
				break;

			case 'bacs_off':
				self::set_gateway_enabled( 'bacs', false );
				$msg = 'Vorkasse wieder deaktiviert.';
				break;

			case 'ppcp_on':
				update_option( 'bs_staging_guard_allow_gateways', array( 'ppcp-gateway', 'ppcp-card-button-gateway' ) );
				$msg = 'PayPal (PPCP) im Checkout freigeschaltet. WICHTIG: PPCP im Backend auf SANDBOX-Zugangsdaten stellen, sonst laufen echte Zahlungen!';
				break;

			case 'ppcp_off':
				delete_option( 'bs_staging_guard_allow_gateways' );
				$msg = 'PayPal (PPCP) wieder gesperrt.';
				break;

			case 'newpass':
				$pw  = wp_generate_password( 20, false );
				$uid = get_current_user_id();
				wp_set_password( $pw, $uid );
				// Sitzung erneuern, damit man nicht ausgeloggt wird.
				wp_clear_auth_cookie();
				wp_set_current_user( $uid );
				wp_set_auth_cookie( $uid, true );
				set_transient( 'bsg_newpass_' . $uid, $pw, 300 );
				$msg = 'newpass';
				break;

			case 'clear_maillog':
				$log = self::log_dir() . '/mail.log';
				if ( file_exists( $log ) ) {
					@file_put_contents( $log, '' ); // phpcs:ignore
				}
				$msg = 'Mail-Log geleert.';
				break;
		}

		$tab = isset( $_POST['bsg_tab'] ) ? sanitize_key( wp_unslash( $_POST['bsg_tab'] ) ) : 'tools';
		wp_safe_redirect( add_query_arg( 'bsg_msg', rawurlencode( $msg ), self::admin_url_tab( $tab ) ) );
		exit;
	}

	private static function set_gateway_enabled( $id, $on ) {
		$opt = get_option( 'woocommerce_' . $id . '_settings' );
		if ( ! is_array( $opt ) ) {
			$opt = array();
		}
		$opt['enabled'] = $on ? 'yes' : 'no';
		update_option( 'woocommerce_' . $id . '_settings', $opt );
	}

	public static function render_admin_page() {
		$tabs = array(
			'selftest' => 'Selbsttest',
			'tools'    => 'Werkzeuge',
			'maillog'  => 'Mail-Log',
			'refresh'  => 'Refresh',
			'playbook' => 'Playbook',
		);
		$current = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'selftest'; // phpcs:ignore
		if ( ! isset( $tabs[ $current ] ) ) {
			$current = 'selftest';
		}

		echo '<div class="wrap">';
		echo '<h1 style="display:flex;align-items:center;gap:10px;">⚠ Staging-Umgebung <span style="font-size:12px;background:#d63638;color:#fff;padding:2px 8px;border-radius:20px;">NICHT LIVE</span></h1>';

		// Statusmeldung nach Aktion.
		if ( isset( $_GET['bsg_msg'] ) ) { // phpcs:ignore
			$msg = sanitize_text_field( wp_unslash( $_GET['bsg_msg'] ) ); // phpcs:ignore
			if ( 'newpass' === $msg ) {
				$pw = get_transient( 'bsg_newpass_' . get_current_user_id() );
				delete_transient( 'bsg_newpass_' . get_current_user_id() );
				if ( $pw ) {
					echo '<div class="notice notice-success"><p><strong>Neues Staging-Passwort für ' . esc_html( wp_get_current_user()->user_login ) . ':</strong> <code style="font-size:15px;">' . esc_html( $pw ) . '</code><br>Jetzt in den Passwortmanager kopieren — es wird nur dieses eine Mal angezeigt.</p></div>';
				}
			} elseif ( '' !== $msg ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
			}
		}

		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			$cls = ( $slug === $current ) ? ' nav-tab-active' : '';
			echo '<a class="nav-tab' . esc_attr( $cls ) . '" href="' . esc_url( self::admin_url_tab( $slug ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</h2><div style="max-width:900px;margin-top:18px;">';

		switch ( $current ) {
			case 'tools':
				self::render_tools();
				break;
			case 'maillog':
				self::render_maillog();
				break;
			case 'refresh':
				self::render_refresh();
				break;
			case 'playbook':
				self::render_playbook();
				break;
			default:
				self::render_selftest_full();
		}

		echo '</div></div>';
	}

	private static function render_selftest_full() {
		$checks = self::run_checks();
		$colors = array( 'ok' => '#00a32a', 'warn' => '#dba617', 'fail' => '#d63638' );
		echo '<p>Bei jedem Aufruf wird geprüft, ob jeder Schutz tatsächlich <em>wirkt</em>.</p>';
		echo '<table class="widefat striped"><thead><tr><th style="width:1%"></th><th>Schutz</th><th>Status</th></tr></thead><tbody>';
		foreach ( $checks as $c ) {
			$col = isset( $colors[ $c['status'] ] ) ? $colors[ $c['status'] ] : $colors['warn'];
			echo '<tr><td style="color:' . esc_attr( $col ) . ';font-size:18px;">●</td><td><strong>' . esc_html( $c['label'] ) . '</strong></td><td>' . esc_html( $c['detail'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function tool_button( $action, $label, $desc, $primary = false, $confirm = '' ) {
		$cls  = $primary ? 'button button-primary' : 'button';
		$conf = $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '';
		echo '<tr><td style="padding:12px 0;border-bottom:1px solid #eee;width:230px;"><form method="post"' . $conf . '>';
		wp_nonce_field( 'bsg_' . $action );
		echo '<input type="hidden" name="bsg_action" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="bsg_tab" value="tools">';
		echo '<button class="' . esc_attr( $cls ) . '">' . esc_html( $label ) . '</button>';
		echo '</form></td><td style="padding:12px 0 12px 16px;border-bottom:1px solid #eee;color:#50575e;">' . wp_kses_post( $desc ) . '</td></tr>';
	}

	private static function render_tools() {
		echo '<p>Diese Aktionen wirken <strong>nur auf diese Staging-Installation</strong>. Die Live-Datenbank ist für den Staging-Benutzer nicht erreichbar.</p>';
		echo '<table style="width:100%;border-collapse:collapse;">';
		self::tool_button( 'cleanup', 'Testumgebung aufräumen', 'Deaktiviert Facebook, Trusted Shops, WP Fastest Cache und den Wartungsmodus, schaltet den Checkout-SSL-Zwang aus und sperrt Suchmaschinen. <strong>Nach jedem Refresh einmal drücken.</strong>', true );
		self::tool_button( 'bacs_on', 'Vorkasse aktivieren', 'Schaltet „Vorkasse / Überweisung" im Checkout frei, damit du eine Testbestellung ohne echtes Zahlungsmittel durchklicken kannst.' );
		self::tool_button( 'bacs_off', 'Vorkasse deaktivieren', 'Nimmt die Vorkasse wieder raus.' );
		self::tool_button( 'ppcp_on', 'PayPal-Sandbox testen', 'Schaltet PayPal (PPCP) im Checkout frei — <strong>nur zusammen mit Sandbox-Zugangsdaten im PPCP-Backend benutzen</strong>, sonst laufen echte Zahlungen.', false, 'PayPal wird freigeschaltet. Hast du PPCP im Backend auf SANDBOX gestellt?' );
		self::tool_button( 'ppcp_off', 'PayPal wieder sperren', 'Nimmt PayPal aus dem Checkout.' );
		self::tool_button( 'newpass', 'Neues Staging-Passwort', 'Setzt dein wp-admin-Passwort neu und zeigt es einmal an. Du bleibst eingeloggt.' );
		echo '</table>';
	}

	private static function render_maillog() {
		$log = self::log_dir() . '/mail.log';
		echo '<p>Alle auf Staging „versendeten" Mails werden hier abgefangen und protokolliert — Empfängeradressen maskiert. Beim Kunden kommt nichts an.</p>';
		if ( ! file_exists( $log ) || 0 === (int) filesize( $log ) ) {
			echo '<p><em>Noch keine Mail abgefangen.</em></p>';
			return;
		}
		$lines = array_slice( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ), -100 );
		echo '<pre style="background:#1e2430;color:#e7ebf2;padding:14px;border-radius:8px;overflow:auto;max-height:420px;">' . esc_html( implode( "\n", $lines ) ) . '</pre>';
		echo '<form method="post" onsubmit="return confirm(\'Mail-Log wirklich leeren?\');">';
		wp_nonce_field( 'bsg_clear_maillog' );
		echo '<input type="hidden" name="bsg_action" value="clear_maillog"><input type="hidden" name="bsg_tab" value="maillog">';
		echo '<button class="button">Mail-Log leeren</button></form>';
	}

	private static function render_refresh() {
		echo '<h2>Live → Staging aktualisieren</h2>';
		echo '<p>Der komplette Refresh läuft bewusst <strong>nicht</strong> als Knopf hier im Backend, sondern als Skript auf dem Server. Grund: Der Staging-Datenbank-Benutzer hat <strong>keinen Zugriff auf die Live-Datenbank</strong> — das ist die Brandmauer zwischen den beiden Umgebungen, und die wollen wir nicht aufweichen. Das Skript läuft mit den nötigen Rechten und mit einem Backup-Sicherheitsnetz.</p>';
		echo '<p>Per SSH einloggen und ausführen:</p>';
		echo '<pre style="background:#1e2430;color:#e7ebf2;padding:14px;border-radius:8px;">ssh zrwvmulk@host262.checkdomain.de' . "\n" . 'bash ~/refresh-staging.sh</pre>';
		echo '<p>Das Skript sichert beide Datenbanken, zieht Dateien und DB von Live, schreibt die URLs um, räumt auf und setzt dein Staging-Passwort neu. Danach hier auf <a href="' . esc_url( self::admin_url_tab( 'selftest' ) ) . '">Selbsttest</a> prüfen, ob alles grün ist.</p>';
		echo '<p style="color:#787c82;">Nach dem Refresh sind alle Live-Plugins wieder aktiv — das Skript deaktiviert die kritischen erneut. Falls du es manuell brauchst: der „Testumgebung aufräumen"-Knopf unter <a href="' . esc_url( self::admin_url_tab( 'tools' ) ) . '">Werkzeuge</a> macht dasselbe.</p>';
	}

	private static function render_playbook() {
		$rows = array(
			array( 'Staging auf Live-Stand bringen', 'REFRESH', '<code>bash ~/refresh-staging.sh</code> auf dem Server. Immer der erste Schritt vor einer Testrunde. Danach „Testumgebung aufräumen".' ),
			array( 'Nur mal etwas ausprobieren', 'FREI', 'Einfach auf Staging machen. Fließt nie zurück nach Live, beim nächsten Refresh wieder weg.' ),
			array( 'Fremd-Update (Plugin / WP-Core)', '2× KLICKEN', 'Refresh → Update auf Staging → testen. Wenn gut: dasselbe Update auf <strong>Live</strong> klicken (mit Backup). Dateien nicht kopieren — der Updater macht Datei + DB-Migration zusammen.' ),
			array( 'Eigenes Plugin / Feature', 'DEPLOY', 'Auf Staging entwickeln &amp; testen → nur die Plugin-<strong>Dateien</strong> nach Live (git pull / rsync). Kein DB-Schritt.' ),
		);
		echo '<h2>Die 3 Regeln</h2><ol>';
		echo '<li><strong>Datenbank nur Live → Staging.</strong> Nie zurück — würde neue Live-Bestellungen überschreiben. Es gibt bewusst keinen „Sync Staging→Live"-Knopf.</li>';
		echo '<li><strong>Eigener Code vs. Fremd-Update.</strong> Eigenen Code: Dateien deployen. Fremd-Update: jede Umgebung klickt selbst.</li>';
		echo '<li><strong>DB-Einstellungen fließen nicht mit.</strong> WooCommerce-/Germanized-/Plugin-Settings auf Live von Hand nachziehen — auf Staging Klickpfade mitschreiben.</li>';
		echo '</ol>';

		echo '<h2>Anwendungsfälle</h2><table class="widefat striped"><thead><tr><th>Ich will…</th><th>Modus</th><th>So läuft es</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td><strong>' . esc_html( $r[0] ) . '</strong></td><td><code>' . esc_html( $r[1] ) . '</code></td><td>' . wp_kses_post( $r[2] ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>Kaufprozess testen</h2>';
		echo '<p><strong>Ebene A (meist ausreichend):</strong> Unter <a href="' . esc_url( self::admin_url_tab( 'tools' ) ) . '">Werkzeuge</a> „Vorkasse aktivieren", dann Testbestellung durchklicken. Prüfen: Bestellung in der Übersicht, Mail im <a href="' . esc_url( self::admin_url_tab( 'maillog' ) ) . '">Mail-Log</a> (nicht beim Kunden), Gutschein-PDF, Rechnungs-PDF, Lagerbestand, Germanized-Felder.</p>';
		echo '<p><strong>Ebene B (PayPal selbst):</strong> PPCP im Backend auf Sandbox stellen, „PayPal-Sandbox testen" drücken, mit Sandbox-Käuferkonto durchklicken. So reproduzierst du den PPCP-Timing-Bug ohne echtes Geld.</p>';
		echo '<p><strong>Amelia:</strong> Buchung separat testen (Termin → Produkt → Bestätigung).</p>';

		echo '<h2>Zugang</h2><ul>';
		echo '<li>Nur <strong>Firefox</strong> (oder ein Chrome-Profil, das die Live-Seite nie besucht hat). In diesem Browser niemals den Live-Shop öffnen — sonst sperrt HSTS die Staging.</li>';
		echo '<li>URL mit <code>http://</code> eintippen. https folgt bei der Zertifikatsverlängerung am 06.10.2026.</li>';
		echo '</ul>';
	}

	/**
	 * Wenn ein Check hart fehlschlägt, darf das nicht nur im Dashboard stehen.
	 */
	public static function failure_notice() {
		$failed = array();

		foreach ( self::run_checks() as $check ) {
			if ( 'fail' === $check['status'] ) {
				$failed[] = $check['label'] . ': ' . $check['detail'];
			}
		}

		if ( ! $failed ) {
			return;
		}

		echo '<div class="notice notice-error"><p><strong>BS Staging Guard — Schutz unvollständig!</strong></p><ul style="list-style:disc;padding-left:20px;">';

		foreach ( $failed as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}

		echo '</ul><p>Auf dieser Umgebung nichts testen, bis das behoben ist.</p></div>';
	}
}

BS_Staging_Guard::boot();
