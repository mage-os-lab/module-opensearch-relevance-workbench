<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\EffectiveJudgmentSetFactory;
use PHPUnit\Framework\TestCase;

class EffectiveJudgmentSetFactoryTest extends TestCase
{
    public function testHumanRatingsOverrideLlmRatingsAndFillUnratedPairs(): void
    {
        $queryHash = hash('sha256', 'boots');
        $set = (new EffectiveJudgmentSetFactory(new CanonicalJson()))->create(
            str_repeat('a', 64),
            str_repeat('b', 64),
            [
                $this->rating($queryHash, 'boots', 'doc-a', 0.5),
                $this->rating($queryHash, 'boots', 'doc-b', 0.0),
            ],
            [
                $this->rating($queryHash, 'boots', 'doc-a', 1.0),
                $this->rating($queryHash, 'boots', 'doc-c', 0.5),
            ]
        );

        self::assertSame(3, $set->getRatingCount());
        self::assertSame(2, $set->getHumanOverrideCount());
        self::assertSame([
            [
                'query' => 'boots',
                'ratings' => [
                    ['docId' => 'doc-a', 'rating' => '1.0'],
                    ['docId' => 'doc-b', 'rating' => '0.0'],
                    ['docId' => 'doc-c', 'rating' => '0.5'],
                ],
            ],
        ], $set->getRemoteJudgmentRatings());
        self::assertSame('HUMAN_OVERRIDE', $set->getRatings()[0]['source']);
        self::assertSame('LLM', $set->getRatings()[1]['source']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $set->getJudgmentHash());
    }

    /**
     * @return array{query_hash: string, query_text: string, document_id: string, rating: float}
     */
    private function rating(
        string $queryHash,
        string $queryText,
        string $documentId,
        float $rating
    ): array {
        return [
            'query_hash' => $queryHash,
            'query_text' => $queryText,
            'document_id' => $documentId,
            'rating' => $rating,
        ];
    }
}
