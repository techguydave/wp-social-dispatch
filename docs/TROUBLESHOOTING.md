# Troubleshooting

Part of the [Social Dispatch documentation](../README.md#documentation).

- **"Social Dispatch needs an encryption key"**: the security keys in `wp-config.php` are missing, too short or not unique, or `SOCDIS_ENCRYPTION_KEY` is malformed. The notice shows a line to add.
- **An account says "needs reconnecting"**: the platform refused its login (a changed password, a removed app, an expired token). Press **Reconnect**; permissions and queued posts are kept.
- **A scheduled post did not go out on time**: WordPress's scheduler runs only when the site is visited. Set up a real cron job, and look at **Tools → Scheduled Actions** for the group `social-dispatch`.
- **"The send was interrupted and this post may have been published"**: a send stopped after the platform may have accepted it. The plugin does not send again on its own, so that nothing is posted twice. Check the account, then retry or delete the entry.
- **Instagram or Threads cannot fetch the media**: the site must be on public HTTPS and the file reachable without a login.
- **Facebook or Instagram login errors**: see the notes under each platform in [Connecting accounts](CONNECTING-ACCOUNTS.md).
- **Something else**: the reason a post failed is shown on the post and in the audit log. To report a security problem, see [SECURITY.md](../SECURITY.md).
