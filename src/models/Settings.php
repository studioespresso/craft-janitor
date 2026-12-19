<?php

namespace studioespresso\janitor\models;

use craft\base\Model;

/**
 * Set in config/janitor.php; there is no CP settings page.
 */
class Settings extends Model
{
    /** Relations and reference tags in drafts make an asset used. */
    public bool $countDrafts = false;

    /** Relations and reference tags in revisions make an asset used. */
    public bool $countRevisions = false;

    /** @var string[] Volume handles that are never listed as unused. */
    public array $excludeVolumes = [];

    /**
     * @var string[] Folder paths relative to the volume root, as globs (`logos`, `uploads/tmp-*`).
     * Prefix with `volumeHandle:` to limit a pattern to one volume. Subfolders of a match are excluded too.
     */
    public array $excludeFolders = [];

    /** Assets uploaded less than this many days ago are never listed as unused. */
    public int $minAgeDays = 7;

    public function isFolderExcluded(string $volumeHandle, ?string $path): bool
    {
        $path = trim((string)$path, '/');
        if ($path === '' || !$this->excludeFolders) {
            return false;
        }

        // Check the folder and each of its parents, so `logos` also covers `logos/2020`
        $parts = explode('/', $path);
        $candidates = [];
        while ($parts) {
            $candidates[] = implode('/', $parts);
            array_pop($parts);
        }

        foreach ($this->excludeFolders as $pattern) {
            $pattern = trim($pattern);
            if (str_contains($pattern, ':')) {
                [$handle, $pattern] = explode(':', $pattern, 2);
                if ($handle !== $volumeHandle) {
                    continue;
                }
            }
            $pattern = trim($pattern, '/');
            foreach ($candidates as $candidate) {
                if (fnmatch($pattern, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function defineRules(): array
    {
        return [
            [['countDrafts', 'countRevisions'], 'boolean'],
            [['minAgeDays'], 'integer', 'min' => 0],
        ];
    }
}
