<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Configuration;

use PHPUnit\Framework\TestCase;

class InstalledStoreContextFixtureTest extends TestCase
{
    public function testInstalledFixtureExercisesMultiStoreCatalogFocus(): void
    {
        $runner = $this->readRepositoryFile('dev/ci/run.sh');
        $assertion = $this->readRepositoryFile('dev/ci/assert-store-context.php');

        self::assertStringContainsString('assert-store-context.php', $runner);

        foreach (
            [
                'StoreContext::class',
                'Workbench::class',
                'osrw_secondary',
                'getRecentSnapshots()',
                'getRecentCandidates()',
                'getLiveStates()',
            ] as $requiredContract
        ) {
            self::assertStringContainsString($requiredContract, $assertion);
        }

        self::assertStringNotContainsString('delete($secondaryStore)', $assertion);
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
