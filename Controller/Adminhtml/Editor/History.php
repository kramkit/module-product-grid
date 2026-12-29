<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class History extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::view';

    /**
     * @param Context $context
     * @param PageFactory $pages
     * @param Batches $batches
     * @param Access $access
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pages,
        private readonly Batches $batches,
        private readonly Access $access
    ) {
        parent::__construct($context);
    }

    /**
     * Require product access before loading change history.
     *
     * @return bool
     */
    protected function _isAllowed()
    {
        return $this->access->canView();
    }

    /**
     * Display the requested page of committed batches.
     *
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $criteria = self::criteria($this->getRequest()->getParams());
        $history = $this->batches->historyPage(
            $criteria['p'],
            $criteria['sku'],
            $criteria['product_id'],
            $criteria['batch']
        );
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_ProductGrid::history');
        $page->getConfig()->getTitle()->prepend(__('Bulk Edit History'));
        $page->getLayout()->getBlock('kramkit.productgrid.history')->addData($history + [
            'criteria' => $criteria,
            'can_export' => $this->access->allows('export')
        ]);
        return $page;
    }

    /**
     * Parse the same search criteria for viewing, exporting and returning from a refresh.
     *
     * @param array $input
     * @return array
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Pure request input normalization.
    public static function criteria(array $input): array
    {
        $sku = $input['sku'] ?? '';
        return [
            'p' => self::positiveInt($input['p'] ?? 1, 1000000) ?: 1,
            'sku' => is_string($sku) ? mb_substr($sku, 0, 64) : '',
            'product_id' => self::positiveInt($input['product_id'] ?? 0),
            'batch' => self::positiveInt($input['batch'] ?? 0)
        ];
    }

    /**
     * Parse an integer within the unsigned catalog ID range.
     *
     * @param mixed $value
     * @param int $maximum
     * @return int
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Pure request input normalization.
    public static function positiveInt(mixed $value, int $maximum = 4294967295): int
    {
        if (!is_int($value) && !is_string($value)) {
            return 0;
        }
        return (int)filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => $maximum]
        ]);
    }
}
