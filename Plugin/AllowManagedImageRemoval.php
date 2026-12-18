<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Plugin;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Gallery\DeleteValidator;
use Magento\Framework\App\ResourceConnection;

/**
 * Store-view roles of a marked image are written by NativeRoleWriter, so they must not block its removal;
 * the gallery delete clears them in every store view.
 */
class AllowManagedImageRemoval
{
    public function __construct(
        private readonly ResourceConnection $resource,
    ) {
    }

    /**
     * @param \Magento\Framework\Phrase[] $result
     * @return \Magento\Framework\Phrase[]
     */
    public function afterValidate(DeleteValidator $subject, array $result, ProductInterface $product, string $imageFile): array
    {
        if (!$result) {
            return $result;
        }

        $connection = $this->resource->getConnection();
        $isMarked = $connection->fetchOne(
            $connection->select()
                ->from(['g' => $this->resource->getTableName('catalog_product_entity_media_gallery')], ['value_id'])
                ->join(
                    ['t' => $this->resource->getTableName('catalog_product_entity_media_gallery_value_to_entity')],
                    't.value_id = g.value_id',
                    []
                )
                ->join(['m' => $this->resource->getTableName('movecloser_localized_media_marker')], 'm.value_id = g.value_id', [])
                ->where('t.entity_id = ?', (int) $product->getId())
                ->where('g.value = ?', $imageFile)
                ->limit(1)
        );

        return $isMarked ? [] : $result;
    }
}
