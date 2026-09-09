<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Merchant;

class ProductCards
{
    public function __construct(
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ProductCollectionFactory $collections,
        private readonly \Magento\Catalog\Model\Product\Media\Config $media
    ) {
    }

    /**
     * @param list<string> $ids
     * @return array<int, array{image: string}>
     */
    public function get(int $storeId, array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn (string $id): bool => ctype_digit($id) && (int)$id > 0));
        if ($ids === []) {
            return [];
        }
        $products = $this->collections->create()->setStoreId($storeId)
            ->addAttributeToSelect('small_image')->addIdFilter(array_slice($ids, 0, 100));
        $result = [];
        foreach ($products as $product) {
            $image = (string)$product->getData('small_image');
            if ($image !== '' && $image !== 'no_selection') {
                $result[(int)$product->getId()] = ['image' => $this->media->getMediaUrl($image)];
            }
        }
        return $result;
    }
}
