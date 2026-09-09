<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Plugin\Catalog;

use Magento\Catalog\Block\Product\ProductList\Toolbar;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Collection;

class SearchResultToolbarOrder
{
    private const ORDER_PARAM = 'product_list_order';
    private const DIRECTION_PARAM = 'product_list_dir';
    private const RELEVANCE_ORDER = 'relevance';
    private const DEFAULT_RELEVANCE_DIRECTION = 'desc';
    private const SEARCH_ACTION = 'catalogsearch_result_index';

    public function __construct(private readonly Http $request)
    {
    }

    public function afterGetCurrentOrder(Toolbar $subject, string $resolvedOrder): string
    {
        return $this->shouldUseRelevance() ? self::RELEVANCE_ORDER : $resolvedOrder;
    }

    /**
     * @return array{Collection}
     */
    public function beforeSetCollection(Toolbar $subject, Collection $collection): array
    {
        if ($this->shouldUseRelevance()) {
            $direction = $this->getRelevanceDirection();
            $subject->setData('_current_grid_order', self::RELEVANCE_ORDER);
            $subject->setData('_current_grid_direction', $direction);
            $collection->setOrder(self::RELEVANCE_ORDER, $direction);
        }

        return [$collection];
    }

    private function shouldUseRelevance(): bool
    {
        if ($this->request->getFullActionName() !== self::SEARCH_ACTION) {
            return false;
        }

        $requestedOrder = $this->request->getParam(self::ORDER_PARAM);

        if ($requestedOrder !== null && $requestedOrder !== self::RELEVANCE_ORDER) {
            return false;
        }

        return true;
    }

    private function getRelevanceDirection(): string
    {
        $requestedDirection = $this->request->getParam(self::DIRECTION_PARAM);

        if (!is_string($requestedDirection)) {
            return self::DEFAULT_RELEVANCE_DIRECTION;
        }

        $requestedDirection = strtolower($requestedDirection);

        return in_array($requestedDirection, ['asc', 'desc'], true)
            ? $requestedDirection
            : self::DEFAULT_RELEVANCE_DIRECTION;
    }
}
