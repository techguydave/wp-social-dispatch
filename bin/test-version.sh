#!/usr/bin/env bash
#
# Tests bin/version.php against a throwaway copy of the versioned files.
#
# Walks the release path the project uses: stable -> beta.1 -> beta.2 -> rc.1
# -> final, and checks the rules the release workflow depends on:
#
#   Rule: pre-releases are -beta.N and -rc.N only; a CI -dev stamp is never a release.
#   Rule: a version only ever moves forward (SemVer precedence).
#   Rule: the final version's changelog section holds every pre-release entry,
#         because that section becomes the GitHub Release notes.
#   Rule: nothing is released from an empty changelog section.
#   Rule: a refused bump changes no file.
#   Rule: a CI development build is stamped as a build of the next version, so
#         PHP's version_compare() (what WordPress uses) ranks it above the
#         current release and below the next one.
#
# Usage: bin/test-version.sh
#
# @package SocialDispatch\Tools
# @since   0.2.0

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT

mkdir "${work}/bin"
cp "${root}/bin/version.php" "${work}/bin/"

cat > "${work}/social-dispatch.php" <<'PHP'
<?php
/**
 * Plugin Name: Social Dispatch
 * Version:     1.2.3
 */
const SOCDIS_VERSION = '1.2.3';
PHP
printf 'Stable tag: 1.2.3\n' > "${work}/readme.txt"
printf '{\n  "name": "social-dispatch",\n  "version": "1.2.3"\n}\n' > "${work}/package.json"
cat > "${work}/CHANGELOG.md" <<'MD'
# Changelog

## [Unreleased]

### Fixed

- Fix one.

### Added

- Feature one.

## [1.2.3] - 2026-01-01

### Added

- Old feature.
MD

failures=0

# Runs version.php in the throwaway copy.
v() {
	php "${work}/bin/version.php" "$@"
}

# Fails the run with a message, and keeps going so every failure is listed.
fail() {
	echo "FAIL: $1" >&2
	failures=$((failures + 1))
}

# expect_ok <description> <args...>: the command must succeed.
expect_ok() {
	local what="$1"
	shift
	v "$@" > /dev/null 2>&1 || fail "${what} (expected success: version.php $*)"
}

# expect_fail <description> <args...>: the command must fail and change no file.
expect_fail() {
	local what="$1" before after
	shift
	before="$(cat "${work}/social-dispatch.php" "${work}/readme.txt" "${work}/package.json" "${work}/CHANGELOG.md" | sha256sum)"
	if v "$@" > /dev/null 2>&1; then
		fail "${what} (expected failure: version.php $*)"
	fi
	after="$(cat "${work}/social-dispatch.php" "${work}/readme.txt" "${work}/package.json" "${work}/CHANGELOG.md" | sha256sum)"
	[[ "${before}" == "${after}" ]] || fail "${what} (a refused command changed a file)"
}

# expect_version <X.Y.Z>: every version string must now be this one.
expect_version() {
	local got
	got="$(v current 2> /dev/null || true)"
	[[ "${got}" == "$1" ]] || fail "expected version $1, got '${got}'"
}

# add_entry <heading> <text>: records a change under Unreleased.
add_entry() {
	sed -i "s/^## \[Unreleased\]\$/## [Unreleased]\n\n### $1\n\n- $2/" "${work}/CHANGELOG.md"
}

# expect_dev_base <next>: `dev-base` must print <next>, and a build stamped
# from it must sort above the current version and below <next> in PHP.
expect_dev_base() {
	local current got stamp
	current="$(v current 2> /dev/null || true)"
	got="$(v dev-base 2> /dev/null || true)"
	[[ "${got}" == "$1" ]] || fail "expected dev-base $1 for ${current}, got '${got}'"
	stamp="${got}-dev.7.gabc1234"
	php -r 'exit( version_compare( $argv[1], $argv[2], ">" ) && version_compare( $argv[1], $argv[3], "<" ) ? 0 : 1 );' \
		"${stamp}" "${current}" "${got}" || fail "${stamp} must sort above ${current} and below ${got} in version_compare()"
}

