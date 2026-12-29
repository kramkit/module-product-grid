<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Batches;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Undo extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::undo';

    /**
     * @param Context $context
     * @param Batches $batches
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly Batches $batches,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Request a checked reversal and return to the history.
     *
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        try {
            $id = filter_var($this->getRequest()->getPostValue('batch_id'), FILTER_VALIDATE_INT);
            if (!$id || $id < 1) {
                throw new LocalizedException(__('Choose a batch to reverse.'));
            }
            $result = $this->batches->undo($id);
            $this->messageManager->addSuccessMessage(__('Reversed batch #%1 in batch #%2.', $id, $result));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Product grid undo failed.', ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Could not confirm the reversal. Check the batch history.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/history');
    }
}
