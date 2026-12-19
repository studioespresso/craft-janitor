<?php

namespace studioespresso\janitor\Services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\Models\JobProgress;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use studioespresso\janitor\Jobs\ScanJob;
use studioespresso\janitor\Settings;

/**
 * Runs scans, stores their result in the `janitor_unused` table, and lists and trashes what was found.
 */
#[Singleton]
class Scan
{
    public const TABLE = 'janitor_unused';

    private const META_CACHE_KEY = 'janitor:lastScan';

    /** Columns the listings can be sorted on. */
    public const SORTS = ['filename', 'size', 'dateCreated', 'kind', 'volume'];

    public function __construct(
        private readonly Settings $settings,
        private readonly UsageResolver $usage,
    ) {}

    /**
     * Finds every unused asset and replaces the stored result.
     *
     * @param  (callable(float $progress, string $label): void)|null  $progress
     * @return array{time: int, duration: float, count: int, bytes: int}
     */
    public function run(?callable $progress = null): array
    {
        $progress ??= fn () => null;
        $start = microtime(true);

        $progress(0.05, 'Finding used assets');
        $used = array_flip($this->usage->getUsedAssetIds());

        $progress(0.6, 'Finding unused assets');
        $now = Query::prepareDateForDb(now());
        $rows = [];
        $bytes = 0;
        foreach ($this->candidateQuery()->orderBy('a.id')->lazy(1000) as $asset) {
            $id = (int) $asset->id;
            if (isset($used[$id]) || ! $this->isCandidate($asset)) {
                continue;
            }
            $rows[] = ['assetId' => $id, 'volumeId' => (int) $asset->volumeId, 'size' => (int) $asset->size, 'scannedAt' => $now];
            $bytes += (int) $asset->size;
        }

        $progress(0.9, 'Saving results');
        DB::transaction(function () use ($rows) {
            DB::table(self::TABLE)->delete();
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table(self::TABLE)->insert($chunk);
            }
        });

        $meta = [
            'time' => time(),
            'duration' => round(microtime(true) - $start, 1),
            'count' => count($rows),
            'bytes' => $bytes,
        ];
        Cache::forever(self::META_CACHE_KEY, $meta);
        $progress(1, 'Done');

