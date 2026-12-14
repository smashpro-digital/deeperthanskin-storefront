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

LOCAL_DIR="$ROOT_DIR/api/v1/routes"
REMOTE_DIR="$FTP_REMOTE_ROOT/api/v1/routes"

api_transfer <<EOF
mirror -R -v \
  --exclude-glob .git* \
  --exclude "^[.]htaccess$" \
  --exclude-glob "*.log" \
  --exclude-glob ".env*" \
  --exclude-glob "*debug*.log" \
  --exclude config.php \
  --exclude square.config.php \
  "$LOCAL_DIR" "$REMOTE_DIR"
bye
EOF
