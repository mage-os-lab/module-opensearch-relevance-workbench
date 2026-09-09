<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance;

use DateTimeImmutable;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

class PhaseTwoResultEvidenceValidator
{
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/D';
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD';

    public function __construct(
        private readonly PhaseTwoAuthorizationEvidenceValidator $authorizationValidator,
        private readonly CanonicalJson $canonicalJson
    ) {
    }

    /**
     * @param array<string, mixed> $preregistration
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $result
     * @return list<string>
     */
    public function validate(array $preregistration, array $authorization, array $result): array
    {
        $reasons = [];
        $expectedFields = [
            'schema_version',
            'preregistration_sha256',
            'authorization_record_sha256',
            'envelope_sha256',
            'provider',
            'model_id',
            'local_run_uuid',
            'remote_judgment_id',
            'first_observed_state',
            'terminal_state',
            'submitted_at',
            'first_observed_at',
            'terminal_at',
            'rated_pairs',
            'failed_pairs',
            'unrated_pairs',
            'observed_calls',
            'observed_requests',
            'observed_tokens',
            'observed_spend_amount',
            'observed_spend_currency',
            'human_judgment_uuid',
            'compared_queries',
            'compared_pairs',
            'weighted_kappa',
            'known_item_passed',
            'disagreement_count',
            'override_count',
            'effective_judgment_uuid',
            'effective_judgment_sha256',
            'decision_eligibility',
            'evidence_reviewer',
            'evidence_reviewed_at',
        ];

        if (array_diff(array_keys($result), $expectedFields) !== []) {
            $reasons[] = 'RESULT_UNEXPECTED_FIELD';
        }

        if (($result['schema_version'] ?? null) !== 1) {
            $reasons[] = 'RESULT_SCHEMA_VERSION_UNSUPPORTED';
        }

        if ($this->authorizationValidator->validate($preregistration, $authorization) !== []) {
            $reasons[] = 'RESULT_AUTHORIZATION_NOT_READY';
        }

        if (!$this->matchesCanonicalHash($result['preregistration_sha256'] ?? null, $preregistration)) {
            $reasons[] = 'RESULT_PREREGISTRATION_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($result['authorization_record_sha256'] ?? null, $authorization)) {
            $reasons[] = 'RESULT_AUTHORIZATION_MISMATCH';
        }

        if (!$this->matchesExactHash($result['envelope_sha256'] ?? null, $authorization['envelope_sha256'] ?? null)) {
            $reasons[] = 'RESULT_ENVELOPE_MISMATCH';
        }

        $provider = $preregistration['provider'] ?? null;

        if (
            !is_array($provider)
            || ($result['provider'] ?? null) !== ($provider['provider'] ?? null)
            || ($result['model_id'] ?? null) !== ($provider['model_id'] ?? null)
        ) {
            $reasons[] = 'RESULT_PROVIDER_IDENTITY_MISMATCH';
        }

        if (
            !$this->matches($result['local_run_uuid'] ?? null, self::UUID_PATTERN)
            || !$this->matches($result['remote_judgment_id'] ?? null, self::UUID_PATTERN)
            || !$this->matches($result['human_judgment_uuid'] ?? null, self::UUID_PATTERN)
        ) {
            $reasons[] = 'RESULT_IDENTITY_INVALID';
        }

        if (($result['first_observed_state'] ?? null) !== 'REMOTE_PROCESSING') {
            $reasons[] = 'RESULT_FIRST_STATE_NOT_OBSERVED';
        }

        if (($result['terminal_state'] ?? null) !== 'CALIBRATED') {
            $reasons[] = 'RESULT_TERMINAL_STATE_INCOMPLETE';
        }

        if (!$this->timelineIsValid($authorization, $result)) {
            $reasons[] = 'RESULT_TIMELINE_INVALID';
        }

        $ratedPairs = $result['rated_pairs'] ?? null;
        $failedPairs = $result['failed_pairs'] ?? null;
        $unratedPairs = $result['unrated_pairs'] ?? null;
        $disagreementCount = $result['disagreement_count'] ?? null;
        $overrideCount = $result['override_count'] ?? null;

        if (
            !is_int($ratedPairs)
            || $ratedPairs < 1
            || $failedPairs !== 0
            || $unratedPairs !== 0
            || !is_int($disagreementCount)
            || $disagreementCount < 0
            || !is_int($overrideCount)
            || $overrideCount < 0
            || $overrideCount > $disagreementCount
        ) {
            $reasons[] = 'RESULT_PAIR_COUNTS_INVALID';
        }

        if (!$this->observedLimitsAreValid($authorization, $result)) {
            $reasons[] = 'RESULT_OBSERVED_LIMIT_EXCEEDED';
        }

        if (!$this->spendIsWithinCeiling($authorization, $result)) {
            $reasons[] = 'RESULT_SPEND_CEILING_EXCEEDED';
        }

        if (!$this->calibrationMeetsFloors($preregistration, $result)) {
            $reasons[] = 'RESULT_CALIBRATION_FLOOR_NOT_MET';
        }

        if (($result['known_item_passed'] ?? null) !== true) {
            $reasons[] = 'RESULT_KNOWN_ITEM_FAILED';
        }

        if (
            !$this->matches($result['effective_judgment_uuid'] ?? null, self::UUID_PATTERN)
            || !$this->matches($result['effective_judgment_sha256'] ?? null, self::SHA256_PATTERN)
        ) {
            $reasons[] = 'RESULT_EFFECTIVE_JUDGMENT_INVALID';
        }

        if (($result['decision_eligibility'] ?? null) !== 'CALIBRATED') {
            $reasons[] = 'RESULT_DECISION_INELIGIBLE';
        }

        $session = $preregistration['session'] ?? null;
        $expectedReviewer = is_array($session) ? ($session['independent_reviewer'] ?? null) : null;

        if (
            !$this->isRecordedString($result['evidence_reviewer'] ?? null)
            || $result['evidence_reviewer'] !== $expectedReviewer
        ) {
            $reasons[] = 'RESULT_REVIEWER_MISMATCH';
        }

        $reasons = array_values(array_unique($reasons));
        sort($reasons, SORT_STRING);

        return $reasons;
    }

