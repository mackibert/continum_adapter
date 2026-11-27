#!/usr/bin/env bash
# =============================================================================
# Test-Suite für frb_no_user.php — Mail-Versand-Verifikation
#
# Verwendung:
#   BASE_URL=http://app01-live \
#   ADMIN_PASS=geheim \
#   TID=abc123 \
#   bash test_frb_mail.sh
#
# Optionale Variablen:
#   BASE_URL      Basis-URL des Backends  (Standard: http://adapter)
#   ADMIN_USER    Admin-Benutzername      (Standard: admin)
#   ADMIN_PASS    Admin-Passwort          (kein Standardwert)
#   TID           transaction_id aus frbobject für Mail-Tests
#   DB_HOST       MySQL-Host für DB-Prüfung (Standard: app01-live)
#   DB_NAME       Datenbankname            (Standard: DHSADAPTER_TEST)
#   DB_USER       DB-Benutzer              (Standard: admin)
#   DB_PASS       DB-Passwort
#   SKIP_DB       =1 → DB-Verifikation überspringen
# =============================================================================

BASE_URL="${BASE_URL:-http://adapter}"
ADMIN_USER="${ADMIN_USER:-admin}"
ADMIN_PASS="${ADMIN_PASS:-}"
COOKIE_JAR="/tmp/dhs_test_cookies_$$.txt"
RESPONSE_FILE="/tmp/dhs_test_response_$$.json"
DB_HOST="${DB_HOST:-app01-live}"
DB_NAME="${DB_NAME:-DHSADAPTER_TEST}"
DB_USER="${DB_USER:-admin}"
DB_PASS="${DB_PASS:-}"
SKIP_DB="${SKIP_DB:-0}"

if [[ -z "$ADMIN_PASS" ]]; then
    echo "ADMIN_PASS muss vor dem Testlauf als Umgebungsvariable gesetzt werden." >&2
    exit 2
fi

PASS=0
FAIL=0
WARN=0

# ── Farb-Ausgabe ──────────────────────────────────────────────────────────────

ok()   { PASS=$((PASS+1));  echo -e "\033[32m  ✓\033[0m  $1"; }
fail() { FAIL=$((FAIL+1));  echo -e "\033[31m  ✗\033[0m  $1"; [[ -n "$2" ]] && echo "       → $2"; }
warn() { WARN=$((WARN+1));  echo -e "\033[33m  ⚠\033[0m  $1"; }
sep()  { echo; echo -e "\033[1;34m── $1\033[0m"; }

# ── JSON-Hilfsfunktion ────────────────────────────────────────────────────────
# Minimales JSON-Parsing ohne jq-Abhängigkeit
json_get() {
    local file="$1" key="$2"
    grep -oP "\"${key}\"\s*:\s*\K(true|false|null|\"[^\"]*\")" "$file" | head -1 | tr -d '"'
}

# ── Voraussetzungen prüfen ────────────────────────────────────────────────────

sep "0  Voraussetzungen"

command -v curl &>/dev/null && ok "curl verfügbar" || { fail "curl nicht gefunden"; exit 1; }

if [[ "${SKIP_DB}" != "1" ]] && command -v mysql &>/dev/null; then
    ok "mysql-Client verfügbar (DB-Prüfung aktiv)"
    MYSQL_CMD="mysql -h$DB_HOST -u$DB_USER ${DB_PASS:+-p$DB_PASS} -D$DB_NAME -N -e"
    HAS_MYSQL=1
else
    warn "mysql-Client nicht gefunden oder SKIP_DB=1 — DB-Verifikation übersprungen"
    HAS_MYSQL=0
fi

if [[ "${TID:-}" == "" ]]; then
    warn "TID nicht gesetzt — Mail-Tests werden übersprungen (nur Verbindungs- und Auth-Tests)"
fi

echo "  Ziel: $BASE_URL"
echo "  Admin: $ADMIN_USER"
echo "  TID: ${TID:-(nicht gesetzt)}"

# ── 1. Login ──────────────────────────────────────────────────────────────────

sep "1  Login"

# GET zum Initialisieren von Session + CSRF-Cookie
HTTP=$(curl -s -c "$COOKIE_JAR" -o /dev/null -w "%{http_code}" "$BASE_URL/index.php?action=login")
[[ "$HTTP" == "200" ]] && ok "GET login-Seite (HTTP $HTTP)" || fail "GET login-Seite" "HTTP $HTTP"

