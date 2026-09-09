<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Admin;

use Magento\Backend\Model\Session;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreContextStorage;
use PHPUnit\Framework\TestCase;

class StoreContextStorageTest extends TestCase
{
    public function testReadsAndWritesTheBackendSessionNamespace(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())
            ->method('getData')
            ->with('osrw_store_context_id')
            ->willReturn('2');
        $session->expects(self::once())
            ->method('__call')
            ->with('setOsrwStoreContextId', [2]);
        $storage = new StoreContextStorage($session);

        self::assertSame(2, $storage->get());

        $storage->set(2);
    }
}
