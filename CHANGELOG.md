# Changelog

All notable changes to Social Dispatch are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the plugin uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Run `composer version:bump -- <major|minor|patch>` to move the Unreleased section into a new version.

## [Unreleased]

### Changed

- The plugin prefix is now `socdis_` / `SOCDIS_` (was `sd_` / `SD_`): capabilities, hooks, options, constants and database table names. 0.1.0 was never released, so nothing needs migrating.

## [0.1.0] - 2026-12-13

### Added

- Design documents: platform capabilities, architecture, permission truth table and threat model.
- Plugin skeleton: bootstrap, settings capability, admin page shell, permission and workflow value types.
- Tooling and CI/CD: coding standards, static analysis, taint analysis, unit/integration/security/end-to-end tests, mutation testing, dependency and secret scanning, and a release build with an SBOM, checksums and (on public repositories) build provenance attestation.
