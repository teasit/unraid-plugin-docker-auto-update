#!/bin/bash
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Lints every shell script (with shellcheck from PATH, else its Docker image) and syntax-checks
# the browser script.
set -euo pipefail
cd "$(dirname "$0")/.."

plugin=src/usr/local/emhttp/plugins/docker-auto-update
scripts=(scripts/build.sh "$plugin/scripts/daemon" "$plugin/scripts/rc.docker-auto-update"
  test/*.sh test/php/*.sh test/php/fake/notify test/php/fake/logger test/php/fake/pgrep)
if command -v shellcheck >/dev/null; then
  shellcheck "${scripts[@]}"
else
  docker run --rm -v "$PWD":/mnt:ro -w /mnt koalaman/shellcheck:stable "${scripts[@]}"
fi
node --check "$plugin/javascript/docker-tab.js"
node --check "$plugin/javascript/settings.js"
echo "lint: ok"
