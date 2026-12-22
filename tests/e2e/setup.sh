#!/bin/sh
# Runs inside the cli container (of the order test, or of dev/docker-compose.yml): install
# WordPress, WooCommerce and Paga, then the test data, or the seed file given as an argument.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
cd /var/www/html
w() { php -d memory_limit=1G /usr/local/bin/wp "$@"; }

n=0
until [ -f wp-config.php ] && php -r 'exit(@mysqli_connect("db","wp","wp","wordpress")?0:1);' 2>/dev/null; do
	n=$((n + 1)); [ "$n" -lt 300 ] || { echo "The database did not start" >&2; exit 1; }
	sleep 1
done
w core install --url="http://127.0.0.1:$E2E_PORT" --title="Paga test shop" --admin_user=admin --admin_password=admin \
	--admin_email=admin@example.com --skip-email
w plugin install woocommerce ${E2E_WOO:+--version="$E2E_WOO"} --activate
# WooCommerce sends the next admin request to its setup wizard, which would end the next command without a word.
w transient delete _wc_activation_redirect >/dev/null 2>&1 || true
w plugin activate paga
w plugin is-active woocommerce
w plugin is-active paga
w eval-file "${1:-$here/seed.php}"
echo "WordPress $(w core version), WooCommerce $(w plugin get woocommerce --field=version), Paga $(w plugin get paga --field=version)"
