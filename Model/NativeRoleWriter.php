<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Model;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;

/**
 * Mirrors the marker roles of localized_media_gallery into the native per-store image roles.
 * Roles of unmarked items are ignored: they are read from these very values and would pin them.
 */
class NativeRoleWriter
{
    private const ROLES = ['is_base' => 'image', 'is_small' => 'small_image', 'is_thumbnail' => 'thumbnail'];

    public function __construct(
        private readonly MediaVisibilityProvider $mediaVisibilityProvider,
        private readonly ResourceConnection $resource,
        private readonly EavConfig $eavConfig,
    ) {
    }

    public function write(int $productId): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_product_entity_varchar');

        // All store views of the product, not only the export's scope: an "all stores" marker reaches every one.
        $storeIds = $connection->fetchCol(
            $connection->select()
                ->from(['s' => $this->resource->getTableName('store')], ['store_id'])
                ->join(['w' => $this->resource->getTableName('catalog_product_website')], 'w.website_id = s.website_id', [])
                ->where('w.product_id = ?', $productId)
        );

        foreach ($storeIds as $storeId) {
            $storeId = (int) $storeId;
            $items = array_filter(
                $this->mediaVisibilityProvider->getItems($productId, $storeId),
                static fn (array $item): bool => $item['marked']
            );

            foreach (self::ROLES as $flag => $code) {
                $attributeId = (int) $this->eavConfig->getAttribute(Product::ENTITY, $code)->getId();
                $file = current(array_filter($items, static fn (array $item): bool => $item[$flag]))['file'] ?? null;

                if ($file === null) {
                    $connection->delete($table, [
                        'attribute_id = ?' => $attributeId,
                        'store_id = ?'     => $storeId,
                        'entity_id = ?'    => $productId,
                    ]);

                    continue;
                }

                $connection->insertOnDuplicate($table, [
                    'attribute_id' => $attributeId,
                    'store_id'     => $storeId,
                    'entity_id'    => $productId,
                    'value'        => $file,
                ], ['value']);
            }
        }
    }
}
