# Local performance record

29 December 2026 · 1.0.0

## Stable build

The production-mode run on Magento Open Source 2.4.8-p5, PHP 8.4.18 and prefixed MySQL tables used 75 functional products plus 100,000 synthetic simple products, scheduled indexes and four additional Admin grid modules. Each synthetic product had a name, status, visibility, price and one website. One warm-up was excluded. Each of 30 iterations opened the same 50 known IDs, reviewed a price change from 99.99 to 100.00, committed it and reversed it. Separate SQL reads verified all 50 prices both ways. The table measures PHP service calls with warm application caches and excludes browser rendering, grid selection, index catch-up and network time.

| Operation | Median ms | p95 ms |
| --- | ---: | ---: |
| Open | 9.41 | 10.73 |
| Preview | 15.28 | 17.60 |
| Apply | 30.49 | 37.93 |
| Undo | 29.61 | 38.60 |

A separate name-prefix job froze 100,000 IDs in 0.183 s. The worker stopped after preparing 5,000 products and resumed in a new process. Preparation took 31.76 s across the two runs. Queue validation took 2.219 s. A concurrent edit stopped the affected 50-product group. The worker stopped again after 100 application ticks, resumed in a new process and completed the other groups. Application took 41.963 s of worker time through the first pass. The independent edit survived. Once the conflicting value was reconciled, a single retry finished the remaining group. The database contained 100,000 expected names, 100,000 distinct product receipts, 2,000 committed batches and 2,001 attempts. A 100,075-product capture was refused without creating a job. These measurements exclude time between processes and any cron wait.

## Earlier 1.0.0-rc.1 baseline · 28 December 2026

The remainder of this record refers to the previous build. The installations and workloads differ, so the two runs cannot establish a relative speedup.

The measurements below describe one shared development machine. They are useful for spotting regressions. They do not predict browser response time, cron waiting time or performance on a merchant's store.

## Workload

* Apple M2, eight CPU cores, 16 GiB RAM, macOS on arm64. Other applications and development services were active. No exclusive CPU or disk reservation was made.
* Magento Open Source 2.4.8-p5, PHP 8.4.18, MySQL 8.4.8 and a table prefix. The catalog had 12 functional test products plus either 100,000 or 1,000,000 synthetic simple product identities. Each additional product had name, status, visibility, price and one website link. The reference population omitted media, orders and full stock fixtures.
* The native listing provider selected 50 IDs by an indexed SKU prefix. The test opened those IDs, reviewed a 0.01 price increase and applied all 50 changes. Independent reads checked every price and the exact product IDs in the batch and lookup rows.
* Each series contains 30 observations. Median averages the two center values. The p95 is the 29th ascending observation. The PHP adapter profiler measured statements and SQL time. PHP peak memory includes the bootstrapped application. Each cold observation started a fresh PHP process. Host, database and application caches remained active.
* Indexers were scheduled. A commit can leave a backlog or a full-reindex notice. Timings exclude later index work. Initial trials showed 112 median SQL queries in both open and preview. Loading stock diagnostics only when a source column is selected reduced each to 11.

## Fifty-product interaction

| Additional products | Process | Operation | Median ms | p95 ms | Median SQL count | Peak PHP MiB |
| ---: | --- | --- | ---: | ---: | ---: | ---: |
| 100,000 | Warm | Native listing | 148.21 | 530.29 | 8 | 68.4 |
| 100,000 | Warm | Open | 14.28 | 40.60 | 11 | 68.7 |
| 100,000 | Warm | Preview | 22.61 | 32.34 | 11 | 69.3 |
| 100,000 | Warm | Apply | 58.26 | 77.32 | 73 | 69.8 |
| 100,000 | New | Native listing | 211.61 | 415.87 | 25 | 47.5 |
| 100,000 | New | Open | 20.55 | 33.96 | 11 | 50.0 |
| 100,000 | New | Preview | 23.77 | 39.27 | 11 | 50.5 |
| 100,000 | New | Apply | 80.24 | 182.65 | 76 | 51.6 |
| 1,000,000 | Warm | Native listing | 118.09 | 319.20 | 8 | 68.4 |
| 1,000,000 | Warm | Open | 10.92 | 16.74 | 11 | 68.7 |
| 1,000,000 | Warm | Preview | 17.08 | 20.38 | 11 | 69.3 |
| 1,000,000 | Warm | Apply | 45.19 | 68.90 | 73 | 69.8 |

In a separate provider-only comparison with one excluded warm-up and 30 measured iterations, median / p95 were 117.48 / 894.83 ms with the module disabled and 114.63 / 331.45 ms with the module enabled. Different load and cache histories can dominate these numbers. The comparison cannot establish a speed advantage or a reliable bound on native grid overhead.

## Background jobs

| Reference catalog | Edited names | Groups | Time including verification | Apply group median / p95 | Peak PHP MiB | Duplicate receipts |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 100,000 | 10,000 | 200 | 25.06 s | 44.05 / 96.13 ms | 53.8 | 0 |
| 1,000,000 | 100,000 | 2,000 | 99.58 s | 25.31 / 66.66 ms | 117.2 | 0 |

The smaller run preceded the stock-query optimization. The final larger run used compiled production mode. The harness called the actual runner directly without waiting for cron intervals. A single cron invocation is bounded, so a 100,000-product job normally spans multiple invocations for preparation and application, plus a separate human decision.

The larger run took 31.39 seconds for 2,000 preparation ticks. The first pass through the apply groups took 64.02 seconds and used a median of 84 SQL queries per tick. A separate process changed one reviewed name. The worker preserved that correction, committed 99,950 other products, and marked the entire 50-product group conflicted. Retrying the unresolved conflict created zero receipts. Restoring the reviewed precondition enabled a successful retry. The issue filter selected precisely the conflicted group.

The harness terminated its own worker after the first committed group, injected an active lease, verified it blocked another worker, then expired the lease. This tests a restart between groups and lease reclamation. A separate injected SQL failure tested transaction rollback. Neither test simulates power loss in the database server.

The final pass joined the frozen targets, chunks, audit batches, lookup rows and stored names by indexed keys. It verified each payload digest, request key and before/after journal. All 100,000 target IDs occurred exactly once across 2,000 receipts. Re-running a completed job changed nothing. An earlier 100,000-product trial used a slow verification-only anti-join. It was stopped after 265 seconds and replaced with an indexed reconciliation, which also verified all 100,000 names and receipts. The final run above used the indexed check throughout.

## Index work

A separate native full price and search rebuild on the 100,000-product fixture, including dependencies, took about 34 seconds. Magento reported 3 seconds for stock, 8 for categories, 16 for price and 2 for search. These are rebuild durations on sparse test data. They exclude the time waiting for a production cron run. The million-product trial measured database editing and scheduled-index submission. Full search population and end-to-end propagation time for a million stocked products remain unmeasured. The functional catalog separately exercised live Magento search, price and quote services.

## Repeating the measurements

Create a disposable catalog, retain the same SKU prefix and attribute population across runs, enable scheduled indexing and capture index backlog before and after. Time the native provider separately from the editor. Keep raw observations including outliers. Run another series with the module disabled before drawing conclusions about the listing. For background work, verify target IDs, receipt IDs, stored values and the effective storefront state independently. Include a real import connector, a representative stock distribution and realistic index load during the merchant pilot.
