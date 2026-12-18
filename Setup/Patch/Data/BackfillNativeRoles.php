<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Setup\Patch\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use MoveCloser\LocalizedMedia\Model\NativeRoleWriter;

/**
 * Writes the native per-store roles of every product whose markers were stored before the writer existed.
 */
class BackfillNativeRoles implements DataPatchInterface
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly NativeRoleWriter $nativeRoleWriter,
    ) {
    }

    public function apply(): self
    {
        $connection = $this->resource->getConnection();
        $productIds = $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from(['m' => $this->resource->getTableName('movecloser_localized_media_marker')], [])
                ->join(
                    ['t' => $this->resource->getTableName('catalog_product_entity_media_gallery_value_to_entity')],
                    't.value_id = m.value_id',
                    ['entity_id']
                )
        );

        foreach ($productIds as $productId) {
            $this->nativeRoleWriter->write((int) $productId);
        }

        return $this;
    }

    public static function getDependencies(): array
    {
        return [StoreScopeImageRoles::class];
    }

    public function getAliases(): array
    {
        return [];
    }
}
