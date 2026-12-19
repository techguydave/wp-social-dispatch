# CI/CD

This page explains what each workflow checks, how to run the same checks
locally, and which checks GitHub only runs on public repositories.

All workflows follow the same rules:

- every third-party action is pinned to a full commit SHA, with the version in a comment;
- top-level `permissions: contents: read`, and any extra permission is added on the job that needs it, with a comment saying why;
- `step-security/harden-runner` runs first in every job, in audit mode;
- no `pull_request_target`, and checkouts use `persist-credentials: false`;
- no secrets are used by any job that runs on pull requests, so fork pull requests never see one;
- the release job uses no dependency caches.

Dependabot (`.github/dependabot.yml`) proposes weekly updates for Composer
(the plugin, `tools/psalm` and `tools/infection`), npm and GitHub Actions,
under `build(deps):` and `ci(deps):` titles. Pinned tool downloads
in `.github/scripts/install-tool.sh` (gitleaks, actionlint) are updated by hand,
together with their SHA-256.

`overrides` in `package.json` lift a transitive npm package past a security
advisory when the package that pulls it in has no release that does. All of
them are build and test tools; none reaches the plugin's ZIP, which ships no
`node_modules`. Remove an entry once its parent requires a fixed version.

| Override | Pulled in by | Advisory |
|---|---|---|
| `ws` 8.23.2 | `@wp-playground/cli` and `puppeteer-core` | added in #11 |
| `qs` 6.17.2 | `express` 4 in `@wp-playground/cli` (`@wordpress/env`) | GHSA-6pq8-jhm2-2vcw |
| `katex` 0.19.1 | `micromark-extension-math` (`markdownlint`, `@wordpress/scripts`) | GHSA-238p-pmpm-9mq7 |
| `css-what` 8.1.0 | `svgo` 3 and `css-select` 5 (`@svgr/webpack`, `@wordpress/scripts`) | GHSA-4x64-245j-54h4 |
| `js-yaml` 5.6.1, `minimatch` 11.0.19, `smol-toml` 1.9.1 under `markdownlint-cli` | `@wordpress/scripts` | GHSA-r3ph-w7gj-g6xm, GHSA-c859-jr93-m5j4, GHSA-g3hv-75wg-m249, GHSA-r4xh-jqrq-34v2 |
| `glob` 14.0.6 under `rimraf` | `@wordpress/env` | GHSA-c6wh-w8c3-cv3g |

`glob` 7 under `npm-packlist` 3 (`wp-scripts plugin-zip`, which this project
does not use) is left: glob 8 and later dropped the callback API it calls,
and it passes no `ignore` pattern, which the advisory needs.

## Branches

| Branch | What lands there | What it produces |
|---|---|---|
| `dev` (default) | Every pull request: features, fixes, documentation and version bumps. Squash merges only | A development build for every merge; a beta or release candidate when a bump to one is merged |
| `main` | Only a pull request from `dev` that brings a new stable version, as a merge commit | The stable release |

`main` therefore always equals the last stable release.

## Workflows

### `ci.yml`: every pull request, nightly, and on demand

There is no run on pushes to `dev` or `main`. The ruleset for `dev` merges a
pull request only when it is up to date with `dev` and green, so the merged
commit holds exactly the files the pull request's run tested; a second run
would repeat it. `main` only receives copies of `dev` (see "Branches" below).

The first job, **Plan the run**, decides how much the run needs:

- A pull request tests the oldest and newest supported PHP (8.2 and 8.5) on
  WordPress 7.2, the minimum supported version. The nightly and manual runs
  test PHP 8.2, 8.3, 8.4 and 8.5 on WordPress 7.2 and trunk.
- A pull request that changes only documentation (Markdown files, `docs/`,
  `LICENSE`) or only the version skips the jobs that start WordPress:
  integration, end-to-end and Plugin Check. Everything else still
  runs. `.github/scripts/classify-change.sh` makes the decision. It does not
  trust file names for a version bump: it replays the bump with the base
  commit's `bin/version.php` and requires the versioned files to match byte
  for byte, and `package-lock.json` to differ only in its version. The replay
  reads the commits since the last bump, so this job fetches the whole history.

- A pull request into `main` must be the promotion of `dev`.
  `.github/scripts/check-promotion.sh` fails the run unless the branch is
  `dev`, the merge leaves `main` with exactly the files of `dev`, and the
  version is a stable one with no tag yet. The jobs that start WordPress are
  skipped, because those files were tested on their way into `dev`.

