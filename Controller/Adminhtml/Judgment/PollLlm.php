<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Controller\Adminhtml\Judgment;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentService;
use Throwable;

class PollLlm extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_OpenSearchRelevanceWorkbench::view';

    public function __construct(
        Context $context,
        private readonly LlmJudgmentService $judgmentService
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $state = $this->judgmentService->poll(
                (string)$this->getRequest()->getParam('judgment_uuid', ''),
                gmdate(DATE_RFC3339),
                bin2hex(random_bytes(16))
            );
            $this->messageManager->addSuccessMessage(__('LLM judgment state refreshed: %1.', $state));
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(__(
                'LLM judgment state could not be refreshed. The last recorded state was preserved.'
            ));
        }

        return $this->resultRedirectFactory->create()->setPath('osrw/workbench/index', [
            '_fragment' => 'judge',
        ]);
    }
}
