<?php

namespace studioespresso\janitor\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\helpers\Db;
use studioespresso\janitor\events\RegisterUsageEvent;
use studioespresso\janitor\Janitor;
use yii\db\Expression;

/**
 * Works out which assets are in use, with a handful of set-based queries and without loading elements.
 *
 * A usage only counts when the element holding it is "live": not soft-deleted, not a draft or revision (unless the
 * settings say so), and, for nested elements, owned by at least one live element up the owner chain.
 */
class UsageResolver extends Component
{
    public const EVENT_REGISTER_USAGE = 'registerUsage';

    /** `{asset:123:url}` (CKEditor/Redactor), `{asset:123@1:url}` (Link field), `{asset:<uuid>}`. */
    public const REF_PATTERN = '/asset:(\d+|[0-9a-f-]{36})[:@}]/i';

    private const CHUNK = 1000;
    private const MAX_OWNER_DEPTH = 10;

    /** @var array<int, bool> element ID => whether a usage held by it counts */
    private array $_live = [];

    /** @var array{ids: int[], sources: array<int, array<int|string>>}|null The widest limited sources lookup of this request, so a repeated or narrower lookup doesn't run the resolvers again */
    private ?array $_sourcesCache = null;

    /**
     * @param int[]|null $limitToIds Only check these assets (much cheaper); null checks everything.
     * @return int[]
     */
    public function getUsedAssetIds(?array $limitToIds = null): array
    {
        if ($limitToIds !== null) {
            $limitToIds = array_values(array_unique(array_map('intval', $limitToIds)));
            if (!$limitToIds) {
                return [];
            }
        }

        $used = array_fill_keys(array_keys($this->getSources($limitToIds)), true);

        if ($this->hasEventHandlers(self::EVENT_REGISTER_USAGE)) {
            $event = new RegisterUsageEvent(['limitToIds' => $limitToIds]);
            $this->trigger(self::EVENT_REGISTER_USAGE, $event);
            foreach ($event->assetIds as $id) {
                $used[(int)$id] = true;
            }
        }

        if ($limitToIds !== null) {
            $used = array_intersect_key($used, array_flip($limitToIds));
        }

        return array_keys($used);
    }

    /**
     * The live elements holding each usage found by Janitor itself (not the ones from EVENT_REGISTER_USAGE).
     *
     * @param int[]|null $limitToIds
     * @return array<int, array<int|string>> asset ID => element IDs (entries, nested entries, users, ...), or a label
     * for usages outside elements, such as "SEOmatic settings"
     */
    public function getSources(?array $limitToIds = null): array
    {
        if ($limitToIds !== null) {
            $limitToIds = array_values(array_unique(array_map('intval', $limitToIds)));
        }

        // A repeated or narrower lookup can be derived from the widest limited one already computed in this
        // request: every resolver filters by asset ID, and the final intersection makes the results equivalent.
        // Unlimited lookups (scans) aren't cached: their maps can be huge and are only needed once.
        if ($limitToIds !== null && $this->_sourcesCache !== null) {
            $cachedIds = $this->_sourcesCache['ids'];
            $cachedSources = $this->_sourcesCache['sources'];
            if (!array_diff($limitToIds, $cachedIds)) {
                return array_intersect_key($cachedSources, array_flip($limitToIds));
            }
        }

        $this->_live = [];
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
        $this->_live = [];

        if ($limitToIds !== null) {
            $sources = array_intersect_key($sources, array_flip($limitToIds));
        }

        $sources = array_map(fn(array $ids) => array_values(array_unique($ids)), $sources);

        // Keep the widest limited lookup around, so a later narrower one can be derived from it
        if ($limitToIds !== null) {
            $cached = $this->_sourcesCache;
            if ($cached === null || !array_diff($cached['ids'], $limitToIds)) {
                $this->_sourcesCache = ['ids' => $limitToIds, 'sources' => $sources];
            }
        }

        return $sources;
    }

