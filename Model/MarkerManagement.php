<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Store\Api\StoreRepositoryInterface;
use MoveCloser\LocalizedMedia\Api\MarkerManagementInterface;
use Psr\Log\LoggerInterface;

/**
 * @inheritDoc
 */
class MarkerManagement implements MarkerManagementInterface
{
    private const TABLE = 'movecloser_localized_media_marker';

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ResourceConnection $resource,
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly LoggerInterface $logger,
        private readonly NativeRoleWriter $nativeRoleWriter,
        private readonly EventManager $eventManager,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function replaceForProduct(string $sku, string $markersJson, string $storeScopeJson = ''): bool
    {
        $product = $this->productRepository->get($sku, false, 0, true);
        $entries = $product->getMediaGalleryEntries() ?? [];
        $ownValueIds = array_fill_keys(array_map(static fn ($e): int => (int) $e->getId(), $entries), true);

        $markers = json_decode($markersJson, true);

        if (!is_array($markers)) {
            return true;
        }

        $rows = [];
        $touchedStoreIds = [];

        foreach ($markers as $marker) {
            $valueId = (int) ($marker['value_id'] ?? 0);

            // Guard: only accept markers for media that actually belongs to this product.
            if ($valueId === 0 || !isset($ownValueIds[$valueId])) {
                continue;
            }

            $storeId = $this->resolveStoreId((string) ($marker['store_code'] ?? 'all'));
            $touchedStoreIds[$storeId] = true;
            $rows[] = [
                'value_id'     => $valueId,
                'store_id'     => $storeId,
                'is_base'      => !empty($marker['is_base']),
                'is_small'     => !empty($marker['is_small']),
                'is_thumbnail' => !empty($marker['is_thumbnail']),
            ];
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $productValueIds = array_keys($ownValueIds);

        // Reconcile the store scopes this export covers - taken from the EXPLICIT scope sent by the
        // exporter, not merely the scopes present in the payload. A locale that dropped its last image
        // sends no marker yet is still in scope, so its stale marker is cleared here; scopes outside
        // this export (e.g. a narrowed job) are absent from the list and therefore left intact. Falls
        // back to the payload's store scopes when no explicit scope is given (legacy callers).
        $scopeStoreIds = $this->resolveScopeStoreIds($storeScopeJson) ?: array_keys($touchedStoreIds);

        if ($productValueIds && $scopeStoreIds) {
            $connection->delete($table, [
                'value_id IN (?)' => $productValueIds,
                'store_id IN (?)' => $scopeStoreIds,
            ]);
        }

        foreach ($rows as $row) {
            $connection->insertOnDuplicate($table, $row, ['is_base', 'is_small', 'is_thumbnail']);
        }

        // Mirror the marker visibility into Magento's NATIVE per-store "Hide from Product Page" flag,
        // so the exclusion is real in the admin and native storefront/GraphQL - not only in
        // localized_media_gallery.
        $this->syncNativeVisibility($connection, $productValueIds, $rows, $scopeStoreIds);
        $this->nativeRoleWriter->write((int) $product->getId());

        // Direct SQL bypasses the product save, so the page cache is not invalidated otherwise.
        $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $product]);

        return true;
    }

    /**
     * Writes Magento's native per-store-view "Hide from Product Page" flag
     * (catalog_product_entity_media_gallery_value.disabled) to match the markers.
     *
     * For each managed image, within the export's store scope: hidden (disabled=1) in store views
     * where it has no marker, visible (disabled=0) where it does. Only that flag is written - the
     * per-store sort order and label survive the export. An image with NO marker at all (manual /
     * non-PIM) is left untouched -> stays visible everywhere and is never hidden.
     *
     * @param int[]                            $productValueIds
     * @param array<int, array<string, mixed>> $rows            new marker rows
     * @param int[]                            $scopeStoreIds
     */
    private function syncNativeVisibility($connection, array $productValueIds, array $rows, array $scopeStoreIds): void
    {
        $scopeStores = array_values(array_filter(array_map('intval', $scopeStoreIds), static fn (int $s): bool => $s !== 0));

        if (!$scopeStores || !$productValueIds) {
            return;
        }

        $markedByValue = [];

        foreach ($rows as $row) {
            $markedByValue[(int) $row['value_id']][(int) $row['store_id']] = true;
        }

        $valueTable = $this->resource->getTableName('catalog_product_entity_media_gallery_value');

        foreach ($productValueIds as $valueId) {
            $valueId = (int) $valueId;
            $marks = $markedByValue[$valueId] ?? null;

            if ($marks === null) {
                continue; // manual / unmarked image - never hidden
            }

            $visibleEverywhere = isset($marks[0]);

            foreach ($scopeStores as $storeId) {
                $disabled = !$visibleEverywhere && !isset($marks[$storeId]) ? 1 : 0;

                // Existence is probed explicitly: update() reports CHANGED rows, so a row already
                // holding the target value would look absent and get inserted a second time.
                $exists = (bool) $connection->fetchOne(
                    'SELECT record_id FROM ' . $valueTable . ' WHERE value_id = ? AND store_id = ? LIMIT 1',
                    [$valueId, $storeId]
                );

                if ($exists) {
                    // Touch only the visibility flag. The row carries the sort order and label somebody
                    // set for that store view; rebuilding it would silently reset them. The table has NO
                    // unique key on (value_id, store_id), so the pair is updated in place - along with
                    // every duplicate of it, should one exist.
                    $connection->update(
                        $valueTable,
                        ['disabled' => $disabled],
                        ['value_id = ?' => $valueId, 'store_id = ?' => $storeId]
                    );
                } elseif (1 === $disabled) {
                    // Nothing to hide yet in this store view: seed the row off the default one.
                    $connection->query(
                        'INSERT INTO ' . $valueTable . ' (value_id, store_id, entity_id, label, position, disabled) '
                        . 'SELECT value_id, ?, entity_id, label, position, 1 FROM ' . $valueTable
                        . ' WHERE value_id = ? AND store_id = 0 LIMIT 1',
                        [$storeId, $valueId]
                    );
                }
                // Visible and no per-store row: nothing to do, it inherits the default (enabled) row.
            }
        }
    }

    /**
     * Resolves the exporter's explicit store-scope (JSON array of store view codes) to store ids.
     *
     * @return int[]
     */
    private function resolveScopeStoreIds(string $storeScopeJson): array
    {
        $codes = json_decode($storeScopeJson, true);

        if (!is_array($codes)) {
            return [];
        }

        $ids = [];

        foreach ($codes as $code) {
            $ids[$this->resolveStoreId((string) $code)] = true;
        }

        return array_keys($ids);
    }

    /**
     * Resolves a store view code to its id; "all"/"0"/empty maps to 0 (all stores).
     */
    private function resolveStoreId(string $storeCode): int
    {
        if ($storeCode === 'all' || $storeCode === '0' || $storeCode === '') {
            return 0;
        }

        try {
            return (int) $this->storeRepository->get($storeCode)->getId();
        } catch (\Throwable $e) {
            $this->logger->warning('LocalizedMedia: unknown store code "' . $storeCode . '", falling back to all stores.');

            return 0;
        }
    }
}
