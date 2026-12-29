<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use KramKit\ProductGrid\Model\Relation\Membership;
use Magento\Catalog\Model\Category;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/** Bounded, default-scope lookups for an editable membership column in a live selection. */
class MembershipOptions
{
    private const LIMIT = 20;

    /**
     * @param Drafts $drafts
     * @param Access $access
     * @param ResourceConnection $resource
     * @param Config $eav
     * @param Membership $membership
     */
    public function __construct(
        private readonly Drafts $drafts,
        private readonly Access $access,
        private readonly ResourceConnection $resource,
        private readonly Config $eav,
        private readonly Membership $membership
    ) {
    }

    /**
     * Accept a literal name fragment or an exact numeric ID.
     *
     * @param string $token
     * @param string $field
     * @param string $search
     * @return array
     */
    public function search(string $token, string $field, string $search): array
    {
        $search = trim($search);
        if (mb_strlen($search) > 100 || !in_array($field, [Membership::CATEGORIES, Membership::WEBSITES], true)) {
            throw new LocalizedException(__('Check the membership column and enter up to 100 characters.'));
        }
        foreach ($this->drafts->rows($token) as $row) {
            if ((int)$row['store_id'] === 0 && array_key_exists($field, $row['values'])
                && !isset($row['blocked'][$field]) && $this->access->canCell($row, $field)
            ) {
                return $this->lookup($field === Membership::CATEGORIES, $search);
            }
        }
        throw new LocalizedException(__('Open an editable membership column in All Store Views.'));
    }

    /**
     * Avoid loading the category tree or the full website list into the session.
     *
     * @param bool $categories
     * @param string $search
     * @return array
     */
    private function lookup(bool $categories, string $search): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select();
        if ($categories) {
            $id = 'c.entity_id';
            $label = 'n.value';
            $select->from(
                ['c' => $this->resource->getTableName('catalog_category_entity')],
                ['id' => 'entity_id', 'path']
            )
                ->join(
                    ['n' => $this->resource->getTableName('catalog_category_entity_varchar')],
                    'n.entity_id = c.entity_id',
                    ['label' => 'value']
                )->where('n.attribute_id = ?', (int)$this->eav->getAttribute(Category::ENTITY, 'name')->getId())
                ->where('n.store_id = ?', 0)->where('c.level > ?', 0);
        } else {
            $id = 'w.website_id';
            $label = 'w.name';
            $select->from(
                ['w' => $this->resource->getTableName('store_website')],
                ['id' => 'website_id', 'label' => 'name']
            )
                ->where('w.website_id > ?', 0);
        }
        if (preg_match('/^[0-9]{1,10}$/D', $search)) {
            $select->where($id . ' = ?', (int)$search);
        } elseif ($search !== '') {
            $literal = strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
            $select->where($label . ' LIKE ?', '%' . $literal . '%');
        }
        $rows = $db->fetchAll($select->order([$label, $id])->limit(self::LIMIT + 1));
        $more = count($rows) > self::LIMIT;
        $rows = array_slice($rows, 0, self::LIMIT);
        $parents = [];
        if ($categories) {
            foreach ($rows as $key => $row) {
                $parents[$key] = array_flip(array_slice(explode('/', $row['path']), 1, -1));
            }
        }
        $names = $parents ? $this->membership->labels($parents, 0) : [];
        $items = [];
        foreach ($rows as $key => $row) {
            $path = [];
            foreach (array_keys($parents[$key] ?? []) as $parent) {
                $path[] = $names[$parent] ?? '#' . $parent;
            }
            $path[] = $row['label'];
            $items[] = ['id' => (string)$row['id'], 'label' => implode(' / ', $path)];
        }
        return ['items' => $items, 'more' => $more];
    }
}
