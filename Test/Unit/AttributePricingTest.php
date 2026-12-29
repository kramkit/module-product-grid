<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Attribute\Pricing;
use KramKit\ProductGrid\Model\Attribute\Tiers;
use KramKit\ProductGrid\Model\Fields;
use KramKit\ProductGrid\Model\Planner;
use KramKit\ProductGrid\Model\Price;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AttributePricingTest extends TestCase
{
    public function testTierListCanonicalization(): void
    {
        $tiers = $this->tiers();
        self::assertSame(
            "2,5,13.000001\nALL,10,4.5%",
            $tiers->normalize("ALL,10.00,04.50%\r\n2,05,13.000001")
        );
    }

    #[DataProvider('invalidTiers')]
    public function testInvalidTiers(string $input): void
    {
        $this->expectException(LocalizedException::class);
        $this->tiers()->normalize($input);
    }

    public static function invalidTiers(): array
    {
        return [
            'unknown group' => ['456,1,25'],
            'zero quantity' => ['2,0,25'],
            'negative price' => ['2,1,-5'],
            'large discount' => ['2,1,100.01%'],
            'excess precision' => ['2,1,100.0000001'],
            'duplicate key' => ["2,1,25\n2,01.00,20"]
        ];
    }

    public function testSpecialDateNormalization(): void
    {
        $fields = new Fields(new Price());
        self::assertSame('2028-02-29 00:00:00', $fields->normalize('special_from_date', '2028-02-29'));
        self::assertSame('2030-12-31 08:05:04', $fields->normalize('special_to_date', '2030-12-31T08:05:04'));
        $this->expectException(LocalizedException::class);
        $fields->normalize('special_to_date', '2026-02-29');
    }

    public function testCurrentRuleAndTierPricesRemainVisibleInReview(): void
    {
        $row = $this->product();
        $change = ['after' => ['price' => '70.0000']];
        $note = Pricing::review($row, $change)[0];
        self::assertStringContainsString('Guest × 1 estimate 55 EUR', $note);
        self::assertStringContainsString('indexed rule 55', $note);
        self::assertStringContainsString('base 70', $note);
    }

    public function testRejectsInvertedDatesInTheAffectedWebsite(): void
    {
        $row = $this->product();
        $this->expectException(LocalizedException::class);
        Pricing::review($row, ['after' => ['special_from_date' => '2031-12-01 00:00:00']]);
    }

    public function testMidnightEndIsInclusiveAndExplicitEndExpiresAtItsTime(): void
    {
        $row = $this->product();
        $row['pricing'][1]['rule'] = '';
        $row['pricing'][1]['amounts']['special_from_date'] = '2027-12-01 07:00:00';
        $row['pricing'][1]['amounts']['special_to_date'] = '2027-12-01 00:00:00';
        $note = Pricing::review($row, ['after' => ['special_from_date' => '2027-12-01 08:00:00']])[0];
        self::assertStringContainsString('special 60 (active)', $note);
        $note = Pricing::review($row, ['after' => ['special_to_date' => '2027-12-01 08:59:59']])[0];
        self::assertStringContainsString('special 60 (inactive)', $note);
        $row['pricing'][1]['timed_end'] = false;
        $note = Pricing::review($row, ['after' => ['special_to_date' => '2027-12-01 08:59:59']])[0];
        self::assertStringContainsString('special 60 (active)', $note);
    }

    public function testWebsiteTierOverridesTheSameGlobalTierInTheStorefrontEstimate(): void
    {
        $row = $this->product();
        $row['pricing'][1]['rule'] = '';
        $row['pricing'][1]['amounts']['special_price'] = '';
        $row['pricing'][1]['tier_all'] = 'ALL,1,35';
        $row['pricing'][1]['tier_site'] = 'ALL,1,45';
        $notes = Pricing::review($row, ['after' => ['price' => '70.0000']]);
        self::assertStringContainsString('guest tier 45', $notes[0]);
        self::assertStringNotContainsString('guest tier 35', $notes[0]);
    }

    public function testPriceInputsCanBecomeStaleWithoutChangingTheDisplayedEstimate(): void
    {
        $row = $this->product() + [
            'type' => 'simple', 'values' => ['price' => '80.0000'], 'blocked' => []
        ];
        $planner = new Planner(new Fields(new Price()));
        $changes = $planner->build([1 => $row], [1 => ['price' => '75.0000']]);
        $row['pricing'][1]['time'] = '2027-12-01 09:00:01';
        $planner->check([1 => $row], $changes);
        $row['pricing'][1]['show_estimate'] = false;
        self::assertSame([], Pricing::review($row, $changes[1]));
        $planner->check([1 => $row], $changes);
        $row['pricing'][1]['show_estimate'] = true;
        $row['pricing'][1]['amounts']['special_to_date'] = '2031-12-01 00:00:00';
        self::assertSame($changes[1]['pricing'], Pricing::review($row, $changes[1]));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The price breakdown for 003 changed.');
        $planner->check([1 => $row], $changes);
    }

    public function testNonNativeAllGroupsFlagCannotBeFlattenedIntoATier(): void
    {
        $this->expectException(LocalizedException::class);
        (new Tiers($this->createStub(\Magento\Framework\App\ResourceConnection::class)))->format([[
            'all_groups' => 2, 'customer_group_id' => 0, 'qty' => '1.0000', 'value' => '25.000000',
            'percentage_value' => null
        ]]);
    }

    private function tiers(): Tiers
    {
        $tiers = $this->getMockBuilder(Tiers::class)->disableOriginalConstructor()->onlyMethods(['groups'])->getMock();
        $tiers->expects(self::once())->method('groups')->willReturn([0 => 'NOT LOGGED IN', 2 => 'Wholesale']);
        return $tiers;
    }

    private function product(): array
    {
        return [
            'sku' => '003',
            'pricing' => [1 => [
                'website' => 'Europe',
                'currency' => 'EUR',
                'store_id' => 2,
                'time' => '2027-12-01 09:00:00',
                'amounts' => [
                    'price' => '80.0000',
                    'special_price' => '60.0000',
                    'special_from_date' => '2026-12-01 00:00:00',
                    'special_to_date' => '2030-12-01 00:00:00'
                ],
                'effective_stores' => [
                    'price' => 0, 'special_price' => 0, 'special_from_date' => 0, 'special_to_date' => 0
                ],
                'tier_all' => 'ALL,1,10%', 'tier_site' => '', 'tier_by_website' => true, 'rule' => '55.000000'
            ]]
        ];
    }
}
