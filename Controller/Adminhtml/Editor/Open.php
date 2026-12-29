<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Workspace;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Open extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::view';

    /**
     * @param Context $context
     * @param Access $access
     * @param Workspace $workspace
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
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
            $data = $this->getRequest()->getPostValue();
            $store = $data['store_id'] ?? '0';
            $extra = $data['extras'] ?? [];
            $ids = $data['ids'] ?? null;
            if (!is_string($store) || !preg_match('/^\d{1,5}$/D', $store)
                || !is_array($extra) || array_filter($extra, 'is_string') !== $extra
            ) {
                throw new LocalizedException(__('Check your field selection and scope.'));
            }
            if ($ids === null && is_string($data['skus'] ?? null) && strlen($data['skus']) <= 16000) {
                $ids = $this->workspace->lookup($data['skus']);
            } elseif (!is_array($ids) || !$ids || count($ids) > 50
                || count(array_filter($ids, static fn ($id) => is_string($id) && preg_match('/^[1-9]\d{0,9}$/D', $id)))
                !== count($ids)
            ) {
                throw new LocalizedException(__('Choose between 1 and 50 products.'));
            }
            return $this->workspace->open(array_map('intval', $ids), (int)$store, $extra);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('catalog/product/index');
        }
    }
}
