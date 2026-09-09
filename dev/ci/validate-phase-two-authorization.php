<?php

declare(strict_types=1);

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoAuthorizationEvidenceValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

if ($argc !== 3) {
    fwrite(
        STDERR,
        "Usage: php validate-phase-two-authorization.php /path/to/preregistration.json "
        . "/path/to/authorization.json\n"
    );
    exit(2);
}

$repositoryRoot = dirname(__DIR__, 2);

require $repositoryRoot . '/vendor/autoload.php';

/**
 * @return array<string, mixed>
 */
function readJsonObject(string $path, string $label): array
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

$preregistration = readJsonObject((string)$argv[1], 'Phase 2 preregistration');
$authorization = readJsonObject((string)$argv[2], 'Phase 2 authorization evidence');
$canonicalJson = new CanonicalJson();
$reasons = (new PhaseTwoAuthorizationEvidenceValidator(
    new PhaseTwoPreregistrationValidator(),
    $canonicalJson
))->validate($preregistration, $authorization);
$result = [
    'phase_two_authorization_evidence' => $reasons === [] ? 'PASS' : 'BLOCKED',
    'preregistration_sha256' => $canonicalJson->hash($preregistration),
    'authorization_record_sha256' => $canonicalJson->hash($authorization),
    'reason_codes' => $reasons,
    'provider_submission_authorized' => false,
    'live_search_mutation' => false,
];

fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
exit($reasons === [] ? 0 : 1);
