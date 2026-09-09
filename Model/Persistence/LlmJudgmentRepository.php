<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmCalibrationReport;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\EffectiveJudgmentSet;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunAuthorization;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunEnvelope;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunStateDecision;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class LlmJudgmentRepository
{
    private const JUDGMENT_TABLE = 'osrw_judgment_run';
    private const AUDIT_TABLE = 'osrw_audit_event';
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CanonicalJson $canonicalJson,
        private readonly UuidGenerator $uuidGenerator,
        private readonly LlmJudgmentRecordFactory $recordFactory
    ) {
    }

    public function createAuthorized(
        LlmRunEnvelope $envelope,
        LlmRunAuthorization $authorization,
        string $snapshotUuid,
        string $baselineUuid,
        string $candidateUuid,
        string $indexEvidenceUuid,
        string $processingDeadlineAt,
        string $correlationId
    ): string {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::JUDGMENT_TABLE);
        $existing = $connection->fetchRow(
            $connection->select()
                ->from($table, ['judgment_uuid', 'source_type'])
                ->where('canonical_sha256 = ?', $envelope->getEnvelopeHash())
                ->limit(1)
        );

        if (is_array($existing)) {
            if ((string)($existing['source_type'] ?? '') !== 'LLM') {
                throw new RuntimeException('Frozen LLM envelope collides with a different judgment source');
            }

            return (string)$existing['judgment_uuid'];
        }

        $judgmentUuid = $this->uuidGenerator->generate();
        $records = $this->recordFactory->create(
            $envelope,
            $authorization,
            $judgmentUuid,
            $snapshotUuid,
            $baselineUuid,
            $candidateUuid,
            $indexEvidenceUuid,
            $this->uuidGenerator->generate(),
            $processingDeadlineAt,
            $correlationId
        );
        $connection->beginTransaction();

        try {
            $connection->insert($table, $records->getJudgment());
            $connection->insert(
                $this->resourceConnection->getTableName(self::AUDIT_TABLE),
                $records->getAuditEvent()
            );
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return $judgmentUuid;
    }

    /**
     * Commit the one permitted submission attempt before contacting the paid endpoint.
     * An uncertain attempt is never automatically released for another submission.
     */
    public function claimSubmission(
        string $judgmentUuid,
        int $actorId,
        string $observedAt,
        string $correlationId
    ): bool {
        $this->assertUuid($judgmentUuid);
        $this->assertActor($actorId);
        $this->assertCorrelation($correlationId);
        $observedAt = $this->normalizeDate($observedAt);
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();

        try {
            $affected = $connection->update(
                $this->resourceConnection->getTableName(self::JUDGMENT_TABLE),
                ['state' => 'SUBMISSION_UNKNOWN', 'updated_at' => $observedAt],
                [
                    'judgment_uuid = ?' => strtolower($judgmentUuid),
                    'source_type = ?' => 'LLM',
                    'state = ?' => 'AUTHORIZED',
                    'remote_judgment_id IS NULL' => null,
                ]
            );

            if ($affected === 1) {
                $this->insertAudit(
                    $connection,
                    $judgmentUuid,
                    (string)$actorId,
                    'LLM_SUBMISSION_CLAIMED',
                    null,
                    (string)$this->get($judgmentUuid)['canonical_sha256'],
                    'SINGLE_REMOTE_ATTEMPT_RESERVED',
                    $correlationId,
                    $observedAt
                );
            }
            $connection->commit();

            return $affected === 1;
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    public function bindSubmitted(
        string $judgmentUuid,
        string $remoteId,
        int $actorId,
        string $observedAt,
        string $correlationId
    ): void {
        $this->assertUuid($judgmentUuid);
        $this->assertUuid($remoteId);
        $this->assertActor($actorId);
        $this->assertCorrelation($correlationId);
        $observedAt = $this->normalizeDate($observedAt);
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();

        try {
            $affected = $connection->update(
                $this->resourceConnection->getTableName(self::JUDGMENT_TABLE),
                [
                    'state' => 'REMOTE_PROCESSING',
                    'remote_judgment_id' => strtolower($remoteId),
                    'updated_at' => $observedAt,
                ],
                [
                    'judgment_uuid = ?' => strtolower($judgmentUuid),
                    'source_type = ?' => 'LLM',
                    'state = ?' => 'SUBMISSION_UNKNOWN',
                    'remote_judgment_id IS NULL' => null,
                ]
            );

            if ($affected === 1) {
                $this->insertAudit(
                    $connection,
                    $judgmentUuid,
                    (string)$actorId,
                    'REMOTE_RESOURCE_BOUND',
                    null,
                    hash('sha256', strtolower($remoteId)),
                    'OWNED_SUBMISSION_IDENTIFIED',
                    $correlationId,
                    $observedAt
                );
            } elseif (($this->get($judgmentUuid)['remote_judgment_id'] ?? null) !== strtolower($remoteId)) {
                throw new RuntimeException('Submitted LLM judgment state could not be persisted');
            }
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    /**
     * @param list<array{query_hash: string, query_text: string, document_id: string, rating: float}> $ratings
     * @param list<array{query_hash: string, query_text: string, document_id: string, reason: string}> $failures
     */
    public function recordObservation(
        string $judgmentUuid,
        LlmRunStateDecision $decision,
        array $ratings,
        array $failures,
        string $observedAt,
        string $correlationId
    ): string {
        $this->assertUuid($judgmentUuid);
        $this->assertCorrelation($correlationId);
        $successCount = count($ratings);
        $failureCount = count($failures);
        $totalCount = $successCount + $failureCount;
        $unratedCount = $failureCount;
        $observedAt = $this->normalizeDate($observedAt);
        $row = $this->get($judgmentUuid);

        if ($row['state'] !== 'REMOTE_PROCESSING') {
            return (string)$row['state'];
        }

        $beforeHash = hash('sha256', $this->canonicalJson->encode([
            'state' => $row['state'],
            'total_count' => $row['total_count'],
            'success_count' => $row['success_count'],
            'failure_count' => $row['failure_count'],
            'unrated_count' => $row['unrated_count'],
        ]));
        $afterHash = hash('sha256', $this->canonicalJson->encode([
            'state' => $decision->getState(),
            'total_count' => $totalCount,
            'success_count' => $successCount,
            'failure_count' => $failureCount,
            'unrated_count' => $unratedCount,
        ]));
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();

        try {
            $affected = $connection->update(
                $this->resourceConnection->getTableName(self::JUDGMENT_TABLE),
                [
                    'state' => $decision->getState(),
                    'state_reason_codes_json' => $this->canonicalJson->encode($decision->getReasonCodes()),
                    'total_count' => $totalCount,
                    'success_count' => $successCount,
                    'failure_count' => $failureCount,
                    'unrated_count' => $unratedCount,
                    'result_json' => $this->canonicalJson->encode([
                        'ratings' => $ratings,
                        'failures' => $failures,
                    ]),
                    'decision_eligibility' => match ($decision->getState()) {
                        'REMOTE_PROCESSING' => 'PENDING',
                        'AWAITING_CALIBRATION' => 'PENDING_CALIBRATION',
                        default => 'BLOCKED',
                    },
                    'updated_at' => $observedAt,
                ],
                [
                    'judgment_uuid = ?' => strtolower($judgmentUuid),
                    'source_type = ?' => 'LLM',
                    'state = ?' => 'REMOTE_PROCESSING',
                ]
            );

            if ($affected !== 1) {
                $connection->commit();

                return (string)$this->get($judgmentUuid)['state'];
            }

            $this->insertAudit(
                $connection,
                $judgmentUuid,
                (string)$row['authorized_by'],
                'LLM_REMOTE_STATE_RECORDED',
                $beforeHash,
                $afterHash,
                $decision->getState(),
                $correlationId,
                $observedAt
            );
            $connection->commit();

            return $decision->getState();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    public function recordCalibration(
        string $judgmentUuid,
        LlmCalibrationReport $report,
        int $actorId,
        string $reviewedAt,
        string $correlationId
    ): void {
        $this->assertUuid($judgmentUuid);
        $this->assertActor($actorId);
        $this->assertCorrelation($correlationId);
        $reviewedAt = $this->normalizeDate($reviewedAt);
        $calibration = [
            'query_count' => $report->getQueryCount(),
            'pair_count' => $report->getPairCount(),
            'quadratic_weighted_kappa' => $report->getWeightedKappa(),
            'eligibility' => $report->getEligibility(),
            'reason_codes' => $report->getReasonCodes(),
            'disagreements' => $report->getDisagreements(),
            'reviewed_by' => $actorId,
            'reviewed_at' => $reviewedAt,
        ];
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();

        try {
            $affected = $connection->update(
                $this->resourceConnection->getTableName(self::JUDGMENT_TABLE),
                [
                    'state' => $report->canProduceWinner() ? 'CALIBRATED' : 'EXPLORATORY',
                    'state_reason_codes_json' => $this->canonicalJson->encode($report->getReasonCodes()),
                    'calibration_json' => $this->canonicalJson->encode($calibration),
                    'decision_eligibility' => $report->getEligibility(),
                    'updated_at' => $reviewedAt,
                ],
                [
                    'judgment_uuid = ?' => strtolower($judgmentUuid),
                    'source_type = ?' => 'LLM',
                    'state = ?' => 'AWAITING_CALIBRATION',
                ]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Only a completed LLM judgment can be calibrated');
            }

            $this->insertAudit(
                $connection,
                $judgmentUuid,
                (string)$actorId,
                'LLM_CALIBRATION_RECORDED',
                null,
                hash('sha256', $this->canonicalJson->encode($calibration)),
                $report->getEligibility(),
                $correlationId,
                $reviewedAt
            );
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    public function saveEffectiveRatings(
        string $judgmentUuid,
        EffectiveJudgmentSet $effective,
        int $actorId,
        string $reviewedAt,
        string $correlationId
    ): void {
        $this->assertUuid($judgmentUuid);
        $this->assertActor($actorId);
        $this->assertCorrelation($correlationId);
        $row = $this->get($judgmentUuid);
        $existingHash = $row['effective_judgment_sha256'] ?? null;

        if (is_string($existingHash) && $existingHash !== '') {
            if (!hash_equals($existingHash, $effective->getJudgmentHash())) {
                throw new RuntimeException('Effective LLM judgment is already frozen with another identity');
            }

            return;
        }

        $snapshotUuid = $row['query_snapshot_uuid'] ?? null;
        $indexEvidenceUuid = $row['index_evidence_uuid'] ?? null;

        if (!is_string($snapshotUuid) || !is_string($indexEvidenceUuid)) {
            throw new UnexpectedValueException('LLM judgment has no snapshot or index evidence identity');
        }

        $reviewedAt = $this->normalizeDate($reviewedAt);
        $records = [];

        foreach ($effective->getRatings() as $rating) {
            $records[] = [
                'rating_uuid' => $this->uuidGenerator->generate(),
                'rating_set_uuid' => strtolower($judgmentUuid),
                'query_snapshot_uuid' => $snapshotUuid,
                'query_hash' => $rating['query_hash'],
                'document_id' => $rating['document_id'],
                'rating' => $rating['rating'],
                'source' => $rating['source'],
                'reviewer_id' => $actorId,
                'index_evidence_uuid' => $indexEvidenceUuid,
                'rated_at' => $reviewedAt,
            ];
        }

        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();

        try {
            $connection->insertMultiple(
                $this->resourceConnection->getTableName('osrw_human_rating'),
                $records
            );
            $affected = $connection->update(
                $this->resourceConnection->getTableName(self::JUDGMENT_TABLE),
                [
                    'effective_judgment_sha256' => $effective->getJudgmentHash(),
                    'updated_at' => $reviewedAt,
                ],
                [
                    'judgment_uuid = ?' => strtolower($judgmentUuid),
                    'effective_judgment_sha256 IS NULL' => null,
                ]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Effective LLM judgment identity could not be frozen');
            }

            $this->insertAudit(
                $connection,
                $judgmentUuid,
                (string)$actorId,
                'LLM_EFFECTIVE_RATINGS_FROZEN',
                null,
                $effective->getJudgmentHash(),
                'HUMAN_OVERRIDES_TAKE_PRECEDENCE',
                $correlationId,
                $reviewedAt
            );
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    public function get(string $judgmentUuid): array
    {
        $this->assertUuid($judgmentUuid);
        $row = $this->resourceConnection->getConnection()->fetchRow(
            $this->resourceConnection->getConnection()->select()
                ->from($this->resourceConnection->getTableName(self::JUDGMENT_TABLE))
                ->where('judgment_uuid = ?', strtolower($judgmentUuid))
                ->where('source_type = ?', 'LLM')
                ->limit(1)
        );

        if (!is_array($row)) {
            throw new UnexpectedValueException('LLM judgment run does not exist');
        }

        return $row;
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function listRecent(int $limit = 20): array
    {
        $limit = max(1, min($limit, 100));

        return array_values($this->resourceConnection->getConnection()->fetchAll(
            $this->resourceConnection->getConnection()->select()
                ->from($this->resourceConnection->getTableName(self::JUDGMENT_TABLE))
                ->where('source_type = ?', 'LLM')
                ->order('created_at DESC')
                ->limit($limit)
        ));
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function listPending(int $limit = 20): array
    {
        $limit = max(1, min($limit, 100));

        return array_values($this->resourceConnection->getConnection()->fetchAll(
            $this->resourceConnection->getConnection()->select()
                ->from($this->resourceConnection->getTableName(self::JUDGMENT_TABLE))
                ->where('source_type = ?', 'LLM')
                ->where('state = ?', 'REMOTE_PROCESSING')
                ->order('created_at ASC')
                ->limit($limit)
        ));
    }

    private function insertAudit(
        \Magento\Framework\DB\Adapter\AdapterInterface $connection,
        string $judgmentUuid,
        string $actorId,
        string $action,
        ?string $beforeHash,
        string $afterHash,
        string $reasonCode,
        string $correlationId,
        string $createdAt
    ): void {
        $connection->insert(
            $this->resourceConnection->getTableName(self::AUDIT_TABLE),
            [
                'event_uuid' => $this->uuidGenerator->generate(),
                'actor_type' => 'ADMIN',
                'actor_id' => $actorId,
                'action' => $action,
                'target_type' => 'JUDGMENT',
                'target_uuid' => strtolower($judgmentUuid),
                'before_identity_sha256' => $beforeHash,
                'after_identity_sha256' => $afterHash,
                'result' => 'SUCCESS',
                'reason_code' => $reasonCode,
                'correlation_id' => $correlationId,
                'created_at' => $createdAt,
            ]
        );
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
            throw new InvalidArgumentException('LLM judgment identity must be a UUID');
        }
    }

    private function assertActor(int $actorId): void
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('LLM judgment action requires an admin actor');
        }
    }

    private function assertCorrelation(string $correlationId): void
    {
        if ($correlationId === '' || strlen($correlationId) > 64) {
            throw new InvalidArgumentException('LLM judgment correlation ID must contain 1 to 64 characters');
        }
    }
}
