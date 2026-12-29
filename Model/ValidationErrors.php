<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;

class ValidationErrors extends LocalizedException
{
    /**
     * @param array $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(__('Resolve the highlighted issues before continuing. Issues found: %1.', count($errors)));
    }
}
