<?php

namespace studioespresso\janitor\Services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Expressions\JsonExtract;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Plugins;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use studioespresso\janitor\Events\RegisterUsage;
use studioespresso\janitor\Settings;

/**
 * Works out which assets are in use, with a handful of set-based queries and without loading elements.
 *
 * A usage only counts when the element holding it is "live": not soft-deleted, not a draft or revision (unless the
 * settings say so), and, for nested elements, owned by at least one live element up the owner chain.
 */
#[Singleton]
class UsageResolver
{
    /** `{asset:123:url}` (CKEditor/Redactor), `{asset:123@1:url}` (Link field), `{asset:<uuid>}`. */
    public const REF_PATTERN = '/asset:(\d+|[0-9a-f-]{36})[:@}]/i';

    private const CHUNK = 1000;

    private const MAX_OWNER_DEPTH = 10;

    /** @var array<int, bool> element ID => whether a usage held by it counts */
    private array $live = [];

    public function __construct(
        private readonly Settings $settings,
    ) {}

    /**
     * @param  int[]|null  $limitToIds  Only check these assets (much cheaper); null checks everything.
     * @return int[]
     */
    public function getUsedAssetIds(?array $limitToIds = null): array
    {
        if ($limitToIds !== null) {
            $limitToIds = array_values(array_unique(array_map('intval', $limitToIds)));
            if (! $limitToIds) {
                return [];
            }
        }

        $used = array_fill_keys(array_keys($this->getSources($limitToIds)), true);

        $event = new RegisterUsage($limitToIds);
        event($event);
        foreach ($event->assetIds as $id) {
            $used[(int) $id] = true;
        }

        if ($limitToIds !== null) {
            $used = array_intersect_key($used, array_flip($limitToIds));
        }

        return array_keys($used);
    }

    /**
     * The live elements holding each usage found by Janitor itself (not the ones from the RegisterUsage event).
     *
     * @param  int[]|null  $limitToIds
     * @return array<int, array<int|string>> asset ID => element IDs (entries, nested entries, users, ...), or a label
     *                                       for usages outside elements, such as "SEOmatic settings"
     */
    public function getSources(?array $limitToIds = null): array
    {
        $this->live = [];
        $sources = [];
        foreach ([
            $this->relationSources($limitToIds),
            $this->referenceTagSources($limitToIds),
            $this->userPhotoSources($limitToIds),
            $this->hyperSources($limitToIds),
            $this->seoFieldsSources($limitToIds),
            $this->seomaticSources($limitToIds),
        ] as $map) {
            foreach ($map as $assetId => $elementIds) {
                $sources[$assetId] = array_merge($sources[$assetId] ?? [], $elementIds);
            }
        }
        $this->live = [];

        if ($limitToIds !== null) {
            $sources = array_intersect_key($sources, array_flip($limitToIds));
        }

        return array_map(fn (array $ids) => array_values(array_unique($ids)), $sources);
    }

    /**
     * Where each asset is used, for display: the top-level elements (an entry rather than the Matrix entry inside it).
     *
     * @param  int[]  $assetIds
     * @return array<int, array{elements: array<ElementInterface|string>, more: bool}> only the assets that are used; a string is a label
     */
    public function getUsages(array $assetIds, int $limit = 3): array
    {
        $usages = [];
        foreach ($this->getSources($assetIds) as $assetId => $sourceIds) {
            $found = [];
            $checked = 0;
            // ponytail: loads one element per source until $limit distinct roots; fine for a page of 50 assets
            foreach ($sourceIds as $sourceId) {
                if (count($found) === $limit) {
                    break;
                }
                $checked++;
                if (is_string($sourceId)) {
                    $found[$sourceId] = $sourceId;

                    continue;
                }
                $element = Elements::getElementById($sourceId, null, '*');
                $root = $element?->getRootOwner();
                if ($root && ! isset($found[$root->id])) {
                    $found[$root->id] = $root;
                }
            }
            $usages[$assetId] = ['elements' => array_values($found), 'more' => $checked < count($sourceIds)];
        }

        return $usages;
    }

    /**
     * Assets selected in a relation field (Assets fields, also inside Matrix and other nested entries).
     *
     * @param  int[]|null  $limitToIds
     * @return int[]
     */
    public function fromRelations(?array $limitToIds = null): array
    {
        $this->live = [];

        return array_keys($this->relationSources($limitToIds));
    }

