# Connecting accounts

Part of the [Social Dispatch documentation](../README.md#documentation).

- [Discord](#discord)
- [Ride with GPS](#ride-with-gps)
- [Bluesky](#bluesky)
- [Facebook Pages](#facebook-pages-create-the-meta-app)
- [Instagram](#instagram)
- [Threads](#threads)

Accounts are connected under **Social Dispatch → Settings → Connect an account** by a user who can manage the plugin's settings (administrators by default). Nothing needs to go in `wp-config.php`: app IDs, app secrets, tokens and passwords are entered on that screen and stored encrypted.

The connect form shows these same steps for the platform you choose, with a direct link to the page where its app or app password is created.

Three things apply to every platform:

- **Who may post is set per account.** A newly connected account has no grants. Give roles or users Create, Send, Approve, Manage or Delete on it in the matrix on the same screen.
- **Facebook, Instagram and Threads need the site on HTTPS**, because they send the user back to the site after login. They also fetch images and video themselves from your Media Library, so media URLs must be reachable from the internet without a login. A site on `localhost`, behind a password, or with hotlink protection cannot post media to them.
- **Reconnect** on an account's row runs the same steps again and replaces its credentials in place. Grants, queued posts and history are kept.

## Discord

Discord is connected through a bot that you create yourself and invite to your server. One account is the bot and one channel: it posts messages in that channel and makes events in the channel's server ([Sharing events](EVENTS.md)). Anyone who has the bot's token can act as the bot, so treat it like a password.

1. In the [Discord Developer Portal](https://discord.com/developers/applications), choose **New Application** and give it a name. Open **Bot**, choose **Reset Token** and copy the token.
2. Open **OAuth2 → URL Generator**. Tick the **bot** scope, then the permissions **View Channels**, **Send Messages**, **Send Messages in Threads**, **Embed Links**, **Attach Files**, **Create Events** and **Manage Events**. Open the generated URL and add the bot to your server (you need the Manage Server permission there).
3. In Social Dispatch, choose **Discord**, paste the token and choose **List servers**, then pick the server. Its channels are listed next, grouped by category: the text and announcement channels and the open public threads the bot can post in. Pick the channel to post in. If a channel is missing, give the bot access to it (a private channel needs the bot added to it), or type its ID instead: turn on Developer Mode in Discord (**User Settings → Advanced**), right-click the channel and choose **Copy Channel ID**. For a forum, use one of its threads.
4. Connect. To post in more channels, connect an account for each with the same token.

![The connect form for Discord: the steps, the bot token, the server picked from a list, then the channel picked from that server's channels](images/connect-discord.webp)

**Changing the channel.** An account's card in **Settings** shows its server, which stays as it is, and its channel. Choose **Change** beside the channel, pick another channel of the same server (or type its ID) and choose **Post here instead**. The account keeps its permissions, queued posts and history; posts already live stay where they were. To post in another server, connect a new account. **Reconnect** keeps the server too: only a channel of the account's own server can be picked there.

Messages: 2,000 characters; up to 10 files of at most 20 MiB each, images or video; alt text up to 1,024 characters. Mentions in the text (`@everyone`, roles, users) are never triggered.

Events: name up to 100 characters, description up to 1,000, place up to 100; one cover image (JPEG, PNG or GIF). An event needs a start in the future, and a server holds at most 100 events to come.

To disconnect for good, also remove the bot from the server or reset its token.

**Updating from a version before 2.0.0.** Discord accounts used to be connected with a webhook URL. Webhooks are no longer used: after the update such an account stops posting and is marked "needs reconnecting". Create the bot as above, then choose **Reconnect** on the account's row, enter the bot's token and pick the channel. The account keeps its permissions, queued posts and history. The bot cannot change messages the webhook posted, and can delete them only if its role also has the **Manage Messages** permission. Once every account is reconnected you can delete the webhooks in Discord.

## Ride with GPS

Ride with GPS events are made on your club's organization account. An administrator of the club creates an API client and a token for it on Ride with GPS; no approval is needed. This account makes events only ([Sharing events](EVENTS.md)), and events are made public on Ride with GPS.

1. Sign in to Ride with GPS as an administrator of the club and switch to the club's organization account.
2. Open the [API clients page](https://ridewithgps.com/api/api_clients) and create an API client (any name). Its page shows the API key.
3. Edit the API client and choose **Create new Auth Token**. Copy the token it shows.
4. In Social Dispatch, choose **Ride with GPS**, paste the API key and the token, and connect.

Routes: give the IDs or addresses of routes when sharing an event. Only routes the club owns are attached; Ride with GPS leaves out any other without saying so. To disconnect for good, also delete the token or the API client on Ride with GPS.

## Bluesky

Bluesky is connected with an **app password**, never with your main password. Social Dispatch refuses anything that does not look like an app password.

1. In Bluesky, open [**Settings → Privacy and security → App passwords**](https://bsky.app/settings/app-passwords) and choose **Add App Password**. Name it (for example "WordPress"), leave "Allow access to your direct messages" off, and copy the password. It looks like `abcd-efgh-ijkl-mnop` and is shown once.
2. In Social Dispatch, choose **Bluesky**, enter your full handle (such as `example.bsky.social`, or your own domain if you use one) and the app password, and connect.

Limits: 300 characters (counted as Bluesky counts them); up to 4 images of at most 2 MB each, or one MP4 video of at most 50 MB, with alt text. Larger images are swapped automatically for the largest size WordPress has that fits. Links and hashtags in the text become clickable; a post with a link and no media gets a link card.

Video: Bluesky processes a video before the post appears, which can take a few minutes; the post shows as "sending" meanwhile. Your Bluesky account needs a verified email address, and Bluesky limits how much video an account may post in a day.

Not supported yet: mentions, and accounts hosted on a server other than Bluesky's own (`bsky.social`). Posts cannot be edited on Bluesky. To revoke access, delete the app password in Bluesky.

## Facebook Pages: create the Meta app

Facebook Pages uses a Meta app that you create once, in your own Meta developer account; it stays private to you and needs no App Review as long as only people with a role on the app use it for Pages they manage. Instagram is set up separately (below), though it can use the same app.

1. Go to [Meta for Developers: create an app](https://developers.facebook.com/apps/creation/), register as a developer if asked, and choose **Create app**. When asked what the app is for, pick the use case for managing Pages. Meta renames these screens from time to time; you are looking for the option that mentions Pages.
2. Under **App settings → Basic**, add your site's domain (for example `example.org`; the connect form shows yours) to **App domains** and save. If Meta refuses the domain, first choose **Add platform** at the bottom of that page, pick **Website** and enter your site's address as the Site URL.
3. In the app's dashboard, under the Facebook Login settings (**Facebook Login for Business** on some apps), check that **Client OAuth login** and **Web OAuth login** are on, add the redirect address to **Valid OAuth Redirect URIs** and save. Social Dispatch shows the exact address to copy when you choose Facebook Pages on the connect form. It looks like `https://example.org/wp-admin/admin-post.php?action=socdis_oauth_callback&platform=facebook` and must match character for character, including everything after the question mark.
4. Under **App settings → Basic**, copy the **App ID** and **App secret**.
5. In Social Dispatch, choose **Facebook Pages**, enter the App ID and App secret, and save.
6. Switch the app from Development to **Live** mode before real use. Posts made by an app in Development mode are visible only to people with a role on the app, and become public when you switch, so delete test posts first.

## Facebook Pages

1. Complete "create the Meta app" above.
2. Choose **Facebook Pages → Connect**. Facebook asks you to log in and to pick the Pages to share. You must be able to create content on each Page.
3. Every Page you pick becomes its own account in Social Dispatch. Label them and set their grants.

Social Dispatch asks for `pages_show_list`, `pages_read_engagement`, `pages_manage_posts` and `business_management` (the last is what lets Pages inside a business portfolio appear). It keeps one Page token per Page and discards your personal token. Page tokens do not expire, but stop working if you change your Facebook password, lose your role on the Page or remove the app; the account is then marked "needs reconnecting".

If Facebook's login shows an error:

- **Invalid Scopes: …** The app does not offer the permission named. Add it to the app under **Use cases → Customize**, then connect again.
- **Can't load URL: the domain of this URL isn't included in the app's domains.** The app domain or the redirect address is missing or differs from what Social Dispatch shows. Repeat steps 2 and 3 of "create the Meta app".

Limits: text, a link (Facebook builds the preview), up to 10 photos, or one video. Photos and video cannot be mixed in one post.

## Instagram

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

## Threads

Threads has its own app ID and secret, separate from Facebook's, although you create it in the same place.

1. At [Meta for Developers: create an app](https://developers.facebook.com/apps/creation/), create an app (or open your existing one) and add the **Access the Threads API** use case.
2. In that use case's settings, add the redirect address Social Dispatch shows for Threads to the **Redirect Callback URLs**. It must match character for character.
3. Under **App settings → Basic**, copy the **Threads App ID** and **Threads App secret** (not the Facebook ones).
4. Until the app has been through App Review, only **Threads testers** can connect: under **App roles → Roles**, add your Threads account as a Threads Tester, then accept the invitation in Threads under **Settings → Account → Website permissions → Invites**.
5. In Social Dispatch, choose **Threads**, enter the Threads App ID and secret once, then **Connect** and approve in Threads.

Social Dispatch asks for `threads_basic`, `threads_content_publish` and `threads_delete`. The login lasts 60 days and is renewed automatically whenever the account posts, so an account in regular use does not need reconnecting; one left unused for 60 days does.

Limits: 500 characters (emoji count as more than one); JPEG or PNG images up to 8 MB and video up to 1 GB; 2 to 20 items make a carousel. A text post's link becomes its preview card. Threads allows 250 posts and 100 deletes a day per account. Posts cannot be edited.
