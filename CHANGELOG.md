# Changelog

## Consolidated GitHub source build – 2026-12-07

### Stocktaking – Safe booking scope selection

- Booking confirmation now defaults to **Only counted products**, leaving all uncounted Shopware stock unchanged.
- Optional **All eligible products** retains the explicit warning and mandatory zero-stock confirmation.
- Backend validates booking scope and skips all uncounted products in counted-only mode; no stock bookings or activity logs are created for skipped products.
- Preview inventory-change validation, transaction, audit logs, and closing rules remain in place.

- Combined the provided PPOBase 1.2.3 baseline with the subsequently supplied Administration, supplier/Manufacturer, Stocktaking and UI source patches.
- Documented current functionality, installation and the booking-mode safety controls in README.md.
- **Not included:** smartphone camera scanning, continuous camera scanning and their planned mobile-specific flow.
- No claim of live Shopware integration testing.


## Stocktaking – Barcode modal layout improvement (2026-12-07)

- Restyled the barcode-link dialog using consistent Shopware spacing and typography.
- Placed product search and Search button side by side, with a mobile-friendly stacked layout.
- Made barcode, search results and selected product easier to identify.
- No changes to barcode linking logic, stock booking, database or API.

## Stocktaking – Barcode linking modal input fix (2026-12-07)

- Made the product search field in the barcode-link modal clearly visible using modal-safe styling.
- Automatically focus the modal's product search field after opening.
- No database, API or stock booking changes.

## Stocktaking – Scanner visibility and autofocus fix (2026-12-07)

- Moved the scan/search card to the top of the count page, ahead of the count metadata.
- Fixed initial autofocus: focus after the draft finishes loading and the input is rendered.
- Made the scan input more visible while keeping existing scan, modal and count behaviour unchanged.
- No migration, API or stock booking changes.

## Stocktaking – Scanner UI and extra product barcodes (2026-12-07)

- Improved the separate Stocktaking count page: larger product name, clear stock information and scanner-friendly quantity input.
- Unknown scanned barcodes offer a Shopware modal to find and link an existing active physical product.
- Linked barcodes are stored separately; original Shopware EAN remains unchanged. Multiple barcodes per product, one product per barcode.
- Added unique-barcode checks against existing Shopware EAN/SKU and PPOBase barcode mappings, plus an ACL-protected API endpoint.
- Migration adds `ppobase_product_barcode`; existing counts, stock booking and suppliers are unchanged.
- Deploy source files and migrate before Administration rebuild; Shopware 6.7 end-to-end testing still required.

## Stocktaking v1.0.0 – Source patch for PPOBase 1.2.3 (2026-12-07)

- Catalogue → Stocktaking index with one open draft and closed counts.
- Barcode/SKU/name search; duplicate scan notice; shared draft editing.
- Last scan shown first; name, timestamps and last editor tracked.
- Excel (.xlsx) export of saved counts.
- Transactional final booking updates Shopware stock and PPOBase Stock History/Activity Logs.
- Uncounted active physical products are set to zero **only after explicit warning and confirmation**.
- Concurrent inventory changes require renewed approval; counted products removed from eligibility block booking.
- Draft deletion requires a confirmation and product-edit permissions.
- Migration creates two tables; no additional Composer packages.
- Deployment and functional tests in Shopware 6.7 still required before production booking.

## 1.2.3 – Proposed checkout price consistency fix (not yet validated)

- Align grouped-child `QuantityPriceDefinition` with the zero-valued `CalculatedPrice`, preserving the existing tax rules and line-item quantity.
- Supply an explicit quantity of `1` for manually overridden shipping costs.
- No database changes and no changes to unrelated functionality.
- The reported `CalculatedPriceFieldSerializer` missing-`quantity` error has not yet been traced to one of these code paths; validate with a reproducible checkout before release.

## 1.2.2

- Previous release baseline. Historical changes not reconstructed.
