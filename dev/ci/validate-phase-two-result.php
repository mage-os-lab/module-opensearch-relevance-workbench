<?php

declare(strict_types=1);

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoResultEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

if ($argc !== 4) {
    fwrite(
        STDERR,
        "Usage: php validate-phase-two-result.php /path/to/preregistration.json "
        . "/path/to/authorization.json /path/to/result.json\n"
    );
    exit(2);
}

$repositoryRoot = dirname(__DIR__, 2);

require $repositoryRoot . '/vendor/autoload.php';

/**
 * @return array<string, mixed>
 */
function readPhaseTwoResultJsonObject(string $path, string $label): array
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

$preregistration = readPhaseTwoResultJsonObject((string)$argv[1], 'Phase 2 preregistration');
$authorization = readPhaseTwoResultJsonObject((string)$argv[2], 'Phase 2 authorization evidence');
$resultEvidence = readPhaseTwoResultJsonObject((string)$argv[3], 'Phase 2 result evidence');
$canonicalJson = new CanonicalJson();
$authorizationValidator = new PhaseTwoAuthorizationEvidenceValidator(
    new PhaseTwoPreregistrationValidator(),
    $canonicalJson
);
$reasons = (new PhaseTwoResultEvidenceValidator(
    $authorizationValidator,
    $canonicalJson
))->validate($preregistration, $authorization, $resultEvidence);
$result = [
    'phase_two_result_evidence' => $reasons === [] ? 'PASS' : 'BLOCKED',
    'preregistration_sha256' => $canonicalJson->hash($preregistration),
    'authorization_record_sha256' => $canonicalJson->hash($authorization),
    'result_record_sha256' => $canonicalJson->hash($resultEvidence),
    'reason_codes' => $reasons,
    'phase_two_classification' => 'REVIEW_CANDIDATE',
    'phase_two_complete' => false,
    'provider_submission_authorized' => false,
    'live_search_mutation' => false,
];

fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
exit($reasons === [] ? 0 : 1);
