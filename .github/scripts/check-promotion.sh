#!/usr/bin/env bash
#
# Decides whether a pull request may merge into `main`. `main` holds stable
# releases only, so the one pull request it accepts is the promotion of `dev`:
#
#   Rule: the pull request's branch is `dev` of this repository, nothing else.
#   Rule: merging it leaves `main` with exactly the files of `dev`, so `main`
#         never holds anything the pull requests into `dev` did not test.
#   Rule: the version it brings is a stable release (X.Y.Z). Betas and
#         release candidates are released from `dev`.
#   Rule: that version has no tag yet, so the merge publishes a release and
#         `main` only ever moves from one release to the next.
#
# Usage: .github/scripts/check-promotion.sh <merge-commit>
# Needs HEAD_REF (the pull request's branch), HEAD_REPO and REPO (owner/name of
# the branch's repository and of this one) and GH_TOKEN (to look up the tag).
# <merge-commit> is the pull request's merge commit: first parent `main`,
# second parent the branch. Prints `wordpress=false` on STDOUT for
# $GITHUB_OUTPUT: the files were tested when they reached `dev`, so the jobs
# that start WordPress are not repeated. Fails with the reason on STDERR when a
# rule is broken. Nothing from the pull request is executed.
#
# @since 0.2.0

set -euo pipefail

merge="${1:?usage: check-promotion.sh <merge-commit>}"
: "${HEAD_REF:?HEAD_REF is not set}" "${HEAD_REPO:?HEAD_REPO is not set}" "${REPO:?REPO is not set}"

refuse() {
	echo "check-promotion: $1" >&2
	echo "check-promotion: main only accepts a pull request from dev that brings an unreleased stable version (docs/DEVELOPMENT.md)." >&2
	exit 1
}

[[ "${HEAD_REPO}" == "${REPO}" && "${HEAD_REF}" == "dev" ]] \
	|| refuse "this pull request comes from ${HEAD_REPO}:${HEAD_REF}, not from dev. Open it against dev instead."

merged_tree="$(git rev-parse --verify --quiet "${merge}^{tree}")" || refuse "the merge commit could not be read"
dev_tree="$(git rev-parse --verify --quiet "${merge}^2^{tree}")" || refuse "the merge commit has no second parent"
[[ "${merged_tree}" == "${dev_tree}" ]] \
	|| refuse "main holds changes that dev does not have, so the merge would not be a copy of dev"

# Read the version as text; the pull request's code is not run.
version="$(git show "${merge}:social-dispatch.php" | sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([0-9A-Za-z.-]\{1,\}\)[[:space:]]*$/\1/p' | head -n 1)"
[[ "${version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
	|| refuse "version '${version}' is not a stable release. Bump dev to the stable version first."

# 404 means the tag does not exist; any other failure must not pass for it.
if lookup="$(gh api "repos/${REPO}/git/ref/tags/v${version}" 2>&1)"; then
	refuse "v${version} is already released. Bump the version on dev first."
elif [[ "${lookup}" != *"HTTP 404"* ]]; then
	refuse "the tag v${version} could not be looked up: ${lookup}"
fi

echo "check-promotion: dev may be promoted to main as ${version}" >&2
echo "wordpress=false"
