<?php

namespace studioespresso\janitor\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use studioespresso\janitor\Janitor;
use yii\console\ExitCode;

/**
 * Lists the unused assets found by the last scan.
 */
class UnusedController extends Controller
{
    /** @var string|null Only this volume (handle). */
    public ?string $volume = null;

    /** @var string `table` or `csv`. */
    public string $format = 'table';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['volume', 'format']);
    }

    /**
     * Lists unused assets, largest first.
     */
    public function actionIndex(): int
    {
        if (!in_array($this->format, ['table', 'csv'], true)) {
            $this->stderr("--format must be table or csv.\n");
            return ExitCode::USAGE;
        }

        $query = Janitor::getInstance()->scan->unusedQuery(['volume' => $this->volume])
            ->orderBy(['size' => SORT_DESC, 'id' => SORT_ASC]);
        $headers = ['ID', 'Filename', 'Volume', 'Folder', 'Kind', 'Size', 'Uploaded'];

        if ($this->format === 'csv') {
            $out = fopen('php://stdout', 'w');
            fputcsv($out, $headers, escape: '');
            foreach ($query->each(1000) as $row) {
                fputcsv($out, [$row['id'], $row['filename'], $row['volume'], $row['path'], $row['kind'], $row['size'], $row['dateCreated']], escape: '');
            }
            fclose($out);
            return ExitCode::OK;
        }

        $formatter = Craft::$app->getFormatter();
        $rows = [];
        $bytes = 0;
        foreach ($query->each(1000) as $row) {
            $rows[] = [$row['id'], $row['filename'], $row['volume'], (string)$row['path'], $row['kind'], $formatter->asShortSize($row['size']), $row['dateCreated']];
            $bytes += (int)$row['size'];
        }
        if (!$rows) {
            $this->stdout("No unused assets. Run `php craft janitor/scan` first if you haven't.\n");
            return ExitCode::OK;
        }
        $this->table($headers, $rows);
        $this->stdout(sprintf("%d assets, %s.\n", count($rows), $formatter->asShortSize($bytes)), Console::BOLD);

        return ExitCode::OK;
    }
}
