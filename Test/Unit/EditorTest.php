<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use KramKit\ProductGrid\Model\Catalog;
use KramKit\ProductGrid\Model\Drafts;
use KramKit\ProductGrid\Model\Editor;
use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\Jobs;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Policy;
use KramKit\ProductGrid\Model\Price;
use KramKit\ProductGrid\Model\Sheet;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class EditorTest extends TestCase
{
    public function testPreviewStoresRoundedCandidateAndDisplaysTheSameAmount(): void
    {
        $rows = [7 => ['sku' => 'SKU-7', 'type' => 'simple', 'values' => ['price' => '9.0000'], 'blocked' => []]];
        $changes = [7 => [
            'sku' => 'SKU-7', 'type' => 'simple', 'before' => ['price' => '9.0000'], 'after' => ['price' => '10.0500']
        ]];
        $drafts = $this->createMock(Drafts::class);
        $drafts->method('rows')->with('draft')->willReturn($rows);
        $drafts->expects(self::once())->method('review')->with('draft', $changes)->willReturn('review');
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('snapshotFor')->with($changes)->willReturn($rows);
        $catalog->expects(self::once())->method('validate')->with($changes);
        $editor = $this->editor($drafts, $catalog, $this->createStub(Batches::class));

        $preview = $editor->preview('draft', [7 => ['price' => '10.0250']], '0.05');
        self::assertSame('review', $preview['review']);
        self::assertSame(1, $preview['products']);
        self::assertSame(['10.0500'], array_column($preview['cells'], 'after'));
    }

    public function testSavedRevisionCannotUseImmediateApply(): void
    {
        $drafts = $this->createStub(Drafts::class);
        $drafts->method('revision')->willReturn(['id' => 21, 'fingerprint' => 'old']);
        $batches = $this->createMock(Batches::class);
        $batches->expects(self::never())->method('apply');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Save this revision, then queue it from Bulk Edit Jobs.');
        $this->editor($drafts, $this->createStub(Catalog::class), $batches)->apply('draft', 'review');
    }

    private function editor(Drafts $drafts, Catalog $catalog, Batches $batches): Editor
    {
        $price = new Price();
        return new Editor(
            $drafts,
            $price,
            $this->createStub(Sheet::class),
            $catalog,
            new Planner(new Fields($price)),
            $batches,
            $this->createStub(Access::class),
            $this->createStub(Policy::class),
            $this->createStub(Jobs::class)
        );
    }
}
