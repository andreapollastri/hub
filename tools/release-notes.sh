#!/bin/sh
#
# What CHANGELOG.md says of a release. It stops when the release would not hold together: the tag, the
# file VERSION and the newest entry of the changelog have to be the same number.
#
#   sh tools/release-notes.sh          the version in VERSION, before it is tagged
#   sh tools/release-notes.sh 1.2.3    a tag: what .github/workflows/release.yml does

set -eu
cd "$(dirname "$0")/.."

die() { echo "$*" >&2; exit 1; }

version=$(tr -d '[:space:]' <VERSION)
tag=${1:-$version}

echo "$version" | grep -Eq '^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$' || die "VERSION says \"$version\": a version is three numbers, such as 1.2.3"
[ "${tag#v}" = "$version" ] || die "The tag is $tag and VERSION says $version: servers refuse this release"

newest=$(sed -n 's/^## \([^ ]*\).*/\1/p' CHANGELOG.md | head -n 1)
[ "$newest" != Unreleased ] || die "CHANGELOG.md still has an \"Unreleased\" entry on top: give it the number and the date of the release"
[ "$newest" = "$version" ] || die "The newest entry of CHANGELOG.md is $newest and VERSION says $version"

# From its heading to the next one, without the empty lines around it
notes=$(awk -v version="$version" '/^## / { mine = ($2 == version); next } mine' CHANGELOG.md | sed '/./,$!d')
[ -n "$notes" ] || die "CHANGELOG.md says nothing about $version"

# The files the changelog links to, as they were in this release
printf '%s\n' "$notes" | sed "s#](\(docs/[^)]*\|README\.md[^)]*\))#](https://github.com/${GITHUB_REPOSITORY:-andreapollastri/hub}/blob/$tag/\1)#g"
