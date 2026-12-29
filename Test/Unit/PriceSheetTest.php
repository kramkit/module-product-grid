<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Price;
use KramKit\ProductGrid\Model\PriceSheet;
use KramKit\ProductGrid\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PriceSheetTest extends TestCase
{
    private function rows(): array
    {
        return [
            1 => ['sku' => '001', 'blocked' => [], 'values' => ['price' => '1.000000']],
            2 => ['sku' => '1', 'blocked' => [], 'values' => ['price' => '2.000000']],
            3 => ['sku' => 'Éclair', 'blocked' => [], 'values' => ['price' => '3.000000']],
            4 => ['sku' => 'locked', 'blocked' => ['price' => 'Inherited'], 'values' => []],
            5 => ['sku' => 'duplicate', 'blocked' => [], 'values' => []],
            6 => ['sku' => 'duplicate', 'blocked' => [], 'values' => []],
        ];
    }

    public function testMatchesExactSkusAndNormalizesPrices(): void
    {
        $sheet = new PriceSheet(new Price());
        self::assertSame(
            [3 => '3.5000', 1 => '12.3400', 2 => '0.0000'],
            $sheet->match($this->rows(), "sKu\tPRICE\r\nÉclair\t3.500000\r\n001\t12.34\r1\t0\n")
        );
        self::assertSame([1 => '1.0000'], $sheet->match($this->rows(), "001\t1"));
    }

    #[DataProvider('invalidSheets')]
    public function testRejectsInvalidSheets(string $text, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new PriceSheet(new Price()))->match($this->rows(), $text);
    }

    public static function invalidSheets(): array
    {
        return [
            ['', 'Paste at least one'],
            ["SKU\tprice\n", 'Paste at least one'],
            ["001 2", 'Line 1'],
            ["001\t2\textra", 'Line 1'],
            ["\t2", 'Line 1'],
            ["001\t", 'Line 1'],
            ["001\t2\n\n1\t3", 'Line 2'],
            ["SKU\tPrice\nunknown\t1", 'Line 2'],
            ["éclair\t1", 'Line 1'],
            [" 001\t1", 'Line 1'],
            ["duplicate\t1", 'Line 1'],
            ["001\t1\n001\t2", 'Line 2'],
            ["locked\t1", 'line 1'],
            ["001\t1\n1\t1e3", 'Line 2'],
            ["001\t100000000", 'Line 1'],
        ];
    }

    public function testEnforcesSelectionLimitOnDataLines(): void
    {
        $rows = [];
        $lines = [];
        for ($id = 1; $id <= Selection::LIMIT + 1; $id++) {
            $rows[$id] = ['sku' => 'SKU' . $id, 'blocked' => [], 'values' => []];
            $lines[] = 'SKU' . $id . "\t1";
        }
        $sheet = new PriceSheet(new Price());
        self::assertCount(
            Selection::LIMIT,
            $sheet->match($rows, implode("\n", array_slice($lines, 0, Selection::LIMIT)))
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Line ' . (Selection::LIMIT + 2));
        $sheet->match($rows, "SKU\tprice\n" . implode("\n", $lines));
    }
}
