<?php

namespace studioespresso\janitor\controllers;

use Craft;
use craft\elements\Asset;
use craft\web\Controller;
use studioespresso\janitor\Janitor;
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
}
