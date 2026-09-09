<?php

declare(strict_types=1);

use MageOS\OpenSearchRelevanceWorkbench\Model\Acceptance\PhaseTwoPreregistrationValidator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php validate-phase-two-preregistration.php /path/to/preregistration.json\n");
    exit(2);
}

$repositoryRoot = dirname(__DIR__, 2);
$path = (string)$argv[1];
$size = is_file($path) ? filesize($path) : false;

if ($size === false || $size < 2 || $size > 1_048_576) {
    fwrite(STDERR, "Phase 2 preregistration must be a regular JSON file no larger than 1 MiB.\n");
    exit(2);
}

require $repositoryRoot . '/vendor/autoload.php';

$contents = file_get_contents($path);

if (!is_string($contents)) {
    fwrite(STDERR, "Could not read Phase 2 preregistration.\n");
    exit(2);
}

try {
    $record = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    fwrite(STDERR, "Phase 2 preregistration is not valid JSON.\n");
    exit(2);
}

if (!is_array($record) || array_is_list($record)) {
    fwrite(STDERR, "Phase 2 preregistration must be one JSON object.\n");
    exit(2);
}

$reasons = (new PhaseTwoPreregistrationValidator())->validate($record);
$result = [
    'phase_two_preregistration' => $reasons === [] ? 'PASS' : 'BLOCKED',
    'record_sha256' => (new CanonicalJson())->hash($record),
    'reason_codes' => $reasons,
    'provider_submission_authorized' => false,
    'live_search_mutation' => false,
];

fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
exit($reasons === [] ? 0 : 1);
