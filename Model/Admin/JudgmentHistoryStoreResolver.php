<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Admin;

use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\QuerySnapshotRepository;
use Throwable;

class JudgmentHistoryStoreResolver
{
    /**
     * @var array<string, int>
     */
    private array $storeIds = [];

    public function __construct(
        private readonly QuerySnapshotRepository $snapshotRepository
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function addStoreIds(array $rows): array
    {
        foreach ($rows as &$row) {
            $snapshotUuid = $row['query_snapshot_uuid'] ?? null;

            if (!is_string($snapshotUuid) || $snapshotUuid === '') {
                $row['store_id'] = 0;
                continue;
            }

            if (!array_key_exists($snapshotUuid, $this->storeIds)) {
                try {
                    $this->storeIds[$snapshotUuid] = $this->snapshotRepository
                        ->getApproved($snapshotUuid)
                        ->getStoreId();
                } catch (Throwable) {
                    $this->storeIds[$snapshotUuid] = 0;
                }
            }

            $row['store_id'] = $this->storeIds[$snapshotUuid];
        }
        unset($row);

        return $rows;
    }
}