The last job, **CI passed**, is the only check the rulesets require. It
succeeds when every other job succeeded, or was skipped for a reason above.

Every pull request also gets its own build. The **Package** job uploads the
ZIP as `social-dispatch-X.Y.Z-dev.<n>.pr<number>.<build>.g<sha>.zip` (kept 14 days;
`<n>` is the number of the development build of the `dev` commit it was merged onto, so WordPress
ranks the build above that development build and below the next one;
`<build>` counts the pull request's CI runs, 1 for the first, so a later build
of the same pull request always ranks above an earlier one),
and the **Link the build on the pull request** job posts one comment with the
download link and rewrites it on every new run. It is a development build, so
the mock platform is on and the pull request can be installed and reviewed on
a test site before it is merged. That job is not part of **CI passed**.
Once **CI passed** passes, **Send the build to the site** installs the build
on the site through Dispatch Dev Uploader (`send-build.yml` below); it is not
part of **CI passed** either.

Lint, PHPStan, unit tests and the release build run on PHP 8.2, the plugin's
minimum, so newer-only syntax or functions fail early. Psalm runs on PHP 8.4
because Psalm itself needs 8.3.16 or later.

| Job | What it runs | What it protects |
|---|---|---|
| Conventional Commits | `bin/conventional-commits.php` on the pull request's title (read from GitHub when the job runs, so a re-run sees a corrected title) and on each of its commits, merge commits left out. A promotion into `main` has only its title checked. Does nothing in nightly and manual runs | Every commit that reaches `dev` is a [Conventional Commit](https://www.conventionalcommits.org/en/v1.0.0/), which `bin/version.php` needs to work out the next version and the changelog (docs/DEVELOPMENT.md, "Commit messages") |
| Lint and version check | `php -l`, `composer validate --strict`, PHPCS (WordPress, WordPress-Docs, PHPCompatibilityWP for PHP 8.2+), `bin/check-docblocks.php` (every PHP file, class, method, function, property, constant and enum case has a docblock with `@since`, which PHPCS does not check), `bin/version.php check`, `bin/test-version.sh` (which also tests the commit message rules), ESLint (with required JSDoc), Stylelint, `npm run build` | Coding and documentation standards; the version is valid SemVer and matches everywhere; the bump script still handles the beta, release-candidate and final path |
| PHPStan | PHPStan at `level: max` with WordPress stubs | Type errors and wrong WordPress API use |
| Psalm taint analysis | Psalm 7 taint analysis of the plugin, then of `tests/taint-canary` | User input reaching SQL, HTML, redirects, headers or outbound HTTP. The canary must still be detected, so a broken Psalm setup cannot pass silently |
| Semgrep | `bin/semgrep-check.sh` (custom rules, each with fixtures that must and must not match), then the registry rule packs `p/php` and `p/javascript` | Project rules: `$wpdb->prepare()`, REST `permission_callback`, nonce and capability checks in handlers, escaped output, HTTP only through the wrapper, no `unserialize`, `eval` or shell calls, the `socdis_` prefix |
| Unit tests, coverage and mutation testing | PHPUnit unit suite with PCOV coverage; `bin/check-coverage.php` (at least 98% line coverage for `src/Permissions` and `src/Workflow`); Infection on PHP 8.4 (MSI at least 97%, covered-code MSI at least 97%) | Permission and state-machine rules are tested, and the tests fail when the code is changed |
| Integration and security | PHPUnit integration and security suites on the runner's own PHP and MySQL, against a WordPress checkout and test library fetched by `bin/install-wp-tests.sh` (no Docker, which keeps a cell under a minute). Since 2.0.1 each cell runs the suites twice: on a single site, and with WordPress installed as a network of sites (`WP_MULTISITE=1`), where tables and grants are per site and the tests about a user who is taken off a site run (they are skipped on a single site). The matrix is described above. Trunk is allowed to fail | Behaviour inside real WordPress, including access-control tests, on a single site and on a network |
| End-to-end | Playwright against one WordPress site on the runner's own PHP and MySQL, without Docker: `.github/scripts/start-e2e-site.sh` fetches WordPress 7.2 from the same branch wp-env uses, installs it with WP-CLI (pinned and checksummed by `.github/scripts/install-tool.sh`), links the plugin, the e2e must-use plugins and the loud test theme (`tests/e2e/loud-theme`, installed but not active) in as `.wp-env.test.json` does, and serves it with PHP's built-in server. The administrator's password is made for each run and masked. Starting wp-env took about 70 seconds; this takes about 10. Playwright splits the spec files over three jobs (`--shard`), each with its own site, so a spec never relies on another (each adds its own account and users); the gate reads all three. Mail is never sent: `tests/e2e/mu-plugins/socdis-e2e-mail.php` keeps it in `wp-content/socdis-e2e-mail.jsonl`, which administrators read through `GET /socdis-e2e/v1/mail`, and which is uploaded with the artefacts when a job fails. Locally, `npm run test:e2e` still starts wp-env | The admin UI works for administrators and is refused to others; an account can be added and granted in the permissions matrix; a social post can be written in the composer, shared, scheduled for a chosen time, submitted and approved, and bulk-changed in the list; ticking and unticking an account adds and removes its draft; a post is shared from the block editor's sidebar, from the composer over it and in the step after publishing, and an event from the box of a classic edit screen; a submission emails the account's approvers and not its author; with a theme that styles the editor loudly, a post's canvas takes the theme's styles while the sidebar and the composer over it follow WordPress's own panels and the composer page takes none |
| Package | Builds the ZIP stamped `X.Y.Z-dev.<n>.pr<number>.<build>.g<sha>` (`<n>` is the number of the development build of the `dev` commit it was merged onto, counted with `bin/version.php build-number HEAD^1`; `<build>` is this run's place among the pull request's CI runs, counted from the earlier runs of its branch through the Actions API, so a re-run keeps its number and a cancelled run leaves a gap; no `pr` part in nightly and manual runs), runs gitleaks on its contents, writes and checks its SBOM, and uploads it, with the unpacked plugin kept for one day for Plugin Check | Nothing from the development tree or no secret ships; the SBOM lists every bundled package |
| Plugin Check | WordPress's Plugin Check action on the files the Package job built, in a job of its own so the build link does not wait for it. A `.wp-env.override.json` keeps the action's wp-env to one site (its second site for tests took about half a minute and was never used). Skipped with the other WordPress jobs | WordPress.org plugin checks pass |
| Dependency audit and licences | `composer audit` (plugin and Psalm tool), `npm audit --audit-level=high`, `bin/check-licenses.php` | No known-vulnerable dependency; shipped dependencies are GPL-compatible |
| Secret scan | First a canary: each of the project's own rules in `.gitleaks.toml` (`SOCDIS_ENCRYPTION_KEY`, Bluesky app passwords, Discord webhook URLs) is shown a random secret of its shape, made at run time outside the checkout, and must flag it. Then gitleaks on the pull request's commits and on the full history of `HEAD` (only `HEAD`: every fetched branch would let one pull request's branch fail another's run) | No credential is committed, and an edit to a rule cannot quietly stop it matching |
| Workflow security | actionlint (with shellcheck), zizmor in its strictest (`pedantic`) persona | Workflow mistakes and insecure workflow patterns |

