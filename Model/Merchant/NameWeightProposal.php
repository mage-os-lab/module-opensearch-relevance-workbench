<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Merchant;

use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\PersistedBaselineConfiguration;

class NameWeightProposal
{
    /**
     * @param array<string, float> $currentBoosts
     * @return array<string, float>
     */
    public function boosts(PersistedBaselineConfiguration $baseline, array $currentBoosts): array
    {
        $capability = $baseline->getFieldCapabilities()['name'] ?? [];
        if (empty($capability['searchable']) || !empty($capability['sensitive']) || !empty($capability['dynamic'])) {
            throw new InvalidArgumentException('Product-name tuning is unavailable for this catalog. Ask your search administrator to review the searchable fields.');
        }
        $weights = $this->nameWeights($baseline->getTemplate()->getTemplate());
        if ($weights === [] || max($weights) >= 20.0) {
            throw new InvalidArgumentException('Product-name weighting cannot be increased with this proposal. Keep your settings or ask your search administrator for another approach.');
        }
        return array_replace($currentBoosts, ['name' => min(20.0, max($weights) * 2.0)]);
    }

    /**
     * @param array<array-key, mixed> $node
     * @return list<float>
     */
    private function nameWeights(array $node): array
    {
        $weights = [];
        foreach ($node as $key => $value) {
            if ($key === 'fields' && is_array($value)) {
                foreach ($value as $expression) {
                    if (is_string($expression)) {
                        $parts = explode('^', $expression, 2);
                        if ($parts[0] === 'name') {
                            $weights[] = isset($parts[1]) ? (float)$parts[1] : 1.0;
                        }
                    }
                }
            } elseif (in_array($key, ['match', 'match_phrase', 'match_phrase_prefix'], true)
                && is_array($value) && array_key_exists('name', $value)) {
                $weights[] = is_array($value['name']) ? (float)($value['name']['boost'] ?? 1.0) : 1.0;
            }
            if (is_array($value)) {
                $weights = array_merge($weights, $this->nameWeights($value));
            }
        }
        return $weights;
    }
}
