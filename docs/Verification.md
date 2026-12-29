# Verification record

**1.0.0 · 29 December 2026**

This record covers local evaluation on isolated Magento Open Source installations using synthetic products, users and inventory. Nothing was published. See the [performance record](Performance.md) for methodology and limitations.

## Compatibility matrix

| Installation | Coverage |
| --- | --- |
| Magento Open Source 2.4.9, PHP 8.5.3 | Default and compiled production mode, unprefixed MySQL 8.4.8, en_US Admin, upgrade from 1.0.0-rc.1, browser, cron, scope and recovery tests |
| Magento Open Source 2.4.8-p5, PHP 8.4.18 | Clean installation, prefixed tables, default and compiled production mode, scheduled indexes, CLI service probes and scale tests |

Both installations used separate databases and search prefixes. Dependency injection compilation, Admin static deployment and database status checks passed. The 2.4.8-p5 environment used the matching core package versions from an existing dependency lock after a new dependency resolution was blocked by an upstream security advisory. This was an isolated compatibility check. The archive excludes Magento, the dependency lock and its vendor tree. Use a patched dependency set approved for the destination environment. Browser acceptance was on 2.4.9.

## Stable build checks

Both environments used 75 synthetic products, USD and EUR websites, three store views, configurable children and separate administrator accounts. The larger fixture later added 100,000 product identities. Admin modules were loaded through `app/code`. The checks below exercised the actual Magento services and tables. The browser checks used the 2.4.9 installation with two-factor authentication.

| Scenario | Observed result |
| --- | --- |
| Upgrade | A name changed under 1.0.0-rc.1 and the receipt remained reversible after upgrading to the stable code. A second installation used clean prefixed tables. |
| Browser | The Kitchen filter returned three products. Both editor actions and the export extension were available. A saved column preset restored the category and website controls. Name and ID searches returned full category paths and the correct website. Clipboard input, review, back, apply, history, reversal and reopening the two products confirmed all four values. A CSV chosen in the browser staged quoted names and prices without saving. |
| Keyboard and layout | Tab and Alt with arrow keys moved between editable cells. Enter opened review and returned to the pending edit. At 390 CSS pixels the review stacked old and new values. At 768 pixels they appeared side by side. A same-origin frame exposed clipping in the native title, system notice and scope selector. After the CSS fixes, each was readable at 390 pixels and the selector remained operable. |
| Sheet validation | Fifty SKU rows with quoted Unicode names and prices produced 100 reviewed cells. An independent edit to one row blocked the transaction without a partial change. After reconciliation, 100 cells matched the proposed values, then matched their original values after undo. Duplicate, unknown, oversized and invalid inputs were refused. |
| Catalog | Native text, select, multiselect and date fields worked across three products. A unique attribute was unavailable. Website prices applied to both sibling views. Store translations, missing and empty overrides, mixed resets and writes and exact reversal passed. |
| Pricing and publication | The native guest tier and the editor estimate agreed on 45. A changed price dependency blocked application even when the displayed estimate stayed the same. Promotional prices, dates and tiers round-tripped. Visibility and reset regenerated URLs only where applicable. Disabling a product marked its active quote for recalculation. |
| Assignments and MSI | Category and website additions were applied together and reversed. An invalid category was refused. The picker escaped literal wildcards and capped results at 20. MSI read back 92.5 and then 100 after a new reviewed reconciliation. Automatic source undo was refused. |
| Authorization | The price cap and missing access to a sibling store blocked changes. Required approval blocked both direct apply and early queueing. A separate cron-area process refused an inactive reviewer. Retry completed once after reactivation. Withdrawing field access masked the history export and blocked undo. |
| Job consistency | Self-approval, stale revisions, stale metadata, early scheduled execution and active leases were refused. An expired lease was reclaimed once without an interactive user. Revisions cleared approvals. A changed observer payload produced no receipt or catalog write. |
| Scale | A job with two worker interruptions and one conflicting group completed 100,000 products with 100,000 distinct lookup entries. See the [timings and data checks](Performance.md). |