### `pr-title.yml`: a pull request is opened, retitled or updated

One short job, **PR title**, that checks the title is a Conventional Commit.
CI checks it as well, but CI does not start again when only the title is
edited, so a title changed after a green run would go unchecked without this
workflow. It runs `bin/conventional-commits.php` from the base branch, not
from the pull request, so a pull request cannot change the rule its own title
is checked by. It is not part of **CI passed**; the rulesets for `dev` and
`main` require `PR title` beside it.

### `dev-build.yml`: pushes to `dev`

Builds the plugin ZIP from the merged commit, stamped
`X.Y.Z-dev.<n>.g<sha>`, where `<n>` is the number of commits on `dev` since the last stable release (`bin/version.php build-number`; the checkout fetches the whole history for it), and uploads it as a workflow artifact (kept 30 days,
never a GitHub Release); packages' install scripts do not run (`npm ci
--ignore-scripts`), as in CI and the release. `X.Y.Z` is the version after the
one on `dev` (the next patch, beta or release candidate), so WordPress treats
the build as newer than the current release and older than the next. The `-dev.` stamp turns the mock platform on, so the
build can be tried on a site whose `wp-config.php` cannot be edited
(docs/DEVELOPMENT.md). It repeats no checks: the pull request's CI run already
tested the same files, so this is one short job. Then it installs the build on
the site through Dispatch Dev Uploader (`send-build.yml` below).

### `codeql.yml`: pushes, pull requests, weekly

CodeQL for JavaScript and for GitHub Actions workflows. CodeQL has no PHP
support, so PHP security analysis comes from Psalm taint analysis and Semgrep.

### `dependency-review.yml`: pull requests

Blocks pull requests that add runtime dependencies with high-severity
vulnerabilities or licences outside the allowlist.

### `scorecard.yml`: weekly and on pushes to `dev`

OpenSSF Scorecard, with results published to code scanning.

### `nightly.yml`: nightly

An OWASP ZAP baseline (passive) scan of the plugin's admin page while logged in
as an administrator. `tests/zap/auth-cookie.php` creates a session, and
`tests/zap/keep-session.php` stops the spider from logging itself out. The scan
reports without failing for now, and the report is kept as the `zap-baseline`
artefact. Phase 8 (hardening) turns failures on once the rules are tuned.

The full CI pipeline also runs nightly, from the schedule in `ci.yml`, to
catch WordPress trunk changes and dependency drift.

### `release.yml`: a version bump on `dev` or `main`, a release tag, or run by hand

The branch decides what is released: `dev` publishes betas and release
candidates, `main` publishes stable releases. It starts in three ways:

- **A version bump is merged.** Every push to `dev` or `main` that changes
  `social-dispatch.php` starts a run. Its first job compares the version in
  the plugin header with the existing tags. On `dev`, a beta or release
  candidate with no tag is released; a stable version is left alone, because
  it is released when `dev` is promoted to `main`. On `main`, a stable version
  with no tag is released. Anything else ends there without building. This is
  the normal path, so merging the pull request is the decision to release.
- **Actions > Release > Run workflow** on `dev` or `main`, to retry a release
  that failed. It refuses to run from another branch, when the version's tag
  already exists, or when the version is not that branch's to release.
- **A pushed release tag** (`vX.Y.Z`, `vX.Y.Z-beta.N`, `vX.Y.Z-rc.N`).

From a branch it releases the version in the plugin header and creates the tag
itself, on the commit it built.

1. Checks that the tag equals the plugin version, that a pre-release suffix is
   `-beta.N` or `-rc.N`, that the version is greater than every existing
   release tag, and that `CHANGELOG.md` has a section for it with content.
2. Builds the ZIP from the tagged commit (`bin/build-zip.sh`), then runs gitleaks
   on its contents. Packages' install scripts do not run (`npm ci
   --ignore-scripts`), exactly as the Package job builds each pull request's
   ZIP, so no dependency can change what ships while it is installed.
3. Writes a CycloneDX SBOM (settings in `.github/syft.yaml`) and fails unless
   it lists every Composer package in the ZIP (`bin/check-sbom.sh`; the CI
   package job runs the same check on every pull request). Then writes
   SHA-256 checksums.
4. Attests build provenance for the ZIP.
5. Signs the ZIP for Dispatch Dev Uploader when the repository has the
   `DDUP_SIGNING_KEY` secret (see below). A signature that fails does not hold
   the release back.
6. Creates the GitHub Release with the changelog section as notes, and the
   signature as a `.sig` asset when there is one.
7. Sends the signed ZIP to the site and activates it there, when the
   repository has the site secrets (see below).

#### Sending a release to a site (Dispatch Dev Uploader)

Dispatch Dev Uploader is a separate plugin on the site that installs a ZIP of
one of the Dispatch plugins through one REST route, only when the ZIP is signed
with the key set on the site for that plugin. Nothing here runs until the
secrets are set, so a repository without them releases exactly as before.

| Setting (Settings > Secrets and variables > Actions) | Kind | What it is |
|---|---|---|
| `DDUP_SIGNING_KEY` | Secret | The base64 secret key from the uploader's `keygen.php`. Its public key goes on the site under Tools > Dispatch Dev Uploader |
| `DDUP_SITE_URL` | Secret | The site's address, `https://` only |
| `DDUP_SITE_USER` | Secret | A user who may install, update and activate plugins |
| `DDUP_SITE_PASSWORD` | Secret | An Application Password of that user |
| `DDUP_DEPLOY` | Variable | `stable` keeps betas and release candidates off the site; anything else, or no variable, sends every release |

