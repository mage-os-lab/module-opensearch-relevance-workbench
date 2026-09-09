<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentResultParser;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\ApprovedQuerySnapshot;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\QuerySnapshotEntry;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\SnapshotPolicy;
use PHPUnit\Framework\TestCase;

class LlmJudgmentResultParserTest extends TestCase
{
    public function testParsesRatingsAndKeepsProviderFailuresVisible(): void
    {
        $queryHash = hash('sha256', 'boots');
        $snapshot = new ApprovedQuerySnapshot(
            1,
            [new QuerySnapshotEntry(1, 'boots', $queryHash, 10, 3, '2026-08-29 12:00:00')],
            $this->createStub(SnapshotPolicy::class),
            ['updated_at' => '2026-08-29 12:00:00', 'query_id' => 1],
            str_repeat('a', 64),
            42,
            '2026-08-29T12:00:00+00:00'
        );
        $result = (new LlmJudgmentResultParser())->parse($snapshot, [
            'judgmentRatings' => [[
                'query' => 'boots',
                'ratings' => [
                    ['docId' => 'doc-a', 'rating' => '1.0'],
                    ['docId' => 'doc-b', 'rating' => '0.5'],
                ],
                'failures' => [
                    ['docId' => 'doc-c', 'reason' => 'provider timeout'],
                ],
            ]],
        ]);

        self::assertSame(2, $result->getSuccessCount());
        self::assertSame(1, $result->getFailureCount());
        self::assertSame($queryHash, $result->getRatings()[0]['query_hash']);
        self::assertSame(1.0, $result->getRatings()[0]['rating']);
        self::assertSame('provider timeout', $result->getFailures()[0]['reason']);
    }
}
