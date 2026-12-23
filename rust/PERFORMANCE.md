# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 28/29 | 1 | +26.41% | -74.65% | +49.09% |
| [HttpFoundation](#http-foundation) | 772/785 | 13 | +34.31% | -801.99% | +95.04% |
| [Routing](#routing) | 1101/1102 | 1 | +22.43% | -1.78% | +98.33% |
| [HttpKernel](#kernel-events) | 118/121 | 3 | +28.21% | -4.58% | +74.97% |
| [Config](#config-resources) | 79/81 | 2 | +51.51% | -1.74% | +94.44% |
| [DependencyInjection](#compile-finalization) | 141/141 | 0 | +41.90% | +7.23% | +89.11% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +31.16% | +29.99% | +36.95% |
| [FrameworkBundle](#bundle) | 4/6 | 2 | +9.69% | -12.29% | +28.11% |

## How to read the results

Each case uses the median time per operation for each backend across alternating rounds with OPcache. Time saved is `100 × (1 − Rust median / PHP median)`. Faster pairs count rounds in which the extension took less time. Ties count toward the total only. Small differences can reflect system noise.

The [public call benchmarks](benchmarks/component-calls.php) also time the same branch without the extension in the Branch PHP column. The percentages still compare the extension with the pinned PHP source. In HttpFoundation, `sessionGet` reads Request::getSession() and `sessionAttributeGet` reads Session::get(). Each private range iteration creates a request. Each streaming iteration sends 1,000 rows to an output buffer.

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
| [event-dispatcher](#event-dispatcher) | 2026-12-23 | [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) | 23/23 | +36.74% |
| [http-foundation](#http-foundation) | 2026-12-23 | [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) | 766/766 | +35.10% |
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
| [dispatcher-calls](#dispatcher-calls) | 2026-12-23 | [`08cd28a0ea`](https://github.com/taciclei/symfony/commit/08cd28a0ea07b2f7683c4551e0585287697ea3e9) | 5/6 | +4.49% |
| [foundation-calls](#foundation-calls) | 2026-12-23 | [`7207a92984`](https://github.com/taciclei/symfony/commit/7207a92984129504f22c4439af3db204b926adfa) | 6/19 | -85.17% |
| [container-calls](#container-calls) | 2026-12-23 | [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) | 1/1 | +22.85% |
| [json-controller](#json-controller) | 2026-12-23 | [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) | 4/4 | +31.16% |
| [bundle](#bundle) | 2026-12-23 | [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) | 4/6 | +9.69% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-23 · [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty | 84.258 | 74.638 | +11.42% | 10/11 |
| dispatch 16 | 851.471 | 747.029 | +12.27% | 10/11 |
| dispatch 1 | 150.625 | 131.062 | +12.99% | 11/11 |
| present | 44.996 | 38.571 | +14.28% | 11/11 |
| dispatch 4 | 301.983 | 253.483 | +16.06% | 10/11 |
| missing | 48.821 | 39.871 | +18.33% | 11/11 |
| absent | 50.896 | 40.075 | +21.26% | 11/11 |
| stoppable 1 | 166.329 | 129.829 | +21.94% | 11/11 |
| stoppable 4 | 358.171 | 263.575 | +26.41% | 10/11 |
| stoppable 16 | 1,101.562 | 764.717 | +30.58% | 11/11 |
| priority 4 | 135.621 | 87.404 | +35.55% | 10/11 |
| priority 1 | 136.004 | 86.033 | +36.74% | 11/11 |
| get 1 | 81.121 | 49.729 | +38.70% | 11/11 |
| priority 16 | 141.158 | 86.196 | +38.94% | 11/11 |
| get 4 | 81.275 | 49.417 | +39.20% | 11/11 |
| get 16 | 82.083 | 49.438 | +39.77% | 11/11 |
| argument | 66.963 | 39.204 | +41.45% | 11/11 |
| stopped 1 | 125.992 | 72.908 | +42.13% | 11/11 |
| stopped 16 | 126.008 | 72.546 | +42.43% | 11/11 |
| stopped 4 | 128.471 | 73.792 | +42.56% | 10/11 |
| has 4 | 86.446 | 44.458 | +48.57% | 11/11 |
| has 1 | 86.179 | 44.263 | +48.64% | 11/11 |
| has 16 | 86.912 | 44.250 | +49.09% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-23 · [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| virtual expression | 258.966 | 255.466 | +1.35% | 8/11 |
| virtual attribute | 132.300 | 128.117 | +3.16% | 9/11 |
| statusReference | 50.550 | 48.884 | +3.30% | 10/11 |
| globalsFactory | 1,582.550 | 1,528.233 | +3.43% | 11/11 |
| bodyNoArray | 487.250 | 470.416 | +3.45% | 8/11 |
| missing | 482.567 | 465.634 | +3.51% | 9/11 |
| fixed relative | 115.100 | 111.034 | +3.53% | 9/11 |
| limit override 4 | 1,021.934 | 984.300 | +3.68% | 8/11 |
| bodyEncoding | 910.616 | 871.850 | +4.26% | 8/11 |
| limit empty | 780.000 | 746.633 | +4.28% | 9/11 |
| limit override 64 | 16,326.000 | 15,615.816 | +4.35% | 9/11 |
| matchOverrideMiss | 140.600 | 133.833 | +4.81% | 10/11 |
| missingRequestSession | 313.833 | 296.750 | +5.44% | 11/11 |
| early | 66.050 | 62.383 | +5.55% | 11/11 |
| inputMissing | 46.217 | 43.633 | +5.59% | 8/11 |
| bodySyntaxPayload | 965.634 | 910.750 | +5.68% | 8/11 |
| target create | 169.816 | 160.150 | +5.69% | 10/11 |
| limit override 2 | 514.517 | 484.850 | +5.77% | 10/11 |
| bodySyntax | 945.750 | 890.900 | +5.80% | 9/11 |
| parameterPresentNull | 46.600 | 43.816 | +5.97% | 11/11 |
| inheritedBagHas | 48.700 | 45.767 | +6.02% | 10/11 |
| inputPresentNull | 46.517 | 43.600 | +6.27% | 9/11 |
| matchOverride | 151.050 | 141.400 | +6.39% | 10/11 |
| parameterMissing | 46.666 | 43.600 | +6.57% | 11/11 |
| big-toArray | 535.367 | 499.200 | +6.76% | 9/11 |
| escaped-toArray | 548.983 | 511.567 | +6.82% | 9/11 |
| missingEmptySession | 320.966 | 298.800 | +6.91% | 11/11 |
| limit override 16 | 4,116.567 | 3,829.267 | +6.98% | 10/11 |
| limit peek 1 | 220.634 | 204.816 | +7.17% | 10/11 |
| limit tie 1 | 219.250 | 203.517 | +7.18% | 11/11 |
| readerInheritedUri | 43.200 | 40.083 | +7.21% | 10/11 |
| limit ordinary 1 | 220.183 | 203.933 | +7.38% | 11/11 |
| limit override 1 | 237.950 | 220.067 | +7.52% | 11/11 |
| serverPresent | 47.000 | 43.417 | +7.62% | 9/11 |
| limit blocked 1 | 220.350 | 203.450 | +7.67% | 11/11 |
| readerEmptyCharsets | 44.017 | 40.600 | +7.76% | 11/11 |
| readerEmptyEncodings | 44.250 | 40.784 | +7.83% | 11/11 |
| bodyEncodingPayload | 945.917 | 871.717 | +7.84% | 8/11 |
| alternating hosts | 238.150 | 219.350 | +7.89% | 10/11 |
| bodyScalar | 573.216 | 525.350 | +8.35% | 10/11 |
| matchOverrideAlternate | 291.284 | 266.883 | +8.38% | 9/11 |
| policySetDate | 1,301.183 | 1,190.467 | +8.51% | 10/11 |
| virtual host | 127.783 | 116.833 | +8.57% | 7/11 |
| null-toArray | 514.767 | 470.650 | +8.57% | 11/11 |
| readerEmptyTypes | 44.383 | 40.567 | +8.60% | 11/11 |
| statusReadStream | 39.517 | 36.067 | +8.73% | 11/11 |
| big-getPayload | 566.700 | 516.916 | +8.78% | 8/11 |
| virtual 1 | 124.833 | 113.800 | +8.84% | 10/11 |
| limit timestamps 1 | 244.867 | 223.217 | +8.84% | 11/11 |
| statusRead | 39.666 | 36.150 | +8.86% | 11/11 |
| matchOverrideNumeric | 147.067 | 134.000 | +8.88% | 9/11 |
| statusReadRedirect | 39.633 | 36.050 | +9.04% | 11/11 |
| statusReadJson | 39.466 | 35.833 | +9.21% | 11/11 |
| noCacheDirective | 72.416 | 65.700 | +9.27% | 11/11 |
| bodyScalarPayload | 595.217 | 539.650 | +9.34% | 9/11 |
| false-toArray | 514.467 | 466.083 | +9.40% | 10/11 |
| bodyAsResource | 364.017 | 329.183 | +9.57% | 10/11 |
| globalsGet | 1,207.516 | 1,091.233 | +9.63% | 8/11 |
| statusReadChild | 39.833 | 35.934 | +9.79% | 10/11 |
| fixed sibling | 250.133 | 225.567 | +9.82% | 10/11 |
| readerInheritedLanguages | 69.867 | 62.816 | +10.09% | 10/11 |
| languagesCached | 86.900 | 78.050 | +10.18% | 10/11 |
| pathCached | 46.466 | 41.733 | +10.19% | 11/11 |
| short-toArray | 535.583 | 480.400 | +10.30% | 11/11 |
| stream-toArray | 628.000 | 562.900 | +10.37% | 10/11 |
| limit timestamps 2 | 663.016 | 594.000 | +10.41% | 11/11 |
| escaped-getPayload | 581.767 | 520.600 | +10.51% | 9/11 |
| max-toArray | 555.400 | 496.050 | +10.69% | 11/11 |
| duplicateFormat | 1,105.400 | 987.083 | +10.70% | 8/11 |
| matchMissing | 90.567 | 80.833 | +10.75% | 9/11 |
| policySetEtag | 995.633 | 887.050 | +10.91% | 10/11 |
| mimeList | 72.884 | 64.900 | +10.95% | 11/11 |
| formatWriteList | 71.150 | 63.133 | +11.27% | 11/11 |
| statusCustomForbidden | 40.183 | 35.450 | +11.78% | 10/11 |
| readerAlternatingPaths | 99.667 | 87.883 | +11.82% | 10/11 |
| statusBinaryOk | 40.133 | 35.367 | +11.88% | 11/11 |
| statusReassigned | 83.167 | 73.250 | +11.92% | 11/11 |
| serverMissing | 50.866 | 44.800 | +11.93% | 11/11 |
| parameterDefault | 56.600 | 49.750 | +12.10% | 11/11 |
| readerRequestUri | 42.750 | 37.550 | +12.16% | 11/11 |
| false-getPayload | 552.250 | 484.217 | +12.32% | 9/11 |
| scalar-16-escaped | 457.783 | 400.950 | +12.41% | 11/11 |
| max-getPayload | 589.800 | 516.050 | +12.50% | 9/11 |
| responseOk | 40.383 | 35.333 | +12.51% | 11/11 |
| statusJsonMissing | 40.500 | 35.433 | +12.51% | 11/11 |
| null-getPayload | 549.933 | 480.800 | +12.57% | 10/11 |
| mimeUnknown | 65.783 | 57.467 | +12.64% | 10/11 |
| statusStreamJsonOk | 40.500 | 35.366 | +12.68% | 11/11 |
| readerCharsets | 52.183 | 45.550 | +12.71% | 10/11 |
| relativePassthrough | 61.583 | 53.717 | +12.77% | 9/11 |
| limit timestamps 4 | 1,080.250 | 942.183 | +12.78% | 10/11 |
| baseCached | 43.300 | 37.750 | +12.82% | 11/11 |
| readerAlternatingLanguages | 139.600 | 121.600 | +12.89% | 10/11 |
| globalsParseFallback | 1,840.800 | 1,600.566 | +13.05% | 9/11 |
| header render | 277.817 | 241.483 | +13.08% | 9/11 |
| scalar-16-latin | 427.683 | 371.400 | +13.16% | 11/11 |
| scalar-64-mixed | 467.333 | 405.566 | +13.22% | 11/11 |
| formatWriteString | 81.700 | 70.867 | +13.26% | 10/11 |
| readerInheritedMethod | 51.800 | 44.867 | +13.38% | 9/11 |
| stackCreateEmpty | 80.350 | 69.584 | +13.40% | 11/11 |
| formatListCycle | 191.716 | 165.783 | +13.53% | 11/11 |
| inheritedDirectiveHas | 54.700 | 47.250 | +13.62% | 11/11 |
| localeChildPreserved | 64.933 | 56.066 | +13.66% | 11/11 |
| limit peek 2 | 440.884 | 380.217 | +13.76% | 11/11 |
| short-getPayload | 570.817 | 492.150 | +13.78% | 11/11 |
| readerInheritedPath | 46.533 | 40.100 | +13.82% | 11/11 |
| formatCycle | 202.650 | 174.533 | +13.87% | 11/11 |
| matchOverridePair | 244.400 | 209.950 | +14.10% | 9/11 |
| policyPrivate | 101.366 | 86.867 | +14.30% | 9/11 |
| headerEmpty | 68.783 | 58.850 | +14.44% | 11/11 |
| missingStackSession | 355.467 | 303.934 | +14.50% | 11/11 |
| scalar-16-mixed | 427.917 | 365.700 | +14.54% | 11/11 |
| limit tie 4 | 964.150 | 821.234 | +14.82% | 11/11 |
| matchOverrideMixed | 343.100 | 292.217 | +14.83% | 10/11 |
| scalar-16-ascii | 435.833 | 370.850 | +14.91% | 11/11 |
| bodyForm | 121.516 | 103.367 | +14.94% | 10/11 |
| duplicateOverride | 992.767 | 842.367 | +15.15% | 9/11 |
| limit ordinary 4 | 836.050 | 708.950 | +15.20% | 10/11 |
| stackClone | 112.550 | 95.384 | +15.25% | 11/11 |
| rawDirectiveMiss | 46.400 | 39.317 | +15.27% | 9/11 |
| languageFirst | 80.400 | 68.100 | +15.30% | 11/11 |
| parameterMap | 45.017 | 38.117 | +15.33% | 10/11 |
| inheritedDirectiveGet | 60.383 | 51.067 | +15.43% | 11/11 |
| matchScalar | 94.983 | 80.267 | +15.49% | 10/11 |
| renderHeadersEmpty | 83.750 | 70.767 | +15.50% | 10/11 |
| limit reset 1 | 92.316 | 77.984 | +15.53% | 11/11 |
| policyHasMaxAge | 55.034 | 46.483 | +15.54% | 11/11 |
| limit peek 4 | 844.800 | 712.700 | +15.64% | 11/11 |
| stream-getPayload | 685.167 | 577.500 | +15.71% | 10/11 |
| localePreserved | 65.366 | 55.083 | +15.73% | 10/11 |
| limit tie 2 | 483.050 | 406.884 | +15.77% | 11/11 |
| inputMap | 45.866 | 38.467 | +16.13% | 11/11 |
| factoryInheritedReference | 159.083 | 133.400 | +16.14% | 11/11 |
| rawDirectiveString | 60.967 | 51.100 | +16.18% | 10/11 |
| stackMain0 | 41.767 | 34.900 | +16.44% | 10/11 |
| globalsEmpty | 1,181.400 | 986.700 | +16.48% | 9/11 |
| computedDirectiveString | 59.783 | 49.900 | +16.53% | 11/11 |
| rawDirectiveHit | 54.017 | 45.067 | +16.57% | 10/11 |
| safeCached | 43.217 | 36.050 | +16.58% | 11/11 |
| limit tie 16 | 3,871.367 | 3,229.317 | +16.58% | 10/11 |
| cloneEmpty | 694.534 | 579.050 | +16.63% | 11/11 |
| duplicateNull | 1,048.250 | 873.433 | +16.68% | 10/11 |
| limit ordinary 2 | 446.683 | 372.000 | +16.72% | 11/11 |
| fixed root | 179.583 | 149.484 | +16.76% | 11/11 |
| cloneSharedInput | 717.600 | 595.867 | +16.96% | 11/11 |
| rawDirectiveNumeric | 57.033 | 47.317 | +17.04% | 11/11 |
| safePlainCached | 43.400 | 35.950 | +17.17% | 11/11 |
| readerTypes | 60.984 | 50.466 | +17.25% | 10/11 |
| localeClone | 782.134 | 646.500 | +17.34% | 11/11 |
| policyNoDirective | 50.900 | 42.050 | +17.39% | 11/11 |
| inheritedPopEmpty | 42.066 | 34.733 | +17.43% | 10/11 |
| inheritedEmpty | 42.300 | 34.900 | +17.49% | 8/11 |
| mimeEmpty | 57.950 | 47.800 | +17.52% | 11/11 |
| limit tie 64 | 15,461.666 | 12,752.816 | +17.52% | 11/11 |
| languageAbsent | 76.183 | 62.750 | +17.63% | 10/11 |
| stackAliasedPushPop | 100.450 | 82.700 | +17.67% | 10/11 |
| stack empty | 40.683 | 33.484 | +17.70% | 11/11 |
| statusCustomEmpty | 42.933 | 35.283 | +17.82% | 9/11 |
| inheritedClone | 115.533 | 94.933 | +17.83% | 10/11 |
| methodCached | 46.283 | 38.017 | +17.86% | 11/11 |
| duplicateCached | 993.283 | 815.766 | +17.87% | 10/11 |
| inputInitial | 73.667 | 60.466 | +17.92% | 10/11 |
| factoryInherited | 158.400 | 129.867 | +18.01% | 10/11 |
| relativeSame | 83.600 | 68.517 | +18.04% | 10/11 |
| createGetMerge | 3,275.200 | 2,683.683 | +18.06% | 10/11 |
| responseEmpty | 43.100 | 35.283 | +18.14% | 10/11 |
| duplicateNone | 998.833 | 816.616 | +18.24% | 9/11 |
| limit timestamps 16 | 3,626.550 | 2,963.817 | +18.27% | 11/11 |
| duplicateRoute | 1,082.733 | 884.534 | +18.31% | 11/11 |
| routeInherited | 49.300 | 40.100 | +18.66% | 11/11 |
| fieldList | 107.600 | 87.334 | +18.83% | 11/11 |
| languagesEmpty | 50.216 | 40.750 | +18.85% | 11/11 |
| popEmpty | 42.850 | 34.767 | +18.86% | 11/11 |
| duplicateQuery | 1,095.183 | 888.433 | +18.88% | 11/11 |
| duplicateCookies | 1,091.834 | 885.617 | +18.89% | 10/11 |
| localeExplicit | 111.516 | 90.116 | +19.19% | 9/11 |
| limit timestamps 64 | 13,775.683 | 11,119.667 | +19.28% | 10/11 |
| replyMap | 281.967 | 227.567 | +19.29% | 11/11 |
| pushPop | 100.433 | 80.767 | +19.58% | 9/11 |
| statusAlternating | 108.016 | 86.717 | +19.72% | 10/11 |
| pushPopNested | 100.583 | 80.716 | +19.75% | 10/11 |
| readerIntendedAndReal | 159.616 | 128.067 | +19.77% | 11/11 |
| duplicatePost | 1,090.566 | 874.666 | +19.80% | 10/11 |
| pushPopDeep | 100.517 | 80.450 | +19.96% | 11/11 |
| emptySessionInitialized | 47.084 | 37.633 | +20.07% | 11/11 |
| previousAbsent | 61.400 | 49.050 | +20.11% | 11/11 |
| bodyStream | 151.800 | 121.217 | +20.15% | 10/11 |
| localeDefault | 115.350 | 92.000 | +20.24% | 9/11 |
| readerEncodings | 63.034 | 50.267 | +20.25% | 10/11 |
| cloneSession | 747.250 | 595.583 | +20.30% | 9/11 |
| localeChildExplicit | 112.166 | 89.267 | +20.42% | 11/11 |
| header combine | 195.417 | 155.250 | +20.55% | 11/11 |
| limit peek 16 | 3,298.017 | 2,619.300 | +20.58% | 10/11 |
| localeChangingExplicit | 189.000 | 150.100 | +20.58% | 11/11 |
| cloneThenWrite | 838.283 | 664.900 | +20.68% | 11/11 |
| limit ordinary 16 | 3,277.050 | 2,591.050 | +20.93% | 11/11 |
| limit blocked 2 | 418.717 | 330.400 | +21.09% | 10/11 |
| suffixNull | 37.300 | 29.350 | +21.31% | 11/11 |
| limit ordinary 64 | 12,985.250 | 10,217.200 | +21.32% | 11/11 |
| fieldMissing | 87.550 | 68.867 | +21.34% | 11/11 |
| localeChildDefault | 116.316 | 91.333 | +21.48% | 10/11 |
| limit reset 2 | 112.333 | 88.200 | +21.48% | 11/11 |
| limit peek 64 | 13,038.850 | 10,234.584 | +21.51% | 11/11 |
| cloneHeaders | 812.467 | 637.150 | +21.58% | 10/11 |
| statusCustomInvalid | 45.367 | 35.550 | +21.64% | 11/11 |
| serverOne | 144.017 | 112.833 | +21.65% | 10/11 |
| rawDirectiveFlag | 54.867 | 42.934 | +21.75% | 11/11 |
| routeExplicitDefault | 49.684 | 38.867 | +21.77% | 11/11 |
| matchPrefix | 149.100 | 116.584 | +21.81% | 10/11 |
| statusCustomClient | 45.716 | 35.716 | +21.87% | 10/11 |
| statusCustomServer | 45.734 | 35.717 | +21.90% | 11/11 |
| scalar-64-latin | 464.717 | 362.833 | +21.92% | 11/11 |
| methodDefault | 82.467 | 64.367 | +21.95% | 10/11 |
| stackSparseClone | 121.017 | 94.433 | +21.97% | 11/11 |
| sessionAbsent | 46.483 | 36.250 | +22.01% | 10/11 |
| statusGetter | 45.367 | 35.366 | +22.04% | 11/11 |
| computedDirectiveFlag | 50.200 | 39.117 | +22.08% | 11/11 |
| context | 375.750 | 292.250 | +22.22% | 11/11 |
| localeSetPreserved | 50.700 | 39.400 | +22.29% | 11/11 |
| statusStreamSuccess | 45.716 | 35.500 | +22.35% | 11/11 |
| globalsStore | 1,489.366 | 1,156.366 | +22.36% | 10/11 |
| statusEarlyHints | 45.900 | 35.634 | +22.37% | 11/11 |
| responseServer | 45.667 | 35.433 | +22.41% | 11/11 |
| referencedSessionFactory | 158.383 | 122.767 | +22.49% | 10/11 |
| statusRedirectClass | 45.700 | 35.417 | +22.50% | 11/11 |
| responseRedirectClass | 45.617 | 35.333 | +22.54% | 11/11 |
| limit blocked 4 | 774.167 | 599.300 | +22.59% | 10/11 |
| responseInvalid | 45.616 | 35.300 | +22.62% | 11/11 |
| context fragment | 400.183 | 308.300 | +22.96% | 11/11 |
| computedDirectiveAbsent | 50.516 | 38.916 | +22.96% | 11/11 |
| matchGroup | 158.166 | 121.783 | +23.00% | 10/11 |
| rawDirectiveAbsent | 50.934 | 39.216 | +23.00% | 11/11 |
| responseClient | 45.817 | 35.267 | +23.03% | 10/11 |
| responseSuccess | 45.883 | 35.317 | +23.03% | 11/11 |
| mimeJson | 80.983 | 62.267 | +23.11% | 10/11 |
| override list invalid | 300.783 | 231.134 | +23.16% | 11/11 |
| globalsPost | 1,510.984 | 1,160.800 | +23.18% | 9/11 |
| localeChangingDefault | 195.367 | 149.884 | +23.28% | 11/11 |
| bodyHandle | 72.850 | 55.816 | +23.38% | 10/11 |
| mimeRegistered | 79.584 | 60.916 | +23.46% | 10/11 |
| globalsDerived | 1,491.434 | 1,141.166 | +23.49% | 9/11 |
| duplicateServer | 1,524.650 | 1,166.250 | +23.51% | 11/11 |
| policySetVary | 1,065.467 | 814.883 | +23.52% | 11/11 |
| factoryOther | 288.633 | 220.133 | +23.73% | 11/11 |
| globalsLower | 1,543.884 | 1,177.417 | +23.74% | 10/11 |
| localeSetExplicit | 96.316 | 73.433 | +23.76% | 11/11 |
| scalar-64-escaped | 601.300 | 458.217 | +23.80% | 11/11 |
| preferredNewRoute | 809.733 | 615.833 | +23.95% | 11/11 |
| routeFormatCached | 49.550 | 37.583 | +24.15% | 11/11 |
| float-toArray | 628.333 | 475.850 | +24.27% | 10/11 |
| globalsBinary | 1,512.633 | 1,145.450 | +24.27% | 11/11 |
| globalsReference | 1,513.917 | 1,145.317 | +24.35% | 10/11 |
| factoryMatch | 290.500 | 219.450 | +24.46% | 11/11 |
| methodMixed | 97.333 | 73.383 | +24.61% | 11/11 |
| factoryRequest | 158.183 | 119.183 | +24.65% | 11/11 |
| fileEmpty | 114.350 | 86.033 | +24.76% | 10/11 |
| parameterNull | 56.833 | 42.717 | +24.84% | 11/11 |
| renderNewList | 2,575.100 | 1,929.917 | +25.05% | 11/11 |
| inputMissingArray | 61.466 | 46.033 | +25.11% | 11/11 |
| alternating paths | 273.300 | 204.633 | +25.13% | 11/11 |
| inheritedBagGet | 58.434 | 43.700 | +25.21% | 11/11 |
| inheritedSessionPresent | 49.133 | 36.700 | +25.31% | 11/11 |
| createGetParams | 2,951.184 | 2,203.217 | +25.34% | 11/11 |
| localeSetDefault | 99.017 | 73.917 | +25.35% | 11/11 |
| parameterNullArray | 60.066 | 44.733 | +25.53% | 11/11 |
| responseSharedAge | 117.650 | 87.533 | +25.60% | 11/11 |
| requestEmpty | 1,111.533 | 823.850 | +25.88% | 9/11 |
| localeNew | 1,194.083 | 882.350 | +26.11% | 11/11 |
| virtual 2 | 250.267 | 184.417 | +26.31% | 11/11 |
| renderLarge | 899.800 | 663.000 | +26.32% | 11/11 |
| responseHeadersNew | 1,191.633 | 876.717 | +26.43% | 11/11 |
| preferredAccept | 54.650 | 40.200 | +26.44% | 10/11 |
| preferredRoute | 54.700 | 40.200 | +26.51% | 11/11 |
| stack main | 55.217 | 40.516 | +26.62% | 11/11 |
| factoryAlternating | 373.284 | 273.767 | +26.66% | 11/11 |
| stackSparseMain | 54.250 | 39.783 | +26.67% | 11/11 |
| serverValue | 56.600 | 41.484 | +26.71% | 11/11 |
| localeNewExplicit | 1,300.017 | 951.967 | +26.77% | 11/11 |
| sessionPresent | 49.500 | 36.100 | +27.07% | 10/11 |
| safeNewPlain | 1,265.016 | 921.967 | +27.12% | 11/11 |
| preferredInherited | 54.900 | 40.000 | +27.14% | 11/11 |
| sessionLazy | 49.533 | 36.083 | +27.15% | 10/11 |
| parameterReference | 57.683 | 42.017 | +27.16% | 11/11 |
| fixed fragment | 355.900 | 258.900 | +27.25% | 10/11 |
| methodReset | 156.033 | 113.417 | +27.31% | 11/11 |
| inheritedBagAll | 58.267 | 42.350 | +27.32% | 9/11 |
| stackMain32 | 53.667 | 38.967 | +27.39% | 11/11 |
| duplicateAll | 2,049.150 | 1,485.967 | +27.48% | 10/11 |
| stackMain1 | 53.916 | 39.033 | +27.60% | 11/11 |
| routeFormatNew | 1,169.067 | 846.350 | +27.60% | 11/11 |
| inputArray | 58.883 | 42.600 | +27.65% | 11/11 |
| stackSparseCurrent | 52.867 | 38.233 | +27.68% | 11/11 |
| inheritedSubrequest | 172.217 | 124.366 | +27.78% | 11/11 |
| float-getPayload | 668.650 | 482.033 | +27.91% | 9/11 |
| inheritedMain | 54.300 | 39.100 | +27.99% | 9/11 |
| preferredFreshRoute | 1,215.683 | 875.150 | +28.01% | 11/11 |
| stackMain2 | 54.134 | 38.916 | +28.11% | 11/11 |
| parameterArray | 58.867 | 42.316 | +28.11% | 11/11 |
| stackSparseParent | 57.600 | 41.267 | +28.36% | 11/11 |
| responseNewJson | 3,528.950 | 2,527.850 | +28.37% | 10/11 |
| localeTwoRequests | 283.150 | 202.433 | +28.51% | 11/11 |
| parameterValue | 59.250 | 42.333 | +28.55% | 11/11 |
| networkTrusted | 107.500 | 76.717 | +28.64% | 11/11 |
| stackAliasedArray | 55.067 | 39.267 | +28.69% | 11/11 |
| createEncoded | 3,131.016 | 2,224.533 | +28.95% | 11/11 |
| inheritedCurrent | 57.000 | 40.400 | +29.12% | 10/11 |
| policyRevalidate | 70.400 | 49.800 | +29.26% | 11/11 |
| responseHeadersCase | 359.850 | 254.066 | +29.40% | 11/11 |
| stackParent32 | 56.084 | 39.567 | +29.45% | 11/11 |
| limit blocked 16 | 2,974.750 | 2,097.984 | +29.47% | 11/11 |
| stackRequestSubclass | 57.067 | 40.234 | +29.50% | 11/11 |
| bodyString | 60.066 | 42.250 | +29.66% | 11/11 |
| renderNewInput | 2,487.283 | 1,748.133 | +29.72% | 11/11 |
| virtual 4 | 474.000 | 332.900 | +29.77% | 11/11 |
| etagsPresent | 283.550 | 199.134 | +29.77% | 11/11 |
| bodyBinary | 60.066 | 42.183 | +29.77% | 9/11 |
| factoryNested | 223.834 | 157.117 | +29.81% | 11/11 |
| bodyZero | 60.184 | 42.083 | +30.08% | 11/11 |
| scalar-64-ascii | 511.767 | 357.800 | +30.09% | 11/11 |
| responseNewStatus | 332.500 | 231.833 | +30.28% | 11/11 |
| stackCurrent32 | 56.533 | 39.416 | +30.28% | 11/11 |
| stackParent1 | 53.334 | 37.117 | +30.41% | 11/11 |
| object-64-mixed | 284.950 | 197.850 | +30.57% | 11/11 |
| limit blocked 64 | 11,642.600 | 8,082.034 | +30.58% | 11/11 |
| stackCurrent2 | 56.650 | 39.317 | +30.60% | 11/11 |
| stackParent2 | 56.650 | 39.317 | +30.60% | 11/11 |
| bodyEmpty | 60.100 | 41.666 | +30.67% | 11/11 |
| virtual 32 attributes | 2,607.784 | 1,805.950 | +30.75% | 10/11 |
| etagsEmpty | 167.284 | 115.783 | +30.79% | 11/11 |
| createPatch | 2,800.250 | 1,937.600 | +30.81% | 10/11 |
| createPost | 3,202.067 | 2,214.783 | +30.83% | 10/11 |
| virtual path | 145.183 | 100.400 | +30.85% | 10/11 |
| inheritedParent | 56.733 | 39.217 | +30.88% | 10/11 |
| stackAliasedEntry | 59.150 | 40.834 | +30.97% | 11/11 |
| stackCurrent1 | 56.533 | 39.016 | +30.98% | 11/11 |
| baseScript | 138.817 | 95.683 | +31.07% | 11/11 |
| previousOther | 183.950 | 126.333 | +31.32% | 10/11 |
| inheritedSessionDeferred | 61.884 | 42.300 | +31.65% | 11/11 |
| createPort | 3,556.383 | 2,425.017 | +31.81% | 10/11 |
| inheritedSessionGet | 58.183 | 39.600 | +31.94% | 11/11 |
| object-16-escaped | 281.834 | 191.783 | +31.95% | 11/11 |
| headerOne | 180.217 | 122.583 | +31.98% | 10/11 |
| stackLifecycle | 286.516 | 194.683 | +32.05% | 11/11 |
| createAuth | 3,890.833 | 2,640.700 | +32.13% | 11/11 |
| basePlain | 134.534 | 91.267 | +32.16% | 11/11 |
| factoryStack | 231.434 | 156.717 | +32.28% | 11/11 |
| stackCurrent0 | 51.484 | 34.833 | +32.34% | 11/11 |
| previousMatch | 186.967 | 126.384 | +32.40% | 11/11 |
| createQuery | 3,473.550 | 2,347.350 | +32.42% | 11/11 |
| formatReset | 65.717 | 44.334 | +32.54% | 11/11 |
| virtual 8 | 922.167 | 622.083 | +32.54% | 11/11 |
| stackParent0 | 51.750 | 34.883 | +32.59% | 11/11 |
| createRoot | 2,781.566 | 1,874.717 | +32.60% | 9/11 |
| xmlHttpEmpty | 142.367 | 95.816 | +32.70% | 11/11 |
| previousNullCookie | 185.583 | 124.883 | +32.71% | 11/11 |
| createFragment | 3,472.683 | 2,332.117 | +32.84% | 10/11 |
| formatResetChild | 65.833 | 44.167 | +32.91% | 11/11 |
| globalsFiles | 2,281.267 | 1,529.250 | +32.96% | 10/11 |
| createIpv6 | 3,176.517 | 2,127.300 | +33.03% | 10/11 |
| createAbsolute | 3,509.317 | 2,347.350 | +33.11% | 11/11 |
| fieldContains | 121.566 | 81.300 | +33.12% | 11/11 |
| bodyNewRequest | 1,860.200 | 1,241.767 | +33.25% | 11/11 |
| sessionDeferred | 57.733 | 38.500 | +33.31% | 10/11 |
| scalar-256-mixed | 624.900 | 416.666 | +33.32% | 11/11 |
| scalar-256-latin | 594.933 | 396.633 | +33.33% | 11/11 |
| limit reset 4 | 164.867 | 109.467 | +33.60% | 11/11 |
| responseMutable | 68.917 | 45.683 | +33.71% | 11/11 |
| duplicateFile | 1,931.833 | 1,280.100 | +33.74% | 10/11 |
| sessionGet | 58.450 | 38.684 | +33.82% | 11/11 |
| override list last invalid | 350.350 | 231.684 | +33.87% | 11/11 |
| responseHeadersSend | 390.984 | 258.083 | +33.99% | 11/11 |
| jsonImmutable | 74.350 | 49.067 | +34.01% | 11/11 |
| responseMaxAge | 143.466 | 94.533 | +34.11% | 11/11 |
| matchEarly | 142.433 | 93.833 | +34.12% | 11/11 |
| fieldLower | 107.634 | 70.700 | +34.31% | 11/11 |
| referencedSessionGet | 58.767 | 38.600 | +34.32% | 11/11 |
| xmlHttpHeader | 148.967 | 97.800 | +34.35% | 10/11 |
| createPortRoot | 3,275.784 | 2,148.733 | +34.41% | 11/11 |
| fieldLong | 431.700 | 282.734 | +34.51% | 11/11 |
| routeReset | 107.267 | 70.233 | +34.52% | 11/11 |
| policyImmutable | 74.783 | 48.733 | +34.83% | 11/11 |
| suffixOther | 59.016 | 38.400 | +34.93% | 11/11 |
| createNetwork | 3,132.350 | 2,034.150 | +35.06% | 9/11 |
| readerInheritedCacheable | 64.183 | 41.633 | +35.13% | 11/11 |
| virtual 16 | 1,888.750 | 1,222.600 | +35.27% | 10/11 |
| previousNoCookie | 85.900 | 55.566 | +35.31% | 11/11 |
| object-16-mixed | 254.950 | 164.516 | +35.47% | 11/11 |
| sessionInitialized | 59.684 | 38.500 | +35.49% | 10/11 |
| stackCreate | 221.900 | 143.067 | +35.53% | 11/11 |
| matchMiss | 143.050 | 92.217 | +35.54% | 10/11 |
| fieldStrict | 120.917 | 77.884 | +35.59% | 11/11 |
| fieldAbsent | 98.384 | 63.334 | +35.63% | 11/11 |
| factoryDeferred | 86.133 | 55.417 | +35.66% | 11/11 |
| namedSessionInitialized | 64.783 | 41.667 | +35.68% | 11/11 |
| fieldNumeric | 107.333 | 69.033 | +35.68% | 11/11 |
| uriCheck_many | 6,195.383 | 3,981.734 | +35.73% | 10/11 |
| fieldEmpty | 114.234 | 73.300 | +35.83% | 11/11 |
| methodFirstPredicate | 176.534 | 113.134 | +35.91% | 11/11 |
| renderNewEmpty | 2,207.533 | 1,413.234 | +35.98% | 11/11 |
| routeFormatAbsent | 82.067 | 52.500 | +36.03% | 11/11 |
| object-16-latin | 252.800 | 161.266 | +36.21% | 11/11 |
| path | 149.717 | 95.366 | +36.30% | 9/11 |
| queryEmpty | 100.817 | 64.133 | +36.39% | 10/11 |
| virtual 24 | 2,871.033 | 1,823.217 | +36.50% | 11/11 |
| referencedSessionPresent | 60.616 | 38.383 | +36.68% | 11/11 |
| methodCacheable | 63.117 | 39.966 | +36.68% | 11/11 |
| statusUnknown | 106.350 | 67.283 | +36.73% | 10/11 |
| virtual 32 | 3,871.883 | 2,449.383 | +36.74% | 11/11 |
| fieldNull | 115.350 | 72.967 | +36.74% | 11/11 |
| policyDefaultJson | 4,366.800 | 2,761.583 | +36.76% | 11/11 |
| header render quoted | 346.033 | 218.650 | +36.81% | 11/11 |
| policyNoVary | 146.067 | 92.000 | +37.02% | 10/11 |
| methodIdempotent | 62.933 | 39.550 | +37.16% | 11/11 |
| newPlainPath | 2,039.067 | 1,281.384 | +37.16% | 10/11 |
| fieldPresent | 109.017 | 68.400 | +37.26% | 11/11 |
| matchRoute | 153.700 | 96.150 | +37.44% | 11/11 |
| target empty | 160.084 | 100.033 | +37.51% | 10/11 |
| methodUncacheable | 63.000 | 39.233 | +37.73% | 11/11 |
| policyLastModified | 1,493.650 | 929.867 | +37.75% | 10/11 |
| bodyStreamJson | 313.950 | 195.416 | +37.76% | 11/11 |
| one attribute | 154.150 | 95.650 | +37.95% | 9/11 |
| methodSafe | 63.233 | 39.216 | +37.98% | 11/11 |
| object-16-ascii | 258.650 | 160.400 | +37.99% | 11/11 |
| fieldBinary | 115.066 | 71.350 | +37.99% | 11/11 |
| policyGetDate | 1,495.700 | 926.534 | +38.05% | 11/11 |
| limit reset 16 | 404.784 | 250.566 | +38.10% | 10/11 |
| virtual 48 | 5,756.367 | 3,557.600 | +38.20% | 11/11 |
| fieldGet | 119.383 | 73.516 | +38.42% | 11/11 |
| bodyNested | 563.100 | 346.583 | +38.45% | 11/11 |
| virtual 64 | 8,161.250 | 5,003.067 | +38.70% | 11/11 |
| bodyArray | 243.567 | 148.650 | +38.97% | 11/11 |
| replyList | 139.466 | 85.116 | +38.97% | 11/11 |
| methodUnsafe | 64.750 | 39.483 | +39.02% | 11/11 |
| methodNonIdempotent | 64.550 | 39.350 | +39.04% | 11/11 |
| bodyCollectionPayload | 27,246.017 | 16,571.817 | +39.18% | 11/11 |
| methodReal | 88.267 | 53.667 | +39.20% | 10/11 |
| bodyNoPayload | 185.400 | 112.367 | +39.39% | 10/11 |
| fieldDefault | 110.067 | 66.683 | +39.42% | 11/11 |
| serverEmpty | 80.967 | 49.017 | +39.46% | 10/11 |
| readerInheritedIdempotent | 69.300 | 41.850 | +39.61% | 11/11 |
| renderHeader | 367.467 | 221.783 | +39.65% | 11/11 |
| bodyNestedPayload | 676.250 | 407.283 | +39.77% | 11/11 |
| bodyCollection | 27,522.150 | 16,529.366 | +39.94% | 11/11 |
| bodyStreamPayload | 421.417 | 252.617 | +40.06% | 11/11 |
| statusNamed | 109.217 | 64.650 | +40.81% | 10/11 |
| matchNumeric | 150.067 | 87.900 | +41.43% | 10/11 |
| networkMissingProtocol | 140.384 | 82.150 | +41.48% | 11/11 |
| uriCheck_middle | 3,376.167 | 1,973.733 | +41.54% | 11/11 |
| object-64-escaped | 427.416 | 249.783 | +41.56% | 11/11 |
| uriCheck_last | 3,437.250 | 2,006.116 | +41.64% | 10/11 |
| methodExact | 74.517 | 43.450 | +41.69% | 11/11 |
| responseNoRevalidation | 93.983 | 54.750 | +41.74% | 11/11 |
| scalar-256-escaped | 1,116.800 | 648.800 | +41.91% | 10/11 |
| responseProxyRevalidate | 97.433 | 56.416 | +42.10% | 11/11 |
| stackAlternating | 168.300 | 97.450 | +42.10% | 11/11 |
| requestServer | 2,169.484 | 1,253.567 | +42.22% | 10/11 |
| statusBinary | 105.783 | 61.100 | +42.24% | 10/11 |
| jsonProxyRevalidate | 97.550 | 56.233 | +42.35% | 11/11 |
| routeFormatNull | 80.700 | 46.350 | +42.57% | 11/11 |
| limit reset 64 | 1,350.884 | 774.250 | +42.69% | 11/11 |
| bodyPayload | 356.700 | 204.416 | +42.69% | 11/11 |
| uriCheck_encoded | 3,314.366 | 1,889.417 | +42.99% | 11/11 |
| networkLocal | 132.083 | 75.200 | +43.07% | 11/11 |
| networkMissingIp | 160.066 | 91.050 | +43.12% | 11/11 |
| routeEmptyDefault | 82.933 | 47.133 | +43.17% | 11/11 |
| networkProtocol | 157.084 | 88.767 | +43.49% | 11/11 |
| serverBasic | 762.250 | 430.484 | +43.52% | 11/11 |
| noCachePragma | 160.867 | 90.483 | +43.75% | 11/11 |
| uriCheck_first | 3,082.866 | 1,731.517 | +43.83% | 11/11 |
| uriNewSigner | 3,225.750 | 1,803.816 | +44.08% | 10/11 |
| policySetNotModified | 1,824.800 | 1,015.250 | +44.36% | 11/11 |
| responsePrepareJson | 5,004.166 | 2,782.517 | +44.40% | 10/11 |
| statusEmpty | 100.317 | 55.066 | +45.11% | 10/11 |
| methodFold | 84.117 | 46.000 | +45.31% | 11/11 |
| readerInheritedExact | 85.483 | 46.633 | +45.45% | 11/11 |
| matchAlternate | 299.916 | 163.284 | +45.56% | 11/11 |
| responseCustom | 100.683 | 54.733 | +45.64% | 11/11 |
| check | 3,861.934 | 2,098.917 | +45.65% | 11/11 |
| policyVary | 392.850 | 213.267 | +45.71% | 10/11 |
| preferredFreshAccept | 4,247.334 | 2,300.950 | +45.83% | 11/11 |
| renderNewBody | 3,762.234 | 2,032.050 | +45.99% | 11/11 |
| sessionAlternating | 115.883 | 62.366 | +46.18% | 10/11 |
| readerPredicates | 194.667 | 104.367 | +46.39% | 11/11 |
| policyHasVary | 182.067 | 97.600 | +46.39% | 11/11 |
| policyEtag | 179.767 | 96.100 | +46.54% | 11/11 |
| object-64-latin | 289.150 | 153.850 | +46.79% | 11/11 |
| suffixAbsent | 78.233 | 41.500 | +46.95% | 11/11 |
| long-toArray | 1,248.933 | 657.583 | +47.35% | 10/11 |
| replyContains | 154.933 | 81.550 | +47.36% | 11/11 |
| networkHttps | 196.200 | 103.150 | +47.43% | 11/11 |
| long-getPayload | 1,285.650 | 672.283 | +47.71% | 11/11 |
| uriExactDeadline | 3,010.717 | 1,569.333 | +47.88% | 9/11 |
| renderListCookie | 809.633 | 420.266 | +48.09% | 11/11 |
| networkClients | 201.284 | 104.334 | +48.17% | 11/11 |
| readerNamedPredicate | 87.666 | 45.234 | +48.40% | 11/11 |
| methodForbidden | 295.567 | 150.567 | +49.06% | 11/11 |
| suffixJson | 109.683 | 55.733 | +49.19% | 11/11 |
| methodPost | 265.166 | 134.333 | +49.34% | 11/11 |
| methodBinary | 84.683 | 42.833 | +49.42% | 11/11 |
| networkSecure | 175.600 | 88.617 | +49.53% | 11/11 |
| networkOff | 176.717 | 88.917 | +49.68% | 11/11 |
| responseStatus | 108.283 | 54.467 | +49.70% | 11/11 |
| responseHeadersEtag | 1,305.600 | 654.600 | +49.86% | 11/11 |
| methodOverride | 369.233 | 185.050 | +49.88% | 11/11 |
| methodDifferent | 80.266 | 40.217 | +49.90% | 11/11 |
| inputNull | 86.700 | 43.166 | +50.21% | 11/11 |
| newScheme | 2,845.934 | 1,416.350 | +50.23% | 11/11 |
| newProxyScheme | 2,058.666 | 1,016.083 | +50.64% | 11/11 |
| createMany | 9,022.784 | 4,452.134 | +50.66% | 11/11 |
| responseNewFields | 1,732.533 | 854.633 | +50.67% | 10/11 |
| sessionAlternatingPresence | 122.750 | 60.167 | +50.98% | 11/11 |
| scalar-256-ascii | 767.816 | 376.250 | +51.00% | 11/11 |
| responseHeadersDate | 956.584 | 468.383 | +51.04% | 11/11 |
| policySessionCookie | 975.116 | 476.917 | +51.09% | 11/11 |
| map 1 | 132.000 | 64.550 | +51.10% | 11/11 |
| inputDefault | 94.350 | 45.700 | +51.56% | 11/11 |
| matchSequence | 763.316 | 368.667 | +51.70% | 11/11 |
| object-256-mixed | 442.666 | 213.716 | +51.72% | 11/11 |
| scalar-1024-latin | 1,106.617 | 533.950 | +51.75% | 11/11 |
| newScriptBase | 3,616.700 | 1,727.250 | +52.24% | 11/11 |
| policyAge | 195.334 | 93.217 | +52.28% | 11/11 |
| newPlainUri | 4,738.666 | 2,261.183 | +52.28% | 10/11 |
| methodDispatch | 662.783 | 314.383 | +52.57% | 11/11 |
| matchLate | 247.750 | 117.216 | +52.69% | 11/11 |
| object-256-latin | 424.167 | 199.266 | +53.02% | 11/11 |
| replyGet | 157.583 | 73.983 | +53.05% | 11/11 |
| object-256-escaped | 950.883 | 443.333 | +53.38% | 10/11 |
| replyAlternate | 327.967 | 152.767 | +53.42% | 11/11 |
| responseHeadersExplicit | 2,294.184 | 1,066.950 | +53.49% | 11/11 |
| inputNumeric | 93.850 | 43.433 | +53.72% | 11/11 |
| noCacheEmpty | 157.267 | 72.533 | +53.88% | 11/11 |
| inputLeadingZero | 95.067 | 43.834 | +53.89% | 11/11 |
| policyNewConditional | 3,754.850 | 1,730.566 | +53.91% | 11/11 |
| responseHeadersFields | 1,376.716 | 633.300 | +54.00% | 11/11 |
| inputValue | 93.100 | 42.783 | +54.05% | 11/11 |
| matchPair | 258.967 | 118.967 | +54.06% | 11/11 |
| policySetMaxAge | 1,850.350 | 847.667 | +54.19% | 10/11 |
| inputBinary | 91.116 | 41.700 | +54.23% | 11/11 |
| statusWriteChild | 93.850 | 42.900 | +54.29% | 10/11 |
| renderHeaders | 780.450 | 356.517 | +54.32% | 11/11 |
| networkHttp | 206.617 | 94.334 | +54.34% | 11/11 |
| statusWriteRedirect | 93.700 | 42.733 | +54.39% | 11/11 |
| statusWriteJson | 93.633 | 42.633 | +54.47% | 11/11 |
| statusWriteStream | 93.750 | 42.667 | +54.49% | 10/11 |
| matchMixed | 350.684 | 159.150 | +54.62% | 11/11 |
| statusWrite | 93.783 | 42.516 | +54.67% | 11/11 |
| object-64-ascii | 332.483 | 150.650 | +54.69% | 11/11 |
| scalar-1024-mixed | 1,232.917 | 557.917 | +54.75% | 11/11 |
| uriSign_many | 7,016.966 | 3,174.233 | +54.76% | 11/11 |
| proxyClients | 827.017 | 372.150 | +55.00% | 11/11 |
| policyRemoveImmutable | 1,672.283 | 750.167 | +55.14% | 11/11 |
| replyDefault | 148.900 | 66.684 | +55.22% | 11/11 |
| scalar-1024-escaped | 3,264.217 | 1,444.483 | +55.75% | 11/11 |
| policySetPublic | 1,833.600 | 808.350 | +55.91% | 11/11 |
| proxyClient | 849.484 | 374.400 | +55.93% | 11/11 |
| networkClient | 199.600 | 87.516 | +56.15% | 11/11 |
| expression context | 946.567 | 414.716 | +56.19% | 10/11 |
| inputCast | 132.167 | 57.350 | +56.61% | 11/11 |
| override list sparse | 149.800 | 64.733 | +56.79% | 11/11 |
| preferredEmptyDefault | 133.700 | 57.717 | +56.83% | 11/11 |
| matchMalformed | 930.250 | 401.117 | +56.88% | 11/11 |
| sessionDeep | 121.867 | 52.200 | +57.17% | 11/11 |
| renderNewRepeated | 1,080.967 | 461.233 | +57.33% | 11/11 |
| sessionMain | 122.116 | 52.100 | +57.34% | 11/11 |
| newScriptPath | 3,526.567 | 1,499.717 | +57.47% | 11/11 |
| headerInitial | 617.383 | 262.350 | +57.51% | 10/11 |
| sessionNested | 122.250 | 51.684 | +57.72% | 11/11 |
| policyConditionalHit | 2,423.050 | 1,021.133 | +57.86% | 11/11 |
| globalsHeaders | 7,079.100 | 2,979.033 | +57.92% | 11/11 |
| languageNewEmpty | 2,127.383 | 889.867 | +58.17% | 11/11 |
| preferredNewAccept | 1,952.650 | 815.467 | +58.24% | 11/11 |
| object-1024-escaped | 3,094.717 | 1,286.883 | +58.42% | 11/11 |
| policyNewJson | 7,693.084 | 3,195.816 | +58.46% | 11/11 |
| statusChanging | 178.667 | 73.466 | +58.88% | 10/11 |
| serverHeaders | 537.550 | 220.466 | +58.99% | 11/11 |
| matchExpressions | 1,871.766 | 767.066 | +59.02% | 11/11 |
| matchPlain | 932.016 | 379.750 | +59.26% | 11/11 |
| matchEncoded | 930.767 | 377.584 | +59.43% | 11/11 |
| responseHeadersRender | 1,080.867 | 437.650 | +59.51% | 11/11 |
| serverMany | 2,273.883 | 916.867 | +59.68% | 11/11 |
| matchBinary | 946.367 | 381.466 | +59.69% | 11/11 |
| suffixParams | 142.400 | 57.233 | +59.81% | 11/11 |
| replyPresent | 172.967 | 69.383 | +59.89% | 11/11 |
| proxyHost | 1,047.600 | 419.500 | +59.96% | 11/11 |
| formatContentProblem | 641.200 | 256.467 | +60.00% | 11/11 |
| policyValidator | 197.833 | 79.016 | +60.06% | 10/11 |
| rotated | 5,925.983 | 2,365.134 | +60.09% | 11/11 |
| preferredMissing | 131.583 | 52.400 | +60.18% | 11/11 |
| statusWriteAlternating | 507.183 | 201.950 | +60.18% | 11/11 |
| replyMissing | 166.684 | 66.266 | +60.24% | 11/11 |
| object-3968-escaped | 11,290.250 | 4,486.417 | +60.26% | 11/11 |
| renderNestedCookie | 805.650 | 319.816 | +60.30% | 11/11 |
| target varying age | 3,978.666 | 1,566.967 | +60.62% | 11/11 |
| scalar-3968-escaped | 11,403.967 | 4,484.733 | +60.67% | 11/11 |
| scalar-8192-escaped | 23,238.516 | 9,134.784 | +60.69% | 11/11 |
| proxyScheme | 827.567 | 325.266 | +60.70% | 11/11 |
| object-8192-escaped | 23,237.783 | 9,125.350 | +60.73% | 11/11 |
| proxySecure | 793.650 | 310.033 | +60.94% | 11/11 |
| newScriptUri | 6,570.100 | 2,543.183 | +61.29% | 11/11 |
| renderRepeated | 788.650 | 305.000 | +61.33% | 11/11 |
| override list empty | 93.933 | 35.700 | +61.99% | 11/11 |
| object-1024-latin | 956.883 | 362.750 | +62.09% | 11/11 |
| responseCookieHeaders | 1,918.550 | 725.750 | +62.17% | 11/11 |
| formatContentMissing | 612.216 | 231.150 | +62.24% | 11/11 |
| statusRedirectOther | 196.033 | 73.883 | +62.31% | 11/11 |
| proxyPort | 860.417 | 322.233 | +62.55% | 11/11 |
| policyDefaultHtml | 3,890.634 | 1,449.816 | +62.74% | 11/11 |
| policyNewPrivate | 3,762.667 | 1,386.983 | +63.14% | 11/11 |
| responseLocation | 186.734 | 68.300 | +63.42% | 11/11 |
| newProxyClient | 3,095.517 | 1,129.350 | +63.52% | 11/11 |
| statusRedirectTarget | 187.517 | 68.300 | +63.58% | 11/11 |
| object-1024-mixed | 1,055.784 | 383.767 | +63.65% | 11/11 |
| host | 575.717 | 209.200 | +63.66% | 10/11 |
| inputString | 119.833 | 43.067 | +64.06% | 11/11 |
| uriForScript | 1,460.400 | 523.717 | +64.14% | 11/11 |
| safeNew | 6,052.817 | 2,166.467 | +64.21% | 11/11 |
| renderBinary | 509.700 | 181.683 | +64.35% | 11/11 |
| policyConditionalMiss | 953.100 | 336.466 | +64.70% | 11/11 |
| uriSign_middle | 3,172.533 | 1,116.150 | +64.82% | 11/11 |
| formatNull | 452.216 | 158.033 | +65.05% | 11/11 |
| renderEmpty | 500.017 | 174.500 | +65.10% | 11/11 |
| uriSign_encoded | 3,041.850 | 1,053.750 | +65.36% | 11/11 |
| override list default | 93.867 | 32.417 | +65.47% | 11/11 |
| map 2 | 259.734 | 89.650 | +65.48% | 11/11 |
| formatExchange | 1,044.617 | 360.517 | +65.49% | 11/11 |
| responseNewRender | 2,912.266 | 998.650 | +65.71% | 10/11 |
| formatLastAlias | 498.933 | 170.333 | +65.86% | 11/11 |
| formatJsonApi | 500.866 | 170.784 | +65.90% | 11/11 |
| scalar-3968-latin | 3,151.816 | 1,066.734 | +66.15% | 11/11 |
| wrong version | 5,787.000 | 1,953.766 | +66.24% | 11/11 |
| policyPublic | 279.483 | 94.266 | +66.27% | 11/11 |
| target set | 3,723.017 | 1,254.550 | +66.30% | 11/11 |
| object-3968-latin | 3,084.500 | 1,038.400 | +66.33% | 11/11 |
| uriSign_last | 3,247.400 | 1,092.900 | +66.35% | 11/11 |
| formatJson | 514.366 | 170.800 | +66.79% | 11/11 |
| object-8192-latin | 6,125.734 | 2,004.216 | +67.28% | 11/11 |
| uriPlain | 1,952.317 | 634.183 | +67.52% | 11/11 |
| target remove | 7,978.583 | 2,587.834 | +67.57% | 11/11 |
| policyTtl | 321.583 | 104.084 | +67.63% | 11/11 |
| uriSign_first | 2,712.534 | 873.533 | +67.80% | 11/11 |
| target pair | 15,934.000 | 5,104.434 | +67.97% | 11/11 |
| policyExpired | 322.467 | 102.717 | +68.15% | 11/11 |
| sign | 3,439.816 | 1,095.683 | +68.15% | 11/11 |
| sibling | 2,090.667 | 662.316 | +68.32% | 11/11 |
| scalar-8192-latin | 6,007.500 | 1,857.684 | +69.08% | 10/11 |
| headerMany | 4,439.200 | 1,370.267 | +69.13% | 11/11 |
| networkMissingPort | 312.966 | 96.100 | +69.29% | 11/11 |
| object-3968-mixed | 3,514.200 | 1,064.734 | +69.70% | 11/11 |
| uriLegacyRotation | 4,428.950 | 1,338.667 | +69.77% | 11/11 |
| object-256-ascii | 586.250 | 176.616 | +69.87% | 11/11 |
| networkCustomPort | 358.567 | 107.083 | +70.14% | 11/11 |
| scalar-3968-mixed | 3,628.333 | 1,079.817 | +70.24% | 11/11 |
| override list one | 123.833 | 36.833 | +70.26% | 11/11 |
| relative | 467.416 | 139.000 | +70.26% | 11/11 |
| uriScript | 2,665.650 | 791.184 | +70.32% | 11/11 |
| renderEmptyCookie | 743.850 | 220.733 | +70.33% | 11/11 |
| policyFresh | 333.650 | 98.833 | +70.38% | 11/11 |
| proxyHttpHost | 2,865.750 | 848.400 | +70.40% | 11/11 |
| responsePrepare | 4,371.617 | 1,292.667 | +70.43% | 11/11 |
| responseNoAge | 270.066 | 79.683 | +70.49% | 11/11 |
| uriInvalidSignature | 4,320.983 | 1,268.683 | +70.64% | 11/11 |
| formatUnknown | 556.050 | 162.850 | +70.71% | 11/11 |
| newProxyOrigin | 6,136.733 | 1,796.000 | +70.73% | 11/11 |
| networkIpv6 | 372.433 | 108.984 | +70.74% | 11/11 |
| formatContentJson | 926.167 | 270.900 | +70.75% | 11/11 |
| fallback-toArray | 2,153.816 | 628.367 | +70.83% | 11/11 |
| newProxyHeader | 7,504.850 | 2,189.017 | +70.83% | 11/11 |
| fallback-getPayload | 2,172.683 | 632.284 | +70.90% | 11/11 |
| policyNewShared | 3,719.500 | 1,079.767 | +70.97% | 11/11 |
| object-8192-mixed | 6,958.867 | 2,015.750 | +71.03% | 11/11 |
| relativeParent | 387.050 | 111.666 | +71.15% | 11/11 |
| relativeOutside | 396.984 | 113.717 | +71.35% | 11/11 |
| preferredParseAccept | 8,456.217 | 2,414.950 | +71.44% | 11/11 |
| responseCookie | 489.383 | 139.350 | +71.53% | 11/11 |
| proxyTrusted | 381.416 | 107.950 | +71.70% | 11/11 |
| map 4 | 506.783 | 143.300 | +71.72% | 11/11 |
| policyNoTtl | 295.417 | 82.450 | +72.09% | 11/11 |
| uriPort | 3,023.334 | 837.883 | +72.29% | 11/11 |
| formatSubtype | 675.417 | 186.367 | +72.41% | 11/11 |
| formatBinary | 674.150 | 182.950 | +72.86% | 11/11 |
| scalar-8192-mixed | 7,062.883 | 1,887.767 | +73.27% | 11/11 |
| policySetPrivate | 3,022.917 | 805.900 | +73.34% | 11/11 |
| formatUnknownSuffix | 707.267 | 188.233 | +73.39% | 11/11 |
| policySetSharedMaxAge | 3,260.817 | 854.550 | +73.79% | 11/11 |
| networkServerPort | 385.950 | 101.050 | +73.82% | 11/11 |
| responseCookieRender | 2,051.000 | 536.650 | +73.83% | 11/11 |
| uriForPath | 1,836.567 | 477.600 | +73.99% | 11/11 |
| uriEscaped | 3,559.583 | 909.416 | +74.45% | 11/11 |
| relativeColon | 445.083 | 113.416 | +74.52% | 11/11 |
| networkIpv6Host | 1,069.400 | 269.933 | +74.76% | 11/11 |
| policyNoFresh | 319.633 | 80.650 | +74.77% | 11/11 |
| scalar-1024-ascii | 1,819.383 | 451.950 | +75.16% | 11/11 |
| renderScalarCookies | 847.284 | 210.200 | +75.19% | 11/11 |
| networkSpoof | 1,671.100 | 413.400 | +75.26% | 11/11 |
| override list reference | 166.233 | 40.100 | +75.88% | 11/11 |
| formatExact | 786.816 | 187.733 | +76.14% | 11/11 |
| formatCanonical | 803.750 | 189.100 | +76.47% | 11/11 |
| proxyForwarded | 3,879.033 | 892.550 | +76.99% | 11/11 |
| override list three | 175.534 | 40.300 | +77.04% | 11/11 |
| fragment | 2,153.783 | 491.700 | +77.17% | 11/11 |
| policyNoValidator | 354.267 | 80.867 | +77.17% | 11/11 |
| formatSuffix | 860.083 | 196.116 | +77.20% | 11/11 |
| queryFlag | 523.484 | 118.783 | +77.31% | 11/11 |
| renderBody | 1,245.367 | 282.384 | +77.33% | 11/11 |
| renderMixedCookies | 1,089.884 | 246.833 | +77.35% | 11/11 |
| proxyOrigin | 3,723.517 | 837.866 | +77.50% | 11/11 |
| networkPort | 534.733 | 119.967 | +77.57% | 11/11 |
| languageNewIana | 5,831.650 | 1,297.050 | +77.76% | 11/11 |
| override list binary | 195.984 | 42.300 | +78.42% | 11/11 |
| map 8 | 991.900 | 211.850 | +78.64% | 11/11 |
| querySingle | 729.350 | 154.117 | +78.87% | 11/11 |
| target quoted | 2,271.800 | 479.900 | +78.88% | 11/11 |
| preferredUnknown | 712.650 | 149.434 | +79.03% | 11/11 |
| responseRenderJson | 1,224.067 | 256.417 | +79.05% | 11/11 |
| responseRender | 1,232.500 | 257.467 | +79.11% | 11/11 |
| relativePeer | 392.783 | 81.233 | +79.32% | 11/11 |
| renderNewSorted | 10,319.400 | 2,132.483 | +79.34% | 11/11 |
| networkCustomHost | 1,084.084 | 221.917 | +79.53% | 11/11 |
| newUntrusted | 3,918.567 | 800.500 | +79.57% | 11/11 |
| header split | 2,595.617 | 526.100 | +79.73% | 11/11 |
| policySetOptions | 4,616.933 | 934.967 | +79.75% | 11/11 |
| languageNewList | 12,908.217 | 2,611.866 | +79.77% | 11/11 |
| map 16 | 2,001.683 | 398.783 | +80.08% | 11/11 |
| policyNoValidatorMatch | 683.600 | 134.800 | +80.28% | 11/11 |
| map 24 | 3,068.333 | 585.384 | +80.92% | 11/11 |
| map 32 | 4,129.167 | 783.584 | +81.02% | 11/11 |
| map 48 | 6,085.534 | 1,153.883 | +81.04% | 11/11 |
| target alternate | 2,990.584 | 566.966 | +81.04% | 11/11 |
| target multiple | 2,965.617 | 561.833 | +81.06% | 11/11 |
| languageNewDuplicate | 7,325.833 | 1,373.650 | +81.25% | 11/11 |
| target get | 2,944.767 | 551.334 | +81.28% | 11/11 |
| queryList | 1,668.200 | 305.850 | +81.67% | 11/11 |
| map 64 | 8,611.500 | 1,571.150 | +81.76% | 11/11 |
| queryNormalize | 1,089.716 | 197.233 | +81.90% | 11/11 |
| target has | 2,975.433 | 538.500 | +81.90% | 11/11 |
| target all | 2,937.100 | 529.600 | +81.97% | 11/11 |
| 32 attributes | 3,070.584 | 553.233 | +81.98% | 11/11 |
| override list scalar | 246.800 | 43.867 | +82.23% | 11/11 |
| object-1024-ascii | 1,658.967 | 279.633 | +83.14% | 11/11 |
| absolute | 1,821.333 | 302.716 | +83.38% | 11/11 |
| languageNewChoice | 16,837.550 | 2,759.634 | +83.61% | 11/11 |
| languageNewScript | 9,277.800 | 1,468.116 | +84.18% | 11/11 |
| renderSorted | 6,721.984 | 1,042.450 | +84.49% | 11/11 |
| querySorted | 1,114.383 | 172.583 | +84.51% | 11/11 |
| languageDefault | 982.750 | 151.783 | +84.56% | 11/11 |
| acceptCharsets | 5,118.817 | 785.266 | +84.66% | 11/11 |
| override list many | 1,203.466 | 168.683 | +85.98% | 11/11 |
| readerFirstAccess | 20,909.816 | 2,842.300 | +86.41% | 11/11 |
| networkOrigin | 1,462.383 | 193.017 | +86.80% | 11/11 |
| queryRepeat | 1,333.317 | 170.800 | +87.19% | 11/11 |
| proxyUntrusted | 3,515.750 | 449.333 | +87.22% | 11/11 |
| scalar-3968-ascii | 5,778.066 | 723.650 | +87.48% | 11/11 |
| newForwarded | 17,960.067 | 2,197.050 | +87.77% | 11/11 |
| object-3968-ascii | 5,731.083 | 697.750 | +87.83% | 11/11 |
| acceptValues | 7,189.950 | 866.167 | +87.95% | 11/11 |
| networkHttpHost | 1,238.983 | 148.517 | +88.01% | 11/11 |
| acceptEncodings | 7,250.300 | 835.867 | +88.47% | 11/11 |
| object-8192-ascii | 11,424.033 | 1,262.350 | +88.95% | 11/11 |
| acceptWildcard | 8,334.800 | 873.017 | +89.53% | 11/11 |
| scalar-8192-ascii | 11,530.316 | 1,120.067 | +90.29% | 11/11 |
| languageScriptRegion | 3,328.100 | 191.750 | +94.24% | 11/11 |
| languageScript | 3,713.000 | 209.233 | +94.36% | 11/11 |
| languageMatch | 3,623.217 | 191.000 | +94.73% | 11/11 |
| languageRegion | 3,752.517 | 194.667 | +94.81% | 11/11 |
| languageParent | 3,953.517 | 198.367 | +94.98% | 11/11 |
| languageFallback | 4,050.867 | 200.783 | +95.04% | 11/11 |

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

### dispatcher-calls

EventDispatcher · 2026-12-23 · [`08cd28a0ea`](https://github.com/taciclei/symfony/commit/08cd28a0ea07b2f7683c4551e0585287697ea3e9) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/dispatcher-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| compiledStoppable | 132.963 | 131.887 | 232.213 | -74.65% | 0/11 |
| compiledFourListeners | 238.592 | 244.958 | 237.108 | +0.62% | 7/11 |
| compiledEmpty | 71.525 | 72.162 | 70.121 | +1.96% | 7/11 |
| compiledStopped | 100.804 | 103.200 | 93.733 | +7.01% | 10/11 |
| compiledListener | 117.683 | 120.975 | 109.300 | +7.12% | 11/11 |
| singleListener | 149.121 | 191.417 | 119.333 | +19.98% | 11/11 |

</details>

### foundation-calls

HttpFoundation · 2026-12-23 · [`7207a92984`](https://github.com/taciclei/symfony/commit/7207a92984129504f22c4439af3db204b926adfa) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/foundation-calls.json)

<details>
<summary>All 19 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| eventStreamEmpty | 53.971 | 53.246 | 486.812 | -801.99% | 0/11 |
| eventStreamThree | 217.037 | 222.488 | 1,030.737 | -374.91% | 0/11 |
| responseHeaders | 753.021 | 784.371 | 2,610.346 | -246.65% | 0/11 |
| parameterHookedArray | 115.471 | 139.950 | 344.442 | -198.29% | 0/11 |
| responseMultiHeaders | 1,497.296 | 1,534.825 | 4,464.400 | -198.16% | 0/11 |
| streamJsonObjects1000 | 693,637.500 | 726,954.200 | 1,996,066.700 | -187.77% | 0/11 |
| streamJsonNumbers1000 | 107,008.300 | 110,170.800 | 276,983.350 | -158.84% | 0/11 |
| streamJsonStrings1000 | 112,314.600 | 114,306.250 | 286,118.750 | -154.75% | 0/11 |
| responseCookies | 3,204.604 | 3,260.425 | 7,809.288 | -143.69% | 0/11 |
| parameterHookedError | 412.538 | 497.025 | 763.913 | -85.17% | 0/11 |
| privateRanges | 8,126.625 | 8,482.666 | 11,114.875 | -36.77% | 0/11 |
| streamJsonEmptyArrays1000 | 268,131.250 | 284,833.350 | 297,895.800 | -11.10% | 0/11 |
| sessionAttributeGet | 232.258 | 260.337 | 240.779 | -3.67% | 0/11 |
| streamJsonText1000 | 1,067,822.900 | 1,090,695.850 | 1,033,472.900 | +3.22% | 10/11 |
| streamJsonMap1000 | 561,700.000 | 589,635.400 | 510,760.400 | +9.07% | 11/11 |
| streamJson1000 | 488,441.650 | 519,254.150 | 390,389.550 | +20.07% | 11/11 |
| ipSubnetHit | 260.058 | 267.521 | 188.700 | +27.44% | 11/11 |
| ipSubnetMiss | 265.079 | 277.196 | 181.296 | +31.61% | 11/11 |
| streamJsonNested1000 | 1,004,164.600 | 1,042,204.150 | 588,112.500 | +41.43% | 11/11 |

</details>

### container-calls

DependencyInjection · 2026-12-23 · [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/container-calls.json)

<details>
<summary>All 1 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| sharedService | 58.158 | 106.550 | 44.871 | +22.85% | 11/11 |

</details>

### json-controller

JSON controller · 2026-12-23 · [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/json-controller.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| invalid | 24,265.683 | 16,987.900 | +29.99% | 11/11 |
| float | 23,644.500 | 16,470.616 | +30.34% | 11/11 |
| item | 23,803.417 | 16,189.750 | +31.99% | 11/11 |
| list | 36,652.550 | 23,110.884 | +36.95% | 11/11 |

</details>

### bundle

FrameworkBundle · 2026-12-23 · [`0017999337`](https://github.com/taciclei/symfony/commit/00179993374f46661a68b5f7c82a747f9ba2ede1) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| warm_boot | 19.234 | 21.598 | -12.29% | 2/11 |
| fpm_boot | 0.158 | 0.172 | -9.36% | 3/11 |
| fpm_ten_requests | 1.129 | 1.104 | +2.16% | 8/11 |
| warm_ten_requests | 1.520 | 1.258 | +17.21% | 9/11 |
| cold_ten_requests | 81.294 | 65.377 | +19.58% | 6/11 |
| cold_boot | 359.797 | 258.653 | +28.11% | 7/11 |

</details>
