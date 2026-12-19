<?php

namespace studioespresso\janitor\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use studioespresso\janitor\Janitor;

class ScanJob extends BaseJob
{
    public function execute($queue): void
    {
        Janitor::getInstance()->scan->run(fn(float $progress, string $label) => $this->setProgress($queue, $progress, Translation::prep('janitor', $label)));
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('janitor', 'Janitor: scanning for unused assets');
    }
}
