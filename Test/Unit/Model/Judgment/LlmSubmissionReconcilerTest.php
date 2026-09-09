<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmSubmissionReconciler;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\RemoteArtifactRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceNameFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class LlmSubmissionReconcilerTest extends TestCase
{
    private const LOCAL_ID = '11111111-1111-4111-8111-111111111111';
    private const REMOTE_ID = '22222222-2222-4222-8222-222222222222';

    public static function recoveryCases(): iterable
    {
        yield 'exact match' => ['exact', true];
        yield 'not visible yet' => ['absent', false];
        yield 'duplicate owned name' => ['duplicate', false];
        yield 'partial lookup' => ['partial', false];
        yield 'wrong name' => ['name', false];
        yield 'wrong model' => ['model', false];
        yield 'wrong configuration order' => ['configuration', false];
        yield 'missing metadata after remote failure' => ['metadata', false];
    }

    #[DataProvider('recoveryCases')]
    public function testRecoveryBindsOnlyAnExactExistingRunAndNeverCreatesWork(string $case, bool $canBind): void
    {
        $row = [
            'state' => 'SUBMISSION_UNKNOWN',
            'query_snapshot_uuid' => self::LOCAL_ID,
            'baseline_configuration_uuid' => self::LOCAL_ID,
            'candidate_configuration_uuid' => self::REMOTE_ID,
            'authorization_envelope_json' => '{"result_depth":5}',
            'cache_policy_json' => '{"overwrite":false}',
            'context_fields_json' => '["name"]',
            'model_id' => 'fixture-model',
            'token_limit' => 1000,
            'rating_type' => 'SCORE0_1',
            'prompt_text' => 'Rate {{hits}} for {{queryText}}.',
            'authorized_by' => 7,
        ];
        $name = (new OwnedResourceNameFactory())->create('llm', self::LOCAL_ID);
        $source = [
            'name' => $name,
            'type' => 'LLM_JUDGMENT',
            'metadata' => [
                'modelId' => 'fixture-model',
                'querySetId' => self::LOCAL_ID,
                'searchConfigurationList' => [self::LOCAL_ID, self::REMOTE_ID],
                'size' => 5,
                'tokenLimit' => 1000,
                'contextFields' => ['name'],
                'ignoreFailure' => true,
                'llmJudgmentRatingType' => 'SCORE0_1',
                'promptTemplate' => $row['prompt_text'],
                'overwriteCache' => false,
            ],
        ];
        if ($case === 'name') {
            $source['name'] = 'another-run';
        } elseif ($case === 'model') {
            $source['metadata']['modelId'] = 'another-model';
        } elseif ($case === 'configuration') {
            $source['metadata']['searchConfigurationList'] = [self::REMOTE_ID, self::LOCAL_ID];
        } elseif ($case === 'metadata') {
            $source['metadata'] = ['error' => 'Failed'];
        }
        $count = match ($case) { 'absent' => 0, 'duplicate' => 2, default => 1 };
        $response = [
            'timed_out' => false,
            '_shards' => ['failed' => $case === 'partial' ? 1 : 0],
            'hits' => [
                'total' => ['value' => $count, 'relation' => 'eq'],
                'hits' => array_fill(0, $count, ['_id' => self::REMOTE_ID, '_source' => $source]),
            ],
        ];
        $repository = $this->createMock(LlmJudgmentRepository::class);
        $repository->method('get')->willReturn($row);
        $repository->expects($canBind ? self::once() : self::never())->method('bindSubmitted')
            ->with(self::LOCAL_ID, self::REMOTE_ID, 7, '2026-09-09T10:00:00Z', 'recover');
        $artifacts = $this->createStub(RemoteArtifactRepository::class);
        $artifacts->method('getQuerySetId')->willReturn(self::LOCAL_ID);
        $artifacts->method('getSearchConfigurationId')->willReturnArgument(0);
        $client = $this->createMock(SearchRelevanceClientInterface::class);
        $client->expects(self::never())->method('createJudgment');
        $client->expects(self::once())->method('searchJudgments')->with([
            'size' => 2,
            'track_total_hits' => true,
            'query' => ['match_phrase' => ['name' => $name]],
        ])->willReturn($response);
        if (!$canBind) {
            $this->expectException(UnexpectedValueException::class);
        }
        (new LlmSubmissionReconciler($repository, $artifacts, $client, new OwnedResourceNameFactory()))->reconcile(
            self::LOCAL_ID, '2026-09-09T10:00:00Z', 'recover'
        );
    }
}
