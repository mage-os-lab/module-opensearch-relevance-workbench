<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance;

use DateTimeImmutable;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

class PhaseTwoFailureEvidenceValidator
{
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/D';
    private const IMAGE_PATTERN = '/\Asha256:[0-9a-f]{64}\z/D';
    private const COMMIT_PATTERN = '/\A[0-9a-f]{40}\z/D';

    public function __construct(
        private readonly PhaseTwoOperationsEvidenceValidator $operationsValidator,
        private readonly CanonicalJson $canonicalJson
    ) {
    }

    /**
     * @param array<string, mixed> $preregistration
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $result
     * @param array<string, mixed> $operations
     * @param array<string, mixed> $failure
     * @return list<string>
     */
    public function validate(
        array $preregistration,
        array $authorization,
        array $result,
        array $operations,
        array $failure
    ): array {
        $reasons = [];
        $expectedFields = [
            'schema_version',
            'preregistration_sha256',
            'operations_record_sha256',
            'module_commit',
            'runtime_image_id',
            'environment_name',
            'store_id',
            'evidence_source',
            'authenticated_admin_actor',
            'authenticated_admin_actor_id',
            'partial_state',
            'partial_reason_codes',
            'partial_missing_pairs_visible',
            'partial_decision_eligible',
            'partial_evidence_sha256',
            'failed_state',
            'failed_reason_codes',
            'failed_fabricated_ratings',
            'failed_decision_eligible',
            'failed_evidence_sha256',
            'interrupted_state',
            'interrupted_reason_codes',
            'interrupted_auto_resubmitted',
            'interrupted_decision_eligible',
            'interrupted_evidence_sha256',
            'stale_submission_rejected',
            'stale_provider_call_created',
            'stale_evidence_sha256',
            'resubmission_requires_new_preview',
            'resubmission_requires_new_authorization',
            'provider_calls_made',
            'provider_spend_amount',
            'provider_spend_currency',
            'live_search_mutated',
            'credential_material_recorded',
            'console_error_count',
            'observed_at',
            'evidence_reviewer',
            'evidence_reviewed_at',
        ];

        if (array_diff(array_keys($failure), $expectedFields) !== []) {
            $reasons[] = 'FAILURE_UNEXPECTED_FIELD';
        }

        if (($failure['schema_version'] ?? null) !== 1) {
            $reasons[] = 'FAILURE_SCHEMA_VERSION_UNSUPPORTED';
        }

        if ($this->operationsValidator->validate($preregistration, $authorization, $result, $operations) !== []) {
            $reasons[] = 'FAILURE_OPERATIONS_NOT_READY';
        }

        if (!$this->matchesCanonicalHash($failure['preregistration_sha256'] ?? null, $preregistration)) {
            $reasons[] = 'FAILURE_PREREGISTRATION_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($failure['operations_record_sha256'] ?? null, $operations)) {
            $reasons[] = 'FAILURE_OPERATIONS_MISMATCH';
        }

        $artifact = $preregistration['artifact'] ?? null;

        if (
            !is_array($artifact)
            || !$this->matches($failure['module_commit'] ?? null, self::COMMIT_PATTERN)
            || !$this->matches($failure['runtime_image_id'] ?? null, self::IMAGE_PATTERN)
            || $failure['module_commit'] !== ($artifact['module_commit'] ?? null)
            || $failure['runtime_image_id'] !== ($artifact['runtime_image_id'] ?? null)
        ) {
            $reasons[] = 'FAILURE_ARTIFACT_MISMATCH';
        }

        $environment = $preregistration['environment'] ?? null;

        if (
            !is_array($environment)
            || $failure['environment_name'] !== ($environment['name'] ?? null)
            || $failure['store_id'] !== ($environment['store_id'] ?? null)
        ) {
            $reasons[] = 'FAILURE_ENVIRONMENT_MISMATCH';
        }

        if (($failure['evidence_source'] ?? null) !== 'APPROVED_DETERMINISTIC_FIXTURE') {
            $reasons[] = 'FAILURE_SOURCE_INVALID';
        }

        if (
            $failure['authenticated_admin_actor'] !== ($authorization['authorization_actor'] ?? null)
            || $failure['authenticated_admin_actor_id'] !== ($authorization['authorization_actor_id'] ?? null)
        ) {
            $reasons[] = 'FAILURE_ACTOR_MISMATCH';
        }

        if (!$this->partialEvidenceIsValid($failure)) {
            $reasons[] = 'FAILURE_PARTIAL_EVIDENCE_INVALID';
        }

        if (!$this->failedEvidenceIsValid($failure)) {
            $reasons[] = 'FAILURE_FAILED_EVIDENCE_INVALID';
        }

        if (!$this->interruptedEvidenceIsValid($failure)) {
            $reasons[] = 'FAILURE_INTERRUPTED_EVIDENCE_INVALID';
        }

        if (
            ($failure['stale_submission_rejected'] ?? null) !== true
            || ($failure['stale_provider_call_created'] ?? null) !== false
            || !$this->matches($failure['stale_evidence_sha256'] ?? null, self::SHA256_PATTERN)
        ) {
            $reasons[] = 'FAILURE_STALE_REJECTION_INVALID';
        }

        if (
            ($failure['resubmission_requires_new_preview'] ?? null) !== true
            || ($failure['resubmission_requires_new_authorization'] ?? null) !== true
        ) {
            $reasons[] = 'FAILURE_RESUBMISSION_GUARD_INVALID';
        }

        $provider = $preregistration['provider'] ?? null;
        $expectedCurrency = is_array($provider) ? ($provider['spend_ceiling_currency'] ?? null) : null;

        if (
            ($failure['provider_calls_made'] ?? null) !== 0
            || ($failure['provider_spend_amount'] ?? null) !== '0.00'
            || ($failure['provider_spend_currency'] ?? null) !== $expectedCurrency
        ) {
            $reasons[] = 'FAILURE_PROVIDER_ACTIVITY_DETECTED';
        }

        if (($failure['live_search_mutated'] ?? null) !== false) {
            $reasons[] = 'FAILURE_LIVE_SEARCH_MUTATED';
        }

        if (($failure['credential_material_recorded'] ?? null) !== false) {
            $reasons[] = 'FAILURE_CREDENTIAL_MATERIAL_RECORDED';
        }

        if (($failure['console_error_count'] ?? null) !== 0) {
            $reasons[] = 'FAILURE_CONSOLE_ERRORS_PRESENT';
        }

        if (!$this->timelineIsValid($operations, $failure)) {
            $reasons[] = 'FAILURE_TIMELINE_INVALID';
        }

        $session = $preregistration['session'] ?? null;
        $expectedReviewer = is_array($session) ? ($session['independent_reviewer'] ?? null) : null;

        if ($failure['evidence_reviewer'] !== $expectedReviewer) {
            $reasons[] = 'FAILURE_REVIEWER_MISMATCH';
        }

        $reasons = array_values(array_unique($reasons));
        sort($reasons, SORT_STRING);

        return $reasons;
    }

