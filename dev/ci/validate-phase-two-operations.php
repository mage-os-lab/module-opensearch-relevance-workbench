<?php

declare(strict_types=1);

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoOperationsEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoResultEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

if ($argc !== 5) {
    fwrite(
        STDERR,
        "Usage: php validate-phase-two-operations.php /path/to/preregistration.json "
        . "/path/to/authorization.json /path/to/result.json /path/to/operations.json\n"
    );
    exit(2);
}

$repositoryRoot = dirname(__DIR__, 2);

require $repositoryRoot . '/vendor/autoload.php';

/**
 * @return array<string, mixed>
 */
function readPhaseTwoOperationsJsonObject(string $path, string $label): array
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

$preregistration = readPhaseTwoOperationsJsonObject((string)$argv[1], 'Phase 2 preregistration');
$authorization = readPhaseTwoOperationsJsonObject((string)$argv[2], 'Phase 2 authorization evidence');
$resultEvidence = readPhaseTwoOperationsJsonObject((string)$argv[3], 'Phase 2 result evidence');
$operationsEvidence = readPhaseTwoOperationsJsonObject((string)$argv[4], 'Phase 2 operations evidence');
$canonicalJson = new CanonicalJson();
$authorizationValidator = new PhaseTwoAuthorizationEvidenceValidator(
    new PhaseTwoPreregistrationValidator(),
    $canonicalJson
);
$resultValidator = new PhaseTwoResultEvidenceValidator($authorizationValidator, $canonicalJson);
$reasons = (new PhaseTwoOperationsEvidenceValidator(
    $resultValidator,
    $canonicalJson
))->validate($preregistration, $authorization, $resultEvidence, $operationsEvidence);
$result = [
    'phase_two_operations_evidence' => $reasons === [] ? 'PASS' : 'BLOCKED',
    'preregistration_sha256' => $canonicalJson->hash($preregistration),
    'authorization_record_sha256' => $canonicalJson->hash($authorization),
    'result_record_sha256' => $canonicalJson->hash($resultEvidence),
    'operations_record_sha256' => $canonicalJson->hash($operationsEvidence),
    'reason_codes' => $reasons,
    'phase_two_classification' => 'REVIEW_CANDIDATE',
    'phase_two_complete' => false,
    'operations_execution_authorized' => false,
    'runtime_change_authorized' => false,
    'remote_resource_deletion_authorized' => false,
    'provider_submission_authorized' => false,
    'live_search_mutation' => false,
];

fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
exit($reasons === [] ? 0 : 1);
