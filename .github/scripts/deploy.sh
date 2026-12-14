#!/usr/bin/env bash
set -euo pipefail

release=${1:?Deployment-Paket fehlt.}
: "${DEPLOY_HOST:?DEPLOY_HOST fehlt.}"
: "${DEPLOY_USER:?DEPLOY_USER fehlt.}"
: "${DEPLOY_WEB_ROOT:?DEPLOY_WEB_ROOT fehlt.}"
: "${DEPLOY_SSH_PRIVATE_KEY:?DEPLOY_SSH_PRIVATE_KEY fehlt.}"
: "${DEPLOY_SSH_KNOWN_HOSTS:?DEPLOY_SSH_KNOWN_HOSTS fehlt.}"
port=${DEPLOY_PORT:-22}
web_root=${DEPLOY_WEB_ROOT%/}
cache_hook=${DEPLOY_PHP_CACHE_HOOK:-}

if [[ ! $DEPLOY_HOST =~ ^[a-zA-Z0-9][a-zA-Z0-9.:-]*$ || ! $DEPLOY_USER =~ ^[a-zA-Z0-9_][a-zA-Z0-9_.-]*$ ]]; then
  echo 'Ungültiger SSH-Host oder SSH-Benutzer.' >&2
  exit 1
fi
if [[ ! $port =~ ^[0-9]{1,5}$ ]] || (( 10#$port < 1 || 10#$port > 65535 )); then
  echo 'Ungültiger SSH-Port.' >&2
  exit 1
fi
if [[ $web_root != /*/* || ( -n $cache_hook && $cache_hook != /* ) ]]; then
  echo 'Verwende absolute Pfade zum projektspezifischen DocumentRoot und zum optionalen PHP-Cache-Skript.' >&2
  exit 1
fi
for part in public/index.php public/.htaccess public/browser/index.html backend/api.php backend/hub.php; do
  if [[ ! -s $release/$part ]]; then
    echo "Deployment-Paket ist unvollständig: $part fehlt." >&2
    exit 1
  fi
done

umask 077
temp_dir=$(mktemp -d /tmp/fahrplan-swiper-deploy.XXXXXX)
trap 'rm -rf -- "$temp_dir"' EXIT
printf '%s\n' "$DEPLOY_SSH_PRIVATE_KEY" > "$temp_dir/key"
printf '%s\n' "$DEPLOY_SSH_KNOWN_HOSTS" > "$temp_dir/known_hosts"
unset DEPLOY_SSH_PRIVATE_KEY DEPLOY_SSH_KNOWN_HOSTS

cat > "$temp_dir/config" <<EOF
Host fahrplan-deploy
  HostName $DEPLOY_HOST
  User $DEPLOY_USER
  Port $port
  IdentityFile $temp_dir/key
  UserKnownHostsFile $temp_dir/known_hosts
  GlobalKnownHostsFile /dev/null
  StrictHostKeyChecking yes
  IdentitiesOnly yes
  BatchMode yes
  ConnectTimeout 15
  ServerAliveInterval 15
  ServerAliveCountMax 3
EOF

quote_remote() {
  local value=$1
  printf "'%s'" "${value//\'/\'\\\'\'}"
}

backend_dir=${web_root%/*}/backend
ssh_command=(ssh -F "$temp_dir/config" fahrplan-deploy)
"${ssh_command[@]}" "sh -s -- $(quote_remote "$web_root") $(quote_remote "$backend_dir") $(quote_remote "$cache_hook")" <<'REMOTE'
set -eu
web_root=$(cd "$1" && pwd -P)
if [ "$web_root" != "$1" ] || [ "$web_root" = "$2" ] || [ ! -w "$web_root" ]; then
  echo 'Der DocumentRoot muss ein kanonischer, beschreibbarer Projektpfad sein.' >&2
  exit 1
fi
command -v rsync >/dev/null || { echo 'rsync fehlt auf dem Webspace.' >&2; exit 1; }
if [ -n "$3" ] && { [ ! -f "$3" ] || [ ! -x "$3" ]; }; then
  echo 'Das konfigurierte PHP-Cache-Skript ist nicht ausführbar.' >&2
  exit 1
fi
# A symlink could put the backend under the public document root.
if [ -L "$2" ] || [ -L "$web_root/browser" ]; then
  echo 'Die Deployment-Verzeichnisse dürfen keine symbolischen Links sein.' >&2
  exit 1
fi
umask 022
mkdir -p "$2" "$web_root/browser"
test -w "$2" && test -w "$web_root/browser"
REMOTE

rsync_command=(rsync --recursive --times --omit-dir-times --checksum --delay-updates --protect-args -e "ssh -F $temp_dir/config")
"${rsync_command[@]}" --exclude='/browser/index.html' --exclude='/index.php' --exclude='/.htaccess' -- "$release/public/" "fahrplan-deploy:$web_root/"
"${rsync_command[@]}" -- "$release/backend/api.php" "$release/backend/hub.php" "fahrplan-deploy:$backend_dir/"
"${rsync_command[@]}" -- "$release/public/index.php" "$release/public/.htaccess" "fahrplan-deploy:$web_root/"

if [[ -n $cache_hook ]]; then
  "${ssh_command[@]}" "exec $(quote_remote "$cache_hook")" </dev/null
fi

# Publish the Angular entry point after its hashed assets and PHP backend.
"${rsync_command[@]}" -- "$release/public/browser/index.html" "fahrplan-deploy:$web_root/browser/"
