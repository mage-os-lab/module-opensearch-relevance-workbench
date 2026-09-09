<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\JudgmentCacheIdentity;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\JudgmentCacheIdentityFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunEnvelopeFactory;
use PHPUnit\Framework\TestCase;

class LlmRunEnvelopeFactoryTest extends TestCase
{
    public function testFreezesTheExactDisclosureAndWorstCaseEnvelope(): void
    {
        $envelope = (new LlmRunEnvelopeFactory(new CanonicalJson()))->create(
            [
                'model-a' => [
                    'display_name' => 'Reviewed judge',
                    'provider' => 'PRIVATE_STUB',
                    'price_per_million_tokens' => 2.0,
                    'pricing_source' => 'Private lab estimate',
                    'pricing_checked_at' => '2026-08-29T12:00:00+00:00',
                ],
            ],
            $this->cacheIdentity(),
            'model-a',
            'Rate each product in {{hits}} for {{queryText}} relevance.',
            ['sku', 'name'],
            20,
            5,
            2,
            1000,
            2,
            true
        );

        self::assertSame('model-a', $envelope->getModelId());
        self::assertSame(['name', 'sku'], $envelope->getContextFields());
        self::assertSame(20, $envelope->getMinimumCallCount());
        self::assertSame(200, $envelope->getMaximumCallCount());
        self::assertSame(600, $envelope->getMaximumRequestCountWithRetries());
        self::assertSame(600000, $envelope->getMaximumTokenCount());
        self::assertSame(1.2, $envelope->getMaximumSpend());
        self::assertTrue($envelope->shouldOverwriteCache());
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $envelope->getEnvelopeHash());
    }

    public function testRejectsAModelOutsideTheExplicitAllowlist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('allowlisted');

        (new LlmRunEnvelopeFactory(new CanonicalJson()))->create(
            [],
            $this->cacheIdentity(),
            'model-a',
            'Rate {{hits}}.',
            ['name'],
            20,
            5,
            2,
            1000,
            0,
            true
        );
    }

    public function testRejectsPromptWithoutTheRequiredResultsPlaceholder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('{{hits}} or {{results}}');

        (new LlmRunEnvelopeFactory(new CanonicalJson()))->create(
            ['model-a' => ['display_name' => 'Judge', 'provider' => 'PRIVATE_STUB']],
            $this->cacheIdentity(),
            'model-a',
            'Rate these products.',
            ['name'],
            20,
            5,
            2,
            1000,
            0,
            true
        );
    }

    public function testRejectsPromptWithoutTheRequiredQueryPlaceholder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('{{queryText}} or {{searchText}}');

        (new LlmRunEnvelopeFactory(new CanonicalJson()))->create(
            ['model-a' => ['display_name' => 'Judge', 'provider' => 'PRIVATE_STUB']],
            $this->cacheIdentity(['prompt' => 'Rate each product in {{hits}}.']),
            'model-a',
            'Rate each product in {{hits}}.',
            ['name', 'sku'],
            20,
            5,
            2,
            1000,
            0,
            true
        );
    }

    public function testRejectsAnUnapprovedDisclosureField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('context field');

        (new LlmRunEnvelopeFactory(new CanonicalJson()))->create(
            ['model-a' => ['display_name' => 'Judge', 'provider' => 'PRIVATE_STUB']],
            $this->cacheIdentity(['contextFields' => ['customer_email']]),
            'model-a',
            'Rate {{hits}} for {{queryText}}.',
            ['customer_email'],
            20,
            5,
            2,
            1000,
            0,
            true
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function cacheIdentity(array $changes = []): JudgmentCacheIdentity
    {
        $values = array_replace([
            'modelId' => 'model-a',
            'prompt' => 'Rate each product in {{hits}} for {{queryText}} relevance.',
            'contextFields' => ['sku', 'name'],
        ], $changes);

        return (new JudgmentCacheIdentityFactory(new CanonicalJson()))->create(
            $values['modelId'],
            $values['prompt'],
            'SCORE0_1',
            $values['contextFields'],
            [['id' => 'doc-a', 'name' => 'Boots', 'sku' => 'BOOT-1']],
            str_repeat('a', 64),
            str_repeat('b', 64),
            str_repeat('c', 64)
        );
    }
}
