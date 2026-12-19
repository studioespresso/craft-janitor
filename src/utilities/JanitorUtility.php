<?php

namespace studioespresso\janitor\utilities;

use Craft;
use craft\base\Utility;
use craft\db\Paginator;
use craft\helpers\Assets;
use craft\helpers\DateTimeHelper;
use studioespresso\janitor\Janitor;

class JanitorUtility extends Utility
{
    private const PAGE_SIZE = 50;
    private const SORTS = ['filename', 'size', 'dateCreated', 'kind', 'volume'];

    public static function displayName(): string
    {
        return Craft::t('janitor', 'Janitor');
    }

    public static function id(): string
    {
        return 'janitor';
    }

    public static function icon(): ?string
    {
        return 'broom';
    }

    public static function contentHtml(): string
    {
        $request = Craft::$app->getRequest();
        $plugin = Janitor::getInstance();
        $user = Craft::$app->getUser();

        // Only volumes the user may view: the utility permission alone shouldn't reveal every file
        $volumes = array_values(array_filter(
            Craft::$app->getVolumes()->getAllVolumes(),
            fn($volume) => $user->checkPermission("viewAssets:$volume->uid"),
        ));

        $tab = $request->getQueryParam('tab') === 'largest' ? 'largest' : 'unused';
        $sort = in_array($request->getQueryParam('sort'), self::SORTS, true) ? $request->getQueryParam('sort') : 'size';
        $dir = $request->getQueryParam('dir') === 'asc' ? 'asc' : 'desc';
        $filters = [
            'volume' => $request->getQueryParam('volume') ?: null,
            'kind' => $request->getQueryParam('kind') ?: null,
            'olderThan' => (int)$request->getQueryParam('olderThan') ?: null,
            // "Largest" limited to what the last scan found unused
            'unused' => $tab === 'largest' && $request->getQueryParam('unused') ? 1 : null,
        ];
        $queryFilters = $filters + ['volumeIds' => array_map(fn($volume) => $volume->id, $volumes) ?: [0]];

        $query = $tab === 'largest' && !$filters['unused'] ? $plugin->scan->assetQuery($queryFilters) : $plugin->scan->unusedQuery($queryFilters);
        $query->orderBy([$sort => $dir === 'asc' ? SORT_ASC : SORT_DESC, 'id' => SORT_ASC]);

        $paginator = new Paginator($query, [
            'pageSize' => self::PAGE_SIZE,
            'currentPage' => max(1, (int)$request->getQueryParam('page', 1)),
        ]);
        $assets = array_map(function(array $asset) {
            $asset['dateCreated'] = DateTimeHelper::toDateTime($asset['dateCreated']);
            return $asset;
        }, $paginator->getPageResults());

        // Usage of the visible page only, with the same resolvers the scan uses
        $used = $tab === 'largest' && $assets
            ? array_flip($plugin->usage->getUsedAssetIds(array_column($assets, 'id')))
            : [];
        // Where they're used: the first few top-level elements (usages registered by other plugins have none)
        $usages = $used ? $plugin->usage->getUsages(array_keys($used)) : [];

        $view = Craft::$app->getView();
        $view->registerTranslations('janitor', [
            'Select at least one asset.',
            'Move {count, plural, =1{# asset} other{# assets}} ({size}) to the trash? Their files are deleted.',
            'The scan stopped without finishing. Check Utilities → Queue Manager.',
            'Scanning',
            'Waiting in the queue',
        ]);

        return $view->renderTemplate('janitor/_utility', [
            'tab' => $tab,
            'sort' => $sort,
            'dir' => $dir,
            'filters' => $filters,
            'assets' => $assets,
            'used' => $used,
            'usages' => $usages,
            'paginator' => $paginator,
            'summary' => $summary = $plugin->scan->getSummary($queryFilters['volumeIds']),
            'scanAgo' => $summary['time'] ? Craft::$app->getFormatter()->asRelativeTime($summary['time']) : null,
            'scanJob' => $plugin->scan->getQueuedScan(),
            'now' => time(),
            'volumes' => $volumes,
            'kinds' => Assets::getFileKinds(),
            'canTrash' => $user->checkPermission(Janitor::PERMISSION_TRASH),
            // Craft.ElementDeletionManager (relation blockers modal) exists since 5.10
            'canNativeDelete' => version_compare(Craft::$app->getVersion(), '5.10.0', '>='),
        ]);
    }
}
