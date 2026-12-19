<?php

namespace studioespresso\janitor\controllers;

use Craft;
use craft\web\Controller;
use studioespresso\janitor\Janitor;
use studioespresso\janitor\jobs\ScanJob;
use yii\web\Response;

class UtilityController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requirePostRequest();
        $this->requireCpRequest();
        $this->requirePermission('utility:janitor');

        return parent::beforeAction($action);
    }

    public function actionScan(): Response
    {
        Craft::$app->getQueue()->push(new ScanJob());

        return $this->asSuccess(Craft::t('janitor', 'Scan queued.'));
    }

    /**
     * Polled by the utility while a scan is queued: it reloads once the scan time changes.
     */
    public function actionStatus(): Response
    {
        $scan = Janitor::getInstance()->scan;

        return $this->asJson([
            'time' => $scan->getSummary()['time'],
            'job' => $scan->getQueuedScan(),
        ]);
    }

    public function actionTrash(): Response
    {
        $this->requirePermission(Janitor::PERMISSION_TRASH);

        $ids = array_filter(array_map('intval', (array)$this->request->getBodyParam('assetIds', [])));
        if (!$ids) {
            return $this->asFailure(Craft::t('janitor', 'No assets selected.'));
        }

        $result = Janitor::getInstance()->scan->trash($ids, Craft::$app->getUser()->getIdentity());

        $message = Craft::t('janitor', 'Moved {count, plural, =1{# asset} other{# assets}} to the trash.', ['count' => count($result['trashed'])]);
        if ($result['skippedExcluded']) {
            $message .= ' ' . Craft::t('janitor', '{count, number} skipped: excluded by the Janitor settings.', ['count' => count($result['skippedExcluded'])]);
        }
        if ($result['skippedUsed']) {
            $message .= ' ' . Craft::t('janitor', '{count, number} skipped: in use since the last scan.', ['count' => count($result['skippedUsed'])]);
        }
        if ($result['skippedPermission']) {
            $message .= ' ' . Craft::t('janitor', '{count, number} skipped: you may not delete them.', ['count' => count($result['skippedPermission'])]);
        }
        if ($result['failed']) {
            $message .= ' ' . Craft::t('janitor', '{count, number} could not be deleted.', ['count' => count($result['failed'])]);
        }

        return $result['trashed'] ? $this->asSuccess($message) : $this->asFailure($message);
    }
}
