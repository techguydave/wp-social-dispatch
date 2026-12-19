# User guide

Part of the [Social Dispatch documentation](../README.md#documentation). How to use the plugin once it is installed and an account is connected (the [README](../README.md#quick-start) has the first steps): who may do what, writing and sending posts, the settings, the encryption key and removing the plugin. Connecting each platform is in [Connecting accounts](CONNECTING-ACCOUNTS.md), events in [Sharing events](EVENTS.md).

- [Who may do what](#who-may-do-what)
- [Writing, approving and sending](#writing-approving-and-sending)
- [Following your posts](#following-your-posts)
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

![An account unfolded under Settings: its server and channel, the different-approver switch, and a table of roles and people with a tick box for each right](images/account-rights.webp)

The full rules, with a table of every state and right, are in [docs/ARCHITECTURE.md](ARCHITECTURE.md), section 4.

## Writing, approving and sending

### Sharing a post

A post is shared from where it is written: in the block editor from the **Social Dispatch** sidebar (the share icon in the top bar, or the **Social** row in the post's summary), on a classic edit screen from the **Social Dispatch** box. A post written for social accounts only starts under **Social Dispatch → Add Social Post**. Every one of them shows the same three things:

![The Social Dispatch sidebar in the block editor, with a failed account and one waiting for approval at the top, the accounts the post is on, one more ticked under Also share to, and the Share now button](images/editor-sidebar.webp)

- **Share to**: the accounts you may share to, each with a tick box. Ticking an account adds it to the post as a draft; nothing goes out yet. Unticking it takes the draft off again, after asking when you had written something for that account. Accounts the post is already on its way to, or out on, are listed first, each with a sign and where it stands (scheduled for when, waiting for approval, sent, failed).
- **When**: **Immediately**, or a date and time from WordPress's own picker, in the site's time zone. One time serves every account you share together.
- **One button**, which says what pressing it does: **Share now** or **Schedule** on accounts where you hold Send, **Submit for approval** where you hold only Create. With both kinds ticked, a line under it says how many go to approval first. The time you chose goes with a post that is submitted: approving it schedules it for that time. The answer says what happened on each account.

Publishing a post in WordPress shares nothing by itself. The check before publishing says where the post stands with its accounts, and the step right after publishing offers the same list and button. A post can be shared before it is published; a notice then says that its link does not open for visitors yet.

Problems are shown as notices above the list, each with a link to the account: an account that failed (with **Retry** where you may), a rejection with its reason, accounts that wait for your approval.

### The composer

A click on an account opens the composer: in a pop-up over the post you are editing, or as the post's page when you open it from **Social Posts**. The accounts are on the left, what the chosen account posts is in the middle, and how it will look there is on the right. A bar at the bottom holds **When**, **Save** and the one button.

![The composer in a pop-up over a blog post: the accounts on the left, a Bluesky account with its own text on, and a preview of the post on the right](images/composer-dialog.webp)

- An account posts what the post gives it (its title or text and its link) until you switch on **Customise for this account**. Then it has a text and a link of its own, with a counter against that platform's limit, and each of them can be put back to follow the post. Switching it off again takes the account back to the post in everything. A text that is too long for the platform is named even while the switch is off.
- A post written for social accounts has a text of its own, under **The post** at the top of the list: every account posts it unless it is customised. Such a post is saved once it has an account, and keeps at least one; to drop it altogether, move it to the trash from **Social Posts**.
- **Media is shared.** **The post** holds the images every account posts, in order: drag them, or use the arrows on an image. For a blog post or an event they start as its featured image, and **Use the featured image again** goes back to following it. The count beside **Media** is against the platform among your ticked accounts that takes the fewest images, and the screen warns when there are more.
![A social post's own page: every account ticked, the post's text with the counter for the platform with the shortest limit, three shared images in order, and a preview](images/social-post.webp)

- Each account shows the shared images and its own, marked **Only here**, in the order it will post them. **Arrange for this account** opens a pop-up where you add images for that account only (up to what its platform takes, at most 10), leave a shared image out for it or put it back, and order all of them. Shared images you add later reach every account that has not left them out. To take an image off every account, remove it under **The post**.

  ![The Arrange pop-up for an Instagram account: two shared images and one more, each with its number, and a button to add images for Instagram only](images/arrange-media.webp)
- Changing the images after a post is approved asks for approval again, as a changed text does. A post that is already live keeps the images it went out with.
- Media comes from the Media Library; the picker opens on a **Social Dispatch** collection of files chosen before (also a filter in the Media Library's list view). Someone who may not upload files in WordPress (a contributor, unless you changed that) has no Media Library to pick from: their social posts go out with the images the shared post already has.
- On Discord, **Send as an embed** turns the post into a card with a title, a description, a colour, the link and the first image. Title and description follow the post's title and excerpt until you change them for that account. What the card takes from the post is approved with it: if the post's title or excerpt (or, without an excerpt, its text) changes after approval, the card needs approval again. Where there is no such title or excerpt (a social post written in the plugin, or a link to another site), turning the switch on fills the card from the text you already typed: the first line becomes the title, which opens the link, and the rest the description.
- When a platform does not take an image as it is (its type, size or shape), the account says so and offers **Convert**, **Make smaller** or **Crop** (preset shapes or free), whether or not anything else is customised for it. The original stays untouched: a prepared copy is sent, and the account says what will be sent. A changed crop after approval needs approval again.
- What you type is stored by **Save**, and by the one button before it shares. Closing the pop-up, or going back to the list, with something unsaved asks first.
- What else can be done with an account is in its heading: the likely next step as a button (**Approve**, **Reject…**, **Reschedule…**, **Retry**, **View on** the platform), the rest under the **⋯** menu (share this account only, remove it from the post, withdraw to draft, unschedule, edit the live post, delete, delete and repost). You only see what you may do.

### Approving, and after sending

![A post waiting for approval, seen by an approver: Approve and Reject… beside the account, which posts the blog post's title, link and image](images/approve.webp)

- Approvers find waiting posts in **Social Posts** (the menu shows how many) and get an email. On the post's page the bar at the bottom is then about what waits for them: **Approve** or **Approve all**, and **Reject…** or **Reject all…**. Rejecting needs a comment, which the author receives; rejecting on every account at once sends the one reason for each of them, and the same can be done with **Reject** under the post's title in the list. Accounts where you may not reject are left as they are, and the notice says how many.
- **Approve**, **Share now**, **Schedule**, a change to a live post and **Delete and repost** apply to the content on your screen. If someone changed it after you opened it, nothing is approved or sent: you are told so, the screen shows the content as it is now, and you decide again.
- A post that failed for a temporary reason is retried after 1, 5, 15, 60 and 180 minutes. If the platform refuses the login, the account is marked "needs reconnecting" and the people who manage settings are told.
- A live post can be edited on Facebook Pages and Discord (text and link only): choose **Edit the live post** from the account's **⋯** menu, then **Save and update the live post**. On Instagram, Threads and Bluesky, which cannot edit, use **Delete and repost**. A change to a live post reaches the platform a moment later, as you made it or not at all: if the content changed again in the meantime, nothing is sent and you are asked to look at it once more.
- Moving a WordPress post to the trash never removes anything from a platform. Its social posts stay in **Social Posts**, with a warning, so that a live post is deleted only on purpose. The same goes for moving a social post itself to the trash.

### Following your posts

- **Social Posts** lists every post with its accounts, where each stands and what you may do next on it, with filters by state, type and account.

  ![The Social Posts list: an event, a social post and a blog post, each with its accounts, their states (draft, sent, scheduled, waiting for approval, failed) and links such as Approve, Retry and Unschedule](images/social-posts.webp)

- The **Dashboard**, where the menu opens, counts posts by state and lists what waits for approval, what goes out next, what failed, accounts that need attention and the latest activity. WordPress's own Dashboard gets a smaller **Social Dispatch** box with the counts, the next posts and the failures.

  ![The Social Dispatch dashboard: counts of draft, waiting, scheduled, sent and failed posts, and boxes for each list](images/dashboard.webp)

  ![The Social Dispatch box on WordPress's Dashboard](images/wp-dashboard-widget.webp)

- The **Calendar** shows each post that is scheduled, or was sent at a chosen time, on its day, in the site's time zone. An event made as an event, with no message beside it, is left out ([Sharing events](EVENTS.md)).

  ![The calendar for a month, with a scheduled Instagram post on one day](images/calendar.webp)

- The **Audit log**, for the Administrator role only, lists who did what and when, refused attempts included, with filters by result, account, user, platform and event.

  ![The audit log: a table of times, users, events, results, accounts and details](images/audit-log.webp)

## Settings

Under **Social Dispatch → Settings → General settings**. Like the account changes below them, they are stored by the one **Save changes** button at the bottom of the screen:

| Setting | Default | What it does |
|---|---|---|
| Content that can be shared | Posts | The content types whose editor gets the Social Dispatch sidebar, or on a classic edit screen the Social Dispatch box. Social posts can always be shared. The content types of an events plugin are marked "events of …" ([Sharing events](EVENTS.md)). |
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
