<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Persistence;

use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\JudgmentCacheIdentityFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunAuthorizationPolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunEnvelopeFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRecordFactory;
use PHPUnit\Framework\TestCase;

class LlmJudgmentRecordFactoryTest extends TestCase
{
    public function testCreatesAuthorizedCredentialFreeRunAndAuditRecords(): void
    {
        $canonicalJson = new CanonicalJson();
        $cacheIdentity = (new JudgmentCacheIdentityFactory($canonicalJson))->create(
            'model-a',
            'Rate {{hits}} for {{queryText}}.',
            'SCORE0_1',
            ['name', 'sku'],
            [['id' => 'doc-a', 'name' => 'Boots', 'sku' => 'BOOT-1']],
            str_repeat('a', 64),
            str_repeat('b', 64),
            str_repeat('c', 64)
        );
        $envelope = (new LlmRunEnvelopeFactory($canonicalJson))->create(
            ['model-a' => ['display_name' => 'Private judge', 'provider' => 'PRIVATE_STUB']],
            $cacheIdentity,
            'model-a',
            'Rate {{hits}} for {{queryText}}.',
            ['name', 'sku'],
            20,
            5,
            2,
            1000,
            1,
            true
        );
        $authorization = (new LlmRunAuthorizationPolicy())->authorize(
            $envelope->getEnvelopeHash(),
            $envelope->getEnvelopeHash(),
            42,
            '2026-08-29T12:00:00+00:00'
        );
        $records = (new LlmJudgmentRecordFactory($canonicalJson))->create(
            $envelope,
            $authorization,
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            '33333333-3333-4333-8333-333333333333',
            '44444444-4444-4444-8444-444444444444',
            '55555555-5555-4555-8555-555555555555',
            '66666666-6666-4666-8666-666666666666',
            '2026-08-29T12:10:00+00:00',
            'phase-two-test'
        );
        $judgment = $records->getJudgment();
        $audit = $records->getAuditEvent();

        self::assertSame('LLM', $judgment['source_type']);
        self::assertSame('AUTHORIZED', $judgment['state']);
        self::assertSame(42, $judgment['authorized_by']);
        self::assertSame($envelope->getEnvelopeHash(), $judgment['canonical_sha256']);
        self::assertSame('PENDING_CALIBRATION', $judgment['decision_eligibility']);
        self::assertSame('LLM_SPEND_AUTHORIZED', $audit['action']);
        self::assertStringNotContainsString('credential', json_encode($judgment, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('secret', json_encode($judgment, JSON_THROW_ON_ERROR));
    }
}
