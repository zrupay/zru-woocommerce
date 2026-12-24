#!/bin/sh
# Builds the installable zip of the plugin: zru-for-woocommerce.zip, in the root
# of the repository. Run it before committing a release.
set -e
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
mkdir "$tmp/zru-for-woocommerce"
cd "$root"
cp -R zru-for-woocommerce.php readme.txt assets build class lib languages src package.json "$tmp/zru-for-woocommerce/"
find "$tmp" -name '.DS_Store' -delete
rm -f "$root/zru-for-woocommerce.zip"
(cd "$tmp" && zip -rqX "$root/zru-for-woocommerce.zip" zru-for-woocommerce)
rm -rf "$tmp"
echo "$root/zru-for-woocommerce.zip"
