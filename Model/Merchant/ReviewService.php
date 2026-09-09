<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Merchant;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ReviewService
{
    public function __construct(
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewRepository $reviews,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewPolicy $policy,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\CurrentBaselineCapture $capture,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\NameWeightProposal $proposal,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Admin\PreflightService $preflight,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\SnapshotPreviewService $previews,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\QuerySnapshotRepository $snapshots,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\BaselineConfigurationRepository $baselines,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\CandidateValidationService $validation,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\CandidateConfigurationRepository $candidates,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\HumanRatingQueueService $queues,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\HumanJudgmentSetFactory $judgments,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\HumanJudgmentRepository $judgmentRepository,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Experiment\HumanExperimentRunService $experiments,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\ExperimentRepository $experimentRepository,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LiveActivationRepository $live,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Activation\LiveActivationService $activation,
        private readonly \Magento\Framework\Lock\LockManagerInterface $locks,
        private readonly \Psr\Log\LoggerInterface $logger
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function start(int $storeId, int $actorId, int $days): array
    {
        if ($actorId < 1 || !in_array($days, [30, 90], true)) {
            throw new InvalidArgumentException('Choose a valid store and search period.');
        }
        try {
            if (empty($this->preflight->run()['human_workflow_ready'])) {
                throw new RuntimeException('Setup incomplete');
            }
            $parameters = ['store_id' => $storeId, 'source_window_start' => gmdate('Y-m-d H:i:s', time() - $days * 86400),
                'source_window_end' => gmdate('Y-m-d H:i:s'), 'minimum_popularity' => 1,
                'positive_result_limit' => 15, 'zero_result_limit' => 5, 'total_limit' => 20, 'include_redirects' => '0'];
            $preview = $this->previews->create($parameters);
        } catch (Throwable $exception) {
            throw new RuntimeException('Search comparisons are not available yet. Ask your search administrator to check the Workbench setup and this store view.', 0, $exception);
        }
        $entries = [];
        foreach ($preview->getEntries() as $entry) {
            $entries[] = ['hash' => $entry->getQueryHash(), 'text' => $entry->getQueryText(),
                'popularity' => $entry->getPopularity(), 'results' => $entry->getResultCount()];
        }
        return $this->reviews->create($storeId, $actorId, ['stage' => 'CHOOSE', 'parameters' => $parameters,
            'pool_hash' => $preview->getSnapshotHash(), 'entries' => $entries,
            'excluded' => $preview->getExcludedCounts(), 'ratings' => [], 'error' => null]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function act(string $id, int $actorId, int $revision, string $action, array $input, bool $canApply, int $storeId): array
    {
        $lock = 'osrw-review-' . hash('sha256', $id);
        if (!$this->locks->lock($lock, 0)) {
            throw new RuntimeException('This review is already processing. Wait a moment and reload it.');
        }
        try {
            $review = $this->reviews->get($id, $actorId);
            if ((int)$review['store_id'] !== $storeId) {
                throw new InvalidArgumentException('This review belongs to a different store view.');
            }
            if ((int)$review['revision'] !== $revision) {
                throw new RuntimeException('This review changed in another tab. Reload it before continuing.');
            }
            if (in_array($action, ['apply', 'restore'], true) && !$canApply) {
                throw new RuntimeException('Your role can review results but cannot change live search.');
            }
            $maySaveError = true;
            $data = $review['data'];
            $data['error'] = null;
            $review['data'] = $data;
            if ($action === 'prepare') {
                $this->policy->assertStage($data, 'CHOOSE', 'PREPARE');
                $review = $this->prepare($review, $input);
            } elseif ($action === 'save' || $action === 'compare') {
                $this->policy->assertStage($data, 'RATE', 'COMPARE');
                if (($data['stage'] === 'COMPARE') && $action === 'save') {
                    throw new RuntimeException('These ratings are already submitted. Resume the comparison or start a new review.');
                }
                $submitted = $input['ratings'] ?? [];
                if (!is_array($submitted)) {
                    throw new InvalidArgumentException('Ratings must belong to this review.');
                }
                if ($data['stage'] === 'RATE') {
                    $data['ratings'] = $this->policy->ratings($data['queue'], $data['ratings'], $submitted);
                    $review = $this->reviews->save($review, $data);
                }
                if ($action === 'compare') {
                    $review = $this->compare($review);
                }
            } elseif ($action === 'keep') {
                $this->policy->assertStage($data, 'CHOOSE', 'PREPARE', 'RATE', 'COMPARE', 'DECIDE');
                $data['stage'] = 'KEPT';
                $review = $this->reviews->save($review, $data);
            } elseif ($action === 'apply') {
                $this->policy->assertStage($data, 'DECIDE');
                if (($input['confirm'] ?? '') !== 'apply') {
                    throw new InvalidArgumentException('Confirm that you want to apply this change to live search.');
                }
                $id = (string)$data['experiment_uuid'];
                $current = $this->live->getCurrent((int)$review['store_id']);
                $expectedPrevious = $data['current_activation'] === 'stock' ? null : $data['current_activation'];
                if ($current?->getAction() === 'APPLY' && $current->getSourceExperimentUuid() === $id
                    && $current->getPreviousActivationUuid() === $expectedPrevious) {
                    $data['activation_uuid'] = $current->getActivationUuid();
                } else {
                    $this->assertCurrent($review, true);
                    $experiment = $this->experimentRepository->getCompleted($id);
                    if ($experiment->getState() !== 'ACCEPTED') {
                        $this->experimentRepository->accept($id, $actorId, gmdate(DATE_RFC3339), $this->correlation());
                    }
                    $data['activation_uuid'] = $this->activation->activate(
                        $id, $actorId, gmdate(DATE_RFC3339), $this->correlation(), (string)$data['current_activation']
                    );
                }
                $data['stage'] = 'APPLIED';
                $review = $this->reviews->save($review, $data);
            } elseif ($action === 'restore') {
                $this->policy->assertStage($data, 'APPLIED');
                if (($input['confirm'] ?? '') !== 'restore') {
                    throw new InvalidArgumentException('Confirm that you want to restore the previous live settings.');
                }
                $current = $this->live->getCurrent((int)$review['store_id']);
                if ($current?->getAction() === 'ROLLBACK'
                    && $current->getPreviousActivationUuid() === $data['activation_uuid']) {
                    $data['restore_uuid'] = $current->getActivationUuid();
                } else {
                    $data['restore_uuid'] = $this->live->rollback((int)$review['store_id'], $actorId,
                        gmdate(DATE_RFC3339), $this->correlation(), (string)$data['activation_uuid']);
                }
                $data['stage'] = 'RESTORED';
                $review = $this->reviews->save($review, $data);
            } else {
                throw new InvalidArgumentException('Unknown review action.');
            }
            return $review;
        } catch (Throwable $exception) {
            if (isset($review, $maySaveError)) {
                $latest = $this->reviews->get((string)$review['id'], $actorId);
                $data = $latest['data'];
                $data['error'] = $this->friendlyError($exception, $action);
                $this->reviews->save($latest, $data);
            }
            $this->logger->warning('Merchant search review action did not complete.', [
                'action' => $action, 'error_class' => $exception::class,
            ]);
            throw new RuntimeException($this->friendlyError($exception, $action), 0, $exception);
        } finally {
            $this->locks->unlock($lock);
        }
    }

    /**
     * @param array<string, mixed> $review
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function prepare(array $review, array $input): array
    {
        $data = $review['data'];
        $actor = (int)$review['actor_id'];
        if ($data['stage'] === 'CHOOSE') {
            $selected = $input['searches'] ?? [];
            if (!is_array($selected) || array_filter($selected, 'is_string') !== $selected) {
                throw new InvalidArgumentException('Choose five searches from this preview.');
            }
            $pool = $this->previews->create($data['parameters']);
            if (!hash_equals((string)$data['pool_hash'], $pool->getSnapshotHash())) {
                throw new RuntimeException('The search list changed. Refresh the list and choose the searches again.');
            }
            $preview = $this->policy->select($pool, array_values($selected));
            $approved = $preview->approve($preview->getSnapshotHash(), $actor, gmdate(DATE_RFC3339));
            $data['snapshot_uuid'] = $this->snapshots->saveApproved($preview, $approved, $this->correlation());
            $data['current_activation'] = $this->live->getCurrent((int)$review['store_id'])?->getActivationUuid() ?? 'stock';
            $data['stage'] = 'PREPARE';
            $review = $this->reviews->save($review, $data);
        }
        $this->assertCurrent($review);
        $snapshot = $this->snapshots->getApproved((string)$data['snapshot_uuid']);
        $current = $this->live->getCurrent((int)$review['store_id']);
        if (!isset($data['baseline_uuid'])) {
            $capture = $this->capture->capture($snapshot, $current);
            $data['baseline_uuid'] = $this->baselines->save($capture, (int)$review['store_id'], $actor,
                gmdate(DATE_RFC3339), $this->correlation());
            $review = $this->reviews->save($review, $data);
        }
        $baseline = $this->baselines->get((string)$data['baseline_uuid']);
        if (!isset($data['candidate_uuid'])) {
            $boosts = $this->proposal->boosts($baseline, $current?->getTransformation()['boosts'] ?? []);
            $candidate = $this->validation->build($baseline, $snapshot, $boosts);
            $data['candidate_uuid'] = $this->candidates->save($candidate, $actor, gmdate(DATE_RFC3339), $this->correlation());
            $data['boosts'] = $boosts;
            $review = $this->reviews->save($review, $data);
        }
        $data['queue'] = $this->queues->build($baseline, $this->candidates->get((string)$data['candidate_uuid']), $snapshot);
        $this->assertCurrent($review);
        $data['stage'] = 'RATE';
        return $this->reviews->save($review, $data);
    }

    /**
     * @param array<string, mixed> $review
     * @return array<string, mixed>
     */
    private function compare(array $review): array
    {
        $this->assertCurrent($review, true);
        $data = $review['data'];
        $actor = (int)$review['actor_id'];
        $data['ratings'] = $this->policy->ratings($data['queue'], $data['ratings'], [], true);
        if (!isset($data['judgment_uuid'])) {
            $baseline = $this->baselines->get((string)$data['baseline_uuid']);
            $snapshot = $this->snapshots->getApproved((string)$data['snapshot_uuid']);
            $fresh = $this->queues->build($baseline, $this->candidates->get((string)$data['candidate_uuid']), $snapshot);
            if (!$this->policy->queueMatches($data['queue'], $fresh)) {
                throw new RuntimeException('The catalog changed since this review. Refresh the comparison before continuing.');
            }
            $ratings = [];
            foreach ($data['queue'] as $item) {
                $ratings[] = ['query_hash' => $item['query_hash'], 'document_id' => $item['document_id'],
                    'rating' => $data['ratings'][$this->policy->pairKey($item['query_hash'], $item['document_id'])]];
            }
            $judgment = $this->judgments->create($snapshot, $baseline->getIndexEvidenceHash(), $ratings, $actor, gmdate(DATE_RFC3339));
            $data['judgment_uuid'] = $this->judgmentRepository->save($judgment, (string)$data['snapshot_uuid'],
                $baseline->getIndexEvidenceUuid(), $this->correlation());
            $data['stage'] = 'COMPARE';
            $review = $this->reviews->save($review, $data);
        }
        $result = $this->experiments->run((string)$data['snapshot_uuid'], (string)$data['baseline_uuid'],
            (string)$data['candidate_uuid'], (string)$data['judgment_uuid'], $actor, gmdate(DATE_RFC3339), $this->correlation());
        $this->assertCurrent($review);
        $data['experiment_uuid'] = $result->getExperimentUuid();
        $data['stage'] = 'DECIDE';
        return $this->reviews->save($review, $data);
    }

    /**
     * @param array<string, mixed> $review
     */
    private function assertCurrent(array $review, bool $verifyBaseline = false): void
    {
        $current = $this->live->getCurrent((int)$review['store_id'])?->getActivationUuid() ?? 'stock';
        if ($current !== $review['data']['current_activation']) {
            throw new RuntimeException('Live search settings changed since this review. Start a fresh comparison against the settings now in use.');
        }
        if ($verifyBaseline && isset($review['data']['baseline_uuid'], $review['data']['snapshot_uuid'])) {
            $baseline = $this->baselines->get((string)$review['data']['baseline_uuid']);
            $fresh = $this->capture->capture(
                $this->snapshots->getApproved((string)$review['data']['snapshot_uuid']),
                $this->live->getCurrent((int)$review['store_id'])
            );
            if (!hash_equals($baseline->getConfigurationHash(), $fresh->getConfigurationHash())) {
                throw new RuntimeException('Live search settings or the catalog changed since this review. Start a fresh comparison.');
            }
        }
    }

    private function correlation(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function friendlyError(Throwable $error, string $action): string
    {
        $message = $error->getMessage();
        if (str_contains(strtolower($message), 'stale') || str_contains(strtolower($message), 'index evidence')) {
            return 'Your catalog changed or could not be verified. Refresh the comparison before applying it.';
        }
        if ($error instanceof InvalidArgumentException || str_starts_with($message, 'This review')
            || str_starts_with($message, 'Live search') || str_starts_with($message, 'The search list')
            || str_starts_with($message, 'The catalog changed') || str_starts_with($message, 'Your role')) {
            return $message;
        }
        return in_array($action, ['apply', 'restore'], true)
            ? 'The live change could not be confirmed. Check the current settings before retrying.'
            : 'The comparison could not finish. Saved progress is retained and live search was not changed. Retry or ask your search administrator for help.';
    }
}
