<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance;

use DateTimeImmutable;
use DateTimeZone;

class PhaseTwoPreregistrationValidator
{
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD';
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/iD';
    private const COMMIT_PATTERN = '/\A[0-9a-f]{40}\z/iD';
    private const IMAGE_PATTERN = '/\Asha256:[0-9a-f]{64}\z/iD';

    /**
     * @param array<string, mixed> $record
     * @return list<string>
     */
    public function validate(array $record): array
    {
        $reasons = [];
        $this->assertExactFields(
            $record,
            [
                'schema_version',
                'environment',
                'session',
                'artifact',
                'ownership',
                'provider',
                'calibration',
                'policy',
            ],
            'ROOT_UNEXPECTED_FIELD',
            $reasons
        );

        if (($record['schema_version'] ?? null) !== 1) {
            $reasons[] = 'SCHEMA_VERSION_UNSUPPORTED';
        }

        $environment = $this->group($record, 'environment', 'ENVIRONMENT_INVALID', $reasons);
        $session = $this->group($record, 'session', 'SESSION_INVALID', $reasons);
        $artifact = $this->group($record, 'artifact', 'ARTIFACT_INVALID', $reasons);
        $ownership = $this->group($record, 'ownership', 'OWNERSHIP_INVALID', $reasons);
        $provider = $this->group($record, 'provider', 'PROVIDER_INVALID', $reasons);
        $calibration = $this->group($record, 'calibration', 'CALIBRATION_INVALID', $reasons);
        $policy = $this->group($record, 'policy', 'POLICY_INVALID', $reasons);

        $this->validateEnvironment($environment, $reasons);
        $this->validateSession($session, $reasons);
        $this->validateArtifact($artifact, $reasons);
        $this->validateOwnership($ownership, $reasons);
        $this->validateProvider($provider, $reasons);
        $this->validateCalibration($calibration, $reasons);
        $this->validatePolicy($policy, $session, $reasons);

        $reasons = array_values(array_unique($reasons));
        sort($reasons, SORT_STRING);

        return $reasons;
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string> $reasons
     * @return array<string, mixed>
     */
    private function group(array $record, string $key, string $reason, array &$reasons): array
    {
        $group = $record[$key] ?? null;

        if (!is_array($group) || array_is_list($group)) {
            $reasons[] = $reason;

            return [];
        }

        return $group;
    }

    /**
     * @param array<string, mixed> $environment
     * @param list<string> $reasons
     */
    private function validateEnvironment(array $environment, array &$reasons): void
    {
        $this->assertExactFields(
            $environment,
            ['name', 'store_id', 'store_code'],
            'ENVIRONMENT_UNEXPECTED_FIELD',
            $reasons
        );

        if (!$this->isRecordedString($environment['name'] ?? null)) {
            $reasons[] = 'ENVIRONMENT_NAME_OPEN';
        }

        if (!is_int($environment['store_id'] ?? null) || $environment['store_id'] < 1) {
            $reasons[] = 'ENVIRONMENT_STORE_ID_INVALID';
        }

        if (
            !is_string($environment['store_code'] ?? null)
            || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $environment['store_code']) !== 1
        ) {
            $reasons[] = 'ENVIRONMENT_STORE_CODE_INVALID';
        }
    }

    /**
     * @param array<string, mixed> $session
     * @param list<string> $reasons
     */
    private function validateSession(array $session, array &$reasons): void
    {
        $this->assertExactFields(
            $session,
            ['date', 'timezone', 'operator', 'independent_reviewer'],
            'SESSION_UNEXPECTED_FIELD',
            $reasons
        );

        if ($this->date($session['date'] ?? null) === null) {
            $reasons[] = 'SESSION_DATE_INVALID';
        }

        if (!$this->validTimezone($session['timezone'] ?? null)) {
            $reasons[] = 'SESSION_TIMEZONE_INVALID';
        }

        $operatorValid = $this->isRecordedString($session['operator'] ?? null);
        $reviewerValid = $this->isRecordedString($session['independent_reviewer'] ?? null);

        if (!$operatorValid) {
            $reasons[] = 'SESSION_OPERATOR_OPEN';
        }

        if (!$reviewerValid) {
            $reasons[] = 'SESSION_INDEPENDENT_REVIEWER_OPEN';
        }

        if (
            $operatorValid
            && $reviewerValid
            && strtolower((string)$session['operator']) === strtolower((string)$session['independent_reviewer'])
        ) {
            $reasons[] = 'SESSION_REVIEWER_NOT_INDEPENDENT';
        }
    }

