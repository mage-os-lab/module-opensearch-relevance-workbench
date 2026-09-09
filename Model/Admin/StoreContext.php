<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Admin;

use InvalidArgumentException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreIsInactiveException;

class StoreContext
{
    private ?int $selectedStoreId = null;

    public function __construct(
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly StoreContextStorage $storage
    ) {
    }

    public function select(int $storeId): void
    {
        if ($storeId < 0) {
            throw new InvalidArgumentException('Store context ID must not be negative');
        }

        if ($storeId > 0) {
            $this->storeRepository->getActiveStoreById($storeId);
        }

        $this->storage->set($storeId);
        $this->selectedStoreId = $storeId;
    }

    public function getSelectedStoreId(): int
    {
        if ($this->selectedStoreId !== null) {
            return $this->selectedStoreId;
        }

        $storeId = $this->storage->get();

        if ($storeId < 1) {
            return $this->selectedStoreId = 0;
        }

        try {
            $this->storeRepository->getActiveStoreById($storeId);
            $this->selectedStoreId = $storeId;
        } catch (NoSuchEntityException | StoreIsInactiveException) {
            $this->storage->set(0);
            $this->selectedStoreId = 0;
        }

        return $this->selectedStoreId;
    }

    public function allows(int $storeId): bool
    {
        $selectedStoreId = $this->getSelectedStoreId();

        return $selectedStoreId === 0 || $selectedStoreId === $storeId;
    }

    /**
     * @template T of array<string, mixed>
     * @param list<T> $rows
     * @return list<T>
     */
    public function filterRows(array $rows): array
    {
        if ($this->getSelectedStoreId() === 0) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            fn (array $row): bool => $this->allows((int)($row['store_id'] ?? 0))
        ));
    }
}
