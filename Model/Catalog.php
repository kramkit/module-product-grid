<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use KramKit\ProductGrid\Model\Attribute\EavValues;
use KramKit\ProductGrid\Model\Attribute\Metadata;
use KramKit\ProductGrid\Model\Attribute\Pricing;
use KramKit\ProductGrid\Model\Attribute\Scope;
use KramKit\ProductGrid\Model\Attribute\Tiers;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product as Resource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\CacheContextFactory;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use Magento\Quote\Model\ResourceModel\Quote;
use Magento\Store\Model\Store;
use Psr\Log\LoggerInterface;

class Catalog
{
    /**
     * @param ResourceConnection $resource
     * @param Resource $product
     * @param Fields $fields
     * @param Access $access
     * @param Metadata $metadata
     * @param Scope $scope
     * @param EavValues $eav
     * @param Tiers $tiers
     * @param Pricing $pricing
     * @param Relations $relations
     * @param ManagerInterface $events
     * @param Manager $modules
     * @param IndexerRegistry $indexes
     * @param CacheContextFactory $cacheFactory
     * @param LoggerInterface $logger
     * @param Quote $quotes
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Resource $product,
        private readonly Fields $fields,
        private readonly Access $access,
        private readonly Metadata $metadata,
        private readonly Scope $scope,
        private readonly EavValues $eav,
        private readonly Tiers $tiers,
        private readonly Pricing $pricing,
        private readonly Relations $relations,
        private readonly ManagerInterface $events,
        private readonly Manager $modules,
        private readonly IndexerRegistry $indexes,
        private readonly CacheContextFactory $cacheFactory,
        private readonly LoggerInterface $logger,
        private readonly Quote $quotes
    ) {
    }

    /**
     * Reject staged identities and split connections before reading the catalog.
     *
     * @return AdapterInterface
     */
    public function connection(): AdapterInterface
    {
        $db = $this->resource->getConnection();
        if ($this->product->getLinkField() !== 'entity_id' || $db !== $this->resource->getConnection('catalog')) {
            throw new LocalizedException(__('This editor requires the standard Magento Open Source catalog database.'));
        }
        return $db;
    }

    /**
     * Load base and selected columns from the exact Magento scope.
     *
     * @param int[] $ids
     * @param bool $lock
     * @param int $storeId
     * @param string[] $extras
     * @return array<int,array>
     */
    public function snapshot(array $ids, bool $lock = false, int $storeId = 0, array $extras = []): array
    {
        return $this->readSnapshot($ids, $lock, $storeId, $extras, true);
    }

