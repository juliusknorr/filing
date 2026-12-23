#!/bin/sh
# Builds filing.tar.gz with runtime files only. Run `npm run build` first (js/, css/ and dist/ are not committed).
set -eu
cd "$(dirname "$0")/.."
for d in js css dist; do
	[ -d "$d" ] || { echo "missing $d/, run npm run build first" >&2; exit 1; }
done
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir "$stage/filing"
cp -R appinfo lib templates img js css dist LICENSE "$stage/filing/"
find "$stage/filing" -name '*.map' -delete
COPYFILE_DISABLE=1 tar -czf filing.tar.gz -C "$stage" filing
echo "built filing.tar.gz"
