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

It also loads `tests/e2e/mu-plugins/socdis-e2e-events.php` (since 2.0.0),
which stands in for an events plugin and an events platform: a post type
"E2E events" whose posts are events on 1 January 2100 (weekly when the title
says "weekly"), and the scripted "Fake events" platform of the PHP tests.
Neither file is in the release ZIP.

A mock account imitates no particular network. The text you type is only its
label (any name, no `@` needed); the plugin gives it its own internal ID, so
several mock accounts can exist side by side. Nothing shared to one leaves the
site.

### Development builds (no `wp-config.php` needed)

On a site whose `wp-config.php` you cannot edit, install a development build
instead. Every merge to `dev` runs the **Dev build** workflow, which uploads
`social-dispatch-X.Y.Z-dev.<n>.g<sha>.zip` as a workflow artifact: open
Actions, **Dev build**, the latest run, and download it from Artifacts (you
must be signed in to GitHub; artifacts are kept for 30 days). It is a normal
plugin ZIP, so upload it under Plugins, Add New, Upload Plugin, and let
WordPress replace the installed copy.

The version is that of the next release, not the current one: after
`0.2.0-beta.1` a development build is `0.2.0-beta.2-dev.<n>.g<sha>`, and
after a stable `0.2.0` it is `0.2.1-dev.<n>.g<sha>` (`php bin/version.php
dev-base` prints the part before `-dev`). WordPress compares versions with
PHP's `version_compare()`, which ranks `X-dev` below `X`, so this makes a
development build newer than the installed release and older than the next
one. `<n>` counts the commits on `dev` since the last stable release (`php
bin/version.php build-number`), so later development builds of the same
version have a higher number and replace earlier ones without a downgrade
warning, and the count starts again after each stable release, when `X.Y.Z`
moves on.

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

## Screenshots

