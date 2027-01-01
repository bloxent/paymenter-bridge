#!/usr/bin/env bash
# tests/keys.sh <shop container> <egg> <node>: with a real panel without our half (Pterodactyl 1 or Pelican). KEYS holds {"url", "app_key", "client_key"} of that test panel.
# Only for test systems: makes real servers and deletes them again. Users it made stay in the panel.
cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1; s=${1:?}; e=${2:?}; n=${3:?}; [ -n "$KEYS" ] || { echo 'KEYS is missing'; exit 2; }
docker cp -q BloxentBridge "$s:/app/extensions/Servers/"; docker cp -q tests/assert.php "$s:/tmp/bx-assert.php"; docker cp -q tests/live.php "$s:/tmp/bridge-live.php"; docker cp -q tests/keys.php "$s:/tmp/bridge-keys.php"
docker exec -u nginx -e KEYS "$s" php /tmp/bridge-live.php "$e" "$n"
