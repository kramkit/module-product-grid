<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Attribute;

use Magento\Catalog\Model\Attribute\Backend\DefaultBackend as CatalogDefaultBackend;
use Magento\Catalog\Model\Attribute\Backend\Startdate;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Backend\Price as NativePrice;
use Magento\Catalog\Model\Product\Attribute\Backend\Tierprice;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Eav\SpecialFromDate;
use Magento\Catalog\Model\ResourceModel\Eav\SpecialToDate;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Eav\Model\Config;
use Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend;
use Magento\Eav\Model\Entity\Attribute\Backend\Datetime;
use Magento\Eav\Model\Entity\Attribute\Backend\DefaultBackend;
use Magento\Eav\Model\Entity\Attribute\Frontend\DefaultFrontend;
use Magento\Eav\Model\Entity\Attribute\Source\Boolean;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Metadata
{
    private const INPUTS = [
        'text' => ['varchar', 'int', 'decimal'],
        'textarea' => ['text', 'varchar'],
        'select' => ['int'],
        'boolean' => ['int'],
        'multiselect' => ['varchar', 'text'],
        'date' => ['datetime'],
        'price' => ['decimal']
    ];

    private const RESERVED = [
        'url_key', 'url_path', 'sku', 'media_gallery', 'image', 'small_image', 'thumbnail', 'swatch_image',
        'options_container', 'custom_layout', 'custom_layout_update', 'custom_layout_update_file',
        'custom_design', 'category_ids', 'website_ids', 'tier_price', 'product_has_weight'
    ];

    private const DEFAULT_BACKENDS = ['', CatalogDefaultBackend::class, DefaultBackend::class];

    private const NATIVE = [
        'name' => ['text', DefaultBackend::class, '', '', 'validate-length maximum-length-255'],
        'price' => ['price', NativePrice::class, '', '', ''],
        'status' => ['select', DefaultBackend::class, Product\Attribute\Source\Status::class, '', ''],
        'visibility' => ['select', DefaultBackend::class, Product\Visibility::class, '', ''],
        'special_price' => ['price', NativePrice::class, '', '', ''],
        'special_from_date' => ['date', Startdate::class, '', SpecialFromDate::class, ''],
        'special_to_date' => ['date', Datetime::class, '', SpecialToDate::class, ''],
        'tier_price' => ['text', Tierprice::class, '', '', '']
    ];

    /** @var array<string, Attribute|null> */
    private array $custom = [];

    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param CollectionFactory $collectionFactory
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * Find standard user-defined EAV fields by code and input/behavior.
     *
     * @return array<string, string>
     */
    public function available(): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('main_table.is_user_defined', 1);
        $labels = [];
        foreach ($collection as $attribute) {
            if ($this->supports($attribute)) {
                $labels[$attribute->getAttributeCode()] = (string)$attribute->getFrontendLabel();
            }
        }
        asort($labels, SORT_NATURAL | SORT_FLAG_CASE);
        return $labels;
    }

    /**
     * Resolve an editable attribute against the standard product storage tables.
     *
     * @param string $code
     * @param string|null $type
     * @return Attribute
     */
    public function attribute(string $code, ?string $type = null): Attribute
    {
        $attribute = $type === null ? $this->custom($code) : $this->config->getAttribute(Product::ENTITY, $code);
        if (!$attribute instanceof Attribute || !$attribute->getId()
            || ($type !== null && ($attribute->getBackendType() !== $type || !$this->native($code, $attribute)))
        ) {
            throw new LocalizedException(__('The %1 attribute has unsupported storage or behavior.', $code));
        }
        return $attribute;
    }

    /**
     * Return eligible custom metadata on demand for history and discrete edits.
     *
     * @param string $code
     * @return Attribute|null
     */
    public function custom(string $code): ?Attribute
    {
        if (!array_key_exists($code, $this->custom)) {
            $attribute = $this->config->getAttribute(Product::ENTITY, $code);
            $this->custom[$code] = $attribute instanceof Attribute && $this->supports($attribute) ? $attribute : null;
        }
        return $this->custom[$code];
    }

    /**
     * Read source options without treating a placeholder as a real choice.
     *
     * @param Attribute $attribute
     * @return array<int, string>
     */
    public function options(Attribute $attribute): array
    {
        if (!in_array($attribute->getFrontendInput(), ['boolean', 'select', 'multiselect'], true)) {
            return [];
        }
        $options = [];
        foreach ($attribute->getSource()->getAllOptions() as $option) {
            if ((string)$option['value'] !== '') {
                $options[(int)$option['value']] = (string)$option['label'];
            }
        }
        return $options;
    }

    /**
     * Restrict raw writes to native types, sources and backends with reversible values.
     *
     * @param Attribute $attribute
     * @return bool
     */
    private function supports(Attribute $attribute): bool
    {
        $input = $attribute->getFrontendInput();
        $code = $attribute->getAttributeCode();
        $backend = ltrim((string)$attribute->getBackendModel(), '\\');
        $source = ltrim((string)$attribute->getSourceModel(), '\\');
        return $attribute->getId() && $attribute->getIsUserDefined() && !$attribute->getIsUnique()
            && !in_array($code, self::RESERVED, true)
            && preg_match('/\A[a-z][a-z0-9_]{0,59}\z/', $code)
            && in_array($attribute->getBackendType(), self::INPUTS[$input] ?? [], true)
            && in_array(
                $backend,
                [...self::DEFAULT_BACKENDS, ArrayBackend::class, Datetime::class, NativePrice::class],
                true
            )
            && ($backend !== NativePrice::class || $input === 'price')
            && ($backend !== ArrayBackend::class || $input === 'multiselect')
            && ($backend !== Datetime::class || $input === 'date')
            && in_array($source, ['', Table::class, Boolean::class], true)
            && in_array(ltrim((string)$attribute->getAttributeModel(), '\\'), ['', Attribute::class], true)
            && in_array(ltrim((string)$attribute->getFrontendModel(), '\\'), ['', DefaultFrontend::class], true)
            && !$attribute->getData('frontend_class')
            && !$attribute->getData('validate_rules')
            && $this->standardStorage($attribute);
    }

    /**
     * Reject replaced core attribute handlers and validations before a raw write.
     *
     * @param string $code
     * @param Attribute $attribute
     * @return bool
     */
    private function native(string $code, Attribute $attribute): bool
    {
        if (!isset(self::NATIVE[$code])) {
            return false;
        }
        [$input, $backend, $source, $model, $validation] = self::NATIVE[$code];
        $backendModel = ltrim((string)$attribute->getBackendModel(), '\\');
        return $attribute->getFrontendInput() === $input
            && ($backendModel === $backend
                || ($backend === DefaultBackend::class && in_array($backendModel, self::DEFAULT_BACKENDS, true)))
            && ltrim((string)$attribute->getSourceModel(), '\\') === $source
            && in_array(ltrim((string)$attribute->getAttributeModel(), '\\'), ['', Attribute::class, $model], true)
            && in_array(ltrim((string)$attribute->getFrontendModel(), '\\'), ['', DefaultFrontend::class], true)
            && in_array((string)$attribute->getData('frontend_class'), ['', $validation], true)
            && !$attribute->getIsUnique()
            && !$attribute->getData('validate_rules')
            && $this->standardStorage($attribute);
    }

    /**
     * Check the resolved storage rather than assuming the standard table.
     *
     * @param Attribute $attribute
     * @return bool
     */
    private function standardStorage(Attribute $attribute): bool
    {
        return in_array($attribute->getBackendType(), ['varchar', 'text', 'int', 'decimal', 'datetime'], true)
            && $attribute->getBackendTable() === $this->resource->getTableName(
                'catalog_product_entity_' . $attribute->getBackendType()
            );
    }
}
