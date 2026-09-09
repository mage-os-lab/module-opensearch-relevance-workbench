<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use DateTimeImmutable;
use InvalidArgumentException;

class LlmRunAuthorizationPolicy
{
    private const MAXIMUM_AGE_SECONDS = 300;

    public function authorize(
        string $envelopeHash,
        string $confirmedEnvelopeHash,
        int $actorId,
        string $authorizedAt
    ): LlmRunAuthorization {
        $this->assertHash($envelopeHash);
        $this->assertHash($confirmedEnvelopeHash);

        if (!hash_equals($envelopeHash, $confirmedEnvelopeHash)) {
            throw new InvalidArgumentException('Spend confirmation must bind the exact preview envelope');
        }

        if ($actorId < 1) {
            throw new InvalidArgumentException('Spend authorization requires an administrator actor');
        }

        new DateTimeImmutable($authorizedAt);

        return new LlmRunAuthorization($envelopeHash, $actorId, $authorizedAt);
    }

    public function isFresh(
        LlmRunAuthorization $authorization,
        string $envelopeHash,
        int $actorId,
        string $observedAt
    ): bool {
        $this->assertHash($envelopeHash);
        $authorizedAt = new DateTimeImmutable($authorization->getAuthorizedAt());
        $observed = new DateTimeImmutable($observedAt);
        $age = $observed->getTimestamp() - $authorizedAt->getTimestamp();

        return hash_equals($authorization->getEnvelopeHash(), $envelopeHash)
            && $authorization->getAuthorizedBy() === $actorId
            && $age >= 0
            && $age <= self::MAXIMUM_AGE_SECONDS;
    }

    private function assertHash(string $hash): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $hash) !== 1) {
            throw new InvalidArgumentException('Authorization envelope hash must be a lowercase SHA-256 value');
        }
    }
}
