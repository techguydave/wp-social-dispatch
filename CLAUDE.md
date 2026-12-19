# Social Dispatch: working notes for Claude

WordPress plugin (slug `social-dispatch`, prefix `socdis_` / `SOCDIS_`, namespace
`SocialDispatch\`) that shares content to Facebook Pages, Instagram, Threads,
Bluesky and Discord, and makes events on Discord and Ride with GPS, through
official APIs only. Requires WordPress 7.2+ and
PHP 8.2+.

Read before changing behaviour:

- `docs/ARCHITECTURE.md`: data model, state machine, permissions and the truth table, threat model, decisions made.
- `docs/PLATFORM-CAPABILITIES.md`: what each platform API allows. Never use scraping, unofficial or private APIs, or headless-browser posting.
- `docs/CI.md`: what each CI job checks.
- `docs/CONNECTING-ACCOUNTS.md`, `docs/USER-GUIDE.md`, `docs/EVENTS.md`, `docs/TROUBLESHOOTING.md`: what users read. `README.md` stays short (what it is, requirements, installing, quick start, links): put details in these files, and keep each platform's steps in step with its adapter's `setup()`.
- `docs/SPEC-DIFFERENCES.md`: what could not be done or differs from the original brief, and why. Add to it when a decision departs from the brief.

## Commands

| Task | Command |
|---|---|
| Install | `composer install && composer install --working-dir=tools/psalm && composer install --working-dir=tools/infection && npm ci` |
| All PHP checks | `composer ci` |
| PHPCS / fix | `composer lint:php` / `composer lint:php:fix` |
| Commenting standard | `composer lint:docblocks` |
| PHPStan | `composer analyse:phpstan` |
| Psalm taint + canary | `composer analyse:taint && composer analyse:taint:canary` (PHP 8.3.16+; see docs/CI.md for Docker) |
| Unit tests | `composer test:unit` |
| Coverage gate | `composer test:coverage && composer coverage:check` |
| Mutation tests | `composer infection` (PHP 8.3+) |
| Semgrep rules | `bin/semgrep-check.sh` |
| JS/CSS lint, build | `npm run lint`, `npm run build` |
| WordPress test env | `npm run env:test:start`, then `npm run test:php`, `npm run test:e2e` |
| Version check / bump | `composer version:check`, `composer version:next` (what the commits call for), `composer version:bump` (from the commits; on a pre-release, its final version) or `composer version:bump -- <beta\|rc>`; a named level or number is refused |
| Commit message hook | `composer hooks:install` (once per clone) |
| Release ZIP | `bin/build-zip.sh` |

## Conventions

- PSR-4 classes in `src/` (`SocialDispatch\…`). WPCS's file-name rules are
  turned off for `src/` and `tests/` because PSR-4 needs `ClassName.php`.
- Everything global starts with `socdis_` (functions, options, transients, meta
  keys, hooks, scheduled actions) or `SOCDIS_` (constants). WPCS's
  `PrefixAllGlobals` sniff checks functions, constants, variables and hooks;
  `.semgrep/rules/socdis-prefix.yml` also checks option, meta and
  scheduled-action keys.
- `$wpdb->prepare()` must wrap every query with a variable, inline in the call
  (`$wpdb->get_var( $wpdb->prepare( … ) )`). The Semgrep rule rejects a
  prepared query stored in a variable first, so every query can be checked
  where it runs.
- Every REST route has a real `permission_callback`. Every admin form and AJAX
  handler checks a nonce and a capability. Sanitise input, escape output for its
  context; for numbers in output use `absint()`/`intval()`, not casts.
- All outbound HTTP goes through `SocialDispatch\Http\Client` in `src/Http/`.
- No `unserialize`, `eval`, shell execution, telemetry, or calls to any host
  other than the platforms' APIs.
- Never log, return or render tokens or secrets. A parameter that carries one, or a request's URL, headers or body, is marked `#[\SensitiveParameter]` (`SensitiveParameterTest` fails otherwise; a carrier with another name goes in its list).
- Translation-ready: every user-facing string uses the `social-dispatch` text domain.

## Commenting standard

- Every PHP file starts with a file docblock saying what it is for, with
  `@package` and `@since`.
- Every class, method, function, property, constant and enum case has a
  docblock with `@since`. Hooks have a docblock where they fire and an entry in
  `docs/HOOKS.md`.
- Inline comments explain why, not what.
- No commented-out code. A TODO must name a tracked issue (`TODO(#12): …`).
- Test names and docblocks say which rule they protect (for example
  "Example 7" or "Rule: effective rights are the union of role and user grants").
- JavaScript follows the same rules through ESLint's jsdoc plugin.
- `bin/check-docblocks.php` (part of `composer lint`) fails the build on a PHP declaration without a docblock or without `@since`.

## Tests

- Unit tests (`tests/php/Unit`) need no WordPress. Integration
  (`tests/php/Integration`) and security (`tests/php/Security`) suites run in
  wp-env's test environment locally; CI runs them without Docker through
  `bin/install-wp-tests.sh`. E2E tests live in `tests/e2e/specs`.
- CI runs the integration and security suites twice: on a single site and as
  a network of sites (`WP_MULTISITE=1 vendor/bin/phpunit -c
  phpunit-integration.xml.dist`). A test that needs a network calls
  `skipWithoutMultisite()` and deletes the sites it makes. These suites
  commit what they write, so a test puts back an option it changed (in
  `finally`) and cancels queued actions before it asserts on them.
- A hardening or security review also runs Claude Code's `/security-review`
  skill over the whole plugin, not only its own reading (Dave's ask,
  2026-12-16). The skill reviews a branch's changes, so give it the whole
  code as the change.
- `src/Permissions` and `src/Workflow` need at least 98% line coverage, and
  Infection must score at least 97% MSI and 97% covered-code MSI (raised on
  2026-12-16 from 90%, 85% and 90% to 98%, 95% and 95%, and on 2026-12-19 to
  97% for both). Raise the floors when the code allows;
  never lower them to make a build pass.
- Do not suppress a tool finding to get a green build: fix the cause. If a
  suppression is unavoidable, explain why next to it and in the PR.

## Commit messages (Conventional Commits 1.0.0)

Every commit and every pull request title is `<type>[(scope)][!]: <description>`
(https://www.conventionalcommits.org/en/v1.0.0/; docs/DEVELOPMENT.md, "Commit
messages"). CI fails otherwise (`bin/conventional-commits.php`).

- Types: `feat` (new feature, MINOR), `fix` (bug fix, PATCH), `perf`, `revert`
  (PATCH), and `docs`, `style`, `refactor`, `test`, `build`, `ci`, `chore`
  (no release, not in the changelog). Choose by what users of the plugin see:
  a change they cannot notice is never `feat` or `fix`.
- A breaking change (the MAJOR list below) has `!` before the colon or a
  `BREAKING CHANGE: <what breaks>` footer, whatever its type.
- A squash merge makes the pull request title the commit on `dev` and the
  pull request description its body, and the changelog entry is built from
  both: the title as the entry (`feat(calendar): show a post once per day`)
  and, under it, the details from the body. So for a `feat`, `fix`, `perf` or
  `revert`, start the description (right after the attribution lines) with
  what changed for users, in plain sentences or a short list, and put
  everything for reviewers under a `##` heading after it: the details stop at
  the first heading, horizontal rule or footer. When merging through the API,
  pass the title and that description as the commit message.
- Version bumps are `chore(release): X.Y.Z`; so is the title of the `dev` into
  `main` promotion. Dependabot uses `build(deps)` and `ci(deps)`.

## Versioning (SemVer 2.0.0)

The `Version:` header in `social-dispatch.php` is the source of truth;
`bin/version.php` keeps `SOCDIS_VERSION`, `readme.txt`, `package.json` and
`CHANGELOG.md` in step, and CI fails if they disagree.

- **MAJOR**: a breaking change to hooks (name, arguments, meaning), REST routes
  or responses, stored data (tables, options, meta) without an automatic
  migration, or raised minimum WordPress or PHP versions.
- **MINOR**: new backwards-compatible features, hooks, routes or platforms.
- **PATCH**: backwards-compatible fixes, including security fixes.
- Pre-releases use `-rc.N`, `-beta.N` (docs/DEVELOPMENT.md has the steps);
  `bin/version.php` refuses anything else. CI builds are stamped
  `X.Y.Z-dev.<run>.g<sha>` and are never releases; `X.Y.Z` there is the next
  version (`php bin/version.php dev-base`), so a build sorts above the current
  release in WordPress.

Branches: `dev` is the default branch and takes every pull request, version
bumps included (squash merges). A bump to a beta or release candidate is
released from `dev` when it merges. `main` holds stable releases only: it
accepts one kind of pull request, `dev` into `main` as a merge commit,
bringing a stable version that has no tag yet, and merging it publishes that
release. Never open any other pull request against `main`
(`.github/scripts/check-promotion.sh` fails it).

`composer version:bump` works out the next version from the commits since the
last bump and writes their changelog section from each commit's description
and details. The changelog always comes from the commits: never write entries
under `## [Unreleased]` by hand; put what users should read in the commit
(the pull request's title and the start of its description). Every version
comes from the commits (Dave's rule, 2026-12-19: "All version numbers MUST
follow the semantic commit rules based on commit names, regardless of what's
listed in the plan"): `bin/version.php` refuses a named level or number, and a
plan, phase list or status page never sets one. To change a version, change
the commits before they merge.

## Status page

- Times on the status page and in messages to Dave are in
  `America/New_York`, his time zone. If it changes, change it here.

## Decisions so far

- WordPress 7.2+ (raised from 7.1 on 2026-12-15: 7.2 changed admin styles and is what Dave's site runs), PHP 8.2+ (lowered from 8.3 on 2026-12-14 so it runs on hosts still on 8.2; Psalm alone needs 8.3.16+, and only as a dev tool), Graph API v27.0; Action Scheduler 4.2 is the only
  runtime dependency.
- Approvers may edit a target and then approve it; the "different approver"
  setting only blocks approving a target you authored or edited under Create
  rights (ARCHITECTURE.md §4.2).
- Create-based access also requires `edit_post` on the WordPress item. No
  in-place edits after authorisation. Send holders may reschedule, unschedule
  and retry.
- Psalm is isolated in `tools/psalm` because Psalm 7 needs PHP 8.3.16+, and
  Infection in `tools/infection` because it needs PHP 8.3+. Both are dev tools;
  the plugin's own `composer.json` must keep resolving on PHP 8.2.
- Tool caches go in `.cache/`, reports in `reports/`; `build/` holds only the
  built JavaScript and CSS that ship.
- Instagram uses Meta's Instagram API with unified login (Dave's decision 2026-12-14): `Meta\UnifiedLogin`, its own stored app (`socdis_app_instagram`: app ID, secret and the configuration ID from `AuthStrategy::app_config()`), no `scope` and no Facebook Page. Accounts keep the Business Integration System User token, with an expiry only when Meta states one. Never run against Meta: no live account was available, and delete is documented for the older Facebook Login only. Facebook Pages still uses `Meta\MetaLogin`. Adapters are tested against scripted answers (`tests/php/Integration/Adapters/FakeRequester.php`), never the network.
- Phase 6: edit and delete jobs live in `Queue\SyncJob` and leave `Workflow` untouched. A delete whose actor lost the Delete right ends in `delete_failed`, because the state machine has no path from `deleting` back to `sent`. There is no token-refresh job; adapters renew on use and the daily health job (`Health\AccountMonitor`) uses every token once a day. Only `auth` failures change an account's status.
- Trashing or deleting a WordPress post never deletes anything on a platform (threat 23): targets are kept, nothing is sent from a trashed post, and the user gets a warning with a link.
- Bluesky video is capped at 50 MB by the plugin (the file is read into memory); Bluesky's own limit is higher.
- Phase 7 (screens): the Social Queue is a React screen drawn with WordPress's list-table markup, not a `WP_List_Table`, because section 4.4 is decided per target in PHP; `GET /queue` scans at most 2,000 targets and says so with `capped`. The permissions screen saves through `POST /grants/batch`; connect, reconnect, check and disconnect stay immediate. Platform icons live in `assets/icons/platforms.json` (Simple Icons, CC0, unaltered, one colour) and are read by PHP and JavaScript alike; never load one from another host.
- Phase 8 (hardening): `Rest\Gate` answers 401 to every logged-out request under the REST namespace before WordPress validates arguments, and hides the routes from the public index; keep it when adding routes. The global settings are changed only through `Settings::update()` (`POST /settings`), which takes known keys of the right type and public post types only. `Crypto\Rotator` re-encrypts after a key change and never overwrites what it cannot read. Uninstall lives in `Uninstaller`, uses no other class and names every key literally: when a new option, transient, table or meta key is added, check it is removed there. There is no WP-CLI command (no stubs for PHPStan; docs/SPEC-DIFFERENCES.md). The review record is in ARCHITECTURE.md section 10.
- The audit log is read only by users with the Administrator role (`socdis_view_audit`, Dave's decision 2026-12-14), not by everyone with `socdis_manage_settings`. The Social Dispatch menu opens on the dashboard (`page=social-dispatch`); the list is `page=social-dispatch-posts` (the old queue slug redirects there).
- Phase 10 (1.2.0): one `socdis_social_post` record per share, `standalone` or `attached` (meta `socdis_kind`, `socdis_source`; `PostTypes\Records`). Targets point at the record; an attached record resolves to its source's content (so hashes match) and its `edit_post`/`delete_post`/`read_post` map to the source. Migration 2 (`AttachRecords`) moved existing shares, under a lock in `Migrator::maybe_migrate()`. `Workflow` is untouched: only `ItemsController` turns a source post into its record. `GET /queue?group=post` feeds the one-row-per-post Social Posts list; plain `GET /queue` still returns targets.
- Phase 12 (1.4.0, media): an author converts, shrinks or crops an image per account by pressing a button (never automatic); the edit lives in the target's `override.edits`, is part of the content hash (re-approval after a change) and is left out of the resolved content when empty so older hashes hold. `Media\Preparer` writes the sent copy into `uploads/social-dispatch/` (kept 30 days after last use); `Media\Collection` is the `socdis_media_collection` taxonomy behind the picker's first tab (`GET`/`POST /media/collection`). The mock platform takes Instagram's shapes (4:5 to 1.91:1) so the crop prompt can be tested.
- Phase 13 (1.5.0, Discord embeds): `Capabilities::embeds` marks a platform that takes one embed (Discord, and the mock platform for tests). The setting is the target's `override.embed` (`title`, `description`, `color`; a missing field follows the post's title and excerpt through `ContentBuilder::link_card`), added to the resolved content only when on, so it is in the hash and older hashes hold. The embed opens the account's link and shows its first image (`attachment://`, under a safe file name); `Content::message_text()` drops that link from the text. A Discord edit always sends `embeds` (an empty list removes one). A live edit may change text, link and embed; media, alt and image edits stay as sent.
- Phase 14 (2.0.0, event sync; docs/ARCHITECTURE.md section 13): events are read from events plugins (`Events\EventSource`: Events Manager, The Events Calendar, Divi Events Extended's own `de_event` posts (`DiviEventsSource`, written from that paid plugin's code and never run: it needs Divi; Dave's ask 2026-12-15), more through the `socdis_event_sources` filter) and made on platforms whose `Capabilities::events` is true: `discord` and `ridewithgps` (club API key and token). One way, WordPress to platform; Facebook and Strava have no event API and are not synced. A repeating event is one platform event per date: `socdis_event_occurrences` holds a row per date, the next `event_window` dates (setting, default 4) are kept live, and the series' hash leaves its dates out so it is approved once. `Events\EventSync` wraps the adapter call of the send, edit and delete jobs; `Workflow` is untouched. New dates go out only while the approval stands, and nothing is deleted from a platform unless the acting user holds Delete (threat 23). The sources only read the events plugins' meta and tables; the Semgrep prefix rule lets the source files read foreign meta keys and nothing write them. On the classic edit screen `Admin\ShareBox` opens the composer in a dialog (`assets/src/components/ShareBox.js`; Dave's choice 2026-12-15), never a link away. Wording written for one account (event name, description, message) never follows the event and never holds a change back: a saved event still updates date, time and place there, the wording is sent again as it is, and the edit screens raise one warning toast per change (`EventContent::own_wording()`, `Events\RecentChange`, the summary's `wording` and `review`, `assets/src/wording.js`; Dave's decision 2026-12-15). A change to a live event saved by someone without Manage on the account is not sent: it waits for approval by someone who holds Manage (`Events\UpdateRequests`, post meta `socdis_event_review` on the record; `Notifier::update_requested()` and `update_approved()`; the summary's `requested`; the approval is the ordinary `Transition::Edit`, so `Workflow` and `Permissions` stay untouched; Dave's decision 2026-12-15). For someone who holds Manage, what follows the event always goes out by itself, whatever the account words itself; while the job their save queued is waiting, the summary's `sending` makes the screens say the update is on its way instead of offering a button (Dave's decision 2026-12-15). `EventsManagerSource` reads an event's own `em_events` row before its meta, because Events Manager 7.10 writes the start and end meta one save late. Events Manager 7.10.1 was run on a test site against the scripted platform; neither platform nor The Events Calendar or Divi Events Extended has been run live.
- Phase 16 (2.0.0, second hardening review; the record is in ARCHITECTURE.md section 10, "Found and fixed in the second review"). Keep these when adding code: `Rest\Gate` reads an address the way WordPress matches a route (any case) and answers with a response, never an error object, because WordPress's batch route hands the answer on as it is. The plugin's meta keys (prefix `socdis_`) are protected through `is_protected_meta` (`Records::protect_meta()`): write them only from the plugin's own code, never from a form or REST field (how to write them changed in 2.0.1: see the third review below). Media named in an override goes through `OverrideInput::usable_media()` before it is stored. A full view of a target carries `content_hash`; whatever approves, sends, edits a live post or reposts takes it back (`content_hash`, or `content_hashes` for several targets) and hands it to `Workflow` as `seen_hash`, which refuses with `content_not_as_seen` when the content is no longer that, and a save that comes right before an action answers with `previous_content_hash` or `previous_content_hashes`: a new screen or route that authorises content must do the same. Audit details are bounded in `AuditLog`, and a refusal recorded for someone who holds no right goes through `RateLimiter::REFUSALS`. Jobs ask whether the account is connected before they ask about rights, because nobody holds a right on an account that is not active. A callback WordPress calls takes `mixed` and checks what it was handed. A number from a request is bounded before it is multiplied (a huge page number times the page size is a float, and a float ends a typed call in an error); `MalformedInputTest` sends every route each parameter it reads in unexpected shapes and fails on a PHP error, a failed query or a `500`. The same holds for a number in a platform's answer: read it with `Adapters\Data::int()` (never a cast), a wait with `Api::wait()` and a Meta token lifetime with `Graph::token_life()`, which bound it before anything is added. In tests, `IntegrationTestCase::redirect_of()` runs code that ends in a redirect and `exit`.
- Titles go to platforms as plain text (2.0.0): use `EffectiveContent::plain_title()` (or `plain()`) wherever a post's title or text leaves WordPress or is shown by React, never `get_the_title()`, which returns HTML entities such as `&#8211;`. The title is part of the content hash.
- Discord (2.0.0, Dave's decisions 2026-12-15): one account is a bot token and a channel ID; it posts messages in the channel and makes events in the channel's server (`Discord\ServerEvents`). All webhook code is gone, which is the breaking change behind 2.0.0: an account still on a webhook (no `kind: bot` in its settings) is not migrated, makes no request, and answers every call with an `auth` failure asking to be reconnected; reconnecting keeps its ID, grants and targets. An adapter that does both keeps its event rules in `Capabilities::$event_rules` and implements `Adapters\AlsoMakesEvents`. An event shared to such an account is an event (default), a message or both: `override.event.as` (`message`, `both`) and `override.event.announcement`, in the hash and fixed once live; the message beside an event is the occurrence row with the key `message`, one per series. Ride with GPS is approved as built; leave it alone until Dave comes back to it.
- Third review (2.0.1, with `/security-review`; the record is in ARCHITECTURE.md section 10, "Found and fixed in the third review"). Keep these when adding code. Meta keys: the database takes a key in another letter case or with accents for the same key, so the plugin's keys are protected under any such spelling (`Records::protect_meta()`), read by their exact key (`Records::record_for()` reads each candidate again; SQL compares with `CAST( … AS BINARY )`), and written with `meta_input` on a new record or with `delete_post_meta()` followed by `add_post_meta()` where a value changes later (`LastSave::note()`, `UpdateRequests::store()`), never with `update_post_meta()`, which writes into whichever row the database finds first. Links: whatever takes a title, a description or anything else from the post a link points to asks `EffectiveContent::described_by()` (the shared post, or a published post without a password of a type visitors can open), never `url_to_postid()` alone. The hash: what a target sends and takes from somewhere other than its own row is part of the resolved content or is listed as accepted in section 10; `embed_from` holds what an embed takes from a post (its title, and a SHA-256 of the text its description is cut from, never text whose cut depends on the request's language or shortcodes), and is left out when empty so older hashes hold. Networks: a right is for a member of the site (`Resolver` asks `UserDirectory::belongs()` before anything else); grants go when a user is deleted or taken off the site (`remove_user_from_blog`, and the daily `Plugin::forget_departed_users()`, which deletes only for `WpUserDirectory::has_left()`, never because a lookup failed). Jobs that act for a person act only on what that person agreed to: an edit of a live post carries `remote_state.edit` (hash, an event's dates, the time) and `SyncJob` sends nothing else (`ContentBuilder::edit_stands()`, `EventSync::date_returned()`); the check of a saved event acts only for whoever saved last (`Events\LastSave`, post meta `socdis_event_saved`, removed in `Uninstaller`). Whatever records an authorisation through Approve asks the different-approver rule, at the request and again in the job (`Permissions\Policy`, `Authorizer::blocked_as_approver()`, `Workflow::plan_repost()`). `Http\Client` ties every hop to its checked address through a hook that does not compare URLs, and `UrlPolicy` refuses a host with a closing dot. `EffectiveContent::resolve()` and `LastSave::of()` are marked `@phpstan-impure` because they read what can change between two calls. Known and left: the list "Added by the third review" in section 10.
- Phase 17 (2.1.0, permissions; Dave's decisions 2026-12-17): a sixth right `view` (`Action::View`, "View only" on screens), implied by every other right (`Action::implies()`), shows an account's targets from `pending_approval` on, never a draft; the view cells of Approve, Manage and Delete now come through it (`TruthTable` View path), and Create keeps only the draft's view behind `edit_post`. No role starts with a right: `Admin\RightsPrompt` asks settings managers on the plugin's screens to give some while an account exists and the grants table is empty (user option `socdis_rights_prompt`, removed in `Uninstaller`). Backlog B5: `POST /items/{id}/reject` rejects every pending target the user may reject with one required `comment`, each through `Workflow` (T5); `POST /targets/{id}/update-request/reject` rejects a live event's waiting update with a reason (`UpdateRequests::reject()`, summary `rejected`, `Notifier::update_rejected()`, audit `event.update_rejected`), needs `edit_content` on the sent target, and leaves `Workflow` untouched; the next save without Manage opens a new request.
- Phase 18 (2.2.0, the post editor and sidebar redesigned; backlog B2; Dave chose "composer in a pop-up" on 2026-12-18 and asked for native WordPress components). Sharing has one shape everywhere (docs/ARCHITECTURE.md section 9, "Screens"): one state (`assets/src/components/useShare.js`) drawn by the account list with tick boxes (`AccountList.js`), one "When" row (`WhenRow.js`), one button whose label says what it does ("Share now", "Schedule", "Submit for approval"; `share.js`), the short share (`QuickShare.js`: block editor sidebar, classic box, the step after publishing) and the composer (`Composer.js`: a page on Social Posts and for a standalone record, a dialog over an edit screen). An account posts the item's own content until "Customise for this account" is on (`AccountFields.js`); settings that are not wording (what an event goes out as, the embed switch, image fixes) sit beside that switch, never behind it; a live post shows its fields only after "Edit the live post". Keep these when adding to the screens: use only stable WordPress components (ESLint's `@wordpress/no-unsafe-wp-apis` refuses `__experimental` and `__unstable` ones, so no `HStack`, `VStack`, `ToggleGroupControl` or `ConfirmDialog`; `Layout.js` and `Confirm.js` stand in); add no bundled JavaScript package (the release SBOM lists what is bundled), and list a package WordPress provides in `eslint.config.mjs` under `import/core-modules`; style in the nested form of `assets/src/style.scss` (the class pattern refuses a literal `__` or `--`, so WordPress's own BEM classes cannot be named: use a wrapper of your own or a role selector); a screen that authorises content still hands back `content_hash`/`content_hashes` (through `useShare`'s `run()`), and every action stores what was typed first. Server side: unticking a draft removes it (T20: `TargetAbility::Remove`, truth-table column 30 on the Create path with `edit_post`, `Workflow::remove()`, the port `Workflow\PlatformRecord` so nothing is removed while an event it made is still on a platform, `POST /items/{id}/targets/{target}/remove`, hook `socdis_target_removed`); Submit (T2) stores the time the author wants and Approve schedules for it, so one time serves posts that go to approval too; an item carries `source_public`. Two conveniences live in the screens only, not in the routes: a post written for social accounts is stored once an account is ticked, and its last account cannot be unticked (the Social Posts list finds a record through its targets). The shared media area drawn in the mock-up was built in Phase 19.
- Phase 19 (2.3.0, shared media; backlog B4; Dave's design choice 2026-12-18: accounts may leave a shared image out, and blog posts and events get a shared media picker that starts from the featured image). The shared list is record meta `socdis_media` (`Media\SharedMedia`, at most 10; absent means the base media as before: none for a social post, the featured image for an attached record, so older hashes hold); `POST /items/{id}` sets it (`media`, or `media_reset` to follow the featured image again) for whoever may `edit_post` the record, filtered through `OverrideInput::usable()`. An account arranges it with `override.extra_media`, `hidden_media` and `media_order` (`SharedMedia::arrange()`); a legacy `override.media` still replaces the whole list. Migration 4 (`ArrangeMedia`) converts open targets' old lists exactly and puts back anything whose resolved content would change; live targets keep theirs, and a live edit keeps all four media fields as sent. Screens: `assets/src/components/MediaStrip.js` (`SharedMediaField` in "The post", `AccountMedia` and `ArrangeDialog` per account); media is no longer behind "Customise for this account", and image fixes sit behind "Convert or crop images for this account" unless an image needs one. The media tools are shown at opacity 0, never `display: none`, so the keyboard and the browser tests reach them.
- Phase 20 (2.4.0; backlog B1 and B8). Discord's connect form lists the bot's servers (field `guild_id`), then, once one is picked, that server's channels the bot may post in, under their category (`Adapters\ListsChoices`, `Discord\ChannelList`, `POST /accounts/connect/choices`, a field's `choices` in `fields()`, Dave's ask 2026-12-18 to pick the server first): worked out from roles and overwrites as Discord documents them, text and announcement channels and open public threads, read with the typed token and never stored; a channel outside the chosen server is refused; typing an ID still works, and connecting still asks Discord for the chosen channel. A Discord account's server is fixed (Dave's ask 2026-12-18: "Allow changing channels (but not servers) for existing accounts"): `Adapters\MovesWithin` (`fixed_setting()`, `place()`, `places()`, `move()`), the account's `place` on `GET /accounts` and `GET /grants` for settings managers (shown read-only on the Settings card, `AccountPlace.js`), `GET /accounts/{id}/places` and `POST /accounts/{id}/move` (connect rate limit, audit `account.move`), and a reconnect naming another server is refused (`ConnectService::keeps_place()`; `GET /platforms` gives `fixed` so the reconnect form shows the server instead of asking). The server's name is kept as the setting `guild_name` (inside the account row's settings, so nothing new for `Uninstaller`). The calendar asks `GET /queue` with `messages` and leaves out a target that makes an event with no message beside it (`EventContent::posts_message()`); the Social Posts list and the dashboard show everything.
- Fourth review (Phase 22, 2.4.0, with `/security-review`; the record is in ARCHITECTURE.md section 10, "Found and fixed in the fourth review"). Keep these when adding code. A disconnect stands: whatever writes an account's status or credentials, or moves it, carries its condition in the query that writes (`AccountRepository::set_status()` and `save_credentials()` leave a disconnected account alone, `move()` writes only the place and only while active); never write an account back from a copy read before a platform call. Platform text is stripped and cut before it is stored, the Bluesky video message included (`Api::message()`, or `wp_strip_all_tags()` and `wp_html_excerpt()` to 300). An IPv6 address is public only inside `2000::/3` (`AddressGuard::GLOBAL_V6`). Builds that ship install npm packages with `--ignore-scripts`. Known and left: the list "Added by the fourth review" in section 10.
