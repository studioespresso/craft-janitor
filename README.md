# Janitor for Craft CMS

See which assets nobody uses, biggest first, and which assets take the most space overall. Janitor lives in
**Utilities → Janitor**. The only thing it ever does to your files is move assets to Craft's trash, which deletes the
file the same way deleting an asset in Craft does.

Free, MIT licensed. Craft CMS 5, PHP 8.2+, MySQL or PostgreSQL.

## Installation

```bash
composer require studioespresso/craft-janitor
php craft plugin/install janitor
```

## What counts as "used"

An asset is used when any of these hold:

1. **Relations**: it's selected in an Assets field (or any relation field), including fields on nested entries
   (Matrix, CKEditor nested entries). Nested entries are traced up to their top-level owner.
2. **Reference tags** in field content: `{asset:123:url}` in CKEditor/Redactor HTML, `{asset:123@1:url}` from the native
   Link field, and `{asset:<uid>…}`.
3. **User photos**.
4. **Hyper** links, when verbb/hyper is installed: Hyper 3's `hyper_links` index, or Hyper 2's element cache. Hyper only indexes live elements, so Hyper links in drafts never count, even with `countDrafts`.
5. **SEO Fields** (studioespresso/craft-seo-fields): the Facebook and Twitter images in SEO fields, and the default
   image and organization logo in each site's SEO defaults.
6. **SEOmatic**: the SEO, Twitter, Open Graph, identity and creator images in SEO Settings fields, and in SEOmatic's
   global and section settings.
7. Anything a project or plugin registers through `UsageResolver::EVENT_REGISTER_USAGE` (see below).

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

That's why Janitor only moves assets to the trash. Check the list before you trash, and use `excludeVolumes` /
`excludeFolders` for files that are referenced that way. Plugins that store asset IDs elsewhere can register them with
the event below.

## Using it

- **Scan now** queues a scan job. The results are stored and stay until the next scan.
- **Unused** lists what the last scan found, largest first. Filter by volume, kind and age; select rows and **Move
  selected to trash**. Before trashing, Janitor checks each asset again, so anything that became used since the scan is
  skipped.
- **Largest** lists all assets by size, with a Used/Unused badge worked out live for the page you're looking at.
- Each asset's edit page (and slideout) has a **Used in** section in the sidebar listing up to 10 places that use it,
  worked out live (no scan needed) and loaded after the page, so it never holds up the edit page.

Trashing works like deleting an asset in Craft: the file is deleted from disk right away, and the asset shows up in
the asset index under **Trashed** until Craft purges it.

## Permissions

- **Utilities → Janitor**: Craft's own utility permission, gives access to the lists and scans.
- **Move assets to the trash** (`janitor-trashAssets`): needed for the trash action, on top of the user's normal
  delete permission for the volume.

## Configuration

Create `config/janitor.php`; there's no settings page.

```php
<?php

return [
    // Relations and reference tags in drafts / revisions make an asset used
    'countDrafts' => false,
    'countRevisions' => false,
    // Volume handles that are never listed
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
php craft janitor/scan                           # scan now, without the queue
php craft janitor/unused                         # list unused assets, largest first
php craft janitor/unused --volume=images --format=csv > unused.csv
php craft janitor/trash                          # dry run: shows what would be trashed
php craft janitor/trash --volume=images --dry-run=0   # really move them to the trash
```

## Registering usage from code

```php
use studioespresso\janitor\events\RegisterUsageEvent;
use studioespresso\janitor\services\UsageResolver;
use yii\base\Event;

Event::on(UsageResolver::class, UsageResolver::EVENT_REGISTER_USAGE, function(RegisterUsageEvent $e) {
    // $e->limitToIds is set when only some assets are checked; you may use it to narrow your query
    $e->assetIds[] = MyPlugin::getInstance()->getSettings()->logoId;
});
```
