<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use InvalidArgumentException;

class LlmCalibrationEvaluator
{
    private const MINIMUM_QUERY_COUNT = 20;
    private const MINIMUM_PAIR_COUNT = 100;
    private const MINIMUM_WEIGHTED_KAPPA = 0.60;
    private const RATINGS = [0.0, 0.5, 1.0];

    /**
     * Uses quadratic weights across the frozen SCORE0_1 ordinal scale.
     *
     * @param list<array{
     *     query_hash: string,
     *     document_id: string,
     *     human_rating: float,
     *     llm_rating: float,
     *     known_item: bool
     * }> $ratings
     */
    public function evaluate(array $ratings): LlmCalibrationReport
    {
        if ($ratings === []) {
            throw new InvalidArgumentException('LLM calibration requires reviewed rating pairs');
        }

        $queries = [];
        $identities = [];
        $observed = array_fill(0, 3, array_fill(0, 3, 0));
        $disagreements = [];
        $knownItemFailure = false;

        foreach ($ratings as $rating) {
            $queryHash = $rating['query_hash'];
            $documentId = trim($rating['document_id']);
            $humanIndex = $this->ratingIndex($rating['human_rating']);
            $llmIndex = $this->ratingIndex($rating['llm_rating']);

            if (preg_match('/\A[0-9a-f]{64}\z/D', $queryHash) !== 1 || $documentId === '') {
                throw new InvalidArgumentException('Calibration pair requires a query hash and document ID');
            }

            $identity = $queryHash . "\0" . $documentId;

            if (isset($identities[$identity])) {
                throw new InvalidArgumentException('Calibration contains a duplicate query-document pair');
            }

            $identities[$identity] = true;
            $queries[$queryHash] = true;
            $observed[$humanIndex][$llmIndex]++;

            if ($humanIndex !== $llmIndex) {
                $disagreements[] = $rating;
            }

            if ($rating['known_item'] && $humanIndex === 2 && $llmIndex === 0) {
                $knownItemFailure = true;
            }
        }

        usort(
            $disagreements,
            static fn (array $left, array $right): int =>
                [$left['query_hash'], $left['document_id']]
                <=> [$right['query_hash'], $right['document_id']]
        );
        $queryCount = count($queries);
        $pairCount = count($ratings);
        $weightedKappa = $this->quadraticWeightedKappa($observed, $pairCount);
        $reasonCodes = [];

        if ($queryCount < self::MINIMUM_QUERY_COUNT) {
            $reasonCodes[] = 'CALIBRATION_QUERY_FLOOR_NOT_MET';
        }

        if ($pairCount < self::MINIMUM_PAIR_COUNT) {
            $reasonCodes[] = 'CALIBRATION_PAIR_FLOOR_NOT_MET';
        }

        if ($weightedKappa < self::MINIMUM_WEIGHTED_KAPPA) {
            $reasonCodes[] = 'WEIGHTED_KAPPA_BELOW_FLOOR';
        }

        if ($knownItemFailure) {
            $reasonCodes[] = 'KNOWN_ITEM_CALIBRATION_FAILURE';
        }

        return new LlmCalibrationReport(
            $queryCount,
            $pairCount,
            $weightedKappa,
            $reasonCodes === [] ? 'CALIBRATED' : 'EXPLORATORY',
            $reasonCodes,
            $disagreements
        );
    }

    private function ratingIndex(float $rating): int
    {
        $index = array_search($rating, self::RATINGS, true);

        if (!is_int($index)) {
            throw new InvalidArgumentException('Calibration ratings must be 0.0, 0.5, or 1.0');
        }

        return $index;
    }

    /**
     * @param array<int, array<int, int>> $observed
     */
    private function quadraticWeightedKappa(array $observed, int $pairCount): float
    {
        $humanTotals = [0, 0, 0];
        $llmTotals = [0, 0, 0];
        $observedDisagreement = 0.0;
        $expectedDisagreement = 0.0;

        for ($human = 0; $human < 3; $human++) {
            for ($llm = 0; $llm < 3; $llm++) {
                $humanTotals[$human] += $observed[$human][$llm];
                $llmTotals[$llm] += $observed[$human][$llm];
                $weight = (($human - $llm) ** 2) / 4;
                $observedDisagreement += $weight * $observed[$human][$llm];
            }
        }

        for ($human = 0; $human < 3; $human++) {
            for ($llm = 0; $llm < 3; $llm++) {
                $weight = (($human - $llm) ** 2) / 4;
                $expectedDisagreement += $weight
                    * $humanTotals[$human]
                    * $llmTotals[$llm]
                    / $pairCount;
            }
        }

        if ($expectedDisagreement === 0.0) {
            return $observedDisagreement === 0.0 ? 1.0 : 0.0;
        }

        return 1.0 - ($observedDisagreement / $expectedDisagreement);
    }
}
