<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\OpenSearchRelevanceWorkbench\Block\Adminhtml\Workbench;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreContext;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php assert-store-context.php /path/to/mageos\n");
    exit(2);
}

$fixtureRoot = rtrim((string)$argv[1], DIRECTORY_SEPARATOR);

if (!is_file($fixtureRoot . '/app/bootstrap.php')) {
    fwrite(STDERR, "Mage-OS bootstrap not found: {$fixtureRoot}\n");
    exit(2);
}

require $fixtureRoot . '/app/bootstrap.php';

$bootstrap = Bootstrap::create(BP, $_SERVER);
$objectManager = $bootstrap->getObjectManager();

try {
    $objectManager->get(State::class)->setAreaCode('adminhtml');
} catch (\Magento\Framework\Exception\LocalizedException) {
}

/** @var StoreManagerInterface $storeManager */
$storeManager = $objectManager->get(StoreManagerInterface::class);
$primaryStore = $storeManager->getDefaultStoreView();

if ($primaryStore === null) {
    throw new RuntimeException('Installed store-context fixture requires a default store view.');
}

try {
    $secondaryStore = $storeManager->getStore('osrw_secondary');
} catch (NoSuchEntityException) {
    /** @var StoreFactory $storeFactory */
    $storeFactory = $objectManager->get(StoreFactory::class);
    $secondaryStore = $storeFactory->create();
    $secondaryStore->setCode('osrw_secondary');
    $secondaryStore->setName('OSRW Secondary Store');
    $secondaryStore->setWebsiteId((int)$primaryStore->getWebsiteId());
    $secondaryStore->setStoreGroupId((int)$primaryStore->getStoreGroupId());
    $secondaryStore->setIsActive(1);
    $secondaryStore->setData('sort_order', 20);

    /** @var StoreResource $storeResource */
    $storeResource = $objectManager->get(StoreResource::class);
    $storeResource->save($secondaryStore);
    $storeManager->reinitStores();
    $secondaryStore = $storeManager->getStore('osrw_secondary');
}

$primaryStoreId = (int)$primaryStore->getId();
$secondaryStoreId = (int)$secondaryStore->getId();
/** @var StoreContext $storeContext */
$storeContext = $objectManager->get(StoreContext::class);
/** @var Workbench $workbench */
$workbench = $objectManager->create(Workbench::class);

$storeContext->select($primaryStoreId);
$primarySnapshots = $workbench->getRecentSnapshots();
$primaryCandidates = $workbench->getRecentCandidates();
$primaryLiveStates = $workbench->getLiveStates();

if ($primarySnapshots === [] || $primaryCandidates === []) {
    throw new RuntimeException('Primary store context did not expose its installed workflow history.');
}

assertStoreRows($primarySnapshots, $primaryStoreId, 'snapshot');
assertStoreRows($primaryCandidates, $primaryStoreId, 'candidate');
assertLiveState($primaryLiveStates, $primaryStoreId, 'primary');

$storeContext->select($secondaryStoreId);

/** @var StoreContext $restoredContext */
$restoredContext = $objectManager->create(StoreContext::class);

if ($restoredContext->getSelectedStoreId() !== $secondaryStoreId) {
    throw new RuntimeException('Selected store context did not survive through backend session storage.');
}

if ($workbench->getRecentSnapshots() !== [] || $workbench->getRecentCandidates() !== []) {
    throw new RuntimeException('Secondary store context exposed workflow history from another store.');
}

$secondaryLiveStates = $workbench->getLiveStates();
assertLiveState($secondaryLiveStates, $secondaryStoreId, 'secondary');

$storeContext->select(0);
$allLiveStates = $workbench->getLiveStates();
$allStoreIds = array_map(
    static fn (array $state): int => (int)$state['store_id'],
    $allLiveStates
);
sort($allStoreIds);
$expectedStoreIds = [$primaryStoreId, $secondaryStoreId];
sort($expectedStoreIds);

if ($allStoreIds !== $expectedStoreIds) {
    throw new RuntimeException('All-store context did not restore both installed store views.');
}

$result = [
    'installed_store_context' => 'PASS',
    'primary_store_id' => $primaryStoreId,
    'secondary_store_id' => $secondaryStoreId,
    'primary_snapshot_count' => count($primarySnapshots),
    'primary_candidate_count' => count($primaryCandidates),
    'secondary_snapshot_count' => 0,
    'secondary_candidate_count' => 0,
    'all_store_live_state_count' => count($allLiveStates),
    'session_persistence' => true,
    'live_search_mutation' => false,
];

fwrite(
    STDOUT,
    json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL
);

/**
 * @param list<array<string, mixed>> $rows
 */
function assertStoreRows(array $rows, int $expectedStoreId, string $artifact): void
{
    foreach ($rows as $row) {
        if ((int)($row['store_id'] ?? 0) !== $expectedStoreId) {
            throw new RuntimeException(sprintf(
                'Focused %s history exposed store %d while store %d was selected.',
                $artifact,
                (int)($row['store_id'] ?? 0),
                $expectedStoreId
            ));
        }
    }
}

/**
 * @param list<array<string, mixed>> $states
 */
function assertLiveState(array $states, int $expectedStoreId, string $label): void
{
    if (count($states) !== 1 || (int)($states[0]['store_id'] ?? 0) !== $expectedStoreId) {
        throw new RuntimeException(sprintf(
            'Focused %s live state did not contain only store %d.',
            $label,
            $expectedStoreId
        ));
    }
}
