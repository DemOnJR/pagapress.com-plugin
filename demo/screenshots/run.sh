#!/usr/bin/env bash
# The pictures of the WordPress.org page and of pagapress.com: build the plugin, fill a throwaway shop with made-up trade
# (seed.php) and photograph it with Google Chrome (shots.mjs), into build/shots/. Look at every picture, then make the
# published files with publish.py. Needs Docker, Node and Google Chrome (publish.py: Python with Pillow).
#
#   bash demo/screenshots/run.sh           all pictures
#   KEEP=1 bash demo/screenshots/run.sh    leave the shop running, then: node demo/screenshots/shots.mjs <name>...
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"
export MSYS_NO_PATHCONV=1 E2E_PORT="${E2E_PORT:-9481}"
e2e=../../tests/e2e
shop() { docker compose -p paga-shots -f "$e2e/docker-compose.yml" "$@"; }

bash ../../bin/build-zip.sh
[ -d "$e2e/node_modules/playwright-core" ] || npm ci --prefix "$e2e" --no-fund --no-audit

stop() {
	if [ -n "${KEEP:-}" ]; then
		echo "The shop is still running: http://127.0.0.1:$E2E_PORT/wp-admin/ (admin / admin; stop it with: docker compose -p paga-shots down -v)"
	else
		shop down -v >/dev/null 2>&1 || true
	fi
}
trap stop EXIT

shop down -v >/dev/null 2>&1 || true
shop up -d --quiet-pull
shop cp .. cli:/tmp/demo
shop exec -T cli sh /e2e/setup.sh /tmp/demo/screenshots/seed.php
node shots.mjs