- The secret key reaches one job only, `sign`, which installs nothing and
  runs no code from the repository or a package registry. The signature covers
  the slug and the ZIP's SHA-256, so it cannot be used for another plugin or
  another ZIP.
- The `deploy` job runs after the release is published. If the site refuses
  (a wrong password, a key that does not match), the job fails with the site's
  answer and the release stays published: fix the cause and re-run that job.
  If the site already holds a newer dev or PR build, the job passes with a
  warning and the release is not installed: turn on "Allow older versions" on
  the site and re-run it to install it anyway.
- Pull request builds go to the same site with the same settings:
  `send-build.yml` below. Builds of `dev` are never sent.

Beta and release-candidate tags (for example `v0.2.0-beta.1`, `v1.0.0-rc.1`)
go through exactly the same steps and ship the same assets (ZIP, SBOM,
checksums). The only difference is the last step: the release is marked as a
pre-release, so GitHub does not show it as "Latest" and
`releases/latest` keeps pointing at the last final release.
`docs/DEVELOPMENT.md` has the steps for cutting one.

### `send-build.yml`: called by `ci.yml`

Installs each build of a pull request from a branch of this repository on the
site through Dispatch Dev Uploader, with the settings
of the table above. It does nothing until those are set.

- Only pull request builds, betas and stable releases go to the site; builds
  of `dev` (`dev-build.yml`) never do (Dave's rule, 2026-12-19). `ci.yml`
  calls it (job "Send the build to the site") once "CI passed" has passed, so a build
  that fails a check never goes out. That job is not part of "CI passed": a
  site that is down does not block a merge. Pull requests from forks get no
  secrets and are never sent; Dependabot's runs get no Actions secrets either,
  so its builds are not signed.
- `check` downloads the ZIP the calling run uploaded and checks that it is
  `social-dispatch-X.Y.Z-dev.….zip`, that every file is in `social-dispatch/`
  and that the plugin header carries the same build stamp, so this path can
  never sign something that passes for a release. `sign` (the only job with
  the key, as in `release.yml`) signs that file, and `send` installs it.
- One send runs at a time across the repository; a newer build waiting
  replaces an older one waiting.
- The uploader (0.2.0 and later) lets one build replace another in either
  order, because their numbers do not sort by time (`dev.41.pr61.2` sorts
  above `dev.42`), but never a newer release. A refusal for that reason ends
  `send` with a warning, not a failure.
- Every pull request push that passes replaces whatever build is on the site,
  so the site holds the last build that passed, from whichever branch.
- The secret key reaches a job in a `pull_request` run. Anyone who can push a
  branch here could already read the repository's secrets with a workflow of
  their own, so this gives nobody new access; forks get nothing.
- The repository variable `DDUP_DEPLOY_BUILDS` set to `off` sends no pull
  request builds. Any other value, or none, sends them.

## Checks that need a public repository

The repository is private. GitHub only offers these features to public
repositories, or to private ones with GitHub Advanced Security (or GitHub
Enterprise Cloud for attestations). Each job checks
`github.event.repository.visibility` and is skipped while the repository is
private. All of them start working, unchanged, if the repository is made public.

| Check | Why it is skipped on a private repository | What covers it meanwhile |
|---|---|---|
| CodeQL | The CodeQL licence covers private repositories only with Advanced Security | ESLint, Semgrep `p/javascript` and zizmor |
| Dependency review | Needs Advanced Security on private repositories | `composer audit`, `npm audit`, licence check |
| Scorecard | Results can only be published for public repositories | zizmor and actionlint cover the workflow checks Scorecard makes |
| Artifact attestation | Needs a public repository or Enterprise Cloud | The release still publishes SHA-256 checksums and an SBOM |

zizmor runs with `advanced-security: false`, so its findings are printed in the
log and fail the job instead of being uploaded to code scanning.

## Tool choices and limits

- **No CodeQL for PHP.** CodeQL does not support PHP. Psalm taint analysis and
  the Semgrep rules take its place.
- **Psalm lives in `tools/psalm`.** Psalm 7 needs PHP 8.3.16 or later, and its
  dependencies would otherwise constrain the plugin's. Its own `composer.json`
  keeps them apart. CI runs it on PHP 8.4.
- **Infection lives in `tools/infection`.** Infection 0.33 and later need PHP
  8.3, and the plugin's dependencies must install on PHP 8.2. The unit job runs
  the tests and coverage on 8.2, then switches to 8.4 for Infection, which runs
  the plugin's own `vendor/bin/phpunit`.
- **PHPCompatibility 9.3.5** is the latest stable release and has no sniffs for
  PHP 8.x features. PHPStan (with `phpVersion: 80200`) and the PHP 8.2 to 8.5
  test matrix catch incompatibilities instead.
- **The `socdis_` prefix** is checked twice. WPCS's `PrefixAllGlobals` sniff
  covers global functions, constants, variables and hooks. The Semgrep rule
  `socdis-prefix` also covers option, transient, meta and scheduled-action keys,
  which the sniff does not see. Since 2.0.0 the meta rule is two rules: writes
  (`socdis-prefix-meta-key`) are checked everywhere, and reads
  (`socdis-prefix-meta-key-read`) everywhere except the three files that read an
  events plugin's own post meta (`src/Events/EventsManagerSource.php`,
  `src/Events/EventsCalendarSource.php`, `src/Events/DiviEventsSource.php`),
  whose keys are that plugin's. No
  file may write a meta key without the prefix.
