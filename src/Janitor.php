<?php

namespace studioespresso\janitor;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin;
use craft\elements\Asset;
use craft\events\DefineHtmlEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\UserPermissions;
use craft\services\Utilities;
use studioespresso\janitor\models\Settings;
use studioespresso\janitor\services\Scan;
use studioespresso\janitor\services\UsageResolver;
use studioespresso\janitor\utilities\JanitorUtility;
use yii\base\Event;

/**
 * Lists unused and large assets in a CP utility, and moves the ones you pick to Craft's trash.
 *
 * @property-read Scan $scan
 * @property-read UsageResolver $usage
 * @method Settings getSettings()
 */
class Janitor extends Plugin
{
    public const PERMISSION_TRASH = 'janitor-trashAssets';

    public string $schemaVersion = '1.0.0';

    public static function config(): array
    {
        return [
            'components' => [
                'scan' => Scan::class,
                'usage' => UsageResolver::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, function(RegisterComponentTypesEvent $e) {
            $e->types[] = JanitorUtility::class;
        });

        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $e) {
            $e->permissions[] = [
                'heading' => Craft::t('janitor', 'Janitor'),
                'permissions' => [
                    self::PERMISSION_TRASH => ['label' => Craft::t('janitor', 'Move assets to the trash')],
                ],
            ];
        });

        Event::on(Asset::class, Element::EVENT_DEFINE_SIDEBAR_HTML, function(DefineHtmlEvent $e) {
            /** @var Asset $asset */
            $asset = $e->sender;
            if (!$asset->id || !Craft::$app->getRequest()->getIsCpRequest()) {
                return;
            }
            // The lookup runs in janitor/usage/asset after the page has loaded, so it never slows the edit page down
            $view = Craft::$app->getView();
            $view->registerTranslations('janitor', ['Couldn’t look up where this asset is used.']);
            $e->html .= $view->renderTemplate('janitor/_sidebar', ['assetId' => $asset->id]);
        });
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }
}
