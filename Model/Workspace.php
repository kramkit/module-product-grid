<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

class Workspace
{
    /**
     * @param PageFactory $pages
     * @param Catalog $catalog
     * @param Drafts $drafts
     * @param Fields $fields
     * @param Access $access
     * @param StoreManagerInterface $stores
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly PageFactory $pages,
        private readonly Catalog $catalog,
        private readonly Drafts $drafts,
        private readonly Fields $fields,
        private readonly Access $access,
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * List allowed store views with website and base currency.
     *
     * @return array
     */
    public function stores(): array
    {
        $result = $this->access->canScope(0) ? [0 => (string)__('Default values')] : [];
        foreach ($this->stores->getStores() as $store) {
            if ($this->access->canScope((int)$store->getId())) {
                $result[(int)$store->getId()] = $store->getWebsite()->getName() . ' / ' . $store->getName()
                    . ' · ' . $store->getBaseCurrencyCode();
            }
        }
        return $result;
    }

    /**
     * Offer only authorized additional columns.
     *
     * @return array
     */
    public function available(): array
    {
        return array_filter($this->fields->available(), $this->access->canField(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Resolve exact, unique SKUs without relying on database collation.
     *
     * @param string $text
     * @return array
     */
    public function lookup(string $text): array
    {
        $list = preg_split('/\r\n?|\n/', rtrim($text, "\r\n"));
        if (!$list || count($list) > Selection::LIMIT || count(array_unique($list)) !== count($list)) {
            throw new LocalizedException(__('Enter up to 50 different SKUs, one per line.'));
        }
        $db = $this->resource->getConnection();
        $pairs = $db->fetchPairs($db->select()->from(
            $this->resource->getTableName('catalog_product_entity'),
            ['sku', 'entity_id']
        )->where('sku IN (?)', $list));
        $errors = $ids = [];
        foreach ($list as $n => $sku) {
            if ($sku === '' || !isset($pairs[$sku])) {
                $errors[] = $n + 1;
            } else {
                $ids[] = (int)$pairs[$sku];
            }
        }
        if ($errors) {
            throw new LocalizedException(__('Check exact SKU spelling on lines %1.', implode(', ', $errors)));
        }
        return $ids;
    }

    /**
     * Render a fresh, scoped selection with optional draft values.
     *
     * @param array $ids
     * @param int $storeId
     * @param array $extras
     * @param array $revision
     * @return \Magento\Framework\View\Result\Page
     */
    public function open(array $ids, int $storeId, array $extras = [], array $revision = [])
    {
        $actor = $this->access->actor();
        $available = $this->available();
        $stores = $this->stores();
        if (!isset($stores[$storeId]) || count($extras) > 16 || array_diff($extras, array_keys($available))) {
            throw new LocalizedException(__('Choose an allowed scope and up to 16 additional columns.'));
        }
        $extras = array_values(array_unique($extras));
        $rows = $this->catalog->snapshot($ids, false, $storeId, $extras);
        foreach ($rows as &$row) {
            foreach (array_keys($row['values']) as $field) {
                if (!$this->access->canField($field)) {
                    unset($row['values'][$field], $row['scope'][$field], $row['inherited'][$field]);
                    $row['blocked'][$field] = (string)__('Restricted by role.');
                }
            }
            if (!$this->access->canPrice()) {
                $row['insights'] = '';
            }
        }
        unset($row);
        $page = $this->pages->create();
        $page->addHandle('kramkit_productgrid_editor_index');
        $page->setActiveMenu('Magento_Catalog::catalog_products');
        $page->getConfig()->getTitle()->prepend(__('Product Grid & Bulk Editor'));
        $page->getLayout()->getBlock('kramkit.productgrid.editor')->addData([
            'preference_key' => hash('sha256', (string)$actor),
            'rows' => $rows,
            'token' => $this->drafts->open($rows, $revision),
            'fields' => $this->fields,
            'available' => $available,
            'extras' => $extras,
            'store_id' => $storeId,
            'stores' => $stores,
            'can_apply' => $this->access->canApply() && !$revision,
            'can_price' => $this->access->canPrice(),
            'can_save' => $this->access->allows('jobs'),
            'can_schedule' => $this->access->allows('schedule'),
            'currency' => $this->stores->getStore($storeId)->getBaseCurrencyCode(),
            'title' => $revision['title'] ?? '',
            'schedule' => $revision['schedule'] ?? '',
            'initial' => $revision['initial'] ?? []
        ]);
        return $page;
    }
}
