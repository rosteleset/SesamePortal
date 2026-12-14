#!/usr/bin/env bash
set -euo pipefail

# Exercise the real dependency transaction without invoking the installer as root.
source <(sed -n '/^install_packages() {$/,/^}$/p' "$(dirname "$0")/../scripts/install.sh")

dpkg-query() {
  [[ -n "$package_status" ]] || return 1
  echo "$package_status"
}

apt-get() {
  [[ "$1" == update ]] && return 0
  printf '%s\n' "$@"
}

check_packages() {
  local package_status="$1" expected="$2" args
  args="$(install_packages)"
  grep -qx -- '--no-remove' <<<"$args"
  grep -qx 'libvips-tools' <<<"$args"
  [[ "$(grep -E '^nginx(=|$)' <<<"$args" || true)" == "$expected" ]]
}

nginx() { return 0; }
check_packages 'installed 1.31.9-1~trixie' 'nginx=1.31.9-1~trixie'
check_packages '' ''
unset -f nginx
PATH=/usr/bin:/bin
check_packages 'config-files 1.26.3' nginx
check_packages '' nginx
