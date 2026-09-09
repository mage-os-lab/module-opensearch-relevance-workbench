<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\BaselineConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\HumanJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\QuerySnapshotRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\RemoteArtifactRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceNameFactory;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class LlmJudgmentService
{
    public function __construct(
        private readonly QuerySnapshotRepository $snapshotRepository,
        private readonly BaselineConfigurationRepository $baselineRepository,
        private readonly CandidateConfigurationRepository $candidateRepository,
        private readonly HumanJudgmentRepository $humanJudgmentRepository,
        private readonly LlmJudgmentRepository $llmJudgmentRepository,
        private readonly RemoteArtifactRepository $remoteArtifactRepository,
        private readonly SearchRelevanceClientInterface $searchRelevanceClient,
        private readonly LlmInputMaterializer $inputMaterializer,
        private readonly LlmRunAuthorizationPolicy $authorizationPolicy,
        private readonly LlmRuntimeSettings $runtimeSettings,
        private readonly LlmRunStatePolicy $statePolicy,
        private readonly LlmJudgmentResultParser $resultParser,
        private readonly LlmCalibrationEvaluator $calibrationEvaluator,
        private readonly EffectiveJudgmentSetFactory $effectiveJudgmentSetFactory,
        private readonly OwnedResourceNameFactory $ownedResourceNameFactory,
        private readonly LlmSubmissionReconciler $submissionReconciler
    ) {
    }

    public function submit(
        LlmRunPreview $preview,
        string $confirmedEnvelopeHash,
        int $actorId,
        string $requestedAt,
        string $correlationId
    ): string {
        $envelope = $preview->getEnvelope();
        $authorization = $this->authorizationPolicy->authorize(
            $envelope->getEnvelopeHash(),
            $confirmedEnvelopeHash,
            $actorId,
            $requestedAt
        );

        if (!$this->authorizationPolicy->isFresh(
            $authorization,
            $envelope->getEnvelopeHash(),
            $actorId,
            $requestedAt
        )) {
            throw new RuntimeException('LLM spend authorization is not fresh');
        }

        $requestedDate = new DateTimeImmutable($requestedAt);
        $deadline = $requestedDate->add(new DateInterval(
            'PT' . $this->runtimeSettings->getProcessingTimeoutMinutes() . 'M'
        ));
        $judgmentUuid = $this->llmJudgmentRepository->createAuthorized(
            $envelope,
            $authorization,
            $preview->getSnapshotUuid(),
            $preview->getBaselineUuid(),
            $preview->getCandidateUuid(),
            $preview->getIndexEvidenceUuid(),
            $deadline->format(DATE_RFC3339),
            $correlationId
        );
        $row = $this->llmJudgmentRepository->get($judgmentUuid);

        if (is_string($row['remote_judgment_id'] ?? null) && $row['remote_judgment_id'] !== '') {
            return $judgmentUuid;
        }

        if (($row['state'] ?? null) !== 'AUTHORIZED') {
            throw new LlmSubmissionUncertainException($judgmentUuid);
        }

        $snapshot = $this->snapshotRepository->getApproved($preview->getSnapshotUuid());
        $baseline = $this->baselineRepository->get($preview->getBaselineUuid());
        $candidate = $this->candidateRepository->get($preview->getCandidateUuid());
        $inputs = $this->inputMaterializer->materialize(
            $preview->getSnapshotUuid(),
            $snapshot,
            $baseline,
            $candidate,
            $actorId,
            $requestedAt,
            $correlationId
        );
        if (!$this->llmJudgmentRepository->claimSubmission($judgmentUuid, $actorId, $requestedAt, $correlationId)) {
            throw new LlmSubmissionUncertainException($judgmentUuid);
        }

        try {
            $response = $this->searchRelevanceClient->createJudgment([
                'name' => $this->ownedResourceNameFactory->create('llm', $judgmentUuid),
                'description' => 'Owned MageOS relevance workbench LLM judgment',
                'type' => 'LLM_JUDGMENT',
                'modelId' => $envelope->getModelId(),
                'querySetId' => $inputs->getQuerySetId(),
                'searchConfigurationList' => $inputs->getSearchConfigurationIds(),
                'size' => $envelope->getResultDepth(),
                'tokenLimit' => $envelope->getTokenLimit(),
                'contextFields' => $envelope->getContextFields(),
                'ignoreFailure' => true,
                'llmJudgmentRatingType' => 'SCORE0_1',
                'promptTemplate' => $envelope->getPrompt(),
                'overwriteCache' => $envelope->shouldOverwriteCache(),
            ]);
            $remoteId = $this->extractUuid($response, 'judgment_id');
            $this->llmJudgmentRepository->bindSubmitted(
                $judgmentUuid,
                $remoteId,
                $actorId,
                $requestedAt,
                $correlationId
            );
        } catch (Throwable $exception) {
            throw new LlmSubmissionUncertainException($judgmentUuid, $exception);
        }

        return $judgmentUuid;
    }

    public function poll(string $judgmentUuid, string $observedAt, string $correlationId): string
    {
        $row = $this->llmJudgmentRepository->get($judgmentUuid);

        if (($row['state'] ?? null) === 'SUBMISSION_UNKNOWN') {
            $this->submissionReconciler->reconcile($judgmentUuid, $observedAt, $correlationId);
            $row = $this->llmJudgmentRepository->get($judgmentUuid);
        }

        if (($row['state'] ?? null) !== 'REMOTE_PROCESSING') {
            return (string)$row['state'];
        }

        $remoteId = $row['remote_judgment_id'] ?? null;

        if (!is_string($remoteId) || $remoteId === '') {
            throw new RuntimeException('LLM judgment has not been submitted to OpenSearch');
        }

        $response = $this->searchRelevanceClient->getJudgment($remoteId);
        $hit = $response['hits']['hits'][0] ?? null;
        $source = is_array($hit) ? ($hit['_source'] ?? null) : null;

        if (!is_array($hit) || ($hit['_id'] ?? null) !== $remoteId || !is_array($source)) {
            throw new UnexpectedValueException('Remote LLM judgment response has no source');
        }

        $snapshotUuid = $row['query_snapshot_uuid'] ?? null;

        if (!is_string($snapshotUuid)) {
            throw new UnexpectedValueException('LLM judgment has no frozen query snapshot');
        }

        try {
            $result = $this->resultParser->parse(
                $this->snapshotRepository->getApproved($snapshotUuid),
                $source
            );
        } catch (UnexpectedValueException) {
            $decision = new LlmRunStateDecision('FAILED', ['REMOTE_RESULT_INVALID']);
            return $this->llmJudgmentRepository->recordObservation(
                $judgmentUuid,
                $decision,
                [],
                [],
                $observedAt,
                $correlationId
            );
        }
        $decision = $this->statePolicy->resolve(
            (string)($source['status'] ?? 'UNKNOWN'),
            $result->getSuccessCount() + $result->getFailureCount(),
            $result->getSuccessCount(),
            $result->getFailureCount(),
            $result->getFailureCount(),
            (string)$row['processing_deadline_at'],
            $observedAt
        );
        return $this->llmJudgmentRepository->recordObservation(
            $judgmentUuid,
            $decision,
            $result->getRatings(),
            $result->getFailures(),
            $observedAt,
            $correlationId
        );
    }

    /**
     * @param list<string> $knownItemQueryHashes
     */
    public function calibrate(
        string $llmJudgmentUuid,
        string $humanJudgmentUuid,
        array $knownItemQueryHashes,
        int $actorId,
        string $reviewedAt,
        string $correlationId
    ): LlmCalibrationReport {
        $row = $this->llmJudgmentRepository->get($llmJudgmentUuid);
        $human = $this->humanJudgmentRepository->get($humanJudgmentUuid);

        if (
            $row['state'] !== 'AWAITING_CALIBRATION'
            || $human->getSourceType() !== 'HUMAN'
            || $row['query_snapshot_uuid'] !== $human->getSnapshotUuid()
            || $row['index_evidence_uuid'] !== $human->getIndexEvidenceUuid()
        ) {
            throw new InvalidArgumentException('Calibration inputs do not share one completed frozen identity');
        }

        $result = json_decode((string)$row['result_json'], true, 512, JSON_THROW_ON_ERROR);
        $llmRatings = is_array($result) && is_array($result['ratings'] ?? null)
            ? $result['ratings']
            : [];
        $llmByPair = [];

        foreach ($llmRatings as $rating) {
            if (is_array($rating)) {
                $llmByPair[(string)($rating['query_hash'] ?? '') . "\0"
                    . (string)($rating['document_id'] ?? '')] = $rating;
            }
        }

        $pairs = [];

        foreach ($human->getRatings() as $rating) {
            $llm = $llmByPair[$rating['query_hash'] . "\0" . $rating['document_id']] ?? null;

            if (!is_array($llm) || !is_numeric($llm['rating'] ?? null)) {
                continue;
            }

            $pairs[] = [
                'query_hash' => $rating['query_hash'],
                'document_id' => $rating['document_id'],
                'human_rating' => $rating['rating'],
                'llm_rating' => (float)$llm['rating'],
                'known_item' => in_array($rating['query_hash'], $knownItemQueryHashes, true),
            ];
        }

        $report = $this->calibrationEvaluator->evaluate($pairs);
        $this->materializeEffectiveJudgment(
            $llmJudgmentUuid,
            $human->getRatings(),
            $llmRatings,
            $human->getSnapshotHash(),
            $human->getIndexEvidenceHash(),
            $actorId,
            $reviewedAt,
            $correlationId
        );
        $this->llmJudgmentRepository->recordCalibration(
            $llmJudgmentUuid,
            $report,
            $actorId,
            $reviewedAt,
            $correlationId
        );

        return $report;
    }

    /**
     * @param list<array{query_hash: string, query_text: string, document_id: string, rating: float}> $humanRatings
     * @param array<array-key, mixed> $llmRatings
     */
    private function materializeEffectiveJudgment(
        string $judgmentUuid,
        array $humanRatings,
        array $llmRatings,
        string $snapshotHash,
        string $indexEvidenceHash,
        int $actorId,
        string $createdAt,
        string $correlationId
    ): void {
        $normalizedLlmRatings = [];

        foreach ($llmRatings as $rating) {
            if (
                is_array($rating)
                && is_string($rating['query_hash'] ?? null)
                && is_string($rating['query_text'] ?? null)
                && is_string($rating['document_id'] ?? null)
                && is_numeric($rating['rating'] ?? null)
            ) {
                $normalizedLlmRatings[] = [
                    'query_hash' => $rating['query_hash'],
                    'query_text' => $rating['query_text'],
                    'document_id' => $rating['document_id'],
                    'rating' => (float)$rating['rating'],
                ];
            }
        }

        $effective = $this->effectiveJudgmentSetFactory->create(
            $snapshotHash,
            $indexEvidenceHash,
            $normalizedLlmRatings,
            $humanRatings
        );
        $this->llmJudgmentRepository->saveEffectiveRatings(
            $judgmentUuid,
            $effective,
            $actorId,
            $createdAt,
            $correlationId
        );
        $existingRemoteId = $this->remoteArtifactRepository->getEffectiveJudgmentId($judgmentUuid);

        if ($existingRemoteId !== null) {
            return;
        }

        $response = $this->searchRelevanceClient->createJudgment([
            'name' => $this->ownedResourceNameFactory->create('effective', $judgmentUuid),
            'description' => 'Owned effective LLM judgment with merchant overrides',
            'type' => 'IMPORT_JUDGMENT',
            'judgmentRatings' => $effective->getRemoteJudgmentRatings(),
        ]);
        $remoteId = $this->extractUuid($response, 'judgment_id');
        $this->remoteArtifactRepository->bindEffectiveJudgmentId(
            $judgmentUuid,
            $remoteId,
            $actorId,
            $createdAt,
            $correlationId
        );
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractUuid(array $response, string $field): string
    {
        $value = $response[$field] ?? null;

        if (
            !is_string($value)
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $value) !== 1
        ) {
            throw new UnexpectedValueException('Remote LLM judgment creation returned no UUID');
        }

        return strtolower($value);
    }
}
