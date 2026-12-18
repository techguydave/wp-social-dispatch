# Platform capabilities

Researched on 2026-12-13 from each platform's official documentation. Every adapter's `capabilities()` method returns its row of the matrix below, and validation uses the limits in this file.

**How to read the "Source" marks**

- **[P]** read first-hand from the primary doc page linked in that section.
- **[U]** not found in the primary pages read; the value comes from common knowledge or third-party guides and must be confirmed with a live call when the adapter is built.

## Summary matrix

| | Facebook Pages | Instagram | Threads | Bluesky | Discord |
|---|---|---|---|---|---|
| Auth | OAuth 2 (Facebook Login for Business) | OAuth 2 (unified login: a Facebook Login for Business configuration, log in with Instagram or Facebook) | OAuth 2 (Threads use case, separate app credentials) | App password session (OAuth later) | Bot token and a channel ID (since 2.0.0; a webhook URL before) |
| PKCE | Yes, via the OIDC code flow | Not documented for unified login; `state` only | Not documented; `state` only | Mandatory for OAuth; n/a for app passwords | n/a |
| Token lifetime | Page token: no expiry. User token: about 60 days | Business Integration System User token: no expiry or 60 days, set in the app's configuration | 1 hour, exchanged for 60 days, refreshable | Access: minutes. Refresh: longer, rotating | None |
| Auto-refresh | Not needed for Page token | Not needed when the configuration says never; otherwise re-login before the expiry | Yes, once the token is 24 hours old | Yes (`refreshSession`) | n/a |
| Text limit | 63,206 characters [U] | 2,200 characters [U] | 500 characters; emoji count as UTF-8 bytes | 300 graphemes and 3,000 bytes | 2,000 characters |
| Text-only post | Yes | **No** (media required) | Yes | Yes | Yes |
| Images per post | Multiple [U] | 1, or 2–20 in a carousel | 1, or 2–20 in a carousel | 1–4 | Up to 10 files [U] |
| Video | Yes | Yes (as Reels) | Yes | Yes (1 per post) | Yes, as a file |
| Alt text | Yes [U] | Images only | Images and video, 1,000 characters | Images and video | 1,024 characters per file |
| Media delivery | Public URL or upload | **Public URL** (or resumable upload for video) | **Public URL** | Upload bytes | Upload bytes |
| Edit after publish | **Text only**, own-app posts | **No** | **No** | **No** | **Yes** (text, embeds, files) |
| Delete | Yes | Yes (Facebook Login only) | Yes, 100 per 24 h | Yes | Yes |
| Async publish | No (video: yes) | Yes (containers) | Yes (containers) | Video only | No |

## Differences from the project brief

1. **Instagram delete is documented for the older login only.** Meta's IG Media page says deleting takes a Facebook **User** access token with `instagram_manage_contents` and "only supports Instagram API with Facebook login only". The plugin moved to the Instagram API with unified login on 2026-12-14 (Dave's decision), which gives a Business Integration System User token instead. `instagram_manage_contents` is on Meta's list of permissions such a token can hold, so the adapter still tries the delete, but whether Meta accepts it is untested; when it refuses, the target ends in `delete_failed` and the post has to be deleted in Instagram.
2. **Edit sync works on two platforms only.** Discord edits fully. Facebook edits the post text, and only for posts this app created. Instagram, Threads and Bluesky cannot edit; the UI will say so and offer "delete and repost".
3. **Threads hosts have changed.** The docs now use `threads.com` and `graph.threads.com`, not `threads.net`. The SSRF allowlist uses the new hosts.
4. **PKCE is not available on Threads.** Its authorization docs list no PKCE parameters and call `state` optional. The plugin always sends and verifies `state`. Facebook Login documents PKCE only in its OIDC code flow; Meta describes that flow as still in testing and ties it to the `openid` permission, which the plugin does not request (it is not needed to post, and an unexpected permission can make the login dialog fail). The adapter sends the challenge and the verifier anyway, so they take effect wherever Meta honours them, but the flow's protection rests on the single-use `state`, the WordPress nonce inside it and the app secret.
5. **A Meta app in Development mode publishes content only role users can see.** The app must be switched to Live for the public to see posts. No App Review is needed for your own Pages and accounts (Standard Access).
6. **Bluesky media limits have grown.** Images are now 2 MB each (was 1 MB) and video 300 MB (was 100 MB).
7. **Threads counts emoji by UTF-8 bytes**, not graphemes. The live counter for Threads uses that rule.
8. **Instagram's own docs disagree with themselves** on the daily post quota (100 in one place, 50 in two others). The adapter reads the real figure from `content_publishing_limit` at runtime.

