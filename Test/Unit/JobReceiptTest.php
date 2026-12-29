<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use KramKit\ProductGrid\Model\Catalog;
use KramKit\ProductGrid\Model\JobStore;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Policy;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class JobReceiptTest extends TestCase
{
    #[DataProvider('replays')]
    public function testReplayOnlyReturnsReceiptForSameActorAndPayload(int $actor, string $name, bool $valid): void
    {
        $changes = [7 => ['sku' => 'SKU-7', 'after' => ['name' => 'Original applied name']]];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchRow')->willReturn([
            'batch_id' => '21',
            'admin_id' => '4',
            'request_id' => 'review-7',
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR)
        ]);
        $db->expects(self::never())->method('beginTransaction');
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('connection')->willReturn($db);
        $catalog->expects(self::never())->method('write');
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn($actor);
        $access->method('canApply')->willReturn(true);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $batches = new Batches(
            $resource,
            $catalog,
            $access,
            $this->createStub(Planner::class),
            $this->createStub(Policy::class),
            $this->createStub(IndexerRegistry::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(Manager::class)
        );
        $changes[7]['after']['name'] = $name;

        if (!$valid) {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('This bulk edit confirmation has already been used.');
        }
        self::assertSame(21, $batches->apply('review-7', $changes));
    }

    public static function replays(): array
    {
        return [
            'original actor and payload' => [4, 'Original applied name', true],
            'different actor' => [8, 'Original applied name', false],
            'different payload' => [4, 'Edited again', false]
        ];
    }

    public function testStoredApprovalSealsBothOrderedDigestsAndJobMetadata(): void
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $digests = [23 => 'first', 24 => 'second'];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->expects(self::exactly(2))->method('fetchPairs')->willReturn($digests);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $store = new JobStore($resource);
        $job = [
            'job_id' => '21', 'admin_id' => '4', 'title' => 'Reviewed name',
            'schedule_at' => null, 'recipe' => null,
            'fingerprint' => hash(
                'sha256',
                json_encode([21, 4, 'Reviewed name', null, null, $digests], JSON_THROW_ON_ERROR)
            )
        ];

        self::assertSame($digests, $store->verifyRevision($job));
        $job['schedule_at'] = '2027-03-01 09:00:00';
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The saved review has changed. Cancel and start a new job.');
        $store->verifyRevision($job);
    }

    public function testGroupPayloadCannotClaimMoreProductsThanItContains(): void
    {
        $store = new JobStore($this->createStub(ResourceConnection::class));
        $payload = '{"7":{"after":{"name":"Reviewed"}}}';

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The saved review has changed. Cancel and start a new job.');
        $store->contents(['payload' => $payload, 'digest' => hash('sha256', $payload), 'product_count' => '2']);
    }
}