    /**
     * Where each asset is used, for display: the top-level elements (an entry rather than the Matrix entry inside it).
     *
     * @param int[] $assetIds
     * @return array<int, array{elements: array<ElementInterface|string>, more: bool}> only the assets that are used; a string is a label
     */
    public function getUsages(array $assetIds, int $limit = 3): array
    {
        $sources = $this->getSources($assetIds);
        $found = array_fill_keys(array_keys($sources), []);
        $checked = array_fill_keys(array_keys($sources), 0);
        $roots = [];

        // Each pass takes the next few sources of every asset still short of $limit roots and loads them together;
        // a second pass is only needed when sources share a root
        do {
            $take = [];
            foreach ($sources as $assetId => $sourceIds) {
                $need = $limit - count($found[$assetId]);
                if ($need > 0 && $checked[$assetId] < count($sourceIds)) {
                    $take[$assetId] = array_slice($sourceIds, $checked[$assetId], $need);
                    $checked[$assetId] += count($take[$assetId]);
                }
            }
            $toLoad = array_diff(array_filter(array_merge(...array_values($take) ?: [[]]), 'is_int'), array_keys($roots));
            $roots += $this->rootElements(array_values(array_unique($toLoad)));

            foreach ($take as $assetId => $sourceIds) {
                foreach ($sourceIds as $sourceId) {
                    $root = is_string($sourceId) ? $sourceId : ($roots[$sourceId] ?? null);
                    $key = is_string($root) ? $root : $root?->id;
                    if ($key !== null && count($found[$assetId]) < $limit) {
                        $found[$assetId][$key] ??= $root;
                    }
                }
            }
        } while ($take);

        $usages = [];
        foreach ($sources as $assetId => $sourceIds) {
            $usages[$assetId] = ['elements' => array_values($found[$assetId]), 'more' => $checked[$assetId] < count($sourceIds)];
        }

        return $usages;
    }

    /**
     * The top-level element of each element (itself when it isn't nested), loading one level of owners at a time.
     *
     * @param int[] $elementIds
     * @return array<int, ElementInterface> element ID => root; missing elements are left out
     */
    private function rootElements(array $elementIds): array
    {
        $roots = [];
        $last = [];
        $current = array_combine($elementIds, $elementIds);
        for ($depth = 0; $current && $depth <= self::MAX_OWNER_DEPTH; $depth++) {
            $elements = $this->elementsById(array_values(array_unique($current)));
            $next = [];
            foreach ($current as $sourceId => $elementId) {
                $element = $elements[$elementId] ?? null;
                if (!$element) {
                    // Like getRootOwner(): an owner that can't be loaded leaves the nested element as its own root
                    if (isset($last[$sourceId])) {
                        $roots[$sourceId] = $last[$sourceId];
                    }
                    continue;
                }
                $ownerId = $element instanceof NestedElementInterface ? $element->getOwnerId() : null;
                if ($ownerId) {
                    $last[$sourceId] = $element;
                    $next[$sourceId] = $ownerId;
                } else {
                    $roots[$sourceId] = $element;
                }
            }
            $current = $next;
        }

        return $roots + $last;
    }

    /**
     * Elements in any status, draft or revision, one query per element type, like getElementById() does for one.
     *
     * @param int[] $ids
     * @return array<int, ElementInterface>
     */
    private function elementsById(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        $idsByType = [];
        foreach ((new Query())->select(['type', 'id'])->from(Table::ELEMENTS)->where(['id' => $ids])->all() as $row) {
            $idsByType[$row['type']][] = (int)$row['id'];
        }

        $elements = [];
        foreach ($idsByType as $type => $typeIds) {
            if (!class_exists($type)) {
                continue;
            }
            /** @var class-string<ElementInterface> $type */
            $query = $type::find()->id($typeIds)->site('*')->unique()->status(null)->drafts(null)->provisionalDrafts(null)->revisions(null);
            foreach ($query->all() as $element) {
                $elements[$element->id] = $element;
            }
        }

        return $elements;
    }

    /**
     * Assets selected in a relation field (Assets fields, also inside Matrix and other nested entries).
     *
     * @return int[]
     */
    public function fromRelations(?array $limitToIds = null): array
    {
        $this->_live = [];

        return array_keys($this->relationSources($limitToIds));
    }

