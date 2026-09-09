<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Merchant;

class ProductCollectionFactory
{
    public function __construct(private readonly \Magento\Framework\ObjectManagerInterface $objectManager)
    {
    }

    public function create(): \Magento\Catalog\Model\ResourceModel\Product\Collection
    {
        return $this->objectManager->create(\Magento\Catalog\Model\ResourceModel\Product\Collection::class);
    }
}
