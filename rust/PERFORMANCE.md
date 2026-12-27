# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 26/29 | 3 | +28.91% | -45.07% | +51.87% |
| [HttpFoundation](#http-foundation) | 783/787 | 4 | +35.33% | -35.93% | +95.33% |
| [Routing](#routing) | 1096/1102 | 6 | +25.41% | -12.27% | +98.31% |
| [HttpKernel](#kernel-events) | 119/121 | 2 | +28.81% | -6.55% | +75.37% |
| [Config](#config-resources) | 80/81 | 1 | +51.41% | -0.69% | +94.59% |
| [DependencyInjection](#compile-finalization) | 495/497 | 2 | +39.50% | -0.75% | +91.62% |
| [Serializer](#serializer-calls) | 15/15 | 0 | +82.69% | +60.65% | +94.37% |
| [Validator](#validator-calls) | 7/8 | 1 | +90.02% | -0.55% | +96.79% |
| [PropertyAccess](#property-calls) | 4/4 | 0 | +31.72% | +0.01% | +81.35% |
| [Yaml](#yaml-calls) | 3/4 | 1 | +47.37% | -0.45% | +96.05% |
| [JsonPath](#json-path-calls) | 8/8 | 0 | +68.62% | +1.51% | +86.69% |
| [JsonStreamer](#json-streamer-calls) | 6/6 | 0 | +52.25% | +24.65% | +54.36% |
| [Mime](#mime-calls) | 5/5 | 0 | +39.00% | +22.93% | +91.47% |
| [ErrorHandler](#error-calls) | 3/3 | 0 | +38.28% | +26.62% | +62.58% |
| [ObjectMapper](#object-mapper-calls) | 7/7 | 0 | +86.04% | +53.20% | +91.31% |
| [Uid](#uid-calls) | 8/8 | 0 | +69.65% | +20.48% | +86.40% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +40.75% | +38.63% | +45.52% |
| [FrameworkBundle](#bundle) | 3/6 | 3 | -1.06% | -10.70% | +14.68% |

## How to read the results

Each case uses the median time per operation for each backend across alternating rounds with OPcache. Time saved is `100 × (1 − Rust median / PHP median)`. Faster pairs count rounds in which the extension took less time. Ties count toward the total only. Small differences can reflect system noise.

The public call benchmarks of [components](benchmarks/component-calls.php) and [JSON APIs](benchmarks/api-calls.php) also time the same branch without the extension in the Branch PHP column. The percentages still compare the extension with the pinned PHP source. In HttpFoundation, `sessionGet` reads Request::getSession() and `sessionAttributeGet` reads Session::get(). The Serializer cases include the messages of Messenger. Each private range iteration creates a request. Each streaming iteration sends 1,000 rows to an output buffer.

The summary gives each case equal weight. It estimates neither application traffic nor total time saved. Controls and slower cases stay in the report. The iteration budget can be scaled by the workload. DependencyInjection covers compilation, resource tracking and public service queries with and without compiler preload. The availability suites call `has()` and `initialized()`. The service suites call `get()`. The locator suites exercise generated service maps. The factory suites read live closures, type maps and errors. Runtime locators measure construction by the builder. Expression factories resolve deferred arguments. Locator dumps cover fresh and cached maps and complete containers.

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
| [event-dispatcher](#event-dispatcher) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 23/23 | +38.45% |
| [http-foundation](#http-foundation) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 766/766 | +35.82% |
| [routing](#routing) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 1096/1102 | +25.41% |
| [kernel-events](#kernel-events) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 8/8 | +31.58% |
| [kernel-controllers](#kernel-controllers) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 11/11 | +9.37% |
| [kernel-arguments](#kernel-arguments) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 20/21 | +36.38% |
| [kernel-optional-arguments](#kernel-optional-arguments) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 14/14 | +25.84% |
| [kernel-exception-status](#kernel-exception-status) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 16/16 | +28.77% |
| [kernel-resolver-chain](#kernel-resolver-chain) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 19/19 | +29.34% |
| [kernel-named-arguments](#kernel-named-arguments) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 17/18 | +34.18% |
| [kernel-metadata](#kernel-metadata) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 14/14 | +29.96% |
| [config-resources](#config-resources) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 11/12 | +21.78% |
| [config-keys](#config-keys) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 16/16 | +50.84% |
| [config-values](#config-values) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 18/18 | +83.62% |
| [config-defaults](#config-defaults) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 17/17 | +72.32% |
| [config-arrays](#config-arrays) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 18/18 | +36.93% |
| [compile-finalization](#compile-finalization) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 30/30 | +69.31% |
| [compile-finalization-preload](#compile-finalization-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 30/30 | +69.91% |
| [tracked-definitions](#tracked-definitions) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 40/40 | +28.13% |
| [tracked-definitions-preload](#tracked-definitions-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 40/40 | +27.69% |
| [container-availability](#container-availability) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 26/26 | +50.07% |
| [container-availability-preload](#container-availability-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 26/26 | +38.28% |
| [container-service](#container-service) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 20/20 | +34.44% |
| [container-service-preload](#container-service-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 20/20 | +22.25% |
| [container-recovery](#container-recovery) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 10/10 | +11.91% |
| [container-recovery-preload](#container-recovery-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 10/10 | +7.32% |
| [container-locator](#container-locator) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 14/15 | +46.90% |
| [container-locator-preload](#container-locator-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 14/15 | +46.89% |
| [container-factory](#container-factory) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 17/17 | +30.73% |
| [container-factory-preload](#container-factory-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 17/17 | +32.37% |
| [container-runtime-locators](#container-runtime-locators) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 24/24 | +36.86% |
| [container-runtime-locators-preload](#container-runtime-locators-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 24/24 | +37.26% |
| [container-expression-factories](#container-expression-factories) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 24/24 | +10.33% |
| [container-expression-factories-preload](#container-expression-factories-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 24/24 | +6.18% |
| [container-locator-dumps](#container-locator-dumps) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 42/42 | +80.07% |
| [container-locator-dumps-preload](#container-locator-dumps-preload) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 42/42 | +80.17% |
| [dispatcher-calls](#dispatcher-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/6 | +1.25% |
| [foundation-calls](#foundation-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 17/21 | +12.83% |
| [container-calls](#container-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 1/1 | +21.44% |
| [serializer-calls](#serializer-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 15/15 | +82.69% |
| [validator-calls](#validator-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 7/8 | +90.02% |
| [property-calls](#property-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 4/4 | +31.72% |
| [yaml-calls](#yaml-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/4 | +47.37% |
| [json-path-calls](#json-path-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 8/8 | +68.62% |
| [json-streamer-calls](#json-streamer-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 6/6 | +52.25% |
| [mime-calls](#mime-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 5/5 | +39.00% |
| [error-calls](#error-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/3 | +38.28% |
| [object-mapper-calls](#object-mapper-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 7/7 | +86.04% |
| [uid-calls](#uid-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 8/8 | +69.65% |
| [json-controller](#json-controller) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 4/4 | +40.75% |
| [bundle](#bundle) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/6 | -1.06% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty | 81.950 | 75.662 | +7.67% | 11/11 |
| dispatch 16 | 826.913 | 726.846 | +12.10% | 11/11 |
| dispatch 1 | 149.625 | 127.904 | +14.52% | 11/11 |
| present | 44.750 | 37.908 | +15.29% | 11/11 |
| dispatch 4 | 297.317 | 251.425 | +15.44% | 11/11 |
| missing | 48.321 | 38.629 | +20.06% | 11/11 |
| stoppable 1 | 164.517 | 129.825 | +21.09% | 11/11 |
| absent | 50.200 | 39.271 | +21.77% | 11/11 |
| stoppable 4 | 356.325 | 253.308 | +28.91% | 11/11 |
| stoppable 16 | 1,067.675 | 739.642 | +30.72% | 11/11 |
| priority 4 | 133.725 | 83.208 | +37.78% | 11/11 |
| priority 16 | 133.558 | 82.208 | +38.45% | 11/11 |
| stopped 4 | 122.475 | 75.208 | +38.59% | 11/11 |
| stopped 1 | 124.213 | 75.638 | +39.11% | 11/11 |
| priority 1 | 134.092 | 81.479 | +39.24% | 11/11 |
| stopped 16 | 124.721 | 75.263 | +39.66% | 11/11 |
| get 4 | 79.721 | 48.004 | +39.78% | 11/11 |
| get 16 | 79.771 | 47.871 | +39.99% | 11/11 |
| get 1 | 80.508 | 46.967 | +41.66% | 11/11 |
| argument | 65.529 | 38.025 | +41.97% | 11/11 |
| has 4 | 83.400 | 41.504 | +50.23% | 11/11 |
| has 16 | 85.375 | 41.812 | +51.02% | 11/11 |
| has 1 | 85.033 | 40.925 | +51.87% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| virtual expression | 249.967 | 248.884 | +0.43% | 7/11 |
| virtual attribute | 128.300 | 127.450 | +0.66% | 7/11 |
| missing | 475.767 | 460.917 | +3.12% | 9/11 |
| statusReference | 50.683 | 49.050 | +3.22% | 11/11 |
| limit override 2 | 496.050 | 478.784 | +3.48% | 11/11 |
| readerInheritedUri | 41.483 | 40.017 | +3.53% | 10/11 |
| readerInheritedPath | 45.284 | 43.667 | +3.57% | 10/11 |
| limit empty | 765.284 | 736.700 | +3.74% | 10/11 |
| renderHeadersEmpty | 82.400 | 79.083 | +4.03% | 10/11 |
| bodyEncoding | 889.884 | 853.367 | +4.10% | 11/11 |
| inheritedBagHas | 47.383 | 45.250 | +4.50% | 9/11 |
| limit override 4 | 1,005.150 | 957.450 | +4.75% | 10/11 |
| limit override 16 | 4,002.000 | 3,811.533 | +4.76% | 11/11 |
| fixed relative | 113.800 | 108.300 | +4.83% | 11/11 |
| inputMissing | 45.600 | 43.334 | +4.97% | 11/11 |
| inputPresentNull | 45.683 | 43.316 | +5.18% | 11/11 |
| serverPresent | 45.083 | 42.733 | +5.21% | 10/11 |
| early | 65.150 | 61.367 | +5.81% | 11/11 |
| escaped-toArray | 529.766 | 498.433 | +5.91% | 11/11 |
| duplicateNull | 1,011.166 | 950.033 | +6.05% | 11/11 |
| limit override 64 | 15,926.500 | 14,960.434 | +6.07% | 11/11 |
| readerEmptyTypes | 42.967 | 40.267 | +6.28% | 10/11 |
| readerEmptyEncodings | 42.967 | 40.233 | +6.36% | 11/11 |
| duplicateOverride | 970.050 | 906.784 | +6.52% | 11/11 |
| big-toArray | 522.866 | 488.650 | +6.54% | 11/11 |
| missingRequestSession | 310.383 | 289.667 | +6.67% | 11/11 |
| bodyNoArray | 486.066 | 453.384 | +6.72% | 11/11 |
| limit override 1 | 235.800 | 219.733 | +6.81% | 11/11 |
| limit peek 1 | 217.684 | 202.750 | +6.86% | 11/11 |
| readerEmptyCharsets | 43.266 | 40.283 | +6.89% | 10/11 |
| target create | 169.150 | 157.150 | +7.09% | 11/11 |
| limit tie 1 | 218.984 | 202.800 | +7.39% | 11/11 |
| limit blocked 1 | 218.116 | 201.950 | +7.41% | 11/11 |
| matchOverrideMiss | 138.466 | 128.150 | +7.45% | 10/11 |
| parameterMissing | 46.533 | 43.033 | +7.52% | 11/11 |
| cloneEmpty | 684.533 | 633.016 | +7.53% | 10/11 |
| localeClone | 766.534 | 707.916 | +7.65% | 11/11 |
| limit ordinary 1 | 219.784 | 202.784 | +7.73% | 11/11 |
| bodySyntax | 923.184 | 849.066 | +8.03% | 11/11 |
| bodyAsResource | 365.650 | 336.266 | +8.04% | 11/11 |
| limit timestamps 1 | 237.050 | 217.700 | +8.16% | 11/11 |
| parameterPresentNull | 46.617 | 42.800 | +8.19% | 11/11 |
| cloneSharedInput | 701.117 | 642.917 | +8.30% | 11/11 |
| languagesCached | 85.500 | 78.384 | +8.32% | 11/11 |
| matchOverride | 149.034 | 136.550 | +8.38% | 11/11 |
| limit timestamps 2 | 641.266 | 587.300 | +8.42% | 11/11 |
| statusReadChild | 39.117 | 35.783 | +8.52% | 10/11 |
| bodySyntaxPayload | 950.083 | 866.683 | +8.78% | 11/11 |
| missingEmptySession | 321.384 | 292.983 | +8.84% | 11/11 |
| statusReadJson | 39.367 | 35.867 | +8.89% | 11/11 |
| statusRead | 39.316 | 35.733 | +9.11% | 11/11 |
| globalsGet | 1,173.983 | 1,066.917 | +9.12% | 11/11 |
| bodyEncodingPayload | 928.233 | 843.100 | +9.17% | 11/11 |
| matchOverrideNumeric | 142.033 | 128.950 | +9.21% | 11/11 |
| cloneSession | 723.167 | 656.133 | +9.27% | 11/11 |
| policySetDate | 1,296.400 | 1,173.767 | +9.46% | 11/11 |
| mimeList | 70.150 | 63.417 | +9.60% | 11/11 |
| virtual 1 | 121.034 | 109.317 | +9.68% | 11/11 |
| bodyScalar | 558.100 | 502.750 | +9.92% | 11/11 |
| duplicateFormat | 1,096.350 | 987.234 | +9.95% | 11/11 |
| statusReadRedirect | 39.733 | 35.767 | +9.98% | 10/11 |
| statusReadStream | 39.700 | 35.733 | +9.99% | 10/11 |
| escaped-getPayload | 566.083 | 508.683 | +10.14% | 11/11 |
| readerInheritedLanguages | 71.417 | 63.866 | +10.57% | 10/11 |
| parameterDefault | 54.850 | 49.033 | +10.60% | 10/11 |
| short-toArray | 518.750 | 463.384 | +10.67% | 11/11 |
| duplicateCached | 946.083 | 844.417 | +10.75% | 11/11 |
| duplicateCookies | 1,073.450 | 957.066 | +10.84% | 11/11 |
| big-getPayload | 549.433 | 488.933 | +11.01% | 11/11 |
| null-toArray | 515.433 | 458.484 | +11.05% | 11/11 |
| duplicateQuery | 1,065.467 | 947.733 | +11.05% | 11/11 |
| matchOverrideAlternate | 284.983 | 253.200 | +11.15% | 11/11 |
| statusBinaryOk | 39.067 | 34.683 | +11.22% | 11/11 |
| pathCached | 46.050 | 40.834 | +11.33% | 11/11 |
| serverMissing | 49.383 | 43.634 | +11.64% | 11/11 |
| globalsParseFallback | 1,795.683 | 1,585.084 | +11.73% | 11/11 |
| readerCharsets | 51.167 | 44.933 | +12.18% | 11/11 |
| cloneHeaders | 797.617 | 700.033 | +12.23% | 11/11 |
| statusReassigned | 83.100 | 72.900 | +12.27% | 11/11 |
| readerRequestUri | 42.733 | 37.467 | +12.32% | 11/11 |
| readerAlternatingPaths | 98.517 | 86.350 | +12.35% | 11/11 |
| stream-toArray | 625.600 | 548.100 | +12.39% | 11/11 |
| statusJsonMissing | 40.517 | 35.484 | +12.42% | 11/11 |
| short-getPayload | 550.317 | 481.033 | +12.59% | 11/11 |
| cloneThenWrite | 833.083 | 728.100 | +12.60% | 11/11 |
| max-toArray | 548.900 | 479.100 | +12.72% | 11/11 |
| missingStackSession | 346.333 | 302.250 | +12.73% | 11/11 |
| duplicateRoute | 1,078.600 | 940.400 | +12.81% | 11/11 |
| false-toArray | 514.050 | 447.983 | +12.85% | 11/11 |
| virtual host | 123.050 | 107.200 | +12.88% | 11/11 |
| bodyScalarPayload | 595.800 | 518.917 | +12.90% | 11/11 |
| fixed sibling | 246.817 | 214.800 | +12.97% | 11/11 |
| baseCached | 42.850 | 37.267 | +13.03% | 11/11 |
| stackCreateEmpty | 80.066 | 69.517 | +13.18% | 11/11 |
| duplicatePost | 1,074.617 | 932.266 | +13.25% | 11/11 |
| false-getPayload | 534.017 | 463.167 | +13.27% | 11/11 |
| policySetEtag | 973.850 | 844.550 | +13.28% | 11/11 |
| scalar-16-escaped | 441.950 | 383.117 | +13.31% | 11/11 |
| languageFirst | 78.584 | 68.100 | +13.34% | 11/11 |
| statusCustomForbidden | 39.917 | 34.566 | +13.40% | 11/11 |
| duplicateNone | 985.750 | 853.000 | +13.47% | 11/11 |
| scalar-16-latin | 417.317 | 360.133 | +13.70% | 11/11 |
| statusStreamJsonOk | 40.084 | 34.566 | +13.76% | 11/11 |
| readerInheritedMethod | 50.450 | 43.450 | +13.88% | 11/11 |
| matchMissing | 90.100 | 77.550 | +13.93% | 11/11 |
| noCacheDirective | 72.216 | 62.050 | +14.08% | 11/11 |
| limit timestamps 4 | 1,072.866 | 921.567 | +14.10% | 11/11 |
| mimeUnknown | 63.517 | 54.500 | +14.20% | 11/11 |
| responseOk | 40.183 | 34.400 | +14.39% | 11/11 |
| preferredNewRoute | 782.383 | 666.966 | +14.75% | 11/11 |
| null-getPayload | 539.983 | 460.116 | +14.79% | 11/11 |
| inputMap | 44.500 | 37.917 | +14.79% | 11/11 |
| scalar-64-mixed | 451.300 | 384.533 | +14.79% | 11/11 |
| readerAlternatingLanguages | 139.167 | 118.517 | +14.84% | 11/11 |
| mimeEmpty | 55.817 | 47.517 | +14.87% | 9/11 |
| matchOverridePair | 235.933 | 200.817 | +14.88% | 11/11 |
| relativePassthrough | 61.000 | 51.784 | +15.11% | 11/11 |
| bodyForm | 118.650 | 100.700 | +15.13% | 11/11 |
| policyHasMaxAge | 54.000 | 45.734 | +15.31% | 11/11 |
| alternating hosts | 231.600 | 196.033 | +15.36% | 11/11 |
| limit reset 1 | 91.333 | 77.267 | +15.40% | 11/11 |
| inheritedDirectiveHas | 54.217 | 45.866 | +15.40% | 11/11 |
| headerEmpty | 68.450 | 57.833 | +15.51% | 11/11 |
| globalsEmpty | 1,160.466 | 979.283 | +15.61% | 11/11 |
| formatWriteString | 81.300 | 68.567 | +15.66% | 11/11 |
| max-getPayload | 588.250 | 495.850 | +15.71% | 11/11 |
| localePreserved | 62.633 | 52.767 | +15.75% | 11/11 |
| stackClone | 110.817 | 93.317 | +15.79% | 11/11 |
| stream-getPayload | 661.550 | 556.766 | +15.84% | 11/11 |
| rawDirectiveString | 59.367 | 49.933 | +15.89% | 11/11 |
| limit ordinary 2 | 427.167 | 359.250 | +15.90% | 11/11 |
| matchScalar | 94.917 | 79.817 | +15.91% | 11/11 |
| rawDirectiveHit | 52.900 | 44.416 | +16.04% | 11/11 |
| formatWriteList | 70.267 | 58.850 | +16.25% | 11/11 |
| limit peek 2 | 434.033 | 363.333 | +16.29% | 11/11 |
| fixed root | 174.734 | 146.266 | +16.29% | 11/11 |
| scalar-16-mixed | 426.867 | 357.034 | +16.36% | 11/11 |
| inheritedDirectiveGet | 59.733 | 49.933 | +16.41% | 11/11 |
| formatCycle | 201.617 | 168.050 | +16.65% | 11/11 |
| rawDirectiveMiss | 45.300 | 37.700 | +16.78% | 11/11 |
| localeChildPreserved | 64.283 | 53.467 | +16.83% | 11/11 |
| limit tie 2 | 479.066 | 398.433 | +16.83% | 11/11 |
| inheritedPopEmpty | 41.667 | 34.617 | +16.92% | 11/11 |
| inheritedEmpty | 41.717 | 34.633 | +16.98% | 11/11 |
| limit tie 4 | 958.283 | 794.717 | +17.07% | 11/11 |
| readerTypes | 60.100 | 49.633 | +17.42% | 11/11 |
| policyPrivate | 102.100 | 84.300 | +17.43% | 11/11 |
| stackAliasedPushPop | 100.033 | 82.500 | +17.53% | 11/11 |
| computedDirectiveString | 59.400 | 48.967 | +17.56% | 11/11 |
| matchOverrideMixed | 337.283 | 277.683 | +17.67% | 11/11 |
| rawDirectiveNumeric | 56.550 | 46.550 | +17.68% | 11/11 |
| languagesEmpty | 49.150 | 40.450 | +17.70% | 11/11 |
| policyNoDirective | 49.917 | 40.866 | +18.13% | 10/11 |
| scalar-16-ascii | 434.350 | 355.333 | +18.19% | 11/11 |
| limit tie 16 | 3,738.167 | 3,056.800 | +18.23% | 11/11 |
| formatListCycle | 191.266 | 156.333 | +18.26% | 11/11 |
| parameterMap | 44.483 | 36.350 | +18.28% | 10/11 |
| duplicateServer | 1,463.817 | 1,193.850 | +18.44% | 11/11 |
| statusCustomEmpty | 43.300 | 35.283 | +18.51% | 11/11 |
| factoryInheritedReference | 157.166 | 127.900 | +18.62% | 11/11 |
| bodyStream | 160.600 | 130.550 | +18.71% | 11/11 |
| inheritedClone | 114.767 | 93.016 | +18.95% | 11/11 |
| responseEmpty | 42.883 | 34.733 | +19.01% | 11/11 |
| safeCached | 43.033 | 34.816 | +19.09% | 11/11 |
| methodCached | 46.500 | 37.583 | +19.18% | 11/11 |
| stackMain0 | 41.766 | 33.733 | +19.23% | 10/11 |
| stack empty | 40.600 | 32.783 | +19.25% | 11/11 |
| header render | 275.983 | 222.600 | +19.34% | 11/11 |
| popEmpty | 41.716 | 33.634 | +19.38% | 11/11 |
| limit peek 4 | 835.900 | 673.883 | +19.38% | 11/11 |
| limit reset 2 | 109.616 | 88.300 | +19.45% | 11/11 |
| replyMap | 272.067 | 218.816 | +19.57% | 11/11 |
| languageAbsent | 74.350 | 59.750 | +19.64% | 11/11 |
| limit tie 64 | 15,057.050 | 12,097.000 | +19.66% | 11/11 |
| readerEncodings | 61.700 | 49.566 | +19.67% | 11/11 |
| relativeSame | 83.117 | 66.583 | +19.89% | 11/11 |
| factoryInherited | 155.750 | 124.667 | +19.96% | 11/11 |
| limit timestamps 16 | 3,557.634 | 2,847.066 | +19.97% | 11/11 |
| safePlainCached | 43.383 | 34.717 | +19.98% | 10/11 |
| localeExplicit | 108.550 | 86.850 | +19.99% | 11/11 |
| fieldList | 103.417 | 82.733 | +20.00% | 11/11 |
| inputInitial | 73.083 | 58.417 | +20.07% | 11/11 |
| emptySessionInitialized | 47.016 | 37.550 | +20.13% | 11/11 |
| routeInherited | 49.216 | 39.267 | +20.22% | 11/11 |
| suffixNull | 36.533 | 29.067 | +20.44% | 11/11 |
| limit ordinary 4 | 840.050 | 667.933 | +20.49% | 11/11 |
| rawDirectiveFlag | 53.433 | 42.333 | +20.77% | 11/11 |
| stackSparseClone | 119.866 | 94.834 | +20.88% | 11/11 |
| previousAbsent | 61.416 | 48.550 | +20.95% | 11/11 |
| localeDefault | 113.616 | 89.700 | +21.05% | 11/11 |
| policySetVary | 1,037.100 | 818.250 | +21.10% | 11/11 |
| globalsFactory | 1,562.166 | 1,231.633 | +21.16% | 11/11 |
| limit timestamps 64 | 13,461.617 | 10,605.400 | +21.22% | 11/11 |
| pushPop | 99.517 | 78.350 | +21.27% | 11/11 |
| pushPopNested | 99.767 | 78.534 | +21.28% | 11/11 |
| statusStreamSuccess | 44.834 | 35.283 | +21.30% | 11/11 |
| statusAlternating | 108.483 | 85.183 | +21.48% | 11/11 |
| localeChildExplicit | 109.334 | 85.833 | +21.49% | 11/11 |
| fieldMissing | 84.883 | 66.633 | +21.50% | 11/11 |
| mimeJson | 78.400 | 61.433 | +21.64% | 11/11 |
| pushPopDeep | 99.734 | 78.084 | +21.71% | 11/11 |
| limit peek 16 | 3,185.816 | 2,494.134 | +21.71% | 11/11 |
| duplicateAll | 1,994.016 | 1,559.700 | +21.78% | 11/11 |
| parameterNull | 55.050 | 42.966 | +21.95% | 11/11 |
| statusRedirectClass | 45.600 | 35.567 | +22.00% | 11/11 |
| localeSetPreserved | 48.733 | 38.000 | +22.02% | 11/11 |
| limit blocked 2 | 417.600 | 325.333 | +22.09% | 11/11 |
| referencedSessionFactory | 156.366 | 121.700 | +22.17% | 11/11 |
| limit ordinary 16 | 3,225.483 | 2,497.834 | +22.56% | 11/11 |
| statusEarlyHints | 45.800 | 35.466 | +22.56% | 11/11 |
| localeChangingDefault | 191.834 | 148.467 | +22.61% | 11/11 |
| statusCustomClient | 44.600 | 34.500 | +22.65% | 11/11 |
| context | 361.366 | 278.983 | +22.80% | 11/11 |
| inheritedBagGet | 56.433 | 43.550 | +22.83% | 11/11 |
| readerIntendedAndReal | 155.916 | 120.283 | +22.85% | 11/11 |
| localeChangingExplicit | 185.316 | 142.850 | +22.92% | 11/11 |
| limit ordinary 64 | 12,723.100 | 9,803.883 | +22.94% | 11/11 |
| sessionAbsent | 45.400 | 34.983 | +22.94% | 11/11 |
| bodyHandle | 71.050 | 54.733 | +22.97% | 11/11 |
| routeExplicitDefault | 49.317 | 37.983 | +22.98% | 11/11 |
| limit peek 64 | 12,671.717 | 9,756.950 | +23.00% | 11/11 |
| renderNewInput | 2,389.333 | 1,839.017 | +23.03% | 11/11 |
| localeChildDefault | 115.083 | 88.434 | +23.16% | 11/11 |
| rawDirectiveAbsent | 49.366 | 37.933 | +23.16% | 11/11 |
| mimeRegistered | 76.783 | 58.966 | +23.20% | 10/11 |
| responseServer | 45.300 | 34.783 | +23.22% | 11/11 |
| globalsLower | 1,464.983 | 1,123.800 | +23.29% | 11/11 |
| factoryRequest | 155.050 | 118.883 | +23.33% | 11/11 |
| statusCustomInvalid | 45.167 | 34.583 | +23.43% | 11/11 |
| factoryOther | 283.100 | 216.750 | +23.44% | 11/11 |
| virtual 2 | 240.916 | 184.450 | +23.44% | 11/11 |
| matchGroup | 153.200 | 117.217 | +23.49% | 11/11 |
| globalsStore | 1,469.583 | 1,123.950 | +23.52% | 11/11 |
| serverValue | 54.283 | 41.500 | +23.55% | 11/11 |
| computedDirectiveFlag | 49.583 | 37.866 | +23.63% | 11/11 |
| scalar-64-latin | 462.967 | 353.433 | +23.66% | 11/11 |
| matchPrefix | 145.100 | 110.700 | +23.71% | 11/11 |
| globalsReference | 1,486.167 | 1,131.250 | +23.88% | 11/11 |
| globalsDerived | 1,467.783 | 1,116.100 | +23.96% | 11/11 |
| globalsBinary | 1,473.184 | 1,119.883 | +23.98% | 11/11 |
| inputMissingArray | 60.516 | 45.950 | +24.07% | 11/11 |
| globalsPost | 1,481.717 | 1,122.817 | +24.22% | 11/11 |
| renderNewList | 2,514.566 | 1,904.867 | +24.25% | 11/11 |
| parameterNullArray | 58.850 | 44.533 | +24.33% | 11/11 |
| responseInvalid | 45.317 | 34.250 | +24.42% | 11/11 |
| serverOne | 144.033 | 108.817 | +24.45% | 11/11 |
| responseRedirectClass | 45.433 | 34.317 | +24.47% | 11/11 |
| localeNew | 1,170.934 | 884.283 | +24.48% | 11/11 |
| computedDirectiveAbsent | 49.900 | 37.683 | +24.48% | 11/11 |
| parameterReference | 55.833 | 42.150 | +24.51% | 11/11 |
| responseSuccess | 45.350 | 34.234 | +24.51% | 11/11 |
| createAuth | 3,769.400 | 2,843.733 | +24.56% | 11/11 |
| statusGetter | 45.583 | 34.383 | +24.57% | 11/11 |
| factoryMatch | 284.617 | 214.433 | +24.66% | 11/11 |
| requestEmpty | 1,084.367 | 816.850 | +24.67% | 11/11 |
| responseClient | 45.450 | 34.216 | +24.72% | 11/11 |
| context fragment | 386.500 | 290.833 | +24.75% | 11/11 |
| routeFormatCached | 48.183 | 36.217 | +24.84% | 11/11 |
| statusCustomServer | 45.734 | 34.333 | +24.93% | 11/11 |
| inheritedBagAll | 56.183 | 42.050 | +25.16% | 11/11 |
| scalar-64-escaped | 592.533 | 442.983 | +25.24% | 11/11 |
| safeNewPlain | 1,225.000 | 913.367 | +25.44% | 11/11 |
| inheritedSessionPresent | 49.184 | 36.666 | +25.45% | 10/11 |
| parameterArray | 56.967 | 42.450 | +25.48% | 11/11 |
| createPort | 3,443.333 | 2,562.983 | +25.57% | 11/11 |
| parameterValue | 57.300 | 42.583 | +25.68% | 11/11 |
| float-toArray | 609.383 | 452.650 | +25.72% | 11/11 |
| createFragment | 3,370.150 | 2,497.733 | +25.89% | 11/11 |
| limit blocked 4 | 775.034 | 574.333 | +25.90% | 11/11 |
| override list invalid | 299.734 | 221.883 | +25.97% | 11/11 |
| localeSetExplicit | 94.367 | 69.834 | +26.00% | 11/11 |
| renderNewEmpty | 2,129.650 | 1,572.034 | +26.18% | 11/11 |
| fileEmpty | 113.134 | 83.417 | +26.27% | 11/11 |
| localeNewExplicit | 1,289.950 | 951.050 | +26.27% | 11/11 |
| createQuery | 3,392.733 | 2,501.284 | +26.28% | 11/11 |
| createGetMerge | 3,227.516 | 2,376.416 | +26.37% | 11/11 |
| renderLarge | 878.867 | 646.350 | +26.46% | 11/11 |
| localeSetDefault | 97.384 | 71.617 | +26.46% | 11/11 |
| inputArray | 57.433 | 42.150 | +26.61% | 11/11 |
| float-getPayload | 645.467 | 471.900 | +26.89% | 11/11 |
| stack main | 54.983 | 40.183 | +26.92% | 11/11 |
| createAbsolute | 3,409.150 | 2,487.500 | +27.03% | 11/11 |
| fixed fragment | 347.867 | 253.634 | +27.09% | 11/11 |
| factoryAlternating | 375.484 | 273.617 | +27.13% | 11/11 |
| stackSparseMain | 54.450 | 39.633 | +27.21% | 11/11 |
| routeFormatNew | 1,130.617 | 821.133 | +27.37% | 11/11 |
| preferredRoute | 54.033 | 39.233 | +27.39% | 11/11 |
| alternating paths | 269.134 | 194.450 | +27.75% | 11/11 |
| createEncoded | 3,077.617 | 2,221.033 | +27.83% | 11/11 |
| inheritedMain | 53.783 | 38.783 | +27.89% | 11/11 |
| sessionLazy | 49.333 | 35.566 | +27.91% | 10/11 |
| preferredInherited | 54.467 | 39.267 | +27.91% | 10/11 |
| stackSparseCurrent | 52.667 | 37.800 | +28.23% | 11/11 |
| createGetParams | 2,863.083 | 2,053.767 | +28.27% | 11/11 |
| bodyBinary | 58.217 | 41.716 | +28.34% | 11/11 |
| responseHeadersNew | 1,185.750 | 848.484 | +28.44% | 11/11 |
| virtual path | 140.467 | 100.483 | +28.46% | 11/11 |
| createIpv6 | 3,102.400 | 2,215.950 | +28.57% | 11/11 |
| stackAliasedArray | 55.200 | 39.417 | +28.59% | 11/11 |
| localeTwoRequests | 279.434 | 199.050 | +28.77% | 11/11 |
| sessionPresent | 49.117 | 34.984 | +28.77% | 11/11 |
| responseNewStatus | 324.234 | 230.717 | +28.84% | 11/11 |
| methodReset | 152.417 | 108.450 | +28.85% | 11/11 |
| createPortRoot | 3,238.166 | 2,302.133 | +28.91% | 11/11 |
| methodDefault | 82.117 | 58.350 | +28.94% | 11/11 |
| preferredFreshRoute | 1,193.583 | 848.050 | +28.95% | 11/11 |
| stackSparseParent | 57.533 | 40.833 | +29.03% | 11/11 |
| bodyZero | 58.717 | 41.650 | +29.07% | 11/11 |
| inheritedSubrequest | 172.400 | 122.050 | +29.21% | 11/11 |
| createNetwork | 3,048.683 | 2,154.316 | +29.34% | 11/11 |
| bodyEmpty | 58.550 | 41.350 | +29.38% | 11/11 |
| methodMixed | 97.050 | 68.433 | +29.49% | 11/11 |
| createPost | 3,101.367 | 2,181.050 | +29.67% | 11/11 |
| stackMain32 | 53.500 | 37.616 | +29.69% | 11/11 |
| preferredAccept | 54.333 | 38.200 | +29.69% | 11/11 |
| baseScript | 135.934 | 95.533 | +29.72% | 11/11 |
| basePlain | 130.200 | 91.383 | +29.81% | 11/11 |
| inheritedCurrent | 56.817 | 39.867 | +29.83% | 11/11 |
| createPatch | 2,733.166 | 1,917.617 | +29.84% | 11/11 |
| stackRequestSubclass | 56.867 | 39.850 | +29.92% | 11/11 |
| stackMain1 | 53.900 | 37.683 | +30.09% | 11/11 |
| virtual 4 | 473.750 | 331.117 | +30.11% | 11/11 |
| policyRevalidate | 68.450 | 47.834 | +30.12% | 11/11 |
| stackMain2 | 53.933 | 37.650 | +30.19% | 11/11 |
| responseSharedAge | 116.417 | 81.083 | +30.35% | 11/11 |
| header combine | 191.850 | 133.550 | +30.39% | 11/11 |
| etagsPresent | 278.917 | 194.100 | +30.41% | 11/11 |
| bodyString | 59.433 | 41.317 | +30.48% | 11/11 |
| factoryStack | 222.033 | 154.167 | +30.57% | 11/11 |
| virtual 32 attributes | 2,542.400 | 1,764.950 | +30.58% | 11/11 |
| limit blocked 16 | 2,864.333 | 1,982.883 | +30.77% | 11/11 |
| scalar-64-ascii | 496.200 | 343.067 | +30.86% | 11/11 |
| responseHeadersCase | 355.733 | 245.884 | +30.88% | 11/11 |
| networkTrusted | 103.600 | 71.433 | +31.05% | 11/11 |
| duplicateFile | 1,883.233 | 1,297.283 | +31.11% | 11/11 |
| stackAliasedEntry | 59.266 | 40.783 | +31.19% | 11/11 |
| createRoot | 2,746.334 | 1,887.183 | +31.28% | 11/11 |
| inheritedParent | 56.233 | 38.634 | +31.30% | 11/11 |
| previousOther | 182.317 | 125.234 | +31.31% | 11/11 |
| inheritedSessionDeferred | 61.550 | 42.266 | +31.33% | 11/11 |
| xmlHttpEmpty | 138.400 | 94.833 | +31.48% | 11/11 |
| factoryNested | 223.750 | 152.900 | +31.66% | 11/11 |
| stackParent1 | 52.633 | 35.967 | +31.67% | 11/11 |
| etagsEmpty | 164.850 | 111.984 | +32.07% | 11/11 |
| inheritedSessionGet | 58.234 | 39.550 | +32.08% | 11/11 |
| limit reset 4 | 162.800 | 110.516 | +32.12% | 11/11 |
| previousMatch | 184.634 | 124.950 | +32.33% | 11/11 |
| stackParent32 | 55.767 | 37.684 | +32.43% | 11/11 |
| fieldLong | 407.234 | 274.500 | +32.59% | 11/11 |
| headerOne | 178.367 | 120.084 | +32.68% | 11/11 |
| stackCurrent1 | 55.983 | 37.683 | +32.69% | 11/11 |
| virtual 8 | 914.350 | 613.850 | +32.86% | 11/11 |
| limit blocked 64 | 11,345.533 | 7,598.717 | +33.02% | 11/11 |
| object-64-mixed | 276.150 | 184.934 | +33.03% | 11/11 |
| stackCurrent2 | 56.300 | 37.533 | +33.33% | 11/11 |
| stackCurrent32 | 56.317 | 37.500 | +33.41% | 11/11 |
| bodyNewRequest | 1,797.584 | 1,195.166 | +33.51% | 11/11 |
| stackParent2 | 56.567 | 37.550 | +33.62% | 11/11 |
| previousNullCookie | 184.133 | 122.084 | +33.70% | 11/11 |
| sessionGet | 58.316 | 38.567 | +33.87% | 11/11 |
| sessionDeferred | 57.950 | 38.266 | +33.97% | 11/11 |
| stackCurrent0 | 51.233 | 33.800 | +34.03% | 11/11 |
| routeReset | 101.966 | 67.267 | +34.03% | 11/11 |
| newPlainPath | 1,970.617 | 1,298.733 | +34.10% | 11/11 |
| stackLifecycle | 289.717 | 190.634 | +34.20% | 11/11 |
| stackParent0 | 51.366 | 33.783 | +34.23% | 11/11 |
| scalar-256-mixed | 605.233 | 397.133 | +34.38% | 11/11 |
| referencedSessionGet | 58.717 | 38.500 | +34.43% | 10/11 |
| stackCreate | 220.450 | 144.466 | +34.47% | 11/11 |
| scalar-256-latin | 582.033 | 381.417 | +34.47% | 11/11 |
| xmlHttpHeader | 145.667 | 95.400 | +34.51% | 11/11 |
| responseHeadersSend | 384.617 | 251.716 | +34.55% | 11/11 |
| override list last invalid | 341.767 | 222.550 | +34.88% | 11/11 |
| readerInheritedCacheable | 62.750 | 40.850 | +34.90% | 11/11 |
| object-16-escaped | 273.917 | 178.066 | +34.99% | 11/11 |
| namedSessionInitialized | 64.200 | 41.700 | +35.05% | 11/11 |
| fieldContains | 119.183 | 77.300 | +35.14% | 11/11 |
| formatReset | 64.950 | 42.000 | +35.33% | 11/11 |
| formatResetChild | 65.416 | 42.233 | +35.44% | 11/11 |
| fieldNumeric | 102.584 | 66.166 | +35.50% | 11/11 |
| fieldLower | 106.017 | 68.300 | +35.58% | 11/11 |
| queryEmpty | 99.317 | 63.900 | +35.66% | 11/11 |
| fieldEmpty | 110.483 | 71.017 | +35.72% | 11/11 |
| globalsFiles | 2,225.250 | 1,426.050 | +35.92% | 11/11 |
| policyGetDate | 1,445.333 | 922.284 | +36.19% | 11/11 |
| previousNoCookie | 85.533 | 54.517 | +36.26% | 11/11 |
| referencedSessionPresent | 60.167 | 38.334 | +36.29% | 11/11 |
| matchEarly | 141.084 | 89.783 | +36.36% | 11/11 |
| serverEmpty | 80.233 | 51.017 | +36.41% | 11/11 |
| virtual 16 | 1,855.884 | 1,179.283 | +36.46% | 11/11 |
| fieldStrict | 116.366 | 73.900 | +36.49% | 11/11 |
| policyLastModified | 1,460.233 | 924.684 | +36.68% | 11/11 |
| virtual 24 | 2,816.866 | 1,783.700 | +36.68% | 11/11 |
| fieldAbsent | 94.967 | 59.950 | +36.87% | 11/11 |
| suffixOther | 58.067 | 36.633 | +36.91% | 11/11 |
| limit reset 16 | 395.067 | 249.133 | +36.94% | 11/11 |
| responseMutable | 68.984 | 43.500 | +36.94% | 11/11 |
| methodFirstPredicate | 170.466 | 107.467 | +36.96% | 11/11 |
| path | 146.883 | 92.467 | +37.05% | 11/11 |
| virtual 32 | 3,777.450 | 2,376.834 | +37.08% | 11/11 |
| fieldPresent | 105.433 | 66.233 | +37.18% | 11/11 |
| factoryDeferred | 85.717 | 53.767 | +37.27% | 11/11 |
| methodIdempotent | 62.800 | 39.367 | +37.31% | 11/11 |
| policyImmutable | 73.883 | 46.300 | +37.33% | 11/11 |
| virtual 48 | 5,589.517 | 3,491.916 | +37.53% | 11/11 |
| replyList | 133.234 | 83.100 | +37.63% | 11/11 |
| matchMiss | 142.383 | 88.650 | +37.74% | 11/11 |
| object-16-mixed | 248.917 | 154.783 | +37.82% | 11/11 |
| target empty | 154.400 | 95.933 | +37.87% | 11/11 |
| methodSafe | 62.917 | 39.066 | +37.91% | 11/11 |
| fieldNull | 111.967 | 69.483 | +37.94% | 11/11 |
| sessionInitialized | 60.000 | 37.234 | +37.94% | 11/11 |
| methodCacheable | 62.050 | 38.500 | +37.95% | 11/11 |
| uriCheck_many | 6,016.083 | 3,723.167 | +38.11% | 11/11 |
| virtual 64 | 7,847.317 | 4,855.000 | +38.13% | 11/11 |
| matchRoute | 148.584 | 91.850 | +38.18% | 11/11 |
| jsonImmutable | 74.700 | 46.167 | +38.20% | 11/11 |
| fieldDefault | 105.833 | 65.183 | +38.41% | 11/11 |
| routeFormatAbsent | 81.800 | 50.300 | +38.51% | 11/11 |
| methodNonIdempotent | 63.850 | 39.216 | +38.58% | 11/11 |
| readerInheritedIdempotent | 67.617 | 41.450 | +38.70% | 11/11 |
| responseMaxAge | 143.317 | 87.817 | +38.73% | 11/11 |
| object-16-latin | 245.417 | 149.750 | +38.98% | 11/11 |
| methodUncacheable | 62.250 | 37.916 | +39.09% | 11/11 |
| fieldBinary | 110.317 | 67.183 | +39.10% | 11/11 |
| fieldGet | 118.617 | 72.067 | +39.24% | 11/11 |
| methodUnsafe | 65.033 | 39.383 | +39.44% | 11/11 |
| one attribute | 152.266 | 92.167 | +39.47% | 11/11 |
| bodyNoPayload | 183.467 | 110.733 | +39.64% | 11/11 |
| statusUnknown | 103.400 | 62.383 | +39.67% | 11/11 |
| renderHeader | 363.733 | 219.100 | +39.76% | 11/11 |
| statusNamed | 106.750 | 63.600 | +40.42% | 11/11 |
| renderNewBody | 3,619.650 | 2,144.400 | +40.76% | 11/11 |
| statusBinary | 102.450 | 60.517 | +40.93% | 11/11 |
| matchNumeric | 148.984 | 87.667 | +41.16% | 11/11 |
| methodReal | 88.050 | 51.800 | +41.17% | 11/11 |
| bodyStreamJson | 321.200 | 188.517 | +41.31% | 11/11 |
| policyNoVary | 144.716 | 84.884 | +41.34% | 11/11 |
| stackAlternating | 167.834 | 97.850 | +41.70% | 11/11 |
| limit reset 64 | 1,344.850 | 783.116 | +41.77% | 11/11 |
| methodExact | 74.100 | 43.000 | +41.97% | 11/11 |
| header render quoted | 343.917 | 198.166 | +42.38% | 11/11 |
| object-16-ascii | 256.900 | 147.766 | +42.48% | 11/11 |
| bodyStreamPayload | 428.267 | 246.234 | +42.50% | 11/11 |
| scalar-256-escaped | 1,104.517 | 631.650 | +42.81% | 11/11 |
| networkMissingProtocol | 136.100 | 77.234 | +43.25% | 11/11 |
| requestServer | 2,139.617 | 1,212.783 | +43.32% | 11/11 |
| bodyArray | 238.884 | 135.166 | +43.42% | 11/11 |
| bodyNested | 551.300 | 309.917 | +43.78% | 11/11 |
| networkLocal | 127.250 | 71.367 | +43.92% | 11/11 |
| object-64-escaped | 422.217 | 236.466 | +43.99% | 11/11 |
| routeFormatNull | 78.934 | 44.167 | +44.05% | 11/11 |
| statusEmpty | 97.750 | 54.633 | +44.11% | 11/11 |
| readerInheritedExact | 82.967 | 46.300 | +44.19% | 11/11 |
| uriCheck_middle | 3,328.550 | 1,854.667 | +44.28% | 11/11 |
| networkProtocol | 153.417 | 85.400 | +44.33% | 11/11 |
| networkMissingIp | 152.883 | 84.733 | +44.58% | 11/11 |
| bodyPayload | 349.333 | 192.734 | +44.83% | 11/11 |
| routeEmptyDefault | 82.034 | 45.150 | +44.96% | 11/11 |
| uriCheck_last | 3,355.950 | 1,846.584 | +44.98% | 11/11 |
| responseNoRevalidation | 93.700 | 51.084 | +45.48% | 11/11 |
| bodyNestedPayload | 671.866 | 365.134 | +45.65% | 11/11 |
| responseCustom | 99.583 | 53.817 | +45.96% | 11/11 |
| responseProxyRevalidate | 97.533 | 52.516 | +46.16% | 11/11 |
| jsonProxyRevalidate | 97.900 | 52.617 | +46.25% | 11/11 |
| uriCheck_encoded | 3,285.800 | 1,764.933 | +46.29% | 11/11 |
| bodyCollection | 26,371.684 | 14,125.350 | +46.44% | 11/11 |
| serverBasic | 754.616 | 403.600 | +46.52% | 11/11 |
| uriNewSigner | 3,124.400 | 1,664.400 | +46.73% | 11/11 |
| bodyCollectionPayload | 26,611.833 | 14,160.600 | +46.79% | 11/11 |
| long-toArray | 1,215.867 | 643.400 | +47.08% | 11/11 |
| readerPredicates | 192.816 | 101.700 | +47.26% | 11/11 |
| policySetNotModified | 1,801.000 | 949.416 | +47.28% | 11/11 |
| methodFold | 84.416 | 44.500 | +47.29% | 11/11 |
| check | 3,763.067 | 1,983.100 | +47.30% | 11/11 |
| policyHasVary | 177.867 | 92.900 | +47.77% | 11/11 |
| matchAlternate | 298.483 | 155.433 | +47.93% | 11/11 |
| long-getPayload | 1,255.683 | 645.184 | +48.62% | 11/11 |
| uriCheck_first | 3,113.267 | 1,597.433 | +48.69% | 11/11 |
| responseStatus | 105.750 | 54.200 | +48.75% | 11/11 |
| replyContains | 150.817 | 77.200 | +48.81% | 11/11 |
| sessionAlternating | 118.200 | 60.483 | +48.83% | 11/11 |
| noCachePragma | 161.950 | 82.816 | +48.86% | 11/11 |
| networkHttps | 188.634 | 96.433 | +48.88% | 11/11 |
| policyEtag | 178.567 | 91.000 | +49.04% | 11/11 |
| suffixAbsent | 76.783 | 38.916 | +49.32% | 11/11 |
| methodForbidden | 281.783 | 142.766 | +49.33% | 11/11 |
| inputNull | 84.684 | 42.766 | +49.50% | 11/11 |
| readerNamedPredicate | 86.367 | 43.600 | +49.52% | 11/11 |
| newProxyScheme | 2,035.900 | 1,025.000 | +49.65% | 11/11 |
| networkSecure | 167.383 | 84.100 | +49.76% | 11/11 |
| inputDefault | 90.134 | 45.250 | +49.80% | 11/11 |
| networkClients | 193.183 | 96.950 | +49.81% | 11/11 |
| newScheme | 2,717.083 | 1,357.584 | +50.04% | 11/11 |
| suffixJson | 106.150 | 53.000 | +50.07% | 11/11 |
| policySessionCookie | 944.366 | 470.384 | +50.19% | 11/11 |
| object-64-latin | 286.817 | 142.850 | +50.19% | 11/11 |
| methodDifferent | 79.984 | 39.817 | +50.22% | 11/11 |
| methodPost | 259.683 | 129.133 | +50.27% | 11/11 |
| policyVary | 384.216 | 190.917 | +50.31% | 11/11 |
| responseHeadersEtag | 1,276.700 | 634.200 | +50.33% | 11/11 |
| uriExactDeadline | 2,968.434 | 1,468.150 | +50.54% | 11/11 |
| networkOff | 173.133 | 85.600 | +50.56% | 11/11 |
| methodBinary | 84.633 | 41.733 | +50.69% | 11/11 |
| methodOverride | 358.967 | 175.950 | +50.98% | 11/11 |
| createMany | 8,748.417 | 4,275.784 | +51.13% | 11/11 |
| map 1 | 128.633 | 62.400 | +51.49% | 11/11 |
| responseNewFields | 1,691.567 | 814.233 | +51.87% | 11/11 |
| newScriptBase | 3,526.500 | 1,690.350 | +52.07% | 11/11 |
| inputNumeric | 90.567 | 43.367 | +52.12% | 11/11 |
| inputLeadingZero | 91.750 | 43.783 | +52.28% | 11/11 |
| scalar-1024-latin | 1,089.683 | 517.733 | +52.49% | 11/11 |
| inputValue | 89.634 | 42.583 | +52.49% | 11/11 |
| responseHeadersDate | 930.900 | 441.050 | +52.62% | 11/11 |
| scalar-256-ascii | 754.350 | 357.333 | +52.63% | 11/11 |
| matchPair | 246.816 | 116.867 | +52.65% | 11/11 |
| newPlainUri | 4,560.450 | 2,158.166 | +52.68% | 11/11 |
| statusWriteJson | 91.166 | 42.733 | +53.13% | 11/11 |
| renderListCookie | 809.167 | 378.616 | +53.21% | 11/11 |
| matchLate | 241.717 | 113.050 | +53.23% | 11/11 |
| statusWriteStream | 90.966 | 42.517 | +53.26% | 11/11 |
| methodDispatch | 641.516 | 298.833 | +53.42% | 11/11 |
| networkHttp | 190.567 | 88.634 | +53.49% | 11/11 |
| inputBinary | 89.917 | 41.750 | +53.57% | 11/11 |
| statusWriteRedirect | 91.634 | 42.483 | +53.64% | 11/11 |
| sessionAlternatingPresence | 126.417 | 58.584 | +53.66% | 11/11 |
| renderHeaders | 775.483 | 359.350 | +53.66% | 11/11 |
| statusWriteChild | 92.017 | 42.517 | +53.79% | 11/11 |
| replyGet | 153.533 | 70.600 | +54.02% | 11/11 |
| replyAlternate | 320.917 | 147.200 | +54.13% | 11/11 |
| preferredNewAccept | 1,911.934 | 874.733 | +54.25% | 11/11 |
| statusWrite | 93.184 | 42.533 | +54.36% | 11/11 |
| object-256-mixed | 436.167 | 198.467 | +54.50% | 11/11 |
| object-256-escaped | 935.617 | 424.916 | +54.58% | 11/11 |
| object-256-latin | 411.867 | 187.017 | +54.59% | 11/11 |
| responseHeadersExplicit | 2,255.634 | 1,023.633 | +54.62% | 11/11 |
| replyDefault | 143.066 | 64.750 | +54.74% | 11/11 |
| matchSequence | 756.434 | 340.934 | +54.93% | 11/11 |
| scalar-1024-escaped | 3,207.700 | 1,424.367 | +55.60% | 11/11 |
| scalar-1024-mixed | 1,223.734 | 542.683 | +55.65% | 11/11 |
| uriSign_many | 6,826.883 | 3,021.633 | +55.74% | 11/11 |
| sessionNested | 120.467 | 53.283 | +55.77% | 11/11 |
| inputCast | 129.417 | 56.600 | +56.27% | 11/11 |
| networkClient | 191.233 | 83.483 | +56.34% | 11/11 |
| matchMalformed | 909.566 | 397.000 | +56.35% | 11/11 |
| sessionDeep | 121.166 | 52.816 | +56.41% | 11/11 |
| sessionMain | 122.333 | 53.300 | +56.43% | 11/11 |
| policyAge | 192.900 | 83.950 | +56.48% | 11/11 |
| responseHeadersFields | 1,363.383 | 592.966 | +56.51% | 11/11 |
| renderNewRepeated | 1,058.833 | 460.467 | +56.51% | 11/11 |
| noCacheEmpty | 156.500 | 68.033 | +56.53% | 11/11 |
| newScriptPath | 3,443.117 | 1,493.466 | +56.62% | 11/11 |
| expression context | 930.350 | 402.583 | +56.73% | 11/11 |
| matchMixed | 346.567 | 149.350 | +56.91% | 11/11 |
| headerInitial | 610.233 | 262.767 | +56.94% | 11/11 |
| policyRemoveImmutable | 1,653.250 | 711.683 | +56.95% | 11/11 |
| languageNewEmpty | 2,052.716 | 883.266 | +56.97% | 11/11 |
| policySetMaxAge | 1,844.300 | 792.017 | +57.06% | 11/11 |
| globalsHeaders | 6,924.000 | 2,973.083 | +57.06% | 11/11 |
| object-64-ascii | 324.384 | 139.150 | +57.10% | 11/11 |
| policyNewConditional | 3,690.784 | 1,572.216 | +57.40% | 11/11 |
| policySetPublic | 1,792.517 | 761.450 | +57.52% | 11/11 |
| object-1024-escaped | 3,031.150 | 1,280.150 | +57.77% | 11/11 |
| matchPlain | 905.117 | 378.050 | +58.23% | 11/11 |
| formatContentProblem | 626.283 | 261.516 | +58.24% | 11/11 |
| responseHeadersRender | 1,076.950 | 445.583 | +58.63% | 11/11 |
| statusChanging | 176.467 | 72.850 | +58.72% | 11/11 |
| preferredEmptyDefault | 131.650 | 54.300 | +58.75% | 11/11 |
| proxyClients | 816.266 | 333.233 | +59.18% | 11/11 |
| statusWriteAlternating | 500.867 | 203.716 | +59.33% | 11/11 |
| matchExpressions | 1,853.167 | 752.683 | +59.38% | 11/11 |
| matchEncoded | 924.150 | 375.250 | +59.40% | 11/11 |
| matchBinary | 928.133 | 374.150 | +59.69% | 11/11 |
| object-3968-escaped | 11,064.266 | 4,451.666 | +59.77% | 11/11 |
| object-8192-escaped | 22,526.050 | 9,054.700 | +59.80% | 11/11 |
| formatContentMissing | 603.216 | 242.450 | +59.81% | 11/11 |
| scalar-3968-escaped | 11,069.550 | 4,430.417 | +59.98% | 11/11 |
| serverMany | 2,256.400 | 902.750 | +59.99% | 11/11 |
| proxyClient | 846.634 | 338.616 | +60.00% | 11/11 |
| serverHeaders | 523.716 | 209.117 | +60.07% | 11/11 |
| replyPresent | 166.934 | 66.233 | +60.32% | 11/11 |
| renderRepeated | 781.517 | 308.484 | +60.53% | 11/11 |
| scalar-8192-escaped | 22,528.434 | 8,887.450 | +60.55% | 11/11 |
| suffixParams | 140.850 | 55.067 | +60.90% | 11/11 |
| policyConditionalHit | 2,402.200 | 928.500 | +61.35% | 11/11 |
| preferredMissing | 130.466 | 49.600 | +61.98% | 11/11 |
| newScriptUri | 6,359.483 | 2,414.367 | +62.04% | 11/11 |
| responseCookieHeaders | 1,887.300 | 715.400 | +62.09% | 11/11 |
| policyValidator | 198.517 | 75.167 | +62.14% | 11/11 |
| replyMissing | 162.300 | 61.333 | +62.21% | 11/11 |
| formatNull | 435.900 | 163.967 | +62.38% | 11/11 |
| proxyHost | 1,042.950 | 392.167 | +62.40% | 11/11 |
| policyDefaultHtml | 3,754.734 | 1,411.016 | +62.42% | 11/11 |
| rotated | 5,825.000 | 2,178.050 | +62.61% | 11/11 |
| policyDefaultJson | 4,271.600 | 1,596.933 | +62.62% | 11/11 |
| newProxyClient | 2,995.467 | 1,116.034 | +62.74% | 11/11 |
| formatJsonApi | 488.600 | 181.617 | +62.83% | 11/11 |
| statusRedirectOther | 190.650 | 70.600 | +62.97% | 11/11 |
| target varying age | 3,873.733 | 1,426.233 | +63.18% | 11/11 |
| proxyScheme | 808.800 | 297.517 | +63.22% | 11/11 |
| responseNewJson | 3,465.500 | 1,274.767 | +63.22% | 11/11 |
| formatExchange | 1,030.133 | 378.333 | +63.27% | 11/11 |
| formatJson | 494.450 | 181.167 | +63.36% | 11/11 |
| object-1024-latin | 945.267 | 342.867 | +63.73% | 11/11 |
| proxySecure | 778.750 | 281.267 | +63.88% | 11/11 |
| inputString | 118.184 | 42.683 | +63.88% | 11/11 |
| policyConditionalMiss | 933.884 | 335.783 | +64.04% | 11/11 |
| formatLastAlias | 500.600 | 179.100 | +64.22% | 11/11 |
| statusRedirectTarget | 181.917 | 64.866 | +64.34% | 11/11 |
| override list empty | 94.217 | 33.317 | +64.64% | 11/11 |
| override list default | 94.467 | 33.183 | +64.87% | 11/11 |
| object-1024-mixed | 1,036.350 | 363.733 | +64.90% | 11/11 |
| responseLocation | 185.400 | 65.066 | +64.90% | 11/11 |
| renderBinary | 501.850 | 175.683 | +64.99% | 11/11 |
| renderNestedCookie | 803.583 | 280.417 | +65.10% | 11/11 |
| host | 554.950 | 192.700 | +65.28% | 11/11 |
| policyNewPrivate | 3,722.717 | 1,286.017 | +65.45% | 11/11 |
| override list sparse | 148.150 | 50.950 | +65.61% | 11/11 |
| renderEmpty | 486.733 | 166.467 | +65.80% | 11/11 |
| proxyPort | 863.467 | 295.284 | +65.80% | 11/11 |
| scalar-3968-latin | 3,088.334 | 1,054.417 | +65.86% | 11/11 |
| map 2 | 252.150 | 86.000 | +65.89% | 11/11 |
| responseNewRender | 2,849.033 | 960.550 | +66.29% | 11/11 |
| object-3968-latin | 3,046.333 | 1,025.717 | +66.33% | 11/11 |
| uriSign_middle | 3,087.366 | 1,034.667 | +66.49% | 11/11 |
| preferredFreshAccept | 4,081.067 | 1,359.867 | +66.68% | 11/11 |
| uriForScript | 1,430.516 | 474.833 | +66.81% | 11/11 |
| wrong version | 5,599.383 | 1,847.984 | +67.00% | 11/11 |
| target set | 3,654.950 | 1,201.900 | +67.12% | 11/11 |
| object-8192-latin | 5,919.633 | 1,935.567 | +67.30% | 11/11 |
| policyPublic | 277.450 | 90.500 | +67.38% | 11/11 |
| headerMany | 4,343.266 | 1,405.366 | +67.64% | 11/11 |
| safeNew | 5,892.916 | 1,900.117 | +67.76% | 11/11 |
| formatContentJson | 889.150 | 286.667 | +67.76% | 11/11 |
| formatUnknown | 538.183 | 172.950 | +67.86% | 11/11 |
| responsePrepareJson | 4,926.383 | 1,576.766 | +67.99% | 11/11 |
| policyExpired | 310.350 | 98.816 | +68.16% | 11/11 |
| uriSign_last | 3,166.350 | 1,000.534 | +68.40% | 11/11 |
| uriSign_encoded | 2,987.850 | 943.616 | +68.42% | 11/11 |
| policyTtl | 316.984 | 99.684 | +68.55% | 11/11 |
| target pair | 15,645.767 | 4,880.250 | +68.81% | 11/11 |
| uriPlain | 1,877.900 | 584.416 | +68.88% | 11/11 |
| target remove | 7,739.516 | 2,389.650 | +69.12% | 11/11 |
| responseCookie | 482.884 | 146.900 | +69.58% | 11/11 |
| sign | 3,376.984 | 1,023.617 | +69.69% | 11/11 |
| object-3968-mixed | 3,400.066 | 1,029.634 | +69.72% | 11/11 |
| scalar-3968-mixed | 3,539.684 | 1,058.717 | +70.09% | 11/11 |
| scalar-8192-latin | 5,937.600 | 1,771.834 | +70.16% | 11/11 |
| sibling | 2,070.166 | 615.034 | +70.29% | 11/11 |
| relative | 455.800 | 134.200 | +70.56% | 11/11 |
| formatUnknownSuffix | 682.366 | 199.650 | +70.74% | 11/11 |
| formatSubtype | 657.083 | 192.134 | +70.76% | 11/11 |
| uriSign_first | 2,647.050 | 770.050 | +70.91% | 11/11 |
| responsePrepare | 4,284.667 | 1,245.384 | +70.93% | 11/11 |
| formatBinary | 652.317 | 189.133 | +71.01% | 11/11 |
| object-8192-mixed | 6,721.966 | 1,939.767 | +71.14% | 11/11 |
| fallback-getPayload | 2,122.600 | 612.450 | +71.15% | 11/11 |
| responseNoAge | 267.450 | 77.117 | +71.17% | 11/11 |
| policyFresh | 331.683 | 95.450 | +71.22% | 11/11 |
| networkMissingPort | 312.816 | 90.000 | +71.23% | 11/11 |
| uriScript | 2,592.067 | 745.367 | +71.24% | 11/11 |
| policyNewShared | 3,650.600 | 1,046.867 | +71.32% | 11/11 |
| fallback-toArray | 2,103.267 | 602.750 | +71.34% | 11/11 |
| object-256-ascii | 570.934 | 163.000 | +71.45% | 11/11 |
| newProxyHeader | 7,179.550 | 2,034.183 | +71.67% | 11/11 |
| uriLegacyRotation | 4,288.250 | 1,214.066 | +71.69% | 11/11 |
| newProxyOrigin | 6,040.783 | 1,709.400 | +71.70% | 11/11 |
| relativeOutside | 395.683 | 111.100 | +71.92% | 11/11 |
| networkIpv6 | 365.200 | 101.300 | +72.26% | 11/11 |
| override list one | 124.033 | 34.350 | +72.31% | 11/11 |
| networkCustomPort | 357.616 | 98.667 | +72.41% | 11/11 |
| relativeParent | 384.884 | 106.150 | +72.42% | 11/11 |
| uriInvalidSignature | 4,247.717 | 1,160.784 | +72.67% | 11/11 |
| proxyHttpHost | 2,827.183 | 769.534 | +72.78% | 11/11 |
| renderEmptyCookie | 733.717 | 198.250 | +72.98% | 11/11 |
| formatExact | 761.500 | 205.567 | +73.01% | 11/11 |
| map 4 | 487.050 | 129.683 | +73.37% | 11/11 |
| policyNoTtl | 291.250 | 77.500 | +73.39% | 11/11 |
| scalar-8192-mixed | 6,867.717 | 1,810.600 | +73.64% | 11/11 |
| formatCanonical | 785.750 | 207.100 | +73.64% | 11/11 |
| policySetPrivate | 2,937.434 | 765.500 | +73.94% | 11/11 |
| proxyTrusted | 378.366 | 98.400 | +73.99% | 11/11 |
| uriPort | 2,960.750 | 767.417 | +74.08% | 11/11 |
| policyNewJson | 7,569.567 | 1,958.916 | +74.12% | 11/11 |
| networkServerPort | 379.016 | 97.000 | +74.41% | 11/11 |
| responseCookieRender | 2,026.616 | 512.550 | +74.71% | 11/11 |
| uriEscaped | 3,427.600 | 861.883 | +74.85% | 11/11 |
| formatSuffix | 851.633 | 212.434 | +75.06% | 11/11 |
| relativeColon | 439.467 | 109.617 | +75.06% | 11/11 |
| policySetSharedMaxAge | 3,203.934 | 794.550 | +75.20% | 11/11 |
| renderScalarCookies | 828.950 | 203.383 | +75.46% | 11/11 |
| uriForPath | 1,771.900 | 430.916 | +75.68% | 11/11 |
| policyNoFresh | 314.984 | 76.600 | +75.68% | 11/11 |
| networkSpoof | 1,622.950 | 387.984 | +76.09% | 11/11 |
| scalar-1024-ascii | 1,806.217 | 430.684 | +76.16% | 11/11 |
| override list reference | 161.650 | 38.016 | +76.48% | 11/11 |
| networkIpv6Host | 1,057.900 | 248.083 | +76.55% | 11/11 |
| renderBody | 1,216.800 | 274.200 | +77.47% | 11/11 |
| override list three | 175.617 | 38.916 | +77.84% | 11/11 |
| policyNoValidator | 347.433 | 76.667 | +77.93% | 11/11 |
| languageNewIana | 5,665.167 | 1,234.750 | +78.20% | 11/11 |
| renderNewSorted | 10,078.400 | 2,188.100 | +78.29% | 11/11 |
| fragment | 2,128.350 | 461.850 | +78.30% | 11/11 |
| newUntrusted | 3,802.950 | 824.633 | +78.32% | 11/11 |
| networkPort | 524.750 | 113.467 | +78.38% | 11/11 |
| renderMixedCookies | 1,079.616 | 231.016 | +78.60% | 11/11 |
| proxyForwarded | 3,797.550 | 812.267 | +78.61% | 11/11 |
| preferredUnknown | 694.184 | 148.033 | +78.68% | 11/11 |
| map 8 | 975.817 | 206.484 | +78.84% | 11/11 |
| responseRender | 1,215.267 | 254.167 | +79.09% | 11/11 |
| override list binary | 192.983 | 40.200 | +79.17% | 11/11 |
| policySetOptions | 4,513.950 | 931.567 | +79.36% | 11/11 |
| proxyOrigin | 3,687.017 | 758.967 | +79.42% | 11/11 |
| querySingle | 708.434 | 144.917 | +79.54% | 11/11 |
| networkCustomHost | 1,046.134 | 212.617 | +79.68% | 11/11 |
| target quoted | 2,230.750 | 452.267 | +79.73% | 11/11 |
| responseRenderJson | 1,217.934 | 245.133 | +79.87% | 11/11 |
| relativePeer | 380.350 | 75.867 | +80.05% | 11/11 |
| policyNoValidatorMatch | 662.666 | 130.033 | +80.38% | 11/11 |
| map 32 | 4,018.400 | 780.683 | +80.57% | 11/11 |
| map 16 | 1,985.350 | 381.883 | +80.76% | 11/11 |
| queryFlag | 511.267 | 97.533 | +80.92% | 11/11 |
| map 48 | 5,963.917 | 1,129.533 | +81.06% | 11/11 |
| map 24 | 3,000.934 | 568.266 | +81.06% | 11/11 |
| 32 attributes | 2,987.716 | 547.200 | +81.69% | 11/11 |
| languageNewDuplicate | 7,181.366 | 1,308.400 | +81.78% | 11/11 |
| map 64 | 8,397.100 | 1,521.317 | +81.88% | 11/11 |
| target alternate | 2,926.400 | 530.083 | +81.89% | 11/11 |
| target multiple | 2,896.867 | 513.217 | +82.28% | 11/11 |
| languageNewList | 12,531.600 | 2,219.800 | +82.29% | 11/11 |
| target get | 2,887.933 | 510.467 | +82.32% | 11/11 |
| header split | 2,532.450 | 446.250 | +82.38% | 11/11 |
| target has | 2,868.500 | 504.434 | +82.41% | 11/11 |
| target all | 2,882.066 | 496.050 | +82.79% | 11/11 |
| override list scalar | 244.900 | 41.516 | +83.05% | 11/11 |
| absolute | 1,785.750 | 298.700 | +83.27% | 11/11 |
| preferredParseAccept | 8,303.017 | 1,384.717 | +83.32% | 11/11 |
| queryList | 1,633.466 | 269.183 | +83.52% | 11/11 |
| acceptCharsets | 5,049.366 | 821.517 | +83.73% | 11/11 |
| renderSorted | 6,547.200 | 1,039.033 | +84.13% | 11/11 |
| queryNormalize | 1,066.616 | 168.584 | +84.19% | 11/11 |
| object-1024-ascii | 1,647.533 | 259.017 | +84.28% | 11/11 |
| querySorted | 1,073.800 | 164.550 | +84.68% | 11/11 |
| languageNewScript | 9,068.450 | 1,375.650 | +84.83% | 11/11 |
| languageDefault | 953.334 | 137.816 | +85.54% | 11/11 |
| languageNewChoice | 16,181.934 | 2,334.100 | +85.58% | 11/11 |
| override list many | 1,170.167 | 162.066 | +86.15% | 11/11 |
| readerFirstAccess | 20,183.166 | 2,686.667 | +86.69% | 11/11 |
| acceptValues | 7,052.484 | 904.300 | +87.18% | 11/11 |
| networkOrigin | 1,399.916 | 175.900 | +87.43% | 11/11 |
| acceptEncodings | 7,072.817 | 887.500 | +87.45% | 11/11 |
| scalar-3968-ascii | 5,710.484 | 698.533 | +87.77% | 11/11 |
| object-3968-ascii | 5,634.134 | 681.550 | +87.90% | 11/11 |
| proxyUntrusted | 3,434.883 | 413.217 | +87.97% | 11/11 |
| newForwarded | 17,471.033 | 2,060.500 | +88.21% | 11/11 |
| networkHttpHost | 1,191.883 | 140.083 | +88.25% | 11/11 |
| queryRepeat | 1,289.783 | 147.550 | +88.56% | 11/11 |
| acceptWildcard | 8,169.283 | 924.334 | +88.69% | 11/11 |
| object-8192-ascii | 11,289.017 | 1,224.567 | +89.15% | 11/11 |
| scalar-8192-ascii | 11,245.967 | 1,101.250 | +90.21% | 11/11 |
| languageScript | 3,616.916 | 196.400 | +94.57% | 11/11 |
| languageScriptRegion | 3,205.033 | 171.750 | +94.64% | 11/11 |
| languageMatch | 3,505.283 | 182.450 | +94.79% | 11/11 |
| languageRegion | 3,638.783 | 179.984 | +95.05% | 11/11 |
| languageParent | 3,858.150 | 186.666 | +95.16% | 11/11 |
| languageFallback | 3,901.284 | 182.116 | +95.33% | 11/11 |

</details>

### routing

Routing · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/routing.json)

<details>
<summary>All 1102 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| query defaults compiled explicit | 1,401.867 | 1,573.867 | -12.27% | 0/11 |
| query defaults compiled nested | 1,412.933 | 1,481.616 | -4.86% | 0/11 |
| emitted path compiled lookaround | 952.584 | 989.134 | -3.84% | 0/11 |
| authority compiled blog | 773.650 | 801.050 | -3.54% | 1/11 |
| parameters compiled query | 1,279.950 | 1,316.200 | -2.83% | 1/11 |
| query defaults compiled numeric | 1,418.866 | 1,442.834 | -1.69% | 2/11 |
| route chain 0 | 50.867 | 50.600 | +0.52% | 5/11 |
| absent chain 0 | 40.650 | 40.184 | +1.15% | 7/11 |
| optional path regular provided | 1,052.766 | 1,036.684 | +1.53% | 10/11 |
| scheme check hit | 35.442 | 34.895 | +1.54% | 10/11 |
| authority regular blog | 864.033 | 847.800 | +1.88% | 8/11 |
| encoding compiled plain fragment | 982.400 | 963.550 | +1.92% | 11/11 |
| scheme check http | 35.490 | 34.787 | +1.98% | 9/11 |
| parameters regular override | 1,004.617 | 983.133 | +2.14% | 10/11 |
| query defaults regular empty | 1,010.367 | 988.500 | +2.16% | 10/11 |
| host inline | 717.134 | 699.350 | +2.48% | 8/11 |
| encoding compiled mixed fragment | 1,054.666 | 1,022.667 | +3.03% | 11/11 |
| encoding compiled binary both | 1,303.100 | 1,263.067 | +3.07% | 11/11 |
| optional path compiled query | 1,084.783 | 1,049.917 | +3.21% | 11/11 |
| query defaults regular same | 1,169.083 | 1,130.850 | +3.27% | 11/11 |
| authority regular no host | 695.650 | 672.484 | +3.33% | 9/11 |
| capture empty | 41.866 | 40.467 | +3.34% | 9/11 |
| compile aliases 2 | 833.600 | 804.667 | +3.47% | 10/11 |
| query defaults regular loose | 1,182.550 | 1,139.766 | +3.62% | 11/11 |
| optional path regular partial | 1,194.884 | 1,148.400 | +3.89% | 11/11 |
| emitted path compiled utf8 | 1,083.284 | 1,040.967 | +3.91% | 10/11 |
| encoding compiled unicode fragment | 1,050.400 | 1,009.317 | +3.91% | 11/11 |
| optional path regular mixed | 1,433.983 | 1,376.650 | +4.00% | 11/11 |
| encoding compiled plain both | 1,191.383 | 1,143.650 | +4.01% | 11/11 |
| optional path regular changed | 1,765.816 | 1,693.550 | +4.09% | 11/11 |
| optional path regular context | 1,055.283 | 1,011.650 | +4.13% | 11/11 |
| encoding compiled binary fragment | 1,041.550 | 997.750 | +4.21% | 11/11 |
| optional path regular empty | 765.783 | 731.950 | +4.42% | 11/11 |
| optional path regular important | 1,013.733 | 966.700 | +4.64% | 11/11 |
| parameters compiled host | 1,284.283 | 1,220.750 | +4.95% | 11/11 |
| path inline | 747.850 | 710.300 | +5.02% | 9/11 |
| generated path compiled bytes | 1,090.683 | 1,033.133 | +5.28% | 11/11 |
| emitted path regular string | 987.733 | 934.300 | +5.41% | 11/11 |
| emitted path regular number | 1,015.217 | 959.867 | +5.45% | 11/11 |
| scheme check empty | 32.302 | 30.538 | +5.46% | 11/11 |
| emitted path regular optional | 1,131.316 | 1,069.500 | +5.46% | 11/11 |
| cycle 2 | 629.000 | 594.534 | +5.48% | 10/11 |
| emitted path regular slug | 1,007.267 | 950.900 | +5.60% | 11/11 |
| static prefix optional | 1,628.183 | 1,536.400 | +5.64% | 11/11 |
| add defaults empty | 34.100 | 32.150 | +5.72% | 11/11 |
| emitted path regular slash | 1,101.333 | 1,037.000 | +5.84% | 11/11 |
| scheme check wide | 51.543 | 48.470 | +5.96% | 11/11 |
| parameters regular one | 1,040.383 | 975.583 | +6.23% | 10/11 |
| static prefix important | 1,613.984 | 1,513.067 | +6.25% | 11/11 |
| emitted path compiled host | 1,267.517 | 1,187.600 | +6.30% | 11/11 |
| emitted path regular letters | 1,010.550 | 945.567 | +6.43% | 11/11 |
| emitted path regular dot | 1,126.434 | 1,053.834 | +6.45% | 10/11 |
| static prefix variable | 1,628.484 | 1,521.666 | +6.56% | 11/11 |
| static prefix literal | 851.033 | 794.950 | +6.59% | 11/11 |
| optional path regular required | 1,193.800 | 1,115.100 | +6.59% | 11/11 |
| optional context regular explicit | 1,126.783 | 1,050.300 | +6.79% | 11/11 |
| prefix trace 1024 | 271,197.750 | 252,781.250 | +6.79% | 11/11 |
| compiled method static POST 0 | 260.466 | 242.734 | +6.81% | 11/11 |
| capture replace | 81.916 | 76.333 | +6.82% | 11/11 |
| generated path compiled escaped | 1,274.333 | 1,186.617 | +6.88% | 11/11 |
| compiled pattern required | 1,671.367 | 1,556.167 | +6.89% | 11/11 |
| generated path regular plain | 1,013.150 | 943.166 | +6.91% | 11/11 |
| host trace host static 0 | 1,259.350 | 1,172.150 | +6.92% | 11/11 |
| optional path regular inner | 1,345.800 | 1,252.550 | +6.93% | 11/11 |
| parameters regular default | 1,173.600 | 1,091.984 | +6.95% | 10/11 |
| parameters regular partial | 1,166.800 | 1,085.584 | +6.96% | 10/11 |
| match page | 988.116 | 919.267 | +6.97% | 11/11 |
| compiled method static PROPFIND 0 | 257.150 | 239.150 | +7.00% | 11/11 |
| parameters regular four | 1,658.217 | 1,539.450 | +7.16% | 11/11 |
| parameters regular context | 994.033 | 922.483 | +7.20% | 11/11 |
| emitted path compiled escaped | 1,169.817 | 1,085.467 | +7.21% | 11/11 |
| authority regular no scheme | 732.934 | 679.934 | +7.23% | 11/11 |
| add options empty | 32.150 | 29.800 | +7.31% | 11/11 |
| localized regular base 1 | 691.467 | 640.466 | +7.38% | 11/11 |
| emitted path regular suffix | 1,364.017 | 1,263.333 | +7.38% | 11/11 |
| compiled pattern optional | 1,583.183 | 1,465.883 | +7.41% | 11/11 |
| expression trace wide | 2,871.900 | 2,657.600 | +7.46% | 11/11 |
| require dollar | 148.933 | 137.800 | +7.48% | 11/11 |
| optional context regular important | 1,056.983 | 977.183 | +7.55% | 11/11 |
| encoding compiled unicode both | 1,351.684 | 1,249.600 | +7.55% | 11/11 |
| require caret | 149.516 | 138.100 | +7.64% | 11/11 |
| parameters regular fixed | 686.033 | 633.550 | +7.65% | 11/11 |
| localized regular base 16 | 695.200 | 641.683 | +7.70% | 11/11 |
| parameters regular host | 1,385.833 | 1,278.033 | +7.78% | 11/11 |
| optional context regular changed | 1,115.650 | 1,028.250 | +7.83% | 10/11 |
| match requirements trace host | 1,288.384 | 1,186.867 | +7.88% | 11/11 |
| prefix trace 256 | 64,502.158 | 59,418.842 | +7.88% | 11/11 |
| localized regular base 512 | 696.350 | 640.734 | +7.99% | 11/11 |
| text quote boundary | 946.366 | 869.150 | +8.16% | 11/11 |
| compiled pattern important | 1,576.850 | 1,447.884 | +8.18% | 11/11 |
| optional path regular root | 725.183 | 665.800 | +8.19% | 11/11 |
| optional context regular important override | 1,063.116 | 975.516 | +8.24% | 11/11 |
| authority regular plain | 699.817 | 641.450 | +8.34% | 11/11 |
| host trace mixed static 0 | 1,391.333 | 1,275.267 | +8.34% | 11/11 |
| authority compiled tenant | 1,056.350 | 968.067 | +8.36% | 11/11 |
| new inline | 1,207.500 | 1,105.784 | +8.42% | 11/11 |
| authority regular custom | 748.116 | 684.934 | +8.45% | 11/11 |
| host trace vars static 0 | 1,393.250 | 1,275.500 | +8.45% | 11/11 |
| query defaults regular explicit | 1,512.183 | 1,383.250 | +8.53% | 11/11 |
| compiled method static GET 0 | 268.667 | 245.584 | +8.59% | 11/11 |
| capture groups path escaped | 1,875.100 | 1,713.800 | +8.60% | 11/11 |
| authority regular network | 755.284 | 689.484 | +8.71% | 11/11 |
| host match host static 0 | 1,116.817 | 1,019.417 | +8.72% | 11/11 |
| parameters regular locale | 1,403.934 | 1,281.083 | +8.75% | 11/11 |
| query defaults regular mixed | 1,472.234 | 1,342.650 | +8.80% | 11/11 |
| expression match wide | 2,690.900 | 2,449.883 | +8.96% | 11/11 |
| capture null | 56.834 | 51.734 | +8.97% | 9/11 |
| optional path regular index | 696.316 | 633.750 | +8.99% | 11/11 |
| prefix trace 64 | 17,099.359 | 15,536.859 | +9.14% | 11/11 |
| emitted path regular lookaround | 1,049.200 | 953.283 | +9.14% | 11/11 |
| compiled method dynamic PROPFIND 0 | 496.450 | 450.816 | +9.19% | 11/11 |
| parameters regular eight | 2,650.050 | 2,403.033 | +9.32% | 11/11 |
| emitted path regular host | 1,372.784 | 1,244.183 | +9.37% | 11/11 |
| scheme trace http 0 | 1,357.950 | 1,230.683 | +9.37% | 11/11 |
| default pattern host last | 2,108.966 | 1,906.034 | +9.62% | 11/11 |
| host trace vars static 32 | 19,332.227 | 17,452.213 | +9.72% | 11/11 |
| scheme trace https 0 | 1,360.900 | 1,227.550 | +9.80% | 11/11 |
| compiled pattern symbols | 866.266 | 781.250 | +9.81% | 11/11 |
| authority regular https | 761.250 | 685.867 | +9.90% | 11/11 |
| capture groups path number | 1,838.667 | 1,656.417 | +9.91% | 11/11 |
| parameters regular reverse | 1,330.466 | 1,197.433 | +10.00% | 11/11 |
| optional path regular prefix | 1,252.033 | 1,126.150 | +10.05% | 11/11 |
| static prefix dash | 1,844.000 | 1,658.434 | +10.06% | 11/11 |
| cycle 4 | 856.467 | 770.133 | +10.08% | 11/11 |
| parameters regular two | 1,294.967 | 1,164.283 | +10.09% | 11/11 |
| host trace host static 32 | 19,117.227 | 17,181.667 | +10.12% | 11/11 |
| import aliases overlap 1 | 386.416 | 347.217 | +10.14% | 11/11 |
| default pattern path last | 1,789.933 | 1,608.184 | +10.15% | 11/11 |
| host compiled host dynamic 32 | 636.700 | 571.850 | +10.19% | 11/11 |
| capture numbers | 55.367 | 49.717 | +10.20% | 11/11 |
| compiled pattern literal | 881.516 | 791.467 | +10.22% | 11/11 |
| scheme trace wss 0 | 1,363.967 | 1,224.100 | +10.25% | 11/11 |
| generated path regular static | 684.634 | 614.217 | +10.29% | 11/11 |
| match requirements regular host | 1,152.583 | 1,033.450 | +10.34% | 11/11 |
| authority compiled required | 761.883 | 682.916 | +10.36% | 11/11 |
| optional path regular string | 813.433 | 729.083 | +10.37% | 11/11 |
| capture groups host escaped | 2,354.200 | 2,109.467 | +10.40% | 11/11 |
| schemes keys | 164.833 | 147.650 | +10.42% | 11/11 |
| authority regular http | 768.083 | 687.717 | +10.46% | 11/11 |
| parameters regular nine | 2,913.134 | 2,607.267 | +10.50% | 11/11 |
| schemes list | 137.133 | 122.733 | +10.50% | 11/11 |
| compiled method dynamic POST 0 | 504.716 | 451.700 | +10.50% | 11/11 |
| host trace vars dynamic 0 | 1,492.666 | 1,335.467 | +10.53% | 11/11 |
| emitted path regular several | 1,856.784 | 1,660.033 | +10.60% | 11/11 |
| host trace vars static 8 | 5,897.412 | 5,270.007 | +10.64% | 11/11 |
| host match mixed static 0 | 1,253.900 | 1,120.067 | +10.67% | 11/11 |
| host trace host static 8 | 5,810.769 | 5,189.982 | +10.68% | 11/11 |
| static prefix slash | 1,796.117 | 1,603.500 | +10.72% | 11/11 |
| localized regular missing 16 | 781.950 | 697.767 | +10.77% | 11/11 |
| import aliases hide 1 | 520.267 | 464.100 | +10.80% | 11/11 |
| host trace mixed static 32 | 19,326.667 | 17,233.880 | +10.83% | 11/11 |
| host trace vars dynamic 32 | 20,650.560 | 18,411.107 | +10.84% | 11/11 |
| static prefix unicode | 1,843.084 | 1,642.200 | +10.90% | 11/11 |
| compiled scheme static http 0 | 292.083 | 259.800 | +11.05% | 11/11 |
| capture groups host number | 2,329.167 | 2,070.467 | +11.11% | 11/11 |
| host trace host dynamic 0 | 1,412.150 | 1,253.717 | +11.22% | 11/11 |
| host trace mixed static 8 | 5,953.520 | 5,284.444 | +11.24% | 11/11 |
| compiled pattern domain | 1,477.250 | 1,310.800 | +11.27% | 11/11 |
| authority regular tenant | 1,142.184 | 1,013.216 | +11.29% | 11/11 |
| static prefix dot | 1,851.250 | 1,641.000 | +11.36% | 11/11 |
| methods lower | 138.050 | 122.367 | +11.36% | 11/11 |
| capture groups path plain | 2,007.000 | 1,778.933 | +11.36% | 11/11 |
| compiled pattern bytes | 776.850 | 688.533 | +11.37% | 11/11 |
| text quote short | 1,059.634 | 938.900 | +11.39% | 11/11 |
| host trace mixed dynamic 0 | 1,499.750 | 1,328.616 | +11.41% | 11/11 |
| authority regular ipv6 | 1,159.183 | 1,026.800 | +11.42% | 11/11 |
| static prefix adjacent | 1,794.150 | 1,589.083 | +11.43% | 11/11 |
| schemes bytes 33 | 117.334 | 103.900 | +11.45% | 11/11 |
| host match vars static 0 | 1,256.967 | 1,113.050 | +11.45% | 11/11 |
| compiled method static HEAD 0 | 268.317 | 237.533 | +11.47% | 11/11 |
| static prefix binary | 1,841.900 | 1,629.767 | +11.52% | 11/11 |
| optional path regular two | 897.817 | 794.400 | +11.52% | 11/11 |
| optional path regular several | 1,360.183 | 1,203.367 | +11.53% | 11/11 |
| host trace host dynamic 32 | 20,536.667 | 18,162.773 | +11.56% | 11/11 |
| localized regular missing 1 | 787.816 | 696.184 | +11.63% | 11/11 |
| static prefix space | 1,804.784 | 1,594.467 | +11.65% | 11/11 |
| host compiled plain static 0 | 262.283 | 231.700 | +11.66% | 11/11 |
| host compiled host dynamic 8 | 579.000 | 511.100 | +11.73% | 11/11 |
| host trace vars dynamic 8 | 6,334.238 | 5,590.253 | +11.75% | 11/11 |
| optional path regular equal | 815.834 | 719.684 | +11.79% | 11/11 |
| host trace mixed dynamic 32 | 20,787.227 | 18,316.120 | +11.89% | 11/11 |
| localized regular missing 512 | 791.234 | 696.716 | +11.95% | 11/11 |
| import overlap 1 | 406.583 | 357.967 | +11.96% | 11/11 |
| scheme trace http 1 | 2,423.334 | 2,133.100 | +11.98% | 11/11 |
| host compiled host dynamic 0 | 564.416 | 496.200 | +12.09% | 11/11 |
| import aliases disjoint 1 | 387.484 | 340.066 | +12.24% | 11/11 |
| localized regular fallback 16 | 886.833 | 776.900 | +12.40% | 11/11 |
| encoding regular binary query | 1,144.133 | 1,002.117 | +12.41% | 11/11 |
| require wide | 155.933 | 136.567 | +12.42% | 11/11 |
| host trace host dynamic 8 | 6,297.682 | 5,511.881 | +12.48% | 11/11 |
| compiled scheme static custom 0 | 288.034 | 251.900 | +12.54% | 11/11 |
| capture groups path angle | 2,027.767 | 1,773.133 | +12.56% | 11/11 |
| schemes bytes 63 | 122.333 | 106.934 | +12.59% | 11/11 |
| host match host dynamic 0 | 1,263.367 | 1,103.683 | +12.64% | 11/11 |
| query defaults regular nested | 1,514.866 | 1,322.766 | +12.68% | 11/11 |
| scheme trace https 1 | 2,418.366 | 2,111.566 | +12.69% | 11/11 |
| replace default integer | 64.784 | 56.533 | +12.74% | 11/11 |
| localized regular fallback 512 | 886.750 | 773.666 | +12.75% | 11/11 |
| host trace mixed dynamic 8 | 6,421.029 | 5,597.621 | +12.82% | 11/11 |
| capture groups host plain | 2,483.384 | 2,164.567 | +12.84% | 11/11 |
| methods bytes 33 | 119.217 | 103.850 | +12.89% | 11/11 |
| match requirements trace tenant | 1,520.166 | 1,323.866 | +12.91% | 11/11 |
| compiled pattern unicode | 1,915.166 | 1,667.850 | +12.91% | 11/11 |
| methods bytes 63 | 123.283 | 107.333 | +12.94% | 11/11 |
| prefix trace 8 | 3,304.200 | 2,876.266 | +12.95% | 11/11 |
| compiled method dynamic HEAD 0 | 517.867 | 450.566 | +13.00% | 11/11 |
| localized regular fallback 1 | 889.500 | 773.733 | +13.01% | 11/11 |
| compiled scheme static https 0 | 289.216 | 251.500 | +13.04% | 11/11 |
| replace default flag | 64.433 | 56.017 | +13.06% | 11/11 |
| schemes bytes 256 | 122.116 | 106.150 | +13.07% | 11/11 |
| require both | 157.417 | 136.817 | +13.09% | 11/11 |
| schemes mixed | 179.350 | 155.850 | +13.10% | 11/11 |
| optional context regular root | 793.750 | 688.700 | +13.23% | 10/11 |
| scheme trace wss 1 | 2,422.900 | 2,101.200 | +13.28% | 11/11 |
| compiled pattern trailing | 1,817.900 | 1,576.433 | +13.28% | 11/11 |
| replace default mixed | 64.733 | 56.133 | +13.29% | 11/11 |
| schemes bytes 64 | 118.166 | 102.417 | +13.33% | 11/11 |
| localized regular regional 16 | 793.317 | 687.466 | +13.34% | 11/11 |
| methods keys | 160.333 | 138.933 | +13.35% | 11/11 |
| query defaults regular fragment | 1,603.633 | 1,389.583 | +13.35% | 11/11 |
| replace option string | 61.183 | 53.016 | +13.35% | 11/11 |
| localized regular regional 512 | 792.050 | 685.867 | +13.41% | 11/11 |
| schemes bytes 255 | 127.184 | 110.117 | +13.42% | 11/11 |
| replace option mixed | 61.300 | 53.067 | +13.43% | 11/11 |
| compiled method dynamic GET 0 | 516.784 | 447.134 | +13.48% | 11/11 |
| require binary | 155.734 | 134.734 | +13.48% | 11/11 |
| authority regular network port | 819.400 | 708.867 | +13.49% | 11/11 |
| add options single | 48.933 | 42.317 | +13.52% | 11/11 |
| replace default string | 64.800 | 56.033 | +13.53% | 11/11 |
| add requirements empty | 34.367 | 29.716 | +13.53% | 11/11 |
| scheme match wss 0 | 1,220.650 | 1,055.367 | +13.54% | 11/11 |
| scheme match http 0 | 1,222.550 | 1,056.833 | +13.56% | 11/11 |
| scheme match https 0 | 1,223.117 | 1,056.184 | +13.65% | 11/11 |
| optional path regular one | 806.384 | 696.216 | +13.66% | 11/11 |
| match requirements trace host rejections | 5,171.017 | 4,464.433 | +13.66% | 11/11 |
| default pattern path adjacent | 2,627.783 | 2,268.433 | +13.68% | 11/11 |
| static prefix default | 1,901.833 | 1,641.700 | +13.68% | 11/11 |
| methods bytes 256 | 123.217 | 106.333 | +13.70% | 11/11 |
| query defaults compiled fragment | 1,832.150 | 1,580.966 | +13.71% | 11/11 |
| localized regular regional 1 | 793.650 | 684.750 | +13.72% | 11/11 |
| replace 1 | 333.833 | 287.967 | +13.74% | 11/11 |
| host match mixed dynamic 0 | 1,355.733 | 1,169.350 | +13.75% | 11/11 |
| methods bytes 257 | 123.884 | 106.750 | +13.83% | 11/11 |
| localized regular exact 16 | 800.584 | 689.667 | +13.85% | 11/11 |
| schemes bytes 257 | 123.950 | 106.733 | +13.89% | 11/11 |
| optional path regular extra keys | 1,398.567 | 1,203.600 | +13.94% | 11/11 |
| default pattern host adjacent | 2,973.283 | 2,558.350 | +13.96% | 11/11 |
| host match vars dynamic 0 | 1,356.433 | 1,166.983 | +13.97% | 11/11 |
| methods bytes 64 | 118.967 | 102.283 | +14.02% | 11/11 |
| emitted path regular utf8 | 1,174.183 | 1,009.333 | +14.04% | 11/11 |
| localized regular exact 1 | 803.900 | 690.833 | +14.06% | 11/11 |
| localized regular exact 512 | 800.534 | 687.367 | +14.14% | 11/11 |
| methods bytes 255 | 129.183 | 110.884 | +14.17% | 11/11 |
| capture groups path named | 2,071.817 | 1,778.100 | +14.18% | 11/11 |
| methods empty | 83.700 | 71.784 | +14.24% | 11/11 |
| import disjoint 1 | 404.017 | 346.467 | +14.24% | 11/11 |
| localized regular parent 512 | 893.767 | 765.950 | +14.30% | 11/11 |
| match item | 1,407.550 | 1,205.967 | +14.32% | 11/11 |
| host compiled plain dynamic 0 | 496.367 | 424.883 | +14.40% | 11/11 |
| capture groups host angle | 2,509.050 | 2,147.183 | +14.42% | 11/11 |
| host match host static 8 | 4,318.444 | 3,695.397 | +14.43% | 11/11 |
| optional path regular custom | 822.733 | 703.900 | +14.44% | 11/11 |
| compiled scheme dynamic https 0 | 539.550 | 461.450 | +14.48% | 11/11 |
| schemes bytes 200 | 123.567 | 105.500 | +14.62% | 11/11 |
| compiled scheme dynamic http 0 | 539.117 | 460.250 | +14.63% | 11/11 |
| import aliases restore 1 | 519.317 | 443.283 | +14.64% | 11/11 |
| encoding regular binary fragment | 1,126.467 | 961.367 | +14.66% | 11/11 |
| authority regular port | 819.683 | 699.266 | +14.69% | 11/11 |
| replace option list | 61.084 | 52.100 | +14.71% | 11/11 |
| replace option flag | 62.167 | 53.016 | +14.72% | 11/11 |
| host match vars static 8 | 4,421.029 | 3,770.004 | +14.73% | 11/11 |
| generated path regular reserved | 1,282.500 | 1,093.150 | +14.76% | 11/11 |
| localized regular multi 16 | 904.200 | 770.267 | +14.81% | 11/11 |
| host match mixed static 8 | 4,435.769 | 3,777.827 | +14.83% | 11/11 |
| localized regular parent 16 | 899.033 | 765.600 | +14.84% | 11/11 |
| emitted path regular spaces | 1,178.017 | 1,002.433 | +14.91% | 11/11 |
| schemes binary | 130.750 | 111.250 | +14.91% | 11/11 |
| methods mixed | 174.866 | 148.784 | +14.92% | 11/11 |
| authority regular secure | 825.717 | 702.483 | +14.92% | 11/11 |
| schemes empty | 82.500 | 70.150 | +14.97% | 11/11 |
| host match vars static 32 | 13,707.787 | 11,652.773 | +14.99% | 11/11 |
| host match vars dynamic 32 | 14,997.773 | 12,746.120 | +15.01% | 11/11 |
| compiled scheme dynamic custom 0 | 540.300 | 459.100 | +15.03% | 11/11 |
| methods bytes 200 | 124.284 | 105.600 | +15.03% | 11/11 |
| capture groups host named | 2,536.483 | 2,154.516 | +15.06% | 11/11 |
| localized regular multi 1 | 908.217 | 771.067 | +15.10% | 11/11 |
| compiled pattern leading | 2,790.683 | 2,368.983 | +15.11% | 11/11 |
| cache export flag | 70.083 | 59.466 | +15.15% | 11/11 |
| localized regular parent 1 | 905.433 | 768.250 | +15.15% | 11/11 |
| capture groups path quote | 2,080.850 | 1,764.184 | +15.22% | 11/11 |
| encoding regular unicode fragment | 1,149.383 | 974.317 | +15.23% | 11/11 |
| optional context regular cast | 873.233 | 740.217 | +15.23% | 11/11 |
| compiled pattern alternate | 2,881.233 | 2,442.117 | +15.24% | 11/11 |
| iterate 1 | 256.933 | 217.633 | +15.30% | 11/11 |
| host match mixed static 32 | 13,765.560 | 11,641.667 | +15.43% | 11/11 |
| expression trace 64 | 1,532.883 | 1,296.367 | +15.43% | 11/11 |
| scheme trace wss 8 | 9,974.278 | 8,433.513 | +15.45% | 11/11 |
| static prefix long | 3,774.616 | 3,191.233 | +15.46% | 11/11 |
| localized regular multi 512 | 913.083 | 771.933 | +15.46% | 11/11 |
| host compiled vars dynamic 32 | 756.284 | 639.316 | +15.47% | 11/11 |
| scheme trace wss 32 | 37,305.000 | 31,535.000 | +15.47% | 11/11 |
| replace default list | 65.450 | 55.317 | +15.48% | 11/11 |
| methods wide | 123.683 | 104.533 | +15.48% | 11/11 |
| static prefix lang | 2,859.817 | 2,415.750 | +15.53% | 11/11 |
| scheme trace http 32 | 37,683.880 | 31,820.000 | +15.56% | 11/11 |
| add defaults single | 52.100 | 43.966 | +15.61% | 11/11 |
| host match host dynamic 8 | 4,743.079 | 4,002.404 | +15.62% | 11/11 |
| capture binary | 103.400 | 87.250 | +15.62% | 11/11 |
| matcher entry nested | 249.900 | 210.867 | +15.62% | 11/11 |
| scheme trace https 32 | 37,512.227 | 31,651.120 | +15.62% | 11/11 |
| optional context regular null | 842.466 | 710.717 | +15.64% | 11/11 |
| compiled pattern both | 3,603.434 | 3,039.684 | +15.64% | 11/11 |
| host match host static 32 | 13,656.667 | 11,517.773 | +15.66% | 11/11 |
| scheme trace https 8 | 10,009.628 | 8,436.220 | +15.72% | 11/11 |
| host match vars dynamic 8 | 4,821.603 | 4,063.177 | +15.73% | 11/11 |
| host match host dynamic 32 | 14,938.893 | 12,583.893 | +15.76% | 11/11 |
| require inner | 149.650 | 125.900 | +15.87% | 11/11 |
| default pattern host literal | 2,387.450 | 2,008.433 | +15.88% | 11/11 |
| scheme trace http 8 | 10,046.181 | 8,442.989 | +15.96% | 11/11 |
| schemes wide | 123.050 | 103.383 | +15.98% | 11/11 |
| schemes bytes 1024 | 143.358 | 120.399 | +16.02% | 11/11 |
| host compiled mixed dynamic 32 | 762.734 | 640.567 | +16.02% | 11/11 |
| generated path regular escaped | 1,365.816 | 1,146.050 | +16.09% | 11/11 |
| emitted path regular escaped | 1,268.100 | 1,063.500 | +16.13% | 11/11 |
| encoding regular binary both | 1,399.634 | 1,173.734 | +16.14% | 11/11 |
| text quote punctuation | 2,154.912 | 1,806.072 | +16.19% | 11/11 |
| host match mixed dynamic 8 | 4,839.949 | 4,055.957 | +16.20% | 11/11 |
| optional path regular encoded | 1,401.100 | 1,173.916 | +16.21% | 11/11 |
| match requirements regular tenant | 1,380.433 | 1,156.517 | +16.22% | 11/11 |
| replace option integer | 63.383 | 53.084 | +16.25% | 11/11 |
| scheme match https 1 | 2,080.100 | 1,741.200 | +16.29% | 11/11 |
| capture groups host quote | 2,557.183 | 2,140.484 | +16.30% | 11/11 |
| scheme match http 1 | 2,089.800 | 1,749.200 | +16.30% | 11/11 |
| encoding regular plain query | 1,134.066 | 949.133 | +16.31% | 11/11 |
| host compiled vars dynamic 8 | 696.083 | 582.384 | +16.33% | 11/11 |
| host match mixed dynamic 32 | 15,141.107 | 12,644.453 | +16.49% | 11/11 |
| cache export integer | 79.700 | 66.550 | +16.50% | 11/11 |
| generated path regular bytes | 1,184.966 | 989.017 | +16.54% | 11/11 |
| authority regular required | 856.017 | 714.417 | +16.54% | 11/11 |
| host trace plain static 0 | 1,134.100 | 946.250 | +16.56% | 11/11 |
| trace root | 1,091.800 | 910.834 | +16.58% | 11/11 |
| default pattern path unicode | 2,942.784 | 2,454.666 | +16.59% | 11/11 |
| require plain | 148.300 | 123.667 | +16.61% | 11/11 |
| import resource 1 | 347.733 | 289.966 | +16.61% | 11/11 |
| encoding regular mixed query | 1,175.434 | 979.700 | +16.65% | 11/11 |
| optional path regular extra | 1,294.750 | 1,079.134 | +16.65% | 11/11 |
| attributes trace static mapping | 1,177.166 | 980.316 | +16.72% | 11/11 |
| methods bytes 1024 | 144.958 | 120.697 | +16.74% | 11/11 |
| match requirements trace root | 1,101.133 | 916.650 | +16.75% | 11/11 |
| scheme check case | 43.508 | 36.203 | +16.79% | 11/11 |
| optional context regular overridden | 878.784 | 731.067 | +16.81% | 11/11 |
| default pattern host optional | 3,226.950 | 2,682.950 | +16.86% | 11/11 |
| trace many | 101,502.288 | 84,389.836 | +16.86% | 11/11 |
| query defaults regular disjoint | 1,515.550 | 1,259.967 | +16.86% | 11/11 |
| attributes trace static replace | 1,148.316 | 954.450 | +16.88% | 11/11 |
| attributes trace static canonical | 1,187.283 | 986.583 | +16.90% | 11/11 |
| default pattern host slash | 2,436.216 | 2,024.200 | +16.91% | 11/11 |
| methods binary | 130.633 | 108.533 | +16.92% | 11/11 |
| scheme match wss 1 | 2,085.466 | 1,732.333 | +16.93% | 11/11 |
| host compiled vars dynamic 0 | 684.017 | 567.450 | +17.04% | 11/11 |
| localized regular other 512 | 860.817 | 714.116 | +17.04% | 11/11 |
| default pattern host dash | 3,264.066 | 2,706.333 | +17.09% | 11/11 |
| default pattern path dash | 2,887.433 | 2,392.300 | +17.15% | 11/11 |
| default pattern path tilde | 2,883.200 | 2,387.600 | +17.19% | 11/11 |
| trace prefix | 26,716.332 | 22,120.664 | +17.20% | 11/11 |
| parameters regular fixed query | 1,133.467 | 938.100 | +17.24% | 11/11 |
| expression trace 32 | 1,521.917 | 1,259.400 | +17.25% | 11/11 |
| compiled pattern format | 2,852.350 | 2,360.334 | +17.25% | 11/11 |
| localized regular other 16 | 866.883 | 717.166 | +17.27% | 11/11 |
| default pattern host tilde | 3,246.333 | 2,684.400 | +17.31% | 11/11 |
| parameters regular extra | 1,514.433 | 1,252.217 | +17.31% | 11/11 |
| trace directory | 1,199.600 | 991.266 | +17.37% | 11/11 |
| default pattern path literal | 1,983.134 | 1,638.216 | +17.39% | 11/11 |
| matcher entry both | 233.083 | 192.517 | +17.40% | 11/11 |
| default pattern host dot | 2,433.667 | 2,008.017 | +17.49% | 11/11 |
| schemes bytes 4096 | 258.123 | 212.845 | +17.54% | 11/11 |
| default pattern host unicode | 3,305.300 | 2,725.466 | +17.54% | 11/11 |
| static conflict first batch | 8,021.372 | 6,607.635 | +17.62% | 11/11 |
| encoding regular unicode query | 1,180.550 | 972.150 | +17.65% | 11/11 |
| optional context regular identical | 867.600 | 714.267 | +17.67% | 11/11 |
| query defaults regular one | 1,138.584 | 936.983 | +17.71% | 11/11 |
| host compiled host static 0 | 317.550 | 261.084 | +17.78% | 11/11 |
| expression trace 8 | 1,499.550 | 1,231.800 | +17.86% | 11/11 |
| static prefix multi | 2,958.467 | 2,430.134 | +17.86% | 11/11 |
| static prefix followed | 3,034.783 | 2,491.400 | +17.91% | 11/11 |
| optional path regular four | 995.816 | 817.433 | +17.91% | 11/11 |
| compiled pattern host | 2,431.200 | 1,994.650 | +17.96% | 11/11 |
| localized regular other 1 | 872.000 | 715.283 | +17.97% | 11/11 |
| host compiled mixed dynamic 8 | 708.900 | 581.266 | +18.00% | 11/11 |
| match requirements trace slash | 1,212.450 | 993.933 | +18.02% | 11/11 |
| trace end | 1,493.800 | 1,223.934 | +18.07% | 11/11 |
| optional context regular default | 864.184 | 707.934 | +18.08% | 11/11 |
| trace file | 1,146.900 | 939.000 | +18.13% | 11/11 |
| prefix match 1024 | 119,171.333 | 97,490.778 | +18.19% | 11/11 |
| match requirements trace custom | 1,155.750 | 945.117 | +18.22% | 11/11 |
| authority regular fragment | 1,232.633 | 1,007.283 | +18.28% | 11/11 |
| schemes eight | 270.233 | 220.800 | +18.29% | 11/11 |
| host compiled mixed dynamic 0 | 693.583 | 566.583 | +18.31% | 11/11 |
| methods single | 128.000 | 104.483 | +18.37% | 11/11 |
| prefix match 256 | 29,957.256 | 24,439.103 | +18.42% | 11/11 |
| new root | 519.933 | 423.750 | +18.50% | 11/11 |
| methods eight | 270.700 | 220.550 | +18.53% | 11/11 |
| encoding regular mixed both | 1,449.100 | 1,180.583 | +18.53% | 11/11 |
| schemes upper | 126.500 | 103.050 | +18.54% | 11/11 |
| match news | 1,733.983 | 1,411.733 | +18.58% | 11/11 |
| attributes trace static plain | 1,151.083 | 937.067 | +18.59% | 11/11 |
| prefix trace 1 | 1,555.100 | 1,264.967 | +18.66% | 11/11 |
| match requirements trace fixed | 1,174.433 | 954.300 | +18.74% | 11/11 |
| match requirements regular host rejections | 4,475.400 | 3,634.850 | +18.78% | 11/11 |
| default pattern path long | 4,139.417 | 3,360.950 | +18.81% | 11/11 |
| matcher entry methods | 246.700 | 200.250 | +18.83% | 11/11 |
| matcher entry numeric | 249.316 | 202.333 | +18.84% | 11/11 |
| default pattern path optional | 3,030.117 | 2,458.834 | +18.85% | 11/11 |
| authority regular query | 1,229.784 | 997.583 | +18.88% | 11/11 |
| methods bytes 4096 | 262.635 | 212.996 | +18.90% | 11/11 |
| expression match 64 | 1,357.000 | 1,099.400 | +18.98% | 11/11 |
| parameters regular query | 1,474.467 | 1,194.333 | +19.00% | 11/11 |
| prefix match 64 | 8,357.910 | 6,761.218 | +19.10% | 11/11 |
| compiled pattern nested | 2,981.933 | 2,411.400 | +19.13% | 11/11 |
| host empty | 93.716 | 75.717 | +19.21% | 11/11 |
| generated path regular hidden | 1,396.817 | 1,128.333 | +19.22% | 11/11 |
| new relative | 534.800 | 431.383 | +19.34% | 11/11 |
| default pattern host long | 4,512.783 | 3,633.750 | +19.48% | 11/11 |
| attributes trace single replace | 1,296.416 | 1,043.850 | +19.48% | 11/11 |
| new slashes | 538.533 | 433.166 | +19.57% | 11/11 |
| default pattern path slash | 2,047.417 | 1,645.633 | +19.62% | 11/11 |
| attributes trace single mapping | 1,318.767 | 1,059.433 | +19.66% | 11/11 |
| match requirements trace explicit head | 1,187.000 | 953.317 | +19.69% | 11/11 |
| require mixed | 170.483 | 136.800 | +19.76% | 11/11 |
| attributes trace pair replace | 1,372.950 | 1,098.617 | +19.98% | 11/11 |
| default pattern host important | 4,118.216 | 3,291.967 | +20.06% | 11/11 |
| matcher entry duplicates | 267.283 | 213.600 | +20.08% | 11/11 |
| cached host fallback 1 | 394.467 | 315.116 | +20.12% | 11/11 |
| new empty | 526.617 | 420.633 | +20.13% | 11/11 |
| default pattern host following | 4,150.733 | 3,307.650 | +20.31% | 11/11 |
| schemes lower | 124.317 | 98.933 | +20.42% | 11/11 |
| attributes trace single canonical | 1,343.116 | 1,068.333 | +20.46% | 11/11 |
| capture groups host utf8 | 2,826.016 | 2,243.534 | +20.61% | 11/11 |
| attributes match static mapping | 1,041.967 | 826.733 | +20.66% | 11/11 |
| attributes trace pair mapping | 1,403.650 | 1,112.817 | +20.72% | 11/11 |
| new spaces | 549.933 | 435.800 | +20.75% | 11/11 |
| attributes trace single plain | 1,284.200 | 1,017.633 | +20.76% | 11/11 |
| method trace GET 0 | 1,293.267 | 1,024.133 | +20.81% | 11/11 |
| expression trace 1 | 1,371.184 | 1,085.700 | +20.82% | 11/11 |
| encoding compiled reserved both | 1,597.800 | 1,265.034 | +20.83% | 11/11 |
| default pattern path important | 3,826.550 | 3,024.966 | +20.95% | 11/11 |
| scheme match wss 32 | 30,495.000 | 24,104.440 | +20.96% | 11/11 |
| host trace plain dynamic 0 | 1,286.416 | 1,016.634 | +20.97% | 11/11 |
| new absolute | 542.034 | 428.333 | +20.98% | 11/11 |
| method trace PATCH 0 | 1,282.350 | 1,012.783 | +21.02% | 11/11 |
| match requirements trace one rejection | 2,085.334 | 1,646.666 | +21.04% | 11/11 |
| scheme check custom | 48.563 | 38.305 | +21.12% | 11/11 |
| matcher entry localized | 279.233 | 220.200 | +21.14% | 11/11 |
| default pattern path dot | 2,080.800 | 1,639.800 | +21.19% | 11/11 |
| attributes match static canonical | 1,053.750 | 830.166 | +21.22% | 11/11 |
| scheme match https 32 | 30,631.667 | 24,121.667 | +21.25% | 11/11 |
| methods list | 124.567 | 98.067 | +21.27% | 11/11 |
| scheme match https 8 | 8,136.282 | 6,404.480 | +21.28% | 11/11 |
| attributes match static replace | 1,014.034 | 798.117 | +21.29% | 11/11 |
| method trace PROPFIND 0 | 1,282.350 | 1,008.934 | +21.32% | 11/11 |
| new binary | 537.566 | 422.934 | +21.32% | 11/11 |
| cycle 8 | 1,374.333 | 1,080.933 | +21.35% | 11/11 |
| capture groups host lookaround | 2,781.150 | 2,186.600 | +21.38% | 11/11 |
| matcher entry get | 222.034 | 174.500 | +21.41% | 11/11 |
| text quote pattern | 2,736.594 | 2,150.360 | +21.42% | 11/11 |
| method trace HEAD 0 | 1,299.250 | 1,020.584 | +21.45% | 11/11 |
| host absent | 95.733 | 75.183 | +21.47% | 11/11 |
| host match plain static 0 | 1,000.950 | 786.067 | +21.47% | 11/11 |
| expression match 8 | 1,335.650 | 1,048.517 | +21.50% | 11/11 |
| matcher entry binary | 229.866 | 180.350 | +21.54% | 11/11 |
| encoding regular plain fragment | 1,156.417 | 907.267 | +21.55% | 11/11 |
| trace wide | 1,552.734 | 1,217.934 | +21.56% | 11/11 |
| slash root | 964.633 | 755.950 | +21.63% | 11/11 |
| matcher entry post | 230.567 | 180.683 | +21.64% | 11/11 |
| matcher entry scheme | 223.133 | 174.833 | +21.65% | 11/11 |
| static conflict few static | 17,188.406 | 13,466.783 | +21.65% | 11/11 |
| capture groups host letters | 2,729.066 | 2,136.100 | +21.73% | 11/11 |
| match requirements regular root | 969.550 | 758.767 | +21.74% | 11/11 |
| scheme match wss 8 | 8,194.191 | 6,410.350 | +21.77% | 11/11 |
| attributes trace many replace | 1,603.966 | 1,254.384 | +21.79% | 11/11 |
| scheme match http 8 | 8,193.292 | 6,406.289 | +21.81% | 11/11 |
| scheme match http 32 | 30,843.333 | 24,115.000 | +21.81% | 11/11 |
| encoding regular plain both | 1,373.817 | 1,073.783 | +21.84% | 11/11 |
| expression match 32 | 1,358.434 | 1,061.183 | +21.88% | 11/11 |
| match requirements regular slash | 1,074.067 | 838.784 | +21.91% | 11/11 |
| attributes trace pair canonical | 1,428.916 | 1,115.233 | +21.95% | 11/11 |
| trace item | 1,300.534 | 1,014.900 | +21.96% | 11/11 |
| replace 2 | 470.334 | 367.033 | +21.96% | 11/11 |
| new requirements empty | 519.816 | 405.367 | +22.02% | 11/11 |
| schemes single | 120.250 | 93.683 | +22.09% | 11/11 |
| attributes trace pair plain | 1,374.266 | 1,070.134 | +22.13% | 11/11 |
| methods upper | 120.316 | 93.634 | +22.18% | 11/11 |
| slash end | 1,361.384 | 1,059.150 | +22.20% | 11/11 |
| capture host | 112.850 | 87.750 | +22.24% | 11/11 |
| prefix match 8 | 2,095.434 | 1,628.766 | +22.27% | 11/11 |
| slash directory | 1,068.750 | 830.133 | +22.33% | 11/11 |
| attributes match static plain | 1,014.033 | 786.167 | +22.47% | 11/11 |
| capture groups host atomic | 2,723.717 | 2,110.683 | +22.51% | 11/11 |
| match requirements trace variable | 1,326.283 | 1,026.233 | +22.62% | 11/11 |
| default pattern path following | 3,872.867 | 2,994.800 | +22.67% | 11/11 |
| methods bytes 65536 | 2,011.000 | 1,554.842 | +22.68% | 11/11 |
| method trace GET 1 | 2,316.233 | 1,788.567 | +22.78% | 11/11 |
| schemes many | 1,439.150 | 1,110.667 | +22.82% | 11/11 |
| match requirements trace head | 1,328.366 | 1,024.600 | +22.87% | 11/11 |
| cache export regex | 143.816 | 110.850 | +22.92% | 11/11 |
| generate item | 1,397.800 | 1,077.216 | +22.93% | 11/11 |
| construct empty | 528.050 | 406.783 | +22.97% | 11/11 |
| schemes bytes 65536 | 2,019.737 | 1,554.789 | +23.02% | 11/11 |
| match requirements regular fixed | 1,039.500 | 800.050 | +23.04% | 11/11 |
| import aliases single 1 | 217.516 | 167.350 | +23.06% | 11/11 |
| default pattern host multiple | 5,437.700 | 4,178.133 | +23.16% | 11/11 |
| compiled method dynamic HEAD 1 | 626.266 | 481.183 | +23.17% | 11/11 |
| methods many | 1,441.383 | 1,106.483 | +23.23% | 11/11 |
| match requirements regular custom | 1,026.067 | 787.450 | +23.26% | 11/11 |
| slash file | 1,018.083 | 780.600 | +23.33% | 11/11 |
| compiled method dynamic PROPFIND 1 | 613.417 | 469.950 | +23.39% | 11/11 |
| scheme check late | 53.133 | 40.702 | +23.40% | 11/11 |
| optional path regular six | 1,115.533 | 854.000 | +23.44% | 11/11 |
| method trace PATCH 1 | 2,301.700 | 1,761.534 | +23.47% | 11/11 |
| matcher entry defaults | 235.867 | 180.383 | +23.52% | 11/11 |
| method trace PROPFIND 1 | 2,302.133 | 1,759.900 | +23.55% | 11/11 |
| optional context regular unicode | 983.133 | 751.350 | +23.58% | 11/11 |
| match requirements regular explicit head | 1,045.850 | 799.016 | +23.60% | 11/11 |
| trace extension | 1,399.400 | 1,068.600 | +23.64% | 11/11 |
| capture groups host nested | 2,939.483 | 2,243.167 | +23.69% | 11/11 |
| compiled method dynamic POST 1 | 617.750 | 470.683 | +23.81% | 11/11 |
| capture groups path nested | 2,446.617 | 1,862.800 | +23.86% | 11/11 |
| attributes trace many mapping | 1,629.533 | 1,240.684 | +23.86% | 11/11 |
| attributes match single replace | 1,159.684 | 881.734 | +23.97% | 11/11 |
| attributes match single mapping | 1,186.100 | 900.300 | +24.10% | 11/11 |
| host name | 100.516 | 76.267 | +24.13% | 11/11 |
| match requirements trace several rejections | 4,795.600 | 3,638.567 | +24.13% | 11/11 |
| capture groups path utf8 | 2,366.884 | 1,794.367 | +24.19% | 11/11 |
| method trace HEAD 1 | 2,340.100 | 1,772.466 | +24.26% | 11/11 |
| attributes trace many plain | 1,591.933 | 1,204.484 | +24.34% | 11/11 |
| encoding compiled mixed both | 1,698.317 | 1,283.516 | +24.42% | 11/11 |
| capture groups path atomic | 2,263.267 | 1,709.766 | +24.46% | 11/11 |
| default pattern host several | 5,359.383 | 4,038.500 | +24.65% | 11/11 |
| attributes trace many canonical | 1,649.650 | 1,242.717 | +24.67% | 11/11 |
| host variable | 102.000 | 76.583 | +24.92% | 11/11 |
| attributes match pair replace | 1,243.950 | 933.383 | +24.97% | 11/11 |
| prefix match 1 | 1,278.784 | 959.434 | +24.97% | 11/11 |
| expression match 1 | 1,214.350 | 909.200 | +25.13% | 11/11 |
| iterate 2 | 353.984 | 264.983 | +25.14% | 11/11 |
| method trace PATCH 32 | 36,540.547 | 27,345.560 | +25.16% | 11/11 |
| method trace PROPFIND 32 | 36,512.787 | 27,301.667 | +25.23% | 11/11 |
| construct single | 594.650 | 444.500 | +25.25% | 11/11 |
| default pattern path multiple | 5,097.600 | 3,810.350 | +25.25% | 11/11 |
| path relative | 121.017 | 90.350 | +25.34% | 11/11 |
| attributes match pair mapping | 1,272.316 | 949.884 | +25.34% | 11/11 |
| default pattern path several | 4,946.400 | 3,689.517 | +25.41% | 11/11 |
| attributes match single plain | 1,147.566 | 855.950 | +25.41% | 11/11 |
| method trace GET 32 | 36,951.120 | 27,546.107 | +25.45% | 11/11 |
| attributes match single canonical | 1,207.500 | 899.933 | +25.47% | 11/11 |
| generate cart | 998.617 | 743.667 | +25.53% | 11/11 |
| compiled method dynamic GET 1 | 625.666 | 465.667 | +25.57% | 11/11 |
| capture groups path letters | 2,251.367 | 1,675.250 | +25.59% | 11/11 |
| host match plain dynamic 0 | 1,146.183 | 852.667 | +25.61% | 11/11 |
| cache export binary | 147.850 | 109.917 | +25.66% | 11/11 |
| attributes match many replace | 1,469.250 | 1,091.183 | +25.73% | 11/11 |
| method trace HEAD 32 | 36,868.893 | 27,373.333 | +25.75% | 11/11 |
| method trace GET 8 | 9,606.047 | 7,120.787 | +25.87% | 11/11 |
| slash wide | 1,422.684 | 1,054.317 | +25.89% | 11/11 |
| route chain 1 | 140.733 | 104.133 | +26.01% | 11/11 |
| attributes match pair plain | 1,230.150 | 909.700 | +26.05% | 11/11 |
| method match GET 0 | 1,160.734 | 858.350 | +26.05% | 11/11 |
| method trace PATCH 8 | 9,517.000 | 7,024.520 | +26.19% | 11/11 |
| new requirements anchor | 632.983 | 467.167 | +26.20% | 11/11 |
| capture groups path lookaround | 2,324.767 | 1,715.233 | +26.22% | 11/11 |
| method match PROPFIND 0 | 1,143.600 | 843.350 | +26.25% | 11/11 |
| method trace PROPFIND 8 | 9,517.300 | 7,018.350 | +26.26% | 11/11 |
| method match HEAD 0 | 1,164.567 | 858.134 | +26.31% | 11/11 |
| matcher entry empty | 213.384 | 157.217 | +26.32% | 11/11 |
| method match PATCH 0 | 1,144.083 | 842.900 | +26.33% | 11/11 |
| compiled method static PROPFIND 1 | 353.900 | 260.650 | +26.35% | 11/11 |
| attributes match pair canonical | 1,288.134 | 948.633 | +26.36% | 11/11 |
| slash prefix | 2,322.250 | 1,709.832 | +26.37% | 11/11 |
| optional context compiled query | 1,251.800 | 921.434 | +26.39% | 10/11 |
| matcher entry fixed | 219.700 | 161.434 | +26.52% | 11/11 |
| matcher entry dynamic | 219.084 | 160.950 | +26.53% | 11/11 |
| slash item | 1,163.450 | 853.917 | +26.60% | 11/11 |
| match requirements regular variable | 1,179.916 | 864.200 | +26.76% | 11/11 |
| optional path regular query | 1,279.150 | 936.300 | +26.80% | 11/11 |
| match requirements regular one rejection | 1,765.233 | 1,289.600 | +26.94% | 11/11 |
| import single 1 | 233.450 | 170.483 | +26.97% | 11/11 |
| method trace HEAD 8 | 9,676.141 | 7,058.964 | +27.05% | 11/11 |
| capture path | 117.717 | 85.867 | +27.06% | 11/11 |
| cache export multibyte | 134.850 | 98.066 | +27.28% | 11/11 |
| localized regular alias parent 16 | 1,080.400 | 785.350 | +27.31% | 11/11 |
| matcher entry host | 212.850 | 154.517 | +27.41% | 11/11 |
| host capture middle mixed | 579.883 | 420.467 | +27.49% | 11/11 |
| generated path regular literal | 1,333.334 | 966.650 | +27.50% | 11/11 |
| localized regular alias parent 512 | 1,078.983 | 781.717 | +27.55% | 11/11 |
| match requirements regular head | 1,188.516 | 860.750 | +27.58% | 11/11 |
| attributes match many mapping | 1,491.200 | 1,079.333 | +27.62% | 11/11 |
| compiled method static POST 1 | 358.867 | 259.533 | +27.68% | 11/11 |
| text quote plain | 1,675.534 | 1,211.366 | +27.70% | 11/11 |
| optional context regular query | 1,309.434 | 946.333 | +27.73% | 11/11 |
| encoding regular reserved fragment | 1,272.334 | 919.100 | +27.76% | 11/11 |
| localized regular alias 16 | 982.117 | 709.450 | +27.76% | 11/11 |
| host capture middle replace | 579.050 | 418.200 | +27.78% | 11/11 |
| localized regular alias 1 | 981.766 | 708.967 | +27.79% | 11/11 |
| path slashes | 129.216 | 93.267 | +27.82% | 11/11 |
| slash many | 5,695.293 | 4,110.544 | +27.83% | 11/11 |
| localized regular alias parent 1 | 1,087.350 | 784.750 | +27.83% | 11/11 |
| host capture first append | 580.867 | 418.667 | +27.92% | 11/11 |
| all 1 | 143.117 | 103.083 | +27.97% | 11/11 |
| localized regular alias 512 | 981.833 | 706.783 | +28.01% | 11/11 |
| host capture first replace | 580.017 | 416.750 | +28.15% | 11/11 |
| compiled method static HEAD 1 | 368.567 | 264.633 | +28.20% | 11/11 |
| cached host first 1 | 684.550 | 491.016 | +28.27% | 11/11 |
| query defaults regular many | 1,470.000 | 1,053.066 | +28.36% | 11/11 |
| host capture first mixed | 591.133 | 423.284 | +28.39% | 11/11 |
| attributes match many plain | 1,453.450 | 1,040.617 | +28.40% | 11/11 |
| absent chain 1 | 131.000 | 93.717 | +28.46% | 11/11 |
| slash extension | 1,266.333 | 905.917 | +28.46% | 11/11 |
| construct mixed | 736.767 | 526.783 | +28.50% | 11/11 |
| add dollar | 169.884 | 121.283 | +28.61% | 11/11 |
| host compiled mixed static 0 | 579.866 | 413.900 | +28.62% | 11/11 |
| cached host fallback 4 | 693.333 | 494.800 | +28.63% | 11/11 |
| host compiled vars static 0 | 582.433 | 414.717 | +28.80% | 11/11 |
| add caret | 170.200 | 121.133 | +28.83% | 11/11 |
| compiled scheme dynamic http 1 | 678.016 | 482.200 | +28.88% | 11/11 |
| new requirements absolute | 665.367 | 472.183 | +29.03% | 11/11 |
| require absolute | 195.517 | 138.750 | +29.03% | 11/11 |
| cached host first 32 | 681.550 | 483.167 | +29.11% | 11/11 |
| compiled scheme dynamic https 1 | 675.750 | 478.784 | +29.15% | 11/11 |
| attributes match many canonical | 1,517.500 | 1,074.900 | +29.17% | 11/11 |
| cached host first 4 | 683.000 | 483.150 | +29.26% | 11/11 |
| compiled scheme dynamic custom 1 | 677.384 | 479.100 | +29.27% | 11/11 |
| host capture middle append | 582.800 | 412.067 | +29.30% | 11/11 |
| cached host first 16 | 682.033 | 481.166 | +29.45% | 11/11 |
| encoding regular reserved both | 1,687.650 | 1,189.467 | +29.52% | 11/11 |
| host capture pair replace | 645.316 | 454.750 | +29.53% | 11/11 |
| method match GET 1 | 1,986.900 | 1,399.900 | +29.54% | 11/11 |
| compiled method static GET 1 | 370.067 | 258.950 | +30.03% | 11/11 |
| host capture pair mixed | 654.033 | 456.467 | +30.21% | 11/11 |
| query defaults regular numeric | 1,861.400 | 1,296.283 | +30.36% | 11/11 |
| matcher entry canonical | 253.800 | 176.683 | +30.38% | 11/11 |
| new requirements single | 625.600 | 435.234 | +30.43% | 11/11 |
| method match HEAD 1 | 2,002.234 | 1,391.667 | +30.49% | 11/11 |
| import priority 1 | 375.217 | 260.283 | +30.63% | 11/11 |
| method match PATCH 1 | 1,967.233 | 1,364.634 | +30.63% | 11/11 |
| method match PROPFIND 1 | 1,968.700 | 1,365.067 | +30.66% | 11/11 |
| cached host after 1 | 784.883 | 543.417 | +30.76% | 11/11 |
| generated path regular dots | 997.150 | 690.316 | +30.77% | 11/11 |
| add defaults mixed | 107.117 | 73.934 | +30.98% | 11/11 |
| capture both | 148.984 | 102.700 | +31.07% | 11/11 |
| compiled scheme static http 1 | 399.183 | 274.383 | +31.26% | 11/11 |
| cache export name | 118.050 | 81.100 | +31.30% | 11/11 |
| add options named | 101.383 | 69.616 | +31.33% | 11/11 |
| compiled scheme static custom 1 | 395.467 | 271.400 | +31.37% | 11/11 |
| authority compiled fragment | 1,558.033 | 1,067.766 | +31.47% | 11/11 |
| host capture pair append | 649.850 | 444.450 | +31.61% | 11/11 |
| compiled scheme static https 1 | 396.950 | 271.116 | +31.70% | 11/11 |
| match requirements regular several rejections | 3,904.767 | 2,659.400 | +31.89% | 11/11 |
| host capture triple replace | 731.267 | 497.933 | +31.91% | 11/11 |
| method match PATCH 32 | 29,846.107 | 20,275.000 | +32.07% | 11/11 |
| text quote linked | 4,130.918 | 2,805.750 | +32.08% | 11/11 |
| host capture triple mixed | 731.334 | 496.717 | +32.08% | 11/11 |
| method match PROPFIND 32 | 29,847.773 | 20,254.453 | +32.14% | 11/11 |
| method match GET 32 | 30,223.880 | 20,496.107 | +32.19% | 11/11 |
| add options mixed | 105.317 | 71.300 | +32.30% | 11/11 |
| import alias 1 | 286.966 | 193.450 | +32.59% | 11/11 |
| capture new | 76.734 | 51.633 | +32.71% | 10/11 |
| text quote slashes | 2,689.777 | 1,805.622 | +32.87% | 11/11 |
| path empty | 108.033 | 72.500 | +32.89% | 11/11 |
| query defaults regular changed | 1,895.683 | 1,272.066 | +32.90% | 11/11 |
| path root | 109.884 | 73.700 | +32.93% | 11/11 |
| add binary | 176.583 | 118.350 | +32.98% | 11/11 |
| method match HEAD 32 | 30,381.667 | 20,356.667 | +33.00% | 11/11 |
| add both | 178.466 | 119.567 | +33.00% | 11/11 |
| text quote nul | 2,951.330 | 1,976.891 | +33.02% | 11/11 |
| static conflict short | 20,124.462 | 13,458.859 | +33.12% | 11/11 |
| encoding regular mixed fragment | 1,473.250 | 984.350 | +33.19% | 11/11 |
| cache export path | 122.633 | 81.816 | +33.28% | 11/11 |
| cached host after 4 | 1,087.200 | 724.534 | +33.36% | 11/11 |
| path spaces | 141.967 | 94.517 | +33.42% | 11/11 |
| method match PATCH 8 | 7,735.108 | 5,133.574 | +33.63% | 11/11 |
| method match GET 8 | 7,840.253 | 5,202.318 | +33.65% | 11/11 |
| method match PROPFIND 8 | 7,751.957 | 5,138.087 | +33.72% | 11/11 |
| common prefix fixed | 2,609.900 | 1,727.500 | +33.81% | 11/11 |
| compiled pattern long | 2,927.750 | 1,936.167 | +33.87% | 11/11 |
| text quote dots | 2,929.322 | 1,933.824 | +33.98% | 11/11 |
| text quote dash | 2,925.270 | 1,928.071 | +34.09% | 11/11 |
| host capture triple append | 736.034 | 483.683 | +34.29% | 11/11 |
| construct named | 721.633 | 472.250 | +34.56% | 11/11 |
| add inner | 170.383 | 111.366 | +34.64% | 11/11 |
| method match HEAD 8 | 7,908.242 | 5,163.209 | +34.71% | 11/11 |
| add plain | 167.317 | 109.184 | +34.74% | 11/11 |
| text quote mixed | 3,421.467 | 2,229.533 | +34.84% | 11/11 |
| encoding regular unicode both | 1,796.634 | 1,160.984 | +35.38% | 11/11 |
| static conflict slash | 28,463.710 | 18,341.403 | +35.56% | 11/11 |
| add mixed | 191.500 | 122.516 | +36.02% | 11/11 |
| construct packed | 726.650 | 464.150 | +36.12% | 11/11 |
| common prefix variable | 3,748.734 | 2,392.167 | +36.19% | 11/11 |
| text quote binary | 2,610.844 | 1,666.016 | +36.19% | 11/11 |
| new wide | 684.300 | 435.183 | +36.40% | 11/11 |
| cached host after 16 | 2,252.135 | 1,425.212 | +36.72% | 11/11 |
| iterate 8 | 755.133 | 476.750 | +36.87% | 11/11 |
| add wide | 178.816 | 112.717 | +36.97% | 11/11 |
| set options single | 99.950 | 62.800 | +37.17% | 11/11 |
| host tree pair | 4,418.566 | 2,772.833 | +37.25% | 11/11 |
| text quote unicode | 2,501.100 | 1,567.276 | +37.34% | 11/11 |
| encoding compiled reserved fragment | 1,551.300 | 968.416 | +37.57% | 11/11 |
| cached host fallback 16 | 1,877.404 | 1,170.673 | +37.64% | 11/11 |
| import aliases hide 4 | 1,250.767 | 776.333 | +37.93% | 11/11 |
| path absolute | 128.366 | 78.083 | +39.17% | 11/11 |
| replace 8 | 991.284 | 602.866 | +39.18% | 11/11 |
| path binary | 127.700 | 77.534 | +39.28% | 11/11 |
| cached host after 32 | 3,843.487 | 2,330.667 | +39.36% | 11/11 |
| cached host fallback 32 | 3,452.449 | 2,091.346 | +39.42% | 11/11 |
| encoding regular reserved query | 1,739.000 | 1,050.400 | +39.60% | 11/11 |
| common prefix one | 467.383 | 280.483 | +39.99% | 11/11 |
| common prefix incomplete | 1,795.600 | 1,075.133 | +40.12% | 11/11 |
| set requirements empty | 65.733 | 38.783 | +41.00% | 11/11 |
| add options packed | 109.950 | 64.600 | +41.25% | 11/11 |
| encoding regular long query | 3,961.667 | 2,321.866 | +41.39% | 11/11 |
| new requirements mixed | 898.917 | 524.950 | +41.60% | 11/11 |
| add absolute | 216.566 | 126.183 | +41.73% | 11/11 |
| compile aliases 8 | 6,044.872 | 3,521.359 | +41.75% | 11/11 |
| common prefix bytes | 1,750.966 | 1,017.166 | +41.91% | 11/11 |
| set options mixed | 158.216 | 91.650 | +42.07% | 11/11 |
| set defaults empty | 65.350 | 37.666 | +42.36% | 11/11 |
| import aliases overlap 4 | 759.233 | 437.233 | +42.41% | 11/11 |
| static conflict middle | 67,129.464 | 38,645.821 | +42.43% | 11/11 |
| common prefix order | 3,202.000 | 1,837.400 | +42.62% | 11/11 |
| import aliases restore 4 | 1,200.533 | 688.117 | +42.68% | 11/11 |
| common prefix unrelated | 2,073.229 | 1,182.073 | +42.98% | 11/11 |
| all 2 | 213.767 | 121.600 | +43.12% | 11/11 |
| set options named | 158.150 | 89.900 | +43.16% | 11/11 |
| static conflict unicode | 36,938.288 | 20,983.173 | +43.19% | 11/11 |
| static conflict many static | 93,062.500 | 52,623.091 | +43.45% | 11/11 |
| text quote path | 2,319.377 | 1,309.675 | +43.53% | 11/11 |
| encoding compiled long both | 6,876.600 | 3,874.600 | +43.66% | 11/11 |
| absent chain 2 | 211.800 | 119.300 | +43.67% | 11/11 |
| static conflict reject | 48,456.432 | 27,164.773 | +43.94% | 11/11 |
| import aliases disjoint 4 | 744.083 | 413.300 | +44.46% | 11/11 |
| route chain 2 | 220.500 | 121.917 | +44.71% | 11/11 |
| set options empty | 62.100 | 34.283 | +44.79% | 11/11 |
| add requirements anchor | 133.584 | 72.884 | +45.44% | 11/11 |
| set defaults mixed | 171.800 | 93.017 | +45.86% | 11/11 |
| compiled method dynamic HEAD 8 | 1,223.500 | 658.866 | +46.15% | 11/11 |
| static conflict host | 55,416.659 | 29,507.122 | +46.75% | 11/11 |
| add defaults named | 104.617 | 55.316 | +47.12% | 11/11 |
| import overlap 4 | 843.784 | 445.850 | +47.16% | 11/11 |
| capture wide | 765.550 | 404.167 | +47.21% | 11/11 |
| static conflict late | 53,582.256 | 28,271.385 | +47.24% | 11/11 |
| optional path compiled six | 1,017.600 | 530.916 | +47.83% | 11/11 |
| generated path regular mixed | 1,378.417 | 715.050 | +48.13% | 11/11 |
| new requirements packed | 965.883 | 500.250 | +48.21% | 11/11 |
| import resource 4 | 578.683 | 297.500 | +48.59% | 11/11 |
| generated path compiled long | 9,412.800 | 4,838.000 | +48.60% | 11/11 |
| static conflict long | 50,948.864 | 26,156.250 | +48.66% | 11/11 |
| import disjoint 4 | 829.284 | 424.500 | +48.81% | 11/11 |
| generated path regular long | 9,498.200 | 4,821.267 | +49.24% | 11/11 |
| static conflict methods | 57,672.756 | 29,266.268 | +49.25% | 11/11 |
| cycle 32 | 6,018.696 | 3,049.814 | +49.33% | 11/11 |
| compiled method dynamic PROPFIND 8 | 1,219.233 | 615.400 | +49.53% | 11/11 |
| compiled method dynamic POST 8 | 1,220.234 | 611.700 | +49.87% | 11/11 |
| prefix order short | 4,870.334 | 2,439.416 | +49.91% | 11/11 |
| compiled method dynamic GET 8 | 1,225.134 | 613.600 | +49.92% | 11/11 |
| set options packed | 161.600 | 80.884 | +49.95% | 11/11 |
| common prefix nested | 4,241.996 | 2,108.643 | +50.29% | 11/11 |
| static conflict priority | 44,089.750 | 21,909.462 | +50.31% | 11/11 |
| compiled method static HEAD 8 | 903.466 | 448.934 | +50.31% | 11/11 |
| common prefix utf8 | 2,107.700 | 1,042.200 | +50.55% | 11/11 |
| capture collisions | 733.434 | 362.150 | +50.62% | 11/11 |
| optional path compiled four | 900.800 | 443.783 | +50.73% | 11/11 |
| set requirements anchor | 176.783 | 86.933 | +50.82% | 11/11 |
| set options wide | 1,003.733 | 492.400 | +50.94% | 11/11 |
| cache string line | 777.110 | 381.202 | +50.95% | 11/11 |
| all 8 | 535.133 | 262.183 | +51.01% | 11/11 |
| add requirements single | 122.684 | 60.034 | +51.07% | 11/11 |
| static conflict binary | 58,161.308 | 28,415.590 | +51.14% | 11/11 |
| unrooted | 303.117 | 146.984 | +51.51% | 11/11 |
| set defaults single | 98.067 | 47.417 | +51.65% | 11/11 |
| empty | 279.550 | 134.200 | +51.99% | 11/11 |
| add defaults packed | 104.800 | 50.233 | +52.07% | 11/11 |
| root | 254.050 | 121.700 | +52.10% | 11/11 |
| host tree small | 8,635.133 | 4,131.933 | +52.15% | 11/11 |
| text quote large | 6,455.943 | 3,058.812 | +52.62% | 11/11 |
| import aliases hide 16 | 3,927.134 | 1,849.600 | +52.90% | 11/11 |
| common prefix deep | 99,835.474 | 46,666.667 | +53.26% | 11/11 |
| cache string spill | 240.717 | 112.417 | +53.30% | 11/11 |
| compiled method static PROPFIND 8 | 891.434 | 415.834 | +53.35% | 11/11 |
| common prefix siblings | 2,233.634 | 1,038.966 | +53.49% | 11/11 |
| add requirements absolute | 169.316 | 78.600 | +53.58% | 11/11 |
| directory | 284.684 | 130.567 | +54.14% | 11/11 |
| compiled method static POST 8 | 897.300 | 409.700 | +54.34% | 11/11 |
| compiled scheme dynamic custom 8 | 1,339.800 | 611.133 | +54.39% | 11/11 |
| import priority 4 | 872.134 | 396.950 | +54.49% | 11/11 |
| compiled scheme dynamic https 8 | 1,351.333 | 613.234 | +54.62% | 11/11 |
| compiled scheme dynamic http 8 | 1,339.400 | 607.767 | +54.62% | 11/11 |
| common prefix escape | 2,280.634 | 1,030.134 | +54.83% | 11/11 |
| host tree mixed | 160,829.590 | 72,056.090 | +55.20% | 11/11 |
| encoding regular long both | 7,040.800 | 3,126.133 | +55.60% | 11/11 |
| optional path compiled several | 1,259.783 | 557.733 | +55.73% | 11/11 |
| host tree dump | 340,511.769 | 150,740.385 | +55.73% | 11/11 |
| compiled method static GET 8 | 902.567 | 398.166 | +55.89% | 11/11 |
| set requirements absolute | 211.850 | 91.883 | +56.63% | 11/11 |
| import aliases single 4 | 408.833 | 176.633 | +56.80% | 11/11 |
| cache string boundary | 167.983 | 71.967 | +57.16% | 11/11 |
| encoding compiled long fragment | 3,796.733 | 1,618.267 | +57.38% | 11/11 |
| host tree requirements | 122,318.647 | 52,019.231 | +57.47% | 11/11 |
| host compiled vars static 8 | 1,035.533 | 438.283 | +57.68% | 11/11 |
| host compiled mixed static 8 | 1,045.100 | 438.800 | +58.01% | 11/11 |
| import aliases restore 16 | 3,777.400 | 1,585.333 | +58.03% | 11/11 |
| cache string controller | 484.634 | 202.800 | +58.15% | 11/11 |
| host tree optional | 94,660.457 | 39,417.870 | +58.36% | 11/11 |
| static conflict many | 104,293.269 | 42,915.077 | +58.85% | 11/11 |
| optional path compiled two | 803.700 | 329.067 | +59.06% | 11/11 |
| compiled scheme static custom 8 | 1,003.966 | 410.834 | +59.08% | 11/11 |
| optional path compiled custom | 728.917 | 298.067 | +59.11% | 11/11 |
| optional path compiled one | 712.833 | 291.334 | +59.13% | 11/11 |
| compiled scheme static https 8 | 1,008.433 | 409.833 | +59.36% | 11/11 |
| encoding regular long fragment | 3,906.534 | 1,583.800 | +59.46% | 11/11 |
| double slash | 342.033 | 138.000 | +59.65% | 11/11 |
| compiled scheme static http 8 | 1,013.134 | 407.433 | +59.78% | 11/11 |
| host tree binary | 16,907.051 | 6,758.147 | +60.03% | 11/11 |
| binary | 319.300 | 126.616 | +60.35% | 11/11 |
| optional path compiled equal | 723.083 | 286.217 | +60.42% | 11/11 |
| import alias 4 | 517.600 | 204.133 | +60.56% | 11/11 |
| optional path compiled prefix | 1,148.033 | 452.634 | +60.57% | 11/11 |
| compiled method static HEAD 32 | 2,649.084 | 1,041.584 | +60.68% | 11/11 |
| compiled method dynamic HEAD 32 | 3,169.500 | 1,234.000 | +61.07% | 11/11 |
| backslash | 333.100 | 129.650 | +61.08% | 11/11 |
| localized compiled exact 1 | 744.200 | 289.250 | +61.13% | 11/11 |
| different | 376.566 | 146.200 | +61.18% | 11/11 |
| import single 4 | 462.617 | 177.516 | +61.63% | 11/11 |
| localized compiled regional 1 | 734.733 | 280.000 | +61.89% | 11/11 |
| optional path compiled required | 1,089.350 | 414.050 | +61.99% | 11/11 |
| localized compiled exact 16 | 742.367 | 281.200 | +62.12% | 11/11 |
| optional path compiled empty | 674.583 | 255.034 | +62.19% | 11/11 |
| route chain 4 | 427.500 | 161.450 | +62.23% | 11/11 |
| construct wide | 2,373.200 | 895.733 | +62.26% | 11/11 |
| localized compiled exact 512 | 745.233 | 280.200 | +62.40% | 11/11 |
| space | 345.416 | 129.717 | +62.45% | 11/11 |
| optional path compiled encoded | 1,305.900 | 490.167 | +62.47% | 11/11 |
| localized compiled regional 512 | 735.233 | 275.550 | +62.52% | 11/11 |
| localized compiled alias 512 | 734.000 | 274.750 | +62.57% | 11/11 |
| localized compiled regional 16 | 737.967 | 276.084 | +62.59% | 11/11 |
| optional context compiled default | 783.267 | 293.016 | +62.59% | 11/11 |
| optional path compiled string | 719.467 | 268.800 | +62.64% | 11/11 |
| text quote end | 4,225.418 | 1,574.000 | +62.75% | 11/11 |
| common prefix group | 2,905.134 | 1,076.434 | +62.95% | 11/11 |
| host tree dynamic | 290,625.538 | 107,476.487 | +63.02% | 11/11 |
| localized compiled alias 16 | 738.517 | 272.933 | +63.04% | 11/11 |
| optional path compiled partial | 1,088.667 | 401.550 | +63.12% | 11/11 |
| absent chain 4 | 422.334 | 155.600 | +63.16% | 11/11 |
| localized compiled alias 1 | 734.216 | 270.484 | +63.16% | 11/11 |
| optional path compiled root | 633.234 | 232.983 | +63.21% | 11/11 |
| host compiled host static 8 | 778.600 | 286.050 | +63.26% | 11/11 |
| host tree priorities | 35,610.045 | 13,082.000 | +63.26% | 11/11 |
| localized compiled parent 1 | 825.500 | 302.016 | +63.41% | 11/11 |
| optional context compiled identical | 786.283 | 286.083 | +63.62% | 11/11 |
| add options wide | 726.200 | 263.933 | +63.66% | 11/11 |
| parameters compiled partial | 1,032.184 | 375.067 | +63.66% | 11/11 |
| add requirements mixed | 380.167 | 138.000 | +63.70% | 11/11 |
| host tree static | 33,451.391 | 12,128.468 | +63.74% | 11/11 |
| host tree utf8 | 33,536.590 | 12,157.590 | +63.75% | 11/11 |
| optional context compiled overridden | 794.800 | 287.883 | +63.78% | 11/11 |
| optional path compiled mixed | 1,315.150 | 476.266 | +63.79% | 11/11 |
| localized compiled parent 16 | 816.366 | 295.150 | +63.85% | 11/11 |
| localized compiled multi 1 | 826.883 | 298.933 | +63.85% | 11/11 |
| localized compiled parent 512 | 812.566 | 293.450 | +63.89% | 11/11 |
| localized compiled base 1 | 605.616 | 216.900 | +64.19% | 11/11 |
| first colon | 381.733 | 136.184 | +64.32% | 11/11 |
| localized compiled multi 512 | 825.367 | 294.100 | +64.37% | 11/11 |
| import aliases overlap 16 | 2,466.800 | 877.400 | +64.43% | 11/11 |
| host tree methods | 49,980.365 | 17,736.779 | +64.51% | 11/11 |
| parameters compiled default | 1,042.917 | 369.816 | +64.54% | 11/11 |
| localized compiled alias parent 512 | 807.300 | 285.783 | +64.60% | 11/11 |
| parent | 376.250 | 133.150 | +64.61% | 11/11 |
| localized compiled multi 16 | 826.067 | 291.650 | +64.69% | 11/11 |
| localized compiled alias parent 16 | 808.117 | 285.233 | +64.70% | 11/11 |
| optional context compiled root | 715.250 | 251.967 | +64.77% | 11/11 |
| host tree defaults | 67,127.667 | 23,510.679 | +64.98% | 11/11 |
| localized compiled other 1 | 677.566 | 237.200 | +64.99% | 11/11 |
| host tree localized | 50,802.481 | 17,770.433 | +65.02% | 11/11 |
| capture groups host many | 7,072.134 | 2,471.950 | +65.05% | 11/11 |
| compiled method static PROPFIND 32 | 2,618.418 | 912.666 | +65.14% | 11/11 |
| localized compiled alias parent 1 | 814.533 | 283.067 | +65.25% | 11/11 |
| compiled method dynamic PROPFIND 32 | 3,176.500 | 1,098.666 | +65.41% | 11/11 |
| emitted path compiled optional | 1,027.450 | 355.167 | +65.43% | 11/11 |
| parameters compiled fixed | 584.600 | 202.017 | +65.44% | 11/11 |
| localized compiled other 16 | 680.084 | 234.467 | +65.52% | 11/11 |
| prefix order eight | 10,510.949 | 3,619.926 | +65.56% | 11/11 |
| optional context compiled null | 759.617 | 261.250 | +65.61% | 11/11 |
| optional context compiled cast | 792.816 | 272.633 | +65.61% | 11/11 |
| generated path compiled static | 590.900 | 202.200 | +65.78% | 11/11 |
| localized compiled other 512 | 679.017 | 231.266 | +65.94% | 11/11 |
| localized compiled missing 1 | 671.500 | 227.383 | +66.14% | 11/11 |
| set requirements mixed | 423.500 | 143.350 | +66.15% | 11/11 |
| optional path compiled index | 599.300 | 202.217 | +66.26% | 11/11 |
| emitted path compiled letters | 913.633 | 308.267 | +66.26% | 11/11 |
| optional path compiled provided | 951.350 | 320.567 | +66.30% | 11/11 |
| compiled method dynamic POST 32 | 3,164.834 | 1,065.666 | +66.33% | 11/11 |
| set requirements single | 169.017 | 56.700 | +66.45% | 11/11 |
| compiled method static POST 32 | 2,627.916 | 881.334 | +66.46% | 11/11 |
| host tree large | 199,331.731 | 66,637.808 | +66.57% | 11/11 |
| optional context compiled unicode | 898.833 | 300.483 | +66.57% | 10/11 |
| optional path compiled inner | 1,223.517 | 405.383 | +66.87% | 11/11 |
| cache string local | 240.566 | 79.567 | +66.93% | 11/11 |
| authority compiled no host | 602.533 | 199.150 | +66.95% | 11/11 |
| localized compiled base 512 | 612.683 | 202.450 | +66.96% | 11/11 |
| optional path compiled important | 901.800 | 297.334 | +67.03% | 11/11 |
| iterate 32 | 3,931.200 | 1,289.800 | +67.19% | 11/11 |
| import aliases disjoint 16 | 2,298.666 | 753.534 | +67.22% | 11/11 |
| path wide | 268.150 | 87.884 | +67.23% | 11/11 |
| compiled method dynamic GET 32 | 3,202.000 | 1,048.666 | +67.25% | 11/11 |
| localized compiled base 16 | 614.133 | 201.017 | +67.27% | 11/11 |
| partial | 413.983 | 135.483 | +67.27% | 11/11 |
| authority compiled no scheme | 638.233 | 208.416 | +67.34% | 11/11 |
| authority compiled port | 727.184 | 237.450 | +67.35% | 11/11 |
| query defaults compiled empty | 917.300 | 299.350 | +67.37% | 11/11 |
| compiled method static GET 32 | 2,630.334 | 855.334 | +67.48% | 11/11 |
| optional path compiled context | 934.150 | 303.617 | +67.50% | 11/11 |
| authority compiled plain | 600.100 | 195.000 | +67.51% | 11/11 |
| authority compiled http | 675.034 | 219.050 | +67.55% | 11/11 |
| authority compiled https | 669.583 | 216.934 | +67.60% | 11/11 |
| host tree shared | 65,033.128 | 21,061.423 | +67.61% | 11/11 |
| authority compiled secure | 730.667 | 236.400 | +67.65% | 11/11 |
| optional context compiled changed | 1,016.416 | 328.683 | +67.66% | 11/11 |
| authority compiled network | 660.934 | 213.683 | +67.67% | 11/11 |
| authority compiled network port | 725.700 | 233.833 | +67.78% | 11/11 |
| localized compiled missing 16 | 669.633 | 215.266 | +67.85% | 11/11 |
| authority compiled custom | 651.866 | 207.834 | +68.12% | 11/11 |
| localized compiled missing 512 | 673.350 | 214.350 | +68.17% | 11/11 |
| emitted path compiled slug | 908.667 | 288.550 | +68.24% | 11/11 |
| localized compiled fallback 1 | 744.967 | 236.417 | +68.26% | 11/11 |
| optional context compiled explicit | 1,025.833 | 325.150 | +68.30% | 11/11 |
| optional path compiled changed | 1,644.784 | 519.784 | +68.40% | 11/11 |
| authority compiled ipv6 | 1,058.400 | 330.450 | +68.78% | 11/11 |
| new requirements wide | 4,672.811 | 1,457.663 | +68.81% | 11/11 |
| query defaults compiled loose | 1,079.516 | 336.167 | +68.86% | 11/11 |
| query defaults compiled same | 1,062.883 | 329.467 | +69.00% | 11/11 |
| capture groups path many | 6,594.300 | 2,041.200 | +69.05% | 11/11 |
| import overlap 16 | 2,842.800 | 877.867 | +69.12% | 11/11 |
| generated path compiled plain | 917.050 | 283.150 | +69.12% | 11/11 |
| optional context compiled important | 964.367 | 297.650 | +69.14% | 11/11 |
| sibling | 342.850 | 105.717 | +69.17% | 11/11 |
| cache string page | 396.367 | 122.200 | +69.17% | 11/11 |
| emitted path compiled number | 925.283 | 284.950 | +69.20% | 11/11 |
| localized compiled fallback 16 | 739.184 | 227.600 | +69.21% | 11/11 |
| parameters compiled one | 926.350 | 284.866 | +69.25% | 11/11 |
| emitted path compiled suffix | 1,252.333 | 382.950 | +69.42% | 11/11 |
| localized compiled fallback 512 | 745.717 | 227.783 | +69.45% | 11/11 |
| set defaults named | 159.250 | 48.483 | +69.56% | 11/11 |
| import priority 16 | 2,684.466 | 816.600 | +69.58% | 11/11 |
| parameters compiled override | 891.634 | 271.184 | +69.59% | 11/11 |
| parameters compiled reverse | 1,197.633 | 362.900 | +69.70% | 11/11 |
| parameters compiled locale | 1,270.067 | 384.017 | +69.76% | 11/11 |
| optional context compiled important override | 967.300 | 292.383 | +69.77% | 11/11 |
| common prefix optional | 3,672.233 | 1,109.334 | +69.79% | 11/11 |
| parameters compiled context | 879.350 | 265.366 | +69.82% | 11/11 |
| emitted path compiled spaces | 1,080.033 | 325.616 | +69.85% | 11/11 |
| emitted path compiled string | 894.234 | 269.384 | +69.88% | 11/11 |
| import aliases hide 64 | 21,323.718 | 6,405.981 | +69.96% | 11/11 |
| import aliases overlap 1024 | 135,342.556 | 40,393.556 | +70.15% | 11/11 |
| compiled scheme dynamic custom 32 | 3,523.168 | 1,045.416 | +70.33% | 11/11 |
| cache string joined | 969.333 | 285.934 | +70.50% | 11/11 |
| compiled scheme dynamic https 32 | 3,534.418 | 1,036.500 | +70.67% | 11/11 |
| set defaults packed | 163.566 | 47.933 | +70.69% | 11/11 |
| parameters compiled two | 1,166.734 | 341.767 | +70.71% | 11/11 |
| optional path compiled extra | 1,119.600 | 326.817 | +70.81% | 11/11 |
| compiled scheme dynamic http 32 | 3,513.084 | 1,023.416 | +70.87% | 11/11 |
| parameters compiled four | 1,559.267 | 451.434 | +71.05% | 11/11 |
| compiled scheme static custom 32 | 2,976.666 | 857.834 | +71.18% | 11/11 |
| other colon | 394.983 | 113.700 | +71.21% | 11/11 |
| parameters compiled nine | 2,798.017 | 805.183 | +71.22% | 11/11 |
| compiled scheme static https 32 | 2,968.250 | 853.668 | +71.24% | 11/11 |
| generated path compiled dots | 901.733 | 259.184 | +71.26% | 11/11 |
| emitted path compiled dot | 1,013.783 | 288.867 | +71.51% | 11/11 |
| import disjoint 16 | 2,682.466 | 763.600 | +71.53% | 11/11 |
| static conflict large | 351,365.385 | 99,948.769 | +71.55% | 11/11 |
| import aliases overlap 64 | 8,636.756 | 2,452.455 | +71.60% | 11/11 |
| parameters compiled eight | 2,540.783 | 717.750 | +71.75% | 11/11 |
| emitted path compiled slash | 997.667 | 281.117 | +71.82% | 11/11 |
| emitted path compiled several | 1,749.483 | 490.800 | +71.95% | 11/11 |
| import aliases overlap 256 | 33,378.205 | 9,353.641 | +71.98% | 11/11 |
| compiled scheme static http 32 | 3,004.000 | 836.334 | +72.16% | 11/11 |
| query defaults compiled mixed | 1,363.083 | 379.167 | +72.18% | 11/11 |
| replace 32 | 6,222.667 | 1,728.466 | +72.22% | 11/11 |
| generated path compiled reserved | 1,182.483 | 326.900 | +72.35% | 11/11 |
| query defaults compiled changed | 1,361.350 | 357.466 | +73.74% | 11/11 |
| parameters compiled extra | 1,302.534 | 341.083 | +73.81% | 11/11 |
| add requirements packed | 447.083 | 116.983 | +73.83% | 11/11 |
| cache export sparse | 783.000 | 204.533 | +73.88% | 11/11 |
| query defaults compiled one | 984.083 | 256.633 | +73.92% | 11/11 |
| route chain 8 | 887.250 | 231.183 | +73.94% | 11/11 |
| set requirements wide | 4,201.388 | 1,082.933 | +74.22% | 11/11 |
| import aliases restore 64 | 20,998.128 | 5,377.404 | +74.39% | 11/11 |
| cache export defaults | 837.384 | 213.385 | +74.52% | 11/11 |
| absent chain 8 | 887.833 | 224.850 | +74.67% | 11/11 |
| encoding compiled mixed query | 1,087.717 | 275.116 | +74.71% | 11/11 |
| import overlap 1024 | 161,657.333 | 40,703.667 | +74.82% | 11/11 |
| generated path compiled hidden | 1,308.966 | 326.383 | +75.07% | 11/11 |
| import aliases disjoint 1024 | 127,453.667 | 31,453.778 | +75.32% | 11/11 |
| import aliases disjoint 64 | 7,986.109 | 1,969.551 | +75.34% | 11/11 |
| query defaults compiled many | 1,274.667 | 313.683 | +75.39% | 11/11 |
| import aliases disjoint 256 | 31,256.410 | 7,686.949 | +75.41% | 11/11 |
| encoding compiled unicode query | 1,084.617 | 265.267 | +75.54% | 11/11 |
| generated path compiled literal | 1,247.367 | 304.466 | +75.59% | 11/11 |
| import resource 16 | 1,447.000 | 352.867 | +75.61% | 11/11 |
| set requirements packed | 497.333 | 121.217 | +75.63% | 11/11 |
| import overlap 64 | 10,161.058 | 2,448.987 | +75.90% | 11/11 |
| compile aliases 32 | 90,052.000 | 21,500.000 | +76.12% | 11/11 |
| cache string late | 1,323.834 | 315.500 | +76.17% | 11/11 |
| add requirements wide | 4,014.022 | 955.663 | +76.19% | 11/11 |
| encoding compiled long query | 3,862.466 | 912.866 | +76.37% | 11/11 |
| deep parent | 960.217 | 224.267 | +76.64% | 11/11 |
| all 32 | 3,422.266 | 791.400 | +76.87% | 11/11 |
| import overlap 256 | 39,697.667 | 9,090.821 | +77.10% | 11/11 |
| query defaults compiled disjoint | 1,641.700 | 366.517 | +77.67% | 11/11 |
| host compiled vars static 32 | 2,374.433 | 526.450 | +77.83% | 11/11 |
| optional path compiled extra keys | 1,704.516 | 377.517 | +77.85% | 11/11 |
| host compiled mixed static 32 | 2,378.484 | 520.800 | +78.10% | 11/11 |
| import aliases hide 256 | 104,777.769 | 22,923.077 | +78.12% | 11/11 |
| authority compiled query | 1,183.566 | 256.883 | +78.30% | 11/11 |
| generated path compiled mixed | 1,291.600 | 277.233 | +78.54% | 11/11 |
| cache export entry | 1,646.591 | 349.322 | +78.79% | 11/11 |
| import aliases single 16 | 1,117.734 | 236.133 | +78.87% | 11/11 |
| prefix order nested | 55,450.590 | 11,624.199 | +79.04% | 11/11 |
| cache export sequential | 443.528 | 92.887 | +79.06% | 11/11 |
| cycle 128 | 48,142.579 | 10,015.316 | +79.20% | 11/11 |
| prefix order last | 37,137.469 | 7,724.490 | +79.20% | 11/11 |
| import disjoint 64 | 9,594.282 | 1,973.026 | +79.44% | 11/11 |
| import disjoint 1024 | 154,217.667 | 31,518.556 | +79.56% | 11/11 |
| prefix order dynamic | 37,410.928 | 7,592.696 | +79.70% | 11/11 |
| add defaults wide | 754.533 | 151.134 | +79.97% | 11/11 |
| prefix order middle | 38,993.197 | 7,743.762 | +80.14% | 11/11 |
| cache string binary | 810.975 | 160.264 | +80.24% | 11/11 |
| encoding compiled reserved query | 1,207.650 | 237.833 | +80.31% | 11/11 |
| cache export matcher | 27,247.865 | 5,337.340 | +80.41% | 11/11 |
| import disjoint 256 | 37,638.897 | 7,236.103 | +80.77% | 11/11 |
| prefix order wide | 35,419.340 | 6,789.263 | +80.83% | 11/11 |
| common prefix wide | 35,474.090 | 6,770.564 | +80.91% | 11/11 |
| prefix order first | 40,848.918 | 7,766.721 | +80.99% | 11/11 |
| import aliases restore 256 | 104,020.308 | 19,618.590 | +81.14% | 11/11 |
| import alias 16 | 1,384.000 | 258.800 | +81.30% | 11/11 |
| prefix order parent | 43,646.435 | 8,157.007 | +81.31% | 11/11 |
| cache string multibyte | 881.402 | 164.366 | +81.35% | 11/11 |
| cache export aliases | 10,969.615 | 2,042.531 | +81.38% | 11/11 |
| cache string early | 1,328.834 | 245.916 | +81.49% | 11/11 |
| cache export generator | 2,316.606 | 427.584 | +81.54% | 11/11 |
| prefix order group | 41,506.942 | 7,655.188 | +81.56% | 11/11 |
| import aliases hide 1024 | 554,606.444 | 101,958.333 | +81.62% | 11/11 |
| prefix order class | 41,805.254 | 7,669.080 | +81.66% | 11/11 |
| prefix order bytes | 45,110.203 | 8,084.536 | +82.08% | 11/11 |
| prefix order utf8 | 45,580.913 | 8,117.754 | +82.19% | 11/11 |
| prefix order escape | 45,682.362 | 8,093.297 | +82.28% | 11/11 |
| prefix order barrier | 41,195.957 | 7,252.717 | +82.39% | 11/11 |
| host compiled host static 32 | 2,103.517 | 369.883 | +82.42% | 11/11 |
| encoding compiled binary query | 1,430.483 | 251.116 | +82.45% | 11/11 |
| import single 16 | 1,327.467 | 232.934 | +82.45% | 11/11 |
| parameters compiled fixed query | 1,449.400 | 247.150 | +82.95% | 11/11 |
| encoding compiled plain query | 1,428.066 | 236.816 | +83.42% | 11/11 |
| import aliases restore 1024 | 544,638.889 | 89,398.111 | +83.59% | 11/11 |
| import priority 64 | 16,571.314 | 2,647.436 | +84.02% | 11/11 |
| new requirements plain | 3,580.128 | 539.529 | +84.93% | 11/11 |
| add requirements plain | 2,827.990 | 369.526 | +86.93% | 11/11 |
| cache string path | 1,556.091 | 199.017 | +87.21% | 11/11 |
| cache string regex | 1,496.750 | 190.334 | +87.28% | 11/11 |
| route chain 32 | 5,277.913 | 668.003 | +87.34% | 11/11 |
| cache export ids | 2,506.413 | 315.308 | +87.42% | 11/11 |
| absent chain 32 | 4,642.494 | 583.599 | +87.43% | 11/11 |
| cache export long | 1,570.317 | 197.233 | +87.44% | 11/11 |
| prefix order alphabet | 86,645.406 | 10,788.198 | +87.55% | 11/11 |
| iterate 256 | 75,119.654 | 8,842.410 | +88.23% | 11/11 |
| import resource 64 | 5,046.744 | 541.128 | +89.28% | 11/11 |
| import priority 256 | 87,373.923 | 9,298.077 | +89.36% | 11/11 |
| cache string defaults | 2,394.704 | 250.599 | +89.54% | 11/11 |
| import aliases single 64 | 4,157.314 | 424.410 | +89.79% | 11/11 |
| cache string large | 4,528.340 | 435.939 | +90.37% | 11/11 |
| iterate 1024 | 398,473.684 | 38,278.526 | +90.39% | 11/11 |
| cache string localized | 3,467.745 | 332.130 | +90.42% | 11/11 |
| replace 256 | 131,009.615 | 12,060.897 | +90.79% | 11/11 |
| import priority 1024 | 475,967.556 | 43,564.778 | +90.85% | 11/11 |
| deep common | 3,261.100 | 294.600 | +90.97% | 11/11 |
| import alias 64 | 4,973.558 | 444.179 | +91.07% | 11/11 |
| import single 64 | 4,919.609 | 424.410 | +91.37% | 11/11 |
| replace 1024 | 617,447.368 | 50,230.263 | +91.86% | 11/11 |
| import aliases single 1024 | 65,703.667 | 5,263.889 | +91.99% | 11/11 |
| cycle 512 | 510,987.500 | 40,800.000 | +92.02% | 11/11 |
| import aliases single 256 | 15,637.821 | 1,240.385 | +92.07% | 11/11 |
| all 256 | 72,170.936 | 5,449.256 | +92.45% | 11/11 |
| compile aliases 128 | 2,603,125.000 | 195,260.500 | +92.50% | 11/11 |
| set defaults wide | 959.534 | 69.466 | +92.76% | 11/11 |
| import resource 256 | 19,008.564 | 1,345.103 | +92.92% | 11/11 |
| import single 256 | 18,891.026 | 1,227.564 | +93.50% | 11/11 |
| import resource 1024 | 78,291.667 | 5,078.778 | +93.51% | 11/11 |
| import single 1024 | 78,597.222 | 5,069.444 | +93.55% | 11/11 |
| import alias 256 | 18,891.026 | 1,189.103 | +93.71% | 11/11 |
| all 1024 | 383,394.737 | 21,914.474 | +94.28% | 11/11 |
| set requirements plain | 3,102.429 | 166.667 | +94.63% | 11/11 |
| import alias 1024 | 77,944.444 | 4,166.667 | +94.65% | 11/11 |
| absent chain 128 | 38,721.474 | 1,984.632 | +94.87% | 11/11 |
| route chain 128 | 46,868.421 | 2,353.105 | +94.98% | 11/11 |
| common prefix long | 45,529.033 | 2,157.766 | +95.26% | 11/11 |
| route chain 512 | 499,650.000 | 8,704.100 | +98.26% | 11/11 |
| absent chain 512 | 494,900.000 | 8,375.000 | +98.31% | 11/11 |

</details>

### kernel-events

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-events.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| all | 3,560.933 | 3,239.884 | +9.02% | 11/11 |
| observed | 3,351.350 | 3,027.733 | +9.66% | 11/11 |
| response | 3,066.634 | 2,256.184 | +26.43% | 11/11 |
| exception | 3,974.900 | 2,747.567 | +30.88% | 11/11 |
| controller | 3,139.834 | 2,126.300 | +32.28% | 11/11 |
| nested | 5,522.900 | 3,602.683 | +34.77% | 11/11 |
| plain | 2,922.767 | 1,845.350 | +36.86% | 11/11 |
| early | 1,508.950 | 853.050 | +43.47% | 11/11 |

</details>

### kernel-controllers

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-controllers.json)

<details>
<summary>All 11 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| method | 512.983 | 495.100 | +3.49% | 10/11 |
| class pair | 292.434 | 278.300 | +4.83% | 10/11 |
| class | 312.434 | 291.867 | +6.58% | 10/11 |
| allowed | 299.583 | 277.717 | +7.30% | 11/11 |
| pair | 232.350 | 212.400 | +8.59% | 11/11 |
| closure | 175.584 | 159.133 | +9.37% | 10/11 |
| invokable | 184.400 | 166.417 | +9.75% | 11/11 |
| function | 175.434 | 156.800 | +10.62% | 11/11 |
| flag false | 180.867 | 158.183 | +12.54% | 11/11 |
| missing | 56.767 | 47.483 | +16.35% | 11/11 |
| null | 62.700 | 48.166 | +23.18% | 11/11 |

</details>

### kernel-arguments

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-arguments.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| skip variadic | 48.584 | 48.784 | -0.41% | 6/11 |
| missing | 94.216 | 85.300 | +9.46% | 11/11 |
| shadowed | 70.266 | 61.950 | +11.84% | 11/11 |
| empty | 88.900 | 73.934 | +16.84% | 11/11 |
| other class | 146.067 | 115.017 | +21.26% | 11/11 |
| request | 106.417 | 83.034 | +21.97% | 11/11 |
| nullable | 147.483 | 106.433 | +27.83% | 11/11 |
| stringify | 193.550 | 135.484 | +30.00% | 11/11 |
| controller | 4,472.583 | 3,111.150 | +30.44% | 11/11 |
| untyped | 165.350 | 105.883 | +35.96% | 11/11 |
| union | 174.850 | 111.233 | +36.38% | 11/11 |
| string | 189.816 | 109.183 | +42.48% | 11/11 |
| object | 207.883 | 116.550 | +43.93% | 11/11 |
| variadic | 138.417 | 74.600 | +46.10% | 11/11 |
| keys | 139.200 | 74.800 | +46.26% | 11/11 |
| bool | 231.184 | 112.667 | +51.27% | 11/11 |
| padded | 273.017 | 122.583 | +55.10% | 11/11 |
| float text | 286.100 | 126.800 | +55.68% | 11/11 |
| int | 252.533 | 109.100 | +56.80% | 11/11 |
| float | 257.433 | 109.800 | +57.35% | 11/11 |
| negative | 276.017 | 116.350 | +57.85% | 11/11 |

</details>

### kernel-optional-arguments

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-optional-arguments.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| other class | 86.316 | 78.666 | +8.86% | 11/11 |
| concrete shadow | 125.750 | 112.667 | +10.40% | 10/11 |
| shadowed | 111.217 | 96.067 | +13.62% | 11/11 |
| no session | 52.516 | 45.083 | +14.15% | 11/11 |
| object | 82.083 | 61.733 | +24.79% | 11/11 |
| array | 80.200 | 59.700 | +25.56% | 11/11 |
| null | 79.500 | 59.167 | +25.58% | 11/11 |
| scalar | 79.350 | 58.634 | +26.11% | 11/11 |
| concrete | 211.617 | 138.567 | +34.52% | 11/11 |
| nullable | 92.450 | 59.417 | +35.73% | 11/11 |
| ready | 200.467 | 125.484 | +37.40% | 11/11 |
| untyped | 63.500 | 39.717 | +37.45% | 11/11 |
| none | 76.450 | 39.884 | +47.83% | 11/11 |
| variadic | 94.934 | 39.833 | +58.04% | 11/11 |

</details>

### kernel-exception-status

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-exception-status.json)

<details>
<summary>All 16 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| client | 3,396.800 | 2,503.450 | +26.30% | 11/11 |
| allowed | 3,433.633 | 2,505.950 | +27.02% | 11/11 |
| http redirect | 3,467.866 | 2,527.833 | +27.11% | 11/11 |
| created | 3,448.884 | 2,505.067 | +27.37% | 11/11 |
| permanent | 3,455.700 | 2,494.416 | +27.82% | 11/11 |
| temporary | 3,463.683 | 2,493.233 | +28.02% | 11/11 |
| redirect | 3,459.433 | 2,476.517 | +28.41% | 11/11 |
| server | 3,486.483 | 2,490.250 | +28.57% | 11/11 |
| replaced | 4,080.267 | 2,898.216 | +28.97% | 11/11 |
| multiple | 3,642.867 | 2,563.383 | +29.63% | 11/11 |
| not modified | 3,643.384 | 2,562.233 | +29.67% | 11/11 |
| empty | 3,673.500 | 2,575.567 | +29.89% | 11/11 |
| http | 4,026.233 | 2,822.683 | +29.89% | 11/11 |
| ok | 3,664.600 | 2,561.933 | +30.09% | 11/11 |
| json | 3,705.667 | 2,570.000 | +30.65% | 11/11 |
| subrequest | 3,699.433 | 2,561.450 | +30.76% | 11/11 |

</details>

### kernel-resolver-chain

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-resolver-chain.json)

<details>
<summary>All 19 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| custom fallback | 1,266.517 | 1,213.450 | +4.19% | 11/11 |
| default | 1,736.450 | 1,598.650 | +7.94% | 11/11 |
| variadic | 1,544.667 | 1,381.500 | +10.56% | 11/11 |
| named key | 1,246.716 | 1,049.450 | +15.82% | 11/11 |
| with tail | 2,261.900 | 1,820.950 | +19.49% | 11/11 |
| nullable | 1,108.066 | 867.817 | +21.68% | 11/11 |
| partial | 3,554.450 | 2,691.883 | +24.27% | 11/11 |
| int | 1,256.884 | 899.500 | +28.43% | 11/11 |
| custom first | 976.117 | 697.684 | +28.52% | 11/11 |
| request | 1,254.717 | 886.550 | +29.34% | 11/11 |
| typed | 2,961.750 | 1,884.500 | +36.37% | 11/11 |
| four | 3,875.484 | 2,331.300 | +39.84% | 11/11 |
| one | 1,051.783 | 543.083 | +48.37% | 11/11 |
| custom next | 1,046.400 | 535.966 | +48.78% | 11/11 |
| method | 1,975.967 | 911.166 | +53.89% | 11/11 |
| three | 2,458.000 | 1,113.734 | +54.69% | 11/11 |
| zero | 288.716 | 124.267 | +56.96% | 11/11 |
| invokable | 2,199.567 | 910.800 | +58.59% | 11/11 |
| cache | 2,207.083 | 896.050 | +59.40% | 11/11 |

</details>

### kernel-named-arguments

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-named-arguments.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| zero | 97.900 | 104.317 | -6.55% | 1/11 |
| cached | 30.683 | 30.450 | +0.76% | 5/11 |
| object default | 248.834 | 244.733 | +1.65% | 10/11 |
| method | 193.850 | 149.200 | +23.03% | 11/11 |
| internal | 213.717 | 160.033 | +25.12% | 11/11 |
| first class | 192.900 | 143.367 | +25.68% | 11/11 |
| invokable | 194.317 | 143.733 | +26.03% | 11/11 |
| one | 193.316 | 142.400 | +26.34% | 11/11 |
| keyed tail | 290.900 | 192.333 | +33.88% | 11/11 |
| static | 274.283 | 179.733 | +34.47% | 11/11 |
| variadic | 274.617 | 172.683 | +37.12% | 11/11 |
| empty tail | 262.417 | 158.650 | +39.54% | 11/11 |
| references | 278.600 | 167.534 | +39.87% | 11/11 |
| inherited | 316.500 | 180.667 | +42.92% | 11/11 |
| supplied | 263.917 | 150.316 | +43.04% | 11/11 |
| defaults | 316.667 | 168.050 | +46.93% | 11/11 |
| three | 318.217 | 158.900 | +50.07% | 11/11 |
| sparse | 333.717 | 148.850 | +55.40% | 11/11 |

</details>

### kernel-metadata

HttpKernel · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-metadata.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| closure | 1,298.017 | 1,176.000 | +9.40% | 11/11 |
| mixed | 1,154.684 | 979.783 | +15.15% | 11/11 |
| method | 808.867 | 684.383 | +15.39% | 11/11 |
| variadic | 1,458.300 | 1,220.533 | +16.30% | 11/11 |
| attribute | 870.867 | 672.100 | +22.82% | 11/11 |
| defaults | 852.333 | 651.900 | +23.52% | 11/11 |
| six | 1,705.834 | 1,214.434 | +28.81% | 11/11 |
| three | 1,036.100 | 713.667 | +31.12% | 11/11 |
| function | 485.967 | 306.200 | +36.99% | 11/11 |
| invokable | 806.367 | 501.867 | +37.76% | 11/11 |
| one | 580.917 | 338.034 | +41.81% | 11/11 |
| named | 530.483 | 293.300 | +44.71% | 11/11 |
| zero | 313.417 | 121.667 | +61.18% | 11/11 |
| empty closure | 221.050 | 54.450 | +75.37% | 11/11 |

</details>

### config-resources

Config · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-resources.json)

<details>
<summary>All 12 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| resources write | 859,055.000 | 865,005.000 | -0.69% | 7/11 |
| resources stale | 26,654.332 | 26,399.500 | +0.96% | 8/11 |
| resources skip | 28,649.836 | 26,851.500 | +6.28% | 10/11 |
| resources select | 28,634.668 | 26,597.168 | +7.12% | 11/11 |
| resources fresh | 31,353.168 | 27,747.668 | +11.50% | 10/11 |
| resources exists | 33,323.664 | 29,411.000 | +11.74% | 11/11 |
| resources nested | 24,701.900 | 16,843.633 | +31.81% | 11/11 |
| resources wide | 18,735.216 | 11,976.367 | +36.08% | 11/11 |
| resources file | 302.616 | 185.633 | +38.66% | 11/11 |
| resources private | 20,329.133 | 11,523.216 | +43.32% | 11/11 |
| resources public | 3,354.766 | 1,278.016 | +61.90% | 11/11 |
| resources empty | 148.384 | 52.684 | +64.49% | 11/11 |

</details>

### config-keys

Config · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-keys.json)

<details>
<summary>All 16 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| config empty | 77.716 | 75.633 | +2.68% | 9/11 |
| config rename | 173.616 | 161.700 | +6.86% | 11/11 |
| config single | 121.067 | 100.450 | +17.03% | 11/11 |
| config partition | 526.967 | 435.117 | +17.43% | 11/11 |
| config long | 10,445.900 | 6,372.084 | +39.00% | 11/11 |
| config negative | 2,725.967 | 1,592.566 | +41.58% | 11/11 |
| config xml | 3,041.766 | 1,527.366 | +49.79% | 11/11 |
| config wrap | 2,928.533 | 1,456.566 | +50.26% | 11/11 |
| config plain | 818.050 | 397.467 | +51.41% | 11/11 |
| config normalize | 3,400.216 | 1,590.400 | +53.23% | 11/11 |
| config dashes | 2,337.100 | 1,075.084 | +54.00% | 11/11 |
| config mixed | 944.667 | 380.284 | +59.74% | 11/11 |
| config binary | 2,265.283 | 857.817 | +62.13% | 11/11 |
| config collisions | 2,775.283 | 1,014.900 | +63.43% | 11/11 |
| config sparse | 943.200 | 322.567 | +65.80% | 11/11 |
| config packed | 1,069.400 | 105.733 | +90.11% | 11/11 |

</details>

### config-values

Config · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-values.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| values empty | 85.083 | 79.300 | +6.80% | 11/11 |
| values prototype append | 636.084 | 434.466 | +31.70% | 11/11 |
| values single | 325.067 | 156.650 | +51.81% | 11/11 |
| values unknown | 835.350 | 400.883 | +52.01% | 11/11 |
| values prototype defaults | 530.550 | 239.500 | +54.86% | 11/11 |
| values prototype named | 727.333 | 303.933 | +58.21% | 11/11 |
| values dropped | 547.916 | 213.133 | +61.10% | 11/11 |
| values public | 5,827.817 | 1,104.917 | +81.04% | 11/11 |
| values mixed | 2,939.200 | 552.367 | +81.21% | 11/11 |
| values prototype map | 6,668.516 | 931.200 | +86.04% | 11/11 |
| values boolean | 4,809.700 | 652.967 | +86.42% | 11/11 |
| values sparse | 4,593.483 | 614.500 | +86.62% | 11/11 |
| values variable | 4,661.583 | 606.434 | +86.99% | 11/11 |
| values scalar | 4,811.133 | 619.733 | +87.12% | 11/11 |
| values strings | 6,414.084 | 688.717 | +89.26% | 11/11 |
| values prototype keys | 9,806.033 | 932.950 | +90.49% | 11/11 |
| values prototype list | 6,953.033 | 582.050 | +91.63% | 11/11 |
| values prototype finalize | 5,356.867 | 289.700 | +94.59% | 11/11 |

</details>

### config-defaults

Config · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-defaults.json)

<details>
<summary>All 17 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| defaults empty | 47.134 | 46.084 | +2.23% | 11/11 |
| defaults final empty | 50.167 | 47.966 | +4.39% | 11/11 |
| defaults one | 117.567 | 106.750 | +9.20% | 11/11 |
| defaults final one | 142.767 | 107.450 | +24.74% | 11/11 |
| defaults nested | 2,628.066 | 815.650 | +68.96% | 11/11 |
| defaults mixed | 1,549.283 | 451.666 | +70.85% | 11/11 |
| defaults null | 2,106.616 | 609.450 | +71.07% | 11/11 |
| defaults absent | 946.217 | 270.333 | +71.43% | 11/11 |
| defaults all | 2,103.333 | 582.167 | +72.32% | 11/11 |
| defaults final defaults | 2,892.483 | 731.433 | +74.71% | 11/11 |
| defaults final absent | 1,754.067 | 373.300 | +78.72% | 11/11 |
| defaults public | 4,852.433 | 845.967 | +82.57% | 11/11 |
| defaults final nested | 6,002.100 | 953.467 | +84.11% | 11/11 |
| defaults final mixed | 4,700.567 | 728.550 | +84.50% | 11/11 |
| defaults final present | 6,381.367 | 514.900 | +91.93% | 11/11 |
| defaults final strings | 6,100.800 | 489.650 | +91.97% | 11/11 |
| defaults final numeric | 8,493.417 | 557.783 | +93.43% | 11/11 |

</details>

### config-arrays

Config · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-arrays.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| arrays merge empty | 82.617 | 78.800 | +4.62% | 10/11 |
| arrays empty | 48.600 | 46.133 | +5.08% | 11/11 |
| arrays merge single | 126.900 | 117.033 | +7.78% | 11/11 |
| arrays absent | 66.850 | 60.617 | +9.32% | 10/11 |
| arrays normalize | 476.867 | 399.267 | +16.27% | 11/11 |
| arrays merge auto | 180.017 | 142.750 | +20.70% | 11/11 |
| arrays scalar | 156.250 | 103.667 | +33.65% | 11/11 |
| arrays plural | 130.817 | 85.467 | +34.67% | 11/11 |
| arrays merge public | 902.033 | 577.700 | +35.96% | 11/11 |
| arrays merge existing | 1,136.450 | 705.650 | +37.91% | 11/11 |
| arrays merge mixed | 998.784 | 619.733 | +37.95% | 11/11 |
| arrays wrap | 170.800 | 105.150 | +38.44% | 11/11 |
| arrays map | 171.784 | 105.600 | +38.53% | 11/11 |
| arrays merge new | 763.400 | 445.900 | +41.59% | 11/11 |
| arrays list | 160.267 | 91.984 | +42.61% | 11/11 |
| arrays chain | 249.466 | 129.134 | +48.24% | 11/11 |
| arrays many | 3,076.233 | 1,382.950 | +55.04% | 11/11 |
| arrays misses | 566.500 | 166.484 | +70.61% | 11/11 |

</details>

### compile-finalization

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/compile-finalization.json)

<details>
<summary>All 30 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| finalize tracked 4 | 24,421.434 | 19,531.944 | +20.02% | 31/31 |
| finalize tracked 64 | 29,967.516 | 20,866.516 | +30.37% | 31/31 |
| finalize sparse 4 | 1,468.762 | 923.023 | +37.16% | 31/31 |
| finalize removed 4 | 1,560.144 | 953.701 | +38.87% | 31/31 |
| finalize hidden 4 | 1,410.145 | 849.602 | +39.75% | 31/31 |
| finalize private 4 | 1,556.517 | 926.479 | +40.48% | 31/31 |
| finalize numeric 4 | 1,525.576 | 903.770 | +40.76% | 31/31 |
| finalize aliases 4 | 1,554.364 | 915.370 | +41.11% | 31/31 |
| finalize mixed 4 | 1,562.226 | 913.278 | +41.54% | 31/31 |
| finalize public 4 | 1,495.357 | 862.761 | +42.30% | 31/31 |
| finalize tracked 256 | 46,669.312 | 24,622.250 | +47.24% | 31/31 |
| finalize sparse 64 | 4,368.484 | 1,580.719 | +63.82% | 31/31 |
| finalize removed 64 | 5,893.906 | 2,063.172 | +64.99% | 31/31 |
| finalize compile 4 | 271,916.688 | 88,558.656 | +67.43% | 31/31 |
| finalize aliases 64 | 5,669.297 | 1,776.047 | +68.67% | 31/31 |
| finalize removed 256 | 20,586.000 | 6,185.125 | +69.95% | 31/31 |
| finalize numeric 64 | 5,296.328 | 1,449.766 | +72.63% | 31/31 |
| finalize hidden 64 | 3,739.578 | 1,018.219 | +72.77% | 31/31 |
| finalize sparse 256 | 13,296.750 | 3,463.500 | +73.95% | 31/31 |
| finalize mixed 64 | 5,871.750 | 1,500.672 | +74.44% | 31/31 |
| finalize private 64 | 5,944.016 | 1,513.078 | +74.54% | 31/31 |
| finalize public 64 | 4,770.875 | 1,201.844 | +74.81% | 31/31 |
| finalize aliases 256 | 18,559.812 | 4,583.375 | +75.30% | 31/31 |
| finalize compile 64 | 2,393,250.000 | 560,563.000 | +76.58% | 31/31 |
| finalize compile 256 | 9,179,103.500 | 2,065,666.500 | +77.50% | 31/31 |
| finalize numeric 256 | 16,760.438 | 3,023.438 | +81.96% | 31/31 |
| finalize mixed 256 | 20,020.875 | 3,383.000 | +83.10% | 31/31 |
| finalize private 256 | 19,672.250 | 3,252.375 | +83.47% | 31/31 |
| finalize public 256 | 14,997.500 | 1,986.938 | +86.75% | 31/31 |
| finalize hidden 256 | 10,945.312 | 1,310.000 | +88.03% | 31/31 |

</details>

### compile-finalization-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/compile-finalization-preload.json)

<details>
<summary>All 30 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| finalize tracked 4 | 24,382.897 | 19,375.283 | +20.54% | 31/31 |
| finalize tracked 64 | 29,952.438 | 20,740.156 | +30.76% | 31/31 |
| finalize sparse 4 | 1,452.160 | 905.104 | +37.67% | 31/31 |
| finalize removed 4 | 1,540.401 | 936.977 | +39.17% | 31/31 |
| finalize hidden 4 | 1,395.063 | 842.105 | +39.64% | 31/31 |
| finalize aliases 4 | 1,515.825 | 901.240 | +40.54% | 31/31 |
| finalize numeric 4 | 1,504.479 | 889.088 | +40.90% | 31/31 |
| finalize mixed 4 | 1,526.580 | 897.592 | +41.20% | 31/31 |
| finalize private 4 | 1,519.885 | 890.495 | +41.41% | 31/31 |
| finalize public 4 | 1,472.362 | 844.049 | +42.67% | 31/31 |
| finalize tracked 256 | 46,684.875 | 24,359.500 | +47.82% | 31/31 |
| finalize sparse 64 | 4,341.797 | 1,550.062 | +64.30% | 31/31 |
| finalize removed 64 | 5,850.312 | 2,028.062 | +65.33% | 31/31 |
| finalize compile 4 | 270,880.312 | 87,960.969 | +67.53% | 31/31 |
| finalize aliases 64 | 5,597.000 | 1,730.516 | +69.08% | 31/31 |
| finalize removed 256 | 20,572.812 | 6,020.875 | +70.73% | 31/31 |
| finalize numeric 64 | 5,246.062 | 1,445.297 | +72.45% | 31/31 |
| finalize hidden 64 | 3,684.250 | 998.672 | +72.89% | 31/31 |
| finalize sparse 256 | 13,239.688 | 3,416.750 | +74.19% | 31/31 |
| finalize mixed 64 | 5,838.500 | 1,466.734 | +74.88% | 31/31 |
| finalize private 64 | 5,906.234 | 1,480.469 | +74.93% | 31/31 |
| finalize public 64 | 4,731.188 | 1,175.812 | +75.15% | 31/31 |
| finalize aliases 256 | 18,369.688 | 4,476.688 | +75.63% | 31/31 |
| finalize compile 64 | 2,392,521.000 | 559,208.000 | +76.63% | 31/31 |
| finalize compile 256 | 9,147,458.500 | 2,058,479.000 | +77.50% | 31/31 |
| finalize numeric 256 | 16,760.312 | 3,015.562 | +82.01% | 31/31 |
| finalize mixed 256 | 19,929.750 | 3,338.500 | +83.25% | 31/31 |
| finalize private 256 | 19,651.125 | 3,192.750 | +83.75% | 31/31 |
| finalize public 256 | 14,958.375 | 1,971.312 | +86.82% | 31/31 |
| finalize hidden 256 | 10,786.438 | 1,234.250 | +88.56% | 31/31 |

</details>

### tracked-definitions

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/tracked-definitions.json)

<details>
<summary>All 40 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| tracking all 1024 | 274,541.500 | 236,176.750 | +13.97% | 31/31 |
| tracking all 256 | 87,650.938 | 75,242.250 | +14.16% | 31/31 |
| tracking all 64 | 40,811.859 | 34,083.297 | +16.49% | 30/31 |
| tracking alternate 4 | 25,606.478 | 20,602.786 | +19.54% | 31/31 |
| tracking sparse 4 | 25,070.904 | 20,140.379 | +19.67% | 31/31 |
| tracking alternate 64 | 35,475.344 | 28,446.625 | +19.81% | 31/31 |
| tracking all 4 | 26,331.202 | 21,042.003 | +20.09% | 31/31 |
| tracking numeric 4 | 25,092.457 | 20,043.445 | +20.12% | 31/31 |
| tracking every16 4 | 25,290.222 | 20,149.548 | +20.33% | 31/31 |
| tracking last 4 | 25,263.999 | 19,945.514 | +21.05% | 31/31 |
| tracking alternate 256 | 65,807.250 | 51,838.500 | +21.23% | 30/31 |
| tracking first 4 | 25,297.822 | 19,923.609 | +21.24% | 30/31 |
| tracking middle 4 | 25,454.552 | 20,009.859 | +21.39% | 31/31 |
| tracking ordinary 4 | 24,418.592 | 19,168.176 | +21.50% | 31/31 |
| tracking alternate 1024 | 186,354.500 | 144,750.000 | +22.33% | 31/31 |
| tracking sparse 64 | 28,790.969 | 21,726.000 | +24.54% | 31/31 |
| tracking numeric 64 | 30,029.953 | 22,456.281 | +25.22% | 31/31 |
| tracking every16 64 | 31,027.891 | 22,521.516 | +27.42% | 31/31 |
| tracking middle 64 | 29,438.797 | 21,251.906 | +27.81% | 31/31 |
| tracking first 64 | 29,412.203 | 21,166.078 | +28.04% | 31/31 |
| tracking last 64 | 29,419.953 | 21,113.969 | +28.23% | 31/31 |
| tracking ordinary 64 | 28,822.250 | 20,598.359 | +28.53% | 31/31 |
| tracking sparse 256 | 39,364.562 | 25,489.625 | +35.25% | 31/31 |
| tracking compile 4 | 697,580.562 | 441,885.312 | +36.65% | 31/31 |
| tracking numeric 256 | 44,640.625 | 27,932.250 | +37.43% | 31/31 |
| tracking every16 256 | 46,734.500 | 28,257.938 | +39.54% | 31/31 |
| tracking first 256 | 43,164.062 | 23,835.938 | +44.78% | 31/31 |
| tracking middle 256 | 43,278.500 | 23,846.250 | +44.90% | 31/31 |
| tracking last 256 | 43,192.812 | 23,729.125 | +45.06% | 31/31 |
| tracking ordinary 256 | 42,801.938 | 23,161.375 | +45.89% | 31/31 |
| tracking sparse 1024 | 81,146.000 | 40,885.500 | +49.61% | 31/31 |
| tracking numeric 1024 | 101,156.250 | 50,135.500 | +50.44% | 31/31 |
| tracking every16 1024 | 110,365.000 | 50,218.750 | +54.50% | 30/31 |
| tracking compile 64 | 1,969,229.000 | 783,229.500 | +60.23% | 31/31 |
| tracking first 1024 | 98,083.500 | 33,885.250 | +65.45% | 31/31 |
| tracking middle 1024 | 99,020.500 | 34,114.500 | +65.55% | 31/31 |
| tracking last 1024 | 98,937.500 | 33,718.500 | +65.92% | 30/31 |
| tracking ordinary 1024 | 99,854.500 | 33,937.500 | +66.01% | 30/31 |
| tracking compile 256 | 6,014,333.000 | 1,859,562.500 | +69.08% | 31/31 |
| tracking compile 1024 | 22,150,875.000 | 6,176,937.500 | +72.11% | 31/31 |

</details>

### tracked-definitions-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/tracked-definitions-preload.json)

<details>
<summary>All 40 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| tracking all 256 | 91,164.000 | 78,375.188 | +14.03% | 31/31 |
| tracking all 1024 | 292,062.750 | 250,208.250 | +14.33% | 31/31 |
| tracking all 64 | 42,604.781 | 35,729.234 | +16.14% | 31/31 |
| tracking all 4 | 27,095.378 | 22,158.126 | +18.22% | 31/31 |
| tracking alternate 4 | 26,516.487 | 21,621.936 | +18.46% | 31/31 |
| tracking every16 4 | 26,011.229 | 21,032.421 | +19.14% | 31/31 |
| tracking alternate 256 | 68,054.688 | 55,002.688 | +19.18% | 31/31 |
| tracking first 4 | 26,152.671 | 21,126.747 | +19.22% | 31/31 |
| tracking numeric 4 | 26,096.954 | 21,071.728 | +19.26% | 31/31 |
| tracking sparse 4 | 26,066.423 | 21,040.050 | +19.28% | 31/31 |
| tracking alternate 64 | 36,927.078 | 29,805.297 | +19.29% | 31/31 |
| tracking last 4 | 25,971.210 | 20,889.314 | +19.57% | 31/31 |
| tracking middle 4 | 26,240.104 | 21,022.174 | +19.89% | 31/31 |
| tracking ordinary 4 | 25,390.923 | 20,318.689 | +19.98% | 31/31 |
| tracking alternate 1024 | 198,562.500 | 155,197.500 | +21.84% | 31/31 |
| tracking sparse 64 | 29,880.750 | 22,742.891 | +23.89% | 30/31 |
| tracking numeric 64 | 31,290.344 | 23,363.250 | +25.33% | 31/31 |
| tracking every16 64 | 31,807.250 | 23,500.000 | +26.12% | 31/31 |
| tracking first 64 | 30,603.469 | 22,265.562 | +27.24% | 31/31 |
| tracking middle 64 | 30,716.156 | 22,317.734 | +27.34% | 31/31 |
| tracking last 64 | 30,576.219 | 22,002.516 | +28.04% | 31/31 |
| tracking ordinary 64 | 30,052.125 | 21,512.953 | +28.41% | 31/31 |
| tracking sparse 256 | 41,002.625 | 27,231.750 | +33.59% | 31/31 |
| tracking numeric 256 | 46,323.000 | 29,893.062 | +35.47% | 31/31 |
| tracking compile 4 | 743,028.625 | 472,940.125 | +36.35% | 31/31 |
| tracking every16 256 | 48,739.438 | 29,966.125 | +38.52% | 31/31 |
| tracking middle 256 | 44,958.312 | 25,520.812 | +43.23% | 31/31 |
| tracking first 256 | 45,026.250 | 25,502.688 | +43.36% | 31/31 |
| tracking last 256 | 44,942.688 | 25,278.688 | +43.75% | 31/31 |
| tracking ordinary 256 | 44,502.625 | 24,763.188 | +44.36% | 31/31 |
| tracking sparse 1024 | 88,052.250 | 45,353.750 | +48.49% | 31/31 |
| tracking numeric 1024 | 108,062.500 | 54,198.250 | +49.85% | 31/31 |
| tracking every16 1024 | 118,822.750 | 55,145.750 | +53.59% | 31/31 |
| tracking compile 64 | 2,093,271.000 | 842,479.000 | +59.75% | 31/31 |
| tracking middle 1024 | 104,469.000 | 38,520.750 | +63.13% | 31/31 |
| tracking last 1024 | 105,250.000 | 38,093.500 | +63.81% | 31/31 |
| tracking first 1024 | 105,677.000 | 38,156.000 | +63.89% | 31/31 |
| tracking ordinary 1024 | 105,854.250 | 38,051.750 | +64.05% | 31/31 |
| tracking compile 256 | 6,225,270.500 | 1,991,791.500 | +68.00% | 31/31 |
| tracking compile 1024 | 22,950,688.000 | 6,517,667.000 | +71.60% | 31/31 |

</details>

### container-availability

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-availability.json)

<details>
<summary>All 26 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| init own | 32.054 | 22.329 | +30.34% | 15/15 |
| init self | 35.570 | 22.721 | +36.12% | 15/15 |
| has numeric | 47.857 | 29.011 | +39.38% | 15/15 |
| has alias | 47.068 | 28.179 | +40.13% | 15/15 |
| has binary | 43.095 | 24.802 | +42.45% | 15/15 |
| has shared | 42.708 | 24.502 | +42.63% | 15/15 |
| init missing | 47.975 | 27.083 | +43.55% | 15/15 |
| has own | 46.821 | 25.520 | +45.49% | 15/15 |
| init alias | 52.350 | 27.915 | +46.68% | 15/15 |
| init numeric | 53.180 | 28.348 | +46.69% | 15/15 |
| init lazy | 52.595 | 26.649 | +49.33% | 15/15 |
| init binary | 47.753 | 24.165 | +49.40% | 15/15 |
| init shared | 47.362 | 23.754 | +49.85% | 15/15 |
| init factory | 45.809 | 22.765 | +50.30% | 15/15 |
| init method | 46.009 | 22.770 | +50.51% | 15/15 |
| init file | 45.838 | 22.625 | +50.64% | 15/15 |
| has self | 51.758 | 25.359 | +51.01% | 15/15 |
| init empty | 42.816 | 20.637 | +51.80% | 15/15 |
| init unknown | 51.119 | 23.289 | +54.44% | 15/15 |
| has missing | 72.128 | 30.800 | +57.30% | 15/15 |
| has file | 60.960 | 25.966 | +57.40% | 15/15 |
| has lazy | 80.355 | 30.601 | +61.92% | 15/15 |
| has factory | 69.808 | 26.213 | +62.45% | 15/15 |
| has method | 71.139 | 26.462 | +62.80% | 15/15 |
| has unknown | 76.014 | 26.897 | +64.62% | 15/15 |
| has empty | 67.370 | 22.164 | +67.10% | 15/15 |

</details>

### container-availability-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-availability-preload.json)

<details>
<summary>All 26 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| init own | 32.199 | 27.791 | +13.69% | 15/15 |
| init self | 35.958 | 27.886 | +22.45% | 15/15 |
| has numeric | 47.954 | 34.149 | +28.79% | 15/15 |
| has alias | 47.256 | 33.436 | +29.25% | 15/15 |
| has binary | 43.157 | 30.139 | +30.16% | 15/15 |
| has shared | 42.643 | 29.182 | +31.57% | 15/15 |
| init missing | 48.639 | 32.887 | +32.38% | 15/15 |
| has own | 46.114 | 30.486 | +33.89% | 15/15 |
| init numeric | 53.391 | 34.479 | +35.42% | 15/15 |
| init alias | 52.621 | 33.922 | +35.54% | 15/15 |
| init lazy | 52.835 | 33.248 | +37.07% | 15/15 |
| init factory | 45.994 | 28.693 | +37.62% | 15/15 |
| init method | 45.942 | 28.467 | +38.04% | 15/15 |
| init binary | 48.084 | 29.561 | +38.52% | 15/15 |
| init file | 46.172 | 28.336 | +38.63% | 15/15 |
| init shared | 47.451 | 29.061 | +38.76% | 15/15 |
| has self | 51.689 | 31.083 | +39.87% | 15/15 |
| init empty | 43.036 | 25.801 | +40.05% | 15/15 |
| init unknown | 51.332 | 29.555 | +42.42% | 15/15 |
| has file | 60.684 | 30.871 | +49.13% | 15/15 |
| has missing | 72.553 | 35.480 | +51.10% | 15/15 |
| has factory | 69.930 | 31.703 | +54.66% | 15/15 |
| has lazy | 81.308 | 36.550 | +55.05% | 15/15 |
| has method | 71.605 | 32.133 | +55.12% | 15/15 |
| has unknown | 76.084 | 33.304 | +56.23% | 14/15 |
| has empty | 67.561 | 27.244 | +59.68% | 15/15 |

</details>

### container-service

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-service.json)

<details>
<summary>All 20 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| shared | 36.778 | 31.040 | +15.60% | 15/15 |
| overlap | 36.714 | 30.884 | +15.88% | 15/15 |
| binary | 36.925 | 30.914 | +16.28% | 15/15 |
| default shared | 36.791 | 28.547 | +22.41% | 15/15 |
| lazy | 242.086 | 183.079 | +24.37% | 15/15 |
| declared | 239.121 | 177.912 | +25.60% | 15/15 |
| aliased factory | 107.039 | 79.241 | +25.97% | 15/15 |
| factory | 105.271 | 76.871 | +26.98% | 15/15 |
| default declared | 239.196 | 174.282 | +27.14% | 15/15 |
| numeric | 58.553 | 38.415 | +34.39% | 15/15 |
| alias | 59.497 | 38.975 | +34.49% | 15/15 |
| self | 60.371 | 38.111 | +36.87% | 15/15 |
| default alias | 60.246 | 36.447 | +39.50% | 15/15 |
| own | 61.428 | 33.971 | +44.70% | 15/15 |
| default own | 60.940 | 31.215 | +48.78% | 15/15 |
| missing | 175.363 | 43.062 | +75.44% | 15/15 |
| skipped | 174.471 | 40.644 | +76.70% | 15/15 |
| unknown | 173.681 | 40.118 | +76.90% | 15/15 |
| null | 173.983 | 38.406 | +77.93% | 15/15 |
| empty | 167.966 | 33.413 | +80.11% | 15/15 |

</details>

### container-service-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-service-preload.json)

<details>
<summary>All 20 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| default shared | 35.308 | 35.194 | +0.32% | 4/15 |
| overlap | 35.448 | 34.699 | +2.11% | 14/15 |
| shared | 35.560 | 34.735 | +2.32% | 13/15 |
| binary | 35.981 | 34.781 | +3.33% | 14/15 |
| aliased factory | 101.763 | 88.167 | +13.36% | 15/15 |
| factory | 100.671 | 86.227 | +14.35% | 15/15 |
| missing | 164.361 | 129.894 | +20.97% | 15/15 |
| lazy | 230.691 | 181.910 | +21.15% | 15/15 |
| unknown | 163.861 | 127.852 | +21.98% | 15/15 |
| numeric | 55.668 | 43.358 | +22.11% | 15/15 |
| skipped | 166.071 | 128.896 | +22.38% | 15/15 |
| empty | 159.042 | 123.138 | +22.58% | 15/15 |
| declared | 229.834 | 176.878 | +23.04% | 15/15 |
| default alias | 57.078 | 43.705 | +23.43% | 15/15 |
| default declared | 231.293 | 176.652 | +23.62% | 15/15 |
| alias | 56.741 | 43.301 | +23.69% | 15/15 |
| null | 166.345 | 126.248 | +24.10% | 15/15 |
| self | 59.663 | 43.141 | +27.69% | 15/15 |
| own | 58.207 | 39.144 | +32.75% | 15/15 |
| default own | 60.284 | 39.356 | +34.72% | 15/15 |

</details>

### container-recovery

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 35,500 iteration budget · [Samples](performance/container-recovery.json)

<details>
<summary>All 10 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| long | 1,690.689 | 1,588.116 | +6.07% | 15/15 |
| both | 654.705 | 599.040 | +8.50% | 15/15 |
| public | 635.663 | 579.109 | +8.90% | 15/15 |
| private | 635.961 | 573.824 | +9.77% | 15/15 |
| empty | 621.358 | 547.393 | +11.90% | 15/15 |
| sparse | 597.108 | 525.906 | +11.92% | 15/15 |
| short | 563.730 | 493.228 | +12.51% | 15/15 |
| numeric | 591.117 | 516.732 | +12.58% | 15/15 |
| nested | 1,518.243 | 1,301.485 | +14.28% | 15/15 |
| success | 219.977 | 157.888 | +28.22% | 15/15 |

</details>

### container-recovery-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 35,500 iteration budget · [Samples](performance/container-recovery-preload.json)

<details>
<summary>All 10 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| long | 1,756.013 | 1,682.980 | +4.16% | 15/15 |
| public | 660.575 | 625.885 | +5.25% | 15/15 |
| both | 682.648 | 645.499 | +5.44% | 15/15 |
| private | 662.982 | 621.310 | +6.29% | 15/15 |
| sparse | 620.161 | 575.670 | +7.17% | 15/15 |
| short | 586.305 | 542.538 | +7.46% | 15/15 |
| empty | 645.315 | 596.727 | +7.53% | 15/15 |
| numeric | 613.876 | 567.604 | +7.54% | 15/15 |
| nested | 1,579.628 | 1,433.238 | +9.27% | 15/15 |
| success | 228.134 | 177.982 | +21.98% | 15/15 |

</details>

### container-locator

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-locator.json)

<details>
<summary>All 15 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| cached types | 26.011 | 26.088 | -0.30% | 2/15 |
| method | 132.115 | 118.179 | +10.55% | 15/15 |
| file | 131.636 | 117.545 | +10.70% | 15/15 |
| custom | 66.686 | 54.503 | +18.27% | 15/15 |
| null | 54.395 | 30.869 | +43.25% | 15/15 |
| constant | 54.345 | 30.838 | +43.25% | 15/15 |
| object | 55.791 | 29.706 | +46.75% | 15/15 |
| binary | 55.804 | 29.634 | +46.90% | 15/15 |
| container | 82.996 | 39.881 | +51.95% | 15/15 |
| new types | 502.381 | 227.331 | +54.75% | 15/15 |
| numeric | 104.466 | 47.236 | +54.78% | 15/15 |
| public | 101.287 | 43.798 | +56.76% | 15/15 |
| skipped | 83.179 | 35.466 | +57.36% | 15/15 |
| private | 101.159 | 42.865 | +57.63% | 15/15 |
| optional | 96.584 | 39.137 | +59.48% | 15/15 |

</details>

### container-locator-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-locator-preload.json)

<details>
<summary>All 15 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| cached types | 26.781 | 26.983 | -0.75% | 2/15 |
| file | 135.100 | 120.585 | +10.74% | 15/15 |
| method | 135.741 | 120.955 | +10.89% | 15/15 |
| custom | 68.361 | 56.031 | +18.04% | 15/15 |
| null | 55.868 | 31.585 | +43.46% | 15/15 |
| constant | 55.907 | 31.550 | +43.57% | 15/15 |
| object | 57.336 | 30.459 | +46.88% | 15/15 |
| binary | 57.392 | 30.478 | +46.89% | 15/15 |
| container | 85.366 | 41.120 | +51.83% | 15/15 |
| new types | 513.207 | 232.855 | +54.63% | 15/15 |
| numeric | 107.190 | 48.545 | +54.71% | 15/15 |
| public | 104.191 | 45.019 | +56.79% | 15/15 |
| skipped | 85.541 | 36.514 | +57.31% | 15/15 |
| private | 104.049 | 44.100 | +57.62% | 15/15 |
| optional | 99.484 | 40.188 | +59.60% | 15/15 |

</details>

### container-factory

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 11,000 iteration budget · [Samples](performance/container-factory.json)

<details>
<summary>All 17 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| cached types | 28.898 | 26.943 | +6.76% | 15/15 |
| empty miss | 853.402 | 787.758 | +7.69% | 15/15 |
| cycle | 953.663 | 784.049 | +17.79% | 15/15 |
| iterator | 2,069.489 | 1,604.155 | +22.49% | 15/15 |
| invoke | 170.803 | 131.659 | +22.92% | 15/15 |
| missing | 1,129.583 | 854.879 | +24.32% | 15/15 |
| self | 132.151 | 93.470 | +29.27% | 15/15 |
| fresh | 132.223 | 92.341 | +30.16% | 15/15 |
| object | 133.549 | 92.508 | +30.73% | 15/15 |
| nested | 258.242 | 178.693 | +30.80% | 15/15 |
| binary | 134.470 | 92.458 | +31.24% | 15/15 |
| numeric | 145.845 | 99.481 | +31.79% | 15/15 |
| context | 136.178 | 92.386 | +32.16% | 15/15 |
| null | 128.235 | 86.534 | +32.52% | 15/15 |
| 110 numbers | 2,139.712 | 1,428.905 | +33.22% | 15/15 |
| chain | 393.917 | 260.326 | +33.91% | 15/15 |
| new types | 1,603.814 | 308.640 | +80.76% | 15/15 |

</details>

### container-factory-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 11,000 iteration budget · [Samples](performance/container-factory-preload.json)

<details>
<summary>All 17 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty miss | 857.038 | 794.072 | +7.35% | 15/15 |
| cached types | 28.939 | 24.182 | +16.44% | 15/15 |
| cycle | 957.526 | 769.330 | +19.65% | 15/15 |
| iterator | 2,093.277 | 1,604.284 | +23.36% | 15/15 |
| missing | 1,132.125 | 858.061 | +24.21% | 15/15 |
| invoke | 174.958 | 128.955 | +26.29% | 15/15 |
| self | 131.879 | 89.682 | +32.00% | 15/15 |
| nested | 262.765 | 178.409 | +32.10% | 15/15 |
| binary | 136.625 | 92.402 | +32.37% | 15/15 |
| 110 numbers | 2,134.053 | 1,440.644 | +32.49% | 15/15 |
| object | 136.905 | 92.299 | +32.58% | 15/15 |
| fresh | 135.163 | 90.992 | +32.68% | 15/15 |
| context | 138.318 | 92.212 | +33.33% | 15/15 |
| null | 130.064 | 86.549 | +33.46% | 15/15 |
| numeric | 149.610 | 99.352 | +33.59% | 15/15 |
| chain | 407.428 | 260.330 | +36.10% | 15/15 |
| new types | 1,586.580 | 298.833 | +81.16% | 15/15 |

</details>

### container-runtime-locators

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 16,384 iteration budget · [Samples](performance/container-runtime-locators.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| runtime locator literal 1 | 386.612 | 377.149 | +2.45% | 14/15 |
| runtime locator named 1 | 395.999 | 381.337 | +3.70% | 15/15 |
| runtime locator mixed 1 | 405.106 | 382.495 | +5.58% | 15/15 |
| runtime locator typed 1 | 405.927 | 381.582 | +6.00% | 15/15 |
| runtime locator sparse 1 | 383.514 | 358.988 | +6.40% | 15/15 |
| runtime locator numeric 1 | 378.263 | 350.474 | +7.35% | 15/15 |
| runtime locator literal 8 | 747.009 | 572.713 | +23.33% | 15/15 |
| runtime locator sparse 8 | 774.231 | 589.966 | +23.80% | 15/15 |
| runtime locator named 8 | 831.258 | 605.367 | +27.17% | 15/15 |
| runtime locator numeric 8 | 747.457 | 532.166 | +28.80% | 15/15 |
| runtime locator mixed 8 | 867.167 | 608.134 | +29.87% | 15/15 |
| runtime locator typed 8 | 922.404 | 609.171 | +33.96% | 15/15 |
| runtime locator sparse 64 | 3,625.977 | 2,184.406 | +39.76% | 15/15 |
| runtime locator sparse 256 | 13,637.375 | 7,992.188 | +41.39% | 15/15 |
| runtime locator literal 64 | 3,737.305 | 2,068.520 | +44.65% | 15/15 |
| runtime locator named 64 | 4,392.742 | 2,321.777 | +47.15% | 15/15 |
| runtime locator numeric 64 | 3,653.160 | 1,926.598 | +47.26% | 15/15 |
| runtime locator literal 256 | 14,182.938 | 7,317.719 | +48.40% | 15/15 |
| runtime locator numeric 256 | 13,455.078 | 6,815.109 | +49.35% | 15/15 |
| runtime locator named 256 | 16,938.812 | 8,432.281 | +50.22% | 15/15 |
| runtime locator mixed 64 | 4,735.191 | 2,336.426 | +50.66% | 15/15 |
| runtime locator mixed 256 | 18,248.047 | 8,542.328 | +53.19% | 15/15 |
| runtime locator typed 64 | 5,179.363 | 2,352.867 | +54.57% | 15/15 |
| runtime locator typed 256 | 20,197.922 | 8,576.172 | +57.54% | 15/15 |

</details>

### container-runtime-locators-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 16,384 iteration budget · [Samples](performance/container-runtime-locators-preload.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| runtime locator literal 1 | 381.315 | 371.030 | +2.70% | 13/15 |
| runtime locator sparse 1 | 376.951 | 354.271 | +6.02% | 15/15 |
| runtime locator named 1 | 391.174 | 366.613 | +6.28% | 15/15 |
| runtime locator mixed 1 | 401.680 | 375.730 | +6.46% | 15/15 |
| runtime locator typed 1 | 405.365 | 376.106 | +7.22% | 15/15 |
| runtime locator numeric 1 | 376.859 | 338.041 | +10.30% | 15/15 |
| runtime locator sparse 8 | 766.032 | 584.940 | +23.64% | 15/15 |
| runtime locator literal 8 | 743.693 | 564.087 | +24.15% | 15/15 |
| runtime locator named 8 | 824.503 | 586.507 | +28.87% | 15/15 |
| runtime locator mixed 8 | 849.508 | 602.499 | +29.08% | 15/15 |
| runtime locator numeric 8 | 750.366 | 515.523 | +31.30% | 15/15 |
| runtime locator typed 8 | 918.965 | 597.127 | +35.02% | 15/15 |
| runtime locator sparse 64 | 3,599.449 | 2,177.734 | +39.50% | 15/15 |
| runtime locator sparse 256 | 13,369.797 | 7,932.938 | +40.67% | 15/15 |
| runtime locator literal 64 | 3,728.191 | 2,050.457 | +45.00% | 15/15 |
| runtime locator literal 256 | 14,108.734 | 7,229.812 | +48.76% | 15/15 |
| runtime locator numeric 64 | 3,677.406 | 1,876.953 | +48.96% | 15/15 |
| runtime locator named 64 | 4,484.699 | 2,259.605 | +49.62% | 15/15 |
| runtime locator mixed 64 | 4,667.480 | 2,328.938 | +50.10% | 15/15 |
| runtime locator numeric 256 | 13,526.031 | 6,658.844 | +50.77% | 15/15 |
| runtime locator named 256 | 17,171.219 | 8,101.562 | +52.82% | 15/15 |
| runtime locator mixed 256 | 18,162.109 | 8,414.062 | +53.67% | 15/15 |
| runtime locator typed 64 | 5,157.555 | 2,292.316 | +55.55% | 15/15 |
| runtime locator typed 256 | 19,985.688 | 8,488.922 | +57.52% | 15/15 |

</details>

### container-expression-factories

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 2,048 iteration budget · [Samples](performance/container-expression-factories.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| expression default nested | 4,716.939 | 4,337.992 | +8.03% | 15/15 |
| expression frozen nested | 4,731.852 | 4,346.822 | +8.14% | 15/15 |
| expression frozen service | 4,754.984 | 4,308.207 | +9.40% | 15/15 |
| expression frozen named | 4,987.752 | 4,512.492 | +9.53% | 15/15 |
| expression frozen sparse | 5,089.742 | 4,598.918 | +9.64% | 15/15 |
| expression default parameter | 4,542.216 | 4,098.328 | +9.77% | 15/15 |
| expression default scalar | 4,583.821 | 4,129.232 | +9.92% | 15/15 |
| expression frozen scalar | 4,552.653 | 4,097.086 | +10.01% | 15/15 |
| expression default sparse | 5,129.436 | 4,614.177 | +10.05% | 15/15 |
| expression frozen typed | 4,883.382 | 4,387.756 | +10.15% | 15/15 |
| expression default service | 4,803.080 | 4,312.785 | +10.21% | 15/15 |
| expression frozen parameter | 4,520.447 | 4,053.650 | +10.33% | 15/15 |
| expression frozen unused | 4,631.999 | 4,153.422 | +10.33% | 15/15 |
| expression default named | 5,036.825 | 4,497.294 | +10.71% | 15/15 |
| expression frozen empty | 4,104.574 | 3,658.162 | +10.88% | 15/15 |
| expression default placeholder | 4,562.541 | 4,066.284 | +10.88% | 15/15 |
| expression default unused | 4,655.416 | 4,129.801 | +11.29% | 15/15 |
| expression default typed | 4,977.824 | 4,414.205 | +11.32% | 15/15 |
| expression default empty | 4,198.384 | 3,705.444 | +11.74% | 15/15 |
| expression frozen placeholder | 4,632.711 | 4,066.549 | +12.22% | 15/15 |
| expression frozen count | 5,396.057 | 4,598.022 | +14.79% | 15/15 |
| expression default count | 5,436.076 | 4,538.391 | +16.51% | 15/15 |
| expression frozen many | 8,070.719 | 6,034.933 | +25.22% | 15/15 |
| expression default many | 8,204.712 | 6,041.850 | +26.36% | 15/15 |

</details>

### container-expression-factories-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 2,048 iteration budget · [Samples](performance/container-expression-factories-preload.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| expression frozen nested | 4,719.767 | 4,484.904 | +4.98% | 14/15 |
| expression default service | 4,790.874 | 4,535.950 | +5.32% | 14/15 |
| expression default nested | 4,814.779 | 4,557.943 | +5.33% | 14/15 |
| expression default named | 5,070.271 | 4,799.703 | +5.34% | 15/15 |
| expression frozen parameter | 4,464.722 | 4,220.174 | +5.48% | 13/15 |
| expression frozen service | 4,806.010 | 4,526.448 | +5.82% | 14/15 |
| expression default sparse | 5,176.106 | 4,868.652 | +5.94% | 14/15 |
| expression frozen unused | 4,660.868 | 4,382.853 | +5.96% | 15/15 |
| expression frozen scalar | 4,610.087 | 4,332.683 | +6.02% | 14/15 |
| expression default typed | 4,915.141 | 4,615.560 | +6.10% | 14/15 |
| expression frozen sparse | 5,149.719 | 4,835.103 | +6.11% | 15/15 |
| expression frozen typed | 4,916.911 | 4,616.231 | +6.12% | 15/15 |
| expression frozen named | 5,067.301 | 4,751.261 | +6.24% | 15/15 |
| expression default unused | 4,632.406 | 4,341.756 | +6.27% | 14/15 |
| expression frozen placeholder | 4,577.291 | 4,265.829 | +6.80% | 15/15 |
| expression default parameter | 4,546.082 | 4,220.561 | +7.16% | 15/15 |
| expression frozen empty | 4,134.685 | 3,837.626 | +7.18% | 14/15 |
| expression default scalar | 4,606.791 | 4,275.655 | +7.19% | 14/15 |
| expression default placeholder | 4,612.915 | 4,276.917 | +7.28% | 15/15 |
| expression default empty | 4,183.431 | 3,860.168 | +7.73% | 15/15 |
| expression frozen count | 5,498.718 | 4,819.641 | +12.35% | 15/15 |
| expression default count | 5,448.344 | 4,748.230 | +12.85% | 15/15 |
| expression default many | 8,062.642 | 6,226.338 | +22.78% | 15/15 |
| expression frozen many | 8,116.964 | 6,225.322 | +23.30% | 15/15 |

</details>

### container-locator-dumps

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 4,096 iteration budget · [Samples](performance/container-locator-dumps.json)

<details>
<summary>All 42 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| container dump 1 files | 57,099.920 | 38,144.168 | +33.20% | 15/15 |
| container dump 1 single | 37,438.796 | 23,267.327 | +37.85% | 15/15 |
| locator dump mixed 1 fresh | 1,148.590 | 673.645 | +41.35% | 15/15 |
| container dump 8 files | 148,281.250 | 77,780.609 | +47.55% | 15/15 |
| locator dump literal 1 fresh | 1,481.293 | 721.761 | +51.27% | 15/15 |
| container dump 8 single | 118,869.781 | 57,163.422 | +51.91% | 15/15 |
| container dump 64 files | 832,053.571 | 397,616.071 | +52.21% | 15/15 |
| locator dump mixed 1 warm | 770.335 | 355.214 | +53.89% | 15/15 |
| container dump 64 single | 748,348.214 | 334,050.571 | +55.36% | 15/15 |
| locator dump literal 1 warm | 873.128 | 367.045 | +57.96% | 15/15 |
| locator dump optional 1 fresh | 1,978.292 | 821.024 | +58.50% | 15/15 |
| locator dump plain 1 fresh | 2,221.792 | 909.719 | +59.05% | 15/15 |
| locator dump typed 1 fresh | 2,284.251 | 925.171 | +59.50% | 15/15 |
| locator dump numeric 1 fresh | 2,070.292 | 836.080 | +59.62% | 15/15 |
| locator dump plain 1 warm | 1,403.320 | 447.815 | +68.09% | 15/15 |
| locator dump typed 1 warm | 1,419.220 | 444.661 | +68.67% | 15/15 |
| locator dump optional 1 warm | 1,363.515 | 421.672 | +69.07% | 15/15 |
| locator dump numeric 1 warm | 1,462.158 | 437.927 | +70.05% | 15/15 |
| locator dump typed 8 fresh | 14,012.043 | 2,973.877 | +78.78% | 15/15 |
| locator dump plain 8 fresh | 13,705.566 | 2,882.893 | +78.97% | 15/15 |
| locator dump mixed 8 fresh | 10,391.113 | 2,151.041 | +79.30% | 15/15 |
| locator dump numeric 8 fresh | 12,493.490 | 2,394.857 | +80.83% | 15/15 |
| locator dump optional 8 fresh | 11,660.727 | 2,233.480 | +80.85% | 15/15 |
| locator dump typed 64 fresh | 107,128.906 | 20,462.234 | +80.90% | 15/15 |
| locator dump plain 64 fresh | 105,507.156 | 19,327.469 | +81.68% | 15/15 |
| locator dump literal 8 fresh | 8,879.395 | 1,619.223 | +81.76% | 15/15 |
| locator dump mixed 64 fresh | 76,927.734 | 12,932.938 | +83.19% | 15/15 |
| locator dump numeric 64 fresh | 95,647.141 | 15,494.781 | +83.80% | 15/15 |
| locator dump optional 64 fresh | 87,615.234 | 13,333.328 | +84.78% | 15/15 |
| locator dump plain 8 warm | 9,533.691 | 1,342.285 | +85.92% | 15/15 |
| locator dump typed 8 warm | 9,670.736 | 1,360.352 | +85.93% | 15/15 |
| locator dump mixed 8 warm | 7,149.984 | 995.605 | +86.08% | 15/15 |
| locator dump literal 8 warm | 5,286.783 | 732.016 | +86.15% | 15/15 |
| locator dump literal 64 fresh | 67,308.594 | 8,455.078 | +87.44% | 15/15 |
| locator dump numeric 8 warm | 10,021.158 | 1,244.061 | +87.59% | 15/15 |
| locator dump optional 8 warm | 9,421.305 | 1,158.285 | +87.71% | 15/15 |
| locator dump typed 64 warm | 76,137.375 | 9,131.500 | +88.01% | 15/15 |
| locator dump plain 64 warm | 76,440.109 | 8,882.812 | +88.38% | 15/15 |
| locator dump mixed 64 warm | 56,228.516 | 5,860.672 | +89.58% | 15/15 |
| locator dump numeric 64 warm | 79,446.609 | 7,978.516 | +89.96% | 15/15 |
| locator dump optional 64 warm | 73,284.516 | 7,105.469 | +90.30% | 15/15 |
| locator dump literal 64 warm | 39,011.719 | 3,313.797 | +91.51% | 15/15 |

</details>

### container-locator-dumps-preload

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 4,096 iteration budget · [Samples](performance/container-locator-dumps-preload.json)

<details>
<summary>All 42 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| container dump 1 files | 52,370.204 | 36,662.982 | +29.99% | 15/15 |
| container dump 1 single | 35,576.699 | 22,444.327 | +36.91% | 15/15 |
| locator dump mixed 1 fresh | 1,117.645 | 647.115 | +42.10% | 15/15 |
| container dump 8 files | 135,136.062 | 73,947.266 | +45.28% | 15/15 |
| container dump 8 single | 112,035.156 | 55,496.750 | +50.46% | 15/15 |
| container dump 64 files | 772,139.857 | 368,250.000 | +52.31% | 15/15 |
| locator dump literal 1 fresh | 1,463.989 | 691.101 | +52.79% | 15/15 |
| locator dump mixed 1 warm | 747.548 | 341.471 | +54.32% | 15/15 |
| container dump 64 single | 702,687.500 | 310,300.571 | +55.84% | 15/15 |
| locator dump literal 1 warm | 850.627 | 355.225 | +58.24% | 15/15 |
| locator dump optional 1 fresh | 1,910.756 | 780.029 | +59.18% | 15/15 |
| locator dump typed 1 fresh | 2,194.682 | 885.966 | +59.63% | 15/15 |
| locator dump plain 1 fresh | 2,159.312 | 867.971 | +59.80% | 15/15 |
| locator dump numeric 1 fresh | 2,023.834 | 811.717 | +59.89% | 15/15 |
| locator dump plain 1 warm | 1,340.586 | 436.066 | +67.47% | 15/15 |
| locator dump optional 1 warm | 1,318.807 | 412.628 | +68.71% | 15/15 |
| locator dump typed 1 warm | 1,359.395 | 422.201 | +68.94% | 15/15 |
| locator dump numeric 1 warm | 1,420.827 | 423.574 | +70.19% | 15/15 |
| locator dump typed 8 fresh | 13,311.361 | 2,840.250 | +78.66% | 15/15 |
| locator dump mixed 8 fresh | 10,062.418 | 2,069.742 | +79.43% | 15/15 |
| locator dump plain 8 fresh | 13,369.873 | 2,741.699 | +79.49% | 15/15 |
| locator dump numeric 8 fresh | 12,076.334 | 2,312.744 | +80.85% | 15/15 |
| locator dump optional 8 fresh | 11,223.877 | 2,137.125 | +80.96% | 15/15 |
| locator dump typed 64 fresh | 103,483.734 | 19,564.453 | +81.09% | 15/15 |
| locator dump plain 64 fresh | 102,403.000 | 18,662.109 | +81.78% | 15/15 |
| locator dump literal 8 fresh | 8,660.645 | 1,524.414 | +82.40% | 15/15 |
| locator dump mixed 64 fresh | 74,453.125 | 12,768.875 | +82.85% | 15/15 |
| locator dump numeric 64 fresh | 91,335.281 | 15,018.219 | +83.56% | 15/15 |
| locator dump optional 64 fresh | 84,479.812 | 12,971.359 | +84.65% | 15/15 |
| locator dump typed 8 warm | 9,275.555 | 1,298.990 | +86.00% | 15/15 |
| locator dump plain 8 warm | 9,299.152 | 1,293.945 | +86.09% | 15/15 |
| locator dump literal 8 warm | 5,039.715 | 697.672 | +86.16% | 15/15 |
| locator dump mixed 8 warm | 7,003.744 | 963.379 | +86.24% | 15/15 |
| locator dump numeric 8 warm | 9,505.615 | 1,196.125 | +87.42% | 15/15 |
| locator dump literal 64 fresh | 65,432.281 | 8,160.797 | +87.53% | 15/15 |
| locator dump optional 8 warm | 9,087.809 | 1,109.537 | +87.79% | 15/15 |
| locator dump typed 64 warm | 73,262.359 | 8,681.641 | +88.15% | 15/15 |
| locator dump plain 64 warm | 73,427.078 | 8,541.656 | +88.37% | 15/15 |
| locator dump mixed 64 warm | 53,776.703 | 5,666.016 | +89.46% | 15/15 |
| locator dump numeric 64 warm | 76,645.828 | 7,558.594 | +90.14% | 15/15 |
| locator dump optional 64 warm | 70,824.875 | 6,875.000 | +90.29% | 15/15 |
| locator dump literal 64 warm | 38,181.641 | 3,199.875 | +91.62% | 15/15 |

</details>

### dispatcher-calls

EventDispatcher · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/dispatcher-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| compiledStoppable | 133.796 | 136.088 | 194.092 | -45.07% | 0/11 |
| compiledEmpty | 73.246 | 75.383 | 74.025 | -1.06% | 2/11 |
| compiledFourListeners | 242.738 | 245.000 | 243.967 | -0.51% | 5/11 |
| compiledListener | 117.600 | 120.354 | 114.075 | +3.00% | 11/11 |
| compiledStopped | 102.933 | 105.308 | 94.525 | +8.17% | 11/11 |
| singleListener | 143.000 | 191.558 | 120.675 | +15.61% | 11/11 |

</details>

### foundation-calls

HttpFoundation · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/foundation-calls.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| duplicateFileError | 1,370.954 | 1,392.388 | 1,863.521 | -35.93% | 0/11 |
| parameterHookedArray | 115.329 | 133.508 | 139.792 | -21.21% | 0/11 |
| parameterHookedError | 410.562 | 487.746 | 486.571 | -18.51% | 0/11 |
| eventStreamEmpty | 54.458 | 54.629 | 54.533 | -0.14% | 5/11 |
| eventStreamThree | 220.254 | 219.100 | 219.037 | +0.55% | 9/11 |
| streamJsonStrings1000 | 113,629.150 | 112,412.500 | 112,902.100 | +0.64% | 6/11 |
| streamJsonNumbers1000 | 108,120.800 | 107,491.700 | 107,406.250 | +0.66% | 8/11 |
| streamJsonEmptyArrays1000 | 271,135.450 | 278,747.950 | 263,466.650 | +2.83% | 11/11 |
| streamJsonText1000 | 1,058,579.150 | 1,076,437.500 | 996,481.250 | +5.87% | 11/11 |
| responseMultiHeaders | 1,501.529 | 1,526.296 | 1,397.667 | +6.92% | 11/11 |
| duplicateSubclass | 1,217.188 | 1,308.704 | 1,061.017 | +12.83% | 11/11 |
| responseHeaders | 758.800 | 769.967 | 640.979 | +15.53% | 11/11 |
| sessionAttributeGet | 232.208 | 245.375 | 189.213 | +18.52% | 11/11 |
| streamJsonObjects1000 | 688,316.700 | 699,812.500 | 557,510.400 | +19.00% | 11/11 |
| streamJsonMap1000 | 560,212.500 | 570,018.750 | 418,545.850 | +25.29% | 11/11 |
| streamJson1000 | 490,208.300 | 501,991.650 | 350,564.600 | +28.49% | 11/11 |
| ipSubnetHit | 256.846 | 263.288 | 164.483 | +35.96% | 11/11 |
| responseCookies | 3,216.146 | 3,257.629 | 1,904.588 | +40.78% | 11/11 |
| ipSubnetMiss | 263.583 | 268.521 | 155.613 | +40.96% | 11/11 |
| streamJsonNested1000 | 997,266.650 | 1,011,708.350 | 574,414.550 | +42.40% | 11/11 |
| privateRanges | 8,197.458 | 8,112.375 | 2,714.916 | +66.88% | 11/11 |

</details>

### container-calls

DependencyInjection · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/container-calls.json)

<details>
<summary>All 1 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| sharedService | 55.767 | 83.013 | 43.808 | +21.44% | 11/11 |

</details>

### serializer-calls

Serializer · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/serializer-calls.json)

<details>
<summary>All 15 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| messageStampsEncode | 11,946.225 | 12,016.533 | 4,700.629 | +60.65% | 11/11 |
| messageEncode | 4,704.512 | 4,714.233 | 1,698.996 | +63.89% | 11/11 |
| serializeArrays20 | 15,293.916 | 15,781.125 | 4,220.000 | +72.41% | 11/11 |
| messageStampsDecode | 33,701.146 | 33,802.292 | 8,981.583 | +73.35% | 11/11 |
| csvEncode100 | 86,634.959 | 86,864.709 | 21,330.166 | +75.38% | 11/11 |
| csvDecode100 | 97,280.250 | 97,468.459 | 22,744.792 | +76.62% | 11/11 |
| messageDecode | 12,746.379 | 12,682.879 | 2,633.625 | +79.34% | 11/11 |
| serializeObject | 11,260.504 | 11,264.862 | 1,948.983 | +82.69% | 11/11 |
| deserializeObject | 22,929.829 | 22,806.317 | 3,926.938 | +82.87% | 11/11 |
| deserializeList20 | 234,771.416 | 234,256.333 | 30,293.042 | +87.10% | 11/11 |
| normalizeValues100 | 134,142.625 | 136,127.834 | 16,964.084 | +87.35% | 11/11 |
| xmlDecode100 | 701,907.625 | 705,439.750 | 70,797.250 | +89.91% | 11/11 |
| serializeList20 | 213,806.292 | 214,429.458 | 21,208.459 | +90.08% | 11/11 |
| normalizeGetters20 | 122,780.458 | 122,924.375 | 12,017.167 | +90.21% | 11/11 |
| xmlEncode100 | 608,486.959 | 607,505.250 | 34,268.917 | +94.37% | 11/11 |

</details>

### validator-calls

Validator · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/validator-calls.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| validValue | 2,774.329 | 2,784.463 | 2,789.588 | -0.55% | 1/11 |
| validListConstraint20 | 183,942.209 | 184,489.792 | 183,376.291 | +0.31% | 7/11 |
| invalidObject | 13,565.375 | 13,662.804 | 3,658.787 | +73.03% | 11/11 |
| invalidField | 11,208.883 | 11,303.146 | 1,572.775 | +85.97% | 11/11 |
| validObject | 10,194.829 | 10,149.383 | 604.125 | +94.07% | 11/11 |
| validGroups | 11,286.579 | 11,303.996 | 611.938 | +94.58% | 11/11 |
| invalidList20 | 195,208.250 | 194,805.083 | 9,459.375 | +95.15% | 11/11 |
| validList20 | 182,876.417 | 183,239.083 | 5,870.500 | +96.79% | 11/11 |

</details>

### property-calls

PropertyAccess · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/property-calls.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| readProperty | 231.608 | 231.946 | 231.579 | +0.01% | 5/11 |
| parsePath | 1,246.771 | 1,239.550 | 1,240.500 | +0.50% | 6/11 |
| readNested | 978.087 | 983.546 | 362.450 | +62.94% | 11/11 |
| readIndex | 841.492 | 837.971 | 156.950 | +81.35% | 11/11 |

</details>

### yaml-calls

Yaml · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/yaml-calls.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| parseText | 20,781.150 | 20,450.125 | 20,875.242 | -0.45% | 3/11 |
| dumpServices20 | 184,022.250 | 184,389.166 | 182,918.750 | +0.60% | 7/11 |
| parseInline | 14,534.837 | 14,466.913 | 852.083 | +94.14% | 11/11 |
| parseServices20 | 573,845.582 | 570,897.750 | 22,678.334 | +96.05% | 11/11 |

</details>

### json-path-calls

JsonPath · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/json-path-calls.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| filterMatch100 | 533,002.836 | 529,273.000 | 524,941.832 | +1.51% | 5/11 |
| itemOf100 | 80,824.168 | 79,388.750 | 74,510.166 | +7.81% | 11/11 |
| names100 | 105,276.416 | 105,544.834 | 76,985.500 | +26.87% | 11/11 |
| descendant100 | 206,467.164 | 204,079.668 | 83,456.668 | +59.58% | 11/11 |
| smallDescendant | 4,480.929 | 4,472.721 | 1,000.829 | +77.66% | 11/11 |
| filter100 | 434,365.500 | 433,265.332 | 82,185.500 | +81.08% | 11/11 |
| smallPath | 5,259.196 | 5,244.613 | 987.538 | +81.22% | 11/11 |
| filterTwice100 | 634,758.000 | 629,964.168 | 84,484.164 | +86.69% | 11/11 |

</details>

### json-streamer-calls

JsonStreamer · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/json-streamer-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| listOf1 | 19,445.154 | 19,725.021 | 14,651.742 | +24.65% | 11/11 |
| object1000 | 1,951,598.340 | 1,968,260.840 | 1,241,611.660 | +36.38% | 11/11 |
| listOf20 | 230,005.709 | 233,901.458 | 113,278.000 | +50.75% | 11/11 |
| indentedList1000 | 11,804,356.680 | 12,088,956.680 | 5,458,558.340 | +53.76% | 11/11 |
| listOf1000 | 11,344,641.680 | 11,642,086.680 | 5,196,177.500 | +54.20% | 11/11 |
| iterable1000 | 11,206,862.500 | 11,458,730.840 | 5,114,335.000 | +54.36% | 11/11 |

</details>

### mime-calls

Mime · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/mime-calls.json)

<details>
<summary>All 5 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| formFile | 23,206.650 | 23,275.696 | 17,885.250 | +22.93% | 11/11 |
| form20 | 198,944.583 | 200,122.125 | 148,717.208 | +25.25% | 11/11 |
| headers | 14,174.617 | 14,217.533 | 8,645.954 | +39.00% | 11/11 |
| headersAccents | 34,239.242 | 34,177.517 | 14,241.825 | +58.40% | 11/11 |
| longHeader | 11,243.392 | 11,223.304 | 959.008 | +91.47% | 11/11 |

</details>

### error-calls

ErrorHandler · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/error-calls.json)

<details>
<summary>All 3 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| trace5 | 1,447.225 | 1,472.717 | 1,062.037 | +26.62% | 11/11 |
| trace50 | 12,129.166 | 12,224.666 | 7,485.667 | +38.28% | 11/11 |
| logException | 1,978.908 | 1,996.096 | 740.550 | +62.58% | 11/11 |

</details>

### object-mapper-calls

ObjectMapper · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/object-mapper-calls.json)

<details>
<summary>All 7 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| setters | 5,182.750 | 4,900.875 | 2,425.342 | +53.20% | 11/11 |
| existingObject | 4,930.925 | 3,790.088 | 2,135.842 | +56.68% | 11/11 |
| renamed | 3,165.954 | 2,957.550 | 649.258 | +79.49% | 11/11 |
| properties | 5,070.642 | 3,943.517 | 707.883 | +86.04% | 11/11 |
| getters | 12,161.663 | 11,025.525 | 1,665.954 | +86.30% | 11/11 |
| list100 | 1,225,597.500 | 1,101,480.000 | 165,311.250 | +86.51% | 11/11 |
| gettersToConstructor | 21,066.292 | 20,555.575 | 1,830.371 | +91.31% | 11/11 |

</details>

### uid-calls

Uid · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/uid-calls.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| uuidFromBinary | 539.792 | 550.333 | 429.262 | +20.48% | 11/11 |
| ulidFromBinary | 529.800 | 521.796 | 226.488 | +57.25% | 11/11 |
| uuidToBase32 | 506.917 | 499.454 | 207.062 | +59.15% | 11/11 |
| uuidFromBase58 | 1,462.171 | 1,462.254 | 506.867 | +65.33% | 11/11 |
| ulidToRfc4122 | 592.933 | 592.183 | 154.421 | +73.96% | 11/11 |
| ulidToBinary | 404.117 | 398.804 | 94.675 | +76.57% | 11/11 |
| uuidToBase58 | 1,658.558 | 1,635.783 | 230.192 | +86.12% | 11/11 |
| list100 | 271,215.420 | 266,902.920 | 36,898.750 | +86.40% | 11/11 |

</details>

### json-controller

JSON controller · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/json-controller.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| invalid | 22,235.266 | 13,645.516 | +38.63% | 11/11 |
| float | 21,752.350 | 13,033.034 | +40.08% | 11/11 |
| item | 21,823.100 | 12,785.684 | +41.41% | 11/11 |
| list | 33,410.950 | 18,202.567 | +45.52% | 11/11 |

</details>

### bundle

FrameworkBundle · 2026-12-27 · [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| warm_boot | 18.132 | 20.072 | -10.70% | 0/11 |
| fpm_boot | 0.144 | 0.159 | -10.43% | 0/11 |
| cold_ten_requests | 53.293 | 54.997 | -3.20% | 3/11 |
| cold_boot | 207.459 | 205.243 | +1.07% | 6/11 |
| warm_ten_requests | 0.995 | 0.872 | +12.33% | 11/11 |
| fpm_ten_requests | 0.997 | 0.851 | +14.68% | 11/11 |

</details>
