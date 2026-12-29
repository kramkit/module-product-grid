<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use KramKit\ProductGrid\Model\Attribute\Metadata;
use KramKit\ProductGrid\Model\Attribute\Tiers;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\Exception\LocalizedException;

class Fields
{
    public const TYPES = ['name' => 'varchar', 'price' => 'decimal', 'status' => 'int', 'visibility' => 'int'];
    public const PROMOTION = [
        'special_price' => 'decimal', 'special_from_date' => 'datetime', 'special_to_date' => 'datetime'
    ];
    public const PRICES = ['price', 'special_price', 'special_from_date', 'special_to_date', Tiers::FIELD];
    public const INHERIT = '__INHERIT__';

    /**
     * @param Price $price
     * @param Metadata|null $metadata
     * @param Tiers|null $tiers
     * @param Relations|null $relations
     */
    public function __construct(
        private readonly Price $price,
        private readonly ?Metadata $metadata = null,
        private readonly ?Tiers $tiers = null,
        private readonly ?Relations $relations = null
    ) {
    }

    /**
     * Get optional merchandising fields and eligible custom attributes.
     *
     * @return array<string, string>
     */
    public function available(): array
    {
        return [
            'special_price' => (string)__('Special price'),
            'special_from_date' => (string)__('Special price starts'),
            'special_to_date' => (string)__('Special price ends'),
            Tiers::FIELD => (string)__('Customer group tier prices')
        ] + ($this->relations?->available() ?? []) + ($this->metadata?->available() ?? []);
    }

    /**
     * Keep field order consistent in the editor and history.
     *
     * @param string[] $extras
     * @return array
     */
    public function labels(array $extras = []): array
    {
        $labels = [
            'name' => __('Name'),
            'price' => __('Base price'),
            'status' => __('Status'),
            'visibility' => __('Visibility')
        ];
        foreach ($extras as $field) {
            $labels[$field] ??= $this->label($field);
        }
        return $labels;
    }

    /**
     * Resolve a single field label, including when historical attributes have been removed.
     *
     * @param string $field
     * @return string
     */
    public function label(string $field): string
    {
        $base = $this->labels();
        return (string)($base[$field] ?? match ($field) {
            'special_price' => __('Special price'),
            'special_from_date' => __('Special price starts'),
            'special_to_date' => __('Special price ends'),
            Tiers::FIELD => __('Customer group tier prices'),
            default => $this->metadata?->custom($field)?->getFrontendLabel()
                ?: ($this->relations?->available()[$field] ?? $field)
        });
    }

    /**
     * Identify the appropriate editor type for a field.
     *
     * @param string $field
     * @return string
     */
    public function input(string $field): string
    {
        if (str_starts_with($field, 'source_status_')) {
            return 'select';
        }
        if (str_starts_with($field, 'source_qty_')) {
            return 'number';
        }
        $attribute = $this->metadata?->custom($field);
        return match ($field) {
            'price', 'special_price' => 'number',
            'status', 'visibility' => 'select',
            'special_from_date', 'special_to_date' => 'date',
            Tiers::FIELD => 'textarea',
            default => match ($attribute?->getFrontendInput()) {
                'boolean' => 'select',
                'price' => 'number',
                null => 'text',
                default => $attribute->getFrontendInput()
            }
        };
    }

    /**
     * Check required input for the native attribute and source controls.
     *
     * @param string $field
     * @return bool
     */
    public function isRequired(string $field): bool
    {
        return isset(self::TYPES[$field]) || str_starts_with($field, 'source_')
            || (bool)$this->metadata?->custom($field)?->getIsRequired();
    }

    /**
     * Use native option identifiers for select and multiselect values.
     *
     * @param string $field
     * @return array
     */
    public function options(string $field): array
    {
        if (str_starts_with($field, 'source_status_')) {
            return [0 => __('Out of stock'), 1 => __('In stock')];
        }
        $attribute = $this->metadata?->custom($field);
        return match ($field) {
            'status' => Status::getOptionArray(),
            'visibility' => Visibility::getOptionArray(),
            default => $attribute ? $this->metadata->options($attribute) : []
        };
    }

    /**
     * Render merchant-facing labels for stored option identifiers.
     *
     * @param string $field
     * @param string $value
     * @return string
     */
    public function display(string $field, string $value): string
    {
        if ($value === self::INHERIT) {
            return (string)__('Use default');
        }
        $options = $this->options($field);
        if ($value !== '' && $this->input($field) === 'multiselect') {
            return implode(', ', array_map(
                static fn (string $id): string => (string)($options[$id] ?? $id),
                explode(',', $value)
            ));
        }
        return (string)($options[$value] ?? $value);
    }

