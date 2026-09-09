<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Plugin\Catalog;

use Magento\Catalog\Block\Product\ProductList\Toolbar;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Collection;
use MageOS\OpenSearchRelevanceWorkbench\Plugin\Catalog\SearchResultToolbarOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchResultToolbarOrderTest extends TestCase
{
    private Http $request;
    private Toolbar $toolbar;

    protected function setUp(): void
    {
        $this->request = $this->createStub(Http::class);
        $this->toolbar = $this->createStub(Toolbar::class);
        $this->toolbar->method('getAvailableOrders')->willReturn([
            'name' => 'Product Name',
            'price' => 'Price',
            'relevance' => 'Relevance',
        ]);
    }

    #[DataProvider('relevanceDefaultProvider')]
    public function testUsesRelevanceForCatalogSearchDefault(
        string $fullActionName,
        ?string $requestedOrder
    ): void {
        $this->request->method('getFullActionName')->willReturn($fullActionName);
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $name): ?string => $name === 'product_list_order' ? $requestedOrder : null
        );

        $plugin = new SearchResultToolbarOrder($this->request);

        self::assertSame('relevance', $plugin->afterGetCurrentOrder($this->toolbar, 'name'));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function relevanceDefaultProvider(): iterable
    {
        yield 'basic search with no requested order' => ['catalogsearch_result_index', null];
        yield 'basic search with explicit relevance' => ['catalogsearch_result_index', 'relevance'];
    }

    #[DataProvider('preservedOrderProvider')]
    public function testPreservesExplicitOrNonSearchOrder(
        string $fullActionName,
        ?string $requestedOrder,
        string $resolvedOrder
    ): void {
        $this->request->method('getFullActionName')->willReturn($fullActionName);
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $name): ?string => $name === 'product_list_order' ? $requestedOrder : null
        );

        $plugin = new SearchResultToolbarOrder($this->request);

        self::assertSame($resolvedOrder, $plugin->afterGetCurrentOrder($this->toolbar, $resolvedOrder));
    }

    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function preservedOrderProvider(): iterable
    {
        yield 'explicit name on search' => ['catalogsearch_result_index', 'name', 'name'];
        yield 'explicit price on search' => ['catalogsearch_result_index', 'price', 'price'];
        yield 'advanced search default' => ['catalogsearch_advanced_result', null, 'name'];
        yield 'category default' => ['catalog_category_view', null, 'name'];
    }

    public function testUsesRelevanceDuringInitialSearchToolbarConfiguration(): void
    {
        $this->request->method('getFullActionName')->willReturn('catalogsearch_result_index');
        $this->request->method('getParam')->willReturn(null);
        $this->toolbar = $this->createStub(Toolbar::class);
        $this->toolbar->method('getAvailableOrders')->willReturn(['name' => 'Product Name']);

        $plugin = new SearchResultToolbarOrder($this->request);

        self::assertSame('relevance', $plugin->afterGetCurrentOrder($this->toolbar, 'name'));
    }

    public function testCorrectsCachedOrderBeforeSearchCollectionIsSorted(): void
    {
        $this->request->method('getFullActionName')->willReturn('catalogsearch_result_index');
        $this->request->method('getParam')->willReturn(null);
        $toolbar = $this->createMock(Toolbar::class);
        $toolbar->method('getAvailableOrders')->willReturn([
            'position' => 'Position',
            'name' => 'Product Name',
            'price' => 'Price',
        ]);
        $setDataCalls = [];
        $toolbar->expects(self::exactly(2))
            ->method('setData')
            ->willReturnCallback(
                static function (string $key, string $value) use (&$setDataCalls, $toolbar): Toolbar {
                    $setDataCalls[] = [$key, $value];

                    return $toolbar;
                }
            );
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())
            ->method('setOrder')
            ->with('relevance', 'desc')
            ->willReturnSelf();
        $plugin = new SearchResultToolbarOrder($this->request);

        self::assertSame([$collection], $plugin->beforeSetCollection($toolbar, $collection));
        self::assertSame([
            ['_current_grid_order', 'relevance'],
            ['_current_grid_direction', 'desc'],
        ], $setDataCalls);
    }

    public function testPreservesExplicitAscendingRelevanceDirection(): void
    {
        $this->request->method('getFullActionName')->willReturn('catalogsearch_result_index');
        $this->request->method('getParam')->willReturnMap([
            ['product_list_order', null, 'relevance'],
            ['product_list_dir', null, 'asc'],
        ]);
        $toolbar = $this->createMock(Toolbar::class);
        $setDataCalls = [];
        $toolbar->expects(self::exactly(2))
            ->method('setData')
            ->willReturnCallback(
                static function (string $key, string $value) use (&$setDataCalls, $toolbar): Toolbar {
                    $setDataCalls[] = [$key, $value];

                    return $toolbar;
                }
            );
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())
            ->method('setOrder')
            ->with('relevance', 'asc')
            ->willReturnSelf();
        $plugin = new SearchResultToolbarOrder($this->request);

        self::assertSame([$collection], $plugin->beforeSetCollection($toolbar, $collection));
        self::assertSame([
            ['_current_grid_order', 'relevance'],
            ['_current_grid_direction', 'asc'],
        ], $setDataCalls);
    }

    public function testPreservesCachedOrderBeforeExplicitNameSort(): void
    {
        $this->request->method('getFullActionName')->willReturn('catalogsearch_result_index');
        $this->request->method('getParam')->willReturn('name');
        $toolbar = $this->createMock(Toolbar::class);
        $toolbar->expects(self::never())->method('setData');
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::never())->method('setOrder');
        $plugin = new SearchResultToolbarOrder($this->request);

        self::assertSame([$collection], $plugin->beforeSetCollection($toolbar, $collection));
    }
}
