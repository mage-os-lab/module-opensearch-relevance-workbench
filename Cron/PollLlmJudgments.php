<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Cron;

use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use Psr\Log\LoggerInterface;
use Throwable;

class PollLlmJudgments
{
    public function __construct(
        private readonly LlmJudgmentRepository $judgmentRepository,
        private readonly LlmJudgmentService $judgmentService,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        foreach ($this->judgmentRepository->listPending() as $run) {
            if (!is_string($run['remote_judgment_id'] ?? null) || $run['remote_judgment_id'] === '') {
                continue;
            }

            try {
                $this->judgmentService->poll(
                    (string)$run['judgment_uuid'],
                    gmdate(DATE_RFC3339),
                    bin2hex(random_bytes(16))
                );
            } catch (Throwable $exception) {
                $this->logger->error('OpenSearch Relevance Workbench LLM poll failed', [
                    'judgment_uuid' => (string)($run['judgment_uuid'] ?? ''),
                    'exception' => $exception,
                ]);
            }
        }
    }
}
