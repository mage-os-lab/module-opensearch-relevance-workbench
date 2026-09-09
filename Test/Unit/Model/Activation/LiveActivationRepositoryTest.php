<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Activation;

use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LiveActivationRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\UuidGenerator;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LiveActivationRepositoryTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';
    private const REMOTE = '22222222-2222-4222-8222-222222222222';

    public static function rollbackRequests(): iterable
    {
        yield 'reviewed state' => [self::ID];
        yield 'missing state' => [null];
        yield 'empty state' => [''];
    }

    #[DataProvider('rollbackRequests')]
    public function testDuplicateExpertRollbackDoesNotReactivateRemovedCandidate(?string $expected): void
    {
        $initial = [
            'activation_uuid' => self::ID, 'store_id' => 1, 'action' => 'APPLY',
            'candidate_uuid' => self::REMOTE, 'source_experiment_uuid' => self::REMOTE,
            'previous_activation_uuid' => null,
            'transformation_json' => '{"boosts":{"name":6.0},"type":"FIELD_BOOST"}',
            'candidate_sha256' => str_repeat('a', 64), 'index_evidence_sha256' => str_repeat('b', 64),
            'target_alias' => 'review-products', 'actor_id' => 7, 'created_at' => '2026-09-09 10:00:00',
        ];
        $events = [];
        $read = 0;
        $adapter = $this->createStub(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $select = $this->createStub(\Magento\Framework\DB\Select::class);
        foreach (['from', 'joinInner', 'where', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $adapter->method('select')->willReturn($select);
        $adapter->method('fetchRow')->willReturnCallback(static function () use (&$read, &$events, $initial): array {
            return match ($read++) { 0 => $initial, 1 => $events[0], 2 => $initial };
        });
        $adapter->method('insert')->willReturnCallback(static function ($table, $row) use (&$events): int {
            if ($table === 'osrw_live_activation') { $events[] = $row; }
            return 1;
        });
        $resource = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        $repo = new LiveActivationRepository($resource, new CanonicalJson(), new UuidGenerator());
        if ($expected !== self::ID) {
            $this->expectException(\RuntimeException::class);
        }
        // Each POST carries the live UUID from the rendered form.
        $repo->rollback(1, 7, '2026-09-09T10:01:00Z', 'review-rollback-1', $expected);
        self::assertSame('STOCK', json_decode($events[0]['transformation_json'], true)['type']);
        try {
            $repo->rollback(1, 7, '2026-09-09T10:01:01Z', 'review-rollback-2', self::ID);
            self::fail('The stale rollback must be rejected');
        } catch (\RuntimeException) {
            self::assertCount(1, $events);
        }
    }

}
