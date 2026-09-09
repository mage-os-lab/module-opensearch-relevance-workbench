<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

class EffectiveJudgmentSetFactory
{
    public function __construct(private readonly CanonicalJson $canonicalJson)
    {
    }

    /**
     * @param list<array{
     *     query_hash: string,
     *     query_text: string,
     *     document_id: string,
     *     rating: float
     * }> $llmRatings
     * @param list<array{
     *     query_hash: string,
     *     query_text: string,
     *     document_id: string,
     *     rating: float
     * }> $humanOverrides
     */
    public function create(
        string $snapshotHash,
        string $indexEvidenceHash,
        array $llmRatings,
        array $humanOverrides
    ): EffectiveJudgmentSet {
        $this->assertHash($snapshotHash, 'Query snapshot hash');
        $this->assertHash($indexEvidenceHash, 'Index evidence hash');

        if ($llmRatings === [] && $humanOverrides === []) {
            throw new InvalidArgumentException('Effective judgment requires at least one rating');
        }

        $effective = [];

        foreach ($llmRatings as $rating) {
            $identity = $this->validateRating($rating);

            if (isset($effective[$identity])) {
                throw new InvalidArgumentException('LLM judgment contains a duplicate query-document pair');
            }

            $effective[$identity] = $rating + ['source' => 'LLM'];
        }

        foreach ($humanOverrides as $rating) {
            $identity = $this->validateRating($rating);
            $effective[$identity] = $rating + ['source' => 'HUMAN_OVERRIDE'];
        }

        $ratings = array_values($effective);
        usort(
            $ratings,
            static fn (array $left, array $right): int =>
                [$left['query_text'], $left['document_id']]
                <=> [$right['query_text'], $right['document_id']]
        );
        $identity = [
            'query_snapshot_sha256' => $snapshotHash,
            'index_evidence_sha256' => $indexEvidenceHash,
            'rating_type' => 'SCORE0_1',
            'ratings' => array_map(
                static fn (array $rating): array => [
                    'query_hash' => $rating['query_hash'],
                    'document_id' => $rating['document_id'],
                    'rating' => $rating['rating'],
                    'source' => $rating['source'],
                ],
                $ratings
            ),
        ];

        return new EffectiveJudgmentSet(
            $snapshotHash,
            $indexEvidenceHash,
            $ratings,
            count($humanOverrides),
            $this->canonicalJson->hash($identity)
        );
    }

    /**
     * @param array{query_hash: string, query_text: string, document_id: string, rating: float} $rating
     */
    private function validateRating(array $rating): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $rating['query_hash']) !== 1) {
            throw new InvalidArgumentException('Effective rating query hash must be a lowercase SHA-256 value');
        }

        if (trim($rating['query_text']) === '' || trim($rating['document_id']) === '') {
            throw new InvalidArgumentException('Effective rating requires query text and document ID');
        }

        if (!in_array($rating['rating'], [0.0, 0.5, 1.0], true)) {
            throw new InvalidArgumentException('Effective rating must be 0.0, 0.5, or 1.0');
        }

        return $rating['query_hash'] . "\0" . $rating['document_id'];
    }

    private function assertHash(string $hash, string $label): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $hash) !== 1) {
            throw new InvalidArgumentException($label . ' must be a lowercase SHA-256 value');
        }
    }
}
