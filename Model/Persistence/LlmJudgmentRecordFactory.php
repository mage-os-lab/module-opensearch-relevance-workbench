<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunAuthorization;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunEnvelope;

class LlmJudgmentRecordFactory
{
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD';

    public function __construct(private readonly CanonicalJson $canonicalJson)
    {
    }

    public function create(
        LlmRunEnvelope $envelope,
        LlmRunAuthorization $authorization,
        string $judgmentUuid,
        string $snapshotUuid,
        string $baselineUuid,
        string $candidateUuid,
        string $indexEvidenceUuid,
        string $auditEventUuid,
        string $processingDeadlineAt,
        string $correlationId
    ): LlmJudgmentPersistenceRecords {
        foreach ([
            $judgmentUuid,
            $snapshotUuid,
            $baselineUuid,
            $candidateUuid,
            $indexEvidenceUuid,
            $auditEventUuid,
        ] as $uuid) {
            $this->assertUuid($uuid);
        }

        if ($correlationId === '' || strlen($correlationId) > 64) {
            throw new InvalidArgumentException('LLM judgment correlation ID must contain 1 to 64 characters');
        }

        if (!hash_equals($envelope->getEnvelopeHash(), $authorization->getEnvelopeHash())) {
            throw new InvalidArgumentException('LLM authorization does not match the frozen envelope');
        }

        $authorizedAt = $this->normalizeDate($authorization->getAuthorizedAt());
        $deadlineAt = $this->normalizeDate($processingDeadlineAt);

        if ($deadlineAt <= $authorizedAt) {
            throw new InvalidArgumentException('LLM processing deadline must be after authorization');
        }

        $authorizationEnvelope = [
            'envelope_sha256' => $envelope->getEnvelopeHash(),
            'cache_identity_sha256' => $envelope->getCacheIdentityHash(),
            'query_count' => $envelope->getQueryCount(),
            'result_depth' => $envelope->getResultDepth(),
            'configuration_count' => $envelope->getConfigurationCount(),
            'minimum_call_count' => $envelope->getMinimumCallCount(),
            'maximum_call_count' => $envelope->getMaximumCallCount(),
            'maximum_request_count_with_retries' => $envelope->getMaximumRequestCountWithRetries(),
            'maximum_token_count' => $envelope->getMaximumTokenCount(),
            'maximum_spend' => $envelope->getMaximumSpend(),
        ];
        $judgment = [
            'judgment_uuid' => strtolower($judgmentUuid),
            'source_type' => 'LLM',
            'state' => 'AUTHORIZED',
            'query_snapshot_uuid' => strtolower($snapshotUuid),
            'baseline_configuration_uuid' => strtolower($baselineUuid),
            'candidate_configuration_uuid' => strtolower($candidateUuid),
            'index_evidence_uuid' => strtolower($indexEvidenceUuid),
            'model_id' => $envelope->getModelId(),
            'model_metadata_json' => $this->canonicalJson->encode($envelope->getModelMetadata()),
            'prompt_text' => $envelope->getPrompt(),
            'prompt_sha256' => $envelope->getPromptHash(),
            'rating_type' => 'SCORE0_1',
            'context_fields_json' => $this->canonicalJson->encode($envelope->getContextFields()),
            'token_limit' => $envelope->getTokenLimit(),
            'cache_policy_json' => $this->canonicalJson->encode([
                'identity_sha256' => $envelope->getCacheIdentityHash(),
                'overwrite' => $envelope->shouldOverwriteCache(),
            ]),
            'retry_policy_json' => $this->canonicalJson->encode([
                'maximum_retries' => $envelope->getMaximumRetries(),
                'strategy' => 'CONNECTOR_MANAGED',
            ]),
            'authorization_envelope_json' => $this->canonicalJson->encode($authorizationEnvelope),
            'authorized_by' => $authorization->getAuthorizedBy(),
            'authorized_at' => $authorizedAt,
            'processing_deadline_at' => $deadlineAt,
            'state_reason_codes_json' => $this->canonicalJson->encode([]),
            'remote_judgment_id' => null,
            'total_count' => 0,
            'success_count' => 0,
            'failure_count' => 0,
            'unrated_count' => 0,
            'result_json' => $this->canonicalJson->encode([]),
            'calibration_json' => $this->canonicalJson->encode([]),
            'decision_eligibility' => 'PENDING_CALIBRATION',
            'effective_imported_judgment_id' => null,
            'effective_judgment_sha256' => null,
            'canonical_sha256' => $envelope->getEnvelopeHash(),
            'created_at' => $authorizedAt,
            'updated_at' => $authorizedAt,
        ];
        $auditEvent = [
            'event_uuid' => strtolower($auditEventUuid),
            'actor_type' => 'ADMIN',
            'actor_id' => (string)$authorization->getAuthorizedBy(),
            'action' => 'LLM_SPEND_AUTHORIZED',
            'target_type' => 'JUDGMENT',
            'target_uuid' => strtolower($judgmentUuid),
            'before_identity_sha256' => null,
            'after_identity_sha256' => $envelope->getEnvelopeHash(),
            'result' => 'SUCCESS',
            'reason_code' => 'EXACT_LLM_ENVELOPE_CONFIRMED',
            'correlation_id' => $correlationId,
            'created_at' => $authorizedAt,
        ];

        return new LlmJudgmentPersistenceRecords($judgment, $auditEvent);
    }

    private function normalizeDate(string $date): string
    {
        return (new DateTimeImmutable($date))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function assertUuid(string $uuid): void
    {
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException('LLM judgment persistence identities must be UUIDs');
        }
    }
}
