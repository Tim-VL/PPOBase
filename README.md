# PPOBase – ERP tools for Shopware 6.7

PPOBase extends the Shopware 6.7 Administration with purchase orders, supplier management, goods receipts, stock management, stocktaking, grouped products, manual orders and reporting.

> **Build:** Consolidated source build based on the provided PPOBase 1.2.3 archive and subsequent source patches (7 December 2026). This build has **not** been integration-tested in Shopware. Use a staging system first, especially for stock booking.

## Requirements

- Shopware **6.7.x**
- PHP compatible with your Shopware 6.7 installation
- The PHP/Composer dependencies specified in [`composer.json`](composer.json), including `dompdf/dompdf`
- Administration asset build tooling for Shopware 6.7

## Administration navigation

```text
Purchase orders
├── Overview
├── Purchase Orders
├── Goods Receipts
├── Suppliers
└── Settings
    ├── Activity Logs
    └── Product Tab Positions

Orders
├── Sales Reports
└── Manual Orders

Catalogue
├── Grouped Products
└── Stocktaking
```

Some inventory functions are available as tabs on Shopware product details rather than separate navigation items.

## Features

### Purchase Orders and Goods Receipts

- Manage supplier purchase orders and received goods in the Administration.
- Product purchase information and supplier links in product detail tabs.
- Overview dashboard with module shortcuts, available counts, statuses and open work items.

### Suppliers and Shopware Manufacturers

- Supplier management, including company, contact and commercial details.
- Manual bulk import of selected Shopware Manufacturers.
- **Link multiple Manufacturers to one PPOBase Supplier**, or assign a different Supplier to each selection.
- Link to an **existing Supplier** without overwriting its data, or create a new Supplier.
- Link missing Manufacturer products as Supplier Products while preserving existing product–supplier links.
- Retain Manufacturer/Supplier linkage while otherwise maintaining records independently (no automatic two-way sync).
- Display linked Manufacturer logo where available, and show basic PPOBase Supplier information on the Manufacturer detail page.

### Stocktaking

- Stocktaking index with open drafts and closed/booked counts.
- One active draft at a time; users with suitable permissions can continue the same count.
- Scan/search by EAN, SKU, product name and separately linked extra barcodes.
- Newest counted entries first; re-scanning a product opens its existing count with a notification.
- Save a draft and resume counting later; start and last-change metadata.
- Unknown barcode: link it to an existing product through a modal **as an additional barcode**, leaving its Shopware EAN unchanged.
- Excel export of a saved count.
- Preview and confirm absolute inventory changes before posting; changed stock is checked again before booking.
- **Default: Only counted products** – uncounted products are not modified.
- Optional **All eligible products** – uncounted eligible products are set to zero **only after explicit warning and confirmation**.
- On successful booking the count is closed and read-only; stock bookings and PPOBase activity logs record changes.

**Important:** The all-products mode can set many products to zero. Test on a staging installation with a database backup. In both booking modes, stock changes are real Shopware stock changes. Do not retry failed bookings without checking the actual stock and logs.

### Product tabs and stock operations

- Product-level purchase, grouped product, stock booking and stock history tabs.
- Compact tab layout; small notes field for stock booking.
- Additional stock-after history information is presented when derivable; values that cannot be reconstructed reliably remain blank.
- Configurable product-tab positions and high-to-low / low-to-high sorting.

### Other Administration tools

- Manual Orders, Sales Reports and Activity Logs.
- Shopware-style full-width Overview and Administration views.
- Column visibility settings for supported data-grid tables.

## Smartphone support

The existing Stocktaking search field can accept manual input and barcode input from an external scanner that emulates a keyboard. **Smartphone camera scanning and continuous camera scanning are planned, but are NOT included in this build.** The separately planned mobile-first count-page redesign is also not included as an implemented camera workflow.

## Installation / update

Download the GitHub source or use the consolidated ZIP and place the plugin in `custom/plugins/PPOBase/` (so `composer.json` is directly inside that folder).

Before updating an existing installation, back up your database and plugin directory. Keep the existing PPOBase data tables.

```bash
# Refresh installed plugins and apply PPOBase migrations.
bin/console plugin:refresh
bin/console database:migrate PPOBase --all

# Rebuild the Administration and clear the cache.
bin/build-administration.sh
bin/console cache:clear
```

For a **fresh installation**, install/activate PPOBase through the normal Shopware plugin workflow before building its Administration assets. Install Composer dependencies as required by the deployment environment. Do not blindly uninstall/reinstall an existing plugin with business data.

## Development and GitHub

- This repository build contains the full plugin source; patches can subsequently contain **only new/changed files** with their paths relative to `custom/plugins/PPOBase/`.
- Update [`CHANGELOG.md`](CHANGELOG.md) for all future changes.
- Keep modifications targeted and compatible with Shopware 6.7; preserve existing workflows.
- Test Admin build, migrations, supplier import, product links and stocktaking booking on staging before production deployment.
- No mobile camera scanning library is included.

## Safety and status

Static syntax and structure checks are not a substitute for an end-to-end Shopware test. The consolidated build has not yet been verified against a live Shopware 6.7 installation. Stocktaking and supplier bulk import are data-changing operations and should be tested on a copy of the database.

## License and credits

See [`LICENSE`](LICENSE) for licensing. Original project contributors are credited in the project history and Composer metadata.
