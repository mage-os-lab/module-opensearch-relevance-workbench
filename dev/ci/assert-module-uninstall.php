<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\HTTP\Client\Curl;
use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\RemoteArtifactRepository;
const OSRW_UNINSTALL_TABLES = [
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

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php assert-module-uninstall.php /path/to/mageos capture|uninstalled http://127.0.0.1:9200\n");
    exit(2);
}

$fixtureRoot = rtrim((string)$argv[1], DIRECTORY_SEPARATOR);
$action = (string)$argv[2];
$openSearchUrl = rtrim((string)$argv[3], '/');
$statePath = $fixtureRoot . '/var/osrw-module-uninstall.json';

if (!in_array($action, ['capture', 'uninstalled'], true)) {
    fwrite(STDERR, "Unsupported uninstall assertion: {$action}\n");
    exit(2);
}

osrwUninstallAssertLoopbackUrl($openSearchUrl);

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
$tableCounts = osrwUninstallTableCounts($resourceConnection);
$liveSearchConfiguration = osrwUninstallLiveSearchConfiguration($resourceConnection);

if ($action === 'capture') {
    if (!osrwUninstallModuleEnabled($fixtureRoot)) {
        throw new RuntimeException('Uninstall capture requires the Workbench module to be enabled.');
    }

    /** @var RemoteArtifactRepository $repository */
    $repository = $objectManager->create(RemoteArtifactRepository::class);
    /** @var SearchRelevanceClientInterface $client */
    $client = $objectManager->get(SearchRelevanceClientInterface::class);
    $bindings = $repository->listBoundResources(100);
    $remoteResources = [];

    foreach ($bindings as $binding) {
        $response = match ($binding['resource_type']) {
            'QUERY_SET' => $client->getQuerySet($binding['remote_id']),
            'SEARCH_CONFIGURATION' => $client->getSearchConfiguration($binding['remote_id']),
            'JUDGMENT' => $client->getJudgment($binding['remote_id']),
            'EXPERIMENT' => $client->getExperiment($binding['remote_id']),
            default => throw new RuntimeException('Uninstall capture found an unsupported remote resource type.'),
        };
        $source = osrwUninstallRemoteSource($response, $binding['remote_id']);
        $remoteResources[] = [
            'remote_id' => $binding['remote_id'],
            'resource_type' => $binding['resource_type'],
            'resource_kind' => $binding['resource_kind'],
            'path' => osrwUninstallRemotePath($binding['resource_type'], $binding['remote_id']),
            'source_sha256' => osrwUninstallCanonicalHash($source),
        ];
    }

    usort(
        $remoteResources,
        static fn (array $left, array $right): int => ($left['path'] . '|' . $left['resource_kind'])
            <=> ($right['path'] . '|' . $right['resource_kind'])
    );

    if (count($tableCounts) !== count(OSRW_UNINSTALL_TABLES) || (count($remoteResources) < 7 || count($remoteResources) >= 100)) {
        throw new RuntimeException('Uninstall capture did not find the complete installed fixture state.');
    }

    $state = [
        'table_counts' => $tableCounts,
        'remote_resources' => $remoteResources,
        'live_search_configuration' => $liveSearchConfiguration,
    ];
    osrwUninstallWriteState($statePath, $state);
    osrwUninstallEmit([
        'module_uninstall_capture' => 'PASS',
        'table_count' => count($tableCounts),
        'remote_resource_count' => count($remoteResources),
        'state_sha256' => osrwUninstallCanonicalHash($state),
    ]);
    exit(0);
}

$expectedState = osrwUninstallReadState($statePath);

if (osrwUninstallModuleEnabled($fixtureRoot)) {
    throw new RuntimeException('Workbench remained enabled after Composer uninstall.');
}

if (class_exists(RemoteArtifactRepository::class)) {
    throw new RuntimeException('Workbench code remained registered after Composer uninstall.');
}

