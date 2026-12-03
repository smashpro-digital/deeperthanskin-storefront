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

# Uploads ONE file: the server-only api/bootstrap/config.php.
# Usage: npm run upload:api-config -- "/path/to/edited/config.php"
SRC="${1:-}"
if [ -z "$SRC" ] || [ ! -f "$SRC" ]; then
  echo "Usage: $0 /path/to/config.php" >&2
  exit 2
fi
if ! php -l "$SRC" >/dev/null 2>&1 && command -v php >/dev/null 2>&1; then
  echo "Refusing to upload: $SRC has a PHP syntax error." >&2
  php -l "$SRC" >&2
  exit 1
fi

lftp -u "$FTP_USER","$FTP_PASS" -p "$FTP_PORT" "$FTP_HOST" <<LFTP
set ftp:ssl-allow true
set ssl:verify-certificate no
put "$SRC" -o "$FTP_REMOTE_ROOT/api/bootstrap/config.php"
bye
LFTP
echo "Uploaded config.php to $FTP_REMOTE_ROOT/api/bootstrap/config.php"
