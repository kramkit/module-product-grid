<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Batches;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Refresh extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::apply';

    /**
     * @param Context $context
     * @param Access $access
     * @param Batches $batches
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly Batches $batches,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Require the native catalog mass-update and module apply grants.
     *
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->access->canApply();
    }

    /**
     * Retry derived data and return to the operator's history search.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $input = (array)$this->getRequest()->getPostValue();
        $id = History::positiveInt($input['batch_id'] ?? 0);
        try {
            if (!$id) {
                throw new LocalizedException(__('Choose a batch to refresh.'));
            }
            $this->batches->refresh($id);
            $this->messageManager->addSuccessMessage(__('Checked the index refresh for batch #%1.', $id));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Product grid refresh failed.', ['batch' => $id, 'exception' => $e]);
            $this->messageManager->addErrorMessage(__('Could not check the refresh. Review the batch status.'));
        }
        return $this->resultRedirectFactory->create()
            ->setPath('*/*/history', ['_query' => History::criteria($input)]);
    }
}
