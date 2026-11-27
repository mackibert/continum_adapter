#!/usr/bin/env bash
set -euo pipefail

# Usage:
# cronwrap.sh "<jobname>" <command...>

JOB="${1:-}"
shift || true
if [[ -z "${JOB}" || $# -lt 1 ]]; then
  echo "Usage: cronwrap.sh <jobname> <command...>" >&2
  exit 2
fi

API_URL="https://adapter-neu.herzstiftung.de/wiki/api/monitor/ingest.php"
API_KEY="CHANGE_ME_LONG_RANDOM"
MACHINE="$(hostname -s)"

post() {
  local status="$1"
  local duration_ms="${2:-null}"
  local exit_code="${3:-null}"
  local message="${4:-}"

  # simple JSON escape for message
  message="${message//\\/\\\\}"
  message="${message//\"/\\\"}"
  message="${message//$'\n'/ }"
  message="${message:0:900}"

  /usr/bin/curl -sS -m 5 \
    -H "Content-Type: application/json" \
    -H "X-API-Key: ${API_KEY}" \
    -d "{\"machine\":\"${MACHINE}\",\"job\":\"${JOB}\",\"status\":\"${status}\",\"duration_ms\":${duration_ms},\"exit_code\":${exit_code},\"message\":\"${message}\"}" \
    "${API_URL}" >/dev/null || true
}

START_MS=$(date +%s%3N 2>/dev/null || echo $(( $(date +%s) * 1000 )))

post "started" "null" "null" "started"

TMP_ERR="$(mktemp)"
EXIT_CODE=0

# run command, capture stderr for last line
# stdout/stderr handling bleibt bei dir wie bisher (>> logfile 2>&1),
# hier sammeln wir nur zusätzlich stderr in TMP_ERR, soweit möglich.
{
  "$@" 2> >(tee -a "${TMP_ERR}" >&2)
} || EXIT_CODE=$?

END_MS=$(date +%s%3N 2>/dev/null || echo $(( $(date +%s) * 1000 )))
DUR_MS=$((END_MS - START_MS))

LAST_ERR_LINE=""
if [[ -s "${TMP_ERR}" ]]; then
  LAST_ERR_LINE="$(tail -n 1 "${TMP_ERR}" 2>/dev/null || true)"
fi
rm -f "${TMP_ERR}" || true

if [[ "${EXIT_CODE}" -eq 0 ]]; then
  post "success" "${DUR_MS}" "0" "ok"
  exit 0
else
  post "failed" "${DUR_MS}" "${EXIT_CODE}" "${LAST_ERR_LINE:-failed}"
  exit "${EXIT_CODE}"
fi
