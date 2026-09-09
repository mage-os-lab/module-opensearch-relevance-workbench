<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Acceptance;

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoOperationsEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoResultEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use PHPUnit\Framework\TestCase;

class PhaseTwoOperationsEvidenceValidatorTest extends TestCase
{
    public function testExactPreservingOperationsEvidencePasses(): void
    {
        [$preregistration, $authorization, $result] = $this->inputs();

        self::assertSame(
            [],
            $this->validator()->validate(
                $preregistration,
                $authorization,
                $result,
                $this->operationsEvidence($preregistration, $authorization, $result)
            )
        );
    }

    public function testDriftIncompleteRehearsalMutationAndCredentialsFailClosed(): void
    {
        [$preregistration, $authorization, $result] = $this->inputs();
        $operations = $this->operationsEvidence($preregistration, $authorization, $result);
        $operations['preregistration_sha256'] = str_repeat('1', 64);
        $operations['authorization_record_sha256'] = str_repeat('2', 64);
        $operations['result_record_sha256'] = str_repeat('3', 64);
        $operations['module_commit'] = str_repeat('4', 40);
        $operations['runtime_image_id'] = 'sha256:' . str_repeat('5', 64);
        $operations['rollback_image_id'] = 'sha256:' . str_repeat('6', 64);
        $operations['operations_owner'] = 'Different Owner';
        $operations['environment_name'] = 'Different Environment';
        $operations['started_at'] = '2026-09-02T12:31:00+00:00';
        $operations['completed_at'] = '2026-09-02T12:30:00+00:00';
        $operations['disable_result'] = 'FAIL';
        $operations['module_lifecycle_operation'] = 'DELETE_ALL';
        $operations['pre_retained_state_sha256'] = str_repeat('7', 64);
        $operations['post_retained_state_sha256'] = str_repeat('8', 64);
        $operations['pre_remote_inventory_sha256'] = str_repeat('9', 64);
        $operations['post_remote_inventory_sha256'] = str_repeat('a', 64);
        $operations['observed_final_runtime_image_id'] = 'sha256:' . str_repeat('b', 64);
        $operations['observed_final_live_search_sha256'] = str_repeat('c', 64);
        $operations['records_preserved'] = false;
        $operations['remote_resources_unchanged'] = false;
        $operations['provider_credentials_deleted'] = true;
        $operations['remote_resources_deleted'] = true;
        $operations['live_search_mutated'] = true;
        $operations['maintenance_mode_exited'] = false;
        $operations['evidence_reviewer'] = 'Different Reviewer';
        $operations['provider_token'] = 'must-never-be-recorded';

        self::assertSame(
            [
                'OPERATIONS_ARTIFACT_MISMATCH',
                'OPERATIONS_AUTHORIZATION_MISMATCH',
                'OPERATIONS_DELETION_OR_MUTATION_DETECTED',
                'OPERATIONS_ENVIRONMENT_MISMATCH',
                'OPERATIONS_FINAL_RUNTIME_MISMATCH',
                'OPERATIONS_LIVE_SEARCH_STATE_MISMATCH',
                'OPERATIONS_MAINTENANCE_MODE_ACTIVE',
                'OPERATIONS_MODULE_LIFECYCLE_INVALID',
                'OPERATIONS_OWNER_MISMATCH',
                'OPERATIONS_PREREGISTRATION_MISMATCH',
                'OPERATIONS_REHEARSAL_INCOMPLETE',
                'OPERATIONS_REMOTE_INVENTORY_MISMATCH',
                'OPERATIONS_RESULT_MISMATCH',
                'OPERATIONS_RETAINED_STATE_MISMATCH',
                'OPERATIONS_REVIEWER_MISMATCH',
                'OPERATIONS_TIMELINE_INVALID',
                'OPERATIONS_UNEXPECTED_FIELD',
            ],
            $this->validator()->validate($preregistration, $authorization, $result, $operations)
        );
    }

    private function validator(): PhaseTwoOperationsEvidenceValidator
    {
        $canonicalJson = new CanonicalJson();
        $authorizationValidator = new PhaseTwoAuthorizationEvidenceValidator(
            new PhaseTwoPreregistrationValidator(),
            $canonicalJson
        );

        return new PhaseTwoOperationsEvidenceValidator(
            new PhaseTwoResultEvidenceValidator($authorizationValidator, $canonicalJson),
            $canonicalJson
        );
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>}
     */
    private function inputs(): array
    {
        return [
            $this->fixture('phase-two-preregistration-valid.json'),
            $this->fixture('phase-two-authorization-valid.json'),
            $this->fixture('phase-two-result-valid.json'),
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
     * @return array<string, mixed>
     */
    private function operationsEvidence(array $preregistration, array $authorization, array $result): array
    {
        $canonicalJson = new CanonicalJson();

        return [
            'schema_version' => 1,
            'preregistration_sha256' => $canonicalJson->hash($preregistration),
            'authorization_record_sha256' => $canonicalJson->hash($authorization),
            'result_record_sha256' => $canonicalJson->hash($result),
            'module_commit' => $preregistration['artifact']['module_commit'],
            'runtime_image_id' => $preregistration['artifact']['runtime_image_id'],
            'rollback_image_id' => $preregistration['artifact']['rollback_image_id'],
            'operations_owner' => $preregistration['ownership']['operations_owner'],
            'environment_name' => $preregistration['environment']['name'],
            'started_at' => '2026-09-02T12:09:00+00:00',
            'completed_at' => '2026-09-02T12:30:00+00:00',
            'install_result' => 'PASS',
            'disable_result' => 'PASS',
            'restore_result' => 'PASS',
            'upgrade_result' => 'PASS',
            'runtime_rollback_result' => 'PASS',
            'module_lifecycle_operation' => 'COMPOSER_UNINSTALL',
            'module_lifecycle_result' => 'PASS',
            'remote_inventory_result' => 'PASS',
            'pre_retained_state_sha256' => str_repeat('d', 64),
            'post_retained_state_sha256' => str_repeat('d', 64),
            'pre_remote_inventory_sha256' => str_repeat('e', 64),
            'post_remote_inventory_sha256' => str_repeat('e', 64),
            'expected_final_runtime_image_id' => $preregistration['artifact']['rollback_image_id'],
            'observed_final_runtime_image_id' => $preregistration['artifact']['rollback_image_id'],
            'expected_final_live_search_sha256' => str_repeat('f', 64),
            'observed_final_live_search_sha256' => str_repeat('f', 64),
            'records_preserved' => true,
            'remote_resources_unchanged' => true,
            'provider_credentials_deleted' => false,
            'remote_resources_deleted' => false,
            'live_search_mutated' => false,
            'maintenance_mode_exited' => true,
            'evidence_reviewer' => $preregistration['session']['independent_reviewer'],
            'evidence_reviewed_at' => '2026-09-02T12:31:00+00:00',
        ];
    }
}
