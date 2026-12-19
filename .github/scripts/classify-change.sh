#!/usr/bin/env bash
#
# Decides whether a pull request needs the checks that start WordPress
# (integration, end-to-end, Plugin Check). They are skipped only when the
# change cannot alter how the plugin behaves:
#
#   Rule: a change to documentation alone (Markdown files, docs/, LICENSE)
#         needs no WordPress run.
#   Rule: a version bump needs no WordPress run, but only when the versioned
#         files are byte-for-byte what the base commit's own bin/version.php
#         writes for that version, and package-lock.json differs only in
#         its own two copies of the version. A file name is never trusted
#         by itself, because social-dispatch.php is also the plugin's entry
#         point.
#   Rule: anything else, and any doubt, gets the full run.
#
# Usage: .github/scripts/classify-change.sh <base-commit> <head-commit>
# Prints `wordpress=true` or `wordpress=false` on STDOUT (the reasons go to
# STDERR), ready to append to $GITHUB_OUTPUT. Both commits must be present in
# the local repository, with the history back to the last version bump (in a
# shallow clone a version bump gets the full run). Nothing from the head commit
# is executed.
#
# @since 0.2.0

set -euo pipefail

base="${1:?usage: classify-change.sh <base-commit> <head-commit>}"
head="${2:?usage: classify-change.sh <base-commit> <head-commit>}"

# The files bin/version.php rewrites, apart from CHANGELOG.md, which counts
# as documentation.
versioned=( social-dispatch.php readme.txt package.json )

full() {
	echo "classify-change: full run: $1" >&2
	echo "wordpress=true"
	exit 0
}

light() {
	echo "classify-change: light run: $1" >&2
	echo "wordpress=false"
	exit 0
}

is_docs() {
	case "$1" in
		*.md | docs/* | LICENSE) return 0 ;;
		*) return 1 ;;
	esac
}

is_versioned() {
	local candidate
	for candidate in "${versioned[@]}"; do
		[[ "$1" == "${candidate}" ]] && return 0
	done
	return 1
}

changed="$(git diff --name-only --no-renames "${base}" "${head}")" || full "the commits could not be compared"
[[ -n "${changed}" ]] || full "no changed files were found"

bumped=()
while IFS= read -r file; do
	if is_docs "${file}"; then
		continue
	fi
	if is_versioned "${file}" || [[ "${file}" == "package-lock.json" ]]; then
		bumped+=( "${file}" )
		continue
	fi
	full "${file} is neither documentation nor a versioned file"
done <<< "${changed}"

if [[ "${#bumped[@]}" -eq 0 ]]; then
	light "only documentation changed"
fi

# Read the new version as text; the head commit's code is not run.
new_version="$(git show "${head}:social-dispatch.php" | sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([0-9A-Za-z.-]\{1,\}\)[[:space:]]*$/\1/p' | head -n 1)"
[[ -n "${new_version}" ]] || full "the new version could not be read"

# Replay the bump on a copy of the base commit's files, with the base commit's script.
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT
mkdir "${work}/bin"
git show "${base}:bin/version.php" > "${work}/bin/version.php" || full "the base commit has no bin/version.php"
# bin/version.php loads this file since 1.3.1; an older base commit has none and needs none.
git show "${base}:bin/conventional-commits.php" > "${work}/bin/conventional-commits.php" 2> /dev/null || rm -f "${work}/bin/conventional-commits.php"
for file in "${versioned[@]}" CHANGELOG.md; do
	git show "${base}:${file}" > "${work}/${file}" || full "the base commit has no ${file}"
done

# The copy is not a Git repository, so the script is told where to read the
# commits since the last bump: this repository, up to the base commit. The
# version comes from the commits, so the bump is replayed the way it was made:
# with no argument, or as a beta or a release candidate, whichever leads to the
# new version. (A base commit's script from before 2.1.1 also accepts the
# number, but it is never asked for one.)
replay() {
	SOCDIS_VERSION_REPO="$(git rev-parse --show-toplevel)" SOCDIS_VERSION_REV="${base}" \
		php "${work}/bin/version.php" "$@"
}
asked=""
for kind in "" beta rc; do
	if [[ "$(replay next ${kind:+"${kind}"} 2> /dev/null)" == "${new_version}" ]]; then
		asked="${kind:-none}"
		break
	fi
done
[[ -n "${asked}" ]] || full "the commits since the last bump do not lead to ${new_version}"
[[ "${asked}" == "none" ]] && asked=""
replay bump ${asked:+"${asked}"} > /dev/null 2>&1 || full "the base commit's bin/version.php refused to bump to ${new_version}"

for file in "${versioned[@]}"; do
	if ! git show "${head}:${file}" | cmp --silent - "${work}/${file}"; then
		full "${file} differs from what bin/version.php writes for ${new_version}"
	fi
done

# npm repeats the package's version in the lock file. Compare the two files as
# JSON, so the check does not depend on how npm formats them.
if [[ " ${bumped[*]} " == *" package-lock.json "* ]]; then
	# $v is a jq variable, not a shell one.
	# shellcheck disable=SC2016
	lock_filter='.version = $v | .packages[""].version = $v'
	if ! cmp --silent \
		<(git show "${base}:package-lock.json" | jq --sort-keys --arg v "${new_version}" "${lock_filter}") \
		<(git show "${head}:package-lock.json" | jq --sort-keys .); then
		full "package-lock.json changed in more than its version"
	fi
fi

light "a version bump to ${new_version} and documentation only"
