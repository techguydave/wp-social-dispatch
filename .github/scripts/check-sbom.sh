#!/usr/bin/env bash
#
# Fails unless a CycloneDX SBOM lists every production Composer package that
# composer.lock pins, by name and exact version. Guards against an empty or
# partial release SBOM, as v0.1.0 shipped one with no components.
#
# Usage: .github/scripts/check-sbom.sh <sbom.cdx.json> <composer.lock>
#
# @since 0.1.1

set -euo pipefail

sbom="${1:?usage: check-sbom.sh <sbom.cdx.json> <composer.lock>}"
lock="${2:?usage: check-sbom.sh <sbom.cdx.json> <composer.lock>}"

# Syft writes Composer packages as group "vendor", name "package"; older
# versions wrote the whole "vendor/package" as the name. Accept both.
listed="$(jq -r '.components[]? | select(.version != null)
	| (if (.group // "") != "" then "\(.group)/\(.name)" else .name end) + "@" + .version' "${sbom}" | sort -u)"
expected="$(jq -r '.packages[] | "\(.name)@\(.version | ltrimstr("v"))"' "${lock}" | sort -u)"

if [[ -z "${expected}" ]]; then
	echo "check-sbom: ${lock} has no production packages; nothing to check" >&2
	exit 0
fi

missing="$(comm -23 <(echo "${expected}") <(echo "${listed}"))"
if [[ -n "${missing}" ]]; then
	echo "check-sbom: ${sbom} is missing these bundled packages:" >&2
	echo "${missing}" >&2
	exit 1
fi
echo "check-sbom: all $(wc -l <<<"${expected}") bundled Composer packages are in the SBOM:"
echo "${expected}"
