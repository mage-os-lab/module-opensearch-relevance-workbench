<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\RemoteArtifactRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceCleanupPreviewService;

const OSRW_TABLES = [
    'osrw_snapshot_schedule',
    'osrw_query_snapshot',
    'osrw_query_snapshot_entry',
    'osrw_index_evidence',
    'osrw_search_configuration',
    'osrw_human_rating',
    'osrw_judgment_run',
    'osrw_experiment',
    'osrw_proposal',
    'osrw_live_activation',
    'osrw_live_state',
    'osrw_merchant_review',
    'osrw_audit_event',
];

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php assert-module-lifecycle.php /path/to/mageos capture|disabled|restored\n");
    exit(2);
}

$fixtureRoot = rtrim((string)$argv[1], DIRECTORY_SEPARATOR);
$action = (string)$argv[2];
$statePath = $fixtureRoot . '/var/osrw-module-lifecycle.json';

if (!in_array($action, ['capture', 'disabled', 'restored'], true)) {
    fwrite(STDERR, "Unsupported lifecycle assertion: {$action}\n");
    exit(2);
}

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

/** @var ResourceConnection $resourceConnection */
$resourceConnection = $objectManager->get(ResourceConnection::class);
$tableCounts = collectTableCounts($resourceConnection);
$boundResources = collectBoundResources($objectManager);
$enabled = moduleEnabled($fixtureRoot);

if ($action === 'capture') {
    if (!$enabled) {
        throw new RuntimeException('Lifecycle capture requires the Workbench module to be enabled.');
    }

    if (count($tableCounts) !== count(OSRW_TABLES) || (count($boundResources) < 7 || count($boundResources) >= 100)) {
        throw new RuntimeException('Lifecycle capture did not find the complete installed fixture state.');
    }

    assertRemoteResources($objectManager, $boundResources);
    $state = [
        'table_counts' => $tableCounts,
        'bound_resources' => $boundResources,
    ];
    writeState($statePath, $state);

    emitResult([
        'module_lifecycle_capture' => 'PASS',
        'table_count' => count($tableCounts),
        'bound_remote_resource_count' => count($boundResources),
        'state_sha256' => stateHash($state),
    ]);
    exit(0);
}

$expectedState = readState($statePath);
assertRetainedState($expectedState, $tableCounts, $boundResources);

if ($action === 'disabled') {
    if ($enabled) {
        throw new RuntimeException('Workbench module remained enabled during the disable rehearsal.');
    }

    emitResult([
        'module_lifecycle_disabled' => 'PASS',
        'retained_table_count' => count($tableCounts),
        'retained_remote_binding_count' => count($boundResources),
        'state_sha256' => stateHash($expectedState),
    ]);
    exit(0);
}

if (!$enabled) {
    throw new RuntimeException('Workbench module was not restored after the disable rehearsal.');
}

assertRemoteResources($objectManager, $boundResources);
emitResult([
    'module_lifecycle_restored' => 'PASS',
    'retained_table_count' => count($tableCounts),
    'retained_remote_resource_count' => count($boundResources),
    'state_sha256' => stateHash($expectedState),
    'live_search_mutation' => false,
]);

/**
 * @return array<string, int>
 */
function collectTableCounts(ResourceConnection $resourceConnection): array
{
    $connection = $resourceConnection->getConnection();
    $counts = [];

    foreach (OSRW_TABLES as $table) {
        $counts[$table] = (int)$connection->fetchOne(
            $connection->select()->from($resourceConnection->getTableName($table), ['count' => 'COUNT(*)'])
        );
    }

    ksort($counts);

    return $counts;
}

/**
 * @return list<array{local_uuid: string, remote_id: string, resource_type: string, resource_kind: string}>
 */
