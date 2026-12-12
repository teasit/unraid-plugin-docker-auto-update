#!/bin/bash
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Builds the plugin into dist/:
#   docker-auto-update-<version>-noarch-1.txz   the package (Slackware format, installed by upgradepkg)
#   docker-auto-update.plg                      the plugin file Unraid installs
#
#   scripts/build.sh                   development build of the checked-out commit
#   scripts/build.sh --release v1.2.3  release build: the .plg downloads the package from that
#                                      GitHub release and lists its CHANGELOG.md section
#
# The version Unraid sees is the commit time in UTC, YYYY.MM.DD.HHMM. Unraid compares plugin
# versions as plain strings (strcmp), so semver would break update checks ("0.10.0" < "0.9.0");
# release tags and the changelog keep the semver.
set -euo pipefail
shopt -u patsub_replacement 2>/dev/null || true # bash 5.2+: keep "&" literal in ${var//x/y}

name=docker-auto-update
root=$(cd "$(dirname "$0")/.." && pwd)
repo=${GITHUB_REPOSITORY:-teasit/unraid-plugin-docker-auto-update}
dist=$root/dist
release=""

while (($#)); do
  case $1 in
    --release)
      release=${2:?"--release needs a tag, e.g. v1.2.3"}
      shift 2
      ;;
    *)
      echo "unknown argument: $1" >&2
      exit 2
      ;;
  esac
done

# the CHANGELOG.md section release-please wrote for a version ("## [1.2.3](…) (date)" or "## 1.2.3 (date)")
release_notes() {
  awk -v v="${1#v}" '
    /^## / {
      if (found) exit
      if (index($0, "## [" v "]") == 1 || index($0, "## " v " ") == 1) { found = 1; next }
    }
    found { print }
  ' "$root/CHANGELOG.md"
}

commit_time=$(git -C "$root" log -1 --format=%ct)
version=$(TZ=UTC date -d "@$commit_time" +%Y.%m.%d.%H%M)
commit=$(git -C "$root" rev-parse --short HEAD)
package=$name-$version-noarch-1.txz
plugin_url=https://github.com/$repo/releases/latest/download/$name.plg
support_url=https://github.com/$repo/issues

if [[ $release ]]; then
  package_url=https://github.com/$repo/releases/download/$release/$package
  notes=$(release_notes "$release")
  if [[ -z ${notes//[[:space:]]/} ]]; then
    notes="- See https://github.com/$repo/releases/tag/$release"
  fi
  changes=$(printf '### %s (%s)\n%s' "$version" "$release" "$notes")
else
  # no release holds this package: copy it to /boot/config/plugins/$name/ before installing the .plg
  package_url=https://github.com/$repo/releases/download/dev-$commit/$package
  changes=$(printf '### %s\n- Development build of %s' "$version" "$commit")
fi
if [[ $changes == *']]>'* ]]; then
  echo "the changelog contains ']]>', which would end the .plg's CDATA section" >&2
  exit 1
fi

# stage the package tree with fixed permissions
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
cp -R "$root/src/." "$stage/"
find "$stage" -type d -exec chmod 755 {} +
find "$stage" -type f -exec chmod 644 {} +
chmod 755 "$stage/usr/local/emhttp/plugins/$name/scripts/"*

rm -rf "$dist"
mkdir -p "$dist"
# reproducible: same commit, same bytes
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime="@$commit_time" --format=gnu \
  -C "$stage" -cf - . | xz -9 --threads=1 >"$dist/$package"
sha256=$(sha256sum "$dist/$package" | cut -d' ' -f1)

plg=$(grep -v '^<!-- Template:' "$root/plugin/$name.plg")
plg=${plg//@VERSION@/"$version"}
plg=${plg//@PLUGIN_URL@/"$plugin_url"}
plg=${plg//@PACKAGE_URL@/"$package_url"}
plg=${plg//@SUPPORT_URL@/"$support_url"}
plg=${plg//@SHA256@/"$sha256"}
plg=${plg//@CHANGES@/"$changes"}
printf '%s\n' "$plg" >"$dist/$name.plg"

if grep -qE '@(VERSION|PLUGIN_URL|PACKAGE_URL|SUPPORT_URL|SHA256|CHANGES)@' "$dist/$name.plg"; then
  echo "unfilled placeholder in $name.plg" >&2
  exit 1
fi
if command -v xmllint >/dev/null; then
  xmllint --noout --noent "$dist/$name.plg"
fi

if [[ ${GITHUB_OUTPUT:-} ]]; then
  echo "version=$version" >>"$GITHUB_OUTPUT"
fi
echo "version: $version${release:+ ($release)}"
echo "built:   dist/$package"
echo "         dist/$name.plg"
