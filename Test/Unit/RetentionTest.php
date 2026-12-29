<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\JobStore;
use KramKit\ProductGrid\Model\Retention;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RetentionTest extends TestCase
{
    #[DataProvider('disabledRetentionValues')]
    public function testDisabledOrInvalidRetentionDoesNotOpenATransaction(string $setting): void
    {
        $store = $this->createMock(JobStore::class);
        $store->expects(self::never())->method('transaction');

        (new Retention($store, $this->config($setting)))->execute();
    }

    public static function disabledRetentionValues(): array
    {
        return [
            ['0'],
            ['3651'],
            ['-5'],
            ['0.5'],
            ['never']
        ];
    }

    public function testDeletesOnlySelectedJobsAndKeepsPairedReceiptDeletionsTogether(): void
    {
        $jobs = $this->createMock(Select::class);
        $batches = $this->createMock(Select::class);
        foreach ([$jobs, $batches] as $select) {
            foreach (['from', 'order', 'limit'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $select->expects(self::once())->method('forUpdate')->willReturnSelf();
        }
        $jobStates = [];
        $jobs->method('where')->willReturnCallback(
            static function (string $condition, $value) use ($jobs, &$jobStates): Select {
                if ($condition === 'state IN (?)') {
                    $jobStates = $value;
                }
                return $jobs;
            }
        );
        $batchFilters = [];
        $batches->method('where')->willReturnCallback(
            static function (string $condition) use ($batches, &$batchFilters): Select {
                $batchFilters[] = $condition;
                return $batches;
            }
        );
        $batches->method('joinLeft')->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($jobs, $batches);
        $db->method('fetchCol')->with($jobs)->willReturn(['21']);
        $db->method('fetchAll')->with($batches)->willReturn([
            ['batch_id' => '53', 'undo' => '56'],
            ['batch_id' => '54', 'undo' => null]
        ]);
        $deletes = [];
        $db->expects(self::exactly(2))->method('delete')->willReturnCallback(
            static function (string $table, array $where) use (&$deletes): int {
                $deletes[$table] = $where;
                return 1;
            }
        );
        $store = $this->createMock(JobStore::class);
        $store->method('table')->willReturnArgument(0);
        $store->expects(self::once())->method('transaction')->willReturnCallback(
            static fn (callable $operation) => $operation($db)
        );

        (new Retention($store, $this->config('90')))->execute();

        self::assertSame(['complete', 'cancelled'], $jobStates);
        self::assertSame([
            'b.undo_of IS NULL AND c.chunk_id IS NULL',
            'b.created_at < ?',
            '(u.created_at IS NULL OR u.created_at < ?)',
            "(b.follow_up IS NULL OR b.follow_up = 'scheduled')",
            "(u.follow_up IS NULL OR u.follow_up = 'scheduled')"
        ], $batchFilters);
        self::assertSame(['job_id IN (?)' => ['21']], $deletes['job']);
        $receipts = $deletes['batch']['batch_id IN (?)'];
        sort($receipts, SORT_STRING);
        self::assertSame(['53', '54', '56'], $receipts);
    }

    private function config(string $setting): ScopeConfigInterface
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($setting);
        return $config;
    }
}
