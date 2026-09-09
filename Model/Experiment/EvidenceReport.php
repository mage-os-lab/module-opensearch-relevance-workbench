<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Experiment;

class EvidenceReport
{
    /**
     * @param list<array{
     *     query_hash: string,
     *     baseline_ndcg_at_10: float,
     *     candidate_ndcg_at_10: float,
     *     delta: float,
     *     judged_union_count: int,
     *     union_count: int,
     *     known_item_regression: bool,
     *     baseline_document_ids: list<string>,
     *     candidate_document_ids: list<string>
     * }> $perQueryEvidence
     * @param list<string> $reasonCodes
     */
    public function __construct(
        private readonly string $primaryMetric,
        private readonly float $baselineMetric,
        private readonly float $candidateMetric,
        private readonly float $metricDelta,
        private readonly float $judgedCoverage,
        private readonly array $perQueryEvidence,
        private readonly string $eligibility,
        private readonly array $reasonCodes
    ) {
    }

    public function getPrimaryMetric(): string
    {
        return $this->primaryMetric;
    }

    public function getBaselineMetric(): float
    {
        return $this->baselineMetric;
    }

    public function getCandidateMetric(): float
    {
        return $this->candidateMetric;
    }

    public function getMetricDelta(): float
    {
        return $this->metricDelta;
    }

    public function getJudgedCoverage(): float
    {
        return $this->judgedCoverage;
    }

    /**
     * @return list<array{
     *     query_hash: string,
     *     baseline_ndcg_at_10: float,
     *     candidate_ndcg_at_10: float,
     *     delta: float,
     *     judged_union_count: int,
     *     union_count: int,
     *     known_item_regression: bool,
     *     baseline_document_ids: list<string>,
     *     candidate_document_ids: list<string>
     * }>
     */
    public function getPerQueryEvidence(): array
    {
        return $this->perQueryEvidence;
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
}
