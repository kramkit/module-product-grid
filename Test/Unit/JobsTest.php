<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\Jobs;
use KramKit\ProductGrid\Model\JobStore;
use KramKit\ProductGrid\Model\Policy;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JobsTest extends TestCase
{
    #[DataProvider('operators')]
    public function testPendingActionsSeparateAuthorAndReviewer(
        int $actor,
        string $denied,
        bool $apply,
        array $actions
    ): void {
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn($actor);
        $access->method('allows')->willReturnCallback(static fn (string $grant): bool => $grant !== $denied);
        $access->method('canApply')->willReturn($apply);

        self::assertSame($actions, $this->jobs($this->createStub(JobStore::class), $access)->actions([
            'admin_id' => '4',
            'recipe' => null,
            'state' => 'pending'
        ]));
    }

    public static function operators(): array
    {
        return [
            'author with reviewer grants' => [4, '', true, ['revise', 'cancel']],
            'authorized independent reviewer' => [8, '', true, ['approve']],
            'no approval grant' => [8, 'approve', true, []],
            'no risk grant' => [8, 'risk', true, []],
            'no apply grant' => [8, '', false, []]
        ];
    }

    public function testRevisionClearsRecordedApprovalAndReplacesTheFingerprint(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('delete')->with('grid_chunk', ['job_id = ?' => 21]);
        $store = $this->createMock(JobStore::class);
        $store->method('transaction')->willReturnCallback(static fn (callable $transaction) => $transaction($db));
        $store->method('table')->with('chunk')->willReturn('grid_chunk');
        $store->expects(self::once())->method('job')->with(21, true)->willReturn([
            'fingerprint' => 'old',
            'admin_id' => 4,
            'recipe' => null,
            'state' => 'approved'
        ]);
        $changes = [7 => ['after' => ['name' => 'Revised name']]];
        $store->expects(self::once())->method('append')->with(21, $changes);
        $store->expects(self::once())->method('fingerprint')->with(21)->willReturn('new');
        $writes = [];
        $store->expects(self::exactly(2))->method('update')->willReturnCallback(
            static function (int $id, array $values) use (&$writes): void {
                self::assertSame(21, $id);
                $writes[] = $values;
            }
        );
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn(4);

        self::assertSame(21, $this->jobs($store, $access)->save(
            $changes,
            'Revised title',
            '',
            ['id' => 21, 'fingerprint' => 'old']
        ));
        self::assertSame('draft', $writes[0]['state']);
        self::assertArrayHasKey('approved_hash', $writes[0]);
        self::assertArrayHasKey('reviewer_id', $writes[0]);
        self::assertNull($writes[0]['approved_hash']);
        self::assertNull($writes[0]['reviewer_id']);
        self::assertSame(['fingerprint' => 'new'], $writes[1]);
    }

    public function testApprovalRejectsChangesAfterReviewerOpenedTheJob(): void
    {
        $store = $this->createMock(JobStore::class);
        $store->method('transaction')->willReturnCallback(static fn (callable $transaction) => $transaction(null));
        $store->expects(self::once())->method('job')->with(21, true)->willReturn([
            'fingerprint' => 'displayed',
            'admin_id' => 4,
            'recipe' => null,
            'state' => 'pending'
        ]);
        $store->expects(self::once())->method('fingerprint')->with(21)->willReturn('different');
        $store->expects(self::never())->method('update');
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn(8);
        $access->method('allows')->willReturn(true);
        $access->method('canApply')->willReturn(true);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This job changed. Reopen it to review the latest version.');
        $this->jobs($store, $access)->manage(21, 'displayed', 'approve');
    }

    public function testIndependentApprovalStoresTheValidatedRevisionWithoutQueueingIt(): void
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchAll')->willReturn([['chunk_id' => 23]]);
        $store = $this->createMock(JobStore::class);
        $store->method('transaction')->willReturnCallback(static fn (callable $transaction) => $transaction($db));
        $store->method('job')->willReturn([
            'fingerprint' => 'displayed',
            'admin_id' => 4,
            'recipe' => null,
            'state' => 'pending',
            'schedule_at' => gmdate('Y-m-d H:i:s', time() + 86400)
        ]);
        $store->method('fingerprint')->willReturn('displayed');
        $changes = [7 => ['after' => ['name' => 'New name']]];
        $store->expects(self::once())->method('contents')->with(['chunk_id' => 23])->willReturn($changes);
        $store->expects(self::once())->method('update')->with(21, [
            'state' => 'approved', 'approved_hash' => 'displayed', 'reviewer_id' => 8,
            'lease' => null, 'expires_at' => null, 'message' => null
        ]);
        $access = $this->createMock(Access::class);
        $access->method('actor')->willReturn(8);
        $access->method('allows')->willReturn(true);
        $access->method('canApply')->willReturn(true);
        $access->expects(self::once())->method('requireGrant')->with('jobs');
        $access->expects(self::once())->method('validate')->with($changes);

        self::assertNull($this->jobs($store, $access)->manage(21, 'displayed', 'approve'));
    }

    public function testBulkApprovalRequiresAccessToGroupsBeyondTheFirstPage(): void
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->expects(self::exactly(2))->method('fetchAll')->willReturn(
            [['chunk_id' => 23], ['chunk_id' => 24], ['chunk_id' => 25], ['chunk_id' => 26]],
            [['chunk_id' => 27]]
        );
        $store = $this->createMock(JobStore::class);
        $store->method('transaction')->willReturnCallback(static fn (callable $transaction) => $transaction($db));
        $store->method('job')->willReturn([
            'fingerprint' => 'displayed', 'admin_id' => 4, 'state' => 'pending', 'schedule_at' => null,
            'recipe' => '{"store":2,"field":"price"}'
        ]);
        $store->method('fingerprint')->willReturn('displayed');
        $store->method('contents')->willReturnCallback(
            static fn (array $chunk): array => [7 => [
                'store_id' => 2, 'after' => ['price' => '7.00'],
                'after_state' => ['price' => ['store_ids' => $chunk['chunk_id'] === 27 ? [2, 5] : [2]]]
            ]]
        );
        $store->expects(self::never())->method('update');
        $access = $this->createMock(Access::class);
        $access->method('actor')->willReturn(8);
        foreach (['allows', 'canApply', 'canField', 'canScope'] as $method) {
            $access->method($method)->willReturn(true);
        }
        $access->expects(self::exactly(5))->method('validate')->willReturnCallback(
            static function (array $changes): void {
                if ($changes[7]['after_state']['price']['store_ids'] === [2, 5]) {
                    throw new LocalizedException(__('You no longer have access to an edited field.'));
                }
            }
        );

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('You no longer have access to an edited field.');
        $this->jobs($store, $access)->manage(21, 'displayed', 'approve');
    }

    public function testRetryResetsOnlyUnsuccessfulGroupsAndPreservesCommittedProgress(): void
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $states = [];
        $select->method('where')->willReturnCallback(
            static function (string $condition, $value) use (&$states, $select): Select {
                if ($condition === 'state IN (?)') {
                    $states = $value;
                }
                return $select;
            }
        );
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchAll')->willReturn([['chunk_id' => 25]]);
        $db->expects(self::once())->method('update')->with(
            'chunk',
            ['state' => 'ready', 'message' => null],
            ['job_id = ?' => 21, 'state IN (?)' => ['failed', 'conflicted']]
        );
        $store = $this->createMock(JobStore::class);
        $store->method('table')->willReturnArgument(0);
        $store->method('transaction')->willReturnCallback(static fn (callable $operation) => $operation($db));
        $store->expects(self::once())->method('job')->with(21, true)->willReturn([
            'admin_id' => '4', 'state' => 'attention', 'recipe' => null, 'fingerprint' => 'reviewed',
            'schedule_at' => null, 'changed' => '50', 'failed' => '25', 'conflicted' => '0'
        ]);
        $store->method('fingerprint')->willReturn('reviewed');
        $store->expects(self::once())->method('contents')->with(['chunk_id' => 25]);
        $store->expects(self::once())->method('update')->with(21, [
            'state' => 'queued', 'conflicted' => 0, 'failed' => 0,
            'lease' => null, 'expires_at' => null, 'message' => null
        ]);
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn(4);
        $access->method('canApply')->willReturn(true);

        self::assertNull($this->jobs($store, $access)->manage(21, 'reviewed', 'retry'));
        self::assertSame(['failed', 'conflicted'], $states);
    }

    public function testCancelClearsTheClaimWithTheJobLockedAndKeepsReceipts(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::never())->method('delete');
        $db->expects(self::never())->method('update');
        $store = $this->createMock(JobStore::class);
        $store->method('transaction')->willReturnCallback(static fn (callable $operation) => $operation($db));
        $store->expects(self::once())->method('job')->with(21, true)->willReturn([
            'admin_id' => '4', 'state' => 'queued', 'recipe' => null, 'fingerprint' => 'reviewed', 'lease' => 'claim'
        ]);
        $store->expects(self::once())->method('update')->with(21, [
            'state' => 'cancelled', 'lease' => null, 'expires_at' => null, 'message' => null
        ]);
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn(4);

        self::assertNull($this->jobs($store, $access)->manage(21, 'reviewed', 'cancel'));
    }

    public function testValidScheduleIsPersistedAsUtcAfterGrantCheck(): void
    {
        $schedule = gmdate('Y-m-d\TH:i', time() + 86400);
        $store = $this->createMock(JobStore::class);
        $store->method('transaction')->willReturnCallback(static fn (callable $transaction) => $transaction(null));
        $store->expects(self::once())->method('create')->with(self::callback(
            static fn (array $values): bool => $values['schedule_at'] === str_replace('T', ' ', $schedule) . ':00'
        ))->willReturn(21);
        $access = $this->createMock(Access::class);
        $access->method('actor')->willReturn(4);
        $grants = [];
        $access->expects(self::exactly(2))->method('requireGrant')->willReturnCallback(
            static function (string $grant) use (&$grants): void {
                $grants[] = $grant;
            }
        );

        self::assertSame(21, $this->jobs($store, $access)->save([7 => []], '', $schedule));
        self::assertSame(['jobs', 'schedule'], $grants);
    }

    public function testPastScheduleDoesNotStartATransaction(): void
    {
        $store = $this->createMock(JobStore::class);
        $store->expects(self::never())->method('transaction');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose a future UTC date and time.');
        $this->jobs($store, $this->createStub(Access::class))->save([7 => []], '', '2000-01-01T00:00');
    }

    private function jobs(JobStore $store, Access $access): Jobs
    {
        return new Jobs(
            $store,
            $access,
            $this->createStub(Policy::class),
            $this->createStub(Fields::class)
        );
    }
}
