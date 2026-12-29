<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Relation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;

class Inventory
{
    private const PREFIXES = ['qty' => 'source_qty_', 'status' => 'source_status_'];

    /**
     * @param ResourceConnection $resource
     * @param SourceItemsSaveInterface $save
     * @param SourceItemInterfaceFactory $sourceItemFactory
     * @param IsSourceItemManagementAllowedForProductTypeInterface $supportsType
     * @param StockContext $stock
     * @param Membership $membership
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SourceItemsSaveInterface $save,
        private readonly SourceItemInterfaceFactory $sourceItemFactory,
        private readonly IsSourceItemManagementAllowedForProductTypeInterface $supportsType,
        private readonly StockContext $stock,
        private readonly Membership $membership
    ) {
    }

    /**
     * Decode a source column while retaining the exact native source code.
     *
     * @param string $field
     * @return array
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Pure native source field parser.
    public static function parseField(string $field): array
    {
        foreach (self::PREFIXES as $property => $prefix) {
            if (!str_starts_with($field, $prefix)) {
                continue;
            }
            $code = substr($field, strlen($prefix));
            if ($code !== '' && mb_strlen($code) <= 255 && !preg_match('/[\x00-\x20\x7f]/', $code)) {
                return [$property, $code];
            }
        }
        return [];
    }

    /**
     * List fields from the actual source registry.
     *
     * @return array
     */
    public function available(): array
    {
        $fields = [];
        foreach ($this->sources() as $source) {
            $code = (string)$source['source_code'];
            $name = (string)$source['name'];
            if (!self::parseField(self::PREFIXES['qty'] . $code)) {
                continue;
            }
            $fields[self::PREFIXES['qty'] . $code] = (string)__('Source quantity · %1 (%2)', $name, $code);
            $fields[self::PREFIXES['status'] . $code] = (string)__('Source status · %1 (%2)', $name, $code);
        }
        return $fields;
    }

    /**
     * Canonicalize decimals within the MSI source item quantity storage range.
     *
     * @param string $property
     * @param string $input
     * @return string
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Pure quantity and status validation.
    public static function normalize(string $property, string $input): string
    {
        $value = trim($input);
        if ($property === 'status') {
            if ($value === '0' || $value === '1') {
                return $value;
            }
            throw new LocalizedException(__('Enter 0 for out of stock or 1 for in stock.'));
        }
        if (!preg_match('/^-?(?:[0-9]{1,8}(?:\.[0-9]{1,4})?|\.[0-9]{1,4})$/D', $value)) {
            throw new LocalizedException(__('Enter a source quantity with up to eight whole and four decimal digits.'));
        }

        $canonical = rtrim(rtrim(bcadd($value, '0', 4), '0'), '.');
        return $canonical === '-0' ? '0' : $canonical;
    }

    /**
     * Populate source cells and capture source identity, stock routes and reservation state.
     *
     * @param array $rows
     * @param array $fields
     * @param int $storeId
     * @param bool $lock
     * @return void
     */
    public function enrich(array &$rows, array $fields, int $storeId, bool $lock): void
    {
        if (!$fields) {
            return;
        }
        $columns = [];
        foreach ($fields as $field) {
            [$property, $code] = self::parseField($field);
            $columns[$code][$property] = $field;
        }

        $skus = array_column($rows, 'sku');
        $codes = array_map('strval', array_keys($columns));
        $sources = $this->sources($codes, $lock);
        $items = $this->items($skus, $codes, $lock);
        [$routes, $channels] = $this->stock->topology($codes, $lock);
        $reservations = $this->stock->reservationState($skus, array_keys($channels), $lock);

        foreach ($rows as &$row) {
            $sku = $row['sku'];
            $allowed = $this->supportsType->execute($row['type']);
            foreach ($columns as $code => $properties) {
                $item = $items[$sku][$code] ?? null;
                $reason = $this->readOnlyReason($storeId, $allowed, $sources[$code] ?? [], $item);
                foreach ($properties as $property => $field) {
                    $row['scope'][$field] = (string)__('Global · inventory source %1', $code);
                    $row['values'][$field] = '';
                    if ($item) {
                        try {
                            $row['values'][$field] = self::normalize($property, (string)$item[$property]);
                        } catch (LocalizedException) {
                            $reason = (string)__('Existing source data needs review in Magento Inventory.');
                        }
                        $row['state'][$field] = [
                            'item_id' => (int)$item['source_item_id'],
                            'stocks' => $routes[$code] ?? [],
                            'channels' => array_intersect_key($channels, $routes[$code] ?? []),
                            'reservations' => array_intersect_key($reservations[$sku] ?? [], $routes[$code] ?? [])
                        ];
                    }
                    if ($reason !== '') {
                        $row['blocked'][$field] = $reason;
                    }
                }
            }
        }
        unset($row);
    }

