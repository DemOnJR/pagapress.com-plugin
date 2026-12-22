#!/usr/bin/env bash
# Write languages/paga.pot, the translation template, from the source. Needs WP-CLI (https://wp-cli.org/).
# Usage: bash bin/make-pot.sh           write the file
#        bash bin/make-pot.sh --check   fail when the file does not match the source (pull request check)
# Line numbers are left out, so the file only changes when a text changes.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
OUT="languages/paga.pot"
NEW="$(mktemp)"
trap 'rm -f "$NEW"' EXIT

php -d memory_limit=1G "$(command -v wp)" i18n make-pot . "$NEW" --slug=paga --domain=paga --no-location \
	--exclude=build,demo,dev,tests,vendor,node_modules,docs \
	--headers='{"Report-Msgid-Bugs-To":"https://github.com/DemOnJR/pagapress.com-plugin/issues"}' --allow-root >/dev/null

# The dates (a new year included) and versions differ from run to run and mean nothing to translators.
sed -i -e '/^# Copyright (C) /d' -e '/^"POT-Creation-Date:/d' -e '/^"X-Generator:/d' -e 's/^\("Project-Id-Version: .*\) [0-9][0-9.]*\\n"$/\1\\n"/' "$NEW"

if [ "${1:-}" = "--check" ]; then
	if ! diff -u <(tr -d '\r' < "$OUT") "$NEW"; then
		echo "$OUT is out of date: run bash bin/make-pot.sh and commit it." >&2
		exit 1
	fi
	echo "$OUT is up to date"
	exit 0
fi
cat "$NEW" > "$OUT"
echo "Wrote $OUT: $(grep -c '^msgid' "$OUT") texts"
