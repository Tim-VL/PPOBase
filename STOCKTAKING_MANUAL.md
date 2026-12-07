# PPOBase Stocktaking v1.0.0 – Installation and test notes

This is a **source-only patch** based on the uploaded PPOBase 1.2.3 ZIP. Existing modules are not replaced except for the API service and main entry point.

## Install

1. Back up files **and database**. Test on a staging shop first.
2. Extract ZIP **inside** `custom/plugins/PPOBase/` (ZIP root starts with `src/`).
3. Run in Shopware root:

```bash
bin/console plugin:refresh
bin/console database:migrate PPOBase --all
bin/build-administration.sh
bin/console cache:clear
```

4. Reload Administration and open **Catalogue → Stocktaking**.
5. Check role permissions for staff with product editing rights.

## Checks before live use

- Create a draft; search using SKU, EAN scanner, and product name.
- Scan the same barcode twice; confirm the warning and update existing entry.
- Save, reload, continue; verify timestamps and newest-first ordering.
- Export a saved count as XLSX and open it in Excel.
- Create a stock change through a sale or manually; confirm the preview warns of changes.
- Confirm the **number of uncounted products**. Only counted active physical products retain non-zero counted quantities; every *other* eligible product is set to zero upon booking.
- Confirm Stock History and Activity Logs contain the stocktaking reference.
- Verify closed counts are read-only and can still be exported.
- Try creating a second draft; verify it is blocked.
- Try a user without product edit permission.

**CAUTION:** Booking a count with only a few scanned products will set potentially thousands of other active physical products to stock 0. Use a staging database for your first test.

Notes: Purchase price displayed comes from an assigned supplier-product purchase price, if present, with its currency. Existing direct Shopware product settings and unrelated PPOBase functionality are not changed.
