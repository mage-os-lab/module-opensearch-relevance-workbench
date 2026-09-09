<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Setup\Patch\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class QuarantineUnboundLlmSubmissions implements DataPatchInterface
{
    public function __construct(private readonly ResourceConnection $resourceConnection)
    {
    }

    public function apply(): self
    {
        // Earlier versions could send a paid request while leaving the row AUTHORIZED.
        // Neither a missing remote ID nor a timeout proves that the request was rejected.
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('osrw_judgment_run'),
            [
                'state' => 'SUBMISSION_UNKNOWN',
                'state_reason_codes_json' => '["LEGACY_SUBMISSION_REQUIRES_RECONCILIATION"]',
            ],
            [
                'source_type = ?' => 'LLM',
                'state = ?' => 'AUTHORIZED',
                'remote_judgment_id IS NULL' => null,
            ]
        );

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
