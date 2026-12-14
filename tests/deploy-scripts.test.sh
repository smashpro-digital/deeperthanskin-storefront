#!/usr/bin/env bash
# The API scripts use a server folder that other projects share. They must never delete there, must leave
# the server-managed .htaccess files in api/v1 alone, and must send the password only over SFTP to a server
# that shows the key in scripts/api-host-key. Uses a fake lftp: nothing is contacted.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
mkdir -p "$work/repo/api/v1/routes"; cp -r scripts "$work/repo/scripts"; echo '<?php return [];' > "$work/config.php"
# An older settings file: its FTP port must not be used.
printf 'FTP_HOST=test.invalid\r\nFTP_USER=test\r\nFTP_PASS="secret-value"\r\nFTP_PORT=21\r\n' > "$work/repo/.env.ftp"
# The scripts put /usr/bin first in PATH, so the fakes replace the commands as functions.
lftp() { echo "$*" > "$LFTP_ARGS"; cat > "$LFTP_LOG"; return "${LFTP_CODE:-0}"; }
ssh() { :; }
export -f lftp ssh; export LFTP_LOG="$work/sent" LFTP_ARGS="$work/args"
failed=0
check() { if eval "$2"; then echo "ok    $1"; else echo "FAIL  $1"; failed=1; fi; }
run() { rm -f "$work/sent" "$work/args"; local s=$1; shift; out="$(bash "$work/repo/scripts/$s.sh" "$@" 2>&1)"; code=$?; }

for s in deploy-api deploy-api-routes; do
  run $s --delete
  check "$s.sh refuses --delete and sends nothing" '[ $code -eq 2 ] && [ ! -e "$work/sent" ]'
  run $s
  check "$s.sh uploads without it" '[ $code -eq 0 ] && grep -q "^mirror -R" "$work/sent"'
  check "$s.sh skips the server-managed .htaccess" 'grep -qF "[.]htaccess$" "$work/sent"'
done
for s in deploy-api deploy-api-routes backup-api "upload-api-config $work/config.php"; do
  run $s; n=${s%% *}
  check "$n.sh uses SFTP on port 2222" '[ $code -eq 0 ] && grep -qF -- "-p \"2222\" \"sftp://test.invalid\"" "$work/sent"'
  check "$n.sh accepts only the saved server key" 'grep -q "StrictHostKeyChecking=yes.*UserKnownHostsFile=.*api-host-key" "$work/sent" && grep -qx "set sftp:auto-confirm no" "$work/sent"'
  check "$n.sh has no FTP or unchecked connection" '! grep -qiE "ftp:ssl|verify-certificate|(^|[^s])ftp://" "$work/sent"'
  check "$n.sh sends no delete command" '! grep -qiE -- "--delete|--remove|(^|[ ;])(mrm|rm|rmdir)( |$)" "$work/sent"'
  check "$n.sh keeps the password off the command line" '! grep -q "secret-value" "$work/args" "$work/sent" && [[ "$out" != *secret-value* ]]'
  LFTP_CODE=1 run $s
  check "$n.sh reports a failed transfer" '[ $code -ne 0 ] && [[ "$out" != *Uploaded* && "$out" != *"Backup saved"* ]]'
done
rm "$work/repo/scripts/api-host-key"; run deploy-api
check "nothing is sent without a saved server key" '[ $code -ne 0 ] && [ ! -e "$work/sent" ]'
check "no script calls lftp on its own" '! grep -lE "^[^#]*\blftp -" scripts/*.sh | grep -v api-transfer.sh'
exit $failed
