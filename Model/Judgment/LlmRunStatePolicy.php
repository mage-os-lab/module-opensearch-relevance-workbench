<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use DateTimeImmutable;
use InvalidArgumentException;

class LlmRunStatePolicy
{
    public function resolve(
        string $remoteState,
        int $totalCount,
        int $successCount,
        int $failureCount,
        int $unratedCount,
        string $deadlineAt,
        string $observedAt
    ): LlmRunStateDecision {
        foreach ([$totalCount, $successCount, $failureCount, $unratedCount] as $count) {
            if ($count < 0) {
                throw new InvalidArgumentException('LLM run counts must not be negative');
            }
        }

        $deadline = new DateTimeImmutable($deadlineAt);
        $observed = new DateTimeImmutable($observedAt);
        $remoteState = strtoupper(trim($remoteState));

        if (in_array($remoteState, ['ERROR', 'FAILED'], true)) {
            return new LlmRunStateDecision('FAILED', ['REMOTE_JUDGMENT_FAILED']);
        }

        if (in_array($remoteState, ['PROCESSING', 'RUNNING'], true)) {
            if ($observed > $deadline) {
                return new LlmRunStateDecision('INTERRUPTED', ['PROCESSING_DEADLINE_EXCEEDED']);
            }

            return new LlmRunStateDecision('REMOTE_PROCESSING', []);
        }

        if ($remoteState !== 'COMPLETED') {
            return new LlmRunStateDecision('REMOTE_UNKNOWN', ['REMOTE_STATE_UNRECOGNIZED']);
        }

        $reasonCodes = [];

        if ($totalCount === 0) {
            $reasonCodes[] = 'NO_RATINGS_RETURNED';
        }

        if ($failureCount > 0) {
            $reasonCodes[] = 'PROVIDER_FAILURES_PRESENT';
        }

        if ($unratedCount > 0 || $successCount < $totalCount - $failureCount) {
            $reasonCodes[] = 'UNRATED_PAIRS_PRESENT';
        }

        if ($reasonCodes !== []) {
            return new LlmRunStateDecision('PARTIAL', $reasonCodes);
        }

        return new LlmRunStateDecision('AWAITING_CALIBRATION', []);
    }
}
