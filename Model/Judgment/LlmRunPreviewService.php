<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Api\IndexEvidenceCaptureInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\BoundedTemplateSearch;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\PersistedBaselineConfiguration;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\PersistedCandidateConfiguration;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\BaselineConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\QuerySnapshotRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\ApprovedQuerySnapshot;
use RuntimeException;

class LlmRunPreviewService
{
    private const PRODUCT_CONTEXT_BATCH_SIZE = 100;

    public function __construct(
        private readonly QuerySnapshotRepository $snapshotRepository,
        private readonly BaselineConfigurationRepository $baselineRepository,
        private readonly CandidateConfigurationRepository $candidateRepository,
        private readonly BoundedTemplateSearch $boundedSearch,
        private readonly ProductContextProvider $productContextProvider,
        private readonly IndexEvidenceCaptureInterface $indexEvidenceCapture,
        private readonly LlmRuntimeSettings $runtimeSettings,
        private readonly JudgmentCacheIdentityFactory $cacheIdentityFactory,
        private readonly JudgmentCachePolicy $cachePolicy,
        private readonly LlmRunEnvelopeFactory $envelopeFactory,
        private readonly CanonicalJson $canonicalJson
    ) {
    }

    public function create(
        string $snapshotUuid,
        string $baselineUuid,
        string $candidateUuid,
        string $modelId,
        int $resultDepth
    ): LlmRunPreview {
        if (!$this->runtimeSettings->isEnabled()) {
            throw new RuntimeException('Reviewed Phase 2 LLM workflow is disabled');
        }

        $snapshot = $this->snapshotRepository->getApproved($snapshotUuid);
        $baseline = $this->baselineRepository->get($baselineUuid);
        $candidate = $this->candidateRepository->get($candidateUuid);
        $this->assertCompatible($snapshot, $baseline, $candidate);
        $beforeEvidence = $this->indexEvidenceCapture->capture($baseline->getTargetAlias());

        if (!hash_equals($baseline->getIndexEvidenceHash(), $beforeEvidence->getEvidenceHash())) {
            throw new RuntimeException('LLM preview cannot use stale index evidence');
        }

        $contextValues = $this->captureContextValues(
            $snapshot,
            $baseline,
            $candidate,
            $resultDepth,
            $this->runtimeSettings->getContextFields()
        );
        $afterEvidence = $this->indexEvidenceCapture->capture($baseline->getTargetAlias());

        if (!hash_equals($beforeEvidence->getEvidenceHash(), $afterEvidence->getEvidenceHash())) {
            throw new RuntimeException('Catalog index changed while the LLM preview was being prepared');
        }

        $configurationHash = $this->canonicalJson->hash([
            'baseline' => $baseline->getConfigurationHash(),
            'candidate' => $candidate->getConfigurationHash(),
        ]);
        $cacheIdentity = $this->cacheIdentityFactory->create(
            $modelId,
            $this->runtimeSettings->getPrompt(),
            'SCORE0_1',
            $this->runtimeSettings->getContextFields(),
            $contextValues,
            $snapshot->getSnapshotHash(),
            $configurationHash,
            $baseline->getIndexEvidenceHash()
        );
        $cacheDecision = $this->cachePolicy->decide($cacheIdentity, null);
        $envelope = $this->envelopeFactory->create(
            $this->runtimeSettings->getAllowlistedModels(),
            $cacheIdentity,
            $modelId,
            $this->runtimeSettings->getPrompt(),
            $this->runtimeSettings->getContextFields(),
            count($snapshot->getEntries()),
            $resultDepth,
            2,
            $this->runtimeSettings->getTokenLimit(),
            $this->runtimeSettings->getMaximumRetries(),
            $cacheDecision->shouldOverwriteCache()
        );

        return new LlmRunPreview(
            $snapshotUuid,
            $baselineUuid,
            $candidateUuid,
            $baseline->getIndexEvidenceUuid(),
            $envelope
        );
    }

    /**
     * @param list<string> $contextFields
     * @return list<array<string, scalar|null>>
     */
    private function captureContextValues(
        ApprovedQuerySnapshot $snapshot,
        PersistedBaselineConfiguration $baseline,
        PersistedCandidateConfiguration $candidate,
        int $resultDepth,
        array $contextFields
    ): array {
        $pairs = [];
        $allDocumentIds = [];

        foreach ($snapshot->getEntries() as $entry) {
            $documentIds = [];

            foreach ([
                [$baseline->getTemplate(), $baseline->getPhysicalIndex()],
                [$candidate->getTemplate(), $candidate->getPhysicalIndex()],
            ] as [$template, $physicalIndex]) {
                $result = $this->boundedSearch->execute(
                    $template,
                    $entry->getQueryText(),
                    $physicalIndex,
                    $resultDepth
                );

                foreach ($result['hits'] as $hit) {
                    $documentIds[$hit['document_id']] = true;
                    $allDocumentIds[$hit['document_id']] = true;
                }
            }

            foreach (array_keys($documentIds) as $documentId) {
                $pairs[] = [
                    'query_hash' => $entry->getQueryHash(),
                    'document_id' => $documentId,
                ];
            }
        }

        if ($pairs === []) {
            throw new InvalidArgumentException('LLM preview requires at least one query-product pair');
        }

        $context = [];

        foreach (array_chunk(array_keys($allDocumentIds), self::PRODUCT_CONTEXT_BATCH_SIZE) as $documentIds) {
            $context += $this->productContextProvider->get($baseline->getPhysicalIndex(), $documentIds);
        }

        $values = [];

        foreach ($pairs as $pair) {
            $value = $pair;
            $product = $context[$pair['document_id']] ?? ['name' => '', 'sku' => ''];

            foreach ($contextFields as $field) {
                $value[$field] = $product[$field];
            }

            $values[] = $value;
        }

        usort(
            $values,
            static fn (array $left, array $right): int =>
                [$left['query_hash'], $left['document_id']]
                <=> [$right['query_hash'], $right['document_id']]
        );

        return $values;
    }

    private function assertCompatible(
        ApprovedQuerySnapshot $snapshot,
        PersistedBaselineConfiguration $baseline,
        PersistedCandidateConfiguration $candidate
    ): void {
        if (
            count($snapshot->getEntries()) < 1
            || count($snapshot->getEntries()) > 200
            || $snapshot->getStoreId() !== $baseline->getStoreId()
            || $candidate->getStoreId() !== $baseline->getStoreId()
            || $candidate->getParentBaselineUuid() !== $baseline->getConfigurationUuid()
            || $candidate->getIndexEvidenceUuid() !== $baseline->getIndexEvidenceUuid()
            || $candidate->getPhysicalIndex() !== $baseline->getPhysicalIndex()
        ) {
            throw new InvalidArgumentException('LLM preview inputs do not share one frozen store and index identity');
        }
    }
}
