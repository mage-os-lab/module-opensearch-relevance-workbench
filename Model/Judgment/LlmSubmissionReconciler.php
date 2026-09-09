<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\RemoteArtifactRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceNameFactory;
use UnexpectedValueException;

class LlmSubmissionReconciler
{
    public function __construct(
        private readonly LlmJudgmentRepository $judgmentRepository,
        private readonly RemoteArtifactRepository $artifactRepository,
        private readonly SearchRelevanceClientInterface $client,
        private readonly OwnedResourceNameFactory $nameFactory
    ) {
    }

    public function reconcile(string $judgmentUuid, string $observedAt, string $correlationId): void
    {
        $row = $this->judgmentRepository->get($judgmentUuid);

        if ($row['state'] !== 'SUBMISSION_UNKNOWN') {
            return;
        }

        $name = $this->nameFactory->create('llm', $judgmentUuid);
        $response = $this->client->searchJudgments([
            'size' => 2,
            'track_total_hits' => true,
            'query' => ['match_phrase' => ['name' => $name]],
        ]);
        $hits = $response['hits']['hits'] ?? null;

        if (
            ($response['timed_out'] ?? null) !== false
            || ($response['_shards']['failed'] ?? null) !== 0
            || ($response['hits']['total']['relation'] ?? null) !== 'eq'
            || ($response['hits']['total']['value'] ?? null) !== 1
            || !is_array($hits)
            || count($hits) !== 1
        ) {
            throw new UnexpectedValueException('Submission recovery requires exactly one complete remote match');
        }

        $hit = reset($hits);
        $source = is_array($hit) ? ($hit['_source'] ?? null) : null;
        $remoteId = is_array($hit) ? ($hit['_id'] ?? null) : null;

        if (
            !is_string($remoteId)
            || !is_array($source)
            || ($source['name'] ?? null) !== $name
            || ($source['type'] ?? null) !== 'LLM_JUDGMENT'
        ) {
            throw new UnexpectedValueException('Submission recovery did not identify the exact owned LLM run');
        }

        $metadata = $source['metadata'] ?? null;
        $envelope = json_decode((string)$row['authorization_envelope_json'], true, 512, JSON_THROW_ON_ERROR);
        $cache = json_decode((string)$row['cache_policy_json'], true, 512, JSON_THROW_ON_ERROR);
        $fields = json_decode((string)$row['context_fields_json'], true, 512, JSON_THROW_ON_ERROR);
        $querySetId = $this->artifactRepository->getQuerySetId((string)$row['query_snapshot_uuid']);
        $baselineId = $this->artifactRepository->getSearchConfigurationId((string)$row['baseline_configuration_uuid']);
        $candidateId = $this->artifactRepository->getSearchConfigurationId((string)$row['candidate_configuration_uuid']);

        if (
            !is_array($metadata)
            || !is_array($envelope)
            || !is_int($envelope['result_depth'] ?? null)
            || !is_array($cache)
            || !is_bool($cache['overwrite'] ?? null)
            || !is_array($fields)
            || $fields === []
            || $querySetId === null
            || $baselineId === null
            || $candidateId === null
        ) {
            throw new UnexpectedValueException('Submission recovery has incomplete frozen input identities');
        }

        $expected = [
            'modelId' => (string)$row['model_id'],
            'querySetId' => $querySetId,
            'searchConfigurationList' => [$baselineId, $candidateId],
            'size' => $envelope['result_depth'],
            'tokenLimit' => (int)$row['token_limit'],
            'contextFields' => $fields,
            'ignoreFailure' => true,
            'llmJudgmentRatingType' => (string)$row['rating_type'],
            'promptTemplate' => (string)$row['prompt_text'],
            'overwriteCache' => $cache['overwrite'],
        ];

        foreach ($expected as $key => $value) {
            if (($metadata[$key] ?? null) !== $value) {
                throw new UnexpectedValueException('Submission recovery metadata does not match the frozen authorization');
            }
        }

        $this->judgmentRepository->bindSubmitted(
            $judgmentUuid,
            $remoteId,
            (int)$row['authorized_by'],
            $observedAt,
            $correlationId
        );
    }
}
