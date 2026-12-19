<?php

/**
 * Janitor config file
 *
 * Publish it to `config/craft/janitor.php` (`php artisan vendor:publish --tag=janitor`) and change the settings there.
 * Janitor has no settings page: this file is the only place to configure it.
 */

return [
    // Relations and reference tags in drafts / revisions make an asset used
    'countDrafts' => false,
    'countRevisions' => false,
    // Volume handles that are never listed as unused
    'excludeVolumes' => [],
    // Folder paths relative to the volume root, as globs; subfolders included.
    // Prefix with a volume handle to limit a pattern to that volume: ['logos', 'uploads/tmp-*', 'images:email']
    'excludeFolders' => [],
    // Ignore assets uploaded less than this many days ago
    'minAgeDays' => 7,
];