    /**
     * @param  int[]|null  $limitToIds
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function relationSources(?array $limitToIds): array
    {
        $query = fn () => DB::table(Table::RELATIONS, 'r')
            ->join(Table::ASSETS.' as a', 'a.id', '=', 'r.targetId')
            ->when($limitToIds !== null, fn ($q) => $q->whereIn('r.targetId', $limitToIds));

        $sourceIds = $query()->distinct()->pluck('r.sourceId')->map(fn ($id) => (int) $id)->all();
        $live = array_flip($this->filterLive($sourceIds));

        $sources = [];
        foreach ($query()->select(['r.sourceId', 'r.targetId'])->distinct()->cursor() as $row) {
            if (isset($live[(int) $row->sourceId])) {
                $sources[(int) $row->targetId][] = (int) $row->sourceId;
            }
        }

        return $sources;
    }

    /**
     * Reference tags in field content: rich text (CKEditor, Redactor) and the native Link field.
     *
     * @param  int[]|null  $limitToIds
     * @return int[]
     */
    public function fromReferenceTags(?array $limitToIds = null): array
    {
        $this->live = [];

        return array_keys($this->referenceTagSources($limitToIds));
    }

    /**
     * @param  int[]|null  $limitToIds
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function referenceTagSources(?array $limitToIds): array
    {
        // Craft matches the ref handle case-insensitively ({ASSET:12} works), and JSON columns compare
        // case-sensitively on MySQL and PostgreSQL alike, so compare lowercased text
        $column = DB::connection()->getDriverName() === 'pgsql' ? 'LOWER(CAST(es.content AS TEXT))' : 'LOWER(CAST(es.content AS CHAR))';
        $query = DB::table(Table::ELEMENTS_SITES, 'es')
            ->select(['es.elementId'])
            ->selectRaw("$column as content");

        if ($limitToIds === null) {
            $query->whereRaw("$column like ?", ['%asset:%']);
        } else {
            // Let the database find the few rows that can mention these assets
            $query->where(function ($q) use ($column, $limitToIds) {
                foreach ($limitToIds as $id) {
                    foreach ([':', '@', '}'] as $suffix) {
                        $q->orWhereRaw("$column like ?", ["%asset:$id$suffix%"]);
                    }
                }
                foreach ($this->uidsForIds($limitToIds) as $uid) {
                    $q->orWhereRaw("$column like ?", ['%asset:'.strtolower($uid).'%']);
                }
            });
        }

        /** @var array<int, array<string, true>> $refsByElement */
        $refsByElement = [];
        foreach ($query->cursor() as $row) {
            foreach (self::extractRefs((string) $row->content) as $ref) {
                $refsByElement[(int) $row->elementId][$ref] = true;
            }
        }

        $sources = [];
        $byUid = [];
        foreach ($this->filterLive(array_keys($refsByElement)) as $elementId) {
            foreach (array_keys($refsByElement[$elementId]) as $ref) {
                if (ctype_digit((string) $ref)) {
                    $sources[(int) $ref][] = $elementId;
                } else {
                    $byUid[$ref][] = $elementId;
                }
            }
        }

        foreach (array_chunk(array_keys($byUid), self::CHUNK) as $chunk) {
            $assetIds = DB::table(Table::ELEMENTS)
                ->whereIn('uid', $chunk)
                ->where('type', Asset::class)
                ->pluck('uid', 'id');
            foreach ($assetIds as $id => $uid) {
                $sources[(int) $id] = array_merge($sources[(int) $id] ?? [], $byUid[strtolower($uid)] ?? []);
            }
        }

