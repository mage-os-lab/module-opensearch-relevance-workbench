<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use InvalidArgumentException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use UnexpectedValueException;

class LlmRuntimeSettings
{
    private const PREFIX = 'osrw/llm/';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isEnabled(): bool
    {
        return $this->getString('enabled') === '1';
    }

    /**
     * @return array<string, array{display_name: string, provider: string}>
     */
    public function getAllowlistedModels(): array
    {
        $raw = trim($this->getString('allowlisted_models'));

        if ($raw === '') {
            return [];
        }

        $models = [];
        $lines = preg_split('/\R/', $raw) ?: [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = array_map('trim', explode('|', $line));

            if (count($parts) !== 3 || in_array('', $parts, true)) {
                throw new UnexpectedValueException(
                    'Each allowlisted LLM model must use model-id|display name|provider'
                );
            }

            [$modelId, $displayName, $provider] = $parts;

            if (strlen($modelId) > 255 || preg_match('/\A[^\s|]+\z/D', $modelId) !== 1) {
                throw new UnexpectedValueException('Allowlisted LLM model ID is invalid');
            }

            if (isset($models[$modelId])) {
                throw new UnexpectedValueException('Allowlisted LLM model ID is duplicated');
            }

            $models[$modelId] = [
                'display_name' => $displayName,
                'provider' => $provider,
            ];
        }

        ksort($models, SORT_STRING);

        return $models;
    }

    public function getPrompt(): string
    {
        return trim($this->getString('prompt'));
    }

    /**
     * @return list<string>
     */
    public function getContextFields(): array
    {
        $fields = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', $this->getString('context_fields'))
        ))));

        foreach ($fields as $field) {
            if (!in_array($field, ['name', 'sku'], true)) {
                throw new UnexpectedValueException('Configured LLM context field is not approved: ' . $field);
            }
        }

        sort($fields, SORT_STRING);

        return $fields;
    }

    public function getTokenLimit(): int
    {
        return $this->getBoundedInteger('token_limit', 1, 8192);
    }

    public function getMaximumRetries(): int
    {
        return $this->getBoundedInteger('maximum_retries', 0, 3);
    }

    public function getProcessingTimeoutMinutes(): int
    {
        return $this->getBoundedInteger('processing_timeout_minutes', 5, 120);
    }

    private function getBoundedInteger(string $field, int $minimum, int $maximum): int
    {
        $value = $this->getString($field);

        if (preg_match('/\A\d+\z/D', $value) !== 1) {
            throw new UnexpectedValueException('LLM runtime setting must be an integer: ' . $field);
        }

        $value = (int)$value;

        if ($value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException(sprintf(
                'LLM runtime setting %s must be between %d and %d',
                $field,
                $minimum,
                $maximum
            ));
        }

        return $value;
    }

    private function getString(string $field): string
    {
        $value = $this->scopeConfig->getValue(self::PREFIX . $field);

        return is_scalar($value) ? (string)$value : '';
    }
}
