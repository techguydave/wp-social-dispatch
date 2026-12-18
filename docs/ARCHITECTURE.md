# Architecture

Status: the core (sections 2 to 5, 7, 8 and the audit log) is built as of Phase 3, the REST routes and screens marked in section 9 as of Phase 4, the send and poll job handlers, the five platform adapters, the mock adapter and account connection as of Phase 5, and the edit and delete jobs, the daily health job, notifications and the trash rules (threat 23) as of Phase 6, and one record per share with the Social Posts list as of Phase 10 (1.2.0), and event sync (section 13) as of Phase 14 (2.0.0). Platform facts come from [PLATFORM-CAPABILITIES.md](PLATFORM-CAPABILITIES.md).

**Baseline:** WordPress 7.2 is the current stable release. Plugin header: `Requires at least: 7.2`, `Requires PHP: 8.2`, `Update URI: false`. CI tests PHP 8.2 to 8.5 against WordPress 7.2 and trunk (see [Decisions made](#12-decisions-made)).

## 1. Components

```
Block editor sidebar / Social Posts / Settings   (React, @wordpress/scripts)
                 │  authenticated REST: /wp-json/social-dispatch/v1/*
                 ▼
REST controllers ── nonce + capability check on every route
                 ▼
Services:  TargetService · Workflow (state machine) · Permissions · Notifier · AuditLog
                 ▼
Queue (Action Scheduler) ── jobs carry target ID + actor user ID, re-check permissions
                 ▼
Adapter registry ──► Adapter (Discord | Ride with GPS | Bluesky | Facebook | Instagram | Threads | Mock)
                 ▼
Http\Client (the only outbound path; SSRF guard) ──► platform APIs
```

PHP namespace `SocialDispatch\`, PSR-4 from `src/`. Sub-namespaces: `Access` (WordPress glue for permissions: `map_meta_cap`, the target authoriser), `Accounts`, `Adapters`, `Admin`, `Audit`, `Crypto`, `Database` (schema and migrations), `Events` (events plugins and the dates made on platforms, section 13), `Grants`, `Http`, `Permissions`, `PostTypes`, `Queue`, `Rest`, `Support`, `Targets`, `Workflow`. `Permissions` and `Workflow` hold only rules with no WordPress calls, so the unit suite covers them fully; mutation testing covers them.

## 2. Data model

Five custom tables, created with `dbDelta` and versioned by the `socdis_db_version` option. Each migration is a numbered class run in order.

### `{prefix}socdis_accounts`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint, PK | |
| `platform` | varchar(32) | Adapter slug |
| `label` | varchar(190) | Admin-assigned; escaped on output |
| `remote_id` | varchar(190) | Page ID, IG user ID, DID, Discord channel ID |
| `remote_name` | varchar(190) | Handle or Page name for display |
| `credentials` | longtext | Encrypted JSON (tokens, app password, bot token). Never returned by any API |
| `token_expires_at` | datetime, null | Drives health checks |
| `status` | varchar(20) | `active`, `needs_reconnect`, `disconnected` |
| `settings` | longtext | JSON: `require_different_approver` (default true), template override, Discord server ID |
| `health` | longtext | JSON: last check, last error (scrubbed), quota snapshot |
| `created_by`, `created_at`, `updated_at` | | |

Unique key on (`platform`, `remote_id`). Disconnecting sets `status = disconnected` and wipes `credentials`; the row stays so grants and targets keep their reference.

### `{prefix}socdis_targets`

One row per item × account.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint, PK | |
| `item_id` | bigint | The share's `socdis_social_post` record (since 1.2.0; before, a shared post's own ID) |
| `account_id` | bigint | |
| `author_id` | bigint | User who created the target; `0` when orphaned |
| `author_name` | varchar(190) | Snapshot, shown when the author is deleted |
| `last_draft_editor_id` | bigint, null | Last user who edited under Create rights |
| `state` | varchar(24) | See section 3 |
| `override` | longtext, null | JSON: `text`, `media` (ordered attachment IDs), `alt` (per attachment), `link`, and since 1.4.0 `edits` (per image attachment: `type` to convert to, `fit` to make it small enough, `crop` as `[x, y, width, height]` shares of the image), since 1.5.0 `embed` (present only when the embed is on: optional `title`, `description` and `color` as 0xRRGGBB; a missing field follows the post), and since 2.3.0 `extra_media` (attachment IDs this account adds to the shared media), `hidden_media` (shared attachment IDs it leaves out) and `media_order` (the order of all of them). `media`, when present, still replaces the whole list, as before 2.3.0. `null` fields inherit the item's base content |
| `scheduled_at` | datetime (UTC), null | `null` inherits the item's schedule |
| `authorized_by` | bigint, null | User whose approval or direct send authorised publication |
| `authorized_via` | varchar(10), null | `approve` or `send` |
| `authorized_hash` | char(64), null | SHA-256 of the resolved content at authorisation |
| `remote_id`, `remote_url` | varchar | Set on `sent` |
| `remote_state` | longtext, null | JSON: container IDs and poll progress during `sending`; since 2.0.0 also `repost_hash` while a delete-and-repost waits for its delete (T19); since 2.0.1 also `edit` while an edit of a live post is on its way: the hash of the content the edit was agreed for, the dates of an event, and the time (T14) |
| `attempts` | smallint | Send or delete attempts in the current run |
| `last_error` | text, null | Scrubbed, user-safe message |
| `rejection_comment` | text, null | |
| `sent_at`, `deleted_at`, `created_at`, `updated_at` | datetime | |

Unique key on (`item_id`, `account_id`). Indexes on `state`, `account_id`, `author_id`, `scheduled_at`.

**One record per share (since 1.2.0, Phase 10).** Every share has a `socdis_social_post` record, and its targets point at it. Post meta `socdis_kind` says which kind it is: `standalone` (written on the "Add Social Post" screen; a record with no kind, from before 1.2.0, is standalone) or `attached`, which announces another WordPress post whose ID is in `socdis_source`. A post has at most one attached record, made by `POST /items/{id}/targets` when the first account is added by someone allowed to add it, and the record keeps a copy of the post's title for search and for when the post is gone. Migration 2 (`AttachRecords`) gave every share made before 1.2.0 a record and moved its targets there; it runs once, under a lock (`socdis_migration_lock`), and is safe to repeat. `SocialDispatch\PostTypes\Records` reads and makes records.

**Base content versus override.** The item's base text and media live on the WordPress post: a standalone record's own content, or, for an attached record, the post it announces (its title, featured image and link, exactly as before records existed, so content approved before the migration keeps its hash). A target's effective content is base merged with its override. Every edit made through a target, including an approver's, writes only to that target's `override`.

**Shared media (since 2.3.0, Phase 19, backlog B4).** The media every account posts is one ordered list on the record, post meta `socdis_media` (a JSON list of at most 10 attachment IDs, `SocialDispatch\Media\SharedMedia`). Where it is absent the base media is what it was before: a standalone record's none, an attached record's featured image. So a share made before 2.3.0 keeps its hash, and a blog post or an event follows its featured image until someone chooses its shared media in the composer; choosing "Use the featured image again" deletes the meta. Each account arranges the shared list without copying it: `extra_media` adds images for that account only, `hidden_media` leaves shared ones out, and `media_order` orders all of them (`SharedMedia::arrange()`: the shared list minus what is left out, then the extras, then sorted by `media_order` with anything it does not name kept at the end). With none of the three the account posts the shared list unchanged, so a later change to the shared list reaches it. The arranged list is the resolved content's `media`, so it is in the hash: changing the shared list after approval asks for approval again on every account it reaches, as a changed featured image always did. A live post keeps its arrangement as sent (`TargetsController`), because a platform does not let a sent file be swapped.

Migration 4 (`ArrangeMedia`) turns the per-account lists written before 2.3.0 (`override.media`) into this shape without changing what any account posts: on a social post whose accounts all have a list of their own and that has no shared list yet, the images every list has in common, in the first list's order, become the shared list; then each account still open (draft, waiting, approved, scheduled or failed) gets the extras, left-out images and order that rebuild its old list exactly. The migration resolves each account before and after and puts everything back where the two differ. A live account keeps its old list, which still resolves as before.

### `{prefix}socdis_grants`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint, PK | |
| `account_id` | bigint | |
| `principal_type` | varchar(4) | `role` or `user` |
| `principal` | varchar(190) | Role slug or user ID |
| `action` | varchar(10) | `create`, `send`, `approve`, `manage`, `delete` |
| `granted_by`, `created_at` | | |

Unique key on (`account_id`, `principal_type`, `principal`, `action`). Grants for a disconnected account stay in the table and are ignored.

### `{prefix}socdis_audit_log`

Append-only. `id`, `created_at`, `user_id`, `user_login` (snapshot), `event`, `account_id`, `target_id`, `item_id`, `result` (`ok`, `denied`, `error`), `context` (JSON, scrubbed), `ip_hash`. No update or delete code path exists except the retention pruner.

**Titles are plain text (since 2.0.0).** A shared post is announced with its title as its author typed it: `EffectiveContent::plain_title()` takes the stored `post_title`, drops tags and turns HTML entities into their characters. `get_the_title()` is for web pages: it gives `Cool Event &#8211; Rad Edition` for a title typed with a hyphen, and a platform would show that letter by letter. The same goes for the title and description a link card or an embed takes from the post, and for the titles the screens list. Because the title is part of the content hash, a share whose title held such characters and that was approved under 1.x but not yet sent asks for approval again, and a live event with such a title counts as behind until its next update, which also puts the title right on the platform.

**Media edits (since 1.4.0, Phase 12).** An author converts, shrinks or crops an image for one account by pressing a button; nothing is converted on its own. The edit is stored in the target's `override.edits` and is part of the resolved content, so the content hash covers it and a changed crop after approval needs approval again (threat 6). A target without edits resolves exactly as before 1.4.0, so earlier approvals keep their hash. At send time `Media\Preparer` writes the prepared file with WordPress's image editor into `uploads/social-dispatch/` under a name derived from the attachment, its file and the edit, and the adapter sends that file in place of the original (same attachment ID and alternative text). Converting to JPEG flattens transparency onto white and keeps the first frame of an animation; "make smaller" lowers quality, then size, until the file is under the platform's limit. Prepared files are reused while they are used and removed 30 days after their last use. `Adapters\Capabilities` gained `image_ratio_min` and `image_ratio_max` (Instagram: 4:5 to 1.91:1), and an image outside them is flagged with crop as the fix.

**Embeds (since 1.5.0, Phase 13).** On a platform whose `Capabilities::embeds` is true (Discord, and the mock platform for tests), an author can send the post as one embed: a card with a title, a description, a colour, the account's link and its first image. The setting lives in the target's `override.embed`; its title and description follow the post behind the link (`ContentBuilder::link_card`: the title and the excerpt, or the start of the text, of a published post on this site; nothing for a draft, threat 20) until changed for that account. `EffectiveContent` adds `embed` to the resolved content only when it is on, so the content hash covers it (a change after approval needs approval again, threat 6) and targets without one keep their hash. `Validator` checks it against Discord's limits. A live post's embed can be changed with its text and link; its files and image edits stay as sent. Since 2.0.0 (Dave's ask 2026-12-15), where the post gives neither a title nor a description (a social post written in the plugin, a draft, a link to another site), turning the switch on fills the card from the text the account already posts: the first line as the title, which is what opens the link, and the rest as the description; a first line longer than a title may be goes into the description whole. That is done once, in the screen (`embedFromText()` in `assets/src/components/EmbedFields.js`), and stored as the account's own title and description; a card the post fills is left following the post.

**Which post describes a link (since 2.0.1).** A target's link is its author's to set, and WordPress reads an address such as `?p=123` as any post of any type. Until 2.0.1 a link card or an embed took its title and description from whatever published post the link led to, so an author could point a target at a published post that no visitor can open (a reusable block, a form entry, another person's social post) and read its title and the start of its text in the embed's fields and in what was sent (threat 20). A post now describes a link only when it is the post the target shares, whatever its type (whoever sees the target sees that post already), or a published post without a password whose type the site shows to visitors (`EffectiveContent::described_by()`). The shared post says nothing before it is published, as before. `embed_defaults` in a target's view is filled by the same rule.

**What an embed takes from the post is approved with it (since 2.0.1).** The hash held the embed's own settings and nothing of what the embed took from the post, so whoever could edit that post could change the card after it was approved: a new excerpt went out under the old approval (threat 6). The resolved content now carries `embed_from` when an embed goes out (an event alone carries none) and follows a post for its title or its description: the post's title as plain text, and the SHA-256 of the text the description is cut from (the excerpt, or the content of a post without one). It is a digest of that text and not the description itself, because how a description is cut depends on the language and the shortcodes of the request, and a hash has to come out the same on a screen and in a queued job. The price is breadth: for a post without an excerpt, a change anywhere in its text asks for approval again, not only a change to the lines the card shows. A field written for the account follows nothing and adds nothing, and content without `embed_from` resolves as it did before, so every other share keeps its hash. There is no migration, as with plain titles in 2.0.0: a share whose embed follows the post, approved before 2.0.1 and not yet sent, goes back for approval when its job runs (T9a) and cannot be retried after a failure without a new approval; a live "event and a message" share with such an embed counts as behind until its next update, and its series gets no new dates until then.

### `{prefix}socdis_event_occurrences`

Since 2.0.0 (migration 3, `CreateOccurrences`). One row per date of an event that a target made on its platform (section 13); a single event has one row. `id`, `target_id`, `occurrence_key` (`single`, or `dYYYYMMDD` in the event's own time zone, with `-2`, `-3` for further dates on the same day), `starts_at`, `ends_at` (UTC), `remote_id`, `remote_url`, `status` (`live`, `deleted`, or `orphaned` for a date that is gone from WordPress but still on the platform), `content_hash` (the target's hash when the date was last sent), `created_at`, `updated_at`. Unique on (`target_id`, `occurrence_key`). The target's own `remote_id` and `remote_url` point at the first date still to come. The key `message` (`OccurrenceRow::MESSAGE`) is not a date: it is the one message posted beside the event when the share is "an event and a message" (section 13), and the queries that list dates leave it out.

### Other storage

- **Post type `socdis_social_post`:** `public => false`, `publicly_queryable => false`, `exclude_from_search => true`, `has_archive => false`, `rewrite => false`, `query_var => false`, `show_in_rest => false`, `show_in_nav_menus => false`, `can_export => false`, `show_ui => true` under the plugin's menu. Excluded from core sitemaps by filter. Reachable only through the plugin's REST routes and, in the admin, the Social Posts screens (section 9).
- **Taxonomy `socdis_media_collection`** (since 1.4.0): one term, "Social Dispatch", on attachments chosen in the plugin's picker. Not public, no UI of its own; the Media Library's list view gains a filter for it. Removed at uninstall.
- **Files:** `uploads/social-dispatch/` holds prepared images (above) and an empty `index.php`. Removed at uninstall.
- **Post meta:** `socdis_kind` and `socdis_source` on records (above), `socdis_event_review` on the record of an event with an update that waits for approval, since 2.3.0 `socdis_media` on a record with shared media (section 2), and since 2.0.1 `socdis_event_saved` on the record of a shared event: who saved it last, and when (section 13). Only the plugin's code writes them, and it reads them by their exact key (section 10, third review). Removed at uninstall.
- **Options:** settings (since 2.0.0 also `event_window`, how many dates of a repeating event are kept on a platform: 1 to 12, default 4), per-platform templates, enabled post types, app credentials (encrypted), `socdis_db_version`, `socdis_migration_lock` while a migration runs.
- **Transients:** OAuth `state` records, per-user rate-limit counters.
- **User meta:** `socdis_notices`, each user's pending admin notices (at most 20; dismissing one removes it). Removed at uninstall.

## 3. Per-target state machine

States: `draft`, `pending_approval`, `approved`, `scheduled`, `sending`, `sent`, `failed`, `syncing_edit`, `deleting`, `deleted`, `delete_failed`.

`approved` means authorised but with no send job queued (the result of unscheduling). `scheduled` means authorised with a job queued; "send now" is `scheduled` with the time set to now.

```
draft ──submit──► pending_approval ──approve──► scheduled ──job──► sending ──► sent
  │  ▲                 │  │                       │   ▲               │
  │  └──reject─────────┘  └──withdraw──► draft    │   └─reschedule    └──► failed ──retry──► scheduled
  └──send (Send grant)───────────────────────────►┘   unschedule ──► approved
sent ──edit──► syncing_edit ──► sent          sent ──delete──► deleting ──► deleted | delete_failed
```

| # | From | To | Trigger | Grant needed | Guards | Side effects |
|---|---|---|---|---|---|---|
| T1 | (none) | `draft` | Add account to item | Create | Can edit the item; account active | Audit `created` |
| T2 | `draft` | `pending_approval` | Submit | Create | Can edit the item; content validates; a wanted time is in the future, or now | Store the time the author wants it sent, or clear it (since 2.2.0); notify approvers; audit |
| T3 | `draft` | `scheduled` | Send now or schedule | Send | Can edit the item; content validates; content is what the user was shown | Record authorisation (`send`); queue job; audit |
| T4 | `pending_approval` | `scheduled` | Approve | Approve | Different-approver rule; content validates; content is what the user was shown | Record authorisation (`approve`); queue job for the time stored with the target, or for now when there is none or it has passed; notify author; audit |
| T5 | `pending_approval` | `draft` | Reject | Approve | Comment required | Store comment; notify author; audit |
| T6 | `pending_approval`, `approved`, `scheduled`, `failed` | `draft` | Withdraw | Create | Can edit the item | Cancel job; clear authorisation; audit |
| T7 | `scheduled` | `approved` | Unschedule | Manage or Send | | Cancel job; audit |
| T8 | `approved`, `scheduled` | `scheduled` | Reschedule | Manage or Send | New time in the future, or now | Re-queue job; audit |
| T9 | `scheduled` | `sending` | Job starts | (system) | Authoriser still holds Approve or Send; content hash matches; account active | Atomic claim of the row |
| T9a | `scheduled` | `pending_approval` | Job starts, authoriser lost the right | (system) | | Clear authorisation; notify approvers; audit `authorization_revoked` |
| T10 | `sending` | `sent` | Publish (or final poll) succeeds | (system) | | Store remote ID and URL; notify author; audit with platform response |
| T11 | `sending` | `scheduled` | Retryable error | (system) | Attempts below the limit | Re-queue with backoff |
| T12 | `sending` | `failed` | Permanent error or attempts exhausted | (system) | | Store error; notify author; audit |
| T13 | `failed` | `scheduled` | Retry | Manage or Send | Authorisation hash still matches | Reset attempts; queue job; audit |
| T14 | `sent` | `syncing_edit` | Save edit | Manage | Platform supports edit; content validates; the content before the change is what the user was shown | Store what the edit is for (`remote_state.edit`); queue edit job; audit |
| T15 | `syncing_edit` | `sent` | Edit job ends | (system) | | On failure, and when the content is no longer what the edit was agreed for (nothing is sent then), the override reverts to the last synced content and `last_error` is set; audit either way |
| T16 | `sent`, `delete_failed` | `deleting` | Delete | Delete | Platform supports delete | Queue delete job; audit |
| T17 | `deleting` | `deleted` | Delete succeeds, or platform says already gone | (system) | | Keep the row; audit |
| T18 | `deleting` | `delete_failed` | Delete fails | (system) | | Store reason; audit |
| T19 | `sent` | `deleting` then `scheduled` | Delete and repost | Delete and (Send or Approve) | Explicit confirmation; content is what the user was shown; through Approve without Send, the different-approver rule | After `deleted`, a new authorisation is recorded for the actor, for the content they agreed to, and a send job is queued; if the delete fails the flow stops at `delete_failed`, and if the actor may no longer authorise the content by then, at `deleted` |
| T20 | `draft` | (none) | Remove the account from the item | Create | Can edit the item; nothing the target made is still on its platform | Delete the row and what is recorded for it; audit `target.remove`; fire `socdis_target_removed` |

Rules that hold for every transition:

- Transitions happen only in `Workflow`: `apply()` for user transitions, `begin_send()` for T9 and T9a, `record()` for what jobs report (T10 to T12, T15, T17, T18 and the second half of T19), `create()` for T1 and `remove()` for T20. Each takes the target, the transition and the actor, checks the table above, and writes state, audit entry and job changes in one database transaction, with a conditional `UPDATE ... WHERE state = %s` as the claim (for T20, a `DELETE` with the same condition). No other code writes `state` or deletes a row.
- **A draft can be taken off its item again (T20, since 2.2.0).** Until 2.2.0 an account added to a post stayed on it for good, as a draft at least. The screens now list accounts with a tick box, and clearing the box of a draft removes its target: the row goes, with the text and settings written for that account, and the account can be added again later as a new draft. Nothing else can be removed. A target that is waiting, scheduled or failed is withdrawn first (T6), and a post that is live is deleted from its platform (T16), which keeps its row and its history. A draft is not always untouched: the send of a repeating event can fail after some of its dates were made, and withdrawing it then leaves a draft whose events are still on the platform. `Workflow` asks `PlatformRecord::holds()` (the occurrence rows, section 13) and refuses such a draft with the reason `still_on_platform`, because without the row nothing in WordPress would know those events and nobody could delete them from here (threat 23). The way out is to share it again and then delete it from the platform.
- **The author of a post that needs approval says when it should go out (since 2.2.0).** T2 takes the same `scheduled_at` as T3 and stores it with the target; T4 has always scheduled an approved target for the time stored with it. Until 2.2.0 T2 ignored the time, so a post that went for approval was sent the moment it was approved, unless an earlier round had left a time behind. A submit without a time now clears what was left: one "When" on the screens means the same for every account, whether the post is sent directly or approved first. An approval that comes after the wanted time sends at once.
- T9 also returns the target to `pending_approval` (T9a) when its content no longer matches the authorisation hash. On an account that is no longer active, T9 is followed at once by T12.
- An edit made in `draft`, or in `pending_approval` by someone without Approve, is an edit under Create rights and sets `last_draft_editor_id`. An Approve holder's edit of a pending target is a review edit (section 4.2).
- A target on a disconnected account is read-only: every transition is refused.
- Trashing or deleting the WordPress item performs no transition and deletes nothing from a platform. For an attached record this covers both the record and the post it announces: trashing either stops sending, and the record is never trashed along with the post. Target rows are kept. While the item is in the trash, or once it is gone, nothing is submitted, approved or sent from it (the "content validates" guard refuses, and a send job that was already queued fails with the reason; restoring the post and retrying sends it). The user who trashed or deleted the item gets a warning notice when it has live or queued targets, linking to the item's targets, and the removal is audited (`item.trashed`, `item.deleted`). Live targets of a removed item stay visible to those who could see them (`GET /items/{id}` answers with `status` `trash` or `deleted`), so they can still be deleted from their platforms.
- Editing a target's content in `approved`, `scheduled` or `failed` is not possible in place. The author withdraws it to `draft` first (T6), which clears the authorisation. This keeps "what was approved" equal to "what is sent"; T9 also verifies the hash as a second line of defence.
- **An authorisation is for the content its giver was shown (since 2.0.0).** The stored content can change between the moment a screen loads it and the click on Approve or Send: an author saves a pending post again, or someone adds an account to a draft. Every full view of a target therefore carries `content_hash`, the hash of the resolved content, and the screens send it back with the action. `Workflow` takes it as `seen_hash` on T3, T4, T14 and T19 and refuses the transition with the reason `content_not_as_seen` (`422`, audited as denied) when the content is no longer that; the screen then shows the content as it is now and the person decides again. A request that names no hash is taken at its word, as before 2.0.0: the check protects a person from a change they did not see, and a script has seen nothing it could be held to. For T19 the agreed hash waits with the delete in `remote_state.repost_hash` and becomes the hash of the new authorisation, so content that changed while the delete ran goes back for approval at T9a instead of being posted.
- **An edit of a live post is carried out as it was agreed, or not at all (since 2.0.1).** T14 answers at once and its job runs later, on another try up to hours later. Until 2.0.1 the job sent whatever the content had become by then, so a change somebody else made in between went out under the rights of whoever had pressed the button (threat 6). T14 now stores what the edit is for in `remote_state.edit`: the hash of the content, for an event the start and end of each of its dates (the hash of a series leaves them out, section 13), and the time. When the job runs and the content is no longer that (`EffectiveContent::stands()`), it sends nothing: the edit ends as not applied, like a failed one (T15, audited as denied with the reason `content_changed`), and the person is asked to look at the content again and make the change once more. An edit queued before 2.0.1 names no content and is carried out as before.

## 4. Permissions

### 4.1 Model

- Six per-account actions: `view` (since 2.1.0), `create`, `send`, `approve`, `manage`, `delete`.
- One global capability, `socdis_manage_settings`, added to the Administrator role on activation.
- Grants go to roles and to users. A user's effective grants on an account are the union of their user grants and the grants of every role they hold.
- Setting "administrators get all grants" (default on): users with `socdis_manage_settings` are treated as holding every action on every active account. Turning it off leaves them only `socdis_manage_settings`.
- Checks read `current_user_can( 'socdis_send', $account_id )`. `map_meta_cap` resolves the six meta capabilities, plus target-level ones such as `current_user_can( 'socdis_approve_target', $target_id )`, to `exist` or `do_not_allow` using `Permissions\Resolver`. `user_has_cap` is not used to add capabilities, so nothing can be granted by editing role data.
- Results are cached per request and flushed on any grant change.
- **Networks (since 2.0.1).** Tables, grants and settings are per site, and a grant names a user by ID. On a network of sites, taking a user off a site removes only their roles there: the account and its ID stay, and WordPress lets every signed-in user of the network reach every site's REST API. So someone who is not a member of the site holds nothing on it, whatever is stored for them: `Resolver` asks `UserDirectory::belongs()` before anything else, the "administrators get all grants" setting included. A member is whoever has a roles record on the site, the record WordPress reads their roles from (someone with "no role for this site" still has one), or is a super admin. A user's own grants are removed when they are taken off the site (`remove_user_from_blog`, audited as `user.removed`), so they cannot come back to life when the user is added again; the daily job removes the rows of a removal the plugin was not loaded to see, and only for a user who is known to have left (`WpUserDirectory::has_left()`), never because a lookup failed. A grant can be given only to a member of the site (refused with the reason `not_a_member`); taking one away stays possible for anyone. Targets keep their author, who still exists. On a single site everyone is a member and nothing changes.

### 4.2 Implication rules

| Rule from the brief | Verdict |
|---|---|
| Send includes Create | **Confirmed.** Implemented as an implication when resolving effective grants. |
| Approve: view and edit pending targets, not create | **Confirmed.** |
| Manage: view sent, scheduled and failed; retry only what was approved or sent before | **Confirmed, made precise.** A `failed` target always had an authorisation, so the real test is that its authorisation is still valid: T13 requires the stored content hash to match. |
| Delete: view sent targets | **Confirmed.** Also covers `deleting`, `delete_failed` and `deleted`, so the user can see the outcome. |
| Delete and repost needs Delete and (Send or Approve) | **Confirmed, made precise** (2.0.1). Through Approve alone it is an approval, so the different-approver rule applies to it. See below. |
| Grants never carry over between accounts | **Confirmed.** Every check takes an account ID; there is no platform-level grant. |
| Require a different approver, on by default | **Refined** (decided 2026-12-13). See below. |
| Only `socdis_manage_settings` can change grants; no self-escalation | **Confirmed, extended.** A user with `socdis_manage_settings` may change their own grants (the brief's Example 10 needs this), but nobody may grant or revoke `socdis_manage_settings` through the plugin. |
| Partial visibility shows label and state only | **Confirmed.** |

**Additions the brief did not state**

1. **Create is tied to the item.** Create-based actions (view, edit, submit, withdraw, send and, since 2.2.0, remove) also require WordPress's own `edit_post` on the item. Otherwise a Contributor with Create on an account could read every other author's drafts for that account. Since 2.1.0 Create includes View (addition 5), which shows a colleague's post once it is submitted, without `edit_post`; drafts stay closed. Approve, Manage and Delete do not require `edit_post`. For an attached record (since 1.2.0) the item is the post it announces: `edit_post`, `delete_post` and `read_post` on the record are mapped to the same capability on that post (`map_meta_cap`), so the rule names the same post it did before records existed. Once that post is deleted, the record's own rules apply.
2. **Send holders may also reschedule, unschedule and retry.** They could achieve the same by withdrawing and sending again, so denying it adds friction without adding safety.
3. **No in-place edits after authorisation** (section 3).
4. **The revocation rule in Example 13 applies to Send as well as Approve.** If the user whose direct send authorised a scheduled target has lost Send by run time, the target goes to `pending_approval`.
5. **View only (since 2.1.0, Dave's decision 2026-12-17).** A sixth right, `view`, lets someone look at an account's posts without changing anything: the account shows on every screen (menus, Social Posts, the share box, calendar, dashboard widget), and so does the content of each of its targets from the moment it is submitted (`pending_approval` and every later state). A draft is left out: it is still its author's own, and Create's rule above keeps colleagues out of it. Every other right includes View (`Action::implies()`), so holding Create, Send, Approve, Manage or Delete on an account also shows its submitted posts. That widens what those rights saw before 2.1.0: someone with Create alone now also sees a colleague's post once it is submitted, and someone with Approve or Delete alone sees the account's scheduled and sent posts. No role starts with View; it is handed out on the Settings screen like the others.

**Rule: "require a different approver"**

The brief says whoever created or last edited a target cannot approve it, but it also has approvers editing pending targets and then approving them (Examples 2 and 4, and end-to-end test 1). Read literally, an approver's own review edit would block their approval.

Decided rule: holding Approve is enough to edit a pending target and then approve it. When the account's setting is on, a user cannot approve a target if they are its author, or the last person to edit it **under Create rights** (`last_draft_editor_id`). An edit made to a pending target under Approve is a review edit: it is audited and the author is told the content changed, but it does not block approval.

So Omar (Create and Approve on Instagram) cannot approve targets he authored or edited as an author while the setting is on, which is Example 8. Sara and Raj can fix and approve, which is Examples 2 and 4.

Since 2.0.1 the rule also covers delete and repost (T19). Through Approve alone, T19 records a new authorisation for whoever asked, which is an approval of the content as it now stands. Until 2.0.1 the rule was asked on the Approve button only, so an author who held Approve and Delete, and not Send, could have a post approved by a colleague, change its text, and post the change through delete and repost on their own word (threat 5). A user the rule blocks may now delete and repost only when they also hold Send, which lets them post their own content in any case (T3). The rule is asked when the request is made (`Permissions\Policy`) and again when the delete has run (`Workflow::plan_repost()`, through `Authorizer::blocked_as_approver()`), because the Send that let an author ask may be gone by then. A plain delete is not affected, and neither is an account whose setting is off.

### 4.3 Truth table

Legend for grants: `V` view, `C` create, `S` send, `A` approve, `M` manage, `D` delete. `Y` allowed, `·` denied.

Every right but View includes View (section 4.2), so a row with `V` added is the same row: the table prints `V` once, on its own, and the 32 combinations of the other five.

Preconditions that apply on top of the table:

- The account is `active`. On a disconnected account only `view_content` remains.
- Columns allowed **through `C`** also need `edit_post` on the item.
- `approve` also needs the different-approver rule to pass when the account has it on.
- `delete_and_repost` reached through `A` without `S` needs that rule to pass as well (since 2.0.1, section 4.2).
- `edit_content` in `sent` needs a platform that supports editing; `retry` needs a valid authorisation hash.
- `remove` (since 2.2.0) also needs that nothing the draft made is still on its platform (section 3, T20).
- A grant on one account contributes nothing on any other account.
- On a network, the user is a member of the site (section 4.1). Anyone else is on the row `none`.

The table is generated from the rule list that will live in `Permissions\TruthTable::rules()`. The PHPUnit data provider reads the same list, so the document and the tests cannot drift.

Columns:

- **1** `view_content` in `draft`
- **2** `view_content` in `pending_approval`
- **3** `view_content` in `approved`
- **4** `view_content` in `scheduled`
- **5** `view_content` in `sending`
- **6** `view_content` in `failed`
- **7** `view_content` in `sent`
- **8** `view_content` in `syncing_edit`
- **9** `view_content` in `deleting`
- **10** `view_content` in `delete_failed`
- **11** `view_content` in `deleted`
- **12** `edit_content` in `draft`
- **13** `edit_content` in `pending_approval`
- **14** `edit_content` in `sent`
- **15** `submit` in `draft`
- **16** `withdraw` in `pending_approval`
- **17** `withdraw` in `approved`
- **18** `withdraw` in `scheduled`
- **19** `withdraw` in `failed`
- **20** `send` in `draft`
- **21** `approve` in `pending_approval`
- **22** `reject` in `pending_approval`
- **23** `reschedule` in `approved`
- **24** `reschedule` in `scheduled`
- **25** `unschedule` in `scheduled`
- **26** `retry` in `failed`
- **27** `delete` in `sent`
- **28** `delete` in `delete_failed`
- **29** `delete_and_repost` in `sent`
- **30** `remove` in `draft`

| Grants | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 | 18 | 19 | 20 | 21 | 22 | 23 | 24 | 25 | 26 | 27 | 28 | 29 | 30 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| `none` | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| `V` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| `C` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | · | · | · | · | · | · | · | · | · | · | Y |
| `S` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | · | · | · | Y |
| `A` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | · | · | · | · | · | · | · | Y | Y | · | · | · | · | · | · | · | · |
| `M` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | Y | · | · | · | · | · | · | · | · | Y | Y | Y | Y | · | · | · | · |
| `D` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | Y | Y | · | · |
| `CS` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | · | · | · | Y |
| `CA` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | · | Y | Y | · | · | · | · | · | · | · | Y |
| `CM` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | Y | Y | Y | Y | · | · | · | Y |
| `CD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | · | · | · | · | · | · | · | Y | Y | · | Y |
| `SA` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | Y |
| `SM` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | · | · | · | Y |
| `SD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | Y | Y | Y | Y |
| `AM` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | · | · | · | · | · | · | Y | Y | Y | Y | Y | Y | · | · | · | · |
| `AD` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | · | · | · | · | · | · | · | Y | Y | · | · | · | · | Y | Y | Y | · |
| `MD` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | Y | · | · | · | · | · | · | · | · | Y | Y | Y | Y | Y | Y | · | · |
| `CSA` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | Y |
| `CSM` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | · | · | · | Y |
| `CSD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | Y | Y | Y | Y |
| `CAM` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | · | · | · | Y |
| `CAD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | · | Y | Y | · | · | · | · | Y | Y | Y | Y |
| `CMD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | Y | Y | Y | Y | Y | Y | · | Y |
| `SAM` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | Y |
| `SAD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y |
| `SMD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | Y | Y | Y | Y |
| `AMD` | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | · | · | · | · | · | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | · |
| `CSAM` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | · | Y |
| `CSAD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y |
| `CSMD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | · | Y | Y | Y | Y | Y | Y | Y | Y |
| `CAMD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | · | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y |
| `SAMD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y |
| `CSAMD` | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y |


### 4.4 Visibility

- **Accounts:** a user sees an account only if they hold at least one effective grant on it.
- **Items:** a user sees an item in plugin screens if they can `edit_post` it or can view the content of at least one of its targets.
- **Targets on a visible item:** for each target the user may not `view_content`, the API returns only `account_label`, `platform` and `state`. No text, media, schedule, author, error text or remote URL, and no actions.
- **Uniform denial:** every route that takes an item, target, account or grant ID returns the same `403` body whether the ID does not exist or the user lacks rights. Users with no grants at all see no menus and get `403` from every route.

### 4.5 How the required examples map

| Example | Decided by |
|---|---|
| 1 Bob | Row `C`; account visibility |
| 2 Sara | Row `A` on Instagram; row `AMD` on Threads |
| 3 Jane | Row `CS` gives T3 on FB-A; row `C` gives T2 on Bluesky. "Publish item" applies the best transition per target |
| 4 Raj | Row `A`; no `edit_post` needed |
| 5 Lee | Row `M` |
| 6 Kim | Row `D` |
| 7 Maya | Union of role and user grants, then row `CS` on Discord |
| 8 Omar | Different-approver guard on T4, and since 2.0.1 on T19 where it is reached through Approve alone |
| 9 Pat, Sara | Column `delete_and_repost`: rows `MD` and `AMD` |
| 10 Admin, setting off | `socdis_manage_settings` only; row `none` until granted |
| 11 No grants | Section 4.4, uniform denial |
| 12 Revoked while pending | Row `none` for Bob; the target stays `pending_approval` |
| 13 Revoked before send | T9a |
| 14 Mixed visibility | Section 4.4 |
| 15 Bulk approve | Each target is checked alone; the response lists `done` and `skipped` with reasons |
| 16 Self-escalation | Grant routes require `socdis_manage_settings`; denial is audited |
| 17 Removed account, deleted user | Disconnected accounts are read-only with grants kept; `deleted_user` hook sets `author_id = 0` and an admin can reassign. On a network, a user taken off the site holds nothing there and their grants are removed (section 4.1) |

## 5. Jobs and queue

Action Scheduler is bundled through Composer. All hooks use the group `social-dispatch`.

| Hook | Arguments | Purpose |
|---|---|---|
| `socdis_job_send` | target ID, actor ID | T9 to T12 |
| `socdis_job_poll` | target ID, attempt | Follow-up for Instagram and Threads containers; attempt 0 is the watchdog for a send that never reported back |
| `socdis_job_edit` | target ID, actor ID | T15 |
| `socdis_job_delete` | target ID, actor ID, repost flag | T17, T18, T19 |
| `socdis_job_health` | (recurring, daily) | Token expiry warnings, revoked-access detection, quota snapshots; also releases edits and deletes stuck for over two hours, and since 2.0.0 gives live repeating events their next dates (section 13) |
| `socdis_job_events` | event post ID, saving user ID | Since 2.0.0: queued 20 seconds after a shared event is saved in WordPress, once per event and user; starts an update of its live targets or makes new dates (section 13). Since 2.0.1 it updates, or asks for approval, only in the name of whoever saved the event last |
| `socdis_job_prune_audit` | (recurring, daily) | Audit retention; since 2.0.1, on a network, also removes the grants of users who are known to have left the site (section 4.1) |

**Every job, before doing anything:**

1. Loads the target and confirms it is in the state the job expects. Otherwise it exits quietly; this makes duplicate and stale jobs harmless.
2. Claims the row with a conditional `UPDATE ... WHERE id = %d AND state = %s`. Zero rows changed means another worker has it.
3. Confirms the account is `active`. Nobody holds a right on an account that is not, so this comes before the next step: a send on such an account fails (T12, `account_not_active`), and an edit or delete ends with "This account is not connected" (T15, T18) and no refusal on record (the order for edits and deletes since 2.0.0; before, they blamed a lost right).
4. Re-checks permission for the recorded actor. Send jobs check the **authoriser** (`authorized_by` still holds Approve or Send, per `authorized_via`). Edit and delete jobs check the actor still holds Manage or Delete. A failed check never publishes: send returns the target to `pending_approval` (T9a). An edit whose actor lost Manage is not sent: the target returns to `sent` with its earlier text (T15, audited as denied). A delete whose actor lost Delete is not sent either; the state machine has no way back from `deleting` to `sent`, so the target ends in `delete_failed` (T18) with the reason, from where someone who holds Delete can retry. Since 2.0.1 an edit is also not sent when the content is no longer what the edit was agreed for (section 3).

**Scheduling.** Times are entered and shown in the site timezone and stored in UTC.

**Retry and backoff.** Adapters classify failures as `retryable` (network error, 5xx, 429), `auth` (token rejected) or `permanent` (validation, 4xx). Retryable failures re-queue with delays of 1, 5, 15, 60 and 180 minutes plus up to 20% jitter, then fail. A 429 uses the platform's own wait (`Retry-After`, `retry_after`, `estimated_time_to_regain_access`) when it is longer. `auth` failures mark the account `needs_reconnect`, fail the target and notify administrators.

Edit and delete jobs (`Queue\SyncJob`) follow the same classes with a shorter leash, because someone is usually waiting for the answer: a retryable failure is tried again up to 4 times with the same delays, and a platform wait longer than an hour ends the job instead. A failed edit puts the earlier text back (T15); a failed delete ends in `delete_failed` (T18). Delete and repost (T19) deletes, then records a new authorisation for the actor and queues a send. That authorisation is for the content the actor agreed to when asking (section 3), so content changed while the delete ran is not posted: the send job returns the target for approval (T9a). If the actor may no longer send or approve (since 2.0.1 that includes an author who lost Send meanwhile and is kept from approving their own content by the different-approver rule), or the content is no longer valid, the target stays `deleted` with the reason. There is no token-refresh job: adapters renew a token when they use it, and the daily health check uses every account's token once a day.

**Rate limits.** As built in Phase 5, the plugin does not keep its own per-account budget: when a platform says the limit is reached, the adapter returns a retryable failure carrying the platform's own wait, and the job is re-queued for then. The health job reads the quotas the platforms publish (Instagram and Threads posts in 24 hours, Threads deletes in 24 hours) and stores them with the account, for display only; the count is refreshed after each Threads delete.

**Asynchronous publishing.** The send job creates the container and checks it once; media that is ready at once (most images) is published in the same job. Otherwise the container's ID is stored in `remote_state` and `socdis_job_poll` is queued for 30 seconds later. Polls repeat once a minute for up to 5 attempts, as Meta recommends, then publish or fail. For a carousel the state holds the item containers until all are ready, then the parent. No web request ever waits on a container.

**Idempotency.** If a send job dies after the platform accepted the post, the retry must not double-post. The send job records "request sent" in `remote_state` before calling the adapter and queues a watchdog poll (attempt 0) for 15 minutes later; a watchdog that finds the marker without a result fails the target with "may have been published, check the platform" instead of posting again. A container that reports `PUBLISHED` is never published a second time. A success whose answer cannot be read is a permanent failure for the same reason.

## 6. Adapter interface

As built in Phase 5 (`src/Adapters/`):

```php
namespace SocialDispatch\Adapters;

interface Adapter {
    public function slug(): string;
    public function name(): string;                        // shown to users, translated
    public function capabilities(): Capabilities;          // this platform's row of the matrix
    public function auth(): AuthStrategy;                  // how accounts connect
    public function validate( Content $content ): array;   // problems in words; empty when sendable
    public function publish( Content $content, Connection $connection ): PublishResult;   // done | pending | failed
    public function poll_status( Target $target, Connection $connection ): PublishResult;
    public function edit( Target $target, Content $content, Connection $connection ): Result;
    public function delete( Target $target, Connection $connection ): Result;
    public function check_health( Connection $connection ): Result;
}

interface AuthStrategy {
    public function type(): string;                        // oauth2 | form
    public function fields(): array;                       // form fields, for type "form"
    public function setup(): array;                        // intro, steps, notes and a link to where the app is created, for the connect form
    public function app(): string;                         // key of the app ID and secret it needs, or ''
    public function authorize_url( ConnectRequest $request ): string;
    public function complete( ConnectRequest $request ): array;   // list<ConnectedAccount>
}
```

- A `Connection` is an account together with its decrypted credentials. It is the only way an adapter reads a token, it registers every credential with the scrubber, and `Connection::update()` is how an adapter stores a renewed token (Bluesky sessions, Threads tokens). There is no separate `refresh()` on the strategy: an adapter renews when it uses a token, which needs no scheduled job; the daily health job calls `check_health()` for every active account, which also renews a token that is due.
- Failures carry one of three kinds, `retryable`, `auth` or `permanent`, and an optional wait (`Failure`). One `Result` type serves edit, delete and health; the separate result classes sketched in Phase 1 had nothing to tell apart.
- `connect/authorize` from the brief lives on `AuthStrategy`. This is what lets Bluesky add an OAuth strategy later beside the app-password one without touching the adapter's publishing code.
- Adapters register through the `socdis_register_adapters` filter, which receives and returns a map of slug to a factory callable or a class name. Core never names a platform outside `Plugin::core_adapters()`.
- Adapters receive an `Http\Requester` (the guarded `Http\Client`) bound to their own host allowlist: `discord.com`, `ridewithgps.com`, `bsky.social` and `video.bsky.app`, `graph.facebook.com`, `graph.threads.com`. They cannot call `wp_remote_*` directly; a Semgrep rule enforces this. Bluesky also gets the public-fetch client, to read a linked page's title for its link card.
- Facebook Pages logs in through `Meta\MetaLogin` (Facebook Login, permissions sent as `scope`) and Instagram through `Meta\UnifiedLogin` (the Instagram API with unified login: the permissions live in a configuration in the Meta app, named by its ID). Both use `Meta\Graph` (requests and error classification); Instagram and Threads share `Meta\ContainerFlow` (create containers, wait, publish). App IDs and secrets are stored encrypted by `AppCredentials` in the options `socdis_app_meta`, `socdis_app_instagram` and `socdis_app_threads`; Instagram's also holds its configuration ID, which is not a secret and is shown again on the form. A strategy says it needs such a setting with `AuthStrategy::app_config()`.
- `Capabilities` is a value object (limits, `can_edit`, `can_delete`, `async`, `counts_graphemes`, `needs_public_media`, media rules). The editor's counters, previews and validation read it through REST, so a new adapter needs no JavaScript changes for basic support.
- `MockAdapter` implements everything in memory or to a log, can be told to fail, delay or go async, and is registered only when the mock platform is on. `Support\MockPlatform` is the one place that decides: `SOCDIS_ENABLE_MOCK_ADAPTER` wins when it is defined (`true` turns it on, anything else off); otherwise it is on only in a CI development build, recognised by the `X.Y.Z-dev.<run>.g<sha>` version that `bin/build-zip.sh --dev` stamps. `bin/version.php` refuses to bump to or tag such a version, so a stable, beta or release-candidate build never turns it on by itself. Tests and dry runs use it. A mock account is added with `POST /accounts/mock` or its form on the permissions screen. Text containing `[fail]`, `[retry]`, `[auth]` or `[async]` makes the mock adapter answer with that outcome; what it "posted" is kept in the option `socdis_mock_log`. Edits and deletes work on that log: `[fail-edit]` or `[retry-edit]` in the new text of an edit, and `[fail-delete]`, `[retry-delete]` or `[auth-delete]` in the text of a live post, make those fail. Its health check always passes and reports a made-up quota (50 posts, 10 deletes a day, counting what the log holds and the option `socdis_mock_deletes`).
- **Events (since 2.0.0).** A platform whose `Capabilities::events` is true makes an event instead of a post: `Content::$event` (`Adapters\Event`: start, end, time zone, all-day, place, coordinates, description, routes) is set, the text is the event's name, and `publish`, `edit` and `delete` each handle exactly one event. `event_description` is the description's limit and `event_routes` says the platform attaches routes. A platform that also posts messages (Discord) keeps its message rules at the top and its event rules in `Capabilities::$event_rules`; `for_event()` returns the rules an event follows and `posts_messages()` says whether there is a choice. Such an adapter implements `Adapters\AlsoMakesEvents`, whose `delete_event()` removes an event while `delete()` removes a message; `publish`, `edit` and `validate` tell the two apart by `Content::$event`. Which dates need a call is decided outside the adapter, by `Events\EventSync` (section 13). `DiscordAdapter` (slug `discord`, a bot token and a channel ID; its event calls are in `Discord\ServerEvents`) and `RideWithGpsAdapter` (slug `ridewithgps`, an API key and an authentication token) are both form strategies.
- **Discord accounts (since 2.0.0).** An account is a bot and one channel. The server is read from the channel when connecting and kept in the account's settings (`kind: bot`, `guild_id`). Messages go to `POST /channels/{id}/messages` with the header `Authorization: Bot …`; forum and media channels are refused, a thread's ID is accepted. A message is edited or deleted in the channel its stored address names, so it is still found after the account is reconnected to another channel. Webhooks were dropped in 2.0.0 (the owner's decision): an account whose settings lack `kind: bot` makes no request and every call answers with an `auth` failure that asks for a reconnect, so the first send, "Check now" or daily health check marks it `needs_reconnect` and tells the administrators once. Reconnecting keeps the account's ID, grants and targets. Since 2.4.0 a bot account's server is fixed (`Adapters\MovesWithin`, the server's name kept as `guild_name`): settings managers see it read-only (the account's `place`), move the account to another channel of it without reconnecting (`ConnectService::move()`), and a reconnect that names another server is refused (`ConnectService::keeps_place()`); an account still on a webhook has no server to keep.
- `Access\AdapterFeatures` tells the permission layer which platforms can edit and delete, from each adapter's `Capabilities`, so an Edit or Delete button appears only where the platform has the feature.
- Future adapters fit the same shape. Strava, for example, would report `can_delete` as true and implement `publish` and `delete` as "append to activity description" and "restore original".

## 7. Credentials and encryption

- Key: a 32-byte key from the first source that applies.
  1. The constant `SOCDIS_ENCRYPTION_KEY` in `wp-config.php`, a base64-encoded 32-byte value. If it is defined but malformed, there is no key: someone who set it asked for a pinned key, so the plugin does not quietly fall back.
  2. Otherwise, a key derived from WordPress's own `LOGGED_IN_KEY` and `LOGGED_IN_SALT` with HKDF-SHA256 (key as input, salt as HKDF salt, context `social-dispatch/credential-key/v1`). This needs no setup. The same pair is what Site Kit and the WordPress Secrets API proposal fall back to.
  3. Otherwise there is no key: connecting accounts and saving app secrets is refused, and the plugin's screen shows the exact line to add with a freshly generated key.
- Salt rules: the constants are read directly, never through `wp_salt()`. When a salt is missing, the placeholder or a copy of another salt, WordPress generates one and stores it in the database, and a key derived from that would sit beside the data it protects (attacker X5). So both values must be defined, at least 32 characters, not the placeholder, and not equal to any other salt constant; otherwise step 2 is skipped.
- Salt changes: a site on the derived key loses access to every stored credential if `LOGGED_IN_KEY` or `LOGGED_IN_SALT` changes (some hosts and security plugins rotate them, as does `wp config shuffle-salts`). Nothing is corrupted: the stored key id no longer matches, decryption is refused, and accounts must be reconnected and app secrets entered again. Restoring the old salts restores access. A Site Health test (`socdis_encryption_key`) reports which source is in use and recommends the constant for sites that want to rule this out.
- Moving to the constant: the derived key stays in the key ring for reading whenever the salts are usable, so adding `SOCDIS_ENCRYPTION_KEY` later breaks nothing. New values use the constant; old ones stay readable until they are re-encrypted, and until then they still depend on the salts.
- Multisite: salts and the constant are network-wide, so every site in a network shares one key.
- Cipher: libsodium XChaCha20-Poly1305 (`sodium_crypto_aead_xchacha20poly1305_ietf_*`), random 24-byte nonce per value. The additional authenticated data binds each ciphertext to its location (`account:{id}:credentials` or `option:{name}`), so a ciphertext copied to another row fails to decrypt.
- Stored format: `sd1:{key id}:{base64 nonce + ciphertext}`. The key id is the first 8 hex characters of the key's hash.
- Rotation: define the new key as `SOCDIS_ENCRYPTION_KEY` and the old one as `SOCDIS_ENCRYPTION_KEY_PREVIOUS` (not needed when the old key was the derived one). Reads try the key matching the stored key id. "Re-encrypt with the current key" under General settings (`Crypto\Rotator`, `POST /tools/rotate-key`) moves every account's credentials and every app secret to the current key; the screen then says the previous key can be removed. A value that no configured key can read is counted and left exactly as it is, so a missing previous key never destroys a credential, and a token an adapter renewed in the meantime is not overwritten. There is no WP-CLI command (section 10, review).
- Secrets are wrapped in a `Secret` value object whose string cast and `jsonSerialize` return `[redacted]`. A scrubber removes known token shapes and all stored secret values from anything bound for the audit log, `last_error`, notices or the debug log.

## 8. Outbound HTTP

`Http\Client` is the only code allowed to make requests.

- Uses `wp_safe_remote_request` with `reject_unsafe_urls`, HTTPS only, a 15-second timeout (60 for uploads), and `redirection => 0`. Redirects are followed by the client itself, at most 3, re-validating every hop.
- **Allowlist mode** (all adapters): the host must be in the adapter's list.
  - Discord: `discord.com`
  - Facebook and Instagram: `graph.facebook.com`, `rupload.facebook.com`
  - Threads: `graph.threads.com`
  - Bluesky: `bsky.social`, `plc.directory`, `video.bsky.app`, plus the account's resolved PDS host
- **Public-fetch mode** (Bluesky link cards for external URLs, and user-supplied PDS hosts): any host, but it is resolved first; every returned address must be public (not private, loopback, link-local, CGNAT, multicast, reserved, or IPv4-mapped forms of those, which covers cloud metadata addresses). The connection is then pinned to the validated address so a second DNS answer cannot differ (DNS rebinding). Response size is capped at 2 MB and only `text/html` and image types are accepted.
- **The checked address is the one that is used.** In both modes the host of every hop is resolved, every address it resolves to must be public, and the connection is tied to the first of them (cURL's `CURLOPT_RESOLVE`, set through WordPress's `http_api_curl` hook, which is listened to only while the hop runs). Since 2.0.1 the address is given to whatever handle WordPress uses for the hop, without comparing URLs: WordPress names the URL in its own spelling there (the scheme in lower case, for one), and a URL written `HTTPS://…` used to leave with no address, so cURL asked DNS a second time. A host spelt with a closing dot (`example.com.`) is refused since 2.0.1, on the first hop and after a redirect, because cURL looks that spelling up by itself. Without the cURL extension nothing can be tied: allowlist mode then relies on the list of hosts, and public-fetch mode refuses.
- A Discord account is a bot token and a channel ID. Both must match their shape before any request is made, the ID is only ever placed in a path under `discord.com/api/v10`, and no URL is taken from the user (webhook URLs were accepted before 2.0.0 and are no longer).
- Media handed to Instagram and Threads is fetched by Meta from the site's public URLs; that is not an outbound request from the plugin. The plugin checks that the site URL is public HTTPS and warns when it is not.

## 9. REST and admin surface

Namespace `social-dispatch/v1`. Cookie authentication with the REST nonce. Every route has a specific `permission_callback`; none is public.

| Route group | Who | Built |
|---|---|---|
| `GET /accounts` | Any grant holder, filtered to visible accounts; never includes credentials. `quota` is shown to every grant holder; `health` (last check, its error) and `token_expires_at` only to `socdis_manage_settings` | Phase 4, health fields Phase 6 |
| `POST /accounts/{id}` (label, "different approver" setting), `POST /accounts/{id}/disconnect` | `socdis_manage_settings` | Phase 4 |
| `POST /accounts/{id}/check` (run the health check now; returns the account with its health, expiry and quota) | `socdis_manage_settings`; 10 a minute per user | Phase 6 |
| `POST /accounts/mock` | `socdis_manage_settings`; the route is registered only when the mock platform is on (section 6) | Phase 4 |
| `GET /platforms` (platforms, their limits, form fields, redirect address, whether the app is set up; never a secret) | `socdis_manage_settings` | Phase 5 |
| `POST /platforms/app` (store an app ID and secret) | `socdis_manage_settings` | Phase 5 |
| `POST /accounts/connect` (connect or reconnect; returns the accounts, or the platform's login URL) | `socdis_manage_settings` | Phase 5 |
| `POST /accounts/connect/choices` (`platform`, `field`, `fields`: what a connect form's field may be set to, read with what was typed, such as the Discord servers a bot is in, then the channels it may post in on the chosen one; answers with `choices`, each a `value`, `label` and `group`, and `more` when some were left out; stores nothing, returns no credential) | `socdis_manage_settings`; counts against the connect rate limit | Phase 20 |
| `GET /accounts/{id}/places` (where an account may move inside its fixed place, such as the channels of a Discord account's server, read with its stored credentials; same `choices` and `more`, and the server's `name`, which the Settings screen shows instead of an ID and reads this way once for an account connected before it was kept) and `POST /accounts/{id}/move` (`remote_id`: moves the account there, keeping its ID, grants, targets and credentials; a place outside the fixed one is refused) | `socdis_manage_settings`; count against the connect rate limit | Phase 20 |
| `admin-post.php?action=socdis_oauth_callback` with `platform`, and `action=socdis_oauth_callback_instagram` for Instagram, whose login cuts the address at an `&` (not REST: where a platform sends the user back) | Logged in, `socdis_manage_settings`, single-use state and nonce | Phase 5 |
| `GET`, `POST`, `DELETE /grants`, `GET /users/{id}/grants` | `socdis_manage_settings`. Since 2.0.1, on a network, a grant is given only to a member of the site (section 4.1) | Phase 4 |
| `POST /grants/batch` (one save of the permissions screen: up to 500 grant changes, plus labels and the "different approver" setting of accounts). Each change is applied and audited as its own route would; one that names an unknown account or principal is skipped and counted in `failed` | `socdis_manage_settings`; a save counts once against the grant rate limit | Phase 7 |
| `POST /items` (a standalone social post) | `edit_posts` and Create on an active account | Phase 4 |
| `GET`, `POST /media/collection` (the attachment IDs in the collection; add up to 50 chosen ones) | Any grant holder with `upload_files`; only attachments the user can read are listed or added | Phase 12 |
| `GET`, `POST /items/{id}`, `POST /items/{id}/targets`, `POST /items/{id}/publish`, `POST /items/{id}/reject` (since 2.1.0), `POST /items/{id}/targets/{target}/remove` (since 2.2.0) | Per section 4.4. `GET` also answers for an item in the trash or deleted, to users who can view at least one of its targets. Since 2.2.0 an item says in `source_public` whether the post it shares opens for visitors (always true for a social post, which has no page of its own), so the screens can warn that a link leads nowhere yet. Since 2.3.0 `POST /items/{id}` also takes `media` (the shared list, filtered as an override's media is, threat 2) or `media_reset` (follow the featured image again), for a blog post or an event too once it has a record, and needs `edit_post` on the record; `text` is for a social post only and may be left out. An item carries its shared `media` with `media_preview` for those who may edit it | Phase 4, removed items Phase 6, remove Phase 18, shared media Phase 19 |
| `GET`, `POST /targets/{id}` and `POST /targets/{id}/{transition}` | The matching target-level capability. The `edit`, `delete` and `delete_and_repost` transitions queue the jobs of section 5; editing a live post changes its text only. Since 2.0.0 a target that makes an event carries `event` (its dates, their state and links, the place, and `out_of_date` when the platform is behind WordPress) and takes `override.event` (`description`, `routes`) | Phase 4, jobs Phase 6 |
| `POST /targets/{id}/update-request/reject` (since 2.1.0) | `edit_content` on a sent target (Manage), checked in the callback after `view_content`; takes a required `comment`. Rejects a live event's update that waits for approval (section 13) | Phase 17 |
| `admin-post.php?action=socdis_dismiss_notice` (not REST: the Dismiss button of a notice) | Logged in, nonce; removes only the current user's own notices | Phase 6 |
| `admin-ajax.php?action=socdis_dismiss_notice` (not REST: the same Dismiss button when JavaScript runs, so the page is not reloaded) | The same checks as the row above | Phase 7 |
| `POST /targets/bulk` | Checked per target; at most 50 targets a call | Phase 4 |
| `GET /queue` (`state`, `account`, `item`, `search` in the item's title and text, `from` and `to` on the scheduled time, `messages` (since 2.4.0: only targets that post a message, leaving out an event made on a platform with no message beside it), `page`, `per_page`; answers with `targets`, `total`, `pages`, `counts` per state and `capped`) | Any grant holder; rows and counts filtered by section 4.4 | Phase 4; search, counts and pages Phase 7 |
| `GET /audit` (`event` prefix, `result`, `account`, `user`, `platform`, `orderby` from a fixed list, `order`, `page`, `per_page`; newest first by default, without the hashed address; also `users`, who appears in the log). There is no route that changes or removes an entry | `socdis_view_audit`: users with the Administrator role only (super admins on a network). `socdis_manage_settings` given to another role does not open the log | Phase 7 |
| `GET`, `POST /settings` (the global settings of section 2, the post types that can be chosen, and where the encryption keys stand: the kind of key in use and counts, never a key). A save takes known settings of the right type only and is audited as `settings.update` with what changed | `socdis_manage_settings`; 10 a minute per user, shared with the route below | Phase 8 |
| `POST /tools/rotate-key` (re-encrypts every stored credential and app secret with the current key, section 7; answers with `rotated` and `failed` counts; audited as `key.rotate`) | `socdis_manage_settings` | Phase 8 |

**Logged-out requests.** WordPress validates a request's arguments before it calls the route's permission callback, and lists every route with its arguments in the public index at `/wp-json/`. `Rest\Gate` therefore answers first (`rest_pre_dispatch`): a request without a logged-in user gets the `401` below from every address under the namespace, whatever it sends, including addresses that are no route at all. Since 2.0.0 the gate reads the address the way WordPress matches a route (in any case), and answers with a response rather than an error object, so the same holds for a request inside a batch (`/batch/v1`). The namespace and its routes are also left out of the index for logged-out visitors. This is on top of the permission callbacks, not instead of them.

A refused request gets the same `403` body (`socdis_forbidden`) whether the item, target or account is missing or merely not visible to the caller, so the API does not reveal what exists. A logged-out request gets `401`. A transition the state machine refuses returns `409` (wrong state, or changed by someone else in the meantime) or `422` with the guard's reason.

`POST /items/{id}/publish` moves every draft target of the item as far as the caller's rights allow: it sends (or schedules) where the caller holds Send and submits for approval where they hold only Create. The response lists what was done and what was skipped. Its optional `scheduled_at` serves both: a target that is sent is scheduled for it, and since 2.2.0 a target that is submitted keeps it as the time its author wants, which approving then schedules it for (section 3, T2 and T4). This is what lets the screens offer one time and one button for every account.

`POST /items/{id}/targets/{target}/remove` (since 2.2.0) takes a draft off its item again, through the Workflow (T20): it is what clearing an account's tick box does. It answers with the item as it is afterwards. A target that is not a draft, does not belong to the item, or is not the caller's to remove gets the refusals above; a draft whose event is still on its platform is refused with `still_on_platform`. The route removes the last target of an item like any other. The screens do not offer that for a post written for social accounts, which the Social Posts list finds through its targets (see "Screens" below); that is a convenience of the screens, not a rule of the route.

`POST /items/{id}/reject` (since 2.1.0, backlog B5) rejects the item on every account where a target waits for approval and the caller may reject it, each through the Workflow (T5) with the same required `comment`. A blank comment rejects nothing (`422`, `comment_required`). A pending target the caller may only view is listed as skipped (`not_allowed`) without being tried, so no refusal is audited; one they may not view is not named.

**The list.** Section 4.4 decides row by row, in PHP, whether a user may view a target, so the route cannot count or page in SQL alone. It reads the newest matching targets in batches of 100, keeps those the user may view, counts them per state and returns the requested page. It stops after 2,000 targets and then sets `capped`, and the screen says that older posts are found by searching or by choosing an account. The counts never include a target the user may not view. With `group=post` (the Social Posts list, since 1.2.0) the targets kept are grouped by record: a row is a post with the targets the user may view inside it, a post is listed when one of those is in the state asked for, and the counts are posts per state. `kind` narrows to standalone or attached records, the search also matches the title of the post a record announces, and `item` takes a record or the post it announces.

**Screens.** The Social Dispatch menu has six sub-items, each its own admin page:

| Sub-item | Page | Who |
|---|---|---|
| Dashboard (where the menu opens) | `admin.php?page=social-dispatch` | `socdis_use_plugin` |
| Social Posts | `admin.php?page=social-dispatch-posts` | `socdis_use_plugin` |
| Add Social Post | `post-new.php?post_type=socdis_social_post` | `socdis_compose` |
| Calendar | `admin.php?page=social-dispatch-calendar` | `socdis_use_plugin` |
| Settings (accounts and permissions) | `admin.php?page=social-dispatch-accounts` | `socdis_manage_settings` |
| Audit log | `admin.php?page=social-dispatch-audit` | `socdis_view_audit` (Administrator role) |

Every page re-checks its capability when it renders, so a direct request never relies on the menu being hidden. Since 1.2.0 the old Social Queue address (`page=social-dispatch-queue`) and WordPress's own list (`edit.php?post_type=socdis_social_post`, except its trash view) redirect to Social Posts, keeping the item and state they named. "Social Posts" carries a count of the posts waiting on accounts where the user holds Approve; the top-level title stays plain because WordPress derives the pages' hook names from it. Each page has Help tabs (`SocialDispatch\Admin\HelpTabs`).

- The dashboard sums up the other screens through their own routes, so it shows nobody more than they would: counts per state and short lists from `GET /queue`, accounts needing reconnection for settings managers, and the latest audit entries for administrators. A link to `page=social-dispatch&socdis_item=…` from before the queue moved is passed on to the queue.
- Social Posts (since 1.2.0; it replaced the Social Queue, which had a row per account, and WordPress's own list of standalone posts) is drawn with WordPress's list-table markup: one row per post with a Type column (standalone, or the kind of content it shares), its accounts inside the row with their states, actions and "View on <platform>" links, views by state with counts of posts, search, type and account filters, bulk actions that apply to every account of the chosen posts (each checked on its own), a "Trash" row action for those who may delete the record, a link to WordPress's trash view, and pages. A row opened from it shows its item in place of the list. It is a React screen, not a `WP_List_Table`, so it has no Screen Options.
- Sharing has one shape everywhere since 2.2.0 (backlog B2: the panel it replaced showed every field of every account at once). One state, `assets/src/components/useShare.js`, holds the item as the API returned it and what the user typed or chose since; everything below draws it, so what is ticked or typed in one place is what another shares.
  - **The account list** (`AccountList.js`): first the accounts the post is on its way to or out on, each with a sign for its state and one line on where it stands; then the accounts that can still be chosen, each with a tick box. Ticking adds the account as a draft (`POST /items/{id}/targets`), clearing the box removes the draft (T20), after a question when something was written for that account. A box is drawn only where the server lists `remove` among the target's actions; any other draft shows as "Draft". Ticks are shown at once and sent one request at a time, so several can be ticked without waiting, and a refusal puts the box back.
  - **When and the one button** (`WhenRow.js`, `share.js`): one time for every account shared together, chosen with WordPress's date and time picker in the site's time zone, and one button that calls `POST /items/{id}/publish`. Its label says what the press does, read off the actions the server listed for the drafts: "Share now" or "Schedule" where one of them may be sent, "Submit for approval" where all go to approval. The time starts on the one the drafts were last meant for, when they agree and it is still to come, so a withdrawn or rejected post is not sent at once by mistake.
  - **The short share** (`QuickShare.js`): the list, the time and the button, with whatever needs the reader as notices above them (a failed account, a rejection with its reason, accounts that wait for the reader's approval, a post that is in the trash or not public yet). It is the block editor's sidebar, the box of a classic edit screen, and the step after publishing.
  - **The composer** (`Composer.js`): the list on the left, what the chosen account posts in the middle, its preview on the right, and a bar with the time, "Save" and the one button. For someone the post waits for, with no draft of their own, the bar holds "Approve" and "Reject…" instead (for every waiting account at once where there are several). It is the page of a post opened from Social Posts, the edit screen of a standalone record, and a dialog over a post's or an event's own edit screen, which a click on an account in the short share opens; sharing never leads away from what is being edited.
  - **What an account posts** (`AccountFields.js`): the item's own text, link and media until "Customise for this account" is switched on, which shows the fields that override them, each with a way back to the item's own. Switching it off clears those overrides. Settings that are not wording are beside the switch and not behind it: what an event goes out as, the embed switch, and an image the platform does not take as it is. A text that is too long for the platform is named while the fields are closed. A post that is live shows no fields until "Edit the live post" is chosen from the account's menu, because that change is sent to the platform; it then has a button of its own to save and update.
  - **Media** (`MediaStrip.js`, since 2.3.0): "The post" holds the shared media for every account, for a blog post or an event too, where it starts from the featured image. Its count is against the fewest images among the ticked accounts' platforms (and the cap of 10), and the screen warns when it is over. Each account shows the shared images and its own, marked "Only here", in the order it posts them; "Arrange for this account" opens a dialog that adds images for that account up to its platform's limit, leaves a shared one out or puts it back, and orders all of them by dragging or with arrow buttons. Removing a shared image for every account is done in "The post". None of this is behind "Customise for this account", which is about wording; converting or cropping an image for one account stays beside it.
  - Edits stay on the screen until "Save", and every action saves first, so nothing typed is lost and nothing unsaved is sent. Leaving with unsaved changes asks first: the browser's prompt for a page, a question for the dialog, which then drops what was typed.
  - A post written for social accounts has a text of its own ("The post" in the composer's list). Two conveniences keep it findable, since the Social Posts list finds a record through its targets: it is stored once an account is ticked (ticking stores the text typed so far), and its last account cannot be unticked (the screen says to tick another first, or to move the post to the trash). Neither is a rule of the routes, which behave as before.
- Settings opens on "General settings" (the global settings and the encryption key tool, `POST /tools/rotate-key`), then "Accounts": a card per account and the "Connect an account" button. Changes to the global settings, grants, labels and the "different approver" setting stay on the screen until the one "Save changes" button in the bar at the bottom, which sends the settings (`POST /settings`) and then the account changes (`POST /grants/batch`); a part that fails stays unsaved and is named. The browser asks before unsaved changes are lost. Connect, reconnect, check, disconnect, changing a Discord account's channel and re-encrypt act at once.
- The calendar shows scheduled targets by day in the site's time zone, read from `GET /queue` with `from` and `to`. Since 2.4.0 it asks with `messages` and so leaves out a target that only keeps an event in step on its platform (an event made as an event, on Discord or Ride with GPS); an event that also posts a message, or goes out as a message, is shown (backlog B8, `EventContent::posts_message()`). A post takes one entry per day, with an icon per account; two posts on a day are two entries. Selecting one shows it read-only in a dialog, a card per account with a "View on <platform>" link once it is live, and a link that opens the full post in a new tab, so the calendar stays where it was.
- The audit log shows each entry's account with its platform icon.
- WordPress's own Dashboard gets a "Social Dispatch" widget (`SocialDispatch\Admin\DashboardWidget`) for users with `socdis_use_plugin` only: counts per state, the next three scheduled and the latest failures from `GET /queue`, and links to the plugin's screens. It reads nothing from the settings or the audit log.
- The audit log can be filtered by event, result, account, user and platform and sorted by its column headings. User names link to WordPress's Users screen for those who may list users.
- Platform icons are bundled in `assets/icons/platforms.json` and read by both PHP (`SocialDispatch\Admin\PlatformIcons`) and JavaScript; nothing is loaded from another host. The five platform marks come from Simple Icons (CC0) and are shown unaltered in one colour, as each platform's brand rules ask.
- Lists of the post types in the `post_types` setting get a "Shared to" column (`SocialDispatch\Admin\SharedTo`): only for users with `socdis_use_plugin`, and filled only for posts the user may edit.

"Add Social Post", the edit screen of a standalone record and the trash view are WordPress's own screens, fitted to the rules above by `SocialDispatch\Admin\SocialPostsScreen`. The edit screen of an attached record redirects to the record in the Social Posts list, because it has no text of its own to edit:

- Users without `socdis_use_plugin` get neither the menu entry nor the screens (`403`), although the post type's capabilities are those of posts.
- "Add Social Post" needs `socdis_compose`, the post type's `create_posts` capability: `edit_posts` and Create on an active account, the same as `POST /items`.
- The trash view shows the start of each post's text where WordPress shows a title, and the state on each account. Because that text is content, users without `edit_others_posts` list only their own posts.
- The edit screen holds the same composer as the list, in place of WordPress's editor and Publish box, and saves through the routes above. WordPress starts a new post as an auto-draft; the first saved text or account makes it a draft, and saving text to an auto-draft needs `socdis_compose`. Since 2.2.0 the screen stores a new post when its first account is ticked, text and account together.

The block editor of the post types in the `post_types` setting gets (`assets/src/editor.js`, since 2.2.0): a sidebar with the short share; a "Social" row in the post's summary, which says where the post stands with its accounts and opens the sidebar; one sentence in the check before publishing; and the short share again as a step right after publishing, because publishing a post in WordPress shares nothing by itself. A classic edit screen of those post types gets the "Social Dispatch" box with the short share (`SocialDispatch\Admin\ShareBox`, `assets/src/components/ShareBox.js`). All of these are React and talk only to the routes above. Each target carries the list of actions the current user may take, computed on the server, so the screens never decide permissions themselves.

The screens are built from WordPress's own components (`@wordpress/components`, `@wordpress/editor`): notices, tick boxes, the date and time picker, dialogs, menus and the editor's own slots for a sidebar, a summary row and the panels around publishing. Only their stable parts are used; ESLint (`@wordpress/no-unsafe-wp-apis`) refuses an `__experimental` or `__unstable` one, which a later WordPress may change or remove. The packages come from WordPress at run time, so nothing is added to the release ZIP.

Admin forms that are not REST (`admin-post.php` handlers such as the OAuth callback and the grants form fallback) verify a nonce and a capability first.

**OAuth callback.** `state` is 32 random bytes, stored hashed in a transient keyed to the user ID with a 10-minute life, and deleted on first use. The callback also requires the logged-in user to match and hold `socdis_manage_settings`. The redirect URI is a fixed `admin-post.php?action=socdis_oauth_callback&platform=…` URL, HTTPS only, compared exactly. PKCE (S256) is used where the platform supports it; the verifier is stored with the state record. An authorization code is exchanged once; a replay finds no state record and is refused.

**Rate limits per user:** connect attempts (10 a minute), account checks (10 a minute), settings saves and key rotation (10 a minute together), grant changes (60 a minute) and bulk actions (10 a minute) each have a sliding-window counter. Exceeding it returns `429` and writes an audit entry.

## 10. Threat model

### Assets

| ID | Asset |
|---|---|
| A1 | Platform credentials: Page and user tokens, Threads tokens, Bluesky app passwords and sessions, Discord bot tokens, Meta and Threads app secrets |
| A2 | The encryption key |
| A3 | The ability to publish, edit or delete on a connected account (brand and reputation) |
| A4 | Unpublished content: drafts and pending targets |
| A5 | The permission grants |
| A6 | The audit log's integrity |
| A7 | The WordPress site itself and its internal network |

### Trust boundaries

1. Browser to WordPress (REST, admin forms, the OAuth callback).
2. WordPress to platform APIs (outbound requests, inbound responses).
3. Platform to WordPress media URLs (Meta fetching public files).
4. WordPress to its database and filesystem (backups, other plugins, hosting staff).
5. Action Scheduler runs to plugin code (jobs run later, with no user present).

### Attackers

| ID | Attacker |
|---|---|
| X1 | Anonymous internet user |
| X2 | Logged-in user with no grants (subscriber, contributor) |
| X3 | Logged-in user with some grants who wants more, or wants another account |
| X4 | A third-party site that lures a logged-in user (CSRF, clickjacking, crafted links) |
| X5 | Someone who can read the database or a backup but not `wp-config.php` |
| X6 | Whoever controls content the plugin fetches or receives: a linked web page, a platform error message, a DNS server |
| X7 | A compromised or malicious dependency or CI action |

Out of scope: an attacker who is already a WordPress administrator, can write files, or can read `wp-config.php`. They own the site and the key.

### Threats and mitigations

| # | Threat | Attacker | Asset | Mitigation |
|---|---|---|---|---|
| 1 | Call REST routes without rights | X1, X2 | A3, A4 | Every route has a real `permission_callback`; no public routes; logged-out requests are refused for the whole namespace before arguments are validated, however the address is spelt (the gate reads it the way WordPress matches routes) and also through WordPress's batch route, and the routes are not listed to them (`Rest\Gate`); the post type is not in the public REST API |
| 2 | Guess item, target, account or grant IDs, or point a share at something by its ID | X2, X3 | A4 | Checks are per object; denial is identical for "missing" and "forbidden". What a social post record announces (its kind and source) is written by the plugin alone: its meta keys are protected from WordPress's own meta editors under any spelling the database takes for them (another letter case, accents, look-alike letters), and the plugin reads them by their exact key. An attachment named in an override is taken only when its user could see the file anyway |
| 3 | Use a grant on one account against another, or on a site of a network after being taken off it | X3 | A3 | Every capability check carries the account ID, derived server-side from the target, never from the request. Grants are per site, and on a network only a member of the site holds any (section 4.1) |
| 4 | Grant yourself permissions | X3 | A5 | Grant routes need `socdis_manage_settings`; that capability cannot be assigned through the plugin; attempts are audited |
| 5 | Approve your own content | X3 | A3 | Different-approver guard on T4, and on T19 where it is reached through Approve alone (asked again once the delete has run), enforced in `Policy` and `Workflow`, not the UI |
| 6 | Change content after it was approved, or just before the approver clicks | X3 | A3 | No in-place edits after authorisation; content hash re-checked at send (T9). An approval, send, edit of a live post or delete-and-repost names the content its giver was shown (`content_hash`) and is refused when the content is no longer that (section 3). The hash covers what an embed takes from the post behind its link (`embed_from`, section 2). An edit of a live post is sent only while the content is still what the edit was agreed for (section 3) |
| 7 | Keep acting after rights are revoked, through a queued job, or have a change sent under someone else's rights | X3 | A3 | Jobs re-check the actor or authoriser at run time and fail safe. The check of a saved event acts only for whoever saved it last, so a later save by someone else is not sent in the first saver's name (section 13). A repost asks the different-approver rule again after its delete |
| 8 | Race two requests to send or approve twice | X3 | A3 | Conditional state update claims the row; the loser exits |
| 9 | CSRF on any state change | X4 | A3, A5 | REST nonce on every route; nonce plus capability on every admin form; no state change on `GET` |
| 10 | Forge or replay the OAuth callback to attach the attacker's account, or steal a code | X4 | A1, A3 | Single-use `state` bound to the user; exact HTTPS redirect URI; PKCE where supported; callback requires `socdis_manage_settings` |
| 11 | Stored XSS through post text, overrides, labels, rejection comments, template tokens or platform error text | X3, X6 | A7 | Sanitise on input, escape for context on output; React renders text nodes only and never uses `dangerouslySetInnerHTML` for these fields; platform messages are treated as untrusted text |
| 12 | SQL injection through queue and audit filters | X2, X3 | A7 | `$wpdb->prepare()` for every variable; sort and filter columns chosen from fixed lists |
| 13 | SSRF through link-card URLs, Discord IDs or PDS hosts | X3, X6 | A7 | Section 8: allowlists, public-address validation, a connection tied to the checked address however the URL is spelt, re-validated redirects, size and type caps |
| 14 | Read tokens from the database or a backup | X5 | A1 | Encrypted at rest with a key held outside the database (the key is never derived from salts WordPress keeps in the database); ciphertexts bound to their row |
| 15 | Tokens leaking into logs, REST responses, HTML, JavaScript globals or error messages | X2, X3 | A1 | `Secret` wrapper; scrubber on all log and error paths; accounts are serialised through an explicit field list; a test scans database, log, REST output and admin HTML after a full send cycle |
| 16 | Malicious file passed off as media | X3 | A7 | Media comes only from the Media Library by attachment ID; MIME type is detected from content (`wp_check_filetype_and_ext`, `finfo`) and size is checked server-side against the platform's limits. Edits name only a type from a fixed list and a crop of four bounded numbers; prepared files are written by WordPress's image editor under names the plugin makes, in a folder with no listing, and their type is checked after writing |
| 17 | Ping `@everyone` or inject mentions on Discord | X3 | A3 | `allowed_mentions` is always sent with nothing allowed |
| 18 | Flood connect, grant or bulk routes | X2, X3 | A3, A7 | Per-user rate limits; bulk actions capped in size |
| 19 | Tamper with, erase or flood the audit trail | X2, X3 | A6 | No update or delete path; only retention pruning, itself audited. An entry's details are bounded in size, and refusals recorded for a user without rights are kept short and limited per minute |
| 20 | Read other authors' drafts, or other posts a user may not open | X3 | A4 | Create-based access requires `edit_post` on the item; partial visibility returns label and state only. A link card or an embed is described only by the shared post or by a post every visitor can open (section 2) |
| 21 | Front-end exposure of social posts | X1 | A4 | Post type is non-public with no rewrite, query var, feed, search, sitemap or core REST exposure |
| 22 | Platform returns a hostile or huge response | X6 | A7 | Response size caps; JSON decoded to arrays, never unserialised; fields validated before storage. A number is read as an integer whatever its size (`Adapters\Data::int()`), and a wait or a token lifetime is bounded before anything is added to it or multiplied with it (`Api::wait()`, `Meta\Graph::token_life()`) |
| 23 | Deleting a WordPress post silently wipes live social posts, or hides them | X3 (or accident) | A3 | Trash never deletes remotely; targets are kept and stay visible, the removal is audited and a warning links to them; nothing is submitted or sent from a trashed or deleted post (section 3) |
| 24 | Data left behind, or lost, at uninstall | (operator error) | A1, A4 | Uninstall (`Uninstaller`) removes data only when the setting is on, decided per site on a network: tables, social posts in every status, every option and transient with the plugin's prefix (app secrets included), users' notices, the media collection term and the prepared-image folder's own files, and the settings capability. Credentials are wiped on disconnect regardless |
| 25 | Compromised dependency or workflow | X7 | A1, A7 | Minimal dependencies; lockfile-exact builds; pinned action SHAs; least-privilege workflow permissions; audit, licence and secret scans; SBOM and provenance on releases |
| 26 | Telemetry or unexpected outbound calls | (privacy) | A4 | None exist; the HTTP wrapper is the only outbound path and it allows platform hosts only |

### Review of every endpoint and action

Each entry point was read against the table above, in Phase 8 for 1.0.0 and again in Phase 16 for 2.0.0, which also covered what had been added in between: the record behind every share, image edits and the media collection, Discord embeds, event sync, the Discord bot account and updates that wait for approval. A third review, for 2.0.1, ran Claude Code's `/security-review` skill over the whole plugin as released in 2.0.0, which neither earlier review had done, and then went once more over what that run had not looked into. "Tests" names the suite that would fail if the rule broke; all of them run in CI on every pull request.

| Entry point | Threats checked | What enforces it | Tests |
|---|---|---|---|
| Every REST route, logged out or with no grants | 1, 2, 9 | `Rest\Gate`, then each `permission_callback`; one `socdis_forbidden` body for missing and forbidden | `RestSecurityTest` (walks the routes the server registered, so a new route is covered), `SettingsSecurityTest` (other spellings, the batch route) |
| Every REST route, by a user no check stops, with each parameter in a shape the route does not expect | 12, 18 | argument schemas; every value is read through a reader that checks its type, lists and maps are checked item by item, and a page number is bounded before it is multiplied | `MalformedInputTest` (walks the routes the server registered and learns from each handler which parameters it reads, so a new route or parameter is covered) |
| `/accounts`, `/platforms`, `/platforms/app`, `/accounts/connect`, `/accounts/connect/choices`, `/accounts/{id}/places`, `/accounts/{id}/move`, `/accounts/{id}/check` | 4, 13, 15, 18 | `socdis_manage_settings`; explicit field list for accounts; secrets go in and never come out; connect and check rate limits | `RestSecurityTest`, `ConnectTest` |
| OAuth callbacks (`admin-post.php`) | 9, 10, 11 | capability, nonce and single-use state bound to the user; the platform's own error text is never shown | `ConnectTest`, `OAuthCallbackTest` (drives the handlers as `admin-post.php` does) |
| `/grants`, `/grants/batch`, `/users/{id}/grants` | 3, 4, 18, 19 | `socdis_manage_settings`; refusals audited, in short and at most 20 a minute per user; rate limit; batch capped at 500; on a network a grant is given only to a member of the site | `RestSecurityTest`, `ScreensSecurityTest`, `PermissionsTest`, `NetworkMembershipTest` |
| `/items`, `/targets`, `/targets/bulk`, `/queue` | 2, 3, 5, 6, 8, 12, 20 | per-object checks through `Workflow` and `TargetAuthorizer`, account taken from the target; conditional state updates; prepared queries; the content hash a request names is checked in `Workflow`; the different-approver rule on an approval and on a repost through Approve; on a network nothing for someone outside the site; since 2.2.0 a draft is removed only through `Workflow` (T20), by someone who could have added it, and never while something it made is still on a platform, and the time an author wants is stored only when it is still to come | `RestSecurityTest`, `PermissionsTest`, `SeenContentTest` and the browser test `seen-content.spec.js`, `RepostApprovalTest`, `NetworkMembershipTest`, `RemoveDraftTest`, `WantedTimeTest`, the unit suites of `Permissions` and `Workflow` (100% lines, mutation tested) |
| Social post records and their meta (Phase 10) | 2, 20 | kind and source are protected meta under any spelling the database takes for the key, written by the plugin alone and read by their exact key; only a record of the attached kind stands for a post; its capabilities map to the post it announces | `RecordsTest`, `RecordMetaTest` |
| Media in an override, image edits, `/media/collection` (Phase 12), shared media and each account's extras (Phase 19) | 2, 6, 16, 20 | an attachment is taken only when its user could see it anyway, in the shared list as in an account's extras (`OverrideInput::usable()`); only someone who may edit the record sets its shared list, and the arranged list is in the hash; edits name a type from a fixed list and a bounded crop; the collection is a private taxonomy that lists and takes readable attachments only | `MediaTest`, `MediaAccessTest` |
| Link cards and embeds (Phase 13) | 6, 20 | a link is described only by the shared post or by a post every visitor can open; what an embed takes from that post is part of the content hash | `LinkCardTest`, `EmbedFromPostTest` |
| `/audit` and what is written to the log | 12, 15, 19 | Administrator role; fixed sort and filter lists; no write route; details scrubbed and bounded before storage | `ScreensSecurityTest`, `RestSecurityTest`, `ScrubberTest` |
| `/settings`, `/tools/rotate-key` | 4, 14, 15, 18, 24 | `socdis_manage_settings`; known settings only; counts instead of keys; rate limit | `SettingsSecurityTest` |
| Notice dismissal (`admin-post.php`, `admin-ajax.php`) | 9, 11 | nonce; only the current user's own notices; text escaped; the form returns to an address on the same site only | `NotificationsSecurityTest` |
| Admin pages, Social Posts screens, "Shared to" column | 1, 11, 20 | capability re-checked at render; escaping; own posts only without `edit_others_posts` | `AdminPageAccessTest`, `SocialPostsScreenTest`, `ScreensSecurityTest` |
| Jobs (send, poll, edit, delete, health, prune) | 6, 7, 8, 22 | state, account and permission re-checked at run time; arguments are IDs only; nothing is sent when the account, its platform, its credentials or a file went away meanwhile, and no edit when the content is no longer what the edit was agreed for | `SendJobTest`, `SyncJobTest`, `AccountMonitorTest`, `RepostApprovalTest` |
| Event sync (2.0.0): the event check job, the daily top-up, events plugins' data, updates that wait for approval | 6, 7, 12, 23 | an update goes through `Workflow` (T14) as the user who saved last, for the event and the dates as they were when it was agreed, or waits for someone who holds Manage; new dates go out only while the series' approval stands (unchanged hash, authoriser still holds the right); a platform event is deleted only for a user who holds Delete; events plugins' meta and tables are read with prepared queries and never written | `EventSyncTest`, `EventsApiTest`, `EventSourcesTest`, `EventUpdateReviewTest`, `AgreedEventEditTest` |
| Outbound HTTP and what platforms answer | 13, 17, 22, 26 | `Http\Client` only (Semgrep rule); allowlists, every hop tied to a checked public address, size caps; answers read by type through `Adapters\Data`, waits and token lifetimes bounded | `HttpClientTest`, `UrlPolicyTest`, adapter suites, `DataTest`, `ApiTest` |
| Post trash and delete, user delete, user taken off a site of a network | 3, 23 | targets kept, nothing sent, removal audited; for attached records also when the announced post is trashed (Phase 10); a user's grants go when the user is deleted or leaves the site | `ItemLifecycleTest`, `RecordsTest`, `NetworkMembershipTest` |
| Uninstall | 24 | `Uninstaller`, per-site setting | `SettingsSecurityTest` |

Found and fixed in the first review (Phase 8):

1. **Arguments were validated before the permission check.** A logged-out request with a missing or malformed argument got WordPress's `400` naming the arguments instead of `401`, and the public REST index listed every route. `Rest\Gate` closes both.
2. **Uninstall left data behind** with "remove data" on: the Instagram app's encrypted secret (`socdis_app_instagram`, added after uninstall was written), social posts in the trash and auto-drafts, and the plugin's transients. On a network only the current site was cleaned. All fixed; the routine moved to `Uninstaller` so it can be tested.
3. **The settings could not be changed** without editing the option by hand, so "remove data on uninstall", the email switch, audit retention, the shareable post types and "managers hold every right" were out of reach. `/settings` and its panel add them; a post type must exist and be public to be chosen, so the setting cannot expose another plugin's private posts.
4. **No way to re-encrypt after a key change.** Built as `/tools/rotate-key` and its button.
5. **One undocumented constant** (`RateLimiter::LIMITS`, whose docblock had drifted onto its neighbour). `bin/check-docblocks.php` now checks the whole commenting standard in CI, `@since` included, which PHPCS does not.

Found and fixed in the second review (Phase 16, 2.0.0):

1. **The gate could be walked around by spelling.** `Rest\Gate` compared the address with the namespace letter for letter, while WordPress matches routes without regard to case and lets a line break end the address. A logged-out request for `/SOCIAL-DISPATCH/v1/…` got past the gate. The permission callbacks still refused it, but WordPress validated the arguments first again, which is finding 1 of the first review. The gate now reads the address the way WordPress matches it.
2. **Audit entries had no size limit, and refusals no rate limit.** A refused grant change recorded what the caller had sent, as sent, every time, so a user with no rights at all could write entries of any size, as fast as they could ask. Every entry's details are now bounded (`AuditLog::TEXT_MAX`, `DETAILS_MAX`, `DEPTH_MAX`), a refused grant change records 64 characters of each field, and at most 20 such refusals a minute are written per user; the request is refused all the same. The scrubber also learnt the field names `api_key`, `auth_token` and `bot_token`, which Ride with GPS and the Discord bot brought.
3. **What a social post record announces could be typed in.** A record's kind and source are post meta, and WordPress lets anyone who may edit a post change its unprotected meta through the Custom Fields handlers of the edit screen, `admin-ajax.php` and XML-RPC, whether or not the screen shows that box. Someone who could edit one social post could point it at a post they may not read, and see that post's title, text and image through the record, or have their record taken for another post's share. The plugin's meta keys are now protected (`Records::protect_meta()` on `is_protected_meta`), and `Records::record_for()` counts only a record of the attached kind. The weakness came with the record model in 1.2.0. Records are not checked after the fact: a link changed that way before the update cannot be told from a genuine one.
4. **Media was taken by its ID alone.** An override could name any attachment, including the image of another author's private post; the target then showed its preview to everyone who may view the target, and would have sent the file. A user without `upload_files` now keeps only attachments the target or its item already has, attachments they may read, and those of the post being shared (`OverrideInput::usable_media()`). With `upload_files` any attachment can be chosen, as in WordPress's own media picker.
5. **An approval was for whatever the content had become.** T3, T4 and T19 authorised the stored content at the moment of the request, not the content on the person's screen. An author who saved a pending post again between an approver's page load and their click had the change approved unseen; the hash check at send (T9) compares with the approval, so it did not help. The rule and the fix are in section 3 ("An authorisation is for the content its giver was shown"). A save that comes right before an action answers with the hash from before the save (`previous_content_hash`, `previous_content_hashes`), so a screen that saves and then acts can tell its own change from someone else's. "Publish" skips a draft the request did not name, such as an account someone else added meanwhile.
6. **A job on a disconnected account blamed its user.** An edit or delete job whose account needed reconnecting ended with "the person who made it may no longer manage posts on this account" and wrote a `denied` audit entry, because nobody holds a right on an account that is not active. The jobs now ask about the account first, say that it is not connected, and leave no refusal on record (section 5).
7. **A logged-out batch request ended in a PHP error.** The gate answered with an error object. WordPress turns that into a response for an ordinary request, but its batch route (`/batch/v1`) hands the answer on as it is to `rest_post_dispatch`, where WordPress 7's own code takes nothing but a response. A visitor who was not logged in and named any address under the namespace in a batch request got a `500` and left a fatal error in the PHP log, as often as they liked. The gate now answers with a response, and every such address in a batch gets the same `401`.
8. **A page number too large to count with ended a list in an error.** The list of posts and the audit log multiply the page number by the page size, and with a page number near the largest integer PHP holds the result is no longer an integer. `GET /queue` then ended in a PHP error, a `500` with a fatal error in the log, for anyone who may open the list; `GET /audit` handed the database a negative offset, which it refused, or an offset of zero, which showed the first page again. A page past the last one is now an empty page, whatever its number. `MalformedInputTest` found it: it asks every route with each parameter the route reads, declared or not, in shapes the route does not expect (about 1,800 requests), and fails on a PHP error, a failed query or a `500`. Nothing else turned up.
9. **A number too large in a platform's answer ended a send or a login in an error.** The same mistake as finding 8, with the number coming from a platform (threat 22). Meta states how many minutes to wait after a rate limit and how many seconds a new token lasts. The plugin multiplied the first by sixty and added the second to the time; with a figure near the largest integer the result was a float, and the send, the Instagram or Threads login, or the send that renewed a Threads token ended in a PHP error. A send that dies that way is caught by the watchdog of section 5 fifteen minutes later, and the login showed WordPress's error page. A number beyond PHP's integers also arrives from JSON as a float, which PHP casts to an integer that means nothing (with a warning since PHP 8.5): a wait Discord gave as `1e30` seconds was read as an arbitrary number of seconds. Platform numbers are now read as integers whatever their size, a stated wait is whole seconds from one to a week (the queue gives up long before, so no decision changes), and a token lifetime is taken at its word up to ten years. None of this was seen from a platform; it was found by looking for the arithmetic of finding 8 elsewhere.

The second review also removed `Admin\OAuthCallback::register()`, which nothing called (`Plugin` hooks the callback actions itself), and raised the gates of section 12, item 4.

Found and fixed in the third review (2.0.1). The first two reviews read the code by hand and ran the tools of docs/CI.md; neither ran Claude Code's `/security-review` skill. It was run on 2026-12-16 over the whole plugin as released in 2.0.0: the skill reviews the changes of a branch, so it was given the whole code as the change. It came back with five candidates. Its own filter judged all five real, and scored finding 1 at its reporting bar of 8 out of 10 and findings 2 to 5 at 7. All five are fixed, because each could be shown by a test against the released code. Findings 6 and 7 came from a second look at what the run had not gone into. Every one of the seven has a test that fails on 2.0.0.

1. **A meta key that only looks like the plugin's passed for it.** WordPress's tables compare a meta key without regard to letter case or accents, so a row stored under `SOCDIS_SOURCE` is found by every query for `socdis_source`, while only the key in lower case was protected (finding 3 of the second review). The author of a social post could type such a row into the Custom Fields form and make their record pass for the share of a post they never shared, or learn the title of a private post one guess at a time from whether their own post was still listed by the search. Keys are now protected in any letter case, with accents, as full-width letters and with characters that print nothing (`Records::protect_meta()`). The plugin's own lookups compare the key exactly: `Records::record_for()` reads each candidate again through the exact key, and the search of the list casts the key to binary and joins the kind row of the same record (`TargetRepository::search()`). What the plugin writes about a record later is deleted and added, never updated (`UpdateRequests`, `LastSave`): an update goes into whichever row the database finds first, and a look-alike row typed in before this fix would swallow it.
2. **A link card described posts no visitor can open.** An author who set a target's link to `?p=N` read the title and the start of the text of any published post of any type, public or not, in the embed's fields and in what was sent. The rule is in section 2, "Which post describes a link".
3. **On a network, a user taken off a site kept their rights there.** The plugin listened only for a deleted user. Someone taken off a site of a network keeps their account, and with it every grant stored for their ID: they went on approving, sending and deleting there through the REST API, and were still written to about what waited for approval. The rule is in section 4.1, "Networks". CI now runs the integration and security suites a second time as a network of sites (docs/CI.md), where the tests of this rule run.
4. **A change by one person reached a live event under another's rights.** The check that follows a save of a shared event sent whatever the event held when it ran, so a later save by someone without Manage went out in the first saver's name. And an edit of a live post (T14) named no content, so its job, which can run hours later, sent what the content had become by then. The rules are in section 13, "What an update is for", and in section 3.
5. **What an embed took from the post was not approved.** Whoever could edit the post behind a link could change a Discord card after it was approved, and the change went out under the old approval. The rule is in section 2, "What an embed takes from the post is approved with it", with what the fix costs: one more approval for shares with such a card that were approved before 2.0.1 and not yet sent.
6. **Delete and repost let an author approve their own change.** Found on the second look. On an account that requires a different approver, an author who held Approve and Delete, and not Send, had a post approved by a colleague, changed its text and posted the change through delete and repost: run against 2.0.0, the new text was live with the author as its approver. The rule is in section 4.2.
7. **A request could leave without its checked address.** Found on the second look. For a URL whose scheme was not in lower case, or whose host ended in a dot, the connection was not tied to the address the client had checked, and cURL asked DNS a second time (section 8). Certificate checks were never affected, so what a DNS server could gain was a connection attempt to an address inside the network, and only from the one place that fetches pages of other sites, a Bluesky link card.

Known and accepted:

- A logged-in user with no rights who sends malformed arguments still gets WordPress's `400` rather than `403`. It tells them only the argument names, which are in this document.
- Queued Action Scheduler jobs are removed at uninstall only if Action Scheduler is loaded then (another active plugin bundles it). Otherwise its tables keep the plugin's leftover actions, which nothing runs.
- The plugin does not register a personal-data exporter or eraser with WordPress's privacy tools. The audit log holds user IDs and a hashed address, and is pruned after the retention period.

Added by the second review:

- A request that names no content hash is taken at its word (section 3). The hash protects people who use the screens; someone who calls the routes with a script holds the right they use in any case.
- A screen that saves and then acts reads the content's hash at the start of the save. A change by someone else in the instant between that read and the save's own write is not noticed.
- Someone who holds a grant can add entries to the audit log without a per-minute limit: a refused transition or a refused new target is recorded every time (through the bulk route up to 50 a call, 10 calls a minute), and so is each request over a rate limit. These entries are small, of bounded size and name their user, and they are pruned with the rest. The per-minute limit covers refused grant changes, which anyone logged in can cause.
- The rate limiter counts in a transient, which is not atomic: two requests at the same instant can both pass a limit that had room for one. The limits bound a flood; they are not exact quotas.
- A social post record is a WordPress post with the capabilities of posts, so WordPress's own editing paths (XML-RPC among them) let someone who may edit it change its text without the plugin's screens. That is the rule of section 4.2 (the right to edit content is WordPress's), and it cannot get anything sent: authorised content that changes goes back for approval (T9a), and an approver is shown what they approve.
- WordPress's batch route has a mode (`validation: require-all-validate`) that checks every request of a batch before any filter runs. There a logged-out visitor is told "does not support batch requests" for an address that is one of the plugin's routes and "no route" for one that is not. It tells them that a route exists and nothing about its arguments.
- An account's override text has no stored length limit of its own; each platform's limit is checked when the target is submitted or sent, and the text is plain text in a WordPress table like a post's.
- Each image edit writes a prepared file, so someone who holds Create can make many. They are removed 30 days after their last use.
- An event's venue is read from the events plugin whatever the venue post's status, because the event names it.
- An event saved while its account needs reconnecting opens an "update waits for approval" request, because nobody holds a right on an account that is not connected (section 13). The people who were given Manage there are told, and the update cannot go out before the account is reconnected in any case.
- 36 of the plugin's 150 class files end in a PHP error when a visitor requests them directly by their address: a class whose parent or interface lives in another file cannot be loaded alone. Files of WordPress itself and of the bundled Action Scheduler do the same. The visitor gets an empty `500`; the error text, which names the server's path, reaches them only where a host is set to show PHP errors to visitors. The two files that do something when run, `social-dispatch.php` and `uninstall.php`, refuse a direct request. A guard line in every class file would change this for the plugin's own files alone, and would end any script that loads a class outside WordPress without a word (the unit suite stopped after 26 tests and reported success when it was tried), so none is added.
- On PHP 8.5, a whole number beyond PHP's integers sent as a JSON number to an argument a route declares as an integer makes WordPress's own argument handling log a PHP warning before any of the plugin's code runs, as it does on WordPress's own routes. The request is answered as usual, and the plugin's readers never cast such a number themselves.
- One path has no PHP test: the handler of the mock platform's connect route, which is registered only when the mock platform is on (the browser tests use it). Until 2.0.1 the per-site loop of uninstall on a network had none either; the suites now also run as a network of sites, where the uninstall test goes through that loop.

Added by the third review:

- The update of a live event carries everything that follows the event at that moment. A change that reached the event without a save of its post, such as a venue that someone renamed, has nobody's name on it: it is never sent by itself, and it goes out with the next update by someone who holds Manage, in their name. WordPress decides who may change a venue.
- An image is named by its attachment's ID. What goes out is that attachment's file, and its alternative text from the Media Library where the account has none of its own, as they are when the post is sent: a change made to either in the Media Library after approval is not noticed. The choice and order of the images, text written for the account and every image edit made in the plugin are in the hash. Closing this the way finding 5 was closed would ask for approval again for every waiting share that has an image.
- A link card for a page of another site (Bluesky) is that page's own preview, read when the post is sent, as every platform reads a link. It is not part of what is approved and follows the page.
- A share's link is the address of its post, and on a site with pretty permalinks WordPress gives a post that is not published yet its plain address (`?p=6`) and a published one its pretty address. An approval or a scheduled send given before the post is published therefore no longer matches once it is, and the share comes back for approval when its job runs (T9a). Nothing goes out that nobody approved; it costs a second approval. This is how the link has been read since 1.0.0, and it is noted here because the review met it.
- Which post describes a link is looked up by its address, and WordPress answers for a post that is not public according to who asks. A screen and a queued job can therefore disagree about such a post, and then only in the direction of asking for approval again.
- Where WordPress is set to send its requests through a proxy (`WP_PROXY_HOST`), the proxy looks hosts up itself, so the address check and the tie to the checked address of section 8 say nothing about where the proxy connects. Certificate checks hold as before.
- A grant stored for a user who left a site of a network while the plugin was not loaded there stays in the table until the daily job. It counts for nothing in the meantime.

## 11. Notifications and health

As built in Phase 6 (`src/Notifications/`, `src/Health/`, `src/Admin/Notices.php`):

- **Notifier:** email plus a per-user admin notice. Approvers of an account (found from its grants, then checked with the resolver, so the list follows the same rule as the Approve button) are told when a target becomes pending there. Authors are told on approval, rejection (with the comment), failure, and when an approver changed their content; the author and whoever asked are told when an edit or delete of a live post fails. A published post leaves a notice but sends no email. Nobody is told about their own action. Message bodies never include tokens or raw platform payloads, and a notice's text is escaped when shown. Emails can be turned off for the site with the `email_notifications` setting or per message with the `socdis_notification_email` filter (docs/HOOKS.md).
- **Notices** are shown on the Dashboard, on lists of posts and on the plugin's own screens, newest first, five at a time, each with a Dismiss button (a nonce-checked form).
- **Health job (daily, `Health\AccountMonitor`):** calls each active or needs-reconnect account's `check_health()`, which also renews Threads tokens and Bluesky sessions that are due. Only rejected credentials change an account's status: the account is marked `needs_reconnect` at once and settings managers get a notice and an email, once per outage; a platform that is merely unreachable leaves the account usable and records the (scrubbed) error. An account that passes again returns to `active`. Managers are warned by notice and email 14, 7 and 1 days before a known token expiry, once per step. The check stores the quota figures the platform reports (Instagram and Threads posts in 24 hours; Threads deletes in 24 hours, shown beside every Threads delete button).
- **Check now:** managers can run the same check for one account from the permissions screen (`POST /accounts/{id}/check`).
- **Reconnect** runs the connect flow again for the same account and replaces credentials in place, keeping the account ID, grants and targets.

## 12. Decisions made

Decided on 2026-12-13 after the Phase 1 review.

1. **Different-approver rule:** approvers may edit a pending target and then approve it. The setting blocks only the author and the last editor under Create rights (section 4.2).
2. **Minimum PHP:** 8.2 (lowered from 8.3 on 2026-12-14 so the plugin runs on hosts still on 8.2). CI tests 8.2, 8.3, 8.4 and 8.5. Code must not use PHP 8.3-only features such as typed class constants, `#[\Override]`, `json_validate()` or dynamic class constant fetch.
3. **Minimum WordPress:** 7.2 (raised from 7.1 on 2026-12-15: Dave's site runs 7.2, and 7.2 changed admin tab styles). CI tests 7.2 as blocking, trunk as non-blocking.
4. **Mutation score gate:** at least 85% MSI and 90% covered-code MSI on `Permissions` and `Workflow`. Raised to 95% for both on 2026-12-16 (second hardening pass), with the line-coverage floor of the two directories raised from 90% to 98%; the score then stood at 98.15% and the line coverage at 100%.
5. **Instagram tokens:** since 2026-12-14 (Dave's decision) Instagram connects through the Instagram API with unified login and stores the Business Integration System User token it returns, with an expiry only when the app's configuration gives it one. Nothing about it has been run against Meta, and delete is documented for the older login only (PLATFORM-CAPABILITIES.md, "Items to confirm with live calls").
6. **Send holders may reschedule, unschedule and retry;** Create-based access requires `edit_post` on the item; approved content is not edited in place (section 4.2 additions 1 to 3).
7. **Events (2026-12-15, Dave's decisions; section 13):** events come from events plugins, never from an editor of the plugin's own; sync is one way, WordPress to platform; Ride with GPS is for club accounts; a repeating event becomes one platform event per date, the next four dates are kept live (a setting) and the series is approved once; Discord's own repeat rule is not used.

## 13. Events

As built in Phase 14 (2.0.0; `src/Events/`, `Adapters\Event`, `Adapters\Discord\ServerEvents`, `Adapters\RideWithGps\RideWithGpsAdapter`).

**What an event is.** The plugin has no event editor. An event is a post of an events plugin, read by an `Events\EventSource`: `EventsManagerSource` (Events Manager, post types `event` and `event-recurring`), `EventsCalendarSource` (The Events Calendar, `tribe_events`) and `DiviEventsSource` (Divi Events Extended's own events, `de_event`), plus any source added through the `socdis_event_sources` filter (docs/HOOKS.md). A source answers with `EventDetails`: description, time zone, all-day, place, coordinates, whether it repeats, its rule, and its dates to come (`Occurrence`: a key, a start and an end). Sources read the other plugin's post meta and tables and never write them. The event's post type must be ticked under "Content that can be shared" like any other; the settings screen marks which types are events, and an events plugin's type can be ticked even when it is not public (Events Manager keeps a series in such a type).

**Which targets make events.** A target makes an event when its item is an event and its account's platform has `Capabilities::events`. An account whose platform makes events and nothing else (Ride with GPS) is offered for events only (`POST /items/{id}/targets` refuses it for anything else), and an event shared to an ordinary account is posted there as a message like any other post. Everything else is the target's: the same states, permissions, approval, scheduling, audit entries and jobs.

**One account that does both.** On a platform that posts messages and makes events (Discord), the author chooses per account how an event is shared: `override.event.as` is absent for an event (the default), `message` for a message like any other post, or `both` for an event and a message (`EventContent::mode()`). In message mode the target has no event part at all and behaves as it did before 2.0.0. In both mode the events are made first and then one message is posted, once for a whole series: its text is `override.event.announcement`, or the event's name when that is empty, with the account's link, media and embed as for any message (`ContentBuilder::announcement()`); the event itself never carries the embed. `ContentValidator` checks the event against the event rules and the message against the message rules, and both must pass. The message is a row of `socdis_event_occurrences` under the key `message`; an edit updates it when the hash changed, a delete removes it with the events, and a message deleted on the platform is not posted again. The choice and the message's text are part of the resolved content (`event.message`), so they are approved with it; once the share is live `TargetsController` keeps `as` as sent, because an event cannot be turned into a message in place.

**Content and hash.** `EventContent::resolve()` adds `event` to the target's resolved content: description, place, coordinates, time zone, all-day, routes, and `when`. For a single event `when` holds its start and end, so moving it after approval needs approval again (threat 6). For a repeating event `when` holds the rule, time of day and duration but no dates, so the series is approved once and later dates go out under that approval; changing the rule, the time, the place or the description changes the hash. A target without an event part resolves exactly as before 2.0.0. The text is the event's name (the post's title until changed for the account); `override.event` holds a description and routes of the account's own. The account's link is added under the description, and `EventContent::fit()` shortens the description, never the link, to the platform's limit.

**One platform event per date.** Neither platform is given a repeat rule: Ride with GPS has none, and Discord's cannot express an end or a count. `EventSync` wraps the adapter call of the send, edit and delete jobs and decides which dates need one:

- **Send** makes the dates in the window (the next `event_window` dates; one for a single event) that are not on the platform yet. It is safe to repeat: a retry after a failure half-way carries on with the dates still missing.
- **Edit** (T14) updates each live date to come whose content or time changed, makes dates that entered the window, and treats a date that is gone from WordPress by the right of the acting user: deleted on the platform when they hold Delete on the account, otherwise marked `orphaned` and shown as "no longer in WordPress".
- **Delete** removes the dates to come. Dates of a series that are over stay, as the platform's record of what took place.
- **Top-up.** The daily health job, and the event check job after a save, make the dates of a live series that have entered the window. They go out only while the approval stands: the target's hash equals the hash last sent, and whoever authorised it still holds Send or Approve (as the send job checks, threat 7). Otherwise nothing is made and the refusal is audited (`event.top_up`). A top-up never changes or deletes anything.

**When the event changes in WordPress.** `EventWatcher` hooks `save_post` late and queues `socdis_job_events`. For each sent target of the event that is behind (`EventSync::needs_update()`), the job does what the saving user could do by hand: if that user holds Manage on the account it applies `Transition::Edit` through `Workflow`, which checks and audits it like the button; if not, the change is sent for approval (next paragraph). This does not depend on what the account words itself: whatever follows the event always goes out. Between the save and the job the platform is behind for a moment, and the screens must not read as if something had to be pressed: the summary's `sending` is true for a viewer who holds Manage and saved the event last (since 2.0.1) while the job their own save queued is still waiting (`ActionSchedulerQueue::event_check_queued()`), and the box and the account's card then say the new details are on their way (the card keeps a small "Send them now", in case the site's queue is slow). A target that is not yet sent simply resolves to the new details, and the usual hash check decides whether an approval still holds.

**An update that waits for approval.** A user without Manage on the account may not change a live post (section 4), so their saved change to a live event is not sent: it waits for someone who may (Dave's decision 2026-12-15). `Events\UpdateRequests` keeps the open requests in one post meta value on the record (`socdis_event_review`: target ID to who saved and when), and `EventWatcher` opens one when the saving user does not hold Manage, records it in the audit log (`event.update_requested`) and has `Notifier::update_requested()` tell everyone who holds Manage on the account (`Recipients::holders()`), by notice and email. A request is opened once: further saves while it waits change what will be sent, not who is asked, and nobody is told twice. The approval is the edit itself. The target's summary carries `requested` (who and when) while the platform is behind, the account's card shows it with the button "Approve the update", and pressing it applies `Transition::Edit` like any update, so `Workflow` checks Manage and audits it, and neither `Workflow` nor `Permissions` knows about requests. When the edit has reached the platform (`socdis_target_transitioned` with `EditSynced` and no error) the request is closed and `Notifier::update_approved()` tells the person who asked; a failed edit keeps it open. Since 2.1.0 a reviewer may also refuse it, with a reason (backlog B5, Dave's decision 2026-12-17): `POST /targets/{id}/update-request/reject` takes `comment`, asks the same ability the update needs (`edit_content` on the sent target, so Manage), marks the request `rejected` (who, when, why) in the same meta value, audits `event.update_rejected` and has `Notifier::update_rejected()` tell the person who asked. Nothing goes to the platform and the target stays `sent`. The summary then carries `rejected` instead of `requested`, and the screens say who rejected the change and why while the platform is behind. A rejected request no longer waits: the next save by someone without Manage replaces it with a new request and asks the Manage holders again, and a reviewer who changes their mind can still send the update, which closes it. A change that is undone in WordPress closes the request without a word, because nothing is behind any more. The state of the target stays `sent` throughout, since what is on the platform is still what was approved.

**What an update is for (since 2.0.1).** An update of a live event goes out under the rights of one person, so it has to be that person's update. Two gaps let someone else's change travel with it (third review, threats 6 and 7). First, the job a save queues runs some 20 seconds later in the saver's name, and it sent whatever the event held by then: when a second person saved in between, their change went out in the first saver's name, unasked. Every save now writes down who made it and when (`Events\LastSave`, post meta `socdis_event_saved` on the record), and a job updates, or asks for approval, only when its user is still the one who saved last; the later save has a job of its own. Making the new dates of a series needs nobody's name and is not held back. Second, an edit (T14) is carried out by a job that may run minutes or hours later, and it sent the event as it was by then. The edit now names what it was agreed for (section 3): the content's hash and the start and end of each date, because the hash of a series leaves its dates out. The job sends nothing when the hash differs, when a date still to come that its giver saw has moved or is gone, or when a date its giver saw gone is listed again while its event is still on the platform (`EventSync::date_returned()`). It ends the edit as not applied and says so. A save made while an edit was on its way found the target busy and was left alone; once the edit has ended, well or not, the check of that save is queued again in the name of whoever made it (`EventWatcher::check_again()`), so their change is sent when they hold Manage and sent for approval otherwise.

**Wording written for one account.** An event name, description or message that an author wrote for one account (`override.text`, `override.event.description`, `override.event.announcement`, an embed's own title or description) belongs to the target and does not follow the event. It never holds a change back: the event saves as usual, the edit above carries the new date, time and place to the platform, and that wording is sent again as it is. What the plugin cannot do is rewrite it, so the person who changed the event is told (Dave's decision 2026-12-15). `EventContent::own_wording()` lists the parts a target words itself, by what the account makes (the text is the event's name, or the message where only a message goes out). `EventWatcher` marks an event as changed (`RecentChange`, a transient holding a time for five minutes) when a save changed the post's title, text or excerpt (`post_updated`, the only moment the earlier wording is known) or left a live event behind; a save that changes nothing marks nothing. A target's summary then carries `wording` and `review`: `review` is the time of that change while the target is live with wording of its own, or 1 when no save was marked but the platform is behind. The edit screens raise one warning toast per change and browser tab (`assets/src/wording.js`): on the classic edit screen from the box, after the reload that follows a save; in the block editor from `WordingWatch`, which reads the targets again when the post and its meta boxes have been saved. The toast names the account and leads to its wording. An account that follows the event in everything is updated without a word. An event that an author chose to post as a message only is a message like any other and is not updated by itself; its own text gets the same warning.

**Trash.** Trashing or deleting an event in WordPress, or a date dropping out of a series, never deletes anything on a platform by itself (threat 23). Removal happens only through the Delete button or an update asked for by a user who holds Delete.

**Screens.** In the composer (section 9) an account that makes an event shows the dates with their state and a link to each live one, the place and time zone, and a preview card of the event. Its name, description (with the platform's counter), routes where the platform takes them and cover image (the first image) are the event's own until "Customise for this account" is switched on (since 2.2.0). Where the account does both, the choice (an event, a message, or an event and a message) comes first, as a setting beside that switch; with both, the customised fields include "Message text", there is a second preview for the message, and the posted message is linked. Events plugins mostly use the classic edit screen, which has no sidebar, so `Admin\ShareBox` adds a "Social Dispatch" box there. Since 2.2.0 the box holds the short share of section 9, the same as the block editor's sidebar (the accounts with their tick boxes, the time and the one button), and a click on an account opens the composer in a dialog over the edit screen (`assets/src/components/ShareBox.js`), so sharing never leads away from the event being edited. What is shared is the event as last saved. While a platform is behind a change that was just saved the box says so, and looks again every 15 seconds until the queue has caught up. After a save that changed the event, a toast warns about accounts with wording of their own (see above); its button opens the composer on that account, with the fields of the live event open where the reader may change them. Without JavaScript the box is the plain list with a link to the post's Social Posts page.

**What the sources read.** Events Manager: the event's own row of `{prefix}em_events` (`event_start` and `event_end` in UTC, `event_timezone`, `event_all_day`, `location_id`), and post meta `_event_id` and `_event_type`; the meta `_event_start`, `_event_end`, `_event_timezone`, `_event_all_day` and `_location_id` are read only when the row is missing, because Events Manager 7.10 writes the start and end meta with the times of the save before, so after a time change the meta still holds the old time; for a series the rules in `{prefix}em_event_recurrences` and its dates in `{prefix}em_events`; the place from `{prefix}em_locations` and the location post's address meta. A repeating event of Events Manager 7 is an `event` post whose `_event_type` is `recurring`; the `event-recurring` type is what older versions used. The Events Calendar: `_EventStartDateUTC`, `_EventEndDateUTC`, `_EventTimezone`, `_EventAllDay`, `_EventVenueID` and the venue's address meta; a series of Events Calendar Pro is recognised by `_EventRecurrence` and its dates are read from `{prefix}tec_occurrences` when that table exists. Divi Events Extended (1.3.1): post meta `_de_event_start_utc` and `_de_event_end_utc` (or the `_local` pair in the event's zone), `_de_event_timezone`, `_de_event_all_day`, `_de_event_tba` (a time still to be announced, read as all-day), `_de_event_rrule` (an iCalendar rule; the series' rule is that rule without `UNTIL` and `COUNT`, with `_de_event_exdates`, the time of day and the length) and `_de_event_venue_id`; the dates of a series from `{prefix}de_event_occurrences` (`event_id` is the post, `start_utc`, `end_utc`); the venue from the `de_venue` post's title, `_de_venue_address`, `_de_venue_city`, `_de_venue_lat` and `_de_venue_lng`. That plugin writes all of an event's meta and rebuilds its table of dates inside `save_post`, before `EventWatcher` runs. `_de_event_virtual_url` is never read, because the plugin can keep an online event's link for people who booked, and `_de_event_status` (cancelled, postponed) is not acted on. When Divi Events Extended shows The Events Calendar's events, they stay `tribe_events` posts. Its reader was written from the plugin's code and has not been run with it: the plugin needs the Divi theme. Events Manager 7.10.1 was run on a test site on 2026-12-15 against the scripted events platform: a single event with a time zone and a venue, and a weekly event, were shared from the dialog, and a new time saved in Events Manager reached the live events from the queue about 20 seconds later (all four live dates of the weekly one). The Events Calendar was not installed in a build session: its layout is laid out in `EventSourcesTest` as its code writes it, and is on the list to confirm (PLATFORM-CAPABILITIES.md).
