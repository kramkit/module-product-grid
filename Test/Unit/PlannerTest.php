<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Price;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlannerTest extends TestCase
{
    /** @var Planner */
    private Planner $planner;
    /** @var array */
    private array $rows;

    protected function setUp(): void
    {
        $this->planner = new Planner(new Fields(new Price()));
        $this->rows = [
            17 => [
                'sku' => '0017',
                'type' => 'simple',
                'values' => ['name' => 'Crème', 'price' => '5.0000', 'status' => '1', 'visibility' => '4'],
                'blocked' => []
            ],
            22 => [
                'sku' => 'SET-2',
                'type' => 'configurable',
                'values' => ['name' => 'Set', 'price' => '0.0000'],
                'blocked' => ['price' => 'Parent']
            ]
        ];
    }

    public function testNormalizesPricesAndIncludesOnlyChangedCells(): void
    {
        $changes = $this->planner->build($this->rows, [
            22 => ['name' => 'Set'],
            17 => ['name' => 'Café 杯', 'price' => '5.00', 'status' => '2']
        ]);
        self::assertSame([17], array_keys($changes));
        self::assertSame(['name' => 'Crème', 'status' => '1'], $changes[17]['before']);
        self::assertSame(['name' => 'Café 杯', 'status' => '2'], $changes[17]['after']);
        self::assertSame('0017', $this->planner->describe($changes)[0]['sku']);
        self::assertSame('Disabled', $this->planner->describe($changes)[1]['after']);
        self::assertSame($changes, $this->planner->reverse($this->planner->reverse($changes)));
    }

    #[DataProvider('invalidEdits')]
    public function testRejectsInvalidEdits(array $edits): void
    {
        $this->expectException(LocalizedException::class);
        $this->planner->build($this->rows, $edits);
    }

    public static function invalidEdits(): array
    {
        return [
            'outside selection' => [[12 => ['price' => '3']]],
            'protected field' => [[17 => ['sku' => 'ABC']]],
            'protected product' => [[22 => ['price' => '3']]],
            'invalid status' => [[17 => ['status' => '3']]],
            'invalid visibility' => [[17 => ['visibility' => '0']]],
            'blank name' => [[17 => ['name' => '  ']]],
            'markup' => [[17 => ['name' => '<i>Sale</i>']]],
            'control' => [[17 => ['name' => "abc\nxyz"]]],
            'too long' => [[17 => ['name' => str_repeat('é', 256)]]],
            'non string' => [[17 => ['price' => ['4']]]],
            'no changes' => [[17 => ['price' => '5.00']]],
            'invalid second product' => [[17 => ['price' => '3'], 22 => ['price' => '3']]]
        ];
    }

    public function testUnaffectedFieldsCanDriftDuringReviewAndUndo(): void
    {
        $changes = $this->planner->build($this->rows, [17 => ['price' => '3.5']]);
        $this->rows[17]['values']['name'] = 'New name';
        $this->planner->check($this->rows, $changes);
        $this->rows[17]['values']['price'] = '3.5000';
        $this->planner->check($this->rows, $this->planner->reverse($changes));
        self::assertSame(['price' => '5.0000'], $this->planner->reverse($changes)[17]['after']);
    }

    #[DataProvider('conflicts')]
    public function testRejectsStaleOrReadOnlyCells(array $override): void
    {
        $changes = $this->planner->build($this->rows, [17 => ['price' => '7']]);
        $this->rows[17] = array_replace_recursive($this->rows[17], $override);
        $this->expectException(LocalizedException::class);
        $this->planner->check($this->rows, $changes);
    }

    public static function conflicts(): array
    {
        return [
            [['type' => 'virtual']],
            [['sku' => '00170']],
            [['values' => ['price' => '5.0001']]],
            [['blocked' => ['price' => 'Website scope']]]
        ];
    }
}
