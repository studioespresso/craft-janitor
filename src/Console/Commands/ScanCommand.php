<?php

namespace studioespresso\janitor\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Console\Command;
use studioespresso\janitor\Services\Scan;

class ScanCommand extends Command
{
    use CraftCommand;

    protected $signature = 'janitor:scan';

    protected $description = 'Scans for unused assets now (without the queue) and stores the result.';

    protected $aliases = ['janitor/scan'];

    public function handle(Scan $scan): int
    {
        $meta = $scan->run(fn (float $progress, string $label) => $this->line("{$label}…"));

        $this->components->info(sprintf(
            'Found %d unused assets (%s) in %s.',
            $meta['count'],
            I18N::getFormatter()->asShortSize($meta['bytes']),
            $meta['duration'] < 1 ? 'less than a second' : "{$meta['duration']}s",
        ));

        return self::SUCCESS;
    }
}
