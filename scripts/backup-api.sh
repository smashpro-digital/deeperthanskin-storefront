#!/usr/bin/env bash
set -euo pipefail

export PATH="/usr/bin:/bin:$PATH"

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [ -f "$ROOT_DIR/.env.ftp" ]; then
  while IFS='=' read -r key value || [ -n "$key" ]; do
    key="${key//$'\r'/}"
    value="${value//$'\r'/}"
    key="${key#"${key%%[![:space:]]*}"}"
    key="${key%"${key##*[![:space:]]}"}"
    value="${value#"${value%%[![:space:]]*}"}"
    value="${value%"${value##*[![:space:]]}"}"
    case "$key" in
      ""|\#*) continue ;;
    esac
    case "$key" in
      FTP_HOST|FTP_USER|FTP_PASS|FTP_PORT|FTP_REMOTE_ROOT)
        if [[ "$value" == \"*\" && "$value" == *\" ]]; then
          value="${value:1:${#value}-2}"
        elif [[ "$value" == \'*\' && "$value" == *\' ]]; then
          value="${value:1:${#value}-2}"
        fi
        export "$key=$value"
        ;;
    esac
  done < "$ROOT_DIR/.env.ftp"
fi

: "${FTP_HOST:?FTP_HOST is required}"
: "${FTP_USER:?FTP_USER is required}"
: "${FTP_PASS:?FTP_PASS is required}"
: "${FTP_REMOTE_ROOT:=/public_html/smashpro.app}"
: "${FTP_PORT:=21}"

if ! command -v lftp >/dev/null 2>&1; then
  echo "lftp is required (same as scripts/deploy-api.sh)." >&2
  exit 127
fi

# Download-only backup of the live API (including the server-only
# config.php), saved OUTSIDE the repository. Nothing on the server changes.
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_DIR="$(cd "$ROOT_DIR/.." && pwd)/dts-api-backup-$STAMP"
mkdir -p "$BACKUP_DIR"

lftp -u "$FTP_USER","$FTP_PASS" -p "$FTP_PORT" "$FTP_HOST" <<LFTP
set ftp:ssl-allow true
set ssl:verify-certificate no
mirror -v "$FTP_REMOTE_ROOT/api" "$BACKUP_DIR"
bye
LFTP

echo
echo "Backup saved to: $BACKUP_DIR"
if [ -f "$BACKUP_DIR/bootstrap/config.php" ]; then
  echo "Server config:   $BACKUP_DIR/bootstrap/config.php  (contains secrets: keep private, never commit)"
else
  echo "WARNING: bootstrap/config.php was not found in the backup." >&2
fi
