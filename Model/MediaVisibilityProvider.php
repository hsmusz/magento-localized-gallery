<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Model;

use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Computes the media gallery a product should expose in a given store view.
 *
 * Marker semantics (table movecloser_localized_media_marker):
 *  - marker row for the requested store_id  -> visible, roles from the row (localized image);
 *  - no store-specific row but a store_id=0 row -> visible in every store (non-localized PIM image);
 *  - the value has markers but none apply here -> hidden (localized image for another locale);
 *  - the value has NO markers at all -> visible everywhere with native roles (manual image) - never touched.
 *
 * On top of that, Magento's own per-store-view "Hide from Product Page" flag wins over everything:
 * an entry disabled in this store view never reaches the storefront. That is the only visibility
 * control for videos - the PIM does not export them, so they carry no markers.
 */
class MediaVisibilityProvider
{
    private const TABLE = 'movecloser_localized_media_marker';

    private const MEDIA_TYPE_VIDEO = 'external-video';

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * @return list<array{url: string, file: string, label: ?string, position: int, is_base: bool, is_small: bool,
     *                    is_thumbnail: bool, marked: bool, media_type: string, video_content: ?array<string, mixed>}>
     */
    public function getItems(int $productId, int $storeId): array
    {
        $product = $this->productRepository->getById($productId, false, $storeId, true);
        $entries = $product->getMediaGalleryEntries() ?? [];

        if (!$entries) {
            return [];
        }

        $valueIds = array_map(static fn ($e): int => (int) $e->getId(), $entries);
        [$markerByValueStore, $valueHasMarker] = $this->loadMarkers($valueIds);

        // value_id breaks position ties - a PIM export can create an image on a position already
        // taken by a manually added item (a video), and without the tie-break MySQL decides.
        usort(
            $entries,
            static fn ($a, $b): int => [(int) $a->getPosition(), (int) $a->getId()]
                <=> [(int) $b->getPosition(), (int) $b->getId()]
        );

        $store = $this->storeManager->getStore($storeId);
        $baseMediaUrl = rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/');

        $items = [];

        foreach ($entries as $entry) {
            // Native "Hide from Product Page", resolved for this store view with a fallback to the
            // default scope. Overrides the markers and is the only visibility control videos have.
            if ((int) $entry->isDisabled() === 1) {
                continue;
            }

            $valueId = (int) $entry->getId();
            $mediaType = (string) $entry->getMediaType();
            $isVideo = $mediaType === self::MEDIA_TYPE_VIDEO;
            $marker = $markerByValueStore[$valueId][$storeId] ?? $markerByValueStore[$valueId][0] ?? null;

            if ($marker !== null) {
                $isBase = (bool) $marker['is_base'];
                $isSmall = (bool) $marker['is_small'];
                $isThumbnail = (bool) $marker['is_thumbnail'];
            } elseif (!empty($valueHasMarker[$valueId])) {
                // Managed (localized) image that does not belong to this store view -> hidden here.
                continue;
            } else {
                // Manual / non-managed image: visible everywhere, roles from the native gallery types.
                $types = $entry->getTypes() ?? [];
                $isBase = in_array('image', $types, true);
                $isSmall = in_array('small_image', $types, true);
                $isThumbnail = in_array('thumbnail', $types, true);
            }

            if ($isVideo) {
                // A video's preview file can be flagged as a native image role; the storefront still
                // must not render it as the base/small/thumbnail image.
                $isBase = false;
                $isSmall = false;
                $isThumbnail = false;
            }

            $items[] = [
                'url'           => $baseMediaUrl . '/catalog/product' . $entry->getFile(),
                'file'          => (string) $entry->getFile(),
                'label'         => $entry->getLabel(),
                'position'      => (int) $entry->getPosition(),
                'is_base'       => $isBase,
                'is_small'      => $isSmall,
                'is_thumbnail'  => $isThumbnail,
                'marked'        => $marker !== null,
                'media_type'    => $mediaType,
                'video_content' => $isVideo ? $this->extractVideoContent($entry) : null,
            ];
        }

        return $items;
    }

    /**
     * Video details of an external-video entry, shaped like the core
     * ProductMediaGalleryEntriesVideoContent GraphQL type. Values are already resolved for the
     * requested store view - Magento_ProductVideo loads them with the product's store scope.
     *
     * @param \Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface $entry
     * @return array<string, ?string>|null
     */
    private function extractVideoContent(ProductAttributeMediaGalleryEntryInterface $entry): ?array
    {
        $content = $entry->getExtensionAttributes()?->getVideoContent();

        if ($content === null) {
            return null;
        }

        return [
            'media_type'        => $content->getMediaType(),
            'video_provider'    => $content->getVideoProvider(),
            'video_url'         => $content->getVideoUrl(),
            'video_title'       => $content->getVideoTitle(),
            'video_description' => $content->getVideoDescription(),
            'video_metadata'    => $content->getVideoMetadata(),
        ];
    }

    /**
     * @param list<int> $valueIds
     * @return array{0: array<int, array<int, array<string, mixed>>>, 1: array<int, bool>}
     */
    private function loadMarkers(array $valueIds): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $select = $connection->select()
            ->from($table)
            ->where('value_id IN (?)', $valueIds);

        $byValueStore = [];
        $hasMarker = [];

        foreach ($connection->fetchAll($select) as $row) {
            $valueId = (int) $row['value_id'];
            $byValueStore[$valueId][(int) $row['store_id']] = $row;
            $hasMarker[$valueId] = true;
        }

        return [$byValueStore, $hasMarker];
    }
}