    /**
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $result
     */
    private function timelineIsValid(array $authorization, array $result): bool
    {
        $authorizedAt = $this->timestamp($authorization['authorized_at'] ?? null);
        $expiresAt = $this->timestamp($authorization['expires_at'] ?? null);
        $submittedAt = $this->timestamp($result['submitted_at'] ?? null);
        $firstObservedAt = $this->timestamp($result['first_observed_at'] ?? null);
        $terminalAt = $this->timestamp($result['terminal_at'] ?? null);
        $reviewedAt = $this->timestamp($result['evidence_reviewed_at'] ?? null);

        if (
            $authorizedAt === null
            || $expiresAt === null
            || $submittedAt === null
            || $firstObservedAt === null
            || $terminalAt === null
            || $reviewedAt === null
        ) {
            return false;
        }

        return $submittedAt >= $authorizedAt
            && $submittedAt <= $expiresAt
            && $firstObservedAt >= $submittedAt
            && $terminalAt >= $firstObservedAt
            && $reviewedAt >= $terminalAt;
    }

    /**
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $result
     */
    private function observedLimitsAreValid(array $authorization, array $result): bool
    {
        $calls = $result['observed_calls'] ?? null;
        $requests = $result['observed_requests'] ?? null;
        $tokens = $result['observed_tokens'] ?? null;
        $maximumCalls = $authorization['maximum_calls'] ?? null;
        $maximumRequests = $authorization['maximum_requests_including_retries'] ?? null;
        $maximumTokens = $authorization['maximum_tokens'] ?? null;

        return is_int($calls)
            && $calls >= 1
            && is_int($maximumCalls)
            && $calls <= $maximumCalls
            && is_int($requests)
            && $requests >= $calls
            && is_int($maximumRequests)
            && $requests <= $maximumRequests
            && is_int($tokens)
            && $tokens >= 1
            && is_int($maximumTokens)
            && $tokens <= $maximumTokens;
    }

    /**
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $result
     */
    private function spendIsWithinCeiling(array $authorization, array $result): bool
    {
        if (($result['observed_spend_currency'] ?? null) !== ($authorization['spend_ceiling_currency'] ?? null)) {
            return false;
        }

        $observed = $this->minorUnits($result['observed_spend_amount'] ?? null);
        $ceiling = $this->minorUnits($authorization['spend_ceiling_amount'] ?? null);

        if ($observed === null || $ceiling === null) {
            return false;
        }

        return strlen($observed) < strlen($ceiling)
            || (strlen($observed) === strlen($ceiling) && strcmp($observed, $ceiling) <= 0);
    }

    /**
     * @param array<string, mixed> $preregistration
     * @param array<string, mixed> $result
     */
    private function calibrationMeetsFloors(array $preregistration, array $result): bool
    {
        $calibration = $preregistration['calibration'] ?? null;

        if (!is_array($calibration)) {
            return false;
        }

        $queryCount = $result['compared_queries'] ?? null;
        $pairCount = $result['compared_pairs'] ?? null;
        $weightedKappa = $result['weighted_kappa'] ?? null;
        $queryFloor = $calibration['query_count'] ?? null;
        $pairFloor = $calibration['pair_count'] ?? null;
        $kappaFloor = $calibration['agreement_floor'] ?? null;

        return is_int($queryCount)
            && is_int($queryFloor)
            && $queryCount >= $queryFloor
            && is_int($pairCount)
            && is_int($pairFloor)
            && $pairCount >= $pairFloor
            && (is_int($weightedKappa) || is_float($weightedKappa))
            && (is_int($kappaFloor) || is_float($kappaFloor))
            && (float)$weightedKappa >= (float)$kappaFloor;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function matchesCanonicalHash(mixed $value, array $record): bool
    {
        return is_string($value)
            && preg_match(self::SHA256_PATTERN, $value) === 1
            && hash_equals($this->canonicalJson->hash($record), $value);
    }

    private function matchesExactHash(mixed $value, mixed $expected): bool
    {
        return is_string($value)
            && is_string($expected)
            && preg_match(self::SHA256_PATTERN, $value) === 1
            && preg_match(self::SHA256_PATTERN, $expected) === 1
            && hash_equals($expected, $value);
    }

    private function matches(mixed $value, string $pattern): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    private function timestamp(mixed $value): ?DateTimeImmutable
    {
        if (
            !is_string($value)
            || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/D', $value) !== 1
        ) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private function minorUnits(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9]\d*)(?:\.\d{1,2})?\z/D', $value) !== 1) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $minorUnits = ltrim($whole . str_pad($fraction, 2, '0'), '0');

        return $minorUnits === '' ? '0' : $minorUnits;
    }

    private function isRecordedString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strtoupper(trim($value)) !== 'OPEN';
    }
}
