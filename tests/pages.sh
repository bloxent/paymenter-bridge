#!/usr/bin/env bash
# tests/pages.sh <shop container> <service>: the pages of a server inside the shop, with a real panel that is already connected. Only for test systems.
cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1
docker cp -q BloxentBridge "$1:/app/extensions/Servers/"; docker cp -q tests/assert.php "$1:/tmp/bx-assert.php"; docker cp -q tests/pages.php "$1:/tmp/bridge-pages.php"; docker exec -u nginx "$1" php /tmp/bridge-pages.php "$2"