    /**
     * Validate authorized values for one field before planning writes.
     *
     * @param string $field
     * @param string $value
     * @param array $row
     * @return string
     */
    public function normalize(string $field, string $value, array $row = []): string
    {
        if ($this->relations?->supports($field)) {
            return $this->relations->normalize($field, $value, $row);
        }
        if ($field === 'price' || $field === 'special_price') {
            return $field === 'special_price' && trim($value) === '' ? '' : $this->price->normalize($value);
        }
        if ($field === 'name') {
            return $this->text($value, 255, true, false, false);
        }
        if ($field === 'status' || $field === 'visibility') {
            return $this->choices($field, $value, true, false);
        }
        if ($field === 'special_from_date' || $field === 'special_to_date') {
            return $this->date($value, false);
        }
        if ($field === Tiers::FIELD && $this->tiers) {
            return $this->tiers->normalize($value);
        }

        $attribute = $this->metadata?->custom($field);
        if (!$attribute) {
            throw new LocalizedException(__('This field is unavailable.'));
        }
        $required = (bool)$attribute->getIsRequired();
        $type = $attribute->getBackendType();
        return match ($attribute->getFrontendInput()) {
            'select', 'boolean' => $this->choices($field, $value, $required, false),
            'multiselect' => $this->choices($field, $value, $required, true),
            'date' => $this->date($value, $required),
            'price' => $this->number($value, 'decimal', $required, false),
            default => match ($type) {
                'int', 'decimal' => $this->number($value, $type, $required),
                default => $this->text(
                    $value,
                    $type === 'varchar' ? 255 : 65535,
                    $required,
                    $type === 'text',
                    $type === 'text'
                )
            }
        };
    }

    /**
     * Apply optional half-up rounding to the requested price increment.
     *
     * @param string $field
     * @param string $value
     * @param string $step
     * @return string
     */
    public function round(string $field, string $value, string $step): string
    {
        if ($step === '' || $value === '' || !in_array($field, ['price', 'special_price'], true)) {
            return $value;
        }
        if (!in_array($step, ['0.01', '0.05', '0.10', '1.00'], true)) {
            throw new LocalizedException(__('Select a supported rounding increment.'));
        }
        $halfStep = bcdiv($step, '2', 4);
        return $this->price->normalize(bcmul(bcdiv(bcadd($value, $halfStep, 4), $step, 0), $step, 4));
    }

    /**
     * Calculate the exact native state of one relation after an edit.
     *
     * @param string $field
     * @param string $value
     * @param array $state
     * @return array
     */
    public function relationState(string $field, string $value, array $state): array
    {
        return $this->relations?->supports($field) ? $this->relations->plan($field, $value, $state) : $state;
    }

    /**
     * Validate Unicode text within its native capacity.
     *
     * @param string $value
     * @param int $limit
     * @param bool $required
     * @param bool $multiline
     * @param bool $byteLimit
     * @return string
     */
    private function text(string $value, int $limit, bool $required, bool $multiline, bool $byteLimit): string
    {
        $control = $multiline ? '/[<>\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u' : '/[<>\x00-\x1f\x7f]/u';
        if (!mb_check_encoding($value, 'UTF-8') || ($required && trim($value) === '')
            || ($byteLimit ? strlen($value) : mb_strlen($value)) > $limit || preg_match($control, $value)
        ) {
            throw new LocalizedException(
                __('Enter valid text within the field limit, without HTML or control characters.')
            );
        }
        return $value;
    }

    /**
     * Require distinct native option identifiers within the attribute's storage limits.
     *
     * @param string $field
     * @param string $value
     * @param bool $required
     * @param bool $multiple
     * @return string
     */
    private function choices(string $field, string $value, bool $required, bool $multiple): string
    {
        if ($value === '' && !$required) {
            return '';
        }
        $options = $this->options($field);
        $values = $multiple ? array_map('trim', explode(',', $value)) : [$value];
        foreach ($values as $option) {
            if (!isset($options[$option])) {
                throw new LocalizedException(__('Choose valid options for this attribute.'));
            }
        }
        if (count(array_unique($values)) !== count($values)) {
            throw new LocalizedException(__('Select each option only once.'));
        }
        $value = implode(',', $values);
        if (strlen($value) > ($this->metadata?->custom($field)?->getBackendType() === 'text' ? 65535 : 255)) {
            throw new LocalizedException(__('The selected options exceed the storage limit.'));
        }
        return $value;
    }

    /**
     * Accept a calendar date or an exact stored datetime.
     *
     * @param string $value
     * @param bool $required
     * @return string
     */
    private function date(string $value, bool $required): string
    {
        $value = trim($value);
        if ($value === '' && !$required) {
            return '';
        }
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:[ T]([01]\d|2[0-3]):([0-5]\d):([0-5]\d))?\z/', $value, $parts)
            || (int)$parts[1] < 1000 || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
        ) {
            throw new LocalizedException(__('Enter a valid date as YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.'));
        }
        return substr($value, 0, 10) . ' ' . (isset($parts[4]) ? implode(':', array_slice($parts, 4)) : '00:00:00');
    }

    /**
     * Validate native integer and decimal EAV storage.
     *
     * @param string $value
     * @param string $type
     * @param bool $required
     * @param bool $signed
     * @return string
     */
    private function number(string $value, string $type, bool $required, bool $signed = true): string
    {
        $value = trim($value);
        if ($value === '' && !$required) {
            return '';
        }
        if ($type === 'decimal') {
            if (!preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?\z/', $value, $parts)
                || (!$signed && $parts[1] === '-')
            ) {
                throw new LocalizedException(
                    $signed ? __('Enter a decimal value.') : __('Enter a nonnegative decimal.')
                );
            }
            if (strlen(ltrim($parts[2], '0')) > 14 || strlen(rtrim($parts[3] ?? '', '0')) > 6) {
                throw new LocalizedException(__('Enter at most 14 whole digits and six decimal places.'));
            }
            return bcadd($value, '0', 6);
        }
        if (!preg_match('/\A-?[0-9]+\z/', $value) || bccomp($value, '-2147483648') < 0
            || bccomp($value, '2147483647') > 0
        ) {
            throw new LocalizedException(__('Enter a whole number from -2147483648 to 2147483647.'));
        }
        return (string)(int)$value;
    }
}
