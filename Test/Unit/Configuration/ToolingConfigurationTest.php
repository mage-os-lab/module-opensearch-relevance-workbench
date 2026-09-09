<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Configuration;

use PHPUnit\Framework\TestCase;

class ToolingConfigurationTest extends TestCase
{
    public function testPhpStanDoesNotUsePlatformSpecificAbsoluteTemporaryDirectory(): void
    {
        $configuration = file_get_contents(dirname(__DIR__, 3) . '/phpstan.neon.dist');

        self::assertNotFalse($configuration);
        self::assertDoesNotMatchRegularExpression(
            '/^\s*tmpDir:\s*(?:\/|[A-Za-z]:[\\\\\/])/m',
            $configuration
        );
    }

    public function testReviewedRuntimeLaneRejectsMutableTagDrift(): void
    {
        $repositoryRoot = dirname(__DIR__, 3);
        $readme = file_get_contents($repositoryRoot . '/dev/ci/README.md');
        $assertion = file_get_contents($repositoryRoot . '/dev/ci/assert-llm-runtime-image.sh');

        self::assertIsString($readme);
        self::assertIsString($assertion);

        foreach (
            [
                '--no-cache',
                '--provenance=false',
                '--no-build',
                'assert-llm-runtime-image.sh',
            ] as $requiredInstruction
        ) {
            self::assertStringContainsString($requiredInstruction, $readme);
        }

        foreach (
            [
                'sha256:f07870c3cdd004c542249921f7c092b8c092f5f42549a7faf9190b5ea14b3781',
                'd3ef575e3e4979678dc01bf1dcce51021493b4d11fb7f1be8ad982877c16a1c0',
                '869975aef7b55c1b9dc0b0d65f8c3bf4e6c637b60bc5dd918b48893886d28da1',
                'docker image inspect',
            ] as $requiredIdentity
        ) {
            self::assertStringContainsString($requiredIdentity, $assertion);
        }
    }
}
