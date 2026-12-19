# Social Dispatch

A WordPress plugin that shares your content to Facebook Pages, Instagram,
Threads, Bluesky and Discord, and makes your events on Discord and Ride with
GPS, through each platform's official API.

![The Social Dispatch sidebar in the block editor: the accounts a post is shared to, each with where it stands, a When row and a Share now button](docs/images/editor-sidebar.webp)

- **Permissions per account.** Create, Send, Approve, Manage and Delete are given to roles or single users, separately for every connected account.
- **Approvals and scheduling.** Posts wait for an approver where the author may not send, go out at the time you set, and are retried when a platform is briefly unavailable.
- **One post, many accounts.** Shared text, link and media, with changes per account, previews, and image conversion and cropping where a platform needs it.
- **Edit and delete after sending**, where the platform allows it, and an audit log of who did what.
- **Events** of Events Manager, The Events Calendar or Divi Events Extended become events in a Discord server and on a Ride with GPS club account, repeating events included.
- **Official APIs only.** Credentials are stored encrypted, and nothing is sent anywhere but the platforms: no telemetry, no third-party services.

## Requirements

- WordPress 7.2 or later.
- PHP 8.2 or later, with the `sodium` extension (PHP includes it by default).
- HTTPS and publicly reachable media for Facebook Pages, Instagram and Threads.

## Installing

The plugin is not on WordPress.org. Each release has a ZIP on the repository's [Releases](https://github.com/techguydave/wp-social-dispatch/releases) page, with a checksum and a list of bundled software (SBOM).

1. Download `social-dispatch-<version>.zip` from the release.
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**, choose the ZIP and install it. To update, upload the newer ZIP the same way and choose **Replace current with uploaded**; your accounts, permissions and posts are kept.
3. Activate **Social Dispatch**.

Nothing has to be added to `wp-config.php`. Scheduled sending relies on WordPress's own scheduler (WP-Cron), so a site with few visitors should have a real cron job calling `wp-cron.php`, as for any scheduled post.

Updating from a version before 2.0.0: Discord accounts connected with a webhook stop posting until they are reconnected with a bot. The steps are under [Discord](docs/CONNECTING-ACCOUNTS.md#discord).

## Quick start

1. Open **Social Dispatch → Settings** and connect an account. Each platform's steps are in [Connecting accounts](docs/CONNECTING-ACCOUNTS.md), and the connect form shows them too.
2. On the same screen, unfold the account and tick who may do what on it, then **Save changes**. A new account has no permissions, so nobody but people who manage the settings can use it yet.
3. Share a post: open the **Social Dispatch** sidebar in the editor of a blog post, tick the accounts and press **Share now**. For a post that exists only on social platforms, use **Social Dispatch → Social Posts → Add Social Post**.
4. Follow it in **Social Dispatch → Social Posts** or on the **Calendar**.

The [User guide](docs/USER-GUIDE.md) has screenshots of every screen. The Dashboard, where the menu opens, shows a checklist of these steps until they are done. WordPress's own Dashboard also gets a **Social Dispatch** box with the same counts, the next posts to go out and anything that failed.

## Documentation

Using the plugin:

- [Connecting accounts](docs/CONNECTING-ACCOUNTS.md): setup steps and limits for [Discord](docs/CONNECTING-ACCOUNTS.md#discord), [Ride with GPS](docs/CONNECTING-ACCOUNTS.md#ride-with-gps), [Bluesky](docs/CONNECTING-ACCOUNTS.md#bluesky), [Facebook Pages](docs/CONNECTING-ACCOUNTS.md#facebook-pages-create-the-meta-app), [Instagram](docs/CONNECTING-ACCOUNTS.md#instagram) and [Threads](docs/CONNECTING-ACCOUNTS.md#threads).
- [User guide](docs/USER-GUIDE.md): [who may do what](docs/USER-GUIDE.md#who-may-do-what), [writing, approving and sending](docs/USER-GUIDE.md#writing-approving-and-sending), [settings](docs/USER-GUIDE.md#settings), [the encryption key](docs/USER-GUIDE.md#the-encryption-key) and [removing the plugin](docs/USER-GUIDE.md#removing-the-plugin).
- [Sharing events](docs/EVENTS.md): events plugins, repeating events, updates and approvals.
- [Troubleshooting](docs/TROUBLESHOOTING.md)
- [Changelog](CHANGELOG.md)

Working on the plugin:

- [Architecture, permissions and threat model](docs/ARCHITECTURE.md)
- [What each platform's API allows](docs/PLATFORM-CAPABILITIES.md)
- [Hooks](docs/HOOKS.md)
- [Development setup, wp-env and live testing](docs/DEVELOPMENT.md)
- [CI/CD pipeline](docs/CI.md)
- [What could not be done or differs from the brief](docs/SPEC-DIFFERENCES.md)

## Status

The platform adapters are tested against scripted answers, not yet against the live services, so treat a first post on each platform as a test. The same goes for event sync and for Discord's bot connection (both new in 2.0.0): they have not yet run against Discord or Ride with GPS, and of the events plugins only Events Manager has been run on a test site. What is still to confirm with live calls is listed in [docs/PLATFORM-CAPABILITIES.md](docs/PLATFORM-CAPABILITIES.md), and what could not be done or differs from the original brief in [docs/SPEC-DIFFERENCES.md](docs/SPEC-DIFFERENCES.md).

## Security

To report a security problem, see [SECURITY.md](SECURITY.md).

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).
