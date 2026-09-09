<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\SecurityIntegration\OpenSearch;

use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\ConfiguredOpenSearchClientProvider;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\SearchRelevanceClient;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\SearchRelevanceRequestFactory;
use OpenSearch\Client;
use OpenSearch\ClientBuilder;
use OpenSearch\Exception\ForbiddenHttpException;
use PHPUnit\Framework\TestCase;

class LlmJudgmentPermissionsTest extends TestCase
{
    private const ROLE_NAME = 'osrw_llm_integration_role';
    private const USERNAME = 'osrw_llm_integration_user';
    private const DEFAULT_ADMIN_PASSWORD = 'Kite7!River9@Quartz3#Plum';
    private const DEFAULT_USER_PASSWORD = 'Cedar4!Orbit8@Lake6#Mint';
    private const PROMPT = 'SearchText: {{searchText}}; Hits: {{hits}}';

    private Client $adminClient;
    private Client $restrictedClient;
    private SearchRelevanceClient $restrictedSearchRelevanceClient;

    protected function setUp(): void
    {
        if (getenv('OSRW_ENABLE_LLM_SECURITY_PROBE') !== '1') {
            self::markTestSkipped('Set OSRW_ENABLE_LLM_SECURITY_PROBE=1 to run the LLM security probe.');
        }

        $url = getenv('OSRW_SECURITY_URL');

        if ($url === false || $url === '') {
            self::markTestSkipped('Set OSRW_SECURITY_URL to run OpenSearch security integration tests.');
        }

        $adminPassword = getenv('OSRW_SECURITY_ADMIN_PASSWORD') ?: self::DEFAULT_ADMIN_PASSWORD;
        $userPassword = getenv('OSRW_SECURITY_USER_PASSWORD') ?: self::DEFAULT_USER_PASSWORD;
        $this->adminClient = $this->buildClient($url, 'admin', $adminPassword);
        $this->configureConnectorAllowlist();
        $this->configureRestrictedUser($userPassword);
        $this->restrictedClient = $this->buildClient($url, self::USERNAME, $userPassword);

        $clientProvider = $this->createStub(ConfiguredOpenSearchClientProvider::class);
        $clientProvider
            ->method('get')
            ->willReturn($this->restrictedClient);
        $this->restrictedSearchRelevanceClient = new SearchRelevanceClient(
            $clientProvider,
            new SearchRelevanceRequestFactory()
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->adminClient)) {
            return;
        }

