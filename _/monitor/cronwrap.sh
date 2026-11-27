#!/usr/bin/env bash
set -euo pipefail

# Usage:
#   cronwrap.sh "<jobname>" <command...>
#
# Example:
#   cronwrap.sh "mailer_sync" /usr/bin/php /path/mailer_sync.php >> /path/log.log 2>&1

JOB="${1:-}"
shift || true

if [[ -z "${JOB}" || $# -lt 1 ]]; then
  echo "Usage: cronwrap.sh <jobname> <command...>" >&2
  exit 2
fi

PHP="/usr/bin/php"
HB="/data/app/vhosts/adapter/_/monitor/heartbeat.php"
MACHINE="$(hostname -s)"

post() {
  local status="$1"
  local duration_ms="${2:-null}"
  local exit_code="${3:-null}"
  local message="${4:-}"

  # Message kurz halten (Heartbeat.php kürzt auch, aber wir sparen Kommandozeilenstress)
  message="${message//$'\n'/ }"
  message="${message:0:900}"

  "$PHP" "$HB" "$MACHINE" "$JOB" "$status" "$duration_ms" "$exit_code" "$message" >/dev/null 2>&1 || true
}

# ms timestamp (falls %3N nicht geht: fallback sec*1000)
now_ms() {
  date +%s%3N 2>/dev/null || echo $(( $(date +%s) * 1000 ))
}

START_MS="$(now_ms)"
post "started" "null" "null" "started"

TMP_ERR="$(mktemp)"
EXIT_CODE=0

# Command ausführen; stderr zusätzlich in TMP_ERR mitschneiden (stdout/stderr-redirects deines Commands bleiben wirksam)
# Achtung: Wenn du im Cron bereits ">> logfile 2>&1" hast, landet stderr im logfile UND hier.
{
  "$@" 2> >(tee -a "${TMP_ERR}" >&2)
} || EXIT_CODE=$?

END_MS="$(now_ms)"
DUR_MS=$((END_MS - START_MS))

LAST_ERR_LINE=""
if [[ -s "${TMP_ERR}" ]]; then
  LAST_ERR_LINE="$(tail -n 1 "${TMP_ERR}" 2>/dev/null || true)"
fi
rm -f "${TMP_ERR}" || true

if [[ "$EXIT_CODE" -eq 0 ]]; then
  post "success" "$DUR_MS" "0" "ok"
  exit 0
else
  post "failed" "$DUR_MS" "$EXIT_CODE" "${LAST_ERR_LINE:-failed}"
  exit "$EXIT_CODE"
fi
