#!/usr/bin/env bash
set -euo pipefail

# Idempotent Maintenance Mode 503 toggle for ACTS Colleges PHP portals (SCRUM-517).
# Usage: maintenance_toggle.sh <on|off|status> <deploy_path> [retry_after_seconds]

if [ "$#" -lt 2 ] || [ "$#" -gt 3 ]; then
  echo "Usage: $0 <on|off|status> <deploy_path> [retry_after_seconds]" >&2
  exit 1
fi

ACTION="$1"
DEPLOY_PATH="$2"
RETRY_AFTER="${3:-300}"

case "$ACTION" in
  on|off|status) ;;
  *)
    echo "ERROR: Invalid action '$ACTION' (expected on, off, or status)." >&2
    exit 1
    ;;
esac

if [ -z "$DEPLOY_PATH" ] || [ "$DEPLOY_PATH" = "/" ] || [ "${DEPLOY_PATH#/}" = "$DEPLOY_PATH" ]; then
  echo "ERROR: Invalid deploy_path '$DEPLOY_PATH'. Must be a non-root absolute path." >&2
  exit 1
fi

if ! printf '%s' "$RETRY_AFTER" | grep -Eq '^[0-9]+$' || [ "$RETRY_AFTER" -lt 30 ] || [ "$RETRY_AFTER" -gt 86400 ]; then
  echo "ERROR: retry_after_seconds must be an integer between 30 and 86400." >&2
  exit 1
fi

FLAG_FILE="${DEPLOY_PATH%/}/.maintenance"
NOW_PH="$(TZ=Asia/Manila date '+%Y-%m-%dT%H:%M:%S+08:00')"

case "$ACTION" in
  on)
    if [ ! -d "$DEPLOY_PATH" ]; then
      echo "ERROR: deploy_path does not exist: $DEPLOY_PATH" >&2
      exit 1
    fi
    TMP_FILE="$(mktemp "${DEPLOY_PATH%/}/.maintenance.XXXXXX")"
    trap 'rm -f "$TMP_FILE"' EXIT
    {
      printf 'MAINTENANCE=1\n'
      printf 'RETRY_AFTER=%s\n' "$RETRY_AFTER"
      printf 'ENABLED_AT=%s\n' "$NOW_PH"
    } > "$TMP_FILE"
    chmod 644 "$TMP_FILE"
    mv -f "$TMP_FILE" "$FLAG_FILE"
    trap - EXIT
    echo "PASS: Maintenance 503 enabled at $FLAG_FILE (Retry-After=${RETRY_AFTER}s, $NOW_PH)."
    ;;
  off)
    rm -f "$FLAG_FILE"
    echo "PASS: Maintenance 503 disabled at $FLAG_FILE ($NOW_PH)."
    ;;
  status)
    if [ -f "$FLAG_FILE" ]; then
      echo "STATUS: ON ($FLAG_FILE)"
      cat "$FLAG_FILE"
    else
      echo "STATUS: OFF ($FLAG_FILE)"
    fi
    ;;
esac