    /**
     * Read editor state with price diagnostics only when required by the caller.
     *
     * @param int[] $ids
     * @param bool $lock
     * @param int $storeId
     * @param string[] $extras
     * @param bool $pricingRequested
     * @return array
     */
    private function readSnapshot(array $ids, bool $lock, int $storeId, array $extras, bool $pricingRequested): array
    {
        if (!$ids || count($ids) > Selection::LIMIT) {
            throw new LocalizedException(__('Select between 1 and %1 products.', Selection::LIMIT));
        }
        if (!$this->access->canScope($storeId)) {
            throw new LocalizedException(__('You do not have access to this catalog scope.'));
        }
        $db = $this->connection();
        $store = $this->scope->store($storeId);
        $rows = $this->products($db, $ids, $storeId, $lock);

        $attributes = [];
        $targets = $unavailable = [];
        $fields = array_fill_keys(array_merge(array_keys(Fields::TYPES), $extras), true);
        $priceFields = array_fill_keys(Fields::PRICES, true);
        $visiblePrices = [];
        foreach ($priceFields as $field => $selected) {
            if ($this->access->canField($field)) {
                $visiblePrices[$field] = true;
            }
        }
        $pricing = $pricingRequested && (bool)array_intersect_key($fields, $visiblePrices);
        $priceDependencies = $pricing ? $priceFields : [];
        $types = Fields::TYPES + Fields::PROMOTION;
        $tierAttribute = null;
        foreach ($fields + $priceDependencies as $field => $selected) {
            if ((!isset($priceDependencies[$field]) && !$this->access->canField($field))
                || $this->relations->supports($field)
            ) {
                continue;
            }
            try {
                if ($field === Tiers::FIELD) {
                    $tierAttribute = $this->metadata->attribute($field, 'decimal');
                    continue;
                }
                $attribute = $this->metadata->attribute($field, $types[$field] ?? null);
                $targets[$field] = $this->scope->target($field, $attribute, $store);
                $attributes[$field] = $attribute;
            } catch (LocalizedException $e) {
                $unavailable[$field] = $e->getMessage();
            }
        }

        $websiteIds = array_values(array_unique(array_merge(...array_column($rows, 'websites'))));
        if ($store) {
            $websiteIds = array_intersect($websiteIds, [(int)$store->getWebsiteId()]);
        }
        $websites = $this->scope->websites($websiteIds);
        $stores = [0];
        foreach ($targets as $target) {
            foreach ($target['store_ids'] as $targetStoreId) {
                $stores[] = $targetStoreId;
            }
        }
        foreach ($websites as $website) {
            foreach ($website->getStoreIds() as $websiteStoreId) {
                $stores[] = (int)$websiteStoreId;
            }
        }

        $raw = $this->eav->read($db, $ids, $attributes, array_values(array_unique($stores)), $lock);
        $custom = array_diff_key($attributes, Fields::TYPES, Fields::PROMOTION);
        $assigned = $custom ? $this->assignments($db, $rows, $custom, $lock) : [];
        $variants = $custom ? $this->variantAttributes($db, $ids, array_keys($custom), $lock) : [];
        $tiers = $tierAttribute
            ? $this->tiers->read($db, $ids, array_merge([0], $websiteIds), $lock) : [];
        $priceTargets = array_intersect_key($targets, $priceDependencies);
        $contexts = $priceTargets ? $this->pricing->contexts(
            $db,
            $rows,
            $raw,
            $tiers,
            $websites,
            $priceTargets,
            $this->scope->websitePrices()
        ) : [];
        $completePricing = $tierAttribute && count($visiblePrices) === count($priceFields)
            && count($priceTargets) === count($priceFields) - 1;

        foreach ($rows as $id => &$row) {
            $productWebsites = array_intersect_key($websites, array_fill_keys($row['websites'], true));
            foreach ($fields as $field => $selected) {
                if (!$this->access->canField($field)) {
                    $row['blocked'][$field] = (string)__('This field requires additional permission.');
                } elseif (isset($unavailable[$field])) {
                    $row['blocked'][$field] = $unavailable[$field];
                } elseif (isset($targets[$field])) {
                    $attribute = $attributes[$field];
                    $reason = $this->blocked($row, $field, $targets[$field], $attribute->getApplyTo());
                    if (isset($custom[$field])) {
                        if (!isset($assigned[$row['attribute_set_id']][$field])) {
                            $reason ??= (string)__('This attribute is outside the product’s attribute set.');
                        } elseif (isset($variants[$id][$field])) {
                            $reason ??= (string)__('Edit the configurable option on the product form.');
                        }
                    }
                    if ($reason !== null) {
                        $row['blocked'][$field] = $reason;
                    }
                    $stored = $raw[$id][$field] ?? [];
                    $row['scope'][$field] = $this->scope->describe(
                        $field,
                        $targets[$field]['scope'],
                        $store,
                        $productWebsites,
                        $stored
                    );
                    $this->eav->enrich($row, $field, $targets[$field], $stored);
                    if ($field === 'visibility') {
                        $row['visibility_stores'] = $storeId > 0
                            ? $targets[$field]['store_ids']
                            : $this->inheritingStores($productWebsites, $stored, $targets[$field]['scope']);
                    }
                } elseif ($field === Tiers::FIELD) {
                    $this->tierCell($row, $store, $productWebsites, $tiers[$id] ?? [], $tierAttribute->getApplyTo());
                }
            }
            $row['pricing'] = $contexts[$id] ?? [];
            foreach ($row['pricing'] as &$context) {
                $context['show_estimate'] = $completePricing && $this->access->canScope($context['store_id']);
            }
            unset($context);
            $row['insights'] = Pricing::insights($row['pricing']);
            unset($row['attribute_set_id'], $row['websites']);
        }
        unset($row);
        $this->relations->enrich($rows, $extras, $storeId, $lock);
        return $rows;
    }

