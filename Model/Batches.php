<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use Psr\Log\LoggerInterface;

class Batches
{
    private const TABLE = 'kramkit_product_grid_batch';
    private const HISTORY_PAGE_SIZE = 20;

    /**
     * @param ResourceConnection $resource
     * @param Catalog $catalog
     * @param Access $access
     * @param Planner $planner
     * @param Policy $policy
     * @param IndexerRegistry $indexers
     * @param LoggerInterface $logger
     * @param Manager $modules
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly Access $access,
        private readonly Planner $planner,
        private readonly Policy $policy,
        private readonly IndexerRegistry $indexers,
        private readonly LoggerInterface $logger,
        private readonly Manager $modules
    ) {
    }

    /**
     * List masked audit entries for export.
     *
     * @param int $page
     * @param string $sku
     * @param int $productId
     * @param int $batchId
     * @return array
     */
    public function history(int $page, string $sku = '', int $productId = 0, int $batchId = 0): array
    {
        return $this->historyPage($page, $sku, $productId, $batchId)['batches'];
    }

    /**
     * Page committed history and expose whether another visible entry exists.
     *
     * @param int $page
     * @param string $sku
     * @param int $productId
     * @param int $batchId
     * @return array
     */
    public function historyPage(int $page, string $sku = '', int $productId = 0, int $batchId = 0): array
    {
        $this->access->actor();
        $db = $this->catalog->connection();
        $table = $this->resource->getTableName(self::TABLE);
        $skip = (max(1, $page) - 1) * self::HISTORY_PAGE_SIZE;
        $filtered = $sku !== '' || $productId > 0;
        $query = $db->select()->from(['b' => $table], [
            'batch_id', 'created_at', 'admin_id', 'undo_of', 'changes', 'follow_up'
        ])->joinLeft(['u' => $table], 'u.undo_of = b.batch_id', ['reversed_by' => 'batch_id'])
            ->order('b.batch_id DESC');
        if ($batchId > 0) {
            $query->where('b.batch_id = ?', $batchId);
        }
        if ($filtered) {
            $matches = $db->select()->from($this->resource->getTableName('kramkit_product_grid_lookup'), 'batch_id');
            if ($sku !== '') {
                $matches->where('sku = ?', $sku);
            }
            if ($productId > 0) {
                $matches->where('product_id = ?', $productId);
            }
            $query->where('b.batch_id IN (?)', $matches);
        }
        // ACL masking can discard lookup matches. Count only visible matches toward a filtered page.
        $rows = [];
        $offset = $filtered ? 0 : $skip;
        $window = self::HISTORY_PAGE_SIZE + 1;
        $cursor = null;
        do {
            $chunkQuery = (clone $query)->limit($window, $offset);
            if ($cursor !== null) {
                $chunkQuery->where('b.batch_id < ?', $cursor);
            }
            $chunk = $db->fetchAll($chunkQuery);
            foreach ($chunk as $row) {
                $cursor = (int)$row['batch_id'];
                $entry = $this->historyEntry($row, $sku, $productId, $filtered);
                if ($entry === null) {
                    continue;
                }
                if ($filtered && $skip > 0) {
                    --$skip;
                    continue;
                }
                $rows[] = $entry;
                if (count($rows) === $window) {
                    break 2;
                }
            }
        } while ($filtered && count($chunk) === $window);

        return [
            'batches' => array_slice($rows, 0, self::HISTORY_PAGE_SIZE),
            'has_next' => count($rows) === $window
        ];
    }

    /**
     * Mask audit data and require a visible changed field for product searches.
     *
     * @param array $row
     * @param string $sku
     * @param int $productId
     * @param bool $filtered
     * @return array|null
     */
    private function historyEntry(array $row, string $sku, int $productId, bool $filtered): ?array
    {
        $changes = json_decode($row['changes'], true, 32, JSON_THROW_ON_ERROR);
        $display = $changes;
        if ($filtered) {
            $display = array_filter(
                $changes,
                static fn (array $change, int $id): bool => ($sku === '' || $change['sku'] === $sku)
                    && ($productId === 0 || $id === $productId),
                ARRAY_FILTER_USE_BOTH
            );
        }
        $visible = $this->visibleChanges($display);
        if ($filtered && !$visible) {
            return null;
        }
        $row['changes'] = $this->visible($display);
        $row['count'] = count($display);
        $store = (int)(reset($display)['store_id'] ?? 0);
        $row['store_id'] = $this->access->canScope($store) ? $store : null;
        $row['manual'] = $this->policy->manual($visible);
        $canAct = ($this->access->canUndo() || ($row['follow_up'] && $this->access->canApply()))
            && !$this->restricted($changes);
        $row['can_undo'] = $canAct && $this->access->canUndo() && !$row['undo_of'] && !$row['reversed_by']
            && !$this->policy->manual($changes);
        $row['can_refresh'] = $canAct && $this->access->canApply()
            && in_array($row['follow_up'], ['pending', 'failed', 'reindex', 'scheduled'], true);
        return $row;
    }

