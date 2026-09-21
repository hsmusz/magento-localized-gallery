<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Model\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Store\Api\Data\StoreInterface;
use MoveCloser\LocalizedMedia\Model\MediaVisibilityProvider;

/**
 * Resolves ProductInterface.localized_media_gallery for the current store view.
 */
class LocalizedMediaGallery implements ResolverInterface
{
    public function __construct(
        private readonly MediaVisibilityProvider $provider,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null,
    ) {
        if (!isset($value['model'])) {
            throw new GraphQlInputException(__('"model" value should be specified'));
        }

        $productId = (int) $value['model']->getId();

        /** @var StoreInterface $store */
        $store = $context->getExtensionAttributes()->getStore();

        return $this->provider->getItems($productId, (int) $store->getId());
    }
}
