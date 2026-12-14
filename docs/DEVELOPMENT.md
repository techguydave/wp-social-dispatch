# Development

## Requirements

- PHP 8.2 or later, with the `sodium` and `json` extensions, and Composer 2
- Node.js 24 (see `.nvmrc`) and npm
- Docker, for wp-env

## Setup

```sh
composer install
composer install --working-dir=tools/psalm   # Psalm, for taint analysis
composer install --working-dir=tools/infection   # Infection, for mutation testing (PHP 8.3+)
npm ci
npm run build
```

## Local WordPress (wp-env)

Two environments run side by side, each with its own database. Each config
turns off wp-env's built-in second ("tests") site, which nothing here uses
and which doubles the start-up time:

| Environment | Config | URL | Use |
|---|---|---|---|
| Development | `.wp-env.json` | http://localhost:8888 | Manual testing. Your data stays between runs |
| Test | `.wp-env.test.json` | http://localhost:8889 | PHPUnit integration and security suites, Playwright. Test suites reset its database |

```sh
npm run env:start        # development
npm run env:test:start   # test
npm run test:php         # integration and security suites (test environment)
npm run test:e2e         # Playwright (test environment)
npm run env:stop
npm run env:test:stop
```

Log in at `/wp-admin` with `admin` / `password`.

The test environment loads `tests/e2e/mu-plugins/socdis-e2e.php`, which
defines a throwaway `SOCDIS_ENCRYPTION_KEY` and turns on
`SOCDIS_ENABLE_MOCK_ADAPTER`, so the Playwright specs can add a mock account
without real platform credentials. To do the same in the development
environment, add `define( 'SOCDIS_ENABLE_MOCK_ADAPTER', true );` to its
`wp-config.php`; a form to add a mock account then appears under
Settings. Never define it on a live site.

A mock account imitates no particular network. The text you type is only its
label (any name, no `@` needed); the plugin gives it its own internal ID, so
several mock accounts can exist side by side. Nothing shared to one leaves the
site.

### Development builds (no `wp-config.php` needed)

On a site whose `wp-config.php` you cannot edit, install a development build
instead. Every merge to `dev` runs the **Dev build** workflow, which uploads
`social-dispatch-X.Y.Z-dev.<run>.g<sha>.zip` as a workflow artifact: open
Actions, **Dev build**, the latest run, and download it from Artifacts (you
must be signed in to GitHub; artifacts are kept for 30 days). It is a normal
plugin ZIP, so upload it under Plugins, Add New, Upload Plugin, and let
WordPress replace the installed copy.

The version is that of the next release, not the current one: after
`0.2.0-beta.1` a development build is `0.2.0-beta.2-dev.<run>.g<sha>`, and
after a stable `0.2.0` it is `0.2.1-dev.<run>.g<sha>` (`php bin/version.php
dev-base` prints the part before `-dev`). WordPress compares versions with
PHP's `version_compare()`, which ranks `X-dev` below `X`, so this makes a
development build newer than the installed release and older than the next
one. Later development builds have a higher run number and replace earlier
ones without a downgrade warning.

A development build turns the mock platform on by itself, because its version
carries the `-dev.` stamp. Releases, betas and release candidates never carry
it, so they keep the mock platform off unless the constant is set. To turn it
off in a development build, define `SOCDIS_ENABLE_MOCK_ADAPTER` as `false`.
Development builds are never published on the Releases page; use them on test
sites only.

To change the PHP or WordPress version locally, create `.wp-env.override.json`
or `.wp-env.test.override.json` (both are git-ignored). For example:

```json
{ "phpVersion": "8.5", "core": "WordPress/WordPress#master" }
```

wp-env needs network access to `wordpress.org` (to look up the current
version), GitHub (WordPress sources and the PHPUnit test library), Docker Hub
and the Alpine and Debian package mirrors (to build its images).

## Live testing with real platforms (Cloudflare Tunnel)

The test suites and CI never need real credentials or a tunnel: every platform
API is replaced by recorded fixtures. Live testing against Facebook, Instagram,
Threads and Bluesky OAuth needs a public HTTPS URL, because those platforms
only redirect to exact-match HTTPS URLs and fetch media over the internet.

1. Install `cloudflared` and log in: `cloudflared tunnel login`.
2. Create a named tunnel once, so its hostname stays the same (OAuth redirect
   URIs must match exactly):

   ```sh
   cloudflared tunnel create socdis-dev
   cloudflared tunnel route dns socdis-dev socdis-dev.example.com
   ```

3. Run it against the development environment:

   ```sh
   cloudflared tunnel run --url http://localhost:8888 socdis-dev
   ```

