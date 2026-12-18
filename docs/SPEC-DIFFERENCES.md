# What could not be done, or differs from the brief

This is the short list the original brief asked for at the end of the build. Each entry says what differs and why. Details live where the entry points.

## Not verified against the live platforms

1. **Most platform behaviour is unconfirmed.** No developer app, token or account was available while the adapters were built, so they are tested against scripted answers shaped like each platform's documentation (`tests/php/Integration/Adapters/FakeRequester.php`), never the network. The open questions are numbered in [PLATFORM-CAPABILITIES.md, "Items to confirm with live calls"](PLATFORM-CAPABILITIES.md#items-to-confirm-with-live-calls). Treat the first post, edit and delete on each platform as a test. Only the Facebook and Instagram login screens have been seen live, and both needed fixes.
2. **Deleting an Instagram post may be refused.** Meta documents delete only for its older Facebook Login setup. Instagram moved to the Instagram API with unified login on 2026-12-14 (the owner's decision), and delete with that token has not been tried.
3. **Facebook PKCE is sent but may not be enforced.** Meta documents PKCE only for a flow it calls "still in testing". Protection of the callback rests on the single-use state, the nonce and the app secret.

## Platform limits the brief did not allow for

The platform-by-platform detail is in [PLATFORM-CAPABILITIES.md, "Differences from the project brief"](PLATFORM-CAPABILITIES.md#differences-from-the-project-brief).

4. **Posts can be edited only on Facebook Pages and Discord.** Instagram, Threads and Bluesky have no edit in their APIs; the plugin offers "delete and post again" instead. Editing changes text and link only, on every platform: none can swap the media of a live post.
5. **Instagram needs media and a professional account in a business portfolio**; images must be JPEG. Text-only posts and personal accounts are not possible through the API.
6. **Bluesky:** app passwords only (no OAuth yet), accounts on `bsky.social` only, no mention facets, and video capped at 50 MB by the plugin because the file is read into memory (Bluesky's own limit is higher).
7. **Instagram and Threads fetch media from the site themselves**, so the site must be public HTTPS. A site on `localhost` or behind a login cannot post media to them.

## Design that differs from the brief or the Phase 1 sketch

8. **Phase order.** The brief had seven phases with hardening last. A UI/UX phase was added by the owner and placed seventh, so hardening became Phase 8.
9. **Minimum PHP is 8.2**, lowered from 8.3 so the plugin runs on the owner's host. Psalm and Infection need newer PHP and are isolated in `tools/` as development tools.
10. **Encryption key without `wp-config.php`.** The brief's key was a constant. Because the owner cannot edit `wp-config.php`, the key is derived from WordPress's own `LOGGED_IN_KEY` and `LOGGED_IN_SALT` when the constant is absent. The cost: changing those salts makes every stored credential unreadable until they are restored or accounts are reconnected ([ARCHITECTURE.md, section 7](ARCHITECTURE.md#7-credentials-and-encryption)).
11. **No WP-CLI command for key rotation.** The design named a command and a button; only the button (and its REST route) exists. The project's static analysis has no WP-CLI stubs, a command would be the one piece of code it could not check, and the owner's host has no shell access.
12. **Adapter interface simplified.** One `Result` type for edit, delete and health; adapters receive a `Connection` and renew tokens when they use them, so there is no `refresh()` and no token-refresh job.
13. **No per-account rate budget.** The plugin does not count posts ahead of time. When a platform says its limit is reached, the job waits as long as the platform asks. Quotas the platforms publish are shown, for information only.
14. **A delete whose requester lost the Delete right ends in "delete failed"**, not back in "sent": the state machine has no path back, and it was left alone because it is under mutation testing. Someone who holds Delete can retry.
15. **Trashing or deleting a WordPress post never deletes anything on a platform.** Its targets are kept and a warning links to them, so a live post is removed only on purpose.
16. **The queue is a React screen drawn with WordPress's list-table markup**, not a `WP_List_Table`, because visibility is decided per post in PHP. It has no Screen Options, and its list and counts cover the newest 2,000 posts; older ones are found by search or by account.
17. **The audit log is for the Administrator role only** (the owner's decision), not for everyone who can manage the plugin's settings. It has no date filter and no export.
18. **Notifications:** a published post leaves a notice inside WordPress but sends no email, to keep inboxes quiet. Notices appear on the Dashboard, post lists and the plugin's screens, not on every admin screen.
19. **Previews are laid out like each platform** (since 1.3.0, at Dave's ask in Phase 11; before that they were a neutral card), but drawn from the plugin's own markup: no fonts, images, styles or link cards are loaded from the platforms, the account picture is the label's initials, and the only logos are the bundled single-colour icons, as the platforms' brand rules ask. Each preview says it is an approximation.
20. **One pull request per phase**, not one per adapter, because each build session could push to a single branch.
21. **Prepared images are kept for 30 days after their last use**, not deleted as soon as a post is sent. Instagram and Threads fetch the file from the site after the request, retries and "delete and repost" need it again, and an unchanged edit reuses the same file. They are removed at uninstall with the rest.
22. **The media collection is a filter in the Media Library's list view only.** WordPress's grid view has no hook for an extra filter without replacing its script. In the plugin's own picker the collection is the first tab; a file uploaded there joins the collection once it is chosen.
23. **A Discord embed has no link or image fields of its own.** It opens the account's link and shows the account's first image, so a post cannot point the card somewhere other than the text, and one image is not uploaded twice. One embed per message; no fields, footer, author or thumbnail (the owner chose an automatic card with editable fields, not an embed builder).

## CI and release

24. **Build provenance attestation is skipped** because the repository is private; releases carry the ZIP, a checksum and an SBOM instead. CodeQL is replaced by ESLint, Semgrep and zizmor for the same reason ([CI.md](CI.md)).
25. **The v0.1.0 release has an empty SBOM.** It was fixed for later releases; the published file cannot be replaced without re-tagging.
26. **Sessions cannot push tags or start workflows.** A release is published by merging its version-bump pull request, which the owner does.

## Left open

27. **Privacy tools.** The plugin does not register a personal-data exporter or eraser with WordPress. The audit log holds user IDs, login names and a hashed address, pruned after the retention period (30 days to 10 years, default 90).
28. **Leftover Action Scheduler rows after uninstall** when no other plugin has Action Scheduler loaded at that moment. Nothing runs them.
29. **A logged-in user with no rights who sends malformed arguments gets WordPress's `400`** instead of the uniform `403`. It reveals only argument names, which are documented.
30. **Multisite is supported but lightly tested.** Tables, options and settings are per site and one key serves the network. Until 2.0.1 the test suites ran on a single site only; since then CI also runs the integration and security suites with WordPress installed as a network of sites (item 46). The plugin has not been run on a real network.
31. **Translations.** Every string is translation-ready, but no translation ships.

## Event sync (added after the brief, 2.0.0)

Event sync was not in the original brief; the owner asked for it on 2026-12-15 for Discord, Facebook, Ride with GPS and Strava. Platform detail is in [PLATFORM-CAPABILITIES.md, "Events"](PLATFORM-CAPABILITIES.md#events-since-200).

32. **Facebook and Strava events are not synced.** Neither has an official API that can make an event: Meta's Graph API cannot create Page events and removed its Groups API in 2024, and Strava's API has no event endpoints. Scraping or driving a browser is ruled out by the project's rules, so only Discord and Ride with GPS are built.
33. **Discord is connected with a bot, and webhook accounts stop working (a breaking change, the owner's decision 2026-12-15).** A channel webhook cannot make events, so a Discord account is now a bot token and a channel ID: one account posts messages in the channel and makes events in its server. The webhook code is removed. An account connected with a webhook before 2.0.0 is not migrated, because a webhook cannot be turned into a bot: it cannot post, is marked "needs reconnecting" and keeps its permissions and history once reconnected with a bot. The bot cannot edit a message a webhook posted, and deletes one only with Manage Messages. An event shared to such an account can be made as an event, posted as a message, or both (the owner's decision); with both, one message is posted beside the event, or beside a whole series, and the choice cannot change while the share is live.
34. **A repeating event becomes one platform event per date** (the owner's decision). Ride with GPS has no repeat rule and Discord's cannot hold an end date, so neither platform's own repeat is used. The next four dates are kept on the platform (a setting, 1 to 12) and a new one is made each day as dates pass; the series is approved once.
35. **"Club account only" on Ride with GPS is by instruction, not enforced.** The plugin does not check that the token belongs to an organization, because the endpoint that would tell returns the club's member list, which the plugin has no reason to fetch. A personal token would make personal events.
36. **Ride with GPS events are created public**, and an update never changes the visibility or, when the share names none, the routes, so changes made on Ride with GPS survive.
37. **Events come from events plugins only** (Events Manager, The Events Calendar and Divi Events Extended, others through a hook). There is no event editor in the plugin, and nothing is read back from a platform: sync is one way.
38. **Repeating events of The Events Calendar need its paid Pro add-on**, which could not be installed; its reader follows Pro's stored data as documented and is untested. Events Manager 7.10.1 was run on a test site against a scripted platform, never against Discord or Ride with GPS; The Events Calendar and Divi Events Extended (which needs the paid Divi theme) were read from their source code, not run. See "Items to confirm with live calls", items 14 to 16.
39. **Ride with GPS has no bundled logo.** The icon set the plugin bundles (Simple Icons) has none, so its accounts show the generic icon.
40. **A change saved in WordPress reaches the platform by itself only when the person saving holds Manage on the account.** Otherwise the update waits for approval (the owner's decision 2026-12-15): the people who hold Manage on the account are told by notice and email, and one of them presses "Approve the update" in the event's composer. The review goes to Manage, not Approve, because Manage is the right that lets someone change a live post. Until someone approves it or the change is undone, the update stays unsent; since 2.1.0 it can also be rejected with a reason (entry 51). A date removed in WordPress is removed from the platform only for someone who holds Delete.
41. **Wording written for one account is kept, not rewritten, when the event changes** (the owner's decision 2026-12-15). The event's date, time and place are updated on that platform all the same, and a warning on the edit screen asks for the wording to be updated by hand. The warning is tied to the save: it shows once per change and browser tab, for five minutes after the save, and is not kept as a standing mark on the share. An event that its author chose to post as a message only is not updated by itself, like any other message.
42. **A post's title goes out as its author typed it**, not as the theme shows it: WordPress's typographic quotes and dashes and the changes of `the_title` filters (a "Private:" prefix, a translation plugin) are not applied, because they come as HTML that a platform would show letter by letter.

## Second hardening review (2.0.0)

The review record is in [ARCHITECTURE.md, section 10](ARCHITECTURE.md#10-threat-model).

43. **A social post's link to the post it announces is not checked after the fact.** From 1.2.0 until 2.0.0, someone who could edit a social post could change which post it announces through WordPress's custom-field handlers. 2.0.0 closes that, but a link changed that way before the update cannot be told from a genuine one, and the audit log shows nothing of it, because the change went through WordPress and not through the plugin. Existing records are left as they are.
44. **The audit log does not record every refusal.** Refused attempts to change permissions by someone who may not are recorded in short and at most 20 a minute for one user, so that nobody can fill the log by asking. The request is refused every time all the same.

## Third review (2.0.1)

The review record is in [ARCHITECTURE.md, section 10](ARCHITECTURE.md#10-threat-model), "Found and fixed in the third review".

45. **Delete and repost follows the "different approver" rule.** The brief gives delete and repost to whoever holds Delete and either Send or Approve. Through Approve alone it approves the content as it stands at that moment, so since 2.0.1 an author cannot use it on their own content while the account requires a different approver, unless they also hold Send. The brief's Example 9 is unchanged: the people in it did not write the post.
46. **On a network, rights end when a user leaves the site.** The brief speaks of deleted users only (Example 17). On a multisite network a user can be taken off a site without being deleted. Since 2.0.1 they then hold nothing on that site, their grants there are removed, and a grant can be given only to a member of the site.
47. **A Discord card that follows its post is approved with the post's words**, kept as a digest of the excerpt or, without an excerpt, of the whole text. So a change anywhere in such a text asks for approval again, not only a change to the lines the card shows, and a share with such a card that was approved before 2.0.1 and not yet sent is asked for once more.
48. **A change to a live post that was overtaken is dropped, not merged.** When the content changed again before the change reached the platform, nothing is sent and the person is asked to make the change again.
49. **A web address whose host ends in a dot is refused** (`https://example.com./`), although it names the same host: the connection could not be tied to the address that was checked for it. A Bluesky link card for such an address shows the host's name and no description.

## Permissions for everyone else (2.1.0)

50. **A sixth right, View only, and every other right includes it** (the owner's decision 2026-12-17; that the others include it is the plan's reading, put to the owner with this change). The brief has five rights and no way to let someone look without acting. View shows an account's posts from the moment they are submitted, never a draft, which stays with its author as the brief's Create rule asks. Because the others include it, Create, Approve and Delete alone now show more than before: a colleague's post once it is submitted, and the account's scheduled and sent posts ([ARCHITECTURE.md, section 4.2](ARCHITECTURE.md#42-implication-rules), addition 5). No role starts with a right; a notice on the plugin's screens asks administrators to give some.
51. **A rejected update of a live event is kept, not dropped.** The platform keeps what it shows and the change stays in WordPress; the screens say who rejected it and why until the event changes again. Rejecting a whole post rejects each account on its own, so an account where the approver may not reject is left waiting.

## One way to share (2.2.0)

52. **An account can be taken off a post again while it is a draft** (the owner's decision 2026-12-18, with the new design). The brief's state machine has no way back out of a draft: an account added to a post stayed on it. Since 2.2.0 the screens list the accounts with tick boxes, and clearing the box of a draft removes it, with the text and settings written for that account, for whoever could have added it. Only a draft goes: anything further along is withdrawn first, and a live post is deleted from its platform, which keeps its record. A draft that still has an event on its platform stays until that event is deleted there, so nothing on a platform is left without a record ([ARCHITECTURE.md, section 3](ARCHITECTURE.md#3-per-target-state-machine), T20).
53. **The time an author chooses waits with the post for its approver.** Until 2.2.0 a time could be given only by someone who holds Send, and a post that needed approval went out the moment it was approved. One "When" row now serves the whole post: where the author holds Send the account is scheduled, and where the post goes to approval the time is stored with it, shown to the approver, and used by the approval (a choice made with the design, put to the owner with this change). A time that has passed by then means "now".
54. **A post written for social accounts keeps its last account, on the screens only.** The Social Posts list finds a post through the accounts it is shared to. So the screens store such a post once an account is ticked and do not untick its last one; the way to drop the post is the trash. The route that removes a draft does not know this rule: through the API the last draft goes like any other, and a post left without accounts is not listed, as before 2.2.0.

## Shared media (2.3.0)

55. **One shared list of images, arranged per account** (backlog B4, the owner's design choice 2026-12-18). The brief let each account replace the post's media with a list of its own. Since 2.3.0 a post has one shared list, which every account posts, and an account adds images of its own, leaves shared ones out and orders all of them; it no longer copies the list. A blog post or an event can choose its shared images too, starting from its featured image, and can go back to following it. The shared list holds at most 10 images, and an account at most what its platform takes, capped at 10 as before.
56. **The old per-account lists are converted only where nothing is live.** Migration 4 rebuilds every draft, waiting, approved, scheduled or failed account's list from the shared images exactly, so nothing it posts changes and no approval is lost. An account that is already live keeps its old list, because its images cannot be changed on the platform anyway; it still resolves as before. A social post whose accounts did not all have a list of their own gets no shared list: those accounts keep their images as their own.
57. **Once chosen, a blog post's shared images stay on its share.** They are stored with the record that shares the post, not on the post, so the post's featured image in WordPress does not change; changing the featured image afterwards does not reach the accounts until **Use the featured image again** is chosen.

## Discord channels and the calendar (2.4.0)

58. **The Discord channel list is worked out, not asked for** (backlog B1). Discord has no call that answers where a bot may post, so the connect form reads the bot's servers, roles and channels and applies the overwrites as Discord documents them. The server is picked first (the owner's ask 2026-12-18), then its text and announcement channels and open public threads are listed; a private or archived thread is not listed and is typed by its ID as before, and so is a server past the first 200 the bot is in. Connecting still asks Discord for the chosen channel, so a mistake in the list can hide a channel but never connect one the bot cannot post in.
59. **The calendar leaves out events that post nothing** (backlog B8, the owner's words: "Only show it if a message was posted"). A share that makes an event on Discord or Ride with GPS, with no message beside it, is not on the calendar; the Social Posts list and the dashboard still show it.
60. **A Discord account changes channel, never server** (the owner's ask 2026-12-18). Settings shows the server read-only and lets a settings manager move the account to another channel of it without reconnecting; a reconnect may not change the server either. An account still on a webhook from before 2.0.0 has no server to keep and is reconnected anywhere, as before. Posts already live stay where they are: the plugin finds each by the address it was sent to.
