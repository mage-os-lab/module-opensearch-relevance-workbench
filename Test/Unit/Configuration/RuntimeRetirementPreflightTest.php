<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Configuration;

use PHPUnit\Framework\TestCase;

class RuntimeRetirementPreflightTest extends TestCase
{
    public function testRetirementPreflightFailsClosedWithoutDeletingCandidate(): void
    {
        $path = dirname(__DIR__, 3) . '/dev/ci/preview-llm-runtime-retirement.sh';

        self::assertFileExists($path);
        $script = file_get_contents($path);
        self::assertIsString($script);

        foreach (
            [
                'assert-llm-runtime-image.sh',
                'sha256:f07870c3cdd004c542249921f7c092b8c092f5f42549a7faf9190b5ea14b3781',
                'docker ps -a',
                'ancestor=',
                'OSRW_RUNTIME_RETIREMENT_OWNER',
                'BLOCKED_DEPENDENT_CONTAINERS',
                'BLOCKED_OWNER_OPEN',
                'LOCAL_PRECHECK_PASS',
                'external_dependency_review_required',
                'candidate_image_removal',
                'remote_resource_deletion',
            ] as $requiredContract
        ) {
            self::assertStringContainsString($requiredContract, $script);
        }

        self::assertStringNotContainsString('docker image rm', $script);
        self::assertStringNotContainsString('docker rmi', $script);
        self::assertStringNotContainsString('docker container rm', $script);
    }
}
