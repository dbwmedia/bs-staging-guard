#!/bin/bash
#
# refresh-staging.sh — bringt staging.berlin-bootsschule.de auf den aktuellen Live-Stand.
#
# Richtung IMMER nur Live -> Staging. Schreibt NIE nach Live.
# Nutzt wp-cli, das seine DB-Zugangsdaten aus der jeweiligen wp-config.php liest —
# es wird KEIN Datenbank-Passwort abgefragt.
#
# Aufruf:  bash ~/refresh-staging.sh
#
set -euo pipefail

# --- Pfade / Konstanten -------------------------------------------------------
LIVE="$HOME/bootsschule2026"
STAGING="$HOME/staging.berlin-bootsschule.de"
BACKUPS="$HOME/_backups"
WP="$HOME/bin/wp"                      # wp-cli auf PHP 8.4
LIVE_HOST_A="https://www.berlin-bootsschule.de"
STG_URL="http://staging.berlin-bootsschule.de"
ADMIN_ID=7                            # dbwmedia_dennis
export LC_ALL=C
STAMP="$(date +%Y%m%d-%H%M)"

say(){ printf '\n\033[1;34m== %s\033[0m\n' "$1"; }

# --- Sicherheitsabfrage -------------------------------------------------------
echo "Dieses Skript ueberschreibt die STAGING-Umgebung mit dem aktuellen Live-Stand."
echo "Live wird nur gelesen, nie veraendert."
read -r -p "Weiter? (tippe: ja) " OK
[ "$OK" = "ja" ] || { echo "Abgebrochen."; exit 1; }

mkdir -p "$BACKUPS"

# --- 0. Sicherheitsnetz: beide Datenbanken sichern ---------------------------
say "Backups"
( cd "$LIVE"    && "$WP" db export "$BACKUPS/live-$STAMP.sql"        --skip-plugins --skip-themes >/dev/null 2>&1 )
( cd "$STAGING" && "$WP" db export "$BACKUPS/staging-vor-$STAMP.sql" --skip-plugins --skip-themes >/dev/null 2>&1 ) || true
echo "  Live-DB    -> $BACKUPS/live-$STAMP.sql"
echo "  Staging-DB -> $BACKUPS/staging-vor-$STAMP.sql (falls vorhanden)"

# --- 1. Dateien Live -> Staging ----------------------------------------------
# Ausgeschlossen: wp-config.php (zeigt auf zrwvmulk2), .htaccess (Basic Auth),
# das komplette mu-plugins/ (dort lebt bs-staging-guard, das es auf Live nicht gibt),
# das Guard-Log, sowie Cache/Upgrade/Logs.
say "Dateien synchronisieren"
rsync -a --delete \
  --exclude 'wp-config.php' \
  --exclude '.htaccess' \
  --exclude 'wp-content/mu-plugins/' \
  --exclude 'wp-content/bs-staging-guard/' \
  --exclude 'wp-content/cache/' \
  --exclude 'wp-content/upgrade/' \
  --exclude 'debug.log' \
  --exclude '*.log' \
  "$LIVE"/ "$STAGING"/
echo "  fertig."

# --- 2. Datenbank importieren -------------------------------------------------
cd "$STAGING"

# Not-Aus: nur weitermachen, wenn Staging wirklich auf die Staging-DB zeigt.
DBNAME="$("$WP" config get DB_NAME --skip-plugins --skip-themes 2>/dev/null)"
if [ "$DBNAME" != "zrwvmulk2" ]; then
  echo "ABBRUCH: Staging-wp-config zeigt auf '$DBNAME', erwartet 'zrwvmulk2'."
  echo "Es wurde NICHTS importiert."
  exit 1
fi

say "Live-Datenbank in Staging importieren"
# frischer, konsistenter Dump direkt aus Live (nur wp2_-Tabellen)
TABLES="$( cd "$LIVE" && "$WP" db tables --all-tables-with-prefix --format=csv --skip-plugins --skip-themes 2>/dev/null )"
( cd "$LIVE" && "$WP" db export "$BACKUPS/live-wp2-$STAMP.sql" --tables="$TABLES" \
    --add-drop-table --single-transaction --quick --skip-lock-tables \
    --skip-plugins --skip-themes >/dev/null 2>&1 )
"$WP" db import "$BACKUPS/live-wp2-$STAMP.sql" --skip-plugins --skip-themes
echo "  importiert."

