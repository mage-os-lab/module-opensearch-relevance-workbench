<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Controller\Adminhtml\Judgment;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunPreviewService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository;
use Throwable;

class PreviewLlm extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_OpenSearchRelevanceWorkbench::curate_ratings';

    public function __construct(
        Context $context,
        private readonly CandidateConfigurationRepository $candidateRepository,
        private readonly LlmRunPreviewService $previewService,
        private readonly DataPersistorInterface $dataPersistor
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $candidateUuid = (string)$this->getRequest()->getParam('candidate_uuid', '');
            $candidate = $this->candidateRepository->get($candidateUuid);
            $snapshotUuid = (string)$this->getRequest()->getParam('snapshot_uuid', '');
            $modelId = (string)$this->getRequest()->getParam('model_id', '');
            $resultDepth = (int)$this->getRequest()->getParam('result_depth', 5);
            $preview = $this->previewService->create(
                $snapshotUuid,
                $candidate->getParentBaselineUuid(),
                $candidateUuid,
                $modelId,
                $resultDepth
            );
            $this->dataPersistor->set('osrw_llm_run_preview', $preview->toArray());
            $this->messageManager->addSuccessMessage(
                __('Prepared an exact LLM disclosure, retry, cache and maximum-spend envelope.')
            );
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(__(
                'LLM preview failed. Verify the reviewed runtime settings and use fresh compatible inputs.'
            ));
        }

        return $this->resultRedirectFactory->create()->setPath('osrw/workbench/index', [
            '_fragment' => 'judge',
        ]);
    }
}
