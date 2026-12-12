#!/bin/bash
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Builds a copy of the working tree twice (development and release) and checks the .plg the way
# Unraid reads it (xmllint resolves the entities). Needs git, xz and xmllint (libxml2-utils).
set -euo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

passed=0
failed=0
expect() { # what expected actual
  if [[ $2 == "$3" ]]; then passed=$((passed + 1)); else
    failed=$((failed + 1))
    echo "FAIL $1: expected [$2], got [$3]" >&2
  fi
}
xpath() { xmllint --noent --xpath "$1" "$work/dist/docker-auto-update.plg"; }

# a throwaway repository with the working tree and a release-please style changelog
tar -C "$root" --exclude=./node_modules --exclude=./dist --exclude=./.git -cf - . | tar -C "$work" -xf -
cat >"$work/CHANGELOG.md" <<'EOF'
# Changelog

## [0.2.0](https://github.com/teasit/unraid-plugin-docker-auto-update/compare/v0.1.0...v0.2.0) (2026-12-20)


### Features

* check every 30 seconds & faster ([abc1234](https://github.com/teasit/unraid-plugin-docker-auto-update/commit/abc1234))

## 0.1.0 (2026-12-12)


### Features

* first release
EOF
git -C "$work" init -q
git -C "$work" add -A
GIT_AUTHOR_DATE=2026-12-20T09:05:00Z GIT_COMMITTER_DATE=2026-12-20T09:05:00Z \
  git -C "$work" -c user.name=test -c user.email=test@example.invalid -c commit.gpgsign=false commit -qm test
commit=$(git -C "$work" rev-parse --short HEAD)
repo=https://github.com/teasit/unraid-plugin-docker-auto-update

# development build
GITHUB_REPOSITORY=teasit/unraid-plugin-docker-auto-update "$work/scripts/build.sh" >/dev/null
package=docker-auto-update-2026.12.20.0905-noarch-1.txz
expect "version is the UTC commit time" 2026.12.20.0905 "$(xpath 'string(/PLUGIN/@version)')"
expect "dev package URL" "$repo/releases/download/dev-$commit/$package" "$(xpath 'string(/PLUGIN/FILE[URL]/URL)')"
expect "pluginURL follows the latest release" "$repo/releases/latest/download/docker-auto-update.plg" "$(xpath 'string(/PLUGIN/@pluginURL)')"
expect "package kept on the flash drive" "/boot/config/plugins/docker-auto-update/$package" "$(xpath 'string(/PLUGIN/FILE[URL]/@Name)')"
expect "SHA256 matches the package" "$(sha256sum "$work/dist/$package" | cut -d' ' -f1)" "$(xpath 'string(/PLUGIN/FILE[URL]/SHA256)')"
expect "dev changes" "### 2026.12.20.0905
- Development build of $commit" "$(xpath 'string(/PLUGIN/CHANGES)' | sed '/^$/d')"
first_sha=$(sha256sum "$work/dist/$package" | cut -d' ' -f1)
expect "package contents" "./install/slack-desc ./usr/local/emhttp/plugins/docker-auto-update/scripts/check.php" \
  "$(tar -tJf "$work/dist/$package" | grep -E 'slack-desc|check.php' | paste -sd' ')"
expect "scripts are executable" "-rwxr-xr-x" "$(tar -tvJf "$work/dist/$package" | awk '/scripts\/daemon$/ {print $1}')"

# release build of the same commit: same package bytes, release URL and changelog section
GITHUB_REPOSITORY=teasit/unraid-plugin-docker-auto-update "$work/scripts/build.sh" --release v0.2.0 >/dev/null
expect "reproducible package" "$first_sha" "$(sha256sum "$work/dist/$package" | cut -d' ' -f1)"
expect "release package URL" "$repo/releases/download/v0.2.0/$package" "$(xpath 'string(/PLUGIN/FILE[URL]/URL)')"
changes=$(xpath 'string(/PLUGIN/CHANGES)')
expect "release changes heading" "### 2026.12.20.0905 (v0.2.0)" "$(sed -n '/^###/{p;q}' <<<"$changes")"
expect "release changes keep '&'" 1 "$(grep -c 'every 30 seconds & faster' <<<"$changes")"
expect "only this release's section" 0 "$(grep -c 'first release' <<<"$changes" || true)"

echo "build: $passed passed, $failed failed"
((failed == 0))
