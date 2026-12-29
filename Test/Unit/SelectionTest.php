<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Selection;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SelectionTest extends TestCase
{
    #[DataProvider('changedSets')]
    public function testAnExplicitSelectionCannotExpandOrBeSubstitutedByAProvider(array $returned): void
    {
        $this->expectException(LocalizedException::class);
        $this->selection($returned)->resolve();
    }

    public static function changedSets(): array
    {
        return [
            'extension omitted one' => [[12]],
            'extension expanded selection' => [[12, 14, 18]],
            'extension replaced one ID' => [[12, 18]]
        ];
    }

    public function testProviderMayReturnIdsAsStringsInAnyOrder(): void
    {
        self::assertSame([12, 14], $this->selection(['14', '12'])->resolve());
    }

    private function selection(array $ids): Selection
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key) => $key === 'selected' ? ['12', '14'] : null
        );
        $collection = $this->createStub(Collection::class);
        $collection->method('getAllIds')->willReturn($ids);
        $selection = $this->getMockBuilder(Selection::class)
            ->setConstructorArgs([$this->createStub(Filter::class), $request])
            ->onlyMethods(['provider'])->getMock();
        $selection->expects(self::once())->method('provider')->willReturn($collection);
        return $selection;
    }
}
