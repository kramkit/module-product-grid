<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Attribute;

use KramKit\ProductGrid\Model\Fields;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

// phpcs:disable Magento2.Functions.StaticFunction.StaticFunction -- State projection is shared by read and review.
class EavValues
{
    /**
     * @param ResourceConnection $resource
     * @param Fields $fields
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Fields $fields
    ) {
    }

    /**
     * Read exact stored values for the affected product and store IDs.
     *
     * @param AdapterInterface $db
     * @param int[] $ids
     * @param Attribute[] $attributes
     * @param int[] $stores
     * @param bool $lock
     * @return array
     */
    public function read(AdapterInterface $db, array $ids, array $attributes, array $stores, bool $lock): array
    {
        $groups = [];
        foreach ($attributes as $code => $attribute) {
            $groups[$attribute->getBackendTable()][(int)$attribute->getId()] = $code;
        }
        ksort($groups);
        $data = [];
        foreach ($groups as $table => $codes) {
            $query = $db->select()->from($table, ['entity_id', 'store_id', 'attribute_id', 'value'])
                ->where('entity_id IN (?)', $ids)->where('attribute_id IN (?)', array_keys($codes))
                ->where('store_id IN (?)', $stores)->order(['entity_id', 'attribute_id', 'store_id'])->forUpdate($lock);
            foreach ($db->fetchAll($query) as $row) {
                $data[(int)$row['entity_id']][$codes[$row['attribute_id']]][(int)$row['store_id']] =
                    $row['value'] === null ? null : (string)$row['value'];
            }
        }
        return $data;
    }

    /**
     * Preserve the presence of each targeted row independently of its effective value.
     *
     * @param array $row
     * @param string $field
     * @param array $target
     * @param array $raw
     * @return void
     */
    public function enrich(array &$row, string $field, array $target, array $raw): void
    {
        $current = array_intersect_key($raw, array_fill_keys($target['store_ids'], true));
        $storeId = $row['store_id'];
        $row['state'][$field] = $target + ['rows' => $current];
        $row['fallback'][$field] = $this->displayFallback($field, (string)($raw[0] ?? ''));
        $resettable = $storeId > 0 && $target['scope'] !== 'global';
        if (count($current) > 0
            && (count($current) !== count($target['store_ids'])
                || count(array_unique(array_map('serialize', $current))) !== 1)
        ) {
            $row['blocked'][$field] ??= (string)__('Website stores have inconsistent overrides.');
        }
        if ($resettable) {
            $row['inherited'][$field] = !$current;
            $row['fallback_rows'][$field] = array_intersect_key($raw, [0 => true]);
        }

        $value = $current ? reset($current) : ($raw[0] ?? null);
        $chosen = array_key_exists($storeId, $current) ? $current[$storeId] : $value;
        $description = match (true) {
            $resettable && !$current && !array_key_exists(0, $raw) => __('Inherited · default row missing'),
            $resettable && !$current => __('Inherited'),
            !$current => __('Missing row'),
            $chosen === null || $chosen === '' => $resettable ? __('Empty override') : __('Empty value'),
            $resettable && $chosen === ($raw[0] ?? null) => __('Identical override'),
            $resettable => __('Override'),
            default => __('Stored value')
        };
        $row['scope'][$field] .= ' · ' . $description;
        try {
            $row['values'][$field] = (string)$chosen;
            $normalized = $this->fields->normalize($field, (string)$chosen);
            if ($chosen === Fields::INHERIT
                || self::storedValue($target['type'], $normalized) !== $chosen && $normalized !== (string)$chosen
            ) {
                throw new LocalizedException(__('Stored value differs from its editor representation.'));
            }
            $row['values'][$field] = $normalized;
        } catch (LocalizedException) {
            $row['blocked'][$field] ??= (string)__('The existing value cannot be restored exactly.');
        }
    }

    /**
     * Predict the exact set of rows that should remain in scope after an edit.
     *
     * @param array $state
     * @param string $value
     * @return array
     */
    public static function plan(array $state, string $value): array
    {
        $stored = $value === Fields::INHERIT ? null : self::storedValue($state['type'], $value);
        $state['rows'] = $value === Fields::INHERIT ? [] : array_fill_keys($state['store_ids'], $stored);
        return $state;
    }

    /**
     * Map editor values to the database's native precision and nullable types.
     *
     * @param string $type
     * @param string $value
     * @return string|null
     */
    private static function storedValue(string $type, string $value): ?string
    {
        if ($value === '' && in_array($type, ['decimal', 'int', 'datetime'], true)) {
            return null;
        }
        return $type === 'decimal' ? bcadd($value, '0', 6) : $value;
    }

    /**
     * Show the inheritable fallback using the editor format.
     *
     * @param string $field
     * @param string $value
     * @return string
     */
    private function displayFallback(string $field, string $value): string
    {
        try {
            return $this->fields->normalize($field, $value);
        } catch (LocalizedException) {
            return $value;
        }
    }

    /**
     * Write the approved rows without widening the scope of a Magento mass action.
     *
     * @param AdapterInterface $db
     * @param int $productId
     * @param array $before
     * @param array $after
     * @return void
     */
    public function write(AdapterInterface $db, int $productId, array $before, array $after): void
    {
        $this->writeBatch($db, [[$productId, $before, $after]]);
    }

    /**
     * Batch inserts by storage type and deletions by identical attribute and store sets.
     *
     * @param AdapterInterface $db
     * @param array $edits
     * @return void
     */
    public function writeBatch(AdapterInterface $db, array $edits): void
    {
        $inserts = $deletes = [];
        foreach ($edits as [$productId, $before, $after]) {
            $type = $after['type'];
            $attributeId = $after['attribute_id'];
            $stores = array_fill_keys($after['store_ids'], true);
            $targetRows = array_intersect_key($after['rows'], $stores);
            $removed = array_intersect_key(array_diff_key($before['rows'], $targetRows), $stores);
            if ($removed) {
                $deletes[$type][$attributeId][implode(',', array_keys($removed))][] = $productId;
            }
            foreach ($targetRows as $storeId => $value) {
                if (!array_key_exists($storeId, $before['rows']) || $before['rows'][$storeId] !== $value) {
                    $inserts[$type][] = [
                        'entity_id' => $productId, 'attribute_id' => $attributeId,
                        'store_id' => $storeId, 'value' => $value
                    ];
                }
            }
        }
        foreach ($deletes as $type => $attributes) {
            $table = $this->resource->getTableName('catalog_product_entity_' . $type);
            foreach ($attributes as $attributeId => $groups) {
                foreach ($groups as $storeIds => $ids) {
                    $db->delete($table, [
                        'entity_id IN (?)' => $ids,
                        'attribute_id = ?' => $attributeId,
                        'store_id IN (?)' => array_map('intval', explode(',', (string)$storeIds))
                    ]);
                }
            }
        }
        foreach ($inserts as $type => $rows) {
            $table = $this->resource->getTableName('catalog_product_entity_' . $type);
            foreach (array_chunk($rows, $type === 'text' ? 25 : 500) as $chunk) {
                $db->insertOnDuplicate($table, $chunk, ['value']);
            }
        }
    }
}
