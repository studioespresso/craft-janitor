<?php

namespace studioespresso\janitor\tests\unit;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\Plugin as Commerce;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\fields\Link;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fs\Local;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Volume;
use DateTime;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\CampaignElement;
use putyourlightson\campaign\models\CampaignTypeModel;
use studioespresso\janitor\controllers\UsageController;
use studioespresso\janitor\Janitor;
use studioespresso\janitor\utilities\JanitorUtility;
use studioespresso\seofields\fields\SeoField;
use verbb\hyper\fields\HyperField;
use verbb\hyper\links\Asset as HyperAssetLink;

/**
 * The verification checklist from the spec, against a real (test) database.
 */
class UsageTest extends Unit
{
    private Section $section;
    private Volume $files;

    protected function _before(): void
    {
        $settings = Janitor::getInstance()->getSettings();
        $settings->countDrafts = false;
        $settings->countRevisions = false;
        $settings->excludeVolumes = ['excluded'];
        $settings->excludeFolders = ['logos'];
        $settings->minAgeDays = 7;

        // Files outlive the test transaction; leftovers would make Craft rename new uploads
        \craft\helpers\FileHelper::removeDirectory(Craft::getAlias('@storage/janitor-test'));
        $this->files = $this->volume('files');
        $this->volume('excluded');

        $images = $this->field(new AssetsField(['name' => 'Images', 'handle' => 'images']));
        $body = $this->field(new PlainText(['name' => 'Body', 'handle' => 'body']));
        $link = $this->field(new Link(['name' => 'Link', 'handle' => 'cta', 'types' => ['asset', 'url']]));

        $hyper = $this->field(new HyperField(['name' => 'Hyper', 'handle' => 'hyper']));
        $seo = $this->field(new SeoField(['name' => 'SEO', 'handle' => 'seo']));

        $blockType = $this->entryType('block', [$images]);
        $blocks = $this->field(new Matrix(['name' => 'Blocks', 'handle' => 'blocks', 'entryTypes' => [$blockType]]));
        $pageType = $this->entryType('page', [$images, $body, $link, $blocks, $hyper, $seo]);

        $section = new Section([
            'name' => 'Pages',
            'handle' => 'pages',
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings(['siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'hasUrls' => false])],
        ]);
        $section->setEntryTypes([$pageType]);
        $this->assertTrue(Craft::$app->getEntries()->saveSection($section), implode(', ', $section->getFirstErrors()));
        $this->section = $section;
    }

    public function testChecklist(): void
    {
        $scan = Janitor::getInstance()->scan;
        $elements = Craft::$app->getElements();

        $field = $this->asset('field.jpg');
        $this->entry(['images' => [$field->id]]);

        $nested = $this->asset('nested.jpg');
        $nestedOwner = $this->entry(['blocks' => [
            'sortOrder' => ['new1'],
            'entries' => ['new1' => ['type' => 'block', 'fields' => ['images' => [$nested->id]]]],
        ]]);

        $draftOnly = $this->asset('draft.jpg');
        $draft = Craft::$app->getDrafts()->createDraft($this->entry([]), null, 'Draft');
        $draft->setFieldValue('images', [$draftOnly->id]);
        $this->assertTrue($elements->saveElement($draft));

        $revisionOnly = $this->asset('revision.jpg');
        $revised = $this->entry(['images' => [$revisionOnly->id]]);
        Craft::$app->getRevisions()->createRevision($revised);
        $revised->setFieldValue('images', []);
        $this->assertTrue($elements->saveElement($revised));

        $richText = $this->asset('richtext.jpg');
        $byUid = $this->asset('uid.jpg');
        $this->entry(['body' => "<p><img src=\"{asset:{$richText->id}:url}\"><a href=\"{asset:{$byUid->uid}:url}\">x</a></p>"]);

        // Craft lowercases the ref handle, so this is a valid tag; JSON content compares case-sensitively
        $upperRef = $this->asset('upper-ref.jpg');
        $this->entry(['body' => "{ASSET:{$upperRef->id}:url}"]);

        $linked = $this->asset('link.pdf');
        $this->entry(['cta' => ['type' => 'asset', 'value' => $linked->id]]);

        $photo = $this->asset('photo.jpg');
        $user = new User(['username' => 'janitor', 'email' => 'janitor@example.com']);
        $this->assertTrue($elements->saveElement($user, false));
        Db::update(Table::USERS, ['photoId' => $photo->id], ['id' => $user->id]);

        $trashedOwner = $this->asset('trashed-owner.jpg');
        $elements->deleteElement($this->entry(['images' => [$trashedOwner->id]]));

        $unused = $this->asset('unused.jpg');
        $nearMiss = $this->asset('near-miss.jpg');
        // Only asset 1{id} is referenced, which must not count for {id}
        $this->entry(['body' => "{asset:{$nearMiss->id}0:url}"]);
        $today = $this->asset('today.jpg', 0);
        $excludedVolume = $this->asset('excluded.jpg', 30, Craft::$app->getVolumes()->getVolumeByHandle('excluded'));
        $logoFolder = Craft::$app->getAssets()->ensureFolderByFullPathAndVolume('logos/2020', $this->files);
        $excludedFolder = $this->asset('logo.jpg', 30, null, $logoFolder->id);

        $scan->run();
        $listed = array_map('intval', $scan->unusedQuery()->select(['a.id'])->column());

        foreach ([
            'asset field' => $field,
            'nested Matrix entry' => $nested,
            'rich text ref' => $richText,
            'rich text UID ref' => $byUid,
            'uppercase ref tag' => $upperRef,
            'Link field' => $linked,
            'user photo' => $photo,
            'uploaded today' => $today,
            'excluded volume' => $excludedVolume,
            'excluded folder' => $excludedFolder,
        ] as $case => $asset) {
            $this->assertNotContains($asset->id, $listed, "$case should not be listed");
        }
        foreach ([
            'draft only' => $draftOnly,
            'revision only' => $revisionOnly,
            'trashed owner' => $trashedOwner,
            'unused' => $unused,
            'near-miss ref' => $nearMiss,
        ] as $case => $asset) {
            $this->assertContains($asset->id, $listed, "$case should be listed");
        }

        // The page-scoped lookup (Largest tab, trash re-check) agrees with the full scan
        $all = array_map(fn(Asset $a) => $a->id, [$field, $nested, $draftOnly, $revisionOnly, $richText, $byUid, $upperRef, $linked, $photo, $trashedOwner, $unused, $nearMiss]);
        $usage = Janitor::getInstance()->usage;
        $full = array_intersect($usage->getUsedAssetIds(), $all);
        $scoped = $usage->getUsedAssetIds($all);
        sort($full);
        sort($scoped);
        $this->assertSame(array_values($full), $scoped);

        // "Where used" shows the entry, not the Matrix entry inside it
        $usages = $usage->getUsages([$nested->id, $unused->id]);
        $this->assertSame([$nestedOwner->id], array_map(fn($e) => $e->id, $usages[$nested->id]['elements']));
        $this->assertArrayNotHasKey($unused->id, $usages);

        Janitor::getInstance()->getSettings()->countDrafts = true;
        $this->assertContains($draftOnly->id, $usage->getUsedAssetIds([$draftOnly->id]), 'countDrafts');
        Janitor::getInstance()->getSettings()->countRevisions = true;
        $this->assertContains($revisionOnly->id, $usage->getUsedAssetIds([$revisionOnly->id]), 'countRevisions');
        Janitor::getInstance()->getSettings()->countDrafts = false;
        Janitor::getInstance()->getSettings()->countRevisions = false;

        // The totals only count the volumes passed in (the ones the user may view)
        $this->assertSame($scan->getSummary()['count'], $scan->getSummary([$this->files->id])['count']);
        $this->assertSame(0, $scan->getSummary([0])['count']);

        // Trash never touches what the settings exclude, nor IDs that aren't live assets (a crafted request)
        $result = $scan->trash([$today->id, $excludedVolume->id, $excludedFolder->id, 999999]);
        $this->assertSame([], $result['trashed']);
        $this->assertEqualsCanonicalizing([$today->id, $excludedVolume->id, $excludedFolder->id, 999999], $result['skippedExcluded']);
        foreach ([$today, $excludedVolume, $excludedFolder] as $asset) {
            $this->assertNotNull(Asset::find()->id($asset->id)->one(), "$asset->filename was trashed");
        }

        // Trash: soft delete (Craft deletes the file), skips assets that became used
        $this->assertTrue($unused->getVolume()->fileExists($unused->getPath()));
        $result = $scan->trash([$unused->id, $field->id]);
        $this->assertSame([$unused->id], $result['trashed']);
        $this->assertSame([$field->id], $result['skippedUsed']);
        $this->assertNull(Asset::find()->id($unused->id)->one());
        $trashed = Asset::find()->id($unused->id)->trashed()->one();
        $this->assertNotNull($trashed);
        $this->assertNotContains($unused->id, array_map('intval', $scan->unusedQuery()->select(['a.id'])->column()));
        // The file is gone right away, so Craft refuses to restore the asset
        $this->assertFalse($trashed->keptFile);
        $this->assertFalse($trashed->getVolume()->fileExists($trashed->getPath()));
        $this->assertFalse($elements->restoreElement($trashed));
    }

    public function testHyperLinks(): void
    {
        $usage = Janitor::getInstance()->usage;
        $linked = $this->asset('hyper.pdf');
        $draftOnly = $this->asset('hyper-draft.pdf');
        $trashedOwner = $this->asset('hyper-trashed.pdf');

        $this->entry(['hyper' => [$this->hyperLink($linked)]]);
        $draft = Craft::$app->getDrafts()->createDraft($this->entry([]), null, 'Draft');
        $draft->setFieldValue('hyper', [$this->hyperLink($draftOnly)]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $owner = $this->entry(['hyper' => [$this->hyperLink($trashedOwner)]]);

        $indexed = (new \craft\db\Query())->from('{{%hyper_links}}')->select('targetId')->column();
        $this->assertContains($linked->id, array_map('intval', $indexed), 'Hyper indexed the link');

        Craft::$app->getElements()->deleteElement($owner);
        $ids = [$linked->id, $draftOnly->id, $trashedOwner->id];
        $this->assertSame([$linked->id], $usage->fromHyper($ids));
        $this->assertSame([$linked->id], $usage->getUsedAssetIds($ids));
        $this->assertContains($linked->id, $usage->getUsedAssetIds(), 'full scan');
    }

    public function testSeoFields(): void
    {
        $usage = Janitor::getInstance()->usage;
        $facebook = $this->asset('seo-facebook.jpg');
        $twitter = $this->asset('seo-twitter.jpg');
        $trashed = $this->asset('seo-trashed.jpg');
        $default = $this->asset('seo-default.jpg');
        $unused = $this->asset('seo-unused.jpg');

        $page = $this->entry(['seo' => ['facebookImage' => [$facebook->id], 'twitterImage' => [(string)$twitter->id]]]);
        Craft::$app->getElements()->deleteElement($this->entry(['seo' => ['facebookImage' => [$trashed->id]]]));
        Db::update('{{%seofields_data}}', ['defaultMeta' => json_encode(['defaultImage' => [$default->id]])], ['siteId' => Craft::$app->getSites()->getPrimarySite()->id]);

        $ids = [$facebook->id, $twitter->id, $trashed->id, $default->id, $unused->id];
        $used = $usage->getUsedAssetIds($ids);
        sort($used);
        $this->assertSame([$facebook->id, $twitter->id, $default->id], $used);

        $usages = $usage->getUsages([$facebook->id, $default->id]);
        $this->assertSame($page->id, $usages[$facebook->id]['elements'][0]->id);
        $this->assertSame(['SEO Fields defaults'], $usages[$default->id]['elements']);
    }

    public function testCommerceProductsAndVariants(): void
    {
        $usage = Janitor::getInstance()->usage;
        $productImage = $this->asset('product.jpg');
        $variantImage = $this->asset('variant.jpg');

        $type = new ProductType(['name' => 'Clothing', 'handle' => 'clothing', 'skuFormat' => '{product.slug}']);
        $type->setSiteSettings([Craft::$app->getSites()->getPrimarySite()->id => new ProductTypeSite([
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'hasUrls' => false,
        ])]);
        $type->getBehavior('productFieldLayout')->setFieldLayout($this->layout(Product::class));
        $type->getBehavior('variantFieldLayout')->setFieldLayout($this->layout(Variant::class));
        $this->assertTrue(Commerce::getInstance()->getProductTypes()->saveProductType($type), implode(', ', $type->getFirstErrors()));

        $product = new Product(['typeId' => $type->id, 'title' => 'Shirt']);
        $product->setFieldValue('images', [$productImage->id]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($product), implode(', ', $product->getFirstErrors()));

        $variant = new Variant(['title' => 'Shirt S', 'sku' => 'shirt-1', 'basePrice' => 10]);
        $variant->setPrimaryOwner($product);
        $variant->setOwner($product);
        $variant->setFieldValue('images', [$variantImage->id]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($variant), implode(', ', $variant->getFirstErrors()));
        $usages = $usage->getUsages([$productImage->id, $variantImage->id]);
        $this->assertSame([$product->id], array_map(fn($e) => $e->id, $usages[$productImage->id]['elements']));
        $this->assertSame([$product->id], array_map(fn($e) => $e->id, $usages[$variantImage->id]['elements']), 'a variant points to its product');

        Craft::$app->getElements()->deleteElement($product);
        $this->assertSame([], $usage->getUsedAssetIds([$productImage->id, $variantImage->id]), 'a trashed product uses nothing');
    }

    public function testCampaigns(): void
    {
        $usage = Janitor::getInstance()->usage;
        $image = $this->asset('campaign.jpg');

        $type = new CampaignTypeModel([
            'name' => 'Newsletter',
            'handle' => 'newsletter',
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'htmlTemplate' => '_campaign',
            'plaintextTemplate' => '_campaign',
        ]);
        $type->setFieldLayout($this->layout(CampaignElement::class));
        $this->assertTrue(Campaign::$plugin->campaignTypes->saveCampaignType($type), implode(', ', $type->getFirstErrors()));

        $campaign = new CampaignElement(['campaignTypeId' => $type->id, 'title' => 'December']);
        $campaign->setFieldValue('images', [$image->id]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($campaign), implode(', ', $campaign->getFirstErrors()));

        $usages = $usage->getUsages([$image->id]);
        $this->assertSame([$campaign->id], array_map(fn($e) => $e->id, $usages[$image->id]['elements']));
    }

    public function testSeomaticImageIdsAtAnyDepth(): void
    {
        // SEOmatic isn't a dev dependency: check the parsing on a value shaped like its field and meta bundles
        $value = json_encode(json_encode([
            'metaBundleSettings' => ['seoImageIds' => ['12'], 'twitterImageIds' => [], 'ogImageIds' => [13], 'seoImageSource' => 'fromAsset'],
            'metaSiteVars' => ['identity' => ['genericImageIds' => [14]], 'creator' => ['genericImageIds' => null]],
            'metaGlobalVars' => ['seoTitle' => 'Not an ID: 15'],
        ]));
        $ids = (fn() => self::idsUnderKeys(self::decode($value), ['seoImageIds', 'twitterImageIds', 'ogImageIds', 'genericImageIds']))
            ->call(Janitor::getInstance()->usage);
        $this->assertSame([12, 13, 14], $ids);
    }

    private function hyperLink(Asset $asset): HyperAssetLink
    {
        $link = new HyperAssetLink();
        $link->linkValue = [$asset->id];

        return $link;
    }

    public function testUtilityRenders(): void
    {
        $used = $this->asset('used-in-page.jpg');
        $this->entry(['images' => [$used->id]]);
        $this->asset('lonely.jpg');
        Janitor::getInstance()->scan->run();

        $admin = new User(['username' => 'admin', 'email' => 'admin@example.com', 'admin' => true]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($admin, false));
        Craft::$app->getUser()->setIdentity($admin);
        Craft::$app->getView()->setTemplateMode(\craft\web\View::TEMPLATE_MODE_CP);

        Craft::$app->getRequest()->setQueryParams([]);
        $html = JanitorUtility::contentHtml();
        $this->assertStringContainsString('lonely.jpg', $html);
        $this->assertStringNotContainsString('used-in-page.jpg', $html);
        $this->assertStringContainsString('name="assetIds[]"', $html);

        Craft::$app->getRequest()->setQueryParams(['tab' => 'largest', 'sort' => 'filename', 'dir' => 'asc', 'kind' => 'image', 'olderThan' => '1']);
        $html = JanitorUtility::contentHtml();
        $this->assertStringContainsString('used-in-page.jpg', $html);
        $this->assertMatchesRegularExpression('/lonely\.jpg.*?Unused/s', $html);
        $this->assertMatchesRegularExpression('/used-in-page\.jpg.*?>Used</s', $html);
        // Used ones too: they go through Craft's deletion modal
        $this->assertStringContainsString('name="assetIds[]" value="' . $used->id . '"', $html);

        // Without view access to the volume, the utility lists none of its assets
        $editor = new User(['username' => 'editor', 'email' => 'editor@example.com']);
        $this->assertTrue(Craft::$app->getElements()->saveElement($editor, false));
        Craft::$app->getUserPermissions()->saveUserPermissions($editor->id, ['utility:janitor']);
        Craft::$app->getUser()->setIdentity($editor);
        Craft::$app->getRequest()->setQueryParams(['tab' => 'largest']);
        $this->assertStringNotContainsString('lonely.jpg', JanitorUtility::contentHtml());
        Craft::$app->getUser()->setIdentity($admin);

        Craft::$app->getRequest()->setIsCpRequest(true);
        $this->assertStringContainsString('data-janitor-usage="' . $used->id . '"', $used->getSidebarHtml(false));
        $usageHtml = fn(Asset $asset) => (new UsageController('usage', Janitor::getInstance()))->actionAsset($asset->id)->data['html'];
        $this->assertStringContainsString('· entry', $usageHtml($used));
        $this->assertStringContainsString('Not used anywhere.', $usageHtml(Asset::find()->filename('lonely.jpg')->one()));
    }

    private function volume(string $handle): Volume
    {
        $fs = new Local(['name' => $handle, 'handle' => $handle . 'Fs', 'path' => '@storage/janitor-test/' . $handle]);
        $this->assertTrue(Craft::$app->getFs()->saveFilesystem($fs));
        $volume = new Volume(['name' => $handle, 'handle' => $handle, 'fsHandle' => $fs->handle]);
        $this->assertTrue(Craft::$app->getVolumes()->saveVolume($volume), implode(', ', $volume->getFirstErrors()));

        return $volume;
    }

    private function field($field)
    {
        $this->assertTrue(Craft::$app->getFields()->saveField($field), implode(', ', $field->getFirstErrors()));

        return $field;
    }

    /**
     * A layout with the Images field, for another plugin's element type.
     */
    private function layout(string $elementType): FieldLayout
    {
        $layout = new FieldLayout(['type' => $elementType]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([new CustomField(Craft::$app->getFields()->getFieldByHandle('images'))]);
        $layout->setTabs([$tab]);

        return $layout;
    }

    private function entryType(string $handle, array $fields): EntryType
    {
        $layout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements(array_map(fn($field) => new CustomField($field), $fields));
        $layout->setTabs([$tab]);

        $entryType = new EntryType(['name' => $handle, 'handle' => $handle]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), implode(', ', $entryType->getFirstErrors()));

        return $entryType;
    }

    private function asset(string $filename, int $ageDays = 30, ?Volume $volume = null, ?int $folderId = null): Asset
    {
        $volume ??= $this->files;
        $path = tempnam(sys_get_temp_dir(), 'janitor');
        file_put_contents($path, str_repeat('x', 1000));

        $asset = new Asset();
        $asset->tempFilePath = $path;
        $asset->filename = $filename;
        $asset->volumeId = $volume->id;
        $asset->newFolderId = $folderId ?? Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id;
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);
        $this->assertTrue(Craft::$app->getElements()->saveElement($asset), implode(', ', $asset->getFirstErrors()));

        if ($ageDays) {
            Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime("-$ageDays days"))], ['id' => $asset->id]);
        }

        return $asset;
    }

    private function entry(array $fields): Entry
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->section->getEntryTypes()[0]->id,
            'title' => 'Test',
        ]);
        $entry->setFieldValues($fields);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        return $entry;
    }
}
