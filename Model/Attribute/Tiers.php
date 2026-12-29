<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Attribute;

use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

class Tiers
{
    public const FIELD = 'tier_price';
    private const TABLE = 'catalog_product_entity_tier_price';

    /** @var array|null */
    private ?array $groupLabels = null;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Return valid customer-group IDs and their labels.
     *
     * @return array
     */
    public function groups(): array
    {
        $db = $this->resource->getConnection();
        return $this->groupLabels ??= $db->fetchPairs(
            $db->select()->from(
                $this->resource->getTableName('customer_group'),
                ['customer_group_id', 'customer_group_code']
            )
        );
    }

    /**
     * Validate and canonicalize the complete tier list for one website ID.
     *
     * @param string $input
     * @return string
     */
    public function normalize(string $input): string
    {
        return $this->format($this->parse($input));
    }

    /**
     * Read exact tier state for the selected website ID in a bounded query.
     *
     * @param AdapterInterface $db
     * @param int[] $ids
     * @param int[] $websiteIds
     * @param bool $lock
     * @return array
     */
    public function read(AdapterInterface $db, array $ids, array $websiteIds, bool $lock): array
    {
        $select = $db->select()->from($this->resource->getTableName(self::TABLE), [
            'entity_id', 'website_id', 'all_groups', 'customer_group_id', 'qty', 'value', 'percentage_value'
        ])->where('entity_id IN (?)', $ids)->where('website_id IN (?)', $websiteIds)
            ->order(['entity_id', 'customer_group_id', 'qty'])->forUpdate($lock);
        $data = [];
        foreach ($db->fetchAll($select) as $row) {
            $data[(int)$row['entity_id']][(int)$row['website_id']][] = $row;
        }
        return $data;
    }

    /**
     * Preserve the customer group, price type and exact stored precision.
     *
     * @param array $rows
     * @return string
     */
    public function format(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $allGroups = (int)$row['all_groups'];
            if (!in_array($allGroups, [0, 1], true)
                || ($row['percentage_value'] !== null && bccomp((string)$row['value'], '0', 6) !== 0)
                || ($allGroups && (int)$row['customer_group_id'] !== GroupInterface::NOT_LOGGED_IN_ID)
            ) {
                throw new LocalizedException(__('Existing tier prices contain unsupported data.'));
            }
            $group = $allGroups ? 'ALL' : $row['customer_group_id'];
            $price = $row['percentage_value'] !== null
                ? $this->trimDecimal((string)$row['percentage_value']) . '%'
                : $this->trimDecimal((string)$row['value']);
            $lines[] = $group . ',' . $this->trimDecimal((string)$row['qty']) . ',' . $price;
        }
        sort($lines, SORT_NATURAL);
        return implode("\n", $lines);
    }

    /**
     * Update or remove only tier rows in the selected scope.
     *
     * @param AdapterInterface $db
     * @param int $productId
     * @param int $websiteId
     * @param string $before
     * @param string $after
     * @return void
     */
    public function write(AdapterInterface $db, int $productId, int $websiteId, string $before, string $after): void
    {
        $table = $this->resource->getTableName(self::TABLE);
        $original = $this->parse($before);
        $proposed = $this->parse($after);
        foreach (array_diff_key($original, $proposed) as $row) {
            $db->delete($table, [
                'entity_id = ?' => $productId,
                'website_id = ?' => $websiteId,
                'all_groups = ?' => $row['all_groups'],
                'customer_group_id = ?' => $row['customer_group_id'],
                'qty = ?' => $row['qty'],
            ]);
        }
        $updates = [];
        foreach ($proposed as $key => $row) {
            if (($original[$key] ?? null) !== $row) {
                $updates[] = $row + ['entity_id' => $productId, 'website_id' => $websiteId];
            }
        }
        if ($updates) {
            $db->insertOnDuplicate($table, $updates, ['value', 'percentage_value']);
        }
    }

    /**
     * Validate group and quantity keys and fixed or percentage amounts.
     *
     * @param string $input
     * @return array
     */
    private function parse(string $input): array
    {
        if (trim($input) === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($input));
        if (count($lines) > 1000) {
            throw new LocalizedException(__('Enter at most 1000 tier prices for this scope.'));
        }
        $groups = $this->groups();
        $rows = [];
        foreach ($lines as $index => $line) {
            $parts = array_map('trim', explode(',', $line));
            if (count($parts) !== 3 || ($parts[0] !== 'ALL' && !isset($groups[$parts[0]]))) {
                throw new LocalizedException(
                    __('Tier line %1 needs a valid group ID or ALL, quantity and price.', $index + 1)
                );
            }
            [$group, $quantity, $price] = $parts;
            $quantity = $this->decimal($quantity, 8, 4);
            if (bccomp($quantity, '1', 4) < 0) {
                throw new LocalizedException(__('Tier quantities must be at least one.'));
            }
            $percent = null;
            if (str_ends_with($price, '%')) {
                $percent = $this->decimal(substr($price, 0, -1), 3, 2);
                $price = '0';
                if (bccomp($percent, '100', 2) > 0) {
                    throw new LocalizedException(__('Tier discounts must not exceed 100 percent.'));
                }
            }
            $key = $group . ',' . $quantity;
            if (isset($rows[$key])) {
                throw new LocalizedException(__('Tier line %1 repeats a group and quantity.', $index + 1));
            }
            $rows[$key] = [
                'all_groups' => (int)($group === 'ALL'),
                'customer_group_id' => $group === 'ALL' ? GroupInterface::NOT_LOGGED_IN_ID : (int)$group,
                'qty' => $quantity, 'value' => $this->decimal($price, 14, 6), 'percentage_value' => $percent
            ];
        }
        return $rows;
    }

    /**
     * Canonicalize a nonnegative decimal for an exact database round trip.
     *
     * @param string $value
     * @param int $precision
     * @param int $scale
     * @return string
     */
    private function decimal(string $value, int $precision, int $scale): string
    {
        if (!preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $value)) {
            throw new LocalizedException(__('Enter nonnegative decimal quantities and prices.'));
        }
        $value = $this->trimDecimal($value);
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        if (strlen($whole) > $precision || strlen($fraction) > $scale) {
            throw new LocalizedException(__('A tier quantity or price exceeds the supported precision.'));
        }
        return $value;
    }

    /**
     * Drop insignificant zeros.
     *
     * @param string $value
     * @return string
     */
    private function trimDecimal(string $value): string
    {
        $value = ltrim($value, '0');
        return (str_starts_with($value, '.') || $value === '' ? '0' : '')
            . (str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value);
    }
}