    /**
     * @param array<string, mixed> $artifact
     * @param list<string> $reasons
     */
    private function validateArtifact(array $artifact, array &$reasons): void
    {
        $this->assertExactFields(
            $artifact,
            [
                'module_commit',
                'runtime_image_id',
                'search_relevance_tag',
                'search_relevance_commit',
                'ml_commons_tag',
                'ml_commons_commit',
                'rollback_image_id',
                'magento_backup_sha256',
                'opensearch_config_backup_sha256',
            ],
            'ARTIFACT_UNEXPECTED_FIELD',
            $reasons
        );

        $valid = $this->matches($artifact['module_commit'] ?? null, self::COMMIT_PATTERN)
            && $this->matches($artifact['runtime_image_id'] ?? null, self::IMAGE_PATTERN)
            && $this->matches($artifact['search_relevance_tag'] ?? null, '/\A\d+\.\d+\.\d+\.\d+\z/D')
            && $this->matches($artifact['search_relevance_commit'] ?? null, self::COMMIT_PATTERN)
            && $this->matches($artifact['ml_commons_tag'] ?? null, '/\A\d+\.\d+\.\d+\.\d+\z/D')
            && $this->matches($artifact['ml_commons_commit'] ?? null, self::COMMIT_PATTERN)
            && $this->matches($artifact['rollback_image_id'] ?? null, self::IMAGE_PATTERN)
            && $this->matches($artifact['magento_backup_sha256'] ?? null, self::SHA256_PATTERN)
            && $this->matches($artifact['opensearch_config_backup_sha256'] ?? null, self::SHA256_PATTERN);

        if (!$valid) {
            $reasons[] = 'ARTIFACT_IDENTITY_INVALID';
        }
    }

    /**
     * @param array<string, mixed> $ownership
     * @param list<string> $reasons
     */
    private function validateOwnership(array $ownership, array &$reasons): void
    {
        $fields = [
            'runtime_owner',
            'connector_owner',
            'provider_cost_owner',
            'operations_owner',
        ];
        $this->assertExactFields($ownership, $fields, 'OWNERSHIP_UNEXPECTED_FIELD', $reasons);

        foreach ($fields as $field) {
            if (!$this->isRecordedString($ownership[$field] ?? null)) {
                $reasons[] = 'OWNERSHIP_' . strtoupper($field) . '_OPEN';
            }
        }
    }

    /**
     * @param array<string, mixed> $provider
     * @param list<string> $reasons
     */
    private function validateProvider(array $provider, array &$reasons): void
    {
        $this->assertExactFields(
            $provider,
            [
                'model_id',
                'display_name',
                'provider',
                'spend_ceiling_amount',
                'spend_ceiling_currency',
            ],
            'PROVIDER_UNEXPECTED_FIELD',
            $reasons
        );

        if (
            !$this->isRecordedString($provider['model_id'] ?? null)
            || !$this->isRecordedString($provider['display_name'] ?? null)
        ) {
            $reasons[] = 'PROVIDER_MODEL_IDENTITY_OPEN';
        }

        $providerName = $provider['provider'] ?? null;

        if (
            !$this->isRecordedString($providerName)
            || strtoupper((string)$providerName) === 'PRIVATE_NON_PAID_FIXTURE'
        ) {
            $reasons[] = 'PROVIDER_BACKED_MODEL_REQUIRED';
        }

        $amount = $provider['spend_ceiling_amount'] ?? null;

        if (
            !is_string($amount)
            || preg_match('/\A(?:0|[1-9]\d*)(?:\.\d{1,2})?\z/D', $amount) !== 1
            || (float)$amount <= 0.0
        ) {
            $reasons[] = 'PROVIDER_SPEND_CEILING_INVALID';
        }

        if (
            !is_string($provider['spend_ceiling_currency'] ?? null)
            || preg_match('/\A[A-Z]{3}\z/D', $provider['spend_ceiling_currency']) !== 1
        ) {
            $reasons[] = 'PROVIDER_SPEND_CURRENCY_INVALID';
        }
    }

