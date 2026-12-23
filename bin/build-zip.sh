#!/usr/bin/env bash
# Build the WordPress.org release zip: build/paga-<version>.zip containing a top-level paga/ folder.
# Everything listed in .distignore is left out. Usage: bash bin/build-zip.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SLUG="paga"
VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' "$ROOT/$SLUG.php" | head -1 | tr -d '\r')"
STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' "$ROOT/readme.txt" | head -1 | tr -d '\r')"
BUILD="$ROOT/build"
STAGE="$BUILD/$SLUG"
ZIP="$BUILD/$SLUG-$VERSION.zip"

if [ -z "$VERSION" ]; then echo "Could not read Version from $SLUG.php" >&2; exit 1; fi
if [ "$VERSION" != "$STABLE" ]; then
	echo "Version mismatch: $SLUG.php says $VERSION, readme.txt Stable tag says $STABLE" >&2
	exit 1
fi
if ! grep -q "define( 'PAGAPRESS_VERSION', '$VERSION' );" "$ROOT/$SLUG.php"; then
	echo "Version mismatch: PAGAPRESS_VERSION in $SLUG.php is not $VERSION" >&2
	exit 1
fi
if ! tr -d '\r' < "$ROOT/readme.txt" | grep -qx "= $VERSION ="; then
	echo "readme.txt has no changelog entry for $VERSION" >&2
	exit 1
fi

rm -rf "$STAGE" "$ZIP"
mkdir -p "$STAGE"

# Translate .distignore into tar --exclude options (anchored at the plugin root).
EXCLUDES=()
while IFS= read -r line || [ -n "$line" ]; do
	line="${line%$'\r'}"
	case "$line" in ''|'#'*) continue ;; esac
	EXCLUDES+=( "--exclude=./${line%/}" )
done < "$ROOT/.distignore"

( cd "$ROOT" && tar -cf - "${EXCLUDES[@]}" . ) | ( cd "$STAGE" && tar -xf - )

# Safety net: nothing development-only may slip into the package.
for forbidden in dev tests bin demo README.md SPEC.md docs .distignore .github .wordpress-org CLAUDE.md AGENTS.md .claude; do
	if [ -e "$STAGE/$forbidden" ]; then echo "Refusing to build: $forbidden is still in the package" >&2; exit 1; fi
done

( cd "$BUILD"
	if command -v zip >/dev/null 2>&1; then
		zip -qr -X "$ZIP" "$SLUG"
	elif [ -x /c/Windows/System32/tar.exe ]; then
		/c/Windows/System32/tar.exe -a -cf "$(basename "$ZIP")" "$SLUG"   # bsdtar on Windows writes zip by extension
	else
		python3 -c "import shutil,sys; shutil.make_archive(sys.argv[1][:-4], 'zip', '.', sys.argv[2])" "$ZIP" "$SLUG"
	fi
)

echo "Built $ZIP"
echo "Files: $(find "$STAGE" -type f | wc -l)  Size: $(du -h "$ZIP" | cut -f1)"
