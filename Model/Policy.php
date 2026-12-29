<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;

class Policy
{
    /**
     * @param Access $access
     * @param ScopeConfigInterface $config
     */
    public function __construct(private readonly Access $access, private readonly ScopeConfigInterface $config)
    {
    }

    /**
     * Classify values that require attention in review.
     *
     * @param string $field
     * @param string $old
     * @param string $new
     * @return array
     */
    public function risks(string $field, string $old, string $new): array
    {
        $risks = [];
        if (in_array($field, ['price', 'special_price'], true) && is_numeric($new)) {
            if (is_numeric($old) && bccomp($new, $old, 6) < 0) {
                $risks[] = 'decrease';
            }
            if (bccomp($new, '0', 6) === 0) {
                $risks[] = 'zero';
            }
        }
        if ($field === 'status' && $new === '2') {
            $risks[] = 'disabled';
        }
        if ($field === 'visibility' && $new === '1') {
            $risks[] = 'hidden';
        }
        if ($field === 'website_ids' || str_starts_with($field, 'source_') || str_starts_with($field, 'tier')) {
            $risks[] = 'sensitive';
        }
        return $risks;
    }

    /**
     * Enforce hard price limits and determine whether a second decision is required.
     *
     * @param array $changes
     * @return bool
     */
    public function approval(array $changes): bool
    {
        $this->access->validate($changes);
        $max = trim((string)$this->config->getValue('kramkit_grid/policy/max_percent'));
        if ($max !== '' && !preg_match('/^\d{1,5}(?:\.\d{1,4})?$/D', $max)) {
            throw new LocalizedException(__('Correct the maximum price adjustment in configuration.'));
        }
        $risk = false;
        foreach ($changes as $change) {
            foreach ($change['after'] as $field => $new) {
                $old = $change['before_effective'][$field] ?? $change['before'][$field];
                $new = $change['after_effective'][$field] ?? $new;
                $risk = $risk || $this->risks($field, (string)$old, (string)$new) !== [];
                if ($field === 'price' && $max !== '' && (float)$max > 0 && is_numeric($new) && is_numeric($old)) {
                    $delta = ltrim(bcsub((string)$new, (string)$old, 6), '-');
                    if (bccomp(bcmul($delta, '100', 10), bcmul((string)$old, $max, 10), 10) > 0) {
                        throw new LocalizedException(
                            __('%1 exceeds the configured price adjustment limit.', $change['sku'])
                        );
                    }
                }
            }
        }
        $reviewRisk = !$this->access->allows('risk') || $this->config->isSetFlag('kramkit_grid/policy/review_risk');
        return $this->config->isSetFlag('kramkit_grid/policy/always_review') || ($risk && $reviewRisk);
    }

    /**
     * Require inventory reconciliation for every batch containing a source edit.
     *
     * @param array $changes
     * @return bool
     */
    public function manual(array $changes): bool
    {
        foreach ($changes as $change) {
            foreach (array_keys($change['after']) as $field) {
                if (str_starts_with($field, 'source_')) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Map review cells to product IDs, scope labels and risk markers in display order.
     *
     * @param array $changes
     * @return array
     */
    public function metadata(array $changes): array
    {
        $items = [];
        foreach ($changes as $id => $change) {
            foreach ($change['after'] as $code => $value) {
                $items[] = [
                    'id' => $id,
                    'code' => $code,
                    'scope' => $change['scope'][$code] ?? '',
                    'risks' => $this->risks(
                        $code,
                        (string)($change['before_effective'][$code] ?? $change['before'][$code]),
                        (string)($change['after_effective'][$code] ?? $value)
                    )
                ];
            }
        }
        return $items;
    }
}
