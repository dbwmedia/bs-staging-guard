# BS Staging Guard

Must-Use-Plugin, das eine Staging-Kopie des Bootsschule-Shops davon abhält, echte Kunden zu erreichen: kein Mailversand, keine Live-Zahlungen, kein Cron, keine Webhooks, kein Google.

## Installation

1. `bs-staging-guard.php` nach `wp-content/mu-plugins/` hochladen (Verzeichnis ggf. anlegen).
2. Fertig. MU-Plugins werden automatisch geladen, es gibt keinen Aktivieren-Button und man kann sie im Backend nicht versehentlich deaktivieren.

Die Datei muss **direkt** in `mu-plugins/` liegen, nicht in einem Unterordner — WordPress lädt dort nur Dateien auf oberster Ebene.

## Wann greift das Plugin?

Fail-Safe-Prinzip: Es aktiviert sich **nur bei positiver Staging-Erkennung**. Kann die Umgebung nicht eindeutig zugeordnet werden, passiert nichts. Ein versehentliches Mitkopieren auf Live ist damit folgenlos.

**Hart abgeschaltet** bei Host `berlin-bootsschule.de` / `www.berlin-bootsschule.de` — das überstimmt jeden anderen Marker.

**Aktiv** bei:

- Host beginnt mit `staging.`, `stage.`, `dev.` oder `test.`
- Host enthält `.staging.` oder `staging-`
- Host ist `localhost`, endet auf `.local`, `.test` oder `.ddev.site`
- Host steht in `BS_STAGING_GUARD_HOSTS`
- `WP_ENVIRONMENT_TYPE` ist `staging`, `development` oder `local`

Ohne HTTP-Host (WP-CLI, Cron) wird der Host aus `siteurl` in der Datenbank abgeleitet — nach einem Live→Staging-Refresh mit korrektem Search-Replace stimmt der also automatisch.

## Was passiert auf Staging

| Schutz | Wirkung |
|---|---|
| Mailversand | Alles, was über `wp_mail()` geht, wird abgefangen: WooCommerce, Germanized, Amelia, `bs-custom-mail`, `bs-bootsschule-booking`. Standard: verwerfen und dem aufrufenden Code Erfolg melden, damit z. B. die `wp2_bs_custom_mail_stats`-Logik normal weiterläuft. |
| Zahlungsarten | PPCP/PayPal, WooPayments, Stripe, Klarna, Mollie, Amazon Pay werden aus dem Checkout entfernt. WooPayments wird zusätzlich per `wcpay_dev_mode` in den Testmodus gezwungen. |
| WP-Cron | `DISABLE_WP_CRON` wird gesetzt — keine zeitgesteuerten Mails, Erinnerungen oder Action-Scheduler-Läufe. |
| Webhooks | `woocommerce_webhook_should_deliver` wird auf `false` gesetzt. |
| Suchmaschinen | `blog_public` auf 0, `noindex`-Robots-Meta, `X-Robots-Tag`-Header. |
| Kennzeichnung | Roter Admin-Bar-Eintrag „⚠ STAGING", roter Admin-Footer, Dashboard-Widget mit Selbsttest. |

## Selbsttest im Dashboard

Das Dashboard-Widget listet nicht ab, was registriert *wurde*, sondern prüft bei jedem Aufruf, ob jeder Schutz tatsächlich *wirkt*:

| Check | Wie geprüft wird |
|---|---|
| Umgebungserkennung | zeigt Host und die Regel, die gegriffen hat |
| Mailversand | echter `wp_mail()`-Testaufruf — es wird nachgewiesen, dass er bei unserem Filter landet. Versendet wird dabei garantiert nichts. |
| Zahlungsarten | die real aktivierten Gateways laufen durch den eigenen Filter; angezeigt wird, was blockiert wurde und was im Checkout übrig bleibt |
| WP-Cron | `DISABLE_WP_CRON` wird geprüft |
| Webhooks | Filterregistrierung wird geprüft |
| Suchmaschinen | `get_option('blog_public')` wird ausgelesen — muss 0 sein |
| Mail-Log | Verzeichnis vorhanden, schreibbar, `.htaccess` da, Anzahl abgefangener Mails |
| Zugriffsschutz | prüft, ob HTTP-Basic-Auth beim PHP ankommt |

