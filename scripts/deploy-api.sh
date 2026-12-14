#!/usr/bin/env bash
set -euo pipefail

source "$(dirname "${BASH_SOURCE[0]}")/api-transfer.sh"

if [ "${1:-}" = "--delete" ]; then
  echo "--delete is not available: other projects keep files in the same server folder." >&2
  exit 2
elif [ "${1:-}" != "" ]; then
  echo "Unknown option: $1" >&2
  echo "Usage: $0" >&2
  exit 2
fi

LOCAL_DIR="$ROOT_DIR/api"
REMOTE_DIR="$FTP_REMOTE_ROOT/api"

api_transfer <<EOF
mirror -R -v \
  --exclude-glob .git* \
  --exclude "^v1/(routes/)?[.]htaccess$" \
  --exclude-glob ".github*" \
  --exclude-glob "node_modules*" \
  --exclude-glob ".env*" \
  --exclude-glob "*.log" \
  --exclude-glob "*debug*.log" \
  --exclude-glob "tests*" \
  --exclude-glob "sql*" \
  --exclude-glob "README*" \
  --exclude-glob "*scratch*" \
  --exclude config.php \
  --exclude config.local.php \
  --exclude square.config.php \
  --exclude "_square.config.php" \
  "$LOCAL_DIR" "$REMOTE_DIR"
bye
EOF
