<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance;

use DateTimeImmutable;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

class PhaseTwoAuthorizationEvidenceValidator
{
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/D';
    private const MAXIMUM_AGE_SECONDS = 300;

    public function __construct(
        private readonly PhaseTwoPreregistrationValidator $preregistrationValidator,
        private readonly CanonicalJson $canonicalJson
    ) {
    }

    /**
     * @param array<string, mixed> $preregistration
     * @param array<string, mixed> $authorization
     * @return list<string>
     */
    public function validate(array $preregistration, array $authorization): array
    {
        $reasons = [];
        $expectedFields = [
            'schema_version',
            'preregistration_sha256',
            'envelope_sha256',
            'confirmed_envelope_sha256',
            'previewed_at',
            'authorized_at',
            'expires_at',
            'authorization_actor',
            'authorization_actor_id',
            'maximum_calls',
            'maximum_requests_including_retries',
            'maximum_tokens',
            'spend_ceiling_amount',
            'spend_ceiling_currency',
        ];

        if (array_diff(array_keys($authorization), $expectedFields) !== []) {
            $reasons[] = 'AUTHORIZATION_UNEXPECTED_FIELD';
        }

        if (($authorization['schema_version'] ?? null) !== 1) {
            $reasons[] = 'AUTHORIZATION_SCHEMA_VERSION_UNSUPPORTED';
        }

        if ($this->preregistrationValidator->validate($preregistration) !== []) {
            $reasons[] = 'AUTHORIZATION_PREREGISTRATION_NOT_READY';
        }

        $expectedPreregistrationHash = $this->canonicalJson->hash($preregistration);
        $preregistrationHash = $authorization['preregistration_sha256'] ?? null;

        if (
            !is_string($preregistrationHash)
            || preg_match(self::SHA256_PATTERN, $preregistrationHash) !== 1
            || !hash_equals($expectedPreregistrationHash, $preregistrationHash)
        ) {
            $reasons[] = 'AUTHORIZATION_PREREGISTRATION_MISMATCH';
        }

        $envelopeHash = $authorization['envelope_sha256'] ?? null;
        $confirmedEnvelopeHash = $authorization['confirmed_envelope_sha256'] ?? null;

        if (
            !is_string($envelopeHash)
            || !is_string($confirmedEnvelopeHash)
            || preg_match(self::SHA256_PATTERN, $envelopeHash) !== 1
            || preg_match(self::SHA256_PATTERN, $confirmedEnvelopeHash) !== 1
            || !hash_equals($envelopeHash, $confirmedEnvelopeHash)
        ) {
            $reasons[] = 'AUTHORIZATION_ENVELOPE_CONFIRMATION_MISMATCH';
        }

        $previewedAt = $this->timestamp($authorization['previewed_at'] ?? null);
        $authorizedAt = $this->timestamp($authorization['authorized_at'] ?? null);
        $expiresAt = $this->timestamp($authorization['expires_at'] ?? null);

        if ($previewedAt === null || $authorizedAt === null || $expiresAt === null) {
            $reasons[] = 'AUTHORIZATION_TIMESTAMPS_INVALID';
        } else {
            $previewAge = $authorizedAt->getTimestamp() - $previewedAt->getTimestamp();
            $authorizationLifetime = $expiresAt->getTimestamp() - $authorizedAt->getTimestamp();

            if ($previewAge < 0 || $previewAge > self::MAXIMUM_AGE_SECONDS) {
                $reasons[] = 'AUTHORIZATION_PREVIEW_WINDOW_EXPIRED';
            }

            if ($authorizationLifetime < 1) {
                $reasons[] = 'AUTHORIZATION_EXPIRY_INVALID';
            } elseif ($authorizationLifetime > self::MAXIMUM_AGE_SECONDS) {
                $reasons[] = 'AUTHORIZATION_EXPIRES_TOO_LATE';
            }
        }

        if (
            !$this->isRecordedString($authorization['authorization_actor'] ?? null)
            || !is_int($authorization['authorization_actor_id'] ?? null)
            || $authorization['authorization_actor_id'] < 1
        ) {
            $reasons[] = 'AUTHORIZATION_ACTOR_INVALID';
        }

        $maximumCalls = $authorization['maximum_calls'] ?? null;
        $maximumRequests = $authorization['maximum_requests_including_retries'] ?? null;

        if (!is_int($maximumCalls) || $maximumCalls < 1) {
            $reasons[] = 'AUTHORIZATION_MAXIMUM_CALLS_INVALID';
        }

        if (
            !is_int($maximumRequests)
            || $maximumRequests < 1
            || (is_int($maximumCalls) && $maximumRequests < $maximumCalls)
        ) {
            $reasons[] = 'AUTHORIZATION_MAXIMUM_REQUESTS_INVALID';
        }

        if (!is_int($authorization['maximum_tokens'] ?? null) || $authorization['maximum_tokens'] < 1) {
            $reasons[] = 'AUTHORIZATION_MAXIMUM_TOKENS_INVALID';
        }

        $provider = $preregistration['provider'] ?? null;
        $expectedAmount = is_array($provider) ? ($provider['spend_ceiling_amount'] ?? null) : null;
        $expectedCurrency = is_array($provider) ? ($provider['spend_ceiling_currency'] ?? null) : null;

        if (
            !is_string($authorization['spend_ceiling_amount'] ?? null)
            || !is_string($authorization['spend_ceiling_currency'] ?? null)
            || $authorization['spend_ceiling_amount'] !== $expectedAmount
            || $authorization['spend_ceiling_currency'] !== $expectedCurrency
        ) {
            $reasons[] = 'AUTHORIZATION_SPEND_CEILING_MISMATCH';
        }

        $reasons = array_values(array_unique($reasons));
        sort($reasons, SORT_STRING);

        return $reasons;
    }

    private function timestamp(mixed $value): ?DateTimeImmutable
    {
        if (
            !is_string($value)
            || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/D', $value) !== 1
        ) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private function isRecordedString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strtoupper(trim($value)) !== 'OPEN';
    }
}
