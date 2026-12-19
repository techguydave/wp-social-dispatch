# Changelog

All notable changes to Social Dispatch are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the plugin uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html). After 1.3.0, commits follow [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/): `composer version:bump` works out the next version from the commits since the last one and writes their section here, each entry made of a commit's description and the details in its body (docs/DEVELOPMENT.md). Entries are not written by hand.

## [Unreleased]

## [2.1.0] - 2026-12-19

### Added

- **permissions:** add a View only right, whole-post rejection and a prompt to give rights.
  - A new "View only" right can be given per account, to a role or a person. It shows the account and its posts on every screen from the moment a post is submitted, and changes nothing. Every other right includes it, so Create, Approve and Delete now also show an account's submitted, scheduled and sent posts. Drafts stay with their authors.
  - A post that waits for approval on several accounts can be rejected on all of them at once, with one required reason, from the post's page or the Social Posts list.
  - A change to a live event that waits for approval can be rejected with a required reason. The platform keeps the event as it is, and the person who made the change is told why.
  - Until anyone has been given a right, the plugin's screens remind administrators that only they can see the plugin, with a button to give rights.
- **editor:** share from one short account list, with the composer in a pop-up.
  - Sharing looks the same everywhere: a short list of accounts with tick boxes, one "When" row and one button that says what pressing it does (Share now, Schedule or Submit for approval). It is in the block editor's sidebar, in the box on a classic edit screen, and in a new step right after publishing.
  - A click on an account opens the composer in a pop-up over the post: the accounts, what the chosen account posts, and how it will look there. The same composer is the post's page on Social Posts.
  - An account posts what the post gives it until "Customise for this account" is switched on. A text that is too long for a platform is named either way.
  - Unticking an account that is still a draft takes it off the post again.
  - An author whose post needs approval can choose its time: approving the post schedules it for that time.
  - The block editor shows a "Social" row in the post's summary and one sentence before publishing. Publishing a post still shares nothing by itself.
- **media:** share images across accounts, and arrange them per account.
  - A post now has one list of images that every account posts, in one order, under "The post" in the composer. Its count is against the platform among the ticked accounts that takes the fewest images.
  - Each account shows the shared images and its own, marked "Only here". "Arrange for this account" opens a pop-up to add images for that account only, leave a shared image out for it or put it back, and order all of them by dragging or with arrows.
  - Blog posts and events get the same shared images, starting from the featured image, with "Use the featured image again" to follow it once more.
  - Media is no longer behind "Customise for this account", which is now about wording only.
  - Existing shares keep exactly what they post: the old per-account lists are converted where nothing is live yet.
- **discord:** pick the channel from a list when connecting, and keep events that post nothing off the calendar.
  - Connecting a Discord account now offers **List servers** once the bot token is typed. Picking a server lists its text and announcement channels and open public threads that the bot can post in, grouped by category, and the channel is picked from that list. Typing a channel ID still works.
  - A Discord account's card in Settings shows the server it posts in by name, read-only, and lets you change its channel to another one in the same server without reconnecting. Reconnecting keeps the server too; to post in another server, connect a new account.
  - The calendar no longer shows an event that is only kept in step on Discord or Ride with GPS. An event that also posts a message, or goes out as a message, is still shown, and the Social Posts list still shows everything.

### Security

- Close the gaps found in the fourth hardening review.
  - Disconnecting an account now always holds. A daily check or "Check now" that was running, a token renewed during a send, or a move of a Discord account to another channel can no longer bring a disconnected account back or store a token for it again.
  - Tokens and other secrets no longer appear in PHP stack traces, where a host or an error-reporting tool records the arguments of each call.
  - When Bluesky cannot process a video, its reason is shown as plain text of at most 300 characters.
  - Fetching another site's page for a Bluesky link card refuses more IPv6 addresses that are not on the public internet.

## [2.0.1] - 2026-12-16

### Security

