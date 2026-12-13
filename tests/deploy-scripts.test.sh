#!/usr/bin/env bash
# The deploy scripts upload into a server folder that other projects share. They must never delete there,
# and must leave the server-managed .htaccess files in api/v1 alone. Uses a fake lftp: nothing is contacted.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
mkdir -p "$work/repo/scripts" "$work/repo/api/v1/routes"; cp scripts/deploy-api.sh scripts/deploy-api-routes.sh "$work/repo/scripts/"
# The scripts put /usr/bin first in PATH, so the fake replaces the command as a function.
lftp() { cat > "$LFTP_LOG"; }
export -f lftp; export LFTP_LOG="$work/sent" FTP_HOST=test.invalid FTP_USER=test FTP_PASS=test FTP_PORT=21
failed=0
check() { if eval "$2"; then echo "ok    $1"; else echo "FAIL  $1"; failed=1; fi; }
for s in deploy-api deploy-api-routes; do
  rm -f "$work/sent"; bash "$work/repo/scripts/$s.sh" --delete >/dev/null 2>&1; code=$?
  check "$s.sh refuses --delete and sends nothing" '[ $code -eq 2 ] && [ ! -e "$work/sent" ]'
  bash "$work/repo/scripts/$s.sh" >/dev/null 2>&1; code=$?
  check "$s.sh uploads without it" '[ $code -eq 0 ] && grep -q "^mirror -R" "$work/sent"'
  check "$s.sh sends no delete command" '! grep -qiE -- "--delete|--remove|(^|[ ;])(mrm|rm|rmdir)( |$)" "$work/sent"'
  check "$s.sh skips the server-managed .htaccess" 'grep -qF "[.]htaccess$" "$work/sent"'
done
exit $failed
