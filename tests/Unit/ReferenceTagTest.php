<?php

namespace studioespresso\janitor\tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use studioespresso\janitor\Services\UsageResolver;

class ReferenceTagTest extends TestCase
{
    private const UID = '6f1f0a52-3b1c-4a8e-9d0e-2b7c1f8e4a10';

    #[DataProvider('fixtures')]
    public function test_extract_refs(string $content, array $expected): void
    {
        $refs = UsageResolver::extractRefs($content);
        sort($refs);
        sort($expected);
        $this->assertSame($expected, $refs);
    }

    public static function fixtures(): array
    {
        return [
            'CKEditor image' => ['<figure><img src="{asset:123:url}" alt=""></figure>', ['123']],
            'CKEditor link with transform' => ['<a href="{asset:45:url:thumb}">file</a>', ['45']],
            'plain ref tag' => ['see {asset:9}', ['9']],
            'Link field JSON' => ['{"7c2b":{"value":"{asset:321@1:url}","type":"asset"}}', ['321']],
            'UUID ref' => ['<img src="{asset:'.self::UID.':url}">', [self::UID]],
            'uppercase UUID is normalised' => ['{asset:'.strtoupper(self::UID).'}', [self::UID]],
            'several, deduplicated' => ['{asset:1:url} {asset:1:url} {asset:22@2:url}', ['1', '22']],
            'asset:12 is not asset:123' => ['{asset:123:url}', ['123']],
            'no terminator is no ref' => ['asset:12 and asset:abc', []],
            'entry refs are ignored' => ['{entry:5:url} {asset:6:url}', ['6']],
            'too-short UUID-ish string' => ['{asset:6f1f0a52-3b1c:url}', []],
            'nothing' => ['<p>Hello</p>', []],
        ];
    }
}
