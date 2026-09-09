<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use InvalidArgumentException;
use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\EffectiveJudgmentSet;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\EffectiveJudgmentSetFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmCalibrationEvaluator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmInputMaterializer;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentResultParser;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunAuthorizationPolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunStateDecision;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunStatePolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRuntimeSettings;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\PersistedHumanJudgment;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\BaselineConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\HumanJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\QuerySnapshotRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\RemoteArtifactRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\ApprovedQuerySnapshot;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceNameFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class LlmJudgmentServiceTest extends TestCase
{
    private const LLM_UUID = '11111111-1111-4111-8111-111111111111';
    private const HUMAN_UUID = '22222222-2222-4222-8222-222222222222';
    private const SNAPSHOT_UUID = '33333333-3333-4333-8333-333333333333';
    private const EVIDENCE_UUID = '44444444-4444-4444-8444-444444444444';
    private const EFFECTIVE_UUID = '55555555-5555-4555-8555-555555555555';

    private HumanJudgmentRepository&MockObject $humanRepository;
    private LlmJudgmentRepository&MockObject $llmRepository;
    private RemoteArtifactRepository&MockObject $remoteRepository;
    private SearchRelevanceClientInterface&MockObject $client;
    private EffectiveJudgmentSetFactory&MockObject $effectiveFactory;

    protected function setUp(): void
    {
        $this->humanRepository = $this->createMock(HumanJudgmentRepository::class);
        $this->llmRepository = $this->createMock(LlmJudgmentRepository::class);
        $this->remoteRepository = $this->createMock(RemoteArtifactRepository::class);
        $this->client = $this->createMock(SearchRelevanceClientInterface::class);
        $this->effectiveFactory = $this->createMock(EffectiveJudgmentSetFactory::class);
    }

    public function testInvalidRemoteResultBecomesTerminalFailedState(): void
    {
        $remoteUuid = '66666666-6666-4666-8666-666666666666';
        $observedAt = '2026-08-29T12:00:00+00:00';
        $correlationId = 'phase2-invalid-result';
        $snapshotRepository = $this->createMock(QuerySnapshotRepository::class);
        $statePolicy = $this->createMock(LlmRunStatePolicy::class);
        $resultParser = $this->createMock(LlmJudgmentResultParser::class);
        $this->humanRepository->expects(self::never())->method('get');
        $this->remoteRepository->expects(self::never())->method('getEffectiveJudgmentId');
        $this->effectiveFactory->expects(self::never())->method('create');
        $this->llmRepository->expects(self::once())->method('get')->willReturn([
            'state' => 'REMOTE_PROCESSING',
            'remote_judgment_id' => $remoteUuid,
            'query_snapshot_uuid' => self::SNAPSHOT_UUID,
            'processing_deadline_at' => '2026-08-29T12:30:00+00:00',
        ]);
        $this->client->expects(self::once())->method('getJudgment')->with($remoteUuid)->willReturn([
            'hits' => ['hits' => [[
                '_id' => $remoteUuid,
                '_source' => ['status' => 'COMPLETED', 'judgmentRatings' => []],
            ]]],
        ]);
        $snapshotRepository->expects(self::once())
            ->method('getApproved')
            ->with(self::SNAPSHOT_UUID)
            ->willReturn($this->createStub(ApprovedQuerySnapshot::class));
        $resultParser->expects(self::once())
            ->method('parse')
            ->willThrowException(new UnexpectedValueException('Invalid remote rating'));
        $statePolicy->expects(self::never())->method('resolve');
        $this->llmRepository->expects(self::once())
            ->method('recordObservation')
            ->with(
                self::LLM_UUID,
                self::callback(static fn (LlmRunStateDecision $decision): bool =>
                    $decision->getState() === 'FAILED'
                    && $decision->getReasonCodes() === ['REMOTE_RESULT_INVALID']),
                [],
                [],
                $observedAt,
                $correlationId
            )->willReturn('FAILED');

        self::assertSame(
            'FAILED',
            $this->service($snapshotRepository, $statePolicy, $resultParser)->poll(
                self::LLM_UUID,
                $observedAt,
                $correlationId
            )
        );
    }

    public function testCalibrationRejectsAnEffectiveLlmSetAsTheHumanReference(): void
    {
        $this->llmRepository->expects(self::once())->method('get')->willReturn($this->llmRow([]));
        $this->humanRepository->expects(self::once())
            ->method('get')
            ->willReturn($this->humanJudgment([], 'LLM'));
        $this->remoteRepository->expects(self::never())->method('getEffectiveJudgmentId');
        $this->client->expects(self::never())->method('createJudgment');
        $this->effectiveFactory->expects(self::never())->method('create');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Calibration inputs do not share one completed frozen identity');

        $this->service()->calibrate(
            self::LLM_UUID,
            self::HUMAN_UUID,
            [],
            7,
            '2026-08-29T12:00:00+00:00',
            'phase2-human-only'
        );
    }

    public function testCalibrationRetryReusesTheBoundEffectiveJudgment(): void
    {
        $ratings = $this->ratings();
        $effective = new EffectiveJudgmentSet(
            str_repeat('a', 64),
            str_repeat('b', 64),
            array_map(static fn (array $rating): array => $rating + ['source' => 'HUMAN_OVERRIDE'], $ratings),
            count($ratings),
            str_repeat('c', 64)
        );
        $this->llmRepository->method('get')->willReturn($this->llmRow($ratings));
        $this->humanRepository->expects(self::once())
            ->method('get')
            ->willReturn($this->humanJudgment($ratings, 'HUMAN'));
        $this->effectiveFactory->expects(self::once())
            ->method('create')
            ->willReturn($effective);
        $this->llmRepository->expects(self::once())
            ->method('saveEffectiveRatings')
            ->with(self::LLM_UUID, $effective, 7);
        $this->remoteRepository->expects(self::once())
            ->method('getEffectiveJudgmentId')
            ->with(self::LLM_UUID)
            ->willReturn(self::EFFECTIVE_UUID);
        $this->client->expects(self::never())->method('createJudgment');
        $this->remoteRepository->expects(self::never())->method('bindEffectiveJudgmentId');
        $this->llmRepository->expects(self::once())->method('recordCalibration');

        $report = $this->service()->calibrate(
            self::LLM_UUID,
            self::HUMAN_UUID,
            [],
            7,
            '2026-08-29T12:00:00+00:00',
            'phase2-idempotent'
        );

        self::assertSame('CALIBRATED', $report->getEligibility());
    }

    private function service(
        ?QuerySnapshotRepository $snapshotRepository = null,
        ?LlmRunStatePolicy $statePolicy = null,
        ?LlmJudgmentResultParser $resultParser = null
    ): LlmJudgmentService
    {
        return new LlmJudgmentService(
            $snapshotRepository ?? $this->createStub(QuerySnapshotRepository::class),
            $this->createStub(BaselineConfigurationRepository::class),
            $this->createStub(CandidateConfigurationRepository::class),
            $this->humanRepository,
            $this->llmRepository,
            $this->remoteRepository,
            $this->client,
            $this->createStub(LlmInputMaterializer::class),
            $this->createStub(LlmRunAuthorizationPolicy::class),
            $this->createStub(LlmRuntimeSettings::class),
            $statePolicy ?? $this->createStub(LlmRunStatePolicy::class),
            $resultParser ?? $this->createStub(LlmJudgmentResultParser::class),
            new LlmCalibrationEvaluator(),
            $this->effectiveFactory,
            new OwnedResourceNameFactory(),
            $this->createStub(\MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmSubmissionReconciler::class)
        );
    }

    /**
     * @param list<array{query_hash: string, query_text: string, document_id: string, rating: float}> $ratings
     * @return array<string, mixed>
     */
    private function llmRow(array $ratings): array
    {
        return [
            'state' => 'AWAITING_CALIBRATION',
            'query_snapshot_uuid' => self::SNAPSHOT_UUID,
            'index_evidence_uuid' => self::EVIDENCE_UUID,
            'result_json' => json_encode(['ratings' => $ratings], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param list<array{query_hash: string, query_text: string, document_id: string, rating: float}> $ratings
     */
    private function humanJudgment(array $ratings, string $sourceType): PersistedHumanJudgment
    {
        return new PersistedHumanJudgment(
            self::HUMAN_UUID,
            self::SNAPSHOT_UUID,
            self::EVIDENCE_UUID,
            str_repeat('a', 64),
            str_repeat('b', 64),
            $ratings,
            str_repeat('c', 64),
            7,
            '2026-08-29T11:00:00+00:00',
            null,
            $sourceType
        );
    }

    /**
     * @return list<array{query_hash: string, query_text: string, document_id: string, rating: float}>
     */
    private function ratings(): array
    {
        $ratings = [];

        for ($query = 0; $query < 20; $query++) {
            for ($document = 0; $document < 5; $document++) {
                $ratings[] = [
                    'query_hash' => hash('sha256', 'query-' . $query),
                    'query_text' => 'query ' . $query,
                    'document_id' => 'doc-' . $query . '-' . $document,
                    'rating' => [0.0, 0.5, 1.0][($query + $document) % 3],
                ];
            }
        }

        return $ratings;
    }
}