Ampel: **grün** = wirkt, **gelb** = Hinweis oder nicht prüfbar, **rot** = Schutz greift nicht.

Fällt ein Check auf **rot**, erscheint zusätzlich auf *jeder* Admin-Seite ein roter Fehlerhinweis — man muss dafür nicht aufs Dashboard.

Ein häufiger gelber Fall ist der Zugriffsschutz: je nach FastCGI-Konfiguration bekommt PHP die Basic-Auth-Info nicht durchgereicht, obwohl sie greift. Einmal im privaten Fenster gegenprüfen, dann ist die Sache klar.

### Mail-Log

Jede abgefangene Mail wird protokolliert nach `wp-content/bs-staging-guard/mail.log`. Das Verzeichnis bekommt automatisch eine `.htaccess`, die Webzugriff sperrt.

Empfängeradressen werden **maskiert** geloggt (`d***@example.com`), damit im Log keine vollständigen Kundendaten liegen. Geloggt werden nur Zeitstempel, maskierter Empfänger, Betreff und Anzahl Anhänge — keine Namen, keine Mailinhalte.

## Konfiguration (alles optional, in `wp-config.php`)

```php
// Mails nicht verwerfen, sondern an eine Testadresse umleiten.
// Betreff bekommt "[STAGING]", der Originalempfänger steht im Mailkopf.
define( 'BS_STAGING_GUARD_MAIL_REDIRECT', 'technik@dbw-media.de' );

// Zusätzliche Hosts, die als Staging gelten sollen.
define( 'BS_STAGING_GUARD_HOSTS', [ 'bootsschule-test.example.de' ] );

// Zusätzliche Produktivhosts, auf denen das Plugin sich abschalten muss.
define( 'BS_STAGING_GUARD_LIVE_HOSTS', [ 'shop.berlin-bootsschule.de' ] );

// Erkennung hart erzwingen (true = an, false = aus). Überstimmt alles.
define( 'BS_STAGING_GUARD_FORCE', true );

// Einzelne Zahlungsarten doch erlauben — z. B. wenn PPCP im Sandbox-Modus
// konfiguriert ist und du den echten Checkout-Flow testen willst.
define( 'BS_STAGING_GUARD_ALLOW_GATEWAYS', [ 'ppcp-gateway' ] );

// Cron ausnahmsweise laufen lassen (nur mit gutem Grund).
define( 'BS_STAGING_GUARD_ALLOW_CRON', true );

// Frontend komplett hinter Login legen.
define( 'BS_STAGING_GUARD_REQUIRE_LOGIN', true );

// Ausgehende HTTP-Requests an bestimmte Hosts blockieren (Teilstring-Match).
define( 'BS_STAGING_GUARD_HTTP_BLOCK', [ 'api.paypal.com', 'google-analytics.com' ] );

// Mail-Log abschalten bzw. Adressen unmaskiert loggen.
define( 'BS_STAGING_GUARD_LOG', false );
define( 'BS_STAGING_GUARD_LOG_FULL_EMAIL', true );
```

## Grenzen — was das Plugin NICHT kann

- **Mails, die an `wp_mail()` vorbeigehen.** Plugins, die PHPMailer oder `mail()` direkt aufrufen, oder die per API versenden (Brevo, Mailchimp, SendGrid), werden nicht erfasst. Für den Shop hier ist das geprüft: `bs-custom-mail` und `bs-bootsschule-booking` gehen sauber über `wp_mail()`.
- **Mails von externen Diensten.** PayPal und Stripe verschicken ihre Belege von ihren eigenen Servern. Deshalb ist das Sperren der Gateways die eigentliche Absicherung, nicht der Mailfilter.
- **System-Cronjobs.** Wenn auf dem Server ein echter Cronjob `wp-cron.php` aufruft, greift `DISABLE_WP_CRON` nicht. Auf Staging also keinen Server-Cron einrichten.
- **Zugriffsschutz.** `noindex` ist kein Passwortschutz. HTTP-Basic-Auth gehört auf Serverebene (Plesk), nicht ins PHP.
- **Anonymisierung von Kundendaten.** Bewusst nicht enthalten — die Staging-DB enthält weiterhin echte Bestell- und Kundendaten. Solange die Umgebung rein intern ist und hinter Basic-Auth liegt, ist das vertretbar. Sobald Externe Zugriff bekommen, muss das nachgezogen werden.

