#!/usr/bin/env bash
#
# Runs the custom Semgrep rules: fixture tests first, then the plugin code.
#
# 1. `semgrep --test` checks every `ruleid:` line in .semgrep/tests triggers its
#    rule and every `ok:` line does not, so a rule that silently stops matching
#    fails the build.
# 2. The namespaced fixture must produce no findings (semgrep --test only pairs
#    files with the same name, so it is checked separately).
# 3. The repository is scanned with all rules; any finding fails.
#
# @package SocialDispatch\Tools
# @since   0.1.0

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${root}"

export SEMGREP_ENABLE_VERSION_CHECK=0

semgrep --test --metrics=off --config .semgrep/rules .semgrep/tests

# .semgrepignore skips .semgrep/tests for the repository scan, so this step
# names the file directly and fails if Semgrep did not scan it.
namespaced_out="$(semgrep scan --metrics=off --error --json --config .semgrep/rules/socdis-prefix.yml .semgrep/tests/namespaced/socdis-prefix.php)"
jq -e '(.paths.scanned | length) == 1 and (.results | length) == 0' <<<"${namespaced_out}" > /dev/null \
	|| { echo "semgrep: namespaced prefix fixture was not scanned or produced findings" >&2; exit 1; }

semgrep scan --metrics=off --error --config .semgrep/rules .
