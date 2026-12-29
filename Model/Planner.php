<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use KramKit\ProductGrid\Model\Attribute\EavValues;
use KramKit\ProductGrid\Model\Attribute\Pricing;
use Magento\Framework\Exception\LocalizedException;

class Planner
{
    /**
     * @param Fields $fields
     */
    public function __construct(private readonly Fields $fields)
    {
    }

    /**
     * Validate the requested cells and retain exact before and after states for edited fields.
     *
     * @param array<int,array> $rows
     * @param array<int,array> $edits
     * @param array $options
     * @return array<int,array>
     */
    public function build(array $rows, array $edits, array $options = []): array
    {
        $changes = [];
        foreach ($edits as $id => $cells) {
            $row = $rows[$id] ?? null;
            if (!$row || !is_array($cells) || !$cells || array_diff_key($cells, $row['values'])) {
                throw new LocalizedException(__('An edit is outside the selection or uses an unsupported field.'));
            }
            $change = ['sku' => $row['sku'], 'type' => $row['type'], 'before' => [], 'after' => []];
            if (isset($row['store_id'])) {
                $change['store_id'] = $row['store_id'];
            }
            foreach (array_intersect_key($row['values'], $cells) as $field => $current) {
                try {
                    $input = $cells[$field];
                    if (!is_string($input) || isset($row['blocked'][$field])) {
                        throw new LocalizedException(__('This cell cannot be edited.'));
                    }
                    $value = $this->input($row, $field, $input, $options['rounding'] ?? '');
                    $state = $row['state'][$field] ?? null;
                    $eav = ($state['kind'] ?? null) === 'eav';
                    $before = $eav && !$state['rows'] ? Fields::INHERIT : $current;
                    $target = match (true) {
                        $eav => EavValues::plan($state, $value),
                        $state !== null => $this->fields->relationState($field, $value, $state),
                        default => null
                    };
                    if ($before === $value && $state === $target) {
                        continue;
                    }
                    $change['before'][$field] = $before;
                    $change['after'][$field] = $value;
                    if ($state !== null) {
                        $change['before_state'][$field] = $state;
                        $change['after_state'][$field] = $target;
                    }
                    if ($before === Fields::INHERIT) {
                        $change['before_effective'][$field] = $current;
                    }
                    if ($value === Fields::INHERIT) {
                        $change['after_effective'][$field] = $row['fallback'][$field] ?? '';
                    }
                    if (($before === Fields::INHERIT || $value === Fields::INHERIT)
                        && isset($row['fallback_rows'][$field])
                    ) {
                        $change['fallback_rows'][$field] = $row['fallback_rows'][$field];
                    }
                    if (isset($row['scope'][$field])) {
                        $change['scope'][$field] = $row['scope'][$field];
                    }
                } catch (LocalizedException $e) {
                    throw new LocalizedException(
                        __('%1 · %2 — %3', $row['sku'], $this->fields->label($field), $e->getMessage())
                    );
                }
            }
            if ($change['after']) {
                if (isset($change['before_effective']) || isset($change['after_effective'])) {
                    $effective = [
                        'before_effective' => $change['before_effective'] ?? [],
                        'after_effective' => $change['after_effective'] ?? []
                    ];
                    unset($change['before_effective'], $change['after_effective']);
                    $change += $effective;
                }
                $notes = Pricing::review($row, $change);
                if ($notes) {
                    $change['pricing'] = $notes;
                }
                $priceState = Pricing::state($row, $change);
                if ($priceState !== null) {
                    $change['pricing_state'] = $priceState;
                }
                $changes[$id] = $change;
            }
        }
        if (!$changes && empty($options['allow_empty'])) {
            throw new LocalizedException(__('Change at least one value before reviewing.'));
        }
        ksort($changes, SORT_NUMERIC);
        return $changes;
    }

    /**
     * Check product, scope, permissions and expected values against a fresh snapshot.
     *
     * @param array<int,array> $rows
     * @param array<int,array> $changes
     * @param bool $verifyOnly
     * @return void
     */
    public function check(array $rows, array $changes, bool $verifyOnly = false): void
    {
        foreach ($changes as $id => $change) {
            $row = $rows[$id] ?? null;
            if (!$row || $row['sku'] !== $change['sku'] || $row['type'] !== $change['type']
                || ($row['store_id'] ?? 0) !== ($change['store_id'] ?? 0)
            ) {
                throw new LocalizedException(
                    __('Product %1 changed identity or scope. Refresh your selection.', $change['sku'])
                );
            }
            foreach ($change['before'] as $field => $old) {
                $state = $row['state'][$field] ?? null;
                $expected = $change['before_state'][$field] ?? null;
                $current = $row['values'][$field] ?? null;
                if (isset($row['blocked'][$field]) || $current === null || ($expected !== null && $state !== $expected)
                    || (($expected['kind'] ?? null) !== 'eav' && $current !== $old)
                    || (!$verifyOnly && empty($change['reversed']) && $old === Fields::INHERIT
                        && $current !== ($change['before_effective'][$field] ?? ''))
                ) {
                    $this->stale($row['sku'], $field);
                }
                if (!$verifyOnly) {
                    $this->checkTarget($row, $field, $change, $state);
                }
            }
            if (!$verifyOnly && empty($change['reversed'])) {
                $notes = Pricing::review($row, $change);
                $priceState = Pricing::state($row, $change);
                $changed = isset($change['pricing_state'])
                    ? $priceState !== $change['pricing_state']
                    : isset($change['pricing']) && $notes !== $change['pricing'];
                if ($changed) {
                    throw new LocalizedException(
                        __('The price breakdown for %1 changed. Review this product again.', $row['sku'])
                    );
                }
            }
        }
    }

