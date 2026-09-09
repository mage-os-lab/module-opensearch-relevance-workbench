<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Admin;

use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\CapabilityDetector;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\ConfiguredOpenSearchClientProvider;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRuntimeSettings;

class PreflightService
{
    public function __construct(
        private readonly ConfiguredOpenSearchClientProvider $clientProvider,
        private readonly SearchRelevanceClientInterface $searchRelevanceClient,
        private readonly CapabilityDetector $capabilityDetector,
        private readonly LlmRuntimeSettings $llmRuntimeSettings
    ) {
    }

    /**
     * @return array<string, bool|string|list<string>|array<string, string>>
     */
    public function run(): array
    {
        $searchEngine = $this->clientProvider->getCurrentEngine();
        $client = $this->clientProvider->get();
        $clusterInfo = $client->info();
        $plugins = $client->cat()->plugins(['format' => 'json']);
        $pluginVersions = [];

        foreach ($plugins as $plugin) {
            $component = $plugin['component'] ?? null;
            $version = $plugin['version'] ?? null;

            if (is_string($component) && is_string($version)) {
                $pluginVersions[$component] = $version;
            }
        }

        ksort($pluginVersions, SORT_STRING);
        $stats = $this->searchRelevanceClient->stats();
        $report = $this->capabilityDetector->detect(
            (string)($clusterInfo['version']['number'] ?? ''),
            array_keys($pluginVersions),
            $stats !== []
        );
        $reasonCodes = $report->getReasonCodes();

        $llmConfigured = $this->llmRuntimeSettings->isEnabled()
            && $this->llmRuntimeSettings->getAllowlistedModels() !== [];

        if ($report->isLlmReady() && $llmConfigured) {
            $reasonCodes[] = 'LLM_RUNTIME_REVIEWED_LAB_ONLY';
        } elseif ($report->isLlmReady()) {
            $reasonCodes[] = 'LLM_RUNTIME_CONFIGURATION_REQUIRED';
        }

        $evaluationScope = 'STOCK_OPENSEARCH_QUERY';

        if ($searchEngine === ConfiguredOpenSearchClientProvider::HYBRID_ENGINE) {
            $evaluationScope = 'HYBRID_NATIVE_CANDIDATE';
            $reasonCodes[] = 'HYBRID_NATIVE_CANDIDATE_SCOPE';
        }

        return [
            'search_engine' => $searchEngine,
            'evaluation_scope' => $evaluationScope,
            'opensearch_version' => (string)($clusterInfo['version']['number'] ?? 'unknown'),
            'plugin_versions' => $pluginVersions,
            'human_workflow_ready' => $report->isCoreReady(),
            'llm_workflow_ready' => $report->isLlmReady() && $llmConfigured,
            'reason_codes' => $reasonCodes,
        ];
    }
}
