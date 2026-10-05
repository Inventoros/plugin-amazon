# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

### Changed

- Routes moved into the plugin namespace core reserves for plugins: names `plg.starter.*`, the settings page at `/p/starter/settings`, its write route at `/p/starter/actions/settings`. Inventoros after 2.0.0 refuses to activate plugins whose routes collide with the application's.
- The sidebar item carries a `label_key` (`plugins.starter.nav.title`) so it is shown in the user's language.
- `bin/rename.php` also rewrites route names and URIs and snake-case names, and drops the template-only CI job.
- CI installs the core before placing the plugin in `plugins/`, so composer prints no PSR-4 warnings for the plugin's classes.

### Added

- `GET /api/v1/plugins/starter/settings` (`plg.starter.api.settings.show`), Sanctum auth, checked against the user's role and the token's abilities.
- Outbound webhook event `starter.settings_updated`, sent when the settings are saved.
- Commented examples of `stock_changed`, `stock_audit_completing`, an MCP tool, an inbound webhook route, a dashboard widget `title_key` and the paid-plugin licence check.
- Translated permission label (`permissions.manage`) in the browser messages.
- CI job that renames a copy of the template and runs its tests and ZIP install.

## [0.1.0] - 2026-10-04

### Added

- Settings page (greeting, low-stock logging) per organization, behind the **Manage Starter** permission, with an **Edit Settings** fallback on cores that cannot register plugin permissions.
- Activity log: a queued job records low-stock alerts and settings changes.
- `starter:prune-activity` command, scheduled daily at 04:10.
- Migrations run on activation and rolled back when the plugin is deleted; deleting also removes the plugin's permission from roles and permission sets.
- Test suite that runs inside Inventoros on SQLite, PostgreSQL and MySQL; CI, packaging and release workflows.
