<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\JobOverview;
use Magento\Framework\View\Result\PageFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Jobs extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::jobs';

    /**
     * @param Context $context
     * @param JobOverview $overview
     * @param PageFactory $pages
     */
    public function __construct(
        Context $context,
        private readonly JobOverview $overview,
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
            $data = $this->overview->read(
                max(0, (int)$this->getRequest()->getParam('id')),
                max(1, min(100000, (int)$this->getRequest()->getParam('p'))),
                (bool)$this->getRequest()->getParam('issues')
            );
            $page = $this->pages->create();
            $page->setActiveMenu('KramKit_ProductGrid::jobs');
            $page->getConfig()->getTitle()->prepend(__('Bulk Edit Jobs'));
            $page->getLayout()->getBlock('kramkit.productgrid.jobs')->addData($data);
            return $page;
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('catalog/product/index');
        }
    }
}
