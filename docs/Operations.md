# Operating guide

## Choose the smallest effective scope

**Default values** edits the default row. Select a store view to work with translated values. Each cell identifies its scope and inheritance state. For website-scoped values the module checks all affected store views and refuses inconsistent sibling rows. It preserves the distinction between a missing row, an inherited value, an explicit copy of the default and an empty override. Review the website names and base currencies before confirming. No automatic conversion is applied to entered prices.

A store view must belong to a website assigned to the product. Change membership in default scope. Some fields can be edited only in default scope. Configurable products expose links to related products. Change prices and source items on eligible children. A variation-defining attribute stays protected.

## Reuse a view and find assignments

**Save columns** stores one list of optional field codes per administrator and scope in local browser storage. **Restore columns** skips fields no longer offered by the server. Open the editor or update the view to load the chosen columns before making edits. No products, SKUs, field values or approvals are stored in the preset. Browsers that disable storage can still open the editor.

For an editable category or website cell, open the picker in **Default values**. Search for a name fragment or an exact numeric ID. Search checks the name, and the result shows its category path where available. Only the first 20 matches are displayed. Refine the query to find more. Verify the IDs and the add, remove or replace operation before reviewing. A website assignment can affect live product availability.

## Field reference

| Column | Input and safeguards |
| --- | --- |
| `name` | Up to 255 characters. Use a prefix, suffix or literal replacement for selected rows. |
| `price` | A nonnegative decimal up to 99999999.9999. Choose a fixed amount, add, subtract or adjust by a percentage. Arithmetic uses decimal strings. Rounding increments are 0.01, 0.05, 0.10 and 1.00. Only eligible simple, virtual and downloadable products support these price edits. |
| `status`, `visibility` | Use native choices. In a sheet, use option IDs or unambiguous displayed labels. Disabled and hidden products carry review flags. |
| `special_price`, `special_from_date`, `special_to_date` | Use the displayed base currency and date format. The start must precede or equal the end. Use the grid to clear an optional value. |
| `tier_price` | Replace the displayed partition. Enter one row per line, for example `2,5,13.75` or `ALL,10,5%`. The parts are customer group ID or ALL, minimum quantity, then fixed price or discount. A duplicate group and quantity is rejected. |
| Custom attribute codes | Supported native user-defined text, textarea, numeric, date, select, multiselect, boolean or price attributes must belong to the product's attribute set. Use comma-separated option IDs for multiple choices. Unique values, custom validation and unsupported storage remain protected. |
| `category_ids`, `website_ids` | `2,8` replaces the list, `+2,8` appends and `-2,8` removes. Enter real IDs. The review shows the resulting membership. Category positions are included in conflict checks and reversals. Parent and child websites must remain compatible. |
| `source_qty_CODE`, `source_status_CODE` | Choose the actual source column from the list. Enter a signed decimal quantity with up to four fractional digits. Status 1 means in stock and 0 means out of stock. Only existing eligible items are editable. A quantity does not implicitly change status. |

## Import a small sheet

Choose a UTF-8 CSV, TSV or tab-delimited TXT file of up to 100,000 bytes. Start with `SKU` and up to 20 unique, open field codes. Use one physical line per product and at most 50 products. Clipboard input uses tabs and also accepts two columns without a header for SKU and base price. Preserve case and leading zeros. Use a period for decimal values. For CSV, enclose fields containing commas in double quotes and double embedded quotes.

```csv
SKU,name,price,category_ids
CUP-001,"Cup, small",24.95,"+3,8"
TRAY-002,"Tray ""Maple""",40.25,+3
```

The editor matches rows to the current selection by SKU. Unknown or duplicate SKUs, broken CSV quotes, blank values, unavailable columns and invalid cells prevent the entire sheet from staging. Use the grid for clearing values and multiline text. Formula-like names are treated as text. Importing fills the workspace and never commits a batch. Review the results including any previously edited cells.

## Price and stock diagnostics

The pricing note estimates the price for one unit for a guest using base, active special, eligible tiers and the current indexed catalog rule. Rules can change after reindexing. Customer-specific prices, tax, options, coupons and cart rules require a separate checkout check. When an inventory column is open, read salable quantity and outstanding reservations separately from source quantities.

## Permissions and approvals

Under **System → Permissions → User Roles**, grant the native Products privilege and editor review access. Applying changes also requires native attribute updates and the module apply permission. Assign only the needed groups for names, prices, publication, attributes, categories, websites, inventory, defaults and store views. Undo, CSV export, jobs, scheduling, sensitive changes and second review have independent permissions.

Configure **Stores → Configuration → Catalog → Product Grid and Bulk Editor** at default scope. To narrow a role, enter one numeric role ID per line in each allowlist. For example, `7=0,2` in store views grants defaults and store 2 within existing rights. The separate fields entry `7=name,visibility` narrows the same role to those codes. Unlisted roles use their normal permissions. Repeated role IDs or malformed lines can block access. A website edit requires access to all affected store views.

