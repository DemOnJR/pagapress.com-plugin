#!/usr/bin/env bash
# Full order test: build the plugin as the release zip ships it, install it on a fresh WordPress and WooCommerce in
# Docker, buy with a real browser on the classic checkout and on the Checkout block, then run Plugin Check.
# Needs Docker, Node and Google Chrome.
#
#   bash tests/e2e/run.sh                                                the newest WordPress and WooCommerce
#   E2E_WP_IMAGE=6.3-php8.0-apache E2E_WOO=8.2.0 bash tests/e2e/run.sh   other versions (tags of the wordpress image)
#   KEEP=1 bash tests/e2e/run.sh                                         leave the shop running (admin / admin)
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"
export MSYS_NO_PATHCONV=1 # Git Bash on Windows: leave /paths for the container alone
[ -n "${E2E_WP_IMAGE:-}" ] || unset E2E_WP_IMAGE
[ -n "${E2E_WOO:-}" ] || unset E2E_WOO

bash ../../bin/build-zip.sh
[ -d node_modules/playwright-core ] || npm ci --no-fund --no-audit

stop() {
	if [ -n "${KEEP:-}" ]; then
		echo "The shop is still running: http://127.0.0.1:${E2E_PORT:-9480}/wp-admin/ (stop it with: docker compose -p paga-e2e down -v)"
	else
		docker compose down -v >/dev/null 2>&1 || true
	fi
}
trap stop EXIT

docker compose down -v >/dev/null 2>&1 || true
docker compose up -d --quiet-pull
docker compose exec -T cli sh /e2e/setup.sh
node order.mjs
docker compose exec -T cli sh /e2e/plugin-check.sh
