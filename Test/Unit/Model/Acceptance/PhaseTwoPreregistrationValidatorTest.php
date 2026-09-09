<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Acceptance;

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use PHPUnit\Framework\TestCase;

class PhaseTwoPreregistrationValidatorTest extends TestCase
{
    public function testCompleteProviderBackedPreregistrationPasses(): void
    {
        self::assertSame([], (new PhaseTwoPreregistrationValidator())->validate($this->validRecord()));
    }

    public function testOpenUnsafeAndUnderCoveredPreregistrationFailsClosed(): void
    {
        $record = $this->validRecord();
        $record['session']['operator'] = 'OPEN';
        $record['session']['independent_reviewer'] = 'OPEN';
        $record['ownership']['runtime_owner'] = 'OPEN';
        $record['provider']['provider'] = 'PRIVATE_NON_PAID_FIXTURE';
        $record['provider']['spend_ceiling_amount'] = '0.00';
        $record['provider']['api_key'] = 'must-never-be-recorded';
        $record['calibration']['query_count'] = 19;
        $record['calibration']['pair_count'] = 99;
        $record['calibration']['agreement_floor'] = 0.59;
        $record['calibration']['disclosed_fields'] = ['name', 'description'];
        $record['policy']['retirement_date'] = '2026-08-31';

        self::assertSame(
            [
                'CALIBRATION_AGREEMENT_FLOOR_TOO_LOW',
                'CALIBRATION_DISCLOSED_FIELDS_INVALID',
                'CALIBRATION_PAIR_FLOOR_NOT_MET',
                'CALIBRATION_QUERY_FLOOR_NOT_MET',
                'OWNERSHIP_RUNTIME_OWNER_OPEN',
                'POLICY_RETIREMENT_DATE_BEFORE_SESSION',
                'PROVIDER_BACKED_MODEL_REQUIRED',
                'PROVIDER_SPEND_CEILING_INVALID',
                'PROVIDER_UNEXPECTED_FIELD',
                'SESSION_INDEPENDENT_REVIEWER_OPEN',
                'SESSION_OPERATOR_OPEN',
            ],
            (new PhaseTwoPreregistrationValidator())->validate($record)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validRecord(): array
    {
        $uuid = '11111111-1111-4111-8111-111111111111';
        $sha256 = str_repeat('a', 64);
        $commit = str_repeat('b', 40);

        return [
            'schema_version' => 1,
            'environment' => [
                'name' => 'Dedicated private lab',
                'store_id' => 2,
                'store_code' => 'wands',
            ],
            'session' => [
                'date' => '2026-09-02',
                'timezone' => 'America/Indiana/Indianapolis',
                'operator' => 'Fixture Operator',
                'independent_reviewer' => 'Fixture Reviewer',
            ],
            'artifact' => [
                'module_commit' => $commit,
                'runtime_image_id' => 'sha256:' . $sha256,
                'search_relevance_tag' => '3.8.0.0',
                'search_relevance_commit' => $commit,
                'ml_commons_tag' => '3.8.0.0',
                'ml_commons_commit' => $commit,
                'rollback_image_id' => 'sha256:' . str_repeat('c', 64),
                'magento_backup_sha256' => str_repeat('d', 64),
                'opensearch_config_backup_sha256' => str_repeat('e', 64),
            ],
            'ownership' => [
                'runtime_owner' => 'Runtime Owner',
                'connector_owner' => 'Connector Owner',
                'provider_cost_owner' => 'Cost Owner',
                'operations_owner' => 'Operations Owner',
            ],
            'provider' => [
                'model_id' => 'provider-model-1',
                'display_name' => 'Provider-backed private-lab judge',
                'provider' => 'APPROVED_PROVIDER',
                'spend_ceiling_amount' => '10.00',
                'spend_ceiling_currency' => 'USD',
            ],
            'calibration' => [
                'snapshot_uuid' => $uuid,
                'snapshot_sha256' => $sha256,
                'baseline_uuid' => '22222222-2222-4222-8222-222222222222',
                'baseline_sha256' => str_repeat('f', 64),
                'candidate_uuid' => '33333333-3333-4333-8333-333333333333',
                'candidate_sha256' => str_repeat('1', 64),
                'index_evidence_uuid' => '44444444-4444-4444-8444-444444444444',
                'physical_index' => 'relevance_product_2_v7',
                'human_reviewer' => 'Fixture Human Reviewer',
                'query_count' => 20,
                'pair_count' => 100,
                'known_item_query' => 'private session value',
                'known_item_expected_item' => 'private session value',
                'agreement_floor' => 0.60,
                'disclosed_fields' => ['name', 'sku'],
            ],
            'policy' => [
                'support_window' => 'Private-lab session only',
                'retirement_date' => '2026-09-30',
                'logging_retention_policy' => 'Approved private-lab evidence policy',
                'exit_rule' => 'Stop on identity drift, missing coverage, or scope expansion.',
            ],
        ];
    }
}