    /**
     * Find which changes can contribute to a visible search hit or recovery note.
     *
     * @param array $changes
     * @return array
     */
    private function visibleChanges(array $changes): array
    {
        $result = [];
        foreach ($changes as $id => $row) {
            if (!$this->access->canScope((int)($row['store_id'] ?? 0))) {
                continue;
            }
            $row['after'] = array_filter(
                $row['after'],
                fn (string $field): bool => $this->access->canCell($row, $field),
                ARRAY_FILTER_USE_KEY
            );
            if ($row['after']) {
                $result[$id] = $row;
            }
        }
        return $result;
    }

    /**
     * Render authorized cells and substitute placeholders for restricted values.
     *
     * @param array $changes
     * @return array
     */
    public function visible(array $changes): array
    {
        $result = [];
        foreach ($changes as $id => $row) {
            foreach (array_keys($row['after']) as $code) {
                if (!$this->access->canCell($row, $code)) {
                    $result[] = ['sku' => '—', 'field' => (string)__('Restricted'), 'before' => '—', 'after' => '—'];
                    unset($row['after'][$code], $row['before'][$code]);
                }
            }
            if ($row['after']) {
                array_push($result, ...$this->planner->describe([$id => $row]));
            }
        }
        return $result;
    }

    /**
     * Determine whether an atomic action includes any restricted cell.
     *
     * @param array $changes
     * @return bool
     */
    private function restricted(array $changes): bool
    {
        try {
            $this->access->validate($changes);
            return false;
        } catch (LocalizedException) {
            return true;
        }
    }

