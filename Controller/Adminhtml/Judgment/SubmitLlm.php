<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Controller\Adminhtml\Judgment;

use InvalidArgumentException;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunPreviewService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmSubmissionUncertainException;
use Throwable;

class SubmitLlm extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_OpenSearchRelevanceWorkbench::authorize_paid_judgments';

    public function __construct(
        Context $context,
        private readonly LlmRunPreviewService $previewService,
        private readonly LlmJudgmentService $judgmentService,
        private readonly Session $authSession
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            if ((string)$this->getRequest()->getParam('confirm_exact_envelope', '') !== '1') {
                throw new InvalidArgumentException('Exact LLM envelope confirmation is required');
            }

            $preview = $this->previewService->create(
                (string)$this->getRequest()->getParam('snapshot_uuid', ''),
                (string)$this->getRequest()->getParam('baseline_uuid', ''),
                (string)$this->getRequest()->getParam('candidate_uuid', ''),
                (string)$this->getRequest()->getParam('model_id', ''),
                (int)$this->getRequest()->getParam('result_depth', 5)
            );
            $actorId = (int)($this->authSession->getUser()?->getId() ?? 0);
            $judgmentUuid = $this->judgmentService->submit(
                $preview,
                (string)$this->getRequest()->getParam('envelope_sha256', ''),
                $actorId,
                gmdate(DATE_RFC3339),
                bin2hex(random_bytes(16))
            );
            $this->messageManager->addSuccessMessage(__(
                'Submitted bounded LLM judgment %1. Polling cannot create additional paid work.',
                $judgmentUuid
            ));
        } catch (LlmSubmissionUncertainException $exception) {
            $this->messageManager->addErrorMessage(__(
                'LLM run %1 may already be processing. Refresh that run to recover its remote identity. Do not authorize a replacement.',
                $exception->getJudgmentUuid()
            ));
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(__(
                'LLM submission could not be confirmed. Check existing runs before preparing another authorization.'
            ));
        }

        return $this->resultRedirectFactory->create()->setPath('osrw/workbench/index', [
            '_fragment' => 'judge',
        ]);
    }
}