    /**
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function relationSources(?array $limitToIds): array
    {
        $query = (new Query())
            ->from(['r' => Table::RELATIONS])
            ->innerJoin(['a' => Table::ASSETS], '[[a.id]] = [[r.targetId]]');
        if ($limitToIds !== null) {
            $query->andWhere(['r.targetId' => $limitToIds]);
        }

        $sourceIds = array_map('intval', (clone $query)->select(['r.sourceId'])->distinct()->column());
        $live = array_flip($this->filterLive($sourceIds));

        $sources = [];
        $pairs = (clone $query)->select(['r.sourceId', 'r.targetId'])->distinct();
        foreach (Db::each($pairs, 5000) as $row) {
            if (isset($live[(int)$row['sourceId']])) {
                $sources[(int)$row['targetId']][] = (int)$row['sourceId'];
            }
        }

        return $sources;
    }

    /**
     * Reference tags in field content: rich text (CKEditor, Redactor) and the native Link field.
     *
     * @return int[]
     */
    public function fromReferenceTags(?array $limitToIds = null): array
    {
        $this->_live = [];

        return array_keys($this->referenceTagSources($limitToIds));
    }

    /**
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function referenceTagSources(?array $limitToIds): array
    {
        // Craft matches the ref handle case-insensitively ({ASSET:12} works), and JSON columns compare
        // case-sensitively on MySQL and PostgreSQL alike, so compare lowercased text
        $column = Craft::$app->getDb()->getIsPgsql() ? 'LOWER(CAST([[es.content]] AS TEXT))' : 'LOWER(CAST([[es.content]] AS CHAR))';
        $query = (new Query())
            ->select(['elementId' => 'es.elementId', 'content' => new Expression($column)])
            ->from(['es' => Table::ELEMENTS_SITES]);

        if ($limitToIds === null) {
            $query->where(['like', $column, 'asset:']);
        } else {
            // Let the database find the few rows that can mention these assets: one regex pass per row, not a LIKE per ID
            $refs = array_merge($limitToIds, array_map('strtolower', $this->uidsForIds($limitToIds)));
            $operator = Craft::$app->getDb()->getIsPgsql() ? '~' : 'REGEXP';
            $query->where(new Expression("$column $operator :refPattern", [':refPattern' => 'asset:(' . implode('|', $refs) . ')[:@}]']));
        }

        /** @var array<int, array<string, true>> $refsByElement */
        $refsByElement = [];
        foreach (Db::each($query, 500) as $row) {
            foreach (self::extractRefs((string)$row['content']) as $ref) {
                $refsByElement[(int)$row['elementId']][$ref] = true;
            }
        }

        $sources = [];
        $byUid = [];
        foreach ($this->filterLive(array_keys($refsByElement)) as $elementId) {
            foreach (array_keys($refsByElement[$elementId]) as $ref) {
                if (ctype_digit((string)$ref)) {
                    $sources[(int)$ref][] = $elementId;
                } else {
                    $byUid[$ref][] = $elementId;
                }
            }
        }

        foreach (array_chunk(array_keys($byUid), self::CHUNK) as $chunk) {
            $assetIds = (new Query())
                ->select(['id', 'uid'])
                ->from(Table::ELEMENTS)
                ->where(['uid' => $chunk, 'type' => Asset::class])
                ->pairs();
            foreach ($assetIds as $id => $uid) {
                $sources[(int)$id] = array_merge($sources[(int)$id] ?? [], $byUid[strtolower($uid)] ?? []);
            }
        }