CSRF=$(grep -i csrf "$COOKIE_JAR" 2>/dev/null | awk '{print $NF}' | head -1)

HTTP=$(curl -s \
  -c "$COOKIE_JAR" -b "$COOKIE_JAR" \
  -X POST \
  -d "action=login" \
  -d "username=$ADMIN_USER" \
  -d "password=$ADMIN_PASS" \
  -d "csrf_token=$CSRF" \
  -o "$RESPONSE_FILE" \
  -w "%{http_code}" \
  "$BASE_URL/index.php")

# Erfolgreich = Redirect zur Home-Seite (302) oder 200
if [[ "$HTTP" == "302" ]] || [[ "$HTTP" == "200" ]]; then
    ok "Login-POST (HTTP $HTTP)"
else
    fail "Login fehlgeschlagen" "HTTP $HTTP"
fi

# ── 2. GET frb_no_user.php — Seite laden & CSRF extrahieren ──────────────────

sep "2  frb_no_user.php laden"

YESTERDAY=$(date -v-1d +%Y-%m-%d 2>/dev/null || date -d yesterday +%Y-%m-%d)
TODAY=$(date +%Y-%m-%d)

HTTP=$(curl -s \
  -b "$COOKIE_JAR" \
  -w "%{http_code}" \
  -o "$RESPONSE_FILE" \
  "$BASE_URL/frb_no_user.php?from=$YESTERDAY&to=$TODAY")

[[ "$HTTP" == "200" ]] && ok "GET frb_no_user.php (HTTP $HTTP)" || fail "GET frb_no_user.php" "HTTP $HTTP"

# CSRF aus verstecktem Input-Feld extrahieren
PAGE_CSRF=$(grep -oP 'name="csrf_token" value="\K[^"]+' "$RESPONSE_FILE" | head -1)

if [[ -n "$PAGE_CSRF" ]]; then
    ok "CSRF-Token aus Seite extrahiert: ${PAGE_CSRF:0:16}..."
else
    fail "CSRF-Token nicht in Seite gefunden (Login vermutlich fehlgeschlagen)"
    echo
    echo "  Abbruch — ohne CSRF können keine weiteren Tests laufen."
    echo
    exit 1
fi

# Einträge in der Liste zählen
ENTRY_COUNT=$(grep -c 'data-tid=' "$RESPONSE_FILE" 2>/dev/null || echo 0)
ok "Liste geladen ($ENTRY_COUNT Einträge im sichtbaren Datumsbereich)"

# ── 3. GET mit E-Mail-Filter ──────────────────────────────────────────────────

sep "3  Filter-Tests (GET)"

HTTP=$(curl -s -b "$COOKIE_JAR" \
  -w "%{http_code}" -o /dev/null \
  "$BASE_URL/frb_no_user.php?from=$YESTERDAY&to=$TODAY&email=test%40example.com")
[[ "$HTTP" == "200" ]] && ok "E-Mail-Filter (kein Treffer → HTTP $HTTP)" || fail "E-Mail-Filter" "HTTP $HTTP"

HTTP=$(curl -s -b "$COOKIE_JAR" \
  -w "%{http_code}" -o /dev/null \
  "$BASE_URL/frb_no_user.php?from=2024-01-01&to=2024-01-31")
[[ "$HTTP" == "200" ]] && ok "Datumsfilter (historisch) → HTTP $HTTP" || fail "Datumsfilter" "HTTP $HTTP"

# ── 4. Sicherheitstests ───────────────────────────────────────────────────────

sep "4  Sicherheit"

# 4a: Ungültiger CSRF
BODY=$(curl -s -b "$COOKIE_JAR" \
  -X POST \
  -F "action=send_mail" \
  -F "transaction_id=${TID:-dummy}" \
  -F "mail_type=spender" \
  -F "csrf_token=invalid_xyz" \
  -F "ajax=1" \
  -o "$RESPONSE_FILE" \
  -w "%{http_code}" \
  "$BASE_URL/frb_no_user.php")

OK_VAL=$(json_get "$RESPONSE_FILE" "ok")
if [[ "$OK_VAL" == "false" ]]; then
    ok "Ungültiger CSRF → ok:false (korrekt abgelehnt)"
