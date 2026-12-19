<?php

namespace studioespresso\janitor\Http\Controllers;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use studioespresso\janitor\Services\UsageResolver;

use function CraftCms\Cms\t;

/**
 * Fills the "Used in" panel of the asset editor, after the edit page has loaded.
 */
class UsageController
{
    public function __invoke(int $assetId, UsageResolver $resolver): JsonResponse
    {
        $asset = Asset::find()->id($assetId)->status(null)->one();
        abort_if(! $asset, 404, t('Asset not found.', category: 'janitor'));
        abort_unless(Gate::check('view', $asset), 403, t('You may not view this asset.', category: 'janitor'));

        $usage = $resolver->getUsages([$asset->id], 10)[$asset->id] ?? null;

        return new JsonResponse([
            'used' => $usage !== null || $resolver->getUsedAssetIds([$asset->id]),
            'items' => $usage ? self::items($usage['elements']) : [],
            'more' => $usage['more'] ?? false,
        ]);
    }

    /**
     * Where an asset is used, for display. Elements the user can't view keep their title hidden.
     *
     * @param  array<ElementInterface|string>  $elements
     * @return list<array{label: string, type: string|null, url: string|null}>
     */
    public static function items(array $elements): array
    {
        return array_map(fn ($element) => match (true) {
            is_string($element) => ['label' => t($element, category: 'janitor'), 'type' => null, 'url' => null],
            ! Gate::check('view', $element) => ['label' => t('An element you can’t view', category: 'janitor'), 'type' => $element::lowerDisplayName(), 'url' => null],
            default => ['label' => $element->getUiLabel(), 'type' => $element::lowerDisplayName(), 'url' => $element->getCpEditUrl()],
        }, $elements);
    }
}
