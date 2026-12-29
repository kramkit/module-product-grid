<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model\Attribute;

use KramKit\ProductGrid\Model\Fields;
use Magento\Catalog\Model\Pricing\SpecialPriceService;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Directory\Model\Currency;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\Website;

// phpcs:disable Magento2.Functions.StaticFunction.StaticFunction -- Price projections consume snapshot values only.
class Pricing
{
    public const TYPES = ['simple', 'virtual', 'downloadable'];

    /**
     * @param ResourceConnection $resource
     * @param TimezoneInterface $timezone
     * @param Tiers $tiers
     * @param ScopeConfigInterface $config
     * @param CurrencyFactory $currencyFactory
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly TimezoneInterface $timezone,
        private readonly Tiers $tiers,
        private readonly ScopeConfigInterface $config,
        private readonly CurrencyFactory $currencyFactory
    ) {
    }

    /**
     * Read the active indexed guest rule and resolve effective price inputs per website.
     *
     * @param AdapterInterface $db
     * @param array $rows
     * @param array $values
     * @param array $tiers
     * @param Website[] $websites
     * @param array $targets
     * @param bool $tierByWebsite
     * @return array
     */
    public function contexts(
        AdapterInterface $db,
        array $rows,
        array $values,
        array $tiers,
        array $websites,
        array $targets,
        bool $tierByWebsite
    ): array {
        $contexts = [];
        $baseCurrency = (string)$this->config->getValue(Currency::XML_PATH_CURRENCY_BASE);
        $currency = null;
        $dates = [];
        foreach ($websites as $websiteId => $website) {
            $storeId = (int)$website->getDefaultStore()?->getId();
            if ($storeId) {
                $dates[$websiteId] = $this->timezone->scopeDate($storeId, null, true);
            }
        }
        if (!$dates) {
            return [];
        }
        $rules = $this->rules($db, array_keys($rows), $dates);
        $priceTime = $this->timezone->scopeDate(WebsiteInterface::ADMIN_CODE, null, true)->format('Y-m-d H:i:s');
        $timedEnd = class_exists(SpecialPriceService::class);
        foreach (array_keys($dates) as $websiteId) {
            $website = $websites[$websiteId];
            $storeId = (int)$website->getDefaultStore()->getId();
            $code = $website->getBaseCurrencyCode();
            $tierRate = '1';
            if ($code !== $baseCurrency && $tierByWebsite) {
                $currency ??= $this->currencyFactory->create()->load($baseCurrency);
                $tierRate = (string)($currency->getRate($code) ?: 1);
            }
            foreach ($rows as $id => $row) {
                if (!in_array($row['type'], self::TYPES, true) || !in_array($websiteId, $row['websites'], true)) {
                    continue;
                }
                $amounts = $effectiveStores = [];
                foreach ($targets as $field => $target) {
                    $byStore = $values[$id][$field] ?? [];
                    $effectiveStore = $target['scope'] !== 'global' && array_key_exists($storeId, $byStore)
                        ? $storeId : 0;
                    $amounts[$field] = (string)($byStore[$effectiveStore] ?? '');
                    $effectiveStores[$field] = $effectiveStore;
                }
                $contexts[$id][$websiteId] = [
                    'website' => $website->getName(),
                    'currency' => $code,
                    'tier_rate' => $tierRate,
                    'store_id' => $storeId,
                    'time' => $priceTime,
                    'timed_end' => $timedEnd,
                    'amounts' => $amounts,
                    'effective_stores' => $effectiveStores,
                    'tier_all' => $this->tierValue($tiers[$id][0] ?? []),
                    'tier_site' => $this->tierValue($tiers[$id][$websiteId] ?? []),
                    'tier_by_website' => $tierByWebsite,
                    'rule' => $rules[$websiteId][$id] ?? ''
                ];
            }
        }
        return $contexts;
    }

