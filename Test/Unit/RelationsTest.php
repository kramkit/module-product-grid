<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Relation\Inventory;
use KramKit\ProductGrid\Model\Relation\Membership;
use KramKit\ProductGrid\Model\Relations;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class RelationsTest extends TestCase
{
    #[DataProvider('memberships')]
    public function testMembershipOperation(string $field, string $input, string $expected): void
    {
        $membership = (new ReflectionClass(Membership::class))->newInstanceWithoutConstructor();
        self::assertSame($expected, $membership->normalize($field, $input, '2,3'));
    }

    public static function memberships(): array
    {
        return [
            [Membership::CATEGORIES, '+10, 2, 8', '2,3,8,10'],
            [Membership::CATEGORIES, '-2,7', '3'],
            [Membership::CATEGORIES, ' 8,  7,8 ', '7,8'],
            [Membership::CATEGORIES, '', ''],
            [Membership::WEBSITES, '+605,1', '1,2,3,605'],
            [Membership::WEBSITES, '-2, 3', ''],
            [Membership::WEBSITES, '9, 2', '2,9']
        ];
    }

    #[DataProvider('invalidMemberships')]
    public function testRejectInvalidMembership(string $field, string $input): void
    {
        $membership = (new ReflectionClass(Membership::class))->newInstanceWithoutConstructor();
        $this->expectException(LocalizedException::class);
        $membership->normalize($field, $input, '2,3');
    }

    public static function invalidMemberships(): array
    {
        return [
            [Membership::CATEGORIES, '+'],
            [Membership::CATEGORIES, '-'],
            [Membership::CATEGORIES, '1,'],
            [Membership::CATEGORIES, '2,-3'],
            [Membership::CATEGORIES, '0'],
            [Membership::CATEGORIES, '4294967296'],
            [Membership::WEBSITES, '65536']
        ];
    }

    public function testCategoryPlanRetainsExistingPositionAndStartsNewLinkAtZero(): void
    {
        $membership = (new ReflectionClass(Membership::class))->newInstanceWithoutConstructor();
        $old = ['positions' => [2 => 27, 3 => -3]];
        self::assertSame(['positions' => [3 => -3, 6 => 0]], $membership->categoryState('3,6', $old));
    }

    #[DataProvider('inventoryValues')]
    public function testInventoryValues(string $property, string $input, string $normalized): void
    {
        self::assertSame($normalized, Inventory::normalize($property, $input));
    }

    public static function inventoryValues(): array
    {
        return [
            ['qty', '0.0000', '0'],
            ['qty', '-.0000', '0'],
            ['qty', '-.5000', '-0.5'],
            ['qty', ' 1.1250 ', '1.125'],
            ['qty', '99999999.9999', '99999999.9999'],
            ['status', '0', '0'],
            ['status', ' 1 ', '1']
        ];
    }

    #[DataProvider('invalidInventoryValues')]
    public function testRejectInvalidInventoryValues(string $property, string $input): void
    {
        $this->expectException(LocalizedException::class);
        Inventory::normalize($property, $input);
    }

    public static function invalidInventoryValues(): array
    {
        return [
            ['qty', '1e2'],
            ['qty', '1,000'],
            ['qty', '0.00001'],
            ['qty', '100000000'],
            ['qty', '-100000000'],
            ['qty', '1.'],
            ['qty', ''],
            ['status', '2'],
            ['status', 'In Stock']
        ];
    }

    public function testInventoryFieldsPreserveExactSourceCodes(): void
    {
        self::assertSame(['qty', 'Montréal-02'], Inventory::parseField('source_qty_Montréal-02'));
        self::assertSame(['status', '02'], Inventory::parseField('source_status_02'));
        self::assertFalse(Relations::isInventoryField('source_qty_'));
        self::assertFalse(Relations::isInventoryField('salable_qty'));
        self::assertFalse(Relations::isInventoryField('source_qty_bad code'));
    }
}
