<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Acceptance;

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoFailureEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoOperationsEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoResultEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use PHPUnit\Framework\TestCase;

class PhaseTwoFailureEvidenceValidatorTest extends TestCase
{
    public function testAuthenticatedDeterministicFailureStatesPassWithoutProviderActivity(): void
    {
        [$preregistration, $authorization, $result, $operations] = $this->inputs();

        self::assertSame(
            [],
            $this->validator()->validate(
                $preregistration,
                $authorization,
                $result,
                $operations,
                $this->failureEvidence($preregistration, $authorization, $operations)
            )
        );
    }

    public function testIdentityDriftUnsafeEvidenceAndCredentialFieldsFailClosed(): void
    {
        [$preregistration, $authorization, $result, $operations] = $this->inputs();
        $failure = $this->failureEvidence($preregistration, $authorization, $operations);
        $failure['preregistration_sha256'] = str_repeat('1', 64);
        $failure['operations_record_sha256'] = str_repeat('2', 64);
        $failure['module_commit'] = str_repeat('3', 40);
        $failure['runtime_image_id'] = 'sha256:' . str_repeat('4', 64);
        $failure['environment_name'] = 'Different Environment';
        $failure['store_id'] = 999;
        $failure['evidence_source'] = 'LIVE_PROVIDER_OUTAGE';
        $failure['authenticated_admin_actor'] = 'Different Actor';
        $failure['authenticated_admin_actor_id'] = 999;
        $failure['partial_state'] = 'COMPLETE';
        $failure['partial_reason_codes'] = [];
        $failure['partial_missing_pairs_visible'] = false;
        $failure['partial_decision_eligible'] = true;
        $failure['partial_evidence_sha256'] = 'invalid';
        $failure['failed_state'] = 'COMPLETE';
        $failure['failed_reason_codes'] = [];
        $failure['failed_fabricated_ratings'] = true;
        $failure['failed_decision_eligible'] = true;
        $failure['failed_evidence_sha256'] = 'invalid';
        $failure['interrupted_state'] = 'COMPLETE';
        $failure['interrupted_reason_codes'] = [];
        $failure['interrupted_auto_resubmitted'] = true;
        $failure['interrupted_decision_eligible'] = true;
        $failure['interrupted_evidence_sha256'] = 'invalid';
        $failure['stale_submission_rejected'] = false;
        $failure['stale_provider_call_created'] = true;
        $failure['stale_evidence_sha256'] = 'invalid';
        $failure['resubmission_requires_new_preview'] = false;
        $failure['resubmission_requires_new_authorization'] = false;
        $failure['provider_calls_made'] = 1;
        $failure['provider_spend_amount'] = '0.01';
        $failure['provider_spend_currency'] = 'EUR';
        $failure['live_search_mutated'] = true;
        $failure['credential_material_recorded'] = true;
        $failure['console_error_count'] = 1;
        $failure['observed_at'] = '2026-09-02T12:33:00+00:00';
        $failure['evidence_reviewer'] = 'Different Reviewer';
        $failure['evidence_reviewed_at'] = '2026-09-02T12:32:00+00:00';
        $failure['provider_token'] = 'must-never-be-recorded';

        self::assertSame(
            [
                'FAILURE_ACTOR_MISMATCH',
                'FAILURE_ARTIFACT_MISMATCH',
                'FAILURE_CONSOLE_ERRORS_PRESENT',
                'FAILURE_CREDENTIAL_MATERIAL_RECORDED',
                'FAILURE_ENVIRONMENT_MISMATCH',
                'FAILURE_FAILED_EVIDENCE_INVALID',
                'FAILURE_INTERRUPTED_EVIDENCE_INVALID',
                'FAILURE_LIVE_SEARCH_MUTATED',
                'FAILURE_OPERATIONS_MISMATCH',
                'FAILURE_PARTIAL_EVIDENCE_INVALID',
                'FAILURE_PREREGISTRATION_MISMATCH',
                'FAILURE_PROVIDER_ACTIVITY_DETECTED',
                'FAILURE_RESUBMISSION_GUARD_INVALID',
                'FAILURE_REVIEWER_MISMATCH',
                'FAILURE_SOURCE_INVALID',
                'FAILURE_STALE_REJECTION_INVALID',
                'FAILURE_TIMELINE_INVALID',
                'FAILURE_UNEXPECTED_FIELD',
            ],
            $this->validator()->validate($preregistration, $authorization, $result, $operations, $failure)
        );
    }