- **Casts and Semgrep.** Semgrep's PHP parser does not reliably keep casts, so
  the `socdis-unescaped-output` rule asks for `absint()` or `intval()` rather than
  `(int)`. PHPCS's `EscapeOutput` sniff is the main escaping check.
- **Backticks** (shell execution) are blocked by PHPCS
  (`Generic.PHP.BacktickOperator`), because Semgrep does not model them.
- **harden-runner** runs in audit mode. It sends job network telemetry to
  StepSecurity, which is the only third-party service the pipeline reports to.
  It reads no secrets. Once the allowed hosts per job are known, the mode can
  change to `block`.

## Running the checks locally

```sh
composer install && npm ci
composer ci          # lint, PHPStan, Psalm taint and canary, unit tests, coverage, Infection, licences
npm run lint && npm run build
npm run env:test:start
npm run test:php     # integration and security suites in wp-env
npm run test:e2e     # Playwright
bin/semgrep-check.sh # needs semgrep 1.189.0 (pip install semgrep==1.189.0)
```

To run the browser tests without Docker, as CI does: start MySQL with
root/root on 127.0.0.1, put WP-CLI on the path (`.github/scripts/install-tool.sh wp`),
then

```sh
export WP_PASSWORD="$(openssl rand -hex 24)"
.github/scripts/start-e2e-site.sh /tmp/e2e-site http://localhost:8889
WP_BASE_URL=http://localhost:8889 npm run test:e2e  # finds the site up and starts no wp-env
WP_BASE_URL=http://localhost:8889 npm run test:e2e -- --shard=1/3  # one CI job's third
```

