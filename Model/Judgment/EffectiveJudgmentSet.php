<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class EffectiveJudgmentSet
{
    /**
     * @param list<array{
     *     query_hash: string,
     *     query_text: string,
     *     document_id: string,
     *     rating: float,
     *     source: string
     * }> $ratings
     */
    public function __construct(
        private readonly string $snapshotHash,
        private readonly string $indexEvidenceHash,
        private readonly array $ratings,
        private readonly int $humanOverrideCount,
        private readonly string $judgmentHash
    ) {
    }

    public function getSnapshotHash(): string
    {
        return $this->snapshotHash;
    }

    public function getIndexEvidenceHash(): string
    {
        return $this->indexEvidenceHash;
    }

    /**
     * @return list<array{
     *     query_hash: string,
     *     query_text: string,
     *     document_id: string,
     *     rating: float,
     *     source: string
     * }>
     */
    public function getRatings(): array
    {
        return $this->ratings;
    }

    public function getRatingCount(): int
    {
        return count($this->ratings);
    }

    public function getHumanOverrideCount(): int
    {
        return $this->humanOverrideCount;
    }

    public function getJudgmentHash(): string
    {
        return $this->judgmentHash;
    }

    /**
     * @return list<array{query: string, ratings: list<array{docId: string, rating: string}>}>
     */
    public function getRemoteJudgmentRatings(): array
    {
        $byQuery = [];

        foreach ($this->ratings as $rating) {
            $queryHash = $rating['query_hash'];
            $byQuery[$queryHash]['query'] = $rating['query_text'];
            $byQuery[$queryHash]['ratings'][] = [
                'docId' => $rating['document_id'],
                'rating' => number_format($rating['rating'], 1, '.', ''),
            ];
        }

        return array_values($byQuery);
    }
}
