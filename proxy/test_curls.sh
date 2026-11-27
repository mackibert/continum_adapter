#!/usr/bin/env bash
# =============================================================================
# FRB-Proxy / DHS-Adapter — Test-cURLs
# =============================================================================
# Voraussetzungen:
#   - BASE_URL auf die eigene Instanz anpassen
#   - TOKEN_* durch echte FRB-Tokens aus der Sandbox ersetzen
#   - DEBUG_SECRET aus .env eintragen (APP_DEBUG_SECRET)
#
# Flags:
#   -v          Verbose-Ausgabe inkl. Response-Header
#   -L          Folgt Redirects (3xx)
#   -s          Silent (kein Fortschrittsbalken)
#   -o /dev/null Unterdrückt Body-Ausgabe (für Header-only-Tests)
#   -w "..."    Ausgabe nach Response (Status, Zeit etc.)
# =============================================================================

BASE_URL="https://adapter-neu.herzstiftung.de/proxy/frb_forward.php"
TOKEN_DONATION="REPLACE_WITH_DONATION_TOKEN"
TOKEN_DONATION_DSHF="REPLACE_WITH_DONATION_DSHF_TOKEN"
TOKEN_MEMBER="REPLACE_WITH_MEMBER_TOKEN"
DEBUG_SECRET="REPLACE_WITH_APP_DEBUG_SECRET"

SUCCESS_URL="https://www.herzstiftung.de/spenden/danke"
CALLBACK_URL="https://www.herzstiftung.de/mein-konto/willkommen"

DIVIDER="------------------------------------------------------------"


# =============================================================================
# 1. target=donation — Standard-Spende
# =============================================================================
echo "$DIVIDER"
echo "1a) donation — Minimal (token + amount, kein successURL)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&token=${TOKEN_DONATION}&amount=25.00"

echo
echo "$DIVIDER"
echo "1b) donation — Vollständig mit successURL, jwt und usage"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&token=${TOKEN_DONATION}&amount=50.00\
&successURL=$(python3 -c "import urllib.parse; print(urllib.parse.quote('${SUCCESS_URL}'))")\
&usage=Herzforschung\
&jwt=DUMMY_JWT_FROM_FRONTEND"

echo
echo "$DIVIDER"
echo "1c) donation — DEBUG-Modus (kein Redirect, zeigt Log-Buffer)"
echo "$DIVIDER"
curl -s \
  "${BASE_URL}?target=donation&token=${TOKEN_DONATION}&amount=10.00&debug=${DEBUG_SECRET}"

echo
echo "$DIVIDER"
echo "1d) donation — amount=0 (Grenzwert)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&token=${TOKEN_DONATION}&amount=0"


# =============================================================================
# 2. target=donation_dshf — DSHF-Spende (usage wird zu anmerkungen)
# =============================================================================
echo
echo "$DIVIDER"
echo "2a) donation_dshf — Mit usage (wird zu anmerkungen)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation_dshf&token=${TOKEN_DONATION_DSHF}&amount=30.00\
&usage=Herzforschung+F%C3%B6rderung"

echo
echo "$DIVIDER"
echo "2b) donation_dshf — DEBUG-Modus"
echo "$DIVIDER"
curl -s \
  "${BASE_URL}?target=donation_dshf&token=${TOKEN_DONATION_DSHF}&amount=15.00&debug=${DEBUG_SECRET}"


# =============================================================================
# 3. target=member — Mitglieds-Registrierung (erzeugt JWT)
# =============================================================================
echo
echo "$DIVIDER"
echo "3a) member — Mit callback-URL (ott=<access_token> wird injiziert)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=member&token=${TOKEN_MEMBER}\
&callback=$(python3 -c "import urllib.parse; print(urllib.parse.quote('${CALLBACK_URL}'))")\
&email=test%40example.com"

echo
echo "$DIVIDER"
echo "3b) member — Ohne callback (Fallback auf DEFAULT_SUCCESS_URL)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=member&token=${TOKEN_MEMBER}"

echo
echo "$DIVIDER"
echo "3c) member — DEBUG-Modus (JWT + Redirect-URL im Log sichtbar)"
echo "$DIVIDER"
curl -s \
  "${BASE_URL}?target=member&token=${TOKEN_MEMBER}\
&callback=$(python3 -c "import urllib.parse; print(urllib.parse.quote('${CALLBACK_URL}'))")\
&debug=${DEBUG_SECRET}"

echo
echo "$DIVIDER"
echo "3d) member — X-Request-ID Header mitgeben (Tracing)"
echo "$DIVIDER"
curl -v -L \
  -H "X-Request-ID: test-$(date +%s)" \
  "${BASE_URL}?target=member&token=${TOKEN_MEMBER}&callback=$(python3 -c "import urllib.parse; print(urllib.parse.quote('${CALLBACK_URL}'))")"


# =============================================================================
# 4. Token mit eingebettetem Query-String (Java-Legacy-Format)
#    frb_forward.php trennt Token und extra-Params beim '?' automatisch
# =============================================================================
echo
echo "$DIVIDER"
echo "4) donation — Token mit eingebettetem ?-Separator (Legacy)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&token=${TOKEN_DONATION}%3FsuccessURL%3Dhttps%253A%252F%252Fwww.herzstiftung.de%252Fdanke&amount=20.00"


# =============================================================================
# 5. Fehlerszenarien — erwartetes Verhalten: Redirect zur DEFAULT_ERROR_URL
# =============================================================================
echo
echo "$DIVIDER"
echo "5a) FEHLER — fehlendes target (→ reason=missing_target)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?token=${TOKEN_DONATION}&amount=10.00"

echo
echo "$DIVIDER"
echo "5b) FEHLER — ungültiges target (→ reason=invalid_target)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=INVALID&token=${TOKEN_DONATION}&amount=10.00"

echo
echo "$DIVIDER"
echo "5c) FEHLER — fehlender token (→ reason=missing_token)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&amount=10.00"

echo
echo "$DIVIDER"
echo "5d) FEHLER — negativer amount (wird auf 0 gesetzt, kein Redirect-Fehler)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&token=${TOKEN_DONATION}&amount=-5"

echo
echo "$DIVIDER"
echo "5e) FEHLER — nicht-numerischer amount (wird auf 0 gesetzt)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&token=${TOKEN_DONATION}&amount=abc"

echo
echo "$DIVIDER"
echo "5f) FEHLER — ungültiger FRB-Token (→ reason=frb_empty_data o.ä.)"
echo "$DIVIDER"
curl -v -L \
  "${BASE_URL}?target=donation&token=INVALID_TOKEN_XYZ&amount=10.00"


# =============================================================================
# 6. Nur Response-Status ausgeben (kompakter Smoke-Test)
# =============================================================================
echo
echo "$DIVIDER"
echo "6) Smoke-Test — HTTP-Status aller drei Pfade (kein Redirect-Folgen)"
echo "$DIVIDER"
for TARGET in donation donation_dshf member; do
  case "$TARGET" in
    donation|donation_dshf) TOKEN="$TOKEN_DONATION" ;;
    member)                 TOKEN="$TOKEN_MEMBER"   ;;
  esac
  STATUS=$(curl -s -o /dev/null -w "%{http_code}" \
    "${BASE_URL}?target=${TARGET}&token=${TOKEN}&amount=10.00")
  echo "  target=${TARGET} → HTTP ${STATUS}"
done
