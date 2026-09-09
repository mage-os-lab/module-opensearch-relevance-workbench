<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\ApprovedQuerySnapshot;
use UnexpectedValueException;

class LlmJudgmentResultParser
{
    /**
     * @param array<string, mixed> $source
     */
    public function parse(ApprovedQuerySnapshot $snapshot, array $source): LlmJudgmentResult
    {
        $queryHashes = [];

        foreach ($snapshot->getEntries() as $entry) {
            $queryHashes[$entry->getQueryText()] = $entry->getQueryHash();
        }

        $groups = $source['judgmentRatings'] ?? [];

        if (!is_array($groups)) {
            throw new UnexpectedValueException('Remote LLM judgment ratings are not a list');
        }

        $ratings = [];
        $failures = [];

        foreach ($groups as $group) {
            if (!is_array($group)) {
                throw new UnexpectedValueException('Remote LLM judgment group is invalid');
            }

            $queryText = $group['query'] ?? $group['queryText'] ?? null;

            if (!is_string($queryText) || !isset($queryHashes[$queryText])) {
                throw new UnexpectedValueException('Remote LLM judgment references an unknown query');
            }

            $queryHash = $queryHashes[$queryText];
            $groupRatings = $group['ratings'] ?? [];
            $groupFailures = $group['failures'] ?? [];

            if (!is_array($groupRatings) || !is_array($groupFailures)) {
                throw new UnexpectedValueException('Remote LLM judgment group payload is invalid');
            }

            foreach ($groupRatings as $rating) {
                if (!is_array($rating)) {
                    throw new UnexpectedValueException('Remote LLM rating is invalid');
                }

                $documentId = $rating['docId'] ?? null;
                $value = $rating['rating'] ?? null;

                if ((!is_string($documentId) && !is_int($documentId)) || !is_numeric($value)) {
                    throw new UnexpectedValueException('Remote LLM rating has no document or score');
                }

                $value = (float)$value;

                if (!in_array($value, [0.0, 0.5, 1.0], true)) {
                    throw new UnexpectedValueException('Remote LLM rating is outside SCORE0_1');
                }

                $identity = $queryHash . "\0" . (string)$documentId;
                $normalized = [
                    'query_hash' => $queryHash,
                    'query_text' => $queryText,
                    'document_id' => (string)$documentId,
                    'rating' => $value,
                ];

                if (isset($ratings[$identity]) && $ratings[$identity] !== $normalized) {
                    throw new UnexpectedValueException('Remote LLM judgment contains conflicting ratings');
                }

                $ratings[$identity] = $normalized;
            }

            foreach ($groupFailures as $failure) {
                if (!is_array($failure)) {
                    throw new UnexpectedValueException('Remote LLM failure is invalid');
                }

                $documentId = $failure['docId'] ?? null;
                $reason = $failure['reason'] ?? $failure['message'] ?? $failure['error'] ?? 'UNSPECIFIED';

                if ((!is_string($documentId) && !is_int($documentId)) || !is_string($reason)) {
                    throw new UnexpectedValueException('Remote LLM failure has no document or reason');
                }

                $identity = $queryHash . "\0" . (string)$documentId;
                $failures[$identity] = [
                    'query_hash' => $queryHash,
                    'query_text' => $queryText,
                    'document_id' => (string)$documentId,
                    'reason' => substr($reason, 0, 255),
                ];
            }
        }

        ksort($ratings, SORT_STRING);
        ksort($failures, SORT_STRING);

        return new LlmJudgmentResult(array_values($ratings), array_values($failures));
    }
}
