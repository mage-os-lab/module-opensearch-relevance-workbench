<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Admin;

use Magento\Backend\Model\Session;

class StoreContextStorage
{
    private const KEY = 'osrw_store_context_id';

    public function __construct(
        private readonly Session $session
    ) {
    }

    public function get(): int
    {
        return (int)$this->session->getData(self::KEY);
    }

    public function set(int $storeId): void
    {
        $this->session->__call('setOsrwStoreContextId', [$storeId]);
    }
}