# --- 3. URLs umschreiben ------------------------------------------------------
say "URLs Live -> Staging"
sr(){ "$WP" search-replace "$1" "$2" --all-tables-with-prefix --precise \
        --recurse-objects --skip-columns=guid --skip-plugins --skip-themes \
        --report-changed-only 2>/dev/null || true; }

# normale Protokoll-Varianten
sr "https://www.berlin-bootsschule.de" "$STG_URL"
sr "http://www.berlin-bootsschule.de"  "$STG_URL"
sr "https://berlin-bootsschule.de"     "$STG_URL"
sr "http://berlin-bootsschule.de"      "$STG_URL"
# JSON-kodiert (Block-Editor / Elementor)
sr 'https:\/\/www.berlin-bootsschule.de' 'http:\/\/staging.berlin-bootsschule.de'
sr 'http:\/\/www.berlin-bootsschule.de'  'http:\/\/staging.berlin-bootsschule.de'
sr 'https:\/\/berlin-bootsschule.de'     'http:\/\/staging.berlin-bootsschule.de'
sr 'http:\/\/berlin-bootsschule.de'      'http:\/\/staging.berlin-bootsschule.de'
# Serverpfad
sr "/bootsschule2026/" "/staging.berlin-bootsschule.de/"

# serialisierte Objekte (Borlabs u.a.) — nur wp2_options, MIT geladenen Plugins
sro(){ "$WP" search-replace "$1" "$2" wp2_options --precise --recurse-objects \
         --skip-columns=guid --report-changed-only 2>/dev/null || true; }
sro "https://www.berlin-bootsschule.de" "$STG_URL"
sro "http://berlin-bootsschule.de"      "$STG_URL"
sro "www.berlin-bootsschule.de"         "staging.berlin-bootsschule.de"

# Array-Schluessel-Cache des PDF-Plugins (wird neu aufgebaut)
"$WP" option delete wpo_wcpdf_installed_template_paths --skip-plugins --skip-themes 2>/dev/null || true

# --- 4. Aufraeumen & Schutz scharf schalten ----------------------------------
say "Aufraeumen"
"$WP" transient delete --all --skip-plugins --skip-themes 2>/dev/null || true
"$WP" cache flush --skip-plugins --skip-themes 2>/dev/null || true

# Plugins, die auf Staging nichts verloren haben
"$WP" plugin deactivate \
  facebook-for-woocommerce \
  trusted-shops-easy-integration-for-woocommerce \
  wp-fastest-cache \
  maintenance \
  --skip-plugins --skip-themes 2>/dev/null || true

# http-Betrieb: keinen SSL-Zwang im Checkout
"$WP" option update woocommerce_force_ssl_checkout no --skip-plugins --skip-themes 2>/dev/null || true

# Suchmaschinen aussperren (Gurt & Hosenträger neben dem Guard)
"$WP" option update blog_public 0 --skip-plugins --skip-themes 2>/dev/null || true

# --- 5. Staging-Admin-Passwort neu setzen ------------------------------------
# Der Import bringt die LIVE-Passwoerter mit — deshalb neu setzen.
say "Neues Staging-Passwort fuer dbwmedia_dennis"
NEWPW="$(openssl rand -base64 18 | tr -d '/+=')"
"$WP" user update "$ADMIN_ID" --user_pass="$NEWPW" --skip-plugins --skip-themes >/dev/null 2>&1
echo "  ============================================="
echo "  wp-admin  Benutzer: dbwmedia_dennis"
echo "  wp-admin  Passwort: $NEWPW"
echo "  ============================================="
echo "  -> in den Passwortmanager, nicht notieren-und-liegenlassen."

# --- 6. Kurzkontrolle ---------------------------------------------------------
say "Kontrolle"
echo -n "  siteurl : "; "$WP" option get siteurl  --skip-plugins --skip-themes 2>/dev/null
echo -n "  home    : "; "$WP" option get home     --skip-plugins --skip-themes 2>/dev/null
echo -n "  Bestellungen: "; echo "SELECT COUNT(*) FROM wp2_posts WHERE post_type='shop_order';" | "$WP" db query --skip-plugins --skip-themes 2>/dev/null | tail -1
echo -n "  Erreichbar (401 ohne Login erwartet): "; curl -sI --max-time 10 http://staging.berlin-bootsschule.de/ | head -1

say "Refresh fertig"
echo "Jetzt in Firefox: http://staging.berlin-bootsschule.de  (Basic Auth + neues wp-admin-Passwort)"
echo "Dashboard oeffnen und den Selbsttest pruefen — alles gruen ausser evtl. Zahlungsarten (gelb)."
