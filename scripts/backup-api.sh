#!/usr/bin/env bash
set -euo pipefail

source "$(dirname "${BASH_SOURCE[0]}")/api-transfer.sh"

# Download-only backup of the live API (including the server-only
# config.php), saved OUTSIDE the repository. Nothing on the server changes.
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_DIR="$(cd "$ROOT_DIR/.." && pwd)/dts-api-backup-$STAMP"
mkdir -p "$BACKUP_DIR"

api_transfer <<LFTP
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
