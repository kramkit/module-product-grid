<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Relation;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Indexer\Product\Category as CategoryIndexer;
use Magento\Catalog\Model\Product;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContextFactory;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use Psr\Log\LoggerInterface;

class MembershipIndexes
{
    /**
     * @param IndexerRegistry $indexers
     * @param ManagerInterface $events
     * @param CacheContextFactory $cacheFactory
     * @param LoggerInterface $logger
     * @param Manager $modules
     */
    public function __construct(
        private readonly IndexerRegistry $indexers,
        private readonly ManagerInterface $events,
        private readonly CacheContextFactory $cacheFactory,
        private readonly LoggerInterface $logger,
        private readonly Manager $modules
    ) {
    }

    /**
     * Refresh affected indexes or let Magento's materialized views process scheduled changes.
     *
     * @param array $changes
     * @return void
     */
    public function refresh(array $changes): void
    {
        $products = $websites = $categories = $sourceItems = $defaultStock = $inventoryProducts = [];
        foreach ($changes as $id => $change) {
            if (isset($change['after'][Membership::CATEGORIES])) {
                $products[$id] = (int)$id;
                $categories += $change['before_state'][Membership::CATEGORIES]['positions']
                    + $change['after_state'][Membership::CATEGORIES]['positions'];
            }
            if (isset($change['after'][Membership::WEBSITES])) {
                $products[$id] = $websites[$id] = (int)$id;
            }
            foreach (array_keys($change['after']) as $field) {
                $source = Inventory::parseField($field);
                if (!$source) {
                    continue;
                }
                $inventoryProducts[$id] = (int)$id;
                if ($source[1] === 'default') {
                    $defaultStock[$id] = (int)$id;
                } else {
                    $item = $change['after_state'][$field]['item_id'];
                    $sourceItems[$item] = $item;
                }
            }
        }
        $affected = $products + $inventoryProducts;
        if (!$affected) {
            return;
        }

        $indexes = [
            CategoryIndexer::INDEXER_ID => $products,
            'catalog_product_price' => $websites,
            'cataloginventory_stock' => $defaultStock,
            'inventory' => $sourceItems
        ];
        if ($this->modules->isEnabled('Magento_CatalogSearch')) {
            $indexes['catalogsearch_fulltext'] = $affected;
        }
        $failure = null;
        foreach ($indexes as $code => $ids) {
            if ($ids) {
                try {
                    $this->reindex($code, array_values($ids));
                } catch (\Throwable $e) {
                    $failure ??= $e;
                }
            }
        }

        try {
            if ($websites) {
                $this->events->dispatch('catalog_product_to_website_change', ['products' => array_values($websites)]);
            }
            $context = $this->cacheFactory->create();
            $context->registerEntities(Product::CACHE_TAG, array_values($affected));
            $context->registerEntities(Category::CACHE_TAG, array_keys($categories));
            $this->events->dispatch('clean_cache_by_tags', ['object' => $context]);
        } catch (\Throwable $e) {
            $this->logger->critical('Could not refresh product membership caches.', ['exception' => $e]);
            $failure ??= $e;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Record failed incremental work for Magento's full reindex path.
     *
     * @param string $code
     * @param int[] $ids
     * @return void
     */
    private function reindex(string $code, array $ids): void
    {
        $indexer = null;
        try {
            $indexer = $this->indexers->get($code);
            if (!$indexer->isScheduled()) {
                $indexer->reindexList($ids);
            }
        } catch (\Throwable $e) {
            $this->logger->critical('Could not reindex product membership.', ['indexer' => $code, 'exception' => $e]);
            if ($indexer === null) {
                throw $e;
            }
            try {
                $indexer->invalidate();
            } catch (\Throwable $invalidateError) {
                $this->logger->critical('Could not invalidate the index.', ['exception' => $invalidateError]);
                throw $e;
            }
        }
    }
}
