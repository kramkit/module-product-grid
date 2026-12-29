<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use KramKit\ProductGrid\Model\Catalog;
use KramKit\ProductGrid\Model\Jobs;
use KramKit\ProductGrid\Model\JobStore;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Policy;
use KramKit\ProductGrid\Model\Price;
use KramKit\ProductGrid\Model\Runner;
use KramKit\ProductGrid\Model\WorkerIdentity;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RunnerTest extends TestCase
{
    #[DataProvider('reviews')]
    public function testChunkRequiresMatchingApprovalAndCurrentReviewerGrants(
        string $approvedHash,
        bool $reviewerCanApply,
        bool $commits,
        int|string $reviewer = '8',
        string $digest = 'sealed'
    ): void {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $chunk = ['chunk_id' => '23', 'attempts' => '0', 'product_count' => '1', 'digest' => $digest];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturn('21');
        $db->method('fetchRow')->willReturn($chunk);
        $db->expects(self::once())->method('update')->with(
            'chunk',
            self::callback(
                static fn (array $values): bool => $values['state'] === ($commits ? 'complete' : 'conflicted')
            )
        );
        $store = $this->createMock(JobStore::class);
        $store->method('db')->willReturn($db);
        $store->method('table')->willReturnArgument(0);
        $insideTransaction = false;
        $store->method('transaction')->willReturnCallback(
            static function (callable $operation) use ($db, &$insideTransaction) {
                $insideTransaction = true;
                try {
                    return $operation($db);
                } finally {
                    $insideTransaction = false;
                }
            }
        );
        $job = [
            'job_id' => '21', 'state' => 'queued', 'schedule_at' => null, 'lease' => null,
            'title' => 'Reviewed change', 'recipe' => null,
            'admin_id' => '4', 'reviewer_id' => $reviewer,
            'approved_hash' => $approvedHash, 'fingerprint' => 'revision',
            'requires_review' => '1', 'changed' => '0', 'skipped' => '0', 'conflicted' => '0', 'failed' => '0',
            'total' => '1'
        ];
        $store->method('job')->willReturnCallback(static function () use (&$job): array {
            return $job;
        });
        $store->expects(self::exactly(2))->method('update')->willReturnCallback(
            static function (int $id, array $values) use (&$job): void {
                self::assertSame(21, $id);
                $job = $values + $job;
            }
        );
        $store->expects(self::once())->method('verifyRevision')->willReturn([23 => 'sealed']);
        $changes = [7 => ['sku' => 'SKU-7', 'after' => ['price' => '1.0000']]];
        $store->method('contents')->willReturn($changes);
        $identity = $this->createStub(WorkerIdentity::class);
        $actors = [];
        $identity->method('run')->willReturnCallback(static function (int $actor, callable $operation) use (&$actors) {
            $actors[] = $actor;
            return $operation();
        });
        $access = $this->createStub(Access::class);
        $access->method('canApply')->willReturn($reviewerCanApply);
        $policy = $this->createStub(Policy::class);
        $policy->method('approval')->willReturn(true);
        $batches = $this->createMock(Batches::class);
        if ($commits) {
            $batches->expects(self::once())->method('apply')->with(hash('sha256', 'revision/23'), $changes, true)
                ->willReturnCallback(static function () use (&$insideTransaction): int {
                    self::assertTrue($insideTransaction);
                    return 52;
                });
            $batches->expects(self::once())->method('finish')->with(52, $changes)->willReturnCallback(
                static function () use (&$insideTransaction): void {
                    self::assertFalse($insideTransaction);
                }
            );
        } else {
            $batches->expects(self::never())->method('apply');
            $batches->expects(self::never())->method('finish');
        }
        $runner = new Runner(
            $store,
            $this->createStub(Jobs::class),
            $identity,
            $access,
            $policy,
            $this->createStub(Catalog::class),
            $this->createStub(Planner::class),
            new Price(),
            $batches,
            $this->createStub(LoggerInterface::class)
        );

        self::assertTrue($runner->tick(21));
        self::assertSame($approvedHash === 'revision' && $digest === 'sealed' && (int)$reviewer !== 4
            ? [4, 8] : [4], $actors);
        self::assertSame($commits ? 'complete' : 'attention', $job['state']);
        self::assertSame(1, $job[$commits ? 'changed' : 'conflicted']);
        self::assertNull($job['lease']);
    }

    public static function reviews(): array
    {
        return [
            'matching approval and current grants' => ['revision', true, true],
            'stale approved revision' => ['older revision', true, false],
            'reviewer lost apply grant' => ['revision', false, false],
            'stored approval cannot authorize a changed digest' => ['revision', true, false, '8', 'changed'],
            'same principal stored using mixed types' => ['revision', true, false, 4]
        ];
    }
}
