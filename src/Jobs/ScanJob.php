<?php

namespace studioespresso\janitor\Jobs;

use CraftCms\Cms\Queue\Job;
use studioespresso\janitor\Services\Scan;

use function CraftCms\Cms\t;

class ScanJob extends Job
{
    /** Stored untranslated: Scan::getQueuedScan() finds the job by it. */
    public const DESCRIPTION = 'Janitor: scanning for unused assets';

    public function handle(Scan $scan): void
    {
        $scan->run(fn (float $progress, string $label) => $this->setProgress((int) round($progress * 100), t($label, category: 'janitor')));
    }

    protected function defaultDescription(): string
    {
        return self::DESCRIPTION;
    }
}
