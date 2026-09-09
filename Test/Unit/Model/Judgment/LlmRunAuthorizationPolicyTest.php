<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunAuthorizationPolicy;
use PHPUnit\Framework\TestCase;

class LlmRunAuthorizationPolicyTest extends TestCase
{
    public function testAcceptsOnlyAnExactFreshEnvelopeConfirmation(): void
    {
        $policy = new LlmRunAuthorizationPolicy();
        $hash = str_repeat('a', 64);
        $authorization = $policy->authorize(
            $hash,
            $hash,
            42,
            '2026-08-29T12:00:00+00:00'
        );

        self::assertSame($hash, $authorization->getEnvelopeHash());
        self::assertSame(42, $authorization->getAuthorizedBy());
        self::assertTrue($policy->isFresh(
            $authorization,
            $hash,
            42,
            '2026-08-29T12:04:59+00:00'
        ));
        self::assertFalse($policy->isFresh(
            $authorization,
            $hash,
            42,
            '2026-08-29T12:05:01+00:00'
        ));
    }

    public function testRejectsConfirmationForADifferentEnvelope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exact preview');

        (new LlmRunAuthorizationPolicy())->authorize(
            str_repeat('a', 64),
            str_repeat('b', 64),
            42,
            '2026-08-29T12:00:00+00:00'
        );
    }
}
