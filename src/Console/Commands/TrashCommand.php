<?php

namespace studioespresso\janitor\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Console\Command;
use studioespresso\janitor\Services\Scan;

class TrashCommand extends Command
{
    use CraftCommand;

    protected $signature = 'janitor:trash
        {--volume= : Only this volume (handle)}
        {--force : Really move them to the trash; without it, only report what would be trashed}';

    protected $description = 'Moves the unused assets found by the last scan to Craft\'s trash (a dry run unless --force).';

    protected $aliases = ['janitor/trash'];

    public function handle(Scan $scan): int
    {
        $rows = $scan->unusedQuery(['volume' => $this->option('volume')])->get(['a.id as id', 'a.size as size']);
        $bytes = I18N::getFormatter()->asShortSize($rows->sum('size'));

        if (! $this->option('force')) {
            $this->components->info(sprintf('Dry run: would move %d assets (%s) to the trash. Pass --force to do it.', $rows->count(), $bytes));

            return self::SUCCESS;
        }

        $result = $scan->trash($rows->pluck('id')->all());
        $this->components->info(sprintf('Moved %d assets to the trash.', count($result['trashed'])));
        if ($result['skippedExcluded']) {
            $this->components->warn(sprintf('Skipped %d: excluded by the Janitor settings.', count($result['skippedExcluded'])));
        }
        if ($result['skippedUsed']) {
            $this->components->warn(sprintf('Skipped %d: in use since the last scan.', count($result['skippedUsed'])));
        }
        if ($result['failed']) {
            $this->components->error(sprintf('Failed to delete %d: %s', count($result['failed']), implode(', ', $result['failed'])));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
