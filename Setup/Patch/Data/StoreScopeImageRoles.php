<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Setup\Patch\Data;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Restores the store-view scope of the image roles; a global role cannot hold a per-store value.
 */
class StoreScopeImageRoles implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly EavSetupFactory $eavSetupFactory,
    ) {
    }

    public function apply(): self
    {
        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);

        foreach (['image', 'small_image', 'thumbnail'] as $code) {
            $eavSetup->updateAttribute(Product::ENTITY, $code, 'is_global', ScopedAttributeInterface::SCOPE_STORE);
        }

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