    /**
     * @param array<string, mixed> $calibration
     * @param list<string> $reasons
     */
    private function validateCalibration(array $calibration, array &$reasons): void
    {
        $this->assertExactFields(
            $calibration,
            [
                'snapshot_uuid',
                'snapshot_sha256',
                'baseline_uuid',
                'baseline_sha256',
                'candidate_uuid',
                'candidate_sha256',
                'index_evidence_uuid',
                'physical_index',
                'human_reviewer',
                'query_count',
                'pair_count',
                'known_item_query',
                'known_item_expected_item',
                'agreement_floor',
                'disclosed_fields',
            ],
            'CALIBRATION_UNEXPECTED_FIELD',
            $reasons
        );

        $identitiesValid = $this->matches($calibration['snapshot_uuid'] ?? null, self::UUID_PATTERN)
            && $this->matches($calibration['snapshot_sha256'] ?? null, self::SHA256_PATTERN)
            && $this->matches($calibration['baseline_uuid'] ?? null, self::UUID_PATTERN)
            && $this->matches($calibration['baseline_sha256'] ?? null, self::SHA256_PATTERN)
            && $this->matches($calibration['candidate_uuid'] ?? null, self::UUID_PATTERN)
            && $this->matches($calibration['candidate_sha256'] ?? null, self::SHA256_PATTERN)
            && $this->matches($calibration['index_evidence_uuid'] ?? null, self::UUID_PATTERN)
            && $this->matches($calibration['physical_index'] ?? null, '/\A[a-z0-9][a-z0-9._-]{0,254}\z/D');

        if (!$identitiesValid) {
            $reasons[] = 'CALIBRATION_IDENTITY_INVALID';
        }

        if (!$this->isRecordedString($calibration['human_reviewer'] ?? null)) {
            $reasons[] = 'CALIBRATION_HUMAN_REVIEWER_OPEN';
        }

        if (!is_int($calibration['query_count'] ?? null) || $calibration['query_count'] < 20) {
            $reasons[] = 'CALIBRATION_QUERY_FLOOR_NOT_MET';
        }

        if (!is_int($calibration['pair_count'] ?? null) || $calibration['pair_count'] < 100) {
            $reasons[] = 'CALIBRATION_PAIR_FLOOR_NOT_MET';
        }

        if (
            !$this->isRecordedString($calibration['known_item_query'] ?? null)
            || !$this->isRecordedString($calibration['known_item_expected_item'] ?? null)
        ) {
            $reasons[] = 'CALIBRATION_KNOWN_ITEM_OPEN';
        }

        $agreementFloor = $calibration['agreement_floor'] ?? null;

        if (
            (!is_float($agreementFloor) && !is_int($agreementFloor))
            || $agreementFloor < 0.60
            || $agreementFloor > 1.0
        ) {
            $reasons[] = 'CALIBRATION_AGREEMENT_FLOOR_TOO_LOW';
        }

        $fields = $calibration['disclosed_fields'] ?? null;

        if (
            !is_array($fields)
            || !array_is_list($fields)
            || $fields === []
            || !in_array('name', $fields, true)
            || array_values(array_unique($fields)) !== $fields
            || array_diff($fields, ['name', 'sku']) !== []
        ) {
            $reasons[] = 'CALIBRATION_DISCLOSED_FIELDS_INVALID';
        }
    }

    /**
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $session
     * @param list<string> $reasons
     */
    private function validatePolicy(array $policy, array $session, array &$reasons): void
    {
        $this->assertExactFields(
            $policy,
            ['support_window', 'retirement_date', 'logging_retention_policy', 'exit_rule'],
            'POLICY_UNEXPECTED_FIELD',
            $reasons
        );

        foreach (['support_window', 'logging_retention_policy', 'exit_rule'] as $field) {
            if (!$this->isRecordedString($policy[$field] ?? null)) {
                $reasons[] = 'POLICY_' . strtoupper($field) . '_OPEN';
            }
        }

        $retirementDate = $this->date($policy['retirement_date'] ?? null);
        $sessionDate = $this->date($session['date'] ?? null);

        if ($retirementDate === null) {
            $reasons[] = 'POLICY_RETIREMENT_DATE_INVALID';
        } elseif ($sessionDate !== null && $retirementDate < $sessionDate) {
            $reasons[] = 'POLICY_RETIREMENT_DATE_BEFORE_SESSION';
        }
    }

    private function isRecordedString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strtoupper(trim($value)) !== 'OPEN';
    }

    private function matches(mixed $value, string $pattern): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    private function validTimezone(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        try {
            new DateTimeZone($value);

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string> $expectedFields
     * @param list<string> $reasons
     */
    private function assertExactFields(
        array $record,
        array $expectedFields,
        string $reason,
        array &$reasons
    ): void {
        if (array_diff(array_keys($record), $expectedFields) !== []) {
            $reasons[] = $reason;
        }
    }
}
