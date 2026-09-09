<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Acceptance;

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoResultEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use PHPUnit\Framework\TestCase;

class PhaseTwoResultEvidenceValidatorTest extends TestCase
{
    public function testBoundedProviderResultAndRepresentativeCalibrationPass(): void
    {
        [$preregistration, $authorization] = $this->inputs();

        self::assertSame(
            [],
            $this->validator()->validate(
                $preregistration,
                $authorization,
                $this->resultEvidence($preregistration, $authorization)
            )
        );
    }

    public function testIdentityLimitCalibrationAndCredentialDriftFailClosed(): void
    {
        [$preregistration, $authorization] = $this->inputs();
        $result = $this->resultEvidence($preregistration, $authorization);
        $result['preregistration_sha256'] = str_repeat('f', 64);
        $result['authorization_record_sha256'] = str_repeat('e', 64);
        $result['envelope_sha256'] = str_repeat('d', 64);
        $result['provider'] = 'DIFFERENT_PROVIDER';
        $result['model_id'] = 'different-model';
        $result['local_run_uuid'] = 'not-a-uuid';
        $result['first_observed_state'] = 'COMPLETE';
        $result['terminal_state'] = 'PARTIAL';
        $result['submitted_at'] = '2026-09-02T12:10:00+00:00';
        $result['first_observed_at'] = '2026-09-02T12:09:00+00:00';
        $result['terminal_at'] = '2026-09-02T12:08:00+00:00';
        $result['rated_pairs'] = 0;
        $result['failed_pairs'] = 1;
        $result['unrated_pairs'] = 1;
        $result['observed_calls'] = 101;
        $result['observed_requests'] = 102;
        $result['observed_tokens'] = 1000001;
        $result['observed_spend_amount'] = '10.01';
        $result['observed_spend_currency'] = 'EUR';
        $result['compared_queries'] = 19;
        $result['compared_pairs'] = 99;
        $result['weighted_kappa'] = 0.59;
        $result['known_item_passed'] = false;
        $result['disagreement_count'] = -1;
        $result['override_count'] = 1;
        $result['effective_judgment_uuid'] = 'not-a-uuid';
        $result['effective_judgment_sha256'] = 'not-a-hash';
        $result['decision_eligibility'] = 'EXPLORATORY';
        $result['evidence_reviewer'] = 'Different Reviewer';
        $result['api_key'] = 'must-never-be-recorded';

        self::assertSame(
            [
                'RESULT_AUTHORIZATION_MISMATCH',
                'RESULT_CALIBRATION_FLOOR_NOT_MET',
                'RESULT_DECISION_INELIGIBLE',
                'RESULT_EFFECTIVE_JUDGMENT_INVALID',
                'RESULT_ENVELOPE_MISMATCH',
                'RESULT_FIRST_STATE_NOT_OBSERVED',
                'RESULT_IDENTITY_INVALID',
                'RESULT_KNOWN_ITEM_FAILED',
                'RESULT_OBSERVED_LIMIT_EXCEEDED',
                'RESULT_PAIR_COUNTS_INVALID',
                'RESULT_PREREGISTRATION_MISMATCH',
                'RESULT_PROVIDER_IDENTITY_MISMATCH',
                'RESULT_REVIEWER_MISMATCH',
                'RESULT_SPEND_CEILING_EXCEEDED',
                'RESULT_TERMINAL_STATE_INCOMPLETE',
                'RESULT_TIMELINE_INVALID',
                'RESULT_UNEXPECTED_FIELD',
            ],
            $this->validator()->validate($preregistration, $authorization, $result)
        );
    }

    private function validator(): PhaseTwoResultEvidenceValidator
    {
        $canonicalJson = new CanonicalJson();

        return new PhaseTwoResultEvidenceValidator(
            new PhaseTwoAuthorizationEvidenceValidator(
                new PhaseTwoPreregistrationValidator(),
                $canonicalJson
            ),
            $canonicalJson
        );
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function inputs(): array
    {
        return [
            $this->fixture('phase-two-preregistration-valid.json'),
            $this->fixture('phase-two-authorization-valid.json'),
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
     * @return array<string, mixed>
     */
    private function resultEvidence(array $preregistration, array $authorization): array
    {
        $canonicalJson = new CanonicalJson();

        return [
            'schema_version' => 1,
            'preregistration_sha256' => $canonicalJson->hash($preregistration),
            'authorization_record_sha256' => $canonicalJson->hash($authorization),
            'envelope_sha256' => $authorization['envelope_sha256'],
            'provider' => $preregistration['provider']['provider'],
            'model_id' => $preregistration['provider']['model_id'],
            'local_run_uuid' => '55555555-5555-4555-8555-555555555555',
            'remote_judgment_id' => '66666666-6666-4666-8666-666666666666',
            'first_observed_state' => 'REMOTE_PROCESSING',
            'terminal_state' => 'CALIBRATED',
            'submitted_at' => '2026-09-02T12:05:00+00:00',
            'first_observed_at' => '2026-09-02T12:05:01+00:00',
            'terminal_at' => '2026-09-02T12:07:00+00:00',
            'rated_pairs' => 100,
            'failed_pairs' => 0,
            'unrated_pairs' => 0,
            'observed_calls' => 100,
            'observed_requests' => 100,
            'observed_tokens' => 900000,
            'observed_spend_amount' => '9.50',
            'observed_spend_currency' => 'USD',
            'human_judgment_uuid' => '77777777-7777-4777-8777-777777777777',
            'compared_queries' => 20,
            'compared_pairs' => 100,
            'weighted_kappa' => 0.75,
            'known_item_passed' => true,
            'disagreement_count' => 10,
            'override_count' => 2,
            'effective_judgment_uuid' => '88888888-8888-4888-8888-888888888888',
            'effective_judgment_sha256' => str_repeat('c', 64),
            'decision_eligibility' => 'CALIBRATED',
            'evidence_reviewer' => 'Fixture Reviewer',
            'evidence_reviewed_at' => '2026-09-02T12:08:00+00:00',
        ];
    }
}