    /**
     * Apply an approved catalog change set with its unique request identifier.
     *
     * @param string $requestId
     * @param array $changes
     * @param bool $approved
     * @return int
     */
    public function apply(string $requestId, array $changes, bool $approved = false): int
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $requestId)) {
            throw new LocalizedException(__('The bulk edit confirmation is invalid.'));
        }
        if ($this->policy->approval($changes) && !$approved) {
            throw new LocalizedException(__('Save the changes and request a second review first.'));
        }
        return $this->commit($requestId, $changes, null);
    }

    /**
     * Record a verified reversal of an original committed batch.
     *
     * @param int $batchId
     * @return int
     */
    public function undo(int $batchId): int
    {
        return $this->commit(bin2hex(random_bytes(32)), [], $batchId);
    }

    /**
     * Verify and save all catalog and audit rows in one transaction.
     *
     * @param string $requestId
     * @param array $changes
     * @param int|null $undoOf
     * @return int
     */
    private function commit(string $requestId, array $changes, ?int $undoOf): int
    {
        $actor = $this->access->actor();
        if (!$this->access->canApply() || ($undoOf !== null && !$this->access->canUndo())) {
            throw new LocalizedException(__('You do not have permission to save these changes.'));
        }
        $db = $this->catalog->connection();
        $table = $this->resource->getTableName(self::TABLE);
        $level = $db->getTransactionLevel();
        if ($undoOf === null) {
            $existing = $this->existingBatch($requestId, $actor, $changes);
            if ($existing !== null) {
                return $existing;
            }
        }
        $db->beginTransaction();
        try {
            if ($undoOf !== null) {
                $original = $db->fetchOne($db->select()->from($table, 'changes')
                    ->where('batch_id = ?', $undoOf)->where('undo_of IS NULL')->forUpdate());
                $reversal = $db->select()->from($table, 'batch_id')->where('undo_of = ?', $undoOf);
                if (!$original || $db->fetchOne($reversal)) {
                    throw new LocalizedException(__('This batch is missing or has already been reversed.'));
                }
                $changes = $this->planner->reverse(json_decode($original, true, 32, JSON_THROW_ON_ERROR));
                if ($this->policy->manual($changes)) {
                    throw new LocalizedException(__('Reconcile inventory and create a fresh reviewed adjustment.'));
                }
                $this->access->validate($changes);
            }
            $current = $this->catalog->snapshotFor($changes, true);
            $this->planner->check($current, $changes);
            $this->catalog->validate($changes, true);
            $db->insert($table, [
                'admin_id' => $actor,
                'request_id' => $requestId,
                'undo_of' => $undoOf,
                'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
                'follow_up' => 'pending'
            ]);
            $id = (int)$db->lastInsertId($table);
            $lookup = [];
            foreach ($changes as $productId => $row) {
                $lookup[] = ['batch_id' => $id, 'product_id' => $productId, 'sku' => $row['sku']];
            }
            $db->insertMultiple($this->resource->getTableName('kramkit_product_grid_lookup'), $lookup);
            $this->catalog->write($changes, $current);
            $this->planner->check($this->catalog->snapshotFor($changes, true), $this->planner->reverse($changes), true);
            $db->commit();
        } catch (\Throwable $e) {
            while ($db->getTransactionLevel() > $level) {
                $db->rollBack();
            }
            if (!$level && $undoOf === null) {
                $existing = $this->existingBatch($requestId, $actor, $changes);
                if ($existing !== null) {
                    return $existing;
                }
            }
            throw $e;
        }
        if (!$level) {
            $this->finish($id, $changes);
        }
        return $id;
    }

    /**
     * Recognize the exact prior submission without repeating catalog writes.
     *
     * @param string $requestId
     * @param int $actor
     * @param array $changes
     * @return int|null
     */
    private function existingBatch(string $requestId, int $actor, array $changes): ?int
    {
        $db = $this->catalog->connection();
        $table = $this->resource->getTableName(self::TABLE);
        $row = $db->fetchRow($db->select()->from($table, ['batch_id', 'admin_id', 'request_id', 'changes'])
            ->where('request_id = ?', $requestId)->where('undo_of IS NULL'));
        if (!$row) {
            return null;
        }
        if ((int)$row['admin_id'] !== $actor || $row['request_id'] !== $requestId
            || $row['changes'] !== json_encode($changes, JSON_THROW_ON_ERROR)
        ) {
            throw new LocalizedException(__('This bulk edit confirmation has already been used.'));
        }
        return (int)$row['batch_id'];
    }

    /**
     * Refresh derived data after a committed write and record the result for history.
     *
     * @param int $id
     * @param array $changes
     * @param bool $retry
     * @return void
     */
    public function finish(int $id, array $changes, bool $retry = false): void
    {
        $state = null;
        try {
            $this->catalog->afterCommit($changes);
        } catch (\Throwable $e) {
            $this->logger->error('Bulk edit index refresh failed.', ['batch' => $id, 'exception' => $e]);
            $state = 'failed';
        }
        foreach ($this->affectedIndexes($changes) as $code => $ids) {
            try {
                $index = $this->indexers->get($code);
                if (!$index->isValid()) {
                    if ($state !== 'failed') {
                        $state = 'reindex';
                    }
                } elseif ($index->isScheduled()) {
                    if ($retry) {
                        $index->reindexList(array_keys($ids));
                    } else {
                        $state ??= 'scheduled';
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->error('Bulk edit could not check the index.', [
                    'batch' => $id, 'indexer' => $code, 'exception' => $e
                ]);
                $state = 'failed';
            }
        }
        try {
            $this->catalog->connection()->update(
                $this->resource->getTableName(self::TABLE),
                ['follow_up' => $state],
                ['batch_id = ?' => $id] + ($retry ? ['follow_up IS NOT NULL'] : ['follow_up = ?' => 'pending'])
            );
        } catch (\Throwable $e) {
            $this->logger->error('Could not record the index refresh status.', ['batch' => $id, 'exception' => $e]);
        }
    }

    /**
     * Identify each index's exact product or source-item targets.
     *
     * @param array $changes
     * @return array
     */
    private function affectedIndexes(array $changes): array
    {
        $indexes = [];
        foreach ($changes as $id => $row) {
            foreach (array_keys($row['after']) as $field) {
                $codes = match (true) {
                    $field === 'category_ids' => ['catalog_product_category', 'catalogsearch_fulltext'],
                    $field === 'website_ids' => [
                        'catalog_product_category', 'catalogsearch_fulltext', 'catalog_product_price'
                    ],
                    in_array($field, ['source_qty_default', 'source_status_default'], true) =>
                        ['cataloginventory_stock', 'catalogsearch_fulltext'],
                    Relations::isInventoryField($field) => ['inventory', 'catalogsearch_fulltext'],
                    default => ['catalogrule_product', 'catalog_product_price', 'catalogsearch_fulltext',
                        'catalog_product_attribute', 'catalog_product_category']
                };
                foreach ($codes as $code) {
                    $target = $code === 'inventory' ? (int)($row['after_state'][$field]['item_id'] ?? 0) : $id;
                    if ($target) {
                        $indexes[$code][$target] = true;
                    }
                }
            }
        }
        if (!$this->modules->isEnabled('Magento_CatalogRule')) {
            unset($indexes['catalogrule_product']);
        } elseif (isset($indexes['catalogrule_product'])) {
            // Process pending catalog rules before rebuilding prices.
            $indexes = ['catalogrule_product' => $indexes['catalogrule_product']] + $indexes;
        }
        if (!$this->modules->isEnabled('Magento_CatalogSearch')) {
            unset($indexes['catalogsearch_fulltext']);
        }
        return $indexes;
    }

    /**
     * Retry index and cache refresh with current permissions against the original audit record.
     *
     * @param int $id
     * @return void
     */
    public function refresh(int $id): void
    {
        $db = $this->catalog->connection();
        $json = $db->fetchOne($db->select()->from($this->resource->getTableName(self::TABLE), 'changes')
            ->where('batch_id = ?', $id)->where('follow_up IS NOT NULL'));
        if (!$json || !$this->access->canApply()) {
            throw new LocalizedException(__('No refresh is available for this batch.'));
        }
        $changes = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        $this->access->validate($changes);
        $this->finish($id, $changes, true);
    }
}
