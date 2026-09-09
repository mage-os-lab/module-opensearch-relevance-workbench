<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Admin;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreViewLabeler;
use PHPUnit\Framework\TestCase;

class StoreViewLabelerTest extends TestCase
{
    public function testLabelsAStoreWithItsNameAndStableId(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getName')->willReturn('WANDS');

        $repository = $this->createMock(StoreRepositoryInterface::class);
        $repository->expects(self::once())->method('getById')->with(2)->willReturn($store);

        self::assertSame('WANDS (#2)', (new StoreViewLabeler($repository))->label(2));
    }

    public function testFallsBackToTheStableIdWhenTheStoreIsUnavailable(): void
    {
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException());

        self::assertSame('Store #7', (new StoreViewLabeler($repository))->label(7));
    }

    public function testFallsBackToTheStableIdWhenTheStoreNameIsBlank(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getName')->willReturn('  ');

        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getById')->willReturn($store);

        self::assertSame('Store #3', (new StoreViewLabeler($repository))->label(3));
    }

    public function testCachesLabelsForRepeatedArtifactRows(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getName')->willReturn('WANDS');

        $repository = $this->createMock(StoreRepositoryInterface::class);
        $repository->expects(self::once())->method('getById')->with(2)->willReturn($store);
        $labeler = new StoreViewLabeler($repository);

        self::assertSame('WANDS (#2)', $labeler->label(2));
        self::assertSame('WANDS (#2)', $labeler->label(2));
    }

    public function testLabelsMissingArtifactLineageAsUnavailable(): void
    {
        $repository = $this->createMock(StoreRepositoryInterface::class);
        $repository->expects(self::never())->method('getById');

        self::assertSame('Store unavailable', (new StoreViewLabeler($repository))->label(0));
    }
}
