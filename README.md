# Social Dispatch

A WordPress plugin that shares your content to Facebook Pages, Instagram,
Threads, Bluesky and Discord through each platform's official API. Every
connected account has its own permission grants (create, send, approve, manage,
delete), with approvals, scheduling, edit sync, deletion and an audit log.

> Status: version 1.0.0, the first stable release since 0.1.0. All eight build phases are done, the last being a security review of every endpoint and action. The platform adapters are tested against scripted answers, not yet against the live services, so treat a first post on each platform as a test. What could not be done or differs from the original brief is listed in [docs/SPEC-DIFFERENCES.md](docs/SPEC-DIFFERENCES.md).

- Requires WordPress 7.2 or later and PHP 8.2 or later (with the `sodium` extension, which PHP includes by default).
- Licence: GPL-2.0-or-later.
- Uses official platform APIs only. It sends nothing anywhere else: no telemetry, no third-party services.

## Contents

- [Installing](#installing)
- [First steps](#first-steps)
- [Who may do what](#who-may-do-what)
- [Connecting accounts](#connecting-accounts): [Discord](#discord), [Bluesky](#bluesky), [Facebook Pages](#facebook-pages-create-the-meta-app), [Instagram](#instagram), [Threads](#threads)
- [Writing, approving and sending](#writing-approving-and-sending)
- [Settings](#settings)
- [The encryption key](#the-encryption-key)
- [Removing the plugin](#removing-the-plugin)
- [Troubleshooting](#troubleshooting)
- [Documentation](#documentation)

## Installing

The plugin is not on WordPress.org. Each release has a ZIP on the repository's [Releases](https://github.com/techguydave/wp-social-dispatch/releases) page, with a checksum and a list of bundled software (SBOM).

1. Download `social-dispatch-<version>.zip` from the release.
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**, choose the ZIP and install it. To update, upload the newer ZIP the same way and choose **Replace current with uploaded**; your accounts, permissions and posts are kept.
3. Activate **Social Dispatch**.

Nothing has to be added to `wp-config.php`. Scheduled sending relies on WordPress's own scheduler (WP-Cron), so a site with few visitors should have a real cron job calling `wp-cron.php`, as for any scheduled post.

## First steps

1. Open **Social Dispatch → Settings** and connect an account ([Connecting accounts](#connecting-accounts)).
2. On the same screen, unfold the account and tick who may do what on it, then **Save changes**. A new account has no permissions, so nobody but people who manage the settings can use it yet.
3. Write a post: either **Social Dispatch → Social Posts → Add Social Post** for a post that exists only on social platforms, or the **Social Dispatch** panel in the editor of a blog post.
4. Follow it in **Social Dispatch → Social Posts** or on the **Calendar**.

The Dashboard, where the menu opens, shows a checklist of these steps until they are done. WordPress's own Dashboard also gets a **Social Dispatch** box with the same counts, the next posts to go out and anything that failed.

## Who may do what

Permissions are given per connected account, to roles or to single users. A person's rights on an account are those of their role plus those given to them by name.

| Right | What it allows on that account |
|---|---|
| Create | Write a post and submit it for approval. Also needs the right to edit the WordPress post. |
| Send | Send or schedule a post without anyone else approving it. |
| Approve | Approve or reject posts that others submitted, and edit them while they wait. |
| Manage | Reschedule, unschedule and retry posts, and edit a live post where the platform allows it. |
| Delete | Remove a live post from the platform. |

- People with no rights on any account do not see the plugin at all.
- With **Require a different approver** on for an account, nobody can approve a post they wrote or edited themselves.
- Content cannot be changed after it was approved: a change sends it back for approval.
- Connecting accounts, permissions and settings are for users who can manage the plugin's settings (the `socdis_manage_settings` capability, given to administrators on activation). By default they also hold every right on every account; that can be turned off under [Settings](#settings).
- The **Audit log** records who did what, including refused attempts. Only the Administrator role can read it.

The full rules, with a table of every state and right, are in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), section 4.

## Connecting accounts

Accounts are connected under **Social Dispatch → Settings → Connect an account** by a user who can manage the plugin's settings (administrators by default). Nothing needs to go in `wp-config.php`: app IDs, app secrets, tokens and passwords are entered on that screen and stored encrypted.

The connect form shows these same steps for the platform you choose, with a direct link to the page where its app or app password is created.

Three things apply to every platform:

- **Who may post is set per account.** A newly connected account has no grants. Give roles or users Create, Send, Approve, Manage or Delete on it in the matrix on the same screen.
- **Facebook, Instagram and Threads need the site on HTTPS**, because they send the user back to the site after login. They also fetch images and video themselves from your Media Library, so media URLs must be reachable from the internet without a login. A site on `localhost`, behind a password, or with hotlink protection cannot post media to them.
- **Reconnect** on an account's row runs the same steps again and replaces its credentials in place. Grants, queued posts and history are kept.

### Discord

Discord posts through a channel webhook. Anyone who has the webhook URL can post to the channel, so treat it like a password.

1. In Discord, open **Server Settings → Integrations → Webhooks** (you need the Manage Webhooks permission) and choose **New Webhook**.
2. Give it a name, pick the channel, and choose **Copy Webhook URL**.
3. In Social Dispatch, choose **Discord**, paste the URL, and connect. To post into a forum or thread rather than the channel itself, also enter that thread's ID (turn on Developer Mode in Discord, then right-click the thread and choose **Copy Thread ID**).

Limits: 2,000 characters; up to 10 files of at most 20 MiB each, images or video; alt text up to 1,024 characters. Mentions in the text (`@everyone`, roles, users) are never triggered. To disconnect for good, also delete the webhook in Discord.

### Bluesky

Bluesky is connected with an **app password**, never with your main password. Social Dispatch refuses anything that does not look like an app password.

1. In Bluesky, open [**Settings → Privacy and security → App passwords**](https://bsky.app/settings/app-passwords) and choose **Add App Password**. Name it (for example "WordPress"), leave "Allow access to your direct messages" off, and copy the password. It looks like `abcd-efgh-ijkl-mnop` and is shown once.
2. In Social Dispatch, choose **Bluesky**, enter your full handle (such as `example.bsky.social`, or your own domain if you use one) and the app password, and connect.

Limits: 300 characters (counted as Bluesky counts them); up to 4 images of at most 2 MB each, or one MP4 video of at most 50 MB, with alt text. Larger images are swapped automatically for the largest size WordPress has that fits. Links and hashtags in the text become clickable; a post with a link and no media gets a link card.

Video: Bluesky processes a video before the post appears, which can take a few minutes; the post shows as "sending" meanwhile. Your Bluesky account needs a verified email address, and Bluesky limits how much video an account may post in a day.

Not supported yet: mentions, and accounts hosted on a server other than Bluesky's own (`bsky.social`). Posts cannot be edited on Bluesky. To revoke access, delete the app password in Bluesky.

### Facebook Pages: create the Meta app

Facebook Pages uses a Meta app that you create once, in your own Meta developer account; it stays private to you and needs no App Review as long as only people with a role on the app use it for Pages they manage. Instagram is set up separately (below), though it can use the same app.

1. Go to [Meta for Developers: create an app](https://developers.facebook.com/apps/creation/), register as a developer if asked, and choose **Create app**. When asked what the app is for, pick the use case for managing Pages. Meta renames these screens from time to time; you are looking for the option that mentions Pages.
2. Under **App settings → Basic**, add your site's domain (for example `example.org`; the connect form shows yours) to **App domains** and save. If Meta refuses the domain, first choose **Add platform** at the bottom of that page, pick **Website** and enter your site's address as the Site URL.
3. In the app's dashboard, under the Facebook Login settings (**Facebook Login for Business** on some apps), check that **Client OAuth login** and **Web OAuth login** are on, add the redirect address to **Valid OAuth Redirect URIs** and save. Social Dispatch shows the exact address to copy when you choose Facebook Pages on the connect form. It looks like `https://example.org/wp-admin/admin-post.php?action=socdis_oauth_callback&platform=facebook` and must match character for character, including everything after the question mark.
4. Under **App settings → Basic**, copy the **App ID** and **App secret**.
5. In Social Dispatch, choose **Facebook Pages**, enter the App ID and App secret, and save.
6. Switch the app from Development to **Live** mode before real use. Posts made by an app in Development mode are visible only to people with a role on the app, and become public when you switch, so delete test posts first.

### Facebook Pages

1. Complete "create the Meta app" above.
2. Choose **Facebook Pages → Connect**. Facebook asks you to log in and to pick the Pages to share. You must be able to create content on each Page.
3. Every Page you pick becomes its own account in Social Dispatch. Label them and set their grants.

Social Dispatch asks for `pages_show_list`, `pages_read_engagement`, `pages_manage_posts` and `business_management` (the last is what lets Pages inside a business portfolio appear). It keeps one Page token per Page and discards your personal token. Page tokens do not expire, but stop working if you change your Facebook password, lose your role on the Page or remove the app; the account is then marked "needs reconnecting".

If Facebook's login shows an error:

- **Invalid Scopes: …** The app does not offer the permission named. Add it to the app under **Use cases → Customize**, then connect again.
- **Can't load URL: the domain of this URL isn't included in the app's domains.** The app domain or the redirect address is missing or differs from what Social Dispatch shows. Repeat steps 2 and 3 of "create the Meta app".

Limits: text, a link (Facebook builds the preview), up to 10 photos, or one video. Photos and video cannot be mixed in one post.

### Instagram

Instagram needs a **professional** (Business or Creator) account that belongs to a **Meta business portfolio** you have full control of. Personal accounts cannot be posted to through the API. It does **not** need a Facebook Page.

Social Dispatch uses Meta's [Instagram API with unified login](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login), so you can log in with Instagram or with Facebook. It needs a Meta app of your own that is **owned by a business portfolio**, and no App Review as long as only people with a role on the app use it.

1. Go to [Meta for Developers: create an app](https://developers.facebook.com/apps/creation/), register as a developer if asked, and choose **Create app**. Pick the use case **Manage messaging & content on Instagram**, and connect the app to your business portfolio when Meta asks. An app you already have also works if a business portfolio owns it and it uses Facebook Login for Business.
2. In the app's dashboard go to **Use cases → Manage messaging & content on Instagram → Customize**, and open the tab **API setup with Unified login**. The tab is missing when no business portfolio owns the app.
3. Under **Configure your app**, choose **Create new configuration**. Open its preview and choose **Edit permissions**: keep `instagram_basic` and `instagram_content_publish`, and remove what Meta lets you remove (Social Dispatch does not use messages, comments or ads). The preview also shows when the access token expires; choose one that never expires if Meta offers it. Then choose **Use this configuration**.
4. Under **Redirect URL**, enter the redirect address and save. Social Dispatch shows the exact address to copy when you choose Instagram on the connect form. It looks like `https://example.org/wp-admin/admin-post.php?action=socdis_oauth_callback_instagram` and must match character for character. If Meta answers **URL Blocked** when you connect, the address saved there is not the one Social Dispatch shows; also add it under **Facebook Login for Business → Settings → Valid OAuth Redirect URIs**, with **Client OAuth login** and **Web OAuth login** on.
5. Copy the **configuration ID**: it is the number after `config_id=` in the Login URL Meta shows, and it is also listed under **Facebook Login for Business → Configurations**. Under **App settings → Basic**, copy the **App ID** and **App secret** (the Meta app's own, not the Instagram app ID).
6. In Social Dispatch, choose **Instagram**, enter the App ID, App secret and Configuration ID, and save. This is stored separately from Facebook Pages, so enter it here even if both use the same app.
7. Choose **Continue to Instagram**. Log in with Instagram or Facebook, select the business portfolio that owns the Instagram account, select the Instagram accounts to share, skip the ad account if Meta offers one, and approve. If your account is not listed, it is a personal account or belongs to another portfolio; while the app is in Development mode you may also have to invite it as an **Instagram Tester** on the same tab.
8. Each Instagram account you shared becomes its own account in Social Dispatch. Switch the app to **Live** mode before real use.

The permissions come from the configuration in your Meta app, not from Social Dispatch; publishing needs `instagram_basic` and `instagram_content_publish`. The access token belongs to the business portfolio, so it keeps working if the person who connected leaves. If the configuration gives it an expiry, the date is stored with the account and you reconnect before then. It also stops working if the app is removed from the portfolio or the Instagram account moves to another one; the account is then marked "needs reconnecting". Meta's setup page offers webhooks; Social Dispatch does not use them.

**Deleting a post from Social Dispatch may be refused.** Meta documents deleting only for its older Facebook Login setup, with the `instagram_manage_contents` permission. Add that permission to the configuration if Meta offers it; if a delete is still refused, delete the post in Instagram.

Limits: every post needs at least one image or video (no text-only posts); captions up to 2,200 characters; **JPEG images only**, at most 8 MB; a single video is published as a Reel; 2 to 20 items make a carousel. Links in captions are not clickable on Instagram. Publishing takes up to a few minutes because Instagram fetches and processes the media first; the post shows as "sending" meanwhile. Posts cannot be edited.

### Threads

Threads has its own app ID and secret, separate from Facebook's, although you create it in the same place.

1. At [Meta for Developers: create an app](https://developers.facebook.com/apps/creation/), create an app (or open your existing one) and add the **Access the Threads API** use case.
2. In that use case's settings, add the redirect address Social Dispatch shows for Threads to the **Redirect Callback URLs**. It must match character for character.
3. Under **App settings → Basic**, copy the **Threads App ID** and **Threads App secret** (not the Facebook ones).
4. Until the app has been through App Review, only **Threads testers** can connect: under **App roles → Roles**, add your Threads account as a Threads Tester, then accept the invitation in Threads under **Settings → Account → Website permissions → Invites**.
5. In Social Dispatch, choose **Threads**, enter the Threads App ID and secret once, then **Connect** and approve in Threads.

Social Dispatch asks for `threads_basic`, `threads_content_publish` and `threads_delete`. The login lasts 60 days and is renewed automatically whenever the account posts, so an account in regular use does not need reconnecting; one left unused for 60 days does.

Limits: 500 characters (emoji count as more than one); JPEG or PNG images up to 8 MB and video up to 1 GB; 2 to 20 items make a carousel. A text post's link becomes its preview card. Threads allows 250 posts and 100 deletes a day per account. Posts cannot be edited.

## Writing, approving and sending

- A post has one text, link and set of media, which every account inherits. Each account's card can override them, shows a counter against that platform's limit, and can be reset to the shared content. Media comes from the Media Library; the picker opens on a **Social Dispatch** collection of files chosen before (also a filter in the Media Library's list view).
- On Discord, **Send as an embed** turns the post into a card with a title, a description, a colour, the link and the first image. Title and description follow the post's title and excerpt until you change them for that account.
- When a platform does not take an image as it is (its type, size or shape), the account's card says so and offers **Convert**, **Make smaller** or **Crop** (preset shapes or free). The original stays untouched: a prepared copy is sent, and the card says what will be sent. A changed crop after approval needs approval again.
- **Publish** sends, or schedules, on accounts where you hold Send, and submits for approval on accounts where you hold only Create. The answer says what happened on each account.
- Approvers find waiting posts in **Social Posts** (the menu shows how many) and get an email. Rejecting needs a comment, which the author receives.
- A post that failed for a temporary reason is retried after 1, 5, 15, 60 and 180 minutes. If the platform refuses the login, the account is marked "needs reconnecting" and the people who manage settings are told.
- A live post can be edited on Facebook Pages and Discord (text and link only). On Instagram, Threads and Bluesky, which cannot edit, use **Delete and repost**.
- Moving a WordPress post to the trash never removes anything from a platform. Its social posts stay in **Social Posts**, with a warning, so that a live post is deleted only on purpose. The same goes for moving a social post itself to the trash.

## Settings

Under **Social Dispatch → Settings → General settings**. Like the account changes below them, they are stored by the one **Save changes** button at the bottom of the screen:

| Setting | Default | What it does |
|---|---|---|
| Content that can be shared | Posts | The content types whose editor gets the Social Dispatch panel. Social posts can always be shared. |
| Admins have full rights on all accounts | On | "Admins" are everyone who can manage these settings: the Administrator role, and super admins on a multisite network. When off, they need rights like everyone else (and can give them to themselves). |
| Also send notifications by email | On | Notices inside WordPress are always left. |
| Days to keep audit log entries | 90 | Between 30 and 3650. Older entries are removed once a day. |
| Remove all Social Dispatch data when the plugin is deleted | Off | See [Removing the plugin](#removing-the-plugin). |

## The encryption key

Tokens, app secrets and passwords are stored encrypted, and never shown again once entered.

- **By default** the key is derived from the `LOGGED_IN_KEY` and `LOGGED_IN_SALT` values in `wp-config.php`, so there is nothing to set up. If those values are ever changed (some security plugins and hosts rotate them), the stored credentials can no longer be read: put the old values back, or connect each account again and re-enter the app secrets.
- **To rule that out**, add a key of your own to `wp-config.php`: `define( 'SOCDIS_ENCRYPTION_KEY', '…' );` with a base64-encoded 32-byte value (`openssl rand -base64 32` makes one). Then press **Re-encrypt with the current key** under General settings, which moves what is stored to the new key.
- **To replace a key of your own**, define the new one as `SOCDIS_ENCRYPTION_KEY` and the old one as `SOCDIS_ENCRYPTION_KEY_PREVIOUS`, press **Re-encrypt with the current key**, and remove the previous key when the screen says it is no longer needed.

**Tools → Site Health** reports which key is in use. Keep `wp-config.php` out of the backups you share: the database alone does not reveal the credentials, but the two together do.

## Removing the plugin

- **Deactivating** keeps everything and stops sending.
- **Deleting** the plugin from the Plugins screen also keeps everything, unless **Remove all Social Dispatch data when the plugin is deleted** is on. With it on, accounts and their credentials, permissions, social posts, the queue, the audit log and the settings are erased.
- Nothing is ever removed from the platforms by deleting the plugin. To cut the platforms' side as well, disconnect each account first, then revoke access where it was given: delete the Discord webhook or the Bluesky app password, or remove the app under the Facebook, Instagram or Threads account's settings.
- **Disconnect** on an account erases its stored credentials at once, whatever the setting says, and keeps its history.

## Troubleshooting

- **"Social Dispatch needs an encryption key"**: the security keys in `wp-config.php` are missing, too short or not unique, or `SOCDIS_ENCRYPTION_KEY` is malformed. The notice shows a line to add.
- **An account says "needs reconnecting"**: the platform refused its login (a changed password, a removed app, an expired token). Press **Reconnect**; permissions and queued posts are kept.
- **A scheduled post did not go out on time**: WordPress's scheduler runs only when the site is visited. Set up a real cron job, and look at **Tools → Scheduled Actions** for the group `social-dispatch`.
- **"The send was interrupted and this post may have been published"**: a send stopped after the platform may have accepted it. The plugin does not send again on its own, so that nothing is posted twice. Check the account, then retry or delete the entry.
- **Instagram or Threads cannot fetch the media**: the site must be on public HTTPS and the file reachable without a login.
- **Facebook or Instagram login errors**: see the notes under each platform above.
- **Something else**: the reason a post failed is shown on the post and in the audit log. To report a security problem, see [SECURITY.md](SECURITY.md).

## Documentation

- [Architecture, permissions and threat model](docs/ARCHITECTURE.md)
- [What each platform's API allows](docs/PLATFORM-CAPABILITIES.md)
- [What could not be done or differs from the brief](docs/SPEC-DIFFERENCES.md)
- [Development setup, wp-env and live testing](docs/DEVELOPMENT.md)
- [CI/CD pipeline](docs/CI.md)
- [Hooks](docs/HOOKS.md)
- [Security policy](SECURITY.md)
- [Changelog](CHANGELOG.md)