if ($expectedState['table_counts'] !== $tableCounts) {
    throw new RuntimeException('Workbench table contents changed during data-preserving uninstall.');
}

if ($expectedState['live_search_configuration'] !== $liveSearchConfiguration) {
    throw new RuntimeException('Live search configuration changed during Workbench uninstall.');
}

/** @var MaintenanceMode $maintenanceMode */
$maintenanceMode = $objectManager->get(MaintenanceMode::class);

if ($maintenanceMode->isOn()) {
    throw new RuntimeException('Maintenance mode remained enabled after Workbench uninstall.');
}

/** @var Curl $httpClient */
$httpClient = $objectManager->create(Curl::class);
$httpClient->setTimeout(30);

foreach ($expectedState['remote_resources'] as $resource) {
    $httpClient->get($openSearchUrl . $resource['path']);

    if ($httpClient->getStatus() !== 200) {
        throw new RuntimeException('A retained remote resource was unavailable after Workbench uninstall.');
    }

    $response = json_decode($httpClient->getBody(), true, 512, JSON_THROW_ON_ERROR);
    $source = osrwUninstallRemoteSource($response, $resource['remote_id']);

    if (osrwUninstallCanonicalHash($source) !== $resource['source_sha256']) {
        throw new RuntimeException('A remote resource changed during Workbench uninstall.');
    }
}

osrwUninstallEmit([
    'module_uninstall' => 'PASS',
    'retained_table_count' => count($tableCounts),
    'retained_remote_resource_count' => count($expectedState['remote_resources']),
    'state_sha256' => osrwUninstallCanonicalHash($expectedState),
    'live_search_mutation' => false,
    'remote_resource_deletion' => false,
]);

/**
 * @return array<string, int>
 */
function osrwUninstallTableCounts(ResourceConnection $resourceConnection): array
{
    $connection = $resourceConnection->getConnection();
    $counts = [];

    foreach (OSRW_UNINSTALL_TABLES as $table) {
        $counts[$table] = (int)$connection->fetchOne(
            $connection->select()->from($resourceConnection->getTableName($table), ['count' => 'COUNT(*)'])
        );
    }

    ksort($counts);

    return $counts;
}

/**
 * @return list<array{scope: string, scope_id: int, path: string, value: string|null}>
 */
function osrwUninstallLiveSearchConfiguration(ResourceConnection $resourceConnection): array
{
    $connection = $resourceConnection->getConnection();
    $rows = $connection->fetchAll(
        $connection->select()
            ->from(
                $resourceConnection->getTableName('core_config_data'),
                ['scope', 'scope_id', 'path', 'value']
            )
            ->where('path LIKE ?', 'catalog/search/%')
            ->order(['scope ASC', 'scope_id ASC', 'path ASC'])
    );

    return array_map(
        static fn (array $row): array => [
            'scope' => (string)$row['scope'],
            'scope_id' => (int)$row['scope_id'],
            'path' => (string)$row['path'],
            'value' => $row['value'] === null ? null : (string)$row['value'],
        ],
        $rows
    );
}

/**
 * @param array<string, mixed> $response
 * @return array<string, mixed>
 */
function osrwUninstallRemoteSource(array $response, string $expectedId): array
{
    $hit = $response['hits']['hits'][0] ?? null;

    if (!is_array($hit) || ($hit['_id'] ?? null) !== $expectedId || !is_array($hit['_source'] ?? null)) {
        throw new RuntimeException('Uninstall rehearsal found no exact bound remote resource.');
    }

    return $hit['_source'];
}

function osrwUninstallRemotePath(string $resourceType, string $remoteId): string
{
    if (preg_match('/\A[0-9a-f-]{36}\z/iD', $remoteId) !== 1) {
        throw new RuntimeException('Uninstall rehearsal found an invalid remote resource ID.');
    }

    $collection = match ($resourceType) {
        'QUERY_SET' => 'query_sets',
        'SEARCH_CONFIGURATION' => 'search_configurations',
        'JUDGMENT' => 'judgments',
        'EXPERIMENT' => 'experiments',
        default => throw new RuntimeException('Uninstall rehearsal found an unsupported remote resource type.'),
    };

    return '/_plugins/_search_relevance/' . $collection . '/' . strtolower($remoteId);
}

