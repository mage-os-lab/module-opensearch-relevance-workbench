<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Persistence;

class LlmJudgmentPersistenceRecords
{
    /**
     * @param array<string, float|int|string|null> $judgment
     * @param array<string, int|string|null> $auditEvent
     */
    public function __construct(
        private readonly array $judgment,
        private readonly array $auditEvent
    ) {
    }

    /**
     * @return array<string, float|int|string|null>
     */
    public function getJudgment(): array
    {
        return $this->judgment;
    }

    /**
     * @return array<string, int|string|null>
     */
    public function getAuditEvent(): array
    {
        return $this->auditEvent;
    }
}
