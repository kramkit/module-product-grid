<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Workspace;
use Magento\Framework\View\Result\PageFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Start extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::view';

    /**
     * @param Context $context
     * @param Access $access
     * @param Workspace $workspace
     * @param PageFactory $pages
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly Workspace $workspace,
        private readonly PageFactory $pages
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        try {
            $actor = $this->access->actor();
            $page = $this->pages->create();
            $page->setActiveMenu('KramKit_ProductGrid::start');
            $page->getConfig()->getTitle()->prepend(__('Product Grid & Bulk Editor'));
            $page->getLayout()->getBlock('kramkit.productgrid.start')->addData([
                'preference_key' => hash('sha256', (string)$actor),
                'stores' => $this->workspace->stores(),
                'available' => $this->workspace->available(),
                'jobs' => $this->access->allows('jobs')
            ]);
            return $page;
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('catalog/product/index');
        }
    }
}