Psalm needs PHP 8.3.16 or later. With an older PHP, run it in Docker:

```sh
docker run --rm -v "$PWD":/app -w /app php:8.4-cli \
  php tools/psalm/vendor/bin/psalm --config=psalm.xml --taint-analysis --no-cache
```

## Repository settings to turn on

These are settings in GitHub, not files in the repository.

- **Secret scanning and push protection.** Settings → Advanced Security (or
  Code security) → Secret Protection, then Push protection. On a private
  repository this needs GitHub Secret Protection; gitleaks in CI covers it
  otherwise.
- **Private vulnerability reporting.** Settings → Advanced Security → Private
  vulnerability reporting (used by `SECURITY.md`).
- **Default branch.** `dev`, so new pull requests target it and the scheduled
  workflows run on it.
- **Branch ruleset for `dev`.** Settings → Rules → Rulesets → New branch
  ruleset, target `dev`, and turn on:
  - restrict deletions and block force pushes;
  - require a pull request before merging. With a single maintainer the
    required approvals are 0 and code-owner review is off, because GitHub does
    not let a pull request's author approve it; raise them to one approval,
    dismiss stale approvals and code-owner review once a second maintainer
    joins;
  - require status checks to pass, with the branch up to date. The only
    required check is `CI passed`, the last job in `ci.yml`, which fails
    unless every other job passed. Requiring the branch to be up to date is
    what makes a run on `dev` after the merge unnecessary, so keep it on;
  - require signed commits (squash merges are signed by GitHub, so unsigned
    branch commits can still be merged);
  - require linear history, with squash as the only merge method.
- **Branch ruleset for `main`.** Target `main`, and turn on:
  - restrict deletions and block force pushes;
  - require a pull request before merging, with **merge commit** as the only
    merge method. A merge commit keeps `dev`'s commits in `main`'s history, so
    the next promotion never conflicts; a squash would make the two branches
    drift apart. Linear history is therefore off;
  - require the `CI passed` status check, without requiring the branch to be
    up to date (`dev` never contains `main`'s merge commits, only the same
    files). This check is what limits `main` to promotions of `dev`: GitHub
    has no setting for "only from this branch";
  - require signed commits (GitHub signs the merge commit).

  Rulesets on private repositories need GitHub Pro, Team or Enterprise.
