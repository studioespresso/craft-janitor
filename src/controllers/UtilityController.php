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

        return $this->asSuccess('Scan queued.');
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
            return $this->asFailure('No assets selected.');
        }

        $result = Janitor::getInstance()->scan->trash($ids, Craft::$app->getUser()->getIdentity());

        $message = sprintf('Moved %d asset(s) to the trash.', count($result['trashed']));
        if ($result['skippedUsed']) {
            $message .= sprintf(' %d skipped: in use since the last scan.', count($result['skippedUsed']));
        }
        if ($result['skippedPermission']) {
            $message .= sprintf(' %d skipped: you may not delete them.', count($result['skippedPermission']));
        }
        if ($result['failed']) {
            $message .= sprintf(' %d could not be deleted.', count($result['failed']));
        }

        return $result['trashed'] ? $this->asSuccess($message) : $this->asFailure($message);
    }
}
