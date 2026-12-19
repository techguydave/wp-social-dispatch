#!/usr/bin/env bash
#
# Installs a pinned command-line tool from its GitHub release after checking
# the download's SHA-256, so CI never runs an unverified download. Bump a
# version and its checksum together.
#
# Usage: .github/scripts/install-tool.sh <gitleaks|actionlint|wp>
# The binary is placed in $RUNNER_TEMP/bin, which is added to GITHUB_PATH.
#
# @since 0.1.0

set -euo pipefail

tool="${1:?usage: install-tool.sh <gitleaks|actionlint|wp>}"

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
	# WP-CLI ships as one PHP archive, not a tarball. The checksum is the one
	# the release publishes beside it (wp-cli-<version>.phar.sha256).
	wp)
		version="3.0.1"
		url="https://github.com/wp-cli/wp-cli/releases/download/v${version}/wp-cli-${version}.phar"
		sha256="9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161"
		;;
	*)
		echo "install-tool: unknown tool ${tool}" >&2
		exit 1
		;;
esac

bin_dir="${RUNNER_TEMP:-/tmp}/bin"
download="$(mktemp)"
mkdir -p "${bin_dir}"
curl --fail --silent --show-error --location --retry 3 --proto '=https' --tlsv1.2 -o "${download}" "${url}"
echo "${sha256}  ${download}" | sha256sum --check --strict --quiet
case "${url}" in
	*.tar.gz)
		tar -xzf "${download}" -C "${bin_dir}" "${tool}"
		rm -f "${download}"
		;;
	*)
		mv "${download}" "${bin_dir}/${tool}"
		;;
esac
chmod +x "${bin_dir}/${tool}"
echo "${bin_dir}" >> "${GITHUB_PATH:-/dev/null}"
case "${tool}" in
	actionlint) "${bin_dir}/${tool}" -version ;;
	wp) "${bin_dir}/${tool}" --version ;;
	*) "${bin_dir}/${tool}" version ;;
esac
