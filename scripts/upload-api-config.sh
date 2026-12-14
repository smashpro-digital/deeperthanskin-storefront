#!/usr/bin/env bash
set -euo pipefail

source "$(dirname "${BASH_SOURCE[0]}")/api-transfer.sh"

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

api_transfer <<LFTP
put "$SRC" -o "$FTP_REMOTE_ROOT/api/bootstrap/config.php"
bye
LFTP
echo "Uploaded config.php to $FTP_REMOTE_ROOT/api/bootstrap/config.php"
