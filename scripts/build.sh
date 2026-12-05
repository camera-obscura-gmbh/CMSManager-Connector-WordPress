#!/bin/sh
set -eu
root=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
mkdir -p "$1"
output=$(CDPATH='' cd -- "$1" && pwd)
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
export TZ=UTC

archive() (
    cd "$1"
    find . -type f -exec touch -t 202001010000 {} +
    find . -type f | LC_ALL=C sort | zip -q -X "$2" -@
)

version=$(sed -n 's/^ \* Version: //p' "$root/cmsmanager-connector/cmsmanager-connector.php")
test -n "$version"
grep -Fq "const VERSION = '$version';" "$root/cmsmanager-connector/cmsmanager-connector.php"
cp -R "$root/cmsmanager-connector" "$stage/"
cp "$root/api/connector-v1.php" "$root/LICENSE" "$root/CHANGELOG.md" "$stage/cmsmanager-connector/"
archive "$stage" "$output/cmsmanager-wordpress-$version.zip"
python3 "$root/scripts/release-metadata.py" "$output"
