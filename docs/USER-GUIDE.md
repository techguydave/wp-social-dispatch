# User guide

Part of the [Social Dispatch documentation](../README.md#documentation). How to use the plugin once it is installed and an account is connected (the [README](../README.md#quick-start) has the first steps): who may do what, writing and sending posts, the settings, the encryption key and removing the plugin. Connecting each platform is in [Connecting accounts](CONNECTING-ACCOUNTS.md), events in [Sharing events](EVENTS.md).

- [Who may do what](#who-may-do-what)
- [Writing, approving and sending](#writing-approving-and-sending)
- [Settings](#settings)
- [The encryption key](#the-encryption-key)
- [Removing the plugin](#removing-the-plugin)

## Who may do what

Permissions are given per connected account, to roles or to single users. A person's rights on an account are those of their role plus those given to them by name.

| Right | What it allows on that account |
|---|---|
| View only | See the account and its posts on every screen (Social Posts, the share box, the calendar, the dashboard), from the moment a post is submitted for approval, and change nothing. A draft stays with its author. Every other right includes it. |
| Create | Write a post and submit it for approval. Also needs the right to edit the WordPress post. |
| Send | Send or schedule a post without anyone else approving it. |
| Approve | Approve or reject posts that others submitted, and edit them while they wait. |
| Manage | Reschedule, unschedule and retry posts, and edit a live post where the platform allows it. |
| Delete | Remove a live post from the platform. |

- People with no rights on any account do not see the plugin at all. No role starts with a right: until you give some under **Settings**, only administrators see the plugin, and its screens remind them of that with a **Give rights** button (dismiss it if nobody else should see the plugin). To let someone look without changing anything, give them **View only**.
- On a multisite network, rights are given per site, and only to people who are members of that site. Taking someone off a site ends their rights there.
- With **Require a different approver** on for an account, nobody can approve a post they wrote or edited themselves. That includes **Delete and repost** by someone who holds Approve but not Send, because it would put their own change online on their own word.
- Content cannot be changed after it was approved: a change sends it back for approval.
- Connecting accounts, permissions and settings are for users who can manage the plugin's settings (the `socdis_manage_settings` capability, given to administrators on activation). By default they also hold every right on every account; that can be turned off under [Settings](#settings).
- The **Audit log** records who did what, including refused attempts. Only the Administrator role can read it.

The full rules, with a table of every state and right, are in [docs/ARCHITECTURE.md](ARCHITECTURE.md), section 4.

## Writing, approving and sending

- A post has one text, link and set of media, which every account inherits. Each account's card can override them, shows a counter against that platform's limit, and can be reset to the shared content. Media comes from the Media Library; the picker opens on a **Social Dispatch** collection of files chosen before (also a filter in the Media Library's list view). Someone who may not upload files in WordPress (a contributor, unless you changed that) has no Media Library to pick from: their social posts go out with the images the shared post already has.
- On Discord, **Send as an embed** turns the post into a card with a title, a description, a colour, the link and the first image. Title and description follow the post's title and excerpt until you change them for that account. What the card takes from the post is approved with it: if the post's title or excerpt (or, without an excerpt, its text) changes after approval, the card needs approval again. Where there is no such title or excerpt (a social post written in the plugin, or a link to another site), turning the switch on fills the card from the text you already typed: the first line becomes the title, which opens the link, and the rest the description.
- When a platform does not take an image as it is (its type, size or shape), the account's card says so and offers **Convert**, **Make smaller** or **Crop** (preset shapes or free). The original stays untouched: a prepared copy is sent, and the card says what will be sent. A changed crop after approval needs approval again.
- **Publish** sends, or schedules, on accounts where you hold Send, and submits for approval on accounts where you hold only Create. The answer says what happened on each account.
- Approvers find waiting posts in **Social Posts** (the menu shows how many) and get an email. Rejecting needs a comment, which the author receives. To reject a post on every account where it waits for you at once, use **Reject the whole post** on the post's page, or **Reject** under its title in the list: one reason goes to the author for each account. Accounts where you may not reject are left as they are, and the notice says how many.
- **Approve**, **Send**, **Publish**, a change to a live post and **Delete and repost** apply to the content on your screen. If someone changed it after you opened it, nothing is approved or sent: you are told so, the screen shows the content as it is now, and you decide again.
- A post that failed for a temporary reason is retried after 1, 5, 15, 60 and 180 minutes. If the platform refuses the login, the account is marked "needs reconnecting" and the people who manage settings are told.
- A live post can be edited on Facebook Pages and Discord (text and link only). On Instagram, Threads and Bluesky, which cannot edit, use **Delete and repost**. A change to a live post reaches the platform a moment later, as you made it or not at all: if the content changed again in the meantime, nothing is sent and you are asked to look at it once more.
- Moving a WordPress post to the trash never removes anything from a platform. Its social posts stay in **Social Posts**, with a warning, so that a live post is deleted only on purpose. The same goes for moving a social post itself to the trash.

## Settings

Under **Social Dispatch → Settings → General settings**. Like the account changes below them, they are stored by the one **Save changes** button at the bottom of the screen:

| Setting | Default | What it does |
|---|---|---|
| Content that can be shared | Posts | The content types whose editor gets the Social Dispatch panel. Social posts can always be shared. The content types of an events plugin are marked "events of …" ([Sharing events](EVENTS.md)). |
| Dates of a repeating event to keep on a platform | 4 | Between 1 and 12. Shown when an events plugin is active. |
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
- Nothing is ever removed from the platforms by deleting the plugin. To cut the platforms' side as well, disconnect each account first, then revoke access where it was given: remove the Discord bot from the server or reset its token, delete the Bluesky app password, delete the Ride with GPS token, or remove the app under the Facebook, Instagram or Threads account's settings.
- **Disconnect** on an account erases its stored credentials at once, whatever the setting says, and keeps its history.
