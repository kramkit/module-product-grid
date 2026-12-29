<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Attribute;

use KramKit\ProductGrid\Model\Fields;
use Magento\Catalog\Model\Product\Attribute\Backend\Price as NativePrice;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

class Scope
{
    /**
     * @param StoreManagerInterface $storeManager
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Resolve a real store view for scoped edits.
     *
     * @param int $storeId
     * @return Store|null
     */
    public function store(int $storeId): ?Store
    {
        if ($storeId === 0) {
            return null;
        }
        $store = $this->storeManager->getStore($storeId);
        if (!$store instanceof Store || $storeId < 1 || (int)$store->getId() !== $storeId) {
            throw new LocalizedException(__('Choose a valid store view.'));
        }
        return $store;
    }

    /**
     * Locate the requested websites and their primary price-index stores.
     *
     * @param int[] $ids
     * @return array<int, Website>
     */
    public function websites(array $ids): array
    {
        return array_intersect_key($this->storeManager->getWebsites(), array_fill_keys($ids, true));
    }

    /**
     * Magento can change the price attribute scope independently of EAV setup metadata.
     *
     * @return bool
     */
    public function websitePrices(): bool
    {
        return $this->config->isSetFlag('catalog/price/scope');
    }

    /**
     * Resolve the logical scope and exact store IDs involved in a write.
     *
     * @param string $field
     * @param Attribute $attribute
     * @param Store|null $store
     * @return array
     */
    public function target(string $field, Attribute $attribute, ?Store $store): array
    {
        if (in_array($field, ['price', 'special_price'], true)
            || ltrim((string)$attribute->getBackendModel(), '\\') === NativePrice::class
        ) {
            $scope = $this->websitePrices() ? 'website' : 'global';
        } else {
            $scope = match (true) {
                $attribute->isScopeGlobal() => 'global',
                $attribute->isScopeWebsite() => 'website',
                $attribute->isScopeStore() => 'store',
                default => throw new LocalizedException(__('The %1 attribute has an unsupported scope.', $field))
            };
        }
        $storeIds = [0];
        if ($store && $scope !== 'global') {
            $storeIds = $scope === 'store'
                ? [(int)$store->getId()]
                : array_values(array_unique(array_map('intval', $store->getWebsite()->getStoreIds())));
            sort($storeIds, SORT_NUMERIC);
            if (!in_array((int)$store->getId(), $storeIds, true) || in_array(0, $storeIds, true)) {
                throw new LocalizedException(__('The selected website has an unsupported store configuration.'));
            }
        }
        return [
            'kind' => 'eav',
            'scope' => $scope,
            'attribute_id' => (int)$attribute->getId(),
            'type' => $attribute->getBackendType(),
            'website_id' => (int)$store?->getWebsiteId(),
            'store_ids' => $storeIds
        ];
    }

    /**
     * Describe affected websites, stores and relevant currencies.
     *
     * @param string $field
     * @param string $scope
     * @param Store|null $store
     * @param Website[] $websites
     * @param array $overrides
     * @return string
     */
    public function describe(
        string $field,
        string $scope,
        ?Store $store,
        array $websites,
        array $overrides = []
    ): string {
        if ($scope === 'store' && $store) {
            return (string)__('Store view %1 · %2', $store->getName(), $store->getWebsite()->getName());
        }
        $labels = [];
        $pricing = in_array($field, Fields::PRICES, true);
        foreach ($websites as $website) {
            $label = $website->getName();
            if ($pricing) {
                $label .= ' (' . $website->getBaseCurrencyCode() . ')';
            }
            $names = [];
            foreach ($website->getStores() as $view) {
                if ($store || $scope === 'global' || !array_key_exists((int)$view->getId(), $overrides)) {
                    $names[] = $view->getName();
                }
            }
            if ($names) {
                $labels[] = $label . ' · ' . implode(', ', $names);
            }
        }
        $prefix = $store ? (string)__('Website') : (string)__('Default');
        if (!$store && $websites && !$labels) {
            return (string)__('Default · no assigned store views inherit this field');
        }
        return $labels ? $prefix . ' · ' . implode(' / ', $labels) : $prefix;
    }
}