    /**
     * Read guest rules in one query while respecting each website's local day.
     *
     * @param AdapterInterface $db
     * @param int[] $products
     * @param array $dates
     * @return array
     */
    private function rules(AdapterInterface $db, array $products, array $dates): array
    {
        $table = $this->resource->getTableName('catalogrule_product_price');
        if (!$dates || !$products || !$db->isTableExists($table)) {
            return [];
        }
        $days = array_map(static fn (\DateTimeInterface $date): string => $date->format('Y-m-d'), $dates);
        $query = $db->select()->from($table, ['website_id', 'product_id', 'rule_price', 'rule_date'])
            ->where('website_id IN (?)', array_keys($days))->where('rule_date IN (?)', array_unique($days))
            ->where('customer_group_id = ?', GroupInterface::NOT_LOGGED_IN_ID)
            ->where('product_id IN (?)', $products);
        $rules = [];
        foreach ($db->fetchAll($query) as $rule) {
            if ($days[$rule['website_id']] === $rule['rule_date']) {
                $rules[$rule['website_id']][$rule['product_id']] = (string)$rule['rule_price'];
            }
        }
        return $rules;
    }

    /**
     * Summarize today's quantity-one guest price for the existing data.
     *
     * @param array $contexts
     * @return string
     */
    public static function insights(array $contexts): string
    {
        $summaries = array_map(static fn (array $context): string => self::summary($context), $contexts);
        return implode(' · ', array_filter($summaries));
    }

    /**
     * Fingerprint the pricing inputs independently of presentation and clock ticks.
     *
     * @param array $row
     * @param array $change
     * @return string|null
     */
    public static function state(array $row, array $change): ?string
    {
        if (!isset($row['pricing']) || !array_intersect_key($change['after'], array_fill_keys(Fields::PRICES, true))) {
            return null;
        }
        $contexts = $row['pricing'];
        ksort($contexts, SORT_NUMERIC);
        foreach ($contexts as $websiteId => &$context) {
            [$proposed] = self::proposal($row, $change, $websiteId, $context);
            $context['special_active'] = [self::active($context), self::active($proposed)];
            unset($context['time'], $context['show_estimate']);
        }
        unset($context);
        return hash('sha256', json_encode($contexts, JSON_THROW_ON_ERROR));
    }

    /**
     * Validate dates and show the proposed price under currently indexed guest rules.
     *
     * @param array $row
     * @param array $change
     * @return string[]
     */
    public static function review(array $row, array $change): array
    {
        if (!array_intersect_key($change['after'], array_fill_keys(Fields::PRICES, true))) {
            return [];
        }
        $notes = [];
        foreach ($row['pricing'] ?? [] as $websiteId => $current) {
            [$proposed, $datesChanged] = self::proposal($row, $change, $websiteId, $current);
            $from = $proposed['amounts']['special_from_date'] ?? '';
            $to = $proposed['amounts']['special_to_date'] ?? '';
            if ($datesChanged && $from !== '' && $to !== '' && !self::beforeEnd($from, $to, true)) {
                throw new LocalizedException(
                    __('The special price end date must be on or after the start date for %1.', $current['website'])
                );
            }
            $before = self::summary($current);
            $after = self::summary($proposed);
            if ($before !== '' && $after !== '') {
                $notes[] = (string)__('%1 · Current %2 · Proposed %3', $row['sku'], $before, $after);
            }
        }
        return $notes;
    }

    /**
     * Project the reviewed values that can change a website's effective price inputs.
     *
     * @param array $row
     * @param array $change
     * @param int $websiteId
     * @param array $current
     * @return array
     */
    private static function proposal(array $row, array $change, int $websiteId, array $current): array
    {
        $proposed = $current;
        $datesChanged = false;
        foreach ($change['after'] as $field => $value) {
            $target = $change['after_state'][$field] ?? [];
            if ($field === Tiers::FIELD) {
                $tierWebsite = $target['website_id'] ?? 0;
                if ($tierWebsite === 0 || $tierWebsite === $websiteId) {
                    $proposed[$tierWebsite === 0 ? 'tier_all' : 'tier_site'] = $value;
                }
                continue;
            }
            if (!array_key_exists($field, $current['amounts'])) {
                continue;
            }
            $stores = $target['store_ids'] ?? [0];
            if (in_array($current['store_id'], $stores, true)
                || in_array($current['effective_stores'][$field], $stores, true)
            ) {
                $proposed['amounts'][$field] = $value === Fields::INHERIT
                    ? ($row['fallback'][$field] ?? '') : $value;
                $datesChanged = $datesChanged || $field === 'special_from_date' || $field === 'special_to_date';
            }
        }
        return [$proposed, $datesChanged];
    }

