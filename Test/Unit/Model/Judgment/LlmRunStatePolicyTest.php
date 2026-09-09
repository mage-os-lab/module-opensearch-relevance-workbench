<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunStatePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LlmRunStatePolicyTest extends TestCase
{
    /**
     * @param list<string> $reasons
     */
    #[DataProvider('stateProvider')]
    public function testMapsRemoteProgressToHonestLocalStates(
        string $remoteState,
        int $total,
        int $success,
        int $failure,
        int $unrated,
        string $deadline,
        string $observedAt,
        string $expectedState,
        array $reasons
    ): void {
        $decision = (new LlmRunStatePolicy())->resolve(
            $remoteState,
            $total,
            $success,
            $failure,
            $unrated,
            $deadline,
            $observedAt
        );

        self::assertSame($expectedState, $decision->getState());
        self::assertSame($reasons, $decision->getReasonCodes());
    }

    /**
     * @return array<string, array{string, int, int, int, int, string, string, string, list<string>}>
     */
    public static function stateProvider(): array
    {
        return [
            'active' => [
                'PROCESSING', 100, 0, 0, 0,
                '2026-08-29T12:05:00+00:00', '2026-08-29T12:04:00+00:00',
                'REMOTE_PROCESSING', [],
            ],
            'restart leaves worker interrupted' => [
                'PROCESSING', 100, 0, 0, 0,
                '2026-08-29T12:05:00+00:00', '2026-08-29T12:05:01+00:00',
                'INTERRUPTED', ['PROCESSING_DEADLINE_EXCEEDED'],
            ],
            'clean completion awaits calibration' => [
                'COMPLETED', 100, 100, 0, 0,
                '2026-08-29T12:05:00+00:00', '2026-08-29T12:04:00+00:00',
                'AWAITING_CALIBRATION', [],
            ],
            'empty completion remains blocked' => [
                'COMPLETED', 0, 0, 0, 0,
                '2026-08-29T12:05:00+00:00', '2026-08-29T12:04:00+00:00',
                'PARTIAL', ['NO_RATINGS_RETURNED'],
            ],
            'partial completion' => [
                'COMPLETED', 100, 98, 1, 1,
                '2026-08-29T12:05:00+00:00', '2026-08-29T12:04:00+00:00',
                'PARTIAL', ['PROVIDER_FAILURES_PRESENT', 'UNRATED_PAIRS_PRESENT'],
            ],
            'remote failure' => [
                'ERROR', 100, 0, 100, 100,
                '2026-08-29T12:05:00+00:00', '2026-08-29T12:04:00+00:00',
                'FAILED', ['REMOTE_JUDGMENT_FAILED'],
            ],
        ];
    }
}
