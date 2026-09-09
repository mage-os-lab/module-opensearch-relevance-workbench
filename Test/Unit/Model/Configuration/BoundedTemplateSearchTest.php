<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Configuration;

use MageOS\OpenSearchRelevanceWorkbench\Model\Baseline\BaselineTemplate;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\BoundedTemplateSearch;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\ConfiguredOpenSearchClientProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class BoundedTemplateSearchTest extends TestCase
{
    public function testTimedOutSearchIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->search(['timed_out' => true, '_shards' => ['total' => 2, 'successful' => 2, 'failed' => 0]]);
    }

    public function testFailedShardSearchIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->search(['timed_out' => false, '_shards' => ['total' => 2, 'successful' => 1, 'failed' => 1]]);
    }

    public function testHealthySearchControl(): void
    {
        self::assertCount(1, $this->search(['timed_out' => false, '_shards' => ['total' => 2, 'successful' => 2, 'failed' => 0]])['hits']);
    }

    private function search(array $status): array
    {
        $client = $this->createStub(\OpenSearch\Client::class);
        $client->method('search')->willReturn($status + [
            'hits' => ['total' => ['value' => 1, 'relation' => 'eq'], 'hits' => [['_id' => '1', '_score' => 1.0]]],
        ]);
        $provider = $this->createStub(ConfiguredOpenSearchClientProvider::class);
        $provider->method('get')->willReturn($client);
        $template = new BaselineTemplate(['body' => ['size' => 10, 'query' => ['match' => ['name' => '{{queryText}}']]]], ['/body/query/match/name'], str_repeat('a', 64));
        return (new BoundedTemplateSearch($provider, new CanonicalJson()))->execute($template, 'boots', 'review-products', 10);
    }

    public function testMissingCompletionStatusIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->search([]);
    }
}
