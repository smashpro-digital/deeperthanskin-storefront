#!/usr/bin/env bash
# Shared by the API scripts in this folder; do not run it directly.
# Transfers use SFTP only. The server must show the key in api-host-key, otherwise ssh stops before the
# password is sent. There is no FTP fallback. Change api-host-key only after confirming the new key with
# the hosting company.

export PATH="/usr/bin:/bin:$PATH"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

if [ -f "$ROOT_DIR/.env.ftp" ]; then
  while IFS='=' read -r key value || [ -n "$key" ]; do
    key="${key//$'\r'/}"
    value="${value//$'\r'/}"
    key="${key#"${key%%[![:space:]]*}"}"
    key="${key%"${key##*[![:space:]]}"}"
    value="${value#"${value%%[![:space:]]*}"}"
    value="${value%"${value##*[![:space:]]}"}"
    case "$key" in
      FTP_HOST|FTP_USER|FTP_PASS|FTP_REMOTE_ROOT|SFTP_PORT)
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
: "${SFTP_PORT:=2222}" # FTP_PORT in an older .env.ftp is the FTP port and is ignored

FTP_HOST="${FTP_HOST#*://}"; FTP_HOST="${FTP_HOST%/}"
HOST_KEY_FILE="$SCRIPT_DIR/api-host-key"

if ! command -v lftp >/dev/null 2>&1 || ! command -v ssh >/dev/null 2>&1; then
  echo "lftp and ssh are required. Install them with MSYS2, WSL, or your package manager." >&2
  exit 127
fi
if [ ! -s "$HOST_KEY_FILE" ]; then
  echo "scripts/api-host-key is missing, so the server cannot be checked. Nothing was sent." >&2
  exit 1
fi

# Runs the lftp commands given on stdin. Any failure ends with a non-zero exit code.
api_transfer() {
  local ssh_command="ssh -a -x -F /dev/null -o HostKeyAlias=smashpro-api -o StrictHostKeyChecking=yes"
  # ssh splits this setting at spaces, so the path needs quotes that reach ssh itself.
  ssh_command+=" -o 'UserKnownHostsFile=\\\"$HOST_KEY_FILE\\\"' -o GlobalKnownHostsFile=/dev/null -o HostKeyAlgorithms=rsa-sha2-512,rsa-sha2-256"
  {
    cat <<LFTP
set cmd:fail-exit yes
set sftp:auto-confirm no
set sftp:connect-program "$ssh_command"
set net:max-retries 2
set net:timeout 60
open --env-password -u "$FTP_USER" -p "$SFTP_PORT" "sftp://$FTP_HOST"
LFTP
    cat
  } | LFTP_PASSWORD="$FTP_PASS" lftp --norc
}
