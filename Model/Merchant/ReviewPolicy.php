<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Merchant;

use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\QuerySnapshotPreview;

class ReviewPolicy
{
    public const QUERY_COUNT = 5;

    public function __construct(
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson $json
    ) {
    }

    /**
     * @param list<string> $selected
     */
    public function select(QuerySnapshotPreview $pool, array $selected): QuerySnapshotPreview
    {
        if (count($selected) !== self::QUERY_COUNT || count(array_unique($selected)) !== self::QUERY_COUNT) {
            throw new InvalidArgumentException('Choose exactly five different searches for this review.');
        }
        $entries = [];
        foreach ($pool->getEntries() as $entry) {
            if (in_array($entry->getQueryHash(), $selected, true)) {
                $entries[] = $entry;
            }
        }
        if (count($entries) !== self::QUERY_COUNT) {
            throw new InvalidArgumentException('The selected searches do not match this preview. Refresh the search list.');
        }
        $hash = $this->json->hash([
            'store_id' => $pool->getStoreId(),
            'entries' => array_map(static fn ($entry): array => $entry->toCanonicalArray(), $entries),
            'policy' => $pool->getPolicy()->toCanonicalArray(),
            'high_water_boundary' => $pool->getHighWaterBoundary(),
        ]);
        return new QuerySnapshotPreview(
            $pool->getStoreId(), $pool->getSourceCount(), $entries,
            $pool->getExcludedCounts() + ['NOT_SELECTED_FOR_REVIEW' => $pool->getSelectedCount() - count($entries)],
            $pool->getPolicy(), $pool->getHighWaterBoundary(), $hash
        );
    }

    /**
     * @param list<array<string, mixed>> $saved
     * @param list<array<string, mixed>> $fresh
     */
    public function queueMatches(array $saved, array $fresh): bool
    {
        return hash_equals($this->json->hash($saved), $this->json->hash($fresh));
    }

    public function pairKey(string $queryHash, string $documentId): string
    {
        return hash('sha256', $queryHash . "\0" . $documentId);
    }

    /**
     * @param list<array<string, mixed>> $queue
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $submitted
     * @return array<string, float>
     */
    public function ratings(array $queue, array $saved, array $submitted, bool $complete = false): array
    {
        $allowed = [];
        foreach ($queue as $item) {
            $allowed[$this->pairKey((string)$item['query_hash'], (string)$item['document_id'])] = true;
        }
        $merged = array_replace($saved, $submitted);
        $result = [];
        foreach ($merged as $key => $value) {
            if (!isset($allowed[$key]) || !is_scalar($value)
                || !in_array((string)$value, ['0', '0.5', '1'], true)) {
                throw new InvalidArgumentException('Choose a relevance rating for a product in this review.');
            }
            $result[$key] = (float)$value;
        }
        if ($complete && ($allowed === [] || count($result) !== count($allowed))) {
            throw new InvalidArgumentException('Some products still need review before we can compare the settings.');
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function assertStage(array $data, string ...$stages): void
    {
        if (!in_array($data['stage'] ?? '', $stages, true)) {
            throw new InvalidArgumentException('This action is no longer available. Reload the review to continue.');
        }
    }
}
