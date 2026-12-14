# Security policy

## Reporting a vulnerability

Please report vulnerabilities privately, through GitHub's
**Report a vulnerability** button on this repository's Security tab (private
vulnerability reporting). Do not open a public issue.

Include the affected version, the steps to reproduce, and the impact you
expect. You should get a reply within 7 days. Fixes are released as PATCH
versions and noted in `CHANGELOG.md`.

## Supported versions

Only the latest release receives security fixes.

## Scope

In scope: the plugin's PHP and JavaScript, its REST routes and admin screens,
how it stores and uses platform credentials, and its release artefacts.

Out of scope: vulnerabilities in WordPress core, in other plugins or themes, or
in the social platforms' own APIs (report those to their owners).

## How the plugin protects credentials

- Platform tokens and secrets are encrypted at rest with libsodium
  (XChaCha20-Poly1305), using a key that exists only in `wp-config.php`:
  `SOCDIS_ENCRYPTION_KEY` when it is set, otherwise a key derived from
  WordPress's `LOGGED_IN_KEY` and `LOGGED_IN_SALT`. The key is never taken
  from the database. Without a usable key, the plugin refuses to store
  credentials. On the derived key, changing those two WordPress values
  makes stored credentials unreadable; set `SOCDIS_ENCRYPTION_KEY` to
  avoid that.
- Tokens never appear in REST responses, HTML, JavaScript globals, audit
  entries, logs or error messages.
- Outbound HTTP goes only to each platform's API hosts, through one wrapper that
  blocks private and reserved IP addresses.
- The plugin sends no telemetry and calls no service other than the social
  platforms you connect.

`docs/ARCHITECTURE.md` has the full threat model.