    /**
     * Swap the expected and proposed states without widening the set of affected cells.
     *
     * @param array<int,array> $changes
     * @return array<int,array>
     */
    public function reverse(array $changes): array
    {
        foreach ($changes as &$change) {
            [$change['before'], $change['after']] = [$change['after'], $change['before']];
            if (isset($change['before_state'])) {
                [$change['before_state'], $change['after_state']] = [$change['after_state'], $change['before_state']];
            }
            if (isset($change['before_effective'], $change['after_effective'])) {
                [$change['before_effective'], $change['after_effective']] = [
                    $change['after_effective'], $change['before_effective']
                ];
            }
            if (isset($change['store_id'])) {
                if (!empty($change['reversed'])) {
                    unset($change['reversed']);
                } else {
                    $change['reversed'] = true;
                }
            }
        }
        unset($change);
        return $changes;
    }

    /**
     * Expand a batch into one display row per changed cell.
     *
     * @param array<int,array> $changes
     * @return array
     */
    public function describe(array $changes): array
    {
        $cells = [];
        foreach ($changes as $change) {
            foreach ($change['after'] as $field => $value) {
                $cells[] = [
                    'sku' => $change['sku'],
                    'field' => $this->fields->label($field),
                    'before' => $this->describeValue(
                        $field,
                        $change['before'][$field],
                        $change['before_effective'][$field] ?? '',
                        $change['before_state'][$field] ?? []
                    ),
                    'after' => $this->describeValue(
                        $field,
                        $value,
                        $change['after_effective'][$field] ?? '',
                        $change['after_state'][$field] ?? []
                    )
                ];
            }
        }
        return $cells;
    }

    /**
     * Return the review's diagnostic notes without changing its cell format.
     *
     * @param array $changes
     * @return string[]
     */
    public function pricing(array $changes): array
    {
        return array_merge([], ...array_values(array_column($changes, 'pricing')));
    }

    /**
     * Interpret an explicit default-value reset or validate a regular edit.
     *
     * @param array $row
     * @param string $field
     * @param string $value
     * @param string $rounding
     * @return string
     */
    public function input(array $row, string $field, string $value, string $rounding): string
    {
        if ($value === Fields::INHERIT) {
            if (!array_key_exists($field, $row['inherited'] ?? [])) {
                throw new LocalizedException(__('This scope does not support setting the field to use its default.'));
            }
            $this->fields->normalize($field, $row['fallback'][$field] ?? '');
            return $value;
        }
        return $this->fields->round($field, $this->fields->normalize($field, $value, $row), $rounding);
    }

    /**
     * Confirm the proposed target is still valid in the reviewed scope.
     *
     * @param array $row
     * @param string $field
     * @param array $change
     * @param array|null $state
     * @return void
     */
    private function checkTarget(array $row, string $field, array $change, ?array $state): void
    {
        $value = $change['after'][$field];
        $eav = ($state['kind'] ?? null) === 'eav';
        $target = $change['after_state'][$field] ?? null;
        $reversing = !empty($change['reversed']);
        if (!$reversing) {
            if ((isset($change['scope'][$field]) && ($row['scope'][$field] ?? null) !== $change['scope'][$field])
                || (isset($change['fallback_rows'][$field])
                    && ($row['fallback_rows'][$field] ?? null) !== $change['fallback_rows'][$field])
            ) {
                $this->stale($row['sku'], $field);
            }
        }
        // A recorded reversal may remove a row that was originally absent at the default scope.
        if ($value !== Fields::INHERIT || !$reversing || !$eav) {
            if ($this->input($row, $field, $value, '') !== $value) {
                $this->stale($row['sku'], $field);
            }
        }
        if ($value === Fields::INHERIT && !$reversing
            && ($row['fallback'][$field] ?? '') !== ($change['after_effective'][$field] ?? '')
        ) {
            $this->stale($row['sku'], $field);
        }
        if ($target !== null && !$reversing) {
            $proposed = $eav ? EavValues::plan($state, $value) : $this->fields->relationState($field, $value, $state);
            if ($proposed !== $target) {
                $this->stale($row['sku'], $field);
            }
        }
    }

    /**
     * Format the inherited value shown at review time.
     *
     * @param string $field
     * @param string $value
     * @param string $effective
     * @param array $state
     * @return string
     */
    private function describeValue(string $field, string $value, string $effective, array $state): string
    {
        if ($value === Fields::INHERIT && ($state['store_ids'] ?? []) === [0]) {
            return (string)__('Missing row');
        }
        return $value === Fields::INHERIT && $effective !== ''
            ? (string)__('Use default (%1)', $this->fields->display($field, $effective))
            : $this->fields->display($field, $value);
    }

    /**
     * Stop the batch on any optimistic conflict.
     *
     * @param string $sku
     * @param string $field
     * @return never
     */
    private function stale(string $sku, string $field): never
    {
        throw new LocalizedException(__(
            '%1 · %2 changed or became read-only. Refresh the selection before trying again.',
            $sku,
            $this->fields->label($field)
        ));
    }
}
