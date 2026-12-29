<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Relation;

use Magento\Framework\App\ResourceConnection;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class StockContext
{
    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     * @param StockByWebsiteIdResolverInterface $stockResolver
     * @param GetProductSalableQtyInterface $salableQty
     * @param GetReservationsQuantityInterface $reservations
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly StockByWebsiteIdResolverInterface $stockResolver,
        private readonly GetProductSalableQtyInterface $salableQty,
        private readonly GetReservationsQuantityInterface $reservations,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Read source-to-stock and stock-to-website assignments for the reviewed sources.
     *
     * @param string[] $codes
     * @param bool $lock
     * @return array
     */
    public function topology(array $codes, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $links = $db->select()->from(
            $this->resource->getTableName('inventory_source_stock_link'),
            ['source_code', 'stock_id', 'priority']
        )->where('source_code IN (?)', $codes)->order(['source_code', 'stock_id'])->forUpdate($lock);
        $sources = $stockIds = [];
        foreach ($db->fetchAll($links) as $row) {
            $id = (int)$row['stock_id'];
            $sources[$row['source_code']][$id] = (int)$row['priority'];
            $stockIds[$id] = $id;
        }
        if (!$stockIds) {
            return [$sources, []];
        }

        $query = $db->select()->from(
            $this->resource->getTableName('inventory_stock_sales_channel'),
            ['stock_id', 'type', 'code']
        )->where('stock_id IN (?)', array_values($stockIds))
            ->order(['stock_id', 'type', 'code'])->forUpdate($lock);
        $channels = array_fill_keys($stockIds, []);
        foreach ($db->fetchAll($query) as $row) {
            $channels[(int)$row['stock_id']][$row['type']][] = (string)$row['code'];
        }
        return [$sources, $channels];
    }

    /**
     * Capture active reservation balances and activity counters under SKU and stock locks on apply.
     *
     * @param string[] $skus
     * @param int[] $stockIds
     * @param bool $lock
     * @return array
     */
    public function reservationState(array $skus, array $stockIds, bool $lock): array
    {
        if (!$stockIds) {
            return [];
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('inventory_reservation'),
            ['stock_id', 'sku', 'reservation_id', 'quantity']
        )->where('stock_id IN (?)', $stockIds)->where('sku IN (?)', $skus)
            ->order(['stock_id', 'sku', 'reservation_id'])->forUpdate($lock);

        $state = [];
        $cursor = $db->query($query);
        while ($row = $cursor->fetch(\PDO::FETCH_ASSOC)) {
            $sku = (string)$row['sku'];
            $id = (int)$row['stock_id'];
            $entry = $state[$sku][$id] ?? ['count' => 0, 'latest' => 0, 'net' => '0.0000'];
            ++$entry['count'];
            $entry['latest'] = (int)$row['reservation_id'];
            $entry['net'] = bcadd($entry['net'], (string)$row['quantity'], 4);
            $state[$sku][$id] = $entry;
        }
        $cursor->closeCursor();
        return $state;
    }

    /**
     * Show Magento's current stock-level quantities for the applicable websites.
     *
     * @param string $sku
     * @param int[] $websiteIds
     * @param int $storeId
     * @param array $resolved
     * @return string
     */
    public function describe(string $sku, array $websiteIds, int $storeId, array &$resolved): string
    {
        if ($storeId !== 0) {
            $websiteIds = array_intersect($websiteIds, [(int)$this->storeManager->getStore($storeId)->getWebsiteId()]);
        }
        $stocks = [];
        foreach ($websiteIds as $websiteId) {
            $name = (string)__('Website %1', $websiteId);
            try {
                $name = (string)$this->storeManager->getWebsite($websiteId)->getName();
                $resolved[$websiteId] ??= $this->stockResolver->execute($websiteId);
                $stock = $resolved[$websiteId];
                $id = (int)$stock->getStockId();
                $stocks[$id]['name'] = (string)$stock->getName();
                $stocks[$id]['websites'][] = $name;
            } catch (\Exception $e) {
                $this->logger->warning($e->getMessage());
                $stocks['website_' . $websiteId]['websites'] = [$name];
            }
        }
        $parts = [];
        foreach ($stocks as $id => $stock) {
            $names = implode(', ', $stock['websites']);
            if (!is_int($id)) {
                $parts[] = (string)__('Stock unavailable for %1', $names);
                continue;
            }
            $label = (string)__('%1 (%2)', $stock['name'], $names);
            $salable = $this->quantity(
                fn (): float => $this->salableQty->execute($sku, $id)
            );
            $reserved = $this->quantity(
                fn (): float => $this->reservations->execute($sku, $id)
            );
            $parts[] = (string)__('%1: salable quantity %2, reservations %3', $label, $salable, $reserved);
        }
        return $parts ? implode(' · ', $parts) : (string)__('No website stock applies in this scope.');
    }

    /**
     * Format service quantities without exposing internal index errors.
     *
     * @param callable $lookup
     * @return string
     */
    private function quantity(callable $lookup): string
    {
        try {
            return rtrim(rtrim(number_format($lookup(), 4, '.', ''), '0'), '.');
        } catch (\Exception $e) {
            $this->logger->warning($e->getMessage());
            return (string)__('Unavailable');
        }
    }
}
