<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class MaterializedLlmInputs
{
    /**
     * @param list<string> $searchConfigurationIds
     */
    public function __construct(
        private readonly string $querySetId,
        private readonly array $searchConfigurationIds
    ) {
    }

    public function getQuerySetId(): string
    {
        return $this->querySetId;
    }

    /**
     * @return list<string>
     */
    public function getSearchConfigurationIds(): array
    {
        return $this->searchConfigurationIds;
    }
}
