<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Configuration;

use MageOS\OpenSearchRelevanceWorkbench\Model\OpenSearch\IndexEvidence;
use Throwable;

class RunnableCandidateProvider
{
    public function __construct(
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository $candidateRepository,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\BaselineConfigurationRepository $baselineRepository,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Api\IndexEvidenceCaptureInterface $indexEvidenceCapture
    ) {
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function listRecent(int $limit = 20): array
    {
        $runnableCandidates = [];
        $currentEvidence = [];
        $unavailableAliases = [];

        foreach ($this->candidateRepository->listRecent($limit) as $candidate) {
            if ((string)$candidate['validation_state'] !== 'VALID') {
                continue;
            }

            try {
                $baseline = $this->baselineRepository->get((string)$candidate['parent_baseline_uuid']);
            } catch (Throwable) {
                continue;
            }

            if ((int)$candidate['store_id'] !== $baseline->getStoreId()) {
                continue;
            }

            $targetAlias = $baseline->getTargetAlias();

            if (isset($unavailableAliases[$targetAlias])) {
                continue;
            }

            if (!isset($currentEvidence[$targetAlias])) {
                try {
                    $currentEvidence[$targetAlias] = $this->indexEvidenceCapture->capture($targetAlias);
                } catch (Throwable) {
                    $unavailableAliases[$targetAlias] = true;
                    continue;
                }
            }

            if (!$this->matchesBaseline($currentEvidence[$targetAlias], $baseline)) {
                continue;
            }

            $runnableCandidates[] = $candidate;
        }

        return $runnableCandidates;
    }

    private function matchesBaseline(
        IndexEvidence $currentEvidence,
        PersistedBaselineConfiguration $baseline
    ): bool {
        return $currentEvidence->getPhysicalIndex() === $baseline->getPhysicalIndex()
            && hash_equals($baseline->getIndexEvidenceHash(), $currentEvidence->getEvidenceHash());
    }
}
