# Social Dispatch

A WordPress plugin that shares your content to Facebook Pages, Instagram,
Threads, Bluesky and Discord through each platform's official API. Every
connected account has its own permission grants (create, send, approve, manage,
delete), with approvals, scheduling, edit sync, deletion and an audit log.

> Status: in development (Phase 4 of 7: the core, the REST API, and the Social Queue, Social Posts, permissions and block editor screens). No platform can be connected yet, so nothing is sent. Not ready for use.

- Requires WordPress 7.1 or later and PHP 8.2 or later.
- Licence: GPL-2.0-or-later.

## Documentation

- [Architecture, permissions and threat model](docs/ARCHITECTURE.md)
- [What each platform's API allows](docs/PLATFORM-CAPABILITIES.md)
- [Development setup, wp-env and live testing](docs/DEVELOPMENT.md)
- [CI/CD pipeline](docs/CI.md)
- [Hooks](docs/HOOKS.md)
- [Security policy](SECURITY.md)
- [Changelog](CHANGELOG.md)
