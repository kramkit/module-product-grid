<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Price;
use KramKit\ProductGrid\Model\Sheet;
use KramKit\ProductGrid\Model\ValidationErrors;
use PHPUnit\Framework\TestCase;

class SheetTest extends TestCase
{
    public function testUsesExactSkusAndKeepsFormulaLikeNamesAsText(): void
    {
        self::assertSame(
            [8 => ['price' => '2.2500', 'status' => '2', 'name' => '=A1+1'],
                7 => ['price' => '3.5000', 'status' => '1', 'name' => 'Café']],
            $this->sheet()->match(
                $this->rows(false),
                "SKU\tprice\tstatus\tname\r\n1\t2.25\tDisabled\t=A1+1\r001\t3.5\t1\tCafé"
            )
        );
    }

    public function testCollectsCellAndRowErrorsWithOriginalLineNumbers(): void
    {
        $text = "SKU\tprice\tstatus\tvisibility\n001\t1e4\t\t1\n1\t3\t1\t4\n001\t3\t1\t4\nmissing\t3\t1\t4";
        try {
            $this->sheet(['visibility'])->match($this->rows(), $text);
            self::fail('Expected invalid cells and SKUs to be rejected together.');
        } catch (ValidationErrors $error) {
            self::assertSame([
                [2, 7, 'price'],
                [2, 7, 'status'],
                [2, 7, 'visibility'],
                [3, 8, 'price'],
                [3, 8, 'visibility'],
                [4, 7, 'sku'],
                [5, 0, 'sku']
            ], array_map(
                static fn (array $issue): array => [$issue['line'], $issue['id'], $issue['field']],
                $error->errors
            ));
        }
    }

    public function testImportsQuotedCsvAsLiteralTextWithBomAndTrailingEmptyCellProtection(): void
    {
        $csv = "\xEF\xBB\xBF\"SKU\",name,price\r\n\"001\",\"Café, \"\"Small\"\"\",3.55\r\n1,=SUM(A1),2.5\r\n";
        self::assertSame([
            7 => ['name' => 'Café, "Small"', 'price' => '3.5500'],
            8 => ['name' => '=SUM(A1)', 'price' => '2.5000']
        ], $this->sheet()->match($this->rows(false), $csv, 'csv'));
        $this->expectException(ValidationErrors::class);
        $this->sheet()->match($this->rows(), "SKU,price\n001,", 'csv');
    }

    public function testRequiresHeadersForFilesAndValidatesTheEntireInput(): void
    {
        foreach ([
            ['csv', "001,3.9"], ['tsv', "001\t3.9"], ['xml', "SKU\tprice\n001\t3.9"],
            ['csv', "SKU,name\n001,\"Broken"], ['csv', "SKU,name\n001,\"Bad\"end"],
            ['csv', "SKU,name\n001,A\"B"], ['csv', "SKU,name,name\n001,A,B"],
            ['csv', "SKU,name\n001,\"Broken\nRecord\""], ['csv', "SKU,name\n001,\xFF"],
            ['csv', "SKU,name\n001,A\0B"], ['csv', "SKU,name\n001," . str_repeat('X', 100000)],
            ['csv', "SKU,name\n" . str_repeat("001,Example\n", 51)]
        ] as [$format, $text]) {
            try {
                $this->sheet()->match($this->rows(), $text, $format);
                self::fail('Accepted malformed or oversized file.');
            } catch (\Magento\Framework\Exception\LocalizedException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertSame([7 => ['price' => '3.9000']], $this->sheet()->match($this->rows(), "001\t3.9"));
        self::assertSame(
            [7 => ['name' => 'Café']],
            $this->sheet()->match($this->rows(), "\xEF\xBB\xBFSKU\tname\n001\tCafé", 'tsv')
        );
    }

    private function sheet(array $denied = []): Sheet
    {
        $fields = new Fields(new Price());
        $access = $this->createStub(Access::class);
        $access->method('canField')->willReturnCallback(
            static fn (string $field): bool => !in_array($field, $denied, true)
        );
        return new Sheet(new Planner($fields), $fields, $access);
    }

    private function rows(bool $blockPrice = true): array
    {
        $row = [
            'type' => 'simple',
            'blocked' => [],
            'values' => ['price' => '1.0000', 'status' => '1', 'name' => 'New product', 'visibility' => '4']
        ];
        return [
            7 => ['sku' => '001'] + $row,
            8 => ['sku' => '1', 'blocked' => ($blockPrice ? ['price' => 'Inherited'] : [])] + $row
        ];
    }
}