    private function validator(): PhaseTwoFailureEvidenceValidator
    {
        $canonicalJson = new CanonicalJson();
        $authorizationValidator = new PhaseTwoAuthorizationEvidenceValidator(
            new PhaseTwoPreregistrationValidator(),
            $canonicalJson
        );
        $resultValidator = new PhaseTwoResultEvidenceValidator($authorizationValidator, $canonicalJson);

        return new PhaseTwoFailureEvidenceValidator(
            new PhaseTwoOperationsEvidenceValidator($resultValidator, $canonicalJson),
            $canonicalJson
        );
    }

    /**
     * @return array{
     *     array<string, mixed>,
     *     array<string, mixed>,
     *     array<string, mixed>,
     *     array<string, mixed>
     * }
     */
    private function inputs(): array
    {
        return [
            $this->fixture('phase-two-preregistration-valid.json'),
            $this->fixture('phase-two-authorization-valid.json'),
            $this->fixture('phase-two-result-valid.json'),
            $this->fixture('phase-two-operations-valid.json'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/Fixture/Acceptance/' . $name);
        self::assertIsString($contents);
        $record = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);

        return $record;
    }

    /**
     * @param array<string, mixed> $preregistration
     * @param array<string, mixed> $authorization
     * @param array<string, mixed> $operations
     * @return array<string, mixed>
     */
    private function failureEvidence(array $preregistration, array $authorization, array $operations): array
    {
        $canonicalJson = new CanonicalJson();

        return [
            'schema_version' => 1,
            'preregistration_sha256' => $canonicalJson->hash($preregistration),
            'operations_record_sha256' => $canonicalJson->hash($operations),
            'module_commit' => $preregistration['artifact']['module_commit'],
            'runtime_image_id' => $preregistration['artifact']['runtime_image_id'],
            'environment_name' => $preregistration['environment']['name'],
            'store_id' => $preregistration['environment']['store_id'],
            'evidence_source' => 'APPROVED_DETERMINISTIC_FIXTURE',
            'authenticated_admin_actor' => $authorization['authorization_actor'],
            'authenticated_admin_actor_id' => $authorization['authorization_actor_id'],
            'partial_state' => 'PARTIAL',
            'partial_reason_codes' => ['PROVIDER_FAILURES_PRESENT', 'UNRATED_PAIRS_PRESENT'],
            'partial_missing_pairs_visible' => true,
            'partial_decision_eligible' => false,
            'partial_evidence_sha256' => str_repeat('5', 64),
            'failed_state' => 'FAILED',
            'failed_reason_codes' => ['REMOTE_RESULT_INVALID'],
            'failed_fabricated_ratings' => false,
            'failed_decision_eligible' => false,
            'failed_evidence_sha256' => str_repeat('6', 64),
            'interrupted_state' => 'INTERRUPTED',
            'interrupted_reason_codes' => ['PROCESSING_DEADLINE_EXCEEDED'],
            'interrupted_auto_resubmitted' => false,
            'interrupted_decision_eligible' => false,
            'interrupted_evidence_sha256' => str_repeat('7', 64),
            'stale_submission_rejected' => true,
            'stale_provider_call_created' => false,
            'stale_evidence_sha256' => str_repeat('8', 64),
            'resubmission_requires_new_preview' => true,
            'resubmission_requires_new_authorization' => true,
            'provider_calls_made' => 0,
            'provider_spend_amount' => '0.00',
            'provider_spend_currency' => $preregistration['provider']['spend_ceiling_currency'],
            'live_search_mutated' => false,
            'credential_material_recorded' => false,
            'console_error_count' => 0,
            'observed_at' => '2026-09-02T12:32:00+00:00',
            'evidence_reviewer' => $preregistration['session']['independent_reviewer'],
            'evidence_reviewed_at' => '2026-09-02T12:33:00+00:00',
        ];
    }
}
