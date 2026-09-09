<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Configuration;

use PHPUnit\Framework\TestCase;

class InstalledModuleLifecycleFixtureTest extends TestCase
{
    public function testInstalledFixtureRehearsesReversibleModuleLifecycle(): void
    {
        $runner = $this->readRepositoryFile('dev/ci/run.sh');
        $lifecycleRunner = $this->readRepositoryFile('dev/ci/run-module-lifecycle.sh');
        $assertion = $this->readRepositoryFile('dev/ci/assert-module-lifecycle.php');

        self::assertStringContainsString('run-module-lifecycle.sh', $runner);

        foreach (
            [
                'module:disable',
                'module:enable',
                'setup:upgrade',
                'setup:di:compile',
                'setup:db:status',
                'assert-module-lifecycle.php',
            ] as $requiredCommand
        ) {
            self::assertStringContainsString($requiredCommand, $lifecycleRunner);
        }

        foreach (
            [
                'RemoteArtifactRepository::class',
                'OwnedResourceCleanupPreviewService::class',
                "'capture'",
                "'disabled'",
                "'restored'",
                "'live_search_mutation' => false",
            ] as $requiredContract
        ) {
            self::assertStringContainsString($requiredContract, $assertion);
        }

        self::assertStringNotContainsString('module:uninstall', $lifecycleRunner);
        self::assertStringNotContainsString('--remove-data', $lifecycleRunner);
        self::assertStringNotContainsString('EXACT_IDENTITY_MATCH', $assertion);
    }

    private function readRepositoryFile(string $relativePath): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relativePath;

        self::assertFileExists($path);
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        return $contents;
    }
}