    /**
     * Reload the scopes and optional fields recorded in an approved change set.
     *
     * @param array<int,array> $changes
     * @param bool $lock
     * @return array<int,array>
     */
    public function snapshotFor(array $changes, bool $lock = false): array
    {
        $scopes = $rows = [];
        foreach ($changes as $id => $change) {
            $storeId = $change['store_id'] ?? 0;
            $scopes[$storeId]['ids'][] = (int)$id;
            $scopes[$storeId]['pricing'] = ($scopes[$storeId]['pricing'] ?? false)
                || (bool)array_intersect(Fields::PRICES, array_keys($change['after']));
            foreach (array_diff_key($change['after'], Fields::TYPES) as $field => $value) {
                $scopes[$storeId]['extras'][$field] = true;
            }
        }
        ksort($scopes, SORT_NUMERIC);
        foreach ($scopes as $storeId => $group) {
            $rows += $this->readSnapshot(
                $group['ids'],
                $lock,
                (int)$storeId,
                array_keys($group['extras'] ?? []),
                $group['pricing']
            );
        }
        return $rows;
    }

    /**
     * Validate relation targets and compatibility before granting a review.
     *
     * @param array $changes
     * @param bool $lock
     * @return void
     */
    public function validate(array $changes, bool $lock = false): void
    {
        $this->relations->validate($changes, $lock);
    }

    /**
     * Save catalog values and relations in the caller's locked transaction.
     *
     * @param array<int,array> $changes
     * @param array<int,array> $current
     * @return void
     */
    public function write(array $changes, array $current = []): void
    {
        $db = $this->connection();
        if (!$db->getTransactionLevel()) {
            throw new LocalizedException(__('Catalog writes require an active transaction.'));
        }
        $eav = $visibility = $disabled = [];
        foreach ($changes as $id => $change) {
            $storeId = $change['store_id'] ?? 0;
            $values = array_filter(
                $change['after'],
                fn (string $field): bool => !$this->relations->supports($field) && $field !== Tiers::FIELD,
                ARRAY_FILTER_USE_KEY
            );
            $legacy = array_diff_key($values, $change['before_state'] ?? []);
            if ($legacy || (!isset($current[$id])
                && (isset($values['visibility']) || in_array(Fields::INHERIT, $values, true)))
            ) {
                $current[$id] ??= $this->snapshot([(int)$id], true, $storeId)[$id];
            }
            if ($legacy) {
                // The alpha journal contained default field values without raw scope metadata.
                foreach ($legacy as $field => $value) {
                    $old = $current[$id]['state'][$field];
                    $change['before_state'][$field] = $old;
                    $change['after_state'][$field] = EavValues::plan($old, $value);
                }
            }
            if ($values) {
                foreach ($values as $field => $value) {
                    $eav[] = [(int)$id, $change['before_state'][$field], $change['after_state'][$field]];
                    if ($value === Fields::INHERIT) {
                        $values[$field] = $current[$id]['fallback'][$field] ?? '';
                    }
                }
                if (isset($values['visibility'])) {
                    $row = $current[$id];
                    $affectsVisibility = $row['values']['visibility'] !== $values['visibility'];
                    $affectedStores = $affectsVisibility ? ($row['visibility_stores'] ?? []) : [];
                    if ($storeId > 0 && $affectedStores === [$storeId]) {
                        $values['visibility'] = (int)$values['visibility'];
                    } else {
                        foreach ($affectedStores as $affectedStoreId) {
                            $visibility[$affectedStoreId][(int)$values['visibility']][] = (int)$id;
                        }
                        unset($values['visibility']);
                    }
                }
                if (isset($values['status']) && (int)$values['status'] === Status::STATUS_DISABLED) {
                    $disabled[] = (int)$id;
                }
                if ($values) {
                    $this->beforeAttributeWrite([(int)$id], $storeId, $values);
                }
            }
        }
        $this->relations->write($changes);
        foreach ($visibility as $storeId => $targets) {
            foreach ($targets as $value => $ids) {
                $this->beforeAttributeWrite($ids, $storeId, ['visibility' => $value]);
            }
        }
        $this->eav->writeBatch($db, $eav);
        foreach ($changes as $id => $change) {
            if (isset($change['after'][Tiers::FIELD])) {
                $this->tiers->write(
                    $db,
                    (int)$id,
                    $change['after_state'][Tiers::FIELD]['website_id'],
                    $change['before'][Tiers::FIELD],
                    $change['after'][Tiers::FIELD]
                );
            }
        }
        if ($disabled) {
            if ($this->quotes->getConnection() !== $db) {
                throw new LocalizedException(__('Quote recollection requires the catalog database connection.'));
            }
            $this->quotes->markQuotesRecollect($disabled);
        }
        if ($changes) {
            $db->update($this->product->getEntityTable(), ['updated_at' => gmdate('Y-m-d H:i:s')], [
                'entity_id IN (?)' => array_keys($changes)
            ]);
        }
    }

