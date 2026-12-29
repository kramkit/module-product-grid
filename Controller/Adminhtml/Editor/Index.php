<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Selection;
use KramKit\ProductGrid\Model\Workspace;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Index extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::view';

    /**
     * @param Context $context
     * @param Access $access
     * @param Selection $selection
     * @param Workspace $workspace
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly Selection $selection,
        private readonly Workspace $workspace
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        try {
            $this->access->actor();
            return $this->workspace->open($this->selection->resolve(), $this->selection->storeId());
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('catalog/product/index');
        }
    }
}