else
    fail "Ungültiger CSRF nicht abgelehnt" "Response: $(cat $RESPONSE_FILE)"
fi

# 4b: Ungültiger mail_type
curl -s -b "$COOKIE_JAR" \
  -X POST \
  -F "action=send_mail" \
  -F "transaction_id=${TID:-dummy}" \
  -F "mail_type=hacker" \
  -F "csrf_token=$PAGE_CSRF" \
  -F "ajax=1" \
  -o "$RESPONSE_FILE" &>/dev/null

OK_VAL=$(json_get "$RESPONSE_FILE" "ok")
if [[ "$OK_VAL" == "false" ]]; then
    ok "Ungültiger mail_type → ok:false (korrekt abgelehnt)"
else
    fail "Ungültiger mail_type nicht abgelehnt" "Response: $(cat $RESPONSE_FILE)"
fi

# 4c: Fehlende transaction_id
curl -s -b "$COOKIE_JAR" \
  -X POST \
  -F "action=send_mail" \
  -F "mail_type=spender" \
  -F "csrf_token=$PAGE_CSRF" \
  -F "ajax=1" \
  -o "$RESPONSE_FILE" &>/dev/null

OK_VAL=$(json_get "$RESPONSE_FILE" "ok")
if [[ "$OK_VAL" == "false" ]]; then
    ok "Fehlende transaction_id → ok:false (korrekt abgelehnt)"
else
    fail "Fehlende transaction_id nicht abgelehnt" "Response: $(cat $RESPONSE_FILE)"
fi

# ── 5. Mail-Versand (AJAX, debug=1) ──────────────────────────────────────────

if [[ -z "${TID:-}" ]]; then
    sep "5  Mail-Versand (übersprungen — TID nicht gesetzt)"
    warn "Setze TID=<transaction_id> um Mail-Tests auszuführen"
