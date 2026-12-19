<?php

namespace studioespresso\janitor;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Events\ElementEditorPayloadResolving;
use CraftCms\Cms\Plugin\Plugin;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Data\Permission;
use Illuminate\Support\Facades\Event;
use studioespresso\janitor\Console\Commands\ScanCommand;
use studioespresso\janitor\Console\Commands\TrashCommand;
use studioespresso\janitor\Console\Commands\UnusedCommand;
use studioespresso\janitor\Utilities\JanitorUtility;

use function CraftCms\Cms\t;

/**
 * Lists unused and large assets in a CP utility, and moves the ones you pick to Craft's trash.
 *
 * @method Settings getSettings()
 */
class Janitor extends Plugin
{
    public const PERMISSION_TRASH = 'janitor-trashAssets';

    public string $schemaVersion = '1.0.0';

    protected array $utilities = [JanitorUtility::class];

    protected array $commands = [ScanCommand::class, UnusedCommand::class, TrashCommand::class];

    /** The utility page and the asset editor's "Used in" panel (resources/js, built to public/build). */
    protected array $vite = [
        'input' => ['resources/js/janitor.js'],
        'publicDirectory' => 'public',
        'buildDirectory' => 'build',
    ];

    public function register(): void
    {
        parent::register();

        // Here rather than in boot(): Craft loads the plugin's routes before boot() runs
        $this->app->singleton(Settings::class, fn () => $this->getSettings());
    }

    public function boot(): void
    {
        // The asset editor's "Used in" panel finds its data URL in the editor payload, and looks it up after the
        // page has loaded, so it never slows the edit page down
        Event::listen(function (ElementEditorPayloadResolving $event) {
            if ($event->element instanceof Asset && $event->element->id) {
                $event->data['janitor'] = [
                    'usageUrl' => Url::cpUrl("janitor/usage/{$event->element->id}"),
                ];
            }
        });
    }

    protected static function createSettings(): ?PluginSettings
    {
        return new Settings;
    }

    protected function getPermissions(): array
    {
        return [
            new Permission(self::PERMISSION_TRASH, t('Move assets to the trash', category: 'janitor')),
        ];
    }
}
