<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;

class Price
{
    private const MAXIMUM = '99999999.9999';

    /**
     * Canonicalize a decimal value without losing significant stored digits.
     *
     * @param string $input
     * @return string
     */
    public function normalize(string $input): string
    {
        $input = trim($input);
        if (!preg_match('/\A([0-9]+)(?:\.([0-9]+))?\z/', $input, $matches)) {
            throw new LocalizedException(__('Enter a nonnegative decimal price.'));
        }

        $whole = ltrim($matches[1], '0');
        $fraction = rtrim($matches[2] ?? '', '0');
        if (strlen($whole) > 8 || strlen($fraction) > 4) {
            throw new LocalizedException(
                __('The price must be at most 99999999.9999 and have at most four decimal places.')
            );
        }

        return ($whole === '' ? '0' : $whole) . '.' . str_pad($fraction, 4, '0');
    }

    /**
     * Calculate with exact decimal arithmetic and round the final price half up.
     *
     * @param string $current
     * @param string $operation
     * @param string $operand
     * @return string
     */
    public function change(string $current, string $operation, string $operand): string
    {
        $current = $this->normalize($current);
        $operand = $this->normalize($operand);

        if ($operation === 'increase_percent' || $operation === 'decrease_percent') {
            if (bccomp($operand, '10000', 4) > 0
                || ($operation === 'decrease_percent' && bccomp($operand, '100', 4) > 0)
            ) {
                throw new LocalizedException(__('The percentage must not exceed 10000, or 100 for a decrease.'));
            }

            // Four-place inputs produce an eight-place product and a ten-place percentage.
            $difference = bcdiv(bcmul($current, $operand, 8), '100', 10);
            $result = $operation === 'increase_percent'
                ? bcadd($current, $difference, 10)
                : bcsub($current, $difference, 10);
        } else {
            $result = match ($operation) {
                'set' => $operand,
                'add' => bcadd($current, $operand, 10),
                'subtract' => bcsub($current, $operand, 10),
                default => throw new LocalizedException(__('Select a valid price operation.')),
            };
        }

        if (bccomp($result, '0', 10) < 0 || bccomp($result, self::MAXIMUM, 10) > 0) {
            throw new LocalizedException(__('The resulting price must be between 0 and 99999999.9999.'));
        }

        return bcadd(bcadd($result, '0.00005', 10), '0', 4);
    }
}