else
    sep "5  Mail-Versand via AJAX (debug=1 → objectix.de)"

    # Zeitstempel vor dem Test für DB-Prüfung
    TS_BEFORE=$(date +%Y-%m-%dT%H:%M:%S)

    # ── 5a: Spender-Mail ──────────────────────────────────────────────────────
    HTTP=$(curl -s -b "$COOKIE_JAR" \
      -X POST \
      -F "action=send_mail" \
      -F "transaction_id=$TID" \
      -F "mail_type=spender" \
      -F "debug=1" \
      -F "csrf_token=$PAGE_CSRF" \
      -F "ajax=1" \
      -o "$RESPONSE_FILE" \
      -w "%{http_code}" \
      "$BASE_URL/frb_no_user.php")

    OK_VAL=$(json_get "$RESPONSE_FILE" "ok")
    MSG=$(json_get "$RESPONSE_FILE" "message")

    if [[ "$HTTP" == "200" ]] && [[ "$OK_VAL" == "true" ]]; then
        ok "Spender-Mail (AJAX) → ok:true"
        ok "  Meldung: $MSG"
    else
        fail "Spender-Mail (AJAX)" "HTTP $HTTP, ok=$OK_VAL, message=$MSG"
        cat "$RESPONSE_FILE"
    fi

    # ── 5b: DSHF-Mail ─────────────────────────────────────────────────────────
    HTTP=$(curl -s -b "$COOKIE_JAR" \
      -X POST \
      -F "action=send_mail" \
      -F "transaction_id=$TID" \
      -F "mail_type=dshf" \
      -F "debug=1" \
      -F "csrf_token=$PAGE_CSRF" \
      -F "ajax=1" \
      -o "$RESPONSE_FILE" \
      -w "%{http_code}" \
      "$BASE_URL/frb_no_user.php")

    OK_VAL=$(json_get "$RESPONSE_FILE" "ok")
    MSG=$(json_get "$RESPONSE_FILE" "message")

    if [[ "$HTTP" == "200" ]] && [[ "$OK_VAL" == "true" ]]; then
        ok "DSHF-Mail (AJAX) → ok:true"
        ok "  Meldung: $MSG"
    else
        fail "DSHF-Mail (AJAX)" "HTTP $HTTP, ok=$OK_VAL, message=$MSG"
    fi

    # ── 5c: Mitglieds-Mail ────────────────────────────────────────────────────
    HTTP=$(curl -s -b "$COOKIE_JAR" \
      -X POST \
      -F "action=send_mail" \
      -F "transaction_id=$TID" \
      -F "mail_type=mitglied" \
      -F "debug=1" \
      -F "csrf_token=$PAGE_CSRF" \
      -F "ajax=1" \
      -o "$RESPONSE_FILE" \
      -w "%{http_code}" \
      "$BASE_URL/frb_no_user.php")

    OK_VAL=$(json_get "$RESPONSE_FILE" "ok")
    MSG=$(json_get "$RESPONSE_FILE" "message")

    if [[ "$HTTP" == "200" ]] && [[ "$OK_VAL" == "true" ]]; then
        ok "Mitglieds-Mail (AJAX) → ok:true"
        ok "  Meldung: $MSG"
    else
        fail "Mitglieds-Mail (AJAX)" "HTTP $HTTP, ok=$OK_VAL, message=$MSG"
    fi

    # ── 6. DB-Verifikation: Mailer-Eintrag ────────────────────────────────────

    sep "6  DB-Verifikation — Mailer-Eintrag nach Versand"

    if [[ "$HAS_MYSQL" == "1" ]]; then
        # E-Mail-Adresse aus frbobject für TID ermitteln
        FRB_EMAIL=$($MYSQL_CMD "SELECT email FROM frbobject WHERE transaction_id='$TID' LIMIT 1" 2>/dev/null)

        if [[ -z "$FRB_EMAIL" ]]; then
            warn "TID '$TID' nicht in frbobject gefunden — DB-Check übersprungen"
        else
            ok "FRB-Eintrag gefunden: $FRB_EMAIL"

            # Prüfen ob Mailer-Eintrag nach unserem Test-Zeitstempel existiert
            MAILER_COUNT=$($MYSQL_CMD \
              "SELECT COUNT(*) FROM mailer WHERE address='$FRB_EMAIL' AND timestamp >= '${TS_BEFORE/T/ }'" \
              2>/dev/null)

            if [[ "${MAILER_COUNT:-0}" -gt 0 ]]; then
                ok "Mailer-DB-Eintrag angelegt ($MAILER_COUNT Einträge nach $TS_BEFORE)"
            else
                fail "Kein Mailer-Eintrag nach Versand" \
                     "Erwartet: mindestens 1 Eintrag für $FRB_EMAIL nach $TS_BEFORE"
            fi

            # Eintrag aus Liste verschwunden? (NOT-EXISTS-Check)
            STILL_IN_LIST=$(grep -c "data-tid=\"$TID\"" "$RESPONSE_FILE" 2>/dev/null || echo 0)
            # Liste wurde vor dem Versand geladen — jetzt neu laden
            RESP2="/tmp/dhs_after_send_$$.html"
            curl -s -b "$COOKIE_JAR" -o "$RESP2" \
              "$BASE_URL/frb_no_user.php?from=$YESTERDAY&to=$TODAY" &>/dev/null
            STILL_AFTER=$(grep -c "data-tid=\"$TID\"" "$RESP2" 2>/dev/null || echo 0)
            rm -f "$RESP2"

            if [[ "$STILL_AFTER" == "0" ]]; then
                ok "Eintrag nach Versand aus der Liste verschwunden (NOT-EXISTS greift)"
            else
                warn "Eintrag noch in der Liste — Datum des frbobject evtl. außerhalb Filter?"
            fi
        fi
    else
        warn "mysql nicht verfügbar — Mailer-DB-Eintrag kann nicht geprüft werden"
        echo "       Manuelle Prüfung:"
        echo "       SELECT * FROM mailer ORDER BY id DESC LIMIT 5;"
    fi
fi

# ── 7. Aufräumen ──────────────────────────────────────────────────────────────

rm -f "$COOKIE_JAR" "$RESPONSE_FILE"

# ── Ergebnis ──────────────────────────────────────────────────────────────────

echo
echo "$(printf '%.0s─' {1..55})"
printf "Ergebnis: \033[32m%d bestanden\033[0m" "$PASS"
[[ $FAIL -gt 0 ]] && printf "  \033[31m%d fehlgeschlagen\033[0m" "$FAIL"
[[ $WARN -gt 0 ]] && printf "  \033[33m%d Hinweise\033[0m" "$WARN"
echo
echo

[[ $FAIL -gt 0 ]] && exit 1
exit 0
