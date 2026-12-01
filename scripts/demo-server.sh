#!/bin/sh
# Run in the existing DDEV web container, from any checkout of this repository.
set -eu
cd "$(dirname "$0")/.."

database=${1:-${LBB_DEMO_DATABASE:-}}
port=${2:-${LBB_DEMO_PORT:-18765}}
environment=${LBB_DEMO_ENV:-demo}
case "$environment" in
    demo|dev) ;;
    *) echo 'LBB_DEMO_ENV must be demo or dev.' >&2; exit 1 ;;
esac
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
    env -i PATH="$PATH" LBB_DEMO_DATABASE="$database" php "$@"
}
demo_php scripts/demo-router.php
printf 'Serving the synthetic demo in %s at http://web:%s inside DDEV. Stop with Ctrl+C.\n' "$environment" "$port"
exec env -i PATH="$PATH" LBB_DEMO_DATABASE="$database" LBB_DEMO_ENV="$environment" php -S "0.0.0.0:$port" -t public scripts/demo-router.php