function osrwUninstallModuleEnabled(string $fixtureRoot): bool
{
    $config = include $fixtureRoot . '/app/etc/config.php';

    return is_array($config) && (int)($config['modules']['MageOS_OpenSearchRelevanceWorkbench'] ?? 0) === 1;
}

function osrwUninstallAssertLoopbackUrl(string $url): void
{
    $parts = parse_url($url);
    $loopbackHosts = ['127.0.0.1', 'localhost', '::1'];

    if (
        !is_array($parts)
        || ($parts['scheme'] ?? null) !== 'http'
        || !in_array($parts['host'] ?? null, $loopbackHosts, true)
        || !isset($parts['port'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || (($parts['path'] ?? '') !== '')
    ) {
        throw new RuntimeException('Uninstall rehearsal requires an unauthenticated loopback OpenSearch URL.');
    }
}

/**
 * @param array<string, mixed> $state
 */
function osrwUninstallWriteState(string $statePath, array $state): void
{
    $temporaryPath = $statePath . '.tmp';
    $bytes = file_put_contents(
        $temporaryPath,
        json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL,
        LOCK_EX
    );

    if ($bytes === false || !rename($temporaryPath, $statePath)) {
        throw new RuntimeException('Could not persist uninstall rehearsal state.');
    }
}

/**
 * @return array{
 *     table_counts: array<string, int>,
 *     remote_resources: list<array<string, string>>,
 *     live_search_configuration: list<array<string, int|string|null>>
 * }
 */
function osrwUninstallReadState(string $statePath): array
{
    $contents = file_get_contents($statePath);

    if (!is_string($contents)) {
        throw new RuntimeException('Uninstall rehearsal state is unavailable.');
    }

    $state = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

    if (
        !is_array($state)
        || !is_array($state['table_counts'] ?? null)
        || !is_array($state['remote_resources'] ?? null)
        || !is_array($state['live_search_configuration'] ?? null)
    ) {
        throw new RuntimeException('Uninstall rehearsal state is invalid.');
    }

    return $state;
}

function osrwUninstallCanonicalHash(mixed $value): string
{
    return hash(
        'sha256',
        json_encode(
            osrwUninstallCanonicalValue($value),
            JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )
    );
}

function osrwUninstallCanonicalValue(mixed $value): mixed
{
    if (is_array($value)) {
        if (array_is_list($value)) {
            return array_map(osrwUninstallCanonicalValue(...), $value);
        }

        $properties = [];

        foreach ($value as $key => $item) {
            $normalizedKey = osrwUninstallCanonicalString((string)$key);

            if (array_key_exists($normalizedKey, $properties)) {
                throw new RuntimeException('Duplicate object key after Unicode normalization.');
            }

            $properties[$normalizedKey] = osrwUninstallCanonicalValue($item);
        }

        ksort($properties, SORT_STRING);
        $object = new stdClass();

        foreach ($properties as $key => $item) {
            $object->{$key} = $item;
        }

        return $object;
    }

    if (is_string($value)) {
        return osrwUninstallCanonicalString($value);
    }

    if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
        return $value;
    }

    throw new RuntimeException('Uninstall rehearsal state contains a non-JSON value.');
}

function osrwUninstallCanonicalString(string $value): string
{
    $normalized = Normalizer::normalize($value, Normalizer::FORM_C);

    if ($normalized === false) {
        throw new RuntimeException('Uninstall rehearsal state contains invalid Unicode.');
    }

    return $normalized;
}

/**
 * @param array<string, mixed> $result
 */
function osrwUninstallEmit(array $result): void
{
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
}
