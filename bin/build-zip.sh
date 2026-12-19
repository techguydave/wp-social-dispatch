#!/usr/bin/env bash
#
# Builds the installable plugin ZIP.
#
# Copies the repository minus .distignore into a staging folder, installs
# production Composer dependencies exactly as locked, checks that nothing
# from the development tree slipped in, and zips the result with a top-level
# social-dispatch/ folder.
#
# Usage:
#   bin/build-zip.sh                 # release build: version from the plugin header
#   bin/build-zip.sh --dev <run> <sha> [<pull request number> <build>]
#                                    # CI build: stamps <next>-dev.<run>.g<sha>, or
#                                    # <next>-dev.<run>.pr<number>.<build>.g<sha>
#                                    # for a pull request's build (CI passes the
#                                    # commits on dev since the last stable
#                                    # release, bin/version.php build-number, as <run>
#                                    # and the pull request's own build count as
#                                    # <build>), where
#                                    # <next> is the version after the header's
#                                    # (bin/version.php dev-base), so a test artefact
#                                    # can never pass for a release and WordPress
#                                    # ranks it above the current release
#
# Run `npm run build` first; the script refuses to package without built assets.
#
# @package SocialDispatch\Tools
# @since   0.1.0

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
slug="social-dispatch"
stage_root="${root}/dist/stage"
stage="${stage_root}/${slug}"

version="$(php "${root}/bin/version.php" current)"
if [[ "${1:-}" == "--dev" ]]; then
	run="${2:?missing run number}"
	sha="${3:?missing commit sha}"
	[[ "${run}" =~ ^[0-9]+$ ]] || { echo "build-zip: run number must be digits" >&2; exit 1; }
	[[ "${sha}" =~ ^[0-9a-f]{7,40}$ ]] || { echo "build-zip: sha must be hex" >&2; exit 1; }
	# Not SemVer build metadata (+sha): WordPress allows only letters, digits,
	# dots and hyphens in a Version header. The "g" keeps the identifier
	# alphanumeric, so a hash made only of digits stays valid SemVer.
	# Stamped as a build of the next version, not the current one: PHP's
	# version_compare() ranks X.Y.Z-dev below X.Y.Z, so WordPress would call an
	# upload over the current release a downgrade.
	# A pull request's build names the pull request, so the Plugins screen
	# shows which one is installed, and counts that pull request's builds:
	# version_compare() orders two hashes by their characters, not by when they
	# were made, so without the count a newer build of the same pull request
	# could rank below an older one.
	pr="${4:-}"
	build="${5:-}"
	[[ -z "${pr}" || "${pr}" =~ ^[0-9]+$ ]] || { echo "build-zip: pull request number must be digits" >&2; exit 1; }
	[[ -z "${pr}" || "${build}" =~ ^[1-9][0-9]*$ ]] || { echo "build-zip: a pull request's build count must be a number from 1" >&2; exit 1; }
	[[ -n "${pr}" || -z "${build}" ]] || { echo "build-zip: a build count needs a pull request number" >&2; exit 1; }
	version="$(php "${root}/bin/version.php" dev-base)-dev.${run}${pr:+.pr${pr}.${build}}.g${sha:0:7}"
fi

for built in build/index.js build/index.asset.php; do
	[[ -f "${root}/${built}" ]] || { echo "build-zip: ${built} missing; run npm run build" >&2; exit 1; }
done

rm -rf "${stage_root}"
mkdir -p "${stage}"
rsync -a --prune-empty-dirs --exclude-from="${root}/.distignore" "${root}/" "${stage}/"

# Production dependencies only, exactly as locked; Composer's autoloader is
# optimised because the plugin never adds classes at runtime. composer.json
# stays in the package so the vendor/ directory's origin is documented.
cp "${root}/composer.json" "${root}/composer.lock" "${stage}/"
composer install --working-dir="${stage}" --no-dev --no-interaction --no-progress \
	--prefer-dist --optimize-autoloader --classmap-authoritative --quiet
rm "${stage}/composer.lock"

if [[ "${version}" == *-dev.* ]]; then
	# Stamp the staged copy only; the repository keeps its release version.
	sed -i -E "s/^( \* Version:[[:space:]]+).*/\1${version}/" "${stage}/social-dispatch.php"
	sed -i -E "s/^const SOCDIS_VERSION = '[^']+';/const SOCDIS_VERSION = '${version}';/" "${stage}/social-dispatch.php"
	sed -i -E "s/^(Stable tag:[[:space:]]+).*/\1${version}/" "${stage}/readme.txt"
fi

# Anything matching these is development-only and must never ship.
forbidden="$(cd "${stage}" && find . \( \
	-name '.*' -o -name '*.map' -o -name 'phpunit*.xml*' -o -name 'composer.lock' \
	-o -name 'package.json' -o -name 'package-lock.json' -o -name '*.neon*' \
	-o -name 'psalm*.xml' -o -name 'infection.json5' -o -name '.env' \
	-o -path './tests' -o -path './node_modules' -o -path './assets/src' \
	-o -path './vendor/bin' -o -path './tools' -o -path './bin' -o -path './docs' \
	\) ! -path . -print | sort)"
# Composer's own metadata inside vendor/ is required by its autoloader.
forbidden="$(grep -v -E '^\./vendor/composer/' <<<"${forbidden}" || true)"
# Action Scheduler ships its own dotfiles and test scaffolding; strip them.
if [[ -n "${forbidden}" ]]; then
	while IFS= read -r path; do
		if [[ "${path}" == ./vendor/woocommerce/action-scheduler/* ]]; then
			rm -rf "${stage:?}/${path#./}"
		fi
	done <<<"${forbidden}"
	forbidden="$(grep -v -E '^\./vendor/woocommerce/action-scheduler/' <<<"${forbidden}" || true)"
fi
if [[ -n "${forbidden}" ]]; then
	echo "build-zip: development files in the package:" >&2
	echo "${forbidden}" >&2
	exit 1
fi

zip_name="${slug}-${version}.zip"
mkdir -p "${root}/dist"
rm -f "${root}/dist/${zip_name}"
(cd "${stage_root}" && zip -qrX "${root}/dist/${zip_name}" "${slug}")

echo "${root}/dist/${zip_name}"
