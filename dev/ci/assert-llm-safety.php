<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\JudgmentCacheIdentityFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmCalibrationReport;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunAuthorizationPolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunEnvelopeFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunStateDecision;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRecordFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\UuidGenerator;
use MageOS\OpenSearchRelevanceWorkbench\Setup\Patch\Data\QuarantineUnboundLlmSubmissions;

$fixtureRoot = rtrim((string)($argv[1] ?? ''), DIRECTORY_SEPARATOR);
if ($argc !== 2 || !is_file($fixtureRoot . '/var/.osrw-disposable-fixture')) {
    throw new RuntimeException('LLM safety assertions require a marked disposable Mage-OS fixture.');
}
require $fixtureRoot . '/app/bootstrap.php';
$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $objectManager->get(ResourceConnection::class);
$connection = $resource->getConnection();
$repository = $objectManager->get(LlmJudgmentRepository::class);
$canonical = new CanonicalJson();
$uuids = new UuidGenerator();
$recordFactory = new LlmJudgmentRecordFactory($canonical);
$judgmentTable = $resource->getTableName('osrw_judgment_run');
$snapshotUuid = (string)$connection->fetchOne($connection->select()
    ->from($resource->getTableName('osrw_query_snapshot'), ['snapshot_uuid'])->limit(1));
$candidate = $connection->fetchRow($connection->select()
    ->from($resource->getTableName('osrw_search_configuration'))
    ->where('kind = ?', 'CANDIDATE')->limit(1));
if (!is_array($candidate) || $snapshotUuid === '') {
    throw new RuntimeException('LLM safety assertions require the installed human fixture first.');
}
$cache = (new JudgmentCacheIdentityFactory($canonical))->create(
    'non-paid-safety-fixture', 'Rate {{hits}} for {{queryText}}.', 'SCORE0_1', ['name'],
    [['id' => 'doc-a', 'name' => 'Boots']], str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64)
);
$envelope = (new LlmRunEnvelopeFactory($canonical))->create(
    ['non-paid-safety-fixture' => ['display_name' => 'Safety test', 'provider' => 'NO_REMOTE_CALLS']],
    $cache, 'non-paid-safety-fixture', 'Rate {{hits}} for {{queryText}}.', ['name'], 1, 5, 2, 1000, 0, false
);
$now = gmdate(DATE_RFC3339);
$authorization = (new LlmRunAuthorizationPolicy())->authorize(
    $envelope->getEnvelopeHash(), $envelope->getEnvelopeHash(), 1, $now
);
$uuid = $repository->createAuthorized(
    $envelope, $authorization, $snapshotUuid, (string)$candidate['parent_baseline_uuid'],
    (string)$candidate['configuration_uuid'], (string)$candidate['index_evidence_uuid'],
    gmdate(DATE_RFC3339, time() + 900), 'llm-safety-authorize'
);
if (!$repository->claimSubmission($uuid, 1, $now, 'llm-first-claim')
    || $repository->claimSubmission($uuid, 1, $now, 'llm-repeated-claim')) {
    throw new RuntimeException('The database did not enforce one remote submission attempt.');
}
$remoteId = $uuids->generate();
$repository->bindSubmitted($uuid, $remoteId, 1, $now, 'llm-bind');
$processing = $repository->get($uuid);
if ($processing['state'] !== 'REMOTE_PROCESSING' || $processing['remote_judgment_id'] !== $remoteId) {
    throw new RuntimeException('Remote identity and processing state were not persisted together.');
}

// Interleave another completed poll and calibration after the first poll reads PROCESSING.
$onRead = static function () use ($repository, $uuid, $now): void {
    $repository->recordObservation($uuid, new LlmRunStateDecision('AWAITING_CALIBRATION', []), [], [], $now, 'llm-complete');
    $repository->recordCalibration($uuid, new LlmCalibrationReport(20, 100, 1.0, 'CALIBRATED', [], []), 1, $now, 'llm-calibrate');
};
$staleRepository = new class ($resource, $canonical, $uuids, $recordFactory, $onRead) extends LlmJudgmentRepository {
    private bool $interleaved = false;
    public function __construct($resource, $canonical, $uuids, $factory, private readonly Closure $onRead)
    {
        parent::__construct($resource, $canonical, $uuids, $factory);
    }
    public function get(string $judgmentUuid): array
    {
        $row = parent::get($judgmentUuid);
        if (!$this->interleaved) {
            $this->interleaved = true;
            ($this->onRead)();
        }
        return $row;
    }
};
$state = $staleRepository->recordObservation(
    $uuid, new LlmRunStateDecision('AWAITING_CALIBRATION', []), [], [], $now, 'llm-stale-poll'
);
$calibrated = $repository->get($uuid);
if ($state !== 'CALIBRATED' || $calibrated['decision_eligibility'] !== 'CALIBRATED') {
    throw new RuntimeException('A stale poll overwrote completed calibration.');
}
$repository->bindSubmitted($uuid, $remoteId, 1, $now, 'llm-repeated-bind');
$repository->recordObservation($uuid, new LlmRunStateDecision('FAILED', []), [], [], $now, 'llm-terminal-poll');
if ($repository->get($uuid) !== $calibrated || $repository->claimSubmission($uuid, 1, $now, 'llm-terminal-claim')) {
    throw new RuntimeException('A terminal LLM run changed after a retry.');
}

// Emulate the unbound AUTHORIZED rows an older version could leave after losing a response.
$legacyUuid = $uuids->generate();
$legacy = $processing;
$legacy['judgment_uuid'] = $legacyUuid;
$legacy['canonical_sha256'] = hash('sha256', $legacyUuid);
$legacy['state'] = 'AUTHORIZED';
$legacy['remote_judgment_id'] = null;
$connection->insert($judgmentTable, $legacy);
$objectManager->get(QuarantineUnboundLlmSubmissions::class)->apply();
if ($repository->get($legacyUuid)['state'] !== 'SUBMISSION_UNKNOWN'
    || $repository->claimSubmission($legacyUuid, 1, $now, 'llm-legacy-retry')) {
    throw new RuntimeException('Legacy uncertain submissions were allowed to create paid work again.');
}

// These IDs never existed in OpenSearch; remove only this disposable assertion's rows.
$connection->delete($judgmentTable, ['judgment_uuid IN (?)' => [$uuid, $legacyUuid]]);
$connection->delete($resource->getTableName('osrw_audit_event'), ['target_uuid IN (?)' => [$uuid, $legacyUuid]]);
echo json_encode([
    'llm_safety' => 'PASS', 'single_submission_claim' => true, 'atomic_binding' => true,
    'stale_poll_calibration_preserved' => true, 'legacy_attempts_quarantined' => true, 'paid_calls' => 0,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
