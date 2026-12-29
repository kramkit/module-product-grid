<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Drafts;
use KramKit\ProductGrid\Model\MembershipOptions;
use KramKit\ProductGrid\Model\Relation\Membership;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MembershipOptionsTest extends TestCase
{
    #[DataProvider('rejections')]
    public function testRejectsUnavailableLookupsBeforeReadingNames(
        string $field,
        string $query,
        int $scope,
        bool $allowed,
        bool $blocked
    ): void {
        $drafts = $this->createStub(Drafts::class);
        $drafts->method('rows')->willReturn([7 => [
            'store_id' => $scope,
            'values' => ['category_ids' => ''],
            'blocked' => $blocked ? ['category_ids' => 'read only'] : []
        ]]);
        $access = $this->createStub(Access::class);
        $access->method('canCell')->willReturn($allowed);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $picker = new MembershipOptions(
            $drafts,
            $access,
            $resource,
            $this->createStub(Config::class),
            $this->createStub(Membership::class)
        );
        $this->expectException(LocalizedException::class);
        $picker->search('selection', $field, $query);
    }

    public static function rejections(): array
    {
        return [
            'wrong field' => ['price', '', 0, true, false],
            'not open' => ['website_ids', '', 0, true, false],
            'wrong scope' => ['category_ids', '', 1, true, false],
            'role changed' => ['category_ids', '', 0, false, false],
            'protected' => ['category_ids', '', 0, true, true],
            'over limit' => ['category_ids', str_repeat('ó', 101), 0, true, false]
        ];
    }
}
