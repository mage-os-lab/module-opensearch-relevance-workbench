<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Admin;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\JudgmentHistoryStoreResolver;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\QuerySnapshotRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\ApprovedQuerySnapshot;
use PHPUnit\Framework\TestCase;

class JudgmentHistoryStoreResolverTest extends TestCase
{
    public function testAddsStoreIdsAndCachesRepeatedSnapshots(): void
    {
        $snapshot = $this->createStub(ApprovedQuerySnapshot::class);
        $snapshot->method('getStoreId')->willReturn(2);

        $repository = $this->createMock(QuerySnapshotRepository::class);
        $repository->expects(self::once())
            ->method('getApproved')->with('snapshot-1')->willReturn($snapshot);
        $resolver = new JudgmentHistoryStoreResolver($repository);

        $resolved = $resolver->addStoreIds([
            ['judgment_uuid' => 'human-1', 'query_snapshot_uuid' => 'snapshot-1'],
            ['judgment_uuid' => 'llm-1', 'query_snapshot_uuid' => 'snapshot-1'],
        ]);

        self::assertSame(2, $resolved[0]['store_id']);
        self::assertSame(2, $resolved[1]['store_id']);
    }

    public function testMarksMissingSnapshotLineageUnavailable(): void
    {
        $repository = $this->createStub(QuerySnapshotRepository::class);
        $repository->method('getApproved')->willThrowException(new NoSuchEntityException());
        $resolver = new JudgmentHistoryStoreResolver($repository);

        $resolved = $resolver->addStoreIds([
            ['judgment_uuid' => 'legacy-1', 'query_snapshot_uuid' => 'missing'],
            ['judgment_uuid' => 'legacy-2', 'query_snapshot_uuid' => null],
        ]);

        self::assertSame(0, $resolved[0]['store_id']);
        self::assertSame(0, $resolved[1]['store_id']);
    }
}
