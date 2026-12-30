# Product Grid & Bulk Editor

**Release candidate 1.0.0-rc.2.** Evaluate on an isolated Magento store and verify a supported platform dependency lock with security checks enabled.

**KramKit_ProductGrid · 1.0.0-rc.2 · Magento Open Source**

Use one review to check 50 products before saving, or freeze a filtered selection of up to 100,000 products and prepare a background job. A small edit commits as a single database transaction. A large job commits one group at a time. Changes to a price, store override or stock reservation after review can block the affected group.

Version 1.0.0 targets the Magento Open Source configurations in the [verification record](docs/Verification.md). Use the [operating guide](docs/Operations.md) to qualify your own roles, indexers, grid extensions and import workflows before enabling live writes.

## Installation and upgrade

Use the standard Magento Open Source product schema and one transactional catalog database. The evaluation covered Magento Open Source 2.4.8-p5 with PHP 8.4 and 2.4.9 with PHP 8.5. The [Composer manifest](composer.json) lists the required modules, including MSI. Enable BCMath, JSON and mbstring. Match PHP to the target Magento version. The module uses the standard Admin theme, Magento cron, the configured indexers and native role checks. Adobe Commerce content staging and split catalog databases are outside this build.

1. Back up the application, configuration and complete database together. Verify recovery in a disposable environment.
2. For a new installation, extract the archive contents into `app/code/KramKit/ProductGrid`. The file `registration.php` belongs directly in that folder. For an upgrade, replace the previous directory in your release tree. Keep the module enabled through the upgrade.
3. Run the following commands as the Magento application owner during the normal deployment window. Build assets for any additional Admin locales your store uses.

```sh
bin/magento module:enable KramKit_ProductGrid
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f --area adminhtml --theme Magento/backend en_US
bin/magento cache:clean
bin/magento setup:db:status
bin/magento indexer:status
```

4. Resolve invalid indexes, check that the default cron group is running, sign out and back in, and review role assignments. Existing restricted roles may need the new field, scope and workflow permissions. The upgrade adds product search keys for earlier batches. Reopen unsaved editor tabs after an upgrade.

## First edit

1. In **Catalog → Products**, select the desired rows and choose **Bulk edit with preview**. Alternatively open **Catalog → Product Bulk Editor** and enter one exact SKU per line. Leading zeros and letter case matter.
2. Choose the scope and up to 16 extra fields before editing. **Save columns** remembers those choices in this browser for your account and scope. Review the scope labels. A single website price may change multiple store views. The default value can affect every view that inherits it.
3. Edit a cell, fill checked rows, upload a UTF-8 CSV or TSV file, or use **Paste by SKU**. For category and website cells, look up a name or an exact numeric ID. Copy the following example from a tab-separated text editor, substituting real SKUs from the selection.

```text
SKU	name	price
CUP-001	Ceramic cup	24.95
TRAY-002	Maple tray	40.25
```

4. Check the pending count, including rows hidden by filters. Review the previous and proposed values, affected scope, price notes and risk flags. Remove unwanted rows and review again. Apply the reviewed changes, or save a draft to request approval or run later.
5. Open **Catalog → Bulk Edit History** to verify the batch. Resolve any index notice before checking the storefront. A protected batch cannot be undone without the corresponding field and scope permissions.

## Controls

| Task | Control |
| --- | --- |
| Open the native grid selection | Enable the optional shortcut and press Alt + Shift + E. The preference lasts for the browser tab. |
| Move between cells | Alt + an arrow key. Tab follows the normal form controls. |
| Select a vertical range | Alt + Shift + Up or Down, or Shift-click in the same column. Fill copies the first cell. |
| Restore a text cell | Escape |
| Use the inherited value | Choose the default-value control on an eligible scoped cell. An empty override and a removed override have different effects. |
| Update many products | Choose **Prepare a bulk job** in Products. Configure the transformation, wait for preparation, inspect groups and explicitly queue the reviewed job. |
| Recover a mistake | Find the batch by exact SKU, product ID or batch ID. Undo eligible groups individually. Reconcile inventory separately. |

The editor tracks up to four active selections per Admin session for 20 minutes each. Save a reviewed draft to continue later. No product writes occur while pasting, previewing, preparing, submitting or approving a draft.

## Boundaries

SKU renaming, media changes, direct URL-key editing, option creation or deletion, arbitrary backends, direct salable-quantity edits and automatic inventory reversals are excluded. This build does not replace a product import system. Magento observers, search services, integrations and external systems can have separate commit boundaries. Visibility changes can regenerate derived storefront URLs. Test those integrations before operating on live data.

See the [operating guide](docs/Operations.md) for field formats, role rules, approvals, queue recovery, audit retention and removal. See [changes](CHANGELOG.md) and the [license](LICENSE).
