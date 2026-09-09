<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Integration\OpenSearch;

use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\ConfiguredOpenSearchClientProvider;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\SearchRelevanceClient;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\SearchRelevanceRequestFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\SearchRelevanceTransportException;
use OpenSearch\Client;
use OpenSearch\ClientBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class LlmJudgmentRuntimeContractTest extends TestCase
{
    private const PROMPT = 'SearchText: {{searchText}}; Hits: {{hits}}';

    private Client $openSearchClient;
    private SearchRelevanceClient $searchRelevanceClient;
    private string $stubUrl;

    protected function setUp(): void
    {
        if (getenv('OSRW_ENABLE_LLM_CACHE_PROBE') !== '1') {
            self::markTestSkipped(
                'Opt-in probe: the pinned OpenSearch 3.8.0 distribution crashes during SRW remote-model prediction. '
                . 'See docs/LLM-OPERATIONS.md.'
            );
        }

        $openSearchUrl = getenv('OSRW_LLM_OPENSEARCH_URL');
        $stubUrl = getenv('OSRW_OPENAI_STUB_URL');

        if ($openSearchUrl === false || $openSearchUrl === '' || $stubUrl === false || $stubUrl === '') {
            self::markTestSkipped('Set OSRW_LLM_OPENSEARCH_URL and OSRW_OPENAI_STUB_URL to run LLM integration tests.');
        }

        $this->stubUrl = rtrim($stubUrl, '/');
        $this->openSearchClient = ClientBuilder::create()
            ->setHosts([$openSearchUrl])
            ->build();
        $clientProvider = $this->createStub(ConfiguredOpenSearchClientProvider::class);
        $clientProvider
            ->method('get')
            ->willReturnCallback(fn (): Client => $this->openSearchClient);
        $clientProvider
            ->method('reset')
            ->willReturnCallback(function () use ($openSearchUrl): void {
                $this->openSearchClient = ClientBuilder::create()
                    ->setHosts([$openSearchUrl])
                    ->build();
            });
        $this->searchRelevanceClient = new SearchRelevanceClient(
            $clientProvider,
            new SearchRelevanceRequestFactory()
        );
    }

    public function testTaggedCacheIgnoresDocumentAndModelChangesUnlessOverwriteIsEnabled(): void
    {
        $resources = [
            'connector' => null,
            'model_group' => null,
            'models' => [],
            'index' => 'osrw-llm-cache-' . bin2hex(random_bytes(6)),
            'query_set' => null,
            'configuration' => null,
            'judgments' => [],
        ];
        $this->configureFixtureConnectorAllowlist();
        $this->resetStub();

        try {
            $resources['connector'] = $this->createConnector();
            $resources['model_group'] = $this->createModelGroup();
            $resources['models'][] = $this->registerDeployedModel(
                $resources['connector'],
                $resources['model_group'],
                'fixture-model-a'
            );
            $resources['models'][] = $this->registerDeployedModel(
                $resources['connector'],
                $resources['model_group'],
                'fixture-model-b'
            );
            $this->createCatalogFixture($resources['index'], 'Original winter boots');
            $resources['query_set'] = $this->createQuerySet();
            $resources['configuration'] = $this->createSearchConfiguration(
                $resources['index'],
                $resources['query_set']
            );

            $resources['judgments'][] = $this->createAndPollJudgment(
                $resources['models'][0],
                $resources['query_set'],
                $resources['configuration'],
                true,
                'initial'
            );
            self::assertSame(1, $this->stubStats()['calls'] ?? null);

            $this->openSearchClient->update([
                'index' => $resources['index'],
                'id' => 'boots',
                'body' => ['doc' => ['name' => 'Changed winter boots']],
                'refresh' => true,
            ]);
            $resources['judgments'][] = $this->createAndPollJudgment(
                $resources['models'][0],
                $resources['query_set'],
                $resources['configuration'],
                false,
                'document-change-cache-probe'
            );
            self::assertSame(
                1,
                $this->stubStats()['calls'] ?? null,
                'OpenSearch 3.8 unexpectedly included document content in its judgment cache lookup'
            );

            $resources['judgments'][] = $this->createAndPollJudgment(
                $resources['models'][1],
                $resources['query_set'],
                $resources['configuration'],
                false,
                'model-change-cache-probe'
            );
            self::assertSame(
                1,
                $this->stubStats()['calls'] ?? null,
                'OpenSearch 3.8 unexpectedly included model ID in its judgment cache lookup'
            );

            $resources['judgments'][] = $this->createAndPollJudgment(
                $resources['models'][1],
                $resources['query_set'],
                $resources['configuration'],
                true,
                'forced-overwrite'
            );
            self::assertSame(2, $this->stubStats()['calls'] ?? null);
        } finally {
            $this->cleanup($resources);
        }
    }

    public function testReviewedRuntimeKeepsFailedDocumentsVisible(): void
    {
        $resources = [
            'connector' => null,
            'model_group' => null,
            'models' => [],
            'index' => 'osrw-llm-failure-' . bin2hex(random_bytes(6)),
            'query_set' => null,
            'configuration' => null,
            'judgments' => [],
        ];
        $this->configureFixtureConnectorAllowlist();
        $this->resetStub();

        try {
            $resources['connector'] = $this->createConnector();
            $resources['model_group'] = $this->createModelGroup();
            $resources['models'][] = $this->registerDeployedModel(
                $resources['connector'],
                $resources['model_group'],
                'fixture-failure-model'
            );
            $this->createCatalogFixture($resources['index'], 'Original winter boots');
            $resources['query_set'] = $this->createQuerySet();
            $resources['configuration'] = $this->createSearchConfiguration(
                $resources['index'],
                $resources['query_set']
            );
            $this->setStubMode('error');

            $result = $this->submitAndPollJudgment(
                $resources['models'][0],
                $resources['query_set'],
                $resources['configuration'],
                true,
                true,
                'remote-error'
            );
            $resources['judgments'][] = $result['judgment_id'];
            $source = $result['source'];

            self::assertSame('COMPLETED', $source['status'] ?? null);
            self::assertSame([], $source['judgmentRatings'][0]['ratings'] ?? null);
            self::assertSame(
                [['docId' => 'boots']],
                $source['judgmentRatings'][0]['failures'] ?? null
            );
            self::assertSame(1, $source['metadata']['totalQueries'] ?? null);
            self::assertSame(0, $source['metadata']['successfulQueries'] ?? null);
            self::assertSame(1, $source['metadata']['failedQueries'] ?? null);
            self::assertIsString($source['metadata']['lastFailureReason'] ?? null);
            self::assertSame(
                2,
                $this->stubStats()['calls'] ?? null,
                'The reviewed connector retry policy must bound one request plus one retry'
            );

            $this->setStubMode('malformed');
            $malformed = $this->submitAndPollJudgment(
                $resources['models'][0],
                $resources['query_set'],
                $resources['configuration'],
                true,
                true,
                'malformed-response'
            );
            $resources['judgments'][] = $malformed['judgment_id'];
            self::assertSame('COMPLETED', $malformed['source']['status'] ?? null);
            self::assertSame([], $malformed['source']['judgmentRatings'][0]['ratings'] ?? null);
            self::assertSame(
                [['docId' => 'boots']],
                $malformed['source']['judgmentRatings'][0]['failures'] ?? null
            );

            $this->openSearchClient->index([
                'index' => $resources['index'],
                'id' => 'boots-two',
                'body' => ['name' => 'Second winter boots'],
                'refresh' => true,
            ]);
            $this->setStubMode('partial');
            $partial = $this->submitAndPollJudgment(
                $resources['models'][0],
                $resources['query_set'],
                $resources['configuration'],
                true,
                true,
                'partial-response',
                2
            );
            $resources['judgments'][] = $partial['judgment_id'];
            $partialRatings = $partial['source']['judgmentRatings'][0]['ratings'] ?? null;
            $partialFailures = $partial['source']['judgmentRatings'][0]['failures'] ?? null;
            self::assertIsArray($partialRatings);
            self::assertIsArray($partialFailures);
            self::assertCount(1, $partialRatings);
            self::assertCount(1, $partialFailures);
            $partialDocumentIds = [
                $partialRatings[0]['docId'] ?? null,
                $partialFailures[0]['docId'] ?? null,
            ];
            sort($partialDocumentIds);
            self::assertSame(['boots', 'boots-two'], $partialDocumentIds);
            self::assertSame(1, $partial['source']['metadata']['failedQueries'] ?? null);
        } finally {
            $this->setStubMode('success');
            $this->cleanup($resources);
        }
    }

    public function testReviewedRuntimeBoundsRemoteTimeoutAndKeepsDocumentVisible(): void
    {
        $resources = [
            'connector' => null,
            'model_group' => null,
            'models' => [],
            'index' => 'osrw-llm-timeout-' . bin2hex(random_bytes(6)),
            'query_set' => null,
            'configuration' => null,
            'judgments' => [],
        ];
        $this->configureFixtureConnectorAllowlist();
        $this->resetStub();

        try {
            $resources['connector'] = $this->createConnector(1, 0);
            $resources['model_group'] = $this->createModelGroup();
            $resources['models'][] = $this->registerDeployedModel(
                $resources['connector'],
                $resources['model_group'],
                'fixture-timeout-model'
            );
            $this->createCatalogFixture($resources['index'], 'Original winter boots');
            $resources['query_set'] = $this->createQuerySet();
            $resources['configuration'] = $this->createSearchConfiguration(
                $resources['index'],
                $resources['query_set']
            );
            $this->setStubMode('timeout');

            $startedAt = microtime(true);
            $result = $this->submitAndPollJudgment(
                $resources['models'][0],
                $resources['query_set'],
                $resources['configuration'],
                true,
                true,
                'remote-timeout'
            );
            $elapsedSeconds = microtime(true) - $startedAt;
            $resources['judgments'][] = $result['judgment_id'];

            self::assertSame('COMPLETED', $result['source']['status'] ?? null);
            self::assertSame([], $result['source']['judgmentRatings'][0]['ratings'] ?? null);
            self::assertSame(
                [['docId' => 'boots']],
                $result['source']['judgmentRatings'][0]['failures'] ?? null
            );
            self::assertLessThan(10.0, $elapsedSeconds);
            self::assertSame(1, $this->stubStats()['calls'] ?? null);
        } finally {
            $this->setStubMode('success');
            $this->cleanup($resources);
        }
    }

    public function testReviewedRuntimeLeavesInterruptedJudgmentProcessingAfterRestart(): void
    {
        $manifestPath = getenv('OSRW_LLM_RESTART_PROBE_MANIFEST');

        if ($manifestPath === false || $manifestPath === '') {
            self::markTestSkipped('Set OSRW_LLM_RESTART_PROBE_MANIFEST to run the orchestrated restart probe.');
        }

        $restartSignalPath = $manifestPath . '.restarted';
        $resources = [
            'connector' => null,
            'model_group' => null,
            'models' => [],
            'index' => 'osrw-llm-restart-' . bin2hex(random_bytes(6)),
            'query_set' => null,
            'configuration' => null,
            'judgments' => [],
        ];
        $this->configureFixtureConnectorAllowlist();
        $this->resetStub();

        try {
            $resources['connector'] = $this->createConnector(60, 0);
            $resources['model_group'] = $this->createModelGroup();
            $resources['models'][] = $this->registerDeployedModel(
                $resources['connector'],
                $resources['model_group'],
                'fixture-restart-model'
            );
            $this->createCatalogFixture($resources['index'], 'Original winter boots');
            $resources['query_set'] = $this->createQuerySet();
            $resources['configuration'] = $this->createSearchConfiguration(
                $resources['index'],
                $resources['query_set']
            );
            $this->setStubMode('restart');

            $response = $this->searchRelevanceClient->createJudgment([
                'name' => 'osrw-llm-restart-' . bin2hex(random_bytes(4)),
                'description' => 'Disposable LLM restart contract probe',
                'type' => 'LLM_JUDGMENT',
                'modelId' => $resources['models'][0],
                'querySetId' => $resources['query_set'],
                'searchConfigurationList' => [$resources['configuration']],
                'size' => 1,
                'tokenLimit' => 1000,
                'contextFields' => ['name'],
                'ignoreFailure' => true,
                'llmJudgmentRatingType' => 'SCORE0_1',
                'promptTemplate' => self::PROMPT,
                'overwriteCache' => true,
            ]);
            $judgmentId = $response['judgment_id'] ?? null;
            self::assertIsString($judgmentId);
            $resources['judgments'][] = $judgmentId;

            $manifest = json_encode(
                ['judgment_id' => $judgmentId, 'restart_signal' => $restartSignalPath],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            );
            self::assertNotFalse(file_put_contents($manifestPath, $manifest));
            $this->waitForRestartSignal($restartSignalPath);
            $this->waitForStubResponse();
            $source = $this->getJudgmentAfterRestart($judgmentId);

            self::assertSame(
                'PROCESSING',
                $source['status'] ?? null,
                'Search Relevance 3.8 restart behavior changed; review the local interrupted-run policy'
            );
            self::assertSame([], $source['judgmentRatings'] ?? null);
        } finally {
            $this->setStubMode('success');
            $this->cleanup($resources);

            if (is_file($manifestPath)) {
                unlink($manifestPath);
            }

            if (is_file($restartSignalPath)) {
                unlink($restartSignalPath);
            }
        }
    }

    private function configureFixtureConnectorAllowlist(): void
    {
        $this->openSearchClient->request('PUT', '/_cluster/settings', [
            'body' => [
                'persistent' => [
                    'plugins.ml_commons.connector.private_ip_enabled' => true,
                    'plugins.ml_commons.trusted_connector_endpoints_regex' => [
                        '^http://openai-stub:8000/.*$',
                    ],
                    'plugins.ml_commons.trusted_connector_private_endpoints_regex' => [
                        '^http://openai-stub:8000/.*$',
                    ],
                ],
            ],
        ]);
    }

    private function createConnector(int $readTimeoutSeconds = 30, int $maxRetryTimes = 1): string
    {
        $response = $this->openSearchClient->request('POST', '/_plugins/_ml/connectors/_create', [
            'body' => [
                'name' => 'OSRW deterministic LLM fixture',
                'description' => 'Disposable local connector for cache contract tests',
                'version' => 1,
                'protocol' => 'http',
                'parameters' => [
                    'endpoint' => 'openai-stub:8000',
                    'model' => 'osrw-deterministic',
                ],
                'credential' => ['fixture_token' => 'not-a-secret'],
                'client_config' => [
                    'read_timeout' => $readTimeoutSeconds,
                    'max_retry_times' => $maxRetryTimes,
                    'retry_backoff_policy' => 'constant',
                ],
                'actions' => [
                    [
                        'action_type' => 'predict',
                        'method' => 'POST',
                        'url' => 'http://${parameters.endpoint}/v1/chat/completions',
                        'headers' => ['Content-Type' => 'application/json'],
                        'request_body' => '{"model":"${parameters.model}",'
                            . '"messages":[{"role":"system","content":"${parameters.system_prompt}"},'
                            . '{"role":"user","content":"${parameters.user_prompt}"}]}',
                        'post_process_function' => 'def text = params.choices[0].message.content; '
                            . 'return \'{"name":"response","dataAsMap":{"response":"\' '
                            . '+ escape(text) + \'"}}\';',
                    ],
                ],
            ],
        ]);
        $connectorId = $response['connector_id'] ?? null;
        self::assertIsString($connectorId);

        return $connectorId;
    }

    private function createModelGroup(): string
    {
        $response = $this->openSearchClient->request('POST', '/_plugins/_ml/model_groups/_register', [
            'body' => [
                'name' => 'osrw-fixture-' . bin2hex(random_bytes(6)),
                'description' => 'Disposable local LLM judgment fixture',
            ],
        ]);
        $modelGroupId = $response['model_group_id'] ?? null;
        self::assertIsString($modelGroupId);

        return $modelGroupId;
    }

    private function registerDeployedModel(string $connectorId, string $modelGroupId, string $name): string
    {
        $response = $this->openSearchClient->request('POST', '/_plugins/_ml/models/_register?deploy=true', [
            'body' => [
                'name' => $name,
                'function_name' => 'remote',
                'model_group_id' => $modelGroupId,
                'description' => 'Disposable local LLM judgment model',
                'connector_id' => $connectorId,
            ],
        ]);
        $taskId = $response['task_id'] ?? null;
        self::assertIsString($taskId);
        $task = $this->pollMlTask($taskId);
        $modelId = $task['model_id'] ?? $response['model_id'] ?? null;
        self::assertIsString($modelId);

        return $modelId;
    }

    /**
     * @return array<string, mixed>
     */
    private function pollMlTask(string $taskId): array
    {
        $lastState = null;

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $task = $this->openSearchClient->request('GET', '/_plugins/_ml/tasks/' . rawurlencode($taskId));
            $lastState = $task['state'] ?? null;

            if ($lastState === 'COMPLETED') {
                return $task;
            }

            if (in_array($lastState, ['FAILED', 'COMPLETED_WITH_ERROR'], true)) {
                self::fail('ML model registration failed with state ' . $lastState);
            }

            usleep(100_000);
        }

        self::fail('ML model registration did not complete; last state was ' . (string)$lastState);
    }

    private function createCatalogFixture(string $indexName, string $name): void
    {
        $this->openSearchClient->indices()->create([
            'index' => $indexName,
            'body' => [
                'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
                'mappings' => ['properties' => ['name' => ['type' => 'text']]],
            ],
        ]);
        $this->openSearchClient->index([
            'index' => $indexName,
            'id' => 'boots',
            'body' => ['name' => $name],
            'refresh' => true,
        ]);
    }

    private function createQuerySet(): string
    {
        $response = $this->searchRelevanceClient->createQuerySet([
            'name' => 'osrw-llm-query-' . bin2hex(random_bytes(6)),
            'description' => 'Disposable LLM cache query fixture',
            'sampling' => 'manual',
            'querySetQueries' => [['queryText' => 'winter boots']],
        ]);
        $querySetId = $response['query_set_id'] ?? null;
        self::assertIsString($querySetId);

        return $querySetId;
    }

    private function createSearchConfiguration(string $indexName, string $querySetId): string
    {
        $response = $this->searchRelevanceClient->createSearchConfiguration([
            'name' => 'osrw-llm-config-' . bin2hex(random_bytes(6)),
            'description' => 'Disposable LLM cache search fixture for ' . $querySetId,
            'index' => $indexName,
            'query' => '{"query":{"match":{"name":"{{queryText}}"}}}',
            'searchPipeline' => '',
        ]);
        $configurationId = $response['search_configuration_id'] ?? null;
        self::assertIsString($configurationId);

        return $configurationId;
    }

    private function createAndPollJudgment(
        string $modelId,
        string $querySetId,
        string $configurationId,
        bool $overwriteCache,
        string $suffix
    ): string {
        $result = $this->submitAndPollJudgment(
            $modelId,
            $querySetId,
            $configurationId,
            $overwriteCache,
            false,
            $suffix
        );
        $source = $result['source'];

        self::assertSame('COMPLETED', $source['status'] ?? null);
        self::assertSame([], $source['judgmentRatings'][0]['failures'] ?? []);

        return $result['judgment_id'];
    }

    /**
     * @return array{judgment_id: string, source: array<string, mixed>}
     */
    private function submitAndPollJudgment(
        string $modelId,
        string $querySetId,
        string $configurationId,
        bool $overwriteCache,
        bool $ignoreFailure,
        string $suffix,
        int $size = 1
    ): array {
        $response = $this->searchRelevanceClient->createJudgment([
            'name' => 'osrw-llm-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'description' => 'Disposable LLM cache contract probe',
            'type' => 'LLM_JUDGMENT',
            'modelId' => $modelId,
            'querySetId' => $querySetId,
            'searchConfigurationList' => [$configurationId],
            'size' => $size,
            'tokenLimit' => 1000,
            'contextFields' => ['name'],
            'ignoreFailure' => $ignoreFailure,
            'llmJudgmentRatingType' => 'SCORE0_1',
            'promptTemplate' => self::PROMPT,
            'overwriteCache' => $overwriteCache,
        ]);
        $judgmentId = $response['judgment_id'] ?? null;
        self::assertIsString($judgmentId);
        $source = $this->pollJudgment($judgmentId);

        return [
            'judgment_id' => $judgmentId,
            'source' => $source,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pollJudgment(string $judgmentId): array
    {
        $lastState = null;

        for ($attempt = 0; $attempt < 200; $attempt++) {
            $response = $this->searchRelevanceClient->getJudgment($judgmentId);
            $source = $response['hits']['hits'][0]['_source'] ?? null;

            if (is_array($source)) {
                $lastState = $source['status'] ?? null;

                if (in_array($lastState, ['COMPLETED', 'ERROR', 'TIMEOUT'], true)) {
                    return $source;
                }
            }

            usleep(100_000);
        }

        self::fail('LLM judgment did not complete; last state was ' . (string)$lastState);
    }

    private function waitForRestartSignal(string $restartSignalPath): void
    {
        for ($attempt = 0; $attempt < 600; $attempt++) {
            if (is_file($restartSignalPath)) {
                return;
            }

            usleep(100_000);
        }

        self::fail('Restart probe did not receive the external restart signal');
    }

    /**
     * @return array<string, mixed>
     */
    private function waitForStubResponse(): void
    {
        for ($attempt = 0; $attempt < 300; $attempt++) {
            if (($this->stubStats()['responses'] ?? null) === 1) {
                return;
            }

            usleep(100_000);
        }

        self::fail('Held model response did not finish after the OpenSearch restart');
    }

    /**
     * @return array<string, mixed>
     */
    private function getJudgmentAfterRestart(string $judgmentId): array
    {
        for ($attempt = 0; $attempt < 300; $attempt++) {
            try {
                $response = $this->searchRelevanceClient->getJudgment($judgmentId);
            } catch (SearchRelevanceTransportException $exception) {
                if (!$exception->isRetryable()) {
                    throw $exception;
                }

                usleep(100_000);
                continue;
            }

            $source = $response['hits']['hits'][0]['_source'] ?? null;

            if (is_array($source)) {
                return $source;
            }

            usleep(100_000);
        }

        self::fail('Restarted LLM judgment could not be read after OpenSearch recovered');
    }

    private function resetStub(): void
    {
        $this->stubRequest('/__control__/reset', 'POST');
    }

    private function setStubMode(string $mode): void
    {
        $this->stubRequest('/__control__/mode/' . rawurlencode($mode), 'POST');
    }

    /**
     * @return array<string, mixed>
     */
    private function stubStats(): array
    {
        return $this->stubRequest('/__control__/stats', 'GET');
    }

    /**
     * @return array<string, mixed>
     */
    private function stubRequest(string $path, string $method): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $response = file_get_contents($this->stubUrl . $path, false, $context);

        if ($response === false) {
            throw new RuntimeException('OpenAI-compatible fixture request failed');
        }

        $decoded = json_decode($response, true, flags: JSON_THROW_ON_ERROR);

        if (!is_array($decoded)) {
            throw new RuntimeException('OpenAI-compatible fixture returned an invalid response');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $resources
     */
    private function cleanup(array $resources): void
    {
        foreach (array_reverse($resources['judgments']) as $judgmentId) {
            $deleted = $this->searchRelevanceClient->deleteJudgment($judgmentId);
            self::assertSame('deleted', $deleted['result'] ?? null);
        }

        if (is_string($resources['configuration'])) {
            $deleted = $this->searchRelevanceClient->deleteSearchConfiguration($resources['configuration']);
            self::assertSame('deleted', $deleted['result'] ?? null);
        }

        if (is_string($resources['query_set'])) {
            $deleted = $this->searchRelevanceClient->deleteQuerySet($resources['query_set']);
            self::assertSame('deleted', $deleted['result'] ?? null);
        }

        if (is_string($resources['index']) && $this->openSearchClient->indices()->exists([
            'index' => $resources['index'],
        ])) {
            $this->openSearchClient->indices()->delete(['index' => $resources['index']]);
            self::assertFalse($this->openSearchClient->indices()->exists([
                'index' => $resources['index'],
            ]));
        }

        foreach (array_reverse($resources['models']) as $modelId) {
            $this->openSearchClient->request('POST', '/_plugins/_ml/models/' . rawurlencode($modelId) . '/_undeploy');
            $this->openSearchClient->request('DELETE', '/_plugins/_ml/models/' . rawurlencode($modelId));
        }

        foreach ($resources['models'] as $modelId) {
            $this->assertMlResourceAbsent('models', $modelId);
        }

        if (is_string($resources['model_group'])) {
            $this->openSearchClient->request(
                'DELETE',
                '/_plugins/_ml/model_groups/' . rawurlencode($resources['model_group'])
            );
            $this->assertMlResourceAbsent('model_groups', $resources['model_group']);
        }

        if (is_string($resources['connector'])) {
            $this->openSearchClient->request(
                'DELETE',
                '/_plugins/_ml/connectors/' . rawurlencode($resources['connector'])
            );
            $this->assertMlResourceAbsent('connectors', $resources['connector']);
        }
    }

    private function assertMlResourceAbsent(string $resourcePath, string $resourceId): void
    {
        $response = $this->openSearchClient->request(
            'POST',
            '/_plugins/_ml/' . $resourcePath . '/_search',
            [
                'body' => [
                    'query' => [
                        'ids' => ['values' => [$resourceId]],
                    ],
                ],
            ]
        );

        self::assertSame(0, $response['hits']['total']['value'] ?? null);
    }
}
