<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Attribute\EavValues;
use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Price;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class AttributePlanningTest extends TestCase
{
    public function testIdenticalOverrideAndInheritanceHaveDistinctStates(): void
    {
        $planner = new Planner(new Fields(new Price()));
        $before = $this->row([]);
        $changes = $planner->build([1 => $before], [1 => ['name' => 'Café 東京']]);
        self::assertSame(2, $changes[1]['store_id']);
        self::assertSame(Fields::INHERIT, $changes[1]['before']['name']);
        self::assertSame([2 => 'Café 東京'], $changes[1]['after_state']['name']['rows']);
        self::assertSame('Use default (Café 東京)', $planner->describe($changes)[0]['before']);
        self::assertSame($changes, $planner->reverse($planner->reverse($changes)));

        $restoring = $planner->reverse($changes);
        $after = $this->row([2 => 'Café 東京']);
        $after['fallback']['name'] = 'Later default';
        $planner->check([1 => $after], $restoring);
        $restored = $this->row([], 'Later default');
        $planner->check([1 => $restored], $changes, true);
    }

    public function testExplicitIdenticalOverrideIsAnOptimisticConflict(): void
    {
        $planner = new Planner(new Fields(new Price()));
        $changes = $planner->build([1 => $this->row([])], [1 => ['name' => 'Glass pitcher']]);
        $this->expectException(LocalizedException::class);
        $planner->check([1 => $this->row([2 => 'Café 東京'])], $changes);
    }

    public function testDefaultChangeInvalidatesPendingReset(): void
    {
        $planner = new Planner(new Fields(new Price()));
        $row = $this->row([2 => 'Existing translation']);
        $changes = $planner->build([1 => $row], [1 => ['name' => Fields::INHERIT]]);
        $row['fallback']['name'] = 'New default';
        $this->expectException(LocalizedException::class);
        $planner->check([1 => $row], $changes);
    }

    public function testMissingAndNullDefaultRowsConflictEvenWithTheSameDisplay(): void
    {
        $planner = new Planner(new Fields(new Price()));
        $row = [
            'sku' => '0001', 'type' => 'simple', 'store_id' => 2,
            'values' => ['special_price' => '10.0000'],
            'fallback' => ['special_price' => ''],
            'fallback_rows' => ['special_price' => []],
            'inherited' => ['special_price' => false],
            'state' => ['special_price' => [
                'kind' => 'eav', 'type' => 'decimal', 'scope' => 'website',
                'attribute_id' => 55, 'website_id' => 1, 'store_ids' => [2], 'rows' => [2 => '10.000000']
            ]]
        ];
        $changes = $planner->build([1 => $row], [1 => ['special_price' => Fields::INHERIT]]);
        $row['fallback_rows']['special_price'] = [0 => null];
        $this->expectException(LocalizedException::class);
        $planner->check([1 => $row], $changes);
    }

    public function testEmptyDecimalOverrideAndMissingRowRemainDistinct(): void
    {
        $before = [
            'kind' => 'eav', 'type' => 'decimal', 'scope' => 'website', 'attribute_id' => 77,
            'website_id' => 1, 'store_ids' => [2, 3], 'rows' => []
        ];
        self::assertSame([2 => null, 3 => null], EavValues::plan($before, '')['rows']);
        self::assertSame([2 => '0.000000', 3 => '0.000000'], EavValues::plan($before, '0.0000')['rows']);
        self::assertSame([], EavValues::plan($before, Fields::INHERIT)['rows']);
    }

    public function testBatchGroupsWritesWithoutWideningResetStoreSets(): void
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturn('sample_catalog_product_entity_decimal');
        $store = ['type' => 'decimal', 'attribute_id' => 45, 'store_ids' => [2, 3]];
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('delete')->with('sample_catalog_product_entity_decimal', [
            'entity_id IN (?)' => [11, 12], 'attribute_id = ?' => 45, 'store_id IN (?)' => [2]
        ]);
        $db->expects(self::once())->method('insertOnDuplicate')->with('sample_catalog_product_entity_decimal', [
            ['entity_id' => 11, 'attribute_id' => 45, 'store_id' => 3, 'value' => null],
            ['entity_id' => 12, 'attribute_id' => 45, 'store_id' => 3, 'value' => '0.000000']
        ], ['value']);
        (new EavValues($resource, new Fields(new Price())))->writeBatch($db, [
            [11, $store + ['rows' => [2 => null]], $store + ['rows' => [3 => null]]],
            [12, $store + ['rows' => [2 => '4.000000']], $store + ['rows' => [3 => '0.000000']]]
        ]);
    }

    public function testRoundingAndAllowEmpty(): void
    {
        $planner = new Planner(new Fields(new Price()));
        $row = [
            'sku' => '009', 'type' => 'simple', 'values' => ['price' => '25.0000', 'special_price' => '19.9500'],
            'blocked' => [], 'store_id' => 0
        ];
        $changes = $planner->build([1 => $row], [1 => ['price' => '26.175']], ['rounding' => '0.05']);
        self::assertSame('26.2000', $changes[1]['after']['price']);
        self::assertSame([], $planner->build([1 => $row], [1 => ['price' => '25.00']], ['allow_empty' => true]));
    }

    private function row(array $values, string $fallback = 'Café 東京'): array
    {
        return [
            'sku' => '0001',
            'type' => 'simple',
            'store_id' => 2,
            'values' => ['name' => $values[2] ?? $fallback],
            'blocked' => [],
            'fallback' => ['name' => $fallback],
            'inherited' => ['name' => !$values],
            'state' => ['name' => [
                'kind' => 'eav', 'type' => 'varchar', 'scope' => 'store', 'attribute_id' => 50,
                'website_id' => 1, 'store_ids' => [2], 'rows' => $values
            ]]
        ];
    }
}