- Close the gaps found in the third security review.
  A review of the whole plugin with Claude Code's `/security-review` found seven gaps. All are closed:
  - A custom field whose name only looked like one of the plugin's own (written in capital letters, for example) could make a social post pass for the share of another post, or give away the title of a private post. Such names are now refused, and never read.
  - A link card or a Discord card could show the title and the first lines of a published post that visitors cannot open. A link is now described only by the post being shared, or by a post every visitor can open.
  - On a multisite network, someone who was taken off a site kept their rights on that site's accounts. Their rights now end at once and are removed, and rights can be given only to members of the site.
  - When two people saved a live event shortly after one another, the change of someone without the Manage right could go out under the rights of someone who holds it. An update now goes out, or is sent for approval, only in the name of whoever saved last, and a change to a live post is sent as it was made or not at all.
  - What a Discord card takes from the post, its title and excerpt, was not part of what is approved, so the card could change after approval. It is now. After the update, a Discord post with such a card that was approved and has not gone out yet asks for approval once more.
  - With "Require a different approver" on, an author who held Approve and Delete, but not Send, could put their own change online through "Delete and repost". That now needs Send, or somebody else's approval.
  - A request for a page of another site (for a Bluesky link card) could, for an address written in an unusual way, leave without being held to the address that had been checked. It is held to it now, and an address whose host ends in a dot is refused.

## [2.0.0] - 2026-12-16

### Breaking changes

- **events:** Discord accounts connected with a webhook stop posting until they are reconnected with a bot token and the channel's ID. Their permissions and history are kept.

### Added

- **events:** make events on Discord and Ride with GPS, and connect Discord with a bot.
  Events of Events Manager, The Events Calendar and Divi Events Extended can now be shared as events to a Discord server and to a Ride with GPS club. It works one way, from WordPress to the platform. Discord is now connected with a bot, and one Discord account both posts messages and makes events.
  - **Discord accounts are a bot and a channel.** Connect one with a bot token and the channel's ID. It posts messages in that channel and makes events in the channel's server. Webhooks are no longer used: an account connected with a webhook stops posting and is marked "needs reconnecting" until it is reconnected with a bot. Its permissions and history are kept.
  - **An event shared to Discord can be an event, a message, or both.** With both, one message is posted beside the event, with its own text if you write one. The choice cannot change while the share is live.
  - Tick the events plugin's content type under Settings, "Content that can be shared", then share an event from its edit screen: the **Share this event** button in the Social Dispatch box opens the share screen in a pop-up over the event, and closing it leaves you on the event. The account's card shows the event's name, description, dates, place, cover image and, for Ride with GPS, routes.
  - A repeating event becomes one event per date on the platform. The next 4 dates are kept there (a new setting, 1 to 12), a new one is made as dates pass, and approving the series once covers all its dates.
  - When the event changes in WordPress, the platform is updated shortly after the save (about 20 seconds) if the person saving holds Manage on the account, and until then the box on the edit screen and the event's share screen say the new details are on their way, with nothing to press. This holds whatever the account words itself: the date, time and place always go out.
  - When the person saving does not hold Manage on the account, their change is sent for approval instead of to the platform. Everyone who holds Manage on the account gets a notice and an email, once per waiting update, and the event's share screen shows them who made the change with an **Approve the update** button, which sends it. The person who made the change is told when it has gone out.
  - Wording you wrote for one account (an event name, description or message of its own) stays as you wrote it when the event changes. The event still saves, and its date, time and place are still updated on that platform. A warning at the bottom of the edit screen then names the account and leads to its wording, so you can update it with the new details.
  - On Discord, turning on **Send as an embed** now fills a card that would start out blank (a social post written in the plugin, or a link to another site) from the text you already typed: the first line becomes the title, which opens the link, and the rest the description. A card that follows the post's own title and excerpt is left as it is.
  - Nothing is removed from a platform unless someone who holds Delete asks for it. Moving an event to the trash never removes anything.
  - Facebook and Strava are not supported: neither offers a way for a plugin to make events.
  - Fixed: a post's title reached platforms with HTML codes in it, for example `Cool Event &#8211; Rad Edition` for a title typed as "Cool Event - Rad Edition". Titles now go out as typed, on every platform. A share with such a title that was approved but not sent yet asks for approval again, and a live event with such a title is corrected by its next update.
  - Fixed: deleting the plugin with "remove all data" on left queued jobs behind.

### Security

