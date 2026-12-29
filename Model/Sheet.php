<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;

/** Parse spreadsheet data as text. Never interpret formulas or use row position as product identity. */
class Sheet
{
    /**
     * @param Planner $planner
     * @param Fields $fields
     * @param Access $access
     */
    public function __construct(
        private readonly Planner $planner,
        private readonly Fields $fields,
        private readonly Access $access
    ) {
    }

    /**
     * Validate the whole paste before returning any edits to the grid.
     *
     * @param array $rows
     * @param string $text
     * @param string $format
     * @return array
     */
    public function match(array $rows, string $text, string $format = 'clipboard'): array
    {
        if (!in_array($format, ['clipboard', 'csv', 'tsv'], true) || strlen($text) > 100000
            || !mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")
        ) {
            throw new LocalizedException(__('Use a UTF-8 CSV or TSV file of up to 100,000 bytes.'));
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $lines = preg_split('/\r\n?|\n/', rtrim($text, "\r\n"), Selection::LIMIT + 2);
        $map = [];
        foreach ($rows as $id => $row) {
            $map['#' . $row['sku']][] = $id;
        }
        $first = $this->cells($lines[0], $format, 1);
        $header = strcasecmp(trim($first[0]), 'sku') === 0
            && (count($first) !== 2 || !is_numeric($first[1]));
        if (!$header && $format !== 'clipboard') {
            throw new LocalizedException(__('Start CSV and TSV files with SKU followed by column codes.'));
        }
        $columns = $header ? array_map('trim', array_slice($first, 1)) : ['price'];
        if ($header) {
            unset($lines[0]);
        }
        if (count($columns) === 1 && strcasecmp($columns[0], 'price') === 0) {
            $columns = ['price'];
        }
        if (!$lines || count($lines) > Selection::LIMIT || !$columns || count($columns) > 20
            || count(array_unique($columns)) !== count($columns)
        ) {
            throw new LocalizedException(__('Use 1 to 50 data rows and unique column codes after SKU.'));
        }
        $errors = $result = $seen = [];
        foreach ($lines as $index => $line) {
            $values = $this->cells($line, $format, $index + 1);
            $sku = array_shift($values);
            $ids = $map['#' . $sku] ?? [];
            $id = $ids[0] ?? 0;
            $error = static function (string $field, $message) use (&$errors, $index, $id): void {
                $errors[] = ['line' => $index + 1, 'id' => $id, 'field' => $field, 'message' => (string)$message];
            };
            if (count($ids) !== 1 || isset($seen[$id])) {
                $error('sku', __('Use a unique SKU in this selection, with the original spelling.'));
                continue;
            }
            $seen[$id] = true;
            if (count($values) !== count($columns)) {
                $error('sku', __('The number of cells does not match the header.'));
                continue;
            }
            foreach ($columns as $n => $code) {
                $value = $values[$n];
                try {
                    if (!array_key_exists($code, $rows[$id]['values']) || !$this->access->canField($code)
                        || isset($rows[$id]['blocked'][$code])
                    ) {
                        throw new LocalizedException(__('Add the column or choose an editable field.'));
                    }
                    $choices = $this->fields->options($code);
                    if ($choices && !isset($choices[$value])) {
                        $matches = array_keys(array_filter($choices, static fn ($label) => (string)$label === $value));
                        if (count($matches) === 1) {
                            $value = (string)$matches[0];
                        }
                    }
                    if ($value === '' && $code !== 'name') {
                        throw new LocalizedException(
                            __('Blank spreadsheet cells are not accepted. Clear a value in the grid.')
                        );
                    }
                    $normalized = $this->planner->input($rows[$id], $code, $value, '');
                    $result[$id][$code] = in_array($code, ['name', 'price', 'visibility', 'status'], true)
                        ? $normalized : $value;
                } catch (LocalizedException $e) {
                    $error($code, $e->getMessage());
                }
            }
            if (count($result[$id] ?? []) === count($columns)) {
                try {
                    $this->planner->build($rows, [$id => $result[$id]], ['allow_empty' => true]);
                } catch (LocalizedException $e) {
                    $error(array_key_first($result[$id]), $e->getMessage());
                }
            }
        }
        if ($errors) {
            throw new ValidationErrors($errors);
        }
        return $result;
    }

    /**
     * Accept one physical row per product and reject broken quoting before decoding a CSV row.
     *
     * @param string $line
     * @param string $format
     * @param int $number
     * @return string[]
     */
    private function cells(string $line, string $format, int $number): array
    {
        if ($format !== 'csv') {
            return explode("\t", $line);
        }
        $field = '(?:"[^"]*+(?:""[^"]*+)*+"|[^",]*+)';
        if (!preg_match('/^' . $field . '(?:,' . $field . '){0,20}$/D', $line) || $line === '') {
            throw new LocalizedException(__('Check CSV quotes and the column count on line %1.', $number));
        }
        return str_getcsv($line, ',', '"', '');
    }
}
