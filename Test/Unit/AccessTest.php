<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Plugin\ActionPermission;
use Magento\Backend\Model\Auth\Session;
use Magento\Catalog\Ui\Component\Product\MassAction;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AccessTest extends TestCase
{
    #[DataProvider('roles')]
    public function testAccessIsRechecked(string $denied, bool $view, bool $apply, bool $price, bool $undo): void
    {
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(static fn (string $code) => $code !== $denied);
        $access = new Access($acl, $this->createStub(Session::class));
        self::assertSame($view, $access->canView());
        self::assertSame($apply, $access->canApply());
        self::assertSame($price, $access->canPrice());
        self::assertSame($undo, $access->canUndo());

        $plugin = new ActionPermission($access);
        $action = $this->createStub(MassAction::class);
        self::assertSame($view, $plugin->afterIsActionAllowed($action, true, 'kramkit_bulk_edit'));
        self::assertFalse($plugin->afterIsActionAllowed($action, false, 'kramkit_bulk_edit'));
        self::assertTrue($plugin->afterIsActionAllowed($action, true, 'status'));
        self::assertFalse($plugin->afterIsActionAllowed($action, false, 'delete'));
    }

    public function testSiblingStoreGrantIsRequiredForAWebsiteChange(): void
    {
        $access = $this->getMockBuilder(Access::class)->disableOriginalConstructor()
            ->onlyMethods(['canScope', 'canField'])->getMock();
        $access->expects(self::exactly(2))->method('canField')->willReturn(true);
        $access->method('canScope')->willReturnCallback(static fn (int $store) => $store === 2);
        $row = ['store_id' => 2, 'after_state' => [
            'price' => ['store_ids' => [2, 3]],
            'name' => ['store_ids' => [2]]
        ]];
        self::assertFalse($access->canCell($row, 'price'));
        self::assertTrue($access->canCell($row, 'name'));
    }

    public static function roles(): array
    {
        return [
            ['', true, true, true, true],
            ['Magento_Catalog::products', false, false, true, false],
            ['KramKit_ProductGrid::view', false, false, true, false],
            ['Magento_Catalog::update_attributes', true, false, true, false],
            ['KramKit_ProductGrid::apply', true, false, true, false],
            ['KramKit_ProductGrid::price', true, true, false, true],
            ['KramKit_ProductGrid::undo', true, true, true, false]
        ];
    }
}
