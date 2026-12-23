# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 23/23 | 0 | +35.84% | +9.63% | +47.93% |
| [HttpFoundation](#http-foundation) | 766/766 | 0 | +34.78% | +0.78% | +95.09% |
| [Routing](#routing) | 1101/1102 | 1 | +22.43% | -1.78% | +98.33% |
| [HttpKernel](#kernel-events) | 118/121 | 3 | +28.21% | -4.58% | +74.97% |
| [Config](#config-resources) | 79/81 | 2 | +51.51% | -1.74% | +94.44% |
| [DependencyInjection](#compile-finalization) | 140/140 | 0 | +41.93% | +7.23% | +89.11% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +31.47% | +29.76% | +36.75% |
| [FrameworkBundle](#bundle) | 3/6 | 3 | -1.21% | -9.37% | +0.99% |

## How to read the results

Each case uses the median time per operation for each backend across alternating rounds with OPcache. Time saved is `100 × (1 − Rust median / PHP median)`. Faster pairs count rounds in which the extension took less time. Ties count toward the total only. Small differences can reflect system noise.

The summary gives each case equal weight. It estimates neither application traffic nor total time saved. Controls and slower cases stay in the report. The iteration budget can be scaled by the workload. DependencyInjection covers compilation and resource tracking with and without compiler preload.

## Refreshing the report

From the repository root, build the release extension for the same PHP binary used by the [benchmark tools](tools/). Install the [test runtimes](README.md#build) first. Use the suite headings below to refresh only the affected measurements.

```sh
python3 rust/tools/report-performance.py --refresh compile-finalization compile-finalization-preload --extension "$extension"
python3 rust/tools/report-performance.py --check
```

Use `--refresh all` for every suite and `--fpm` to specify a PHP-FPM binary. Commit the refreshed [sample files](performance/) and this report together. Git history retains the previous measurements. The check recomputes the tables offline.

## Workload index

| Suite | Measured (UTC) | Source | Faster / measured | Median time saved |
| --- | --- | --- | ---: | ---: |
| [event-dispatcher](#event-dispatcher) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 23/23 | +35.84% |
| [http-foundation](#http-foundation) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 766/766 | +34.78% |
| [routing](#routing) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 1101/1102 | +22.43% |
| [kernel-events](#kernel-events) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 8/8 | +31.80% |
| [kernel-controllers](#kernel-controllers) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 11/11 | +10.11% |
| [kernel-arguments](#kernel-arguments) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 20/21 | +36.60% |
| [kernel-optional-arguments](#kernel-optional-arguments) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 14/14 | +25.87% |
| [kernel-exception-status](#kernel-exception-status) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 16/16 | +28.19% |
| [kernel-resolver-chain](#kernel-resolver-chain) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 19/19 | +28.55% |
| [kernel-named-arguments](#kernel-named-arguments) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 16/18 | +28.10% |
| [kernel-metadata](#kernel-metadata) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 14/14 | +30.49% |
| [config-resources](#config-resources) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 11/12 | +17.98% |
| [config-keys](#config-keys) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 16/16 | +51.89% |
| [config-values](#config-values) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 18/18 | +83.81% |
| [config-defaults](#config-defaults) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 16/17 | +73.33% |
| [config-arrays](#config-arrays) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 18/18 | +36.19% |
| [compile-finalization](#compile-finalization) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 30/30 | +70.42% |
| [compile-finalization-preload](#compile-finalization-preload) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 30/30 | +69.63% |
| [tracked-definitions](#tracked-definitions) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 40/40 | +20.62% |
| [tracked-definitions-preload](#tracked-definitions-preload) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 40/40 | +24.25% |
| [json-controller](#json-controller) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 4/4 | +31.47% |
| [bundle](#bundle) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 3/6 | -1.21% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty | 81.600 | 73.742 | +9.63% | 11/11 |
| dispatch 16 | 817.954 | 729.067 | +10.87% | 11/11 |
| dispatch 4 | 287.592 | 248.562 | +13.57% | 11/11 |
| dispatch 1 | 146.079 | 125.354 | +14.19% | 11/11 |
| present | 43.371 | 36.567 | +15.69% | 11/11 |
| missing | 47.233 | 38.017 | +19.51% | 11/11 |
| stoppable 1 | 161.779 | 126.446 | +21.84% | 11/11 |
| absent | 49.454 | 38.454 | +22.24% | 11/11 |
| stoppable 16 | 1,052.912 | 750.429 | +28.73% | 11/11 |
| stoppable 4 | 354.458 | 250.867 | +29.23% | 11/11 |
| priority 16 | 132.875 | 85.987 | +35.29% | 11/11 |
| priority 1 | 131.583 | 84.429 | +35.84% | 11/11 |
| priority 4 | 133.929 | 84.108 | +37.20% | 11/11 |
| get 1 | 77.658 | 47.633 | +38.66% | 11/11 |
| get 16 | 78.575 | 47.812 | +39.15% | 11/11 |
| get 4 | 78.379 | 47.575 | +39.30% | 11/11 |
| stopped 4 | 119.192 | 69.904 | +41.35% | 11/11 |
| argument | 64.004 | 37.446 | +41.49% | 11/11 |
| stopped 16 | 119.725 | 69.671 | +41.81% | 11/11 |
| stopped 1 | 125.037 | 69.129 | +44.71% | 11/11 |
| has 16 | 81.621 | 43.158 | +47.12% | 11/11 |
| has 4 | 82.042 | 42.817 | +47.81% | 11/11 |
| has 1 | 81.308 | 42.337 | +47.93% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| virtual expression | 246.433 | 244.500 | +0.78% | 7/11 |
| missing | 464.067 | 457.450 | +1.43% | 10/11 |
| statusReference | 48.417 | 47.184 | +2.55% | 8/11 |
| bodySyntax | 902.783 | 874.700 | +3.11% | 10/11 |
| limit empty | 743.917 | 720.050 | +3.21% | 9/11 |
| bodyEncoding | 881.850 | 853.450 | +3.22% | 8/11 |
| readerInheritedUri | 40.250 | 38.850 | +3.48% | 9/11 |
| target create | 160.933 | 154.933 | +3.73% | 10/11 |
| virtual attribute | 128.084 | 123.083 | +3.90% | 8/11 |
| missingRequestSession | 300.200 | 287.783 | +4.14% | 11/11 |
| bodyNoArray | 474.800 | 454.033 | +4.37% | 10/11 |
| globalsFactory | 1,536.700 | 1,467.500 | +4.50% | 9/11 |
| fixed relative | 114.850 | 109.300 | +4.83% | 10/11 |
| early | 62.900 | 59.817 | +4.90% | 7/11 |
| matchOverride | 148.217 | 140.267 | +5.36% | 8/11 |
| matchOverrideMiss | 136.733 | 129.250 | +5.47% | 9/11 |
| readerInheritedLanguages | 66.450 | 62.683 | +5.67% | 10/11 |
| limit peek 1 | 210.783 | 197.750 | +6.18% | 10/11 |
| limit override 2 | 494.950 | 463.866 | +6.28% | 10/11 |
| parameterMissing | 44.750 | 41.867 | +6.44% | 9/11 |
| limit timestamps 1 | 231.350 | 216.200 | +6.55% | 11/11 |
| statusReadRedirect | 37.683 | 35.183 | +6.63% | 9/11 |
| inheritedBagHas | 46.866 | 43.750 | +6.65% | 11/11 |
| matchOverrideAlternate | 284.133 | 265.167 | +6.68% | 9/11 |
| limit override 64 | 15,766.700 | 14,704.384 | +6.74% | 11/11 |
| parameterPresentNull | 45.017 | 41.966 | +6.78% | 9/11 |
| limit ordinary 1 | 212.167 | 197.550 | +6.89% | 11/11 |
| serverPresent | 44.967 | 41.866 | +6.89% | 9/11 |
| missingEmptySession | 314.117 | 292.317 | +6.94% | 11/11 |
| limit override 16 | 3,951.033 | 3,674.467 | +7.00% | 11/11 |
| bodyEncodingPayload | 906.550 | 842.517 | +7.06% | 11/11 |
| escaped-toArray | 526.250 | 488.083 | +7.25% | 11/11 |
| limit override 1 | 229.000 | 212.300 | +7.29% | 10/11 |
| inputMissing | 44.800 | 41.483 | +7.40% | 11/11 |
| policySetEtag | 940.983 | 871.233 | +7.41% | 11/11 |
| alternating hosts | 226.467 | 209.233 | +7.61% | 11/11 |
| limit override 4 | 996.766 | 920.750 | +7.63% | 11/11 |
| statusReadJson | 37.833 | 34.883 | +7.80% | 11/11 |
| matchOverrideNumeric | 141.016 | 129.633 | +8.07% | 8/11 |
| false-toArray | 486.116 | 445.550 | +8.34% | 11/11 |
| readerEmptyCharsets | 41.366 | 37.900 | +8.38% | 11/11 |
| statusRead | 37.934 | 34.750 | +8.39% | 11/11 |
| statusReadStream | 37.917 | 34.733 | +8.40% | 11/11 |
| statusReadChild | 38.134 | 34.917 | +8.44% | 10/11 |
| virtual 1 | 118.833 | 108.733 | +8.50% | 11/11 |
| big-toArray | 527.550 | 481.734 | +8.68% | 11/11 |
| inputPresentNull | 45.583 | 41.566 | +8.81% | 11/11 |
| limit blocked 1 | 210.716 | 191.850 | +8.95% | 11/11 |
| bodySyntaxPayload | 955.600 | 866.833 | +9.29% | 11/11 |
| readerEmptyEncodings | 41.800 | 37.883 | +9.37% | 11/11 |
| limit tie 1 | 211.384 | 191.400 | +9.45% | 11/11 |
| policySetDate | 1,266.950 | 1,146.250 | +9.53% | 11/11 |
| bodyScalar | 551.150 | 498.217 | +9.60% | 11/11 |
| escaped-getPayload | 557.400 | 503.350 | +9.70% | 11/11 |
| short-toArray | 515.817 | 464.900 | +9.87% | 11/11 |
| noCacheDirective | 69.867 | 62.967 | +9.88% | 11/11 |
| stream-toArray | 603.684 | 543.733 | +9.93% | 11/11 |
| matchMissing | 87.400 | 78.533 | +10.15% | 11/11 |
| limit timestamps 2 | 630.250 | 565.233 | +10.32% | 11/11 |
| readerEmptyTypes | 42.250 | 37.866 | +10.38% | 9/11 |
| null-toArray | 501.450 | 449.300 | +10.40% | 11/11 |
| bodyAsResource | 348.967 | 311.700 | +10.68% | 10/11 |
| max-toArray | 534.766 | 476.733 | +10.85% | 11/11 |
| fixed sibling | 244.650 | 218.100 | +10.85% | 11/11 |
| readerInheritedPath | 44.034 | 39.166 | +11.05% | 11/11 |
| formatWriteString | 76.783 | 68.150 | +11.24% | 10/11 |
| bodyScalarPayload | 569.834 | 505.484 | +11.29% | 11/11 |
| formatCycle | 193.750 | 171.650 | +11.41% | 11/11 |
| scalar-16-latin | 411.500 | 364.317 | +11.47% | 11/11 |
| responseOk | 38.634 | 34.200 | +11.48% | 11/11 |
| virtual host | 122.600 | 108.366 | +11.61% | 11/11 |
| mimeList | 70.233 | 62.050 | +11.65% | 10/11 |
| big-getPayload | 552.533 | 487.884 | +11.70% | 11/11 |
| formatWriteList | 67.184 | 59.284 | +11.76% | 11/11 |
| inheritedDirectiveHas | 51.500 | 45.367 | +11.91% | 10/11 |
| pathCached | 45.267 | 39.867 | +11.93% | 10/11 |
| scalar-16-escaped | 437.467 | 385.050 | +11.98% | 10/11 |
| readerCharsets | 49.000 | 43.100 | +12.04% | 11/11 |
| baseCached | 41.000 | 36.050 | +12.07% | 9/11 |
| null-getPayload | 523.933 | 459.816 | +12.24% | 11/11 |
| statusReassigned | 79.817 | 70.016 | +12.28% | 11/11 |
| readerAlternatingPaths | 94.733 | 83.083 | +12.30% | 11/11 |
| readerRequestUri | 41.417 | 36.284 | +12.39% | 10/11 |
| matchOverridePair | 234.750 | 205.483 | +12.47% | 9/11 |
| statusCustomForbidden | 38.867 | 33.933 | +12.69% | 10/11 |
| stackClone | 107.100 | 93.484 | +12.71% | 11/11 |
| readerInheritedMethod | 48.800 | 42.534 | +12.84% | 11/11 |
| missingStackSession | 339.650 | 295.850 | +12.90% | 11/11 |
| globalsParseFallback | 1,784.184 | 1,552.550 | +12.98% | 11/11 |
| limit timestamps 4 | 1,038.983 | 903.283 | +13.06% | 11/11 |
| stream-getPayload | 637.150 | 553.367 | +13.15% | 11/11 |
| parameterDefault | 54.983 | 47.733 | +13.19% | 11/11 |
| scalar-16-mixed | 411.666 | 356.483 | +13.40% | 11/11 |
| statusJsonMissing | 39.183 | 33.900 | +13.48% | 10/11 |
| max-getPayload | 570.350 | 493.267 | +13.52% | 11/11 |
| cloneSharedInput | 677.883 | 585.084 | +13.69% | 11/11 |
| header render | 268.800 | 231.767 | +13.78% | 11/11 |
| globalsGet | 1,189.383 | 1,024.250 | +13.88% | 11/11 |
| false-getPayload | 529.200 | 455.684 | +13.89% | 11/11 |
| statusStreamJsonOk | 39.217 | 33.767 | +13.90% | 11/11 |
| headerEmpty | 65.700 | 56.484 | +14.03% | 11/11 |
| statusBinaryOk | 39.616 | 34.017 | +14.13% | 11/11 |
| matchOverrideMixed | 328.933 | 282.367 | +14.16% | 9/11 |
| stackCreateEmpty | 78.500 | 67.250 | +14.33% | 10/11 |
| policyPrivate | 98.500 | 84.317 | +14.40% | 10/11 |
| limit tie 2 | 460.000 | 393.633 | +14.43% | 11/11 |
| rawDirectiveString | 57.967 | 49.550 | +14.52% | 11/11 |
| scalar-16-ascii | 414.534 | 354.050 | +14.59% | 11/11 |
| inheritedDirectiveGet | 57.434 | 49.017 | +14.65% | 11/11 |
| scalar-64-mixed | 450.484 | 384.416 | +14.67% | 11/11 |
| relativePassthrough | 59.900 | 51.017 | +14.83% | 11/11 |
| short-getPayload | 553.967 | 471.450 | +14.90% | 11/11 |
| policyHasMaxAge | 51.967 | 44.200 | +14.95% | 10/11 |
| etagsPresent | 267.167 | 227.217 | +14.95% | 11/11 |
| languagesCached | 85.817 | 72.800 | +15.17% | 11/11 |
| duplicateNull | 993.550 | 842.566 | +15.20% | 11/11 |
| limit peek 2 | 417.550 | 353.966 | +15.23% | 11/11 |
| matchScalar | 91.883 | 77.883 | +15.24% | 11/11 |
| duplicateOverride | 964.900 | 816.600 | +15.37% | 11/11 |
| computedDirectiveString | 57.000 | 48.216 | +15.41% | 10/11 |
| rawDirectiveHit | 51.466 | 43.483 | +15.51% | 11/11 |
| factoryInheritedReference | 151.667 | 127.816 | +15.73% | 11/11 |
| serverMissing | 50.050 | 42.166 | +15.75% | 11/11 |
| fixed root | 173.417 | 146.100 | +15.75% | 11/11 |
| mimeUnknown | 63.483 | 53.417 | +15.86% | 11/11 |
| limit reset 1 | 88.817 | 74.733 | +15.86% | 11/11 |
| stackAliasedPushPop | 96.934 | 81.500 | +15.92% | 11/11 |
| renderHeadersEmpty | 79.583 | 66.767 | +16.10% | 11/11 |
| limit peek 4 | 817.433 | 685.366 | +16.16% | 11/11 |
| duplicateFormat | 1,076.050 | 902.017 | +16.17% | 11/11 |
| readerAlternatingLanguages | 138.400 | 115.950 | +16.22% | 11/11 |
| limit tie 4 | 931.784 | 780.534 | +16.23% | 11/11 |
| bodyForm | 117.950 | 98.783 | +16.25% | 11/11 |
| rawDirectiveMiss | 44.516 | 37.250 | +16.32% | 11/11 |
| localeChildPreserved | 62.234 | 51.917 | +16.58% | 11/11 |
| factoryInherited | 150.283 | 125.333 | +16.60% | 11/11 |
| cloneEmpty | 671.734 | 559.533 | +16.70% | 11/11 |
| stackMain0 | 40.433 | 33.667 | +16.73% | 11/11 |
| languageFirst | 77.017 | 64.067 | +16.81% | 11/11 |
| inputInitial | 70.050 | 58.233 | +16.87% | 11/11 |
| replyMap | 263.417 | 218.950 | +16.88% | 11/11 |
| inheritedEmpty | 40.017 | 33.167 | +17.12% | 11/11 |
| duplicateCached | 929.084 | 769.683 | +17.16% | 11/11 |
| limit timestamps 16 | 3,500.016 | 2,893.866 | +17.32% | 11/11 |
| limit ordinary 2 | 429.200 | 354.800 | +17.33% | 11/11 |
| readerTypes | 57.350 | 47.367 | +17.41% | 11/11 |
| parameterMap | 43.384 | 35.783 | +17.52% | 11/11 |
| limit tie 16 | 3,744.117 | 3,087.016 | +17.55% | 11/11 |
| inheritedPopEmpty | 40.517 | 33.383 | +17.61% | 11/11 |
| formatListCycle | 188.250 | 155.000 | +17.66% | 11/11 |
| safeCached | 41.933 | 34.517 | +17.69% | 11/11 |
| limit tie 64 | 14,935.800 | 12,288.950 | +17.72% | 11/11 |
| statusCustomEmpty | 41.116 | 33.800 | +17.79% | 11/11 |
| stack empty | 39.150 | 32.183 | +17.80% | 11/11 |
| duplicateQuery | 1,035.033 | 849.800 | +17.90% | 11/11 |
| rawDirectiveNumeric | 55.350 | 45.434 | +17.92% | 11/11 |
| policyNoDirective | 50.033 | 41.050 | +17.95% | 11/11 |
| localePreserved | 63.684 | 52.183 | +18.06% | 11/11 |
| limit ordinary 4 | 812.617 | 665.683 | +18.08% | 11/11 |
| inheritedClone | 110.934 | 90.783 | +18.16% | 10/11 |
| safePlainCached | 41.900 | 34.283 | +18.18% | 11/11 |
| duplicateNone | 965.984 | 789.916 | +18.23% | 11/11 |
| pushPopNested | 96.833 | 79.150 | +18.26% | 10/11 |
| localeClone | 758.450 | 619.016 | +18.38% | 11/11 |
| pushPop | 95.900 | 78.150 | +18.51% | 11/11 |
| routeInherited | 47.900 | 39.017 | +18.55% | 11/11 |
| inputMap | 44.550 | 36.284 | +18.56% | 11/11 |
| cloneSession | 717.516 | 583.767 | +18.64% | 11/11 |
| languageAbsent | 73.467 | 59.733 | +18.69% | 11/11 |
| responseEmpty | 41.633 | 33.833 | +18.74% | 11/11 |
| duplicateRoute | 1,049.117 | 852.316 | +18.76% | 11/11 |
| pushPopDeep | 97.850 | 79.150 | +19.11% | 11/11 |
| createGetMerge | 3,194.666 | 2,583.666 | +19.13% | 11/11 |
| popEmpty | 40.517 | 32.666 | +19.38% | 11/11 |
| methodCached | 44.800 | 36.083 | +19.46% | 11/11 |
| duplicateCookies | 1,053.400 | 848.300 | +19.47% | 11/11 |
| fieldList | 101.750 | 81.733 | +19.67% | 11/11 |
| globalsEmpty | 1,159.500 | 930.483 | +19.75% | 11/11 |
| duplicatePost | 1,052.267 | 843.833 | +19.81% | 11/11 |
| computedDirectiveFlag | 47.216 | 37.833 | +19.87% | 11/11 |
| rawDirectiveFlag | 51.867 | 41.533 | +19.92% | 11/11 |
| suffixNull | 35.317 | 28.184 | +20.20% | 11/11 |
| languagesEmpty | 48.617 | 38.683 | +20.43% | 11/11 |
| limit timestamps 64 | 13,425.500 | 10,676.233 | +20.48% | 11/11 |
| previousAbsent | 59.450 | 47.250 | +20.52% | 11/11 |
| limit reset 2 | 109.250 | 86.683 | +20.66% | 11/11 |
| limit ordinary 16 | 3,192.450 | 2,531.034 | +20.72% | 11/11 |
| limit peek 16 | 3,171.250 | 2,512.200 | +20.78% | 11/11 |
| context | 356.217 | 282.134 | +20.80% | 11/11 |
| bodyStream | 145.950 | 115.550 | +20.83% | 11/11 |
| localeChildExplicit | 106.416 | 84.150 | +20.92% | 11/11 |
| cloneHeaders | 781.950 | 617.983 | +20.97% | 11/11 |
| emptySessionInitialized | 44.983 | 35.550 | +20.97% | 11/11 |
| limit ordinary 64 | 12,554.066 | 9,900.283 | +21.14% | 11/11 |
| sessionAbsent | 44.466 | 35.050 | +21.18% | 11/11 |
| localeDefault | 110.800 | 87.300 | +21.21% | 11/11 |
| mimeEmpty | 56.917 | 44.817 | +21.26% | 10/11 |
| statusAlternating | 105.584 | 83.117 | +21.28% | 11/11 |
| limit peek 64 | 12,559.634 | 9,882.083 | +21.32% | 11/11 |
| routeExplicitDefault | 47.984 | 37.717 | +21.40% | 11/11 |
| relativeSame | 83.483 | 65.600 | +21.42% | 11/11 |
| readerEncodings | 60.017 | 47.134 | +21.47% | 11/11 |
| limit blocked 2 | 408.183 | 319.783 | +21.66% | 11/11 |
| fieldMissing | 82.566 | 64.684 | +21.66% | 11/11 |
| rawDirectiveAbsent | 48.117 | 37.600 | +21.86% | 11/11 |
| computedDirectiveAbsent | 47.783 | 37.334 | +21.87% | 11/11 |
| responseClient | 43.734 | 34.167 | +21.88% | 11/11 |
| context fragment | 385.816 | 301.400 | +21.88% | 11/11 |
| localeExplicit | 108.850 | 84.983 | +21.93% | 11/11 |
| header combine | 186.850 | 145.834 | +21.95% | 11/11 |
| statusCustomInvalid | 43.517 | 33.933 | +22.02% | 11/11 |
| scalar-64-latin | 445.717 | 347.517 | +22.03% | 11/11 |
| matchGroup | 152.700 | 118.900 | +22.13% | 11/11 |
| methodDefault | 78.733 | 61.300 | +22.14% | 11/11 |
| responseRedirectClass | 43.850 | 34.100 | +22.23% | 11/11 |
| duplicateServer | 1,445.350 | 1,123.934 | +22.24% | 11/11 |
| responseSuccess | 44.116 | 34.300 | +22.25% | 11/11 |
| referencedSessionFactory | 150.333 | 116.850 | +22.27% | 11/11 |
| cloneThenWrite | 812.766 | 630.983 | +22.37% | 11/11 |
| responseServer | 43.650 | 33.884 | +22.37% | 11/11 |
| responseInvalid | 44.100 | 34.184 | +22.49% | 11/11 |
| statusStreamSuccess | 44.150 | 34.217 | +22.50% | 11/11 |
| matchPrefix | 144.634 | 111.767 | +22.72% | 11/11 |
| statusEarlyHints | 44.267 | 34.200 | +22.74% | 11/11 |
| serverOne | 140.050 | 108.183 | +22.75% | 11/11 |
| globalsLower | 1,444.667 | 1,114.766 | +22.84% | 11/11 |
| factoryOther | 278.766 | 214.933 | +22.90% | 11/11 |
| etagsEmpty | 157.167 | 121.034 | +22.99% | 11/11 |
| statusGetter | 43.933 | 33.800 | +23.07% | 10/11 |
| globalsReference | 1,450.483 | 1,114.850 | +23.14% | 11/11 |
| policySetVary | 1,034.934 | 795.267 | +23.16% | 11/11 |
| statusRedirectClass | 44.166 | 33.900 | +23.24% | 11/11 |
| localeChildDefault | 111.617 | 85.600 | +23.31% | 11/11 |
| globalsPost | 1,441.983 | 1,103.667 | +23.46% | 11/11 |
| limit blocked 4 | 747.767 | 572.266 | +23.47% | 11/11 |
| factoryRequest | 148.533 | 113.533 | +23.56% | 11/11 |
| statusCustomClient | 44.166 | 33.750 | +23.58% | 11/11 |
| globalsDerived | 1,447.816 | 1,106.050 | +23.61% | 11/11 |
| scalar-64-escaped | 575.033 | 439.050 | +23.65% | 11/11 |
| readerIntendedAndReal | 157.500 | 120.217 | +23.67% | 11/11 |
| factoryMatch | 281.317 | 214.633 | +23.70% | 11/11 |
| override list invalid | 285.050 | 217.200 | +23.80% | 11/11 |
| statusCustomServer | 44.517 | 33.917 | +23.81% | 11/11 |
| stackSparseClone | 118.217 | 90.050 | +23.83% | 11/11 |
| preferredNewRoute | 783.433 | 595.466 | +23.99% | 11/11 |
| routeFormatCached | 47.483 | 35.950 | +24.29% | 11/11 |
| globalsStore | 1,445.817 | 1,094.100 | +24.33% | 11/11 |
| mimeJson | 78.384 | 59.217 | +24.45% | 11/11 |
| createGetParams | 2,849.733 | 2,146.184 | +24.69% | 11/11 |
| methodMixed | 94.366 | 71.066 | +24.69% | 10/11 |
| bodyHandle | 70.167 | 52.766 | +24.80% | 11/11 |
| localeChangingExplicit | 186.950 | 140.417 | +24.89% | 11/11 |
| stack main | 51.867 | 38.900 | +25.00% | 11/11 |
| globalsBinary | 1,466.317 | 1,098.700 | +25.07% | 11/11 |
| virtual 2 | 239.784 | 179.350 | +25.20% | 11/11 |
| methodReset | 147.200 | 110.017 | +25.26% | 11/11 |
| fileEmpty | 111.533 | 83.083 | +25.51% | 11/11 |
| parameterNullArray | 58.066 | 43.233 | +25.55% | 11/11 |
| parameterNull | 54.533 | 40.500 | +25.73% | 11/11 |
| localeNew | 1,156.983 | 857.533 | +25.88% | 11/11 |
| inputMissingArray | 59.416 | 43.984 | +25.97% | 11/11 |
| localeChangingDefault | 191.300 | 141.583 | +25.99% | 11/11 |
| float-getPayload | 637.317 | 471.683 | +25.99% | 11/11 |
| inheritedBagGet | 56.934 | 42.100 | +26.05% | 11/11 |
| sessionPresent | 47.416 | 34.983 | +26.22% | 11/11 |
| localeSetPreserved | 49.050 | 36.183 | +26.23% | 11/11 |
| mimeRegistered | 77.634 | 57.267 | +26.23% | 9/11 |
| duplicateAll | 1,958.733 | 1,442.550 | +26.35% | 11/11 |
| serverValue | 54.250 | 39.950 | +26.36% | 11/11 |
| factoryAlternating | 362.767 | 266.833 | +26.44% | 11/11 |
| inheritedSessionPresent | 47.000 | 34.550 | +26.49% | 11/11 |
| inheritedMain | 50.867 | 37.367 | +26.54% | 11/11 |
| preferredInherited | 52.783 | 38.766 | +26.56% | 11/11 |
| renderNewList | 2,483.184 | 1,822.084 | +26.62% | 11/11 |
| requestEmpty | 1,055.833 | 773.883 | +26.70% | 11/11 |
| responseHeadersNew | 1,171.050 | 857.750 | +26.75% | 11/11 |
| float-toArray | 617.617 | 452.033 | +26.81% | 11/11 |
| localeSetDefault | 95.233 | 69.650 | +26.86% | 11/11 |
| sessionLazy | 47.916 | 34.966 | +27.03% | 11/11 |
| localeSetExplicit | 93.217 | 68.000 | +27.05% | 11/11 |
| preferredRoute | 53.183 | 38.700 | +27.23% | 11/11 |
| fixed fragment | 344.950 | 250.833 | +27.28% | 11/11 |
| preferredAccept | 53.350 | 38.784 | +27.30% | 11/11 |
| localeNewExplicit | 1,265.783 | 917.916 | +27.48% | 11/11 |
| routeFormatNew | 1,110.617 | 805.034 | +27.51% | 11/11 |
| safeNewPlain | 1,236.500 | 894.633 | +27.65% | 11/11 |
| stackSparseMain | 52.384 | 37.834 | +27.78% | 11/11 |
| stackMain32 | 52.100 | 37.583 | +27.86% | 11/11 |
| renderLarge | 871.767 | 628.783 | +27.87% | 11/11 |
| preferredFreshRoute | 1,162.067 | 838.066 | +27.88% | 11/11 |
| networkTrusted | 101.834 | 73.134 | +28.18% | 11/11 |
| stackMain1 | 52.317 | 37.550 | +28.23% | 11/11 |
| inheritedCurrent | 53.417 | 38.334 | +28.24% | 11/11 |
| stackSparseCurrent | 50.700 | 36.350 | +28.30% | 11/11 |
| stackMain2 | 52.367 | 37.533 | +28.33% | 11/11 |
| policyRevalidate | 67.733 | 48.534 | +28.35% | 11/11 |
| inheritedBagAll | 56.534 | 40.500 | +28.36% | 11/11 |
| scalar-64-ascii | 484.484 | 346.600 | +28.46% | 11/11 |
| createEncoded | 2,989.667 | 2,138.317 | +28.48% | 11/11 |
| stackAliasedArray | 52.467 | 37.500 | +28.53% | 11/11 |
| parameterReference | 55.733 | 39.767 | +28.65% | 11/11 |
| responseHeadersCase | 339.033 | 241.867 | +28.66% | 11/11 |
| inputArray | 56.867 | 40.550 | +28.69% | 11/11 |
| stackSparseParent | 55.650 | 39.583 | +28.87% | 11/11 |
| parameterArray | 56.950 | 40.417 | +29.03% | 11/11 |
| parameterValue | 57.850 | 41.034 | +29.07% | 11/11 |
| responseSharedAge | 113.850 | 80.550 | +29.25% | 11/11 |
| responseNewJson | 3,406.617 | 2,407.667 | +29.32% | 11/11 |
| inheritedParent | 53.617 | 37.883 | +29.34% | 11/11 |
| object-16-escaped | 267.234 | 188.783 | +29.36% | 11/11 |
| stackRequestSubclass | 54.750 | 38.650 | +29.41% | 11/11 |
| limit blocked 16 | 2,829.233 | 1,996.983 | +29.42% | 11/11 |
| factoryNested | 214.116 | 151.067 | +29.45% | 11/11 |
| stackParent1 | 50.767 | 35.784 | +29.51% | 11/11 |
| inheritedSubrequest | 166.050 | 117.000 | +29.54% | 11/11 |
| alternating paths | 271.017 | 190.367 | +29.76% | 11/11 |
| factoryStack | 214.567 | 150.650 | +29.79% | 11/11 |
| stackParent32 | 54.283 | 38.000 | +30.00% | 11/11 |
| bodyEmpty | 56.600 | 39.517 | +30.18% | 11/11 |
| stackCreate | 217.400 | 151.734 | +30.21% | 11/11 |
| renderNewInput | 2,407.416 | 1,678.767 | +30.27% | 11/11 |
| stackCurrent1 | 54.217 | 37.733 | +30.40% | 11/11 |
| virtual 4 | 460.283 | 320.233 | +30.43% | 11/11 |
| stackCurrent32 | 54.533 | 37.917 | +30.47% | 11/11 |
| createPost | 3,053.834 | 2,119.183 | +30.61% | 11/11 |
| duplicateFile | 1,829.100 | 1,269.250 | +30.61% | 11/11 |
| previousNullCookie | 177.183 | 122.850 | +30.66% | 11/11 |
| bodyBinary | 57.450 | 39.800 | +30.72% | 10/11 |
| stackAliasedEntry | 56.234 | 38.950 | +30.74% | 11/11 |
| scalar-256-latin | 561.133 | 388.667 | +30.74% | 11/11 |
| virtual path | 138.617 | 96.000 | +30.74% | 11/11 |
| fieldLower | 102.883 | 71.250 | +30.75% | 11/11 |
| bodyZero | 57.350 | 39.633 | +30.89% | 11/11 |
| stackParent2 | 54.800 | 37.850 | +30.93% | 11/11 |
| limit blocked 64 | 11,217.584 | 7,740.350 | +31.00% | 11/11 |
| createQuery | 3,327.683 | 2,293.267 | +31.09% | 11/11 |
| localeTwoRequests | 275.134 | 189.584 | +31.09% | 11/11 |
| stackCurrent2 | 54.500 | 37.450 | +31.28% | 11/11 |
| createPatch | 2,701.734 | 1,856.233 | +31.29% | 11/11 |
| previousMatch | 178.650 | 122.717 | +31.31% | 11/11 |
| scalar-256-mixed | 594.216 | 408.167 | +31.31% | 11/11 |
| inheritedSessionDeferred | 59.066 | 40.567 | +31.32% | 11/11 |
| baseScript | 133.250 | 91.333 | +31.46% | 11/11 |
| virtual 32 attributes | 2,522.234 | 1,726.116 | +31.56% | 11/11 |
| createRoot | 2,668.950 | 1,823.234 | +31.69% | 11/11 |
| inheritedSessionGet | 55.584 | 37.967 | +31.69% | 11/11 |
| bodyString | 57.467 | 39.166 | +31.85% | 11/11 |
| stackCurrent0 | 49.500 | 33.717 | +31.89% | 11/11 |
| previousOther | 178.700 | 121.550 | +31.98% | 11/11 |
| formatResetChild | 62.266 | 42.334 | +32.01% | 11/11 |
| stackParent0 | 49.517 | 33.650 | +32.04% | 11/11 |
| basePlain | 129.900 | 87.867 | +32.36% | 11/11 |
| xmlHttpEmpty | 134.750 | 91.100 | +32.39% | 11/11 |
| createPort | 3,406.467 | 2,302.450 | +32.41% | 11/11 |
| object-16-mixed | 239.400 | 161.700 | +32.46% | 11/11 |
| limit reset 4 | 158.017 | 106.250 | +32.76% | 11/11 |
| stackLifecycle | 280.784 | 188.766 | +32.77% | 11/11 |
| responseNewStatus | 327.450 | 220.133 | +32.77% | 11/11 |
| fieldNumeric | 99.750 | 66.900 | +32.93% | 11/11 |
| createAuth | 3,751.450 | 2,513.433 | +33.00% | 10/11 |
| bodyNewRequest | 1,790.083 | 1,197.633 | +33.10% | 11/11 |
| fieldLong | 405.634 | 270.867 | +33.22% | 11/11 |
| formatReset | 62.133 | 41.467 | +33.26% | 11/11 |
| virtual 8 | 900.883 | 600.517 | +33.34% | 11/11 |
| xmlHttpHeader | 141.233 | 94.016 | +33.43% | 11/11 |
| fieldContains | 114.517 | 76.200 | +33.46% | 11/11 |
| createIpv6 | 3,066.133 | 2,038.583 | +33.51% | 11/11 |
| headerOne | 171.967 | 114.317 | +33.52% | 11/11 |
| object-64-mixed | 287.717 | 191.233 | +33.53% | 11/11 |
| createNetwork | 2,958.867 | 1,957.867 | +33.83% | 11/11 |
| responseHeadersSend | 378.000 | 249.884 | +33.89% | 11/11 |
| sessionGet | 56.500 | 37.300 | +33.98% | 11/11 |
| fieldEmpty | 107.683 | 71.067 | +34.00% | 11/11 |
| createFragment | 3,354.200 | 2,212.900 | +34.03% | 11/11 |
| matchMiss | 135.783 | 89.500 | +34.09% | 11/11 |
| responseMutable | 66.266 | 43.633 | +34.15% | 11/11 |
| object-16-latin | 242.733 | 159.817 | +34.16% | 11/11 |
| createPortRoot | 3,171.367 | 2,087.384 | +34.18% | 11/11 |
| globalsFiles | 2,207.400 | 1,450.866 | +34.27% | 11/11 |
| suffixOther | 55.984 | 36.766 | +34.33% | 11/11 |
| sessionDeferred | 56.183 | 36.750 | +34.59% | 11/11 |
| createAbsolute | 3,372.584 | 2,204.583 | +34.63% | 11/11 |
| readerInheritedCacheable | 61.667 | 40.217 | +34.78% | 11/11 |
| factoryDeferred | 83.034 | 54.150 | +34.79% | 11/11 |
| matchEarly | 138.034 | 89.934 | +34.85% | 11/11 |
| jsonImmutable | 72.067 | 46.917 | +34.90% | 11/11 |
| routeReset | 102.083 | 66.450 | +34.91% | 11/11 |
| override list last invalid | 335.000 | 217.950 | +34.94% | 11/11 |
| policyDefaultJson | 4,217.333 | 2,740.600 | +35.02% | 11/11 |
| previousNoCookie | 83.750 | 54.384 | +35.06% | 11/11 |
| sessionInitialized | 57.467 | 37.250 | +35.18% | 11/11 |
| virtual 16 | 1,832.217 | 1,185.700 | +35.29% | 11/11 |
| namedSessionInitialized | 61.800 | 39.950 | +35.36% | 11/11 |
| referencedSessionGet | 56.317 | 36.350 | +35.45% | 11/11 |
| methodCacheable | 60.050 | 38.534 | +35.83% | 11/11 |
| path | 142.834 | 91.300 | +36.08% | 11/11 |
| routeFormatAbsent | 79.016 | 50.500 | +36.09% | 11/11 |
| fieldDefault | 105.350 | 67.166 | +36.24% | 11/11 |
| policyImmutable | 72.033 | 45.800 | +36.42% | 11/11 |
| policyLastModified | 1,453.417 | 924.000 | +36.43% | 11/11 |
| methodFirstPredicate | 166.267 | 105.550 | +36.52% | 11/11 |
| policyGetDate | 1,419.767 | 900.767 | +36.56% | 11/11 |
| fieldNull | 109.017 | 69.150 | +36.57% | 11/11 |
| virtual 24 | 2,770.583 | 1,756.800 | +36.59% | 11/11 |
| virtual 32 | 3,743.200 | 2,371.917 | +36.63% | 11/11 |
| responseMaxAge | 141.683 | 89.750 | +36.65% | 11/11 |
| methodUncacheable | 59.200 | 37.483 | +36.68% | 11/11 |
| methodIdempotent | 60.250 | 38.100 | +36.76% | 11/11 |
| renderNewEmpty | 2,147.350 | 1,354.583 | +36.92% | 11/11 |
| virtual 48 | 5,535.134 | 3,491.217 | +36.93% | 11/11 |
| fieldGet | 115.050 | 72.366 | +37.10% | 11/11 |
| fieldBinary | 109.150 | 68.566 | +37.18% | 11/11 |
| referencedSessionPresent | 58.017 | 36.416 | +37.23% | 11/11 |
| fieldStrict | 115.450 | 72.417 | +37.27% | 11/11 |
| replyList | 129.866 | 81.450 | +37.28% | 11/11 |
| fieldAbsent | 94.017 | 58.950 | +37.30% | 11/11 |
| bodyStreamJson | 296.716 | 185.400 | +37.52% | 11/11 |
| newPlainPath | 1,943.083 | 1,213.867 | +37.53% | 11/11 |
| methodSafe | 60.367 | 37.583 | +37.74% | 11/11 |
| header render quoted | 336.767 | 209.633 | +37.75% | 11/11 |
| object-16-ascii | 250.717 | 155.734 | +37.88% | 11/11 |
| queryEmpty | 98.066 | 60.900 | +37.90% | 11/11 |
| target empty | 150.900 | 93.600 | +37.97% | 11/11 |
| virtual 64 | 7,774.884 | 4,822.516 | +37.97% | 11/11 |
| readerInheritedIdempotent | 65.083 | 40.100 | +38.39% | 11/11 |
| uriCheck_many | 5,968.983 | 3,673.417 | +38.46% | 11/11 |
| matchRoute | 148.950 | 91.650 | +38.47% | 11/11 |
| one attribute | 146.367 | 89.867 | +38.60% | 11/11 |
| methodReal | 85.183 | 52.283 | +38.62% | 11/11 |
| bodyNoPayload | 177.967 | 109.184 | +38.65% | 11/11 |
| methodNonIdempotent | 61.633 | 37.734 | +38.78% | 11/11 |
| serverEmpty | 77.734 | 47.483 | +38.92% | 11/11 |
| statusUnknown | 103.284 | 63.033 | +38.97% | 11/11 |
| limit reset 16 | 392.166 | 238.650 | +39.15% | 11/11 |
| bodyNested | 539.666 | 328.150 | +39.19% | 11/11 |
| policyNoVary | 140.084 | 84.800 | +39.46% | 11/11 |
| bodyCollectionPayload | 25,990.733 | 15,712.683 | +39.55% | 11/11 |
| methodUnsafe | 61.666 | 37.267 | +39.57% | 11/11 |
| bodyCollection | 25,893.083 | 15,643.083 | +39.59% | 11/11 |
| fieldPresent | 105.567 | 63.750 | +39.61% | 11/11 |
| bodyStreamPayload | 404.916 | 243.983 | +39.74% | 11/11 |
| bodyNestedPayload | 640.767 | 383.433 | +40.16% | 11/11 |
| responseProxyRevalidate | 91.783 | 54.500 | +40.62% | 11/11 |
| bodyArray | 231.184 | 136.983 | +40.75% | 10/11 |
| statusNamed | 105.350 | 62.400 | +40.77% | 11/11 |
| responseNoRevalidation | 89.633 | 52.933 | +40.94% | 11/11 |
| object-64-escaped | 404.183 | 237.883 | +41.14% | 11/11 |
| renderHeader | 353.700 | 207.834 | +41.24% | 11/11 |
| matchNumeric | 145.234 | 85.084 | +41.42% | 11/11 |
| bodyPayload | 335.250 | 196.067 | +41.52% | 11/11 |
| uriCheck_last | 3,250.250 | 1,898.550 | +41.59% | 11/11 |
| methodExact | 70.750 | 41.217 | +41.74% | 11/11 |
| jsonProxyRevalidate | 93.567 | 54.434 | +41.82% | 11/11 |
| routeEmptyDefault | 78.550 | 45.550 | +42.01% | 11/11 |
| statusBinary | 102.167 | 59.134 | +42.12% | 11/11 |
| scalar-256-escaped | 1,070.600 | 619.550 | +42.13% | 11/11 |
| routeFormatNull | 76.933 | 44.317 | +42.40% | 11/11 |
| uriCheck_encoded | 3,160.500 | 1,818.467 | +42.46% | 11/11 |
| serverBasic | 730.483 | 419.367 | +42.59% | 11/11 |
| uriCheck_middle | 3,279.033 | 1,873.884 | +42.85% | 11/11 |
| networkMissingProtocol | 138.667 | 78.967 | +43.05% | 11/11 |
| networkMissingIp | 152.983 | 87.050 | +43.10% | 11/11 |
| uriNewSigner | 3,114.533 | 1,763.883 | +43.37% | 11/11 |
| stackAlternating | 164.867 | 92.983 | +43.60% | 11/11 |
| networkLocal | 128.016 | 71.983 | +43.77% | 11/11 |
| responsePrepareJson | 4,818.900 | 2,701.434 | +43.94% | 11/11 |
| limit reset 64 | 1,320.600 | 740.083 | +43.96% | 11/11 |
| readerInheritedExact | 79.100 | 44.233 | +44.08% | 11/11 |
| networkProtocol | 152.750 | 85.317 | +44.15% | 11/11 |
| requestServer | 2,107.966 | 1,172.683 | +44.37% | 11/11 |
| statusEmpty | 96.517 | 53.600 | +44.47% | 11/11 |
| responseCustom | 95.733 | 53.050 | +44.59% | 11/11 |
| renderNewBody | 3,563.033 | 1,946.316 | +45.37% | 11/11 |
| long-toArray | 1,174.283 | 641.216 | +45.40% | 11/11 |
| preferredFreshAccept | 4,054.050 | 2,211.000 | +45.46% | 11/11 |
| methodFold | 80.150 | 43.584 | +45.62% | 11/11 |
| uriCheck_first | 3,001.566 | 1,625.983 | +45.83% | 11/11 |
| check | 3,717.100 | 2,006.534 | +46.02% | 11/11 |
| policySetNotModified | 1,782.200 | 960.900 | +46.08% | 11/11 |
| policyHasVary | 172.600 | 93.000 | +46.12% | 11/11 |
| readerPredicates | 190.266 | 102.484 | +46.14% | 11/11 |
| uriExactDeadline | 2,895.000 | 1,543.533 | +46.68% | 11/11 |
| policyVary | 374.717 | 199.067 | +46.88% | 11/11 |
| suffixAbsent | 74.233 | 39.234 | +47.15% | 11/11 |
| methodForbidden | 280.500 | 148.033 | +47.23% | 11/11 |
| sessionAlternating | 114.217 | 60.117 | +47.37% | 11/11 |
| matchAlternate | 294.050 | 154.634 | +47.41% | 11/11 |
| noCachePragma | 161.967 | 85.166 | +47.42% | 11/11 |
| long-getPayload | 1,208.483 | 633.150 | +47.61% | 11/11 |
| networkOff | 167.900 | 87.700 | +47.77% | 11/11 |
| methodOverride | 349.983 | 182.200 | +47.94% | 11/11 |
| suffixJson | 103.850 | 53.933 | +48.07% | 10/11 |
| scalar-256-ascii | 716.717 | 372.200 | +48.07% | 11/11 |
| object-64-latin | 281.233 | 146.016 | +48.08% | 11/11 |
| methodBinary | 79.533 | 41.234 | +48.16% | 11/11 |
| newScheme | 2,667.966 | 1,382.250 | +48.19% | 11/11 |
| responseStatus | 103.300 | 53.334 | +48.37% | 11/11 |
| networkHttps | 188.083 | 97.000 | +48.43% | 11/11 |
| methodPost | 251.217 | 129.484 | +48.46% | 11/11 |
| policyEtag | 179.283 | 92.050 | +48.66% | 11/11 |
| networkClients | 192.583 | 98.733 | +48.73% | 11/11 |
| replyContains | 147.283 | 75.500 | +48.74% | 11/11 |
| networkSecure | 168.617 | 85.567 | +49.25% | 11/11 |
| methodDifferent | 76.450 | 38.550 | +49.57% | 11/11 |
| renderListCookie | 792.383 | 398.967 | +49.65% | 11/11 |
| readerNamedPredicate | 85.133 | 42.734 | +49.80% | 11/11 |
| responseHeadersEtag | 1,263.284 | 632.000 | +49.97% | 11/11 |
| responseHeadersDate | 895.950 | 448.067 | +49.99% | 11/11 |
| map 1 | 125.983 | 62.634 | +50.28% | 11/11 |
| newProxyScheme | 1,992.784 | 989.866 | +50.33% | 11/11 |
| createMany | 8,631.533 | 4,284.917 | +50.36% | 11/11 |
| methodDispatch | 618.434 | 304.684 | +50.73% | 11/11 |
| inputNull | 84.300 | 41.384 | +50.91% | 11/11 |
| inputDefault | 90.216 | 44.233 | +50.97% | 11/11 |
| object-256-mixed | 422.716 | 205.817 | +51.31% | 11/11 |
| responseNewFields | 1,663.500 | 809.900 | +51.31% | 11/11 |
| policySessionCookie | 946.267 | 456.834 | +51.72% | 11/11 |
| matchSequence | 739.000 | 356.400 | +51.77% | 11/11 |
| newPlainUri | 4,493.817 | 2,166.050 | +51.80% | 11/11 |
| scalar-1024-latin | 1,072.917 | 512.050 | +52.27% | 11/11 |
| sessionAlternatingPresence | 121.867 | 57.883 | +52.50% | 11/11 |
| object-256-latin | 406.300 | 192.833 | +52.54% | 11/11 |
| networkHttp | 190.600 | 90.367 | +52.59% | 11/11 |
| replyAlternate | 310.916 | 147.283 | +52.63% | 11/11 |
| object-256-escaped | 904.667 | 427.583 | +52.74% | 11/11 |
| matchLate | 237.966 | 112.416 | +52.76% | 11/11 |
| object-64-ascii | 314.184 | 147.817 | +52.95% | 11/11 |
| responseHeadersExplicit | 2,209.116 | 1,037.050 | +53.06% | 11/11 |
| policySetMaxAge | 1,756.400 | 823.917 | +53.09% | 11/11 |
| replyGet | 150.684 | 70.634 | +53.12% | 11/11 |
| matchPair | 241.916 | 113.167 | +53.22% | 11/11 |
| policyNewConditional | 3,605.683 | 1,684.984 | +53.27% | 11/11 |
| newScriptBase | 3,518.966 | 1,643.333 | +53.30% | 11/11 |
| inputLeadingZero | 90.850 | 42.334 | +53.40% | 11/11 |
| statusWrite | 89.416 | 41.650 | +53.42% | 11/11 |
| inputNumeric | 90.150 | 41.984 | +53.43% | 11/11 |
| statusWriteRedirect | 89.700 | 41.650 | +53.57% | 11/11 |
| statusWriteJson | 89.617 | 41.450 | +53.75% | 11/11 |
| inputValue | 89.533 | 41.366 | +53.80% | 11/11 |
| replyDefault | 140.767 | 64.966 | +53.85% | 11/11 |
| policyAge | 187.933 | 86.700 | +53.87% | 11/11 |
| statusWriteStream | 90.183 | 41.600 | +53.87% | 11/11 |
| statusWriteChild | 90.417 | 41.467 | +54.14% | 11/11 |
| responseHeadersFields | 1,332.617 | 609.116 | +54.29% | 11/11 |
| policyRemoveImmutable | 1,621.117 | 739.567 | +54.38% | 11/11 |
| scalar-1024-mixed | 1,194.550 | 543.700 | +54.48% | 11/11 |
| inputBinary | 89.116 | 40.450 | +54.61% | 11/11 |
| noCacheEmpty | 152.917 | 69.217 | +54.74% | 11/11 |
| renderHeaders | 759.817 | 341.833 | +55.01% | 11/11 |
| preferredEmptyDefault | 125.900 | 55.967 | +55.55% | 11/11 |
| uriSign_many | 6,722.017 | 2,987.633 | +55.55% | 11/11 |
| scalar-1024-escaped | 3,149.550 | 1,398.200 | +55.61% | 11/11 |
| proxyClients | 799.750 | 353.184 | +55.84% | 11/11 |
| networkClient | 190.900 | 84.000 | +56.00% | 11/11 |
| sessionDeep | 118.183 | 51.950 | +56.04% | 11/11 |
| matchMixed | 343.350 | 150.917 | +56.05% | 11/11 |
| proxyClient | 811.817 | 355.700 | +56.18% | 11/11 |
| sessionMain | 117.783 | 51.583 | +56.20% | 11/11 |
| sessionNested | 118.850 | 51.716 | +56.49% | 11/11 |
| renderNewRepeated | 1,042.967 | 445.767 | +57.26% | 11/11 |
| matchMalformed | 894.133 | 382.034 | +57.27% | 11/11 |
| policySetPublic | 1,789.567 | 758.750 | +57.60% | 11/11 |
| preferredNewAccept | 1,857.233 | 785.400 | +57.71% | 11/11 |
| newScriptPath | 3,429.466 | 1,449.833 | +57.72% | 11/11 |
| policyNewJson | 7,465.250 | 3,155.917 | +57.73% | 11/11 |
| inputCast | 130.200 | 55.033 | +57.73% | 11/11 |
| override list sparse | 144.233 | 60.917 | +57.77% | 11/11 |
| languageNewEmpty | 2,043.933 | 859.183 | +57.96% | 11/11 |
| globalsHeaders | 6,847.000 | 2,859.500 | +58.24% | 11/11 |
| headerInitial | 592.733 | 246.933 | +58.34% | 11/11 |
| object-1024-escaped | 2,988.300 | 1,242.167 | +58.43% | 11/11 |
| matchPlain | 894.034 | 371.550 | +58.44% | 11/11 |
| expression context | 926.200 | 384.567 | +58.48% | 11/11 |
| replyPresent | 161.334 | 66.400 | +58.84% | 11/11 |
| policyConditionalHit | 2,365.866 | 970.467 | +58.98% | 11/11 |
| suffixParams | 135.150 | 55.316 | +59.07% | 11/11 |
| matchEncoded | 903.900 | 368.784 | +59.20% | 11/11 |
| serverHeaders | 517.334 | 211.000 | +59.21% | 11/11 |
| matchExpressions | 1,811.766 | 738.183 | +59.26% | 11/11 |
| serverMany | 2,184.017 | 885.633 | +59.45% | 11/11 |
| matchBinary | 901.650 | 365.367 | +59.48% | 11/11 |
| statusChanging | 175.216 | 70.950 | +59.51% | 11/11 |
| proxyHost | 1,009.134 | 407.634 | +59.61% | 11/11 |
| object-8192-escaped | 22,018.433 | 8,830.416 | +59.90% | 11/11 |
| preferredMissing | 125.184 | 50.100 | +59.98% | 11/11 |
| object-3968-escaped | 10,864.650 | 4,317.000 | +60.27% | 11/11 |
| scalar-3968-escaped | 10,928.650 | 4,333.100 | +60.35% | 11/11 |
| statusWriteAlternating | 492.850 | 194.817 | +60.47% | 11/11 |
| formatContentProblem | 619.933 | 244.983 | +60.48% | 11/11 |
| replyMissing | 157.550 | 62.150 | +60.55% | 11/11 |
| rotated | 5,671.017 | 2,231.650 | +60.65% | 11/11 |
| scalar-8192-escaped | 22,154.183 | 8,717.750 | +60.65% | 11/11 |
| responseHeadersRender | 1,060.250 | 417.116 | +60.66% | 11/11 |
| policyValidator | 194.584 | 75.633 | +61.13% | 11/11 |
| object-1024-latin | 913.566 | 350.684 | +61.61% | 11/11 |
| target varying age | 3,841.100 | 1,470.417 | +61.72% | 11/11 |
| proxyScheme | 802.984 | 306.466 | +61.83% | 11/11 |
| newScriptUri | 6,234.084 | 2,371.816 | +61.95% | 11/11 |
| renderNestedCookie | 797.850 | 303.200 | +62.00% | 11/11 |
| renderRepeated | 777.617 | 295.183 | +62.04% | 11/11 |
| proxySecure | 760.667 | 288.584 | +62.06% | 11/11 |
| responseCookieHeaders | 1,844.500 | 698.417 | +62.14% | 11/11 |
| formatContentMissing | 593.983 | 223.167 | +62.43% | 11/11 |
| policyDefaultHtml | 3,711.100 | 1,392.184 | +62.49% | 11/11 |
| statusRedirectOther | 188.566 | 70.517 | +62.60% | 11/11 |
| override list empty | 90.116 | 33.300 | +63.05% | 11/11 |
| responseLocation | 179.434 | 66.250 | +63.08% | 11/11 |
| proxyPort | 846.666 | 309.450 | +63.45% | 11/11 |
| host | 546.366 | 199.650 | +63.46% | 11/11 |
| newProxyClient | 2,962.100 | 1,080.967 | +63.51% | 11/11 |
| policyNewPrivate | 3,667.434 | 1,338.317 | +63.51% | 11/11 |
| safeNew | 5,818.067 | 2,117.433 | +63.61% | 11/11 |
| statusRedirectTarget | 182.450 | 65.583 | +64.05% | 11/11 |
| object-1024-mixed | 1,014.000 | 364.017 | +64.10% | 11/11 |
| formatNull | 429.450 | 153.033 | +64.37% | 10/11 |
| policyConditionalMiss | 922.916 | 325.000 | +64.79% | 11/11 |
| formatExchange | 1,002.367 | 351.450 | +64.94% | 10/11 |
| uriForScript | 1,409.033 | 493.217 | +65.00% | 11/11 |
| responseNewRender | 2,798.117 | 978.500 | +65.03% | 11/11 |
| inputString | 118.433 | 41.300 | +65.13% | 11/11 |
| renderBinary | 498.733 | 173.333 | +65.25% | 11/11 |
| uriSign_middle | 3,050.267 | 1,060.100 | +65.25% | 11/11 |
| map 2 | 248.433 | 86.250 | +65.28% | 11/11 |
| renderEmpty | 487.467 | 168.216 | +65.49% | 11/11 |
| scalar-3968-latin | 3,008.050 | 1,034.616 | +65.61% | 11/11 |
| object-3968-latin | 2,952.767 | 1,012.166 | +65.72% | 11/11 |
| wrong version | 5,595.533 | 1,916.483 | +65.75% | 11/11 |
| uriSign_encoded | 2,900.533 | 986.533 | +65.99% | 11/11 |
| override list default | 90.000 | 30.233 | +66.41% | 11/11 |
| uriSign_last | 3,110.366 | 1,038.200 | +66.62% | 11/11 |
| formatJsonApi | 484.534 | 160.984 | +66.78% | 11/11 |
| formatJson | 490.333 | 162.833 | +66.79% | 11/11 |
| formatLastAlias | 493.550 | 162.684 | +67.04% | 10/11 |
| object-8192-latin | 5,851.217 | 1,925.500 | +67.09% | 11/11 |
| policyPublic | 271.683 | 89.250 | +67.15% | 11/11 |
| target set | 3,593.483 | 1,176.883 | +67.25% | 11/11 |
| policyExpired | 305.083 | 98.283 | +67.78% | 11/11 |
| policyTtl | 307.850 | 97.016 | +68.49% | 11/11 |
| sign | 3,363.483 | 1,057.400 | +68.56% | 11/11 |
| target pair | 15,370.050 | 4,813.150 | +68.68% | 11/11 |
| target remove | 7,708.900 | 2,413.700 | +68.69% | 11/11 |
| sibling | 2,008.233 | 623.500 | +68.95% | 11/11 |
| uriPlain | 1,895.000 | 585.900 | +69.08% | 11/11 |
| scalar-8192-latin | 5,778.367 | 1,784.366 | +69.12% | 11/11 |
| headerMany | 4,257.516 | 1,314.150 | +69.13% | 11/11 |
| object-3968-mixed | 3,326.034 | 1,019.783 | +69.34% | 11/11 |
| relative | 442.617 | 135.383 | +69.41% | 11/11 |
| scalar-3968-mixed | 3,457.500 | 1,047.683 | +69.70% | 11/11 |
| uriSign_first | 2,617.983 | 793.100 | +69.71% | 11/11 |
| formatContentJson | 864.333 | 260.634 | +69.85% | 11/11 |
| newProxyHeader | 7,041.950 | 2,123.450 | +69.85% | 11/11 |
| uriLegacyRotation | 4,255.450 | 1,279.283 | +69.94% | 11/11 |
| formatUnknown | 531.933 | 159.000 | +70.11% | 10/11 |
| proxyHttpHost | 2,745.634 | 820.316 | +70.12% | 11/11 |
| networkMissingPort | 309.567 | 92.183 | +70.22% | 11/11 |
| object-256-ascii | 559.367 | 165.750 | +70.37% | 11/11 |
| responsePrepare | 4,264.084 | 1,259.484 | +70.46% | 11/11 |
| newProxyOrigin | 5,934.066 | 1,744.534 | +70.60% | 11/11 |
| object-8192-mixed | 6,654.550 | 1,953.200 | +70.65% | 11/11 |
| preferredParseAccept | 8,171.133 | 2,397.466 | +70.66% | 11/11 |
| responseCookie | 468.200 | 137.250 | +70.69% | 11/11 |
| networkCustomPort | 351.800 | 102.884 | +70.76% | 11/11 |
| uriScript | 2,594.766 | 756.616 | +70.84% | 11/11 |
| fallback-getPayload | 2,092.900 | 608.700 | +70.92% | 11/11 |
| fallback-toArray | 2,051.233 | 595.317 | +70.98% | 11/11 |
| policyNewShared | 3,590.900 | 1,040.817 | +71.02% | 11/11 |
| responseNoAge | 261.634 | 75.783 | +71.03% | 11/11 |
| uriInvalidSignature | 4,137.100 | 1,193.000 | +71.16% | 11/11 |
| override list one | 119.784 | 34.466 | +71.23% | 11/11 |
| renderEmptyCookie | 721.217 | 206.400 | +71.38% | 11/11 |
| formatSubtype | 640.767 | 182.817 | +71.47% | 11/11 |
| networkIpv6 | 361.200 | 103.000 | +71.48% | 11/11 |
| relativeParent | 376.050 | 107.033 | +71.54% | 11/11 |
| policyFresh | 324.217 | 92.167 | +71.57% | 11/11 |
| relativeOutside | 386.833 | 108.450 | +71.96% | 11/11 |
| proxyTrusted | 369.584 | 102.450 | +72.28% | 11/11 |
| policyNoTtl | 282.050 | 77.217 | +72.62% | 11/11 |
| formatBinary | 660.934 | 180.916 | +72.63% | 11/11 |
| scalar-8192-mixed | 6,698.650 | 1,789.367 | +73.29% | 11/11 |
| formatUnknownSuffix | 672.983 | 179.484 | +73.33% | 11/11 |
| map 4 | 484.650 | 127.283 | +73.74% | 11/11 |
| uriPort | 2,955.583 | 768.783 | +73.99% | 11/11 |
| uriForPath | 1,789.650 | 461.450 | +74.22% | 11/11 |
| responseCookieRender | 1,998.983 | 515.200 | +74.23% | 11/11 |
| policySetSharedMaxAge | 3,147.250 | 809.950 | +74.26% | 11/11 |
| policySetPrivate | 2,922.350 | 749.283 | +74.36% | 11/11 |
| uriEscaped | 3,428.083 | 875.117 | +74.47% | 11/11 |
| networkIpv6Host | 1,017.333 | 258.450 | +74.60% | 11/11 |
| networkServerPort | 384.433 | 96.500 | +74.90% | 11/11 |
| relativeColon | 439.316 | 108.950 | +75.20% | 11/11 |
| renderScalarCookies | 812.334 | 200.100 | +75.37% | 11/11 |
| scalar-1024-ascii | 1,761.967 | 433.450 | +75.40% | 11/11 |
| policyNoFresh | 311.284 | 75.800 | +75.65% | 11/11 |
| formatCanonical | 755.850 | 182.316 | +75.88% | 11/11 |
| formatExact | 760.467 | 183.050 | +75.93% | 11/11 |
| networkSpoof | 1,633.700 | 390.917 | +76.07% | 11/11 |
| override list reference | 159.216 | 37.667 | +76.34% | 11/11 |
| proxyForwarded | 3,708.233 | 870.884 | +76.51% | 11/11 |
| renderBody | 1,196.750 | 271.500 | +77.31% | 11/11 |
| formatSuffix | 833.317 | 188.866 | +77.34% | 11/11 |
| renderMixedCookies | 1,050.717 | 234.534 | +77.68% | 11/11 |
| proxyOrigin | 3,608.217 | 804.250 | +77.71% | 11/11 |
| policyNoValidator | 345.466 | 76.750 | +77.78% | 11/11 |
| networkPort | 524.350 | 116.050 | +77.87% | 11/11 |
| fragment | 2,104.750 | 464.917 | +77.91% | 11/11 |
| override list three | 171.300 | 37.834 | +77.91% | 11/11 |
| queryFlag | 518.150 | 114.150 | +77.97% | 11/11 |
| languageNewIana | 5,580.983 | 1,228.317 | +77.99% | 11/11 |
| map 8 | 959.817 | 203.816 | +78.77% | 11/11 |
| override list binary | 187.200 | 39.667 | +78.81% | 11/11 |
| querySingle | 708.200 | 148.584 | +79.02% | 11/11 |
| responseRenderJson | 1,193.834 | 249.616 | +79.09% | 11/11 |
| target quoted | 2,202.934 | 459.166 | +79.16% | 11/11 |
| preferredUnknown | 686.500 | 142.116 | +79.30% | 11/11 |
| responseRender | 1,219.467 | 251.567 | +79.37% | 11/11 |
| renderNewSorted | 10,018.950 | 2,057.950 | +79.46% | 11/11 |
| relativePeer | 381.000 | 78.083 | +79.51% | 11/11 |
| policySetOptions | 4,447.417 | 907.183 | +79.60% | 11/11 |
| networkCustomHost | 1,050.866 | 214.333 | +79.60% | 11/11 |
| newUntrusted | 3,731.084 | 755.650 | +79.75% | 11/11 |
| header split | 2,500.050 | 490.300 | +80.39% | 11/11 |
| languageNewList | 12,448.967 | 2,437.733 | +80.42% | 11/11 |
| policyNoValidatorMatch | 668.566 | 129.567 | +80.62% | 11/11 |
| map 16 | 1,969.950 | 377.433 | +80.84% | 11/11 |
| map 24 | 2,923.333 | 559.184 | +80.87% | 11/11 |
| map 32 | 3,985.367 | 751.066 | +81.15% | 11/11 |
| target alternate | 2,899.084 | 535.750 | +81.52% | 11/11 |
| map 48 | 5,911.067 | 1,090.317 | +81.55% | 11/11 |
| target get | 2,850.517 | 524.833 | +81.59% | 11/11 |
| target has | 2,837.900 | 522.084 | +81.60% | 11/11 |
| map 64 | 8,276.783 | 1,520.784 | +81.63% | 11/11 |
| languageNewDuplicate | 7,044.717 | 1,289.367 | +81.70% | 11/11 |
| target multiple | 2,874.833 | 517.517 | +82.00% | 11/11 |
| target all | 2,839.617 | 507.016 | +82.14% | 11/11 |
| 32 attributes | 2,957.933 | 525.333 | +82.24% | 11/11 |
| queryList | 1,608.000 | 285.150 | +82.27% | 11/11 |
| override list scalar | 234.700 | 41.183 | +82.45% | 11/11 |
| queryNormalize | 1,083.567 | 188.483 | +82.61% | 11/11 |
| object-1024-ascii | 1,572.666 | 260.867 | +83.41% | 11/11 |
| absolute | 1,748.217 | 289.333 | +83.45% | 11/11 |
| languageNewChoice | 16,077.283 | 2,594.900 | +83.86% | 11/11 |
| renderSorted | 6,446.467 | 1,022.966 | +84.13% | 11/11 |
| languageNewScript | 8,924.450 | 1,385.550 | +84.47% | 11/11 |
| querySorted | 1,073.267 | 165.817 | +84.55% | 11/11 |
| languageDefault | 951.717 | 146.700 | +84.59% | 11/11 |
| acceptCharsets | 4,963.850 | 747.617 | +84.94% | 11/11 |
| override list many | 1,140.333 | 158.933 | +86.06% | 11/11 |
| readerFirstAccess | 19,888.833 | 2,648.483 | +86.68% | 11/11 |
| networkOrigin | 1,366.867 | 180.734 | +86.78% | 11/11 |
| queryRepeat | 1,308.200 | 164.383 | +87.43% | 11/11 |
| proxyUntrusted | 3,405.567 | 426.950 | +87.46% | 11/11 |
| object-3968-ascii | 5,488.167 | 681.216 | +87.59% | 11/11 |
| newForwarded | 17,047.066 | 2,111.067 | +87.62% | 11/11 |
| scalar-3968-ascii | 5,554.100 | 684.200 | +87.68% | 11/11 |
| networkHttpHost | 1,156.216 | 141.234 | +87.78% | 11/11 |
| acceptValues | 6,937.717 | 845.417 | +87.81% | 11/11 |
| acceptEncodings | 7,011.800 | 825.467 | +88.23% | 11/11 |
| object-8192-ascii | 11,095.600 | 1,231.116 | +88.90% | 11/11 |
| acceptWildcard | 8,012.617 | 840.733 | +89.51% | 11/11 |
| scalar-8192-ascii | 11,030.350 | 1,104.117 | +89.99% | 11/11 |
| languageScriptRegion | 3,183.300 | 188.716 | +94.07% | 11/11 |
| languageScript | 3,534.400 | 199.633 | +94.35% | 11/11 |
| languageMatch | 3,458.466 | 178.817 | +94.83% | 11/11 |
| languageRegion | 3,531.800 | 181.450 | +94.86% | 11/11 |
| languageParent | 3,767.233 | 190.233 | +94.95% | 11/11 |
| languageFallback | 3,821.550 | 187.467 | +95.09% | 11/11 |

</details>

### routing

Routing · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/routing.json)

<details>
<summary>All 1102 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| scheme check hit | 34.697 | 35.315 | -1.78% | 6/11 |
| route chain 0 | 49.417 | 49.033 | +0.78% | 7/11 |
| absent chain 0 | 39.850 | 39.034 | +2.05% | 7/11 |
| query defaults regular empty | 997.667 | 974.050 | +2.37% | 9/11 |
| query defaults regular loose | 1,173.667 | 1,140.966 | +2.79% | 10/11 |
| authority regular blog | 865.833 | 839.317 | +3.06% | 7/11 |
| query defaults regular same | 1,162.383 | 1,125.350 | +3.19% | 10/11 |
| optional path regular mixed | 1,407.233 | 1,360.933 | +3.29% | 10/11 |
| authority regular no host | 684.617 | 659.117 | +3.72% | 11/11 |
| optional path regular provided | 1,061.983 | 1,017.917 | +4.15% | 9/11 |
| optional path regular changed | 1,741.583 | 1,667.667 | +4.24% | 10/11 |
| optional path regular empty | 747.934 | 715.600 | +4.32% | 10/11 |
| compile aliases 2 | 825.400 | 789.667 | +4.33% | 10/11 |
| scheme check http | 36.058 | 34.470 | +4.40% | 10/11 |
| optional path regular context | 1,044.317 | 995.200 | +4.70% | 11/11 |
| parameters regular default | 1,150.850 | 1,093.517 | +4.98% | 10/11 |
| host inline | 724.133 | 688.017 | +4.99% | 11/11 |
| capture null | 54.084 | 51.283 | +5.18% | 9/11 |
| parameters regular partial | 1,142.100 | 1,081.267 | +5.33% | 10/11 |
| capture replace | 79.100 | 74.884 | +5.33% | 11/11 |
| optional path regular partial | 1,196.600 | 1,129.067 | +5.64% | 11/11 |
| optional path regular important | 1,002.750 | 945.550 | +5.70% | 11/11 |
| optional path compiled mixed | 1,306.000 | 1,231.100 | +5.74% | 11/11 |
| parameters regular override | 1,015.250 | 956.850 | +5.75% | 11/11 |
| path inline | 743.733 | 697.917 | +6.16% | 10/11 |
| static prefix optional | 1,650.417 | 1,547.650 | +6.23% | 11/11 |
| emitted path regular letters | 1,001.033 | 938.416 | +6.26% | 10/11 |
| compiled pattern required | 1,654.233 | 1,549.267 | +6.35% | 11/11 |
| static prefix literal | 835.817 | 781.934 | +6.45% | 11/11 |
| capture empty | 41.850 | 39.150 | +6.45% | 10/11 |
| authority regular plain | 685.333 | 639.867 | +6.63% | 10/11 |
| generated path regular plain | 991.617 | 925.083 | +6.71% | 11/11 |
| localized regular base 1 | 678.266 | 632.017 | +6.82% | 11/11 |
| optional path compiled partial | 1,088.533 | 1,012.450 | +6.99% | 11/11 |
| emitted path regular slash | 1,093.000 | 1,016.100 | +7.04% | 11/11 |
| scheme check empty | 32.535 | 30.245 | +7.04% | 11/11 |
| parameters regular one | 1,033.000 | 958.716 | +7.19% | 11/11 |
| static prefix variable | 1,636.183 | 1,517.783 | +7.24% | 11/11 |
| emitted path regular number | 1,011.933 | 938.050 | +7.30% | 11/11 |
| match requirements trace host | 1,282.133 | 1,187.833 | +7.35% | 11/11 |
| host trace host static 0 | 1,256.634 | 1,163.450 | +7.42% | 11/11 |
| query defaults compiled loose | 1,072.950 | 992.333 | +7.51% | 11/11 |
| text quote boundary | 930.967 | 860.766 | +7.54% | 11/11 |
| optional path compiled changed | 1,656.384 | 1,530.667 | +7.59% | 11/11 |
| add defaults empty | 33.766 | 31.183 | +7.65% | 10/11 |
| prefix trace 1024 | 270,927.000 | 249,916.750 | +7.75% | 9/11 |
| emitted path regular string | 982.967 | 906.133 | +7.82% | 11/11 |
| optional context regular explicit | 1,115.267 | 1,027.550 | +7.87% | 11/11 |
| emitted path regular dot | 1,122.583 | 1,034.200 | +7.87% | 11/11 |
| scheme check wide | 51.975 | 47.833 | +7.97% | 11/11 |
| authority regular no scheme | 729.750 | 671.267 | +8.01% | 11/11 |
| optional path regular required | 1,182.584 | 1,087.800 | +8.01% | 11/11 |
| require caret | 146.200 | 134.450 | +8.04% | 10/11 |
| localized regular base 512 | 687.766 | 632.334 | +8.06% | 11/11 |
| emitted path regular slug | 996.900 | 916.100 | +8.11% | 11/11 |
| localized regular base 16 | 691.050 | 634.800 | +8.14% | 11/11 |
| optional path compiled provided | 967.850 | 888.617 | +8.19% | 11/11 |
| emitted path regular optional | 1,144.933 | 1,050.850 | +8.22% | 11/11 |
| parameters regular fixed | 676.867 | 620.883 | +8.27% | 11/11 |
| query defaults compiled same | 1,057.284 | 969.267 | +8.32% | 11/11 |
| optional path compiled context | 930.034 | 852.534 | +8.33% | 11/11 |
| add options empty | 31.550 | 28.917 | +8.35% | 11/11 |
| require dollar | 145.966 | 133.717 | +8.39% | 11/11 |
| query defaults compiled empty | 911.934 | 835.183 | +8.42% | 11/11 |
| parameters compiled partial | 1,024.117 | 937.750 | +8.43% | 11/11 |
| static prefix important | 1,638.283 | 1,499.233 | +8.49% | 9/11 |
| optional path regular inner | 1,336.250 | 1,222.250 | +8.53% | 11/11 |
| parameters regular two | 1,268.100 | 1,159.317 | +8.58% | 11/11 |
| parameters regular four | 1,679.083 | 1,534.750 | +8.60% | 11/11 |
| prefix trace 256 | 64,721.474 | 59,142.526 | +8.62% | 10/11 |
| match page | 979.317 | 894.167 | +8.69% | 10/11 |
| parameters regular context | 987.267 | 900.733 | +8.76% | 11/11 |
| compiled pattern bytes | 762.133 | 694.584 | +8.86% | 11/11 |
| optional path regular root | 719.550 | 655.600 | +8.89% | 11/11 |
| host trace mixed static 32 | 19,690.000 | 17,928.333 | +8.95% | 11/11 |
| optional context regular changed | 1,105.450 | 1,006.466 | +8.95% | 11/11 |
| host trace vars static 0 | 1,410.200 | 1,283.667 | +8.97% | 11/11 |
| parameters regular reverse | 1,298.833 | 1,181.734 | +9.02% | 11/11 |
| optional context regular important override | 1,056.700 | 960.417 | +9.11% | 11/11 |
| authority regular http | 758.150 | 688.467 | +9.19% | 11/11 |
| compiled pattern important | 1,581.767 | 1,436.150 | +9.21% | 11/11 |
| authority regular custom | 739.466 | 671.200 | +9.23% | 11/11 |
| capture groups path number | 1,813.333 | 1,644.517 | +9.31% | 11/11 |
| match requirements regular host | 1,146.216 | 1,039.467 | +9.31% | 11/11 |
| authority regular network | 746.883 | 677.134 | +9.34% | 11/11 |
| emitted path regular suffix | 1,370.784 | 1,242.100 | +9.39% | 11/11 |
| parameters regular host | 1,386.833 | 1,255.733 | +9.45% | 10/11 |
| cycle 2 | 634.600 | 574.400 | +9.49% | 11/11 |
| compiled pattern symbols | 859.566 | 777.933 | +9.50% | 11/11 |
| expression trace wide | 2,884.983 | 2,610.384 | +9.52% | 11/11 |
| static prefix slash | 1,788.666 | 1,617.750 | +9.56% | 11/11 |
| parameters regular locale | 1,403.900 | 1,269.716 | +9.56% | 11/11 |
| parameters regular eight | 2,659.550 | 2,404.733 | +9.58% | 11/11 |
| optional context regular important | 1,054.067 | 952.933 | +9.59% | 11/11 |
| scheme trace https 0 | 1,358.900 | 1,227.150 | +9.70% | 11/11 |
| query defaults regular explicit | 1,529.567 | 1,380.300 | +9.76% | 11/11 |
| compiled pattern optional | 1,611.000 | 1,453.616 | +9.77% | 11/11 |
| parameters compiled override | 899.450 | 810.433 | +9.90% | 11/11 |
| scheme trace wss 0 | 1,362.333 | 1,225.050 | +10.08% | 11/11 |
| generated path regular static | 673.650 | 605.650 | +10.09% | 11/11 |
| parameters regular nine | 2,917.317 | 2,622.817 | +10.09% | 11/11 |
| capture numbers | 54.717 | 49.150 | +10.17% | 11/11 |
| capture groups path plain | 1,979.684 | 1,777.667 | +10.20% | 11/11 |
| scheme trace http 0 | 1,349.550 | 1,211.467 | +10.23% | 11/11 |
| host match host static 0 | 1,137.283 | 1,020.400 | +10.28% | 11/11 |
| emitted path regular lookaround | 1,036.917 | 929.917 | +10.32% | 11/11 |
| optional path regular prefix | 1,241.150 | 1,111.850 | +10.42% | 11/11 |
| emitted path compiled optional | 1,007.767 | 900.784 | +10.62% | 11/11 |
| emitted path regular host | 1,360.383 | 1,215.633 | +10.64% | 11/11 |
| compiled method static GET 0 | 267.600 | 239.084 | +10.66% | 11/11 |
| expression match wide | 2,708.917 | 2,420.217 | +10.66% | 11/11 |
| host trace mixed static 0 | 1,397.966 | 1,248.500 | +10.69% | 11/11 |
| authority regular https | 759.500 | 678.133 | +10.71% | 10/11 |
| default pattern path last | 1,787.800 | 1,596.000 | +10.73% | 11/11 |
| text quote short | 1,045.484 | 933.233 | +10.74% | 11/11 |
| capture groups path escaped | 1,880.650 | 1,677.550 | +10.80% | 11/11 |
| schemes keys | 162.767 | 145.117 | +10.84% | 11/11 |
| parameters compiled eight | 2,571.600 | 2,292.366 | +10.86% | 11/11 |
| compiled pattern literal | 882.267 | 786.300 | +10.88% | 11/11 |
| authority regular ipv6 | 1,144.566 | 1,019.917 | +10.89% | 11/11 |
| parameters compiled default | 1,046.583 | 932.433 | +10.91% | 11/11 |
| new inline | 1,214.500 | 1,081.934 | +10.92% | 11/11 |
| optional path compiled important | 902.467 | 803.650 | +10.95% | 11/11 |
| authority compiled blog | 774.050 | 688.650 | +11.03% | 11/11 |
| host trace host dynamic 0 | 1,412.150 | 1,256.150 | +11.05% | 11/11 |
| static prefix unicode | 1,858.917 | 1,652.950 | +11.08% | 11/11 |
| compiled method static PROPFIND 0 | 260.600 | 231.633 | +11.12% | 11/11 |
| localized regular missing 512 | 783.633 | 696.150 | +11.16% | 11/11 |
| compiled pattern domain | 1,489.750 | 1,323.300 | +11.17% | 11/11 |
| host match mixed static 0 | 1,257.550 | 1,115.850 | +11.27% | 11/11 |
| static prefix dash | 1,834.333 | 1,627.467 | +11.28% | 11/11 |
| capture groups host escaped | 2,353.634 | 2,087.866 | +11.29% | 11/11 |
| query defaults regular mixed | 1,494.250 | 1,325.433 | +11.30% | 11/11 |
| localized regular missing 16 | 782.433 | 693.616 | +11.35% | 11/11 |
| prefix trace 64 | 17,348.282 | 15,370.192 | +11.40% | 10/11 |
| host compiled host dynamic 32 | 633.500 | 560.967 | +11.45% | 11/11 |
| import aliases hide 1 | 522.267 | 462.434 | +11.46% | 11/11 |
| emitted path compiled letters | 905.267 | 801.384 | +11.48% | 11/11 |
| emitted path compiled dot | 1,017.650 | 900.350 | +11.53% | 11/11 |
| emitted path compiled slash | 992.866 | 878.150 | +11.55% | 11/11 |
| host trace vars static 32 | 19,408.880 | 17,155.560 | +11.61% | 11/11 |
| methods bytes 33 | 115.933 | 102.466 | +11.62% | 10/11 |
| host trace vars dynamic 32 | 20,759.453 | 18,346.120 | +11.63% | 11/11 |
| schemes bytes 33 | 114.684 | 101.334 | +11.64% | 11/11 |
| import overlap 1 | 396.216 | 349.933 | +11.68% | 11/11 |
| parameters compiled locale | 1,277.200 | 1,127.900 | +11.69% | 11/11 |
| localized regular exact 1 | 792.667 | 698.400 | +11.89% | 11/11 |
| static prefix adjacent | 1,820.916 | 1,603.933 | +11.92% | 11/11 |
| optional path regular index | 707.350 | 622.967 | +11.93% | 11/11 |
| static prefix binary | 1,885.500 | 1,660.300 | +11.94% | 11/11 |
| parameters compiled four | 1,557.600 | 1,371.433 | +11.95% | 11/11 |
| host trace vars static 8 | 5,991.274 | 5,273.614 | +11.98% | 11/11 |
| scheme match https 0 | 1,203.083 | 1,058.900 | +11.98% | 11/11 |
| default pattern host last | 2,120.967 | 1,866.700 | +11.99% | 11/11 |
| capture groups path angle | 2,008.150 | 1,766.966 | +12.01% | 10/11 |
| parameters compiled one | 925.367 | 814.183 | +12.02% | 11/11 |
| host trace vars dynamic 0 | 1,504.250 | 1,322.783 | +12.06% | 11/11 |
| emitted path regular several | 1,865.250 | 1,640.134 | +12.07% | 11/11 |
| host trace host static 8 | 5,859.357 | 5,151.321 | +12.08% | 11/11 |
| emitted path compiled string | 884.400 | 776.834 | +12.16% | 11/11 |
| scheme match http 0 | 1,212.250 | 1,064.500 | +12.19% | 11/11 |
| host trace mixed dynamic 8 | 6,330.477 | 5,555.054 | +12.25% | 11/11 |
| static prefix space | 1,817.150 | 1,594.350 | +12.26% | 11/11 |
| methods lower | 136.283 | 119.567 | +12.27% | 11/11 |
| optional path compiled empty | 666.050 | 584.116 | +12.30% | 11/11 |
| emitted path compiled number | 920.717 | 807.333 | +12.31% | 11/11 |
| optional context compiled changed | 1,003.666 | 879.317 | +12.39% | 11/11 |
| optional context compiled explicit | 1,009.117 | 884.034 | +12.40% | 11/11 |
| localized regular missing 1 | 790.267 | 692.083 | +12.42% | 11/11 |
| optional path regular two | 890.700 | 779.950 | +12.43% | 11/11 |
| optional path regular equal | 807.733 | 707.083 | +12.46% | 11/11 |
| compiled method dynamic PROPFIND 0 | 499.050 | 436.700 | +12.49% | 11/11 |
| host trace mixed static 8 | 5,984.505 | 5,235.560 | +12.51% | 11/11 |
| import aliases overlap 1 | 392.866 | 343.650 | +12.53% | 11/11 |
| authority compiled no host | 599.000 | 523.917 | +12.53% | 11/11 |
| replace default string | 63.583 | 55.583 | +12.58% | 11/11 |
| host trace host static 32 | 19,422.227 | 16,975.000 | +12.60% | 11/11 |
| optional path compiled required | 1,089.733 | 951.283 | +12.70% | 11/11 |
| capture groups host plain | 2,488.017 | 2,171.567 | +12.72% | 11/11 |
| emitted path compiled slug | 898.817 | 783.950 | +12.78% | 11/11 |
| authority regular tenant | 1,128.333 | 983.817 | +12.81% | 11/11 |
| host match vars static 0 | 1,257.500 | 1,096.283 | +12.82% | 11/11 |
| replace default flag | 63.683 | 55.500 | +12.85% | 9/11 |
| schemes bytes 63 | 119.883 | 104.467 | +12.86% | 11/11 |
| query defaults regular nested | 1,509.566 | 1,315.383 | +12.86% | 11/11 |
| optional path regular several | 1,353.500 | 1,179.384 | +12.86% | 11/11 |
| localized regular exact 16 | 797.400 | 694.784 | +12.87% | 11/11 |
| methods keys | 158.650 | 138.216 | +12.88% | 11/11 |
| optional path compiled inner | 1,256.550 | 1,094.483 | +12.90% | 11/11 |
| compiled method static POST 0 | 261.983 | 227.950 | +12.99% | 11/11 |
| require wide | 155.334 | 135.116 | +13.02% | 11/11 |
| query defaults regular fragment | 1,601.133 | 1,392.400 | +13.04% | 11/11 |
| host trace mixed dynamic 32 | 21,001.667 | 18,255.560 | +13.08% | 11/11 |
| parameters compiled reverse | 1,204.267 | 1,046.800 | +13.08% | 10/11 |
| cycle 4 | 859.934 | 747.200 | +13.11% | 11/11 |
| host trace mixed dynamic 0 | 1,508.350 | 1,310.550 | +13.11% | 11/11 |
| compiled pattern unicode | 1,918.800 | 1,665.884 | +13.18% | 11/11 |
| host trace vars dynamic 8 | 6,398.314 | 5,554.751 | +13.18% | 11/11 |
| encoding regular binary query | 1,144.817 | 993.616 | +13.21% | 11/11 |
| host trace host dynamic 8 | 6,307.007 | 5,473.827 | +13.21% | 11/11 |
| schemes bytes 257 | 122.883 | 106.634 | +13.22% | 11/11 |
| methods bytes 256 | 123.000 | 106.667 | +13.28% | 11/11 |
| localized regular fallback 512 | 880.700 | 763.566 | +13.30% | 11/11 |
| compiled scheme static custom 0 | 284.683 | 246.683 | +13.35% | 11/11 |
| add options single | 48.517 | 42.034 | +13.36% | 11/11 |
| methods bytes 63 | 120.466 | 104.367 | +13.36% | 11/11 |
| static prefix dot | 1,890.550 | 1,637.766 | +13.37% | 11/11 |
| compiled method dynamic GET 0 | 512.050 | 443.517 | +13.38% | 11/11 |
| capture groups host number | 2,364.816 | 2,047.300 | +13.43% | 11/11 |
| host trace host dynamic 32 | 20,881.107 | 18,077.213 | +13.43% | 11/11 |
| replace 1 | 331.633 | 287.033 | +13.45% | 11/11 |
| localized regular regional 512 | 783.033 | 677.450 | +13.48% | 11/11 |
| require binary | 153.066 | 132.417 | +13.49% | 11/11 |
| optional path regular string | 810.583 | 701.117 | +13.50% | 11/11 |
| query defaults compiled explicit | 1,424.516 | 1,230.616 | +13.61% | 11/11 |
| schemes list | 137.133 | 118.467 | +13.61% | 11/11 |
| parameters compiled context | 882.467 | 761.933 | +13.66% | 11/11 |
| localized regular fallback 16 | 898.250 | 775.466 | +13.67% | 11/11 |
| compiled method dynamic HEAD 0 | 515.767 | 445.216 | +13.68% | 11/11 |
| import disjoint 1 | 396.566 | 342.000 | +13.76% | 11/11 |
| host compiled host dynamic 8 | 582.700 | 502.466 | +13.77% | 11/11 |
| parameters compiled nine | 2,849.484 | 2,456.717 | +13.78% | 11/11 |
| generated path compiled plain | 901.134 | 776.834 | +13.79% | 11/11 |
| schemes mixed | 177.484 | 153.000 | +13.79% | 11/11 |
| compiled method dynamic POST 0 | 509.083 | 438.850 | +13.80% | 11/11 |
| match requirements trace host rejections | 5,181.183 | 4,465.883 | +13.81% | 11/11 |
| schemes bytes 255 | 127.150 | 109.584 | +13.82% | 11/11 |
| methods bytes 257 | 123.533 | 106.434 | +13.84% | 11/11 |
| authority regular network port | 811.583 | 699.083 | +13.86% | 11/11 |
| replace option flag | 60.417 | 52.000 | +13.93% | 11/11 |
| parameters compiled host | 1,294.116 | 1,113.817 | +13.93% | 11/11 |
| query defaults compiled mixed | 1,370.433 | 1,179.433 | +13.94% | 11/11 |
| replace option list | 59.333 | 51.050 | +13.96% | 10/11 |
| host match vars static 8 | 4,400.570 | 3,785.801 | +13.97% | 11/11 |
| scheme trace wss 1 | 2,425.134 | 2,086.167 | +13.98% | 11/11 |
| emitted path compiled suffix | 1,256.083 | 1,080.350 | +13.99% | 11/11 |
| schemes bytes 64 | 117.216 | 100.734 | +14.06% | 11/11 |
| replace default integer | 64.416 | 55.350 | +14.07% | 11/11 |
| schemes bytes 256 | 122.117 | 104.867 | +14.13% | 11/11 |
| localized compiled other 16 | 673.550 | 578.383 | +14.13% | 11/11 |
| scheme match wss 0 | 1,218.516 | 1,044.550 | +14.28% | 11/11 |
| static prefix default | 1,895.650 | 1,624.950 | +14.28% | 11/11 |
| require both | 156.117 | 133.767 | +14.32% | 9/11 |
| optional path regular custom | 805.583 | 689.900 | +14.36% | 11/11 |
| localized regular regional 1 | 799.067 | 684.083 | +14.39% | 11/11 |
| methods bytes 64 | 117.400 | 100.467 | +14.42% | 11/11 |
| add requirements empty | 33.800 | 28.917 | +14.45% | 11/11 |
| optional path compiled prefix | 1,137.800 | 972.283 | +14.55% | 11/11 |
| host match vars dynamic 0 | 1,339.050 | 1,143.866 | +14.58% | 11/11 |
| parameters compiled two | 1,178.833 | 1,006.533 | +14.62% | 11/11 |
| host compiled plain static 0 | 261.366 | 223.150 | +14.62% | 11/11 |
| capture groups path quote | 2,097.066 | 1,790.150 | +14.64% | 11/11 |
| localized regular regional 16 | 799.550 | 682.483 | +14.64% | 11/11 |
| emitted path regular utf8 | 1,166.016 | 994.933 | +14.67% | 11/11 |
| import aliases disjoint 1 | 390.567 | 333.033 | +14.73% | 11/11 |
| encoding regular binary fragment | 1,116.267 | 951.633 | +14.75% | 11/11 |
| iterate 1 | 250.066 | 213.150 | +14.76% | 11/11 |
| compiled scheme dynamic https 0 | 533.834 | 455.017 | +14.76% | 11/11 |
| capture groups path named | 2,057.867 | 1,753.500 | +14.79% | 11/11 |
| localized regular exact 512 | 800.483 | 681.634 | +14.85% | 11/11 |
| optional context regular root | 792.617 | 674.934 | +14.85% | 11/11 |
| optional path regular one | 808.283 | 687.833 | +14.90% | 11/11 |
| compiled pattern alternate | 2,871.617 | 2,443.667 | +14.90% | 11/11 |
| host match mixed static 8 | 4,412.755 | 3,755.112 | +14.90% | 11/11 |
| compiled method static HEAD 0 | 269.333 | 229.184 | +14.91% | 10/11 |
| localized regular multi 512 | 906.817 | 771.067 | +14.97% | 11/11 |
| compiled pattern leading | 2,775.617 | 2,359.450 | +14.99% | 11/11 |
| optional context compiled important override | 955.783 | 812.216 | +15.02% | 11/11 |
| query defaults regular disjoint | 1,511.617 | 1,284.417 | +15.03% | 11/11 |
| replace default mixed | 64.400 | 54.717 | +15.04% | 11/11 |
| cache export flag | 69.200 | 58.784 | +15.05% | 11/11 |
| optional path regular extra keys | 1,402.233 | 1,191.083 | +15.06% | 11/11 |
| compiled pattern trailing | 1,827.217 | 1,551.450 | +15.09% | 11/11 |
| trace root | 1,083.866 | 919.967 | +15.12% | 11/11 |
| host match mixed dynamic 0 | 1,352.983 | 1,148.333 | +15.13% | 11/11 |
| host compiled host dynamic 0 | 571.200 | 484.650 | +15.15% | 11/11 |
| scheme trace http 1 | 2,460.066 | 2,086.834 | +15.17% | 11/11 |
| replace option mixed | 61.066 | 51.800 | +15.17% | 10/11 |
| capture groups host angle | 2,528.017 | 2,144.300 | +15.18% | 11/11 |
| compiled scheme static http 0 | 295.783 | 250.850 | +15.19% | 11/11 |
| text quote punctuation | 2,111.444 | 1,790.115 | +15.22% | 11/11 |
| replace option string | 61.316 | 51.983 | +15.22% | 11/11 |
| host match host dynamic 0 | 1,270.550 | 1,076.750 | +15.25% | 11/11 |
| scheme trace https 1 | 2,465.166 | 2,088.633 | +15.27% | 11/11 |
| methods mixed | 173.416 | 146.917 | +15.28% | 11/11 |
| capture groups host quote | 2,562.350 | 2,170.684 | +15.29% | 11/11 |
| authority compiled custom | 643.400 | 544.550 | +15.36% | 11/11 |
| scheme trace wss 32 | 37,659.453 | 31,870.000 | +15.37% | 11/11 |
| default pattern host adjacent | 2,972.516 | 2,515.317 | +15.38% | 11/11 |
| localized compiled multi 512 | 815.484 | 689.667 | +15.43% | 11/11 |
| localized regular fallback 1 | 901.884 | 762.717 | +15.43% | 11/11 |
| methods bytes 200 | 122.934 | 103.933 | +15.46% | 11/11 |
| emitted path compiled lookaround | 945.283 | 798.733 | +15.50% | 11/11 |
| compiled scheme dynamic custom 0 | 538.883 | 455.100 | +15.55% | 11/11 |
| scheme trace https 8 | 9,932.614 | 8,386.881 | +15.56% | 11/11 |
| localized regular parent 512 | 900.617 | 760.334 | +15.58% | 11/11 |
| localized regular parent 16 | 903.067 | 762.300 | +15.59% | 11/11 |
| scheme trace http 8 | 10,041.819 | 8,475.029 | +15.60% | 11/11 |
| host match host dynamic 8 | 4,706.227 | 3,971.718 | +15.61% | 11/11 |
| host match mixed static 32 | 13,742.227 | 11,593.333 | +15.64% | 11/11 |
| capture groups host named | 2,546.166 | 2,147.734 | +15.65% | 11/11 |
| default pattern path adjacent | 2,662.317 | 2,245.700 | +15.65% | 11/11 |
| match item | 1,400.416 | 1,180.933 | +15.67% | 11/11 |
| localized regular parent 1 | 902.784 | 761.050 | +15.70% | 11/11 |
| compiled pattern both | 3,653.833 | 3,076.983 | +15.79% | 11/11 |
| authority regular port | 822.034 | 692.117 | +15.80% | 10/11 |
| authority regular secure | 807.850 | 680.066 | +15.82% | 11/11 |
| scheme trace https 32 | 37,640.547 | 31,684.453 | +15.82% | 11/11 |
| localized compiled exact 1 | 744.116 | 626.367 | +15.82% | 11/11 |
| import aliases restore 1 | 524.700 | 441.667 | +15.82% | 11/11 |
| localized compiled alias parent 512 | 803.217 | 675.917 | +15.85% | 11/11 |
| localized regular multi 1 | 903.200 | 759.416 | +15.92% | 11/11 |
| optional context compiled important | 960.016 | 806.617 | +15.98% | 11/11 |
| localized compiled parent 512 | 810.883 | 681.300 | +15.98% | 11/11 |
| schemes binary | 129.183 | 108.533 | +15.99% | 11/11 |
| scheme match https 1 | 2,056.567 | 1,726.866 | +16.03% | 11/11 |
| encoding regular unicode fragment | 1,136.000 | 953.750 | +16.04% | 11/11 |
| generated path regular reserved | 1,298.684 | 1,090.166 | +16.06% | 11/11 |
| match requirements trace tenant | 1,543.750 | 1,295.533 | +16.08% | 11/11 |
| matcher entry nested | 248.134 | 208.233 | +16.08% | 11/11 |
| authority compiled plain | 592.867 | 497.500 | +16.09% | 11/11 |
| optional path regular encoded | 1,393.767 | 1,169.016 | +16.13% | 11/11 |
| compiled scheme static https 0 | 288.383 | 241.567 | +16.23% | 11/11 |
| encoding regular binary both | 1,407.733 | 1,178.750 | +16.27% | 11/11 |
| authority compiled network | 654.400 | 547.850 | +16.28% | 11/11 |
| host match host static 32 | 13,725.560 | 11,490.560 | +16.28% | 11/11 |
| authority regular required | 842.267 | 705.050 | +16.29% | 11/11 |
| compiled scheme dynamic http 0 | 549.117 | 459.633 | +16.30% | 11/11 |
| host match mixed dynamic 32 | 15,146.120 | 12,677.227 | +16.30% | 11/11 |
| localized regular multi 16 | 905.666 | 758.034 | +16.30% | 11/11 |
| localized compiled other 1 | 676.500 | 566.167 | +16.31% | 11/11 |
| emitted path regular spaces | 1,182.233 | 989.000 | +16.34% | 11/11 |
| replace default list | 64.533 | 53.967 | +16.37% | 11/11 |
| emitted path compiled host | 1,284.000 | 1,073.716 | +16.38% | 11/11 |
| host match mixed dynamic 8 | 4,811.823 | 4,023.466 | +16.38% | 11/11 |
| schemes wide | 121.684 | 101.734 | +16.39% | 11/11 |
| expression trace 32 | 1,518.783 | 1,268.100 | +16.51% | 11/11 |
| match requirements trace root | 1,095.517 | 914.117 | +16.56% | 11/11 |
| cache export integer | 78.783 | 65.734 | +16.56% | 11/11 |
| scheme trace wss 8 | 10,128.610 | 8,449.458 | +16.58% | 11/11 |
| static prefix long | 3,837.667 | 3,201.284 | +16.58% | 11/11 |
| host match host static 8 | 4,387.032 | 3,659.448 | +16.58% | 11/11 |
| emitted path compiled several | 1,779.067 | 1,483.700 | +16.60% | 11/11 |
| localized regular other 1 | 866.400 | 722.500 | +16.61% | 11/11 |
| host compiled plain dynamic 0 | 499.500 | 416.283 | +16.66% | 11/11 |
| scheme check case | 43.052 | 35.867 | +16.69% | 11/11 |
| prefix trace 8 | 3,362.734 | 2,801.266 | +16.70% | 11/11 |
| require inner | 149.866 | 124.783 | +16.74% | 11/11 |
| methods bytes 255 | 130.717 | 108.817 | +16.75% | 11/11 |
| host match vars static 32 | 13,739.440 | 11,432.213 | +16.79% | 11/11 |
| methods empty | 83.233 | 69.233 | +16.82% | 11/11 |
| localized compiled exact 16 | 742.150 | 617.150 | +16.84% | 11/11 |
| authority compiled no scheme | 630.200 | 524.016 | +16.85% | 11/11 |
| localized compiled alias 512 | 730.517 | 607.383 | +16.86% | 11/11 |
| host match vars dynamic 8 | 4,861.614 | 4,042.119 | +16.86% | 11/11 |
| match requirements trace slash | 1,201.500 | 998.667 | +16.88% | 11/11 |
| parameters compiled fixed | 588.767 | 489.367 | +16.88% | 11/11 |
| host compiled mixed dynamic 32 | 766.167 | 636.550 | +16.92% | 11/11 |
| schemes bytes 200 | 123.017 | 102.150 | +16.96% | 11/11 |
| scheme trace http 32 | 37,770.560 | 31,363.333 | +16.96% | 11/11 |
| expression trace 64 | 1,552.850 | 1,289.250 | +16.98% | 11/11 |
| capture binary | 102.366 | 84.984 | +16.98% | 11/11 |
| host match host dynamic 32 | 14,926.107 | 12,390.547 | +16.99% | 11/11 |
| localized compiled fallback 16 | 738.233 | 612.733 | +17.00% | 11/11 |
| add defaults single | 51.333 | 42.600 | +17.01% | 10/11 |
| matcher entry both | 229.917 | 190.750 | +17.04% | 11/11 |
| schemes bytes 1024 | 143.558 | 119.048 | +17.07% | 11/11 |
| query defaults compiled nested | 1,437.184 | 1,191.400 | +17.10% | 11/11 |
| host trace plain static 0 | 1,137.583 | 942.950 | +17.11% | 11/11 |
| generated path regular bytes | 1,170.267 | 969.966 | +17.12% | 11/11 |
| host match vars dynamic 32 | 15,028.880 | 12,451.120 | +17.15% | 11/11 |
| trace directory | 1,187.566 | 982.900 | +17.23% | 11/11 |
| default pattern host dot | 2,429.250 | 2,008.750 | +17.31% | 11/11 |
| optional context regular cast | 876.516 | 724.584 | +17.33% | 11/11 |
| scheme match wss 1 | 2,083.500 | 1,721.767 | +17.36% | 11/11 |
| trace end | 1,487.134 | 1,228.900 | +17.36% | 11/11 |
| methods wide | 122.917 | 101.566 | +17.37% | 11/11 |
| localized compiled other 512 | 682.733 | 564.067 | +17.38% | 11/11 |
| require plain | 145.400 | 120.117 | +17.39% | 11/11 |
| replace option integer | 63.066 | 52.083 | +17.42% | 11/11 |
| methods bytes 1024 | 144.408 | 119.247 | +17.42% | 11/11 |
| match requirements trace custom | 1,149.650 | 949.133 | +17.44% | 11/11 |
| optional context regular null | 834.450 | 688.767 | +17.46% | 11/11 |
| static prefix lang | 2,918.716 | 2,409.067 | +17.46% | 11/11 |
| parameters regular fixed query | 1,130.167 | 932.683 | +17.47% | 11/11 |
| schemes empty | 81.783 | 67.483 | +17.49% | 11/11 |
| host compiled vars dynamic 0 | 679.750 | 560.650 | +17.52% | 11/11 |
| default pattern path literal | 1,998.167 | 1,647.667 | +17.54% | 11/11 |
| default pattern path dash | 2,892.167 | 2,384.600 | +17.55% | 11/11 |
| host compiled vars dynamic 8 | 695.733 | 573.483 | +17.57% | 11/11 |
| localized compiled regional 512 | 735.200 | 606.000 | +17.57% | 11/11 |
| emitted path regular escaped | 1,263.367 | 1,041.217 | +17.58% | 11/11 |
| compiled pattern format | 2,836.467 | 2,337.233 | +17.60% | 11/11 |
| default pattern host literal | 2,388.283 | 1,967.717 | +17.61% | 11/11 |
| trace prefix | 26,577.836 | 21,883.164 | +17.66% | 11/11 |
| localized compiled regional 1 | 729.783 | 600.733 | +17.68% | 11/11 |
| default pattern path tilde | 2,897.250 | 2,384.667 | +17.69% | 11/11 |
| trace file | 1,136.800 | 935.400 | +17.72% | 11/11 |
| match requirements regular tenant | 1,391.100 | 1,144.350 | +17.74% | 11/11 |
| host compiled vars dynamic 32 | 765.400 | 629.483 | +17.76% | 11/11 |
| attributes trace static replace | 1,159.734 | 953.350 | +17.80% | 11/11 |
| import resource 1 | 343.050 | 282.000 | +17.80% | 11/11 |
| localized compiled alias 1 | 734.450 | 603.550 | +17.82% | 11/11 |
| localized compiled parent 1 | 819.933 | 673.767 | +17.83% | 11/11 |
| generated path regular escaped | 1,367.833 | 1,123.566 | +17.86% | 11/11 |
| host compiled mixed dynamic 8 | 703.300 | 577.617 | +17.87% | 11/11 |
| parameters regular extra | 1,518.167 | 1,246.716 | +17.88% | 11/11 |
| optional context regular identical | 847.767 | 696.000 | +17.90% | 11/11 |
| localized compiled alias parent 16 | 814.000 | 668.067 | +17.93% | 11/11 |
| trace many | 102,539.959 | 84,148.973 | +17.94% | 11/11 |
| optional path regular four | 990.734 | 813.000 | +17.94% | 11/11 |
| localized regular other 16 | 866.817 | 711.000 | +17.98% | 11/11 |
| match requirements trace fixed | 1,178.733 | 966.817 | +17.98% | 11/11 |
| query defaults regular one | 1,124.267 | 921.733 | +18.01% | 11/11 |
| localized compiled parent 16 | 811.734 | 665.484 | +18.02% | 11/11 |
| localized regular other 512 | 859.000 | 704.134 | +18.03% | 11/11 |
| parameters compiled extra | 1,323.966 | 1,084.983 | +18.05% | 11/11 |
| authority compiled http | 664.233 | 544.217 | +18.07% | 11/11 |
| default pattern host optional | 3,277.750 | 2,685.267 | +18.08% | 11/11 |
| scheme match http 1 | 2,069.300 | 1,695.100 | +18.08% | 11/11 |
| localized compiled regional 16 | 737.083 | 603.350 | +18.14% | 11/11 |
| localized compiled exact 512 | 745.300 | 609.833 | +18.18% | 11/11 |
| default pattern host tilde | 3,285.034 | 2,686.350 | +18.22% | 11/11 |
| encoding regular plain query | 1,144.200 | 935.000 | +18.28% | 11/11 |
| method trace GET 0 | 1,278.300 | 1,044.067 | +18.32% | 11/11 |
| optional context regular overridden | 876.233 | 715.350 | +18.36% | 11/11 |
| optional path regular extra | 1,302.716 | 1,063.300 | +18.38% | 11/11 |
| default pattern host unicode | 3,333.334 | 2,720.683 | +18.38% | 11/11 |
| match requirements regular host rejections | 4,500.116 | 3,670.666 | +18.43% | 11/11 |
| default pattern host dash | 3,273.400 | 2,669.117 | +18.46% | 11/11 |
| optional path compiled several | 1,266.700 | 1,032.750 | +18.47% | 11/11 |
| attributes trace static mapping | 1,175.950 | 958.734 | +18.47% | 11/11 |
| attributes trace static canonical | 1,186.034 | 966.916 | +18.47% | 11/11 |
| methods binary | 130.166 | 106.116 | +18.48% | 11/11 |
| localized compiled base 1 | 620.433 | 505.634 | +18.50% | 11/11 |
| compiled pattern host | 2,443.017 | 1,990.667 | +18.52% | 11/11 |
| localized compiled missing 16 | 670.783 | 546.434 | +18.54% | 11/11 |
| prefix trace 1 | 1,541.400 | 1,255.466 | +18.55% | 11/11 |
| localized compiled missing 512 | 670.483 | 546.050 | +18.56% | 11/11 |
| schemes eight | 267.733 | 218.016 | +18.57% | 11/11 |
| localized compiled alias 16 | 739.150 | 601.433 | +18.63% | 11/11 |
| match news | 1,716.784 | 1,395.934 | +18.69% | 11/11 |
| localized compiled fallback 512 | 747.667 | 607.167 | +18.79% | 11/11 |
| query defaults compiled changed | 1,371.000 | 1,113.333 | +18.79% | 11/11 |
| host compiled host static 0 | 316.483 | 257.000 | +18.80% | 11/11 |
| matcher entry methods | 247.967 | 201.200 | +18.86% | 11/11 |
| default pattern path unicode | 2,985.467 | 2,421.950 | +18.88% | 11/11 |
| schemes bytes 4096 | 250.903 | 203.520 | +18.88% | 11/11 |
| default pattern path long | 4,125.084 | 3,344.517 | +18.92% | 11/11 |
| scheme match wss 32 | 30,450.000 | 24,687.773 | +18.92% | 11/11 |
| optional path compiled index | 602.516 | 488.400 | +18.94% | 11/11 |
| methods eight | 267.500 | 216.766 | +18.97% | 11/11 |
| encoding regular unicode query | 1,178.566 | 955.000 | +18.97% | 11/11 |
| authority compiled ipv6 | 1,063.200 | 861.283 | +18.99% | 11/11 |
| matcher entry numeric | 248.367 | 201.150 | +19.01% | 11/11 |
| localized compiled base 512 | 606.833 | 491.467 | +19.01% | 11/11 |
| expression match 64 | 1,363.133 | 1,103.650 | +19.04% | 11/11 |
| localized compiled multi 1 | 833.117 | 674.033 | +19.09% | 11/11 |
| encoding regular mixed query | 1,192.200 | 964.333 | +19.11% | 11/11 |
| optional path compiled root | 643.117 | 520.184 | +19.12% | 11/11 |
| static conflict first batch | 7,919.872 | 6,404.917 | +19.13% | 11/11 |
| attributes trace static plain | 1,154.167 | 933.284 | +19.14% | 11/11 |
| optional context regular default | 850.317 | 687.383 | +19.16% | 11/11 |
| encoding regular mixed both | 1,439.900 | 1,163.250 | +19.21% | 11/11 |
| default pattern host long | 4,467.766 | 3,608.950 | +19.22% | 11/11 |
| host compiled mixed dynamic 0 | 691.716 | 558.550 | +19.25% | 11/11 |
| localized compiled fallback 1 | 743.667 | 600.033 | +19.31% | 11/11 |
| matcher entry localized | 276.150 | 222.750 | +19.34% | 11/11 |
| static prefix multi | 2,976.850 | 2,400.184 | +19.37% | 11/11 |
| localized compiled alias parent 1 | 823.700 | 663.417 | +19.46% | 11/11 |
| optional path compiled extra | 1,135.783 | 914.750 | +19.46% | 11/11 |
| generated path regular hidden | 1,397.933 | 1,125.783 | +19.47% | 11/11 |
| default pattern host slash | 2,454.083 | 1,975.617 | +19.50% | 11/11 |
| localized compiled multi 16 | 833.167 | 670.350 | +19.54% | 11/11 |
| prefix match 256 | 29,831.205 | 23,985.026 | +19.60% | 11/11 |
| localized compiled base 16 | 608.167 | 488.917 | +19.61% | 11/11 |
| schemes upper | 125.283 | 100.717 | +19.61% | 11/11 |
| match requirements trace explicit head | 1,183.117 | 951.117 | +19.61% | 11/11 |
| authority compiled tenant | 1,049.183 | 842.767 | +19.67% | 11/11 |
| localized compiled missing 1 | 673.717 | 541.100 | +19.68% | 11/11 |
| query defaults compiled numeric | 1,422.983 | 1,140.084 | +19.88% | 11/11 |
| prefix match 1024 | 120,930.556 | 96,842.667 | +19.92% | 11/11 |
| generated path compiled static | 587.433 | 470.283 | +19.94% | 11/11 |
| new root | 514.784 | 412.100 | +19.95% | 11/11 |
| optional path compiled string | 720.383 | 575.950 | +20.05% | 11/11 |
| parameters regular query | 1,488.783 | 1,189.650 | +20.09% | 11/11 |
| scheme match https 32 | 30,441.667 | 24,303.333 | +20.16% | 11/11 |
| authority compiled https | 670.167 | 534.884 | +20.19% | 11/11 |
| methods bytes 4096 | 251.805 | 200.960 | +20.19% | 10/11 |
| compiled pattern nested | 2,971.384 | 2,371.100 | +20.20% | 11/11 |
| attributes trace single replace | 1,287.400 | 1,027.300 | +20.20% | 10/11 |
| default pattern host important | 4,195.667 | 3,342.816 | +20.33% | 11/11 |
| default pattern path optional | 3,051.167 | 2,430.100 | +20.36% | 11/11 |
| methods single | 125.950 | 100.233 | +20.42% | 11/11 |
| cached host fallback 1 | 388.650 | 309.117 | +20.46% | 11/11 |
| authority regular fragment | 1,237.500 | 983.616 | +20.52% | 11/11 |
| prefix match 64 | 8,347.224 | 6,630.878 | +20.56% | 11/11 |
| attributes trace pair mapping | 1,420.417 | 1,127.550 | +20.62% | 10/11 |
| new empty | 521.867 | 414.116 | +20.65% | 11/11 |
| match requirements regular root | 968.450 | 768.400 | +20.66% | 11/11 |
| attributes trace pair replace | 1,374.300 | 1,089.034 | +20.76% | 10/11 |
| trace wide | 1,544.300 | 1,223.534 | +20.77% | 11/11 |
| authority regular query | 1,238.517 | 980.566 | +20.83% | 11/11 |
| static prefix followed | 3,114.300 | 2,463.517 | +20.90% | 11/11 |
| query defaults compiled one | 979.467 | 773.950 | +20.98% | 11/11 |
| capture groups host utf8 | 2,853.700 | 2,253.016 | +21.05% | 11/11 |
| expression trace 8 | 1,541.316 | 1,216.800 | +21.05% | 11/11 |
| generated path compiled reserved | 1,187.984 | 937.050 | +21.12% | 11/11 |
| optional path compiled two | 813.950 | 641.866 | +21.14% | 11/11 |
| default pattern path important | 3,814.616 | 3,007.200 | +21.17% | 11/11 |
| authority compiled network port | 720.383 | 567.717 | +21.19% | 11/11 |
| schemes lower | 122.900 | 96.783 | +21.25% | 11/11 |
| default pattern path slash | 2,080.767 | 1,636.334 | +21.36% | 11/11 |
| encoding compiled unicode fragment | 1,049.000 | 824.933 | +21.36% | 11/11 |
| scheme check custom | 47.952 | 37.695 | +21.39% | 11/11 |
| emitted path compiled spaces | 1,084.000 | 851.617 | +21.44% | 11/11 |
| scheme match https 8 | 8,125.603 | 6,374.097 | +21.56% | 11/11 |
| trace item | 1,302.233 | 1,021.500 | +21.56% | 11/11 |
| matcher entry post | 227.617 | 178.333 | +21.65% | 11/11 |
| scheme match http 8 | 8,135.379 | 6,373.043 | +21.66% | 11/11 |
| slash root | 956.650 | 749.400 | +21.66% | 11/11 |
| attributes trace single canonical | 1,355.350 | 1,061.717 | +21.66% | 11/11 |
| default pattern path dot | 2,094.666 | 1,640.716 | +21.67% | 11/11 |
| matcher entry duplicates | 271.300 | 212.366 | +21.72% | 11/11 |
| expression trace 1 | 1,376.517 | 1,077.383 | +21.73% | 11/11 |
| match requirements trace one rejection | 2,087.967 | 1,633.717 | +21.76% | 11/11 |
| matcher entry scheme | 222.350 | 173.933 | +21.78% | 11/11 |
| host empty | 93.550 | 73.084 | +21.88% | 11/11 |
| generated path compiled escaped | 1,269.067 | 990.950 | +21.92% | 11/11 |
| default pattern host following | 4,193.150 | 3,272.916 | +21.95% | 11/11 |
| capture groups host nested | 2,926.983 | 2,284.300 | +21.96% | 11/11 |
| attributes trace single plain | 1,290.467 | 1,006.950 | +21.97% | 11/11 |
| method trace PATCH 0 | 1,283.900 | 1,001.567 | +21.99% | 11/11 |
| methods bytes 65536 | 2,021.895 | 1,576.737 | +22.02% | 11/11 |
| matcher entry get | 220.034 | 171.567 | +22.03% | 11/11 |
| matcher entry binary | 230.150 | 179.433 | +22.04% | 11/11 |
| method trace PROPFIND 0 | 1,302.450 | 1,015.000 | +22.07% | 11/11 |
| require mixed | 172.833 | 134.684 | +22.07% | 11/11 |
| text quote pattern | 2,732.293 | 2,128.752 | +22.09% | 11/11 |
| replace 2 | 469.567 | 365.567 | +22.15% | 11/11 |
| capture groups host letters | 2,725.917 | 2,122.167 | +22.15% | 11/11 |
| capture host | 109.516 | 85.250 | +22.16% | 11/11 |
| parameters compiled query | 1,319.134 | 1,026.767 | +22.16% | 11/11 |
| host trace plain dynamic 0 | 1,292.283 | 1,005.867 | +22.16% | 11/11 |
| attributes trace single mapping | 1,332.867 | 1,037.167 | +22.19% | 11/11 |
| trace extension | 1,393.100 | 1,083.933 | +22.19% | 11/11 |
| encoding compiled binary fragment | 1,037.633 | 805.784 | +22.34% | 11/11 |
| new relative | 537.950 | 417.700 | +22.35% | 11/11 |
| encoding regular plain fragment | 1,167.134 | 905.683 | +22.40% | 11/11 |
| encoding compiled binary both | 1,301.883 | 1,010.166 | +22.41% | 11/11 |
| optional path compiled encoded | 1,303.183 | 1,011.133 | +22.41% | 11/11 |
| static conflict few static | 17,024.145 | 13,202.899 | +22.45% | 11/11 |
| methods upper | 117.350 | 90.967 | +22.48% | 11/11 |
| encoding compiled mixed fragment | 1,058.350 | 820.367 | +22.49% | 11/11 |
| match requirements trace head | 1,329.950 | 1,030.600 | +22.51% | 11/11 |
| match requirements regular slash | 1,081.450 | 837.950 | +22.52% | 11/11 |
| emitted path compiled utf8 | 1,095.550 | 848.767 | +22.53% | 11/11 |
| schemes bytes 65536 | 2,004.368 | 1,552.632 | +22.54% | 11/11 |
| capture groups host lookaround | 2,815.033 | 2,180.200 | +22.55% | 11/11 |
| default pattern path following | 3,855.833 | 2,985.966 | +22.56% | 11/11 |
| slash file | 1,008.000 | 780.384 | +22.58% | 11/11 |
| authority compiled port | 722.150 | 558.917 | +22.60% | 11/11 |
| scheme match wss 8 | 8,176.895 | 6,322.350 | +22.68% | 11/11 |
| expression match 32 | 1,355.883 | 1,048.250 | +22.69% | 11/11 |
| match requirements regular fixed | 1,031.434 | 797.350 | +22.69% | 11/11 |
| optional path compiled equal | 735.634 | 567.916 | +22.80% | 11/11 |
| scheme match http 32 | 31,048.893 | 23,966.667 | +22.81% | 11/11 |
| slash end | 1,366.700 | 1,054.783 | +22.82% | 11/11 |
| attributes trace pair canonical | 1,440.383 | 1,111.533 | +22.83% | 10/11 |
| attributes match static replace | 1,013.200 | 781.200 | +22.90% | 11/11 |
| method trace HEAD 0 | 1,311.233 | 1,010.450 | +22.94% | 11/11 |
| new absolute | 538.767 | 414.316 | +23.10% | 11/11 |
| methods many | 1,436.250 | 1,104.300 | +23.11% | 11/11 |
| new slashes | 546.167 | 419.850 | +23.13% | 11/11 |
| attributes trace pair plain | 1,386.750 | 1,065.783 | +23.15% | 10/11 |
| encoding compiled plain fragment | 971.100 | 745.533 | +23.23% | 11/11 |
| schemes single | 116.967 | 89.717 | +23.30% | 11/11 |
| emitted path compiled escaped | 1,184.834 | 908.633 | +23.31% | 11/11 |
| new binary | 537.966 | 412.500 | +23.32% | 11/11 |
| scheme check late | 52.598 | 40.298 | +23.38% | 11/11 |
| match requirements regular custom | 1,013.933 | 776.467 | +23.42% | 11/11 |
| capture groups host atomic | 2,720.833 | 2,082.150 | +23.47% | 11/11 |
| methods list | 124.433 | 95.217 | +23.48% | 11/11 |
| optional context compiled root | 711.500 | 544.400 | +23.49% | 11/11 |
| new requirements empty | 519.450 | 397.450 | +23.49% | 11/11 |
| attributes trace many replace | 1,600.433 | 1,224.417 | +23.49% | 11/11 |
| new spaces | 557.750 | 426.434 | +23.54% | 11/11 |
| match requirements trace variable | 1,332.650 | 1,018.683 | +23.56% | 11/11 |
| attributes match static canonical | 1,058.116 | 808.333 | +23.61% | 11/11 |
| cache export regex | 141.100 | 107.750 | +23.64% | 10/11 |
| attributes match static mapping | 1,049.817 | 801.650 | +23.64% | 11/11 |
| matcher entry defaults | 234.883 | 179.334 | +23.65% | 11/11 |
| expression match 8 | 1,357.500 | 1,036.384 | +23.65% | 11/11 |
| schemes many | 1,438.734 | 1,098.234 | +23.67% | 11/11 |
| match requirements regular explicit head | 1,034.750 | 789.333 | +23.72% | 11/11 |
| encoding compiled plain both | 1,189.817 | 906.750 | +23.79% | 11/11 |
| slash directory | 1,075.867 | 819.884 | +23.79% | 11/11 |
| host absent | 95.934 | 73.100 | +23.80% | 11/11 |
| optional path compiled custom | 726.217 | 553.233 | +23.82% | 11/11 |
| encoding regular plain both | 1,377.033 | 1,048.417 | +23.86% | 11/11 |
| generate item | 1,391.567 | 1,059.234 | +23.88% | 11/11 |
| authority compiled secure | 729.400 | 554.400 | +23.99% | 11/11 |
| attributes match static plain | 1,010.650 | 767.950 | +24.01% | 11/11 |
| default pattern host multiple | 5,531.717 | 4,202.517 | +24.03% | 11/11 |
| import aliases single 1 | 218.267 | 165.650 | +24.11% | 11/11 |
| generate cart | 994.716 | 754.250 | +24.17% | 11/11 |
| host match plain static 0 | 1,010.400 | 766.133 | +24.18% | 11/11 |
| default pattern host several | 5,275.017 | 3,999.650 | +24.18% | 11/11 |
| optional path regular six | 1,114.333 | 844.600 | +24.21% | 11/11 |
| host name | 99.616 | 75.450 | +24.26% | 11/11 |
| cycle 8 | 1,382.067 | 1,044.867 | +24.40% | 11/11 |
| slash wide | 1,397.234 | 1,056.066 | +24.42% | 11/11 |
| method trace GET 1 | 2,320.200 | 1,752.800 | +24.45% | 11/11 |
| attributes trace many mapping | 1,619.384 | 1,223.150 | +24.47% | 11/11 |
| default pattern path multiple | 5,090.916 | 3,844.816 | +24.48% | 11/11 |
| construct empty | 523.983 | 395.717 | +24.48% | 11/11 |
| authority compiled required | 752.617 | 568.217 | +24.50% | 11/11 |
| generated path compiled bytes | 1,098.084 | 828.433 | +24.56% | 11/11 |
| attributes trace many canonical | 1,621.466 | 1,223.233 | +24.56% | 11/11 |
| attributes trace many plain | 1,590.767 | 1,199.767 | +24.58% | 11/11 |
| optional context compiled cast | 780.533 | 588.317 | +24.63% | 11/11 |
| encoding compiled mixed query | 1,099.666 | 828.533 | +24.66% | 11/11 |
| compiled method dynamic PROPFIND 1 | 612.384 | 461.084 | +24.71% | 11/11 |
| capture groups path atomic | 2,282.500 | 1,716.450 | +24.80% | 11/11 |
| optional context regular unicode | 979.167 | 735.017 | +24.93% | 11/11 |
| optional context compiled null | 747.350 | 560.483 | +25.00% | 11/11 |
| attributes match pair replace | 1,238.300 | 927.850 | +25.07% | 11/11 |
| matcher entry fixed | 216.400 | 162.133 | +25.08% | 11/11 |
| capture groups path utf8 | 2,370.317 | 1,775.516 | +25.09% | 11/11 |
| compiled method dynamic HEAD 1 | 628.400 | 469.566 | +25.28% | 11/11 |
| method trace HEAD 1 | 2,337.766 | 1,746.734 | +25.28% | 11/11 |
| matcher entry dynamic | 212.683 | 158.833 | +25.32% | 11/11 |
| optional path compiled one | 735.100 | 546.766 | +25.62% | 11/11 |
| capture groups path nested | 2,447.133 | 1,818.916 | +25.67% | 11/11 |
| capture groups path lookaround | 2,326.300 | 1,726.983 | +25.76% | 11/11 |
| encoding compiled unicode query | 1,087.083 | 806.833 | +25.78% | 11/11 |
| match requirements trace several rejections | 4,825.850 | 3,574.350 | +25.93% | 11/11 |
| cache export binary | 147.733 | 109.416 | +25.94% | 11/11 |
| prefix match 8 | 2,124.600 | 1,571.366 | +26.04% | 11/11 |
| capture groups path letters | 2,260.834 | 1,671.467 | +26.07% | 11/11 |
| attributes match single mapping | 1,185.500 | 876.067 | +26.10% | 11/11 |
| capture path | 114.850 | 84.834 | +26.14% | 11/11 |
| default pattern path several | 4,980.284 | 3,678.450 | +26.14% | 11/11 |
| attributes match single canonical | 1,199.683 | 885.850 | +26.16% | 11/11 |
| method trace PROPFIND 1 | 2,325.134 | 1,715.600 | +26.21% | 11/11 |
| method trace PATCH 1 | 2,333.266 | 1,721.267 | +26.23% | 11/11 |
| host variable | 101.033 | 74.517 | +26.25% | 11/11 |
| construct single | 595.150 | 438.767 | +26.28% | 11/11 |
| iterate 2 | 352.684 | 259.867 | +26.32% | 11/11 |
| attributes match pair mapping | 1,274.567 | 938.983 | +26.33% | 10/11 |
| encoding compiled unicode both | 1,345.983 | 991.300 | +26.35% | 11/11 |
| optional context compiled overridden | 786.433 | 579.133 | +26.36% | 11/11 |
| attributes match single replace | 1,165.433 | 858.117 | +26.37% | 11/11 |
| generated path compiled hidden | 1,315.450 | 968.234 | +26.40% | 11/11 |
| compiled method dynamic GET 1 | 625.184 | 460.116 | +26.40% | 11/11 |
| match requirements regular head | 1,182.050 | 869.850 | +26.41% | 11/11 |
| attributes match single plain | 1,142.500 | 840.583 | +26.43% | 11/11 |
| prefix match 1 | 1,288.050 | 947.033 | +26.48% | 11/11 |
| match requirements regular variable | 1,181.150 | 868.133 | +26.50% | 11/11 |
| matcher entry host | 209.267 | 153.517 | +26.64% | 11/11 |
| method trace PATCH 32 | 36,655.000 | 26,886.667 | +26.65% | 11/11 |
| host match plain dynamic 0 | 1,150.650 | 843.183 | +26.72% | 11/11 |
| compiled method dynamic POST 1 | 622.950 | 456.333 | +26.75% | 11/11 |
| method trace GET 32 | 37,468.880 | 27,446.667 | +26.75% | 11/11 |
| method trace PROPFIND 32 | 36,908.893 | 27,020.560 | +26.79% | 11/11 |
| matcher entry empty | 210.067 | 153.567 | +26.90% | 11/11 |
| method trace HEAD 32 | 36,990.000 | 27,035.000 | +26.91% | 11/11 |
| optional context compiled identical | 776.533 | 567.017 | +26.98% | 11/11 |
| method match PROPFIND 0 | 1,154.467 | 842.933 | +26.99% | 11/11 |
| method trace PROPFIND 8 | 9,553.249 | 6,968.412 | +27.06% | 11/11 |
| method match PATCH 0 | 1,157.666 | 844.267 | +27.07% | 11/11 |
| slash prefix | 2,306.084 | 1,680.834 | +27.11% | 11/11 |
| localized regular alias 512 | 976.934 | 712.034 | +27.12% | 11/11 |
| encoding compiled reserved query | 1,214.566 | 883.617 | +27.25% | 11/11 |
| import priority 1 | 354.033 | 257.350 | +27.31% | 11/11 |
| match requirements regular one rejection | 1,756.466 | 1,276.650 | +27.32% | 11/11 |
| slash item | 1,169.950 | 848.933 | +27.44% | 11/11 |
| new requirements anchor | 637.584 | 462.367 | +27.48% | 11/11 |
| expression match 1 | 1,223.900 | 887.133 | +27.52% | 11/11 |
| localized regular alias 1 | 970.083 | 702.900 | +27.54% | 11/11 |
| text quote plain | 1,661.566 | 1,203.200 | +27.59% | 11/11 |
| attributes match pair plain | 1,233.500 | 891.133 | +27.76% | 10/11 |
| import single 1 | 230.267 | 166.316 | +27.77% | 11/11 |
| slash many | 5,618.197 | 4,057.823 | +27.77% | 11/11 |
| method match GET 0 | 1,179.384 | 851.433 | +27.81% | 11/11 |
| optional path compiled four | 917.200 | 662.100 | +27.81% | 11/11 |
| method trace HEAD 8 | 9,734.657 | 7,025.870 | +27.83% | 11/11 |
| route chain 1 | 140.084 | 101.033 | +27.88% | 11/11 |
| attributes match pair canonical | 1,287.000 | 927.100 | +27.96% | 10/11 |
| method trace GET 8 | 9,753.159 | 7,016.094 | +28.06% | 11/11 |
| host capture first replace | 571.250 | 410.817 | +28.08% | 11/11 |
| cache export multibyte | 132.833 | 95.466 | +28.13% | 11/11 |
| all 1 | 141.000 | 101.334 | +28.13% | 11/11 |
| authority compiled query | 1,166.617 | 838.367 | +28.14% | 11/11 |
| attributes match many replace | 1,473.800 | 1,058.833 | +28.16% | 11/11 |
| cached host fallback 4 | 684.867 | 491.400 | +28.25% | 11/11 |
| path relative | 120.667 | 86.567 | +28.26% | 11/11 |
| localized regular alias 16 | 979.383 | 702.050 | +28.32% | 11/11 |
| absent chain 1 | 127.834 | 91.617 | +28.33% | 11/11 |
| optional context compiled default | 779.816 | 558.350 | +28.40% | 11/11 |
| attributes match many mapping | 1,488.500 | 1,064.717 | +28.47% | 11/11 |
| slash extension | 1,282.300 | 917.117 | +28.48% | 11/11 |
| compiled method static PROPFIND 1 | 358.250 | 255.900 | +28.57% | 11/11 |
| construct mixed | 729.233 | 520.883 | +28.57% | 11/11 |
| attributes match many plain | 1,455.600 | 1,038.917 | +28.63% | 11/11 |
| host capture first append | 582.684 | 415.733 | +28.65% | 11/11 |
| host capture middle mixed | 581.100 | 414.466 | +28.68% | 11/11 |
| query defaults regular many | 1,465.784 | 1,044.900 | +28.71% | 11/11 |
| localized regular alias parent 512 | 1,079.783 | 769.500 | +28.74% | 11/11 |
| require absolute | 193.583 | 137.934 | +28.75% | 11/11 |
| host capture first mixed | 582.383 | 414.633 | +28.80% | 11/11 |
| method trace PATCH 8 | 9,620.639 | 6,848.375 | +28.82% | 11/11 |
| host compiled mixed static 0 | 572.750 | 406.600 | +29.01% | 11/11 |
| optional path compiled query | 1,099.133 | 779.850 | +29.05% | 11/11 |
| optional context regular query | 1,315.666 | 932.517 | +29.12% | 11/11 |
| localized regular alias parent 16 | 1,075.350 | 761.850 | +29.15% | 11/11 |
| host capture middle append | 575.116 | 407.084 | +29.22% | 11/11 |
| compiled method static HEAD 1 | 366.383 | 259.150 | +29.27% | 11/11 |
| localized regular alias parent 1 | 1,097.950 | 776.266 | +29.30% | 11/11 |
| compiled scheme dynamic https 1 | 677.083 | 478.467 | +29.33% | 11/11 |
| method match HEAD 0 | 1,187.334 | 838.984 | +29.34% | 11/11 |
| compiled scheme dynamic custom 1 | 679.667 | 479.167 | +29.50% | 11/11 |
| host capture middle replace | 584.134 | 411.717 | +29.52% | 11/11 |
| new requirements absolute | 667.117 | 469.983 | +29.55% | 11/11 |
| encoding regular reserved fragment | 1,280.967 | 900.133 | +29.73% | 11/11 |
| query defaults compiled many | 1,295.084 | 909.050 | +29.81% | 11/11 |
| cached host first 16 | 671.333 | 470.850 | +29.86% | 11/11 |
| generated path regular dots | 987.650 | 692.500 | +29.88% | 11/11 |
| cached host first 1 | 684.383 | 479.850 | +29.89% | 11/11 |
| host compiled vars static 0 | 583.283 | 408.266 | +30.01% | 11/11 |
| optional path regular query | 1,310.317 | 916.650 | +30.04% | 11/11 |
| new requirements single | 619.750 | 432.083 | +30.28% | 11/11 |
| host capture pair append | 635.883 | 443.017 | +30.33% | 11/11 |
| cached host first 32 | 675.866 | 470.634 | +30.37% | 11/11 |
| compiled scheme dynamic http 1 | 682.700 | 475.283 | +30.38% | 11/11 |
| add caret | 168.150 | 117.017 | +30.41% | 11/11 |
| host capture pair replace | 648.416 | 450.767 | +30.48% | 11/11 |
| matcher entry canonical | 254.250 | 176.550 | +30.56% | 11/11 |
| attributes match many canonical | 1,519.767 | 1,054.766 | +30.60% | 11/11 |
| cached host first 4 | 677.984 | 470.116 | +30.66% | 11/11 |
| generated path regular literal | 1,351.666 | 936.133 | +30.74% | 11/11 |
| host capture pair mixed | 651.450 | 450.750 | +30.81% | 11/11 |
| add options named | 101.134 | 69.917 | +30.87% | 11/11 |
| method match PROPFIND 1 | 1,978.533 | 1,361.800 | +31.17% | 11/11 |
| path slashes | 130.633 | 89.850 | +31.22% | 11/11 |
| capture both | 148.400 | 101.967 | +31.29% | 11/11 |
| add defaults mixed | 106.317 | 73.034 | +31.31% | 11/11 |
| compiled method static POST 1 | 363.200 | 249.300 | +31.36% | 11/11 |
| method match PATCH 1 | 1,960.500 | 1,343.767 | +31.46% | 11/11 |
| optional path compiled six | 1,025.067 | 700.833 | +31.63% | 11/11 |
| cached host after 1 | 776.816 | 531.100 | +31.63% | 11/11 |
| compiled method static GET 1 | 366.300 | 249.467 | +31.90% | 11/11 |
| add dollar | 167.783 | 114.167 | +31.96% | 11/11 |
| text quote nul | 2,905.012 | 1,972.539 | +32.10% | 11/11 |
| compiled scheme static custom 1 | 393.700 | 267.250 | +32.12% | 11/11 |
| method match HEAD 1 | 1,977.434 | 1,340.334 | +32.22% | 11/11 |
| cache export name | 115.600 | 78.117 | +32.42% | 11/11 |
| method match GET 1 | 2,013.300 | 1,358.033 | +32.55% | 11/11 |
| host capture triple replace | 725.866 | 489.350 | +32.58% | 11/11 |
| import alias 1 | 281.850 | 189.550 | +32.75% | 11/11 |
| text quote linked | 4,094.250 | 2,752.250 | +32.78% | 11/11 |
| encoding regular reserved both | 1,729.983 | 1,162.900 | +32.78% | 11/11 |
| query defaults regular numeric | 1,934.316 | 1,295.817 | +33.01% | 11/11 |
| compiled scheme static http 1 | 393.750 | 263.584 | +33.06% | 11/11 |
| cache export path | 118.834 | 79.383 | +33.20% | 11/11 |
| host capture triple mixed | 732.434 | 488.183 | +33.35% | 11/11 |
| optional context compiled unicode | 896.717 | 597.067 | +33.42% | 11/11 |
| text quote slashes | 2,654.211 | 1,765.756 | +33.47% | 11/11 |
| add options mixed | 104.150 | 69.250 | +33.51% | 11/11 |
| cached host after 4 | 1,068.533 | 710.333 | +33.52% | 11/11 |
| path spaces | 141.483 | 93.650 | +33.81% | 11/11 |
| match requirements regular several rejections | 3,911.450 | 2,588.600 | +33.82% | 11/11 |
| path root | 108.266 | 71.650 | +33.82% | 11/11 |
| compiled scheme static https 1 | 395.633 | 261.783 | +33.83% | 11/11 |
| text quote dots | 2,887.106 | 1,910.164 | +33.84% | 11/11 |
| method match HEAD 32 | 30,262.773 | 20,009.440 | +33.88% | 11/11 |
| capture new | 74.650 | 49.300 | +33.96% | 11/11 |
| method match PATCH 32 | 30,327.773 | 19,993.333 | +34.08% | 11/11 |
| method match PROPFIND 32 | 30,169.453 | 19,885.000 | +34.09% | 11/11 |
| compiled pattern long | 2,927.933 | 1,925.083 | +34.25% | 11/11 |
| construct named | 712.850 | 467.500 | +34.42% | 11/11 |
| static conflict short | 19,838.679 | 13,010.141 | +34.42% | 11/11 |
| path empty | 107.583 | 70.417 | +34.55% | 11/11 |
| encoding regular mixed fragment | 1,502.133 | 983.133 | +34.55% | 11/11 |
| static conflict slash | 27,532.258 | 17,999.339 | +34.62% | 11/11 |
| text quote dash | 2,945.127 | 1,925.270 | +34.63% | 11/11 |
| method match GET 32 | 30,613.333 | 19,955.000 | +34.82% | 11/11 |
| generated path compiled literal | 1,234.650 | 803.200 | +34.95% | 11/11 |
| method match PROPFIND 8 | 7,783.242 | 5,059.870 | +34.99% | 11/11 |
| encoding compiled reserved both | 1,586.367 | 1,029.316 | +35.11% | 11/11 |
| method match PATCH 8 | 7,760.978 | 5,031.588 | +35.17% | 11/11 |
| host capture triple append | 724.783 | 469.400 | +35.24% | 11/11 |
| method match HEAD 8 | 7,956.076 | 5,149.217 | +35.28% | 11/11 |
| common prefix fixed | 2,671.867 | 1,728.433 | +35.31% | 11/11 |
| add both | 175.400 | 113.217 | +35.45% | 11/11 |
| add inner | 168.100 | 108.100 | +35.69% | 11/11 |
| query defaults regular changed | 1,990.116 | 1,272.450 | +36.06% | 11/11 |
| common prefix variable | 3,753.334 | 2,395.667 | +36.17% | 11/11 |
| add binary | 176.183 | 112.400 | +36.20% | 11/11 |
| text quote mixed | 3,443.867 | 2,196.800 | +36.21% | 11/11 |
| method match GET 8 | 7,939.079 | 5,060.469 | +36.26% | 11/11 |
| construct packed | 724.400 | 459.584 | +36.56% | 11/11 |
| optional context compiled query | 1,254.717 | 793.617 | +36.75% | 11/11 |
| set options single | 97.533 | 61.583 | +36.86% | 11/11 |
| query defaults compiled fragment | 1,961.384 | 1,236.233 | +36.97% | 11/11 |
| iterate 8 | 755.267 | 474.333 | +37.20% | 11/11 |
| new wide | 686.250 | 426.533 | +37.85% | 11/11 |
| query defaults compiled disjoint | 1,770.817 | 1,100.300 | +37.86% | 11/11 |
| add plain | 164.317 | 101.450 | +38.26% | 11/11 |
| cached host fallback 16 | 1,851.231 | 1,139.423 | +38.45% | 11/11 |
| host tree pair | 4,413.634 | 2,715.800 | +38.47% | 11/11 |
| replace 8 | 985.100 | 605.567 | +38.53% | 11/11 |
| encoding regular unicode both | 1,845.183 | 1,134.267 | +38.53% | 11/11 |
| generated path compiled dots | 890.700 | 545.884 | +38.71% | 11/11 |
| text quote binary | 2,597.188 | 1,589.736 | +38.79% | 11/11 |
| text quote unicode | 2,499.550 | 1,529.363 | +38.81% | 11/11 |
| optional path compiled extra keys | 1,703.367 | 1,038.083 | +39.06% | 11/11 |
| cached host after 32 | 3,801.282 | 2,301.282 | +39.46% | 11/11 |
| add mixed | 191.866 | 115.767 | +39.66% | 11/11 |
| add wide | 179.467 | 108.284 | +39.66% | 11/11 |
| common prefix one | 459.383 | 276.317 | +39.85% | 11/11 |
| import aliases hide 4 | 1,266.533 | 761.516 | +39.87% | 11/11 |
| cached host fallback 32 | 3,411.321 | 2,050.744 | +39.88% | 11/11 |
| common prefix incomplete | 1,813.200 | 1,081.400 | +40.36% | 11/11 |
| path absolute | 127.767 | 76.050 | +40.48% | 11/11 |
| encoding compiled binary query | 1,420.250 | 844.717 | +40.52% | 11/11 |
| cached host after 16 | 2,338.942 | 1,387.551 | +40.68% | 11/11 |
| path binary | 127.267 | 75.350 | +40.79% | 11/11 |
| add options packed | 108.417 | 63.850 | +41.11% | 11/11 |
| new requirements mixed | 899.034 | 522.317 | +41.90% | 11/11 |
| set requirements empty | 64.800 | 37.633 | +41.92% | 11/11 |
| encoding regular long query | 4,018.000 | 2,318.866 | +42.29% | 11/11 |
| common prefix bytes | 1,749.667 | 1,004.066 | +42.61% | 11/11 |
| static conflict middle | 67,168.143 | 38,541.679 | +42.62% | 11/11 |
| common prefix order | 3,168.134 | 1,810.600 | +42.85% | 11/11 |
| compile aliases 8 | 6,040.615 | 3,451.923 | +42.85% | 11/11 |
| encoding compiled mixed both | 1,780.533 | 1,017.283 | +42.87% | 11/11 |
| set options mixed | 155.966 | 88.984 | +42.95% | 11/11 |
| set defaults empty | 64.350 | 36.616 | +43.10% | 11/11 |
| import aliases restore 4 | 1,196.134 | 679.384 | +43.20% | 11/11 |
| all 2 | 212.017 | 119.817 | +43.49% | 11/11 |
| add absolute | 215.267 | 121.250 | +43.67% | 11/11 |
| encoding regular reserved query | 1,820.450 | 1,025.200 | +43.68% | 11/11 |
| text quote path | 2,290.516 | 1,288.866 | +43.73% | 11/11 |
| static conflict reject | 48,263.250 | 27,105.114 | +43.84% | 11/11 |
| import aliases overlap 4 | 765.700 | 428.183 | +44.08% | 11/11 |
| common prefix unrelated | 2,059.773 | 1,150.261 | +44.16% | 11/11 |
| route chain 2 | 216.733 | 120.917 | +44.21% | 11/11 |
| static conflict unicode | 37,650.654 | 20,991.192 | +44.25% | 11/11 |
| encoding compiled plain query | 1,423.667 | 793.350 | +44.27% | 11/11 |
| absent chain 2 | 209.450 | 116.367 | +44.44% | 11/11 |
| static conflict many static | 92,833.318 | 51,424.227 | +44.61% | 11/11 |
| set options named | 157.133 | 86.934 | +44.68% | 11/11 |
| encoding compiled long query | 3,829.933 | 2,105.667 | +45.02% | 11/11 |
| import aliases disjoint 4 | 749.700 | 412.100 | +45.03% | 11/11 |
| authority compiled fragment | 1,535.283 | 840.817 | +45.23% | 11/11 |
| set defaults mixed | 169.067 | 92.516 | +45.28% | 11/11 |
| set options empty | 61.133 | 33.317 | +45.50% | 11/11 |
| parameters compiled fixed query | 1,477.250 | 789.617 | +46.55% | 11/11 |
| static conflict late | 52,727.564 | 27,851.487 | +47.18% | 11/11 |
| add requirements anchor | 131.517 | 69.384 | +47.24% | 11/11 |
| new requirements packed | 956.717 | 504.366 | +47.28% | 11/11 |
| static conflict host | 55,399.390 | 29,098.585 | +47.47% | 11/11 |
| import overlap 4 | 848.767 | 444.217 | +47.66% | 11/11 |
| compiled method dynamic HEAD 8 | 1,235.967 | 645.834 | +47.75% | 11/11 |
| add defaults named | 103.467 | 53.734 | +48.07% | 11/11 |
| generated path regular mixed | 1,371.467 | 708.083 | +48.37% | 11/11 |
| static conflict long | 50,631.614 | 25,752.841 | +49.14% | 11/11 |
| import resource 4 | 575.117 | 292.516 | +49.14% | 11/11 |
| import disjoint 4 | 827.167 | 419.416 | +49.29% | 11/11 |
| capture wide | 780.783 | 395.850 | +49.30% | 11/11 |
| set options packed | 158.033 | 80.083 | +49.33% | 11/11 |
| static conflict methods | 57,545.732 | 29,132.122 | +49.38% | 11/11 |
| generated path regular long | 9,451.933 | 4,734.800 | +49.91% | 11/11 |
| common prefix utf8 | 2,112.634 | 1,056.533 | +49.99% | 11/11 |
| cycle 32 | 5,988.917 | 2,983.974 | +50.18% | 11/11 |
| compiled method dynamic PROPFIND 8 | 1,223.666 | 607.100 | +50.39% | 11/11 |
| generated path compiled long | 9,321.600 | 4,617.267 | +50.47% | 11/11 |
| common prefix nested | 4,224.540 | 2,090.336 | +50.52% | 11/11 |
| static conflict priority | 43,850.962 | 21,652.250 | +50.62% | 11/11 |
| prefix order short | 4,902.666 | 2,397.584 | +51.10% | 11/11 |
| static conflict binary | 57,611.103 | 28,059.846 | +51.29% | 11/11 |
| capture collisions | 723.617 | 352.383 | +51.30% | 11/11 |
| add defaults packed | 102.267 | 49.800 | +51.30% | 11/11 |
| text quote large | 6,267.792 | 3,047.964 | +51.37% | 11/11 |
| unrooted | 298.534 | 144.933 | +51.45% | 11/11 |
| compiled method dynamic POST 8 | 1,216.466 | 589.300 | +51.56% | 11/11 |
| empty | 276.033 | 133.684 | +51.57% | 11/11 |
| compiled method dynamic GET 8 | 1,229.834 | 594.700 | +51.64% | 11/11 |
| cache string line | 770.459 | 371.748 | +51.75% | 11/11 |
| set defaults single | 95.884 | 46.150 | +51.87% | 11/11 |
| encoding compiled reserved fragment | 1,580.967 | 760.717 | +51.88% | 11/11 |
| host tree small | 8,482.333 | 4,070.200 | +52.02% | 11/11 |
| set options wide | 1,004.933 | 481.400 | +52.10% | 11/11 |
| add requirements absolute | 165.500 | 79.183 | +52.16% | 11/11 |
| set requirements anchor | 173.217 | 82.417 | +52.42% | 11/11 |
| all 8 | 548.900 | 259.616 | +52.70% | 11/11 |
| import aliases hide 16 | 3,906.934 | 1,833.800 | +53.06% | 11/11 |
| common prefix deep | 99,303.154 | 46,561.962 | +53.11% | 11/11 |
| compiled method static HEAD 8 | 917.900 | 429.066 | +53.26% | 11/11 |
| add requirements single | 120.483 | 56.217 | +53.34% | 11/11 |
| cache string spill | 235.683 | 109.633 | +53.48% | 11/11 |
| common prefix siblings | 2,210.234 | 1,024.266 | +53.66% | 11/11 |
| generated path compiled mixed | 1,259.600 | 579.750 | +53.97% | 11/11 |
| compiled scheme dynamic custom 8 | 1,334.400 | 608.934 | +54.37% | 11/11 |
| directory | 280.117 | 127.617 | +54.44% | 11/11 |
| compiled scheme dynamic https 8 | 1,342.534 | 608.400 | +54.68% | 11/11 |
| import priority 4 | 856.934 | 388.200 | +54.70% | 11/11 |
| compiled scheme dynamic http 8 | 1,344.833 | 608.700 | +54.74% | 11/11 |
| root | 249.200 | 112.517 | +54.85% | 11/11 |
| host tree mixed | 160,461.000 | 72,378.731 | +54.89% | 11/11 |
| common prefix escape | 2,264.034 | 1,018.866 | +55.00% | 11/11 |
| encoding regular long both | 6,974.800 | 3,108.933 | +55.43% | 11/11 |
| compiled method static PROPFIND 8 | 904.466 | 403.000 | +55.44% | 11/11 |
| host tree dump | 339,659.179 | 151,101.513 | +55.51% | 11/11 |
| set requirements absolute | 208.550 | 91.517 | +56.12% | 11/11 |
| compiled method static POST 8 | 905.734 | 394.034 | +56.50% | 11/11 |
| encoding compiled long both | 6,823.400 | 2,924.400 | +57.14% | 11/11 |
| import aliases single 4 | 408.550 | 174.634 | +57.26% | 11/11 |
| binary | 316.567 | 134.650 | +57.47% | 11/11 |
| compiled method static GET 8 | 908.267 | 383.634 | +57.76% | 11/11 |
| cache string boundary | 165.484 | 69.883 | +57.77% | 11/11 |
| host tree requirements | 123,474.090 | 51,759.346 | +58.08% | 11/11 |
| host compiled vars static 8 | 1,031.966 | 431.834 | +58.15% | 11/11 |
| host tree optional | 95,657.053 | 39,724.760 | +58.47% | 11/11 |
| host compiled mixed static 8 | 1,046.150 | 433.283 | +58.58% | 11/11 |
| backslash | 329.316 | 136.183 | +58.65% | 11/11 |
| static conflict many | 102,709.923 | 42,318.923 | +58.80% | 11/11 |
| double slash | 341.416 | 139.834 | +59.04% | 11/11 |
| import aliases restore 16 | 3,803.800 | 1,554.200 | +59.14% | 11/11 |
| compiled scheme static custom 8 | 1,011.566 | 408.066 | +59.66% | 11/11 |
| encoding regular long fragment | 3,958.200 | 1,587.267 | +59.90% | 11/11 |
| different | 370.566 | 148.533 | +59.92% | 11/11 |
| host tree binary | 16,876.202 | 6,695.647 | +60.32% | 11/11 |
| space | 340.100 | 134.933 | +60.33% | 11/11 |
| compiled scheme static http 8 | 1,004.733 | 397.867 | +60.40% | 11/11 |
| compiled scheme static https 8 | 1,007.766 | 396.866 | +60.62% | 11/11 |
| cache string controller | 494.434 | 194.467 | +60.67% | 11/11 |
| import alias 4 | 512.000 | 199.267 | +61.08% | 11/11 |
| import single 4 | 450.217 | 174.800 | +61.17% | 11/11 |
| compiled method dynamic HEAD 32 | 3,180.668 | 1,208.834 | +61.99% | 11/11 |
| text quote end | 4,113.250 | 1,544.166 | +62.46% | 11/11 |
| compiled method static HEAD 32 | 2,662.418 | 998.668 | +62.49% | 11/11 |
| construct wide | 2,354.866 | 880.733 | +62.60% | 11/11 |
| encoding compiled long fragment | 3,804.267 | 1,406.666 | +63.02% | 11/11 |
| host tree priorities | 35,496.526 | 13,020.564 | +63.32% | 11/11 |
| first colon | 377.400 | 138.433 | +63.32% | 11/11 |
| route chain 4 | 423.733 | 155.333 | +63.34% | 11/11 |
| host tree dynamic | 293,298.615 | 107,239.846 | +63.44% | 11/11 |
| absent chain 4 | 418.500 | 152.900 | +63.46% | 11/11 |
| host compiled host static 8 | 774.950 | 280.517 | +63.80% | 11/11 |
| common prefix group | 2,944.266 | 1,064.266 | +63.85% | 11/11 |
| host tree methods | 50,187.894 | 18,082.529 | +63.97% | 11/11 |
| parent | 367.117 | 131.950 | +64.06% | 11/11 |
| add requirements mixed | 375.317 | 134.667 | +64.12% | 11/11 |
| add options wide | 726.066 | 260.067 | +64.18% | 11/11 |
| host tree static | 33,212.340 | 11,825.859 | +64.39% | 11/11 |
| host tree utf8 | 34,213.673 | 12,125.000 | +64.56% | 11/11 |
| host tree defaults | 66,432.692 | 23,487.705 | +64.64% | 11/11 |
| import aliases overlap 16 | 2,460.400 | 862.334 | +64.95% | 11/11 |
| partial | 408.600 | 142.167 | +65.21% | 11/11 |
| set requirements mixed | 412.934 | 143.234 | +65.31% | 11/11 |
| host tree localized | 50,318.904 | 17,425.087 | +65.37% | 11/11 |
| compiled method dynamic PROPFIND 32 | 3,152.082 | 1,076.000 | +65.86% | 11/11 |
| capture groups host many | 7,154.000 | 2,437.316 | +65.93% | 11/11 |
| prefix order eight | 10,460.606 | 3,539.529 | +66.16% | 11/11 |
| set requirements single | 165.116 | 54.400 | +67.05% | 11/11 |
| host tree large | 200,988.808 | 66,056.115 | +67.13% | 11/11 |
| compiled method static POST 32 | 2,599.084 | 849.334 | +67.32% | 11/11 |
| compiled method static PROPFIND 32 | 2,675.916 | 874.250 | +67.33% | 11/11 |
| import aliases disjoint 16 | 2,287.134 | 746.867 | +67.34% | 11/11 |
| iterate 32 | 3,886.134 | 1,268.133 | +67.37% | 11/11 |
| compiled method dynamic POST 32 | 3,204.250 | 1,041.416 | +67.50% | 11/11 |
| compiled method dynamic GET 32 | 3,195.500 | 1,035.832 | +67.58% | 11/11 |
| cache string local | 237.066 | 76.567 | +67.70% | 11/11 |
| host tree shared | 64,535.795 | 20,814.103 | +67.75% | 11/11 |
| path wide | 266.950 | 85.316 | +68.04% | 11/11 |
| new requirements wide | 4,685.365 | 1,477.965 | +68.46% | 11/11 |
| import overlap 16 | 2,807.200 | 872.733 | +68.91% | 11/11 |
| sibling | 331.550 | 102.283 | +69.15% | 11/11 |
| import priority 16 | 2,609.800 | 799.934 | +69.35% | 11/11 |
| set defaults named | 157.266 | 47.717 | +69.66% | 11/11 |
| compiled method static GET 32 | 2,709.416 | 821.834 | +69.67% | 11/11 |
| cache string page | 401.733 | 120.983 | +69.88% | 11/11 |
| import aliases hide 64 | 21,174.679 | 6,371.795 | +69.91% | 11/11 |
| capture groups path many | 6,623.667 | 1,990.667 | +69.95% | 11/11 |
| common prefix optional | 3,702.800 | 1,107.433 | +70.09% | 11/11 |
| import aliases overlap 1024 | 133,898.111 | 39,875.000 | +70.22% | 11/11 |
| set defaults packed | 160.950 | 47.767 | +70.32% | 11/11 |
| compiled scheme dynamic custom 32 | 3,504.082 | 1,034.834 | +70.47% | 11/11 |
| static conflict large | 343,224.385 | 99,753.154 | +70.94% | 11/11 |
| compiled scheme dynamic https 32 | 3,520.084 | 1,022.668 | +70.95% | 11/11 |
| cache string joined | 973.400 | 281.133 | +71.12% | 11/11 |
| other colon | 387.550 | 111.366 | +71.26% | 11/11 |
| compiled scheme dynamic http 32 | 3,532.084 | 1,012.500 | +71.33% | 11/11 |
| import disjoint 16 | 2,653.800 | 752.400 | +71.65% | 11/11 |
| compiled scheme static https 32 | 2,933.250 | 829.082 | +71.74% | 11/11 |
| compiled scheme static custom 32 | 3,036.334 | 857.584 | +71.76% | 11/11 |
| import aliases overlap 64 | 8,470.090 | 2,384.077 | +71.85% | 11/11 |
| replace 32 | 6,265.400 | 1,710.733 | +72.70% | 11/11 |
| compiled scheme static http 32 | 3,011.082 | 821.750 | +72.71% | 11/11 |
| import aliases overlap 256 | 33,975.436 | 9,130.333 | +73.13% | 11/11 |
| set requirements wide | 4,186.032 | 1,107.907 | +73.53% | 11/11 |
| cache export sparse | 775.133 | 203.733 | +73.72% | 11/11 |
| route chain 8 | 880.500 | 229.533 | +73.93% | 11/11 |
| add requirements packed | 440.866 | 114.133 | +74.11% | 11/11 |
| import overlap 1024 | 158,759.333 | 39,944.444 | +74.84% | 11/11 |
| absent chain 8 | 877.733 | 220.200 | +74.91% | 11/11 |
| import aliases restore 64 | 21,415.865 | 5,324.519 | +75.14% | 11/11 |
| import aliases disjoint 1024 | 125,879.667 | 31,222.222 | +75.20% | 11/11 |
| cache export defaults | 830.083 | 205.782 | +75.21% | 11/11 |
| add requirements wide | 3,955.394 | 966.881 | +75.56% | 11/11 |
| set requirements packed | 484.967 | 118.033 | +75.66% | 11/11 |
| import resource 16 | 1,444.133 | 348.800 | +75.85% | 11/11 |
| import aliases disjoint 64 | 7,946.051 | 1,907.321 | +76.00% | 11/11 |
| import aliases disjoint 256 | 31,529.897 | 7,567.308 | +76.00% | 11/11 |
| import overlap 64 | 10,245.462 | 2,447.115 | +76.12% | 11/11 |
| all 32 | 3,379.066 | 791.133 | +76.59% | 11/11 |
| compile aliases 32 | 89,770.750 | 20,968.750 | +76.64% | 11/11 |
| cache string late | 1,309.582 | 305.166 | +76.70% | 11/11 |
| import overlap 256 | 39,237.179 | 9,111.103 | +76.78% | 11/11 |
| deep parent | 958.967 | 220.350 | +77.02% | 11/11 |
| import aliases hide 256 | 106,254.282 | 23,059.846 | +78.30% | 11/11 |
| host compiled mixed static 32 | 2,410.733 | 517.417 | +78.54% | 11/11 |
| host compiled vars static 32 | 2,385.667 | 507.700 | +78.72% | 11/11 |
| cache export sequential | 433.424 | 91.437 | +78.90% | 11/11 |
| import aliases single 16 | 1,116.533 | 231.267 | +79.29% | 11/11 |
| import disjoint 1024 | 152,120.333 | 31,041.667 | +79.59% | 11/11 |
| prefix order last | 37,484.980 | 7,608.844 | +79.70% | 11/11 |
| cycle 128 | 48,225.842 | 9,780.737 | +79.72% | 11/11 |
| import disjoint 64 | 9,652.513 | 1,957.263 | +79.72% | 11/11 |
| prefix order nested | 56,137.019 | 11,373.128 | +79.74% | 11/11 |
| prefix order dynamic | 37,089.978 | 7,488.826 | +79.81% | 11/11 |
| cache export entry | 1,637.255 | 327.263 | +80.01% | 11/11 |
| cache export aliases | 10,965.281 | 2,150.167 | +80.39% | 11/11 |
| add defaults wide | 761.400 | 147.933 | +80.57% | 11/11 |
| prefix order middle | 39,342.408 | 7,629.823 | +80.61% | 11/11 |
| cache export matcher | 27,686.699 | 5,358.173 | +80.65% | 11/11 |
| import alias 16 | 1,345.600 | 256.266 | +80.96% | 11/11 |
| common prefix wide | 35,290.603 | 6,707.263 | +80.99% | 11/11 |
| import disjoint 256 | 37,523.487 | 7,114.333 | +81.04% | 11/11 |
| prefix order wide | 35,517.628 | 6,722.224 | +81.07% | 11/11 |
| cache string binary | 819.579 | 152.911 | +81.34% | 11/11 |
| prefix order first | 40,767.293 | 7,552.721 | +81.47% | 11/11 |
| import aliases restore 256 | 104,485.026 | 19,341.897 | +81.49% | 11/11 |
| cache export generator | 2,310.596 | 427.385 | +81.50% | 11/11 |
| prefix order group | 41,396.739 | 7,569.746 | +81.71% | 11/11 |
| import aliases hide 1024 | 551,050.889 | 100,726.889 | +81.72% | 11/11 |
| prefix order parent | 43,762.681 | 7,935.384 | +81.87% | 11/11 |
| cache string early | 1,324.082 | 239.832 | +81.89% | 11/11 |
| prefix order class | 42,024.754 | 7,575.790 | +81.97% | 11/11 |
| cache string multibyte | 886.954 | 158.214 | +82.16% | 11/11 |
| prefix order escape | 45,720.109 | 8,137.681 | +82.20% | 11/11 |
| prefix order bytes | 45,284.420 | 8,033.210 | +82.26% | 11/11 |
| prefix order utf8 | 45,881.645 | 8,111.413 | +82.32% | 11/11 |
| import single 16 | 1,311.666 | 231.400 | +82.36% | 11/11 |
| host compiled host static 32 | 2,107.766 | 363.416 | +82.76% | 11/11 |
| prefix order barrier | 41,447.768 | 7,038.949 | +83.02% | 11/11 |
| import aliases restore 1024 | 549,217.556 | 88,699.111 | +83.85% | 11/11 |
| import priority 64 | 16,484.506 | 2,654.378 | +83.90% | 11/11 |
| new requirements plain | 3,575.321 | 521.369 | +85.42% | 11/11 |
| cache export ids | 2,431.885 | 308.894 | +87.30% | 11/11 |
| cache string regex | 1,460.750 | 184.916 | +87.34% | 11/11 |
| route chain 32 | 5,218.215 | 649.974 | +87.54% | 11/11 |
| cache export long | 1,558.117 | 193.350 | +87.59% | 11/11 |
| prefix order alphabet | 86,900.177 | 10,766.927 | +87.61% | 11/11 |
| cache string path | 1,566.505 | 194.012 | +87.61% | 11/11 |
| add requirements plain | 2,801.952 | 345.218 | +87.68% | 11/11 |
| absent chain 32 | 4,598.157 | 563.167 | +87.75% | 11/11 |
| iterate 256 | 75,240.923 | 8,856.308 | +88.23% | 11/11 |
| import priority 256 | 86,586.538 | 9,220.077 | +89.35% | 11/11 |
| import resource 64 | 5,048.878 | 535.788 | +89.39% | 11/11 |
| cache string defaults | 2,363.718 | 246.693 | +89.56% | 11/11 |
| import aliases single 64 | 4,099.628 | 412.660 | +89.93% | 11/11 |
| cache string large | 4,487.531 | 431.973 | +90.37% | 11/11 |
| cache string localized | 3,415.865 | 327.125 | +90.42% | 11/11 |
| iterate 1024 | 402,570.158 | 38,396.947 | +90.46% | 11/11 |
| replace 256 | 131,610.577 | 11,989.308 | +90.89% | 11/11 |
| import alias 64 | 4,876.071 | 438.833 | +91.00% | 11/11 |
| import priority 1024 | 472,643.556 | 42,495.333 | +91.01% | 11/11 |
| deep common | 3,252.917 | 283.884 | +91.27% | 11/11 |
| import single 64 | 4,919.872 | 418.269 | +91.50% | 11/11 |
| replace 1024 | 614,041.632 | 50,502.211 | +91.78% | 11/11 |
| cycle 512 | 508,791.700 | 39,987.500 | +92.14% | 11/11 |
| import aliases single 1024 | 65,305.556 | 5,101.778 | +92.19% | 11/11 |
| import aliases single 256 | 15,690.154 | 1,212.615 | +92.27% | 11/11 |
| all 256 | 72,084.397 | 5,529.372 | +92.33% | 11/11 |
| compile aliases 128 | 2,604,218.750 | 191,802.250 | +92.63% | 11/11 |
| set defaults wide | 949.067 | 68.534 | +92.78% | 11/11 |
| import resource 256 | 18,641.026 | 1,320.513 | +92.92% | 11/11 |
| import single 1024 | 77,365.667 | 5,009.222 | +93.53% | 11/11 |
| import single 256 | 18,680.564 | 1,208.333 | +93.53% | 11/11 |
| import resource 1024 | 77,694.444 | 5,004.667 | +93.56% | 11/11 |
| import alias 256 | 18,341.872 | 1,173.077 | +93.60% | 11/11 |
| all 1024 | 382,504.421 | 22,394.737 | +94.15% | 11/11 |
| import alias 1024 | 77,574.111 | 4,055.556 | +94.77% | 11/11 |
| absent chain 128 | 37,793.842 | 1,940.789 | +94.86% | 11/11 |
| set requirements plain | 3,069.981 | 154.782 | +94.96% | 11/11 |
| route chain 128 | 47,070.211 | 2,309.211 | +95.09% | 11/11 |
| common prefix long | 45,574.334 | 2,110.134 | +95.37% | 11/11 |
| route chain 512 | 503,466.600 | 8,495.900 | +98.31% | 11/11 |
| absent chain 512 | 499,566.700 | 8,325.000 | +98.33% | 11/11 |

</details>

### kernel-events

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-events.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| all | 3,520.300 | 3,174.550 | +9.82% | 11/11 |
| observed | 3,317.067 | 2,943.416 | +11.26% | 11/11 |
| response | 2,974.784 | 2,212.000 | +25.64% | 11/11 |
| exception | 3,956.500 | 2,748.850 | +30.52% | 11/11 |
| controller | 3,094.200 | 2,070.600 | +33.08% | 11/11 |
| nested | 5,517.316 | 3,557.067 | +35.53% | 11/11 |
| plain | 2,854.967 | 1,814.033 | +36.46% | 11/11 |
| early | 1,473.166 | 859.000 | +41.69% | 11/11 |

</details>

### kernel-controllers

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-controllers.json)

<details>
<summary>All 11 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| method | 499.700 | 492.050 | +1.53% | 10/11 |
| class | 304.484 | 288.916 | +5.11% | 10/11 |
| allowed | 288.816 | 272.316 | +5.71% | 9/11 |
| class pair | 295.666 | 274.766 | +7.07% | 10/11 |
| pair | 226.934 | 207.700 | +8.48% | 10/11 |
| closure | 173.900 | 156.316 | +10.11% | 11/11 |
| function | 170.634 | 152.950 | +10.36% | 11/11 |
| invokable | 180.416 | 159.617 | +11.53% | 11/11 |
| flag false | 177.167 | 152.950 | +13.67% | 11/11 |
| missing | 54.433 | 46.133 | +15.25% | 11/11 |
| null | 61.067 | 46.166 | +24.40% | 11/11 |

</details>

### kernel-arguments

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-arguments.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| skip variadic | 46.317 | 46.783 | -1.01% | 5/11 |
| missing | 90.184 | 82.550 | +8.46% | 9/11 |
| shadowed | 68.383 | 58.117 | +15.01% | 11/11 |
| empty | 85.733 | 71.833 | +16.21% | 11/11 |
| other class | 141.017 | 113.050 | +19.83% | 11/11 |
| request | 103.600 | 80.217 | +22.57% | 11/11 |
| stringify | 188.500 | 134.467 | +28.66% | 11/11 |
| nullable | 143.050 | 101.883 | +28.78% | 11/11 |
| controller | 4,379.066 | 3,042.717 | +30.52% | 11/11 |
| untyped | 159.117 | 102.817 | +35.38% | 11/11 |
| union | 167.950 | 106.484 | +36.60% | 11/11 |
| string | 182.416 | 103.916 | +43.03% | 11/11 |
| object | 202.433 | 112.300 | +44.52% | 11/11 |
| variadic | 135.583 | 72.517 | +46.51% | 11/11 |
| keys | 136.083 | 71.800 | +47.24% | 11/11 |
| bool | 224.217 | 111.850 | +50.12% | 11/11 |
| float text | 277.117 | 124.483 | +55.08% | 11/11 |
| negative | 264.633 | 112.133 | +57.63% | 11/11 |
| float | 248.183 | 104.200 | +58.01% | 11/11 |
| int | 249.317 | 103.633 | +58.43% | 11/11 |
| padded | 269.050 | 110.333 | +58.99% | 11/11 |

</details>

### kernel-optional-arguments

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-optional-arguments.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| other class | 84.434 | 75.550 | +10.52% | 11/11 |
| no session | 49.566 | 43.400 | +12.44% | 11/11 |
| concrete shadow | 124.400 | 106.934 | +14.04% | 11/11 |
| shadowed | 108.567 | 91.050 | +16.13% | 11/11 |
| null | 78.333 | 58.650 | +25.13% | 11/11 |
| scalar | 78.667 | 58.583 | +25.53% | 11/11 |
| object | 80.366 | 59.650 | +25.78% | 11/11 |
| array | 78.367 | 58.017 | +25.97% | 11/11 |
| nullable | 87.950 | 57.833 | +34.24% | 11/11 |
| untyped | 59.917 | 39.167 | +34.63% | 11/11 |
| concrete | 210.834 | 132.517 | +37.15% | 11/11 |
| ready | 193.334 | 119.917 | +37.97% | 11/11 |
| none | 74.217 | 39.183 | +47.20% | 11/11 |
| variadic | 87.500 | 39.183 | +55.22% | 11/11 |

</details>

### kernel-exception-status

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-exception-status.json)

<details>
<summary>All 16 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| http | 3,931.450 | 3,049.700 | +22.43% | 11/11 |
| replaced | 3,936.866 | 3,052.934 | +22.45% | 11/11 |
| created | 3,364.650 | 2,479.517 | +26.31% | 10/11 |
| client | 3,310.550 | 2,417.650 | +26.97% | 11/11 |
| allowed | 3,342.717 | 2,417.166 | +27.69% | 11/11 |
| server | 3,334.833 | 2,400.566 | +28.02% | 11/11 |
| temporary | 3,378.683 | 2,428.667 | +28.12% | 11/11 |
| redirect | 3,392.566 | 2,438.234 | +28.13% | 11/11 |
| permanent | 3,361.833 | 2,411.950 | +28.25% | 11/11 |
| http redirect | 3,361.533 | 2,410.617 | +28.29% | 11/11 |
| ok | 3,524.917 | 2,510.417 | +28.78% | 11/11 |
| subrequest | 3,526.617 | 2,510.816 | +28.80% | 11/11 |
| multiple | 3,558.667 | 2,503.666 | +29.65% | 11/11 |
| json | 3,564.133 | 2,497.900 | +29.92% | 11/11 |
| not modified | 3,571.550 | 2,492.316 | +30.22% | 11/11 |
| empty | 3,575.650 | 2,478.567 | +30.68% | 11/11 |

</details>

### kernel-resolver-chain

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-resolver-chain.json)

<details>
<summary>All 19 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| custom fallback | 1,241.717 | 1,159.233 | +6.64% | 11/11 |
| default | 1,674.716 | 1,545.800 | +7.70% | 11/11 |
| variadic | 1,504.683 | 1,327.283 | +11.79% | 11/11 |
| named key | 1,202.216 | 996.133 | +17.14% | 11/11 |
| with tail | 2,206.983 | 1,761.417 | +20.19% | 11/11 |
| nullable | 1,077.666 | 850.800 | +21.05% | 11/11 |
| partial | 3,445.083 | 2,701.416 | +21.59% | 11/11 |
| request | 1,225.484 | 894.050 | +27.05% | 11/11 |
| int | 1,230.634 | 883.516 | +28.21% | 11/11 |
| custom first | 970.266 | 693.234 | +28.55% | 11/11 |
| typed | 2,942.267 | 1,872.533 | +36.36% | 11/11 |
| four | 3,787.500 | 2,343.650 | +38.12% | 11/11 |
| custom next | 1,012.450 | 556.566 | +45.03% | 11/11 |
| one | 1,026.267 | 556.700 | +45.75% | 11/11 |
| three | 2,426.500 | 1,178.717 | +51.42% | 11/11 |
| method | 1,922.833 | 895.450 | +53.43% | 11/11 |
| cache | 2,130.183 | 905.517 | +57.49% | 11/11 |
| zero | 278.450 | 117.700 | +57.73% | 11/11 |
| invokable | 2,148.217 | 897.100 | +58.24% | 11/11 |

</details>

### kernel-named-arguments

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-named-arguments.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| zero | 94.567 | 98.900 | -4.58% | 2/11 |
| cached | 29.634 | 30.183 | -1.85% | 2/11 |
| object default | 244.050 | 241.683 | +0.97% | 7/11 |
| method | 188.983 | 151.383 | +19.90% | 11/11 |
| internal | 204.883 | 161.217 | +21.31% | 11/11 |
| one | 187.283 | 140.384 | +25.04% | 11/11 |
| invokable | 192.667 | 143.366 | +25.59% | 11/11 |
| first class | 191.333 | 141.750 | +25.91% | 11/11 |
| keyed tail | 284.783 | 207.533 | +27.13% | 11/11 |
| static | 270.200 | 191.617 | +29.08% | 11/11 |
| variadic | 272.917 | 183.317 | +32.83% | 11/11 |
| references | 273.750 | 177.584 | +35.13% | 11/11 |
| empty tail | 257.100 | 162.600 | +36.76% | 11/11 |
| supplied | 255.033 | 155.500 | +39.03% | 11/11 |
| inherited | 313.167 | 185.700 | +40.70% | 11/11 |
| defaults | 309.617 | 173.466 | +43.97% | 11/11 |
| three | 308.633 | 161.383 | +47.71% | 11/11 |
| sparse | 322.484 | 152.416 | +52.74% | 11/11 |

</details>

### kernel-metadata

HttpKernel · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-metadata.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| closure | 1,276.300 | 1,153.550 | +9.62% | 11/11 |
| method | 808.167 | 681.800 | +15.64% | 11/11 |
| mixed | 1,143.133 | 956.617 | +16.32% | 11/11 |
| variadic | 1,437.033 | 1,197.533 | +16.67% | 11/11 |
| attribute | 856.717 | 666.517 | +22.20% | 11/11 |
| defaults | 847.267 | 644.283 | +23.96% | 11/11 |
| six | 1,671.833 | 1,205.850 | +27.87% | 11/11 |
| three | 1,031.683 | 690.217 | +33.10% | 11/11 |
| invokable | 788.583 | 496.417 | +37.05% | 11/11 |
| function | 486.950 | 301.883 | +38.01% | 11/11 |
| one | 568.750 | 333.350 | +41.39% | 11/11 |
| named | 525.934 | 287.617 | +45.31% | 11/11 |
| zero | 304.316 | 120.684 | +60.34% | 11/11 |
| empty closure | 217.066 | 54.334 | +74.97% | 11/11 |

</details>

### config-resources

Config · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-resources.json)

<details>
<summary>All 12 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| resources stale | 24,241.000 | 24,258.332 | -0.07% | 5/11 |
| resources write | 806,518.360 | 795,443.320 | +1.37% | 7/11 |
| resources select | 26,204.500 | 24,467.000 | +6.63% | 10/11 |
| resources skip | 26,202.168 | 24,126.168 | +7.92% | 11/11 |
| resources exists | 31,438.164 | 27,672.832 | +11.98% | 11/11 |
| resources fresh | 29,306.668 | 25,560.168 | +12.78% | 11/11 |
| resources wide | 19,372.500 | 14,883.033 | +23.17% | 11/11 |
| resources nested | 24,942.250 | 17,068.317 | +31.57% | 11/11 |
| resources file | 301.450 | 202.617 | +32.79% | 11/11 |
| resources private | 20,423.867 | 11,727.017 | +42.58% | 11/11 |
| resources public | 3,364.750 | 1,276.717 | +62.06% | 11/11 |
| resources empty | 148.600 | 52.284 | +64.82% | 11/11 |

</details>

### config-keys

Config · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-keys.json)

<details>
<summary>All 16 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| config empty | 77.284 | 76.433 | +1.10% | 9/11 |
| config rename | 171.533 | 162.800 | +5.09% | 10/11 |
| config partition | 537.550 | 453.567 | +15.62% | 11/11 |
| config single | 120.266 | 99.850 | +16.98% | 10/11 |
| config negative | 2,801.983 | 1,726.434 | +38.39% | 11/11 |
| config long | 10,737.050 | 6,563.867 | +38.87% | 11/11 |
| config xml | 3,061.883 | 1,563.216 | +48.95% | 11/11 |
| config wrap | 3,031.566 | 1,470.034 | +51.51% | 11/11 |
| config plain | 832.017 | 397.100 | +52.27% | 11/11 |
| config normalize | 3,453.616 | 1,587.666 | +54.03% | 11/11 |
| config dashes | 2,409.950 | 1,080.716 | +55.16% | 11/11 |
| config mixed | 954.667 | 381.217 | +60.07% | 11/11 |
| config collisions | 2,807.400 | 1,026.316 | +63.44% | 11/11 |
| config binary | 2,316.183 | 844.400 | +63.54% | 11/11 |
| config sparse | 975.017 | 324.300 | +66.74% | 11/11 |
| config packed | 1,079.967 | 108.350 | +89.97% | 11/11 |

</details>

### config-values

Config · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-values.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| values empty | 85.800 | 80.250 | +6.47% | 9/11 |
| values prototype append | 645.050 | 443.284 | +31.28% | 11/11 |
| values unknown | 844.017 | 422.950 | +49.89% | 11/11 |
| values single | 329.683 | 156.400 | +52.56% | 11/11 |
| values prototype defaults | 551.867 | 256.150 | +53.58% | 11/11 |
| values prototype named | 757.217 | 337.333 | +55.45% | 11/11 |
| values dropped | 553.966 | 217.717 | +60.70% | 11/11 |
| values mixed | 2,998.150 | 568.450 | +81.04% | 11/11 |
| values public | 5,969.900 | 1,104.900 | +81.49% | 11/11 |
| values prototype map | 6,819.167 | 945.867 | +86.13% | 11/11 |
| values boolean | 4,927.400 | 645.450 | +86.90% | 11/11 |
| values sparse | 4,694.817 | 608.733 | +87.03% | 11/11 |
| values scalar | 4,897.417 | 628.700 | +87.16% | 11/11 |
| values variable | 4,753.816 | 597.750 | +87.43% | 11/11 |
| values strings | 6,569.800 | 682.117 | +89.62% | 11/11 |
| values prototype keys | 10,032.850 | 942.634 | +90.60% | 11/11 |
| values prototype list | 7,084.350 | 586.717 | +91.72% | 11/11 |
| values prototype finalize | 5,465.133 | 304.034 | +94.44% | 11/11 |

</details>

### config-defaults

Config · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-defaults.json)

<details>
<summary>All 17 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| defaults empty | 47.967 | 48.800 | -1.74% | 4/11 |
| defaults final empty | 52.233 | 48.733 | +6.70% | 8/11 |
| defaults one | 121.267 | 109.734 | +9.51% | 11/11 |
| defaults final one | 147.317 | 108.950 | +26.04% | 11/11 |
| defaults nested | 2,707.600 | 802.533 | +70.36% | 11/11 |
| defaults absent | 978.100 | 282.833 | +71.08% | 11/11 |
| defaults mixed | 1,591.800 | 447.750 | +71.87% | 11/11 |
| defaults all | 2,144.666 | 586.500 | +72.65% | 11/11 |
| defaults null | 2,150.517 | 573.583 | +73.33% | 11/11 |
| defaults final defaults | 2,958.566 | 722.417 | +75.58% | 11/11 |
| defaults final absent | 1,779.850 | 383.817 | +78.44% | 11/11 |
| defaults public | 4,982.033 | 845.417 | +83.03% | 11/11 |
| defaults final nested | 6,160.050 | 966.200 | +84.32% | 11/11 |
| defaults final mixed | 4,806.133 | 732.683 | +84.76% | 11/11 |
| defaults final present | 6,493.317 | 527.367 | +91.88% | 11/11 |
| defaults final strings | 6,258.434 | 495.550 | +92.08% | 11/11 |
| defaults final numeric | 8,694.900 | 564.700 | +93.51% | 11/11 |

</details>

### config-arrays

Config · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-arrays.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| arrays empty | 48.967 | 46.533 | +4.97% | 9/11 |
| arrays merge single | 127.617 | 121.017 | +5.17% | 11/11 |
| arrays merge empty | 83.150 | 78.467 | +5.63% | 10/11 |
| arrays absent | 67.517 | 59.666 | +11.63% | 11/11 |
| arrays normalize | 482.917 | 417.650 | +13.52% | 11/11 |
| arrays merge auto | 182.850 | 144.267 | +21.10% | 11/11 |
| arrays scalar | 155.984 | 105.283 | +32.50% | 11/11 |
| arrays plural | 131.467 | 86.600 | +34.13% | 11/11 |
| arrays merge public | 910.867 | 593.516 | +34.84% | 11/11 |
| arrays merge mixed | 1,012.683 | 632.517 | +37.54% | 11/11 |
| arrays map | 172.650 | 107.567 | +37.70% | 11/11 |
| arrays wrap | 172.700 | 107.500 | +37.75% | 11/11 |
| arrays merge existing | 1,155.800 | 715.783 | +38.07% | 11/11 |
| arrays merge new | 774.250 | 456.317 | +41.06% | 11/11 |
| arrays list | 162.484 | 94.200 | +42.02% | 11/11 |
| arrays chain | 251.933 | 131.783 | +47.69% | 11/11 |
| arrays many | 3,106.250 | 1,429.767 | +53.97% | 11/11 |
| arrays misses | 567.400 | 170.600 | +69.93% | 11/11 |

</details>

### compile-finalization

DependencyInjection · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/compile-finalization.json)

<details>
<summary>All 30 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| finalize tracked 4 | 33,465.658 | 25,915.250 | +22.56% | 25/31 |
| finalize tracked 64 | 37,356.078 | 25,275.391 | +32.34% | 26/31 |
| finalize sparse 4 | 1,540.875 | 922.651 | +40.12% | 27/31 |
| finalize aliases 4 | 1,620.042 | 956.777 | +40.94% | 27/31 |
| finalize removed 4 | 1,648.180 | 967.006 | +41.33% | 27/31 |
| finalize hidden 4 | 1,492.419 | 873.045 | +41.50% | 28/31 |
| finalize private 4 | 1,656.304 | 962.241 | +41.90% | 30/31 |
| finalize mixed 4 | 1,638.054 | 950.850 | +41.95% | 27/31 |
| finalize numeric 4 | 1,596.815 | 909.646 | +43.03% | 29/31 |
| finalize public 4 | 1,566.239 | 892.053 | +43.04% | 28/31 |
| finalize tracked 256 | 53,953.125 | 29,924.500 | +44.54% | 29/31 |
| finalize sparse 64 | 4,846.969 | 1,604.156 | +66.90% | 30/31 |
| finalize removed 64 | 6,679.016 | 2,102.219 | +68.53% | 30/31 |
| finalize compile 4 | 311,635.531 | 92,713.562 | +70.25% | 30/31 |
| finalize aliases 64 | 5,975.906 | 1,768.891 | +70.40% | 30/31 |
| finalize removed 256 | 22,039.125 | 6,513.062 | +70.45% | 30/31 |
| finalize numeric 64 | 5,688.203 | 1,481.125 | +73.96% | 31/31 |
| finalize sparse 256 | 14,033.875 | 3,606.688 | +74.30% | 30/31 |
| finalize hidden 64 | 3,993.484 | 1,012.359 | +74.65% | 31/31 |
| finalize private 64 | 6,293.031 | 1,525.375 | +75.76% | 30/31 |
| finalize mixed 64 | 6,306.625 | 1,507.781 | +76.09% | 29/31 |
| finalize public 64 | 5,072.891 | 1,211.594 | +76.12% | 30/31 |
| finalize compile 64 | 2,596,562.500 | 608,208.000 | +76.58% | 30/31 |
| finalize aliases 256 | 19,942.625 | 4,619.688 | +76.84% | 31/31 |
| finalize compile 256 | 10,385,750.000 | 2,218,208.000 | +78.64% | 30/31 |
| finalize numeric 256 | 18,140.812 | 3,158.812 | +82.59% | 30/31 |
| finalize private 256 | 20,789.000 | 3,461.000 | +83.35% | 31/31 |
| finalize mixed 256 | 21,114.688 | 3,505.312 | +83.40% | 30/31 |
| finalize public 256 | 15,812.500 | 2,067.750 | +86.92% | 30/31 |
| finalize hidden 256 | 11,562.438 | 1,328.125 | +88.51% | 31/31 |

</details>

### compile-finalization-preload

DependencyInjection · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/compile-finalization-preload.json)

<details>
<summary>All 30 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| finalize tracked 4 | 29,944.380 | 26,156.956 | +12.65% | 24/31 |
| finalize tracked 64 | 36,660.172 | 27,026.703 | +26.28% | 29/31 |
| finalize tracked 256 | 55,361.938 | 33,937.625 | +38.70% | 30/31 |
| finalize sparse 4 | 1,580.379 | 900.150 | +43.04% | 31/31 |
| finalize removed 4 | 1,657.802 | 941.813 | +43.19% | 31/31 |
| finalize hidden 4 | 1,506.351 | 840.307 | +44.22% | 31/31 |
| finalize aliases 4 | 1,616.257 | 891.249 | +44.86% | 31/31 |
| finalize numeric 4 | 1,622.067 | 885.300 | +45.42% | 31/31 |
| finalize private 4 | 1,651.989 | 899.748 | +45.54% | 31/31 |
| finalize mixed 4 | 1,649.920 | 886.026 | +46.30% | 31/31 |
| finalize public 4 | 1,581.497 | 839.385 | +46.92% | 31/31 |
| finalize removed 64 | 6,195.297 | 2,182.219 | +64.78% | 31/31 |
| finalize sparse 64 | 4,647.797 | 1,572.922 | +66.16% | 31/31 |
| finalize compile 4 | 292,520.812 | 94,253.906 | +67.78% | 31/31 |
| finalize removed 256 | 21,815.188 | 6,908.812 | +68.33% | 31/31 |
| finalize aliases 64 | 5,934.250 | 1,724.734 | +70.94% | 31/31 |
| finalize numeric 64 | 5,529.938 | 1,471.453 | +73.39% | 31/31 |
| finalize sparse 256 | 13,895.875 | 3,562.500 | +74.36% | 31/31 |
| finalize hidden 64 | 3,867.172 | 990.219 | +74.39% | 31/31 |
| finalize public 64 | 4,986.906 | 1,258.484 | +74.76% | 31/31 |
| finalize mixed 64 | 6,198.594 | 1,528.625 | +75.34% | 31/31 |
| finalize private 64 | 6,232.469 | 1,515.688 | +75.68% | 31/31 |
| finalize compile 64 | 2,561,854.000 | 596,896.000 | +76.70% | 31/31 |
| finalize aliases 256 | 19,382.938 | 4,403.625 | +77.28% | 31/31 |
| finalize compile 256 | 9,791,854.000 | 2,212,562.500 | +77.40% | 31/31 |
| finalize numeric 256 | 17,640.500 | 3,098.938 | +82.43% | 31/31 |
| finalize mixed 256 | 21,057.375 | 3,367.375 | +84.01% | 31/31 |
| finalize private 256 | 20,739.688 | 3,294.375 | +84.12% | 31/31 |
| finalize public 256 | 15,783.938 | 2,005.062 | +87.30% | 31/31 |
| finalize hidden 256 | 11,333.188 | 1,234.438 | +89.11% | 31/31 |

</details>

### tracked-definitions

DependencyInjection · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/tracked-definitions.json)

<details>
<summary>All 40 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| tracking first 4 | 28,664.996 | 26,592.754 | +7.23% | 24/31 |
| tracking alternate 4 | 30,266.462 | 27,927.250 | +7.73% | 23/31 |
| tracking last 4 | 29,272.260 | 26,164.798 | +10.62% | 26/31 |
| tracking sparse 4 | 29,159.164 | 25,919.790 | +11.11% | 27/31 |
| tracking middle 4 | 28,496.879 | 25,098.873 | +11.92% | 23/31 |
| tracking every16 4 | 29,525.811 | 25,969.496 | +12.04% | 24/31 |
| tracking numeric 4 | 29,596.870 | 25,984.060 | +12.21% | 28/31 |
| tracking ordinary 4 | 27,723.677 | 23,989.298 | +13.47% | 23/31 |
| tracking all 4 | 31,846.509 | 27,268.078 | +14.38% | 25/31 |
| tracking all 64 | 45,911.516 | 39,145.828 | +14.74% | 31/31 |
| tracking all 1024 | 300,104.250 | 253,083.250 | +15.67% | 27/31 |
| tracking all 256 | 99,650.875 | 83,851.562 | +15.85% | 30/31 |
| tracking sparse 64 | 31,738.969 | 26,515.016 | +16.46% | 28/31 |
| tracking alternate 64 | 39,482.406 | 32,750.656 | +17.05% | 27/31 |
| tracking first 64 | 33,424.500 | 27,688.281 | +17.16% | 28/31 |
| tracking alternate 256 | 73,841.062 | 60,416.688 | +18.18% | 28/31 |
| tracking numeric 64 | 33,173.766 | 26,804.656 | +19.20% | 29/31 |
| tracking every16 64 | 34,792.297 | 27,880.906 | +19.86% | 26/31 |
| tracking alternate 1024 | 198,750.000 | 159,146.000 | +19.93% | 28/31 |
| tracking middle 64 | 34,162.797 | 27,177.641 | +20.45% | 27/31 |
| tracking ordinary 64 | 33,698.562 | 26,692.703 | +20.79% | 28/31 |
| tracking last 64 | 33,705.688 | 26,598.312 | +21.09% | 25/31 |
| tracking compile 4 | 810,278.438 | 623,744.875 | +23.02% | 28/31 |
| tracking every16 256 | 52,656.375 | 36,255.250 | +31.15% | 30/31 |
| tracking numeric 256 | 50,353.938 | 34,533.688 | +31.42% | 30/31 |
| tracking sparse 256 | 48,315.062 | 31,195.312 | +35.43% | 29/31 |
| tracking last 256 | 48,132.812 | 30,661.562 | +36.30% | 29/31 |
| tracking middle 256 | 48,317.688 | 30,736.938 | +36.39% | 30/31 |
| tracking first 256 | 48,406.250 | 28,687.625 | +40.74% | 30/31 |
| tracking sparse 1024 | 92,354.000 | 54,333.250 | +41.17% | 27/31 |
| tracking ordinary 256 | 49,260.312 | 28,492.188 | +42.16% | 30/31 |
| tracking numeric 1024 | 116,760.250 | 58,812.500 | +49.63% | 30/31 |
| tracking every16 1024 | 121,333.250 | 59,572.750 | +50.90% | 30/31 |
| tracking compile 64 | 2,115,562.000 | 941,895.500 | +55.48% | 30/31 |
| tracking ordinary 1024 | 111,249.750 | 45,906.250 | +58.74% | 30/31 |
| tracking middle 1024 | 106,219.000 | 43,385.250 | +59.15% | 29/31 |
| tracking first 1024 | 111,562.500 | 45,093.250 | +59.58% | 28/31 |
| tracking last 1024 | 109,104.250 | 43,354.250 | +60.26% | 30/31 |
| tracking compile 256 | 6,488,104.000 | 2,167,645.500 | +66.59% | 31/31 |
| tracking compile 1024 | 23,838,250.000 | 6,740,708.500 | +71.72% | 31/31 |

</details>

### tracked-definitions-preload

DependencyInjection · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/tracked-definitions-preload.json)

<details>
<summary>All 40 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| tracking all 1024 | 292,083.500 | 258,072.750 | +11.64% | 29/31 |
| tracking all 256 | 94,182.250 | 82,546.938 | +12.35% | 31/31 |
| tracking last 4 | 27,230.889 | 23,803.188 | +12.59% | 28/31 |
| tracking numeric 4 | 26,998.485 | 23,503.142 | +12.95% | 28/31 |
| tracking middle 4 | 27,177.896 | 23,626.021 | +13.07% | 31/31 |
| tracking all 4 | 27,990.085 | 24,208.216 | +13.51% | 26/31 |
| tracking first 4 | 27,191.484 | 23,449.354 | +13.76% | 31/31 |
| tracking sparse 4 | 27,003.987 | 23,251.974 | +13.89% | 28/31 |
| tracking all 64 | 44,742.156 | 38,522.109 | +13.90% | 30/31 |
| tracking every16 4 | 26,806.023 | 23,037.342 | +14.06% | 30/31 |
| tracking alternate 4 | 27,297.473 | 23,385.537 | +14.33% | 30/31 |
| tracking alternate 64 | 38,974.031 | 33,172.484 | +14.89% | 31/31 |
| tracking ordinary 4 | 26,456.539 | 22,434.323 | +15.20% | 30/31 |
| tracking alternate 256 | 70,690.062 | 58,664.000 | +17.01% | 30/31 |
| tracking sparse 64 | 31,481.109 | 25,875.000 | +17.81% | 30/31 |
| tracking alternate 1024 | 200,416.500 | 160,740.000 | +19.80% | 30/31 |
| tracking first 64 | 31,767.547 | 25,005.906 | +21.28% | 30/31 |
| tracking numeric 64 | 33,180.297 | 25,945.391 | +21.80% | 31/31 |
| tracking every16 64 | 34,070.953 | 26,407.531 | +22.49% | 31/31 |
| tracking middle 64 | 33,322.328 | 25,445.938 | +23.64% | 30/31 |
| tracking ordinary 64 | 32,446.047 | 24,376.391 | +24.87% | 31/31 |
| tracking last 64 | 33,132.750 | 24,890.547 | +24.88% | 29/31 |
| tracking compile 4 | 756,377.625 | 542,114.625 | +28.33% | 30/31 |
| tracking sparse 256 | 43,854.125 | 30,606.812 | +30.21% | 31/31 |
| tracking numeric 256 | 49,302.062 | 33,890.562 | +31.26% | 31/31 |
| tracking every16 256 | 52,364.500 | 34,341.188 | +34.42% | 31/31 |
| tracking first 256 | 47,192.500 | 29,552.125 | +37.38% | 31/31 |
| tracking last 256 | 47,325.625 | 29,117.062 | +38.48% | 31/31 |
| tracking middle 256 | 48,737.062 | 29,982.000 | +38.48% | 31/31 |
| tracking ordinary 256 | 48,343.625 | 28,158.812 | +41.75% | 31/31 |
| tracking sparse 1024 | 92,354.000 | 50,208.500 | +45.63% | 31/31 |
| tracking numeric 1024 | 111,781.000 | 59,645.500 | +46.64% | 31/31 |
| tracking every16 1024 | 117,718.500 | 61,552.000 | +47.71% | 31/31 |
| tracking last 1024 | 108,375.000 | 47,906.000 | +55.80% | 31/31 |
| tracking compile 64 | 2,093,812.500 | 899,896.000 | +57.02% | 31/31 |
| tracking ordinary 1024 | 109,083.500 | 44,333.000 | +59.36% | 31/31 |
| tracking first 1024 | 107,895.750 | 42,802.000 | +60.33% | 31/31 |
| tracking middle 1024 | 114,979.500 | 44,874.750 | +60.97% | 31/31 |
| tracking compile 256 | 6,232,354.000 | 2,094,812.000 | +66.39% | 31/31 |
| tracking compile 1024 | 22,843,667.000 | 6,645,583.500 | +70.91% | 31/31 |

</details>

### json-controller

JSON controller · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/json-controller.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| invalid | 22,447.967 | 15,766.350 | +29.76% | 11/11 |
| float | 21,860.333 | 15,077.284 | +31.03% | 11/11 |
| item | 22,080.934 | 15,032.517 | +31.92% | 11/11 |
| list | 33,853.083 | 21,410.384 | +36.75% | 11/11 |

</details>

### bundle

FrameworkBundle · 2026-12-23 · [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| warm_boot | 18.262 | 19.973 | -9.37% | 0/11 |
| fpm_boot | 0.142 | 0.150 | -5.74% | 2/11 |
| cold_ten_requests | 51.992 | 53.491 | -2.88% | 2/11 |
| cold_boot | 204.408 | 203.456 | +0.47% | 7/11 |
| fpm_ten_requests | 1.003 | 0.997 | +0.59% | 8/11 |
| warm_ten_requests | 0.995 | 0.985 | +0.99% | 9/11 |

</details>