        return $sources;
    }

    /**
     * @return int[]
     */
    public function fromUserPhotos(?array $limitToIds = null): array
    {
        $this->_live = [];

        return array_keys($this->userPhotoSources($limitToIds));
    }

    /**
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function userPhotoSources(?array $limitToIds): array
    {
        $query = (new Query())
            ->select(['photoId'])
            ->indexBy('id')
            ->from(Table::USERS)
            ->where(['not', ['photoId' => null]]);
        if ($limitToIds !== null) {
            $query->andWhere(['photoId' => $limitToIds]);
        }
        $photoByUser = $query->column();

        $sources = [];
        foreach ($this->filterLive(array_keys($photoByUser)) as $userId) {
            $sources[(int)$photoByUser[$userId]][] = $userId;
        }

        return $sources;
    }

    /**
     * Links to assets in Hyper fields, from Hyper's own link index: `hyper_links` (Hyper 3) or `hyper_element_cache`
     * (Hyper 2). Hyper indexes live elements only, so links in drafts and revisions never count.
     *
     * @return int[]
     */
    public function fromHyper(?array $limitToIds = null): array
    {
        $this->_live = [];

        return array_keys($this->hyperSources($limitToIds));
    }

    /**
     * @return array<int, int[]> asset ID => live element IDs
     */
    private function hyperSources(?array $limitToIds): array
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('hyper')) {
            return [];
        }

        $db = Craft::$app->getDb();
        if ($db->tableExists('{{%hyper_links}}')) {
            [$table, $sourceColumn] = ['{{%hyper_links}}', 'ownerId'];
        } elseif ($db->tableExists('{{%hyper_element_cache}}')) {
            [$table, $sourceColumn] = ['{{%hyper_element_cache}}', 'sourceId'];
        } else {
            return [];
        }

        $query = (new Query())
            ->select(['sourceId' => $sourceColumn, 'targetId'])
            ->from($table)
            ->where(['targetType' => Asset::class]);
        if ($limitToIds !== null) {
            $query->andWhere(['targetId' => $limitToIds]);
        }
        $rows = $query->all();

        $live = array_flip($this->filterLive(array_map('intval', array_column($rows, 'sourceId'))));
        $sources = [];
        foreach ($rows as $row) {
            if (isset($live[(int)$row['sourceId']])) {
                $sources[(int)$row['targetId']][] = (int)$row['sourceId'];
            }
        }

        return $sources;
    }

    /**
     * SEO Fields: the Facebook and Twitter images of each SEO field, and the default image and organization logo
     * in the per-site defaults.
     *
     * @param int[]|null $limitToIds
     * @return array<int, array<int|string>>
     */
    private function seoFieldsSources(?array $limitToIds): array
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('seo-fields')) {
            return [];
        }

        $sources = $this->fieldValueSources('studioespresso\\seofields\\fields\\SeoField', fn(array $value) => array_merge(
            (array)($value['facebookImage'] ?? []),
            (array)($value['twitterImage'] ?? []),
        ), $limitToIds);

        if (Craft::$app->getDb()->tableExists('{{%seofields_data}}')) {
            foreach ((new Query())->select(['defaultMeta'])->from('{{%seofields_data}}')->column() as $meta) {
                $meta = self::decode($meta);
                foreach (array_merge((array)($meta['defaultImage'] ?? []), (array)($meta['organizationLogo'] ?? [])) as $id) {
                    if (is_numeric($id)) {
                        $sources[(int)$id][] = 'SEO Fields defaults';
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
     * @param int[]|null $limitToIds
     * @return array<int, array<int|string>>
     */
    private function seomaticSources(?array $limitToIds): array
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('seomatic')) {
            return [];
        }

        $keys = ['seoImageIds', 'twitterImageIds', 'ogImageIds', 'genericImageIds'];
        $sources = $this->fieldValueSources('nystudio107\\seomatic\\fields\\SeoSettings', fn(array $value) => self::idsUnderKeys($value, $keys), $limitToIds);

        if (Craft::$app->getDb()->tableExists('{{%seomatic_metabundles}}')) {
            $rows = (new Query())->select(['metaBundleSettings', 'metaGlobalVars', 'metaSiteVars'])->from('{{%seomatic_metabundles}}')->all();
            foreach ($rows as $row) {
                foreach (self::idsUnderKeys(array_map(self::decode(...), $row), $keys) as $id) {
                    $sources[$id][] = 'SEOmatic settings';
                }
            }
        }

        return $sources;
    }

    /**
     * Asset IDs in the values of every instance of a field type, held by live elements.
     *
     * @param callable(array $value): array $idsIn the asset IDs in one decoded field value
     * @param int[]|null $limitToIds
     * @return array<int, int[]>
     */
    private function fieldValueSources(string $fieldClass, callable $idsIn, ?array $limitToIds): array
    {
        $uids = [];
        foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                if ($field instanceof $fieldClass && isset($field->layoutElement)) {
                    $uids[$field->layoutElement->uid] = true;
                }
            }
        }

        $queryBuilder = Craft::$app->getDb()->getQueryBuilder();
        $byElement = [];
        foreach (array_keys($uids) as $uid) {
            $sql = $queryBuilder->jsonExtract('es.content', [$uid]);
            $query = (new Query())
                ->select(['elementId' => 'es.elementId', 'value' => new Expression($sql)])
                ->from(['es' => Table::ELEMENTS_SITES])
                ->where(new Expression("$sql IS NOT NULL"));
            if ($limitToIds !== null) {
                // A rough prefilter (12 also matches 123): the exact IDs are checked below
                $text = Craft::$app->getDb()->getIsPgsql() ? "CAST($sql AS TEXT)" : "CAST($sql AS CHAR)";
                $query->andWhere(['or', ...array_map(fn(int $id) => ['like', new Expression($text), (string)$id], $limitToIds)]);
            }
            foreach (Db::each($query, 500) as $row) {
                foreach ($idsIn(self::decode($row['value'])) as $id) {
                    if (is_numeric($id)) {
                        $byElement[(int)$row['elementId']][(int)$id] = true;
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
     * @param string[] $keys
     * @return int[] the numeric values of those keys, at any depth
     */
    private static function idsUnderKeys(array $data, array $keys): array
    {
        $ids = [];
        $walk = function(array $node) use (&$walk, &$ids, $keys) {
            foreach ($node as $key => $value) {
                if (in_array($key, $keys, true)) {
                    foreach ((array)$value as $id) {
                        if (is_numeric($id)) {
                            $ids[] = (int)$id;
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
        if (!preg_match_all(self::REF_PATTERN, $text, $matches)) {
            return [];
        }

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /**
     * @param int[] $elementIds
     * @return int[] the elements whose usages count
     */
    private function filterLive(array $elementIds): array
    {
        $this->resolveLive($elementIds, 0);

        return array_values(array_filter(array_unique($elementIds), fn(int $id) => $this->_live[$id] ?? false));
    }

    /**
     * @param int[] $elementIds
     */
    private function resolveLive(array $elementIds, int $depth): void
    {
        $ids = array_values(array_filter(array_unique($elementIds), fn(int $id) => !isset($this->_live[$id])));
        if (!$ids) {
            return;
        }

        if ($depth > self::MAX_OWNER_DEPTH) {
            // Never expected; count it as used, the safe side for a cleanup tool
            foreach ($ids as $id) {
                $this->_live[$id] = true;
            }
            return;
        }

        $settings = Janitor::getInstance()->getSettings();
        $selfOk = [];
        $ownersOf = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = (new Query())
                ->select(['id', 'draftId', 'revisionId', 'dateDeleted'])
                ->from(Table::ELEMENTS)
                ->where(['id' => $chunk])
                ->all();
            foreach ($rows as $row) {
                $selfOk[(int)$row['id']] = $row['dateDeleted'] === null
                    && ($row['draftId'] === null || $settings->countDrafts)
                    && ($row['revisionId'] === null || $settings->countRevisions);
            }

            $owners = (new Query())
                ->select(['elementId', 'ownerId'])
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['elementId' => $chunk])
                ->all();
            foreach ($owners as $row) {
                $ownersOf[(int)$row['elementId']][] = (int)$row['ownerId'];
            }
        }

        $nested = [];
        foreach ($ids as $id) {
            if (!($selfOk[$id] ?? false)) {
                // Deleted (or missing), or a draft/revision that doesn't count
                $this->_live[$id] = false;
            } elseif (!isset($ownersOf[$id])) {
                $this->_live[$id] = true;
            } else {
                $nested[] = $id;
            }
        }

        if (!$nested) {
            return;
        }

        // A nested element counts when any of its owners does (a draft can share its canonical's nested entries)
        $this->resolveLive(array_merge(...array_map(fn(int $id) => $ownersOf[$id], $nested)), $depth + 1);
        foreach ($nested as $id) {
            $this->_live[$id] = false;
            foreach ($ownersOf[$id] as $ownerId) {
                if ($this->_live[$ownerId] ?? false) {
                    $this->_live[$id] = true;
                    break;
                }
            }
        }
    }

    /**
     * @param int[] $ids
     * @return string[]
     */
    private function uidsForIds(array $ids): array
    {
        $uids = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($uids, ...(new Query())->select(['uid'])->from(Table::ELEMENTS)->where(['id' => $chunk])->column());
        }

        return $uids;
    }
}
