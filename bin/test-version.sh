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
# Then, in a throwaway Git repository, the rules that tie the version and the
# changelog to Conventional Commits 1.0.0 (bin/conventional-commits.php):
#
#   Rule: a commit message needs a known type, a colon, a space and a
#         description; the body starts after one blank line; a breaking change
#         is a "!" or an upper-case "BREAKING CHANGE:" footer.
#   Rule: a breaking change is a major release, feat a minor one, fix a patch;
#         the highest one among the commits since the last bump wins.
#   Rule: commits of other types (docs, chore, ci and so on) release nothing
#         and are not listed in the changelog.
#   Rule: versions come from the commits: a named level or number is refused,
#         and a pre-release's final version is raised when the commits since
#         call for more.
#   Rule: the new changelog section lists the commits since the last bump
#         under headings by type, after the entries written by hand.
#   Rule: a changelog entry carries the commit's details: the lines of its
#         body up to the first heading, horizontal rule or footer, without
#         HTML comments and attribution lines.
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
cp "${root}/bin/version.php" "${root}/bin/conventional-commits.php" "${work}/bin/"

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

# Runs Git in the throwaway repository, never signing and never asking who you are.
g() {
	git -C "${work}" -c user.name=Test -c user.email=test@example.invalid -c commit.gpgsign=false -c core.hooksPath=/dev/null "$@"
}

# commit <message>: records an empty commit with this message.
commit() {
	g commit --quiet --allow-empty -m "$1"
}

# release_commit: commits the bumped files, as a version bump pull request does.
release_commit() {
	g add -A
	g commit --quiet -m "chore(release): $(v current)"
}

# expect_next <version> [args...]: `next` must print this version and change no file.
expect_next() {
	local want="$1" got
	shift
	got="$(v next "$@" 2> /dev/null || true)"
	[[ "${got}" == "${want}" ]] || fail "expected next $* to be ${want}, got '${got}'"
	[[ -z "$(g status --porcelain)" ]] || fail "next $* must not change a file"
}

expect_ok "the fixture is consistent" check

# Rule: a development build of a stable version is a build of the next patch.
expect_dev_base 1.2.4

# Rule: versions come from the commits: a named level or number is refused.
for named in major minor patch auto 1.3.0 1.3.0-beta.1 1.3.0-alpha.1 1.3.0-dev.12.gabc1234 1.3.0+build.1; do
	expect_fail "a named bump is refused (${named})" bump "${named}"
	expect_fail "next refuses a named bump too (${named})" next "${named}"
done
# Rule: without the commits there is no version to work out.
expect_fail "a bump needs the Git history" bump
expect_fail "a beta needs the Git history" bump beta

g init --quiet --initial-branch=dev
g add -A
g commit --quiet -m "Bump version to 1.2.3"

# Rule: nothing is released without a change users see.
expect_fail "a beta with no recorded change is refused" bump beta
commit "feat: feature two"
expect_ok "start a beta from the commits" bump beta
expect_version 1.3.0-beta.1
release_commit
# Rule: a development build of a beta is a build of the next beta.
expect_dev_base 1.3.0-beta.2
expect_ok "the tag of the beta is accepted" assert-tag v1.3.0-beta.1 v1.2.3
expect_fail "a tag that differs from the version is refused" assert-tag v1.3.0 v1.2.3
expect_fail "a tag not above an existing release is refused" assert-tag v1.3.0-beta.1 v1.2.3 v1.3.0-beta.1

# Rule: nothing is released from an empty changelog section.
expect_fail "a beta with no change since the last one is refused" bump beta

commit "fix: fix two"
expect_ok "next beta" bump beta
expect_version 1.3.0-beta.2
grep -qx '## \[1.3.0-beta.1\] - [0-9-]*' "${work}/CHANGELOG.md" || fail "beta.1 keeps its own section while the version is in beta"
release_commit

commit "fix(security): security one"
expect_ok "first release candidate" bump rc
expect_version 1.3.0-rc.1
release_commit
# Rule: a development build of a release candidate is a build of the next one.
expect_dev_base 1.3.0-rc.2
commit "feat: feature three"
expect_fail "a beta cannot follow a release candidate" bump beta
expect_ok "next release candidate" bump rc
expect_version 1.3.0-rc.2
release_commit

# Rule: the final version's section holds every pre-release entry.
expect_next 1.3.0
expect_ok "a bump of a pre-release is its final version" bump
expect_version 1.3.0
release_commit
expect_ok "the final tag is accepted after its pre-releases" assert-tag v1.3.0 v1.2.3 v1.3.0-beta.1 v1.3.0-beta.2 v1.3.0-rc.1 v1.3.0-rc.2

expected="$(cat <<'MD'
# Changelog

## [Unreleased]

## [1.3.0] - DATE

### Added

- Feature one.
- Feature two
- Feature three

### Fixed

- Fix one.
- Fix two

### Security

- Security one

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

