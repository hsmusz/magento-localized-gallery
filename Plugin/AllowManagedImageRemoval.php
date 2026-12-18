<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Plugin;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Gallery\DeleteValidator;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\Store;

/**
 * Lifts the "role in another store" block of a marked image when only the store-view roles written by
 * NativeRoleWriter hold it; default-scope and other media roles still protect it.
 */
class AllowManagedImageRemoval
{
    private const MANAGED_ROLES = ['image', 'small_image', 'thumbnail'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MediaConfig $mediaConfig,
    ) {
    }

    /**
     * @param \Magento\Framework\Phrase[] $result
     * @return \Magento\Framework\Phrase[]
     */
    public function afterValidate(DeleteValidator $subject, array $result, ProductInterface $product, string $imageFile): array
    {
        if (!$result || !$this->isMarked($product, $imageFile) || $this->hasUnmanagedRole($product, $imageFile)) {
            return $result;
        }

        return [];
    }

    private function isMarked(ProductInterface $product, string $imageFile): bool
    {
        $connection = $this->resource->getConnection();

        return (bool) $connection->fetchOne(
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
    }

    /**
     * Same stores as DeleteValidator::getImagesWithRolesInOtherStores.
     */
    private function hasUnmanagedRole(ProductInterface $product, string $imageFile): bool
    {
        $connection = $this->resource->getConnection();
        $storeIds = array_diff(
            array_merge($product->getStoreIds(), [Store::DEFAULT_STORE_ID]),
            [(int) $product->getStoreId()]
        );

        return (bool) $connection->fetchOne(
            $connection->select()
                ->from(['v' => $this->resource->getTableName('catalog_product_entity_varchar')], ['value_id'])
                ->join(['a' => $this->resource->getTableName('eav_attribute')], 'a.attribute_id = v.attribute_id', [])
                ->where('v.entity_id = ?', (int) $product->getId())
                ->where('v.value = ?', $imageFile)
                ->where('v.store_id IN (?)', $storeIds)
                ->where('a.attribute_code IN (?)', $this->mediaConfig->getMediaAttributeCodes())
                ->where($connection->quoteInto('v.store_id = 0 OR a.attribute_code NOT IN (?)', self::MANAGED_ROLES))
                ->limit(1)
        );
    }
}
