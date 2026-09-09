<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class LlmRunStateDecision
{
    /**
     * @param list<string> $reasonCodes
     */
    public function __construct(
        private readonly string $state,
        private readonly array $reasonCodes
    ) {
    }

    public function getState(): string
    {
        return $this->state;
    }

    /**
     * @return list<string>
     */
    public function getReasonCodes(): array
    {
        return $this->reasonCodes;
    }
}
