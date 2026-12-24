#!/usr/bin/env bash
set -euo pipefail
repo_dir="$(cd "$(dirname "$0")/.." && pwd)"
guard="$repo_dir/scripts/check-wp-source-ownership.sh"
# Temporary synthetic repositories only; no WordPress bootstrap or provider traffic.
tmp="$(mktemp -d "$repo_dir/.ownership-test.XXXXXXXX")"
trap 'rm -rf -- "$tmp"' EXIT
cd "$tmp"
git init -q -b master
git config user.email fixture@example.invalid
git config user.name 'Synthetic Fixture'

owned=(
  wp-content/plugins/maruderm-nova-poshta/maruderm-nova-poshta.php
  wp-content/plugins/maruderm-nova-poshta/includes/example.php
  wp-content/mu-plugins/maruderm-eva-order-sync.php
  wp-content/themes/maruderm/style.css
  wp-content/themes/martfury/style.css
)
for p in "${owned[@]}"; do mkdir -p "$(dirname "$p")"; printf 'fixture\n' > "$p"; done
git add .
bash "$guard" index
git commit -qm 'owned source'
first="$(git rev-parse HEAD)"
bash "$guard" tree "$first"
printf 'changed owned source\n' >> "${owned[1]}"
git add .
git commit -qm 'owned update'
second="$(git rev-parse HEAD)"
bash "$guard" transition "$first" "$second"

reject() {
  if "$@" >/dev/null 2>&1; then echo 'Unexpected guard acceptance' >&2; exit 1; fi
}
for p in wp-admin/example.php wp-includes/example.php wp-load.php wp-config.php index.php xmlrpc.php wp-content/plugins/index.php wp-content/plugins/woocommerce/woocommerce.php; do
  mkdir -p "$(dirname "$p")"
  printf 'runtime\n' > "$p"
  git add "$p"
  reject bash "$guard" index
  git rm --cached -q -- "$p"
  rm -- "$p"
done
git rm --cached -q -- "${owned[0]}"
reject bash "$guard" index
git add "${owned[0]}"
mkdir -p wp-content/plugins/vendor
printf 'runtime\n' > wp-content/plugins/vendor/plugin.php
git add .
git commit -qm 'synthetic legacy vendor'
legacy="$(git rev-parse HEAD)"
reject bash "$guard" tree "$legacy"
git rm --cached -q -- wp-content/plugins/vendor/plugin.php
git commit -qm 'synthetic untrack'
handoff="$(git rev-parse HEAD)"
bash "$guard" tree "$handoff"
reject bash "$guard" transition "$legacy" "$handoff"
reject bash "$guard" transition "$second" "$legacy"
test -f wp-content/plugins/vendor/plugin.php
echo 'WordPress ownership: positive and negative fixture checks passed.'
