#!/usr/bin/env bash
set -euo pipefail

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

download() {
    local name=$1 url=$2 sha=$3
    curl --fail --silent --show-error --location --retry 3 --proto '=https' \
        --max-time 120 "$url" --output "$tmp/$name.tgz"
    printf '%s  %s\n' "$sha" "$tmp/$name.tgz" | sha256sum --check -
    tar -C "$tmp" -xzf "$tmp/$name.tgz" "$name"
}

download actionlint \
    https://github.com/rhysd/actionlint/releases/download/v1.7.12/actionlint_1.7.12_linux_amd64.tar.gz \
    8aca8db96f1b94770f1b0d72b6dddcb1ebb8123cb3712530b08cc387b349a3d8
download gitleaks \
    https://github.com/gitleaks/gitleaks/releases/download/v8.30.1/gitleaks_8.30.1_linux_x64.tar.gz \
    551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb
"$tmp/actionlint"
shellcheck .github/ci/*.sh
"$tmp/gitleaks" git --redact --no-banner .
