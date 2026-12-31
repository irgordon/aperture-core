#!/usr/bin/env bash
# Versions agree, and standing documents carry no history. Optional argument: release tag.
set -euo pipefail
cd "$(dirname "$0")/.."
v=$(sed -n 's/^ \* Version: *//p' plugin/aperture.php)
grep -qF "const VERSION = '$v';" plugin/aperture.php
grep -qF "## [$v]" CHANGELOG.md
if [ -n "${1:-}" ] && [ "$1" != "v$v" ]; then
	echo "Tag $1 does not match $v" >&2
	exit 1
fi
if grep -nE 'ADR[- ]?[0-9]{4}|20[0-9]{2}-[0-9]{2}-[0-9]{2}|(PR|issue) #[0-9]+' docs/*.md; then
	echo 'History found in standing documents.' >&2
	exit 1
fi
# The roadmap is the one standing document that names release versions.
if grep -nE '\b[0-9]+\.[0-9]+\.[0-9]+\b' $(ls docs/*.md | grep -v ROADMAP); then
	echo 'Release version found outside the roadmap.' >&2
	exit 1
fi