    /**
     * Resolve whether the native list is good enough to use in pricing diagnostics.
     *
     * @param array $rows
     * @return string|null
     */
    private function tierValue(array $rows): ?string
    {
        try {
            return $this->tiers->format($rows);
        } catch (LocalizedException) {
            return null;
        }
    }

    /**
     * Explain the current inputs and the lowest applicable guest price estimate.
     *
     * @param array $context
     * @return string
     */
    private static function summary(array $context): string
    {
        if (!($context['show_estimate'] ?? true) || $context['tier_all'] === null
            || ($context['tier_by_website'] && $context['tier_site'] === null)
        ) {
            return '';
        }
        $amounts = $context['amounts'];
        $base = $amounts['price'] ?? '';
        if (!is_numeric($base)) {
            return '';
        }
        $special = $amounts['special_price'] ?? '';
        $active = self::active($context);
        $tiers = self::guestPrices($context['tier_all'], $base, $context['tier_rate'] ?? '1');
        if ($context['tier_by_website']) {
            $tiers = self::guestPrices($context['tier_site'], $base, '1') + $tiers;
        }
        $tier = null;
        foreach ($tiers as $candidate) {
            if ($tier === null || bccomp($candidate, $tier, 6) < 0) {
                $tier = $candidate;
            }
        }
        $rule = $context['rule'];
        $effective = $base;
        foreach ([$active ? $special : null, $tier, $rule] as $candidate) {
            if ($candidate !== null && $candidate !== '' && bccomp($candidate, $effective, 6) < 0) {
                $effective = $candidate;
            }
        }
        $parts = [
            (string)__('base %1', self::decimal($base)),
            $special === '' ? (string)__('special —') :
                (string)__('special %1 (%2)', self::decimal($special), $active ? __('active') : __('inactive')),
            (string)__('guest tier %1', self::decimal($tier)),
            (string)__('indexed rule %1', self::decimal($rule))
        ];
        return (string)__(
            '%1 · Guest × 1 estimate %2 %3 (%4)',
            $context['website'],
            self::decimal($effective),
            $context['currency'],
            implode(', ', $parts)
        );
    }

    /**
     * Evaluate the promotion window at the website's current time.
     *
     * @param array $context
     * @return bool
     */
    private static function active(array $context): bool
    {
        $from = $context['amounts']['special_from_date'] ?? '';
        $to = $context['amounts']['special_to_date'] ?? '';
        return is_numeric($context['amounts']['special_price'] ?? '')
            && ($from === '' || $from <= $context['time'])
            && ($to === '' || self::beforeEnd($context['time'], $to, $context['timed_end'] ?? true));
    }

    /**
     * Treat native midnight end dates as inclusive calendar days.
     *
     * @param string $value
     * @param string $end
     * @param bool $timedEnd
     * @return bool
     */
    private static function beforeEnd(string $value, string $end, bool $timedEnd): bool
    {
        if (!$timedEnd || strlen($end) === 10 || str_ends_with($end, ' 00:00:00')) {
            $end = (new \DateTimeImmutable($end, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
        }
        return $value <= $end;
    }

    /**
     * Find quantity-one guest tiers and convert fixed all-website amounts to the website base currency.
     *
     * @param string $tiers
     * @param string $base
     * @param string $rate
     * @return array
     */
    private static function guestPrices(string $tiers, string $base, string $rate): array
    {
        $prices = [];
        foreach (explode("\n", $tiers) as $line) {
            $parts = explode(',', $line);
            if (count($parts) !== 3 || !in_array($parts[0], ['ALL', '0'], true) || $parts[1] !== '1') {
                continue;
            }
            [$group, , $value] = $parts;
            if (str_ends_with($value, '%')) {
                $discount = bcdiv(substr($value, 0, -1), '100', 6);
                $prices[$group] = bcmul($base, bcsub('1', $discount, 6), 6);
            } else {
                $prices[$group] = bcmul($value, $rate, 6);
            }
        }
        return $prices;
    }

    /**
     * Keep exact indexed precision while showing a compact amount.
     *
     * @param string|null $value
     * @return string
     */
    private static function decimal(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
