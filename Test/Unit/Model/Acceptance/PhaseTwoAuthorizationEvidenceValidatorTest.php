<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Acceptance;

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use PHPUnit\Framework\TestCase;

class PhaseTwoAuthorizationEvidenceValidatorTest extends TestCase
{
    public function testExactFreshBoundedAuthorizationEvidencePasses(): void
    {
        $preregistration = $this->preregistration();
        $authorization = $this->authorization($preregistration);

        self::assertSame([], $this->validator()->validate($preregistration, $authorization));
    }

    public function testDriftStaleWindowsAndUndeclaredCredentialsFailClosed(): void
    {
        $preregistration = $this->preregistration();
        $authorization = $this->authorization($preregistration);
        $authorization['preregistration_sha256'] = str_repeat('f', 64);
        $authorization['confirmed_envelope_sha256'] = str_repeat('b', 64);
        $authorization['authorized_at'] = '2026-09-02T12:05:01+00:00';
        $authorization['expires_at'] = '2026-09-02T12:10:02+00:00';
        $authorization['authorization_actor'] = 'OPEN';
        $authorization['authorization_actor_id'] = 0;
        $authorization['maximum_calls'] = 0;
        $authorization['maximum_requests_including_retries'] = 0;
        $authorization['maximum_tokens'] = 0;
        $authorization['spend_ceiling_amount'] = '11.00';
        $authorization['spend_ceiling_currency'] = 'EUR';
        $authorization['api_key'] = 'must-never-be-recorded';

        self::assertSame(
            [
                'AUTHORIZATION_ACTOR_INVALID',
                'AUTHORIZATION_ENVELOPE_CONFIRMATION_MISMATCH',
                'AUTHORIZATION_EXPIRES_TOO_LATE',
                'AUTHORIZATION_MAXIMUM_CALLS_INVALID',
                'AUTHORIZATION_MAXIMUM_REQUESTS_INVALID',
                'AUTHORIZATION_MAXIMUM_TOKENS_INVALID',
                'AUTHORIZATION_PREREGISTRATION_MISMATCH',
                'AUTHORIZATION_PREVIEW_WINDOW_EXPIRED',
                'AUTHORIZATION_SPEND_CEILING_MISMATCH',
                'AUTHORIZATION_UNEXPECTED_FIELD',
            ],
            $this->validator()->validate($preregistration, $authorization)
        );
    }

    private function validator(): PhaseTwoAuthorizationEvidenceValidator
    {
        return new PhaseTwoAuthorizationEvidenceValidator(
            new PhaseTwoPreregistrationValidator(),
            new CanonicalJson()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function preregistration(): array
    {
        $contents = file_get_contents(
            dirname(__DIR__, 3) . '/Fixture/Acceptance/phase-two-preregistration-valid.json'
        );
        self::assertIsString($contents);
        $record = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);

        return $record;
    }

    /**
     * @param array<string, mixed> $preregistration
     * @return array<string, mixed>
     */
    private function authorization(array $preregistration): array
    {
        $envelopeHash = str_repeat('a', 64);

        return [
            'schema_version' => 1,
            'preregistration_sha256' => (new CanonicalJson())->hash($preregistration),
            'envelope_sha256' => $envelopeHash,
            'confirmed_envelope_sha256' => $envelopeHash,
            'previewed_at' => '2026-09-02T12:00:00+00:00',
            'authorized_at' => '2026-09-02T12:04:59+00:00',
            'expires_at' => '2026-09-02T12:09:59+00:00',
            'authorization_actor' => 'Fixture Operator',
            'authorization_actor_id' => 42,
            'maximum_calls' => 100,
            'maximum_requests_including_retries' => 100,
            'maximum_tokens' => 1000000,
            'spend_ceiling_amount' => '10.00',
            'spend_ceiling_currency' => 'USD',
        ];
    }
}