        return $meta;
    }

    /**
     * Queues a scan, unless one is waiting or running already.
     */
    public function queue(): void
    {
        if (! $this->getQueuedScan()) {
            ScanJob::dispatch();
        }
    }

    /**
     * The scan job that's waiting or running, if any.
     *
     * @return array{running: bool, progress: int, label: string|null}|null
     */
    public function getQueuedScan(): ?array
    {
        $job = JobProgress::query()
            ->where('description', ScanJob::DESCRIPTION)
            ->whereIn('status', [JobStatus::Pending->value, JobStatus::Reserved->value, JobStatus::Delayed->value])
            ->latest('dateCreated')
            ->first();

        return $job ? [
            'running' => $job->getAttribute('status') === JobStatus::Reserved,
            'progress' => (int) $job->getAttribute('progress'),
            'label' => $job->getAttribute('label'),
        ] : null;
    }

    /**
     * Last scan time and duration (null when unknown), plus the current totals of what's still listed.
     *
     * @param  int[]|null  $volumeIds  Only count assets in these volumes (the ones the user may view)
     * @return array{time: int|null, duration: float|null, count: int, bytes: int}
     */
    public function getSummary(?array $volumeIds = null): array
    {
        $meta = Cache::get(self::META_CACHE_KEY) ?: [];
        $filters = $volumeIds !== null ? ['volumeIds' => $volumeIds] : [];
        $totals = $this->unusedQuery($filters)->select(DB::raw('COUNT(*) as count, SUM(a.size) as bytes'))->first();
        // The cache may have been cleared since; the stored rows still know when they were found
        $time = $meta['time'] ?? null;
        if ($time === null && ($date = DateTimeHelper::toDateTime(DB::table(self::TABLE)->max('scannedAt')))) {
            $time = $date->getTimestamp();
        }

        return [
            'time' => $time ?: null,
            'duration' => $meta['duration'] ?? null,
            'count' => (int) ($totals->count ?? 0),
            'bytes' => (int) ($totals->bytes ?? 0),
        ];
    }

    /**
     * Live assets Janitor may list as unused at all: old enough, in a volume that exists and isn't excluded.
     * Folder exclusions are globs, so they're checked in PHP by isCandidate().
     */
    private function candidateQuery(): Builder
    {
        $excludedVolumeIds = $this->volumeIds($this->settings->excludeVolumes);

        return DB::table(Table::ASSETS, 'a')
            ->select(['a.id', 'a.volumeId', 'a.size', 'f.path', 'v.handle as volume'])
            ->join(Table::ELEMENTS.' as e', 'e.id', '=', 'a.id')
            ->join(Table::VOLUMES.' as v', 'v.id', '=', 'a.volumeId')
            ->leftJoin(Table::VOLUMEFOLDERS.' as f', 'f.id', '=', 'a.folderId')
            ->whereNull(['e.dateDeleted', 'e.draftId', 'e.revisionId', 'v.dateDeleted'])
            ->where('e.dateCreated', '<', Query::prepareDateForDb(now()->subDays($this->settings->minAgeDays)))
            ->when($excludedVolumeIds, fn (Builder $q) => $q->whereNotIn('a.volumeId', $excludedVolumeIds));
    }

    private function isCandidate(object $asset): bool
    {
        return ! $this->settings->isFolderExcluded($asset->volume, $asset->path);
    }

    /**
     * Stored unused assets that still exist, joined with their asset data.
     *
     * @param  array{volume?: string|null, volumeIds?: int[], kind?: string|null, olderThan?: int|null}  $filters
     */
    public function unusedQuery(array $filters = []): Builder
    {
        return $this->assetQuery($filters)->join(self::TABLE.' as u', 'u.assetId', '=', 'a.id');
    }

    /**
     * All live assets, for the "Largest" listing.
     *
     * @param  array{volume?: string|null, volumeIds?: int[], kind?: string|null, olderThan?: int|null}  $filters
     */
    public function assetQuery(array $filters = []): Builder
    {
        $query = DB::table(Table::ASSETS, 'a')
            ->select([
                'a.id as id',
                'a.filename as filename',
                'a.kind as kind',
                'a.size as size',
                'e.dateCreated as dateCreated',
                'f.path as path',
                'v.name as volume',
            ])
            ->join(Table::ELEMENTS.' as e', 'e.id', '=', 'a.id')
            ->join(Table::VOLUMES.' as v', 'v.id', '=', 'a.volumeId')
            ->leftJoin(Table::VOLUMEFOLDERS.' as f', 'f.id', '=', 'a.folderId')
            ->whereNull(['e.dateDeleted', 'e.draftId', 'e.revisionId', 'v.dateDeleted']);

        if (! empty($filters['volume'])) {
            $query->whereIn('a.volumeId', $this->volumeIds([$filters['volume']]) ?: [0]);
        }
        if (isset($filters['volumeIds'])) {
            $query->whereIn('a.volumeId', $filters['volumeIds']);
        }
        if (! empty($filters['kind'])) {
            $query->where('a.kind', $filters['kind']);
        }
        if (! empty($filters['olderThan'])) {
            $query->where('e.dateCreated', '<', Query::prepareDateForDb(now()->subDays((int) $filters['olderThan'])));
        }

        return $query;
    }

    /**
     * Moves assets to Craft's trash, after checking again that the settings don't exclude them, that they're unused
     * and that the user may delete them.
     *
     * @param  int[]  $assetIds
     * @return array{trashed: int[], skippedExcluded: int[], skippedUsed: int[], skippedPermission: int[], failed: int[]}
     */
    public function trash(array $assetIds, ?CraftUser $user = null): array
    {
        $result = ['trashed' => [], 'skippedExcluded' => [], 'skippedUsed' => [], 'skippedPermission' => [], 'failed' => []];
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if (! $assetIds) {
            return $result;
        }

        // The IDs come from the request, and settings or folders may have changed since the scan
        $eligible = [];
        foreach (array_chunk($assetIds, 1000) as $chunk) {
            foreach ($this->candidateQuery()->whereIn('a.id', $chunk)->get() as $asset) {
                if ($this->isCandidate($asset)) {
                    $eligible[] = (int) $asset->id;
                }
            }
        }
        $result['skippedExcluded'] = array_values(array_diff($assetIds, $eligible));

        // The stored scan can be stale: never trash something that is in use now
        $nowUsed = $eligible ? $this->usage->getUsedAssetIds($eligible) : [];
        $result['skippedUsed'] = $nowUsed;
        $candidates = array_values(array_diff($eligible, $nowUsed));

        foreach (array_chunk($candidates, 100) as $chunk) {
            foreach (Asset::find()->id($chunk)->status(null)->all() as $asset) {
                if ($user && ! Gate::forUser($user)->check('delete', $asset)) {
                    $result['skippedPermission'][] = $asset->id;

                    continue;
                }
                if (Elements::deleteElement($asset)) {
                    $result['trashed'][] = $asset->id;
                } else {
                    $result['failed'][] = $asset->id;
                }
            }
        }

        // Used and excluded ones are out of date in the list as well
        $stale = array_merge($result['trashed'], $result['skippedExcluded'], $nowUsed);
        foreach (array_chunk($stale, 1000) as $chunk) {
            DB::table(self::TABLE)->whereIn('assetId', $chunk)->delete();
        }

        return $result;
    }

    /**
     * @param  string[]  $handles
     * @return int[]
     */
    private function volumeIds(array $handles): array
    {
        if (! $handles) {
            return [];
        }

        return DB::table(Table::VOLUMES)->whereIn('handle', $handles)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
