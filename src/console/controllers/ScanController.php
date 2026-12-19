<?php

namespace studioespresso\janitor\console\controllers;

use Craft;
use craft\console\Controller;
use studioespresso\janitor\Janitor;
use yii\console\ExitCode;

/**
 * Scans for unused assets.
 */
class ScanController extends Controller
{
    /**
     * Runs a scan now (without the queue) and stores the result.
     */
    public function actionIndex(): int
    {
        $meta = Janitor::getInstance()->scan->run(function(float $progress, string $label) {
            $this->stdout("{$label}…\n");
        });
        $this->stdout(sprintf(
            "Found %d unused assets (%s) in %s.\n",
            $meta['count'],
            Craft::$app->getFormatter()->asShortSize($meta['bytes']),
            $meta['duration'] < 1 ? 'less than a second' : "{$meta['duration']}s",
        ));

        return ExitCode::OK;
    }
}
