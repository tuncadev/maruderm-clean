#!/usr/bin/env bash
# WordPress runtime files belong to the host, not Git. Owned source stays tracked.
set -euo pipefail

is_runtime_path() {
  case "$1" in
    wp-admin|wp-admin/*|wp-includes|wp-includes/*) return 0 ;;
    wp-content/plugins/maruderm-nova-poshta/*) return 1 ;;
    wp-content/plugins|wp-content/plugins/*) return 0 ;;
    wp-content/themes/ipsum|wp-content/themes/ipsum/*) return 0 ;;
    */*) return 1 ;;
    wp-*.php|index.php|xmlrpc.php|license.txt|readme.html) return 0 ;;
    *) return 1 ;;
  esac
}

check_paths() {
  local path bad=0
  while IFS= read -r -d '' path; do
    if is_runtime_path "$path"; then
      if (( bad < 5 )); then printf 'Runtime path must not be Git-owned: %q\n' "$path" >&2; fi
      bad=$((bad + 1))
    fi
  done
  if (( bad )); then printf 'Runtime-owned paths detected: %d\n' "$bad" >&2; return 1; fi
  return 0
}

required_owned_paths=(
  wp-content/plugins/maruderm-nova-poshta/maruderm-nova-poshta.php
  wp-content/mu-plugins/maruderm-eva-order-sync.php
  wp-content/themes/maruderm/style.css
  wp-content/themes/martfury/style.css
)

check_index() {
  local path
  git ls-files -z | check_paths || return 1
  for path in "${required_owned_paths[@]}"; do
    git ls-files --error-unmatch -- "$path" >/dev/null || return 1
  done
}

check_tree() {
  local ref="$1" path
  git cat-file -e "$ref^{commit}" || return 1
  git ls-tree -rz --name-only "$ref" | check_paths || return 1
  for path in "${required_owned_paths[@]}"; do
    git cat-file -e "$ref:$path" || return 1
  done
}

# A new release path must not replace host files/directories, or traverse a
# pre-existing non-directory or symlink ancestor (including dangling symlinks).
check_collisions() {
  local path ancestor
  while IFS= read -r -d '' path; do
    if [[ -e "$path" || -L "$path" ]]; then
      printf 'Host-local path conflicts with release: %q\n' "$path" >&2
      return 1
    fi
    ancestor="$path"
    while [[ "$ancestor" == */* ]]; do
      ancestor="${ancestor%/*}"
      if [[ -L "$ancestor" || ( -e "$ancestor" && ! -d "$ancestor" ) ]]; then
        printf 'Host-local ancestor conflicts with release: %q\n' "$ancestor" >&2
        return 1
      fi
    done
  done
}

case "${1:-}" in
  index)
    test "$#" -eq 1
    check_index ;;
  tree)
    test "$#" -eq 2
    check_tree "$2" ;;
  transition)
    test "$#" -eq 3
    # Old installations must finish the separately reviewed one-time handoff.
    # Never permit a normal fast-forward to delete formerly tracked runtime files.
    if ! check_tree "$2"; then
      echo 'Current release still owns runtime files; stop for the one-time preservation procedure.' >&2
      exit 1
    fi
    check_tree "$3"
    git merge-base --is-ancestor "$2" "$3"
    git diff --name-only -z --no-renames "$2" "$3" | check_paths ;;
  collisions)
    test "$#" -eq 3
    git diff --name-only -z --no-renames --diff-filter=A "$2" "$3" | check_collisions ;;
  *)
    echo 'Usage: check-wp-source-ownership.sh index|tree COMMIT|transition OLD NEW|collisions OLD NEW' >&2
    exit 2 ;;
esac
