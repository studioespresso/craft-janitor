<?php

namespace studioespresso\janitor\Events;

/**
 * Lets projects and plugins mark assets as used, e.g. assets referenced in plugin settings.
 *
 * ```php
 * Event::listen(function (RegisterUsage $event) {
 *     $event->assetIds[] = 123;
 * });
 * ```
 */
class RegisterUsage
{
    /**
     * @param  int[]|null  $limitToIds  When set, only these asset IDs are being checked; listeners may use it to narrow their queries.
     * @param  int[]  $assetIds  Asset IDs to mark as used. Extra IDs outside `$limitToIds` are ignored.
     */
    public function __construct(
        public readonly ?array $limitToIds = null,
        public array $assetIds = [],
    ) {}
}
