<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Jobs;
use KramKit\ProductGrid\Model\Workspace;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Manage extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::jobs';

    /**
     * @param Context $context
     * @param Jobs $jobs
     * @param Workspace $workspace
     */
    public function __construct(
        Context $context,
        private readonly Jobs $jobs,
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
            $data = $this->getRequest()->getPostValue();
            $id = (int)($data['job_id'] ?? 0);
            if (!is_string($data['fingerprint'] ?? null) || !is_string($data['operation'] ?? null)) {
                throw new LocalizedException(__('Choose a job action.'));
            }
            $revision = $this->jobs->manage($id, $data['fingerprint'], $data['operation'], $data);
            if ($revision) {
                return $this->workspace->open(
                    array_keys($revision['initial']),
                    $revision['store'],
                    $revision['extras'],
                    $revision
                );
            }
            $this->messageManager->addSuccessMessage(__('Job #%1 updated.', $id));
            return $this->resultRedirectFactory->create()->setPath('*/*/jobs', ['id' => $id]);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('*/*/jobs');
        }
    }
}