During qualification, Magento's actual default attribute model and the backend populated after loading a product differed from the initial metadata assumptions. The editor rejected ordinary fields until both native representations were recognized. The upgrade, product reload, mixed CSV, custom attributes, pricing and visibility checks were repeated after the fixes. Custom replacements remain restricted.

## Third-party compatibility

The grid checks compared the native provider's product IDs with both interactive selection and frozen job targets. A selection above 50 was refused by the interactive editor. The same filtered set was captured by the job workflow. Run the equivalent checks against each deployed provider and combination of extensions.

| Extension and version | Magento Open Source | Observed behavior |
| --- | --- | --- |
| Aune Product Grid Category Filter 1.4.1 | 2.4.9 | Kitchen returned IDs 5, 6 and 13. Excluding 6 and explicitly choosing 5 and 13 produced the same two IDs. |
| Vendic Admin Product Grid Category Filter 1.0.1 | 2.4.8-p5 | The same category, exclusions and explicit selections matched with a table prefix. |
| AimaneCouissi Catalog Product Grid SKU Multi Filter 1.0.0 | Both | Multi-SKU input and its intersection with a category each returned only the two expected products. |
| AimaneCouissi Catalog Product Grid Configurable Children Hide 1.0.0 | Both | The provider hid both configurable children. Stale selection of one hidden child failed without accepting a partial set. |
| Sanjeev Export Product 2.0.2 | Both | The two export actions coexisted with both editor actions. The instant CSV export returned precisely the selected SKUs. The extension's asynchronous export was outside the test. |
| Hyvä Theme 1.5.7 | 2.4.9 | Enabled during Admin and service tests. Storefront rendering under custom themes was outside the test. |

The category filter modules were tested separately because both define the same column. A same-count product substitution by a simulated provider was refused without persisting a job. These tests cover the specified combinations only. They do not certify arbitrary product-grid replacements, ERP connectors, paid modules, custom action plugins or a complete storefront. See the [integration notes](Operations.md).

### Repeating the grid checks

1. In an isolated catalog, assign four products to the same category. Link one as a configurable child and enable the child filter. Record the IDs shown in Products.
2. Choose all matching products. Compare the IDs in the editor and in a separately frozen job to the three visible records. Cancel the job. Exclude one visible product and repeat with both an exclusion and an explicit selection.
3. Enter a comma-separated SKU filter containing both visible and hidden products. Repeat with the category filter still applied. Change to a store view with a smaller website assortment and verify that membership cannot expand.
4. Attempt to process an explicit selection containing a now-hidden product. Expect the whole request to be refused. Check the history and job list for unintended writes. Run the instant export for two remaining products and compare the CSV identities.
5. Open a small exact-SKU selection with membership columns. Review a category addition and a website change, then return to editing. Stage a sheet, compare the complete review with the input, save once and reverse once. Check the original data through the product repository, source service and scoped attribute rows.

## Earlier release candidate checks · 28 December 2026

The following table and the backup rehearsal describe evidence collected on 1.0.0-rc.1. They are retained for upgrade context. Only the stable build results above were rerun as part of the 1.0.0 qualification.