# Rule: nothing is released without a change users see.
expect_fail "a release with no recorded change is refused" bump
commit "fix: fix three"
expect_ok "a patch release" bump
expect_version 1.3.1
release_commit
# Rule: a development build's number counts the commits on dev since the last stable release.
[[ "$(v build-number 2> /dev/null)" == "0" ]] || fail "the commit of a stable release must be build 0"

# ---------------------------------------------------------------------------
# Conventional Commits: the message rules.
# ---------------------------------------------------------------------------

# lint <message>: checks one message the way a pull request title is checked.
lint() {
	printf '%s' "$1" | php "${work}/bin/conventional-commits.php" lint-stdin > /dev/null 2>&1
}

# Rule: type, optional scope, optional "!", colon, space, description.
for message in \
	'feat: add a retry button' \
	'fix(queue): keep the schedule when a post is edited' \
	'feat!: remove the old queue route' \
	'feat(rest-api)!: rename a field' \
	'Docs: correct spelling of CHANGELOG' \
	$'fix: prevent racing of requests\n\nIntroduce a request id.\n\nReviewed-by: Z\nRefs: #123' \
	$'feat: allow one thing\n\nBREAKING CHANGE: the other thing is gone' \
	$'chore: drop a tool\n\nBREAKING-CHANGE: hyphen form' \
	'revert: let us never again speak of the noodle incident' \
	'Merge pull request #40 from techguydave/dev'; do
	lint "${message}" || fail "a valid message was refused: ${message%%$'\n'*}"
done
for message in \
	'Add a retry button' \
	'feet: add a retry button' \
	'feat:add a retry button' \
	'feat: ' \
	'feat (queue): add a retry button' \
	'feat(the queue): add a retry button' \
	'feat(): add a retry button' \
	'Revert "feat: add a retry button"' \
	$'feat: add a retry button\nbody without a blank line' \
	$'feat: add a thing\n\nbreaking change: lower case is not a breaking change footer' \
	$'feat: add a thing\n\nBREAKING CHANGE:' \
	''; do
	if lint "${message}"; then
		fail "an invalid message was accepted: ${message%%$'\n'*}"
	fi
done

# Rule: the commit-msg hook ignores what Git itself strips from the message.
printf 'fix: one thing\n\n# Please enter the commit message\n# ------------------------ >8 ------------------------\ndiff --git a/x b/x\n' > "${work}/msg"
php "${work}/bin/conventional-commits.php" lint-file "${work}/msg" > /dev/null 2>&1 || fail "comment lines in a commit message file must be ignored"
printf 'one thing\n' > "${work}/msg"
if php "${work}/bin/conventional-commits.php" lint-file "${work}/msg" > /dev/null 2>&1; then
	fail "the commit-msg hook must refuse a message without a type"
fi
rm -f "${work}/msg"

# ---------------------------------------------------------------------------
# Conventional Commits: the version and the changelog come from the commits.
# ---------------------------------------------------------------------------


# Rule: commits of other types release nothing.
commit "docs: explain the hook"
commit "chore: tidy up"
commit "ci(deps): bump an action"
expect_fail "nothing to release without a feat, fix or breaking change" bump
expect_fail "no first beta without a feat, fix or breaking change" bump beta
[[ "$(v build-number 2> /dev/null)" == "3" ]] || fail "three commits after a stable release must be build 3"
[[ "$(v build-number HEAD~1 2> /dev/null)" == "2" ]] || fail "a named revision must be counted (HEAD~1 is build 2)"

# Rule: fix is a patch.
commit "fix: keep the schedule when a post is edited (#41)"
expect_next 1.3.2
# Rule: feat is a minor release, and the highest level wins.
# Rule: a changelog entry carries the commit's details (here the body a squash merge takes from a pull request).
commit $'feat(queue): add a retry button (#42)\n\n<!-- claude-projects-attribution: {"github_login":"someone"} -->\n_Requested by **Someone** · [project thread](https://example.invalid)_\n\nA failed post now has a **Retry** button in its row.\n\n- It keeps the schedule.\n- Posts #1 and #2 are retried together.\n\n## Checked\n\n- Not part of the changelog.\n\nCo-authored-by: Someone <someone@example.invalid>'
commit $'fix(security): escape the account name (#43)\n\nThe name is now escaped wherever it is shown.\n\nRefs: #40\nCo-authored-by: Someone <someone@example.invalid>'
commit "Not a conventional message"
expect_next 1.4.0
expect_next 1.4.0-beta.1 beta
# Rule: versions come from the commits: a named level is refused, even below what they call for.
expect_fail "a named patch below a feat is refused" next patch
v next 2>&1 > /dev/null | grep -q 'Not a conventional message' || fail "a commit that is not conventional must be named in a warning"

# Rule: the new section lists the commits under headings by type, after hand-written entries.
add_entry Added "Written by hand."
expect_ok "bump from the commits" bump
expect_version 1.4.0
expected="$(cat <<'MD'
## [1.4.0] - DATE

