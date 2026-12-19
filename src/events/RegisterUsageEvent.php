<?php

namespace studioespresso\janitor\events;

use yii\base\Event;

/**
 * Lets projects and plugins mark assets as used, e.g. assets referenced in plugin settings.
 *
 * ```php
 * Event::on(UsageResolver::class, UsageResolver::EVENT_REGISTER_USAGE, function(RegisterUsageEvent $e) {
 *     $e->assetIds[] = 123;
 * });
 * ```
 */
class RegisterUsageEvent extends Event
{
    /**
     * @var int[] Asset IDs to mark as used. Extra IDs outside `$limitToIds` are ignored.
     */
    public array $assetIds = [];

    /**
     * @var int[]|null When set, only these asset IDs are being checked; handlers may use it to narrow their queries.
     */
    public ?array $limitToIds = null;
}
