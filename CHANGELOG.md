# Changelog

## 1.0.0 · 2026-12-30

- Publish the runtime from `v1.0.0-rc.2`. The candidate entry below records the editor and compatibility changes.
- Verified Composer installation and authorized price review, application, stale-preview rejection, audited Undo and strict second review on the isolated [Magento profile](README.md).

## 1.0.0-rc.2 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review the platform dependency advisories with security checks enabled before installation.
* Stage UTF-8 CSV and TSV files with exact SKU matching, quoted CSV values and complete validation before the editor accepts changes.
* Search categories by name or ID with ancestor paths, search websites, save optional columns by account and scope, and review changes in a stacked layout on narrow screens.
* Recheck explicit selections and exclusions from customized grids. Keep approved work bound to the recorded group digests, reject changes to review metadata, and preserve successful receipts on retry.
* Batch EAV writes by storage type and target stores. Accept Magento's native attribute handlers before and after product loading. Refuse unrecognized handlers and observer changes to reviewed values.
* Recheck pricing dependencies and handle differences in special-price timing and website tiers. Refresh visibility URLs for affected views and flag quotes for recalculation when products are disabled.
* Declare the Magento Quote dependency. No new database columns or tables are required when upgrading from 1.0.0-rc.1. Reopen unsaved selections after deployment. Review active jobs against the new rules.

See [verified configurations and limitations](docs/Verification.md) and the [operating guide](docs/Operations.md).

## 1.0.0-rc.1 — 2026-12-28

Release candidate for an isolated merchant pilot. This build includes the planned daily editing, catalog coverage and team workflows.

* Open products by exact SKU, paste multiple typed columns, navigate and fill by keyboard, filter the review by risk, and remove problem rows before confirmation.
* Review affected scopes, overrides and quantity-one guest price estimates. Edit eligible custom attributes, special dates, tiers, categories, websites and existing inventory source items.
* Separate review, price, publishing, scheduling, risk and recovery permissions. Require another administrator for sensitive changes or all changes.
* Save drafts, replace a revision without carrying over approval, freeze large selections and run them in bounded transactions through Magento cron.
* Search legacy and current batches, download a masked CSV page, retry index maintenance and undo eligible committed groups. Inventory changes use a separate reviewed reconciliation.
* Add four tables for jobs, product targets, chunks and history lookup. Add follow-up status to the original journal. The data patch indexes earlier batches in groups of 20.

Review [upgrade and recovery instructions](README.md) and the [verification record](docs/Verification.md) before evaluating the candidate.

## 0.1.0-alpha.1 — 2026-12-28

Initial evaluation build for Magento Open Source.

* Open a bounded selection from the native Products grid with filters and exclusions.
* Edit names, status, visibility and eligible global base prices. Fill checked rows, calculate price adjustments or paste exact SKU and price pairs.
* Review normalized cell differences, reject changed values, apply a group in a single database transaction and inspect the resulting batch.
* Protect price edits and reversals with role checks. Undo only when affected values still match.
* Refresh price rows for Update on Save and respect scheduled indexing.

See [verification and limits](docs/Verification.md) for the tested environment and open acceptance work.
