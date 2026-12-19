# Upgrading to Janitor 2 (Craft 6)

This guide lists what changes when you move from Janitor 1.x (Craft 5) to 2.x.

## Requirements

- Craft CMS 6
- PHP 8.5
- `craftcms/yii2-adapter` is not needed

## Upgrade steps

1. Upgrade the project to Craft 6, then require `studioespresso/craft-janitor:^2.0@beta`.
2. Move your config file, if you have one (see below).
3. Update any scripts or cron jobs that call Janitor's console commands (see below).
4. Update any code that listens to Janitor's usage event (see below).
5. Run a new scan from **Utilities → Janitor**. The stored results of the last 1.x scan are kept, but a fresh scan is quick.

The database table is the same, so no data is lost.

## Breaking changes

### Config file

`config/janitor.php` moved to `config/craft/janitor.php`. The settings are the same.

### Console commands

The commands are Artisan commands now. The old names still work through `php craft`, but `janitor:trash` changed its
option for really trashing.

| 1.x | 2.x |
| --- | --- |
| `php craft janitor/scan` | `php artisan janitor:scan` |
| `php craft janitor/unused [--volume] [--format]` | `php artisan janitor:unused [--volume] [--format]` |
| `php craft janitor/trash` (dry run) | `php artisan janitor:trash` (dry run) |
| `php craft janitor/trash --dry-run=0` | `php artisan janitor:trash --force` |

### Usage event

The Yii event is replaced by a Laravel event. `UsageResolver::EVENT_REGISTER_USAGE` and `RegisterUsageEvent` are gone.

Before:

```php
use studioespresso\janitor\events\RegisterUsageEvent;
use studioespresso\janitor\services\UsageResolver;
use yii\base\Event;

Event::on(UsageResolver::class, UsageResolver::EVENT_REGISTER_USAGE, function(RegisterUsageEvent $e) {
    $e->assetIds[] = 123;
});
```

After (in a service provider's `boot()`):

```php
use Illuminate\Support\Facades\Event;
use studioespresso\janitor\Events\RegisterUsage;

Event::listen(function (RegisterUsage $event) {
    $event->assetIds[] = 123;
});
```

`limitToIds` and `assetIds` work as before.

### Class names

The namespace stays `studioespresso\janitor`, but the folders follow Laravel's layout:

| 1.x | 2.x |
| --- | --- |
| `studioespresso\janitor\services\Scan` | `studioespresso\janitor\Services\Scan` |
| `studioespresso\janitor\services\UsageResolver` | `studioespresso\janitor\Services\UsageResolver` |
| `studioespresso\janitor\events\RegisterUsageEvent` | `studioespresso\janitor\Events\RegisterUsage` |
| `studioespresso\janitor\jobs\ScanJob` | `studioespresso\janitor\Jobs\ScanJob` |
| `studioespresso\janitor\models\Settings` | `studioespresso\janitor\Settings` |
| `studioespresso\janitor\utilities\JanitorUtility` | `studioespresso\janitor\Utilities\JanitorUtility` |

Services are singletons in the container: resolve them with `app(Scan::class)` instead of `Janitor::getInstance()->scan`.

### URLs

The controller actions are CP routes now. You only need this if you called them yourself.

| 1.x | 2.x |
| --- | --- |
| `actions/janitor/utility/scan` | `POST admin/janitor/scan` |
| `actions/janitor/utility/status` | `GET admin/janitor/status` |
| `actions/janitor/utility/trash` | `POST admin/janitor/trash` |
| `actions/janitor/usage/asset?assetId=123` | `GET admin/janitor/usage/123` |

### Trashing

1.x used Craft's own delete dialog on Craft 5.10+. 2.x always uses Janitor's check: each selected asset is checked
again with all of Janitor's rules, anything in use is skipped, and only unused assets can be selected.

On Craft 6, a trashed asset can only be restored when the site sets `trashDisk` in the `assets` config. Without it,
the file is deleted and the asset can't be restored. The utility warns when no trash disk is set.

The permission (`janitor-trashAssets`) is unchanged.
