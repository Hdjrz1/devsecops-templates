#!/usr/bin/env bash
set -euo pipefail

# Hostinger KVM 8 code + optional DB rollback script (SCRUM-667 / SCRUM-517).
# Usage: rollback.sh [--dry-run] <app_name> <short_env> <deploy_path> <code_backup.tar.gz> [db_backup.sql.gz]

DRY_RUN=0
if [ "${1:-}" = "--dry-run" ]; then
  DRY_RUN=1
  shift
fi

if [ "$#" -lt 4 ] || [ "$#" -gt 5 ]; then
  echo "Usage: $0 [--dry-run] <app_name> <short_env> <deploy_path> <code_backup.tar.gz> [db_backup.sql.gz]" >&2
  exit 1
fi

APP_NAME="$1"
SHORT_ENV="$2"
DEPLOY_PATH="$3"
CODE_ARCHIVE="$4"
DB_ARCHIVE="${5:-}"

if ! printf '%s' "$APP_NAME" | grep -Eq '^[a-z0-9_-]+$'; then
  echo "ERROR: Invalid app_name '$APP_NAME'." >&2
  exit 1
fi

case "$SHORT_ENV" in
  dev|tst|prod) ;;
  *)
    echo "ERROR: Invalid short_env '$SHORT_ENV' (expected dev, tst, or prod)." >&2
    exit 1
    ;;
esac

if [ -z "$DEPLOY_PATH" ] || [ "$DEPLOY_PATH" = "/" ] || [ "${DEPLOY_PATH#/}" = "$DEPLOY_PATH" ]; then
  echo "ERROR: Invalid deploy_path '$DEPLOY_PATH'." >&2
  exit 1
fi

ENV_FILE="$HOME/secrets/${APP_NAME}/.env.${SHORT_ENV}"
if [ ! -f "$ENV_FILE" ]; then
  echo "ERROR: Missing external secret file: $ENV_FILE" >&2
  exit 1
fi
ENV_MODE="$(stat -c '%a' "$ENV_FILE" 2>/dev/null || stat -f '%Lp' "$ENV_FILE")"
if [ "$ENV_MODE" != "600" ]; then
  echo "ERROR: Insecure permissions on $ENV_FILE (found $ENV_MODE, required 600)." >&2
  exit 1
fi

if [ ! -f "$CODE_ARCHIVE" ]; then
  echo "ERROR: Code backup archive not found: $CODE_ARCHIVE" >&2
  exit 1
fi

# Verify archive integrity before mutating live deploy path or database
tar -tzf "$CODE_ARCHIVE" >/dev/null
if [ -n "$DB_ARCHIVE" ]; then
  if [ ! -f "$DB_ARCHIVE" ]; then
    echo "ERROR: DB backup archive not found: $DB_ARCHIVE" >&2
    exit 1
  fi
  gzip -t "$DB_ARCHIVE"
fi

if [ "$DRY_RUN" -eq 1 ]; then
  echo "[$(TZ=Asia/Manila date '+%Y-%m-%d %H:%M:%S +08:00')] DRY-RUN PASS: Verified $ENV_FILE (600), code archive, and optional DB archive."
  exit 0
fi

echo "[$(TZ=Asia/Manila date '+%Y-%m-%d %H:%M:%S +08:00')] Restoring code to $DEPLOY_PATH from $CODE_ARCHIVE..."
mkdir -p "$DEPLOY_PATH"
tar -xzf "$CODE_ARCHIVE" -C "$DEPLOY_PATH"
echo "PASS: Code restored."

if [ -n "$DB_ARCHIVE" ]; then
  read_env() {
    local key="$1"
    local val
    val="$(grep -E "^${key}=" "$ENV_FILE" | tail -n 1 | cut -d'=' -f2- | tr -d '\r' || true)"
    val="${val#\"}"
    val="${val%\"}"
    val="${val#\'}"
    val="${val%\'}"
    printf '%s' "$val"
  }

  DB_HOST="$(read_env DB_HOST)"
  DB_PORT="$(read_env DB_PORT)"
  DB_NAME="$(read_env DB_NAME)"
  [ -z "$DB_NAME" ] && DB_NAME="$(read_env DB_DATABASE)"
  DB_USER="$(read_env DB_USER)"
  [ -z "$DB_USER" ] && DB_USER="$(read_env DB_USERNAME)"
  DB_PASS="$(read_env DB_PASS)"
  [ -z "$DB_PASS" ] && DB_PASS="$(read_env DB_PASSWORD)"
  [ -z "$DB_HOST" ] && DB_HOST="127.0.0.1"
  [ -z "$DB_PORT" ] && DB_PORT="3306"

  if [ -z "$DB_NAME" ] || [ -z "$DB_USER" ]; then
    echo "ERROR: DB_NAME/DB_USER missing in $ENV_FILE." >&2
    exit 1
  fi

  MYCNF="$(mktemp)"
  trap 'rm -f "$MYCNF"' EXIT
  chmod 600 "$MYCNF"
  DB_PASS_ESC="${DB_PASS//\\/\\\\}"
  DB_PASS_ESC="${DB_PASS_ESC//\"/\\\"}"
  {
    printf '[client]\n'
    printf 'host="%s"\n' "$DB_HOST"
    printf 'port=%s\n' "$DB_PORT"
    printf 'user="%s"\n' "$DB_USER"
    printf 'password="%s"\n' "$DB_PASS_ESC"
  } > "$MYCNF"

  echo "[$(TZ=Asia/Manila date '+%Y-%m-%d %H:%M:%S +08:00')] Restoring database '$DB_NAME' from $DB_ARCHIVE..."
  gzip -dc "$DB_ARCHIVE" | mysql --defaults-extra-file="$MYCNF" "$DB_NAME"
  echo "PASS: Database restored."
fi

if command -v php >/dev/null 2>&1; then
  php -r 'if (function_exists("opcache_reset")) { @opcache_reset(); }' >/dev/null 2>&1 || true
fi

echo "Rollback complete. Verify the portal health URL now."
