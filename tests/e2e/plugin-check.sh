#!/bin/sh
# Runs inside the cli container: WordPress.org's Plugin Check on the files the zip ships. Fails on any error.
set -eu
cd /var/www/html
w() { php -d memory_limit=1G /usr/local/bin/wp "$@"; }
w plugin install plugin-check --activate >/dev/null
# (The command itself ends with success even when it lists errors.)
w plugin check paga --format=csv --fields=type,code,file,line,message > /tmp/plugin-check.csv
echo "Plugin Check: $(grep -c '^ERROR' /tmp/plugin-check.csv || true) errors, $(grep -c '^WARNING' /tmp/plugin-check.csv || true) warnings"
if grep '^ERROR' /tmp/plugin-check.csv; then exit 1; fi
