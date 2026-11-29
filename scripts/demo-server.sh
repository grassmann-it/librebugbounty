#!/bin/sh
# Serve the isolated demo on loopback.
set -eu
cd "$(dirname "$0")/.."

database=${1:-${LBB_DEMO_DATABASE:-}}
port=${2:-${LBB_DEMO_PORT:-18765}}
case "$port" in
    ''|*[!0-9]*) echo 'Use a demo port between 1024 and 65535.' >&2; exit 1 ;;
esac
if ! [ "$port" -ge 1024 ] || ! [ "$port" -le 65535 ]; then
    echo 'Use a demo port between 1024 and 65535.' >&2
    exit 1
fi
if [ "$#" -gt 2 ] || [ -z "$database" ]; then
    echo 'Usage: scripts/demo-server.sh DATABASE [PORT]' >&2
    exit 1
fi

# Build a clean environment instead of inheriting DDEV's connection and worker settings.
demo_php() {
    env -i PATH="$PATH" LBB_DEMO_DATABASE="$database" php -d extension=pdo_sqlite "$@"
}
demo_php scripts/demo-router.php
printf 'Serving the synthetic demo at http://127.0.0.1:%s. Stop with Ctrl+C.\n' "$port"
exec env -i PATH="$PATH" LBB_DEMO_DATABASE="$database" php -d extension=pdo_sqlite -S "127.0.0.1:$port" -t public scripts/demo-router.php
