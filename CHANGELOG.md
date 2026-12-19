# Changelog

## 1.0.1 - 2026-12-19
### Fixed
- The "Largest" tab loads much faster on sites with a lot of content: finding reference tags for the listed assets is now one regex per row instead of a `LIKE` per asset, and the "Used in" elements and their owners are loaded in batches instead of one at a time.

## 1.0.0 - 2026-12-19
### Added
- Initial release: unused and largest assets utility, queue and CLI scans, bulk move to trash.
