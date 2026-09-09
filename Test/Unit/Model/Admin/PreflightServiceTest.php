<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Admin;

use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\PreflightService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRuntimeSettings;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\CapabilityDetector;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\ConfiguredOpenSearchClientProvider;
use OpenSearch\Client;
use OpenSearch\Namespaces\CatNamespace;
use PHPUnit\Framework\TestCase;

class PreflightServiceTest extends TestCase
{
    public function testReportsHybridNativeCandidateEvaluationScope(): void
    {
        $cat = $this->createStub(CatNamespace::class);
        $cat->method('plugins')->willReturn([
            ['component' => 'opensearch-ml', 'version' => '3.8.0.0'],
            ['component' => 'opensearch-search-relevance', 'version' => '3.8.0.0'],
        ]);
        $client = $this->createStub(Client::class);
        $client->method('info')->willReturn(['version' => ['number' => '3.8.0']]);
        $client->method('cat')->willReturn($cat);
        $clientProvider = $this->createStub(ConfiguredOpenSearchClientProvider::class);
        $clientProvider
            ->method('getCurrentEngine')
            ->willReturn(ConfiguredOpenSearchClientProvider::HYBRID_ENGINE);
        $clientProvider->method('get')->willReturn($client);
        $searchRelevanceClient = $this->createStub(SearchRelevanceClientInterface::class);
        $searchRelevanceClient->method('stats')->willReturn(['status' => 'available']);
        $settings = $this->createStub(LlmRuntimeSettings::class);
        $settings->method('isEnabled')->willReturn(true);
        $settings->method('getAllowlistedModels')->willReturn([
            'model-id' => ['display_name' => 'Fixture', 'provider_label' => 'Fixture'],
        ]);

        $result = (new PreflightService(
            $clientProvider,
            $searchRelevanceClient,
            new CapabilityDetector(),
            $settings
        ))->run();

        self::assertSame(ConfiguredOpenSearchClientProvider::HYBRID_ENGINE, $result['search_engine']);
        self::assertSame('HYBRID_NATIVE_CANDIDATE', $result['evaluation_scope']);
        self::assertTrue($result['human_workflow_ready']);
        self::assertTrue($result['llm_workflow_ready']);
        self::assertContains('HYBRID_NATIVE_CANDIDATE_SCOPE', $result['reason_codes']);
        self::assertContains('LLM_RUNTIME_REVIEWED_LAB_ONLY', $result['reason_codes']);
    }
}
