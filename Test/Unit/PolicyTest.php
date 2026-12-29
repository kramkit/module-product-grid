<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\Policy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    #[DataProvider('reviewRules')]
    public function testRiskReviewUsesEffectiveValues(
        bool $riskGrant,
        bool $reviewRisk,
        bool $alwaysReview,
        bool $requiresReview
    ): void {
        $access = $this->createMock(Access::class);
        $changes = $this->inheritedPrice('0.0000');
        $access->expects(self::once())->method('validate')->with($changes);
        $access->method('allows')->with('risk')->willReturn($riskGrant);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([
            ['kramkit_grid/policy/review_risk', 'default', null, $reviewRisk],
            ['kramkit_grid/policy/always_review', 'default', null, $alwaysReview]
        ]);
        $policy = new Policy($access, $config);

        self::assertSame($requiresReview, $policy->approval($changes));
        self::assertSame(
            [['id' => 7, 'code' => 'price', 'scope' => 'Website', 'risks' => ['decrease', 'zero']]],
            $policy->metadata($changes)
        );
    }

    public static function reviewRules(): array
    {
        return [
            'no risk grant' => [false, false, false, true],
            'risk grant' => [true, false, false, false],
            'forced risk review' => [true, true, false, true],
            'forced review' => [true, false, true, true]
        ];
    }

    public function testAdjustmentLimitUsesExactEffectivePriceAndAcceptsTheBoundary(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('10.0000');
        $policy = new Policy($this->createStub(Access::class), $config);

        self::assertFalse($policy->approval($this->inheritedPrice('110.0000')));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('SKU-7 exceeds the configured price adjustment limit.');
        $policy->approval($this->inheritedPrice('110.0001'));
    }

    public function testMalformedAdjustmentLimitFailsClosed(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('1e2');
        $policy = new Policy($this->createStub(Access::class), $config);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Correct the maximum price adjustment in configuration.');
        $policy->approval($this->inheritedPrice('101.0000'));
    }

    private function inheritedPrice(string $effective): array
    {
        return [7 => [
            'sku' => 'SKU-7',
            'before' => ['price' => '100.0000'],
            'after' => ['price' => Fields::INHERIT],
            'after_effective' => ['price' => $effective],
            'scope' => ['price' => 'Website']
        ]];
    }
}