4. Point WordPress at the tunnel hostname in `.wp-env.override.json`:

   ```json
   { "config": { "WP_HOME": "https://socdis-dev.example.com", "WP_SITEURL": "https://socdis-dev.example.com" } }
   ```

5. Register the redirect address as the redirect URI in each platform's
   developer console. The connect form shows it; it is
   `https://socdis-dev.example.com/wp-admin/admin-post.php?action=socdis_oauth_callback&platform=facebook`
   (and the same with `threads`). Instagram's is
   `…/wp-admin/admin-post.php?action=socdis_oauth_callback_instagram`, with no
   second parameter because Meta's unified login cuts the address at an `&`;
   it goes in the Redirect URL box of the app's "API setup with Unified login" tab.

Meta apps in Development mode publish posts that only people with a role on the
app can see. Use a test Page and test Instagram account.

Never commit credentials, `.env` files or override files. gitleaks runs in CI
and blocks commits that contain them.

## Versions and releases

The plugin follows [Semantic Versioning 2.0.0](https://semver.org). The
`Version:` header in `social-dispatch.php` is the source of truth;
`bin/version.php` keeps the `SOCDIS_VERSION` constant, `readme.txt`,
`package.json` and `CHANGELOG.md` in step with it.

All work happens on `dev`, the default branch: every pull request targets it,
version bumps included. `main` holds stable releases only and accepts one kind
of pull request, the promotion of `dev` (docs/CI.md, "Branches").

1. Add entries under `## [Unreleased]` in `CHANGELOG.md` as you work.
2. To prepare a stable release, run `composer version:bump -- minor` (or
   `major`, `patch`, or an explicit version such as `0.2.0`). This updates
   every version string and turns the Unreleased section into a dated version
   section. It refuses to release an empty section.
3. Commit, open a pull request into `dev` and merge it. Nothing is released
   yet: a stable version on `dev` waits to be promoted.
4. Open a pull request from `dev` into `main` and merge it (as a merge
   commit, the only method `main` allows). Merging publishes the release:
   `release.yml` sees a stable version on `main` that has no tag, builds it,
   creates the tag and publishes the GitHub Release. CI refuses the pull
   request unless it comes from `dev` and brings a stable version that has no
   tag yet.
5. If that run fails, fix the cause through `dev` and start it again from
   **Actions > Release > Run workflow** on the branch that releases the
   version.

Every pull request gets its own development build: CI comments on the pull
request with a link to `social-dispatch-X.Y.Z-dev.<run>.pr<number>.g<sha>.zip`
(kept for 14 days), which installs like the builds described under
"Development builds" and has the mock platform on. `<run>` is the number of
the latest development build of `dev` when CI ran, not a counter of its own:
after development build `0.2.0-beta.2-dev.11.g<sha>`, pull request 27 builds
`0.2.0-beta.2-dev.11.pr27.g<sha>`. WordPress ranks that above development
build 11 and below development build 12. Two builds of the same pull request
differ only in the commit hash, so WordPress may call either one the older.

### Beta releases and release candidates

A beta is a full release build (same checks, ZIP, SBOM and checksums) that
GitHub marks as a pre-release. Pre-release versions are `X.Y.Z-beta.N` and
`X.Y.Z-rc.N` only.

1. Start the first beta by naming it: `composer version:bump -- 0.2.0-beta.1`.
   The Unreleased section becomes `## [0.2.0-beta.1]`, which is that beta's
   release notes.
2. Merge the pull request into `dev`. That publishes `v0.2.0-beta.1` from
   `dev`: betas and release candidates never go to `main`. Do not merge a
   bump to a beta or release candidate until you mean to release it.
3. For each further beta, record the fixes under `## [Unreleased]` and run
   `composer version:bump -- beta` (`0.2.0-beta.2`, and so on). Its section
   holds only what changed since the previous beta.
4. `composer version:bump -- rc` moves from a beta to `0.2.0-rc.1`, and from
   one release candidate to the next.
5. For the final release run `composer version:bump -- patch` (or name it:
   `0.2.0`), merge that into `dev`, then promote `dev` to `main` as described
   above. The sections of its betas and release candidates are folded into
   one `## [0.2.0]` section, so the final release notes list everything since
   the last final release.

`readme.txt`'s `Stable tag` follows the plugin version, betas included. The
plugin is not on WordPress.org; if it is ever published there, the readme in
the directory's trunk must keep naming the last final release.

`CLAUDE.md` lists what counts as a MAJOR, MINOR or PATCH change.

## Building the ZIP locally

```sh
npm run build
bin/build-zip.sh                      # dist/social-dispatch-X.Y.Z.zip
bin/build-zip.sh --dev 0 "$(git rev-parse HEAD)"   # stamped development build (add a pull request number as a fourth argument)
```
