<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Block\Adminhtml;

class Merchant extends \Magento\Backend\Block\Template
{
    /** @var array<string, mixed>|null */
    private ?array $screen = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        \Magento\Backend\Block\Template\Context $context,
        private readonly \Magento\Store\Api\StoreRepositoryInterface $stores,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreViewLabeler $labels,
        private readonly \Magento\Backend\Model\Auth\Session $auth,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewRepository $reviews,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewPolicy $policy,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ProductCards $cards,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LiveActivationRepository $live,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\ExperimentRepository $experiments,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Experiment\ExperimentEvidenceService $evidence,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function getScreen(): array
    {
        if ($this->screen !== null) {
            return $this->screen;
        }
        $screen = ['stores' => [], 'store_id' => 0, 'store_label' => '', 'review' => null, 'live' => null,
            'groups' => [], 'query_page' => 0, 'rated' => 0, 'total' => 0, 'cards' => [], 'comparison' => null,
            'applied_pending' => false, 'restored_pending' => false, 'history' => [], 'can_apply' => false, 'can_restore' => false, 'error' => null];
        try {
            foreach ($this->stores->getList() as $store) {
                if ((int)$store->getId() > 0 && (int)$store->getIsActive() === 1) {
                    $screen['stores'][(int)$store->getId()] = $this->labels->label((int)$store->getId());
                }
            }
            $requested = $this->getRequest()->getParam('store_id', array_key_first($screen['stores']) ?? 0);
            if (!is_scalar($requested) || !ctype_digit((string)$requested) || !isset($screen['stores'][(int)$requested])) {
                throw new \RuntimeException('Choose an active store view to review its search results.');
            }
            $storeId = (int)$requested;
            $screen['store_id'] = $storeId;
            $screen['store_label'] = $screen['stores'][$storeId];
            $screen['live'] = $this->live->getCurrent($storeId);
            $actor = (int)($this->auth->getUser()?->getId() ?? 0);
            $screen['history'] = $this->reviews->recent($storeId, $actor);
            $id = $this->getRequest()->getParam('review_id');
            $review = is_string($id) && $id !== '' ? $this->reviews->get($id, $actor) : $this->reviews->latest($storeId, $actor);
            if ($review === null) {
                return $this->screen = $screen;
            }
            if ((int)$review['store_id'] !== $storeId) {
                throw new \RuntimeException('This review belongs to a different store view. Select that store to continue.');
            }
            $screen['review'] = $review;
            $data = $review['data'];
            $groups = [];
            foreach ($data['queue'] ?? [] as $item) {
                $key = $this->policy->pairKey($item['query_hash'], $item['document_id']);
                $groups[$item['query_hash']]['text'] = $item['query_text'];
                $groups[$item['query_hash']]['items'][] = $item + ['key' => $key];
                $groups[$item['query_hash']]['complete'] = ($groups[$item['query_hash']]['complete'] ?? true)
                    && array_key_exists($key, $data['ratings']);
            }
            $screen['groups'] = array_values($groups);
            $page = 0;
            foreach ($screen['groups'] as $index => $group) {
                if (!$group['complete']) {
                    $page = $index;
                    break;
                }
            }
            $requestedPage = $this->getRequest()->getParam('query');
            if (is_scalar($requestedPage) && ctype_digit((string)$requestedPage)) {
                $page = min(max(0, (int)$requestedPage), max(0, count($groups) - 1));
            }
            $screen['query_page'] = $page;
            $screen['total'] = count($data['queue'] ?? []);
            $screen['rated'] = count($data['ratings'] ?? []);
            if ($data['stage'] === 'RATE') {
                try {
                    $screen['cards'] = $this->cards->get($storeId, array_map(
                        static fn (array $item): string => (string)$item['document_id'],
                        $screen['groups'][$page]['items'] ?? []
                    ));
                } catch (\Throwable) {
                    $screen['cards'] = [];
                }
            }
            $currentId = $screen['live']?->getActivationUuid() ?? 'stock';
            $screen['restored_pending'] = $data['stage'] === 'APPLIED'
                && $screen['live']?->getAction() === 'ROLLBACK'
                && $screen['live']->getPreviousActivationUuid() === ($data['activation_uuid'] ?? '');
            $screen['can_restore'] = $screen['restored_pending'] && $this->canChangeLive() || $data['stage'] === 'APPLIED'
                && $currentId === ($data['activation_uuid'] ?? '') && $this->canChangeLive();
            if ($data['stage'] === 'DECIDE') {
                $comparison = $this->evidence->build((string)$data['experiment_uuid']);
                $report = $this->experiments->getCompleted((string)$data['experiment_uuid'])->getEvidence();
                $screen['comparison'] = $comparison + ['reasons' => $report->getReasonCodes(),
                    'delta' => $report->getMetricDelta(), 'coverage' => $report->getJudgedCoverage()];
                $screen['applied_pending'] = $screen['live']?->getAction() === 'APPLY'
                    && $screen['live']->getSourceExperimentUuid() === $data['experiment_uuid']
                    && $screen['live']->getPreviousActivationUuid() === ($data['current_activation'] === 'stock' ? null : $data['current_activation']);
                $screen['can_apply'] = $screen['applied_pending'] && $this->canChangeLive() || $this->canChangeLive() && $comparison['index_state'] === 'FRESH'
                    && $currentId === ($data['current_activation'] ?? '')
                    && ($report->getEligibility() === 'WINNER'
                        || $report->getReasonCodes() === ['MERCHANT_ACCEPTANCE_REQUIRED']);
            }
        } catch (\Throwable $exception) {
            $screen['error'] = str_starts_with($exception->getMessage(), 'Choose an active')
                || str_starts_with($exception->getMessage(), 'This review belongs')
                ? $exception->getMessage() : 'This review could not be loaded or verified. Reload or ask your search administrator for help.';
        }
        return $this->screen = $screen;
    }

    public function canChangeLive(): bool
    {
        return $this->_authorization->isAllowed('MageOS_OpenSearchRelevanceWorkbench::apply_live_configuration');
    }

    public function canUseExpert(): bool
    {
        return $this->_authorization->isAllowed('MageOS_OpenSearchRelevanceWorkbench::view');
    }

    public function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'MERCHANT_ACCEPTANCE_REQUIRED' => 'The comparison passed its checks. Review the differences before applying.',
            'KNOWN_ITEM_REGRESSION' => 'A strong product match moved down. Keep the current settings.',
            'PRIMARY_METRIC_THRESHOLD_NOT_MET' => 'This sample does not show enough improvement to apply the proposal.',
            'JUDGMENT_CALIBRATION_REQUIRED' => 'These ratings need an additional quality check by your search administrator.',
            default => 'A required comparison check did not pass. Keep the current settings and ask your search administrator to review the details.',
        };
    }
}