| Workflow | Observed result |
| --- | --- |
| Products and exact SKUs | Explicit selection, filtered select-all and exclusion resolved to the expected IDs. Two exact SKUs opened in the editor. The optional shortcut opened the selected product. Tab moved focus from name to price. |
| Paste and drafts | A real Admin paste changed two names and two prices in preview. Saving and revising retained all four values. Cancel left zero changes. Native selection capture and cancellation also left zero changes. |
| Browser save and undo | A name edit saved a batch. History reversed the edit and the native product grid displayed the original name. A full-reindex warning was followed by a successful rebuild. |
| Website and store scope | Default USD and European EUR sites, French and German store views, identical and empty overrides, reset, exact reversal, late translation and sibling-view permissions were checked. |
| Attribute sets | Native text, select, multiselect and date attributes round-tripped. A separate attribute set allowed its assigned field and blocked a removed one. |
| Price and search | Storefront price service, guest quote item and subtotal agreed on 69.00, 55.20 under an indexed rule, 40.00 with a lower guest tier, 55.20 after undo and 69.00 after rule removal. Native quick search hid and restored the product after visibility changes. No order was placed. |
| Membership | Category add, replace, remove, position preservation, unknown targets, stale positions, website assignment and reversal passed. Parent and child links resolved. An incompatible website addition was refused. |
| Inventory | A new reservation invalidated a pending adjustment. MSI read back the reviewed quantity and status. A second source changed from 7.5 to 8.25 without altering the default source, then a reviewed reconciliation restored both balances. Undo was refused and a fresh reviewed adjustment restored the source values. |
| Permissions | A configured percentage cap refused an excessive price move. Sensitive changes required another administrator. Scope and field restrictions masked the editor, saved job and CSV. Loss of rights blocked queued work. Restored rights enabled retry. |
| Queue and approval | Self-approval, stale revisions, early execution, duplicate work and active leases were rejected. Changing an approved draft cleared the decision. Cron ran without an interactive session, refused an inactive author and retried after access returned. |
| Recovery | Injected database failure left no catalog update or success receipt. Targeted refresh settled a scheduled batch. Retention protected a recent job and removed an old linked original, reversal and lookup together. |
| Capacity | A million-product selection exceeded the cap and rolled back without a job. The [large-job tests](Performance.md) verified interruption, conflict recovery and exact accounting. |

The initial tests exposed a decimal display mismatch on inherited prices, a missing form key on the SKU entry screen and an incorrect index identifier for website follow-up. Each was corrected and its affected workflow was repeated. The native rule index rebuild in the 2.4.9 fixture changed an unrelated core table definition. A schema upgrade restored clean status.

## Upgrade and recovery rehearsal

The original alpha wrote a price change before the upgrade. The updated module found it by SKU, product and batch ID, then restored 24.95 from 25.99. A separate clean rehearsal wrote an alpha name change, applied the migration, found the legacy receipt and reversed it.

A first data-only restore using positional columns failed its checksum comparison. An upgraded table placed the new follow-up column at the end, while the first clean schema placed it before the journal payload. That test copy was discarded. The final schema appends the column in both cases. The clean retry created new alpha and current records, took a named-column backup, disabled the module and applied the schema upgrade. Zero module tables remained. Re-enabling the module, applying the schema and loading the backup restored five matching table checksums. All eight receipt payloads and timestamps passed validation. Legacy lookup and reversal links survived. This tests module disablement, declarative table removal and data recovery. Composer repository removal and recovery of an entire live site were outside the exercise.

## Source checks

The 1.0.0 unit runs passed 197 PHP tests and 586 assertions on both PHP versions using the same PHPUnit 12 development dependencies. Fifteen JavaScript tests passed. Both PHP runtimes parsed 74 PHP and template files. All 16 XML files validated against the Magento schemas in both installations. The Magento coding standard reported zero file errors and warnings. The installed standard emits its own deprecation notices. Composer strict validation passed.

From the root of a Magento development installation with PHPUnit 12 and the Magento coding standard, run the following commands.

```sh
module=app/code/KramKit/ProductGrid
composer --no-plugins validate --strict "$module/composer.json"
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap "$module/Test/bootstrap.php" "$module/Test/Unit"
vendor/bin/phpcs --standard=Magento2 --extensions=php,phtml "$module"
node --test "$module"/Test/Js/*.cjs
```

## Before deployment to a merchant store

* Pilot representative catalogs with operators using keyboards and assistive technology. Test narrow screens, real Admin themes, data providers, stock sources and import integrations.
* Validate supported PHP combinations, the target deployment's dependency audit, custom observers, full-text indexing and production propagation time. Conduct a disaster-recovery rehearsal with a complete application and database backup.
* Confirm the operational thresholds with representative load and independent operator timings. The local trials do not establish market leadership. Keep content staging and split databases outside the supported matrix until separately qualified.
* Complete release review, immutable tagging and catalog publication as separate authorized release work.
