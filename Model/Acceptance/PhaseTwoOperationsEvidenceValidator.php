<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance;

use DateTimeImmutable;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

class PhaseTwoOperationsEvidenceValidator
{
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/D';
    private const IMAGE_PATTERN = '/\Asha256:[0-9a-f]{64}\z/D';
    private const COMMIT_PATTERN = '/\A[0-9a-f]{40}\z/D';

    public function __construct(
        private readonly PhaseTwoResultEvidenceValidator $resultValidator,
        private readonly CanonicalJson $canonicalJson
    ) {
    }

    /**
     * @param array<string, mixed> $preregistration
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $result
     * @param array<string, mixed> $operations
     * @return list<string>
     */
    public function validate(
        array $preregistration,
        array $authorization,
        array $result,
        array $operations
    ): array {
        $reasons = [];
        $expectedFields = [
            'schema_version',
            'preregistration_sha256',
            'authorization_record_sha256',
            'result_record_sha256',
            'module_commit',
            'runtime_image_id',
            'rollback_image_id',
            'operations_owner',
            'environment_name',
            'started_at',
            'completed_at',
            'install_result',
            'disable_result',
            'restore_result',
            'upgrade_result',
            'runtime_rollback_result',
            'module_lifecycle_operation',
            'module_lifecycle_result',
            'remote_inventory_result',
            'pre_retained_state_sha256',
            'post_retained_state_sha256',
            'pre_remote_inventory_sha256',
            'post_remote_inventory_sha256',
            'expected_final_runtime_image_id',
            'observed_final_runtime_image_id',
            'expected_final_live_search_sha256',
            'observed_final_live_search_sha256',
            'records_preserved',
            'remote_resources_unchanged',
            'provider_credentials_deleted',
            'remote_resources_deleted',
            'live_search_mutated',
            'maintenance_mode_exited',
            'evidence_reviewer',
            'evidence_reviewed_at',
        ];

        if (array_diff(array_keys($operations), $expectedFields) !== []) {
            $reasons[] = 'OPERATIONS_UNEXPECTED_FIELD';
        }

        if (($operations['schema_version'] ?? null) !== 1) {
            $reasons[] = 'OPERATIONS_SCHEMA_VERSION_UNSUPPORTED';
        }

        if ($this->resultValidator->validate($preregistration, $authorization, $result) !== []) {
            $reasons[] = 'OPERATIONS_RESULT_NOT_READY';
        }

        if (!$this->matchesCanonicalHash($operations['preregistration_sha256'] ?? null, $preregistration)) {
            $reasons[] = 'OPERATIONS_PREREGISTRATION_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($operations['authorization_record_sha256'] ?? null, $authorization)) {
            $reasons[] = 'OPERATIONS_AUTHORIZATION_MISMATCH';
        }

        if (!$this->matchesCanonicalHash($operations['result_record_sha256'] ?? null, $result)) {
            $reasons[] = 'OPERATIONS_RESULT_MISMATCH';
        }

        $artifact = $preregistration['artifact'] ?? null;

        if (
            !is_array($artifact)
            || !$this->matches($operations['module_commit'] ?? null, self::COMMIT_PATTERN)
            || !$this->matches($operations['runtime_image_id'] ?? null, self::IMAGE_PATTERN)
            || !$this->matches($operations['rollback_image_id'] ?? null, self::IMAGE_PATTERN)
            || $operations['module_commit'] !== ($artifact['module_commit'] ?? null)
            || $operations['runtime_image_id'] !== ($artifact['runtime_image_id'] ?? null)
            || $operations['rollback_image_id'] !== ($artifact['rollback_image_id'] ?? null)
        ) {
            $reasons[] = 'OPERATIONS_ARTIFACT_MISMATCH';
        }

        $ownership = $preregistration['ownership'] ?? null;
        $expectedOwner = is_array($ownership) ? ($ownership['operations_owner'] ?? null) : null;

        if (
            !$this->isRecordedString($operations['operations_owner'] ?? null)
            || $operations['operations_owner'] !== $expectedOwner
        ) {
            $reasons[] = 'OPERATIONS_OWNER_MISMATCH';
        }

        $environment = $preregistration['environment'] ?? null;
        $expectedEnvironment = is_array($environment) ? ($environment['name'] ?? null) : null;

        if (
            !$this->isRecordedString($operations['environment_name'] ?? null)
            || $operations['environment_name'] !== $expectedEnvironment
        ) {
            $reasons[] = 'OPERATIONS_ENVIRONMENT_MISMATCH';
        }

        if (!$this->timelineIsValid($result, $operations)) {
            $reasons[] = 'OPERATIONS_TIMELINE_INVALID';
        }

        $rehearsalFields = [
            'install_result',
            'disable_result',
            'restore_result',
            'upgrade_result',
            'runtime_rollback_result',
            'module_lifecycle_result',
            'remote_inventory_result',
        ];

        foreach ($rehearsalFields as $field) {
            if (($operations[$field] ?? null) !== 'PASS') {
                $reasons[] = 'OPERATIONS_REHEARSAL_INCOMPLETE';
                break;
            }
        }

        if (!in_array(
            $operations['module_lifecycle_operation'] ?? null,
            ['DISABLE_RECOVER', 'COMPOSER_UNINSTALL'],
            true
        )) {
            $reasons[] = 'OPERATIONS_MODULE_LIFECYCLE_INVALID';
        }

        if (!$this->matchingHashes(
            $operations['pre_retained_state_sha256'] ?? null,
            $operations['post_retained_state_sha256'] ?? null
        )) {
            $reasons[] = 'OPERATIONS_RETAINED_STATE_MISMATCH';
        }

        if (!$this->matchingHashes(
            $operations['pre_remote_inventory_sha256'] ?? null,
            $operations['post_remote_inventory_sha256'] ?? null
        )) {
            $reasons[] = 'OPERATIONS_REMOTE_INVENTORY_MISMATCH';
        }

        if (!$this->finalRuntimeIsValid($artifact, $operations)) {
            $reasons[] = 'OPERATIONS_FINAL_RUNTIME_MISMATCH';
        }

        if (!$this->matchingHashes(
            $operations['expected_final_live_search_sha256'] ?? null,
            $operations['observed_final_live_search_sha256'] ?? null
        )) {
            $reasons[] = 'OPERATIONS_LIVE_SEARCH_STATE_MISMATCH';
        }

        if (
            ($operations['records_preserved'] ?? null) !== true
            || ($operations['remote_resources_unchanged'] ?? null) !== true
            || ($operations['provider_credentials_deleted'] ?? null) !== false
            || ($operations['remote_resources_deleted'] ?? null) !== false
            || ($operations['live_search_mutated'] ?? null) !== false
        ) {
            $reasons[] = 'OPERATIONS_DELETION_OR_MUTATION_DETECTED';
        }

        if (($operations['maintenance_mode_exited'] ?? null) !== true) {
            $reasons[] = 'OPERATIONS_MAINTENANCE_MODE_ACTIVE';
        }

        $session = $preregistration['session'] ?? null;
        $expectedReviewer = is_array($session) ? ($session['independent_reviewer'] ?? null) : null;

        if (
            !$this->isRecordedString($operations['evidence_reviewer'] ?? null)
            || $operations['evidence_reviewer'] !== $expectedReviewer
        ) {
            $reasons[] = 'OPERATIONS_REVIEWER_MISMATCH';
        }

        $reasons = array_values(array_unique($reasons));
        sort($reasons, SORT_STRING);

        return $reasons;
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $operations
     */
    private function timelineIsValid(array $result, array $operations): bool
    {
        $resultReviewedAt = $this->timestamp($result['evidence_reviewed_at'] ?? null);
        $startedAt = $this->timestamp($operations['started_at'] ?? null);
        $completedAt = $this->timestamp($operations['completed_at'] ?? null);
        $reviewedAt = $this->timestamp($operations['evidence_reviewed_at'] ?? null);

        if ($resultReviewedAt === null || $startedAt === null || $completedAt === null || $reviewedAt === null) {
            return false;
        }

        return $startedAt >= $resultReviewedAt
            && $completedAt >= $startedAt
            && $reviewedAt >= $completedAt;
    }

    /**
     * @param array<string, mixed>|mixed $artifact
     * @param array<string, mixed> $operations
     */
    private function finalRuntimeIsValid(mixed $artifact, array $operations): bool
    {
        if (!is_array($artifact)) {
            return false;
        }

        $expected = $operations['expected_final_runtime_image_id'] ?? null;
        $observed = $operations['observed_final_runtime_image_id'] ?? null;

        return $this->matches($expected, self::IMAGE_PATTERN)
            && $this->matches($observed, self::IMAGE_PATTERN)
            && $expected === $observed
            && in_array($expected, [$artifact['runtime_image_id'] ?? null, $artifact['rollback_image_id'] ?? null], true);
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

    private function matchingHashes(mixed $expected, mixed $observed): bool
    {
        return is_string($expected)
            && is_string($observed)
            && preg_match(self::SHA256_PATTERN, $expected) === 1
            && preg_match(self::SHA256_PATTERN, $observed) === 1
            && hash_equals($expected, $observed);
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

    private function isRecordedString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strtoupper(trim($value)) !== 'OPEN';
    }
}