- Close the gaps found in the second hardening review.
  A second review of every route, screen, job and adapter found nine weaknesses, and all nine are fixed. None came from a report: they were found by reading the code and by new tests.
  - **An approval is for what was on the screen.** Approve, Send, Publish, a change to a live post and Delete and repost now apply to the content the person was shown. If someone saved a change in the meantime, nothing is approved or sent: the person is told "The content changed after you opened it", and the screen shows the content as it is now. Before, a change saved between an approver opening the page and pressing the button was approved unseen.
  - **A social post cannot be pointed at another post through custom fields.** The plugin's own fields are now protected from WordPress's custom field editors. Before, someone who could edit one social post could make it show the title, text and image of a post they may not read.
  - **Media is added only by people who could see it.** Someone who may not use the Media Library can add to a share only the media the shared post or the share already has, and media they may read. Before, any file could be named by its number, including the image of another author's private post.
  - **Logged-out requests are stopped however the address is written.** A request that wrote the plugin's address in capitals got past the first check (the routes still refused it), and one sent through WordPress's batch route ended in a PHP error. Both now get the same "log in first" answer as any other.
  - **The audit log cannot be filled by someone without rights.** An entry's details have a size limit, and refused attempts to change permissions are recorded in short, at most 20 a minute for one user. The attempt is refused every time all the same.
  - **A change or delete on a disconnected account says so.** It now ends with "This account is not connected. Reconnect it and try again." Before, it said that the person who made it may no longer manage posts on the account, and recorded a refusal in the audit log.
  - **A page number past the last page shows an empty page.** A very large page number used to end the list of posts in an error, and showed the wrong page of the audit log.
  - **A very large number in a platform's answer no longer ends a send or a login in an error.** A wait stated after a rate limit is read as at most a week, and a token lifetime as at most ten years.

## [1.5.0-beta.1] - 2026-12-15

### Added

- **discord:** send a post as an embed.
  A Discord account can now send a post as an embed: a card with a title, a description, a colour, the post's link and its first image.
  - Turn on **Send as an embed** on the Discord account's card. The title and description follow the post's title and excerpt until you change them for that account; a standalone post starts with them empty.
  - Pick one of Discord's colours or any other colour for the card's edge.
  - The link the card opens is left out of the message text, so Discord does not show a second card for it.
  - The embed is part of the approved content: changing it after approval needs approval again.
  - The preview draws the card, and editing a live post updates or removes it.

## [1.4.0-beta.1] - 2026-12-15

### Added

- **media:** convert, shrink and crop images per account.
  When a platform does not take an image as it is, the account's card on the Social Posts edit page now says why and offers a button to fix it. Nothing is converted on its own: the author presses the button.
  - **Convert**: for example a PNG or WebP to JPEG for Instagram. Transparent areas become white, and an animation sends its first frame. The card says "Will be sent as JPEG."
  - **Make smaller**: lowers quality, then size, until the file fits the platform's limit.
  - **Crop**: preset shapes (1:1, 4:5, 1.91:1, 16:9, limited to what the platform takes) or a free crop, by dragging or with the arrow keys. Each account keeps its own crop, and the preview shows it. An Instagram image outside 4:5 to 1.91:1 is flagged with crop offered as the fix.
  - The original stays in the Media Library untouched. A prepared copy is sent, and **Use the original** undoes the edit.
  - A crop or conversion is part of the approved content, so changing it after approval needs approval again.
  - The media picker opens on a **Social Dispatch** collection of files chosen before, with **All media** one click away. The Media Library's list view can filter by that collection.
  - On WordPress 7.2.1 the space between a platform icon and the account name on the Check tabs now shows. The earlier fix (PR 37) did not reach the label that 7.2.1 wraps around the tab's text.

## [1.3.0] - 2026-12-15

### Changed

- **Edit page redesigned** in two columns: Write and Check on the left, Send and Accounts on the right, which stays in view while scrolling. A post opened from the Social Posts list now uses the full width of the screen, most of it for the left column. In the block editor sidebar the same sections stack.
- Each account shows its state and one main button for its most likely next step; the other actions are under "More actions". "Preview and change" opens that account's own text, link and media in the Check section, in a tab per account, each with its platform's icon.
- Going back from a post to the Social Posts list, by its link or the browser's Back button, now asks first when there are unsaved changes, as leaving the page already did.
- What "Publish all drafts" does is now a tooltip on the button instead of a line of text under it.
- **Previews look like each platform**: Facebook, Instagram, Threads, Bluesky and Discord each lay out the account name, text, media and link card in their own way. They are drawn by the plugin itself: nothing is loaded from the platforms.
- Under the post text, a counter shows the text against the shortest limit of the accounts it goes to.
- The plugin now requires WordPress 7.2 or later (was 7.1).

## [1.2.0-beta.1] - 2026-12-15

### Added

- **Trash** on a post in the list, and a link to the trash. Moving a social post to the trash removes nothing from any platform, and nothing is sent from it while it is there.

### Changed

