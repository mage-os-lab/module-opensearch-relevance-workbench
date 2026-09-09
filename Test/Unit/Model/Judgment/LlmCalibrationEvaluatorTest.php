<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmCalibrationEvaluator;
use PHPUnit\Framework\TestCase;

class LlmCalibrationEvaluatorTest extends TestCase
{
    public function testRepresentativeAgreementPassesTheRegisteredGate(): void
    {
        $report = (new LlmCalibrationEvaluator())->evaluate($this->ratings());

        self::assertSame('CALIBRATED', $report->getEligibility());
        self::assertSame([], $report->getReasonCodes());
        self::assertSame(20, $report->getQueryCount());
        self::assertSame(100, $report->getPairCount());
        self::assertSame(1.0, $report->getWeightedKappa());
        self::assertSame([], $report->getDisagreements());
        self::assertTrue($report->canProduceWinner());
    }

    public function testInsufficientCalibrationCannotProduceAWinner(): void
    {
        $report = (new LlmCalibrationEvaluator())->evaluate(array_slice($this->ratings(), 0, 95));

        self::assertSame('EXPLORATORY', $report->getEligibility());
        self::assertContains('CALIBRATION_QUERY_FLOOR_NOT_MET', $report->getReasonCodes());
        self::assertContains('CALIBRATION_PAIR_FLOOR_NOT_MET', $report->getReasonCodes());
        self::assertFalse($report->canProduceWinner());
    }

    public function testKnownItemFailureAndDisagreementRemainVisible(): void
    {
        $ratings = $this->ratings();
        $first = $ratings[0];
        $ratings[0] = [
            'query_hash' => $first['query_hash'],
            'document_id' => $first['document_id'],
            'human_rating' => 1.0,
            'llm_rating' => 0.0,
            'known_item' => true,
        ];
        $report = (new LlmCalibrationEvaluator())->evaluate($ratings);

        self::assertSame('EXPLORATORY', $report->getEligibility());
        self::assertContains('KNOWN_ITEM_CALIBRATION_FAILURE', $report->getReasonCodes());
        self::assertCount(1, $report->getDisagreements());
        self::assertSame('doc-0-0', $report->getDisagreements()[0]['document_id']);
        self::assertFalse($report->canProduceWinner());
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
    private function ratings(): array
    {
        $ratings = [];

        for ($query = 0; $query < 20; $query++) {
            for ($document = 0; $document < 5; $document++) {
                $rating = [0.0, 0.5, 1.0][($query + $document) % 3];
                $ratings[] = [
                    'query_hash' => hash('sha256', 'query-' . $query),
                    'document_id' => 'doc-' . $query . '-' . $document,
                    'human_rating' => $rating,
                    'llm_rating' => $rating,
                    'known_item' => false,
                ];
            }
        }

        return $ratings;
    }
}
