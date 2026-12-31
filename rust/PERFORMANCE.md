# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 27/29 | 2 | +28.31% | -0.45% | +50.96% |
| [HttpFoundation](#http-foundation) | 784/787 | 3 | +35.07% | -3.38% | +95.26% |
| [Routing](#routing) | 1101/1102 | 1 | +43.16% | -1.72% | +98.28% |
| [HttpKernel](#kernel-events) | 119/121 | 2 | +29.08% | -3.47% | +75.39% |
| [Config](#config-resources) | 80/81 | 1 | +51.41% | -2.76% | +94.59% |
| [DependencyInjection](#compile-finalization) | 495/497 | 2 | +39.50% | -0.75% | +91.62% |
| [Serializer](#serializer-calls) | 20/20 | 0 | +85.68% | +35.14% | +96.40% |
| [Validator](#validator-calls) | 10/11 | 1 | +94.16% | -1.36% | +96.82% |
| [PropertyAccess](#property-calls) | 3/4 | 1 | +68.95% | -0.22% | +85.06% |
| [Yaml](#yaml-calls) | 3/4 | 1 | +47.74% | -3.52% | +96.34% |
| [JsonPath](#json-path-calls) | 8/8 | 0 | +68.62% | +1.51% | +86.69% |
| [JsonStreamer](#json-streamer-calls) | 9/9 | 0 | +51.40% | +2.29% | +68.28% |
| [Mime](#mime-calls) | 5/5 | 0 | +39.00% | +22.93% | +91.47% |
| [ErrorHandler](#error-calls) | 3/3 | 0 | +38.28% | +26.62% | +62.58% |
| [ObjectMapper](#object-mapper-calls) | 7/7 | 0 | +86.04% | +53.20% | +91.31% |
| [Uid](#uid-calls) | 8/8 | 0 | +79.81% | +73.75% | +91.45% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +40.57% | +39.42% | +47.52% |
| [FrameworkBundle](#bundle) | 3/6 | 3 | +0.61% | -7.00% | +20.31% |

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
| [event-dispatcher](#event-dispatcher) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 23/23 | +37.10% |
| [http-foundation](#http-foundation) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 764/766 | +35.54% |
| [routing](#routing) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 1101/1102 | +43.16% |
| [kernel-events](#kernel-events) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 8/8 | +31.69% |
| [kernel-controllers](#kernel-controllers) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 11/11 | +7.22% |
| [kernel-arguments](#kernel-arguments) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 21/21 | +34.20% |
| [kernel-optional-arguments](#kernel-optional-arguments) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 14/14 | +26.09% |
| [kernel-exception-status](#kernel-exception-status) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 16/16 | +28.84% |
| [kernel-resolver-chain](#kernel-resolver-chain) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 19/19 | +32.44% |
| [kernel-named-arguments](#kernel-named-arguments) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 16/18 | +33.54% |
| [kernel-metadata](#kernel-metadata) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 14/14 | +30.22% |
| [config-resources](#config-resources) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 11/12 | +24.40% |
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
| [container-service](#container-service) | 2026-12-30 | [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) | 20/20 | +33.45% |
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
| [dispatcher-calls](#dispatcher-calls) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 4/6 | +3.54% |
| [foundation-calls](#foundation-calls) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 20/21 | +15.92% |
| [container-calls](#container-calls) | 2026-12-30 | [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) | 1/1 | +21.71% |
| [serializer-calls](#serializer-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 20/20 | +85.68% |
| [validator-calls](#validator-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 10/11 | +94.16% |
| [property-calls](#property-calls) | 2026-12-30 | [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) | 3/4 | +68.95% |
| [yaml-calls](#yaml-calls) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 3/4 | +47.74% |
| [json-path-calls](#json-path-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 8/8 | +68.62% |
| [json-streamer-calls](#json-streamer-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 9/9 | +51.40% |
| [mime-calls](#mime-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 5/5 | +39.00% |
| [error-calls](#error-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/3 | +38.28% |
| [object-mapper-calls](#object-mapper-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 7/7 | +86.04% |
| [uid-calls](#uid-calls) | 2026-12-30 | [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) | 8/8 | +79.81% |
| [json-controller](#json-controller) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 4/4 | +40.57% |
| [bundle](#bundle) | 2026-12-31 | [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) | 3/6 | +0.61% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty | 84.067 | 77.354 | +7.98% | 11/11 |
| dispatch 1 | 149.562 | 131.100 | +12.34% | 11/11 |
| dispatch 16 | 846.196 | 730.808 | +13.64% | 11/11 |
| present | 45.429 | 38.867 | +14.45% | 11/11 |
| dispatch 4 | 301.637 | 252.363 | +16.34% | 11/11 |
| missing | 48.379 | 39.221 | +18.93% | 11/11 |
| stoppable 1 | 165.258 | 131.629 | +20.35% | 11/11 |
| absent | 50.596 | 39.846 | +21.25% | 11/11 |
| stoppable 4 | 361.525 | 259.192 | +28.31% | 11/11 |
| stoppable 16 | 1,078.425 | 756.567 | +29.85% | 11/11 |
| priority 4 | 134.467 | 84.633 | +37.06% | 11/11 |
| priority 16 | 134.542 | 84.633 | +37.10% | 11/11 |
| priority 1 | 134.654 | 84.233 | +37.44% | 11/11 |
| stopped 4 | 124.983 | 75.500 | +39.59% | 11/11 |
| stopped 1 | 125.704 | 75.562 | +39.89% | 11/11 |
| get 1 | 80.500 | 48.263 | +40.05% | 11/11 |
| get 16 | 80.658 | 48.337 | +40.07% | 11/11 |
| stopped 16 | 125.388 | 75.133 | +40.08% | 11/11 |
| get 4 | 80.638 | 48.217 | +40.21% | 11/11 |
| argument | 66.304 | 39.117 | +41.00% | 11/11 |
| has 16 | 84.967 | 42.404 | +50.09% | 11/11 |
| has 1 | 84.767 | 42.079 | +50.36% | 11/11 |
| has 4 | 85.883 | 42.117 | +50.96% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| renderHeadersEmpty | 83.433 | 86.250 | -3.38% | 4/11 |
| missing | 480.350 | 482.083 | -0.36% | 7/11 |
| virtual expression | 256.516 | 254.350 | +0.84% | 11/11 |
| statusReference | 50.650 | 49.250 | +2.76% | 9/11 |
| virtual attribute | 131.450 | 126.833 | +3.51% | 11/11 |
| missingRequestSession | 311.883 | 299.350 | +4.02% | 9/11 |
| limit override 64 | 16,294.167 | 15,615.200 | +4.17% | 6/11 |
| limit empty | 781.550 | 747.250 | +4.39% | 7/11 |
| readerInheritedPath | 46.166 | 44.050 | +4.58% | 11/11 |
| fixed relative | 116.183 | 110.250 | +5.11% | 10/11 |
| bodyNoArray | 486.134 | 460.850 | +5.20% | 8/11 |
| target create | 168.900 | 159.833 | +5.37% | 10/11 |
| early | 65.933 | 62.250 | +5.59% | 9/11 |
| matchOverrideMiss | 140.700 | 132.700 | +5.69% | 10/11 |
| limit override 16 | 4,055.733 | 3,820.083 | +5.81% | 11/11 |
| limit override 4 | 1,016.250 | 956.300 | +5.90% | 10/11 |
| limit override 2 | 511.167 | 479.983 | +6.10% | 10/11 |
| cloneSharedInput | 701.884 | 658.833 | +6.13% | 11/11 |
| matchOverride | 149.334 | 139.800 | +6.38% | 11/11 |
| readerInheritedUri | 42.766 | 40.033 | +6.39% | 11/11 |
| missingEmptySession | 321.933 | 301.116 | +6.47% | 8/11 |
| bodyEncoding | 910.984 | 851.900 | +6.49% | 10/11 |
| bodySyntax | 931.784 | 870.916 | +6.53% | 8/11 |
| duplicateOverride | 981.483 | 916.617 | +6.61% | 11/11 |
| limit override 1 | 236.817 | 220.833 | +6.75% | 11/11 |
| cloneEmpty | 686.800 | 639.933 | +6.82% | 10/11 |
| languagesCached | 86.617 | 80.650 | +6.89% | 11/11 |
| limit blocked 1 | 219.050 | 203.166 | +7.25% | 10/11 |
| limit timestamps 1 | 241.067 | 223.433 | +7.31% | 10/11 |
| limit peek 1 | 220.333 | 203.867 | +7.47% | 10/11 |
| limit ordinary 1 | 220.000 | 203.550 | +7.48% | 10/11 |
| big-toArray | 529.683 | 489.717 | +7.55% | 9/11 |
| escaped-toArray | 541.334 | 500.216 | +7.60% | 10/11 |
| limit tie 1 | 220.517 | 203.317 | +7.80% | 11/11 |
| duplicateNull | 1,026.133 | 945.400 | +7.87% | 10/11 |
| localeClone | 773.567 | 712.000 | +7.96% | 10/11 |
| readerEmptyCharsets | 44.016 | 40.350 | +8.33% | 11/11 |
| virtual 1 | 122.850 | 112.516 | +8.41% | 11/11 |
| matchOverrideNumeric | 145.517 | 133.116 | +8.52% | 11/11 |
| readerEmptyEncodings | 44.100 | 40.283 | +8.65% | 11/11 |
| readerEmptyTypes | 44.200 | 40.350 | +8.71% | 11/11 |
| bodyAsResource | 367.766 | 335.317 | +8.82% | 9/11 |
| bodyEncodingPayload | 940.233 | 857.034 | +8.85% | 10/11 |
| duplicateFormat | 1,102.700 | 1,004.333 | +8.92% | 11/11 |
| cloneSession | 736.350 | 669.900 | +9.02% | 11/11 |
| pathCached | 46.117 | 41.950 | +9.04% | 11/11 |
| statusReadJson | 39.500 | 35.866 | +9.20% | 11/11 |
| statusRead | 39.450 | 35.800 | +9.25% | 11/11 |
| policySetDate | 1,302.050 | 1,181.566 | +9.25% | 11/11 |
| bodySyntaxPayload | 964.466 | 874.000 | +9.38% | 11/11 |
| bodyScalar | 568.167 | 512.900 | +9.73% | 11/11 |
| statusReadStream | 39.734 | 35.800 | +9.90% | 11/11 |
| matchOverrideAlternate | 292.550 | 263.416 | +9.96% | 11/11 |
| statusReadRedirect | 39.800 | 35.783 | +10.09% | 11/11 |
| statusReadChild | 39.900 | 35.833 | +10.19% | 11/11 |
| globalsGet | 1,204.783 | 1,081.717 | +10.21% | 11/11 |
| noCacheDirective | 72.366 | 64.950 | +10.25% | 11/11 |
| false-toArray | 508.767 | 455.833 | +10.40% | 10/11 |
| limit timestamps 2 | 656.200 | 587.800 | +10.42% | 10/11 |
| mimeList | 72.317 | 64.750 | +10.46% | 10/11 |
| parameterDefault | 55.200 | 49.333 | +10.63% | 10/11 |
| readerInheritedLanguages | 70.216 | 62.700 | +10.70% | 10/11 |
| null-toArray | 512.516 | 457.650 | +10.71% | 10/11 |
| matchMissing | 90.000 | 80.200 | +10.89% | 9/11 |
| big-getPayload | 565.616 | 503.767 | +10.93% | 10/11 |
| duplicateCached | 955.350 | 849.333 | +11.10% | 10/11 |
| escaped-getPayload | 576.983 | 511.983 | +11.27% | 10/11 |
| statusCustomForbidden | 40.083 | 35.550 | +11.31% | 11/11 |
| short-toArray | 529.434 | 469.350 | +11.35% | 10/11 |
| max-toArray | 550.250 | 487.050 | +11.49% | 9/11 |
| readerAlternatingPaths | 99.267 | 87.650 | +11.70% | 10/11 |
| fixed sibling | 249.600 | 220.367 | +11.71% | 11/11 |
| stream-toArray | 626.500 | 553.066 | +11.72% | 11/11 |
| duplicateRoute | 1,078.333 | 950.883 | +11.82% | 11/11 |
| cloneHeaders | 797.400 | 702.733 | +11.87% | 11/11 |
| statusBinaryOk | 40.200 | 35.384 | +11.98% | 11/11 |
| statusStreamJsonOk | 40.400 | 35.550 | +12.00% | 11/11 |
| cloneThenWrite | 834.300 | 733.784 | +12.05% | 11/11 |
| statusReassigned | 83.184 | 73.133 | +12.08% | 11/11 |
| duplicateCookies | 1,084.450 | 953.267 | +12.10% | 11/11 |
| duplicatePost | 1,076.633 | 945.967 | +12.14% | 11/11 |
| statusJsonMissing | 40.516 | 35.517 | +12.34% | 10/11 |
| duplicateQuery | 1,081.333 | 947.500 | +12.38% | 11/11 |
| readerRequestUri | 42.800 | 37.433 | +12.54% | 11/11 |
| stackClone | 111.017 | 97.066 | +12.57% | 11/11 |
| inheritedBagHas | 48.267 | 42.184 | +12.60% | 11/11 |
| baseCached | 42.900 | 37.483 | +12.63% | 10/11 |
| responseOk | 40.350 | 35.250 | +12.64% | 11/11 |
| bodyScalarPayload | 597.417 | 520.950 | +12.80% | 11/11 |
| inheritedDirectiveGet | 59.750 | 52.083 | +12.83% | 11/11 |
| serverPresent | 46.483 | 40.450 | +12.98% | 11/11 |
| inputMissing | 46.284 | 40.267 | +13.00% | 11/11 |
| parameterMissing | 46.433 | 40.383 | +13.03% | 11/11 |
| inputPresentNull | 46.450 | 40.383 | +13.06% | 10/11 |
| globalsParseFallback | 1,828.900 | 1,589.517 | +13.09% | 10/11 |
| languageFirst | 80.700 | 70.133 | +13.09% | 11/11 |
| rawDirectiveString | 60.450 | 52.500 | +13.15% | 11/11 |
| parameterPresentNull | 46.566 | 40.417 | +13.21% | 9/11 |
| missingStackSession | 353.183 | 305.934 | +13.38% | 10/11 |
| stackCreateEmpty | 80.250 | 69.416 | +13.50% | 11/11 |
| duplicateNone | 990.867 | 857.067 | +13.50% | 11/11 |
| scalar-16-escaped | 452.367 | 390.967 | +13.57% | 9/11 |
| formatWriteList | 70.200 | 60.666 | +13.58% | 11/11 |
| inheritedDirectiveHas | 54.683 | 47.250 | +13.59% | 11/11 |
| relativePassthrough | 61.800 | 53.384 | +13.62% | 11/11 |
| readerCharsets | 52.100 | 45.000 | +13.63% | 11/11 |
| matchOverrideMixed | 333.133 | 287.517 | +13.69% | 10/11 |
| formatWriteString | 81.417 | 70.217 | +13.76% | 11/11 |
| mimeUnknown | 65.500 | 56.450 | +13.82% | 11/11 |
| serverMissing | 50.800 | 43.767 | +13.84% | 10/11 |
| limit timestamps 4 | 1,074.917 | 923.733 | +14.06% | 11/11 |
| scalar-64-mixed | 463.384 | 397.650 | +14.19% | 11/11 |
| scalar-16-latin | 424.950 | 364.650 | +14.19% | 11/11 |
| headerEmpty | 68.466 | 58.717 | +14.24% | 11/11 |
| matchOverridePair | 242.067 | 207.500 | +14.28% | 11/11 |
| false-getPayload | 546.933 | 468.033 | +14.43% | 11/11 |
| null-getPayload | 548.333 | 468.350 | +14.59% | 10/11 |
| matchScalar | 94.950 | 81.100 | +14.59% | 9/11 |
| computedDirectiveString | 59.733 | 50.883 | +14.82% | 11/11 |
| readerAlternatingLanguages | 141.133 | 120.216 | +14.82% | 10/11 |
| stream-getPayload | 663.300 | 564.550 | +14.89% | 11/11 |
| preferredNewRoute | 789.117 | 670.866 | +14.99% | 11/11 |
| short-getPayload | 565.917 | 481.033 | +15.00% | 11/11 |
| localeChildPreserved | 64.817 | 55.084 | +15.02% | 11/11 |
| max-getPayload | 586.083 | 496.516 | +15.28% | 11/11 |
| virtual host | 126.716 | 107.266 | +15.35% | 11/11 |
| scalar-16-mixed | 427.966 | 361.600 | +15.51% | 11/11 |
| rawDirectiveNumeric | 57.033 | 48.167 | +15.55% | 11/11 |
| limit reset 1 | 91.783 | 77.450 | +15.62% | 11/11 |
| policyHasMaxAge | 54.767 | 46.166 | +15.70% | 11/11 |
| localePreserved | 64.633 | 54.433 | +15.78% | 11/11 |
| readerInheritedMethod | 52.000 | 43.767 | +15.83% | 11/11 |
| factoryInheritedReference | 157.800 | 132.267 | +16.18% | 9/11 |
| rawDirectiveMiss | 46.433 | 38.900 | +16.22% | 11/11 |
| alternating hosts | 236.200 | 197.867 | +16.23% | 10/11 |
| limit tie 4 | 960.150 | 803.083 | +16.36% | 11/11 |
| safeCached | 43.100 | 35.967 | +16.55% | 11/11 |
| scalar-16-ascii | 435.667 | 363.500 | +16.56% | 10/11 |
| fixed root | 178.100 | 148.550 | +16.59% | 10/11 |
| bodyForm | 121.400 | 101.233 | +16.61% | 11/11 |
| inheritedPopEmpty | 41.700 | 34.717 | +16.75% | 10/11 |
| limit tie 2 | 483.567 | 402.267 | +16.81% | 11/11 |
| popEmpty | 41.734 | 34.700 | +16.85% | 11/11 |
| policyPrivate | 102.017 | 84.816 | +16.86% | 11/11 |
| stackMain0 | 41.767 | 34.716 | +16.88% | 10/11 |
| parameterMap | 44.950 | 37.333 | +16.95% | 10/11 |
| inheritedEmpty | 41.817 | 34.717 | +16.98% | 10/11 |
| globalsEmpty | 1,179.466 | 979.116 | +16.99% | 11/11 |
| rawDirectiveHit | 54.300 | 45.000 | +17.13% | 11/11 |
| limit peek 2 | 438.950 | 363.217 | +17.25% | 11/11 |
| mimeEmpty | 57.650 | 47.616 | +17.40% | 11/11 |
| limit ordinary 2 | 439.500 | 362.850 | +17.44% | 11/11 |
| stackAliasedPushPop | 100.200 | 82.717 | +17.45% | 11/11 |
| stack empty | 40.633 | 33.500 | +17.56% | 11/11 |
| safePlainCached | 43.434 | 35.800 | +17.58% | 11/11 |
| relativeSame | 83.433 | 68.750 | +17.60% | 11/11 |
| inputMap | 45.966 | 37.850 | +17.66% | 11/11 |
| inheritedClone | 115.067 | 94.683 | +17.71% | 11/11 |
| responseEmpty | 42.883 | 35.267 | +17.76% | 11/11 |
| policyNoDirective | 51.300 | 42.183 | +17.77% | 11/11 |
| inputInitial | 73.150 | 60.067 | +17.89% | 11/11 |
| languageAbsent | 76.083 | 62.384 | +18.01% | 11/11 |
| limit tie 16 | 3,816.316 | 3,128.800 | +18.02% | 10/11 |
| factoryInherited | 156.950 | 128.500 | +18.13% | 11/11 |
| statusCustomEmpty | 43.300 | 35.433 | +18.17% | 10/11 |
| readerTypes | 60.600 | 49.550 | +18.23% | 11/11 |
| limit tie 64 | 15,268.083 | 12,463.133 | +18.37% | 9/11 |
| limit ordinary 4 | 837.483 | 682.483 | +18.51% | 11/11 |
| duplicateServer | 1,471.433 | 1,195.283 | +18.77% | 11/11 |
| limit peek 4 | 840.533 | 682.516 | +18.80% | 11/11 |
| methodCached | 46.483 | 37.667 | +18.97% | 11/11 |
| globalsFactory | 1,566.600 | 1,268.966 | +19.00% | 10/11 |
| formatCycle | 201.567 | 162.766 | +19.25% | 11/11 |
| pushPopDeep | 99.983 | 80.633 | +19.35% | 11/11 |
| pushPop | 99.833 | 80.483 | +19.38% | 11/11 |
| bodyStream | 165.917 | 133.550 | +19.51% | 11/11 |
| pushPopNested | 100.083 | 80.500 | +19.57% | 10/11 |
| languagesEmpty | 50.183 | 40.334 | +19.63% | 11/11 |
| replyMap | 279.983 | 224.634 | +19.77% | 11/11 |
| limit timestamps 16 | 3,594.483 | 2,881.600 | +19.83% | 11/11 |
| routeInherited | 49.633 | 39.700 | +20.01% | 11/11 |
| emptySessionInitialized | 47.050 | 37.633 | +20.01% | 11/11 |
| limit reset 2 | 111.550 | 89.134 | +20.10% | 11/11 |
| statusAlternating | 108.733 | 86.566 | +20.39% | 11/11 |
| localeChildExplicit | 111.567 | 88.733 | +20.47% | 11/11 |
| readerEncodings | 62.367 | 49.567 | +20.52% | 11/11 |
| localeExplicit | 111.700 | 88.450 | +20.81% | 11/11 |
| fieldList | 107.316 | 84.917 | +20.87% | 11/11 |
| previousAbsent | 61.567 | 48.616 | +21.03% | 11/11 |
| formatListCycle | 191.383 | 151.116 | +21.04% | 11/11 |
| rawDirectiveFlag | 54.533 | 43.034 | +21.09% | 11/11 |
| localeDefault | 115.083 | 90.766 | +21.13% | 11/11 |
| limit blocked 2 | 417.500 | 327.800 | +21.49% | 11/11 |
| stackSparseClone | 119.967 | 94.150 | +21.52% | 11/11 |
| computedDirectiveFlag | 49.783 | 38.950 | +21.76% | 11/11 |
| fieldMissing | 86.833 | 67.916 | +21.79% | 11/11 |
| policySetVary | 1,056.066 | 825.983 | +21.79% | 11/11 |
| limit peek 16 | 3,243.017 | 2,536.166 | +21.80% | 11/11 |
| localeChildDefault | 115.867 | 90.600 | +21.81% | 11/11 |
| limit peek 64 | 12,872.400 | 10,063.383 | +21.82% | 10/11 |
| statusRedirectClass | 45.600 | 35.633 | +21.86% | 11/11 |
| limit ordinary 16 | 3,239.066 | 2,529.234 | +21.91% | 11/11 |
| limit timestamps 64 | 13,696.700 | 10,688.716 | +21.96% | 11/11 |
| rawDirectiveAbsent | 50.217 | 39.184 | +21.97% | 11/11 |
| duplicateAll | 2,008.100 | 1,564.850 | +22.07% | 11/11 |
| responseServer | 45.284 | 35.250 | +22.16% | 11/11 |
| limit ordinary 64 | 12,970.133 | 10,095.833 | +22.16% | 10/11 |
| statusStreamSuccess | 45.467 | 35.383 | +22.18% | 11/11 |
| statusCustomClient | 45.767 | 35.567 | +22.29% | 11/11 |
| suffixNull | 37.384 | 29.050 | +22.29% | 11/11 |
| referencedSessionFactory | 157.850 | 122.650 | +22.30% | 10/11 |
| sessionAbsent | 46.483 | 36.117 | +22.30% | 11/11 |
| readerIntendedAndReal | 158.867 | 123.433 | +22.30% | 10/11 |
| responseClient | 45.466 | 35.316 | +22.32% | 11/11 |
| statusCustomInvalid | 45.617 | 35.433 | +22.32% | 10/11 |
| header render | 276.284 | 214.417 | +22.39% | 11/11 |
| statusEarlyHints | 45.800 | 35.533 | +22.42% | 10/11 |
| responseInvalid | 45.416 | 35.234 | +22.42% | 10/11 |
| statusGetter | 45.650 | 35.400 | +22.45% | 11/11 |
| responseRedirectClass | 45.500 | 35.267 | +22.49% | 11/11 |
| responseSuccess | 45.483 | 35.250 | +22.50% | 11/11 |
| localeChangingExplicit | 190.267 | 147.067 | +22.70% | 11/11 |
| statusCustomServer | 45.783 | 35.383 | +22.72% | 11/11 |
| computedDirectiveAbsent | 50.200 | 38.784 | +22.74% | 11/11 |
| routeExplicitDefault | 49.866 | 38.467 | +22.86% | 11/11 |
| fileEmpty | 113.300 | 87.217 | +23.02% | 11/11 |
| matchPrefix | 148.517 | 114.117 | +23.16% | 11/11 |
| factoryRequest | 156.216 | 119.866 | +23.27% | 10/11 |
| virtual 2 | 240.800 | 184.716 | +23.29% | 11/11 |
| localeSetPreserved | 50.200 | 38.467 | +23.37% | 11/11 |
| scalar-64-latin | 463.433 | 354.534 | +23.50% | 11/11 |
| context | 368.083 | 281.450 | +23.54% | 11/11 |
| parameterNull | 56.200 | 42.967 | +23.55% | 11/11 |
| mimeRegistered | 79.067 | 60.383 | +23.63% | 11/11 |
| renderNewList | 2,546.883 | 1,942.767 | +23.72% | 11/11 |
| requestEmpty | 1,088.050 | 827.883 | +23.91% | 11/11 |
| globalsLower | 1,493.583 | 1,136.400 | +23.91% | 11/11 |
| globalsReference | 1,491.883 | 1,134.933 | +23.93% | 10/11 |
| serverOne | 144.034 | 109.533 | +23.95% | 11/11 |
| globalsStore | 1,486.783 | 1,130.533 | +23.96% | 10/11 |
| mimeJson | 81.000 | 61.450 | +24.14% | 11/11 |
| globalsBinary | 1,499.766 | 1,137.084 | +24.18% | 11/11 |
| globalsDerived | 1,494.283 | 1,131.933 | +24.25% | 10/11 |
| globalsPost | 1,497.333 | 1,134.166 | +24.25% | 11/11 |
| matchGroup | 157.267 | 119.017 | +24.32% | 11/11 |
| factoryOther | 287.500 | 217.467 | +24.36% | 11/11 |
| localeChangingDefault | 197.617 | 149.334 | +24.43% | 11/11 |
| renderNewInput | 2,458.117 | 1,855.584 | +24.51% | 11/11 |
| localeNew | 1,182.350 | 892.100 | +24.55% | 11/11 |
| localeSetExplicit | 95.883 | 72.133 | +24.77% | 11/11 |
| context fragment | 395.516 | 297.150 | +24.87% | 11/11 |
| inheritedBagGet | 58.100 | 43.550 | +25.04% | 11/11 |
| factoryMatch | 290.167 | 217.383 | +25.08% | 11/11 |
| routeFormatCached | 49.633 | 37.167 | +25.12% | 11/11 |
| inputMissingArray | 61.300 | 45.850 | +25.20% | 11/11 |
| override list invalid | 301.050 | 225.100 | +25.23% | 11/11 |
| scalar-64-escaped | 597.834 | 446.934 | +25.24% | 10/11 |
| safeNewPlain | 1,243.933 | 929.817 | +25.25% | 11/11 |
| inheritedSessionPresent | 49.183 | 36.717 | +25.35% | 11/11 |
| limit blocked 4 | 776.766 | 579.467 | +25.40% | 11/11 |
| createQuery | 3,438.917 | 2,562.383 | +25.49% | 10/11 |
| bodyHandle | 73.500 | 54.716 | +25.56% | 11/11 |
| serverValue | 56.066 | 41.700 | +25.62% | 11/11 |
| renderLarge | 878.183 | 652.700 | +25.68% | 10/11 |
| localeNewExplicit | 1,296.767 | 960.650 | +25.92% | 11/11 |
| parameterNullArray | 60.167 | 44.550 | +25.96% | 11/11 |
| createFragment | 3,431.983 | 2,539.334 | +26.01% | 11/11 |
| localeSetDefault | 98.484 | 72.850 | +26.03% | 11/11 |
| createGetMerge | 3,276.983 | 2,421.400 | +26.11% | 11/11 |
| createPort | 3,502.017 | 2,582.600 | +26.25% | 10/11 |
| stack main | 55.150 | 40.600 | +26.38% | 11/11 |
| routeFormatNew | 1,156.333 | 849.184 | +26.56% | 11/11 |
| createAbsolute | 3,440.167 | 2,523.750 | +26.64% | 11/11 |
| parameterReference | 57.633 | 42.233 | +26.72% | 11/11 |
| float-toArray | 629.433 | 461.233 | +26.72% | 11/11 |
| factoryAlternating | 376.717 | 274.567 | +27.12% | 10/11 |
| stackSparseMain | 54.450 | 39.683 | +27.12% | 11/11 |
| inheritedBagAll | 57.834 | 42.134 | +27.15% | 11/11 |
| sessionLazy | 49.584 | 36.117 | +27.16% | 11/11 |
| sessionPresent | 49.634 | 36.050 | +27.37% | 11/11 |
| renderNewEmpty | 2,183.000 | 1,584.683 | +27.41% | 10/11 |
| createEncoded | 3,094.750 | 2,246.283 | +27.42% | 9/11 |
| createAuth | 3,833.417 | 2,781.366 | +27.44% | 11/11 |
| parameterValue | 59.050 | 42.767 | +27.58% | 11/11 |
| createPortRoot | 3,251.233 | 2,352.650 | +27.64% | 9/11 |
| preferredAccept | 54.516 | 39.383 | +27.76% | 11/11 |
| stackMain1 | 53.933 | 38.950 | +27.78% | 10/11 |
| preferredRoute | 54.517 | 39.366 | +27.79% | 11/11 |
| stackMain32 | 53.550 | 38.650 | +27.82% | 10/11 |
| methodDefault | 82.084 | 59.166 | +27.92% | 11/11 |
| parameterArray | 58.916 | 42.467 | +27.92% | 11/11 |
| preferredInherited | 54.566 | 39.316 | +27.95% | 11/11 |
| inheritedMain | 53.783 | 38.733 | +27.98% | 11/11 |
| methodReset | 155.350 | 111.634 | +28.14% | 11/11 |
| inputArray | 58.850 | 42.250 | +28.21% | 11/11 |
| stackSparseCurrent | 52.700 | 37.816 | +28.24% | 11/11 |
| createNetwork | 3,070.317 | 2,200.833 | +28.32% | 11/11 |
| methodMixed | 97.100 | 69.600 | +28.32% | 11/11 |
| baseScript | 137.283 | 98.400 | +28.32% | 10/11 |
| stackMain2 | 53.983 | 38.667 | +28.37% | 10/11 |
| fixed fragment | 353.900 | 253.333 | +28.42% | 11/11 |
| preferredFreshRoute | 1,200.700 | 859.050 | +28.45% | 11/11 |
| stackAliasedArray | 55.084 | 39.400 | +28.47% | 10/11 |
| createGetParams | 2,905.883 | 2,077.750 | +28.50% | 10/11 |
| createIpv6 | 3,137.450 | 2,242.616 | +28.52% | 11/11 |
| localeTwoRequests | 279.884 | 199.983 | +28.55% | 11/11 |
| float-getPayload | 665.934 | 472.750 | +29.01% | 11/11 |
| alternating paths | 275.467 | 195.267 | +29.11% | 11/11 |
| factoryNested | 224.667 | 159.250 | +29.12% | 11/11 |
| inheritedSubrequest | 172.500 | 121.933 | +29.31% | 10/11 |
| stackSparseParent | 57.800 | 40.834 | +29.35% | 11/11 |
| responseHeadersNew | 1,201.616 | 848.634 | +29.38% | 10/11 |
| virtual 4 | 472.084 | 332.900 | +29.48% | 11/11 |
| factoryStack | 225.467 | 158.750 | +29.59% | 11/11 |
| basePlain | 133.233 | 93.800 | +29.60% | 10/11 |
| inheritedCurrent | 56.900 | 39.967 | +29.76% | 10/11 |
| createPost | 3,154.266 | 2,214.567 | +29.79% | 11/11 |
| etagsPresent | 279.033 | 195.766 | +29.84% | 11/11 |
| stackRequestSubclass | 57.067 | 40.017 | +29.88% | 10/11 |
| virtual path | 143.850 | 100.533 | +30.11% | 10/11 |
| etagsEmpty | 165.000 | 115.267 | +30.14% | 11/11 |
| stackParent1 | 52.634 | 36.733 | +30.21% | 10/11 |
| stackParent32 | 55.767 | 38.917 | +30.22% | 10/11 |
| createPatch | 2,784.016 | 1,940.633 | +30.29% | 11/11 |
| bodyString | 60.050 | 41.850 | +30.31% | 11/11 |
| bodyEmpty | 60.034 | 41.800 | +30.37% | 11/11 |
| bodyZero | 60.066 | 41.816 | +30.38% | 11/11 |
| bodyBinary | 60.116 | 41.800 | +30.47% | 10/11 |
| header combine | 191.967 | 133.384 | +30.52% | 11/11 |
| virtual 32 attributes | 2,574.250 | 1,782.916 | +30.74% | 10/11 |
| methodIdempotent | 62.917 | 43.566 | +30.76% | 11/11 |
| policyRevalidate | 70.466 | 48.783 | +30.77% | 11/11 |
| responseHeadersCase | 360.333 | 249.450 | +30.77% | 10/11 |
| scalar-64-ascii | 505.033 | 349.567 | +30.78% | 10/11 |
| stackCurrent1 | 55.984 | 38.717 | +30.84% | 11/11 |
| createRoot | 2,764.133 | 1,911.350 | +30.85% | 10/11 |
| responseNewStatus | 334.000 | 230.883 | +30.87% | 11/11 |
| stackCurrent2 | 56.350 | 38.917 | +30.94% | 10/11 |
| networkTrusted | 106.317 | 73.300 | +31.06% | 11/11 |
| stackAliasedEntry | 59.266 | 40.784 | +31.19% | 10/11 |
| inheritedSessionDeferred | 61.550 | 42.317 | +31.25% | 11/11 |
| inheritedParent | 56.283 | 38.650 | +31.33% | 11/11 |
| limit blocked 16 | 2,928.100 | 2,008.400 | +31.41% | 11/11 |
| stackCurrent32 | 56.367 | 38.650 | +31.43% | 10/11 |
| inheritedSessionGet | 58.233 | 39.650 | +31.91% | 11/11 |
| stackCurrent0 | 51.233 | 34.817 | +32.04% | 11/11 |
| stackParent2 | 56.884 | 38.633 | +32.08% | 10/11 |
| xmlHttpEmpty | 141.850 | 96.050 | +32.29% | 11/11 |
| duplicateFile | 1,891.867 | 1,273.316 | +32.70% | 11/11 |
| limit reset 4 | 164.533 | 110.700 | +32.72% | 11/11 |
| headerOne | 178.650 | 120.183 | +32.73% | 11/11 |
| responseSharedAge | 117.850 | 79.267 | +32.74% | 11/11 |
| stackParent0 | 51.550 | 34.633 | +32.82% | 11/11 |
| previousOther | 183.450 | 123.200 | +32.84% | 11/11 |
| previousNullCookie | 184.650 | 123.766 | +32.97% | 11/11 |
| limit blocked 64 | 11,545.883 | 7,730.916 | +33.04% | 10/11 |
| virtual 8 | 922.683 | 616.500 | +33.18% | 11/11 |
| fieldLong | 420.600 | 280.767 | +33.25% | 11/11 |
| stackLifecycle | 290.266 | 192.900 | +33.54% | 11/11 |
| previousMatch | 185.767 | 123.400 | +33.57% | 10/11 |
| bodyNewRequest | 1,832.467 | 1,213.550 | +33.78% | 11/11 |
| factoryDeferred | 85.834 | 56.817 | +33.81% | 11/11 |
| sessionDeferred | 57.967 | 38.334 | +33.87% | 11/11 |
| sessionGet | 58.384 | 38.600 | +33.89% | 11/11 |
| object-64-mixed | 282.384 | 186.517 | +33.95% | 11/11 |
| matchEarly | 141.267 | 93.183 | +34.04% | 9/11 |
| responseHeadersSend | 383.883 | 253.016 | +34.09% | 10/11 |
| methodCacheable | 62.967 | 41.400 | +34.25% | 11/11 |
| referencedSessionGet | 58.817 | 38.583 | +34.40% | 11/11 |
| scalar-256-latin | 593.000 | 388.767 | +34.44% | 11/11 |
| object-16-escaped | 279.383 | 182.850 | +34.55% | 10/11 |
| scalar-256-mixed | 618.433 | 404.534 | +34.59% | 11/11 |
| fieldContains | 120.350 | 78.600 | +34.69% | 10/11 |
| previousNoCookie | 86.484 | 56.434 | +34.75% | 11/11 |
| methodSafe | 63.000 | 40.950 | +35.00% | 11/11 |
| readerInheritedCacheable | 64.066 | 41.617 | +35.04% | 11/11 |
| responseMutable | 68.950 | 44.766 | +35.07% | 11/11 |
| newPlainPath | 1,986.683 | 1,287.584 | +35.19% | 10/11 |
| fieldLower | 106.134 | 68.683 | +35.29% | 11/11 |
| namedSessionInitialized | 64.466 | 41.716 | +35.29% | 11/11 |
| xmlHttpHeader | 148.484 | 95.983 | +35.36% | 11/11 |
| routeReset | 105.467 | 68.067 | +35.46% | 11/11 |
| globalsFiles | 2,249.633 | 1,451.667 | +35.47% | 11/11 |
| queryEmpty | 100.700 | 64.850 | +35.60% | 11/11 |
| override list last invalid | 351.533 | 226.183 | +35.66% | 11/11 |
| fieldNumeric | 105.800 | 68.066 | +35.67% | 11/11 |
| stackCreate | 221.150 | 142.133 | +35.73% | 11/11 |
| virtual 16 | 1,887.717 | 1,210.700 | +35.86% | 11/11 |
| virtual 24 | 2,825.383 | 1,808.467 | +35.99% | 11/11 |
| matchMiss | 142.616 | 91.283 | +35.99% | 9/11 |
| sessionInitialized | 60.133 | 38.366 | +36.20% | 11/11 |
| referencedSessionPresent | 60.250 | 38.350 | +36.35% | 11/11 |
| serverEmpty | 80.316 | 51.083 | +36.40% | 11/11 |
| policyImmutable | 73.966 | 46.983 | +36.48% | 11/11 |
| jsonImmutable | 74.733 | 47.467 | +36.48% | 11/11 |
| virtual 32 | 3,833.817 | 2,432.950 | +36.54% | 11/11 |
| policyLastModified | 1,464.983 | 929.400 | +36.56% | 11/11 |
| methodFirstPredicate | 175.150 | 111.050 | +36.60% | 11/11 |
| fieldEmpty | 113.967 | 72.066 | +36.77% | 11/11 |
| fieldAbsent | 97.950 | 61.900 | +36.80% | 11/11 |
| policyGetDate | 1,469.450 | 927.817 | +36.86% | 11/11 |
| path | 149.134 | 94.067 | +36.92% | 11/11 |
| suffixOther | 59.183 | 37.300 | +36.98% | 11/11 |
| virtual 48 | 5,747.533 | 3,605.350 | +37.27% | 11/11 |
| limit reset 16 | 402.717 | 251.533 | +37.54% | 11/11 |
| fieldStrict | 119.900 | 74.650 | +37.74% | 11/11 |
| target empty | 159.284 | 99.150 | +37.75% | 11/11 |
| matchRoute | 152.450 | 94.833 | +37.79% | 11/11 |
| virtual 64 | 7,984.800 | 4,957.583 | +37.91% | 11/11 |
| replyList | 137.300 | 84.950 | +38.13% | 11/11 |
| fieldPresent | 108.833 | 67.233 | +38.22% | 10/11 |
| methodUncacheable | 62.983 | 38.833 | +38.34% | 11/11 |
| renderHeader | 369.100 | 226.883 | +38.53% | 11/11 |
| routeFormatAbsent | 82.783 | 50.850 | +38.57% | 11/11 |
| object-16-mixed | 253.817 | 155.850 | +38.60% | 11/11 |
| fieldNull | 115.400 | 70.683 | +38.75% | 11/11 |
| bodyNoPayload | 183.367 | 111.983 | +38.93% | 10/11 |
| fieldGet | 118.783 | 72.467 | +38.99% | 11/11 |
| one attribute | 153.017 | 93.350 | +38.99% | 11/11 |
| uriCheck_many | 6,153.183 | 3,749.117 | +39.07% | 11/11 |
| methodNonIdempotent | 64.400 | 39.067 | +39.34% | 11/11 |
| methodUnsafe | 64.517 | 39.084 | +39.42% | 11/11 |
| object-16-latin | 250.600 | 151.584 | +39.51% | 11/11 |
| fieldBinary | 113.800 | 68.717 | +39.62% | 11/11 |
| statusUnknown | 106.316 | 64.167 | +39.65% | 11/11 |
| fieldDefault | 109.133 | 65.817 | +39.69% | 11/11 |
| bodyStreamJson | 324.567 | 194.984 | +39.92% | 11/11 |
| methodReal | 88.166 | 52.766 | +40.15% | 11/11 |
| readerInheritedIdempotent | 69.683 | 41.616 | +40.28% | 11/11 |
| renderNewBody | 3,646.400 | 2,168.000 | +40.54% | 11/11 |
| policyNoVary | 145.183 | 86.266 | +40.58% | 10/11 |
| statusNamed | 108.967 | 64.367 | +40.93% | 11/11 |
| limit reset 64 | 1,349.300 | 789.734 | +41.47% | 11/11 |
| bodyStreamPayload | 433.567 | 253.200 | +41.60% | 10/11 |
| object-16-ascii | 257.566 | 150.350 | +41.63% | 11/11 |
| matchNumeric | 149.650 | 87.350 | +41.63% | 11/11 |
| stackAlternating | 168.567 | 97.867 | +41.94% | 10/11 |
| statusBinary | 105.617 | 60.866 | +42.37% | 10/11 |
| scalar-256-escaped | 1,115.200 | 641.783 | +42.45% | 11/11 |
| responseMaxAge | 146.217 | 84.050 | +42.52% | 11/11 |
| methodExact | 74.683 | 42.900 | +42.56% | 11/11 |
| networkMissingProtocol | 140.300 | 80.350 | +42.73% | 11/11 |
| object-64-escaped | 421.950 | 241.300 | +42.81% | 11/11 |
| requestServer | 2,145.700 | 1,226.116 | +42.86% | 11/11 |
| check | 3,787.717 | 2,146.850 | +43.32% | 11/11 |
| bodyArray | 242.366 | 137.334 | +43.34% | 11/11 |
| bodyNested | 563.034 | 317.483 | +43.61% | 11/11 |
| uriCheck_middle | 3,380.050 | 1,905.033 | +43.64% | 11/11 |
| responseNoRevalidation | 93.783 | 52.734 | +43.77% | 11/11 |
| networkProtocol | 157.217 | 87.850 | +44.12% | 11/11 |
| header render quoted | 345.200 | 191.833 | +44.43% | 11/11 |
| routeEmptyDefault | 82.333 | 45.734 | +44.45% | 11/11 |
| responseProxyRevalidate | 97.683 | 54.250 | +44.46% | 11/11 |
| uriCheck_last | 3,410.700 | 1,886.500 | +44.69% | 11/11 |
| jsonProxyRevalidate | 98.117 | 54.266 | +44.69% | 11/11 |
| networkLocal | 131.700 | 72.667 | +44.82% | 11/11 |
| routeFormatNull | 81.367 | 44.866 | +44.86% | 11/11 |
| bodyPayload | 354.584 | 194.616 | +45.11% | 11/11 |
| bodyNestedPayload | 672.684 | 368.934 | +45.15% | 11/11 |
| responseCustom | 100.366 | 54.717 | +45.48% | 11/11 |
| statusEmpty | 100.550 | 54.767 | +45.53% | 10/11 |
| readerPredicates | 190.517 | 103.717 | +45.56% | 11/11 |
| bodyCollectionPayload | 27,304.700 | 14,791.184 | +45.83% | 11/11 |
| readerInheritedExact | 84.550 | 45.800 | +45.83% | 11/11 |
| uriCheck_encoded | 3,322.283 | 1,792.550 | +46.04% | 11/11 |
| policySetEtag | 976.266 | 523.233 | +46.40% | 11/11 |
| networkMissingIp | 159.200 | 85.066 | +46.57% | 11/11 |
| policySetNotModified | 1,810.650 | 967.016 | +46.59% | 11/11 |
| methodFold | 84.217 | 44.933 | +46.65% | 11/11 |
| bodyCollection | 27,265.850 | 14,489.984 | +46.86% | 11/11 |
| matchAlternate | 299.533 | 159.167 | +46.86% | 11/11 |
| uriCheck_first | 3,101.000 | 1,628.983 | +47.47% | 10/11 |
| long-toArray | 1,225.416 | 642.866 | +47.54% | 11/11 |
| policyHasVary | 180.983 | 94.483 | +47.79% | 11/11 |
| noCachePragma | 165.200 | 85.867 | +48.02% | 11/11 |
| methodBinary | 84.333 | 43.817 | +48.04% | 11/11 |
| policyEtag | 180.016 | 93.250 | +48.20% | 11/11 |
| sessionAlternating | 119.083 | 61.633 | +48.24% | 10/11 |
| long-getPayload | 1,262.800 | 652.000 | +48.37% | 11/11 |
| uriNewSigner | 3,198.316 | 1,651.066 | +48.38% | 11/11 |
| formatReset | 65.416 | 33.750 | +48.41% | 11/11 |
| suffixAbsent | 78.333 | 40.267 | +48.60% | 11/11 |
| readerNamedPredicate | 87.650 | 44.967 | +48.70% | 11/11 |
| formatResetChild | 65.683 | 33.500 | +49.00% | 11/11 |
| networkHttps | 193.416 | 98.200 | +49.23% | 11/11 |
| policySessionCookie | 956.366 | 483.717 | +49.42% | 11/11 |
| responseStatus | 107.650 | 54.417 | +49.45% | 10/11 |
| methodForbidden | 290.067 | 146.583 | +49.47% | 11/11 |
| replyContains | 154.367 | 77.983 | +49.48% | 11/11 |
| object-64-latin | 288.900 | 145.733 | +49.56% | 11/11 |
| suffixJson | 108.767 | 54.684 | +49.72% | 11/11 |
| networkOff | 174.067 | 86.950 | +50.05% | 11/11 |
| policyVary | 386.917 | 193.266 | +50.05% | 11/11 |
| inputNull | 86.483 | 43.117 | +50.14% | 11/11 |
| methodDifferent | 80.100 | 39.834 | +50.27% | 11/11 |
| networkSecure | 174.566 | 86.516 | +50.44% | 11/11 |
| uriExactDeadline | 3,017.634 | 1,493.850 | +50.50% | 11/11 |
| methodPost | 263.966 | 130.350 | +50.62% | 11/11 |
| serverBasic | 755.050 | 368.700 | +51.17% | 11/11 |
| inputDefault | 92.783 | 45.300 | +51.18% | 11/11 |
| createMany | 8,859.384 | 4,314.666 | +51.30% | 11/11 |
| networkClients | 200.100 | 97.034 | +51.51% | 11/11 |
| scalar-256-ascii | 759.450 | 367.200 | +51.65% | 11/11 |
| matchPair | 247.916 | 119.600 | +51.76% | 11/11 |
| map 1 | 130.200 | 62.766 | +51.79% | 11/11 |
| responseHeadersEtag | 1,296.400 | 623.733 | +51.89% | 11/11 |
| methodOverride | 364.666 | 175.384 | +51.91% | 11/11 |
| matchLate | 243.350 | 116.934 | +51.95% | 11/11 |
| newScriptBase | 3,579.783 | 1,718.017 | +52.01% | 11/11 |
| methodDispatch | 645.350 | 308.600 | +52.18% | 11/11 |
| responseHeadersDate | 932.583 | 444.817 | +52.30% | 11/11 |
| scalar-1024-latin | 1,108.883 | 526.000 | +52.56% | 11/11 |
| sessionAlternatingPresence | 126.583 | 59.600 | +52.92% | 10/11 |
| responseNewFields | 1,743.600 | 819.584 | +52.99% | 11/11 |
| newPlainUri | 4,622.400 | 2,163.250 | +53.20% | 10/11 |
| renderListCookie | 812.850 | 380.300 | +53.21% | 11/11 |
| replyGet | 156.034 | 73.000 | +53.22% | 11/11 |
| inputLeadingZero | 93.716 | 43.800 | +53.26% | 11/11 |
| inputNumeric | 93.050 | 43.400 | +53.36% | 11/11 |
| matchSequence | 757.400 | 352.500 | +53.46% | 10/11 |
| networkHttp | 196.350 | 91.367 | +53.47% | 11/11 |
| object-256-mixed | 439.167 | 204.250 | +53.49% | 10/11 |
| newScheme | 2,734.133 | 1,271.067 | +53.51% | 11/11 |
| newProxyScheme | 2,064.600 | 957.050 | +53.64% | 11/11 |
| inputValue | 92.484 | 42.600 | +53.94% | 11/11 |
| object-256-escaped | 942.150 | 433.400 | +54.00% | 11/11 |
| inputBinary | 91.017 | 41.700 | +54.18% | 11/11 |
| responseHeadersExplicit | 2,258.150 | 1,030.534 | +54.36% | 11/11 |
| statusWrite | 93.766 | 42.633 | +54.53% | 11/11 |
| statusWriteJson | 93.866 | 42.667 | +54.55% | 11/11 |
| statusWriteStream | 94.000 | 42.633 | +54.65% | 11/11 |
| statusWriteRedirect | 93.717 | 42.466 | +54.69% | 11/11 |
| statusWriteChild | 93.983 | 42.583 | +54.69% | 11/11 |
| replyDefault | 145.950 | 65.934 | +54.82% | 11/11 |
| replyAlternate | 327.184 | 147.667 | +54.87% | 11/11 |
| matchMixed | 343.317 | 154.367 | +55.04% | 10/11 |
| object-256-latin | 421.217 | 188.600 | +55.22% | 11/11 |
| scalar-1024-escaped | 3,238.700 | 1,445.767 | +55.36% | 11/11 |
| scalar-1024-mixed | 1,223.967 | 543.500 | +55.60% | 10/11 |
| renderHeaders | 830.950 | 368.267 | +55.68% | 11/11 |
| noCacheEmpty | 157.583 | 69.767 | +55.73% | 11/11 |
| responseHeadersFields | 1,369.783 | 606.067 | +55.75% | 11/11 |
| preferredNewAccept | 1,920.000 | 847.750 | +55.85% | 11/11 |
| policyAge | 193.800 | 85.283 | +55.99% | 11/11 |
| policySetMaxAge | 1,833.617 | 804.566 | +56.12% | 11/11 |
| headerInitial | 610.050 | 267.067 | +56.22% | 11/11 |
| uriSign_many | 7,027.100 | 3,064.450 | +56.39% | 11/11 |
| renderNewRepeated | 1,063.450 | 462.684 | +56.49% | 11/11 |
| inputCast | 132.250 | 57.300 | +56.67% | 11/11 |
| newScriptPath | 3,481.200 | 1,507.550 | +56.69% | 11/11 |
| object-64-ascii | 327.183 | 141.466 | +56.76% | 11/11 |
| policyRemoveImmutable | 1,666.484 | 716.767 | +56.99% | 11/11 |
| globalsHeaders | 6,994.450 | 2,998.800 | +57.13% | 11/11 |
| sessionNested | 122.283 | 52.133 | +57.37% | 11/11 |
| sessionDeep | 122.267 | 52.083 | +57.40% | 11/11 |
| matchMalformed | 925.767 | 393.017 | +57.55% | 11/11 |
| networkClient | 199.700 | 84.767 | +57.55% | 11/11 |
| sessionMain | 122.867 | 52.100 | +57.60% | 11/11 |
| languageNewEmpty | 2,088.383 | 885.217 | +57.61% | 11/11 |
| expression context | 946.483 | 400.100 | +57.73% | 11/11 |
| responseHeadersRender | 1,076.400 | 454.850 | +57.74% | 11/11 |
| preferredEmptyDefault | 132.250 | 55.717 | +57.87% | 11/11 |
| object-1024-escaped | 3,076.250 | 1,279.567 | +58.40% | 10/11 |
| policySetPublic | 1,812.834 | 748.166 | +58.73% | 11/11 |
| matchExpressions | 1,848.500 | 751.200 | +59.36% | 11/11 |
| matchPlain | 923.184 | 373.516 | +59.54% | 11/11 |
| serverHeaders | 524.284 | 212.084 | +59.55% | 11/11 |
| statusChanging | 180.417 | 72.900 | +59.59% | 11/11 |
| serverMany | 2,256.167 | 908.100 | +59.75% | 11/11 |
| formatContentProblem | 629.950 | 251.467 | +60.08% | 11/11 |
| matchEncoded | 927.517 | 369.784 | +60.13% | 11/11 |
| matchBinary | 930.900 | 369.867 | +60.27% | 11/11 |
| statusWriteAlternating | 505.717 | 200.634 | +60.33% | 11/11 |
| replyPresent | 171.550 | 67.916 | +60.41% | 11/11 |
| policyNewConditional | 3,679.766 | 1,456.800 | +60.41% | 11/11 |
| object-8192-escaped | 22,922.700 | 9,073.534 | +60.42% | 11/11 |
| suffixParams | 141.600 | 56.033 | +60.43% | 11/11 |
| renderRepeated | 793.016 | 312.917 | +60.54% | 11/11 |
| policyConditionalHit | 2,413.300 | 949.100 | +60.67% | 11/11 |
| object-3968-escaped | 11,221.133 | 4,406.367 | +60.73% | 11/11 |
| scalar-8192-escaped | 22,888.200 | 8,927.984 | +60.99% | 11/11 |
| preferredMissing | 130.784 | 50.150 | +61.65% | 11/11 |
| rotated | 5,876.883 | 2,243.633 | +61.82% | 11/11 |
| formatContentMissing | 609.783 | 232.733 | +61.83% | 11/11 |
| scalar-3968-escaped | 11,635.367 | 4,439.583 | +61.84% | 11/11 |
| responseCookieHeaders | 1,893.800 | 719.184 | +62.02% | 11/11 |
| policyValidator | 198.933 | 75.467 | +62.06% | 11/11 |
| replyMissing | 166.866 | 63.267 | +62.09% | 11/11 |
| newScriptUri | 6,395.033 | 2,412.767 | +62.27% | 11/11 |
| policyDefaultHtml | 3,810.083 | 1,430.083 | +62.47% | 11/11 |
| policyDefaultJson | 4,344.166 | 1,613.683 | +62.85% | 11/11 |
| statusRedirectOther | 194.716 | 72.100 | +62.97% | 11/11 |
| responseNewJson | 3,490.167 | 1,289.050 | +63.07% | 11/11 |
| object-1024-latin | 954.550 | 351.567 | +63.17% | 11/11 |
| inputString | 118.800 | 43.083 | +63.73% | 11/11 |
| override list empty | 94.767 | 34.350 | +63.75% | 11/11 |
| override list default | 94.733 | 33.984 | +64.13% | 11/11 |
| target varying age | 3,970.217 | 1,416.467 | +64.32% | 11/11 |
| statusRedirectTarget | 186.400 | 66.500 | +64.32% | 11/11 |
| object-1024-mixed | 1,047.017 | 372.567 | +64.42% | 11/11 |
| override list sparse | 148.366 | 52.584 | +64.56% | 11/11 |
| policyNewPrivate | 3,746.666 | 1,326.383 | +64.60% | 11/11 |
| responseLocation | 186.367 | 65.950 | +64.61% | 11/11 |
| policyConditionalMiss | 945.767 | 334.383 | +64.64% | 11/11 |
| renderNestedCookie | 804.850 | 283.150 | +64.82% | 11/11 |
| host | 566.683 | 197.266 | +65.19% | 11/11 |
| uriForScript | 1,435.383 | 495.383 | +65.49% | 11/11 |
| renderBinary | 506.200 | 174.566 | +65.51% | 11/11 |
| formatExchange | 1,038.417 | 353.567 | +65.95% | 11/11 |
| formatJsonApi | 495.434 | 168.550 | +65.98% | 11/11 |
| renderEmpty | 499.150 | 169.450 | +66.05% | 11/11 |
| map 2 | 259.300 | 88.016 | +66.06% | 11/11 |
| scalar-3968-latin | 3,131.667 | 1,054.250 | +66.34% | 11/11 |
| formatNull | 447.233 | 150.084 | +66.44% | 11/11 |
| responseNewRender | 2,878.250 | 962.300 | +66.57% | 11/11 |
| object-3968-latin | 3,075.366 | 1,025.233 | +66.66% | 11/11 |
| newProxyClient | 3,037.117 | 1,006.684 | +66.85% | 11/11 |
| formatJson | 505.216 | 167.134 | +66.92% | 11/11 |
| wrong version | 5,720.150 | 1,889.616 | +66.97% | 11/11 |
| preferredFreshAccept | 4,110.717 | 1,356.333 | +67.00% | 11/11 |
| uriSign_middle | 3,176.383 | 1,044.466 | +67.12% | 10/11 |
| headerMany | 4,365.550 | 1,433.600 | +67.16% | 11/11 |
| formatLastAlias | 509.750 | 167.133 | +67.21% | 11/11 |
| safeNew | 5,982.750 | 1,950.500 | +67.40% | 11/11 |
| object-8192-latin | 6,038.733 | 1,953.034 | +67.66% | 11/11 |
| policyPublic | 278.683 | 90.067 | +67.68% | 11/11 |
| uriSign_encoded | 3,013.667 | 972.650 | +67.73% | 11/11 |
| target set | 3,695.833 | 1,187.767 | +67.86% | 11/11 |
| uriSign_last | 3,287.067 | 1,027.416 | +68.74% | 11/11 |
| uriPlain | 1,917.400 | 597.683 | +68.83% | 11/11 |
| policyTtl | 319.184 | 99.384 | +68.86% | 11/11 |
| sibling | 2,065.483 | 641.350 | +68.95% | 11/11 |
| responsePrepareJson | 4,990.216 | 1,548.483 | +68.97% | 11/11 |
| policyExpired | 318.983 | 97.967 | +69.29% | 11/11 |
| fallback-toArray | 2,124.083 | 650.617 | +69.37% | 11/11 |
| responseCookie | 482.717 | 146.517 | +69.65% | 11/11 |
| scalar-8192-latin | 5,990.050 | 1,811.667 | +69.76% | 11/11 |
| object-3968-mixed | 3,455.017 | 1,039.833 | +69.90% | 11/11 |
| target pair | 15,919.533 | 4,781.033 | +69.97% | 11/11 |
| target remove | 7,953.934 | 2,374.050 | +70.15% | 11/11 |
| relative | 461.966 | 137.250 | +70.29% | 11/11 |
| networkMissingPort | 318.834 | 93.500 | +70.67% | 11/11 |
| scalar-3968-mixed | 3,652.967 | 1,069.133 | +70.73% | 11/11 |
| object-8192-mixed | 6,816.450 | 1,983.800 | +70.90% | 11/11 |
| uriScript | 2,640.266 | 766.900 | +70.95% | 11/11 |
| sign | 3,549.900 | 1,030.700 | +70.97% | 11/11 |
| formatContentJson | 901.934 | 261.500 | +71.01% | 11/11 |
| relativeParent | 386.367 | 111.950 | +71.02% | 11/11 |
| networkIpv6 | 371.983 | 107.650 | +71.06% | 11/11 |
| fallback-getPayload | 2,158.517 | 622.966 | +71.14% | 10/11 |
| formatUnknown | 550.683 | 158.084 | +71.29% | 11/11 |
| override list one | 124.450 | 35.684 | +71.33% | 11/11 |
| object-256-ascii | 585.417 | 167.500 | +71.39% | 11/11 |
| networkCustomPort | 365.866 | 104.633 | +71.40% | 11/11 |
| policyFresh | 331.667 | 94.650 | +71.46% | 11/11 |
| policyNewShared | 3,700.916 | 1,053.666 | +71.53% | 11/11 |
| proxyClient | 847.267 | 239.633 | +71.72% | 11/11 |
| proxyClients | 818.917 | 231.484 | +71.73% | 11/11 |
| relativeOutside | 397.634 | 112.033 | +71.83% | 11/11 |
| uriSign_first | 2,765.433 | 775.733 | +71.95% | 11/11 |
| responsePrepare | 4,379.300 | 1,226.917 | +71.98% | 11/11 |
| proxyScheme | 818.733 | 229.334 | +71.99% | 11/11 |
| uriLegacyRotation | 4,450.850 | 1,225.717 | +72.46% | 11/11 |
| formatSubtype | 665.650 | 182.267 | +72.62% | 11/11 |
| proxySecure | 809.567 | 220.450 | +72.77% | 11/11 |
| formatUnknownSuffix | 694.367 | 186.250 | +73.18% | 11/11 |
| policyNoTtl | 290.133 | 77.516 | +73.28% | 11/11 |
| formatBinary | 667.450 | 178.133 | +73.31% | 11/11 |
| responseNoAge | 269.300 | 71.850 | +73.32% | 11/11 |
| proxyTrusted | 378.950 | 101.100 | +73.32% | 11/11 |
| uriInvalidSignature | 4,331.817 | 1,151.783 | +73.41% | 11/11 |
| renderEmptyCookie | 735.833 | 194.500 | +73.57% | 11/11 |
| uriPort | 2,992.766 | 790.983 | +73.57% | 11/11 |
| scalar-8192-mixed | 6,966.083 | 1,829.816 | +73.73% | 11/11 |
| proxyPort | 865.567 | 227.066 | +73.77% | 11/11 |
| map 4 | 501.850 | 131.167 | +73.86% | 11/11 |
| proxyHost | 1,042.183 | 271.784 | +73.92% | 11/11 |
| policyNewJson | 7,617.917 | 1,984.617 | +73.95% | 11/11 |
| policySetPrivate | 2,964.567 | 771.250 | +73.98% | 11/11 |
| networkServerPort | 392.167 | 101.184 | +74.20% | 11/11 |
| uriEscaped | 3,471.467 | 892.000 | +74.30% | 11/11 |
| relativeColon | 442.583 | 112.916 | +74.49% | 11/11 |
| newProxyHeader | 7,262.834 | 1,850.966 | +74.51% | 11/11 |
| uriForPath | 1,799.817 | 453.083 | +74.83% | 11/11 |
| responseCookieRender | 2,044.500 | 510.883 | +75.01% | 11/11 |
| policySetSharedMaxAge | 3,219.734 | 797.633 | +75.23% | 11/11 |
| networkIpv6Host | 1,050.217 | 256.584 | +75.57% | 11/11 |
| policyNoFresh | 314.967 | 76.700 | +75.65% | 11/11 |
| scalar-1024-ascii | 1,807.666 | 436.717 | +75.84% | 11/11 |
| override list reference | 163.600 | 39.433 | +75.90% | 11/11 |
| renderScalarCookies | 839.417 | 202.167 | +75.92% | 11/11 |
| newProxyOrigin | 6,090.966 | 1,458.100 | +76.06% | 11/11 |
| networkSpoof | 1,648.683 | 393.216 | +76.15% | 11/11 |
| formatExact | 778.567 | 180.800 | +76.78% | 11/11 |
| formatCanonical | 793.800 | 181.733 | +77.11% | 10/11 |
| override list three | 176.150 | 39.733 | +77.44% | 11/11 |
| networkPort | 533.367 | 119.900 | +77.52% | 11/11 |
| renderBody | 1,230.400 | 275.784 | +77.59% | 11/11 |
| policyNoValidator | 348.200 | 77.783 | +77.66% | 11/11 |
| formatSuffix | 856.017 | 190.834 | +77.71% | 11/11 |
| fragment | 2,138.884 | 471.400 | +77.96% | 11/11 |
| newUntrusted | 3,823.067 | 830.484 | +78.28% | 11/11 |
| override list binary | 197.200 | 42.800 | +78.30% | 11/11 |
| languageNewIana | 5,749.500 | 1,244.500 | +78.35% | 11/11 |
| renderNewSorted | 10,345.300 | 2,214.533 | +78.59% | 11/11 |
| map 8 | 978.550 | 208.500 | +78.69% | 11/11 |
| querySingle | 720.600 | 152.617 | +78.82% | 11/11 |
| renderMixedCookies | 1,079.600 | 226.217 | +79.05% | 11/11 |
| responseRender | 1,223.517 | 253.367 | +79.29% | 11/11 |
| responseRenderJson | 1,222.116 | 251.983 | +79.38% | 11/11 |
| policySetOptions | 4,556.817 | 937.900 | +79.42% | 11/11 |
| relativePeer | 386.367 | 79.016 | +79.55% | 11/11 |
| networkCustomHost | 1,070.616 | 216.067 | +79.82% | 11/11 |
| target quoted | 2,268.034 | 456.184 | +79.89% | 11/11 |
| policyNoValidatorMatch | 675.734 | 133.083 | +80.31% | 11/11 |
| preferredUnknown | 703.166 | 136.117 | +80.64% | 11/11 |
| map 16 | 2,029.100 | 391.550 | +80.70% | 11/11 |
| map 32 | 4,070.000 | 779.500 | +80.85% | 11/11 |
| map 24 | 3,016.900 | 573.333 | +81.00% | 11/11 |
| queryFlag | 522.700 | 98.484 | +81.16% | 11/11 |
| proxyHttpHost | 2,817.734 | 529.166 | +81.22% | 11/11 |
| map 48 | 6,091.417 | 1,137.383 | +81.33% | 11/11 |
| header split | 2,552.367 | 461.933 | +81.90% | 11/11 |
| map 64 | 8,610.217 | 1,556.133 | +81.93% | 11/11 |
| 32 attributes | 3,032.784 | 545.500 | +82.01% | 11/11 |
| target alternate | 2,980.200 | 535.617 | +82.03% | 11/11 |
| languageNewDuplicate | 7,341.550 | 1,300.350 | +82.29% | 11/11 |
| override list scalar | 244.716 | 43.100 | +82.39% | 11/11 |
| languageNewList | 12,719.333 | 2,239.016 | +82.40% | 11/11 |
| target multiple | 2,948.183 | 518.950 | +82.40% | 11/11 |
| target get | 2,929.284 | 514.417 | +82.44% | 11/11 |
| target all | 2,907.516 | 502.433 | +82.72% | 11/11 |
| target has | 2,940.117 | 504.250 | +82.85% | 11/11 |
| queryList | 1,638.833 | 280.350 | +82.89% | 11/11 |
| acceptCharsets | 5,052.050 | 828.433 | +83.60% | 11/11 |
| absolute | 1,801.384 | 292.300 | +83.77% | 11/11 |
| preferredParseAccept | 8,361.284 | 1,352.384 | +83.83% | 11/11 |
| queryNormalize | 1,079.750 | 173.083 | +83.97% | 11/11 |
| object-1024-ascii | 1,648.600 | 263.850 | +84.00% | 11/11 |
| override list many | 1,179.350 | 186.667 | +84.17% | 11/11 |
| renderSorted | 6,717.350 | 1,062.000 | +84.19% | 11/11 |
| querySorted | 1,091.683 | 172.300 | +84.22% | 11/11 |
| languageDefault | 969.783 | 145.717 | +84.97% | 11/11 |
| proxyForwarded | 3,844.000 | 577.000 | +84.99% | 11/11 |
| languageNewScript | 9,184.384 | 1,376.016 | +85.02% | 11/11 |
| proxyOrigin | 3,678.234 | 528.083 | +85.64% | 11/11 |
| languageNewChoice | 16,526.033 | 2,356.317 | +85.74% | 11/11 |
| readerFirstAccess | 20,479.100 | 2,704.550 | +86.79% | 11/11 |
| acceptValues | 7,141.666 | 922.167 | +87.09% | 11/11 |
| networkOrigin | 1,414.084 | 181.950 | +87.13% | 11/11 |
| scalar-3968-ascii | 5,767.717 | 709.800 | +87.69% | 11/11 |
| acceptEncodings | 7,227.000 | 887.850 | +87.71% | 11/11 |
| networkHttpHost | 1,203.683 | 145.734 | +87.89% | 11/11 |
| proxyUntrusted | 3,459.666 | 417.200 | +87.94% | 11/11 |
| object-3968-ascii | 5,699.133 | 680.600 | +88.06% | 11/11 |
| queryRepeat | 1,299.534 | 149.016 | +88.53% | 11/11 |
| acceptWildcard | 8,254.100 | 929.016 | +88.74% | 11/11 |
| object-8192-ascii | 11,511.266 | 1,259.000 | +89.06% | 11/11 |
| newForwarded | 17,924.650 | 1,807.950 | +89.91% | 11/11 |
| scalar-8192-ascii | 11,399.017 | 1,103.933 | +90.32% | 11/11 |
| languageScript | 3,651.600 | 199.867 | +94.53% | 11/11 |
| languageScriptRegion | 3,245.583 | 170.684 | +94.74% | 11/11 |
| languageMatch | 3,568.150 | 182.267 | +94.89% | 11/11 |
| languageRegion | 3,660.800 | 182.900 | +95.00% | 11/11 |
| languageParent | 3,899.783 | 189.050 | +95.15% | 11/11 |
| languageFallback | 3,965.467 | 187.833 | +95.26% | 11/11 |

</details>

### routing

Routing · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/routing.json)

<details>
<summary>All 1102 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| capture empty | 42.650 | 43.384 | -1.72% | 2/11 |
| route chain 0 | 52.500 | 52.100 | +0.76% | 6/11 |
| capture replace | 83.034 | 82.000 | +1.24% | 9/11 |
| absent chain 0 | 42.316 | 41.433 | +2.09% | 10/11 |
| scheme check http | 36.655 | 35.272 | +3.77% | 11/11 |
| match page | 1,018.133 | 977.450 | +4.00% | 11/11 |
| host inline | 743.233 | 713.283 | +4.03% | 10/11 |
| host trace host static 0 | 1,294.500 | 1,240.650 | +4.16% | 10/11 |
| scheme check hit | 36.713 | 35.137 | +4.29% | 11/11 |
| match requirements trace host | 1,328.400 | 1,259.283 | +5.20% | 10/11 |
| compile aliases 2 | 875.934 | 822.600 | +6.09% | 10/11 |
| static prefix optional | 1,686.634 | 1,582.066 | +6.20% | 10/11 |
| add defaults empty | 35.400 | 33.166 | +6.31% | 11/11 |
| scheme check empty | 33.448 | 31.337 | +6.31% | 11/11 |
| path inline | 775.117 | 724.566 | +6.52% | 11/11 |
| host match host static 0 | 1,163.284 | 1,087.334 | +6.53% | 11/11 |
| add options empty | 32.934 | 30.767 | +6.58% | 11/11 |
| static prefix variable | 1,681.517 | 1,568.250 | +6.74% | 11/11 |
| static prefix important | 1,669.200 | 1,553.833 | +6.91% | 11/11 |
| compiled pattern required | 1,720.417 | 1,595.150 | +7.28% | 11/11 |
| match requirements regular host | 1,184.034 | 1,096.134 | +7.42% | 10/11 |
| host trace vars static 0 | 1,442.933 | 1,331.333 | +7.73% | 10/11 |
| host trace mixed static 0 | 1,444.567 | 1,332.700 | +7.74% | 10/11 |
| expression trace wide | 2,974.333 | 2,739.683 | +7.89% | 11/11 |
| compiled pattern optional | 1,639.583 | 1,508.767 | +7.98% | 11/11 |
| prefix trace 256 | 66,958.316 | 61,517.526 | +8.13% | 10/11 |
| scheme trace http 0 | 1,399.200 | 1,284.533 | +8.20% | 8/11 |
| prefix trace 1024 | 281,197.750 | 258,114.500 | +8.21% | 11/11 |
| scheme trace wss 0 | 1,399.017 | 1,284.117 | +8.21% | 11/11 |
| scheme check wide | 53.447 | 49.027 | +8.27% | 11/11 |
| static prefix literal | 873.316 | 799.933 | +8.40% | 11/11 |
| compiled pattern important | 1,623.666 | 1,483.166 | +8.65% | 11/11 |
| cycle 2 | 657.200 | 599.867 | +8.72% | 11/11 |
| scheme trace https 0 | 1,402.566 | 1,279.784 | +8.75% | 11/11 |
| prefix trace 64 | 17,602.564 | 16,040.603 | +8.87% | 11/11 |
| text quote boundary | 972.717 | 885.283 | +8.99% | 10/11 |
| host trace host dynamic 0 | 1,452.683 | 1,320.733 | +9.08% | 11/11 |
| require caret | 154.183 | 139.950 | +9.23% | 11/11 |
| expression match wide | 2,798.433 | 2,535.450 | +9.40% | 10/11 |
| capture groups path escaped | 1,924.733 | 1,741.434 | +9.52% | 11/11 |
| capture null | 57.733 | 52.183 | +9.61% | 11/11 |
| host trace mixed dynamic 0 | 1,547.266 | 1,397.583 | +9.67% | 11/11 |
| capture groups path number | 1,893.617 | 1,706.250 | +9.89% | 10/11 |
| host trace vars dynamic 0 | 1,545.867 | 1,392.866 | +9.90% | 10/11 |
| require dollar | 155.133 | 139.600 | +10.01% | 11/11 |
| host trace host static 8 | 6,000.152 | 5,391.094 | +10.15% | 10/11 |
| match requirements trace tenant | 1,561.650 | 1,401.650 | +10.25% | 11/11 |
| default pattern host last | 2,164.366 | 1,941.350 | +10.30% | 11/11 |
| new inline | 1,253.167 | 1,123.567 | +10.34% | 11/11 |
| host match mixed static 0 | 1,308.367 | 1,171.167 | +10.49% | 10/11 |
| host match vars static 0 | 1,307.134 | 1,169.950 | +10.49% | 11/11 |
| replace default integer | 66.817 | 59.650 | +10.73% | 11/11 |
| add options single | 50.434 | 45.000 | +10.77% | 10/11 |
| schemes keys | 169.667 | 151.300 | +10.83% | 10/11 |
| compiled pattern symbols | 895.534 | 797.450 | +10.95% | 11/11 |
| host trace mixed static 8 | 6,128.758 | 5,454.874 | +11.00% | 11/11 |
| static prefix slash | 1,852.417 | 1,645.800 | +11.15% | 11/11 |
| replace option flag | 63.017 | 55.967 | +11.19% | 11/11 |
| schemes list | 141.333 | 125.416 | +11.26% | 11/11 |
| compiled pattern domain | 1,518.733 | 1,347.650 | +11.26% | 9/11 |
| replace option integer | 63.266 | 56.117 | +11.30% | 11/11 |
| host trace vars static 8 | 6,140.191 | 5,445.996 | +11.31% | 10/11 |
| replace option string | 63.116 | 55.934 | +11.38% | 11/11 |
| schemes bytes 33 | 121.067 | 107.267 | +11.40% | 11/11 |
| replace default string | 66.766 | 59.150 | +11.41% | 11/11 |
| host trace host static 32 | 19,972.787 | 17,683.333 | +11.46% | 11/11 |
| replace option mixed | 63.167 | 55.917 | +11.48% | 11/11 |
| methods lower | 142.384 | 125.933 | +11.55% | 10/11 |
| host match host dynamic 0 | 1,315.434 | 1,162.033 | +11.66% | 11/11 |
| host trace host dynamic 8 | 6,490.671 | 5,731.498 | +11.70% | 11/11 |
| replace default flag | 66.783 | 58.966 | +11.70% | 11/11 |
| static prefix dash | 1,906.733 | 1,683.167 | +11.73% | 11/11 |
| replace default mixed | 66.750 | 58.916 | +11.74% | 11/11 |
| default pattern path last | 1,858.084 | 1,639.866 | +11.74% | 10/11 |
| match item | 1,445.967 | 1,274.666 | +11.85% | 11/11 |
| host trace vars dynamic 8 | 6,566.939 | 5,788.960 | +11.85% | 11/11 |
| host trace mixed static 32 | 20,236.120 | 17,830.560 | +11.89% | 11/11 |
| host trace vars static 32 | 20,222.773 | 17,812.773 | +11.92% | 11/11 |
| host trace host dynamic 32 | 21,338.333 | 18,788.880 | +11.95% | 11/11 |
| static prefix dot | 1,916.467 | 1,687.417 | +11.95% | 11/11 |
| static prefix unicode | 1,914.800 | 1,685.734 | +11.96% | 11/11 |
| host trace mixed dynamic 8 | 6,589.051 | 5,794.072 | +12.07% | 11/11 |
| compiled pattern literal | 912.650 | 802.367 | +12.08% | 11/11 |
| compiled pattern bytes | 800.100 | 702.750 | +12.17% | 11/11 |
| methods bytes 33 | 122.784 | 107.800 | +12.20% | 11/11 |
| scheme match http 0 | 1,258.450 | 1,104.233 | +12.25% | 9/11 |
| host trace vars dynamic 32 | 21,558.333 | 18,910.000 | +12.28% | 11/11 |
| capture numbers | 57.267 | 50.167 | +12.40% | 11/11 |
| static prefix adjacent | 1,859.167 | 1,628.300 | +12.42% | 11/11 |
| schemes bytes 64 | 121.650 | 106.533 | +12.43% | 11/11 |
| capture groups path plain | 2,064.783 | 1,807.867 | +12.44% | 11/11 |
| schemes bytes 63 | 126.483 | 110.717 | +12.47% | 11/11 |
| host trace mixed dynamic 32 | 21,690.560 | 18,980.560 | +12.49% | 11/11 |
| match requirements trace host rejections | 5,320.434 | 4,652.983 | +12.55% | 10/11 |
| scheme trace https 1 | 2,494.433 | 2,180.667 | +12.58% | 11/11 |
| prefix trace 8 | 3,404.733 | 2,975.933 | +12.59% | 10/11 |
| capture groups host number | 2,404.167 | 2,100.816 | +12.62% | 11/11 |
| schemes bytes 257 | 126.766 | 110.750 | +12.63% | 11/11 |
| static prefix space | 1,869.617 | 1,633.166 | +12.65% | 11/11 |
| capture groups host escaped | 2,429.833 | 2,122.234 | +12.66% | 11/11 |
| schemes bytes 256 | 126.400 | 110.366 | +12.68% | 10/11 |
| replace option list | 63.083 | 55.066 | +12.71% | 11/11 |
| import overlap 1 | 415.483 | 362.383 | +12.78% | 11/11 |
| text quote short | 1,090.983 | 951.183 | +12.81% | 11/11 |
| schemes bytes 255 | 131.434 | 114.533 | +12.86% | 11/11 |
| import aliases overlap 1 | 403.200 | 351.317 | +12.87% | 11/11 |
| scheme trace http 1 | 2,502.034 | 2,179.834 | +12.88% | 11/11 |
| static prefix binary | 1,909.767 | 1,663.550 | +12.89% | 11/11 |
| methods keys | 165.567 | 144.200 | +12.91% | 10/11 |
| scheme match https 0 | 1,256.633 | 1,093.833 | +12.96% | 11/11 |
| host match mixed dynamic 0 | 1,408.867 | 1,226.017 | +12.98% | 11/11 |
| scheme trace wss 1 | 2,502.500 | 2,177.566 | +12.98% | 11/11 |
| scheme match wss 0 | 1,255.217 | 1,092.066 | +13.00% | 11/11 |
| capture groups path angle | 2,091.417 | 1,818.967 | +13.03% | 11/11 |
| replace default list | 66.900 | 58.183 | +13.03% | 11/11 |
| compiled pattern trailing | 1,870.800 | 1,627.000 | +13.03% | 11/11 |
| methods bytes 63 | 127.500 | 110.850 | +13.06% | 10/11 |
| methods bytes 256 | 127.317 | 110.650 | +13.09% | 11/11 |
| methods bytes 257 | 127.750 | 111.000 | +13.11% | 11/11 |
| methods bytes 64 | 122.666 | 106.550 | +13.14% | 11/11 |
| add defaults single | 53.667 | 46.600 | +13.17% | 11/11 |
| host match vars dynamic 0 | 1,407.300 | 1,219.933 | +13.31% | 11/11 |
| match requirements regular tenant | 1,421.067 | 1,231.634 | +13.33% | 11/11 |
| cycle 4 | 887.533 | 769.000 | +13.36% | 10/11 |
| compiled pattern unicode | 1,972.767 | 1,708.017 | +13.42% | 11/11 |
| import aliases hide 1 | 540.417 | 467.633 | +13.47% | 10/11 |
| methods bytes 255 | 132.550 | 114.650 | +13.50% | 11/11 |
| capture binary | 107.066 | 92.383 | +13.71% | 11/11 |
| require wide | 162.216 | 139.750 | +13.85% | 11/11 |
| host match host static 8 | 4,466.004 | 3,845.516 | +13.89% | 10/11 |
| import aliases disjoint 1 | 400.767 | 344.883 | +13.94% | 10/11 |
| add requirements empty | 35.716 | 30.734 | +13.95% | 11/11 |
| methods mixed | 179.650 | 154.533 | +13.98% | 11/11 |
| schemes mixed | 185.784 | 159.683 | +14.05% | 11/11 |
| schemes bytes 200 | 127.483 | 109.417 | +14.17% | 11/11 |
| trace root | 1,123.600 | 964.334 | +14.17% | 11/11 |
| static prefix default | 1,963.467 | 1,682.767 | +14.30% | 11/11 |
| schemes binary | 134.767 | 115.300 | +14.44% | 11/11 |
| capture groups path named | 2,130.133 | 1,821.633 | +14.48% | 11/11 |
| capture groups host plain | 2,566.300 | 2,193.350 | +14.53% | 11/11 |
| capture host | 115.550 | 98.667 | +14.61% | 11/11 |
| methods empty | 86.066 | 73.450 | +14.66% | 11/11 |
| methods bytes 200 | 128.450 | 109.617 | +14.66% | 11/11 |
| match requirements trace root | 1,132.300 | 965.484 | +14.73% | 11/11 |
| host match mixed static 8 | 4,587.094 | 3,900.119 | +14.98% | 11/11 |
| host match vars static 8 | 4,586.191 | 3,895.155 | +15.07% | 11/11 |
| require both | 164.650 | 139.783 | +15.10% | 11/11 |
| default pattern path adjacent | 2,718.183 | 2,306.750 | +15.14% | 11/11 |
| default pattern host adjacent | 3,065.517 | 2,599.650 | +15.20% | 11/11 |
| expression trace 64 | 1,592.000 | 1,349.184 | +15.25% | 11/11 |
| compiled pattern leading | 2,871.733 | 2,433.200 | +15.27% | 11/11 |
| import disjoint 1 | 415.317 | 351.800 | +15.29% | 10/11 |
| schemes wide | 126.734 | 107.300 | +15.33% | 11/11 |
| emitted path regular utf8 | 1,224.400 | 1,036.133 | +15.38% | 10/11 |
| require binary | 160.950 | 136.200 | +15.38% | 11/11 |
| host match vars dynamic 8 | 4,979.841 | 4,212.394 | +15.41% | 11/11 |
| schemes bytes 1024 | 148.109 | 125.100 | +15.54% | 11/11 |
| host match host dynamic 8 | 4,906.285 | 4,143.502 | +15.55% | 11/11 |
| host match host static 32 | 14,091.107 | 11,897.787 | +15.57% | 11/11 |
| emitted path compiled utf8 | 1,123.200 | 947.833 | +15.61% | 11/11 |
| trace directory | 1,233.834 | 1,040.733 | +15.65% | 10/11 |
| host match vars static 32 | 14,236.667 | 11,999.453 | +15.71% | 11/11 |
| host match mixed dynamic 8 | 5,003.159 | 4,216.606 | +15.72% | 11/11 |
| host match mixed static 32 | 14,273.333 | 12,025.547 | +15.75% | 11/11 |
| methods bytes 1024 | 148.860 | 125.300 | +15.83% | 11/11 |
| methods wide | 127.350 | 107.150 | +15.86% | 11/11 |
| host match host dynamic 32 | 15,449.453 | 12,996.667 | +15.88% | 11/11 |
| compiled pattern alternate | 2,970.467 | 2,497.484 | +15.92% | 11/11 |
| attributes trace static replace | 1,191.316 | 1,000.016 | +16.06% | 10/11 |
| schemes empty | 85.667 | 71.817 | +16.17% | 11/11 |
| iterate 1 | 264.450 | 221.683 | +16.17% | 10/11 |
| cache export flag | 71.200 | 59.667 | +16.20% | 11/11 |
| host trace plain static 0 | 1,179.417 | 988.283 | +16.21% | 11/11 |
| host match vars dynamic 32 | 15,616.107 | 13,082.787 | +16.22% | 10/11 |
| match requirements trace slash | 1,251.666 | 1,048.566 | +16.23% | 11/11 |
| capture groups path quote | 2,159.617 | 1,808.533 | +16.26% | 11/11 |
| compiled pattern both | 3,713.117 | 3,106.984 | +16.32% | 10/11 |
| capture groups host angle | 2,586.234 | 2,163.783 | +16.33% | 11/11 |
| static prefix long | 3,924.000 | 3,282.017 | +16.36% | 10/11 |
| default pattern host literal | 2,449.266 | 2,047.250 | +16.41% | 10/11 |
| host match mixed dynamic 32 | 15,714.440 | 13,122.227 | +16.50% | 11/11 |
| attributes trace static mapping | 1,219.883 | 1,018.600 | +16.50% | 11/11 |
| attributes trace static plain | 1,183.700 | 987.933 | +16.54% | 11/11 |
| match news | 1,784.516 | 1,488.966 | +16.56% | 11/11 |
| attributes trace static canonical | 1,231.684 | 1,025.300 | +16.76% | 10/11 |
| trace file | 1,182.734 | 983.800 | +16.82% | 10/11 |
| expression trace 32 | 1,579.600 | 1,312.083 | +16.94% | 11/11 |
| expression trace 8 | 1,549.500 | 1,286.983 | +16.94% | 11/11 |
| match requirements trace custom | 1,193.417 | 990.716 | +16.98% | 11/11 |
| static prefix lang | 2,971.600 | 2,464.700 | +17.06% | 11/11 |
| import aliases restore 1 | 537.934 | 446.134 | +17.07% | 11/11 |
| matcher entry nested | 255.816 | 212.134 | +17.08% | 11/11 |
| match requirements regular host rejections | 4,601.850 | 3,815.767 | +17.08% | 10/11 |
| replace 1 | 345.433 | 286.317 | +17.11% | 10/11 |
| scheme trace https 32 | 38,620.000 | 32,006.107 | +17.13% | 11/11 |
| match requirements trace fixed | 1,210.516 | 1,003.150 | +17.13% | 11/11 |
| cache export integer | 81.533 | 67.533 | +17.17% | 11/11 |
| scheme trace https 8 | 10,297.534 | 8,526.325 | +17.20% | 11/11 |
| scheme trace http 8 | 10,359.357 | 8,575.812 | +17.22% | 10/11 |
| compiled pattern format | 2,936.784 | 2,430.967 | +17.22% | 10/11 |
| trace end | 1,534.600 | 1,269.566 | +17.27% | 11/11 |
| capture groups host named | 2,621.300 | 2,168.567 | +17.27% | 11/11 |
| scheme match https 1 | 2,139.166 | 1,769.034 | +17.30% | 11/11 |
| default pattern path literal | 2,038.633 | 1,685.350 | +17.33% | 11/11 |
| scheme match http 1 | 2,146.900 | 1,774.300 | +17.36% | 11/11 |
| scheme trace wss 8 | 10,330.325 | 8,537.155 | +17.36% | 11/11 |
| scheme check case | 44.677 | 36.872 | +17.47% | 11/11 |
| methods binary | 135.233 | 111.550 | +17.51% | 11/11 |
| scheme match wss 1 | 2,145.200 | 1,768.734 | +17.55% | 11/11 |
| scheme trace wss 32 | 38,807.227 | 31,955.000 | +17.66% | 11/11 |
| default pattern path unicode | 3,042.950 | 2,504.650 | +17.69% | 11/11 |
| scheme trace http 32 | 38,866.667 | 31,988.333 | +17.70% | 11/11 |
| match requirements trace explicit head | 1,218.250 | 1,002.566 | +17.70% | 11/11 |
| require inner | 155.434 | 127.817 | +17.77% | 10/11 |
| prefix trace 1 | 1,606.800 | 1,320.433 | +17.82% | 11/11 |
| trace many | 104,460.041 | 85,837.904 | +17.83% | 10/11 |
| require plain | 153.117 | 125.733 | +17.88% | 11/11 |
| default pattern host optional | 3,339.433 | 2,741.766 | +17.90% | 11/11 |
| text quote punctuation | 2,222.190 | 1,823.980 | +17.92% | 11/11 |
| default pattern host tilde | 3,351.383 | 2,746.467 | +18.05% | 10/11 |
| trace prefix | 27,559.332 | 22,570.164 | +18.10% | 11/11 |
| default pattern host unicode | 3,413.833 | 2,794.834 | +18.13% | 11/11 |
| import resource 1 | 359.517 | 294.183 | +18.17% | 11/11 |
| capture groups host quote | 2,652.917 | 2,169.267 | +18.23% | 11/11 |
| default pattern host slash | 2,522.050 | 2,059.116 | +18.36% | 10/11 |
| default pattern path dash | 3,005.183 | 2,452.566 | +18.39% | 11/11 |
| generated path regular bytes | 1,217.350 | 993.450 | +18.39% | 11/11 |
| default pattern host dot | 2,514.300 | 2,051.466 | +18.41% | 10/11 |
| static conflict first batch | 8,238.782 | 6,717.410 | +18.47% | 11/11 |
| default pattern path tilde | 2,987.900 | 2,435.484 | +18.49% | 10/11 |
| schemes eight | 277.850 | 226.217 | +18.58% | 11/11 |
| new root | 535.700 | 435.950 | +18.62% | 11/11 |
| generated path compiled bytes | 1,122.550 | 913.050 | +18.66% | 11/11 |
| matcher entry both | 238.766 | 194.133 | +18.69% | 11/11 |
| schemes upper | 130.917 | 106.333 | +18.78% | 11/11 |
| default pattern host dash | 3,365.483 | 2,733.483 | +18.78% | 9/11 |
| compiled pattern host | 2,511.833 | 2,039.900 | +18.79% | 10/11 |
| text quote pattern | 2,814.526 | 2,284.863 | +18.82% | 11/11 |
| methods single | 131.400 | 106.650 | +18.84% | 11/11 |
| methods eight | 278.416 | 225.884 | +18.87% | 11/11 |
| expression match 64 | 1,408.967 | 1,139.683 | +19.11% | 11/11 |
| methods bytes 4096 | 271.812 | 219.765 | +19.15% | 11/11 |
| prefix match 1024 | 123,291.667 | 99,560.111 | +19.25% | 11/11 |
| static prefix multi | 3,070.650 | 2,478.400 | +19.29% | 11/11 |
| prefix match 256 | 31,110.026 | 25,105.769 | +19.30% | 11/11 |
| matcher entry methods | 253.167 | 203.684 | +19.55% | 10/11 |
| schemes bytes 4096 | 266.848 | 214.502 | +19.62% | 10/11 |
| new relative | 550.784 | 442.633 | +19.64% | 11/11 |
| default pattern path long | 4,254.850 | 3,415.200 | +19.73% | 11/11 |
| slash root | 990.700 | 795.067 | +19.75% | 11/11 |
| attributes trace single replace | 1,346.100 | 1,078.850 | +19.85% | 10/11 |
| static prefix followed | 3,166.000 | 2,536.350 | +19.89% | 11/11 |
| compiled pattern nested | 3,059.484 | 2,450.483 | +19.91% | 11/11 |
| expression trace 1 | 1,413.550 | 1,132.117 | +19.91% | 11/11 |
| prefix match 64 | 8,658.122 | 6,930.558 | +19.95% | 11/11 |
| match requirements regular root | 998.817 | 799.284 | +19.98% | 11/11 |
| default pattern host long | 4,640.517 | 3,706.600 | +20.13% | 10/11 |
| attributes trace single mapping | 1,369.384 | 1,093.183 | +20.17% | 11/11 |
| default pattern path slash | 2,112.033 | 1,685.166 | +20.21% | 11/11 |
| attributes trace single plain | 1,330.933 | 1,061.550 | +20.24% | 11/11 |
| matcher entry numeric | 255.700 | 203.883 | +20.26% | 11/11 |
| host empty | 97.517 | 77.733 | +20.29% | 11/11 |
| host trace plain dynamic 0 | 1,335.883 | 1,063.567 | +20.38% | 11/11 |
| attributes trace pair replace | 1,425.000 | 1,132.500 | +20.53% | 11/11 |
| trace item | 1,336.534 | 1,061.400 | +20.59% | 11/11 |
| methods list | 128.500 | 102.000 | +20.62% | 11/11 |
| schemes lower | 128.700 | 102.134 | +20.64% | 11/11 |
| new slashes | 561.883 | 445.583 | +20.70% | 11/11 |
| match requirements trace one rejection | 2,137.767 | 1,694.834 | +20.72% | 11/11 |
| new empty | 541.633 | 429.367 | +20.73% | 11/11 |
| method trace GET 0 | 1,352.450 | 1,071.750 | +20.75% | 11/11 |
| attributes match static replace | 1,053.333 | 834.150 | +20.81% | 11/11 |
| expression match 32 | 1,404.050 | 1,111.717 | +20.82% | 11/11 |
| require mixed | 175.767 | 139.067 | +20.88% | 10/11 |
| method trace HEAD 0 | 1,348.583 | 1,066.966 | +20.88% | 11/11 |
| slash directory | 1,098.183 | 868.300 | +20.93% | 11/11 |
| default pattern path optional | 3,158.717 | 2,495.100 | +21.01% | 11/11 |
| attributes trace single canonical | 1,391.567 | 1,098.567 | +21.06% | 11/11 |
| match requirements regular slash | 1,105.100 | 872.017 | +21.09% | 11/11 |
| trace wide | 1,599.734 | 1,261.666 | +21.13% | 11/11 |
| expression match 8 | 1,383.167 | 1,090.433 | +21.16% | 11/11 |
| default pattern path dot | 2,147.933 | 1,691.950 | +21.23% | 11/11 |
| attributes trace pair mapping | 1,458.167 | 1,148.300 | +21.25% | 11/11 |
| new absolute | 559.567 | 440.450 | +21.29% | 11/11 |
| method trace PROPFIND 0 | 1,331.700 | 1,048.150 | +21.29% | 10/11 |
| default pattern host important | 4,281.283 | 3,367.017 | +21.35% | 11/11 |
| method trace PATCH 0 | 1,336.400 | 1,050.500 | +21.39% | 11/11 |
| attributes match static mapping | 1,084.500 | 851.567 | +21.48% | 10/11 |
| host absent | 98.584 | 77.400 | +21.49% | 11/11 |
| host match plain static 0 | 1,046.034 | 821.067 | +21.51% | 11/11 |
| attributes match static canonical | 1,093.567 | 858.150 | +21.53% | 11/11 |
| new spaces | 572.450 | 449.000 | +21.57% | 11/11 |
| slash end | 1,400.967 | 1,098.384 | +21.60% | 11/11 |
| match requirements trace head | 1,367.467 | 1,071.817 | +21.62% | 11/11 |
| attributes trace pair plain | 1,419.250 | 1,111.734 | +21.67% | 11/11 |
| attributes trace pair canonical | 1,479.433 | 1,158.266 | +21.71% | 10/11 |
| match requirements trace variable | 1,369.217 | 1,071.700 | +21.73% | 11/11 |
| matcher entry post | 235.900 | 184.517 | +21.78% | 11/11 |
| match requirements regular fixed | 1,071.167 | 837.733 | +21.79% | 11/11 |
| slash file | 1,049.800 | 820.633 | +21.83% | 10/11 |
| match requirements regular custom | 1,053.033 | 822.050 | +21.94% | 11/11 |
| matcher entry binary | 236.217 | 184.366 | +21.95% | 11/11 |
| attributes match static plain | 1,051.550 | 820.400 | +21.98% | 11/11 |
| matcher entry localized | 286.983 | 223.883 | +21.99% | 11/11 |
| matcher entry duplicates | 275.116 | 214.584 | +22.00% | 11/11 |
| new requirements empty | 534.800 | 417.000 | +22.03% | 11/11 |
| methods upper | 123.584 | 96.100 | +22.24% | 10/11 |
| capture groups host utf8 | 2,935.817 | 2,281.100 | +22.30% | 11/11 |
| scheme check custom | 49.938 | 38.780 | +22.34% | 11/11 |
| match requirements regular explicit head | 1,077.184 | 836.367 | +22.36% | 11/11 |
| static conflict few static | 17,679.957 | 13,726.449 | +22.36% | 10/11 |
| schemes bytes 65536 | 2,076.789 | 1,611.842 | +22.39% | 10/11 |
| prefix match 8 | 2,166.534 | 1,680.700 | +22.42% | 11/11 |
| construct empty | 540.550 | 419.300 | +22.43% | 11/11 |
| new binary | 558.684 | 433.017 | +22.49% | 11/11 |
| matcher entry scheme | 228.600 | 177.100 | +22.53% | 11/11 |
| default pattern host following | 4,317.484 | 3,341.784 | +22.60% | 11/11 |
| schemes single | 124.100 | 96.034 | +22.62% | 11/11 |
| methods bytes 65536 | 2,087.737 | 1,614.000 | +22.69% | 11/11 |
| matcher entry get | 228.350 | 176.466 | +22.72% | 11/11 |
| scheme match https 32 | 31,497.227 | 24,307.227 | +22.83% | 11/11 |
| capture groups host letters | 2,816.650 | 2,171.950 | +22.89% | 11/11 |
| default pattern path important | 3,987.700 | 3,074.833 | +22.89% | 11/11 |
| schemes many | 1,478.517 | 1,138.050 | +23.03% | 10/11 |
| scheme match http 8 | 8,409.899 | 6,465.552 | +23.12% | 11/11 |
| scheme match https 8 | 8,383.574 | 6,441.484 | +23.17% | 11/11 |
| trace extension | 1,441.000 | 1,107.167 | +23.17% | 11/11 |
| methods many | 1,481.933 | 1,137.400 | +23.25% | 10/11 |
| scheme match wss 8 | 8,408.693 | 6,453.671 | +23.25% | 11/11 |
| capture groups host lookaround | 2,881.616 | 2,209.483 | +23.32% | 11/11 |
| scheme match wss 32 | 31,673.333 | 24,251.120 | +23.43% | 11/11 |
| scheme match http 32 | 31,720.000 | 24,276.120 | +23.47% | 11/11 |
| attributes trace many replace | 1,664.983 | 1,273.367 | +23.52% | 10/11 |
| method trace GET 1 | 2,407.100 | 1,839.833 | +23.57% | 11/11 |
| matcher entry defaults | 242.416 | 185.067 | +23.66% | 10/11 |
| method trace PROPFIND 1 | 2,379.233 | 1,804.866 | +24.14% | 11/11 |
| method trace HEAD 1 | 2,404.600 | 1,823.967 | +24.15% | 11/11 |
| default pattern path following | 4,018.884 | 3,044.850 | +24.24% | 11/11 |
| method trace PATCH 1 | 2,376.834 | 1,799.733 | +24.28% | 11/11 |
| construct single | 608.617 | 460.684 | +24.31% | 11/11 |
| attributes match single replace | 1,205.617 | 911.500 | +24.40% | 11/11 |
| capture groups host atomic | 2,830.100 | 2,138.550 | +24.44% | 11/11 |
| expression match 1 | 1,252.733 | 944.500 | +24.60% | 11/11 |
| default pattern host multiple | 5,645.450 | 4,251.050 | +24.70% | 10/11 |
| default pattern host several | 5,486.933 | 4,131.500 | +24.70% | 10/11 |
| capture groups host nested | 3,029.667 | 2,281.250 | +24.70% | 11/11 |
| cycle 8 | 1,423.933 | 1,069.866 | +24.87% | 11/11 |
| attributes match single mapping | 1,230.050 | 923.350 | +24.93% | 11/11 |
| attributes match single plain | 1,190.000 | 892.933 | +24.96% | 11/11 |
| cache export regex | 147.300 | 110.433 | +25.03% | 11/11 |
| capture groups path nested | 2,516.050 | 1,885.466 | +25.06% | 11/11 |
| match requirements trace several rejections | 4,936.284 | 3,698.783 | +25.07% | 10/11 |
| prefix match 1 | 1,332.367 | 997.900 | +25.10% | 10/11 |
| slash wide | 1,457.416 | 1,090.866 | +25.15% | 11/11 |
| replace 2 | 481.634 | 360.334 | +25.19% | 11/11 |
| attributes trace many mapping | 1,689.017 | 1,263.533 | +25.19% | 10/11 |
| capture groups path atomic | 2,334.333 | 1,746.117 | +25.20% | 11/11 |
| method match GET 0 | 1,206.017 | 901.550 | +25.25% | 11/11 |
| attributes trace many canonical | 1,709.366 | 1,277.300 | +25.28% | 11/11 |
| import aliases single 1 | 225.634 | 168.350 | +25.39% | 11/11 |
| attributes match pair replace | 1,284.500 | 956.750 | +25.52% | 11/11 |
| scheme check late | 55.018 | 40.965 | +25.54% | 10/11 |
| slash item | 1,196.567 | 890.700 | +25.56% | 10/11 |
| attributes trace many plain | 1,649.200 | 1,226.950 | +25.60% | 11/11 |
| capture path | 121.384 | 90.283 | +25.62% | 11/11 |
| attributes match pair mapping | 1,319.317 | 979.367 | +25.77% | 11/11 |
| attributes match single canonical | 1,251.733 | 928.500 | +25.82% | 11/11 |
| host match plain dynamic 0 | 1,194.700 | 885.750 | +25.86% | 10/11 |
| method match PROPFIND 0 | 1,187.883 | 880.234 | +25.90% | 11/11 |
| capture groups path letters | 2,315.633 | 1,715.067 | +25.94% | 11/11 |
| method match HEAD 0 | 1,205.517 | 890.533 | +26.13% | 11/11 |
| method match PATCH 0 | 1,189.667 | 878.684 | +26.14% | 11/11 |
| host name | 103.900 | 76.733 | +26.15% | 11/11 |
| capture groups path utf8 | 2,454.900 | 1,810.350 | +26.26% | 11/11 |
| host variable | 105.250 | 77.533 | +26.33% | 11/11 |
| match requirements regular head | 1,221.067 | 899.250 | +26.36% | 11/11 |
| slash prefix | 2,384.500 | 1,755.000 | +26.40% | 11/11 |
| attributes match pair plain | 1,276.000 | 938.383 | +26.46% | 11/11 |
| path relative | 125.450 | 92.184 | +26.52% | 11/11 |
| route chain 1 | 146.017 | 107.200 | +26.58% | 11/11 |
| match requirements regular variable | 1,229.033 | 902.300 | +26.58% | 11/11 |
| capture groups path lookaround | 2,387.917 | 1,750.584 | +26.69% | 11/11 |
| method trace PROPFIND 32 | 37,731.667 | 27,643.333 | +26.74% | 11/11 |
| method trace GET 32 | 38,136.667 | 27,901.667 | +26.84% | 11/11 |
| default pattern path multiple | 5,315.250 | 3,885.700 | +26.90% | 11/11 |
| default pattern path several | 5,136.134 | 3,751.633 | +26.96% | 11/11 |
| matcher entry dynamic | 224.733 | 164.033 | +27.01% | 11/11 |
| new requirements anchor | 653.984 | 477.083 | +27.05% | 11/11 |
| method trace PATCH 32 | 37,819.440 | 27,586.120 | +27.06% | 11/11 |
| matcher entry fixed | 225.800 | 164.417 | +27.18% | 11/11 |
| matcher entry empty | 218.234 | 158.567 | +27.34% | 11/11 |
| text quote plain | 1,724.666 | 1,252.634 | +27.37% | 11/11 |
| absent chain 1 | 134.650 | 97.767 | +27.39% | 11/11 |
| method trace HEAD 32 | 38,123.880 | 27,676.667 | +27.40% | 11/11 |
| attributes match many replace | 1,521.550 | 1,103.333 | +27.49% | 10/11 |
| method trace PROPFIND 8 | 9,834.087 | 7,126.054 | +27.54% | 11/11 |
| match requirements regular one rejection | 1,812.150 | 1,312.933 | +27.55% | 11/11 |
| method trace GET 8 | 9,964.350 | 7,218.412 | +27.56% | 11/11 |
| attributes match pair canonical | 1,341.416 | 971.366 | +27.59% | 11/11 |
| slash many | 5,842.401 | 4,227.041 | +27.65% | 11/11 |
| iterate 2 | 367.050 | 265.550 | +27.65% | 11/11 |
| method trace PATCH 8 | 9,851.682 | 7,119.585 | +27.73% | 11/11 |
| matcher entry host | 218.066 | 157.450 | +27.80% | 11/11 |
| slash extension | 1,301.883 | 939.133 | +27.86% | 11/11 |
| method trace HEAD 8 | 9,944.646 | 7,150.422 | +28.10% | 11/11 |
| construct mixed | 756.767 | 539.950 | +28.65% | 10/11 |
| cache export binary | 151.600 | 108.134 | +28.67% | 11/11 |
| capture both | 155.116 | 110.483 | +28.77% | 11/11 |
| all 1 | 147.700 | 105.117 | +28.83% | 11/11 |
| import single 1 | 238.817 | 169.667 | +28.96% | 11/11 |
| path slashes | 134.884 | 95.333 | +29.32% | 11/11 |
| add options named | 104.783 | 73.934 | +29.44% | 11/11 |
| attributes match many mapping | 1,549.450 | 1,091.183 | +29.58% | 11/11 |
| attributes match many canonical | 1,573.033 | 1,104.717 | +29.77% | 10/11 |
| add defaults mixed | 110.633 | 77.616 | +29.84% | 11/11 |
| attributes match many plain | 1,507.683 | 1,055.667 | +29.98% | 11/11 |
| new requirements single | 644.933 | 449.650 | +30.28% | 11/11 |
| method match GET 1 | 2,055.434 | 1,429.700 | +30.44% | 11/11 |
| matcher entry canonical | 259.933 | 180.550 | +30.54% | 11/11 |
| cache export multibyte | 139.350 | 96.583 | +30.69% | 11/11 |
| new requirements absolute | 694.050 | 480.800 | +30.73% | 11/11 |
| add options mixed | 108.284 | 74.850 | +30.88% | 11/11 |
| require absolute | 203.316 | 140.516 | +30.89% | 11/11 |
| method match HEAD 1 | 2,058.100 | 1,420.466 | +30.98% | 11/11 |
| optional path regular equal | 838.983 | 578.433 | +31.06% | 11/11 |
| method match PROPFIND 1 | 2,035.767 | 1,398.566 | +31.30% | 11/11 |
| method match PATCH 1 | 2,034.167 | 1,396.533 | +31.35% | 11/11 |
| add caret | 175.550 | 119.983 | +31.65% | 11/11 |
| host compiled vars dynamic 8 | 724.484 | 492.817 | +31.98% | 11/11 |
| host compiled vars dynamic 0 | 710.133 | 482.950 | +31.99% | 11/11 |
| text quote linked | 4,245.916 | 2,883.666 | +32.08% | 11/11 |
| import priority 1 | 386.817 | 262.700 | +32.09% | 11/11 |
| add dollar | 176.600 | 119.366 | +32.41% | 11/11 |
| text quote slashes | 2,767.857 | 1,858.293 | +32.86% | 11/11 |
| path empty | 111.516 | 74.867 | +32.86% | 11/11 |
| match requirements regular several rejections | 4,011.750 | 2,688.883 | +32.97% | 10/11 |
| path root | 113.633 | 76.116 | +33.02% | 11/11 |
| text quote nul | 3,038.465 | 2,033.914 | +33.06% | 11/11 |
| localized regular base 1 | 718.183 | 479.716 | +33.20% | 11/11 |
| text quote dots | 3,006.253 | 1,998.250 | +33.53% | 10/11 |
| text quote dash | 3,005.001 | 1,996.899 | +33.55% | 11/11 |
| compiled pattern long | 3,010.983 | 2,000.500 | +33.56% | 11/11 |
| localized regular fallback 16 | 920.600 | 611.083 | +33.62% | 11/11 |
| generated path regular static | 704.967 | 466.184 | +33.87% | 11/11 |
| cache export name | 121.666 | 80.434 | +33.89% | 11/11 |
| method match GET 32 | 31,348.333 | 20,703.333 | +33.96% | 11/11 |
| method match PATCH 32 | 30,997.227 | 20,470.000 | +33.96% | 11/11 |
| method match PROPFIND 32 | 31,018.893 | 20,483.893 | +33.96% | 11/11 |
| construct named | 741.783 | 489.800 | +33.97% | 11/11 |
| path spaces | 147.450 | 97.350 | +33.98% | 11/11 |
| parameters regular fixed | 704.400 | 465.017 | +33.98% | 10/11 |
| localized regular fallback 1 | 922.283 | 608.133 | +34.06% | 11/11 |
| static conflict short | 20,666.141 | 13,610.577 | +34.14% | 10/11 |
| localized regular fallback 512 | 913.766 | 601.000 | +34.23% | 11/11 |
| optional path regular string | 835.900 | 548.817 | +34.34% | 11/11 |
| localized regular missing 16 | 813.150 | 533.583 | +34.38% | 11/11 |
| method match HEAD 32 | 31,320.547 | 20,530.560 | +34.45% | 11/11 |
| common prefix fixed | 2,728.034 | 1,785.400 | +34.55% | 11/11 |
| optional path regular one | 829.667 | 542.917 | +34.56% | 11/11 |
| text quote mixed | 3,520.067 | 2,300.133 | +34.66% | 11/11 |
| localized regular parent 512 | 927.483 | 605.433 | +34.72% | 11/11 |
| localized regular parent 16 | 933.150 | 608.534 | +34.79% | 11/11 |
| import alias 1 | 295.500 | 192.583 | +34.83% | 11/11 |
| localized regular multi 16 | 938.850 | 611.650 | +34.85% | 11/11 |
| localized regular base 16 | 723.183 | 470.567 | +34.93% | 11/11 |
| localized regular missing 1 | 812.150 | 527.950 | +34.99% | 11/11 |
| optional path regular custom | 847.133 | 550.333 | +35.04% | 11/11 |
| localized regular multi 512 | 938.267 | 609.083 | +35.08% | 11/11 |
| localized regular base 512 | 723.000 | 468.650 | +35.18% | 11/11 |
| capture new | 78.217 | 50.600 | +35.31% | 11/11 |
| authority regular plain | 715.067 | 462.000 | +35.39% | 11/11 |
| localized regular missing 512 | 814.017 | 525.216 | +35.48% | 11/11 |
| localized regular multi 1 | 941.266 | 607.300 | +35.48% | 11/11 |
| host compiled vars dynamic 32 | 787.683 | 508.200 | +35.48% | 11/11 |
| method match GET 8 | 8,130.866 | 5,245.036 | +35.49% | 11/11 |
| authority regular no host | 716.217 | 461.983 | +35.50% | 11/11 |
| method match PROPFIND 8 | 8,029.632 | 5,175.390 | +35.55% | 11/11 |
| cache export path | 125.450 | 80.833 | +35.57% | 11/11 |
| method match PATCH 8 | 8,029.935 | 5,171.181 | +35.60% | 11/11 |
| localized regular parent 1 | 939.217 | 604.766 | +35.61% | 11/11 |
| optional context regular overridden | 903.817 | 580.034 | +35.82% | 11/11 |
| method match HEAD 8 | 8,125.751 | 5,213.296 | +35.84% | 11/11 |
| construct packed | 750.317 | 480.566 | +35.95% | 10/11 |
| add binary | 183.300 | 117.300 | +36.01% | 11/11 |
| add both | 185.450 | 118.650 | +36.02% | 11/11 |
| optional path regular index | 717.317 | 456.817 | +36.32% | 11/11 |
| localized regular exact 16 | 830.250 | 528.567 | +36.34% | 11/11 |
| static conflict slash | 29,199.597 | 18,576.613 | +36.38% | 11/11 |
| localized regular exact 512 | 828.950 | 527.350 | +36.38% | 11/11 |
| common prefix variable | 3,851.034 | 2,449.034 | +36.41% | 11/11 |
| host compiled mixed dynamic 8 | 730.283 | 463.900 | +36.48% | 11/11 |
| optional path regular four | 1,023.884 | 650.250 | +36.49% | 11/11 |
| set options single | 103.316 | 65.384 | +36.72% | 11/11 |
| localized regular exact 1 | 832.666 | 525.733 | +36.86% | 11/11 |
| localized regular regional 512 | 824.417 | 520.300 | +36.89% | 11/11 |
| optional path regular two | 924.716 | 581.900 | +37.07% | 11/11 |
| host compiled mixed dynamic 0 | 717.116 | 450.816 | +37.13% | 11/11 |
| localized regular regional 16 | 824.000 | 517.917 | +37.15% | 11/11 |
| new wide | 705.533 | 443.283 | +37.17% | 11/11 |
| host tree pair | 4,537.400 | 2,845.166 | +37.30% | 11/11 |
| localized regular regional 1 | 824.117 | 516.650 | +37.31% | 11/11 |
| optional path regular root | 747.467 | 468.484 | +37.32% | 11/11 |
| text quote unicode | 2,577.281 | 1,610.094 | +37.53% | 11/11 |
| authority regular no scheme | 753.883 | 470.034 | +37.65% | 11/11 |
| add inner | 176.316 | 109.900 | +37.67% | 11/11 |
| text quote binary | 2,703.882 | 1,684.673 | +37.69% | 11/11 |
| add plain | 173.584 | 107.617 | +38.00% | 11/11 |
| optional path regular six | 1,146.650 | 704.800 | +38.53% | 11/11 |
| authority regular custom | 769.650 | 471.400 | +38.75% | 11/11 |
| optional context regular default | 888.766 | 543.634 | +38.83% | 11/11 |
| optional context regular cast | 901.183 | 550.967 | +38.86% | 11/11 |
| authority regular http | 792.083 | 484.184 | +38.87% | 11/11 |
| iterate 8 | 777.883 | 475.117 | +38.92% | 11/11 |
| host compiled mixed dynamic 32 | 793.250 | 484.366 | +38.94% | 11/11 |
| localized regular other 16 | 902.034 | 550.550 | +38.97% | 11/11 |
| import aliases hide 4 | 1,294.017 | 788.633 | +39.06% | 11/11 |
| authority regular network | 777.766 | 471.783 | +39.34% | 10/11 |
| authority regular https | 785.833 | 476.483 | +39.37% | 11/11 |
| optional context regular identical | 893.033 | 540.934 | +39.43% | 11/11 |
| path absolute | 133.233 | 80.666 | +39.45% | 11/11 |
| add wide | 186.033 | 112.566 | +39.49% | 11/11 |
| set requirements empty | 66.450 | 40.150 | +39.58% | 11/11 |
| add mixed | 198.634 | 119.700 | +39.74% | 10/11 |
| optional context regular root | 817.683 | 492.733 | +39.74% | 11/11 |
| localized regular other 512 | 896.134 | 539.633 | +39.78% | 11/11 |
| localized regular other 1 | 906.000 | 544.116 | +39.94% | 11/11 |
| add options packed | 113.350 | 68.033 | +39.98% | 11/11 |
| path binary | 132.616 | 78.750 | +40.62% | 11/11 |
| optional path regular empty | 785.834 | 465.783 | +40.73% | 11/11 |
| common prefix incomplete | 1,863.100 | 1,104.000 | +40.74% | 11/11 |
| common prefix one | 485.850 | 286.233 | +41.09% | 11/11 |
| emitted path regular lookaround | 1,082.833 | 637.450 | +41.13% | 11/11 |
| compile aliases 8 | 6,248.923 | 3,637.821 | +41.78% | 11/11 |
| emitted path regular letters | 1,044.550 | 605.967 | +41.99% | 11/11 |
| set defaults empty | 67.166 | 38.950 | +42.01% | 11/11 |
| common prefix bytes | 1,800.934 | 1,040.533 | +42.22% | 11/11 |
| set options mixed | 163.283 | 94.300 | +42.25% | 11/11 |
| optional context regular unicode | 1,010.550 | 582.316 | +42.38% | 11/11 |
| authority regular network port | 844.216 | 486.300 | +42.40% | 11/11 |
| optional context regular null | 865.334 | 498.317 | +42.41% | 11/11 |
| authority regular port | 846.984 | 487.467 | +42.45% | 11/11 |
| authority regular secure | 848.684 | 488.300 | +42.46% | 11/11 |
| cached host after 32 | 3,971.679 | 2,283.115 | +42.52% | 11/11 |
| emitted path regular dot | 1,161.134 | 667.333 | +42.53% | 11/11 |
| set options named | 162.716 | 93.150 | +42.75% | 11/11 |
| common prefix order | 3,288.600 | 1,882.533 | +42.76% | 11/11 |
| text quote path | 2,384.904 | 1,360.945 | +42.94% | 11/11 |
| static conflict middle | 68,967.250 | 39,293.143 | +43.03% | 11/11 |
| emitted path regular slug | 1,044.700 | 595.167 | +43.03% | 11/11 |
| optional path regular prefix | 1,287.150 | 732.783 | +43.07% | 11/11 |
| common prefix unrelated | 2,132.854 | 1,212.635 | +43.14% | 11/11 |
| new requirements mixed | 925.750 | 526.084 | +43.17% | 11/11 |
| import aliases restore 4 | 1,241.267 | 703.484 | +43.33% | 11/11 |
| optional path regular encoded | 1,439.350 | 815.033 | +43.37% | 11/11 |
| parameters regular default | 1,191.000 | 668.967 | +43.83% | 11/11 |
| generated path regular dots | 1,024.950 | 575.583 | +43.84% | 11/11 |
| authority regular required | 879.550 | 493.650 | +43.87% | 11/11 |
| emitted path regular spaces | 1,220.867 | 684.317 | +43.95% | 11/11 |
| optional path regular provided | 1,092.417 | 611.100 | +44.06% | 11/11 |
| parameters regular partial | 1,177.833 | 658.233 | +44.11% | 10/11 |
| static conflict unicode | 37,879.808 | 21,167.462 | +44.12% | 11/11 |
| host compiled host dynamic 8 | 599.983 | 335.267 | +44.12% | 11/11 |
| host compiled host dynamic 0 | 584.267 | 325.700 | +44.25% | 11/11 |
| replace 8 | 1,019.083 | 567.817 | +44.28% | 11/11 |
| authority regular blog | 888.200 | 494.333 | +44.34% | 11/11 |
| localized regular alias parent 16 | 1,120.984 | 622.316 | +44.48% | 11/11 |
| static conflict many static | 95,058.727 | 52,770.818 | +44.49% | 11/11 |
| set options empty | 63.983 | 35.500 | +44.52% | 11/11 |
| localized regular alias parent 512 | 1,117.816 | 619.500 | +44.58% | 11/11 |
| query defaults regular empty | 1,050.234 | 581.216 | +44.66% | 11/11 |
| cached host fallback 32 | 3,541.128 | 1,957.269 | +44.73% | 11/11 |
| import aliases overlap 4 | 789.934 | 436.567 | +44.73% | 11/11 |
| emitted path regular string | 1,026.300 | 566.266 | +44.82% | 11/11 |
| generated path regular plain | 1,042.733 | 575.017 | +44.85% | 11/11 |
| route chain 2 | 229.250 | 126.183 | +44.96% | 11/11 |
| static conflict reject | 49,928.023 | 27,434.659 | +45.05% | 11/11 |
| parameters regular override | 1,033.800 | 566.433 | +45.21% | 11/11 |
| optional path regular partial | 1,242.684 | 680.433 | +45.24% | 11/11 |
| authority regular tenant | 1,173.284 | 641.283 | +45.34% | 11/11 |
| emitted path regular number | 1,054.183 | 576.167 | +45.34% | 11/11 |
| add absolute | 224.433 | 122.500 | +45.42% | 11/11 |
| emitted path regular slash | 1,134.300 | 618.750 | +45.45% | 11/11 |
| all 2 | 221.150 | 120.500 | +45.51% | 11/11 |
| localized regular alias parent 1 | 1,129.800 | 614.433 | +45.62% | 11/11 |
| parameters regular one | 1,068.383 | 580.783 | +45.64% | 11/11 |
| add defaults named | 107.750 | 58.567 | +45.65% | 11/11 |
| generated path regular escaped | 1,402.350 | 760.933 | +45.74% | 11/11 |
| emitted path regular optional | 1,164.050 | 631.000 | +45.79% | 11/11 |
| optional path regular several | 1,399.150 | 757.450 | +45.86% | 11/11 |
| host compiled host dynamic 32 | 660.300 | 355.866 | +46.11% | 11/11 |
| set defaults mixed | 177.417 | 95.417 | +46.22% | 11/11 |
| import aliases disjoint 4 | 772.383 | 413.616 | +46.45% | 11/11 |
| generated path regular reserved | 1,317.250 | 704.217 | +46.54% | 11/11 |
| localized regular alias 512 | 1,017.750 | 542.300 | +46.72% | 11/11 |
| optional path regular required | 1,226.300 | 653.017 | +46.75% | 11/11 |
| optional context regular explicit | 1,156.717 | 615.933 | +46.75% | 11/11 |
| absent chain 2 | 220.133 | 116.967 | +46.87% | 11/11 |
| localized regular alias 16 | 1,021.267 | 541.900 | +46.94% | 11/11 |
| capture wide | 792.567 | 418.600 | +47.18% | 11/11 |
| static conflict host | 56,961.390 | 29,920.732 | +47.47% | 11/11 |
| encoding regular mixed both | 1,501.650 | 788.233 | +47.51% | 11/11 |
| localized regular alias 1 | 1,020.417 | 535.000 | +47.57% | 11/11 |
| add requirements anchor | 136.884 | 71.317 | +47.90% | 11/11 |
| optional path regular important | 1,040.067 | 541.233 | +47.96% | 11/11 |
| generate cart | 1,038.267 | 538.917 | +48.09% | 11/11 |
| cached host after 16 | 2,330.397 | 1,207.532 | +48.18% | 11/11 |
| static conflict late | 55,173.077 | 28,555.538 | +48.24% | 11/11 |
| emitted path regular escaped | 1,305.150 | 674.800 | +48.30% | 11/11 |
| emitted path regular suffix | 1,420.617 | 734.050 | +48.33% | 11/11 |
| cached host fallback 16 | 1,925.481 | 994.122 | +48.37% | 11/11 |
| parameters regular context | 1,024.000 | 523.833 | +48.84% | 11/11 |
| authority regular ipv6 | 1,191.834 | 607.400 | +49.04% | 11/11 |
| static conflict long | 51,912.886 | 26,423.295 | +49.10% | 11/11 |
| new requirements packed | 996.250 | 506.883 | +49.12% | 11/11 |
| import overlap 4 | 875.933 | 444.200 | +49.29% | 11/11 |
| optional path regular context | 1,082.700 | 545.883 | +49.58% | 11/11 |
| set options packed | 166.767 | 83.700 | +49.81% | 11/11 |
| optional path regular mixed | 1,473.084 | 738.900 | +49.84% | 11/11 |
| import resource 4 | 601.700 | 301.084 | +49.96% | 11/11 |
| optional context regular changed | 1,148.316 | 574.100 | +50.01% | 11/11 |
| query defaults regular same | 1,211.416 | 605.600 | +50.01% | 11/11 |
| parameters regular reverse | 1,358.084 | 677.634 | +50.10% | 10/11 |
| static conflict methods | 59,264.220 | 29,507.098 | +50.21% | 11/11 |
| optional context regular important | 1,087.400 | 541.317 | +50.22% | 11/11 |
| optional path regular inner | 1,387.700 | 690.083 | +50.27% | 11/11 |
| add defaults packed | 107.117 | 53.133 | +50.40% | 11/11 |
| prefix order short | 5,050.500 | 2,503.750 | +50.43% | 11/11 |
| optional context regular important override | 1,092.484 | 540.367 | +50.54% | 11/11 |
| query defaults regular loose | 1,243.266 | 613.267 | +50.67% | 11/11 |
| parameters regular host | 1,440.950 | 709.733 | +50.75% | 11/11 |
| import disjoint 4 | 861.033 | 423.950 | +50.76% | 11/11 |
| cached host after 4 | 1,117.600 | 550.066 | +50.78% | 11/11 |
| common prefix nested | 4,403.061 | 2,166.467 | +50.80% | 11/11 |
| cycle 32 | 6,216.881 | 3,054.753 | +50.86% | 11/11 |
| optional context regular query | 1,355.300 | 664.833 | +50.95% | 11/11 |
| common prefix utf8 | 2,185.134 | 1,070.034 | +51.03% | 11/11 |
| set options wide | 1,033.600 | 506.133 | +51.03% | 10/11 |
| parameters regular two | 1,325.034 | 648.417 | +51.06% | 11/11 |
| capture collisions | 757.483 | 370.134 | +51.14% | 11/11 |
| static conflict priority | 45,160.250 | 22,054.500 | +51.16% | 11/11 |
| generated path regular hidden | 1,436.633 | 701.484 | +51.17% | 11/11 |
| encoding regular binary both | 1,447.367 | 705.800 | +51.24% | 11/11 |
| cache string line | 798.719 | 388.806 | +51.32% | 11/11 |
| encoding regular unicode fragment | 1,187.750 | 576.217 | +51.49% | 11/11 |
| optional path regular query | 1,329.383 | 642.184 | +51.69% | 11/11 |
| emitted path regular host | 1,410.100 | 679.966 | +51.78% | 11/11 |
| cached host after 1 | 808.334 | 389.484 | +51.82% | 11/11 |
| set defaults single | 101.850 | 48.933 | +51.96% | 11/11 |
| host tree small | 8,897.400 | 4,260.600 | +52.11% | 11/11 |
| cached host first 32 | 703.516 | 335.700 | +52.28% | 11/11 |
| add requirements single | 127.383 | 60.783 | +52.28% | 11/11 |
| static conflict binary | 59,698.718 | 28,471.154 | +52.31% | 11/11 |
| cached host first 4 | 704.433 | 335.850 | +52.32% | 11/11 |
| text quote large | 6,633.026 | 3,159.724 | +52.36% | 11/11 |
| host capture pair replace | 668.250 | 317.867 | +52.43% | 11/11 |
| cached host first 16 | 704.300 | 334.800 | +52.46% | 11/11 |
| encoding regular binary fragment | 1,173.966 | 555.417 | +52.69% | 11/11 |
| parameters regular locale | 1,456.950 | 688.883 | +52.72% | 11/11 |
| host capture pair mixed | 677.500 | 320.050 | +52.76% | 11/11 |
| cached host fallback 4 | 718.734 | 338.400 | +52.92% | 11/11 |
| cached host first 1 | 705.317 | 330.316 | +53.17% | 11/11 |
| set requirements anchor | 182.350 | 85.300 | +53.22% | 11/11 |
| host capture middle mixed | 598.417 | 279.816 | +53.24% | 11/11 |
| common prefix deep | 102,532.321 | 47,933.763 | +53.25% | 11/11 |
| parameters regular nine | 3,015.666 | 1,404.917 | +53.41% | 11/11 |
| host capture first mixed | 609.233 | 283.584 | +53.45% | 11/11 |
| encoding regular mixed query | 1,229.700 | 572.333 | +53.46% | 11/11 |
| compiled method static HEAD 8 | 943.900 | 438.734 | +53.52% | 11/11 |
| host capture first replace | 596.450 | 276.950 | +53.57% | 11/11 |
| host capture middle replace | 597.017 | 277.000 | +53.60% | 11/11 |
| cache string spill | 245.166 | 113.717 | +53.62% | 11/11 |
| encoding regular unicode query | 1,219.883 | 565.100 | +53.68% | 11/11 |
| parameters regular four | 1,721.300 | 796.483 | +53.73% | 11/11 |
| encoding regular binary query | 1,191.850 | 551.300 | +53.74% | 11/11 |
| host compiled mixed static 0 | 597.850 | 275.250 | +53.96% | 11/11 |
| all 8 | 555.717 | 255.550 | +54.01% | 11/11 |
| compiled method static HEAD 32 | 2,750.916 | 1,264.750 | +54.02% | 11/11 |
| query defaults regular fragment | 1,665.384 | 764.183 | +54.11% | 11/11 |
| host capture pair append | 668.216 | 306.516 | +54.13% | 11/11 |
| host capture triple replace | 756.284 | 346.467 | +54.19% | 11/11 |
| generate item | 1,445.767 | 661.883 | +54.22% | 11/11 |
| host compiled vars static 0 | 597.550 | 273.550 | +54.22% | 11/11 |
| common prefix siblings | 2,312.500 | 1,057.834 | +54.26% | 11/11 |
| compiled method dynamic PROPFIND 1 | 637.100 | 291.284 | +54.28% | 11/11 |
| compiled method static PROPFIND 1 | 369.183 | 168.633 | +54.32% | 11/11 |
| parameters regular query | 1,535.433 | 700.667 | +54.37% | 11/11 |
| import priority 4 | 898.983 | 409.567 | +54.44% | 11/11 |
| optional path regular extra | 1,334.517 | 607.983 | +54.44% | 11/11 |
| host capture triple mixed | 755.100 | 343.700 | +54.48% | 11/11 |
| authority regular fragment | 1,268.000 | 577.067 | +54.49% | 11/11 |
| query defaults regular explicit | 1,570.634 | 711.633 | +54.69% | 11/11 |
| query defaults regular one | 1,172.267 | 530.983 | +54.70% | 11/11 |
| compiled method static HEAD 1 | 381.216 | 172.283 | +54.81% | 11/11 |
| host capture middle append | 598.483 | 270.084 | +54.87% | 11/11 |
| common prefix escape | 2,353.600 | 1,057.100 | +55.09% | 11/11 |
| compiled method dynamic PROPFIND 0 | 516.084 | 231.416 | +55.16% | 11/11 |
| encoding regular plain both | 1,422.183 | 636.883 | +55.22% | 10/11 |
| host tree mixed | 165,428.949 | 73,935.359 | +55.31% | 11/11 |
| host capture first append | 597.700 | 266.067 | +55.48% | 11/11 |
| compiled method static POST 1 | 373.600 | 165.766 | +55.63% | 11/11 |
| encoding regular plain query | 1,189.450 | 527.383 | +55.66% | 11/11 |
| compiled method dynamic POST 1 | 642.500 | 284.567 | +55.71% | 11/11 |
| import aliases hide 16 | 4,077.866 | 1,804.733 | +55.74% | 11/11 |
| parameters regular fixed query | 1,177.400 | 520.766 | +55.77% | 11/11 |
| compiled method dynamic POST 0 | 521.800 | 230.200 | +55.88% | 11/11 |
| compiled scheme static http 1 | 409.917 | 180.416 | +55.99% | 11/11 |
| host tree dump | 348,990.385 | 153,512.821 | +56.01% | 11/11 |
| parameters regular eight | 2,755.266 | 1,211.216 | +56.04% | 11/11 |
| compiled method dynamic HEAD 8 | 1,274.667 | 559.800 | +56.08% | 11/11 |
| query defaults regular nested | 1,570.367 | 688.933 | +56.13% | 11/11 |
| compiled scheme static custom 1 | 408.983 | 179.316 | +56.16% | 11/11 |
| compiled scheme static https 1 | 408.466 | 178.367 | +56.33% | 11/11 |
| emitted path regular several | 1,927.450 | 839.916 | +56.42% | 11/11 |
| host capture triple append | 758.566 | 330.500 | +56.43% | 11/11 |
| encoding regular plain fragment | 1,216.583 | 529.833 | +56.45% | 10/11 |
| query defaults regular mixed | 1,533.583 | 667.167 | +56.50% | 11/11 |
| compiled method dynamic GET 1 | 650.083 | 282.450 | +56.55% | 11/11 |
| cached host fallback 1 | 406.400 | 176.483 | +56.57% | 11/11 |
| add requirements absolute | 175.083 | 76.017 | +56.58% | 11/11 |
| compiled method dynamic GET 0 | 531.967 | 230.967 | +56.58% | 11/11 |
| generated path regular literal | 1,370.950 | 595.067 | +56.59% | 11/11 |
| compiled method dynamic HEAD 1 | 650.400 | 282.250 | +56.60% | 11/11 |
| compiled method static PROPFIND 8 | 931.200 | 404.033 | +56.61% | 11/11 |
| compiled scheme dynamic custom 0 | 554.234 | 239.884 | +56.72% | 11/11 |
| compiled method dynamic HEAD 0 | 532.150 | 230.316 | +56.72% | 11/11 |
| compiled method static GET 1 | 381.533 | 164.967 | +56.76% | 11/11 |
| optional path regular extra keys | 1,432.900 | 618.667 | +56.82% | 11/11 |
| empty | 288.983 | 124.584 | +56.89% | 11/11 |
| compiled scheme dynamic http 0 | 555.950 | 239.350 | +56.95% | 11/11 |
| compiled scheme dynamic https 0 | 555.150 | 238.417 | +57.05% | 11/11 |
| compiled method static POST 8 | 934.700 | 401.334 | +57.06% | 11/11 |
| compiled method static PROPFIND 0 | 266.734 | 114.200 | +57.19% | 11/11 |
| compiled method dynamic PROPFIND 8 | 1,264.600 | 538.900 | +57.39% | 11/11 |
| optional path regular changed | 1,810.450 | 771.117 | +57.41% | 11/11 |
| compiled method dynamic HEAD 32 | 3,299.166 | 1,403.168 | +57.47% | 11/11 |
| parameters regular extra | 1,576.116 | 669.383 | +57.53% | 11/11 |
| authority regular query | 1,268.434 | 537.333 | +57.64% | 11/11 |
| compiled method static GET 8 | 942.700 | 398.900 | +57.69% | 11/11 |
| host compiled plain dynamic 0 | 515.700 | 216.784 | +57.96% | 11/11 |
| cache string boundary | 173.717 | 72.900 | +58.04% | 11/11 |
| compiled method static PROPFIND 32 | 2,737.334 | 1,148.582 | +58.04% | 11/11 |
| host tree requirements | 127,036.321 | 53,176.019 | +58.14% | 11/11 |
| compiled scheme dynamic custom 1 | 694.417 | 290.234 | +58.20% | 11/11 |
| compiled scheme static custom 8 | 1,042.433 | 435.266 | +58.25% | 11/11 |
| compiled method static POST 0 | 271.833 | 113.384 | +58.29% | 11/11 |
| import aliases single 4 | 422.783 | 176.250 | +58.31% | 11/11 |
| compiled scheme static https 8 | 1,045.434 | 435.733 | +58.32% | 11/11 |
| compiled scheme static http 8 | 1,044.866 | 435.166 | +58.35% | 11/11 |
| root | 261.500 | 108.800 | +58.39% | 11/11 |
| unrooted | 313.033 | 130.234 | +58.40% | 11/11 |
| compiled method dynamic POST 8 | 1,265.834 | 526.234 | +58.43% | 11/11 |
| compiled scheme static custom 0 | 299.083 | 124.100 | +58.51% | 11/11 |
| directory | 293.283 | 121.583 | +58.54% | 11/11 |
| compiled scheme dynamic https 1 | 695.784 | 288.184 | +58.58% | 11/11 |
| compiled scheme dynamic http 1 | 700.850 | 289.950 | +58.63% | 11/11 |
| host tree optional | 97,707.534 | 40,338.745 | +58.71% | 11/11 |
| cache string controller | 499.434 | 206.166 | +58.72% | 11/11 |
| query defaults regular disjoint | 1,579.784 | 651.117 | +58.78% | 11/11 |
| compiled method static HEAD 0 | 278.500 | 114.050 | +59.05% | 11/11 |
| compiled method static POST 32 | 2,749.584 | 1,123.584 | +59.14% | 11/11 |
| compiled method dynamic GET 8 | 1,274.266 | 520.534 | +59.15% | 11/11 |
| set requirements absolute | 220.550 | 89.884 | +59.25% | 11/11 |
| compiled scheme static https 0 | 299.184 | 121.700 | +59.32% | 11/11 |
| generated path regular mixed | 1,418.266 | 575.250 | +59.44% | 11/11 |
| encoding regular reserved fragment | 1,319.633 | 533.483 | +59.57% | 11/11 |
| query defaults regular many | 1,534.967 | 616.467 | +59.84% | 11/11 |
| compiled method static GET 32 | 2,748.834 | 1,103.250 | +59.86% | 11/11 |
| import aliases restore 16 | 3,915.334 | 1,569.334 | +59.92% | 11/11 |
| compiled scheme static http 0 | 299.284 | 119.683 | +60.01% | 11/11 |
| static conflict many | 107,094.577 | 42,730.769 | +60.10% | 11/11 |
| compiled scheme static https 32 | 3,083.500 | 1,227.416 | +60.19% | 11/11 |
| compiled scheme static http 32 | 3,095.666 | 1,231.416 | +60.22% | 11/11 |
| compiled scheme dynamic https 8 | 1,387.100 | 551.433 | +60.25% | 11/11 |
| host tree binary | 17,374.333 | 6,906.119 | +60.25% | 11/11 |
| compiled scheme dynamic http 8 | 1,385.700 | 550.334 | +60.28% | 11/11 |
| compiled scheme dynamic custom 8 | 1,387.400 | 550.934 | +60.29% | 11/11 |
| compiled method dynamic PROPFIND 32 | 3,288.584 | 1,302.416 | +60.40% | 11/11 |
| compiled scheme static custom 32 | 3,086.416 | 1,217.916 | +60.54% | 11/11 |
| encoding regular unicode both | 1,947.967 | 766.417 | +60.66% | 11/11 |
| compiled method static GET 0 | 279.784 | 108.733 | +61.14% | 11/11 |
| host compiled host static 0 | 327.033 | 127.083 | +61.14% | 11/11 |
| compiled method dynamic POST 32 | 3,287.668 | 1,266.000 | +61.49% | 11/11 |
| import alias 4 | 533.333 | 202.516 | +62.03% | 11/11 |
| construct wide | 2,446.734 | 927.600 | +62.09% | 11/11 |
| compiled method dynamic GET 32 | 3,306.500 | 1,249.166 | +62.22% | 11/11 |
| compiled scheme dynamic http 32 | 3,634.000 | 1,363.250 | +62.49% | 11/11 |
| text quote end | 4,339.916 | 1,622.584 | +62.61% | 11/11 |
| compiled scheme dynamic https 32 | 3,636.666 | 1,359.166 | +62.63% | 11/11 |
| route chain 4 | 442.867 | 165.400 | +62.65% | 11/11 |
| import single 4 | 475.433 | 176.934 | +62.78% | 11/11 |
| compiled scheme dynamic custom 32 | 3,649.750 | 1,350.416 | +63.00% | 11/11 |
| encoding regular reserved both | 1,754.034 | 643.550 | +63.31% | 11/11 |
| double slash | 353.867 | 129.717 | +63.34% | 11/11 |
| add options wide | 749.000 | 274.133 | +63.40% | 11/11 |
| common prefix group | 3,033.400 | 1,108.200 | +63.47% | 11/11 |
| host tree dynamic | 299,236.641 | 109,182.692 | +63.51% | 11/11 |
| absent chain 4 | 438.266 | 159.000 | +63.72% | 11/11 |
| host tree priorities | 36,857.372 | 13,354.699 | +63.77% | 11/11 |
| host tree utf8 | 34,522.173 | 12,473.295 | +63.87% | 11/11 |
| host tree static | 34,440.442 | 12,439.365 | +63.88% | 11/11 |
| host compiled plain static 0 | 272.550 | 97.934 | +64.07% | 11/11 |
| different | 388.933 | 137.583 | +64.63% | 11/11 |
| backslash | 342.967 | 121.066 | +64.70% | 11/11 |
| host tree methods | 51,541.269 | 18,108.173 | +64.87% | 11/11 |
| host tree localized | 51,956.327 | 18,228.760 | +64.92% | 11/11 |
| host tree defaults | 69,301.821 | 24,175.744 | +65.12% | 11/11 |
| binary | 328.916 | 114.383 | +65.22% | 11/11 |
| optional path compiled six | 1,057.417 | 365.716 | +65.41% | 11/11 |
| generated path regular long | 9,765.600 | 3,359.867 | +65.59% | 11/11 |
| encoding regular mixed fragment | 1,684.717 | 578.833 | +65.64% | 11/11 |
| capture groups host many | 7,361.100 | 2,526.866 | +65.67% | 11/11 |
| prefix order eight | 10,828.660 | 3,714.343 | +65.70% | 11/11 |
| space | 355.050 | 121.284 | +65.84% | 11/11 |
| optional path compiled four | 932.566 | 314.400 | +66.29% | 11/11 |
| query defaults regular numeric | 2,121.917 | 713.083 | +66.39% | 11/11 |
| import aliases overlap 16 | 2,553.533 | 857.133 | +66.43% | 11/11 |
| set requirements single | 174.234 | 58.450 | +66.45% | 11/11 |
| host tree large | 205,238.769 | 68,424.692 | +66.66% | 11/11 |
| parent | 385.900 | 128.516 | +66.70% | 11/11 |
| optional path compiled encoded | 1,340.850 | 445.600 | +66.77% | 11/11 |
| first colon | 393.967 | 128.616 | +67.35% | 11/11 |
| cache string local | 245.583 | 79.933 | +67.45% | 11/11 |
| host tree shared | 66,591.885 | 21,600.962 | +67.56% | 11/11 |
| path wide | 277.250 | 89.316 | +67.78% | 11/11 |
| encoding regular long both | 7,226.534 | 2,326.867 | +67.80% | 11/11 |
| iterate 32 | 4,046.400 | 1,302.266 | +67.82% | 11/11 |
| add requirements mixed | 391.467 | 124.766 | +68.13% | 11/11 |
| optional path compiled several | 1,295.450 | 407.617 | +68.53% | 11/11 |
| optional path compiled prefix | 1,181.500 | 368.600 | +68.80% | 11/11 |
| set defaults named | 163.333 | 50.733 | +68.94% | 11/11 |
| import aliases disjoint 16 | 2,367.200 | 727.267 | +69.28% | 11/11 |
| cache string joined | 995.066 | 305.667 | +69.28% | 11/11 |
| set requirements mixed | 438.100 | 134.150 | +69.38% | 11/11 |
| capture groups path many | 6,841.433 | 2,063.534 | +69.84% | 11/11 |
| cache string page | 407.434 | 122.816 | +69.86% | 11/11 |
| common prefix optional | 3,819.000 | 1,147.367 | +69.96% | 11/11 |
| optional path compiled equal | 748.417 | 224.517 | +70.00% | 11/11 |
| emitted path compiled lookaround | 979.300 | 292.783 | +70.10% | 11/11 |
| import overlap 16 | 2,916.467 | 868.066 | +70.24% | 11/11 |
| optional path compiled two | 833.650 | 247.766 | +70.28% | 11/11 |
| optional path compiled partial | 1,126.400 | 333.100 | +70.43% | 11/11 |
| set defaults packed | 168.466 | 49.733 | +70.48% | 11/11 |
| generated path compiled escaped | 1,312.400 | 387.033 | +70.51% | 11/11 |
| parameters compiled default | 1,084.900 | 318.700 | +70.62% | 10/11 |
| emitted path compiled spaces | 1,117.817 | 327.117 | +70.74% | 11/11 |
| query defaults regular changed | 2,170.484 | 634.567 | +70.76% | 11/11 |
| host compiled mixed static 8 | 1,077.116 | 313.467 | +70.90% | 11/11 |
| optional path compiled string | 746.283 | 215.616 | +71.11% | 11/11 |
| optional path compiled custom | 756.483 | 218.383 | +71.13% | 11/11 |
| host compiled vars static 8 | 1,076.800 | 310.683 | +71.15% | 11/11 |
| emitted path compiled dot | 1,053.200 | 303.250 | +71.21% | 11/11 |
| parameters compiled partial | 1,069.817 | 307.484 | +71.26% | 11/11 |
| import priority 16 | 2,765.200 | 794.467 | +71.27% | 11/11 |
| optional path compiled one | 740.433 | 212.133 | +71.35% | 11/11 |
| new requirements wide | 4,824.119 | 1,372.862 | +71.54% | 11/11 |
| parameters compiled nine | 2,908.150 | 826.867 | +71.57% | 11/11 |
| partial | 426.533 | 121.067 | +71.62% | 11/11 |
| encoding compiled unicode both | 1,395.784 | 392.633 | +71.87% | 11/11 |
| import aliases hide 64 | 22,115.385 | 6,216.077 | +71.89% | 11/11 |
| optional path compiled required | 1,119.717 | 314.150 | +71.94% | 11/11 |
| emitted path compiled suffix | 1,299.884 | 364.334 | +71.97% | 11/11 |
| import aliases overlap 1024 | 141,171.222 | 39,504.667 | +72.02% | 11/11 |
| sibling | 350.000 | 97.116 | +72.25% | 11/11 |
| optional context compiled overridden | 816.750 | 225.933 | +72.34% | 11/11 |
| generated path compiled reserved | 1,227.767 | 338.267 | +72.45% | 11/11 |
| encoding regular reserved query | 1,911.700 | 523.134 | +72.64% | 11/11 |
| optional path compiled mixed | 1,362.950 | 372.617 | +72.66% | 11/11 |
| encoding compiled long both | 7,083.667 | 1,936.534 | +72.66% | 11/11 |
| static conflict large | 358,663.462 | 97,967.923 | +72.69% | 11/11 |
| encoding compiled binary both | 1,344.633 | 367.000 | +72.71% | 11/11 |
| authority compiled tenant | 1,084.816 | 294.650 | +72.84% | 11/11 |
| optional path compiled provided | 985.900 | 267.650 | +72.85% | 11/11 |
| optional context compiled unicode | 923.783 | 250.717 | +72.86% | 11/11 |
| emitted path compiled letters | 942.067 | 255.050 | +72.93% | 11/11 |
| optional path compiled inner | 1,267.283 | 342.234 | +72.99% | 11/11 |
| encoding regular long fragment | 4,021.867 | 1,084.333 | +73.04% | 11/11 |
| emitted path compiled optional | 1,055.284 | 282.250 | +73.25% | 11/11 |
| import aliases overlap 64 | 8,954.865 | 2,379.545 | +73.43% | 11/11 |
| import disjoint 16 | 2,754.333 | 731.800 | +73.43% | 11/11 |
| encoding regular long query | 4,085.933 | 1,085.000 | +73.45% | 11/11 |
| optional context compiled default | 803.883 | 212.400 | +73.58% | 11/11 |
| optional context compiled cast | 815.117 | 214.133 | +73.73% | 11/11 |
| optional path compiled query | 1,132.834 | 297.483 | +73.74% | 11/11 |
| parameters compiled host | 1,338.350 | 351.400 | +73.74% | 11/11 |
| import aliases overlap 256 | 34,716.872 | 9,084.385 | +73.83% | 11/11 |
| optional context compiled identical | 808.933 | 211.116 | +73.90% | 11/11 |
| parameters compiled query | 1,340.017 | 348.784 | +73.97% | 11/11 |
| route chain 8 | 919.884 | 238.567 | +74.07% | 11/11 |
| generated path compiled long | 9,672.600 | 2,499.800 | +74.16% | 11/11 |
| parameters compiled eight | 2,643.867 | 682.984 | +74.17% | 11/11 |
| other colon | 407.550 | 104.900 | +74.26% | 11/11 |
| optional context compiled explicit | 1,055.483 | 270.200 | +74.40% | 11/11 |
| emitted path compiled escaped | 1,212.717 | 309.883 | +74.45% | 11/11 |
| replace 32 | 6,428.400 | 1,631.666 | +74.62% | 11/11 |
| absent chain 8 | 912.633 | 230.000 | +74.80% | 11/11 |
| optional context compiled query | 1,300.667 | 327.033 | +74.86% | 11/11 |
| parameters compiled four | 1,612.383 | 403.783 | +74.96% | 11/11 |
| emitted path compiled slug | 933.600 | 233.766 | +74.96% | 11/11 |
| generated path compiled hidden | 1,347.667 | 337.017 | +74.99% | 11/11 |
| query defaults compiled empty | 946.883 | 236.417 | +75.03% | 11/11 |
| emitted path compiled slash | 1,033.800 | 257.617 | +75.08% | 11/11 |
| emitted path compiled host | 1,318.533 | 327.533 | +75.16% | 11/11 |
| cache export defaults | 874.049 | 217.037 | +75.17% | 11/11 |
| generated path compiled dots | 928.683 | 230.466 | +75.18% | 11/11 |
| parameters compiled one | 962.517 | 238.167 | +75.26% | 11/11 |
| cache export sparse | 813.667 | 200.800 | +75.32% | 11/11 |
| add requirements packed | 459.183 | 113.250 | +75.34% | 11/11 |
| parameters compiled reverse | 1,244.150 | 306.500 | +75.36% | 11/11 |
| parameters compiled locale | 1,318.666 | 323.517 | +75.47% | 10/11 |
| emitted path compiled several | 1,816.766 | 444.767 | +75.52% | 11/11 |
| parameters compiled override | 925.466 | 225.283 | +75.66% | 11/11 |
| import aliases restore 64 | 21,664.795 | 5,271.904 | +75.67% | 11/11 |
| parameters compiled two | 1,213.217 | 295.083 | +75.68% | 11/11 |
| localized compiled base 1 | 627.983 | 152.366 | +75.74% | 11/11 |
| emitted path compiled number | 951.300 | 230.717 | +75.75% | 11/11 |
| authority compiled ipv6 | 1,086.417 | 261.884 | +75.89% | 11/11 |
| import overlap 1024 | 166,537.000 | 40,051.000 | +75.95% | 11/11 |
| localized compiled other 1 | 704.700 | 168.900 | +76.03% | 11/11 |
| generated path compiled plain | 944.500 | 225.400 | +76.14% | 11/11 |
| query defaults compiled loose | 1,118.833 | 266.767 | +76.16% | 11/11 |
| emitted path compiled string | 921.133 | 219.617 | +76.16% | 11/11 |
| compile aliases 32 | 93,114.500 | 22,177.000 | +76.18% | 11/11 |
| cache string late | 1,361.168 | 323.250 | +76.25% | 11/11 |
| optional path compiled changed | 1,705.283 | 403.917 | +76.31% | 11/11 |
| import resource 16 | 1,490.200 | 349.734 | +76.53% | 11/11 |
| encoding compiled plain both | 1,232.250 | 288.300 | +76.60% | 11/11 |
| localized compiled other 16 | 703.617 | 164.484 | +76.62% | 11/11 |
| query defaults compiled same | 1,101.533 | 257.300 | +76.64% | 11/11 |
| localized compiled exact 16 | 772.366 | 179.467 | +76.76% | 11/11 |
| generated path compiled static | 607.767 | 141.217 | +76.76% | 11/11 |
| optional context compiled changed | 1,044.900 | 242.767 | +76.77% | 11/11 |
| localized compiled exact 512 | 771.584 | 179.066 | +76.79% | 11/11 |
| authority compiled no host | 618.933 | 143.617 | +76.80% | 11/11 |
| localized compiled base 16 | 633.983 | 147.050 | +76.81% | 11/11 |
| authority compiled no scheme | 656.166 | 152.116 | +76.82% | 11/11 |
| parameters compiled fixed | 606.083 | 140.500 | +76.82% | 11/11 |
| localized compiled alias 16 | 764.150 | 177.067 | +76.83% | 11/11 |
| localized compiled exact 1 | 774.883 | 178.667 | +76.94% | 11/11 |
| localized compiled regional 16 | 765.917 | 176.583 | +76.94% | 11/11 |
| localized compiled regional 512 | 764.550 | 176.267 | +76.95% | 11/11 |
| set requirements packed | 512.800 | 118.083 | +76.97% | 11/11 |
| localized compiled alias 512 | 764.900 | 175.967 | +76.99% | 11/11 |
| localized compiled alias 1 | 762.183 | 175.084 | +77.03% | 11/11 |
| set requirements wide | 4,325.853 | 992.253 | +77.06% | 11/11 |
| query defaults compiled explicit | 1,467.500 | 336.516 | +77.07% | 11/11 |
| authority compiled http | 692.550 | 158.783 | +77.07% | 11/11 |
| authority compiled plain | 616.450 | 141.000 | +77.13% | 11/11 |
| authority compiled https | 687.334 | 157.100 | +77.14% | 11/11 |
| import aliases disjoint 1024 | 132,509.222 | 30,259.222 | +77.16% | 11/11 |
| import overlap 64 | 10,461.000 | 2,388.622 | +77.17% | 11/11 |
| localized compiled other 512 | 703.434 | 160.467 | +77.19% | 11/11 |
| import aliases disjoint 64 | 8,298.615 | 1,889.423 | +77.23% | 11/11 |
| localized compiled base 512 | 634.133 | 144.283 | +77.25% | 11/11 |
| import aliases disjoint 256 | 32,495.718 | 7,392.103 | +77.25% | 11/11 |
| query defaults compiled nested | 1,468.334 | 333.867 | +77.26% | 11/11 |
| encoding compiled mixed fragment | 1,094.350 | 248.633 | +77.28% | 11/11 |
| localized compiled regional 1 | 764.450 | 173.450 | +77.31% | 11/11 |
| authority compiled custom | 669.950 | 152.000 | +77.31% | 11/11 |
| optional context compiled root | 734.767 | 166.550 | +77.33% | 11/11 |
| optional path compiled index | 620.300 | 140.334 | +77.38% | 11/11 |
| localized compiled multi 512 | 857.100 | 193.233 | +77.45% | 11/11 |
| authority compiled network | 678.317 | 152.784 | +77.48% | 11/11 |
| parameters compiled extra | 1,361.400 | 305.450 | +77.56% | 11/11 |
| localized compiled missing 1 | 696.367 | 156.000 | +77.60% | 11/11 |
| authority compiled port | 746.166 | 166.900 | +77.63% | 11/11 |
| query defaults compiled many | 1,331.666 | 297.733 | +77.64% | 11/11 |
| optional path compiled important | 931.733 | 208.250 | +77.65% | 11/11 |
| query defaults compiled numeric | 1,468.700 | 328.234 | +77.65% | 11/11 |
| deep parent | 994.533 | 221.466 | +77.73% | 11/11 |
| authority compiled network port | 743.017 | 164.900 | +77.81% | 11/11 |
| authority compiled secure | 749.650 | 166.283 | +77.82% | 11/11 |
| optional path compiled root | 657.650 | 145.867 | +77.82% | 11/11 |
| localized compiled parent 512 | 843.650 | 186.616 | +77.88% | 11/11 |
| optional path compiled extra | 1,158.033 | 255.883 | +77.90% | 11/11 |
| all 32 | 3,525.333 | 776.533 | +77.97% | 11/11 |
| localized compiled parent 16 | 847.434 | 186.616 | +77.98% | 11/11 |
| localized compiled multi 16 | 858.134 | 188.700 | +78.01% | 11/11 |
| localized compiled missing 16 | 695.883 | 152.950 | +78.02% | 11/11 |
| localized compiled alias parent 512 | 837.083 | 183.450 | +78.08% | 11/11 |
| authority compiled required | 783.733 | 171.700 | +78.09% | 11/11 |
| localized compiled multi 1 | 858.867 | 188.134 | +78.10% | 11/11 |
| localized compiled alias parent 16 | 839.967 | 183.500 | +78.15% | 11/11 |
| encoding compiled mixed both | 1,902.983 | 415.317 | +78.18% | 11/11 |
| encoding compiled unicode fragment | 1,084.017 | 236.200 | +78.21% | 11/11 |
| optional context compiled null | 783.033 | 170.600 | +78.21% | 11/11 |
| encoding compiled mixed query | 1,125.117 | 245.050 | +78.22% | 11/11 |
| import overlap 256 | 40,778.846 | 8,857.923 | +78.28% | 11/11 |
| localized compiled parent 1 | 858.050 | 184.417 | +78.51% | 11/11 |
| localized compiled alias parent 1 | 844.667 | 181.067 | +78.56% | 11/11 |
| localized compiled missing 512 | 698.350 | 149.400 | +78.61% | 11/11 |
| authority compiled blog | 792.583 | 169.383 | +78.63% | 11/11 |
| optional path compiled context | 969.033 | 206.950 | +78.64% | 11/11 |
| parameters compiled context | 912.616 | 194.483 | +78.69% | 11/11 |
| encoding compiled binary fragment | 1,073.916 | 227.867 | +78.78% | 11/11 |
| query defaults compiled mixed | 1,425.867 | 302.400 | +78.79% | 11/11 |
| localized compiled fallback 1 | 772.667 | 163.850 | +78.79% | 11/11 |
| optional path compiled empty | 691.500 | 145.967 | +78.89% | 11/11 |
| optional context compiled important | 992.100 | 209.300 | +78.90% | 11/11 |
| localized compiled fallback 16 | 768.517 | 160.683 | +79.09% | 11/11 |
| optional context compiled important override | 997.300 | 207.850 | +79.16% | 11/11 |
| prefix order nested | 57,706.731 | 11,815.705 | +79.52% | 11/11 |
| add defaults wide | 777.333 | 159.000 | +79.55% | 11/11 |
| localized compiled fallback 512 | 774.317 | 157.967 | +79.60% | 11/11 |
| encoding compiled plain fragment | 1,009.450 | 205.750 | +79.62% | 11/11 |
| encoding compiled unicode query | 1,115.900 | 227.300 | +79.63% | 11/11 |
| prefix order last | 38,561.510 | 7,847.510 | +79.65% | 11/11 |
| add requirements wide | 4,132.346 | 840.946 | +79.65% | 11/11 |
| import aliases hide 256 | 108,846.154 | 22,092.949 | +79.70% | 11/11 |
| cache export sequential | 460.234 | 93.137 | +79.76% | 11/11 |
| query defaults compiled changed | 1,417.950 | 286.650 | +79.78% | 11/11 |
| prefix order dynamic | 38,391.000 | 7,699.877 | +79.94% | 11/11 |
| query defaults compiled one | 1,028.334 | 204.800 | +80.08% | 11/11 |
| host compiled host static 8 | 799.716 | 157.634 | +80.29% | 11/11 |
| cycle 128 | 49,868.421 | 9,828.947 | +80.29% | 11/11 |
| cache string binary | 835.934 | 163.816 | +80.40% | 11/11 |
| prefix order middle | 40,412.415 | 7,870.748 | +80.52% | 11/11 |
| import aliases single 16 | 1,160.267 | 225.333 | +80.58% | 11/11 |
| import disjoint 64 | 9,868.590 | 1,893.160 | +80.82% | 11/11 |
| import disjoint 1024 | 158,106.444 | 30,268.444 | +80.86% | 11/11 |
| encoding compiled long fragment | 3,914.466 | 749.200 | +80.86% | 11/11 |
| prefix order wide | 36,600.962 | 6,900.641 | +81.15% | 11/11 |
| common prefix wide | 36,670.135 | 6,892.897 | +81.20% | 11/11 |
| generated path compiled mixed | 1,325.250 | 248.834 | +81.22% | 11/11 |
| cache string multibyte | 905.912 | 169.667 | +81.27% | 11/11 |
| prefix order first | 42,061.789 | 7,871.884 | +81.28% | 11/11 |
| query defaults compiled fragment | 2,058.917 | 384.816 | +81.31% | 11/11 |
| encoding compiled long query | 3,976.134 | 743.000 | +81.31% | 11/11 |
| cache string early | 1,366.082 | 253.750 | +81.42% | 11/11 |
| prefix order parent | 44,883.761 | 8,322.159 | +81.46% | 11/11 |
| cache export entry | 1,706.000 | 314.190 | +81.58% | 11/11 |
| generated path compiled literal | 1,287.166 | 235.884 | +81.67% | 11/11 |
| prefix order group | 42,671.797 | 7,797.399 | +81.73% | 11/11 |
| authority compiled query | 1,200.334 | 218.434 | +81.80% | 11/11 |
| prefix order class | 42,931.159 | 7,795.290 | +81.84% | 11/11 |
| cache export generator | 2,398.536 | 429.486 | +82.09% | 11/11 |
| encoding compiled reserved both | 1,649.967 | 295.117 | +82.11% | 11/11 |
| import disjoint 256 | 38,696.590 | 6,877.154 | +82.23% | 11/11 |
| prefix order bytes | 46,390.094 | 8,237.623 | +82.24% | 11/11 |
| prefix order utf8 | 46,878.928 | 8,291.065 | +82.31% | 11/11 |
| import aliases restore 256 | 108,014.974 | 19,071.564 | +82.34% | 11/11 |
| import alias 16 | 1,421.333 | 250.466 | +82.38% | 11/11 |
| prefix order escape | 46,942.029 | 8,255.739 | +82.41% | 11/11 |
| prefix order barrier | 42,347.529 | 7,382.246 | +82.57% | 11/11 |
| cache export matcher | 28,028.577 | 4,881.410 | +82.58% | 11/11 |
| import aliases hide 1024 | 571,375.000 | 99,430.556 | +82.60% | 11/11 |
| cache export aliases | 11,348.521 | 1,927.958 | +83.01% | 11/11 |
| import single 16 | 1,363.600 | 225.266 | +83.48% | 11/11 |
| host compiled mixed static 32 | 2,471.067 | 406.384 | +83.55% | 11/11 |
| host compiled vars static 32 | 2,470.616 | 402.983 | +83.69% | 11/11 |
| encoding compiled reserved query | 1,248.433 | 200.400 | +83.95% | 11/11 |
| import aliases restore 1024 | 564,824.111 | 87,837.889 | +84.45% | 11/11 |
| query defaults compiled disjoint | 1,844.333 | 283.483 | +84.63% | 11/11 |
| new requirements plain | 3,678.551 | 556.756 | +84.86% | 11/11 |
| import priority 64 | 17,059.827 | 2,522.705 | +85.21% | 11/11 |
| authority compiled fragment | 1,666.300 | 246.317 | +85.22% | 11/11 |
| optional path compiled extra keys | 1,858.516 | 272.533 | +85.34% | 11/11 |
| encoding compiled binary query | 1,540.600 | 217.500 | +85.88% | 11/11 |
| parameters compiled fixed query | 1,577.016 | 203.300 | +87.11% | 11/11 |
| cache string path | 1,607.572 | 206.832 | +87.13% | 11/11 |
| cache string regex | 1,533.750 | 196.334 | +87.20% | 11/11 |
| route chain 32 | 5,433.359 | 688.301 | +87.33% | 11/11 |
| encoding compiled plain query | 1,580.000 | 199.900 | +87.35% | 11/11 |
| cache export ids | 2,588.538 | 326.529 | +87.39% | 11/11 |
| add requirements plain | 2,901.311 | 365.385 | +87.41% | 11/11 |
| cache export long | 1,614.384 | 202.867 | +87.43% | 11/11 |
| absent chain 32 | 4,777.378 | 592.013 | +87.61% | 11/11 |
| encoding compiled reserved fragment | 1,670.433 | 206.683 | +87.63% | 11/11 |
| prefix order alphabet | 89,864.583 | 11,024.302 | +87.73% | 11/11 |
| host compiled host static 32 | 2,169.117 | 259.633 | +88.03% | 11/11 |
| iterate 256 | 77,130.885 | 8,443.372 | +89.05% | 11/11 |
| cache string defaults | 2,457.581 | 255.415 | +89.61% | 11/11 |
| import resource 64 | 5,190.974 | 510.417 | +90.17% | 11/11 |
| cache string large | 4,661.000 | 450.959 | +90.32% | 11/11 |
| import priority 256 | 89,879.282 | 8,663.462 | +90.36% | 11/11 |
| cache string localized | 3,559.096 | 340.346 | +90.44% | 11/11 |
| import aliases single 64 | 4,276.442 | 386.218 | +90.97% | 11/11 |
| deep common | 3,352.116 | 293.533 | +91.24% | 11/11 |
| iterate 1024 | 409,725.895 | 35,756.579 | +91.27% | 11/11 |
| replace 256 | 134,270.295 | 11,414.000 | +91.50% | 11/11 |
| import priority 1024 | 490,176.000 | 41,083.333 | +91.62% | 11/11 |
| import alias 64 | 5,116.718 | 402.244 | +92.14% | 11/11 |
| cycle 512 | 528,654.200 | 40,929.100 | +92.26% | 11/11 |
| import single 64 | 5,063.833 | 385.417 | +92.39% | 11/11 |
| set defaults wide | 986.267 | 74.733 | +92.42% | 11/11 |
| replace 1024 | 634,611.842 | 48,032.895 | +92.43% | 11/11 |
| compile aliases 128 | 2,704,041.500 | 199,416.750 | +92.63% | 11/11 |
| import aliases single 1024 | 68,166.667 | 4,657.444 | +93.17% | 11/11 |
| all 256 | 73,791.141 | 4,950.321 | +93.29% | 11/11 |
| import aliases single 256 | 16,253.205 | 1,069.436 | +93.42% | 11/11 |
| import resource 256 | 19,588.692 | 1,164.513 | +94.06% | 11/11 |
| import single 1024 | 81,088.000 | 4,486.111 | +94.47% | 11/11 |
| import resource 1024 | 80,833.333 | 4,449.111 | +94.50% | 11/11 |
| import single 256 | 19,429.487 | 1,060.897 | +94.54% | 11/11 |
| set requirements plain | 3,190.840 | 173.077 | +94.58% | 11/11 |
| import alias 256 | 19,505.333 | 1,010.692 | +94.82% | 11/11 |
| absent chain 128 | 39,782.895 | 2,030.684 | +94.90% | 11/11 |
| route chain 128 | 48,217.105 | 2,396.895 | +95.03% | 11/11 |
| all 1024 | 394,318.000 | 18,962.737 | +95.19% | 11/11 |
| common prefix long | 47,003.500 | 2,204.567 | +95.31% | 11/11 |
| import alias 1024 | 80,194.444 | 3,458.333 | +95.69% | 11/11 |
| route chain 512 | 517,850.000 | 9,141.700 | +98.23% | 11/11 |
| absent chain 512 | 513,979.200 | 8,837.500 | +98.28% | 11/11 |

</details>

### kernel-events

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-events.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| observed | 3,568.084 | 3,095.633 | +13.24% | 8/11 |
| all | 3,847.683 | 3,265.500 | +15.13% | 10/11 |
| response | 3,211.817 | 2,323.434 | +27.66% | 10/11 |
| controller | 3,328.200 | 2,315.100 | +30.44% | 11/11 |
| exception | 4,257.583 | 2,854.850 | +32.95% | 11/11 |
| plain | 2,990.566 | 1,866.667 | +37.58% | 10/11 |
| nested | 6,516.134 | 3,846.633 | +40.97% | 11/11 |
| early | 1,557.850 | 886.850 | +43.07% | 11/11 |

</details>

### kernel-controllers

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-controllers.json)

<details>
<summary>All 11 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| method | 518.917 | 515.167 | +0.72% | 8/11 |
| class | 313.966 | 304.350 | +3.06% | 11/11 |
| class pair | 297.850 | 286.083 | +3.95% | 11/11 |
| pair | 234.366 | 220.183 | +6.05% | 11/11 |
| allowed | 303.867 | 283.650 | +6.65% | 10/11 |
| invokable | 186.984 | 173.483 | +7.22% | 10/11 |
| closure | 180.516 | 167.150 | +7.40% | 10/11 |
| function | 176.683 | 163.366 | +7.54% | 11/11 |
| flag false | 185.267 | 165.400 | +10.72% | 10/11 |
| missing | 57.633 | 50.167 | +12.96% | 10/11 |
| null | 63.050 | 49.917 | +20.83% | 10/11 |

</details>

### kernel-arguments

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-arguments.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| skip variadic | 49.034 | 48.817 | +0.44% | 7/11 |
| missing | 96.567 | 89.500 | +7.32% | 11/11 |
| shadowed | 70.333 | 65.116 | +7.42% | 10/11 |
| empty | 89.367 | 76.367 | +14.55% | 11/11 |
| request | 106.933 | 87.750 | +17.94% | 11/11 |
| other class | 146.116 | 118.984 | +18.57% | 10/11 |
| nullable | 148.600 | 111.967 | +24.65% | 11/11 |
| stringify | 195.083 | 140.283 | +28.09% | 10/11 |
| controller | 4,580.767 | 3,236.117 | +29.35% | 11/11 |
| untyped | 166.633 | 111.566 | +33.05% | 11/11 |
| union | 175.900 | 115.734 | +34.20% | 10/11 |
| string | 191.400 | 113.366 | +40.77% | 10/11 |
| object | 209.300 | 121.467 | +41.97% | 10/11 |
| keys | 140.116 | 77.100 | +44.97% | 11/11 |
| variadic | 140.566 | 77.066 | +45.17% | 10/11 |
| bool | 232.067 | 119.067 | +48.69% | 11/11 |
| padded | 280.950 | 129.400 | +53.94% | 11/11 |
| negative | 277.534 | 126.566 | +54.40% | 11/11 |
| float text | 288.584 | 130.766 | +54.69% | 11/11 |
| float | 258.216 | 113.733 | +55.95% | 11/11 |
| int | 258.617 | 112.817 | +56.38% | 11/11 |

</details>

### kernel-optional-arguments

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-optional-arguments.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| concrete shadow | 129.550 | 119.783 | +7.54% | 9/11 |
| other class | 88.817 | 80.584 | +9.27% | 8/11 |
| no session | 52.800 | 45.750 | +13.35% | 10/11 |
| shadowed | 114.866 | 98.650 | +14.12% | 8/11 |
| object | 84.067 | 62.467 | +25.69% | 9/11 |
| array | 81.634 | 60.600 | +25.77% | 11/11 |
| null | 81.883 | 60.534 | +26.07% | 11/11 |
| scalar | 81.933 | 60.550 | +26.10% | 11/11 |
| concrete | 218.200 | 145.417 | +33.36% | 8/11 |
| nullable | 92.550 | 60.267 | +34.88% | 9/11 |
| ready | 205.066 | 132.234 | +35.52% | 8/11 |
| untyped | 63.616 | 40.350 | +36.57% | 9/11 |
| none | 78.216 | 40.267 | +48.52% | 10/11 |
| variadic | 92.667 | 40.267 | +56.55% | 11/11 |

</details>

### kernel-exception-status

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-exception-status.json)

<details>
<summary>All 16 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| client | 3,475.150 | 2,711.200 | +21.98% | 11/11 |
| http | 4,240.283 | 3,184.533 | +24.90% | 11/11 |
| server | 3,568.534 | 2,645.817 | +25.86% | 11/11 |
| redirect | 3,511.633 | 2,575.017 | +26.67% | 10/11 |
| http redirect | 3,549.950 | 2,570.983 | +27.58% | 11/11 |
| created | 3,547.200 | 2,558.950 | +27.86% | 10/11 |
| permanent | 3,499.833 | 2,502.683 | +28.49% | 10/11 |
| ok | 3,781.616 | 2,700.317 | +28.59% | 10/11 |
| not modified | 3,684.383 | 2,612.950 | +29.08% | 10/11 |
| allowed | 3,665.634 | 2,580.100 | +29.61% | 10/11 |
| temporary | 3,635.600 | 2,552.917 | +29.78% | 10/11 |
| replaced | 4,339.616 | 3,020.167 | +30.40% | 11/11 |
| multiple | 3,935.234 | 2,697.050 | +31.46% | 10/11 |
| json | 3,806.466 | 2,580.317 | +32.21% | 11/11 |
| subrequest | 3,801.550 | 2,560.584 | +32.64% | 11/11 |
| empty | 3,798.516 | 2,553.200 | +32.78% | 10/11 |

</details>

### kernel-resolver-chain

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-resolver-chain.json)

<details>
<summary>All 19 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| default | 1,763.967 | 1,666.200 | +5.54% | 8/11 |
| custom fallback | 1,308.133 | 1,225.967 | +6.28% | 9/11 |
| variadic | 1,602.633 | 1,455.550 | +9.18% | 10/11 |
| named key | 1,249.267 | 1,074.650 | +13.98% | 10/11 |
| nullable | 1,116.233 | 905.567 | +18.87% | 8/11 |
| with tail | 2,447.967 | 1,981.100 | +19.07% | 10/11 |
| request | 1,255.250 | 920.483 | +26.67% | 11/11 |
| custom first | 1,000.584 | 700.100 | +30.03% | 10/11 |
| int | 1,361.550 | 929.467 | +31.73% | 11/11 |
| partial | 4,173.533 | 2,819.617 | +32.44% | 10/11 |
| typed | 3,110.917 | 1,980.533 | +36.34% | 8/11 |
| four | 4,132.734 | 2,505.500 | +39.37% | 10/11 |
| one | 1,056.550 | 563.000 | +46.71% | 10/11 |
| custom next | 1,059.366 | 542.333 | +48.81% | 11/11 |
| method | 2,009.900 | 1,017.167 | +49.39% | 11/11 |
| invokable | 2,296.367 | 1,000.967 | +56.41% | 10/11 |
| zero | 292.816 | 125.200 | +57.24% | 11/11 |
| three | 2,735.583 | 1,139.200 | +58.36% | 10/11 |
| cache | 2,414.366 | 935.450 | +61.25% | 11/11 |

</details>

### kernel-named-arguments

HttpKernel · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-named-arguments.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| zero | 100.333 | 103.817 | -3.47% | 2/11 |
| cached | 30.817 | 31.450 | -2.05% | 1/11 |
| object default | 255.600 | 253.500 | +0.82% | 7/11 |
| internal | 214.217 | 163.633 | +23.61% | 9/11 |
| first class | 199.184 | 145.266 | +27.07% | 10/11 |
| invokable | 199.066 | 144.917 | +27.20% | 11/11 |
| one | 198.917 | 144.417 | +27.40% | 11/11 |
| method | 199.183 | 142.400 | +28.51% | 10/11 |
| keyed tail | 296.033 | 197.283 | +33.36% | 11/11 |
| variadic | 282.100 | 186.950 | +33.73% | 11/11 |
| static | 281.867 | 170.716 | +39.43% | 11/11 |
| references | 284.783 | 171.617 | +39.74% | 11/11 |
| empty tail | 267.434 | 160.133 | +40.12% | 11/11 |
| supplied | 264.667 | 154.066 | +41.79% | 11/11 |
| inherited | 325.083 | 174.700 | +46.26% | 11/11 |
| defaults | 322.333 | 169.466 | +47.43% | 11/11 |
| three | 326.767 | 160.867 | +50.77% | 10/11 |
| sparse | 338.183 | 152.100 | +55.02% | 10/11 |

</details>

### kernel-metadata

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-metadata.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| method | 833.950 | 755.883 | +9.36% | 8/11 |
| closure | 1,328.966 | 1,199.817 | +9.72% | 8/11 |
| mixed | 1,182.883 | 989.316 | +16.36% | 9/11 |
| defaults | 881.983 | 702.616 | +20.34% | 10/11 |
| attribute | 890.267 | 691.300 | +22.35% | 9/11 |
| variadic | 1,675.517 | 1,245.067 | +25.69% | 8/11 |
| six | 1,731.400 | 1,249.634 | +27.83% | 10/11 |
| three | 1,064.900 | 717.583 | +32.61% | 11/11 |
| function | 501.250 | 313.917 | +37.37% | 10/11 |
| invokable | 828.100 | 514.367 | +37.89% | 11/11 |
| one | 608.283 | 350.600 | +42.36% | 10/11 |
| named | 542.833 | 299.917 | +44.75% | 11/11 |
| zero | 322.067 | 126.567 | +60.70% | 11/11 |
| empty closure | 227.367 | 55.950 | +75.39% | 11/11 |

</details>

### config-resources

Config · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-resources.json)

<details>
<summary>All 12 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| resources write | 1,162,605.000 | 1,194,691.680 | -2.76% | 3/11 |
| resources stale | 29,758.000 | 29,196.500 | +1.89% | 7/11 |
| resources select | 31,286.500 | 29,571.164 | +5.48% | 10/11 |
| resources skip | 31,090.500 | 29,080.000 | +6.47% | 11/11 |
| resources fresh | 33,915.164 | 30,214.836 | +10.91% | 11/11 |
| resources exists | 36,936.336 | 32,080.000 | +13.15% | 10/11 |
| resources nested | 25,840.600 | 16,627.900 | +35.65% | 11/11 |
| resources file | 313.517 | 186.933 | +40.38% | 10/11 |
| resources wide | 19,947.600 | 11,820.450 | +40.74% | 11/11 |
| resources private | 21,216.517 | 11,413.067 | +46.21% | 11/11 |
| resources public | 3,499.250 | 1,299.783 | +62.86% | 11/11 |
| resources empty | 154.300 | 54.617 | +64.60% | 11/11 |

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

DependencyInjection · 2026-12-30 · [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-service.json)

<details>
<summary>All 20 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| binary | 36.362 | 31.351 | +13.78% | 15/15 |
| overlap | 36.515 | 31.028 | +15.03% | 15/15 |
| shared | 36.734 | 30.969 | +15.69% | 15/15 |
| default shared | 36.430 | 29.083 | +20.17% | 15/15 |
| lazy | 240.877 | 186.432 | +22.60% | 15/15 |
| declared | 239.073 | 182.777 | +23.55% | 15/15 |
| default declared | 238.217 | 178.558 | +25.04% | 15/15 |
| aliased factory | 105.756 | 78.419 | +25.85% | 15/15 |
| factory | 105.198 | 75.853 | +27.89% | 15/15 |
| numeric | 57.655 | 38.371 | +33.45% | 15/15 |
| alias | 58.930 | 39.212 | +33.46% | 15/15 |
| default alias | 59.251 | 37.900 | +36.04% | 15/15 |
| self | 60.484 | 37.863 | +37.40% | 15/15 |
| own | 60.628 | 33.774 | +44.29% | 15/15 |
| default own | 60.862 | 31.605 | +48.07% | 15/15 |
| missing | 174.455 | 43.386 | +75.13% | 15/15 |
| skipped | 174.469 | 42.056 | +75.89% | 15/15 |
| unknown | 172.841 | 41.261 | +76.13% | 15/15 |
| null | 172.889 | 39.414 | +77.20% | 15/15 |
| empty | 167.536 | 33.743 | +79.86% | 15/15 |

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

EventDispatcher · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/dispatcher-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| compiledEmpty | 72.938 | 73.025 | 73.267 | -0.45% | 2/11 |
| compiledStoppable | 135.342 | 136.662 | 135.646 | -0.22% | 6/11 |
| compiledFourListeners | 247.896 | 243.488 | 245.325 | +1.04% | 10/11 |
| compiledListener | 120.596 | 123.996 | 113.317 | +6.04% | 10/11 |
| compiledStopped | 104.088 | 105.375 | 94.492 | +9.22% | 11/11 |
| singleListener | 146.300 | 195.342 | 123.367 | +15.68% | 10/11 |

</details>

### foundation-calls

HttpFoundation · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/foundation-calls.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| streamJsonNumbers1000 | 110,366.650 | 110,637.500 | 110,470.800 | -0.09% | 5/11 |
| eventStreamEmpty | 55.796 | 55.842 | 55.696 | +0.18% | 8/11 |
| eventStreamThree | 224.546 | 225.642 | 223.904 | +0.29% | 8/11 |
| streamJsonStrings1000 | 116,045.850 | 115,706.250 | 115,491.650 | +0.48% | 8/11 |
| duplicateFileError | 1,398.579 | 1,424.646 | 1,383.908 | +1.05% | 8/11 |
| streamJsonEmptyArrays1000 | 273,987.500 | 284,929.150 | 266,229.150 | +2.83% | 9/11 |
| streamJsonText1000 | 1,088,977.100 | 1,101,310.400 | 1,015,356.250 | +6.76% | 10/11 |
| responseMultiHeaders | 1,546.812 | 1,555.092 | 1,421.250 | +8.12% | 10/11 |
| parameterHookedArray | 118.629 | 137.054 | 104.771 | +11.68% | 10/11 |
| duplicateSubclass | 1,244.554 | 1,338.342 | 1,092.321 | +12.23% | 9/11 |
| parameterHookedError | 421.212 | 499.238 | 354.163 | +15.92% | 10/11 |
| responseHeaders | 783.117 | 781.562 | 656.471 | +16.17% | 10/11 |
| sessionAttributeGet | 237.933 | 250.192 | 193.154 | +18.82% | 10/11 |
| streamJsonObjects1000 | 709,320.850 | 715,902.100 | 568,310.400 | +19.88% | 10/11 |
| streamJsonMap1000 | 570,995.850 | 581,991.650 | 428,881.250 | +24.89% | 10/11 |
| streamJson1000 | 499,008.300 | 515,520.850 | 371,918.750 | +25.47% | 10/11 |
| ipSubnetHit | 262.617 | 269.500 | 174.262 | +33.64% | 11/11 |
| ipSubnetMiss | 270.283 | 275.825 | 169.317 | +37.36% | 10/11 |
| responseCookies | 3,280.375 | 3,310.042 | 1,969.188 | +39.97% | 11/11 |
| streamJsonNested1000 | 1,024,693.750 | 1,034,212.500 | 589,208.350 | +42.50% | 11/11 |
| privateRanges | 8,393.750 | 8,373.709 | 2,591.750 | +69.12% | 11/11 |

</details>

### container-calls

DependencyInjection · 2026-12-30 · [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/container-calls.json)

<details>
<summary>All 1 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| sharedService | 57.987 | 58.267 | 45.400 | +21.71% | 11/11 |

</details>

### serializer-calls

Serializer · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/serializer-calls.json)

<details>
<summary>All 20 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| denormalizeErrors3 | 21,364.666 | 21,597.100 | 13,856.767 | +35.14% | 11/11 |
| messageStampsEncode | 12,915.883 | 13,079.908 | 4,890.946 | +62.13% | 11/11 |
| messageEncode | 4,955.196 | 4,928.308 | 1,822.917 | +63.21% | 11/11 |
| serializeArrays20 | 15,981.250 | 16,334.000 | 4,330.541 | +72.90% | 11/11 |
| csvEncode100 | 89,887.416 | 93,794.458 | 23,833.000 | +73.49% | 11/11 |
| messageStampsDecode | 36,267.775 | 36,549.346 | 9,544.204 | +73.68% | 11/11 |
| csvDecode100 | 103,175.167 | 103,384.084 | 24,647.750 | +76.11% | 11/11 |
| messageDecode | 13,744.946 | 13,742.421 | 2,699.113 | +80.36% | 11/11 |
| deserializeObject | 24,260.554 | 24,795.779 | 4,068.954 | +83.23% | 11/11 |
| serializeObject | 12,258.875 | 12,001.550 | 1,975.004 | +83.89% | 11/11 |
| normalizeValues100 | 139,927.042 | 145,479.250 | 17,518.792 | +87.48% | 11/11 |
| deserializeList20 | 252,644.416 | 249,676.416 | 30,293.250 | +88.01% | 11/11 |
| xmlDecode100 | 744,469.959 | 739,702.292 | 77,579.917 | +89.58% | 11/11 |
| denormalizeTypes20 | 288,886.334 | 284,878.042 | 29,900.500 | +89.65% | 11/11 |
| serializeList20 | 227,951.084 | 230,402.292 | 22,388.916 | +90.18% | 11/11 |
| normalizeGetters20 | 130,360.042 | 132,906.250 | 12,613.584 | +90.32% | 11/11 |
| denormalizePaths20 | 329,652.208 | 335,734.917 | 31,611.292 | +90.41% | 11/11 |
| xmlEncode100 | 648,237.541 | 647,803.167 | 36,414.500 | +94.38% | 11/11 |
| normalizeTypes20 | 89,745.916 | 89,945.875 | 4,948.500 | +94.49% | 11/11 |
| normalizePaths20 | 162,722.833 | 159,138.459 | 5,852.125 | +96.40% | 11/11 |

</details>

### validator-calls

Validator · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/validator-calls.json)

<details>
<summary>All 11 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| validListConstraint20 | 200,881.125 | 201,584.750 | 203,621.458 | -1.36% | 7/11 |
| invalidObject | 15,104.042 | 15,345.296 | 4,039.238 | +73.26% | 11/11 |
| validCallback3 | 23,208.917 | 23,451.533 | 4,906.117 | +78.86% | 11/11 |
| invalidField | 12,092.708 | 11,971.671 | 1,717.688 | +85.80% | 11/11 |
| validValue | 3,016.521 | 2,927.000 | 427.479 | +85.83% | 11/11 |
| validCollection | 21,486.250 | 19,781.725 | 1,253.817 | +94.16% | 11/11 |
| validObject | 11,255.071 | 11,748.025 | 655.300 | +94.18% | 11/11 |
| validGroups | 12,585.100 | 12,340.513 | 666.017 | +94.71% | 11/11 |
| invalidList20 | 215,444.834 | 213,906.500 | 10,139.875 | +95.29% | 11/11 |
| validCallback50 | 274,633.834 | 262,167.250 | 12,689.418 | +95.38% | 11/11 |
| validList20 | 196,947.250 | 193,256.083 | 6,261.375 | +96.82% | 11/11 |

</details>

### property-calls

PropertyAccess · 2026-12-30 · [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/property-calls.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| parsePath | 1,259.204 | 1,266.504 | 1,262.017 | -0.22% | 6/11 |
| readProperty | 232.379 | 230.646 | 108.250 | +53.42% | 11/11 |
| readNested | 1,003.987 | 952.342 | 155.713 | +84.49% | 11/11 |
| readIndex | 845.379 | 828.933 | 126.333 | +85.06% | 11/11 |

</details>

### yaml-calls

Yaml · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/yaml-calls.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| parseText | 20,966.592 | 21,397.658 | 21,704.242 | -3.52% | 2/11 |
| dumpServices20 | 191,608.168 | 190,236.750 | 189,495.916 | +1.10% | 8/11 |
| parseInline | 14,965.962 | 14,984.667 | 840.696 | +94.38% | 11/11 |
| parseServices20 | 596,717.582 | 596,756.584 | 21,819.500 | +96.34% | 11/11 |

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

JsonStreamer · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/json-streamer-calls.json)

<details>
<summary>All 9 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| writeListOf1 | 4,601.858 | 4,526.592 | 4,496.667 | +2.29% | 7/11 |
| listOf1 | 19,641.217 | 20,154.383 | 15,400.650 | +21.59% | 10/11 |
| object1000 | 1,971,075.000 | 2,042,074.180 | 1,238,720.840 | +37.16% | 11/11 |
| writeListOf20 | 12,115.917 | 12,029.583 | 6,838.709 | +43.56% | 11/11 |
| listOf20 | 241,333.875 | 243,070.167 | 117,294.958 | +51.40% | 11/11 |
| indentedList1000 | 12,055,201.680 | 12,383,144.160 | 5,516,812.500 | +54.24% | 11/11 |
| listOf1000 | 11,631,128.320 | 12,207,984.180 | 5,271,035.840 | +54.68% | 11/11 |
| iterable1000 | 11,556,208.340 | 11,772,320.000 | 5,201,007.500 | +54.99% | 11/11 |
| writeListOf1000 | 410,798.340 | 413,085.000 | 130,319.160 | +68.28% | 11/11 |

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

Uid · 2026-12-30 · [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/uid-calls.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| ulidFromBinary | 536.321 | 543.854 | 140.800 | +73.75% | 11/11 |
| uuidToBase32 | 516.792 | 511.212 | 128.562 | +75.12% | 11/11 |
| uuidFromBinary | 555.017 | 509.375 | 132.571 | +76.11% | 11/11 |
| ulidToRfc4122 | 600.558 | 608.204 | 132.242 | +77.98% | 11/11 |
| ulidToBinary | 416.042 | 409.396 | 76.400 | +81.64% | 11/11 |
| uuidFromBase58 | 1,497.321 | 1,452.846 | 151.208 | +89.90% | 11/11 |
| list100 | 282,683.340 | 275,117.090 | 26,423.330 | +90.65% | 11/11 |
| uuidToBase58 | 1,721.688 | 1,681.192 | 147.208 | +91.45% | 11/11 |

</details>

### json-controller

JSON controller · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/json-controller.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| invalid | 23,239.500 | 14,079.617 | +39.42% | 11/11 |
| float | 22,658.000 | 13,717.666 | +39.46% | 11/11 |
| item | 23,000.266 | 13,413.017 | +41.68% | 11/11 |
| list | 35,775.534 | 18,773.283 | +47.52% | 11/11 |

</details>

### bundle

FrameworkBundle · 2026-12-31 · [`0147574d2b`](https://github.com/taciclei/symfony/commit/0147574d2b1f8b75c15d6334e3df00f3d57d4635) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| warm_boot | 18.781 | 20.095 | -7.00% | 4/11 |
| fpm_boot | 0.157 | 0.159 | -1.33% | 2/11 |
| cold_ten_requests | 55.767 | 56.153 | -0.69% | 4/11 |
| cold_boot | 218.685 | 214.502 | +1.91% | 7/11 |
| warm_ten_requests | 0.991 | 0.814 | +17.88% | 10/11 |
| fpm_ten_requests | 1.096 | 0.873 | +20.31% | 11/11 |

</details>
