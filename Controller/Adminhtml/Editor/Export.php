<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use KramKit\ProductGrid\Model\Export as CsvExport;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Psr\Log\LoggerInterface;

class Export extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::export';

    /**
     * @param Context $context
     * @param Access $access
     * @param Batches $batches
     * @param CsvExport $export
     * @param RawFactory $rawFactory
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly Batches $batches,
        private readonly CsvExport $export,
        private readonly RawFactory $rawFactory,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Require both history visibility and export permission.
     *
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->access->canView() && $this->access->allows('export');
    }

    /**
     * Export the active history page using the same field and scope masking.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $criteria = History::criteria((array)$this->getRequest()->getPostValue());
        try {
            $this->access->requireGrant('export');
            $batches = $this->batches->history(
                $criteria['p'],
                $criteria['sku'],
                $criteria['product_id'],
                $criteria['batch']
            );
            return $this->rawFactory->create()
                ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="bulk-edit-history.csv"', true)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)
                ->setContents($this->export->csv($batches));
        } catch (\Throwable $e) {
            $this->logger->error('Product grid history export failed.', ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Could not export this history page.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/history', ['_query' => $criteria]);
        }
    }
}
