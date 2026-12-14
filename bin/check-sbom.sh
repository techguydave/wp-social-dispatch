#!/usr/bin/env bash
#
# Fails unless a CycloneDX SBOM lists every Composer package bundled in the
# plugin, so a release can never ship with an empty or partial SBOM.
#
# Usage: bin/check-sbom.sh <sbom.cdx.json> <plugin directory>
#
# @package SocialDispatch\Tools
# @since   0.1.1

set -euo pipefail

sbom="${1:?usage: bin/check-sbom.sh <sbom.cdx.json> <plugin directory>}"
plugin_dir="${2:?usage: bin/check-sbom.sh <sbom.cdx.json> <plugin directory>}"
installed="${plugin_dir}/vendor/composer/installed.json"

test -f "${installed}" || { echo "No ${installed}: the ZIP has no Composer metadata" >&2; exit 1; }

expected_names="$(jq -r '.packages[].name' "${installed}" | sort -u)"
actual_names="$(jq -r '.components[]? | select((.purl // "") | startswith("pkg:composer/")) | .name' "${sbom}" | sort -u)"

if [ -z "${expected_names}" ]; then
	echo "installed.json lists no packages; expected at least Action Scheduler" >&2
	exit 1
fi

missing="$(comm -23 <(printf '%s\n' "${expected_names}") <(printf '%s\n' "${actual_names}"))"
if [ -n "${missing}" ]; then
	echo "The SBOM is missing bundled Composer packages:" >&2
	printf '  %s\n' "${missing}" >&2
	exit 1
fi

echo "The SBOM lists every bundled Composer package:"
jq -r '.packages[] | "  \(.name) \(.version)"' "${installed}"
