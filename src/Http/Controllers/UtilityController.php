<?php

namespace studioespresso\janitor\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use studioespresso\janitor\Services\Scan;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * The Janitor utility's actions. Routed in routes/cp.php, behind the utility permission.
 */
class UtilityController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly Scan $scan,
    ) {}

    public function scan(): Response
    {
        $this->scan->queue();

        return $this->asSuccess(t('Scan queued.', category: 'janitor'));
    }

    /**
     * Polled by the utility while a scan is queued: it reloads once the scan time changes.
     */
    public function status(): JsonResponse
    {
        return new JsonResponse([
            'time' => $this->scan->getSummary()['time'],
            'job' => $this->scan->getQueuedScan(),
        ]);
    }

    public function trash(Request $request): Response
    {
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('ids', []))));
        if (! $ids) {
            return $this->asFailure(t('No assets selected.', category: 'janitor'));
        }

        $result = $this->scan->trash($ids, currentUser());

        $message = t('Moved {count, plural, =1{# asset} other{# assets}} to the trash.', ['count' => count($result['trashed'])], 'janitor');
        if ($result['skippedExcluded']) {
            $message .= ' '.t('{count, number} skipped: excluded by the Janitor settings.', ['count' => count($result['skippedExcluded'])], 'janitor');
        }
        if ($result['skippedUsed']) {
            $message .= ' '.t('{count, number} skipped: in use since the last scan.', ['count' => count($result['skippedUsed'])], 'janitor');
        }
        if ($result['skippedPermission']) {
            $message .= ' '.t('{count, number} skipped: you may not delete them.', ['count' => count($result['skippedPermission'])], 'janitor');
        }
        if ($result['failed']) {
            $message .= ' '.t('{count, number} could not be deleted.', ['count' => count($result['failed'])], 'janitor');
        }

        return $result['trashed'] ? $this->asSuccess($message) : $this->asFailure($message);
    }
}
