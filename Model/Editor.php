<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;

class Editor
{
    /**
     * @param Drafts $drafts
     * @param Price $price
     * @param Sheet $sheet
     * @param Catalog $catalog
     * @param Planner $planner
     * @param Batches $batches
     * @param Access $access
     * @param Policy $policy
     * @param Jobs $jobs
     */
    public function __construct(
        private readonly Drafts $drafts,
        private readonly Price $price,
        private readonly Sheet $sheet,
        private readonly Catalog $catalog,
        private readonly Planner $planner,
        private readonly Batches $batches,
        private readonly Access $access,
        private readonly Policy $policy,
        private readonly Jobs $jobs
    ) {
    }

    /**
     * Resolve a multi-column sheet against the original selection without saving products.
     *
     * @param string $token
     * @param string $text
     * @param string $format
     * @return array<int,array>
     */
    public function paste(string $token, string $text, string $format = 'clipboard'): array
    {
        return $this->sheet->match($this->drafts->rows($token), $text, $format);
    }

    /**
     * Apply a decimal operation to the current working prices of the checked rows.
     *
     * @param string $token
     * @param array<int,string> $prices
     * @param string $operation
     * @param string $operand
     * @return array<int,string>
     */
    public function calculate(string $token, array $prices, string $operation, string $operand): array
    {
        $rows = $this->drafts->rows($token);
        if (!$prices || !$this->access->canPrice()) {
            throw new LocalizedException(__('Select products with editable prices.'));
        }
        $result = [];
        foreach ($prices as $id => $value) {
            if (!isset($rows[$id]) || isset($rows[$id]['blocked']['price']) || !is_string($value)) {
                throw new LocalizedException(__('Deselect rows with read-only prices and try again.'));
            }
            try {
                $result[$id] = $this->price->change($value, $operation, $operand);
            } catch (LocalizedException $e) {
                throw new LocalizedException(__('%1 — %2', $rows[$id]['sku'], $e->getMessage()));
            }
        }
        return $result;
    }

    /**
     * Check the live values and retain the approved candidate on the server.
     *
     * @param string $token
     * @param array<int,array> $edits
     * @param string $rounding
     * @return array
     */
    public function preview(string $token, array $edits, string $rounding = ''): array
    {
        $rows = $this->drafts->rows($token);
        $changes = $errors = [];
        $options = ['rounding' => $rounding, 'allow_empty' => true];
        foreach ($edits as $id => $cells) {
            try {
                $changes += $this->planner->build($rows, [$id => $cells], $options);
            } catch (LocalizedException $e) {
                $invalid = $this->invalidCells($rows[$id] ?? [], $id, $cells, $rounding);
                array_push($errors, ...($invalid ?: [[
                    'id' => $id, 'field' => is_array($cells) ? array_key_first($cells) : '',
                    'message' => $e->getMessage()
                ]]));
            }
        }
        if ($changes) {
            ksort($changes, SORT_NUMERIC);
            $current = $this->catalog->snapshotFor($changes);
            foreach ($changes as $id => $change) {
                try {
                    $this->planner->check($current, [$id => $change]);
                    $this->policy->approval([$id => $change]);
                } catch (LocalizedException $e) {
                    $errors[] = ['id' => $id, 'field' => array_key_first($change['after']),
                        'message' => $e->getMessage()];
                }
            }
        }
        if ($errors) {
            throw new ValidationErrors($errors);
        }
        if (!$changes) {
            throw new LocalizedException(__('Change at least one value before reviewing.'));
        }
        $this->catalog->validate($changes);
        $requires = $this->policy->approval($changes);
        return [
            'review' => $this->drafts->review($token, $changes),
            'products' => count($changes),
            'cells' => $this->planner->describe($changes),
            'meta' => $this->policy->metadata($changes),
            'pricing' => $this->access->canPrice() ? $this->planner->pricing($changes) : [],
            'requiresApproval' => $requires,
            'revision' => (bool)$this->drafts->revision($token),
            'manualRecovery' => $this->policy->manual($changes)
        ];
    }

    /**
     * Identify every malformed cell without discarding other rows.
     *
     * @param array $row
     * @param int|string $id
     * @param mixed $cells
     * @param string $rounding
     * @return array
     */
    private function invalidCells(array $row, int|string $id, mixed $cells, string $rounding): array
    {
        $errors = [];
        foreach (is_array($cells) ? $cells : [] as $field => $input) {
            try {
                if (!is_string($input) || !is_string($field) || !isset($row['values'][$field])
                    || isset($row['blocked'][$field])
                ) {
                    throw new LocalizedException(__('This cell cannot be edited.'));
                }
                $this->planner->input($row, $field, $input, $rounding);
            } catch (LocalizedException $error) {
                $errors[] = [
                    'id' => $id, 'field' => $field, 'message' => $error->getMessage()
                ];
            }
        }
        return $errors;
    }

    /**
     * Persist only the changes that match the latest review token.
     *
     * @param string $token
     * @param string $review
     * @param string $title
     * @param string $schedule
     * @return int
     */
    public function save(string $token, string $review, string $title = '', string $schedule = ''): int
    {
        $job = $this->jobs->save(
            $this->drafts->reviewed($token, $review),
            $title,
            $schedule,
            $this->drafts->revision($token)
        );
        $this->drafts->consume($token, $review);
        return $job;
    }

    /**
     * Apply a reviewed interactive edit and retire the session draft on success.
     *
     * @param string $token
     * @param string $review
     * @return int
     */
    public function apply(string $token, string $review): int
    {
        if ($this->drafts->revision($token)) {
            throw new LocalizedException(__('Save this revision, then queue it from Bulk Edit Jobs.'));
        }
        $batch = $this->batches->apply($review, $this->drafts->reviewed($token, $review));
        $this->drafts->consume($token, $review);
        return $batch;
    }
}
