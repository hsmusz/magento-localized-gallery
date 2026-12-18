# movecloser/magento-localized-gallery

Magento 2 module (`MoveCloser_LocalizedMedia`) that gives a product's media gallery a
**per store view** meaning: which image is visible where, and which image plays the
`base` / `small` / `thumbnail` role in that store view.

Magento's own gallery is global - an image uploaded through
`POST /V1/products/{sku}/media` is visible in every store view, and the native roles live
in the default scope. A PIM that exports one image per locale therefore ends up showing
every language variant in every store. This module stores the missing per-store layer.

Counterpart on the PIM side: `hsmusz/akeneo-magento2-mapping`
(`ContextAwareProductMediaProcessor` + `ContextAwareProductMediaWriter`), which uploads the
images to the global gallery and then posts the markers here.

## What it ships

| Part | Purpose |
| --- | --- |
| `POST /V1/movecloser/localized-media/markers` | Replaces the marker set of one product (ACL `Magento_Catalog::products`). |
| table `movecloser_localized_media_marker` | `(value_id, store_id)` -> `is_base`, `is_small`, `is_thumbnail`. FK to `catalog_product_entity_media_gallery.value_id`, `ON DELETE CASCADE`. |
| `ProductInterface.localized_media_gallery` | GraphQL field resolved for the current store view. |
| native `disabled` sync | Markers are mirrored into `catalog_product_entity_media_gallery_value.disabled`, so the exclusion is real in the admin and in native storefront/GraphQL too. |
| native role sync | Marker roles are mirrored into the per-store `image` / `small_image` / `thumbnail` values, so search, cart, feeds and REST show the store's image too. |
| removal plugin | `DeleteValidator` no longer blocks removing a marked image held only by the store-view roles this module writes; default-scope and other media roles still block it. |
| data patches | `StoreScopeImageRoles` sets those three attributes to store-view scope; `BackfillNativeRoles` writes their per-store values from the markers already stored. |

## Marker semantics

For a given `value_id` in a given store view:

- marker row for that `store_id` - visible, roles taken from the row (localized image);
- no store row but a `store_id = 0` row - visible in every store (non-localized image);
- the value has markers, none of them apply here - hidden (it belongs to another locale);
- the value has **no markers at all** - manual / non-PIM image: visible everywhere with its
  native roles, and never hidden by this module.

Magento's native "Hide from Product Page" flag wins over everything, and is the only
visibility control for videos - the PIM does not export them, so they carry no markers.

## Native roles

After every marker write, in every store view of the product's websites (never the default scope),
each role goes to the first `localized_media_gallery` item of that store view whose **marker** flags
it. Roles of unmarked (manual) images are ignored. With no such item the store value is deleted and
the default-scope value applies. Store values of `image` / `small_image` / `thumbnail` on a product
the exporter posts markers for are therefore owned by this module - a value set by hand in a store
view is overwritten or removed on the next export, even when the product is left with no markers.

The roles are recomputed only on a marker write (and once by `BackfillNativeRoles`). Hiding,
removing or reordering an image or assigning a website in the admin does not update them until the
next export of the product.

## Store scope

`replaceForProduct()` takes an explicit `storeScopeJson` (store view codes the export
covers). Markers for the product are deleted in exactly those scopes before the new set is
written, so a locale that dropped its **last** image - and therefore sends no marker - still
loses its stale marker, while a locale outside the export is left intact. With an empty
scope the store views present in the payload are used (legacy callers).

## Install

In the Magento project's `composer.json`:

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:hsmusz/magento-localized-gallery.git" }
]
```

```bash
composer require movecloser/magento-localized-gallery:^1.0
bin/magento module:enable MoveCloser_LocalizedMedia
bin/magento setup:upgrade
```

## Payload

```json
{
  "sku": "ABC-123",
  "markersJson": "[{\"value_id\":123,\"store_code\":\"pl_pl\",\"is_base\":true,\"is_small\":true,\"is_thumbnail\":true}]",
  "storeScopeJson": "[\"pl_pl\",\"en_en\",\"all\"]"
}
```

`store_code` `"all"` (or `"0"`, or empty) means "every store view". An unknown store code is
logged as a warning and falls back to `0`. Markers pointing at a `value_id` that does not
belong to the product are ignored.

## GraphQL

```graphql
{
  products(filter: { sku: { eq: "ABC-123" } }) {
    items {
      localized_media_gallery {
        url
        label
        position
        is_base
        is_small
        is_thumbnail
        media_type
        video_content { video_provider video_url }
      }
    }
  }
}
```

Items are ordered by `position`, ties broken by `value_id`. Videos always report
`is_base = is_small = is_thumbnail = false`, even when their preview file carries a native
image role.
