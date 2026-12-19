<?php

namespace studioespresso\janitor\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Console\Command;
use studioespresso\janitor\Services\Scan;

class UnusedCommand extends Command
{
    use CraftCommand;

    protected $signature = 'janitor:unused
        {--volume= : Only this volume (handle)}
        {--format=table : table or csv}';

    protected $description = 'Lists the unused assets found by the last scan, largest first.';

    protected $aliases = ['janitor/unused'];

    public function handle(Scan $scan): int
    {
        $format = $this->option('format');
        if (! in_array($format, ['table', 'csv'], true)) {
            $this->components->error('--format must be table or csv.');

            return self::INVALID;
        }

        $query = $scan->unusedQuery(['volume' => $this->option('volume')])
            ->orderByDesc('size')
            ->orderBy('a.id');
        $headers = ['ID', 'Filename', 'Volume', 'Folder', 'Kind', 'Size', 'Uploaded'];

        if ($format === 'csv') {
            $out = fopen('php://stdout', 'w');
            fputcsv($out, $headers, escape: '');
            foreach ($query->lazy(1000) as $row) {
                fputcsv($out, [$row->id, $row->filename, $row->volume, $row->path, $row->kind, $row->size, $row->dateCreated], escape: '');
            }
            fclose($out);

            return self::SUCCESS;
        }

        $formatter = I18N::getFormatter();
        $rows = [];
        $bytes = 0;
        foreach ($query->cursor() as $row) {
            $rows[] = [$row->id, $row->filename, $row->volume, (string) $row->path, $row->kind, $formatter->asShortSize($row->size), $row->dateCreated];
            $bytes += (int) $row->size;
        }
        if (! $rows) {
            $this->components->info('No unused assets. Run `php artisan janitor:scan` first if you haven\'t.');

            return self::SUCCESS;
        }
        $this->table($headers, $rows);
        $this->components->info(sprintf('%d assets, %s.', count($rows), $formatter->asShortSize($bytes)));

        return self::SUCCESS;
    }
}
