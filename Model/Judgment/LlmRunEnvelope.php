<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class LlmRunEnvelope
{
    /**
     * @param array<string, float|string> $modelMetadata
     * @param list<string> $contextFields
     */
    public function __construct(
        private readonly string $modelId,
        private readonly array $modelMetadata,
        private readonly string $prompt,
        private readonly string $promptHash,
        private readonly array $contextFields,
        private readonly int $queryCount,
        private readonly int $resultDepth,
        private readonly int $configurationCount,
        private readonly int $tokenLimit,
        private readonly int $maximumRetries,
        private readonly bool $overwriteCache,
        private readonly string $cacheIdentityHash,
        private readonly int $minimumCallCount,
        private readonly int $maximumCallCount,
        private readonly int $maximumRequestCountWithRetries,
        private readonly int $maximumTokenCount,
        private readonly ?float $maximumSpend,
        private readonly string $envelopeHash
    ) {
    }

    public function getModelId(): string
    {
        return $this->modelId;
    }

    /**
     * @return array<string, float|string>
     */
    public function getModelMetadata(): array
    {
        return $this->modelMetadata;
    }

    public function getPrompt(): string
    {
        return $this->prompt;
    }

    public function getPromptHash(): string
    {
        return $this->promptHash;
    }

    /**
     * @return list<string>
     */
    public function getContextFields(): array
    {
        return $this->contextFields;
    }

    public function getQueryCount(): int
    {
        return $this->queryCount;
    }

    public function getResultDepth(): int
    {
        return $this->resultDepth;
    }

    public function getConfigurationCount(): int
    {
        return $this->configurationCount;
    }

    public function getTokenLimit(): int
    {
        return $this->tokenLimit;
    }

    public function getMaximumRetries(): int
    {
        return $this->maximumRetries;
    }

    public function shouldOverwriteCache(): bool
    {
        return $this->overwriteCache;
    }

    public function getCacheIdentityHash(): string
    {
        return $this->cacheIdentityHash;
    }

    public function getMinimumCallCount(): int
    {
        return $this->minimumCallCount;
    }

    public function getMaximumCallCount(): int
    {
        return $this->maximumCallCount;
    }

    public function getMaximumRequestCountWithRetries(): int
    {
        return $this->maximumRequestCountWithRetries;
    }

    public function getMaximumTokenCount(): int
    {
        return $this->maximumTokenCount;
    }

    public function getMaximumSpend(): ?float
    {
        return $this->maximumSpend;
    }

    public function getEnvelopeHash(): string
    {
        return $this->envelopeHash;
    }
}
