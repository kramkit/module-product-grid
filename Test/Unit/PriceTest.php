<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Price;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PriceTest extends TestCase
{
    #[DataProvider('normalizedPrices')]
    public function testNormalize(string $input, string $expected): void
    {
        self::assertSame($expected, (new Price())->normalize($input));
    }

    public static function normalizedPrices(): array
    {
        return [
            [' 00012.340000 ', '12.3400'],
            ['0', '0.0000'],
            ['000.000000', '0.0000'],
            ['0.0001', '0.0001'],
            ['99999999.999900', '99999999.9999'],
        ];
    }

    #[DataProvider('invalidPrices')]
    public function testRejectsInvalidPrices(string $input): void
    {
        $this->expectException(LocalizedException::class);
        (new Price())->normalize($input);
    }

    public static function invalidPrices(): array
    {
        return [
            [''], ['-0'], ['-1'], ['+1'], ['1,000'], ['1e2'], ['NaN'], ['1 2'],
            ['1.00001'], ['100000000'], ['99999999.99991'], ['.'], ['1.'],
        ];
    }

    #[DataProvider('priceChanges')]
    public function testChanges(string $current, string $operation, string $operand, string $expected): void
    {
        self::assertSame($expected, (new Price())->change($current, $operation, $operand));
    }

    public static function priceChanges(): array
    {
        return [
            ['10', 'set', '12.345600', '12.3456'],
            ['0.1', 'add', '0.2', '0.3000'],
            ['12.3456', 'subtract', '12.3456', '0.0000'],
            ['100', 'increase_percent', '12.5', '112.5000'],
            ['100', 'decrease_percent', '100', '0.0000'],
            ['1', 'increase_percent', '0.005', '1.0001'],
            ['1', 'decrease_percent', '0.005', '1.0000'],
            ['0.0001', 'increase_percent', '50', '0.0002'],
            ['1', 'increase_percent', '10000', '101.0000'],
        ];
    }

    #[DataProvider('invalidChanges')]
    public function testRejectsInvalidChanges(string $current, string $operation, string $operand): void
    {
        $this->expectException(LocalizedException::class);
        (new Price())->change($current, $operation, $operand);
    }

    public static function invalidChanges(): array
    {
        return [
            ['1', 'subtract', '1.0001'],
            ['1', 'add', '-1'],
            ['1', 'unknown', '1'],
            ['1', 'increase_percent', '10000.0001'],
            ['1', 'decrease_percent', '100.0001'],
            ['99999999.9999', 'add', '0.0001'],
            ['99999999.9999', 'increase_percent', '0.0001'],
            ['100000000', 'set', '1'],
        ];
    }
}
