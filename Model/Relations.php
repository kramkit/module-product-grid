<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use KramKit\ProductGrid\Model\Relation\Inventory;
use KramKit\ProductGrid\Model\Relation\Membership;
use KramKit\ProductGrid\Model\Relation\MembershipIndexes;
use KramKit\ProductGrid\Model\Relation\Variants;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Relations
{
    /**
     * @param ResourceConnection $resource
     * @param Access $access
     * @param Membership $membership
     * @param Variants $variants
     * @param Inventory $inventory
     * @param MembershipIndexes $indexes
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Access $access,
        private readonly Membership $membership,
        private readonly Variants $variants,
        private readonly Inventory $inventory,
        private readonly MembershipIndexes $indexes
    ) {
    }

    /**
     * List authorized global association and source columns.
     *
     * @return array
     */
    public function available(): array
    {
        if (!$this->access->canScope(0)) {
            return [];
        }
        $fields = [
            Membership::CATEGORIES => (string)__('Category IDs'),
            Membership::WEBSITES => (string)__('Website IDs')
        ] + $this->inventory->available();
        return array_filter($fields, fn (string $field): bool => $this->access->canField($field), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Check whether a field belongs to a relation adapter.
     *
     * @param string $field
     * @return bool
     */
    public function supports(string $field): bool
    {
        return $field === Membership::CATEGORIES || $field === Membership::WEBSITES || self::isInventoryField($field);
    }

    /**
     * Detect batches that require manual inventory reconciliation before a corrective edit.
     *
     * @param string $field
     * @return bool
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Pure batch metadata classifier.
    public static function isInventoryField(string $field): bool
    {
        return Inventory::parseField($field) !== [];
    }

    /**
     * Read global relations and optional diagnostics for the selected products.
     *
     * @param array $rows
     * @param string[] $extras
     * @param int $storeId
     * @param bool $lock
     * @return void
     */
    public function enrich(array &$rows, array $extras, int $storeId, bool $lock): void
    {
        if (!$rows) {
            return;
        }
        $canReadGlobal = $this->access->canScope(0);
        $fields = $canReadGlobal
            ? array_filter($extras, fn (string $field): bool => $this->access->canField($field))
            : [];
        $showCategories = !$lock && $canReadGlobal && $this->access->canField(Membership::CATEGORIES);
        if ($showCategories || in_array(Membership::CATEGORIES, $fields, true)) {
            $categories = $this->membership->categories(array_keys($rows), $lock);
            $names = $showCategories ? $this->membership->labels($categories, $storeId) : [];
            foreach ($rows as $id => &$row) {
                $positions = $categories[$id] ?? [];
                if (in_array(Membership::CATEGORIES, $fields, true)) {
                    $this->membershipCell($row, Membership::CATEGORIES, array_keys($positions), $storeId);
                    $row['state'][Membership::CATEGORIES] = ['positions' => $positions];
                }
                if ($showCategories) {
                    $row['categories'] = [];
                    foreach (array_keys($positions) as $categoryId) {
                        $row['categories'][$categoryId] = $names[$categoryId] ?? (string)__('Category %1', $categoryId);
                    }
                }
            }
            unset($row);
        }
        if (in_array(Membership::WEBSITES, $fields, true)) {
            $websites = $this->membership->websites(array_keys($rows), $lock);
            foreach ($rows as $id => &$row) {
                $this->membershipCell($row, Membership::WEBSITES, $websites[$id] ?? [], $storeId);
                $row['state'][Membership::WEBSITES] = [];
                if (in_array(0, $websites[$id] ?? [], true)) {
                    $row['blocked'][Membership::WEBSITES] = (string)__('Review the existing website links in Magento.');
                }
            }
            unset($row);
        }
        $sources = array_filter($fields, self::isInventoryField(...));
        $this->inventory->enrich($rows, $sources, $storeId, $lock);
        if (!$lock) {
            $this->variants->enrich($rows);
            if ($sources && $this->access->canField('source_qty_default')) {
                $this->inventory->diagnostics($rows, $storeId);
            }
        }
    }

    /**
     * Normalize a requested operation against the exact membership or source field.
     *
     * @param string $field
     * @param string $value
     * @param array $row
     * @return string
     */
    public function normalize(string $field, string $value, array $row): string
    {
        if ($field === Membership::CATEGORIES || $field === Membership::WEBSITES) {
            return $this->membership->normalize($field, $value, $row['values'][$field] ?? '');
        }
        $source = Inventory::parseField($field);
        if ($source) {
            return Inventory::normalize($source[0], $value);
        }
        throw new LocalizedException(__('This relation field is unsupported.'));
    }

    /**
     * Predict the post-write state expected under the same lock.
     *
     * @param string $field
     * @param string $value
     * @param array $beforeState
     * @return array
     */
    public function plan(string $field, string $value, array $beforeState): array
    {
        return $field === Membership::CATEGORIES
            ? $this->membership->categoryState($value, $beforeState)
            : $beforeState;
    }

    /**
     * Validate combined membership changes against existing targets and family availability.
     *
     * @param array $changes
     * @param bool $lock
     * @return void
     */
    public function validate(array $changes, bool $lock = false): void
    {
        $targets = $websites = [];
        foreach ($changes as $id => $row) {
            foreach ($row['after'] as $field => $value) {
                if (!$this->supports($field)) {
                    continue;
                }
                if ((int)($row['store_id'] ?? 0) !== 0 || !$this->access->canScope(0)
                    || !$this->access->canField($field)
                ) {
                    throw new LocalizedException(__('You do not have permission to change this global relation.'));
                }
                if ($field !== Membership::CATEGORIES && $field !== Membership::WEBSITES) {
                    continue;
                }
                $ids = $this->membership->ids($value, $field);
                foreach ($ids as $targetId) {
                    $targets[$field][$targetId] = $targetId;
                }
                if ($field === Membership::WEBSITES) {
                    $websites[(int)$id] = $ids;
                }
            }
        }
        foreach ($targets as $field => $ids) {
            $this->membership->validateTargets($field, array_values($ids), $lock);
        }
        $this->variants->validateWebsites($websites, $lock);
    }

    /**
     * Apply checked relations in the enclosing catalog and audit transaction.
     *
     * @param array $changes
     * @return void
     */
    public function write(array $changes): void
    {
        if ($this->resource->getConnection()->getTransactionLevel() < 1) {
            throw new LocalizedException(__('Relation changes require a catalog transaction.'));
        }
        $this->validate($changes, true);
        foreach ($changes as $id => $change) {
            if (isset($change['after'][Membership::CATEGORIES])) {
                $before = $change['before_state'][Membership::CATEGORIES]['positions'];
                $after = $change['after_state'][Membership::CATEGORIES]['positions'];
                $this->membership->writeCategories((int)$id, $before, $after);
            }
            if (isset($change['after'][Membership::WEBSITES])) {
                $ids = $this->membership->ids($change['after'][Membership::WEBSITES], Membership::WEBSITES);
                $this->membership->writeWebsites((int)$id, $ids);
            }
        }
        $this->inventory->write($changes);
    }

    /**
     * Refresh relation indexes and cache entries after committing the catalog rows.
     *
     * @param array $changes
     * @return void
     */
    public function afterCommit(array $changes): void
    {
        $this->indexes->refresh($changes);
    }

    /**
     * Record global membership and expose the field's scope.
     *
     * @param array $row
     * @param string $field
     * @param int[] $ids
     * @param int $storeId
     * @return void
     */
    private function membershipCell(array &$row, string $field, array $ids, int $storeId): void
    {
        $row['values'][$field] = implode(',', $ids);
        $row['scope'][$field] = (string)__('Global · all store views');
        if ($storeId !== 0) {
            $row['blocked'][$field] = (string)__('Switch to the default scope to edit membership.');
        }
    }
}
