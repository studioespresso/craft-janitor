# Changelog

## 2.0.0-beta.1 - 2026-12-19
### Changed
- Janitor now requires Craft CMS 6 and PHP 8.5. See [UPGRADE.md](UPGRADE.md).
- The utility and the asset editor's **Used in** panel are Vue components.
- Console commands are Artisan commands (`janitor:scan`, `janitor:unused`, `janitor:trash`); really trashing takes `--force` instead of `--dry-run=0`.
- The usage event is the Laravel event `studioespresso\janitor\Events\RegisterUsage`.
- The config file moved to `config/craft/janitor.php`.
- Trashing always re-checks each asset with Janitor's own rules; Craft's delete dialog is no longer used.

### Added
- A warning in the utility when the site has no trash disk, so trashed assets can't be restored.

## 1.0.0 - 2026-12-19
### Added
- Initial release: unused and largest assets utility, queue and CLI scans, bulk move to trash.
