<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;

class Selection
{
    public const LIMIT = 50;

    /**
     * @param Filter $filter
     * @param RequestInterface $request
     */
    public function __construct(private readonly Filter $filter, private readonly RequestInterface $request)
    {
    }

    /**
     * Reconstruct the native product selection and preserve all provider filters.
     *
     * @param int $limit
     * @return Collection
     */
    public function provider(int $limit = self::LIMIT): Collection
    {
        $selected = $this->request->getParam('selected');
        $excluded = $this->request->getParam('excluded');
        $filters = $this->request->getParam('filters', []);
        if ($this->request->getParam('namespace') !== 'product_listing' || !is_array($filters)
            || ($selected === null) === ($excluded === null)
        ) {
            throw new LocalizedException(__('Choose products from the Products grid.'));
        }
        if ($selected !== null || $excluded !== 'false') {
            $ids = $selected ?? $excluded;
            if (!is_array($ids) || !$ids || count($ids) > $limit) {
                throw new LocalizedException(__('Select or exclude between 1 and %1 products.', $limit));
            }
            foreach ($ids as $id) {
                if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)) {
                    throw new LocalizedException(__('Invalid product selection.'));
                }
            }
        }

        // Let the native provider resolve the grid search, filters and exclusions, with a hard SQL limit.
        $component = $this->filter->getComponent();
        if ($excluded === 'false') {
            // Magento skips initializing the provider when every filtered row is selected.
            $this->filter->prepareComponent($component);
        } else {
            $this->filter->applySelectionOnTargetProvider();
        }
        $collection = $component->getContext()->getDataProvider()->getCollection();
        if (!$collection instanceof Collection) {
            throw new LocalizedException(__('This product grid provider is not supported.'));
        }
        // Keep explicit exclusions even if an extension intercepts the provider's primary-key filter.
        if (is_array($excluded)) {
            $collection->getSelect()->where('e.entity_id NOT IN (?)', $excluded);
        }
        return $collection;
    }

    /**
     * Validate the store filter passed by the product listing.
     *
     * @return int
     */
    public function storeId(): int
    {
        $filters = $this->request->getParam('filters', []);
        $value = $filters['store_id'] ?? 0;
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{0,5}$/D', (string)$value)) {
            throw new LocalizedException(__('Select a valid store view.'));
        }
        return (int)$value;
    }

    /**
     * Validate native membership for an interactive selection with an overflow sentinel.
     *
     * @return array
     */
    public function resolve(): array
    {
        $collection = $this->provider();
        $selected = $this->request->getParam('selected');
        $result = array_map('intval', $collection->getAllIds(self::LIMIT + 1));
        if (!$result || count($result) > self::LIMIT) {
            throw new LocalizedException(__('Narrow the selection to between 1 and %1 products.', self::LIMIT));
        }
        if ($selected !== null && (array_diff($selected, $result) || array_diff($result, $selected))) {
            throw new LocalizedException(__('Some products no longer match the grid. Refresh your selection.'));
        }
        sort($result, SORT_NUMERIC);
        return $result;
    }
}
