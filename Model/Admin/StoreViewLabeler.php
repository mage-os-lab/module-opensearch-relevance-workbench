<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Admin;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;

class StoreViewLabeler
{
    /**
     * @var array<int, string>
     */
    private array $labels = [];

    public function __construct(
        private readonly StoreRepositoryInterface $storeRepository
    ) {
    }

    public function label(int $storeId): string
    {
        if ($storeId < 1) {
            return 'Store unavailable';
        }

        if (isset($this->labels[$storeId])) {
            return $this->labels[$storeId];
        }

        $fallback = sprintf('Store #%d', $storeId);

        try {
            $name = trim((string)$this->storeRepository->getById($storeId)->getName());
        } catch (NoSuchEntityException) {
            return $this->labels[$storeId] = $fallback;
        }

        return $this->labels[$storeId] = $name === ''
            ? $fallback
            : sprintf('%s (#%d)', $name, $storeId);
    }
}
