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
        return 'Janitor';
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

        $query = $tab === 'largest' && !$filters['unused'] ? $plugin->scan->assetQuery($filters) : $plugin->scan->unusedQuery($filters);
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

        return Craft::$app->getView()->renderTemplate('janitor/_utility', [
            'tab' => $tab,
            'sort' => $sort,
            'dir' => $dir,
            'filters' => $filters,
            'assets' => $assets,
            'used' => $used,
            'usages' => $usages,
            'paginator' => $paginator,
            'summary' => $summary = $plugin->scan->getSummary(),
            'scanAgo' => $summary['time'] ? Craft::$app->getFormatter()->asRelativeTime($summary['time']) : null,
            'scanJob' => $plugin->scan->getQueuedScan(),
            'now' => time(),
            'volumes' => Craft::$app->getVolumes()->getAllVolumes(),
            'kinds' => Assets::getFileKinds(),
            'canTrash' => (bool)Craft::$app->getUser()->checkPermission(Janitor::PERMISSION_TRASH),
            // Craft.ElementDeletionManager (relation blockers modal) exists since 5.10
            'canNativeDelete' => version_compare(Craft::$app->getVersion(), '5.10.0', '>='),
        ]);
    }
}
