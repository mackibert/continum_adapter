#!/usr/bin/env bash
#
# Test-Aufrufe für den BA-Endpoint (ba_order.php bzw. Forwarder _/helper/mailer.php)
# GET-Vertrag:  ernie=<sessionId>   e=<Veranstaltung>   n=<Bemerkungen>
#
# WICHTIG ZU WISSEN:
#  - OHNE ernie  -> TESTMODUS: Mail geht NUR an schramm@objectix.de  (sicher)
#  - MIT  ernie  -> NORMALBETRIEB: versendet an die ECHTEN Empfänger
#                   (baorder@, ba_email der Adresse, versand@herzstiftung.de,
#                    gast-waldmann@herzstiftung.de) -- nicht leichtfertig testen!
#  - DEDUP (dedup_window=0): eine inhaltlich identische Mail wird beim 2. Mal
#    NICHT erneut versendet -> Body enthält dann "Doublette unterdrückt".
#    Zum Wiederholen das Feld n=... variieren (ändert den Body -> neue Prüfsumme).
#  - WARENKORB: jeder Lauf benennt babaskets.session um ("verbraucht" sie).
#    Für echte Wiederholungen die babaskets/baaddress-Zeile vorher neu anlegen.
#  - Der Endpoint antwortet IMMER mit HTTP 200. Erfolg/Fehler steht im BODY:
#    "REGULAR" / "### ENDE TEST ###" = ok; sonst "FATAL"/"DB-Fehler"/"Template fehlt".
#    -> nicht auf den HTTP-Status prüfen, sondern auf diese Marker.

set -u

# ── anpassen ───────────────────────────────────────────────────────────────
BASE="https://adapter-neu.herzstiftung.de"
EP="/ba_order.php"                                # oder Forwarder: /_/helper/mailer.php
ORIGIN="https://www.beauftragte-herzstiftung.de"  # muss in der CORS-Whitelist stehen
SESSION="628bdb8941457_65c473a343645"             # echte ernie für Punkt 4
# ───────────────────────────────────────────────────────────────────────────
URL="${BASE}${EP}"
echo "Ziel: $URL"
echo

echo "== 1) OPTIONS-Preflight (CORS): erwartet 204 + Access-Control-Allow-* =="
curl -s -D - -o /dev/null -X OPTIONS "$URL" \
  -H "Origin: $ORIGIN" \
  -H "Access-Control-Request-Method: GET" \
  -H "Access-Control-Request-Headers: content-type"
echo

echo "== 2) Testmodus (ohne ernie) -- sicher, Mail nur an schramm@objectix.de =="
echo -n "   Status-Marker: "
curl -s -G "$URL" -H "Origin: $ORIGIN" \
  | grep -Eo 'REGULAR|### ENDE TEST ###|FATAL|DB-Fehler|Template fehlt|Doublette unterdrückt' \
  | tail -1
echo

echo "== 3) Testmodus, voller Response (zum Reinschauen) =="
curl -s -G "$URL" -H "Origin: $ORIGIN"
echo
echo

echo "== 4) ACHTUNG ECHT: Bestellung mit ernie -- versendet an REALE Empfänger! =="
echo "   Standardmäßig auskommentiert. Erst aktivieren, wenn du wirklich senden willst."
# curl -s -G "$URL" -H "Origin: $ORIGIN" \
#   --data-urlencode "ernie=${SESSION}" \
#   --data-urlencode "e=Herzwochen 2026, Stand Süd" \
#   --data-urlencode "n=Test $(date +%H:%M:%S) -- Umlaute äöüß"
# echo

# ── Gegencheck in der DB (separat ausführen) ────────────────────────────────
# SELECT id, address, subject, status, LEFT(smtp_response,60) AS resp, created_at
#   FROM mailer ORDER BY id DESC LIMIT 8;
dd