## Nach jedem Live → Staging Refresh prüfen

1. Admin-Bar ist rot und zeigt „⚠ STAGING" → Plugin greift.
2. Dashboard-Widget listet alle Schutzmechanismen.
3. Testbestellung durchklicken: Checkout darf keine Live-Zahlungsart anbieten.
4. `wp-content/bs-staging-guard/mail.log` prüfen — dort müssen die abgefangenen Mails auftauchen.

Wenn die Admin-Bar **nicht** rot ist, hat die Erkennung nicht gegriffen. Dann `BS_STAGING_GUARD_FORCE` in der `wp-config.php` der Staging-Instanz setzen, bevor irgendetwas getestet wird.

## Dateien

- `bs-staging-guard.php` — das MU-Plugin (einzige Datei, die auf den Server gehört)
- `test-detection.php` — Testharness Umgebungserkennung: `php test-detection.php`
- `test-mail.php` — Testharness Mailschutz: `php test-mail.php` und `php test-mail.php redirect`

Die Harnesses bauen ein Mini-Hook-System nach und laufen ohne WordPress. Nach jeder Änderung am Plugin einmal beide durchlaufen lassen — Exit-Code 0 heisst grün.

## Changelog

**2.0.0**
- Neue Admin-Seite „⚠ Staging" (eigener Menüpunkt, `manage_options`) mit fünf Tabs: Selbsttest, Werkzeuge, Mail-Log, Refresh, Playbook.
- **Werkzeuge** — nonce-geschützte Ein-Klick-Aktionen, die ausschließlich auf die Staging-DB wirken: „Testumgebung aufräumen" (Live-Plugins deaktivieren, SSL-Zwang aus, Suchmaschinen aus, Cache), Vorkasse an/aus, PayPal-Sandbox freischalten/sperren, Staging-Passwort neu setzen (bleibt eingeloggt), Mail-Log leeren.
- **Playbook** direkt im Backend dokumentiert (Regeln, Anwendungsfälle, Kauf-Test).
- **Refresh** bewusst KEIN Backend-Knopf — der Staging-DB-Benutzer hat keinen Zugriff auf die Live-DB (Brandmauer); die Seite zeigt den Server-Befehl und erklärt es.
- `filter_gateways()` liest jetzt zusätzlich die Option `bs_staging_guard_allow_gateways` (vom PPCP-Button gesetzt), nicht nur die Konstante.

**1.1.0**
- Dashboard-Widget prüft die Schutzmechanismen jetzt zur Laufzeit (Selbsttest) statt nur die Registrierung aufzulisten; roter Admin-Hinweis bei hartem Fehlschlag.
- `pre_wp_mail` läuft jetzt mit `PHP_INT_MIN` statt `PHP_INT_MAX`. Der Hook bricht beim ersten Nicht-Null-Rückgabewert ab — mit der alten Priorität hätte ein anderes Mail-Plugin den Versand vorher an sich reissen und tatsächlich senden können.
- **Bugfix:** Der Doppel-Ladeschutz lief über `class_exists()`. PHP bindet Klassendeklarationen auf oberster Ebene aber schon beim Kompilieren (Early Binding) — die Klasse existierte also bereits, bevor die erste Zeile lief, und die Datei verliess sich sofort selbst. Das Plugin wäre nie gestartet, ohne jede Fehlermeldung. Läuft jetzt über eine Konstante.

**1.0.0**
- Erstfassung
