<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Merchant;

use InvalidArgumentException;
use RuntimeException;

class ReviewRepository
{
    public function __construct(
        private readonly \Magento\Framework\App\ResourceConnection $resource,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson $json,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\UuidGenerator $uuids
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(int $storeId, int $actorId, array $data): array
    {
        if ($storeId < 1 || $actorId < 1) {
            throw new InvalidArgumentException('A store and administrator are required.');
        }
        $id = $this->uuids->generate();
        $this->resource->getConnection()->insert($this->table(), [
            'review_uuid' => $id,
            'store_id' => $storeId,
            'actor_id' => $actorId,
            'revision' => 1,
            'data_json' => $this->json->encode($data),
        ]);

        return $this->get($id, $actorId);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id, int $actorId): array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow($connection->select()->from($this->table())
            ->where('review_uuid = ?', $id)->where('actor_id = ?', $actorId));
        if (!is_array($row)) {
            throw new RuntimeException('This review is unavailable for your administrator account.');
        }
        $data = json_decode((string)$row['data_json'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Review data is unavailable.');
        }
        return ['id' => $id, 'store_id' => (int)$row['store_id'], 'actor_id' => $actorId,
            'revision' => (int)$row['revision'], 'updated_at' => (string)$row['updated_at'], 'data' => $data];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(int $storeId, int $actorId): ?array
    {
        $connection = $this->resource->getConnection();
        $id = $connection->fetchOne($connection->select()->from($this->table(), ['review_uuid'])
            ->where('store_id = ?', $storeId)->where('actor_id = ?', $actorId)
            ->order('created_at DESC')->order('review_uuid DESC')->limit(1));
        return $id ? $this->get($id, $actorId) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $storeId, int $actorId): array
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll($connection->select()->from($this->table(), ['review_uuid', 'data_json', 'updated_at'])
            ->where('store_id = ?', $storeId)->where('actor_id = ?', $actorId)->order('updated_at DESC')->limit(20));
        $result = [];
        foreach ($rows as $row) {
            $data = json_decode((string)$row['data_json'], true, 512, JSON_THROW_ON_ERROR);
            $result[] = ['id' => (string)$row['review_uuid'], 'stage' => (string)($data['stage'] ?? ''),
                'updated_at' => (string)$row['updated_at']];
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $review
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(array $review, array $data): array
    {
        $changed = $this->resource->getConnection()->update($this->table(), [
            'revision' => (int)$review['revision'] + 1,
            'data_json' => $this->json->encode($data),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['review_uuid = ?' => $review['id'], 'actor_id = ?' => $review['actor_id'],
            'revision = ?' => $review['revision']]);
        if ($changed !== 1) {
            throw new RuntimeException('This review changed in another tab. Reload it before continuing.');
        }
        return $this->get((string)$review['id'], (int)$review['actor_id']);
    }

    private function table(): string
    {
        return $this->resource->getTableName('osrw_merchant_review');
    }
}
