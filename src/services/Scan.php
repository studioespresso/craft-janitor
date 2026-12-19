<?php

namespace studioespresso\janitor\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\i18n\Translation;
use craft\queue\Queue;
use craft\queue\QueueInterface;
use studioespresso\janitor\Janitor;
use studioespresso\janitor\jobs\ScanJob;

/**
 * Runs scans, stores their result in `{{%janitor_unused}}`, and lists and trashes what was found.
 */
class Scan extends Component
{
    public const TABLE = '{{%janitor_unused}}';
    private const META_CACHE_KEY = 'janitor:lastScan';

    /**
     * Finds every unused asset and replaces the stored result.
     *
     * @param callable(float $progress, string $label): void|null $progress
     * @return array{time: int, duration: float, count: int, bytes: int}
     */
    public function run(?callable $progress = null): array
    {
        $progress ??= fn() => null;
        $start = microtime(true);
        $settings = Janitor::getInstance()->getSettings();

        $progress(0.05, 'Finding used assets');
        $used = array_flip(Janitor::getInstance()->usage->getUsedAssetIds());

        $progress(0.6, 'Finding unused assets');
        $excludedVolumeIds = $this->volumeIds($settings->excludeVolumes);
        $volumeHandles = (new Query())->select(['handle'])->indexBy('id')->from(Table::VOLUMES)->column();

        $query = (new Query())
            ->select(['a.id', 'a.volumeId', 'a.size', 'f.path'])
            ->from(['a' => Table::ASSETS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[a.id]]')
            ->leftJoin(['f' => Table::VOLUMEFOLDERS], '[[f.id]] = [[a.folderId]]')
            ->where([
                'e.dateDeleted' => null,
                'e.draftId' => null,
                'e.revisionId' => null,
            ])
            ->andWhere(['<', 'e.dateCreated', Db::prepareDateForDb(DateTimeHelper::now()->modify("-{$settings->minAgeDays} days"))]);
        if ($excludedVolumeIds) {
            $query->andWhere(['not', ['a.volumeId' => $excludedVolumeIds]]);
        }

        $now = Db::prepareDateForDb(DateTimeHelper::now());
        $rows = [];
        $bytes = 0;
        foreach (Db::each($query, 1000) as $asset) {
            $id = (int)$asset['id'];
            if (isset($used[$id]) || $settings->isFolderExcluded($volumeHandles[$asset['volumeId']] ?? '', $asset['path'])) {
                continue;
            }
            $rows[] = [$id, (int)$asset['volumeId'], (int)$asset['size'], $now];
            $bytes += (int)$asset['size'];
        }

        $progress(0.9, 'Saving results');
        $db = Craft::$app->getDb();
        $db->transaction(function() use ($db, $rows) {
            $db->createCommand()->delete(self::TABLE)->execute();
            foreach (array_chunk($rows, 1000) as $chunk) {
                $db->createCommand()->batchInsert(self::TABLE, ['assetId', 'volumeId', 'size', 'scannedAt'], $chunk)->execute();
            }
        });

        $meta = [
            'time' => time(),
            'duration' => round(microtime(true) - $start, 1),
            'count' => count($rows),
            'bytes' => $bytes,
        ];
        Craft::$app->getCache()->set(self::META_CACHE_KEY, $meta, 0);
        $progress(1, 'Done');

        return $meta;
    }

    /**
     * The scan job that's waiting or running, if any: id, status, progress, progressLabel.
     */
    public function getQueuedScan(): ?array
    {
        $queue = Craft::$app->getQueue();
        if (!$queue instanceof QueueInterface) {
            return null;
        }
        // getJobInfo() translates descriptions into the current language
        $description = Translation::translate((string)(new ScanJob())->getDescription());
        foreach ($queue->getJobInfo() as $job) {
            if ($job['description'] === $description && in_array($job['status'], [Queue::STATUS_WAITING, Queue::STATUS_RESERVED], true)) {
                return $job;
            }
        }
        return null;
    }

    /**
     * Last scan time and duration (null when unknown), plus the current totals of what's still listed.
     *
     * @return array{time: int|null, duration: float|null, count: int, bytes: int}
     */
    public function getSummary(): array
    {
        $meta = Craft::$app->getCache()->get(self::META_CACHE_KEY) ?: [];
        $totals = $this->unusedQuery()->select(['count' => 'COUNT(*)', 'bytes' => 'SUM([[a.size]])'])->one();
        // The cache may have been cleared since; the stored rows still know when they were found
        $time = $meta['time'] ?? null;
        if ($time === null && ($date = DateTimeHelper::toDateTime((new Query())->from(self::TABLE)->max('scannedAt')))) {
            $time = $date->getTimestamp();
        }

        return [
            'time' => $time ?: null,
            'duration' => $meta['duration'] ?? null,
            'count' => (int)($totals['count'] ?? 0),
            'bytes' => (int)($totals['bytes'] ?? 0),
        ];
    }

    /**
     * Stored unused assets that still exist, joined with their asset data.
     *
     * @param array{volume?: string|null, volumeIds?: int[], kind?: string|null, olderThan?: int|null} $filters
     */
    public function unusedQuery(array $filters = []): Query
    {
        $query = $this->assetQuery()
            ->innerJoin(['u' => self::TABLE], '[[u.assetId]] = [[a.id]]');

        return $this->applyFilters($query, $filters);
    }

    /**
     * All live assets, for the "Largest" listing.
     *
     * @param array{volume?: string|null, volumeIds?: int[], kind?: string|null, olderThan?: int|null} $filters
     */
    public function assetQuery(array $filters = []): Query
    {
        $query = (new Query())
            ->select([
                'id' => 'a.id',
                'filename' => 'a.filename',
                'kind' => 'a.kind',
                'size' => 'a.size',
                'dateCreated' => 'e.dateCreated',
                'path' => 'f.path',
                'volume' => 'v.name',
            ])
            ->from(['a' => Table::ASSETS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[a.id]]')
            ->innerJoin(['v' => Table::VOLUMES], '[[v.id]] = [[a.volumeId]]')
            ->leftJoin(['f' => Table::VOLUMEFOLDERS], '[[f.id]] = [[a.folderId]]')
            ->where([
                'e.dateDeleted' => null,
                'e.draftId' => null,
                'e.revisionId' => null,
                'v.dateDeleted' => null,
            ]);

        return $this->applyFilters($query, $filters);
    }

    /**
     * Moves assets to Craft's trash, after checking again that they're unused and that the user may delete them.
     *
     * @param int[] $assetIds
     * @return array{trashed: int[], skippedUsed: int[], skippedPermission: int[], failed: int[]}
     */
    public function trash(array $assetIds, ?User $user = null): array
    {
        $result = ['trashed' => [], 'skippedUsed' => [], 'skippedPermission' => [], 'failed' => []];
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if (!$assetIds) {
            return $result;
        }

        // The stored scan can be stale: never trash something that is in use now
        $nowUsed = Janitor::getInstance()->usage->getUsedAssetIds($assetIds);
        $result['skippedUsed'] = $nowUsed;
        $candidates = array_values(array_diff($assetIds, $nowUsed));

        $elements = Craft::$app->getElements();
        foreach (array_chunk($candidates, 100) as $chunk) {
            foreach (Asset::find()->id($chunk)->status(null)->all() as $asset) {
                if ($user && !$elements->canDelete($asset, $user)) {
                    $result['skippedPermission'][] = $asset->id;
                    continue;
                }
                if ($elements->deleteElement($asset)) {
                    $result['trashed'][] = $asset->id;
                } else {
                    $result['failed'][] = $asset->id;
                }
            }
        }

        if ($result['trashed'] || $nowUsed) {
            // Used ones are out of date in the list as well
            Craft::$app->getDb()->createCommand()
                ->delete(self::TABLE, ['assetId' => array_merge($result['trashed'], $nowUsed)])
                ->execute();
        }

        return $result;
    }

    private function applyFilters(Query $query, array $filters): Query
    {
        if (!empty($filters['volume'])) {
            $query->andWhere(['a.volumeId' => $this->volumeIds([$filters['volume']]) ?: [0]]);
        }
        if (isset($filters['volumeIds'])) {
            $query->andWhere(['a.volumeId' => $filters['volumeIds']]);
        }
        if (!empty($filters['kind'])) {
            $query->andWhere(['a.kind' => $filters['kind']]);
        }
        if (!empty($filters['olderThan'])) {
            $date = DateTimeHelper::now()->modify('-' . (int)$filters['olderThan'] . ' days');
            $query->andWhere(['<', 'e.dateCreated', Db::prepareDateForDb($date)]);
        }

        return $query;
    }

    /**
     * @param string[] $handles
     * @return int[]
     */
    private function volumeIds(array $handles): array
    {
        if (!$handles) {
            return [];
        }

        return array_map('intval', (new Query())->select(['id'])->from(Table::VOLUMES)->where(['handle' => $handles])->column());
    }
}
