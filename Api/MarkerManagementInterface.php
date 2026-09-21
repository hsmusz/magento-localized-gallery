<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Api;

/**
 * Writes per-store visibility/role markers for a product's media, fed by the PIM exporter.
 */
interface MarkerManagementInterface
{
    /**
     * Replace all localized-media markers for the product's current gallery images.
     *
     * The exporter uploads images to the global gallery first, then calls this with the
     * full desired marker set for the product. Existing markers for the product's media
     * are wiped and replaced. Media without any marker stays visible in every store
     * (manual/non-localized images) and is never touched.
     *
     * @param string $sku Product SKU.
     * @param string $markersJson JSON array of markers:
     *   [{"value_id":123,"store_code":"ph_pl","is_base":true,"is_small":true,"is_thumbnail":false}, ...]
     *   store_code "all" (or "0") marks the image as visible in every store (non-localized image).
     * @param string $storeScopeJson JSON array of store view codes this export reconciles, e.g.
     *   ["ph_pl","phen_en","all"]. Markers for the product in exactly these scopes are cleared before
     *   the new set is written, so a locale that dropped its LAST image (and thus sends no marker)
     *   still loses its stale marker; scopes outside this list are left intact. When empty, the scope
     *   falls back to the store views present in $markersJson (legacy behaviour).
     * @return bool
     */
    public function replaceForProduct(string $sku, string $markersJson, string $storeScopeJson = ''): bool;
}