function collectBoundResources(\Magento\Framework\ObjectManagerInterface $objectManager): array
{
    /** @var RemoteArtifactRepository $repository */
    $repository = $objectManager->create(RemoteArtifactRepository::class);
    $resources = $repository->listBoundResources(100);
    usort(
        $resources,
        static fn (array $left, array $right): int => resourceKey($left) <=> resourceKey($right)
    );

    return $resources;
}

/**
 * @param list<array{local_uuid: string, remote_id: string, resource_type: string, resource_kind: string}> $bindings
 */
function assertRemoteResources(
    \Magento\Framework\ObjectManagerInterface $objectManager,
    array $bindings
): void {
    /** @var OwnedResourceCleanupPreviewService $previewService */
    $previewService = $objectManager->get(OwnedResourceCleanupPreviewService::class);
    $preview = $previewService->preview(100);

    if (count($preview) !== count($bindings)) {
        throw new RuntimeException('Remote resource inventory changed during the module lifecycle rehearsal.');
    }

    $previewKeys = [];

    foreach ($preview as $resource) {
        if (($resource['eligible'] ?? false) !== true || ($resource['reason_codes'] ?? null) !== []) {
            throw new RuntimeException('A retained remote resource no longer matches its exact owned identity.');
        }

        $previewKeys[] = resourceKey($resource);
    }

    sort($previewKeys);
    $bindingKeys = array_map(resourceKey(...), $bindings);
    sort($bindingKeys);

    if ($previewKeys !== $bindingKeys) {
        throw new RuntimeException('Remote resource identities changed during the module lifecycle rehearsal.');
    }
}

/**
 * @param array{table_counts: array<string, int>, bound_resources: list<array<string, string>>} $expectedState
 * @param array<string, int> $tableCounts
 * @param list<array{local_uuid: string, remote_id: string, resource_type: string, resource_kind: string}> $boundResources
 */
function assertRetainedState(array $expectedState, array $tableCounts, array $boundResources): void
{
    if ($expectedState['table_counts'] !== $tableCounts) {
        throw new RuntimeException('Workbench table contents changed during the module lifecycle rehearsal.');
    }

    if ($expectedState['bound_resources'] !== $boundResources) {
        throw new RuntimeException('Workbench remote bindings changed during the module lifecycle rehearsal.');
    }
}

/**
 * @param array<string, mixed> $resource
 */
function resourceKey(array $resource): string
{
    return implode('|', [
        (string)($resource['resource_type'] ?? ''),
        (string)($resource['resource_kind'] ?? ''),
        (string)($resource['local_uuid'] ?? ''),
        (string)($resource['remote_id'] ?? ''),
    ]);
}

function moduleEnabled(string $fixtureRoot): bool
{
    $config = include $fixtureRoot . '/app/etc/config.php';

    return is_array($config) && (int)($config['modules']['MageOS_OpenSearchRelevanceWorkbench'] ?? 0) === 1;
}

/**
 * @param array{table_counts: array<string, int>, bound_resources: list<array<string, string>>} $state
 */
function writeState(string $statePath, array $state): void
{
    $temporaryPath = $statePath . '.tmp';
    $bytes = file_put_contents(
        $temporaryPath,
        json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL,
        LOCK_EX
    );

    if ($bytes === false || !rename($temporaryPath, $statePath)) {
        throw new RuntimeException('Could not persist the module lifecycle state.');
    }
}

/**
 * @return array{table_counts: array<string, int>, bound_resources: list<array<string, string>>}
 */
function readState(string $statePath): array
{
    $contents = file_get_contents($statePath);

    if (!is_string($contents)) {
        throw new RuntimeException('Module lifecycle state is unavailable.');
    }

    $state = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

    if (!is_array($state) || !is_array($state['table_counts'] ?? null) || !is_array($state['bound_resources'] ?? null)) {
        throw new RuntimeException('Module lifecycle state is invalid.');
    }

    return $state;
}

/**
 * @param array<string, mixed> $state
 */
function stateHash(array $state): string
{
    return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
}

/**
 * @param array<string, mixed> $result
 */
function emitResult(array $result): void
{
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
}
