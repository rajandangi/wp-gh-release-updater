# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.8.2] - 2027-01-01

### Changed
- Public page views no longer read the plugin header or load `wp-admin/includes/plugin.php`. `Config` now does both only when a value is needed.
- All WP-CLI messages are redacted in one place, so a new message cannot skip it. `decrypt-token --raw` still prints the token.
- Reduced the package source by about a third by removing unused CSS, unused settings registrations, and duplicated code. Public methods, stored data, and output are unchanged, except that the settings page script no longer receives unused strings.

### Fixed
- A failed update no longer blocks retries with "update in progress" for up to 5 minutes. The update lock is now released when the request ends, after WordPress' own rollback.
- A failed "Update now" or `wp <slug> update` no longer makes the update offer disappear. Saved release data is cleared only when the installed version actually changed.
- An update refused because another one is running no longer releases the running update's lock.
- The README's PHP-Scoper setup no longer renames WordPress classes such as `WP_Error`, and its autoload path matches PHP-Scoper 0.19. If you built with the old setup, add `'/^$/'` to `exclude-namespaces` and rebuild.

### Compatibility
- No public method was removed or renamed. Some now declare return types, which matters only if you extend these classes. Stored options and encrypted tokens are unchanged.
- If your plugin calls `is_plugin_active()` or `get_plugin_data()` on public pages, load `wp-admin/includes/plugin.php` yourself. This package used to load it as a side effect.

## [1.8.1] - 2026-05-17

### Changed
- Removed activation-time `flush_rewrite_rules()` from `GitHubUpdaterManager::activate()`. The package registers no rewrites, routes, CPTs, or taxonomies, so consumers that need a rewrite flush must own that in their plugin code.
- Removed dead `wp-github-updater-temp-*` upload-directory cleanup from `GitHubUpdaterManager::deactivate()` and `uninstall()`. The package never created that file pattern; WordPress' downloader/upgrader owns update temp-file lifecycle.
- Replaced manual `update_plugins` transient mutation in `Updater::clearUpdateCache()` with `delete_site_transient( 'update_plugins' )`, matching the package's existing cache-invalidation convention.
- Replaced `Config::parsePluginHeaders()` with WordPress' canonical `get_plugin_data()` parser, loading `wp-admin/includes/plugin.php` on demand for WP-CLI/bootstrap paths where admin includes are not already loaded.
- Replaced direct-SQL GitHub API transient clearing with an `autoload=false` cache-key registry. `GitHubAPI::clearCache()` now invalidates exact keys through `delete_transient()`, so persistent object caches are invalidated correctly.

### Compatibility
- Public PHP API surface remains unchanged.
- Legacy GitHub API transients written before 1.8.1 are not in the new registry and may remain until their normal transient TTL expires. New cache writes register themselves automatically.
- Concurrent GitHub API cache writes can still orphan one transient key in the registry's last-write-wins race window; the orphan expires naturally and the next cache write refreshes the registry.

## [1.8.0] - 2026-05-17

### Added
- Concurrent update lock via `WP_Upgrader::create_lock()` around `handlePreDownload()`. Two simultaneous "Update now" clicks (or admin + cron) previously raced on file replacement; the second caller now returns `WP_Error( 'update_in_progress' )` cleanly. The lock spans the full update window — acquired before download, held through extraction, released by `clearCacheAfterUpdate()` on success. WP core's 5-minute TTL covers crash-mid-update.
- Public and private GitHub-asset URLs are both gated by the lock. `handlePreDownload()` now matches packages against either `url` (API path) or `browser_download_url` (public path) in the release snapshot, so concurrency protection covers both flows.
- `clearCacheAfterUpdate()` accepts both `$options['plugin']` (singular, used by the plugins.php "Update now" link and the upgrader-API call path) and `$options['plugins']` (array, used by bulk updates from the Updates screen). Previously only the bulk shape released the lock, so single-plugin updates relied on the 5-minute TTL.
- `release_snapshot` now records an `is_public` flag captured at fetch time. `getAssetPackageUrl()` reads that flag instead of the live token, so clearing the access token between check and update no longer flips an authenticated package URL into a public-bypass leak.
- New `GitHubAPI::hasAccessToken()` exposes the auth mode used by the API instance, so the snapshot writer can record it without leaking the token itself.

