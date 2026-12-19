<?php

namespace studioespresso\janitor\Utilities;

use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Utility\Utility;
use Illuminate\Support\Facades\Gate;
use studioespresso\janitor\Http\Controllers\UsageController;
use studioespresso\janitor\Janitor;
use studioespresso\janitor\Services\Scan;
use studioespresso\janitor\Services\UsageResolver;

use function CraftCms\Cms\t;

/**
 * Utilities → Janitor. The page is the `JanitorUtility` Vue component (resources/js); this class hands it the data
 * for the current tab, filters, sort and page, which it changes by visiting the utility with new query params.
 */
class JanitorUtility extends Utility
{
    private const PAGE_SIZE = 50;

    public static function displayName(): string
    {
        return t('Janitor', category: 'janitor');
    }

    public static function id(): string
    {
        return 'janitor';
    }

    public static function icon(): string
    {
        return 'broom';
    }

    public static function contentHtml(): string
    {
        return Html::tag('JanitorUtility', attributes: [':page' => self::pageData()]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function pageData(): array
    {
        $request = request();
        $scan = app(Scan::class);
        $usage = app(UsageResolver::class);

        // Only volumes the user may view: the utility permission alone shouldn't reveal every file
        $volumes = Volumes::getViewableVolumes();

        $tab = $request->query('tab') === 'largest' ? 'largest' : 'unused';
        $sort = in_array($request->query('sort'), Scan::SORTS, true) ? $request->query('sort') : 'size';
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $filters = [
            'volume' => $request->query('volume') ?: null,
            'kind' => $request->query('kind') ?: null,
            'olderThan' => (int) $request->query('olderThan') ?: null,
            // "Largest" limited to what the last scan found unused
            'unused' => $tab === 'largest' && $request->boolean('unused'),
        ];
        $queryFilters = $filters + ['volumeIds' => $volumes->map(fn (Volume $volume) => $volume->id)->all() ?: [0]];

        $query = $tab === 'largest' && ! $filters['unused'] ? $scan->assetQuery($queryFilters) : $scan->unusedQuery($queryFilters);
        $paginator = $query
            ->orderBy($sort, $dir)
            ->orderBy('a.id')
            ->paginate(self::PAGE_SIZE, page: max(1, (int) $request->query('page', 1)));

        $kinds = AssetsHelper::getFileKinds();
        $formatter = I18N::getFormatter();
        $assets = collect($paginator->items());

        // Usage of the visible page only, with the same resolvers the scan uses
        $used = $tab === 'largest' && $assets->isNotEmpty() ? $usage->getUsedAssetIds($assets->pluck('id')->map(fn ($id) => (int) $id)->all()) : [];
        // Where they're used: the first few top-level elements (usages registered by other code have none)
        $usages = $used ? $usage->getUsages($used) : [];
        $used = array_flip($used);

        $summary = $scan->getSummary($queryFilters['volumeIds']);
        $user = request()->user();

        return [
            'urls' => [
                'utility' => Url::cpUrl('utilities/janitor'),
                'scan' => Url::cpUrl('janitor/scan'),
                'status' => Url::cpUrl('janitor/status'),
                'trash' => Url::cpUrl('janitor/trash'),
            ],
            'tab' => $tab,
            'sort' => $sort,
            'dir' => $dir,
            'filters' => $filters,
            'summary' => $summary + [
                'size' => $formatter->asShortSize($summary['bytes'], 1),
                'ago' => $summary['time'] ? $formatter->asRelativeTime($summary['time']) : null,
                'date' => $summary['time'] ? $formatter->asDateTime($summary['time'], 'short') : null,
                'stale' => $summary['time'] && time() - $summary['time'] > 86400,
            ],
            'scanJob' => $scan->getQueuedScan(),
            'volumes' => $volumes->map(fn (Volume $volume) => ['label' => t($volume->name, category: 'site'), 'value' => $volume->handle])->all(),
            'kinds' => collect($kinds)->map(fn (array $kind, string $key) => ['label' => $kind['label'], 'value' => $key])->values()->all(),
            'canTrash' => $user && Gate::forUser($user)->check(Janitor::PERMISSION_TRASH),
            // Without a trash disk, Craft deletes a trashed asset's file and can't restore the asset
            'restorable' => Cms::config()->assets->getTrashDisk() !== null,
            'assets' => $assets->map(function (object $asset) use ($kinds, $formatter, $used, $usages) {
                $id = (int) $asset->id;

                return [
                    'id' => $id,
                    'filename' => $asset->filename,
                    'url' => Url::cpUrl("assets/edit/$id"),
                    'location' => t($asset->volume, category: 'site').($asset->path ? ' / '.trim($asset->path, '/') : ''),
                    'kind' => $kinds[$asset->kind]['label'] ?? $asset->kind,
                    'size' => (int) $asset->size,
                    'sizeLabel' => $formatter->asShortSize($asset->size, 1),
                    'uploaded' => ($date = DateTimeHelper::toDateTime($asset->dateCreated)) ? $formatter->asDate($date, 'short') : null,
                    'used' => isset($used[$id]),
                    'usages' => isset($usages[$id]) ? UsageController::items($usages[$id]['elements']) : [],
                    'moreUsages' => $usages[$id]['more'] ?? false,
                ];
            })->all(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'pages' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
