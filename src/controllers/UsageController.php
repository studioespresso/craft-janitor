<?php

namespace studioespresso\janitor\controllers;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\web\Controller;
use studioespresso\janitor\Janitor;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Fills the "Used in" section of the asset sidebar after the edit page has loaded.
 */
class UsageController extends Controller
{
    public function actionAsset(int $assetId): Response
    {
        $this->requireCpRequest();

        $asset = Asset::find()->id($assetId)->status(null)->one();
        if (!$asset) {
            throw new NotFoundHttpException(Craft::t('janitor', 'Asset not found.'));
        }
        if (!$asset->canView(Craft::$app->getUser()->getIdentity())) {
            throw new ForbiddenHttpException(Craft::t('janitor', 'You may not view this asset.'));
        }

        $resolver = Janitor::getInstance()->usage;
        $usage = $resolver->getUsages([$asset->id], 10)[$asset->id] ?? null;

        return $this->asJson([
            'html' => $this->getView()->renderTemplate('janitor/_usage', [
                'usage' => $usage,
                'used' => $usage !== null || $resolver->getUsedAssetIds([$asset->id]),
            ]),
        ]);
    }

    /**
     * Fills the Usage column of the utility's "Largest" tab after the page has loaded: resolving usage
     * scans the content, so it must not slow the tab's initial load down.
     */
    public function actionAssets(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('utility:janitor');

        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$this->request->getBodyParam('assetIds', [])))));
        if (!$ids || count($ids) > 200) {
            throw new BadRequestHttpException(Craft::t('janitor', 'No assets selected.'));
        }

        // Only assets in volumes the user may view: the utility permission alone shouldn't reveal every file
        $user = Craft::$app->getUser()->getIdentity();
        $volumeIds = array_map(
            fn($volume) => $volume->id,
            array_filter(
                Craft::$app->getVolumes()->getAllVolumes(),
                fn($volume) => $user->checkPermission("viewAssets:$volume->uid"),
            ),
        );
        $visibleIds = array_map('intval', (new Query())
            ->select(['id'])
            ->from(Table::ASSETS)
            ->where(['id' => $ids, 'volumeId' => $volumeIds ?: [0]])
            ->column());

        $resolver = Janitor::getInstance()->usage;
        $used = array_flip($resolver->getUsedAssetIds($visibleIds));
        $usages = $used ? $resolver->getUsages(array_keys($used)) : [];

        $view = Craft::$app->getView();
        $cells = [];
        foreach ($visibleIds as $id) {
            $isUsed = isset($used[$id]);
            $cells[$id] = [
                'used' => $isUsed,
                'html' => $view->renderTemplate('janitor/_usageCell', [
                    'used' => $isUsed,
                    'usage' => $usages[$id] ?? null,
                ]),
            ];
        }

        return $this->asJson([
            'cells' => $cells,
            // Craft.ElementDeletionManager (relation blockers modal) exists since 5.10
            'canNativeDelete' => version_compare(Craft::$app->getVersion(), '5.10.0', '>='),
        ]);
    }
}
