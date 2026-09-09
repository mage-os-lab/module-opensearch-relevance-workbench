<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

class LlmRunPreview
{
    public function __construct(
        private readonly string $snapshotUuid,
        private readonly string $baselineUuid,
        private readonly string $candidateUuid,
        private readonly string $indexEvidenceUuid,
        private readonly LlmRunEnvelope $envelope
    ) {
    }

    public function getSnapshotUuid(): string
    {
        return $this->snapshotUuid;
    }

    public function getBaselineUuid(): string
    {
        return $this->baselineUuid;
    }

    public function getCandidateUuid(): string
    {
        return $this->candidateUuid;
    }

    public function getIndexEvidenceUuid(): string
    {
        return $this->indexEvidenceUuid;
    }

    public function getEnvelope(): LlmRunEnvelope
    {
        return $this->envelope;
    }

    /**
     * @return array<string, array<string, float|string>|bool|float|int|string|list<string>|null>
     */
    public function toArray(): array
    {
        return [
            'snapshot_uuid' => $this->snapshotUuid,
            'baseline_uuid' => $this->baselineUuid,
            'candidate_uuid' => $this->candidateUuid,
            'index_evidence_uuid' => $this->indexEvidenceUuid,
            'model_id' => $this->envelope->getModelId(),
            'model_metadata' => $this->envelope->getModelMetadata(),
            'prompt' => $this->envelope->getPrompt(),
            'prompt_sha256' => $this->envelope->getPromptHash(),
            'context_fields' => $this->envelope->getContextFields(),
            'query_count' => $this->envelope->getQueryCount(),
            'result_depth' => $this->envelope->getResultDepth(),
            'minimum_call_count' => $this->envelope->getMinimumCallCount(),
            'maximum_call_count' => $this->envelope->getMaximumCallCount(),
            'maximum_request_count_with_retries' => $this->envelope->getMaximumRequestCountWithRetries(),
            'token_limit' => $this->envelope->getTokenLimit(),
            'maximum_token_count' => $this->envelope->getMaximumTokenCount(),
            'maximum_spend' => $this->envelope->getMaximumSpend(),
            'maximum_retries' => $this->envelope->getMaximumRetries(),
            'overwrite_cache' => $this->envelope->shouldOverwriteCache(),
            'cache_identity_sha256' => $this->envelope->getCacheIdentityHash(),
            'envelope_sha256' => $this->envelope->getEnvelopeHash(),
        ];
    }
}