### Added

- Written by hand.
- **queue:** add a retry button.
  A failed post now has a **Retry** button in its row.
  - It keeps the schedule.
  - Posts #1 and #2 are retried together.

### Fixed

- Keep the schedule when a post is edited

### Security

- Escape the account name.
  The name is now escaped wherever it is shown.

MD
)"
actual="$(sed -E 's/^(## \[1\.4\.0\] - ).*/\1DATE/' "${work}/CHANGELOG.md" | awk '/^## \[1\.4\.0\]/ { on = 1 } /^## \[1\.3\.1\]/ { on = 0 } on')"
if [[ "${actual}" != "${expected}" ]]; then
	fail "the changelog section must be generated from the commits"
	diff <(echo "${expected}") <(echo "${actual}") >&2 || true
fi
release_commit

# Rule: a breaking change is a major release, by "!" or by footer, whatever the type.
commit "fix: one more fix"
commit $'refactor(rest-api): rename a field\n\nThe old name was misleading.\n\nBREAKING CHANGE: the `when` field of GET /queue is now `scheduled_at`\nin every response.\nRefs: #50'
expect_next 2.0.0
commit "feat!: remove the old queue route"
expect_next 2.0.0-rc.1 rc
# Rule: versions come from the commits: a breaking change cannot be released as a minor version.
expect_fail "a named minor bump despite a breaking change is refused" bump minor
expect_ok "a major bump from the commits" bump
expect_version 2.0.0
grep -qxF -- '- **rest-api:** the `when` field of GET /queue is now `scheduled_at` in every response.' "${work}/CHANGELOG.md" || fail "a BREAKING CHANGE footer must be listed with its own text"
grep -qxF -- '- Remove the old queue route' "${work}/CHANGELOG.md" || fail "a breaking change marked with ! must be listed with its description"
[[ "$(grep -n -m1 '^### ' "${work}/CHANGELOG.md" | cut -d: -f2)" == "### Breaking changes" ]] || fail "breaking changes must be listed first"
release_commit

# Rule: in a pre-release, each bump lists only the commits since the previous one.
commit "feat: first feature"
expect_ok "first beta from the commits" bump beta
expect_version 2.1.0-beta.1
release_commit
[[ "$(v build-number 2> /dev/null)" == "2" ]] || fail "a beta must not restart the count: only a stable release does"
# Rule: with nothing new, the final version of a pre-release is its own version.
expect_next 2.1.0
expect_fail "no next beta without a change" bump beta
commit $'fix: a fix found in the beta\n\nDetails of the beta fix.'
expect_ok "next beta" bump beta
expect_version 2.1.0-beta.2
release_commit
commit "docs: nothing users see"
commit "fix: a last fix"
expect_ok "the final version" bump
expect_version 2.1.0
[[ "$(grep -c -e '- First feature' -e '- A fix found in the beta' -e '- A last fix' "${work}/CHANGELOG.md")" == "3" ]] || fail "the final section must hold each pre-release entry once"
grep -q 'Nothing users see' "${work}/CHANGELOG.md" && fail "a docs commit must not be listed in the changelog"
# Rule: details stay under their entry when pre-release sections are folded into the final one.
grep -A1 -e '^- A fix found in the beta\.$' "${work}/CHANGELOG.md" | grep -qx '  Details of the beta fix\.' || fail "the details of a pre-release entry must follow it in the final section"
release_commit

# Rule: a pre-release's final version is raised when the commits since call for more.
commit "fix: a patch to start a beta"
expect_ok "a beta of a patch release" bump beta
expect_version 2.1.1-beta.1
release_commit
commit "fix: another fix"
expect_next 2.1.1
expect_next 2.1.1-beta.2 beta
commit "feat: a feature during the beta"
expect_next 2.2.0
expect_next 2.2.0-beta.1 beta
expect_next 2.2.0-rc.1 rc
commit "fix!: a breaking fix during the beta"
expect_next 3.0.0
expect_ok "the raised final version" bump
expect_version 3.0.0
release_commit

# Rule: another repository and revision can be named (how CI replays a bump on a copy of the files).
copy="$(mktemp -d)"
cp -r "${work}/bin" "${work}/social-dispatch.php" "${work}/readme.txt" "${work}/package.json" "${work}/CHANGELOG.md" "${copy}/"
commit "feat: a feature after the copy was made"
got="$(SOCDIS_VERSION_REPO="${work}" SOCDIS_VERSION_REV=HEAD php "${copy}/bin/version.php" next 2> /dev/null || true)"
[[ "${got}" == "3.1.0" ]] || fail "expected the copy to read the commits of the named repository, got '${got}'"
rm -rf "${copy}"

if [[ "${failures}" -gt 0 ]]; then
	echo "version tests: ${failures} failed" >&2
	exit 1
fi
echo "version tests: all passed"
