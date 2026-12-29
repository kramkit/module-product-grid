<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Relation;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Website\Link as WebsiteLink;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Membership
{
    public const CATEGORIES = 'category_ids';
    public const WEBSITES = 'website_ids';

    /**
     * @param ResourceConnection $resource
     * @param CollectionFactory $categoryCollection
     * @param WebsiteLink $websiteLink
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CollectionFactory $categoryCollection,
        private readonly WebsiteLink $websiteLink
    ) {
    }

    /**
     * Parse a category or website ID list within its native integer range.
     *
     * @param string $value
     * @param string $field
     * @return int[]
     */
    public function ids(string $value, string $field): array
    {
        if (trim($value) === '') {
            return [];
        }

        $maximum = $field === self::WEBSITES ? 65535 : 4294967295;
        $ids = [];
        foreach (explode(',', trim($value)) as $token) {
            $token = trim($token);
            if (!preg_match('/^[0-9]{1,10}$/D', $token) || (int)$token < 1 || (int)$token > $maximum) {
                throw new LocalizedException(__('Use a comma-separated list of positive IDs.'));
            }
            $ids[(int)$token] = (int)$token;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * Convert append, remove and replace operations to an exact membership.
     *
     * @param string $field
     * @param string $input
     * @param string $current
     * @return string
     */
    public function normalize(string $field, string $input, string $current): string
    {
        $input = trim($input);
        $operator = $input[0] ?? '';
        if ($operator !== '+' && $operator !== '-') {
            return implode(',', $this->ids($input, $field));
        }

        $ids = $this->ids(substr($input, 1), $field);
        if (!$ids) {
            throw new LocalizedException(__('Enter at least one ID after the membership operation.'));
        }
        $assigned = $this->ids($current, $field);
        $result = $operator === '+' ? array_unique(array_merge($assigned, $ids)) : array_diff($assigned, $ids);
        sort($result, SORT_NUMERIC);
        return implode(',', $result);
    }

    /**
     * Project the resulting category positions for exact verification and reversal.
     *
     * @param string $value
     * @param array $before
     * @return array
     */
    public function categoryState(string $value, array $before): array
    {
        $positions = [];
        foreach ($this->ids($value, self::CATEGORIES) as $id) {
            $positions[$id] = $before['positions'][$id] ?? 0;
        }
        return ['positions' => $positions];
    }

    /**
     * Read selected products' category links with original positions.
     *
     * @param int[] $productIds
     * @param bool $lock
     * @return array
     */
    public function categories(array $productIds, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('catalog_category_product'),
            ['product_id', 'category_id', 'position']
        )->where('product_id IN (?)', $productIds)->order(['product_id', 'category_id'])->forUpdate($lock);

        $categories = [];
        foreach ($db->fetchAll($query) as $link) {
            $categories[(int)$link['product_id']][(int)$link['category_id']] = (int)$link['position'];
        }
        return $categories;
    }

    /**
     * Read website links in stable order, optionally locking memberships before a write.
     *
     * @param int[] $productIds
     * @param bool $lock
     * @return array
     */
    public function websites(array $productIds, bool $lock): array
    {
        if (!$productIds) {
            return [];
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('catalog_product_website'),
            ['product_id', 'website_id']
        )->where('product_id IN (?)', $productIds)->order(['product_id', 'website_id'])->forUpdate($lock);

        $websites = [];
        foreach ($db->fetchAll($query) as $link) {
            $websites[(int)$link['product_id']][] = (int)$link['website_id'];
        }
        return $websites;
    }

    /**
     * Load names of linked categories in the requested store with Magento's default fallback.
     *
     * @param array $categories
     * @param int $storeId
     * @return array
     */
    public function labels(array $categories, int $storeId): array
    {
        $ids = [];
        foreach ($categories as $positions) {
            $ids += $positions;
        }
        if (!$ids) {
            return [];
        }

        $collection = $this->categoryCollection->create()->setStoreId($storeId);
        $collection->addAttributeToSelect('name')->addIdFilter(array_keys($ids));
        $labels = [];
        foreach ($collection as $category) {
            $name = (string)$category->getName();
            if ($name !== '') {
                $labels[(int)$category->getId()] = $name;
            }
        }
        return $labels;
    }

    /**
     * Ensure every proposed category or website exists, locking the referenced entities for writes.
     *
     * @param string $field
     * @param int[] $ids
     * @param bool $lock
     * @return void
     */
    public function validateTargets(string $field, array $ids, bool $lock): void
    {
        if (!$ids) {
            return;
        }
        $db = $this->resource->getConnection();
        [$name, $key] = $field === self::WEBSITES
            ? ['store_website', 'website_id']
            : ['catalog_category_entity', 'entity_id'];
        $query = $db->select()->from($this->resource->getTableName($name), $key)
            ->where($key . ' IN (?)', $ids)->order($key)->forUpdate($lock);
        $missing = array_diff($ids, $db->fetchCol($query));
        if ($missing) {
            $list = implode(', ', $missing);
            throw new LocalizedException($field === self::WEBSITES
                ? __('Unknown website IDs: %1.', $list)
                : __('Unknown category IDs: %1.', $list));
        }
    }

    /**
     * Persist only changed links, preserving positions of links that stay assigned.
     *
     * @param int $productId
     * @param array $before
     * @param array $after
     * @return void
     */
    public function writeCategories(int $productId, array $before, array $after): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_category_product');
        $removed = array_diff_key($before, $after);
        if ($removed) {
            $db->delete($table, ['product_id = ?' => $productId, 'category_id IN (?)' => array_keys($removed)]);
        }
        $added = [];
        foreach (array_diff_key($after, $before) as $categoryId => $position) {
            $added[] = ['product_id' => $productId, 'category_id' => $categoryId, 'position' => $position];
        }
        if ($added) {
            $db->insertMultiple($table, $added);
        }
    }

    /**
     * Persist website membership through Magento's website link resource.
     *
     * @param int $productId
     * @param int[] $websiteIds
     * @return void
     */
    public function writeWebsites(int $productId, array $websiteIds): void
    {
        $this->websiteLink->updateProductWebsite($productId, $websiteIds);
    }
}
