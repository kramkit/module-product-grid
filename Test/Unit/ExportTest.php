<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use KramKit\ProductGrid\Model\Catalog;
use KramKit\ProductGrid\Model\Export;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Policy;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ExportTest extends TestCase
{
    public function testSearchPagesCountOnlyVisibleMatches(): void
    {
        $mockRows = static function (int $start, int $end): array {
            $batches = [];
            foreach (range($start, $end) as $id) {
                $field = $id === 43 ? 'price' : 'category_ids';
                $batches[] = [
                    'batch_id' => $id,
                    'admin_id' => 2,
                    'undo_of' => null,
                    'reversed_by' => null,
                    'follow_up' => null,
                    'changes' => json_encode([
                        15 => ['sku' => '001', 'before' => [$field => '1'], 'after' => [$field => '2']],
                        16 => [
                            'sku' => 'OTHER', 'before' => ['category_ids' => '1'], 'after' => ['category_ids' => '2']
                        ]
                    ], JSON_THROW_ON_ERROR)
                ];
            }
            return $batches;
        };

        $select = $this->createStub(Select::class);
        foreach (['from', 'joinLeft', 'order', 'where', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchAll')->willReturn($mockRows(43, 23), $mockRows(22, 2));
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('connection')->willReturn($db);
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturn(2);
        $access->method('canScope')->willReturn(true);
        $access->method('canCell')->willReturnCallback(
            static fn (array $row, string $field): bool => $field !== 'price'
        );
        $planner = $this->createStub(Planner::class);
        $planner->method('describe')->willReturnCallback(static fn (array $changes): array => [
            ['sku' => reset($changes)['sku'], 'field' => 'Category IDs', 'before' => '1', 'after' => '2']
        ]);
        $history = new Batches(
            $resource,
            $catalog,
            $access,
            $planner,
            $this->createStub(Policy::class),
            $this->createStub(IndexerRegistry::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(Manager::class)
        );

        $page = $history->historyPage(1, '001');
        self::assertTrue($page['has_next']);
        self::assertSame(range(42, 23), array_column($page['batches'], 'batch_id'));
        foreach ($page['batches'] as $batch) {
            self::assertSame(['001'], array_column($batch['changes'], 'sku'));
        }
    }

    public function testEscapesFormulasAndPreservesQuotedMultilineAndMaskedValues(): void
    {
        $csv = (new Export())->csv([[
            'batch_id' => 19,
            'created_at' => '2026-12-28 18:45:00',
            'admin_id' => 2,
            'store_id' => null,
            'changes' => [
                [
                    'sku' => '=1+1',
                    'field' => 'Name',
                    'before' => " ＠SUM(3,4)",
                    'after' => "Café, \"garden\"\nOslo"
                ],
                [
                    'sku' => '001',
                    'field' => 'Source quantity',
                    'before' => '-2.5',
                    'after' => "\t5"
                ],
                ['sku' => '—', 'field' => 'Restricted', 'before' => '—', 'after' => '—']
            ]
        ]]);

        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $csv);
        rewind($stream);
        try {
            self::assertSame(
                ['Batch ID', 'Committed at (UTC)', 'Admin ID', 'Store view ID', 'SKU', 'Field', 'Before', 'After'],
                fgetcsv($stream, escape: '')
            );
            $metadata = ['19', '2026-12-28 18:45:00', '2', ''];
            self::assertSame(
                [...$metadata, "'=1+1", 'Name', "' ＠SUM(3,4)", "Café, \"garden\"\nOslo"],
                fgetcsv($stream, escape: '')
            );
            self::assertSame(
                [...$metadata, '001', 'Source quantity', "'-2.5", "'\t5"],
                fgetcsv($stream, escape: '')
            );
            self::assertSame([...$metadata, '—', 'Restricted', '—', '—'], fgetcsv($stream, escape: ''));
            self::assertFalse(fgetcsv($stream, escape: ''));
        } finally {
            fclose($stream);
        }
    }
}