- **Social Posts** is now the one list of social posts: it replaces the Social Queue and WordPress's own Social Posts list. Each post is one row, with the accounts it goes to inside the row, their states, their actions and a "View on …" link once live. A Type column and filter tell posts written on their own from posts shared from content such as a blog post. Bulk actions apply to every account of the chosen posts. Old links to the Social Queue still arrive at the new list.
- **Add Social Post** has its own menu entry.
- Every share now has a social post record of its own, also when it shares a blog post or page. Shares made before this version are moved to records automatically when the plugin updates; nothing about what was approved, scheduled or sent changes. The `GET /queue` route keeps answering as before, and takes `group=post` and `kind` for the new list.

## [1.1.0-beta.1] - 2026-12-15

### Added

- A **Social Dispatch** box on WordPress's own Dashboard for everyone who uses the plugin: posts by state, the next three to go out, the latest failures, and links to the plugin's screens.
- The audit log shows each account with its platform's icon.

### Changed

- The calendar shows a post once per day, with an icon for each account it goes to, instead of once per account. Its dialog shows a card per account, and the link to a live post reads "View on Facebook", "View on Bluesky" and so on.
- The Settings screen has an **Accounts** section, and one **Save changes** bar at the bottom stores the general settings and the account changes together. The general settings' own **Save settings** button is gone. **Connect an account** sits above the bar, and the bar no longer says "No unsaved changes."

### Fixed

- The dashboard's "Scheduled next" list now includes a post whose time has passed but that has not gone out yet, instead of leaving it out until it is sent.

## [1.0.0] - 2026-12-14

The first stable release since 0.1.0. It also contains everything from the 0.2.0 betas listed below; 0.2.0 itself was never released.

### Added

- General settings at the top of the Settings screen, with their own Save button: which content types can be shared, whether admins (everyone who can manage the settings) have full rights on all accounts, email notifications, how long the audit log is kept, and whether deleting the plugin removes its data. Until now these could only be changed in the database.
- "Re-encrypt with the current key" on the Settings screen, for after the encryption key was changed in `wp-config.php`. It reports how many stored secrets were moved, never overwrites one it cannot read, and says when `SOCDIS_ENCRYPTION_KEY_PREVIOUS` can be removed.
- REST routes `GET` and `POST /settings` and `POST /tools/rotate-key`, for users who can manage the plugin's settings.

### Changed

- Audit log entries are now kept for 90 days by default instead of 365. A site that never saved its own number follows the new default, so entries older than 90 days are removed at the next daily clean-up; set "Days to keep audit log entries" under Settings to keep them longer.
- On the Settings screen the connect form opens from a "Connect an account" button instead of always being shown.
- The README is complete: installing, first steps, permissions, settings, the encryption key, removing the plugin and troubleshooting, besides the setup steps for each platform. `docs/SPEC-DIFFERENCES.md` lists what could not be done or differs from the original brief.

### Fixed

- Deleting the plugin with "remove all data" on now also removes the Instagram app's stored secret, social posts in the trash and unfinished ones, and the plugin's temporary data, on every site of a network that asked for it.

### Security

- Requests from visitors who are not logged in are refused for the whole REST namespace before their arguments are looked at, and the plugin's routes are no longer listed to them in the site's REST index.
- Every endpoint and action was reviewed against the threat model; the record is in `docs/ARCHITECTURE.md`, section 10.

## [0.2.0-beta.2] - 2026-12-14

### Added