    /**
     * Show read-only salable and reservation quantities through MSI services.
     *
     * @param array $rows
     * @param int $storeId
     * @return void
     */
    public function diagnostics(array &$rows, int $storeId): void
    {
        $websites = $this->membership->websites(array_keys($rows), false);
        $resolved = [];
        foreach ($rows as $id => &$row) {
            if (!$this->supportsType->execute($row['type'])) {
                $row['inventory'] = (string)__('Per-source quantities are managed on eligible child products.');
                continue;
            }
            $row['inventory'] = $this->stock->describe($row['sku'], $websites[$id] ?? [], $storeId, $resolved);
        }
        unset($row);
    }

    /**
     * Save locked existing items through MSI, carrying the untouched quantity or status.
     *
     * @param array $changes
     * @return void
     */
    public function write(array $changes): void
    {
        $updates = $codes = [];
        foreach ($changes as $change) {
            foreach ($change['after'] as $field => $value) {
                $parsed = self::parseField($field);
                if ($parsed) {
                    [$property, $code] = $parsed;
                    $codes[$code] = (string)$code;
                    $updates[$change['sku']][$code][$property] = [
                        'before' => $change['before'][$field],
                        'after' => self::normalize($property, $value),
                        'item_id' => $change['before_state'][$field]['item_id'] ?? null
                    ];
                }
            }
        }
        if (!$updates) {
            return;
        }

        $items = $this->items(array_map('strval', array_keys($updates)), array_values($codes), true);
        $save = [];
        foreach ($updates as $sku => $sources) {
            foreach ($sources as $code => $update) {
                $item = $items[$sku][$code] ?? [];
                foreach ($update as $property => $change) {
                    if (!$item || (int)$item['source_item_id'] !== $change['item_id']
                        || self::normalize($property, (string)$item[$property]) !== $change['before']
                    ) {
                        throw new LocalizedException(__(
                            'Source %1 for %2 changed. Review the current inventory.',
                            $code,
                            $sku
                        ));
                    }
                }
                $sourceItem = $this->sourceItemFactory->create();
                $sourceItem->setSku((string)$sku);
                $sourceItem->setSourceCode((string)$code);
                $sourceItem->setQuantity((float)($update['qty']['after'] ?? $item['qty']));
                $sourceItem->setStatus((int)($update['status']['after'] ?? $item['status']));
                $save[] = $sourceItem;
            }
        }
        $this->save->execute($save);
    }

    /**
     * Find the native source records and optionally lock enabled status.
     *
     * @param string[] $codes
     * @param bool $lock
     * @return array
     */
    private function sources(array $codes = [], bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('inventory_source'),
            ['source_code', 'enabled', 'name']
        )->order('source_code')->forUpdate($lock);
        if ($codes) {
            $query->where('source_code IN (?)', $codes);
        }
        return $db->fetchAssoc($query);
    }

    /**
     * Read exact decimal values and physical item identities in one database query.
     *
     * @param string[] $skus
     * @param string[] $codes
     * @param bool $lock
     * @return array
     */
    private function items(array $skus, array $codes, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('inventory_source_item'),
            ['source_item_id', 'source_code', 'sku', 'qty' => 'quantity', 'status']
        )->where('source_code IN (?)', $codes)->where('sku IN (?)', $skus)
            ->order(['source_code', 'sku'])->forUpdate($lock);
        $items = [];
        foreach ($db->fetchAll($query) as $item) {
            $items[$item['sku']][$item['source_code']] = $item;
        }
        return $items;
    }

    /**
     * Provide a readable explanation for cells that cannot be safely updated.
     *
     * @param int $storeId
     * @param bool $allowed
     * @param array $source
     * @param array|null $item
     * @return string
     */
    private function readOnlyReason(int $storeId, bool $allowed, array $source, ?array $item): string
    {
        if ($storeId !== 0) {
            return (string)__('Switch to the default scope to edit source inventory.');
        }
        if (!$allowed) {
            return (string)__('This product type does not manage source inventory.');
        }
        if (!$source || !(int)$source['enabled']) {
            return (string)__('This inventory source is disabled or missing.');
        }
        return $item ? '' : (string)__('Assign this product to the source in Magento Inventory first.');
    }
}
