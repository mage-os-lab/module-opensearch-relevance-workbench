<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\JudgmentHistoryStoreResolver;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreContext;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreViewLabeler;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\RunnableCandidateProvider;
use MageOS\OpenSearchRelevanceWorkbench\Model\Experiment\ExperimentEvidenceService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRuntimeSettings;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\BaselineConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\HumanJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LiveActivationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\QuerySnapshotRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\ExperimentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\ProposalRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\SnapshotScheduleRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceCleanupPreviewService;
use Throwable;

class Workbench extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly DataPersistorInterface $dataPersistor,
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly StoreViewLabeler $storeViewLabeler,
        private readonly StoreContext $storeContext,
        private readonly JudgmentHistoryStoreResolver $judgmentHistoryStoreResolver,
        private readonly QuerySnapshotRepository $snapshotRepository,
        private readonly BaselineConfigurationRepository $baselineRepository,
        private readonly CandidateConfigurationRepository $candidateRepository,
        private readonly RunnableCandidateProvider $runnableCandidateProvider,
        private readonly HumanJudgmentRepository $humanJudgmentRepository,
        private readonly LlmJudgmentRepository $llmJudgmentRepository,
        private readonly LlmRuntimeSettings $llmRuntimeSettings,
        private readonly ExperimentRepository $experimentRepository,
        private readonly ProposalRepository $proposalRepository,
        private readonly ExperimentEvidenceService $experimentEvidenceService,
        private readonly SnapshotScheduleRepository $snapshotScheduleRepository,
        private readonly OwnedResourceCleanupPreviewService $cleanupPreviewService,
        private readonly LiveActivationRepository $liveActivationRepository,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function getPreflightResult(): array
    {
        $result = $this->dataPersistor->get('osrw_preflight_result');
        $this->dataPersistor->clear('osrw_preflight_result');

        return is_array($result) ? $result : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSnapshotPreview(): array
    {
        $preview = $this->dataPersistor->get('osrw_snapshot_preview');
        $this->dataPersistor->clear('osrw_snapshot_preview');

        return is_array($preview) ? $preview : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getRatingQueue(): array
    {
        $queue = $this->dataPersistor->get('osrw_rating_queue');
        $this->dataPersistor->clear('osrw_rating_queue');

        return is_array($queue) ? $queue : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getLlmRunPreview(): array
    {
        $preview = $this->dataPersistor->get('osrw_llm_run_preview');
        $this->dataPersistor->clear('osrw_llm_run_preview');

        return is_array($preview) ? $preview : [];
    }

    /**
     * @return list<StoreInterface>
     */
    public function getStoreViews(): array
    {
        $stores = array_filter(
            $this->storeRepository->getList(),
            static fn (StoreInterface $store): bool =>
                (int)$store->getId() > 0 && (int)$store->getIsActive() === 1
        );

        usort(
            $stores,
            static fn (StoreInterface $left, StoreInterface $right): int =>
                strcmp((string)$left->getName(), (string)$right->getName())
        );

        return $stores;
    }

    public function getStoreViewLabel(int $storeId): string
    {
        return $this->storeViewLabeler->label($storeId);
    }

    public function getSelectedStoreId(): int
    {
        return $this->storeContext->getSelectedStoreId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentSnapshots(): array
    {
        return $this->recentStoreRows($this->snapshotRepository->listRecent(100));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentBaselines(): array
    {
        $baselines = $this->baselineRepository->listRecent(100);

        foreach ($baselines as &$baseline) {
            $transformation = json_decode(
                (string)($baseline['transformation_json'] ?? ''),
                true
            );
            $fieldCapabilities = is_array($transformation)
                && is_array($transformation['field_capabilities'] ?? null)
                    ? $transformation['field_capabilities']
                    : [];
            $baseline['candidate_fields'] = array_keys($fieldCapabilities);
        }
        unset($baseline);

        return $this->recentStoreRows($baselines);
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function getRecentCandidates(): array
    {
        return $this->recentStoreRows($this->candidateRepository->listRecent(100));
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function getRunnableCandidates(): array
    {
        return $this->recentStoreRows($this->runnableCandidateProvider->listRecent(100));
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function getRecentHumanJudgments(): array
    {
        return $this->recentStoreRows(
            $this->judgmentHistoryStoreResolver->addStoreIds(
                $this->humanJudgmentRepository->listRecent(100)
            )
        );
    }

    /**
     * @return list<array{
     *     snapshot_uuid: string,
     *     baseline_uuid: string,
     *     candidate_uuid: string,
     *     judgment_uuid: string,
     *     store_id: int
     * }>
     */
    public function getEligibleExperimentInputs(): array
    {
        $inputs = [];
        $judgmentRows = $this->humanJudgmentRepository->listRecent(100);

        foreach ($this->llmJudgmentRepository->listRecent(100) as $llmRow) {
            if (
                (string)$llmRow['state'] === 'CALIBRATED'
                && is_string($llmRow['effective_imported_judgment_id'] ?? null)
                && $llmRow['effective_imported_judgment_id'] !== ''
            ) {
                $judgmentRows[] = ['judgment_uuid' => (string)$llmRow['judgment_uuid']];
            }
        }

        foreach ($this->storeContext->filterRows($this->candidateRepository->listRecent(100)) as $candidateRow) {
            try {
                $candidate = $this->candidateRepository->get(
                    (string)$candidateRow['configuration_uuid']
                );
                $baseline = $this->baselineRepository->get($candidate->getParentBaselineUuid());

                foreach ($judgmentRows as $judgmentRow) {
                    $judgment = $this->humanJudgmentRepository->get(
                        (string)$judgmentRow['judgment_uuid']
                    );

                    if ($judgment->getIndexEvidenceUuid() !== $baseline->getIndexEvidenceUuid()) {
                        continue;
                    }

                    $snapshot = $this->snapshotRepository->getApproved($judgment->getSnapshotUuid());

                    if ($snapshot->getStoreId() !== $baseline->getStoreId()) {
                        continue;
                    }

                    $inputs[] = [
                        'snapshot_uuid' => $judgment->getSnapshotUuid(),
                        'baseline_uuid' => $baseline->getConfigurationUuid(),
                        'candidate_uuid' => $candidate->getConfigurationUuid(),
                        'judgment_uuid' => $judgment->getJudgmentUuid(),
                        'store_id' => $baseline->getStoreId(),
                    ];
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $this->storeContext->filterRows($inputs);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentExperiments(): array
    {
        $experiments = $this->experimentRepository->listRecent(100);

        foreach ($experiments as &$experiment) {
            $aggregate = json_decode((string)$experiment['aggregate_result_json'], true);
            $reasons = json_decode((string)$experiment['reason_codes_json'], true);
            $experiment['aggregate'] = is_array($aggregate) ? $aggregate : [];
            $experiment['reason_codes'] = is_array($reasons) ? $reasons : [];
        }
        unset($experiment);

        return $this->recentStoreRows($experiments);
    }

    /**
     * @return list<array<string, int|string>>
     */
    public function getRecentProposals(): array
    {
        return $this->recentStoreRows($this->proposalRepository->listRecent(100));
    }

    public function canPreviewQueryData(): bool
    {
        return $this->_authorization->isAllowed(
            'MageOS_OpenSearchRelevanceWorkbench::preview_queries'
        );
    }

    public function canManageSettings(): bool
    {
        return $this->_authorization->isAllowed(
            'MageOS_OpenSearchRelevanceWorkbench::manage_settings'
        );
    }

    public function canAuthorizePaidJudgments(): bool
    {
        return $this->_authorization->isAllowed(
            'MageOS_OpenSearchRelevanceWorkbench::authorize_paid_judgments'
        );
    }

    public function isLlmWorkflowConfigured(): bool
    {
        try {
            return $this->llmRuntimeSettings->isEnabled()
                && $this->llmRuntimeSettings->getAllowlistedModels() !== [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, array{display_name: string, provider: string}>
     */
    public function getAllowlistedLlmModels(): array
    {
        try {
            return $this->llmRuntimeSettings->getAllowlistedModels();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentLlmJudgments(): array
    {
        $runs = $this->llmJudgmentRepository->listRecent(100);

        foreach ($runs as &$run) {
            $reasons = json_decode((string)($run['state_reason_codes_json'] ?? ''), true);
            $calibration = json_decode((string)($run['calibration_json'] ?? ''), true);
            $run['reason_codes'] = is_array($reasons) ? $reasons : [];
            $run['calibration'] = is_array($calibration) ? $calibration : [];
        }
        unset($run);

        return $this->recentStoreRows(
            $this->judgmentHistoryStoreResolver->addStoreIds($runs)
        );
    }

    /**
     * @return list<array{llm_judgment_uuid: string, human_judgment_uuid: string}>
     */
    public function getLlmCalibrationInputs(): array
    {
        $inputs = [];

        $llmRuns = $this->storeContext->filterRows(
            $this->judgmentHistoryStoreResolver->addStoreIds(
                $this->llmJudgmentRepository->listRecent(100)
            )
        );

        foreach ($llmRuns as $llm) {
            if ((string)$llm['state'] !== 'AWAITING_CALIBRATION') {
                continue;
            }

            foreach ($this->humanJudgmentRepository->listRecent(100) as $humanRow) {
                try {
                    $human = $this->humanJudgmentRepository->get((string)$humanRow['judgment_uuid']);

                    if (
                        (string)$llm['query_snapshot_uuid'] === $human->getSnapshotUuid()
                        && (string)$llm['index_evidence_uuid'] === $human->getIndexEvidenceUuid()
                    ) {
                        $inputs[] = [
                            'llm_judgment_uuid' => (string)$llm['judgment_uuid'],
                            'human_judgment_uuid' => $human->getJudgmentUuid(),
                        ];
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return $inputs;
    }

    public function canApproveSnapshots(): bool
    {
        return $this->_authorization->isAllowed(
            'MageOS_OpenSearchRelevanceWorkbench::approve_snapshots'
        );
    }

    public function canPreviewOwnedResourceCleanup(): bool
    {
        return $this->_authorization->isAllowed(
            'MageOS_OpenSearchRelevanceWorkbench::cleanup_remote_resources'
        );
    }

    public function canApplyLiveConfiguration(): bool
    {
        return $this->_authorization->isAllowed(
            'MageOS_OpenSearchRelevanceWorkbench::apply_live_configuration'
        );
    }

    /**
     * @return list<array{
     *     experiment_uuid: string,
     *     store_id: int,
     *     expected_current_activation_uuid: string,
     *     candidate_uuid: string,
     *     candidate_sha256: string,
     *     index_evidence_sha256: string,
     *     transformation: array{type: string, boosts: array<string, float>}
     * }>
     */
    public function getActivationCandidates(): array
    {
        $candidates = [];

        foreach ($this->experimentRepository->listRecent(100) as $row) {
            if ((string)$row['state'] !== 'ACCEPTED' || (string)$row['eligibility'] !== 'WINNER') {
                continue;
            }

            try {
                $experiment = $this->experimentRepository->getCompleted((string)$row['experiment_uuid']);
                $identities = $experiment->getInputIdentities();
                $candidateUuid = $identities['candidate_configuration_uuid'] ?? null;

                if (!is_string($candidateUuid) || $candidateUuid === '') {
                    continue;
                }

                $candidate = $this->candidateRepository->get($candidateUuid);
                $current = $this->liveActivationRepository->getCurrent($experiment->getStoreId());

                if (
                    $current !== null
                    && $current->getCandidateUuid() === $candidate->getConfigurationUuid()
                    && $current->getCandidateHash() === $candidate->getConfigurationHash()
                    && $current->getIndexEvidenceHash() === (string)($identities['index_evidence_sha256'] ?? '')
                    && $current->getTransformation() === $candidate->getTransformation()
                ) {
                    continue;
                }

                $candidates[] = [
                    'experiment_uuid' => $experiment->getExperimentUuid(),
                    'store_id' => $experiment->getStoreId(),
                    'expected_current_activation_uuid' => $current?->getActivationUuid() ?? 'stock',
                    'candidate_uuid' => $candidate->getConfigurationUuid(),
                    'candidate_sha256' => $candidate->getConfigurationHash(),
                    'index_evidence_sha256' => (string)($identities['index_evidence_sha256'] ?? ''),
                    'transformation' => $candidate->getTransformation(),
                ];
            } catch (Throwable) {
                continue;
            }
        }

        return $this->storeContext->filterRows($candidates);
    }

    /**
     * @param array<string, mixed> $preflight
     * @param array<string, mixed> $preview
     * @param list<array<string, mixed>> $liveStates
     * @param list<array<string, mixed>> $activationCandidates
     * @param list<array<string, int|string|null>> $runnableCandidates
     * @return array{recommended_step: string, states: array<string, string>}
     */
    public function getWorkflowProgress(
        array $preflight,
        array $preview,
        array $liveStates,
        array $activationCandidates,
        array $runnableCandidates
    ): array {
        $approvedSnapshots = array_values(array_filter(
            $this->storeContext->filterRows($this->snapshotRepository->listRecent(100)),
            static fn (array $snapshot): bool =>
                (string)$snapshot['status'] === 'APPROVED'
                && (int)$snapshot['selected_count'] >= 5
        ));
        $approvedStores = array_fill_keys(array_map(
            static fn (array $snapshot): int => (int)$snapshot['store_id'],
            $approvedSnapshots
        ), true);
        // Query snapshots are store-scoped demand sets. Their index identity is
        // intentionally bound later, when a judgment is created for a baseline.
        $hasRunnableCandidate = count(array_filter(
            $runnableCandidates,
            static fn (array $candidate): bool =>
                (string)$candidate['validation_state'] === 'VALID'
                && isset($approvedStores[(int)$candidate['store_id']])
        )) > 0;
        $eligibleInputs = $this->getEligibleExperimentInputs();
        $hasAcceptedWinner = $this->hasAcceptedWinnerForInputs($eligibleInputs);
        $hasLiveCandidate = count(array_filter(
            $liveStates,
            static fn (array $state): bool => ($state['transformation']['type'] ?? 'STOCK') !== 'STOCK'
        )) > 0;
        $hasDurableProgress = $approvedSnapshots !== []
            || $hasRunnableCandidate
            || $eligibleInputs !== []
            || $hasAcceptedWinner
            || $hasLiveCandidate;
        $preflightBlocked = $preflight !== [] && empty($preflight['human_workflow_ready']);
        $complete = [
            'readiness' => !$preflightBlocked && (
                !empty($preflight['human_workflow_ready'])
                || $preview !== []
                || $hasDurableProgress
            ),
            'snapshot' => $approvedSnapshots !== [],
            'tune' => $hasRunnableCandidate,
            'judge' => $eligibleInputs !== [],
            'compare' => $hasAcceptedWinner || $hasLiveCandidate,
            'activate' => $hasLiveCandidate && $activationCandidates === [],
        ];
        $recommendedStep = 'activate';

        foreach (['readiness', 'snapshot', 'tune', 'judge', 'compare', 'activate'] as $step) {
            if (!$complete[$step]) {
                $recommendedStep = $step;
                break;
            }
        }

        if ($activationCandidates !== []) {
            $complete['activate'] = false;
            $recommendedStep = 'activate';
        }

        $states = [];

        foreach ($complete as $step => $isComplete) {
            $states[$step] = $isComplete ? 'complete' : ($step === $recommendedStep ? 'current' : 'pending');
        }

        return ['recommended_step' => $recommendedStep, 'states' => $states];
    }

    /**
     * @return list<array{
     *     store_id: int,
     *     store_name: string,
     *     activation_uuid: string|null,
     *     candidate_uuid: string|null,
     *     transformation: array{type: string, boosts?: array<string, float>},
     *     index_evidence_sha256: string|null,
     *     target_alias: string|null,
     *     actor_id: int|null,
     *     created_at: string|null
     * }>
     */
    public function getLiveStates(): array
    {
        $states = [];

        foreach ($this->getStoreViews() as $store) {
            $storeId = (int)$store->getId();

            if (!$this->storeContext->allows($storeId)) {
                continue;
            }

            try {
                $activation = $this->liveActivationRepository->getCurrent($storeId);
            } catch (Throwable) {
                $activation = null;
            }

            $states[] = [
                'store_id' => $storeId,
                'store_name' => (string)$store->getName(),
                'activation_uuid' => $activation?->getActivationUuid(),
                'candidate_uuid' => $activation?->getCandidateUuid(),
                'transformation' => $activation?->getTransformation() ?? ['type' => 'STOCK'],
                'index_evidence_sha256' => $activation?->getIndexEvidenceHash(),
                'target_alias' => $activation?->getTargetAlias(),
                'actor_id' => $activation?->getActorId(),
                'created_at' => $activation?->getCreatedAt(),
            ];
        }

        return $states;
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function getRecentLiveActivations(): array
    {
        return $this->recentStoreRows($this->liveActivationRepository->listRecent(100));
    }

    /**
     * @return list<array{
     *     local_uuid: string,
     *     remote_id: string,
     *     resource_type: string,
     *     resource_kind: string,
     *     remote_name: string|null,
     *     eligible: bool,
     *     reason_codes: list<string>
     * }>
     */
    public function getOwnedResourceCleanupPreview(): array
    {
        if (!$this->canPreviewOwnedResourceCleanup()) {
            return [];
        }

        return $this->cleanupPreviewService->preview();
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function getSnapshotSchedules(): array
    {
        return $this->recentStoreRows($this->snapshotScheduleRepository->listRecent(100));
    }

    /**
     * @return list<array{query_text: string, popularity: int, result_count: int}>
     */
    public function getDraftReviewEntries(string $snapshotUuid): array
    {
        return $this->snapshotRepository->getDraftReviewEntries($snapshotUuid);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentExperimentEvidence(): array
    {
        $details = [];

        foreach ($this->storeContext->filterRows($this->experimentRepository->listRecent(100)) as $experiment) {
            if (!in_array((string)$experiment['state'], ['LOCAL_EVIDENCE_READY', 'ACCEPTED'], true)) {
                continue;
            }

            try {
                $details[] = $this->experimentEvidenceService->build(
                    (string)$experiment['experiment_uuid']
                );
            } catch (Throwable) {
                $details[] = [
                    'experiment_uuid' => (string)$experiment['experiment_uuid'],
                    'store_id' => (int)$experiment['store_id'],
                    'state' => (string)$experiment['state'],
                    'eligibility' => (string)$experiment['eligibility'],
                    'index_state' => 'UNAVAILABLE',
                    'product_context_state' => 'UNAVAILABLE',
                    'queries' => [],
                    'regressions' => [],
                ];
            }

            if (count($details) === 3) {
                break;
            }
        }

        return $details;
    }

    /**
     * @return list<array<string, int|string|null>>
     */
    public function getEligibleSnapshots(int $storeId): array
    {
        return array_values(array_filter(
            $this->snapshotRepository->listRecent(100),
            static fn (array $snapshot): bool =>
                (int)$snapshot['store_id'] === $storeId
                && (string)$snapshot['status'] === 'APPROVED'
                && (int)$snapshot['selected_count'] >= 5
        ));
    }

    public function getDefaultWindowStart(): string
    {
        return gmdate('Y-m-d\T00:00', strtotime('-90 days'));
    }

    public function getDefaultWindowEnd(): string
    {
        return gmdate('Y-m-d\T23:59');
    }

    public function getDefaultScheduleFirstRun(): string
    {
        return gmdate('Y-m-d\T02:00', strtotime('+1 day'));
    }

    /**
     * @param list<array{
     *     snapshot_uuid: string,
     *     baseline_uuid: string,
     *     candidate_uuid: string,
     *     judgment_uuid: string,
     *     store_id: int
     * }> $inputs
     */
    private function hasAcceptedWinnerForInputs(array $inputs): bool
    {
        $eligible = [];

        foreach ($inputs as $input) {
            $eligible[$this->workflowInputKey(
                $input['snapshot_uuid'],
                $input['baseline_uuid'],
                $input['candidate_uuid'],
                $input['judgment_uuid']
            )] = true;
        }

        if ($eligible === []) {
            return false;
        }

        foreach ($this->experimentRepository->listRecent(100) as $row) {
            if ((string)$row['state'] !== 'ACCEPTED' || (string)$row['eligibility'] !== 'WINNER') {
                continue;
            }

            try {
                $identities = $this->experimentRepository
                    ->getCompleted((string)$row['experiment_uuid'])
                    ->getInputIdentities();
                $key = $this->workflowInputKey(
                    (string)($identities['query_snapshot_id'] ?? ''),
                    (string)($identities['baseline_configuration_uuid'] ?? ''),
                    (string)($identities['candidate_configuration_uuid'] ?? ''),
                    (string)($identities['judgment_uuid'] ?? '')
                );

                if (isset($eligible[$key])) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    private function workflowInputKey(
        string $snapshotUuid,
        string $baselineUuid,
        string $candidateUuid,
        string $judgmentUuid
    ): string {
        return strtolower(implode(':', [$snapshotUuid, $baselineUuid, $candidateUuid, $judgmentUuid]));
    }

    /**
     * @template T of array<string, mixed>
     * @param list<T> $rows
     * @return list<T>
     */
    private function recentStoreRows(array $rows, int $limit = 20): array
    {
        return array_slice($this->storeContext->filterRows($rows), 0, $limit);
    }
}