A zero maximum percentage disables the base-price cap. A positive cap applies to the absolute movement relative to the current effective base price. A change away from zero cannot pass a positive percentage cap. A second review cannot override a hard cap. Enable a second decision for every edit or for sensitive changes. A user without the sensitive-change grant must request approval for risky edits.

1. Save a reviewed draft. A schedule, if supplied, must be in the future in UTC.
2. Submit it for approval. A different authorized administrator inspects the groups and approves the exact revision. The approver needs job, approval, apply, sensitive-change, field and scope permissions.
3. The author queues the draft. The schedule is the earliest start. Cron availability determines actual execution. Saving a revised interactive draft invalidates its approval. A changed large selection needs a new job.
4. Monitor **Catalog → Bulk Edit Jobs**. Refresh the status and inspect any conflicts or failures. Approval and queueing are separate actions. The author needs apply permission to queue work.

## Large selections and recovery

Use native filters and **Select All** for large sets to avoid browser and PHP form-size limits. The capture records exact product IDs in the database. The cap is 100,000. A new matching product is outside the frozen selection. Preparation reads expected values in groups of at most 50. A preparation problem pauses the job. Correct the cause and resume, or cancel and create a new selection. Unchanged products count as skipped.

The default Magento cron group runs `kramkit_grid_process` every minute, bounded to 200 ticks or approximately 45 seconds per invocation. A tick prepares or applies one group. Workers use five-minute claim leases and a locked job record. Never clear an active lease by hand. A crashed claim becomes eligible after expiry. Each attempt rechecks active users and current rights. Each successful group records its journal and progress within the same transaction.

A conflict blocks the entire group, so its count includes every product held back. Later groups may still complete. Use **Only conflicts and failures** to locate unsuccessful groups. Retrying rechecks the original expected state and skips committed groups. If a concurrent correction is valid, preserve it and prepare a new review. Cancel stops future work after the active transaction releases its lock. It preserves earlier receipts.

**History** shows the latest recorded follow-up state. Scheduled means Magento owns the outstanding index work. Check the native indexers and cron backlog. A full reindex warning requires the relevant invalid index to be rebuilt. A targeted retry refreshes derived data without applying the edit again. If the browser loses a response, check history for the receipt before submitting new work. CSV export includes the current filtered page, masks restricted cells and neutralizes spreadsheet formulas.

Undo creates a new batch. The original must still match on every affected field. It can be reversed once. Undo committed groups individually, starting with the most recent overlapping group. If a batch includes inventory, **do not restore an old quantity blindly**. Check source items, orders, shipments and reservations since the change. Calculate the desired current balance and use a fresh reviewed adjustment. Reconcile any other fields from the same batch separately.

## Extension and storefront checks

Test the actual Admin data provider using the same filters, selected IDs and exclusions for interactive work and frozen jobs. A listing filter is a view preference. The separate SKU entry screen resolves exact identities against the catalog, so enforce editing rights through ACL and scope rules. A replacement provider must expose the native product collection and preserve filters in its SQL selection. Confirm joins, grouping and any filters applied after loading before using large selections.

The editor sends the native `catalog_product_attribute_update_before` event for supported EAV updates and refuses changes to the reviewed payload. It writes exact scoped rows within the batch transaction. Integrations attached only to the product form, repository save or `Product\Action::updateAttributes` plugins may need a separate integration. Check external synchronization and index work on a staging copy. Visibility edits can regenerate URL rewrites. Undo restores the underlying edited rows, while Magento generates the resulting URLs. Disabling a product marks affected quotes for recalculation.

## Retention, backup and removal

The default retention is 90 days. Use 1 to 3650 days or 0 to retain history. The hourly cleanup processes bounded groups of old completed or canceled jobs and unlinked audit pairs. An active job, a young reversal or unresolved follow-up can keep records longer. Expired receipts can no longer be undone. Drafts and unfinished jobs require an explicit decision.

Keep schema definitions with the data in logical backups. For data-only MySQL exports use named columns (`mysqldump --complete-insert`) and verify each table by key and content after a trial restore. Physical column order can differ across installation histories.

Protect the database and backups as catalog data. The module stores administrator IDs, product identifiers, schedules, before and after values, and validation diagnostics. Review access to logs and exported files separately.

Before removal, finish or cancel work, decide which groups to undo, export needed records and verify a full database backup. Disabling the module followed by a schema upgrade can delete its five tables. Removing code does not revert product changes. Restore matching application code and database state together in an isolated environment before attempting recovery. Never replay a restored queue against a newer live catalog without reconciling its receipts.