- REST API (`social-dispatch/v1`) for accounts, grants, items, targets, bulk actions and the queue. Every route checks a capability, and refusals do not reveal whether something exists.
- Social Queue screen: filter by state and account, act on one target or up to 50 at once.
- Social Posts, a sub-item of the Social Dispatch menu: standalone social posts have WordPress's own list screen, like Posts and Pages, with the state on each account, and their own "Add Social Post" and edit screens. There you write the text, choose accounts, set per-account text, link, media and schedule, then publish. Publishing sends where you may send and submits for approval where you may only create. The list shows the posts you may edit; posts you may review are in the Social Queue.
- Settings screen: the grant matrix for roles and users on each account, account labels, the "different approver" setting and disconnect.
- Block editor sidebar to share a post or page to your accounts without leaving the editor.
- Per-user rate limits on grant changes and bulk actions.
- For developers: a mock account can be added for testing when `SOCDIS_ENABLE_MOCK_ADAPTER` is `true`, or in a development build (the ZIP that CI builds for every pull request and every merge to `dev`, versioned as a build of the next release, for example `0.2.0-beta.2-dev.<run>.g<sha>` after `0.2.0-beta.1`, so WordPress accepts it as newer than the installed release), which needs no change to `wp-config.php`. Releases, betas and release candidates never turn it on by themselves.
- Connect accounts on the Settings screen: Discord (webhook URL), Bluesky (handle and app password), Facebook Pages, Instagram and Threads (login with your own Meta app; the app ID and secret are entered on the same screen and stored encrypted). Instagram uses Meta's Instagram API with unified login: you log in with Instagram or Facebook, the account must belong to a business portfolio, no Facebook Page is needed, and its form also asks for the ID of the login configuration made in the Meta app. Nothing has to be added to `wp-config.php`. The README has setup steps for each platform.
- Posts are now sent. Send jobs publish through each platform's official API, retry temporary failures after 1, 5, 15, 60 and 180 minutes (or the platform's own wait when it gives one), and mark an account as needing reconnection when its login is refused.
- Discord: text, a link, and up to 10 images or videos with alt text. Mentions in the text are never triggered.
- Bluesky: text with clickable links and hashtags, up to 4 images with alt text, or a link card. Images over Bluesky's 2 MB limit are swapped for a smaller size automatically.
- Facebook Pages: text, a link with Facebook's preview, up to 10 photos with alt text, or one video. Every Page you select when connecting becomes its own account.
- Instagram: an image, a Reel, or a carousel of 2 to 20 items, with caption and alt text. JPEG images only.
- Threads: text with a link card, an image, a video, or a carousel of 2 to 20 items, with alt text. The login is renewed automatically while the account is in use.
- The connect form shows each platform's setup steps, the same as in the README, with a direct link to the page where its developer app (Facebook Pages, Instagram, Threads) or app password (Bluesky) is created.
- Content is checked against each platform's limits (length, number and type of media, file size) before it can be submitted or sent.
- Reconnect an account without losing its grants or queued posts.
- For developers: the `socdis_register_adapters` filter adds or removes platforms, and the mock platform now behaves like a real one (`[fail]`, `[retry]`, `[auth]` and `[async]` in the text choose the outcome).
- The mock account form now explains what a mock account is and what to type: any name you like, since it imitates no particular network and is not a handle.
- A Site Health test, "Social Dispatch encryption key", that says where the key comes from and warns when changing the WordPress security keys would make stored credentials unreadable.
- Edit a published post from WordPress where the platform allows it (Facebook Pages and Discord): the text is changed in place. Media of a live post cannot be changed. Where a platform has no editing (Instagram, Threads and Bluesky), "Delete and repost" does it in two steps.
- Delete a published post from its platform, with a confirmation. A failed delete can be retried, and temporary failures are retried automatically.
- Notifications, by email and as a notice in the WordPress admin: approvers are told when a post is waiting for approval; authors when theirs is approved, rejected (with the comment), changed by a reviewer, or fails; administrators when an account needs reconnecting or its login is about to expire (14, 7 and 1 days before). A published post leaves a notice only. Nobody is notified of their own action. Developers can turn emails off per event with the `socdis_notification_email` filter.
- Daily account check: each account's connection is tested once a day, a refused login is reported at once, and an account that works again is restored. Administrators can run the check for one account with "Check now" on the Settings screen, which also shows when the login expires.
- Posting limits: Instagram and Threads accounts show how many posts they have left today, and Threads shows the deletes left beside its Delete button.
- Bluesky: one MP4 video per post, up to 50 MB, with alt text. The post appears once Bluesky has processed the video.
- Trashing or deleting a WordPress post no longer leaves its social posts unattended: you are told which ones are still live (they are never removed from a platform automatically) with a link to review them, queued ones are not sent while the post is in the trash, and nothing can be submitted or sent from a trashed post.
- For developers: actions `socdis_target_content_edited`, `socdis_account_needs_reconnect` and `socdis_account_token_expiring`; the mock platform can edit and delete, and `[fail-edit]`, `[retry-edit]`, `[fail-delete]`, `[retry-delete]` and `[auth-delete]` choose the outcome.
- Dashboard: the Social Dispatch menu opens on a summary of posts by state, what is waiting for approval, what is scheduled next, what failed, accounts that need reconnecting and the latest activity, each shown only to those who may see it.
- Every screen has its own place in the Social Dispatch menu: Dashboard, Social Queue, Social Posts, Calendar, Settings (accounts and permissions), and Audit log. A count beside Social Queue shows how many posts are waiting for your approval.
- Social Queue: links for each state with counts, a search box, pages instead of "Load more", and actions on each row (approve, reject, send now, unschedule, retry and more, depending on your rights).
- Calendar: the scheduled posts you may see, month by month, in the site's time zone. Selecting a post shows its details without leaving the calendar, with a button that opens it in a new tab.
- Audit log screen: who did what and when, filtered by kind of event, result, account, user and platform, and sorted by selecting a column heading. User names link to the Users screen. Only users with the Administrator role can open it or read the log.
- Composer: a character counter for each platform's limit, thumbnails of the chosen media, the platform's icon and name on every account, a clear mark where an account's text differs from the post's with a button to reset it, a date and time picker that names the site's time zone, a preview of what each account will receive, and one Save changes button.
- Platform icons wherever an account is shown. They ship with the plugin; nothing is loaded from another site.
- Help: a Help tab on every screen, an explanation of each right on the permissions matrix, hints on empty screens that say what to do next, and a getting-started checklist on the queue.
- Block editor: a summary of where the post is shared in the document settings, a reminder before publishing, and a "Shared to" column on the Posts and Pages lists.
- Find a person to give rights to by typing part of their name.
- A "View post" link to the live post on its platform, in the Social Queue's Account column and in the "Shared to" column of Social Posts, Posts and Pages. It is shown to people who may see the post's content, and not for posts deleted from the platform.
- Settings: accounts start folded, and selecting anywhere on an account's heading opens or closes it.
- Dismissing a notice no longer reloads the page.

