#!/bin/sh
# Asserts the contents of filing.tar.gz. Run after scripts/package.sh.
set -eu
cd "$(dirname "$0")/.."
list=$(tar -tzf filing.tar.gz)
fail=0
for f in appinfo/info.xml lib/AppInfo/Application.php templates/index.php img/app.svg LICENSE js/filing-main.mjs js/filing-files.mjs css/filing-main.css; do
	echo "$list" | grep -qx "filing/$f" || { echo "missing: $f"; fail=1; }
done
echo "$list" | grep -qE '^filing/dist/pdf\.worker.*\.mjs$' || { echo "missing: PDF worker"; fail=1; }
echo "$list" | grep -qvE '^filing/' && { echo "entry outside filing/"; fail=1; }
for p in node_modules tests src vendor '\.git' '\.claude' '\.github' '\.map$' 'package.*\.json' composer vite.config AGENTS.md README.md phpstan scripts '\.tar\.gz'; do
	echo "$list" | grep -qE "^filing/.*$p|^filing/$p" && { echo "unexpected: $p"; fail=1; }
done
[ "$fail" = 0 ] && echo "package ok ($(echo "$list" | wc -l | tr -d ' ') entries)"
exit "$fail"
