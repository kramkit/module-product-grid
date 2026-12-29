<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;

class Export
{
    // phpcs:disable Magento2.Functions.DiscouragedFunction -- Anonymous PHP stream with explicit RFC CSV escaping.
    /**
     * Serialize history entries after Batches has applied visibility and scope masking.
     *
     * @param array $batches
     * @return string
     */
    public function csv(array $batches): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new LocalizedException(__('Could not open the CSV export.'));
        }

        try {
            $this->write($stream, [
                'Batch ID', 'Committed at (UTC)', 'Admin ID', 'Store view ID',
                'SKU', 'Field', 'Before', 'After'
            ]);
            foreach ($batches as $batch) {
                foreach ($batch['changes'] as $cell) {
                    $this->write($stream, [
                        $batch['batch_id'], $batch['created_at'], $batch['admin_id'],
                        $batch['store_id'] ?? '', $cell['sku'], $cell['field'], $cell['before'], $cell['after']
                    ]);
                }
            }
            rewind($stream);
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new LocalizedException(__('Could not read the CSV export.'));
            }
            return $contents;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Preserve multiline and quoted values while preventing spreadsheet formula interpretation.
     *
     * @param resource $stream
     * @param array $row
     * @return void
     */
    private function write($stream, array $row): void
    {
        $safe = array_map(static function ($input): string {
            $value = (string)$input;
            return preg_match('/^(?:[\t\r\n]|[\p{Z}\p{C}\s]*[=+\-@＝＋－＠])/u', $value)
                ? "'" . $value
                : $value;
        }, $row);
        if (fputcsv($stream, $safe, ',', '"', '', "\r\n") === false) {
            throw new LocalizedException(__('Could not write the CSV export.'));
        }
    }
    // phpcs:enable Magento2.Functions.DiscouragedFunction
}
