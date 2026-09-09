<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Controller\Adminhtml\Judgment;

use InvalidArgumentException;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentService;
use Throwable;

class CalibrateLlm extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_OpenSearchRelevanceWorkbench::curate_ratings';

    public function __construct(
        Context $context,
        private readonly LlmJudgmentService $judgmentService,
        private readonly Session $authSession
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $knownItems = preg_split(
                '/[\s,]+/',
                trim((string)$this->getRequest()->getParam('known_item_query_hashes', ''))
            ) ?: [];
            $knownItems = array_values(array_filter($knownItems));

            foreach ($knownItems as $queryHash) {
                if (preg_match('/\A[0-9a-f]{64}\z/D', $queryHash) !== 1) {
                    throw new InvalidArgumentException('Known-item query identity must be a SHA-256 value');
                }
            }

            $actorId = (int)($this->authSession->getUser()?->getId() ?? 0);
            $report = $this->judgmentService->calibrate(
                (string)$this->getRequest()->getParam('llm_judgment_uuid', ''),
                (string)$this->getRequest()->getParam('human_judgment_uuid', ''),
                $knownItems,
                $actorId,
                gmdate(DATE_RFC3339),
                bin2hex(random_bytes(16))
            );
            $this->messageManager->addSuccessMessage(__(
                'Calibration recorded: %1 queries, %2 pairs, weighted kappa %3, eligibility %4.',
                $report->getQueryCount(),
                $report->getPairCount(),
                number_format($report->getWeightedKappa(), 3),
                $report->getEligibility()
            ));
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(__(
                'LLM calibration was not recorded. Use a completed run and a matching 20-query human set.'
            ));
        }

        return $this->resultRedirectFactory->create()->setPath('osrw/workbench/index', [
            '_fragment' => 'judge',
        ]);
    }
}
