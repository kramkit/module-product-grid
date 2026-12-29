<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Selection;
use KramKit\ProductGrid\Model\Jobs;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Capture extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::jobs';

    /**
     * @param Context $context
     * @param Access $access
     * @param Selection $selection
     * @param Jobs $jobs
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly Selection $selection,
        private readonly Jobs $jobs
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        try {
            $this->access->requireGrant('jobs');
            $provider = $this->selection->provider(Jobs::MAX_PRODUCTS);
            $id = $this->jobs->capture(
                $provider->getSelect(),
                $this->selection->storeId(),
                $this->getRequest()->getParam('selected') ?? []
            );
            return $this->resultRedirectFactory->create()->setPath('*/*/jobs', ['id' => $id]);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('catalog/product/index');
        }
    }
}