---

## Facebook Pages

**Docs:** [Pages API posts](https://developers.facebook.com/documentation/pages-api/posts) · [Pages API overview](https://developers.facebook.com/documentation/pages-api/overview) · [Getting started](https://developers.facebook.com/documentation/pages-api/getting-started) · [Long-lived tokens](https://developers.facebook.com/documentation/facebook-login/guides/access-tokens/get-long-lived) · [Manual login flow](https://developers.facebook.com/documentation/facebook-login/guides/advanced/manual-flow) · [OIDC flow with PKCE](https://developers.facebook.com/documentation/facebook-login/guides/advanced/oidc-token) · [Facebook Login for Business](https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business) · [App modes](https://developers.facebook.com/documentation/development/build-and-test/app-modes) · [Rate limiting](https://developers.facebook.com/docs/graph-api/overview/rate-limiting/) · [Page feed reference](https://developers.facebook.com/docs/graph-api/reference/page/feed/) · [Page photos reference](https://developers.facebook.com/docs/graph-api/reference/page/photos/)

| Item | Detail | Source |
|---|---|---|
| API version | Graph API v27.0 is the latest. The version is one constant in the adapter. | P |
| Auth | Authorization-code flow at `https://www.facebook.com/v27.0/dialog/oauth`, token exchange at `https://graph.facebook.com/v27.0/oauth/access_token`. `state` is supported and returned unchanged. The redirect URI at token exchange must equal the one used to start the flow. | P |
| PKCE | `code_challenge` and `code_challenge_method=S256` are documented for the OIDC code flow. | P |
| Tokens | A short-lived user token is exchanged (`grant_type=fb_exchange_token`) for a long-lived one lasting about 60 days. `GET /{user-id}/accounts` with that token returns a Page token per Page. "Long-lived Page access token do not have an expiration date and only expire or are invalidated under certain conditions." | P |
| App settings | The redirect address must be listed, exactly and with its query string, under Valid OAuth Redirect URIs (strict mode is always on), and its host under App domains; otherwise the dialog answers "Can't load URL". | P |
| Refresh | None needed for Page tokens. They are invalidated if the user changes password, loses their Page role, or removes the app, so health checks must detect that. | P |
| Permissions | `pages_show_list`, `pages_read_engagement`, `pages_manage_posts`; the Video API guide lists the same three for publishing a video to a Page. `publish_video` is for live video (permissions reference) and is not asked for: Facebook Login rejected it as an invalid scope on a Pages app (seen 2026-12-14), although the Pages API posts guide still mentions it for video. Add `business_management` if the Page sits in a business portfolio. | P (business_management: U) |
| Page tasks | The connecting user must be able to perform `CREATE_CONTENT`, `MANAGE` and `MODERATE` on the Page. | P |
| Post types | Text, link (`message` + `link` on `/{page-id}/feed`), photo (`/{page-id}/photos`), multi-photo (photos uploaded with `published=false`, then attached to a feed post), video (Video API). | P; multi-photo: U |
| Text limit | 63,206 characters. | U |
| Photos | `.jpeg, .bmp, .png, .gif, .tiff`; "Files can not exceed 10MB"; PNG under 1 MB recommended. Given as a public `url` or uploaded. | P |
| Video | Through the Video API with resumable upload. Size and duration limits were not on the pages read. | U |
| Link previews | Customising a link's image requires the Page to own the link. The plugin does not customise previews. | P |
| Scheduling | Native scheduling exists but is **not used**. The plugin schedules with Action Scheduler so that permissions are re-checked at send time. | P |
| Edit | `POST /{page-post-id}` with `message`. "An app can only update a Page post if the post was made using that app." Media cannot be changed. | P; media: U |
| Delete | `DELETE /{page-post-id}`. | P |
| Permalink | `https://www.facebook.com/{page-post-id}`. | P |
| Rate limits | App level: 200 calls per hour × number of users. Page calls are also limited per Page (error code 32). Usage is reported in the `X-App-Usage` and `X-Business-Use-Case-Usage` headers, with `estimated_time_to_regain_access`. | P |
| App Review | Not needed when only people with a role on the app use it with Pages they manage (Standard Access). Advanced Access, App Review and Business Verification are needed only to serve other people's Pages. | P |

**Gotchas**

- "Any data generated while an app is in Development mode, such as test posts, can only be seen by role users." Switch the app to Live before real use. Posts made in Development mode become public at the switch, so delete test posts first.
- Only personal profiles are excluded; the API posts to Pages only.
- Disconnecting and reconnecting produces a new Page token; old post IDs stay valid because they belong to the same app.

## Instagram (Instagram API with unified login)

**Docs:** [Unified login](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login) ([get started](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/get-started), [tokens](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/authentication), [permissions](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/permissions)) · [Facebook Login for Business](https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business) · [Content publishing](https://developers.facebook.com/documentation/instagram-platform/content-publishing) · [IG Media reference](https://developers.facebook.com/documentation/instagram-platform/reference/instagram-media) · [IG User media reference](https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/ig-user/media) · [Publishing limit](https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/ig-user/content_publishing_limit) · [IG Container](https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/ig-container) · [Platform overview](https://developers.facebook.com/documentation/instagram-platform/overview)

| Item | Detail | Source |
|---|---|---|
| Account type | Business or Creator account in a business portfolio. No Facebook Page needed. Found with `GET /me/assigned_instagram_accounts?fields=id,username`. | P |
| Auth | A Meta app owned by a business portfolio, with the use case "Manage messaging & content on Instagram" and a configuration made on its "API setup with Unified login" tab. Dialog: `https://www.facebook.com/dialog/oauth?client_id&config_id&redirect_uri&response_type=code&prompt=login` (plus `state`); no `scope`. Code exchange at `oauth/access_token` with the Meta app ID and secret. Host `graph.facebook.com`. Stored apart from the Facebook Pages app, in `socdis_app_instagram`. | P (`state` and `redirect_uri` on the exchange: from the manual login flow page) |
| Permissions | Held by the configuration, not sent by the plugin. Publishing: `instagram_basic`, `instagram_content_publish`. Meta's default configuration also holds `instagram_manage_messages` (which it calls required), comments and ads permissions; the plugin uses none of them. `instagram_manage_contents` (for delete) is not among those the setup tab names. | P |
| Tokens | One Business Integration System User token per login, owned by the client's business portfolio and covering every Instagram account shared. Expiry is chosen in the configuration (never, or 60 days); the plugin records `expires_in` when Meta sends one. With it `/me` is the system user, so calls always name the Instagram account ID. The portfolio's `client_business_id` is stored with the token; the token management API that would refresh an expiring token needs `business_management` and is not used. | P |
| Post types | Single image, video (published as `REELS`), carousel, Stories. **No text-only posts.** v1 supports image, Reel and carousel. | P |
| Caption | 2,200 characters, 30 hashtags, 20 @-mentions. | U |
| Images | JPEG only ("Extended JPEG formats such as MPO and JPS are not supported"). 8 MB maximum. Aspect ratio 4:5 to 1.91:1. Width 320 to 1440 px. Since 1.4.0 the plugin flags other types and shapes and offers to convert or crop (the author presses the button). | P |
| Reels video | MOV or MP4, H.264 or HEVC, AAC audio, 23–60 FPS. 3 seconds to 15 minutes. 300 MB maximum. 9:16 recommended. | P |
| Carousel | Up to 20 images, videos or a mix. All images are cropped to the first image's aspect ratio. Counts as one post. | P |
| Alt text | `alt_text` on image containers only (added 24 March 2025). "Reels and stories are not supported." | P |
| Media delivery | "We cURL media used in publishing attempts, so the media must be hosted on a publicly accessible server at the time of the attempt." Video may instead use resumable upload to `rupload.facebook.com`. | P |
| Publish flow | 1. `POST /{ig-id}/media` creates a container. 2. Poll `GET /{container-id}?fields=status_code` (`IN_PROGRESS`, `FINISHED`, `ERROR`, `EXPIRED`, `PUBLISHED`). 3. `POST /{ig-id}/media_publish`. Meta recommends polling "once per minute, for no more than 5 minutes". | P |
| Container limits | Containers expire after 24 hours. 400 containers per account per rolling 24 hours. | P |
| Publish quota | 100 posts per 24 hours in the guide; 50 in the carousel section and in the reference example. Read `GET /{ig-id}/content_publishing_limit` for the real value. | P (conflicting) |
| Edit | Only `comment_enabled` can be updated. Captions and media cannot be edited. | P |
| Delete | `DELETE /{ig-media-id}` on `graph.facebook.com`. Posts, Reels, Stories and whole carousels. "Individually deleting media within a carousel is not supported." Documented for a Facebook User token under Facebook Login only; untested with the unified login token (difference 1 above). | P |
| App Review | Saving the configuration gives Standard Access, which "lets you test with people who have a role on your app"; connecting anyone else needs Advanced Access and Live mode. | P |

**Gotchas**

- Meta's delete section shows `POST` in its request syntax but `DELETE` in its heading and cURL example. The adapter uses `DELETE`; not yet confirmed with a live call.
- Local development: Meta cannot fetch media from `localhost`. Use a tunnel, or the mock adapter. See [Connecting accounts](CONNECTING-ACCOUNTS.md).
- Media URLs must stay reachable until the container reaches `FINISHED`. Protected uploads directories and hotlink protection break publishing.
- PNG, WebP and GIF uploads must be rejected at validation time, or converted to JPEG by an explicit user action. The plugin rejects.

## Threads

**Docs:** [Overview and rate limits](https://developers.facebook.com/documentation/threads/overview) · [Posts](https://developers.facebook.com/documentation/threads/posts) · [Delete posts](https://developers.facebook.com/documentation/threads/posts/delete-posts) · [Authorization](https://developers.facebook.com/documentation/threads/get-started/get-access-tokens-and-permissions) · [Long-lived tokens](https://developers.facebook.com/documentation/threads/get-started/long-lived-tokens) · [Publishing reference](https://developers.facebook.com/documentation/threads/reference/publishing) · [Troubleshooting](https://developers.facebook.com/documentation/threads/troubleshooting)

| Item | Detail | Source |
|---|---|---|
| App | The Threads use case in the Meta App Dashboard, with its own Threads app ID and Threads app secret. | P |
| Auth | Authorize at `https://threads.com/oauth/authorize`; exchange the code at `POST https://graph.threads.com/oauth/access_token`. The redirect URI "must match exactly, or the request is rejected". `state` is optional on Meta's side; the plugin always uses it. No PKCE parameters are documented. | P |
| Scopes | `threads_basic`, `threads_content_publish`, `threads_delete`. | P |
| Tokens | Short-lived: one hour. Long-lived (`grant_type=th_exchange_token`): 60 days. | P |
| Refresh | `GET https://graph.threads.com/refresh_access_token?grant_type=th_refresh_token`, allowed once the token is "at least 24 hours old but have not expired". A refreshed token lasts 60 days from the refresh. A token not refreshed for 60 days is dead and needs a reconnect. | P |
| API host | `https://graph.threads.com/v1.0`. | P |
| Post types | `TEXT`, `IMAGE`, `VIDEO`, `CAROUSEL`. | P |
| Text | "Text posts are limited to 500 characters." "Emojis are counted as the number of UTF-8 bytes." | P |
| Links | At most 5 unique links per post, or container creation fails with `THREADS_API__LINK_LIMIT_EXCEEDED`. `link_attachment` works on text-only posts; otherwise the first URL in a text-only post becomes the preview. | P |
| Images | JPEG and PNG. 8 MB maximum. Aspect ratio up to 10:1. Minimum width 320 px. | P |
| Video | MOV or MP4, H.264 or HEVC, AAC, 23–60 FPS. Up to 300 seconds. 1 GB maximum. | P |
| Carousel | 2 to 20 images, videos or a mix. Counts as one post. | P |
| Alt text | `alt_text`, up to 1,000 characters, for images and video. | P |
| Media delivery | Public URLs (`image_url`, `video_url`) fetched by Meta. | P |
| Publish flow | 1. `POST /{user-id}/threads` creates a container. 2. "Wait about 30 seconds", or poll `GET /{container-id}?fields=status,error_message` once per minute for up to 5 minutes. 3. `POST /{user-id}/threads_publish`. Text posts can skip step 3 with `auto_publish_text=true`. Re-publishing a `PUBLISHED` container returns the existing post ID, so a retried publish is safe. | P |
| Publish quota | 250 posts per rolling 24 hours. | P |
| Edit | No edit endpoint appears anywhere in the docs read. Treated as unsupported. | P (absence) |
| Delete | `DELETE /{threads-media-id}`. "The Delete endpoint has a rate limit of 100 deletes per day per account." | P |
| Quota readout | `GET /{user-id}/threads_publishing_limit?fields=quota_usage,config,delete_quota_usage,delete_config`. The plugin shows "deletes left today" from `delete_config.quota_total − delete_quota_usage`. | P |
| Rate limits | Calls per 24 hours = 4,800 × impressions (minimum 10 impressions). | P |
| App Review | Follows the same Standard and Advanced Access rules as other Meta products; own-account use with app roles and Threads testers needs no review. | U |

**Gotchas**

- Containers expire after 24 hours if not published.
- Deleting counts against the daily delete quota; "delete and repost" consumes one delete and one publish.
- A link to another Threads post becomes a quote post, not a link preview.

## Bluesky (AT Protocol)

**Docs:** [Posts guide](https://docs.bsky.app/docs/advanced-guides/posts) · [Rate limits](https://docs.bsky.app/docs/advanced-guides/rate-limits) · [Get started (sessions)](https://docs.bsky.app/docs/get-started) · [Video tutorial](https://docs.bsky.app/docs/tutorials/video) · [OAuth client guide](https://docs.bsky.app/docs/advanced-guides/oauth-client) · Lexicons: [`app.bsky.feed.post`](https://github.com/bluesky-social/atproto/blob/main/lexicons/app/bsky/feed/post.json), [`embed.images`](https://github.com/bluesky-social/atproto/blob/main/lexicons/app/bsky/embed/images.json), [`embed.video`](https://github.com/bluesky-social/atproto/blob/main/lexicons/app/bsky/embed/video.json), [`embed.external`](https://github.com/bluesky-social/atproto/blob/main/lexicons/app/bsky/embed/external.json)

All rows are **[P]**, read from the `bluesky-social/bsky-docs` and `bluesky-social/atproto` repositories.

| Item | Detail |
|---|---|
| Auth (v1) | `com.atproto.server.createSession` with handle and app password. Returns `accessJwt` ("expires after a few minutes") and `refreshJwt`. |
| Refresh | `com.atproto.server.refreshSession` with the refresh token. Both tokens are stored encrypted. |
| Login rate limit | `createSession`: 30 per 5 minutes and 300 per day per account. The adapter never logs in per post; it refreshes, and logs in again only when refresh fails. |
| Hosts | Entryway `bsky.social`, the account's PDS (resolved from its DID document), `plc.directory` for DID lookup, and `video.bsky.app` for video. Self-hosted PDS hosts are accepted only if they resolve to public addresses. |
| Text | `maxGraphemes: 300` and `maxLength: 3000` bytes. Both are checked. |
| Rich text | Links, mentions and hashtags are facets with **UTF-8 byte offsets**. The adapter generates link and hashtag facets. |
| Languages | Up to 3 `langs` per post, taken from the site locale. |
| Images | Up to 4 per post. Each `image/*` blob up to 2,000,000 bytes. `alt` is required by the schema (may be empty). `aspectRatio` is optional and should be sent. |
| Video | One `video/mp4` per post, up to 300,000,000 bytes. Up to 20 caption files. Uploaded through `video.bsky.app` and polled with `getJobStatus`. The account's email must be verified, and there are daily video limits. As built (Phase 6): the plugin uploads one MP4 of at most 50,000,000 bytes, because it reads the file into memory to send it; no caption files; the post is created only once the video is processed. |
| Link card | `app.bsky.embed.external` with `uri`, `title`, `description` and an optional `thumb` blob up to 1,000,000 bytes. The client builds the card; Bluesky does not fetch it. A post has one embed, so a link card cannot be combined with images or video. |
| Edit | Not supported for posts. The UI offers "delete and repost". |
| Delete | `com.atproto.repo.deleteRecord`. |
| Rate limits | 5,000 points per hour and 35,000 per day per account (create 3, update 2, delete 1). 3,000 requests per 5 minutes per IP. Standard `RateLimit-*` headers; 429 when exceeded. PDS blob cap 50 MB (video goes through the video service instead). |
| OAuth (later) | Needs a client-metadata JSON served at a public HTTPS URL (that URL is the `client_id`), PAR, PKCE with S256, and DPoP with ES256 keys per session. A confidential client signs with `private_key_jwt`. |

**Gotchas**

- For the site's own posts the link card is built from WordPress data (title, excerpt, featured image) with no HTTP fetch. Since 2.0.1 that is the post being shared, or a published post every visitor can open; any other address is read like a page of another site, as a visitor sees it. Only such pages are fetched, through the SSRF-safe wrapper.
- Images over 2 MB must be resized or rejected; the plugin offers the largest registered WordPress size that fits.
- OAuth cannot work on a site without a public HTTPS URL, which is one reason app passwords come first.

## Discord (a bot and a channel)

**Docs:** [Message resource (create, edit, delete; embed limits)](https://docs.discord.com/developers/resources/message) · [Channel resource](https://docs.discord.com/developers/resources/channel) · [Guild Scheduled Event resource](https://docs.discord.com/developers/resources/guild-scheduled-event) · [Rate limits](https://docs.discord.com/developers/topics/rate-limits) · [Uploading files](https://docs.discord.com/developers/reference#uploading-files)

All rows are **[P]**, read from the `discord/discord-api-docs` repository on 2026-12-15, unless marked.

Since 2.0.0 an account is a bot and one channel. It posts messages in the channel and makes events in the channel's server ([Events](#events-since-200) below). Before 2.0.0 an account was a channel webhook; webhooks are no longer used at all ([SPEC-DIFFERENCES.md](SPEC-DIFFERENCES.md)).

| Item | Detail |
|---|---|
| Auth | A bot token, sent as `Authorization: Bot …` and stored encrypted, and the ID of one channel. The token's and the ID's shapes are checked before any request, and requests are always sent to `discord.com`. |
| Permissions | View Channels, Send Messages, Send Messages in Threads, Embed Links, Attach Files; Create Events and Manage Events for events. No gateway connection and no privileged intent is used. |
| Connect | `GET /channels/{id}` as the bot proves the token and that the bot sees the channel, and gives the server (`guild_id`), which is stored with the account. Text (type 0) and announcement (5) channels and threads (10, 11, 12) are accepted; a forum (15) or media (16) channel only holds threads, so one of its threads is connected by its ID. `GET /guilds/{id}` gives the server's name for the label. One account per channel; several accounts may share a token. |
| Publish | `POST /channels/{id}/messages` returns the message object including its ID. Its address is `https://discord.com/channels/{server}/{channel}/{message}`. |
| Content | "the message contents (up to 2000 characters)". At least one of content, embeds, files or poll is required. |
| Embeds | Up to 10. Title 256, description 4,096, field value 1,024, footer 2,048 characters; all embeds together at most 6,000 characters. Leading and trailing whitespace is trimmed before counting. An embed's `image.url` may be `attachment://{filename}`, naming a file uploaded with the message. The plugin sends one embed (since 1.5.0): title, description, URL, colour and image; 256 + 4,096 stays under the 6,000 total. |
| Files | Sent as `multipart/form-data`: `payload_json` and `files[n]`. Default limit 20 MiB per file. Alt text is the attachment `description`, up to 1,024 characters. |
| Mentions | `allowed_mentions` is always sent with an empty `parse` list so post text cannot ping `@everyone`. |
| Edit | `PATCH /channels/{id}/messages/{message-id}`. Content and embeds change; the files stay. A bot can edit only its own messages (code 50005 otherwise). |
| Delete | `DELETE /channels/{id}/messages/{message-id}` returns 204. A message that is already gone (code 10008) counts as deleted. A bot deletes its own messages freely, and others' only with Manage Messages. |
| Health | `GET /channels/{id}` as the bot. |
| Errors | 401: the token was reset. Code 10003: the channel was deleted. Code 50001: the bot no longer sees the channel. Each marks the account "needs reconnecting". Code 50013: the bot's role lacks a permission in the channel (the post fails, the account stays). |
| Rate limits | Per route and bot, reported in `X-RateLimit-*` headers. A 429 carries `retry_after` seconds. No fixed numbers are documented; the adapter follows the headers. |

**Gotchas**

- A message is edited or deleted in the channel its stored address names, not necessarily the account's present channel: an account can be reconnected to another channel, and an account's former webhook may have posted in a thread.
- Messages posted through a webhook before 2.0.0 are not the bot's own. The bot cannot change them, and can delete them only when its role has Manage Messages; the plugin says so when Discord refuses.
- An account still connected with a webhook is not called at all: every job answers that it must be reconnected with a bot, which marks it "needs reconnecting" and tells administrators.
- Discord auto-embeds the first URLs in the content. Without "Send as an embed" the plugin builds no card and leaves that to Discord. With it (since 1.5.0), the link the embed's title opens is left out of the text, so Discord does not draw a second card for it.
- The embed's image is the message's first image, uploaded as a file and named through `attachment://`. Discord replaces some characters in uploaded file names, so that file is sent under a name of letters, digits, dots, hyphens and underscores only, which the reference repeats exactly.
- An edit sends `embeds` every time: the embed again, or an empty list to take one away. Leaving the key out would keep the old embed.

---

## Events (since 2.0.0)

Researched on 2026-12-15 from the platforms' own documentation. Events are read from an events plugin in WordPress and made on a platform, one way; [ARCHITECTURE.md, section 13](ARCHITECTURE.md#13-events) has the design.

| | Discord (server events) | Ride with GPS | Facebook (Pages, groups) | Strava |
|---|---|---|---|---|
| Create, change, delete through an official API | Yes | Yes | **No** | **No** |
| Auth | The Discord account's bot; the server is its channel's | API key and authentication token of a club's API client | n/a | n/a |
| Name | 1 to 100 characters | 255 characters (the plugin's own cap; none is documented) | | |
| Description | Up to 1,000 characters | No limit documented | | |
| Place | Up to 100 characters (required for an external event) | Text, plus latitude and longitude | | |
| Cover image | One, sent inside the request (JPEG, PNG, GIF) | One banner, uploaded (JPEG, PNG) | | |
| Routes | n/a | Yes, routes the club owns | | |
| Repeat rule | Restricted: no end date and no count can be set | None | | |

### Discord server events

**Docs:** [Guild Scheduled Event resource](https://docs.discord.com/developers/resources/guild-scheduled-event)

All rows are **[P]** unless marked.

| Item | Detail |
|---|---|
| Auth | The Discord account's bot token. There is one kind of Discord account (slug `discord`): the events are made in the server its channel belongs to, whose ID was stored when the account was connected. |
| Permissions | `CREATE_EVENTS` to make an event; `CREATE_EVENTS` or `MANAGE_EVENTS` to change or delete one the bot made. The setup asks for both. No gateway connection and no privileged intent is used. |
| Event, message or both | An event shared to a Discord account becomes a server event unless its author chooses a message, or an event and a message. With both, the events are made first and then one message is posted in the channel. |
| Create | `POST /guilds/{id}/scheduled-events` with `entity_type` 3 (external), `privacy_level` 2 (guild only), `name`, `description`, `entity_metadata.location`, `scheduled_start_time`, `scheduled_end_time` (required for external events) and `image` as a data URI. |
| Change | `PATCH /guilds/{id}/scheduled-events/{event-id}` with the same fields. |
| Delete | `DELETE /guilds/{id}/scheduled-events/{event-id}`; an event that is already gone (code 10070) counts as deleted. |
| Limits | 100 scheduled or active events per server (code 30038). The plugin caps the cover at 8 MiB because it travels inside the request. |
| Errors | 401: the token was reset (the account needs reconnecting). Code 50013: the bot's role lacks the event permissions. 403, or 404 on the server: the bot was removed. 429: the wait Discord names is followed. |
| Repeat rule | `recurrence_rule` exists but an app cannot set `count`, `end` or `by_year_day`, and it allows one weekday a week. Not used: the plugin makes one event per date. |

**Gotchas**

- An external event needs a place. When the events plugin has none, the account's link is used as the place if it fits in 100 characters; otherwise the plugin refuses the event before sending and says why.
- A place longer than 100 characters is cut with an ellipsis, because it is read from the events plugin, not written for the account.
- An event whose start has passed cannot be made, so a series only ever gets dates to come.

### Ride with GPS (club events)

**Docs:** [API v1: events](https://ridewithgps.com/api/v1/doc/endpoints/events) · [API v1: authentication](https://ridewithgps.com/api/v1/doc/authentication)

All rows are **[P]** unless marked.

| Item | Detail |
|---|---|
| Auth | Headers `x-rwgps-api-key` and `x-rwgps-auth-token`: the key of an API client and an authentication token made for it, both created by an administrator of the club on the club's organization account. No approval by Ride with GPS and no OAuth. Both are stored encrypted. |
| Connect | `GET /api/v1/users/current.json` proves the pair and names the account. |
| Create | `POST /api/v1/events.json`, fields under `event`: `name`, `description`, `location`, `lat`, `lng`, `time_zone`, `start_date`, `start_time`, `end_date`, `end_time`, `visibility`, `route_ids`. Sent as multipart when there is a banner (`event[banner]`), as JSON otherwise. |
| Change | `PUT /api/v1/events/{id}.json` with the same fields. |
| Delete | `DELETE /api/v1/events/{id}.json`; a 404 counts as deleted. |
| Routes | `route_ids` attaches routes owned by the organization; others are left out without an error. |
| Rate limits | None published; a 429 is retried with the usual delays. |
| Repeat rule | None: one event per date. |

**Gotchas**

- Events are created `public`. An update leaves the visibility alone, and leaves the routes alone when the target names none, so a change made on Ride with GPS by hand survives an update from WordPress.
- Dates and times are sent in the event's own time zone with its name; an event stored with a bare UTC offset is sent without a zone and takes the account's.
- "Club account only" is by instruction: the plugin does not ask the API whether the token belongs to an organization, because the only endpoint that tells returns the club's members.

### No event API: Facebook and Strava

- **Facebook Pages.** Meta's Event reference says events cannot be created, updated or deleted through the Graph API; Page events are limited to Marketing Partners and the Official Events API is partner-gated.
- **Facebook groups.** The Groups API was removed for every version on 22 April 2024 (Graph API v19.0 changelog). No third-party app can post or make events in a group.
- **Strava.** The API has no event endpoints at all: clubs have `GET /clubs/{id}` and `GET /athlete/clubs` only, and the club activity, member and admin endpoints were removed on 1 September 2026.

Neither is synced; the plugin does not scrape or automate a browser instead ([SPEC-DIFFERENCES.md](SPEC-DIFFERENCES.md)).

---

## Items to confirm with live calls

Phases 5 and 6 were built and tested against recorded answers shaped like the documentation's examples; no live account or app was available. Everything below is therefore still open, and the first real post on each platform should be treated as a test.

1. Facebook: message length limit; multi-photo count limit; video limits; that the token endpoint enforces the PKCE verifier.
2. Instagram: caption, hashtag and mention limits; the real publish quota; that `DELETE` (not `POST`) is the working method.
3. Instagram (unified login, 2026-12-14): the connect flow. Seen live so far (Dave, 2026-12-14): the dialog passes through `business.facebook.com`, which cut the redirect address at its first `&` and answered "URL Blocked", so Instagram's address has a single parameter. Still open: that the dialog accepts `state` beside `config_id`; that the code exchange accepts `redirect_uri`; that the answer carries `expires_in` only for an expiring configuration; that a configuration without `instagram_manage_messages` still counts as "Instagram Login Compatible"; whether the account must be an Instagram Tester while the app is in Development mode; and whether delete is accepted with this token.
4. Threads: that role users and Threads testers can publish without App Review; behaviour of the emoji byte-count rule at the 500 limit.
5. Discord: files per message.
6. Facebook: that `POST /{page-id}/videos` with `file_url` is accepted on `graph.facebook.com` with a Page token; that `alt_text_custom` is accepted on `POST /{page-id}/photos`; that `business_management` is granted without review to people with a role on the app; that a video is published without `publish_video`.
7. Facebook and Instagram: that the token exchange accepts its parameters in a POST body (the documentation shows GET; POST keeps the app secret out of URLs).
8. Threads: that `threads_delete` is offered to testers; that the redirect address with a query string is accepted as a Redirect Callback URL.
9. Bluesky: handles on custom domains hosted by Bluesky sign in through `bsky.social`.
10. Bluesky video (Phase 6): that `getSession` names the account's server in `didDoc` for an app-password session; that `uploadVideo` accepts the `getServiceAuth` token described in the video tutorial; the shape of its answer for a video it has seen before; the daily video limits.
11. Instagram and Threads (Phase 6): that `content_publishing_limit` and `threads_publishing_limit` answer with the stored token and the fields the health check asks for.
12. Facebook and Discord (Phase 6): editing a live post's text with the token the plugin holds. All five platforms: deleting.
13. Discord embeds (Phase 13): that an `attachment://` image reference in an edit, which sends no files, still finds the file already on the message; that an edit with an empty `embeds` list lets Discord draw its own link card again for a link in the text.
14. Discord's bot (Phase 14, 2.0.0): everything, since no bot was available. In particular: that Discord accepts the plugin's usual `User-Agent` (`SocialDispatch/<version>`) from a bot, where its reference asks libraries for `DiscordBot (url, version)` and says other requests may be blocked; posting a message with and without files as a bot; that `GET /channels/{id}` and `GET /guilds/{id}` are allowed with the permissions the setup asks for; the error codes for a missing permission (50013), a missing channel (10003) and a channel the bot cannot see (50001); editing or deleting a message a webhook posted (50005, and 50013 without Manage Messages); the largest cover a data URI may carry; the event's address (`https://discord.com/events/{server}/{event}`).
15. Ride with GPS (Phase 14): the multipart field names (`event[route_ids][]`, `event[banner]`); the longest name; the banner's size limit; that `html_url` is in the answer; what a personal (non-club) token does with `route_ids`; how a time zone given as an offset is treated.
16. Events plugins (Phase 14): Events Manager 7.10.1 was run on a test site on 2026-12-15 (single events and a weekly `recurring` series, shared and then changed; ARCHITECTURE.md, section 13), which leaves a `repeating` series, an event with several time slots, and a change to the venue alone (saving a location does not queue an update; saving the event does). Divi Events Extended (reader written from the code of 1.3.1 on 2026-12-15) has not been run at all, because it needs the Divi theme: confirm on a real site that a saved event, a repeating one and a venue are read as stored (`_de_event_*` meta, `de_event_occurrences`). The Events Calendar has not been run, and its Pro add-on's `tec_occurrences` and `_EventRecurrence` could not be installed at all (paid).
17. Discord's channel list (Phase 20, 2.4.0): that `GET /users/@me/guilds`, `GET /guilds/{id}/roles`, `GET /guilds/{id}/members/{bot}`, `GET /guilds/{id}/channels` and `GET /guilds/{id}/threads/active` are allowed to a bot with the permissions the setup asks for (no privileged intent); that the rights worked out from roles and overwrites match what Discord then allows; that a server with many channels answers quickly enough.