        return $sources;
    }

    /**
     * @param  int[]|null  $limitToIds
     * @return int[]
     */
    public function fromUserPhotos(?array $limitToIds = null): array
    {
        $this->live = [];

        return array_keys($this->userPhotoSources($limitToIds));
    }

    /**
     * @param  int[]|null  $limitToIds
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function userPhotoSources(?array $limitToIds): array
    {
        $photoByUser = DB::table(Table::USERS)
            ->whereNotNull('photoId')
            ->when($limitToIds !== null, fn ($q) => $q->whereIn('photoId', $limitToIds))
            ->pluck('photoId', 'id')
            ->all();

        $sources = [];
        foreach ($this->filterLive(array_keys($photoByUser)) as $userId) {
            $sources[(int) $photoByUser[$userId]][] = $userId;
        }

        return $sources;
    }

    /**
     * Links to assets in Hyper fields, from Hyper's own link index: `hyper_links` (Hyper 3) or `hyper_element_cache`
     * (Hyper 2). Hyper indexes live elements only, so links in drafts and revisions never count.
     *
     * @param  int[]|null  $limitToIds
     * @return int[]
     */
    public function fromHyper(?array $limitToIds = null): array
    {
        $this->live = [];

        return array_keys($this->hyperSources($limitToIds));
    }

    /**
     * @param  int[]|null  $limitToIds
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function hyperSources(?array $limitToIds): array
    {
        if (! Plugins::isPluginEnabled('hyper')) {
            return [];
        }

        if (Schema::hasTable('hyper_links')) {
            [$table, $sourceColumn] = ['hyper_links', 'ownerId'];
        } elseif (Schema::hasTable('hyper_element_cache')) {
            [$table, $sourceColumn] = ['hyper_element_cache', 'sourceId'];
        } else {
            return [];
        }

        // Hyper stores its own link class's target type; on Craft 6 that may be either asset class name
        $rows = DB::table($table)
            ->select(["$sourceColumn as sourceId", 'targetId'])
            ->whereIn('targetType', [Asset::class, 'craft\\elements\\Asset'])
            ->when($limitToIds !== null, fn ($q) => $q->whereIn('targetId', $limitToIds))
            ->get();

        $live = array_flip($this->filterLive($rows->map(fn ($row) => (int) $row->sourceId)->all()));
        $sources = [];
        foreach ($rows as $row) {
            if (isset($live[(int) $row->sourceId])) {
                $sources[(int) $row->targetId][] = (int) $row->sourceId;
            }
        }

        return $sources;
    }

    /**
     * SEO Fields: the Facebook and Twitter images of each SEO field, and the default image and organization logo
     * in the per-site defaults.
     *
     * @param  int[]|null  $limitToIds
     * @return array<int, array<int|string>>
     */
    private function seoFieldsSources(?array $limitToIds): array
    {
        if (! Plugins::isPluginEnabled('seo-fields')) {
            return [];
        }

        $sources = $this->fieldValueSources('studioespresso\\seofields\\fields\\SeoField', fn (array $value) => array_merge(
            (array) ($value['facebookImage'] ?? []),
            (array) ($value['twitterImage'] ?? []),
        ), $limitToIds);

        if (Schema::hasTable('seofields_data')) {
            foreach (DB::table('seofields_data')->pluck('defaultMeta') as $meta) {
                $meta = self::decode($meta);
                foreach (array_merge((array) ($meta['defaultImage'] ?? []), (array) ($meta['organizationLogo'] ?? [])) as $id) {
                    if (is_numeric($id)) {
                        $sources[(int) $id][] = 'SEO Fields defaults';
                    }
                }
            }
        }

        return $sources;
    }

    /**
     * SEOmatic: image IDs (SEO, Twitter, OG, identity and creator images) in SEO Settings fields and in its global
     * and section settings.
     *
     * @param  int[]|null  $limitToIds
     * @return array<int, array<int|string>>
     */
    private function seomaticSources(?array $limitToIds): array
    {
        if (! Plugins::isPluginEnabled('seomatic')) {
            return [];
        }

        $keys = ['seoImageIds', 'twitterImageIds', 'ogImageIds', 'genericImageIds'];
        $sources = $this->fieldValueSources('nystudio107\\seomatic\\fields\\SeoSettings', fn (array $value) => self::idsUnderKeys($value, $keys), $limitToIds);

        if (Schema::hasTable('seomatic_metabundles')) {
            $rows = DB::table('seomatic_metabundles')->select(['metaBundleSettings', 'metaGlobalVars', 'metaSiteVars'])->get();
            foreach ($rows as $row) {
                foreach (self::idsUnderKeys(array_map(self::decode(...), (array) $row), $keys) as $id) {
                    $sources[$id][] = 'SEOmatic settings';
                }
            }
        }

        return $sources;
    }

    /**
     * Asset IDs in the values of every instance of a field type, held by live elements.
     *
     * @param  callable(array<mixed> $value): array<mixed>  $idsIn  the asset IDs in one decoded field value
     * @param  int[]|null  $limitToIds
     * @return array<int, int[]>
     */
    private function fieldValueSources(string $fieldClass, callable $idsIn, ?array $limitToIds): array
    {
        $uids = [];
        foreach (Fields::getAllLayouts() as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                if ($field instanceof $fieldClass && isset($field->layoutElement)) {
                    $uids[$field->layoutElement->uid] = true;
                }
            }
        }

        $byElement = [];
        foreach (array_keys($uids) as $uid) {
            $value = new JsonExtract('es.content', $uid);
            $sql = $value->getValue(DB::connection()->getQueryGrammar());
            $text = DB::connection()->getDriverName() === 'pgsql' ? "CAST($sql AS TEXT)" : "CAST($sql AS CHAR)";
            $query = DB::table(Table::ELEMENTS_SITES, 'es')
                ->select(['es.elementId'])
                ->selectRaw("$sql as value")
                ->whereNotNull($value)
                // A rough prefilter (12 also matches 123): the exact IDs are checked below
                ->when($limitToIds !== null, fn ($q) => $q->where(function ($q) use ($text, $limitToIds) {
                    foreach ($limitToIds as $id) {
                        $q->orWhereRaw("$text like ?", ["%$id%"]);
                    }
                }));
            foreach ($query->cursor() as $row) {
                foreach ($idsIn(self::decode($row->value)) as $id) {
                    if (is_numeric($id)) {
                        $byElement[(int) $row->elementId][(int) $id] = true;
                    }
                }
            }
        }

        $sources = [];
        foreach ($this->filterLive(array_keys($byElement)) as $elementId) {
            foreach (array_keys($byElement[$elementId]) as $assetId) {
                $sources[$assetId][] = $elementId;
            }
        }

        return $sources;
    }

    /**
     * @param  array<mixed>  $data
     * @param  string[]  $keys
     * @return int[] the numeric values of those keys, at any depth
     */
    private static function idsUnderKeys(array $data, array $keys): array
    {
        $ids = [];
        $walk = function (array $node) use (&$walk, &$ids, $keys) {
            foreach ($node as $key => $value) {
                if (in_array($key, $keys, true)) {
                    foreach ((array) $value as $id) {
                        if (is_numeric($id)) {
                            $ids[] = (int) $id;
                        }
                    }
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($data);

        return $ids;
    }

    /**
     * JSON (sometimes encoded twice) to an array; anything else to an empty array.
     *
     * @return array<mixed>
     */
    private static function decode(mixed $value): array
    {
        while (is_string($value)) {
            $decoded = json_decode($value, true);
            if ($decoded === null || $decoded === $value) {
                return [];
            }
            $value = $decoded;
        }

        return is_array($value) ? $value : [];
    }

    /**
     * @return string[] Asset IDs and (lowercased) UIDs referenced in the text.
     */
    public static function extractRefs(string $text): array
    {
        if (! preg_match_all(self::REF_PATTERN, $text, $matches)) {
            return [];
        }

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /**
     * @param  int[]  $elementIds
     * @return int[] the elements whose usages count
     */
    private function filterLive(array $elementIds): array
    {
        $this->resolveLive($elementIds, 0);

        return array_values(array_filter(array_unique($elementIds), fn (int $id) => $this->live[$id] ?? false));
    }

    /**
     * @param  int[]  $elementIds
     */
    private function resolveLive(array $elementIds, int $depth): void
    {
        $ids = array_values(array_filter(array_unique($elementIds), fn (int $id) => ! isset($this->live[$id])));
        if (! $ids) {
            return;
        }

        if ($depth > self::MAX_OWNER_DEPTH) {
            // Never expected; count it as used, the safe side for a cleanup tool
            foreach ($ids as $id) {
                $this->live[$id] = true;
            }

            return;
        }

        $selfOk = [];
        $ownersOf = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = DB::table(Table::ELEMENTS)
                ->select(['id', 'draftId', 'revisionId', 'dateDeleted'])
                ->whereIn('id', $chunk)
                ->get();
            foreach ($rows as $row) {
                $selfOk[(int) $row->id] = $row->dateDeleted === null
                    && ($row->draftId === null || $this->settings->countDrafts)
                    && ($row->revisionId === null || $this->settings->countRevisions);
            }

            $owners = DB::table(Table::ELEMENTS_OWNERS)
                ->select(['elementId', 'ownerId'])
                ->whereIn('elementId', $chunk)
                ->get();
            foreach ($owners as $row) {
                $ownersOf[(int) $row->elementId][] = (int) $row->ownerId;
            }
        }

        $nested = [];
        foreach ($ids as $id) {
            if (! ($selfOk[$id] ?? false)) {
                // Deleted (or missing), or a draft/revision that doesn't count
                $this->live[$id] = false;
            } elseif (! isset($ownersOf[$id])) {
                $this->live[$id] = true;
            } else {
                $nested[] = $id;
            }
        }

        if (! $nested) {
            return;
        }

        // A nested element counts when any of its owners does (a draft can share its canonical's nested entries)
        $this->resolveLive(array_merge(...array_map(fn (int $id) => $ownersOf[$id], $nested)), $depth + 1);
        foreach ($nested as $id) {
            $this->live[$id] = false;
            foreach ($ownersOf[$id] as $ownerId) {
                if ($this->live[$ownerId] ?? false) {
                    $this->live[$id] = true;
                    break;
                }
            }
        }
    }

    /**
     * @param  int[]  $ids
     * @return string[]
     */
    private function uidsForIds(array $ids): array
    {
        $uids = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($uids, ...DB::table(Table::ELEMENTS)->whereIn('id', $chunk)->pluck('uid')->all());
        }

        return $uids;
    }
}
