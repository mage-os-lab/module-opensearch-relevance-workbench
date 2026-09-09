<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class LlmCalibrationReport
{
    /**
     * @param list<string> $reasonCodes
     * @param list<array{
     *     query_hash: string,
     *     document_id: string,
     *     human_rating: float,
     *     llm_rating: float,
     *     known_item: bool
     * }> $disagreements
     */
    public function __construct(
        private readonly int $queryCount,
        private readonly int $pairCount,
        private readonly float $weightedKappa,
        private readonly string $eligibility,
        private readonly array $reasonCodes,
        private readonly array $disagreements
    ) {
    }

    public function getQueryCount(): int
    {
        return $this->queryCount;
    }

    public function getPairCount(): int
    {
        return $this->pairCount;
    }

    public function getWeightedKappa(): float
    {
        return $this->weightedKappa;
    }

    public function getEligibility(): string
    {
        return $this->eligibility;
    }

    /**
     * @return list<string>
     */
    public function getReasonCodes(): array
    {
        return $this->reasonCodes;
    }

    /**
     * @return list<array{
     *     query_hash: string,
     *     document_id: string,
     *     human_rating: float,
     *     llm_rating: float,
     *     known_item: bool
     * }>
     */
    public function getDisagreements(): array
    {
        return $this->disagreements;
    }

    public function canProduceWinner(): bool
    {
        return $this->eligibility === 'CALIBRATED';
    }
}
