<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use KramKit\ProductGrid\Model\Catalog;
use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\JobOverview;
use KramKit\ProductGrid\Model\Jobs;
use KramKit\ProductGrid\Model\JobStore;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Policy;
use KramKit\ProductGrid\Model\Price;
use KramKit\ProductGrid\Model\Workspace;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class JobOverviewTest extends TestCase
{
    public function testRestrictedDetailsHideStoredValuesAndRemoveApproval(): void
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $changes = [7 => [
            'sku' => 'Private SKU',
            'before' => ['price' => '98.0000'],
            'after' => ['price' => '9.0000']
        ]];
        $payload = json_encode($changes, JSON_THROW_ON_ERROR);
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchAll')->willReturn([[
            'payload' => $payload, 'digest' => hash('sha256', $payload), 'message' => 'Private SKU changed'
        ]]);
        $store = $this->createStub(JobStore::class);
        $store->method('db')->willReturn($db);
        $store->method('job')->willReturn([
            'admin_id' => 4, 'reviewer_id' => null, 'state' => 'pending',
            'recipe' => '{"store":0,"field":"price","value":"9.0000"}', 'message' => 'Private SKU changed'
        ]);
        $store->method('contents')->willReturn($changes);
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn(8);
        $access->method('allows')->willReturn(true);
        $access->method('canScope')->willReturn(true);
        $access->method('canField')->willReturn(false);
        $access->method('canApply')->willReturn(true);
        $access->method('validate')->willThrowException(new LocalizedException(__('Restricted field')));
        $policy = $this->createStub(Policy::class);
        $fields = new Fields(new Price());
        $batches = new Batches(
            $this->createStub(ResourceConnection::class),
            $this->createStub(Catalog::class),
            $access,
            new Planner($fields),
            $policy,
            $this->createStub(IndexerRegistry::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(Manager::class)
        );
        $overview = new JobOverview(
            $store,
            new Jobs($store, $access, $policy, $fields),
            $access,
            $policy,
            $batches,
            $this->createStub(Workspace::class)
        );

        $view = $overview->read(21, 1);
        self::assertSame([], $view['actions']);
        self::assertArrayNotHasKey('recipe', $view['job']);
        self::assertNull($view['job']['message']);
        self::assertSame([[
            'message' => 'Some cells are restricted by your role.',
            'cells' => [['sku' => '—', 'field' => 'Restricted', 'before' => '—', 'after' => '—']]
        ]], $view['chunks']);
    }
}
