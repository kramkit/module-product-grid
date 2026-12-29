<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Attribute\Metadata;
use Magento\Catalog\Model\Attribute\Backend\DefaultBackend as CatalogDefaultBackend;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class AttributeMetadataTest extends TestCase
{
    public function testBuiltInAttributeWithReplacedBackendIsRejected(): void
    {
        $attribute = $this->attribute([
            'attribute_code' => 'name', 'backend_model' => 'Merchant\Product\Backend'
        ], false);
        $this->expectException(LocalizedException::class);
        $this->metadata($attribute, 'name')->attribute('name', 'varchar');
    }

    public function testNativeStorageWithAThirdPartyAttributeModelIsRejected(): void
    {
        $attribute = $this->attribute([
            'attribute_code' => 'material_note', 'attribute_model' => 'Merchant\Product\Attribute',
            'is_user_defined' => 1
        ], false);
        self::assertNull($this->metadata($attribute, 'material_note')->custom('material_note'));
    }

    public function testStandardTextAttributeStillUsesNativeStorage(): void
    {
        $attribute = $this->attribute(['attribute_code' => 'material_note', 'is_user_defined' => 1]);
        self::assertSame($attribute, $this->metadata($attribute, 'material_note')->custom('material_note'));
    }

    public function testCoreAttributeWithTheNativeResolvedModelIsSupported(): void
    {
        $attribute = $this->attribute(['attribute_code' => 'name']);
        self::assertSame($attribute, $this->metadata($attribute, 'name')->attribute('name', 'varchar'));
    }

    public function testHydratedCatalogBackendIsSupportedForNativeAndCustomText(): void
    {
        $name = $this->attribute(['attribute_code' => 'name', 'backend_model' => CatalogDefaultBackend::class]);
        self::assertSame($name, $this->metadata($name, 'name')->attribute('name', 'varchar'));
        $note = $this->attribute([
            'attribute_code' => 'material_note', 'backend_model' => CatalogDefaultBackend::class,
            'is_user_defined' => 1
        ]);
        self::assertSame($note, $this->metadata($note, 'material_note')->custom('material_note'));
    }

    private function attribute(array $data, bool $usesStorage = true): Attribute
    {
        $attribute = $this->getMockBuilder(Attribute::class)->disableOriginalConstructor()
            ->onlyMethods(['getBackendTable'])->getMock();
        $attribute->expects($usesStorage ? self::once() : self::never())
            ->method('getBackendTable')->willReturn('catalog_product_entity_varchar');
        $attribute->setIdFieldName('attribute_id');
        return $attribute->setData($data + [
            'attribute_id' => 47, 'frontend_input' => 'text', 'backend_type' => 'varchar',
            'attribute_model' => Attribute::class
        ]);
    }

    private function metadata(Attribute $attribute, string $code): Metadata
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturn('catalog_product_entity_varchar');
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('getAttribute')->with(Product::ENTITY, $code)->willReturn($attribute);
        return new Metadata($resource, $config, $this->createStub(CollectionFactory::class));
    }
}
