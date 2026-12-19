# Janitor for Craft CMS

See which assets nobody uses, biggest first, and which assets take the most space overall. Janitor lives in
**Utilities → Janitor**. The only thing it ever does to your files is move assets to Craft's trash, exactly like
deleting an asset in Craft.

Free, MIT licensed. Craft CMS 6, PHP 8.5, MySQL or PostgreSQL. Translated into English, Dutch and French. For Craft 5,
use Janitor 1.x; upgrading from it is covered in [UPGRADE.md](UPGRADE.md).

## Installation

```bash
composer require studioespresso/craft-janitor:^2.0@beta
php craft plugin:install janitor
```

## What counts as "used"

An asset is used when any of these hold:

1. **Relations**: it's selected in an Assets field (or any relation field), including fields on nested entries
   (Matrix, CKEditor nested entries). Nested entries are traced up to their top-level owner.
2. **Reference tags** in field content: `{asset:123:url}` in CKEditor/Redactor HTML, `{asset:123@1:url}` from the native
   Link field, and `{asset:<uid>…}`.
3. **User photos**.
4. **Hyper** links, when verbb/hyper is installed: Hyper 3's `hyper_links` index, or Hyper 2's element cache. Hyper
   only indexes live elements, so Hyper links in drafts never count, even with `countDrafts`.
5. **SEO Fields** (studioespresso/craft-seo-fields): the Facebook and Twitter images in SEO fields, and the default
   image and organization logo in each site's SEO defaults.
6. **SEOmatic**: the SEO, Twitter, Open Graph, identity and creator images in SEO Settings fields, and in SEOmatic's
   global and section settings.
7. Anything a project or plugin registers through the `RegisterUsage` event (see below).

Elements from other plugins need nothing extra: Assets fields and rich text on Craft Commerce products and variants
or Campaign campaigns and contacts are relations and reference tags like any other. A variant's usage points to its
product.

A usage only counts when the element holding it is live: not in the trash, and not a draft or revision (unless
`countDrafts` / `countRevisions` is on). An asset used only by a trashed entry, an unsaved draft or an old revision is
listed as unused.

Never listed as unused: assets in `excludeVolumes`, in `excludeFolders`, or uploaded less than `minAgeDays` ago.

## Blind spots: read this before trashing

Janitor can't see assets referenced **outside the database relations and reference tags above**:

- asset URLs or paths hardcoded in Twig templates, CSS or JavaScript;
- URLs pasted as plain text into text fields, or stored in plugin settings and custom tables;
- links from other websites, newsletters or printed material straight to the file URL.

Unless your site has a trash disk (see below), trashing deletes the file, so a mistake can't be undone from the trash:
check the list before you trash, keep a backup of your volumes, and use `excludeVolumes` / `excludeFolders` for files that are referenced that way. Plugins
that store asset IDs elsewhere can register them with the event below.

## Using it

- **Scan now** queues a scan job. The results are stored and stay until the next scan.
- **Unused** lists what the last scan found, largest first. Filter by volume, kind and age.
- **Largest** lists all assets by size, with a Used/Unused badge and the places that use it, worked out live for the
  page you're looking at.
- On both tabs, select unused rows and **Move selected to trash**. Assets in use can't be selected.
- Each asset's edit page (and slideout) has a **Used in** details panel listing up to 10 places that use it, worked out
  live (no scan needed) and loaded after the page, so it never holds up the edit page.

Before trashing, Janitor checks each selected asset again with all the rules above and skips anything that's become
used since the scan. Trashed assets show up in the asset index under **Trashed** until Craft purges them.

What happens to the file depends on Craft's `trashDisk` setting (in the `assets` config):

- **Not set (the default):** the file is deleted right away, and Craft can't restore the asset. The utility warns about
  this.
- **Set to a Laravel disk:** the file moves to that disk, and restoring the asset from the trash puts it back.

## Permissions

- **Utilities → Janitor**: Craft's own utility permission, gives access to the lists and scans. The lists only show
  assets in volumes the user may view. In the usage lists, elements the user can't view show up without their title.
- **Move assets to the trash** (`janitor-trashAssets`): needed for the trash action, on top of the user's normal
  delete permission for the volume.

## Configuration

Create `config/craft/janitor.php`, or publish the plugin's copy with `php artisan vendor:publish --tag=janitor`. There's
no settings page.

```php
<?php

return [
    // Relations and reference tags in drafts / revisions make an asset used
    'countDrafts' => false,
    'countRevisions' => false,
    // Volume handles that are never listed as unused
    'excludeVolumes' => ['brand'],
    // Folder paths relative to the volume root, as globs; subfolders included.
    // Prefix with a volume handle to limit a pattern to that volume.
    'excludeFolders' => ['logos', 'uploads/tmp-*', 'images:email'],
    // Ignore assets uploaded less than this many days ago
    'minAgeDays' => 7,
];
```

## CLI

```bash
php artisan janitor:scan                        # scan now, without the queue
php artisan janitor:unused                      # list unused assets, largest first
php artisan janitor:unused --volume=images --format=csv > unused.csv
php artisan janitor:trash                       # dry run: shows what would be trashed
php artisan janitor:trash --volume=images --force   # really move them to the trash
```

## Registering usage from code

In a service provider's `boot()`:

```php
use Illuminate\Support\Facades\Event;
use studioespresso\janitor\Events\RegisterUsage;

Event::listen(function (RegisterUsage $event) {
    // $event->limitToIds is set when only some assets are checked; you may use it to narrow your query
    $event->assetIds[] = config('my-plugin.logoId');
});
```