### Changed

- The Settings screen no longer saves each tick as you make it. Changes to rights, account names and the different-approver setting are kept on the screen until you choose Save changes, and you are asked before leaving with unsaved changes. Connecting, reconnecting, checking and disconnecting an account still happen at once.
- Rejecting, deleting, disconnecting and similar steps now ask in a dialog instead of "press again to confirm", and every action reports its result the same way.
- The mock account (development builds only) is now one of the platforms in "Connect an account" instead of a separate form.
- For developers: `GET /queue` now pages with `page` and returns `total`, `pages` and `counts`; `before` and `next_before` are gone. New routes: `GET /audit` and `POST /grants/batch`.
- The encryption key no longer needs a line in wp-config.php. Without `SOCDIS_ENCRYPTION_KEY`, the key is derived from WordPress's own `LOGGED_IN_KEY` and `LOGGED_IN_SALT`. Setting `SOCDIS_ENCRYPTION_KEY` still works, takes priority, and protects stored credentials from a change of those security keys.

### Fixed

- Facebook Pages: connecting no longer stops at "Invalid Scopes: publish_video". That permission is for live video and is no longer asked for.
- Facebook Pages: the setup steps on the connect form and in the README now say which App domain and redirect address to enter in the Meta app, with your site's own domain shown, and what to do when Facebook answers "Can't load URL".

## [0.2.0-beta.1] - 2026-12-14

### Added

- Database tables for accounts, targets, grants and the audit log, created on activation and upgraded by numbered migrations.
- Per-account permissions: effective grants from user and role grants, the permission truth table (tested against the one in docs/ARCHITECTURE.md), and `socdis_*` meta capabilities resolved through `map_meta_cap`.
- The per-target state machine: every transition, its permission check and guards, with state, audit entry and job changes written in one transaction. Send jobs re-check the authoriser and the approved content before sending.
- Credential encryption (XChaCha20-Poly1305 with a key in wp-config.php, bound to its row, with key rotation), a `Secret` wrapper and a scrubber that keeps tokens out of logs and errors.
- The guarded HTTP client: host allowlists, HTTPS only, public-address checks with DNS pinning, re-checked redirects, size and type caps.
- The audit log, with daily retention pruning.
- The private `socdis_social_post` post type.
- The `socdis_target_transitioned` action.

### Changed

- The plugin now installs and runs on PHP 8.2 (the minimum was 8.3). CI tests PHP 8.2 to 8.5.
- The admin menu is now shown to anyone holding a grant on any account, not only to settings managers. Users with no grants still see nothing.
- Uninstalling with "remove all data" on now also drops the plugin's tables, queued jobs and social posts.

### Fixed

- The release SBOM was empty: it now lists the bundled Composer packages (Action Scheduler), and the build fails if any are missing.

## [0.1.0] - 2026-12-14

### Added

- Design documents: platform capabilities, architecture, permission truth table and threat model.
- Plugin skeleton: bootstrap, settings capability, admin page shell, permission and workflow value types.
- Tooling and CI/CD: coding standards, static analysis, taint analysis, unit/integration/security/end-to-end tests, mutation testing, dependency and secret scanning, and a release build with an SBOM, checksums and (on public repositories) build provenance attestation.