    /**
     * Refresh real-time indexes and caches after the database transaction commits.
     *
     * @param array $changes
     * @return void
     */
    public function afterCommit(array $changes): void
    {
        $ids = [];
        foreach ($changes as $id => $change) {
            foreach ($change['after'] as $field => $value) {
                if (!$this->relations->supports($field)) {
                    $ids[] = (int)$id;
                    break;
                }
            }
        }
        $failure = null;
        if ($ids) {
            $indexers = ['catalog_product_attribute', 'catalog_product_category', 'catalog_product_price'];
            if ($this->modules->isEnabled('Magento_CatalogRule')) {
                array_unshift($indexers, 'catalogrule_product');
            }
            if ($this->modules->isEnabled('Magento_CatalogSearch')) {
                $indexers[] = 'catalogsearch_fulltext';
            }
            foreach ($indexers as $name) {
                try {
                    $this->refresh($name, $ids);
                } catch (\Throwable $e) {
                    $failure ??= $e;
                }
            }
            try {
                $context = $this->cacheFactory->create();
                $context->registerEntities(Product::CACHE_TAG, $ids);
                $this->events->dispatch('clean_cache_by_tags', ['object' => $context]);
            } catch (\Throwable $e) {
                $failure ??= $e;
                $this->logger->error(
                    'The catalog update committed, but product cache cleanup failed.',
                    ['exception' => $e]
                );
            }
        }
        $this->relations->afterCommit($changes);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Load product identity and website membership with deterministic lock ordering.
     *
     * @param AdapterInterface $db
     * @param int[] $ids
     * @param int $storeId
     * @param bool $lock
     * @return array
     */
    private function products(AdapterInterface $db, array $ids, int $storeId, bool $lock): array
    {
        $select = $db->select()->from($this->product->getEntityTable(), [
            'entity_id', 'sku', 'type_id', 'attribute_set_id'
        ])->where('entity_id IN (?)', $ids)->order('entity_id')->forUpdate($lock);
        $rows = [];
        foreach ($db->fetchAll($select) as $item) {
            $rows[(int)$item['entity_id']] = [
                'sku' => (string)$item['sku'],
                'type' => (string)$item['type_id'],
                'store_id' => $storeId,
                'attribute_set_id' => (int)$item['attribute_set_id'],
                'values' => [], 'blocked' => [], 'state' => [], 'scope' => [], 'inherited' => [], 'fallback' => [],
                'websites' => []
            ];
        }
        if (count($rows) !== count($ids)) {
            throw new LocalizedException(__('A selected product is missing. Refresh the Products grid.'));
        }
        $websites = $db->select()->from($this->resource->getTableName('catalog_product_website'), [
            'product_id', 'website_id'
        ])->where('product_id IN (?)', $ids)->order(['product_id', 'website_id'])->forUpdate($lock);
        foreach ($db->fetchAll($websites) as $link) {
            $rows[(int)$link['product_id']]['websites'][] = (int)$link['website_id'];
        }
        return $rows;
    }

    /**
     * Read actual attribute-set membership for selected custom fields.
     *
     * @param AdapterInterface $db
     * @param array $rows
     * @param array $attributes
     * @param bool $lock
     * @return array
     */
    private function assignments(AdapterInterface $db, array $rows, array $attributes, bool $lock): array
    {
        $ids = [];
        foreach ($attributes as $field => $attribute) {
            $ids[(int)$attribute->getId()] = $field;
        }
        $query = $db->select()->from($this->resource->getTableName('eav_entity_attribute'), [
            'attribute_set_id', 'attribute_id'
        ])->where('attribute_set_id IN (?)', array_values(array_unique(array_column($rows, 'attribute_set_id'))))
            ->where('attribute_id IN (?)', array_keys($ids))->forUpdate($lock);
        $assigned = [];
        foreach ($db->fetchAll($query) as $item) {
            $assigned[(int)$item['attribute_set_id']][$ids[$item['attribute_id']]] = true;
        }
        return $assigned;
    }

    /**
     * Keep edits to configurable option values in Magento's product form.
     *
     * @param AdapterInterface $db
     * @param int[] $ids
     * @param string[] $fields
     * @param bool $lock
     * @return array
     */
    private function variantAttributes(AdapterInterface $db, array $ids, array $fields, bool $lock): array
    {
        if (!$this->modules->isEnabled('Magento_ConfigurableProduct')) {
            return [];
        }
        $query = $db->select()
            ->from(['link' => $this->resource->getTableName('catalog_product_super_link')], ['product_id'])
            ->join(
                ['super' => $this->resource->getTableName('catalog_product_super_attribute')],
                'super.product_id = link.parent_id',
                []
            )->join(
                ['attribute' => $this->resource->getTableName('eav_attribute')],
                'attribute.attribute_id = super.attribute_id',
                ['attribute_code']
            )->where('link.product_id IN (?)', $ids)
            ->where('attribute.attribute_code IN (?)', $fields)->forUpdate($lock);
        $variants = [];
        foreach ($db->fetchAll($query) as $item) {
            $variants[(int)$item['product_id']][$item['attribute_code']] = true;
        }
        return $variants;
    }

    /**
     * Determine eligibility for the selected scope and Magento product type.
     *
     * @param array $row
     * @param string $field
     * @param array $target
     * @param array|null $types
     * @return string|null
     */
    private function blocked(array $row, string $field, array $target, ?array $types): ?string
    {
        if ($row['store_id'] && $target['scope'] === 'global') {
            return (string)__('Edit this global field in the default scope.');
        }
        if ($row['store_id']) {
            if (!in_array($target['website_id'], $row['websites'], true)) {
                return (string)__('This product is outside the selected website.');
            }
            foreach ($target['store_ids'] ?? [] as $affectedStoreId) {
                if (!$this->access->canScope($affectedStoreId)) {
                    return (string)__('Editing this field requires access to all affected store views.');
                }
            }
        }
        if (in_array($field, Fields::PRICES, true) && !in_array($row['type'], Pricing::TYPES, true)) {
            return (string)__('Manage this product type’s prices on its product form.');
        }
        return !$types || in_array($row['type'], $types, true)
            ? null : (string)__('This attribute does not apply to the product type.');
    }

    /**
     * Display and validate the precise website partition of the native tier table.
     *
     * @param array $row
     * @param Store|null $store
     * @param array $websites
     * @param array $prices
     * @param array|null $types
     * @return void
     */
    private function tierCell(array &$row, ?Store $store, array $websites, array $prices, ?array $types): void
    {
        $websiteId = (int)$store?->getWebsiteId();
        $scope = $this->scope->websitePrices() ? 'website' : 'global';
        $storeIds = $store ? array_values(array_map('intval', $store->getWebsite()->getStoreIds())) : [0];
        sort($storeIds, SORT_NUMERIC);
        $row['state'][Tiers::FIELD] = [
            'kind' => 'tier', 'website_id' => $websiteId, 'scope' => $scope, 'store_ids' => $storeIds
        ];
        $row['scope'][Tiers::FIELD] = $this->scope->describe(Tiers::FIELD, $scope, $store, $websites);
        $reason = $this->blocked($row, Tiers::FIELD, $row['state'][Tiers::FIELD], $types);
        try {
            $value = $this->tiers->format($prices[$websiteId] ?? []);
            $row['values'][Tiers::FIELD] = $value;
            if ($this->fields->normalize(Tiers::FIELD, $value) !== $value) {
                throw new LocalizedException(__('Stored tier prices cannot be restored exactly.'));
            }
        } catch (LocalizedException $e) {
            $reason ??= $e->getMessage();
        }
        if ($reason !== null) {
            $row['blocked'][Tiers::FIELD] = $reason;
        }
    }

    /**
     * Find assigned views whose effective visibility follows the default row.
     *
     * @param array $websites
     * @param array $stored
     * @param string $scope
     * @return int[]
     */
    private function inheritingStores(array $websites, array $stored, string $scope): array
    {
        $stores = [];
        foreach ($websites as $website) {
            foreach ($website->getStoreIds() as $storeId) {
                if ($scope === 'global' || !array_key_exists($storeId, $stored)) {
                    $stores[] = (int)$storeId;
                }
            }
        }
        return $stores;
    }

    /**
     * Notify native observers of the exact approved attribute update.
     *
     * @param int[] $productIds
     * @param int $storeId
     * @param array $values
     * @return void
     */
    private function beforeAttributeWrite(array $productIds, int $storeId, array $values): void
    {
        $expectedIds = $productIds;
        $expectedValues = $values;
        $expectedStore = $storeId;
        $this->events->dispatch('catalog_product_attribute_update_before', [
            'attributes_data' => &$values, 'product_ids' => &$productIds, 'store_id' => &$storeId
        ]);
        if ($values !== $expectedValues || $productIds !== $expectedIds || $storeId !== $expectedStore) {
            throw new LocalizedException(__('A catalog observer changed the reviewed attribute update.'));
        }
    }

    /**
     * Reindex a committed real-time index and leave failed indexes eligible for recovery.
     *
     * @param string $name
     * @param int[] $ids
     * @return void
     */
    private function refresh(string $name, array $ids): void
    {
        $index = null;
        try {
            $index = $this->indexes->get($name);
            if (!$index->isScheduled()) {
                $index->reindexList($ids);
            }
        } catch (\Throwable $e) {
            $this->logger->error('The catalog update committed, but a real-time index failed.', [
                'indexer' => $name, 'exception' => $e
            ]);
            if ($index === null) {
                throw $e;
            }
            try {
                $index->invalidate();
            } catch (\Throwable $invalidationError) {
                $this->logger->error('The catalog index could not be marked invalid.', [
                    'indexer' => $name, 'exception' => $invalidationError
                ]);
                throw $e;
            }
        }
    }
}
