<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Configuration;

use MageOS\OpenSearchRelevanceWorkbench\Api\IndexEvidenceCaptureInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Baseline\BaselineTemplate;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\PersistedBaselineConfiguration;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\RunnableCandidateProvider;
use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\IndexEvidence;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\BaselineConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class RunnableCandidateProviderTest extends TestCase
{
    public function testListsOnlyValidatedCandidatesBoundToCurrentIndexEvidence(): void
    {
        $currentCandidate = $this->candidateRow('current-candidate', 'current-baseline', 'VALID');
        $staleCandidate = $this->candidateRow('stale-candidate', 'stale-baseline', 'VALID');
        $invalidCandidate = $this->candidateRow('invalid-candidate', 'current-baseline', 'INVALID');
        $missingCandidate = $this->candidateRow('missing-candidate', 'missing-baseline', 'VALID');
        $candidates = $this->createStub(CandidateConfigurationRepository::class);
        $candidates->method('listRecent')->willReturn([
            $currentCandidate,
            $staleCandidate,
            $invalidCandidate,
            $missingCandidate,
        ]);
        $baselines = $this->createStub(BaselineConfigurationRepository::class);
        $baselines->method('get')->willReturnCallback(
            fn (string $uuid): PersistedBaselineConfiguration => match ($uuid) {
                'current-baseline' => $this->baseline($uuid, 'relevance_product_1_v8', str_repeat('a', 64)),
                'stale-baseline' => $this->baseline($uuid, 'relevance_product_1_v7', str_repeat('b', 64)),
                default => throw new UnexpectedValueException('Missing baseline'),
            }
        );
        $capture = $this->createMock(IndexEvidenceCaptureInterface::class);
        $capture->expects(self::once())
            ->method('capture')
            ->with('relevance_product_1')
            ->willReturn($this->indexEvidence('relevance_product_1_v8', str_repeat('a', 64)));
        $provider = new RunnableCandidateProvider($candidates, $baselines, $capture);

        self::assertSame([$currentCandidate], $provider->listRecent());
    }

    /**
     * @return array<string, int|string|null>
     */
    private function candidateRow(string $uuid, string $baselineUuid, string $state): array
    {
        return [
            'configuration_uuid' => $uuid,
            'store_id' => 1,
            'parent_baseline_uuid' => $baselineUuid,
            'transformation_json' => '{"type":"FIELD_BOOST","boosts":{"name":2.0}}',
            'validation_state' => $state,
            'canonical_sha256' => str_repeat('c', 64),
            'created_at' => '2026-08-30 12:00:00',
        ];
    }

    private function baseline(
        string $uuid,
        string $physicalIndex,
        string $evidenceHash
    ): PersistedBaselineConfiguration {
        return new PersistedBaselineConfiguration(
            $uuid,
            1,
            new BaselineTemplate(
                ['query' => ['match' => ['name' => ['query' => '{{queryText}}']]]],
                ['/query/match/name/query'],
                str_repeat('d', 64)
            ),
            [],
            'index-evidence',
            'relevance_product_1',
            $physicalIndex,
            $evidenceHash,
            '',
            str_repeat('e', 64)
        );
    }

    private function indexEvidence(string $physicalIndex, string $evidenceHash): IndexEvidence
    {
        return new IndexEvidence(
            'relevance_product_1',
            $physicalIndex,
            'index-uuid',
            str_repeat('f', 64),
            str_repeat('1', 64),
            [],
            1200,
            $evidenceHash
        );
    }
}
