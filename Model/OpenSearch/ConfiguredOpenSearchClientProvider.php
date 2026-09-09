<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch;

use LogicException;
use Magento\AdvancedSearch\Model\Client\ClientResolver;
use Magento\OpenSearch\Model\SearchClient as MageOsSearchClient;
use OpenSearch\Client;

class ConfiguredOpenSearchClientProvider
{
    public const STOCK_ENGINE = 'opensearch';
    public const HYBRID_ENGINE = 'mageos_opensearch_hybrid';

    private const SUPPORTED_ENGINES = [
        self::STOCK_ENGINE,
        self::HYBRID_ENGINE,
    ];

    private ?Client $client = null;

    public function __construct(
        private readonly ClientResolver $clientResolver
    ) {
    }

    public function get(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $configuredClient = $this->clientResolver->create($this->getCurrentEngine());

        if (!$configuredClient instanceof MageOsSearchClient) {
            throw new LogicException('Configured search engine client is not the MageOS OpenSearch client');
        }

        $this->client = $configuredClient->getOpenSearchClient();

        return $this->client;
    }

    public function getCurrentEngine(): string
    {
        $engine = $this->clientResolver->getCurrentEngine();

        if (!in_array($engine, self::SUPPORTED_ENGINES, true)) {
            throw new LogicException('The selected MageOS search engine is not supported');
        }

        return $engine;
    }

    public function reset(): void
    {
        $this->client = null;
    }
}
