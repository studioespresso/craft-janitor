<?php

namespace studioespresso\janitor\jobs;

use craft\queue\BaseJob;
use studioespresso\janitor\Janitor;

class ScanJob extends BaseJob
{
    public function execute($queue): void
    {
        Janitor::getInstance()->scan->run(fn(float $progress, string $label) => $this->setProgress($queue, $progress, $label));
    }

    protected function defaultDescription(): ?string
    {
        return 'Janitor: scanning for unused assets';
    }
}
