#!/usr/bin/env bash
# import.sh
#
# Lädt eine Export-Datei per HTTP und spielt sie direkt in die Stage-MySQL
# ein. DB-Credentials werden aus /data/app/.env gelesen.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="/data/app/.env"

if [[ ! -r "$ENV_FILE" ]]; then
  echo ".env nicht gefunden: $ENV_FILE" >&2
  exit 1
fi

# -----------------------------------------------------------------------------
# .env zeilenweise einlesen, damit Werte mit Leerzeichen / Sonderzeichen
# (z.B. "Deutsche Herzstiftung e.V." oder Passwörter mit ] : %) sauber
# übernommen werden.
# -----------------------------------------------------------------------------
while IFS= read -r line || [[ -n "$line" ]]; do
  [[ -z "${line// }" ]] && continue
  [[ "$line" =~ ^[[:space:]]*# ]] && continue
  [[ "$line" =~ ^[[:space:]]*([A-Za-z_][A-Za-z0-9_]*)[[:space:]]*=(.*)$ ]] || continue

  key="${BASH_REMATCH[1]}"
  value="${BASH_REMATCH[2]}"
  value="${value%$'\r'}"
  value="${value%"${value##*[![:space:]]}"}"
  if [[ "$value" =~ ^\"(.*)\"$ ]] || [[ "$value" =~ ^\'(.*)\'$ ]]; then
    value="${BASH_REMATCH[1]}"
  fi
  export "$key=$value"
done < "$ENV_FILE"

# -----------------------------------------------------------------------------
# URL & DB-Parameter
# -----------------------------------------------------------------------------
URL="https://adapter.herzstiftung.de/d0b0c860973f13aff945aa2b4bfbc80cf2f33ca2efe3212729e046424d843e71/mailer_export.txt"

if [[ -z "$URL" ]]; then
  echo "Keine URL angegeben." >&2
  exit 1
fi

# Stage-Verbindung; fällt zurück auf Live, falls _STAGE nicht gesetzt ist.
DB_HOST="${DB_HOST_STAGE:-${DB_HOST:-127.0.0.1}}"
DB_PORT="${DB_PORT_STAGE:-${DB_PORT:-3306}}"
DB_NAME="${DB_DATABASE_STAGE:-${DB_DATABASE:-}}"
DB_USER="${DB_USERNAME_STAGE:-${DB_USERNAME:-}}"
DB_PASS="${DB_PASSWORD_STAGE:-${DB_PASSWORD:-}}"

if [[ -z "$DB_NAME" || -z "$DB_USER" ]]; then
  echo "DB_DATABASE_STAGE / DB_USERNAME_STAGE fehlen in der .env" >&2
  exit 1
fi

echo "Lade:  $URL"
echo "Ziel:  ${DB_USER}@${DB_HOST}:${DB_PORT}/${DB_NAME}"
echo

# -----------------------------------------------------------------------------
# Import: Passwort via MYSQL_PWD (nicht in `ps` sichtbar, robust gegen
# Sonderzeichen wie ] : %).
# -----------------------------------------------------------------------------
export MYSQL_PWD="$DB_PASS"

curl -fsSL "$URL" \
  | mysql --host="$DB_HOST" \
          --port="$DB_PORT" \
          --user="$DB_USER" \
          --default-character-set=utf8mb4 \
          "$DB_NAME"

unset MYSQL_PWD
echo "Fertig."
