<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Configuration;

use PHPUnit\Framework\TestCase;

class InstalledModuleUninstallFixtureTest extends TestCase
{
    public function testInstalledFixtureRehearsesDataPreservingComposerUninstall(): void
    {
        $runner = $this->readRepositoryFile('dev/ci/run.sh');
        $uninstallRunner = $this->readRepositoryFile('dev/ci/run-module-uninstall.sh');
        $assertion = $this->readRepositoryFile('dev/ci/assert-module-uninstall.php');

        self::assertStringContainsString('run-module-uninstall.sh', $runner);

        foreach (
            [
                'assert-module-uninstall.php',
                'module:uninstall',
                'composer',
                'show',
                'setup:di:compile',
                "'capture'",
                "'uninstalled'",
            ] as $requiredContract
        ) {
            self::assertStringContainsString(
                $requiredContract,
                $uninstallRunner . PHP_EOL . $assertion
            );
        }

        foreach (
            [
                "'table_counts'",
                "'remote_resources'",
                "'live_search_configuration'",
                "'live_search_mutation' => false",
                "'remote_resource_deletion' => false",
            ] as $retentionContract
        ) {
            self::assertStringContainsString($retentionContract, $assertion);
        }

        self::assertStringNotContainsString('--remove-data', $uninstallRunner);
        self::assertStringNotContainsString('DELETE', $assertion);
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
