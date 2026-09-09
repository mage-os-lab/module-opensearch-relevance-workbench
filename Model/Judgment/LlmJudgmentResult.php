<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class LlmJudgmentResult
{
    /**
     * @param list<array{query_hash: string, query_text: string, document_id: string, rating: float}> $ratings
     * @param list<array{query_hash: string, query_text: string, document_id: string, reason: string}> $failures
     */
    public function __construct(
        private readonly array $ratings,
        private readonly array $failures
    ) {
    }

    /**
     * @return list<array{query_hash: string, query_text: string, document_id: string, rating: float}>
     */
    public function getRatings(): array
    {
        return $this->ratings;
    }

    /**
     * @return list<array{query_hash: string, query_text: string, document_id: string, reason: string}>
     */
    public function getFailures(): array
    {
        return $this->failures;
    }

    public function getSuccessCount(): int
    {
        return count($this->ratings);
    }

    public function getFailureCount(): int
    {
        return count($this->failures);
    }
}
