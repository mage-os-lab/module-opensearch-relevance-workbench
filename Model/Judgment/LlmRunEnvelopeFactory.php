<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use DateTimeImmutable;
use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

class LlmRunEnvelopeFactory
{
    private const MAXIMUM_QUERY_COUNT = 200;
    private const MAXIMUM_RESULT_DEPTH = 10;
    private const MAXIMUM_TOKEN_LIMIT = 8192;
    private const MAXIMUM_RETRIES = 3;
    private const MAXIMUM_PROMPT_BYTES = 16384;
    private const ALLOWED_CONTEXT_FIELDS = [
        'description',
        'id',
        'name',
        'price',
        'short_description',
        'sku',
        'url_key',
    ];

    public function __construct(private readonly CanonicalJson $canonicalJson)
    {
    }

    /**
     * @param array<string, array<string, float|string>> $allowlistedModels
     * @param list<string> $contextFields
     */
    public function create(
        array $allowlistedModels,
        JudgmentCacheIdentity $cacheIdentity,
        string $modelId,
        string $prompt,
        array $contextFields,
        int $queryCount,
        int $resultDepth,
        int $configurationCount,
        int $tokenLimit,
        int $maximumRetries,
        bool $overwriteCache
    ): LlmRunEnvelope {
        $modelMetadata = $allowlistedModels[$modelId] ?? null;

        if (!is_array($modelMetadata)) {
            throw new InvalidArgumentException('LLM model must be present in the explicit allowlisted model set');
        }

        $this->validateModelMetadata($modelMetadata);
        $prompt = trim($prompt);

        if ($prompt === '' || strlen($prompt) > self::MAXIMUM_PROMPT_BYTES) {
            throw new InvalidArgumentException('LLM prompt must contain 1 to 16384 bytes');
        }

        if (!str_contains($prompt, '{{hits}}') && !str_contains($prompt, '{{results}}')) {
            throw new InvalidArgumentException('LLM prompt must include {{hits}} or {{results}}');
        }

        if (!str_contains($prompt, '{{queryText}}') && !str_contains($prompt, '{{searchText}}')) {
            throw new InvalidArgumentException(
                'LLM prompt must include {{queryText}} or {{searchText}}'
            );
        }

        $contextFields = $this->normalizeContextFields($contextFields);
        $promptHash = $this->canonicalJson->hash($prompt);

        if (
            $cacheIdentity->getModelId() !== $modelId
            || $cacheIdentity->getPromptHash() !== $promptHash
            || $cacheIdentity->getRatingType() !== 'SCORE0_1'
            || $cacheIdentity->getContextFields() !== $contextFields
        ) {
            throw new InvalidArgumentException('LLM cache identity must match the frozen run inputs');
        }

        $this->assertRange($queryCount, 1, self::MAXIMUM_QUERY_COUNT, 'query count');
        $this->assertRange($resultDepth, 1, self::MAXIMUM_RESULT_DEPTH, 'result depth');
        $this->assertRange($configurationCount, 1, 2, 'configuration count');
        $this->assertRange($tokenLimit, 1, self::MAXIMUM_TOKEN_LIMIT, 'token limit');
        $this->assertRange($maximumRetries, 0, self::MAXIMUM_RETRIES, 'maximum retries');
        $minimumCalls = $queryCount;
        $maximumCalls = $queryCount * $resultDepth * $configurationCount;
        $maximumRequests = $maximumCalls * (1 + $maximumRetries);
        $maximumTokens = $maximumRequests * $tokenLimit;
        $maximumSpend = null;

        if (isset($modelMetadata['price_per_million_tokens'])) {
            $maximumSpend = $maximumTokens
                * (float)$modelMetadata['price_per_million_tokens']
                / 1_000_000;
        }

        $identity = [
            'model_id' => $modelId,
            'model_metadata' => $modelMetadata,
            'prompt_sha256' => $promptHash,
            'context_fields' => $contextFields,
            'query_count' => $queryCount,
            'result_depth' => $resultDepth,
            'configuration_count' => $configurationCount,
            'token_limit' => $tokenLimit,
            'maximum_retries' => $maximumRetries,
            'overwrite_cache' => $overwriteCache,
            'cache_identity_sha256' => $cacheIdentity->getIdentityHash(),
            'minimum_call_count' => $minimumCalls,
            'maximum_call_count' => $maximumCalls,
            'maximum_request_count_with_retries' => $maximumRequests,
            'maximum_token_count' => $maximumTokens,
            'maximum_spend' => $maximumSpend,
        ];

        return new LlmRunEnvelope(
            $modelId,
            $modelMetadata,
            $prompt,
            $promptHash,
            $contextFields,
            $queryCount,
            $resultDepth,
            $configurationCount,
            $tokenLimit,
            $maximumRetries,
            $overwriteCache,
            $cacheIdentity->getIdentityHash(),
            $minimumCalls,
            $maximumCalls,
            $maximumRequests,
            $maximumTokens,
            $maximumSpend,
            $this->canonicalJson->hash($identity)
        );
    }

    /**
     * @param array<string, float|string> $metadata
     */
    private function validateModelMetadata(array $metadata): void
    {
        foreach (['display_name', 'provider'] as $requiredField) {
            if (!isset($metadata[$requiredField]) || trim((string)$metadata[$requiredField]) === '') {
                throw new InvalidArgumentException('Allowlisted model metadata requires ' . $requiredField);
            }
        }

        foreach (array_keys($metadata) as $field) {
            if (preg_match('/credential|secret|api.?key|access.?token/i', $field) === 1) {
                throw new InvalidArgumentException('Allowlisted model metadata must not contain credentials');
            }
        }

        if (isset($metadata['price_per_million_tokens'])) {
            if ((float)$metadata['price_per_million_tokens'] < 0.0) {
                throw new InvalidArgumentException('Model pricing must not be negative');
            }

            if (
                trim((string)($metadata['pricing_source'] ?? '')) === ''
                || trim((string)($metadata['pricing_checked_at'] ?? '')) === ''
            ) {
                throw new InvalidArgumentException('Model pricing requires its source and checked timestamp');
            }

            new DateTimeImmutable((string)$metadata['pricing_checked_at']);
        }
    }

    /**
     * @param list<string> $fields
     * @return list<string>
     */
    private function normalizeContextFields(array $fields): array
    {
        if ($fields === []) {
            throw new InvalidArgumentException('At least one approved LLM context field is required');
        }

        foreach ($fields as $field) {
            if (!in_array($field, self::ALLOWED_CONTEXT_FIELDS, true)) {
                throw new InvalidArgumentException('Unapproved LLM context field: ' . $field);
            }
        }

        $fields = array_values(array_unique($fields));
        sort($fields, SORT_STRING);

        return $fields;
    }

    private function assertRange(int $value, int $minimum, int $maximum, string $label): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException(sprintf(
                'LLM %s must be between %d and %d',
                $label,
                $minimum,
                $maximum
            ));
        }
    }
}
