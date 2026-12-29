<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use KramKit\ProductGrid\Model\Catalog;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Policy;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class BatchFollowUpTest extends TestCase
{
    #[DataProvider('followUpResults')]
    public function testTargetedRetryUsesRelevantIdsAndPreservesUnresolvedWork(bool $failed, string $status): void
    {
        $changes = [
            9 => ['after' => ['source_qty_primary' => '3.0000'],
                'after_state' => ['source_qty_primary' => ['item_id' => '83']]],
            7 => ['after' => ['name' => 'Updated product']]
        ];
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('update')->with(
            'kramkit_product_grid_batch',
            ['follow_up' => $status],
            ['batch_id = ?' => 52, 'follow_up IS NOT NULL']
        );
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('connection')->willReturn($db);
        $after = $catalog->expects(self::once())->method('afterCommit')->with($changes);
        if ($failed) {
            $after->willThrowException(new \RuntimeException('Cache backend unavailable'));
        }
        $catalog->expects(self::never())->method('write');
        $rule = $this->createMock(IndexerInterface::class);
        $rule->method('isValid')->willReturn(true);
        $rule->method('isScheduled')->willReturn(true);
        $rule->expects(self::once())->method('reindexList')->with([7]);
        $inventory = $this->createMock(IndexerInterface::class);
        $inventory->method('isValid')->willReturn(true);
        $inventory->method('isScheduled')->willReturn(true);
        $inventory->expects(self::once())->method('reindexList')->with([83]);
        $price = $this->createMock(IndexerInterface::class);
        $price->method('isValid')->willReturn(false);
        $price->expects(self::never())->method('reindexList');
        $ready = $this->createStub(IndexerInterface::class);
        $ready->method('isValid')->willReturn(true);
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturnCallback(static fn (string $code): IndexerInterface => match ($code) {
            'catalogrule_product' => $rule,
            'catalog_product_price' => $price,
            'inventory' => $inventory,
            default => $ready
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $batches = new Batches(
            $resource,
            $catalog,
            $this->createStub(Access::class),
            $this->createStub(Planner::class),
            $this->createStub(Policy::class),
            $registry,
            $this->createStub(LoggerInterface::class),
            $modules
        );

        $batches->finish(52, $changes, true);
    }

    public static function followUpResults(): array
    {
        return [[false, 'reindex'], [true, 'failed']];
    }
}
