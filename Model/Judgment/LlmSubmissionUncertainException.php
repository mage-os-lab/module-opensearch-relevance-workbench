<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use RuntimeException;
use Throwable;

class LlmSubmissionUncertainException extends RuntimeException
{
    public function __construct(private readonly string $judgmentUuid, ?Throwable $previous = null)
    {
        parent::__construct('The LLM submission outcome is uncertain. Refresh the existing run to recover it.', 0, $previous);
    }

    public function getJudgmentUuid(): string
    {
        return $this->judgmentUuid;
    }
}