    /**
     * @param array<string, mixed> $failure
     */
    private function partialEvidenceIsValid(array $failure): bool
    {
        return ($failure['partial_state'] ?? null) === 'PARTIAL'
            && $this->sameReasonCodes(
                $failure['partial_reason_codes'] ?? null,
                ['PROVIDER_FAILURES_PRESENT', 'UNRATED_PAIRS_PRESENT']
            )
            && ($failure['partial_missing_pairs_visible'] ?? null) === true
            && ($failure['partial_decision_eligible'] ?? null) === false
            && $this->matches($failure['partial_evidence_sha256'] ?? null, self::SHA256_PATTERN);
    }

    /**
     * @param array<string, mixed> $failure
     */
    private function failedEvidenceIsValid(array $failure): bool
    {
        return ($failure['failed_state'] ?? null) === 'FAILED'
            && $this->sameReasonCodes($failure['failed_reason_codes'] ?? null, ['REMOTE_RESULT_INVALID'])
            && ($failure['failed_fabricated_ratings'] ?? null) === false
            && ($failure['failed_decision_eligible'] ?? null) === false
            && $this->matches($failure['failed_evidence_sha256'] ?? null, self::SHA256_PATTERN);
    }

    /**
     * @param array<string, mixed> $failure
     */
    private function interruptedEvidenceIsValid(array $failure): bool
    {
        return ($failure['interrupted_state'] ?? null) === 'INTERRUPTED'
            && $this->sameReasonCodes(
                $failure['interrupted_reason_codes'] ?? null,
                ['PROCESSING_DEADLINE_EXCEEDED']
            )
            && ($failure['interrupted_auto_resubmitted'] ?? null) === false
            && ($failure['interrupted_decision_eligible'] ?? null) === false
            && $this->matches($failure['interrupted_evidence_sha256'] ?? null, self::SHA256_PATTERN);
    }

    /**
     * @param list<string> $expected
     */
    private function sameReasonCodes(mixed $value, array $expected): bool
    {
        if (!is_array($value) || array_is_list($value) === false) {
            return false;
        }

        foreach ($value as $reason) {
            if (!is_string($reason)) {
                return false;
            }
        }

        $actual = array_values(array_unique($value));
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);

        return $actual === $expected;
    }

    /**
     * @param array<string, mixed> $operations
     * @param array<string, mixed> $failure
     */
    private function timelineIsValid(array $operations, array $failure): bool
    {
        $operationsReviewedAt = $this->timestamp($operations['evidence_reviewed_at'] ?? null);
        $observedAt = $this->timestamp($failure['observed_at'] ?? null);
        $reviewedAt = $this->timestamp($failure['evidence_reviewed_at'] ?? null);

        return $operationsReviewedAt !== null
            && $observedAt !== null
            && $reviewedAt !== null
            && $observedAt >= $operationsReviewedAt
            && $reviewedAt >= $observedAt;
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
}
