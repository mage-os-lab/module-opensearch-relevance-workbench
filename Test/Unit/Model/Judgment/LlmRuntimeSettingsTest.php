<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRuntimeSettings;
use PHPUnit\Framework\TestCase;

class LlmRuntimeSettingsTest extends TestCase
{
    public function testReturnsOnlyReviewedNonSecretRuntimeConfiguration(): void
    {
        $values = [
            'osrw/llm/enabled' => '1',
            'osrw/llm/allowlisted_models' => "model-a|Private judge|PRIVATE_STUB\nmodel-b|Backup judge|PRIVATE_LAB",
            'osrw/llm/prompt' => 'Rate {{hits}}.',
            'osrw/llm/context_fields' => 'sku,name,sku',
            'osrw/llm/token_limit' => '1000',
            'osrw/llm/maximum_retries' => '1',
            'osrw/llm/processing_timeout_minutes' => '15',
        ];
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => $values[$path] ?? null
        );
        $settings = new LlmRuntimeSettings($scopeConfig);

        self::assertTrue($settings->isEnabled());
        self::assertSame(['model-a', 'model-b'], array_keys($settings->getAllowlistedModels()));
        self::assertSame('Private judge', $settings->getAllowlistedModels()['model-a']['display_name']);
        self::assertSame(['name', 'sku'], $settings->getContextFields());
        self::assertSame('Rate {{hits}}.', $settings->getPrompt());
        self::assertSame(1000, $settings->getTokenLimit());
        self::assertSame(1, $settings->getMaximumRetries());
        self::assertSame(15, $settings->getProcessingTimeoutMinutes());
    }
}