        $this->adminClient->request(
            'DELETE',
            '/_plugins/_security/api/rolesmapping/' . self::ROLE_NAME
        );
        $this->adminClient->request(
            'DELETE',
            '/_plugins/_security/api/internalusers/' . self::USERNAME
        );
        $this->adminClient->request(
            'DELETE',
            '/_plugins/_security/api/roles/' . self::ROLE_NAME
        );
    }

    public function testRestrictedRoleCanRunLlmJudgmentWithoutBroaderReadAccess(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $indexName = 'osrw-security-llm-' . $suffix;
        $connectorId = null;
        $modelGroupId = null;
        $modelId = null;
        $querySetId = null;
        $configurationId = null;
        $judgmentId = null;

        try {
            $connectorId = $this->createConnector();
            $modelGroupId = $this->createModelGroup();
            $modelId = $this->registerDeployedModel($connectorId, $modelGroupId);
            $this->createCatalogFixture($indexName);

            $querySet = $this->restrictedSearchRelevanceClient->createQuerySet([
                'name' => 'osrw-sec-llm-query-' . $suffix,
                'description' => 'Disposable restricted LLM query fixture',
                'sampling' => 'manual',
                'querySetQueries' => [['queryText' => 'winter boots']],
            ]);
            $querySetId = $querySet['query_set_id'] ?? null;
            self::assertIsString($querySetId);

            $configuration = $this->restrictedSearchRelevanceClient->createSearchConfiguration([
                'name' => 'osrw-sec-llm-config-' . $suffix,
                'description' => 'Disposable restricted LLM configuration fixture',
                'index' => $indexName,
                'query' => '{"query":{"match":{"name":"{{queryText}}"}}}',
                'searchPipeline' => '',
            ]);
            $configurationId = $configuration['search_configuration_id'] ?? null;
            self::assertIsString($configurationId);

            $judgment = $this->restrictedSearchRelevanceClient->createJudgment([
                'name' => 'osrw-sec-llm-rating-' . $suffix,
                'description' => 'Disposable restricted LLM judgment fixture',
                'type' => 'LLM_JUDGMENT',
                'modelId' => $modelId,
                'querySetId' => $querySetId,
                'searchConfigurationList' => [$configurationId],
                'size' => 1,
                'tokenLimit' => 1000,
                'contextFields' => ['name'],
                'ignoreFailure' => false,
                'llmJudgmentRatingType' => 'SCORE0_1',
                'promptTemplate' => self::PROMPT,
                'overwriteCache' => true,
            ]);
            $judgmentId = $judgment['judgment_id'] ?? null;
            self::assertIsString($judgmentId);
            $source = $this->pollJudgment($judgmentId);

            self::assertSame('COMPLETED', $source['status'] ?? null);
            self::assertCount(1, $source['judgmentRatings'][0]['ratings'] ?? []);
            self::assertSame([], $source['judgmentRatings'][0]['failures'] ?? []);
            $this->assertForbidden(fn (): array => $this->restrictedClient->request('GET', '/_cluster/settings'));
            $this->assertForbidden(fn (): array => $this->restrictedClient->search([
                'index' => $indexName,
                'body' => ['query' => ['match_all' => new \stdClass()]],
            ]));
        } finally {
            if (is_string($judgmentId)) {
                $this->restrictedSearchRelevanceClient->deleteJudgment($judgmentId);
            }
            if (is_string($configurationId)) {
                $this->restrictedSearchRelevanceClient->deleteSearchConfiguration($configurationId);
            }
            if (is_string($querySetId)) {
                $this->restrictedSearchRelevanceClient->deleteQuerySet($querySetId);
            }
            if ($this->adminClient->indices()->exists(['index' => $indexName])) {
                $this->adminClient->indices()->delete(['index' => $indexName]);
            }
            if (is_string($modelId)) {
                $this->adminClient->request(
                    'POST',
                    '/_plugins/_ml/models/' . rawurlencode($modelId) . '/_undeploy'
                );
                $this->adminClient->request('DELETE', '/_plugins/_ml/models/' . rawurlencode($modelId));
            }
            if (is_string($modelGroupId)) {
                $this->adminClient->request(
                    'DELETE',
                    '/_plugins/_ml/model_groups/' . rawurlencode($modelGroupId)
                );
            }
            if (is_string($connectorId)) {
                $this->adminClient->request(
                    'DELETE',
                    '/_plugins/_ml/connectors/' . rawurlencode($connectorId)
                );
            }
        }
    }

    private function configureConnectorAllowlist(): void
    {
        $this->adminClient->request('PUT', '/_cluster/settings', [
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

    private function configureRestrictedUser(string $password): void
    {
        $this->adminClient->request(
            'PUT',
            '/_plugins/_security/api/roles/' . self::ROLE_NAME,
            [
                'body' => [
                    'cluster_permissions' => [
                        'cluster:admin/opensearch/search_relevance/queryset/put',
                        'cluster:admin/opensearch/search_relevance/queryset/get',
                        'cluster:admin/opensearch/search_relevance/queryset/delete',
                        'cluster:admin/opensearch/search_relevance/search_configuration/create',
                        'cluster:admin/opensearch/search_relevance/search_configuration/get',
                        'cluster:admin/opensearch/search_relevance/search_configuration/delete',
                        'cluster:admin/opensearch/search_relevance/judgment/create',
                        'cluster:admin/opensearch/search_relevance/judgment/get',
                        'cluster:admin/opensearch/search_relevance/judgment/delete',
                    ],
                    'index_permissions' => [
                        [
                            'index_patterns' => ['osrw-security-llm-*'],
                            'allowed_actions' => [
                                'indices:admin/aliases/get',
                                'indices:admin/mappings/get',
                                'indices:monitor/settings/get',
                                'indices:monitor/stats',
                            ],
                        ],
                    ],
                    'tenant_permissions' => [],
                ],
            ]
        );
        $this->adminClient->request(
            'PUT',
            '/_plugins/_security/api/internalusers/' . self::USERNAME,
            [
                'body' => [
                    'password' => $password,
                    'backend_roles' => [],
                    'attributes' => new \stdClass(),
                ],
            ]
        );
        $this->adminClient->request(
            'PUT',
            '/_plugins/_security/api/rolesmapping/' . self::ROLE_NAME,
            [
                'body' => [
                    'backend_roles' => [],
                    'hosts' => [],
                    'users' => [self::USERNAME],
                ],
            ]
        );
    }

    private function createConnector(): string
    {
        $response = $this->adminClient->request('POST', '/_plugins/_ml/connectors/_create', [
            'body' => [
                'name' => 'OSRW restricted-role LLM fixture',
                'description' => 'Administrator-provisioned disposable connector',
                'version' => 1,
                'protocol' => 'http',
                'parameters' => [
                    'endpoint' => 'openai-stub:8000',
                    'model' => 'osrw-deterministic',
                ],
                'credential' => ['fixture_token' => 'not-a-secret'],
                'client_config' => [
                    'read_timeout' => 30,
                    'max_retry_times' => 0,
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
        $response = $this->adminClient->request('POST', '/_plugins/_ml/model_groups/_register', [
            'body' => [
                'name' => 'osrw-sec-llm-' . bin2hex(random_bytes(6)),
                'description' => 'Disposable restricted-role LLM model group',
            ],
        ]);
        $modelGroupId = $response['model_group_id'] ?? null;
        self::assertIsString($modelGroupId);

        return $modelGroupId;
    }

    private function registerDeployedModel(string $connectorId, string $modelGroupId): string
    {
        $response = $this->adminClient->request('POST', '/_plugins/_ml/models/_register?deploy=true', [
            'body' => [
                'name' => 'osrw-sec-llm-model-' . bin2hex(random_bytes(6)),
                'function_name' => 'remote',
                'model_group_id' => $modelGroupId,
                'description' => 'Disposable restricted-role LLM model',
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
            $task = $this->adminClient->request('GET', '/_plugins/_ml/tasks/' . rawurlencode($taskId));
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

    private function createCatalogFixture(string $indexName): void
    {
        $this->adminClient->indices()->create([
            'index' => $indexName,
            'body' => [
                'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
                'mappings' => ['properties' => ['name' => ['type' => 'text']]],
            ],
        ]);
        $this->adminClient->index([
            'index' => $indexName,
            'id' => 'boots',
            'body' => ['name' => 'Winter hiking boots'],
            'refresh' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function pollJudgment(string $judgmentId): array
    {
        $lastStatus = null;

        for ($attempt = 0; $attempt < 200; $attempt++) {
            $response = $this->restrictedSearchRelevanceClient->getJudgment($judgmentId);
            $source = $response['hits']['hits'][0]['_source'] ?? null;

            if (is_array($source)) {
                $lastStatus = $source['status'] ?? null;

                if (in_array($lastStatus, ['COMPLETED', 'ERROR', 'TIMEOUT'], true)) {
                    return $source;
                }
            }

            usleep(100_000);
        }

        self::fail('LLM judgment did not complete; last status was ' . (string)$lastStatus);
    }

    /**
     * @param callable(): array<string, mixed> $operation
     */
    private function assertForbidden(callable $operation): void
    {
        try {
            $operation();
            self::fail('Restricted LLM role unexpectedly completed a forbidden read');
        } catch (ForbiddenHttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
    }

    private function buildClient(string $url, string $username, string $password): Client
    {
        return ClientBuilder::create()
            ->setHosts([$url])
            ->setBasicAuthentication($username, $password)
            ->setSSLVerification(false)
            ->build();
    }
}
