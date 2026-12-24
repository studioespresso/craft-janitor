# Changelog

## 1.0.3 - 2026-12-24
### Fixed
- Fixed a server error in the deferred usage lookup (`janitor/usage/assets`) that made every Usage cell in the "Largest" tab show "Couldn't look up where this asset is used.": a permission check was called on the user element instead of the user service, and the per-request usage cache was read incorrectly.

## 1.0.2 - 2026-12-24
### Fixed
- The "Largest" tab no longer resolves asset usage while loading: its Usage column is filled after the page has loaded (via `janitor/usage/assets`), like the "Used in" section of the asset edit page. Usage sources are also only resolved once per request instead of twice.

## 1.0.1 - 2026-12-19
### Fixed
- The "Largest" tab loads much faster on sites with a lot of content: finding reference tags for the listed assets is now one regex per row instead of a `LIKE` per asset, and the "Used in" elements and their owners are loaded in batches instead of one at a time.

## 1.0.0 - 2026-12-19
### Added
- Initial release: unused and largest assets utility, queue and CLI scans, bulk move to trash.
