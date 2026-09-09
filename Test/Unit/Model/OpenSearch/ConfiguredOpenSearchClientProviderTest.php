<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\OpenSearch;

use LogicException;
use Magento\AdvancedSearch\Model\Client\ClientInterface;
use Magento\AdvancedSearch\Model\Client\ClientResolver;
use Magento\OpenSearch\Model\SearchClient as MageOsSearchClient;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\ConfiguredOpenSearchClientProvider;
use OpenSearch\Client;
use PHPUnit\Framework\TestCase;

class ConfiguredOpenSearchClientProviderTest extends TestCase
{
    public function testResolvesConfiguredStockOpenSearchClient(): void
    {
        $openSearchClient = $this->createStub(Client::class);
        $mageOsSearchClient = $this->createStub(MageOsSearchClient::class);
        $mageOsSearchClient
            ->method('getOpenSearchClient')
            ->willReturn($openSearchClient);
        $clientResolver = $this->createMock(ClientResolver::class);
        $clientResolver
            ->method('getCurrentEngine')
            ->willReturn(ConfiguredOpenSearchClientProvider::STOCK_ENGINE);
        $clientResolver
            ->expects($this->once())
            ->method('create')
            ->with(ConfiguredOpenSearchClientProvider::STOCK_ENGINE)
            ->willReturn($mageOsSearchClient);

        $provider = new ConfiguredOpenSearchClientProvider($clientResolver);

        self::assertSame($openSearchClient, $provider->get());
        self::assertSame($openSearchClient, $provider->get());
    }

    public function testResolvesConfiguredHybridOpenSearchClient(): void
    {
        $openSearchClient = $this->createStub(Client::class);
        $mageOsSearchClient = $this->createStub(MageOsSearchClient::class);
        $mageOsSearchClient
            ->method('getOpenSearchClient')
            ->willReturn($openSearchClient);
        $clientResolver = $this->createMock(ClientResolver::class);
        $clientResolver
            ->method('getCurrentEngine')
            ->willReturn(ConfiguredOpenSearchClientProvider::HYBRID_ENGINE);
        $clientResolver
            ->expects($this->once())
            ->method('create')
            ->with(ConfiguredOpenSearchClientProvider::HYBRID_ENGINE)
            ->willReturn($mageOsSearchClient);

        $provider = new ConfiguredOpenSearchClientProvider($clientResolver);

        self::assertSame($openSearchClient, $provider->get());
        self::assertSame($openSearchClient, $provider->get());
    }

    public function testRejectsUnexpectedClientImplementation(): void
    {
        $clientResolver = $this->createStub(ClientResolver::class);
        $clientResolver
            ->method('getCurrentEngine')
            ->willReturn(ConfiguredOpenSearchClientProvider::STOCK_ENGINE);
        $clientResolver
            ->method('create')
            ->willReturn($this->createStub(ClientInterface::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Configured search engine client is not the MageOS OpenSearch client');

        (new ConfiguredOpenSearchClientProvider($clientResolver))->get();
    }

    public function testRejectsUnsupportedSelectedSearchEngine(): void
    {
        $clientResolver = $this->createMock(ClientResolver::class);
        $clientResolver
            ->expects($this->once())
            ->method('getCurrentEngine')
            ->willReturn('third_party_engine');
        $clientResolver
            ->expects($this->never())
            ->method('create');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The selected MageOS search engine is not supported');

        (new ConfiguredOpenSearchClientProvider($clientResolver))->get();
    }
}
