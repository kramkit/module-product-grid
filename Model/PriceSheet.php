<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;

class PriceSheet
{
    /**
     * @param Price $price
     */
    public function __construct(private readonly Price $price)
    {
    }

    /**
     * Map tab-separated rows by exact SKU and reject the whole sheet on any error.
     *
     * @param array<int,array> $rows
     * @param string $text
     * @return array<int,string>
     */
    public function match(array $rows, string $text): array
    {
        $bySku = [];
        foreach ($rows as $id => $row) {
            // A prefix preserves numeric SKUs and their leading zeros as string keys.
            $bySku['sku:' . $row['sku']][] = $id;
        }

        $lines = preg_split('/\r\n|\n|\r/', $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        $result = [];
        $firstDataLine = 0;
        if (isset($lines[0])) {
            $header = explode("\t", $lines[0]);
            if (count($header) === 2 && strcasecmp($header[0], 'sku') === 0
                && strcasecmp($header[1], 'price') === 0
            ) {
                $firstDataLine = 1;
            }
        }

        $lineCount = count($lines);
        for ($index = $firstDataLine; $index < $lineCount; $index++) {
            $lineNumber = $index + 1;
            if ($index - $firstDataLine >= Selection::LIMIT) {
                throw new LocalizedException(
                    __('Line %1 exceeds the price sheet limit of %2 products.', $lineNumber, Selection::LIMIT)
                );
            }
            $columns = explode("\t", $lines[$index]);
            if (count($columns) !== 2 || trim($columns[0]) === '' || trim($columns[1]) === '') {
                throw new LocalizedException(
                    __('Line %1 must contain a SKU and a price separated by a tab.', $lineNumber)
                );
            }

            $matches = $bySku['sku:' . $columns[0]] ?? [];
            if (!$matches) {
                throw new LocalizedException(__('Line %1 does not match a selected SKU.', $lineNumber));
            }
            if (count($matches) !== 1) {
                throw new LocalizedException(__('Line %1 matches more than one selected product.', $lineNumber));
            }
            $id = $matches[0];
            if (isset($result[$id])) {
                throw new LocalizedException(__('Line %1 repeats a SKU.', $lineNumber));
            }
            if (array_key_exists('price', $rows[$id]['blocked'])) {
                throw new LocalizedException(__('The price on line %1 cannot be edited.', $lineNumber));
            }
            try {
                $result[$id] = $this->price->normalize($columns[1]);
            } catch (LocalizedException $exception) {
                throw new LocalizedException(__('Line %1 contains an invalid price.', $lineNumber), $exception);
            }
        }

        if (!$result) {
            throw new LocalizedException(__('Paste at least one SKU and price.'));
        }

        return $result;
    }
}
