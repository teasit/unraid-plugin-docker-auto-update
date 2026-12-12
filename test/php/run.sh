#!/bin/bash
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Every PHP check, inside a throwaway PHP container (Unraid 7 ships PHP 8.3):
#   docker run --rm -v "$PWD":/src:ro -w /src php:8.3-cli bash test/php/run.sh
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1

status=0
lint() { # label, PHP on stdin; Unraid runs with short_open_tag on
  local out
  if ! out=$(php -d short_open_tag=1 -l 2>&1); then
    echo "syntax error in $1: $out" >&2
    status=1
  fi
}
while IFS= read -r -d '' file; do
  if [[ $file == *.page ]]; then
    lint "$file" < <(sed '1,/^---$/d' "$file") # the PHP after the page header (not a pipe: lint sets status)
  else
    # shellcheck disable=SC2094 # lint only uses the name as a label
    lint "$file" <"$file"
  fi
done < <(find src test -type f \( -name '*.php' -o -name '*.page' \) -print0)
echo "lint: done"

php test/php/unit.php || status=1
bash test/php/integration.sh || status=1
exit $status
