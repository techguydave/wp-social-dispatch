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
30. **Multisite is supported but lightly tested.** Tables, options and settings are per site and one key serves the network; the test suites run on a single site.
31. **Translations.** Every string is translation-ready, but no translation ships.
