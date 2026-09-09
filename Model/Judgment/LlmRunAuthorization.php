<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class LlmRunAuthorization
{
    public function __construct(
        private readonly string $envelopeHash,
        private readonly int $authorizedBy,
        private readonly string $authorizedAt
    ) {
    }

    public function getEnvelopeHash(): string
    {
        return $this->envelopeHash;
    }

    public function getAuthorizedBy(): int
    {
        return $this->authorizedBy;
    }

    public function getAuthorizedAt(): string
    {
        return $this->authorizedAt;
    }
}
