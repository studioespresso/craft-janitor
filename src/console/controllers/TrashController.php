<?php

namespace studioespresso\janitor\console\controllers;

use Craft;
use craft\console\Controller;
use studioespresso\janitor\Janitor;
use yii\console\ExitCode;

/**
 * Moves the unused assets found by the last scan to Craft's trash.
 */
class TrashController extends Controller
{
    /** @var string|null Only this volume (handle). */
    public ?string $volume = null;

    /** @var bool Only report what would be trashed. Pass `--dry-run=0` to trash. */
    public bool $dryRun = true;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['volume', 'dryRun']);
    }

    /**
     * Moves unused assets to the trash (dry run unless `--dry-run=0`).
     */
    public function actionIndex(): int
    {
        $scan = Janitor::getInstance()->scan;
        $rows = $scan->unusedQuery(['volume' => $this->volume])->select(['id' => 'a.id', 'size' => 'a.size'])->all();
        $bytes = Craft::$app->getFormatter()->asShortSize(array_sum(array_column($rows, 'size')));

        if ($this->dryRun) {
            $this->stdout(sprintf("Dry run: would move %d assets (%s) to the trash. Pass --dry-run=0 to do it.\n", count($rows), $bytes));
            return ExitCode::OK;
        }

        $result = $scan->trash(array_column($rows, 'id'));
        $this->stdout(sprintf("Moved %d assets to the trash.\n", count($result['trashed'])));
        if ($result['skippedExcluded']) {
            $this->stdout(sprintf("Skipped %d: excluded by the Janitor settings.\n", count($result['skippedExcluded'])));
        }
        if ($result['skippedUsed']) {
            $this->stdout(sprintf("Skipped %d: in use since the last scan.\n", count($result['skippedUsed'])));
        }
        if ($result['failed']) {
            $this->stderr(sprintf("Failed to delete %d: %s\n", count($result['failed']), implode(', ', $result['failed'])));
            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }
}