expect_ok "the fixture is consistent" check

# Rule: a development build of a stable version is a build of the next patch.
expect_dev_base 1.2.4

# Rule: pre-releases are -beta.N and -rc.N only.
expect_fail "a beta of a stable version must be named" bump beta
expect_fail "an rc of a stable version must be named" bump rc
expect_fail "alpha is not a pre-release this project publishes" bump 1.3.0-alpha.1
expect_fail "a CI dev stamp is never a release" bump 1.3.0-dev.12.gabc1234
expect_fail "pre-release numbers start at 1" bump 1.3.0-beta.0
expect_fail "a pre-release needs a number" bump 1.3.0-beta
expect_fail "build metadata is not allowed" bump 1.3.0+build.1
# Rule: a version only ever moves forward.
expect_fail "a pre-release of the current version is lower than it" bump 1.2.3-beta.1
expect_fail "the same version is not a bump" bump 1.2.3

expect_ok "start a beta by naming it" bump 1.3.0-beta.1
expect_version 1.3.0-beta.1
# Rule: a development build of a beta is a build of the next beta.
expect_dev_base 1.3.0-beta.2
expect_ok "the tag of the beta is accepted" assert-tag v1.3.0-beta.1 v1.2.3
expect_fail "a tag that differs from the version is refused" assert-tag v1.3.0 v1.2.3
expect_fail "a tag not above an existing release is refused" assert-tag v1.3.0-beta.1 v1.2.3 v1.3.0-beta.1

# Rule: nothing is released from an empty changelog section.
expect_fail "a beta with no recorded change is refused" bump beta

add_entry Fixed "Fix two."
expect_ok "next beta" bump beta
expect_version 1.3.0-beta.2
grep -qx '## \[1.3.0-beta.1\] - [0-9-]*' "${work}/CHANGELOG.md" || fail "beta.1 keeps its own section while the version is in beta"

add_entry Security "Security one."
expect_ok "first release candidate" bump rc
expect_version 1.3.0-rc.1
# Rule: a development build of a release candidate is a build of the next one.
expect_dev_base 1.3.0-rc.2
expect_fail "a beta cannot follow a release candidate" bump beta

add_entry Added "Feature two."
expect_ok "next release candidate" bump rc
expect_version 1.3.0-rc.2

# Rule: the final version's section holds every pre-release entry.
expect_ok "a patch bump of a pre-release is its final version" bump patch
expect_version 1.3.0
expect_ok "the final tag is accepted after its pre-releases" assert-tag v1.3.0 v1.2.3 v1.3.0-beta.1 v1.3.0-beta.2 v1.3.0-rc.1 v1.3.0-rc.2

expected="$(cat <<'MD'
# Changelog

## [Unreleased]

## [1.3.0] - DATE

### Added

- Feature one.
- Feature two.

### Fixed

- Fix one.
- Fix two.

### Security

- Security one.

## [1.2.3] - 2026-01-01

### Added

- Old feature.
MD
)"
actual="$(sed -E 's/^(## \[1\.3\.0\] - ).*/\1DATE/' "${work}/CHANGELOG.md")"
if [[ "${actual}" != "${expected}" ]]; then
	fail "the final changelog section must fold in its pre-releases"
	diff <(echo "${expected}") <(echo "${actual}") >&2 || true
fi

# Rule: nothing is released from an empty changelog section.
expect_fail "a release with no recorded change is refused" bump patch
add_entry Fixed "Fix three."
expect_ok "a patch release" bump patch
expect_version 1.3.1

if [[ "${failures}" -gt 0 ]]; then
	echo "version tests: ${failures} failed" >&2
	exit 1
fi
echo "version tests: all passed"
