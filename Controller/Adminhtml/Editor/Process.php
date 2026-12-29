<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Controller\Adminhtml\Editor;

use KramKit\ProductGrid\Model\Editor;
use KramKit\ProductGrid\Model\MembershipOptions;
use KramKit\ProductGrid\Model\ValidationErrors;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Process extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductGrid::view';

    /**
     * @param Context $context
     * @param JsonFactory $result
     * @param Editor $editor
     * @param MembershipOptions $options
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $result,
        private readonly Editor $editor,
        private readonly MembershipOptions $options,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Handle a single calculation, paste, preview or confirmation request.
     *
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $json = $this->result->create();
        try {
            $raw = $this->getRequest()->getPostValue('payload');
            if (!is_string($raw) || strlen($raw) > 262144) {
                throw new LocalizedException(__('Invalid edit request.'));
            }
            $body = json_decode($raw, true, 8);
            if (!is_array($body) || !is_string($body['token'] ?? null)) {
                throw new LocalizedException(__('Reopen this selection from Products.'));
            }
            $token = $body['token'];
            $data = match ($body['action'] ?? '') {
                'options' => $this->options->search(
                    $token,
                    $this->text($body, 'field'),
                    $this->text($body, 'search', 400)
                ),
                'paste' => ['values' => $this->editor->paste(
                    $token,
                    $this->text($body, 'sheet', 100000),
                    isset($body['format']) ? $this->text($body, 'format') : 'clipboard'
                )],
                'calculate' => ['prices' => $this->editor->calculate(
                    $token,
                    $this->values($body),
                    $this->text($body, 'operation'),
                    $this->text($body, 'operand')
                )],
                'preview' => $this->editor->preview(
                    $token,
                    $this->values($body),
                    isset($body['rounding']) ? $this->text($body, 'rounding') : ''
                ),
                'save' => ['job' => $this->editor->save(
                    $token,
                    $this->text($body, 'review'),
                    $this->text($body, 'title', 640),
                    $this->text($body, 'schedule')
                )],
                'apply' => ['batch' => $this->editor->apply($token, $this->text($body, 'review'))],
                default => throw new LocalizedException(__('Choose a supported action.'))
            };
            return $json->setData(['success' => true, 'data' => $data]);
        } catch (ValidationErrors $e) {
            return $json->setData(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors]);
        } catch (LocalizedException $e) {
            return $json->setData(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logger->error('Product grid request failed.', ['exception' => $e]);
            return $json->setData([
                'success' => false,
                'message' => __('The request failed. Check Bulk Edit History before retrying.')
            ]);
        }
    }

    /**
     * Validate the structure of a cell update or price calculation.
     *
     * @param array $body
     * @return array
     */
    private function values(array $body): array
    {
        if (!is_array($body['values'] ?? null)) {
            throw new LocalizedException(__('Supply the values to edit.'));
        }
        return $body['values'];
    }

    /**
     * Limit the length of submitted tokens, pasted values and arithmetic operands.
     *
     * @param array $body
     * @param string $key
     * @param int $limit
     * @return string
     */
    private function text(array $body, string $key, int $limit = 128): string
    {
        if (!is_string($body[$key] ?? null) || strlen($body[$key]) > $limit) {
            throw new LocalizedException(__('Invalid edit parameter.'));
        }
        return $body[$key];
    }
}
