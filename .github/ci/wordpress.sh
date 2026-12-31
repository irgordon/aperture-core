#!/usr/bin/env bash
set -euo pipefail

case "$1" in
    mysql) options=(--mysql) ;;
    mariadb) options=(--db-basedir /usr) ;;
    *) exit 2 ;;
esac
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
curl --fail --silent --show-error --location --retry 3 --proto '=https' \
    --max-time 180 https://wordpress.org/wordpress-7.2.zip -o "$tmp/wordpress.zip"
printf '%s  %s\n' 1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7 \
    "$tmp/wordpress.zip" | sha256sum --check -
python3 -m venv "$tmp/venv"
"$tmp/venv/bin/pip" install -r tests/Integration/studio-requirements.txt
python3 scripts/build.py
"$tmp/venv/bin/python" -B tests/Integration/studio_install.py \
    --wordpress "$tmp/wordpress.zip" --package dist/aperture-core-1.0.0.zip "${options[@]}"
