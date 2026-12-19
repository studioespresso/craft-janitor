<?php

namespace studioespresso\janitor\tests\Unit;

use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use studioespresso\janitor\Settings;

class SettingsTest extends TestCase
{
    #[DataProvider('folders')]
    public function test_folder_exclusion(array $patterns, string $volume, ?string $path, bool $expected): void
    {
        $settings = new Settings;
        $settings->excludeFolders = $patterns;

        $this->assertSame($expected, $settings->isFolderExcluded($volume, $path));
    }

    public static function folders(): array
    {
        return [
            'no patterns' => [[], 'images', 'logos', false],
            'root folder is never excluded' => [['*'], 'images', '', false],
            'exact folder' => [['logos'], 'images', 'logos/', true],
            'subfolder of a match' => [['logos'], 'images', 'logos/2020/', true],
            'other folder' => [['logos'], 'images', 'photos/', false],
            'glob' => [['uploads/tmp-*'], 'files', 'uploads/tmp-123/', true],
            'glob does not match the parent' => [['uploads/tmp-*'], 'files', 'uploads/', false],
            'volume prefix, same volume' => [['images:email'], 'images', 'email/', true],
            'volume prefix, other volume' => [['images:email'], 'files', 'email/', false],
            'slashes around the pattern' => [['/logos/'], 'images', 'logos', true],
        ];
    }
}
