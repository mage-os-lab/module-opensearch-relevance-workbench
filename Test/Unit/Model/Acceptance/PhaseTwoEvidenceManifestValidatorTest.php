<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Acceptance;

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoEvidenceManifestValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoFailureEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoOperationsEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoResultEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use PHPUnit\Framework\TestCase;

class PhaseTwoEvidenceManifestValidatorTest extends TestCase
{
    public function testCompletePrivateManifestPassesWhileExternalGatesStayOpen(): void
    {
        [$preregistration, $authorization, $result, $operations, $failure] = $this->inputs();

        self::assertSame(
            [],
            $this->validator()->validate(
                $preregistration,
                $authorization,
                $result,
                $operations,
                $failure,
                $this->manifest($preregistration, $authorization, $result, $operations, $failure)
            )
        );
    }

    public function testDriftPromotionSensitiveMaterialAndUndeclaredFieldsFailClosed(): void
    {
        [$preregistration, $authorization, $result, $operations, $failure] = $this->inputs();
        $manifest = $this->manifest($preregistration, $authorization, $result, $operations, $failure);
        $manifest['preregistration_sha256'] = str_repeat('1', 64);
        $manifest['authorization_record_sha256'] = str_repeat('2', 64);
        $manifest['result_record_sha256'] = str_repeat('3', 64);
        $manifest['operations_record_sha256'] = str_repeat('4', 64);
        $manifest['failure_record_sha256'] = str_repeat('5', 64);
        $manifest['module_commit'] = str_repeat('6', 40);
        $manifest['runtime_image_id'] = 'sha256:' . str_repeat('7', 64);
        $manifest['environment_name'] = 'Different Environment';
        $manifest['store_id'] = 999;
        $manifest['evidence_classification'] = 'PUBLIC_RELEASE_EVIDENCE';
        $manifest['evidence_owner'] = 'Different Owner';
        $manifest['independent_reviewer'] = 'Different Reviewer';
        $manifest['generated_at'] = '2026-09-02T12:32:00+00:00';
        $manifest['retention_policy'] = 'Different Policy';
        $manifest['decision_status'] = 'APPROVED';
        $manifest['current_classification'] = 'PHASE_2_COMPLETE';
        $manifest['next_action'] = 'PRODUCTION_RELEASE';
        $manifest['artifact_ownership_gate'] = 'PASS';
        $manifest['provider_acceptance_gate'] = 'PASS';
        $manifest['merchant_calibration_gate'] = 'PASS';
        $manifest['external_inventory_gate'] = 'PASS';
        $manifest['phase_two_complete'] = true;
        $manifest['production_use_authorized'] = true;
        $manifest['deployment_authorized'] = true;
        $manifest['provider_submission_authorized'] = true;
        $manifest['live_search_mutation_authorized'] = true;
        $manifest['remote_resource_deletion_authorized'] = true;
        $manifest['credential_material_included'] = true;
        $manifest['private_query_text_included'] = true;
        $manifest['api_key'] = 'must-never-be-recorded';

        self::assertSame(
            [
                'MANIFEST_ARTIFACT_MISMATCH',
                'MANIFEST_AUTHORIZATION_FLAG_INVALID',
                'MANIFEST_AUTHORIZATION_MISMATCH',
                'MANIFEST_CLASSIFICATION_INVALID',
                'MANIFEST_DECISION_BOUNDARY_INVALID',
                'MANIFEST_ENVIRONMENT_MISMATCH',
                'MANIFEST_FAILURE_MISMATCH',
                'MANIFEST_OPERATIONS_MISMATCH',
                'MANIFEST_OWNER_MISMATCH',
                'MANIFEST_PREREGISTRATION_MISMATCH',
                'MANIFEST_RESULT_MISMATCH',
                'MANIFEST_RETENTION_POLICY_MISMATCH',
                'MANIFEST_REVIEWER_MISMATCH',
                'MANIFEST_SENSITIVE_MATERIAL_DECLARED',
                'MANIFEST_TIMELINE_INVALID',
                'MANIFEST_UNEXPECTED_FIELD',
            ],
            $this->validator()->validate(
                $preregistration,
                $authorization,
                $result,
                $operations,
                $failure,
                $manifest
            )
        );
    }

    private function validator(): PhaseTwoEvidenceManifestValidator
    {
        $canonicalJson = new CanonicalJson();
        $authorizationValidator = new PhaseTwoAuthorizationEvidenceValidator(
            new PhaseTwoPreregistrationValidator(),
            $canonicalJson
        );
        $resultValidator = new PhaseTwoResultEvidenceValidator($authorizationValidator, $canonicalJson);
        $operationsValidator = new PhaseTwoOperationsEvidenceValidator($resultValidator, $canonicalJson);

        return new PhaseTwoEvidenceManifestValidator(
            new PhaseTwoFailureEvidenceValidator($operationsValidator, $canonicalJson),
            $canonicalJson
        );
    }

    /**
     * @return array{
     *     array<string, mixed>,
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
            $this->fixture('phase-two-failure-valid.json'),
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
     * @param array<string, mixed> $result
     * @param array<string, mixed> $operations
     * @param array<string, mixed> $failure
     * @return array<string, mixed>
     */
    private function manifest(
        array $preregistration,
        array $authorization,
        array $result,
        array $operations,
        array $failure
    ): array {
        $canonicalJson = new CanonicalJson();

        return [
            'schema_version' => 1,
            'preregistration_sha256' => $canonicalJson->hash($preregistration),
            'authorization_record_sha256' => $canonicalJson->hash($authorization),
            'result_record_sha256' => $canonicalJson->hash($result),
            'operations_record_sha256' => $canonicalJson->hash($operations),
            'failure_record_sha256' => $canonicalJson->hash($failure),
            'module_commit' => $preregistration['artifact']['module_commit'],
            'runtime_image_id' => $preregistration['artifact']['runtime_image_id'],
            'environment_name' => $preregistration['environment']['name'],
            'store_id' => $preregistration['environment']['store_id'],
            'evidence_classification' => 'PRIVATE_ACCEPTANCE_EVIDENCE',
            'evidence_owner' => $preregistration['ownership']['operations_owner'],
            'independent_reviewer' => $preregistration['session']['independent_reviewer'],
            'generated_at' => '2026-09-02T12:34:00+00:00',
            'retention_policy' => $preregistration['policy']['logging_retention_policy'],
            'decision_status' => 'OPEN',
            'current_classification' => 'REVIEW_CANDIDATE',
            'next_action' => 'APPROVED_PRIVATE_LAB_ACCEPTANCE_SESSION',
            'artifact_ownership_gate' => 'OPEN',
            'provider_acceptance_gate' => 'OPEN',
            'merchant_calibration_gate' => 'OPEN',
            'external_inventory_gate' => 'OPEN',
            'phase_two_complete' => false,
            'production_use_authorized' => false,
            'deployment_authorized' => false,
            'provider_submission_authorized' => false,
            'live_search_mutation_authorized' => false,
            'remote_resource_deletion_authorized' => false,
            'credential_material_included' => false,
            'private_query_text_included' => false,
        ];
    }
}