### Changed
- WordPress minimum bumped to **6.9**. The package inherits `WP_Upgrader::install_package()` automatic rollback (added 6.3, hardened through 6.9): if an update fails after extraction, WP restores the previous plugin from `wp-content/upgrade-temp-backup/plugins/{slug}/`. Consumer plugins should declare `Requires at least: 6.9` in their plugin headers so older sites block activation cleanly.
- Collapsed the asset-resolution pipeline in `Updater`: the old `resolveAssetDownloadUrl()` method is gone — its work is now inlined into `findDownloadAsset()` (-27 LOC in `src/Updater.php`). External observable behaviour is unchanged; only the internal call graph differs.
- `injectUpdateInfo()` advertises the package's real minimums in the update transient: `requires => 6.9`, `requires_php => 8.3` (previously stale `6.0` / `7.4`).
- `handlePreDownload()` short-circuits on any non-false `$reply` from an earlier `upgrader_pre_download` filter, so another plugin's local file path or `WP_Error` is honored instead of being silently re-handled.
- Private-asset URL with an empty token now returns `WP_Error( 'github_no_access_token' )` up front and releases the lock, instead of attempting an unauthenticated download that would 401.
- `wp_tempnam()` and `file_put_contents()` failures on the direct-200 download branch now release the lock and return a `WP_Error` (`github_tempfile_failed` / `github_tempfile_write_failed`) instead of handing a bad path to the extractor.
- `phpcs.xml` `minimum_supported_wp_version` raised from `6.0` to `6.9` so deprecation sniffs reflect the package's actual minimum.

### Compatibility
- All public surface (`GitHubUpdaterManager`, `Config`, `GitHubAPI`, `Updater`, `Admin`, `CLI`, `Logger`) preserved.
- Existing encrypted access tokens remain readable. Cache key format unchanged.
- Existing `release_snapshot` rows written before this release lack the new `is_public` field and fall back to the live-token heuristic for one cycle; the next refresh repopulates the field.

## [1.7.0] - 2026-05-17

### Changed
- `wp <slug> decrypt-token` now defaults to a safer debug output: `Token decrypted: N chars` plus a `Use --raw...` warning. Plaintext token output requires the explicit `--raw` flag.

### Fixed
- GitHub API cache keys now separate public requests from authenticated requests and include `sha256(token)` for authenticated requests. Switching tokens no longer reuses the previous token's cached release payload.
- Log, CLI, and AJAX error output now redact GitHub PAT shapes (`ghp_...`, `github_pat_...`), `Authorization: token/Bearer ...` headers, and signed asset URL credentials (`X-Amz-Signature`, `X-Amz-Credential`, `sig`, `jwt`, `access_token`).

### Compatibility
- Existing encrypted access tokens remain readable. The AES-256-CBC token envelope is unchanged.
- Existing `authed` GitHub API transients may be orphaned by the new auth discriminator, but expire harmlessly under the normal transient TTL.

## [1.6.0] - 2026-05-16

### Changed
- Removed the shared `window.pluginUpdaterConfig` plugins-page global. Quick-check data now lives on each action link's `data-*` attributes, and `event.__wpGhUpdaterHandled` prevents duplicate AJAX requests when multiple scoped copies load on the same page.
- Upgraded PHPUnit from `^9` to `^12`.

### Fixed
- `menu_parent` config now controls admin settings placement. The hook suffix returned from the WordPress menu API is stored and used to gate settings CSS/JS and admin notices.

## [1.2.0] - 2025-10-24

### Added
- "Check for Updates" action link on plugins page for manual update checks
- Pure vanilla JavaScript (no jQuery dependency)
- Visual feedback with loading states and success/error messages

### Fixed
- Update detection reliability - properly injects update data into WordPress transient
- "Plugin is at the latest version" error when clicking "Update now"

### Changed
- Complete architecture refactoring - separated admin and core update logic
- Simplified to WordPress-standard update flow (no custom reactivation)
- Admin page now shows only GitHub authentication settings
- Removed plugin status section (check updates from plugins page instead)

## [1.0.0] - 2025-10-18
- Initial release of WP GitHub Updater Manager
---

## Support

- **Report bugs**: [GitHub Issues](https://github.com/rajandangi/wp-gh-release-updater/issues)
- **Request features**: [GitHub Discussions](https://github.com/rajandangi/wp-gh-release-updater/discussions)

[Unreleased]: https://github.com/rajandangi/wp-gh-release-updater/compare/v1.8.1...HEAD
[1.8.1]: https://github.com/rajandangi/wp-gh-release-updater/compare/v1.8.0...v1.8.1
[1.8.0]: https://github.com/rajandangi/wp-gh-release-updater/compare/v1.7.0...v1.8.0
[1.7.0]: https://github.com/rajandangi/wp-gh-release-updater/compare/v1.6.0...v1.7.0
[1.6.0]: https://github.com/rajandangi/wp-gh-release-updater/compare/v1.5.4...v1.6.0
[1.2.0]: https://github.com/rajandangi/wp-gh-release-updater/compare/v1.0.0...v1.2.0
[1.0.0]: https://github.com/rajandangi/wp-gh-release-updater/releases/tag/v1.0.0
