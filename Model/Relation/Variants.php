<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Relation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Variants
{
    /**
     * @param ResourceConnection $resource
     * @param Membership $membership
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Membership $membership
    ) {
    }

    /**
     * Add configurable family links for the selected rows.
     *
     * @param array $rows
     * @return void
     */
    public function enrich(array &$rows): void
    {
        $links = $this->links(array_keys($rows), false);
        if (!$links) {
            return;
        }

        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('catalog_product_entity'),
            ['entity_id', 'sku', 'type_id']
        )->where('entity_id IN (?)', $this->relatedIds($links))->order('entity_id');
        $products = $db->fetchAssoc($query);

        foreach ($links as $parent => $children) {
            if (($products[$parent]['type_id'] ?? '') !== 'configurable') {
                continue;
            }
            foreach ($children as $child) {
                if (isset($rows[$parent], $products[$child])) {
                    $rows[$parent]['children'][$child] = (string)$products[$child]['sku'];
                }
                if (isset($rows[$child])) {
                    $rows[$child]['parents'][$parent] = (string)$products[$parent]['sku'];
                }
            }
        }
    }

    /**
     * Refuse website edits that would newly make a linked child unavailable on a parent's website.
     *
     * @param array $proposed
     * @param bool $lock
     * @return void
     */
    public function validateWebsites(array $proposed, bool $lock): void
    {
        if (!$proposed) {
            return;
        }
        $links = $this->links(array_keys($proposed), $lock);
        $existing = $this->membership->websites($this->relatedIds($links), $lock);

        foreach ($links as $parent => $children) {
            $oldParent = $existing[$parent] ?? [];
            $newParent = $proposed[$parent] ?? $oldParent;
            foreach ($children as $child) {
                $oldChild = $existing[$child] ?? [];
                $newChild = $proposed[$child] ?? $oldChild;
                $existingGap = array_diff($oldParent, $oldChild);
                $newGap = array_diff($newParent, $newChild, $existingGap);
                if ($newGap) {
                    throw new LocalizedException(__(
                        'Products %1 and %2 must share websites %3. Update the parent and linked product together.',
                        $parent,
                        $child,
                        implode(', ', $newGap)
                    ));
                }
            }
        }
    }

    /**
     * Read both directions of the native product relation index using their separate keys.
     *
     * @param int[] $ids
     * @param bool $lock
     * @return array
     */
    private function links(array $ids, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_product_relation');
        $links = [];
        foreach (['parent_id', 'child_id'] as $key) {
            $query = $db->select()->from($table, ['parent_id', 'child_id'])
                ->where($key . ' IN (?)', $ids)->order(['parent_id', 'child_id'])->forUpdate($lock);
            foreach ($db->fetchAll($query) as $link) {
                $links[(int)$link['parent_id']][(int)$link['child_id']] = (int)$link['child_id'];
            }
        }
        ksort($links, SORT_NUMERIC);
        foreach ($links as &$children) {
            ksort($children, SORT_NUMERIC);
        }
        unset($children);
        return $links;
    }

    /**
     * Collect unique product IDs on both sides of the edges.
     *
     * @param array $links
     * @return int[]
     */
    private function relatedIds(array $links): array
    {
        $ids = array_fill_keys(array_keys($links), true);
        foreach ($links as $children) {
            $ids += array_fill_keys($children, true);
        }
        $ids = array_keys($ids);
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
