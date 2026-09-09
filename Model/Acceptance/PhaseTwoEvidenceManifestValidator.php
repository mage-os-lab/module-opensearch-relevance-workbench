<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance;

use DateTimeImmutable;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

class PhaseTwoEvidenceManifestValidator
{
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/D';
    private const IMAGE_PATTERN = '/\Asha256:[0-9a-f]{64}\z/D';
    private const COMMIT_PATTERN = '/\A[0-9a-f]{40}\z/D';

    public function __construct(
        private readonly PhaseTwoFailureEvidenceValidator $failureValidator,
        private readonly CanonicalJson $canonicalJson
    ) {
    }

    /**
     * @param array<string, mixed> $preregistration
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $result
     * @param array<string, mixed> $operations
     * @param array<string, mixed> $failure
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    public function validate(
        array $preregistration,
        array $authorization,
        array $result,
        array $operations,
        array $failure,
        array $manifest
    ): array {
        $reasons = [];
        $expectedFields = [
            'schema_version',
            'preregistration_sha256',
            'authorization_record_sha256',
            'result_record_sha256',
            'operations_record_sha256',
            'failure_record_sha256',
            'module_commit',
            'runtime_image_id',
            'environment_name',
            'store_id',
            'evidence_classification',
            'evidence_owner',
            'independent_reviewer',
            'generated_at',
            'retention_policy',
            'decision_status',
            'current_classification',
            'next_action',
            'artifact_ownership_gate',
            'provider_acceptance_gate',
            'merchant_calibration_gate',
            'external_inventory_gate',
            'phase_two_complete',
            'production_use_authorized',
            'deployment_authorized',
            'provider_submission_authorized',
            'live_search_mutation_authorized',
            'remote_resource_deletion_authorized',
            'credential_material_included',
            'private_query_text_included',
        ];

        if (array_diff(array_keys($manifest), $expectedFields) !== []) {
            $reasons[] = 'MANIFEST_UNEXPECTED_FIELD';
        }

        if (($manifest['schema_version'] ?? null) !== 1) {
            $reasons[] = 'MANIFEST_SCHEMA_VERSION_UNSUPPORTED';
        }

        if (
            $this->failureValidator->validate(
                $preregistration,
                $authorization,
                $result,
                $operations,
                $failure
            ) !== []
        ) {
            $reasons[] = 'MANIFEST_EVIDENCE_CHAIN_NOT_READY';
        }

        if (!$this->matchesCanonicalHash($manifest['preregistration_sha256'] ?? null, $preregistration)) {
            $reasons[] = 'MANIFEST_PREREGISTRATION_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($manifest['authorization_record_sha256'] ?? null, $authorization)) {
            $reasons[] = 'MANIFEST_AUTHORIZATION_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($manifest['result_record_sha256'] ?? null, $result)) {
            $reasons[] = 'MANIFEST_RESULT_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($manifest['operations_record_sha256'] ?? null, $operations)) {
            $reasons[] = 'MANIFEST_OPERATIONS_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($manifest['failure_record_sha256'] ?? null, $failure)) {
            $reasons[] = 'MANIFEST_FAILURE_MISMATCH';
        }

        $artifact = $preregistration['artifact'] ?? null;

        if (
            !is_array($artifact)
            || !$this->matches($manifest['module_commit'] ?? null, self::COMMIT_PATTERN)
            || !$this->matches($manifest['runtime_image_id'] ?? null, self::IMAGE_PATTERN)
            || $manifest['module_commit'] !== ($artifact['module_commit'] ?? null)
            || $manifest['runtime_image_id'] !== ($artifact['runtime_image_id'] ?? null)
        ) {
            $reasons[] = 'MANIFEST_ARTIFACT_MISMATCH';
        }

        $environment = $preregistration['environment'] ?? null;

        if (
            !is_array($environment)
            || $manifest['environment_name'] !== ($environment['name'] ?? null)
            || $manifest['store_id'] !== ($environment['store_id'] ?? null)
        ) {
            $reasons[] = 'MANIFEST_ENVIRONMENT_MISMATCH';
        }

        if (($manifest['evidence_classification'] ?? null) !== 'PRIVATE_ACCEPTANCE_EVIDENCE') {
            $reasons[] = 'MANIFEST_CLASSIFICATION_INVALID';
        }

        $ownership = $preregistration['ownership'] ?? null;
        $expectedOwner = is_array($ownership) ? ($ownership['operations_owner'] ?? null) : null;

        if ($manifest['evidence_owner'] !== $expectedOwner) {
            $reasons[] = 'MANIFEST_OWNER_MISMATCH';
        }

        $session = $preregistration['session'] ?? null;
        $expectedReviewer = is_array($session) ? ($session['independent_reviewer'] ?? null) : null;

        if ($manifest['independent_reviewer'] !== $expectedReviewer) {
            $reasons[] = 'MANIFEST_REVIEWER_MISMATCH';
        }

        if (!$this->timelineIsValid($failure, $manifest)) {
            $reasons[] = 'MANIFEST_TIMELINE_INVALID';
        }

        $policy = $preregistration['policy'] ?? null;
        $expectedRetention = is_array($policy) ? ($policy['logging_retention_policy'] ?? null) : null;

        if ($manifest['retention_policy'] !== $expectedRetention) {
            $reasons[] = 'MANIFEST_RETENTION_POLICY_MISMATCH';
        }

        if (!$this->decisionBoundaryIsValid($manifest)) {
            $reasons[] = 'MANIFEST_DECISION_BOUNDARY_INVALID';
        }

        if (
            ($manifest['production_use_authorized'] ?? null) !== false
            || ($manifest['deployment_authorized'] ?? null) !== false
            || ($manifest['provider_submission_authorized'] ?? null) !== false
            || ($manifest['live_search_mutation_authorized'] ?? null) !== false
            || ($manifest['remote_resource_deletion_authorized'] ?? null) !== false
        ) {
            $reasons[] = 'MANIFEST_AUTHORIZATION_FLAG_INVALID';
        }

        if (
            ($manifest['credential_material_included'] ?? null) !== false
            || ($manifest['private_query_text_included'] ?? null) !== false
        ) {
            $reasons[] = 'MANIFEST_SENSITIVE_MATERIAL_DECLARED';
        }

        $reasons = array_values(array_unique($reasons));
        sort($reasons, SORT_STRING);

        return $reasons;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function decisionBoundaryIsValid(array $manifest): bool
    {
        return ($manifest['decision_status'] ?? null) === 'OPEN'
            && ($manifest['current_classification'] ?? null) === 'REVIEW_CANDIDATE'
            && ($manifest['next_action'] ?? null) === 'APPROVED_PRIVATE_LAB_ACCEPTANCE_SESSION'
            && ($manifest['artifact_ownership_gate'] ?? null) === 'OPEN'
            && ($manifest['provider_acceptance_gate'] ?? null) === 'OPEN'
            && ($manifest['merchant_calibration_gate'] ?? null) === 'OPEN'
            && ($manifest['external_inventory_gate'] ?? null) === 'OPEN'
            && ($manifest['phase_two_complete'] ?? null) === false;
    }

    /**
     * @param array<string, mixed> $failure
     * @param array<string, mixed> $manifest
     */
    private function timelineIsValid(array $failure, array $manifest): bool
    {
        $failureReviewedAt = $this->timestamp($failure['evidence_reviewed_at'] ?? null);
        $generatedAt = $this->timestamp($manifest['generated_at'] ?? null);

        return $failureReviewedAt !== null && $generatedAt !== null && $generatedAt >= $failureReviewedAt;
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
