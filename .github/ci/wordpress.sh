#!/usr/bin/env bash
set -euo pipefail

# Only generated accounts and disposable database processes on loopback.
case "$1" in
    mysql)   options=(--mysql) ;;
    mariadb) options=(--latin1) ;;
    *) exit 2 ;;
esac
test -n "${APERTURE_CHROMIUM:-}"
test -x "$APERTURE_CHROMIUM"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
curl --fail --silent --show-error --location --retry 3 --proto '=https' \
    --max-time 180 https://wordpress.org/wordpress-7.2.zip -o "$tmp/wordpress.zip"
printf '%s  %s\n' 1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7 \
    "$tmp/wordpress.zip" | sha256sum --check -
python3 -m venv "$tmp/venv"
"$tmp/venv/bin/python" -m pip install --disable-pip-version-check --only-binary=:all: \
    --require-hashes -r .github/ci/browser-linux-py312.txt
php -r 'exit(extension_loaded("imagick") ? 0 : 1);'
python3 scripts/build.py
python3 scripts/verify-release.py
"$tmp/venv/bin/python" -B tests/Integration/lab.py "$tmp/wordpress.zip" \
    --basedir "${APERTURE_DB_BASE:-/usr}" "${options[@]}"

# Rebuild the immutable predecessor and require its adopted digest in the lab.
mkdir "$tmp/baseline"
git archive 9bddc42caec30f067c4a06e1d435e661b3af8579 LICENSE aperture-core.php src scripts/build.py |
    tar -x -C "$tmp/baseline"
python3 "$tmp/baseline/scripts/build.py"
"$tmp/venv/bin/python" -B tests/Integration/lab.py "$tmp/wordpress.zip" \
    --basedir "${APERTURE_DB_BASE:-/usr}" "${options[@]}" \
    --baseline "$tmp/baseline/dist/aperture-core-0.2.3.zip"

# Exercise the immediate predecessor with the same disposable lab.
mkdir "$tmp/predecessor"
git archive 9cd673cb43b954b3f1b14516beeedc227ae540c3 LICENSE aperture-core.php src scripts/build.py |
    tar -x -C "$tmp/predecessor"
python3 "$tmp/predecessor/scripts/build.py"
"$tmp/venv/bin/python" -B tests/Integration/lab.py "$tmp/wordpress.zip" \
    --basedir "${APERTURE_DB_BASE:-/usr}" "${options[@]}" \
    --baseline "$tmp/predecessor/dist/aperture-core-0.2.6.zip"
