<?php

declare(strict_types=1);

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoEvidenceManifestValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoFailureEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoOperationsEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoResultEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

if ($argc !== 7) {
    fwrite(
        STDERR,
        "Usage: php validate-phase-two-manifest.php /path/to/preregistration.json "
        . "/path/to/authorization.json /path/to/result.json /path/to/operations.json "
        . "/path/to/failure.json /path/to/manifest.json\n"
    );
    exit(2);
}

$repositoryRoot = dirname(__DIR__, 2);

require $repositoryRoot . '/vendor/autoload.php';

/**
 * @return array<string, mixed>
 */
function readPhaseTwoManifestJsonObject(string $path, string $label): array
{
    $size = is_file($path) ? filesize($path) : false;

    if ($size === false || $size < 2 || $size > 1_048_576) {
        fwrite(STDERR, $label . " must be a regular JSON file no larger than 1 MiB.\n");
        exit(2);
    }

    $contents = file_get_contents($path);

    if (!is_string($contents)) {
        fwrite(STDERR, 'Could not read ' . $label . ".\n");
        exit(2);
    }

    try {
        $record = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fwrite(STDERR, $label . " is not valid JSON.\n");
        exit(2);
    }

    if (!is_array($record) || array_is_list($record)) {
        fwrite(STDERR, $label . " must be one JSON object.\n");
        exit(2);
    }

    return $record;
}

$preregistration = readPhaseTwoManifestJsonObject((string)$argv[1], 'Phase 2 preregistration');
$authorization = readPhaseTwoManifestJsonObject((string)$argv[2], 'Phase 2 authorization evidence');
$resultEvidence = readPhaseTwoManifestJsonObject((string)$argv[3], 'Phase 2 result evidence');
$operationsEvidence = readPhaseTwoManifestJsonObject((string)$argv[4], 'Phase 2 operations evidence');
$failureEvidence = readPhaseTwoManifestJsonObject((string)$argv[5], 'Phase 2 failure evidence');
$manifest = readPhaseTwoManifestJsonObject((string)$argv[6], 'Phase 2 evidence manifest');
$canonicalJson = new CanonicalJson();
$authorizationValidator = new PhaseTwoAuthorizationEvidenceValidator(
    new PhaseTwoPreregistrationValidator(),
    $canonicalJson
);
$resultValidator = new PhaseTwoResultEvidenceValidator($authorizationValidator, $canonicalJson);
$operationsValidator = new PhaseTwoOperationsEvidenceValidator($resultValidator, $canonicalJson);
$failureValidator = new PhaseTwoFailureEvidenceValidator($operationsValidator, $canonicalJson);
$reasons = (new PhaseTwoEvidenceManifestValidator(
    $failureValidator,
    $canonicalJson
))->validate(
    $preregistration,
    $authorization,
    $resultEvidence,
    $operationsEvidence,
    $failureEvidence,
    $manifest
);
$result = [
    'phase_two_evidence_manifest' => $reasons === [] ? 'PASS' : 'BLOCKED',
    'manifest_sha256' => $canonicalJson->hash($manifest),
    'reason_codes' => $reasons,
    'decision_status' => 'OPEN',
    'current_classification' => 'REVIEW_CANDIDATE',
    'human_decision_required' => true,
    'phase_two_complete' => false,
    'production_use_authorized' => false,
    'deployment_authorized' => false,
    'provider_submission_authorized' => false,
    'live_search_mutation_authorized' => false,
    'remote_resource_deletion_authorized' => false,
];

fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
exit($reasons === [] ? 0 : 1);
