<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\App\ResourceConnection;
use MageOS\OpenSearchRelevanceWorkbench\Model\Activation\LiveActivationService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewPolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\ExperimentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LiveActivationRepository;

$fixtureRoot = rtrim((string)($argv[1] ?? ''), '/');
if (!is_file($fixtureRoot . '/var/.osrw-disposable-fixture')) {
    throw new RuntimeException('Merchant checks require a disposable fixture seeded by assert-phase-one-baseline.php.');
}
require $fixtureRoot . '/app/bootstrap.php';
$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objectManager->get(State::class)->setAreaCode('adminhtml');
$service = $objectManager->get(ReviewService::class);
$reviews = $objectManager->get(ReviewRepository::class);
$policy = $objectManager->get(ReviewPolicy::class);
$live = $objectManager->get(LiveActivationRepository::class);
$experiments = $objectManager->get(ExperimentRepository::class);
$checks = [];
$resource = $objectManager->get(ResourceConnection::class);
$queryTimes = $resource->getConnection()->fetchPairs(
    $resource->getConnection()->select()->from($resource->getTableName('search_query'), ['query_id', 'updated_at'])
        ->where('store_id = ?', 1)
        ->where('query_text IN (?)', ['boots', 'red dress', 'MUG-001', 'café table', 'winter coat'])
);
try {
$resource->getConnection()->update($resource->getTableName('search_query'), [
    'updated_at' => gmdate('Y-m-d H:i:s', time() - 60),
], ['store_id = ?' => 1, 'query_text IN (?)' => ['boots', 'red dress', 'MUG-001', 'café table', 'winter coat']]);


/**
 * @param callable(): mixed $operation
 */
function merchantExpectRejection(callable $operation, string $expected): void
{
    try {
        $operation();
    } catch (RuntimeException $exception) {
        if (str_contains($exception->getMessage(), $expected)) {
            return;
        }
        throw $exception;
    }
    throw new LogicException('Expected rejection: ' . $expected);
}

$review = $service->start(1, 1, 30);
$review = $service->act($review['id'], 1, $review['revision'], 'prepare', [
    'searches' => array_column(array_slice($review['data']['entries'], 0, 5), 'hash'),
], false, 1);
if ($review['data']['stage'] !== 'RATE' || !$review['data']['queue']) {
    throw new RuntimeException('The guided review did not prepare a product queue.');
}
$checks[] = 'real snapshot, baseline, candidate, and product queue prepared';
$first = $review['data']['queue'][0];
$key = $policy->pairKey($first['query_hash'], $first['document_id']);
$previousRevision = $review['revision'];
$review = $service->act($review['id'], 1, $review['revision'], 'save', ['ratings' => [$key => '0']], false, 1);
if ($reviews->get($review['id'], 1)['data']['ratings'][$key] !== 0.0) {
    throw new RuntimeException('Draft zero rating was lost.');
}
merchantExpectRejection(
    fn () => $service->act($review['id'], 1, $previousRevision, 'keep', [], false, 1),
    'another tab'
);
merchantExpectRejection(fn () => $reviews->get($review['id'], 2), 'administrator account');
$checks[] = 'saved zero rating, ownership, and stale-tab rejection';
$ratings = [];
foreach ($review['data']['queue'] as $item) {
    $ratings[$policy->pairKey($item['query_hash'], $item['document_id'])] = '1';
}
$review = $service->act($review['id'], 1, $review['revision'], 'compare', ['ratings' => $ratings], false, 1);
$report = $experiments->getCompleted($review['data']['experiment_uuid'])->getEvidence();
if ($review['data']['stage'] !== 'DECIDE' || $report->getEligibility() !== 'INCONCLUSIVE') {
    throw new RuntimeException('Uniform synthetic ratings must not create an eligible improvement.');
}
merchantExpectRejection(
    fn () => $service->act($review['id'], 1, $review['revision'], 'apply', ['confirm' => 'apply'], false, 1),
    'Your role'
);
$checks[] = 'real comparison completes; inconclusive evidence and review-only ACL block applying';

$winner = null;
foreach ($experiments->listRecent(100) as $experiment) {
    if ($experiment['eligibility'] === 'WINNER') {
        $winner = $experiment['experiment_uuid'];
        break;
    }
}
if ($winner === null) {
    throw new RuntimeException('The fixture requires seeded accepted evidence.');
}
$previous = $live->getCurrent(1)?->getActivationUuid() ?? 'stock';
$review = $reviews->create(1, 1, [
    'stage' => 'DECIDE', 'experiment_uuid' => $winner, 'current_activation' => $previous, 'ratings' => [],
]);
merchantExpectRejection(
    fn () => $service->act($review['id'], 1, $review['revision'], 'apply', [], true, 1),
    'Confirm'
);
$review = $reviews->get($review['id'], 1);
$review = $service->act($review['id'], 1, $review['revision'], 'apply', ['confirm' => 'apply'], true, 1);
if ($review['data']['stage'] !== 'APPLIED' || $live->getCurrent(1)?->getSourceExperimentUuid() !== $winner) {
    throw new RuntimeException('Accepted fixture evidence was not applied to the expected store.');
}
$current = $live->getCurrent(1);
merchantExpectRejection(
    fn () => $live->rollback(1, 1, gmdate(DATE_RFC3339), 'merchant-stale-restore', 'stock'),
    'Live search settings changed'
);
merchantExpectRejection(
    fn () => $objectManager->get(LiveActivationService::class)->activate(
        $winner, 1, gmdate(DATE_RFC3339), 'merchant-stale-apply', 'stock'
    ),
    'Live search settings changed'
);
if ($live->getCurrent(1)?->getActivationUuid() !== $current?->getActivationUuid()) {
    throw new RuntimeException('Rejected stale operations changed the current activation.');
}
$checks[] = 'explicit confirmation, apply, and transactional stale apply/restore rejection';

$nextReview = $service->start(1, 1, 30);
$nextReview = $service->act($nextReview['id'], 1, $nextReview['revision'], 'prepare', [
    'searches' => array_column(array_slice($nextReview['data']['entries'], 0, 5), 'hash'),
], false, 1);
if (($nextReview['data']['boosts']['description'] ?? null) !== 20.0) {
    throw new RuntimeException('The existing live description boost was lost.');
}
$checks[] = 'new comparison captures current settings and preserves existing boosts';
$review = $service->act($review['id'], 1, $review['revision'], 'restore', ['confirm' => 'restore'], true, 1);
$restored = $live->getCurrent(1);
$previousTransformation = $previous === 'stock' ? ['type' => 'STOCK'] : $live->getByUuid($previous)->getTransformation();
if ($restored?->getTransformation() !== $previousTransformation) {
    throw new RuntimeException('The previous live transformation was not restored.');
}
merchantExpectRejection(
    fn () => $service->act($nextReview['id'], 1, $nextReview['revision'], 'compare', [], true, 1),
    'Live search settings changed'
);
$checks[] = 'previous settings restored; concurrent settings change invalidates unfinished comparison';
fwrite(STDOUT, json_encode(['checks' => $checks, 'paid_ai' => false, 'scope' => 'disposable fixture only'], JSON_PRETTY_PRINT) . PHP_EOL);

} finally {
    foreach ($queryTimes as $queryId => $updatedAt) {
        $resource->getConnection()->update($resource->getTableName('search_query'), [
            'updated_at' => $updatedAt,
        ], ['query_id = ?' => $queryId]);
    }
}
