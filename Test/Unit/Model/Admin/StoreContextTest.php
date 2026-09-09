<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Admin;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreIsInactiveException;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreContext;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreContextStorage;
use PHPUnit\Framework\TestCase;

class StoreContextTest extends TestCase
{
    public function testSelectsAndFiltersAnActiveStore(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $repository = $this->createMock(StoreRepositoryInterface::class);
        $repository->expects(self::once())->method('getActiveStoreById')->with(2)->willReturn($store);
        $storage = $this->createMock(StoreContextStorage::class);
        $storage->expects(self::once())->method('set')->with(2);
        $context = new StoreContext($repository, $storage);

        $context->select(2);

        self::assertSame(2, $context->getSelectedStoreId());
        self::assertTrue($context->allows(2));
        self::assertFalse($context->allows(1));
        self::assertSame(
            [['store_id' => 2, 'artifact' => 'wands']],
            $context->filterRows([
                ['store_id' => 1, 'artifact' => 'default'],
                ['store_id' => 2, 'artifact' => 'wands'],
            ])
        );
    }

    public function testZeroSelectsAllStores(): void
    {
        $repository = $this->createMock(StoreRepositoryInterface::class);
        $repository->expects(self::never())->method('getActiveStoreById');
        $storage = $this->createMock(StoreContextStorage::class);
        $storage->expects(self::once())->method('set')->with(0);
        $context = new StoreContext($repository, $storage);

        $context->select(0);

        self::assertSame(0, $context->getSelectedStoreId());
        self::assertTrue($context->allows(1));
        self::assertSame(
            [['store_id' => 1], ['store_id' => 2]],
            $context->filterRows([['store_id' => 1], ['store_id' => 2]])
        );
    }

    public function testClearsAStaleSessionStore(): void
    {
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getActiveStoreById')->willThrowException(new NoSuchEntityException());
        $storage = $this->createMock(StoreContextStorage::class);
        $storage->expects(self::once())->method('get')->willReturn(7);
        $storage->expects(self::once())->method('set')->with(0);
        $context = new StoreContext($repository, $storage);

        self::assertSame(0, $context->getSelectedStoreId());
    }

    public function testClearsAnInactiveSessionStore(): void
    {
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getActiveStoreById')->willThrowException(new StoreIsInactiveException());
        $storage = $this->createMock(StoreContextStorage::class);
        $storage->expects(self::once())->method('get')->willReturn(7);
        $storage->expects(self::once())->method('set')->with(0);
        $context = new StoreContext($repository, $storage);

        self::assertSame(0, $context->getSelectedStoreId());
    }
}
