#!/usr/bin/env bash
#
# Installs a pinned command-line tool from its GitHub release after checking
# the archive's SHA-256, so CI never runs an unverified download.
#
# Usage: .github/scripts/install-tool.sh <gitleaks|actionlint>
# The binary is placed in $RUNNER_TEMP/bin, which is added to GITHUB_PATH.
#
# @since 0.1.0

set -euo pipefail

tool="${1:?usage: install-tool.sh <gitleaks|actionlint>}"

case "${tool}" in
	gitleaks)
		version="8.30.1"
		url="https://github.com/gitleaks/gitleaks/releases/download/v${version}/gitleaks_${version}_linux_x64.tar.gz"
		sha256="551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb"
		;;
	actionlint)
		version="1.7.12"
		url="https://github.com/rhysd/actionlint/releases/download/v${version}/actionlint_${version}_linux_amd64.tar.gz"
		sha256="8aca8db96f1b94770f1b0d72b6dddcb1ebb8123cb3712530b08cc387b349a3d8"
		;;
	*)
		echo "install-tool: unknown tool ${tool}" >&2
		exit 1
		;;
esac

bin_dir="${RUNNER_TEMP:-/tmp}/bin"
archive="$(mktemp)"
mkdir -p "${bin_dir}"
curl --fail --silent --show-error --location --proto '=https' --tlsv1.2 -o "${archive}" "${url}"
echo "${sha256}  ${archive}" | sha256sum --check --quiet
tar -xzf "${archive}" -C "${bin_dir}" "${tool}"
rm -f "${archive}"
echo "${bin_dir}" >> "${GITHUB_PATH:-/dev/null}"
if [[ "${tool}" == "actionlint" ]]; then
	"${bin_dir}/${tool}" -version
else
	"${bin_dir}/${tool}" version
fi