The pictures in the README and the user documentation live in `docs/images/`, which is not part of the release ZIP. They are taken on a local WordPress 7.2 site with Events Manager and made-up sample data (a flower shop's five accounts, three users with different rights, posts in every state); no real platform account is involved, and nothing is sent. Keep new ones alike:

- a browser window 1280 pixels wide at twice the pixel density, with WordPress's own notices and the plugin's version line hidden;
- a whole screen, or one part of it cut out with a little margin;
- saved as WebP at quality 88, which keeps text sharp and photographs smooth at about a third of a PNG's size;
- alt text that says what the picture shows, and a file name that says which screen it is;
- real photographs in the sample posts, never drawn pictures, under a licence that allows it.

The photographs in the sample posts are public domain (CC0), from the [rawpixel](https://www.rawpixel.com) collection as bundled with WordPress's Twenty Twenty-Five theme: [botany flowers](https://www.rawpixel.com/image/8812207) (calla lilies), [flower meadow in Llano, Texas](https://www.rawpixel.com/image/8800058), [hibiscus flower](https://www.rawpixel.com/image/8799471) and [northern buttercups](https://www.rawpixel.com/image/8802603).

Take them again when a screen they show changes.

## Commit messages

Every commit and every pull request title follows
[Conventional Commits 1.0.0](https://www.conventionalcommits.org/en/v1.0.0/):

```
<type>[(scope)][!]: <description>

[body]

[footers]
```

| Type | Use it for | Release | Changelog heading |
|---|---|---|---|
| `feat` | A new feature users can see | Minor | Added |
| `fix` | A bug fix users can see (`fix(security): …` for a security fix) | Patch | Fixed (Security) |
| `perf` | A change that only makes something faster | Patch | Changed |
| `revert` | Undoing an earlier commit; name it in a `Refs:` footer | Patch | Reverted |
| `docs`, `style`, `refactor`, `test`, `build`, `ci`, `chore` | Everything users do not notice | None | Not listed |

- The scope is optional: one word for the part of the plugin, such as
  `queue`, `calendar`, `rest-api`, `instagram`, `deps`.
- A **breaking change** (the MAJOR list in `CLAUDE.md`) is marked with `!`
  before the colon, or with a footer `BREAKING CHANGE: <what breaks>`, on any
  type. It makes the next release a major one.
- The body, if there is one, starts after one blank line. Footers such as
  `Refs: #12` or `Co-Authored-By: …` come last.
- The specification allows any type; this project accepts only the ones above,
  so a mistyped type fails instead of being left out of the changelog. It also
  counts `perf` and `revert` as a patch, which the specification leaves open.

Examples:

```
feat(calendar): show a post once per day
fix: keep the schedule when a post is edited
docs: explain the Cloudflare tunnel
feat(rest-api)!: remove the `when` field from GET /queue
chore(release): 1.4.0
```

Pull requests are squash-merged into `dev`, so **the pull request title
becomes the commit's first line and the pull request description its body**
(the repository's squash setting should be "Pull request title and
description"). The changelog entry is built from both:

- the title is the entry itself, so write it as the sentence a user should
  read;
- the **details** are printed under it. They are the lines of the body up to
  the first Markdown heading (`## …`), horizontal rule (`---`) or footer.
  HTML comments and attribution lines are left out.

So a pull request that users will notice starts its description with what
changed for them, in plain sentences or a short list, and keeps everything
for reviewers (how it was built, what was tested) under a heading after that:

```
feat(queue): add a retry button            <- title: the changelog entry

A failed post now has a **Retry** button   <- details: printed under the entry
in its row. It keeps the post's schedule.

## How it works                            <- from here on: reviewers only
…
```

The same holds for a commit written by hand: its body, up to the footers, is
its details. The commits inside a pull request are checked too, but only the
squashed commit reaches `dev` and the changelog. GitHub's Revert button proposes `Revert "…"`: retitle it
`revert: …`. Merge commits (the promotion of `dev` to `main`, "Update
branch") are written by Git and GitHub and are not checked, but the promotion
pull request's own title is: use `chore(release): X.Y.Z`.

Where it is checked:

- `composer hooks:install` (once per clone) turns on `.githooks/commit-msg`,
  which refuses a bad message when you commit.
- CI's **Conventional Commits** job checks the title and every commit of a
  pull request, and is part of **CI passed**. After correcting a title, re-run
  that job: it reads the title afresh.
- The **PR title** workflow checks the title again whenever it is edited.

History up to and including the 1.3.0 bump predates this rule and is left as
it is; the tools only read the commits after the last version bump.

## Versions and releases

The plugin follows [Semantic Versioning 2.0.0](https://semver.org). The
`Version:` header in `social-dispatch.php` is the source of truth;
`bin/version.php` keeps the `SOCDIS_VERSION` constant, `readme.txt`,
`package.json` and `CHANGELOG.md` in step with it, and works out the next
version and its changelog section from the commits.

All work happens on `dev`, the default branch: every pull request targets it,
version bumps included. `main` holds stable releases only and accepts one kind
of pull request, the promotion of `dev` (docs/CI.md, "Branches").

1. Merge work into `dev` under Conventional Commit titles, with what changed
   for users at the start of the description ("Commit messages" above).
   Nothing is added to `CHANGELOG.md` by hand: it is always written from the
   commits.
2. To prepare a stable release, run `composer version:bump` on an up-to-date
   `dev` with its full history (not a shallow clone). It reads the commits
   since the last version bump and
   - picks the version: a breaking change gives a major release, otherwise a
     `feat` gives a minor one, otherwise a `fix`, `perf` or `revert` gives a
     patch. `composer version:next` prints it without changing anything;
   - updates every version string;
   - writes a dated section in `CHANGELOG.md`: one entry per commit, its
     description with its details under it, under Breaking changes, Added,
     Changed, Fixed, Security or Reverted. Commits of the other types are left
     out. This section becomes the release notes, so read it in the bump's
     pull request.

   It refuses when no commit calls for a release, and it warns about any commit that is not a Conventional
   Commit, which it leaves out.

   **Nobody chooses the version.** The script refuses a named level or
   number (`minor`, `1.4.0`): every version comes from the commits, so a plan
   or a phase list can never set one. To change what a release is called,
   change the commits (their types, or a `!`) before they merge.
3. Commit as `chore(release): X.Y.Z`, open a pull request into `dev` with
   that title and merge it. Also set the two version fields at the top of
   `package-lock.json`, which the script does not touch. Nothing is released
   yet: a stable version on `dev` waits to be promoted.
4. Open a pull request from `dev` into `main`, titled `chore(release):
   X.Y.Z`, and merge it (as a merge commit, the only method `main` allows). Merging publishes the release:
   `release.yml` sees a stable version on `main` that has no tag, builds it,
   creates the tag and publishes the GitHub Release. CI refuses the pull
   request unless it comes from `dev` and brings a stable version that has no
   tag yet.
5. If that run fails, fix the cause through `dev` and start it again from
   **Actions > Release > Run workflow** on the branch that releases the
   version.

Every pull request gets its own development build: CI comments on the pull
request with a link to `social-dispatch-X.Y.Z-dev.<n>.pr<number>.<build>.g<sha>.zip`
(kept for 14 days), which installs like the builds described under
"Development builds" and has the mock platform on. `<n>` is the number of
the development build of the `dev` commit the pull request was merged onto
(the commits on `dev` since the last stable release), not a counter of its own:
after development build `0.2.0-beta.2-dev.11.g<sha>`, the first build of pull
request 27 is `0.2.0-beta.2-dev.11.pr27.1.g<sha>`. WordPress ranks that above
development build 11 and below development build 12. `<build>` counts the
pull request's own CI runs (1, 2, 3 and so on; a re-run keeps its number, a
cancelled run leaves a gap), so the next push gives
`0.2.0-beta.2-dev.11.pr27.2.g<sha>`, which WordPress ranks above the first
whatever the two commit hashes are.

### Beta releases and release candidates

A beta is a full release build (same checks, ZIP, SBOM and checksums) that
GitHub marks as a pre-release. Pre-release versions are `X.Y.Z-beta.N` and
`X.Y.Z-rc.N` only.

1. Start the first beta with `composer version:bump -- beta`: it is the first
   beta of the version the commits call for (`0.2.0-beta.1`). The commits since the last bump
   become `## [0.2.0-beta.1]`, which is that beta's release notes.
2. Merge the pull request into `dev`. That publishes `v0.2.0-beta.1` from
   `dev`: betas and release candidates never go to `main`. Do not merge a
   bump to a beta or release candidate until you mean to release it.
3. For each further beta, run `composer version:bump -- beta`
   (`0.2.0-beta.2`, and so on). Its section holds only the commits since the
   previous beta. When those commits call for more than the version in
   progress (a `feat` during the betas of a patch release, or a breaking
   change during the betas of a minor one), the next beta is the first beta
   of the higher version instead (`0.3.0-beta.1`).
4. `composer version:bump -- rc` moves from a beta to `0.2.0-rc.1`, and from
   one release candidate to the next (raised the same way).
5. For the final release run `composer version:bump` with no argument: from a
   pre-release it gives that pre-release's final version (`0.2.0`, raised the
   same way when the commits since call for more). Merge that into `dev`, then promote `dev` to `main` as described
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
