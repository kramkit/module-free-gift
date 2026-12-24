# Performance checks

## Local algorithm benchmark

Run `php Test/Load.php` from the module directory. Optionally pass the number of measured iterations, from 10 to 10,000. The default is 200. Each case first performs 20 warmup iterations. The benchmark exits with an exception if the expected campaign count, condition filtering, eligibility, gift selection, threshold progress, or paid offer price is wrong.

The 10- and 100-campaign fixtures use a five-line cart, four rules across two condition groups per campaign, distinct gift inventory, automatic free gifts, explicit free choices, locked spend thresholds, and paid offers without consent. One fifth of campaigns fail their condition. Conditions are evaluated first and the matching campaigns are passed to the engine. Each reported sample covers one complete pass through the relevant stage. The p50, p95, and p99 use the nearest-rank method. Checks run outside the timed interval. PHP's allocated baseline and process-wide peak are reported in MiB. The latter includes earlier cases and allocator rounding.

The following sample used PHP 8.4.18 CLI and 200 iterations after warmup.

| Campaigns | Stage | p50 | p95 | p99 |
| --- | --- | ---: | ---: | ---: |
| 10 | Conditions | 0.095 ms | 0.150 ms | 0.390 ms |
| 10 | Engine | 0.044 ms | 0.053 ms | 0.169 ms |
| 10 | Combined | 0.139 ms | 0.213 ms | 0.447 ms |
| 100 | Conditions | 0.935 ms | 1.182 ms | 1.899 ms |
| 100 | Engine | 0.463 ms | 0.673 ms | 1.516 ms |
| 100 | Combined | 1.402 ms | 2.088 ms | 3.403 ms |

Allocated baseline and process peak were both 2 MiB in that run. Results vary with hardware, PHP configuration, system load, fixture size, and campaign rules. These figures measure the algorithms in one CLI process. They exclude Magento bootstrap, catalog and customer queries, tax and shipping calculation, serialization, network, concurrency, and cache effects. Measure those separately on a representative deployment.

A second 200-iteration run on a heavily loaded shared machine recorded 8.86 ms median and 59.07 ms p95 for 100 campaigns. Use repeated runs on the target hardware for sizing.

## Magento cart benchmark

Use the disposable database, store and fixture variables in the verification guide. Run `php Test/Integration/load.php` from the module directory. This fixture creates 10 and then 100 choice campaigns with quantity, SKU, condition and lifetime order checks. Each campaign offers the same simple product. A cycle recollects Magento cart totals and retrieves all storefront offers for a saved guest cart, including catalog access and exposure writes. The script confirms all results and rolls back its data.

After three warmup cycles the local PHP 8.4 CLI run with OPcache and Magento Open Source 2.4.9 produced the following sample. Each size used 25 measured cycles in one CLI process.

| Campaigns | Median | p95 | Process peak |
| --- | ---: | ---: | ---: |
| 10 | 19.21 ms | 20.41 ms | 36.0 MiB |
| 100 | 27.45 ms | 30.11 ms | 38.0 MiB |

Timing varied substantially with competing jobs. An earlier 100-campaign run before reusing product display data within a single response recorded 2,119 ms median and 7,502 ms p95. System load changed between runs, so these numbers cannot isolate the effect of the change. The fixture excludes HTTP processing, browser rendering, customer history, a large product assortment and simultaneous shopper sessions. Run a separate storefront load test for production capacity planning.

## Checkout offer timing

Run `php Test/Integration/experience.php` on a disposable Magento store with no other active campaigns, using the same two simple product fixtures as the cart test. Set `KRAMKIT_TIMING_SAMPLES=1` for raw observations. The script rotates the running order, excludes three warmup cycles per setting and records 30 samples per setting. It checks the choice order, recommendation, banner presence and unchanged paid cart before rolling back its fixtures.

Each cycle includes quote totals, storefront offers and JSON encoding in a single PHP process. Campaign writes, application startup and browser work are outside the timed interval. The local Magento Open Source 2.4.9 and PHP 8.4.18 CLI run used OPcache and a saved guest cart with one paid item.

| Campaign setting | Median | p95 | Largest JSON payload |
| --- | ---: | ---: | ---: |
| No active offer | 3.95 ms | 4.82 ms | 13 B |
| Choice of two gifts | 21.28 ms | 22.93 ms | 1,198 B |
| Two gifts, cart ranking and banner | 21.54 ms | 23.53 ms | 1,383 B |

These observations apply to this fixture. The extension remained enabled throughout. The median is the mean of the middle two samples and p95 is the 29th sorted observation. Repeat with representative products, store extensions and account history before planning capacity.
