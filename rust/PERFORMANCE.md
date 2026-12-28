# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 28/29 | 1 | +27.76% | -7.90% | +51.03% |
| [HttpFoundation](#http-foundation) | 783/787 | 4 | +35.48% | -15.01% | +95.50% |
| [Routing](#routing) | 1101/1102 | 1 | +27.87% | -1.36% | +98.35% |
| [HttpKernel](#kernel-events) | 119/121 | 2 | +29.08% | -4.78% | +75.39% |
| [Config](#config-resources) | 80/81 | 1 | +51.41% | -0.69% | +94.59% |
| [DependencyInjection](#compile-finalization) | 495/497 | 2 | +39.50% | -0.75% | +91.62% |
| [Serializer](#serializer-calls) | 20/20 | 0 | +85.68% | +35.14% | +96.40% |
| [Validator](#validator-calls) | 10/11 | 1 | +94.16% | -1.36% | +96.82% |
| [PropertyAccess](#property-calls) | 4/4 | 0 | +31.72% | +0.01% | +81.35% |
| [Yaml](#yaml-calls) | 3/4 | 1 | +47.37% | -0.45% | +96.05% |
| [JsonPath](#json-path-calls) | 8/8 | 0 | +68.62% | +1.51% | +86.69% |
| [JsonStreamer](#json-streamer-calls) | 9/9 | 0 | +51.40% | +2.29% | +68.28% |
| [Mime](#mime-calls) | 5/5 | 0 | +39.00% | +22.93% | +91.47% |
| [ErrorHandler](#error-calls) | 3/3 | 0 | +38.28% | +26.62% | +62.58% |
| [ObjectMapper](#object-mapper-calls) | 7/7 | 0 | +86.04% | +53.20% | +91.31% |
| [Uid](#uid-calls) | 8/8 | 0 | +69.65% | +20.48% | +86.40% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +40.57% | +39.42% | +47.52% |
| [FrameworkBundle](#bundle) | 2/6 | 4 | -0.67% | -12.26% | +16.06% |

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
| [event-dispatcher](#event-dispatcher) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 23/23 | +37.61% |
| [http-foundation](#http-foundation) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 765/766 | +35.82% |
| [routing](#routing) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 1101/1102 | +27.87% |
| [kernel-events](#kernel-events) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 8/8 | +31.69% |
| [kernel-controllers](#kernel-controllers) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 11/11 | +7.22% |
| [kernel-arguments](#kernel-arguments) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 21/21 | +34.20% |
| [kernel-optional-arguments](#kernel-optional-arguments) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 14/14 | +26.09% |
| [kernel-exception-status](#kernel-exception-status) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 16/16 | +28.84% |
| [kernel-resolver-chain](#kernel-resolver-chain) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 19/19 | +32.44% |
| [kernel-named-arguments](#kernel-named-arguments) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 16/18 | +35.79% |
| [kernel-metadata](#kernel-metadata) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 14/14 | +30.22% |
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
| [dispatcher-calls](#dispatcher-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 5/6 | +2.96% |
| [foundation-calls](#foundation-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 18/21 | +12.05% |
| [container-calls](#container-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 1/1 | +21.44% |
| [serializer-calls](#serializer-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 20/20 | +85.68% |
| [validator-calls](#validator-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 10/11 | +94.16% |
| [property-calls](#property-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 4/4 | +31.72% |
| [yaml-calls](#yaml-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/4 | +47.37% |
| [json-path-calls](#json-path-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 8/8 | +68.62% |
| [json-streamer-calls](#json-streamer-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 9/9 | +51.40% |
| [mime-calls](#mime-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 5/5 | +39.00% |
| [error-calls](#error-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/3 | +38.28% |
| [object-mapper-calls](#object-mapper-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 7/7 | +86.04% |
| [uid-calls](#uid-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 8/8 | +69.65% |
| [json-controller](#json-controller) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 4/4 | +40.57% |
| [bundle](#bundle) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 2/6 | -0.67% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty | 84.296 | 78.183 | +7.25% | 8/11 |
| dispatch 16 | 839.704 | 728.029 | +13.30% | 10/11 |
| present | 45.079 | 38.742 | +14.06% | 11/11 |
| dispatch 1 | 150.017 | 128.900 | +14.08% | 11/11 |
| dispatch 4 | 297.879 | 252.075 | +15.38% | 9/11 |
| missing | 48.475 | 39.237 | +19.06% | 9/11 |
| absent | 50.608 | 39.783 | +21.39% | 11/11 |
| stoppable 1 | 165.354 | 129.192 | +21.87% | 10/11 |
| stoppable 4 | 355.113 | 256.525 | +27.76% | 11/11 |
| stoppable 16 | 1,078.792 | 743.987 | +31.04% | 11/11 |
| priority 16 | 134.396 | 85.025 | +36.74% | 10/11 |
| priority 4 | 136.654 | 85.258 | +37.61% | 11/11 |
| priority 1 | 134.908 | 83.963 | +37.76% | 11/11 |
| stopped 16 | 125.162 | 75.904 | +39.36% | 10/11 |
| stopped 4 | 125.500 | 75.996 | +39.45% | 11/11 |
| stopped 1 | 125.575 | 75.867 | +39.58% | 11/11 |
| get 4 | 80.487 | 48.275 | +40.02% | 11/11 |
| get 16 | 80.562 | 48.288 | +40.06% | 10/11 |
| get 1 | 80.546 | 48.267 | +40.08% | 11/11 |
| argument | 65.963 | 39.092 | +40.74% | 11/11 |
| has 16 | 84.862 | 42.392 | +50.05% | 10/11 |
| has 4 | 85.275 | 42.108 | +50.62% | 11/11 |
| has 1 | 85.938 | 42.083 | +51.03% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| renderHeadersEmpty | 83.450 | 83.634 | -0.22% | 4/11 |
| bodyNoArray | 486.900 | 485.584 | +0.27% | 9/11 |
| virtual expression | 257.433 | 254.883 | +0.99% | 8/11 |
| statusReference | 50.650 | 49.417 | +2.43% | 8/11 |
| virtual attribute | 131.500 | 128.183 | +2.52% | 9/11 |
| limit empty | 763.100 | 739.850 | +3.05% | 8/11 |
| cloneEmpty | 684.634 | 659.717 | +3.64% | 9/11 |
| missing | 480.250 | 460.500 | +4.11% | 9/11 |
| fixed relative | 116.633 | 110.900 | +4.92% | 9/11 |
| limit override 64 | 16,635.900 | 15,778.750 | +5.15% | 7/11 |
| missingRequestSession | 312.950 | 296.383 | +5.29% | 11/11 |
| readerInheritedPath | 46.184 | 43.700 | +5.38% | 10/11 |
| matchOverrideMiss | 140.516 | 132.583 | +5.65% | 11/11 |
| cloneSharedInput | 705.884 | 664.734 | +5.83% | 7/11 |
| early | 65.917 | 62.033 | +5.89% | 9/11 |
| bodySyntax | 928.667 | 873.950 | +5.89% | 9/11 |
| policySetDate | 1,300.000 | 1,221.600 | +6.03% | 7/11 |
| escaped-toArray | 542.117 | 509.100 | +6.09% | 7/11 |
| limit override 4 | 1,017.017 | 954.850 | +6.11% | 11/11 |
| limit override 2 | 510.750 | 478.567 | +6.30% | 8/11 |
| readerInheritedUri | 42.767 | 40.033 | +6.39% | 11/11 |
| target create | 170.266 | 159.266 | +6.46% | 9/11 |
| duplicateOverride | 982.583 | 917.750 | +6.60% | 8/11 |
| limit tie 1 | 219.234 | 204.284 | +6.82% | 9/11 |
| matchOverride | 150.283 | 139.800 | +6.98% | 9/11 |
| limit override 1 | 237.867 | 220.983 | +7.10% | 11/11 |
| bodyEncoding | 923.483 | 857.716 | +7.12% | 9/11 |
| limit timestamps 1 | 239.500 | 222.417 | +7.13% | 9/11 |
| limit override 16 | 4,220.833 | 3,918.600 | +7.16% | 7/11 |
| limit peek 1 | 219.867 | 204.100 | +7.17% | 10/11 |
| missingEmptySession | 322.717 | 298.567 | +7.48% | 9/11 |
| limit ordinary 1 | 220.167 | 203.683 | +7.49% | 10/11 |
| limit blocked 1 | 219.667 | 202.967 | +7.60% | 11/11 |
| virtual 1 | 122.983 | 113.450 | +7.75% | 9/11 |
| languagesCached | 86.900 | 80.016 | +7.92% | 11/11 |
| cloneSession | 741.316 | 682.300 | +7.96% | 8/11 |
| duplicateNull | 1,036.400 | 951.167 | +8.22% | 8/11 |
| readerEmptyCharsets | 43.967 | 40.300 | +8.34% | 11/11 |
| duplicateFormat | 1,106.434 | 1,011.167 | +8.61% | 8/11 |
| readerEmptyEncodings | 44.133 | 40.283 | +8.72% | 10/11 |
| bodyEncodingPayload | 945.350 | 862.567 | +8.76% | 7/11 |
| limit timestamps 2 | 645.400 | 588.717 | +8.78% | 10/11 |
| readerEmptyTypes | 44.234 | 40.300 | +8.89% | 11/11 |
| big-toArray | 533.166 | 485.633 | +8.92% | 10/11 |
| bodyScalar | 567.850 | 517.117 | +8.93% | 9/11 |
| parameterDefault | 55.234 | 50.283 | +8.96% | 11/11 |
| statusReadJson | 39.533 | 35.934 | +9.11% | 11/11 |
| localeClone | 788.966 | 716.683 | +9.16% | 9/11 |
| statusRead | 39.484 | 35.850 | +9.20% | 11/11 |
| pathCached | 46.133 | 41.833 | +9.32% | 10/11 |
| matchOverrideNumeric | 145.500 | 131.867 | +9.37% | 11/11 |
| bodyAsResource | 368.467 | 333.317 | +9.54% | 8/11 |
| bodySyntaxPayload | 969.617 | 875.667 | +9.69% | 9/11 |
| statusReadRedirect | 39.800 | 35.933 | +9.72% | 11/11 |
| statusReadStream | 39.767 | 35.783 | +10.02% | 11/11 |
| globalsGet | 1,198.434 | 1,077.616 | +10.08% | 9/11 |
| statusReadChild | 39.950 | 35.867 | +10.22% | 11/11 |
| matchOverrideAlternate | 292.133 | 261.933 | +10.34% | 10/11 |
| mimeList | 72.317 | 64.733 | +10.49% | 11/11 |
| readerInheritedLanguages | 70.383 | 62.716 | +10.89% | 10/11 |
| matchMissing | 90.016 | 80.067 | +11.05% | 10/11 |
| fixed sibling | 249.666 | 221.833 | +11.15% | 9/11 |
| null-toArray | 512.917 | 455.650 | +11.16% | 10/11 |
| short-toArray | 530.717 | 470.750 | +11.30% | 10/11 |
| statusCustomForbidden | 40.117 | 35.550 | +11.38% | 10/11 |
| false-toArray | 512.583 | 453.834 | +11.46% | 10/11 |
| duplicateCached | 961.050 | 850.583 | +11.49% | 10/11 |
| noCacheDirective | 72.316 | 63.917 | +11.62% | 11/11 |
| duplicateCookies | 1,083.650 | 956.700 | +11.72% | 9/11 |
| cloneHeaders | 799.233 | 704.650 | +11.83% | 11/11 |
| inheritedBagHas | 48.234 | 42.500 | +11.89% | 11/11 |
| duplicateNone | 995.133 | 876.617 | +11.91% | 7/11 |
| statusBinaryOk | 40.217 | 35.384 | +12.02% | 11/11 |
| statusReassigned | 83.150 | 73.150 | +12.03% | 10/11 |
| cloneThenWrite | 838.550 | 737.667 | +12.03% | 11/11 |
| readerAlternatingPaths | 99.467 | 87.417 | +12.11% | 11/11 |
| duplicateQuery | 1,081.917 | 950.750 | +12.12% | 7/11 |
| max-toArray | 553.484 | 486.167 | +12.16% | 10/11 |
| statusStreamJsonOk | 40.516 | 35.583 | +12.18% | 10/11 |
| big-getPayload | 566.433 | 497.133 | +12.23% | 7/11 |
| readerRequestUri | 42.767 | 37.467 | +12.39% | 11/11 |
| stream-toArray | 627.417 | 549.550 | +12.41% | 11/11 |
| statusJsonMissing | 40.583 | 35.533 | +12.44% | 10/11 |
| baseCached | 42.983 | 37.633 | +12.45% | 11/11 |
| bodyScalarPayload | 597.250 | 522.783 | +12.47% | 9/11 |
| escaped-getPayload | 578.867 | 505.983 | +12.59% | 10/11 |
| responseOk | 40.367 | 35.283 | +12.59% | 11/11 |
| serverMissing | 50.866 | 44.450 | +12.61% | 11/11 |
| globalsParseFallback | 1,829.983 | 1,598.550 | +12.65% | 8/11 |
| inputMissing | 46.267 | 40.400 | +12.68% | 11/11 |
| policySetEtag | 978.900 | 854.333 | +12.73% | 8/11 |
| inputPresentNull | 46.500 | 40.350 | +13.23% | 11/11 |
| serverPresent | 46.550 | 40.383 | +13.25% | 11/11 |
| limit timestamps 4 | 1,074.283 | 931.350 | +13.30% | 11/11 |
| parameterMissing | 46.533 | 40.333 | +13.32% | 11/11 |
| parameterPresentNull | 46.650 | 40.434 | +13.33% | 10/11 |
| readerCharsets | 52.100 | 45.050 | +13.53% | 11/11 |
| inheritedDirectiveHas | 54.667 | 47.233 | +13.60% | 9/11 |
| stackClone | 110.866 | 95.767 | +13.62% | 9/11 |
| formatWriteList | 70.233 | 60.667 | +13.62% | 10/11 |
| relativePassthrough | 61.783 | 53.300 | +13.73% | 9/11 |
| stackCreateEmpty | 80.517 | 69.300 | +13.93% | 10/11 |
| readerAlternatingLanguages | 140.167 | 120.566 | +13.98% | 11/11 |
| scalar-16-escaped | 452.317 | 389.034 | +13.99% | 10/11 |
| duplicatePost | 1,100.467 | 946.317 | +14.01% | 11/11 |
| formatCycle | 201.650 | 173.400 | +14.01% | 11/11 |
| missingStackSession | 353.817 | 303.983 | +14.08% | 10/11 |
| formatWriteString | 81.650 | 70.134 | +14.10% | 11/11 |
| mimeUnknown | 65.717 | 56.366 | +14.23% | 9/11 |
| matchOverrideMixed | 333.834 | 285.583 | +14.45% | 11/11 |
| scalar-16-latin | 424.567 | 362.917 | +14.52% | 11/11 |
| headerEmpty | 68.467 | 58.500 | +14.56% | 11/11 |
| inheritedDirectiveGet | 59.816 | 51.066 | +14.63% | 10/11 |
| localeChildPreserved | 64.800 | 55.250 | +14.74% | 11/11 |
| duplicateRoute | 1,117.717 | 952.984 | +14.74% | 10/11 |
| scalar-64-mixed | 463.917 | 395.250 | +14.80% | 11/11 |
| rawDirectiveString | 60.484 | 51.500 | +14.85% | 10/11 |
| matchOverridePair | 241.150 | 205.266 | +14.88% | 10/11 |
| null-getPayload | 548.933 | 466.467 | +15.02% | 11/11 |
| formatListCycle | 191.317 | 162.500 | +15.06% | 11/11 |
| preferredNewRoute | 793.434 | 673.317 | +15.14% | 10/11 |
| languageFirst | 81.167 | 68.800 | +15.24% | 11/11 |
| virtual host | 126.784 | 107.433 | +15.26% | 10/11 |
| false-getPayload | 546.700 | 463.066 | +15.30% | 10/11 |
| localePreserved | 64.400 | 54.500 | +15.37% | 9/11 |
| factoryInheritedReference | 157.450 | 132.984 | +15.54% | 11/11 |
| limit reset 1 | 91.734 | 77.466 | +15.55% | 10/11 |
| stream-getPayload | 665.300 | 560.633 | +15.73% | 9/11 |
| matchScalar | 95.133 | 80.100 | +15.80% | 10/11 |
| policyPrivate | 102.150 | 85.867 | +15.94% | 10/11 |
| policyHasMaxAge | 54.866 | 46.117 | +15.95% | 10/11 |
| limit tie 4 | 958.017 | 804.500 | +16.02% | 10/11 |
| computedDirectiveString | 59.833 | 50.233 | +16.04% | 10/11 |
| bodyForm | 121.150 | 101.700 | +16.05% | 9/11 |
| limit tie 2 | 479.450 | 401.966 | +16.16% | 11/11 |
| rawDirectiveMiss | 46.384 | 38.883 | +16.17% | 11/11 |
| alternating hosts | 235.467 | 197.267 | +16.22% | 10/11 |
| readerInheritedMethod | 52.017 | 43.533 | +16.31% | 11/11 |
| rawDirectiveNumeric | 56.950 | 47.600 | +16.42% | 10/11 |
| fixed root | 178.466 | 148.950 | +16.54% | 10/11 |
| short-getPayload | 571.450 | 476.750 | +16.57% | 11/11 |
| parameterMap | 44.950 | 37.500 | +16.57% | 11/11 |
| scalar-16-mixed | 432.116 | 360.116 | +16.66% | 11/11 |
| safeCached | 43.150 | 35.900 | +16.80% | 11/11 |
| popEmpty | 41.717 | 34.700 | +16.82% | 11/11 |
| stackMain0 | 41.800 | 34.750 | +16.87% | 11/11 |
| inheritedPopEmpty | 41.700 | 34.633 | +16.95% | 11/11 |
| globalsEmpty | 1,178.800 | 976.517 | +17.16% | 10/11 |
| inheritedEmpty | 41.850 | 34.650 | +17.20% | 11/11 |
| stackAliasedPushPop | 100.116 | 82.866 | +17.23% | 11/11 |
| rawDirectiveHit | 54.250 | 44.850 | +17.33% | 11/11 |
| scalar-16-ascii | 436.917 | 361.100 | +17.35% | 11/11 |
| mimeEmpty | 57.650 | 47.617 | +17.40% | 11/11 |
| inputMap | 45.900 | 37.867 | +17.50% | 11/11 |
| safePlainCached | 43.616 | 35.900 | +17.69% | 11/11 |
| languageAbsent | 77.434 | 63.700 | +17.74% | 11/11 |
| inheritedClone | 115.167 | 94.733 | +17.74% | 10/11 |
| factoryInherited | 156.567 | 128.767 | +17.76% | 10/11 |
| limit timestamps 64 | 14,227.550 | 11,697.983 | +17.78% | 10/11 |
| limit ordinary 2 | 440.000 | 361.683 | +17.80% | 8/11 |
| stack empty | 40.633 | 33.383 | +17.84% | 9/11 |
| limit peek 2 | 439.667 | 360.867 | +17.92% | 10/11 |
| max-getPayload | 600.734 | 492.916 | +17.95% | 10/11 |
| inputInitial | 73.150 | 60.000 | +17.98% | 10/11 |
| readerTypes | 60.617 | 49.684 | +18.04% | 11/11 |
| policyNoDirective | 51.416 | 42.116 | +18.09% | 11/11 |
| responseEmpty | 43.017 | 35.217 | +18.13% | 11/11 |
| limit tie 16 | 3,860.300 | 3,159.450 | +18.16% | 10/11 |
| statusCustomEmpty | 43.367 | 35.417 | +18.33% | 10/11 |
| limit peek 4 | 837.834 | 682.567 | +18.53% | 10/11 |
| globalsFactory | 1,565.217 | 1,273.834 | +18.62% | 10/11 |
| relativeSame | 84.400 | 68.634 | +18.68% | 11/11 |
| duplicateServer | 1,476.750 | 1,199.983 | +18.74% | 10/11 |
| pushPop | 99.567 | 80.833 | +18.82% | 11/11 |
| limit ordinary 4 | 838.417 | 680.133 | +18.88% | 9/11 |
| languagesEmpty | 50.117 | 40.633 | +18.92% | 11/11 |
| limit peek 16 | 3,332.200 | 2,697.434 | +19.05% | 11/11 |
| header render | 276.884 | 223.900 | +19.14% | 11/11 |
| fieldList | 107.433 | 86.800 | +19.21% | 10/11 |
| pushPopNested | 99.967 | 80.750 | +19.22% | 11/11 |
| pushPopDeep | 100.050 | 80.817 | +19.22% | 11/11 |
| methodCached | 46.683 | 37.684 | +19.28% | 11/11 |
| limit tie 64 | 16,094.517 | 12,978.333 | +19.36% | 9/11 |
| routeInherited | 49.384 | 39.767 | +19.47% | 11/11 |
| replyMap | 280.117 | 224.850 | +19.73% | 10/11 |
| limit reset 2 | 111.250 | 89.117 | +19.90% | 9/11 |
| referencedSessionFactory | 158.283 | 126.550 | +20.05% | 10/11 |
| emptySessionInitialized | 47.133 | 37.584 | +20.26% | 11/11 |
| statusAlternating | 108.917 | 86.717 | +20.38% | 9/11 |
| localeExplicit | 111.734 | 88.600 | +20.70% | 9/11 |
| readerEncodings | 62.616 | 49.650 | +20.71% | 11/11 |
| localeChildExplicit | 111.917 | 88.700 | +20.74% | 10/11 |
| localeDefault | 114.900 | 90.817 | +20.96% | 11/11 |
| previousAbsent | 61.516 | 48.600 | +21.00% | 11/11 |
| rawDirectiveFlag | 54.516 | 43.050 | +21.03% | 10/11 |
| policyGetDate | 1,461.884 | 1,153.567 | +21.09% | 8/11 |
| policySetVary | 1,065.534 | 839.800 | +21.19% | 9/11 |
| fieldMissing | 87.017 | 68.400 | +21.39% | 10/11 |
| localeChildDefault | 115.800 | 90.866 | +21.53% | 10/11 |
| limit timestamps 16 | 3,793.233 | 2,974.216 | +21.59% | 11/11 |
| localeChangingDefault | 193.166 | 151.367 | +21.64% | 10/11 |
| stackSparseClone | 120.217 | 94.084 | +21.74% | 11/11 |
| computedDirectiveFlag | 49.850 | 38.984 | +21.80% | 11/11 |
| statusRedirectClass | 45.616 | 35.617 | +21.92% | 11/11 |
| suffixNull | 37.367 | 29.167 | +21.94% | 11/11 |
| rawDirectiveAbsent | 50.184 | 39.150 | +21.99% | 10/11 |
| bodyStream | 166.250 | 129.633 | +22.03% | 10/11 |
| limit ordinary 16 | 3,239.967 | 2,525.816 | +22.04% | 9/11 |
| limit blocked 2 | 418.750 | 326.316 | +22.07% | 11/11 |
| statusCustomInvalid | 45.634 | 35.533 | +22.13% | 11/11 |
| statusCustomClient | 45.800 | 35.617 | +22.23% | 9/11 |
| statusGetter | 45.717 | 35.533 | +22.28% | 10/11 |
| readerIntendedAndReal | 158.550 | 123.183 | +22.31% | 10/11 |
| statusStreamSuccess | 45.550 | 35.384 | +22.32% | 9/11 |
| sessionAbsent | 46.517 | 36.133 | +22.32% | 11/11 |
| responseRedirectClass | 45.600 | 35.384 | +22.40% | 11/11 |
| responseServer | 45.367 | 35.200 | +22.41% | 11/11 |
| responseInvalid | 45.500 | 35.284 | +22.45% | 11/11 |
| statusEarlyHints | 45.866 | 35.550 | +22.49% | 11/11 |
| responseClient | 45.583 | 35.317 | +22.52% | 10/11 |
| factoryRequest | 156.267 | 121.034 | +22.55% | 10/11 |
| computedDirectiveAbsent | 50.317 | 38.867 | +22.76% | 10/11 |
| statusCustomServer | 45.800 | 35.367 | +22.78% | 10/11 |
| localeChangingExplicit | 191.067 | 147.467 | +22.82% | 10/11 |
| routeExplicitDefault | 49.884 | 38.450 | +22.92% | 11/11 |
| createFragment | 3,637.366 | 2,799.683 | +23.03% | 10/11 |
| responseSuccess | 45.767 | 35.217 | +23.05% | 11/11 |
| serverOne | 144.017 | 110.683 | +23.15% | 11/11 |
| renderNewInput | 2,451.300 | 1,879.034 | +23.35% | 10/11 |
| matchPrefix | 148.433 | 113.617 | +23.46% | 11/11 |
| localeSetPreserved | 50.233 | 38.450 | +23.46% | 10/11 |
| mimeRegistered | 79.100 | 60.517 | +23.49% | 10/11 |
| globalsStore | 1,483.184 | 1,133.100 | +23.60% | 10/11 |
| parameterNull | 56.250 | 42.967 | +23.61% | 10/11 |
| duplicateAll | 2,076.567 | 1,585.484 | +23.65% | 10/11 |
| inheritedBagGet | 58.133 | 44.300 | +23.80% | 11/11 |
| mimeJson | 80.850 | 61.550 | +23.87% | 10/11 |
| inputMissingArray | 61.284 | 46.650 | +23.88% | 11/11 |
| context | 369.183 | 280.300 | +24.08% | 10/11 |
| scalar-64-latin | 466.183 | 353.866 | +24.09% | 11/11 |
| globalsBinary | 1,496.567 | 1,134.634 | +24.18% | 9/11 |
| duplicateFile | 1,895.717 | 1,436.633 | +24.22% | 10/11 |
| globalsDerived | 1,493.033 | 1,130.217 | +24.30% | 11/11 |
| globalsLower | 1,495.567 | 1,129.716 | +24.46% | 10/11 |
| virtual 32 attributes | 2,638.750 | 1,989.667 | +24.60% | 8/11 |
| matchGroup | 157.000 | 118.317 | +24.64% | 11/11 |
| localeNew | 1,197.683 | 901.783 | +24.71% | 10/11 |
| globalsReference | 1,511.766 | 1,137.750 | +24.74% | 11/11 |
| context fragment | 396.316 | 298.134 | +24.77% | 10/11 |
| fileEmpty | 113.650 | 85.467 | +24.80% | 10/11 |
| override list invalid | 301.050 | 226.350 | +24.81% | 10/11 |
| virtual 2 | 246.500 | 185.250 | +24.85% | 10/11 |
| requestEmpty | 1,088.334 | 817.483 | +24.89% | 10/11 |
| factoryOther | 288.267 | 216.384 | +24.94% | 10/11 |
| localeSetExplicit | 96.100 | 72.017 | +25.06% | 11/11 |
| parameterNullArray | 60.216 | 45.033 | +25.21% | 11/11 |
| routeFormatCached | 49.683 | 37.117 | +25.29% | 11/11 |
| globalsPost | 1,514.433 | 1,130.367 | +25.36% | 11/11 |
| factoryMatch | 290.350 | 216.600 | +25.40% | 11/11 |
| limit blocked 4 | 774.466 | 577.650 | +25.41% | 11/11 |
| inheritedSessionPresent | 49.267 | 36.733 | +25.44% | 11/11 |
| limit ordinary 64 | 13,631.833 | 10,162.150 | +25.45% | 10/11 |
| bodyHandle | 73.517 | 54.716 | +25.57% | 10/11 |
| serverValue | 56.134 | 41.667 | +25.77% | 11/11 |
| renderNewList | 2,616.950 | 1,941.650 | +25.80% | 11/11 |
| inheritedBagAll | 57.850 | 42.784 | +26.04% | 11/11 |
| localeNewExplicit | 1,295.883 | 957.950 | +26.08% | 9/11 |
| renderLarge | 893.483 | 659.750 | +26.16% | 10/11 |
| localeSetDefault | 98.367 | 72.634 | +26.16% | 10/11 |
| safeNewPlain | 1,243.900 | 917.733 | +26.22% | 10/11 |
| stack main | 55.233 | 40.550 | +26.58% | 9/11 |
| alternating paths | 274.566 | 200.917 | +26.82% | 9/11 |
| parameterReference | 57.850 | 42.250 | +26.97% | 11/11 |
| parameterArray | 58.983 | 43.017 | +27.07% | 11/11 |
| stackSparseMain | 54.483 | 39.717 | +27.10% | 11/11 |
| inputArray | 58.850 | 42.900 | +27.10% | 11/11 |
| sessionLazy | 49.617 | 36.116 | +27.21% | 11/11 |
| factoryAlternating | 375.650 | 273.400 | +27.22% | 11/11 |
| sessionPresent | 49.683 | 36.084 | +27.37% | 11/11 |
| parameterValue | 59.133 | 42.933 | +27.40% | 11/11 |
| stackMain1 | 53.916 | 39.016 | +27.64% | 11/11 |
| createGetMerge | 3,559.633 | 2,573.467 | +27.70% | 10/11 |
| stackMain32 | 53.584 | 38.667 | +27.84% | 11/11 |
| routeFormatNew | 1,172.583 | 846.083 | +27.84% | 10/11 |
| preferredRoute | 54.550 | 39.350 | +27.86% | 11/11 |
| preferredInherited | 54.483 | 39.300 | +27.87% | 10/11 |
| preferredAccept | 54.750 | 39.400 | +28.04% | 11/11 |
| inheritedMain | 53.783 | 38.667 | +28.11% | 11/11 |
| float-toArray | 641.367 | 461.067 | +28.11% | 9/11 |
| createEncoded | 3,086.134 | 2,217.783 | +28.14% | 10/11 |
| stackMain2 | 53.950 | 38.734 | +28.20% | 11/11 |
| stackSparseCurrent | 52.750 | 37.850 | +28.25% | 11/11 |
| methodMixed | 97.367 | 69.484 | +28.64% | 10/11 |
| factoryStack | 224.884 | 160.400 | +28.67% | 10/11 |
| fixed fragment | 354.966 | 252.966 | +28.74% | 10/11 |
| stackAliasedArray | 55.133 | 39.283 | +28.75% | 11/11 |
| responseHeadersNew | 1,190.950 | 847.817 | +28.81% | 11/11 |
| factoryNested | 224.567 | 159.750 | +28.86% | 10/11 |
| createPort | 3,766.533 | 2,677.350 | +28.92% | 10/11 |
| methodDefault | 82.300 | 58.466 | +28.96% | 10/11 |
| localeTwoRequests | 284.366 | 201.983 | +28.97% | 10/11 |
| stackSparseParent | 57.550 | 40.867 | +28.99% | 11/11 |
| createQuery | 3,521.316 | 2,498.934 | +29.03% | 10/11 |
| methodReset | 156.517 | 110.950 | +29.11% | 10/11 |
| limit peek 64 | 14,246.517 | 10,096.784 | +29.13% | 10/11 |
| inheritedSubrequest | 172.667 | 122.216 | +29.22% | 11/11 |
| createPortRoot | 3,274.183 | 2,315.183 | +29.29% | 10/11 |
| etagsPresent | 279.516 | 197.433 | +29.37% | 11/11 |
| float-getPayload | 666.066 | 469.084 | +29.57% | 10/11 |
| virtual 4 | 479.583 | 336.566 | +29.82% | 10/11 |
| inheritedCurrent | 56.934 | 39.950 | +29.83% | 11/11 |
| header combine | 192.550 | 135.050 | +29.86% | 9/11 |
| baseScript | 137.483 | 96.384 | +29.89% | 11/11 |
| stackRequestSubclass | 56.967 | 39.884 | +29.99% | 11/11 |
| virtual path | 143.917 | 100.500 | +30.17% | 11/11 |
| createAbsolute | 3,739.750 | 2,609.300 | +30.23% | 11/11 |
| preferredFreshRoute | 1,229.433 | 857.783 | +30.23% | 11/11 |
| createRoot | 2,744.917 | 1,914.817 | +30.24% | 10/11 |
| stackParent1 | 52.716 | 36.767 | +30.26% | 11/11 |
| stackParent32 | 55.800 | 38.900 | +30.29% | 10/11 |
| bodyString | 60.100 | 41.833 | +30.39% | 11/11 |
| bodyEmpty | 60.134 | 41.850 | +30.40% | 11/11 |
| stackCurrent1 | 55.983 | 38.933 | +30.46% | 11/11 |
| etagsEmpty | 165.583 | 115.133 | +30.47% | 11/11 |
| bodyZero | 60.117 | 41.800 | +30.47% | 11/11 |
| bodyBinary | 60.166 | 41.816 | +30.50% | 11/11 |
| basePlain | 133.450 | 92.367 | +30.79% | 11/11 |
| scalar-64-ascii | 506.116 | 349.850 | +30.88% | 11/11 |
| createIpv6 | 3,195.866 | 2,207.934 | +30.91% | 10/11 |
| createPatch | 2,791.283 | 1,924.267 | +31.06% | 10/11 |
| policyRevalidate | 70.483 | 48.550 | +31.12% | 11/11 |
| stackCurrent2 | 56.366 | 38.767 | +31.22% | 11/11 |
| inheritedParent | 56.200 | 38.650 | +31.23% | 11/11 |
| stackAliasedEntry | 59.384 | 40.800 | +31.29% | 11/11 |
| stackCurrent32 | 56.350 | 38.667 | +31.38% | 11/11 |
| inheritedSessionDeferred | 61.766 | 42.300 | +31.52% | 11/11 |
| createAuth | 4,246.500 | 2,905.333 | +31.58% | 11/11 |
| responseNewStatus | 336.967 | 230.433 | +31.62% | 11/11 |
| networkTrusted | 106.467 | 72.716 | +31.70% | 11/11 |
| responseHeadersCase | 359.134 | 245.067 | +31.76% | 10/11 |
| stackParent2 | 56.800 | 38.683 | +31.90% | 11/11 |
| inheritedSessionGet | 58.250 | 39.650 | +31.93% | 11/11 |
| createGetParams | 2,997.584 | 2,034.383 | +32.13% | 11/11 |
| stackCurrent0 | 51.434 | 34.833 | +32.28% | 11/11 |
| createNetwork | 3,194.400 | 2,159.550 | +32.40% | 10/11 |
| stackParent0 | 51.517 | 34.816 | +32.42% | 10/11 |
| limit reset 4 | 164.534 | 110.750 | +32.69% | 9/11 |
| responseSharedAge | 118.400 | 79.550 | +32.81% | 11/11 |
| stackLifecycle | 289.983 | 194.300 | +33.00% | 11/11 |
| xmlHttpEmpty | 142.017 | 95.100 | +33.04% | 10/11 |
| headerOne | 178.783 | 119.500 | +33.16% | 11/11 |
| virtual 48 | 6,365.934 | 4,244.417 | +33.33% | 10/11 |
| fieldContains | 120.634 | 80.367 | +33.38% | 11/11 |
| globalsFiles | 2,252.134 | 1,499.133 | +33.43% | 11/11 |
| virtual 8 | 935.250 | 621.566 | +33.54% | 11/11 |
| fieldLong | 421.150 | 279.600 | +33.61% | 11/11 |
| bodyNewRequest | 1,833.217 | 1,214.300 | +33.76% | 10/11 |
| previousNullCookie | 184.717 | 122.333 | +33.77% | 10/11 |
| sessionGet | 58.383 | 38.600 | +33.89% | 11/11 |
| sessionDeferred | 58.067 | 38.383 | +33.90% | 11/11 |
| matchEarly | 141.283 | 93.216 | +34.02% | 11/11 |
| previousMatch | 186.483 | 122.450 | +34.34% | 11/11 |
| scalar-256-mixed | 618.634 | 406.116 | +34.35% | 11/11 |
| policyLastModified | 1,461.183 | 958.583 | +34.40% | 7/11 |
| referencedSessionGet | 58.866 | 38.600 | +34.43% | 11/11 |
| fieldLower | 106.234 | 69.267 | +34.80% | 11/11 |
| formatReset | 65.733 | 42.850 | +34.81% | 11/11 |
| formatResetChild | 65.983 | 42.966 | +34.88% | 11/11 |
| object-16-escaped | 278.733 | 181.200 | +34.99% | 11/11 |
| readerInheritedCacheable | 64.000 | 41.567 | +35.05% | 11/11 |
| xmlHttpHeader | 148.533 | 96.400 | +35.10% | 11/11 |
| newPlainPath | 1,993.283 | 1,292.283 | +35.17% | 11/11 |
| responseMutable | 69.100 | 44.717 | +35.29% | 10/11 |
| factoryDeferred | 85.733 | 55.467 | +35.30% | 10/11 |
| override list last invalid | 351.000 | 226.750 | +35.40% | 10/11 |
| namedSessionInitialized | 64.666 | 41.750 | +35.44% | 11/11 |
| queryEmpty | 100.350 | 64.783 | +35.44% | 10/11 |
| routeReset | 105.550 | 68.100 | +35.48% | 11/11 |
| responseHeadersSend | 386.516 | 248.833 | +35.62% | 11/11 |
| renderNewEmpty | 2,595.900 | 1,670.716 | +35.64% | 10/11 |
| matchMiss | 142.784 | 91.833 | +35.68% | 10/11 |
| scalar-256-latin | 606.084 | 389.783 | +35.69% | 11/11 |
| previousNoCookie | 85.950 | 55.183 | +35.80% | 10/11 |
| createPost | 3,381.067 | 2,169.383 | +35.84% | 10/11 |
| previousOther | 189.933 | 121.700 | +35.92% | 11/11 |
| stackCreate | 222.834 | 142.717 | +35.95% | 10/11 |
| sessionInitialized | 60.067 | 38.383 | +36.10% | 10/11 |
| fieldNumeric | 106.434 | 67.967 | +36.14% | 11/11 |
| serverEmpty | 80.317 | 51.200 | +36.25% | 10/11 |
| fieldStrict | 120.617 | 76.867 | +36.27% | 11/11 |
| virtual 24 | 2,832.933 | 1,798.033 | +36.53% | 11/11 |
| limit blocked 16 | 3,148.950 | 1,998.383 | +36.54% | 11/11 |
| object-64-mixed | 293.400 | 186.050 | +36.59% | 11/11 |
| jsonImmutable | 74.900 | 47.483 | +36.60% | 11/11 |
| suffixOther | 58.933 | 37.317 | +36.68% | 11/11 |
| methodFirstPredicate | 176.033 | 111.400 | +36.72% | 10/11 |
| policyImmutable | 74.067 | 46.867 | +36.72% | 11/11 |
| fieldEmpty | 113.967 | 72.066 | +36.77% | 11/11 |
| referencedSessionPresent | 60.667 | 38.350 | +36.79% | 11/11 |
| methodCacheable | 62.983 | 39.733 | +36.91% | 11/11 |
| fieldAbsent | 98.267 | 61.867 | +37.04% | 10/11 |
| path | 149.683 | 94.067 | +37.16% | 11/11 |
| methodIdempotent | 63.033 | 39.566 | +37.23% | 11/11 |
| limit blocked 64 | 12,385.333 | 7,762.750 | +37.32% | 11/11 |
| limit reset 16 | 401.983 | 251.600 | +37.41% | 11/11 |
| replyList | 137.734 | 86.067 | +37.51% | 11/11 |
| renderHeader | 365.733 | 228.350 | +37.56% | 11/11 |
| virtual 16 | 1,951.616 | 1,215.816 | +37.70% | 11/11 |
| target empty | 159.383 | 98.917 | +37.94% | 9/11 |
| methodSafe | 63.000 | 39.084 | +37.96% | 10/11 |
| methodUncacheable | 63.200 | 39.117 | +38.11% | 10/11 |
| matchRoute | 152.983 | 94.517 | +38.22% | 11/11 |
| scalar-64-escaped | 724.633 | 447.500 | +38.24% | 10/11 |
| virtual 32 | 3,973.583 | 2,452.617 | +38.28% | 10/11 |
| uriCheck_many | 6,269.950 | 3,865.500 | +38.35% | 11/11 |
| object-16-mixed | 253.766 | 156.450 | +38.35% | 11/11 |
| fieldPresent | 109.133 | 67.167 | +38.45% | 11/11 |
| fieldNull | 115.700 | 70.950 | +38.68% | 11/11 |
| one attribute | 153.334 | 93.967 | +38.72% | 10/11 |
| routeFormatAbsent | 82.900 | 50.800 | +38.72% | 11/11 |
| object-16-latin | 251.017 | 153.333 | +38.92% | 11/11 |
| bodyNoPayload | 184.200 | 112.467 | +38.94% | 10/11 |
| policyNoVary | 144.867 | 88.400 | +38.98% | 10/11 |
| methodUnsafe | 64.650 | 39.450 | +38.98% | 9/11 |
| fieldGet | 118.783 | 72.267 | +39.16% | 11/11 |
| methodNonIdempotent | 64.683 | 39.267 | +39.29% | 10/11 |
| fieldDefault | 109.567 | 66.450 | +39.35% | 11/11 |
| fieldBinary | 113.866 | 68.683 | +39.68% | 11/11 |
| readerInheritedIdempotent | 69.467 | 41.550 | +40.19% | 11/11 |
| methodExact | 74.300 | 44.166 | +40.56% | 11/11 |
| bodyStreamJson | 324.484 | 192.633 | +40.63% | 9/11 |
| object-16-ascii | 257.750 | 151.666 | +41.16% | 11/11 |
| matchNumeric | 149.717 | 88.017 | +41.21% | 11/11 |
| statusNamed | 109.450 | 64.300 | +41.25% | 10/11 |
| statusUnknown | 106.400 | 62.384 | +41.37% | 10/11 |
| methodReal | 88.517 | 51.800 | +41.48% | 10/11 |
| responseMaxAge | 147.183 | 85.650 | +41.81% | 10/11 |
| header render quoted | 345.650 | 200.917 | +41.87% | 10/11 |
| stackAlternating | 168.550 | 97.817 | +41.97% | 10/11 |
| bodyStreamPayload | 433.683 | 250.684 | +42.20% | 11/11 |
| limit reset 64 | 1,369.233 | 789.683 | +42.33% | 11/11 |
| scalar-256-escaped | 1,116.600 | 640.967 | +42.60% | 11/11 |
| statusBinary | 106.816 | 60.917 | +42.97% | 10/11 |
| networkMissingProtocol | 140.450 | 79.784 | +43.19% | 11/11 |
| uriCheck_middle | 3,465.983 | 1,966.817 | +43.25% | 11/11 |
| object-64-escaped | 427.767 | 241.917 | +43.45% | 11/11 |
| check | 3,902.484 | 2,202.250 | +43.57% | 11/11 |
| virtual 64 | 9,097.450 | 5,126.567 | +43.65% | 11/11 |
| responseNoRevalidation | 93.866 | 52.750 | +43.80% | 11/11 |
| bodyArray | 243.167 | 136.200 | +43.99% | 10/11 |
| bodyNested | 563.200 | 312.716 | +44.48% | 10/11 |
| responseProxyRevalidate | 97.817 | 54.200 | +44.59% | 11/11 |
| jsonProxyRevalidate | 98.250 | 54.283 | +44.75% | 11/11 |
| bodyNestedPayload | 672.834 | 371.000 | +44.86% | 11/11 |
| routeFormatNull | 81.416 | 44.883 | +44.87% | 11/11 |
| routeEmptyDefault | 82.883 | 45.633 | +44.94% | 11/11 |
| networkProtocol | 157.600 | 86.634 | +45.03% | 11/11 |
| bodyPayload | 353.450 | 193.917 | +45.14% | 8/11 |
| networkLocal | 131.567 | 72.017 | +45.26% | 11/11 |
| readerInheritedExact | 84.600 | 46.300 | +45.27% | 11/11 |
| serverBasic | 757.383 | 414.266 | +45.30% | 9/11 |
| renderNewBody | 4,018.583 | 2,196.150 | +45.35% | 10/11 |
| uriNewSigner | 3,306.350 | 1,805.233 | +45.40% | 11/11 |
| bodyCollectionPayload | 29,023.967 | 15,828.867 | +45.46% | 11/11 |
| responseCustom | 100.617 | 54.866 | +45.47% | 11/11 |
| long-getPayload | 1,281.883 | 698.316 | +45.52% | 11/11 |
| statusEmpty | 100.567 | 54.667 | +45.64% | 10/11 |
| methodFold | 84.050 | 45.666 | +45.67% | 10/11 |
| uriCheck_encoded | 3,314.200 | 1,796.917 | +45.78% | 10/11 |
| readerPredicates | 194.400 | 104.200 | +46.40% | 11/11 |
| policySetNotModified | 1,817.583 | 968.850 | +46.70% | 11/11 |
| matchAlternate | 299.950 | 159.517 | +46.82% | 11/11 |
| uriCheck_first | 3,119.766 | 1,651.733 | +47.06% | 11/11 |
| networkMissingIp | 159.583 | 84.484 | +47.06% | 11/11 |
| bodyCollection | 28,832.400 | 15,208.616 | +47.25% | 11/11 |
| methodBinary | 84.384 | 44.283 | +47.52% | 11/11 |
| readerNamedPredicate | 87.550 | 45.867 | +47.61% | 10/11 |
| policyHasVary | 181.050 | 94.634 | +47.73% | 10/11 |
| policyEtag | 179.317 | 93.400 | +47.91% | 10/11 |
| policyVary | 387.150 | 200.933 | +48.10% | 9/11 |
| uriCheck_last | 3,652.416 | 1,893.184 | +48.17% | 10/11 |
| sessionAlternating | 118.816 | 61.583 | +48.17% | 11/11 |
| long-toArray | 1,235.433 | 639.833 | +48.21% | 11/11 |
| requestServer | 2,369.900 | 1,220.850 | +48.49% | 10/11 |
| replyContains | 154.933 | 79.783 | +48.50% | 11/11 |
| suffixAbsent | 78.200 | 40.067 | +48.76% | 11/11 |
| noCachePragma | 165.316 | 84.384 | +48.96% | 11/11 |
| newScheme | 2,802.433 | 1,421.250 | +49.29% | 11/11 |
| inputDefault | 92.634 | 46.733 | +49.55% | 10/11 |
| object-64-latin | 290.983 | 146.533 | +49.64% | 11/11 |
| responseStatus | 108.117 | 54.333 | +49.75% | 11/11 |
| suffixJson | 108.183 | 54.317 | +49.79% | 11/11 |
| inputNull | 86.416 | 43.283 | +49.91% | 11/11 |
| methodForbidden | 291.016 | 145.667 | +49.95% | 10/11 |
| networkHttps | 193.650 | 96.917 | +49.95% | 11/11 |
| methodDifferent | 80.233 | 40.150 | +49.96% | 11/11 |
| map 1 | 130.050 | 64.433 | +50.46% | 10/11 |
| policySessionCookie | 957.617 | 474.366 | +50.46% | 11/11 |
| networkOff | 173.884 | 85.184 | +51.01% | 11/11 |
| newProxyScheme | 2,120.966 | 1,038.717 | +51.03% | 10/11 |
| networkSecure | 174.367 | 85.334 | +51.06% | 10/11 |
| methodPost | 267.016 | 130.000 | +51.31% | 9/11 |
| networkClients | 200.567 | 97.350 | +51.46% | 11/11 |
| uriExactDeadline | 3,134.934 | 1,511.266 | +51.79% | 11/11 |
| newScriptBase | 3,585.400 | 1,722.600 | +51.96% | 11/11 |
| matchLate | 243.700 | 117.000 | +51.99% | 11/11 |
| renderListCookie | 822.634 | 394.600 | +52.03% | 10/11 |
| methodOverride | 365.617 | 175.067 | +52.12% | 10/11 |
| createMany | 9,079.617 | 4,336.650 | +52.24% | 11/11 |
| matchPair | 250.116 | 119.117 | +52.38% | 11/11 |
| responseHeadersEtag | 1,313.600 | 625.017 | +52.42% | 11/11 |
| inputLeadingZero | 93.767 | 44.583 | +52.45% | 10/11 |
| scalar-1024-latin | 1,108.534 | 525.683 | +52.58% | 11/11 |
| sessionAlternatingPresence | 126.300 | 59.633 | +52.78% | 11/11 |
| methodDispatch | 644.850 | 304.267 | +52.82% | 11/11 |
| renderHeaders | 789.850 | 372.350 | +52.86% | 11/11 |
| inputNumeric | 93.317 | 43.700 | +53.17% | 10/11 |
| matchSequence | 761.867 | 356.500 | +53.21% | 11/11 |
| replyGet | 156.083 | 72.734 | +53.40% | 10/11 |
| object-256-mixed | 440.400 | 205.050 | +53.44% | 11/11 |
| inputValue | 92.567 | 42.983 | +53.57% | 10/11 |
| responseHeadersExplicit | 2,270.984 | 1,046.566 | +53.92% | 11/11 |
| policyAge | 193.884 | 89.283 | +53.95% | 10/11 |
| responseNewFields | 1,779.517 | 818.850 | +53.98% | 11/11 |
| inputBinary | 90.783 | 41.750 | +54.01% | 11/11 |
| statusWriteJson | 93.917 | 43.050 | +54.16% | 10/11 |
| scalar-256-ascii | 802.483 | 367.700 | +54.18% | 10/11 |
| preferredNewAccept | 1,923.667 | 880.417 | +54.23% | 10/11 |
| statusWrite | 93.917 | 42.917 | +54.30% | 11/11 |
| statusWriteStream | 94.050 | 42.933 | +54.35% | 10/11 |
| statusWriteChild | 94.066 | 42.916 | +54.38% | 10/11 |
| statusWriteRedirect | 93.967 | 42.867 | +54.38% | 10/11 |
| networkHttp | 196.000 | 89.184 | +54.50% | 11/11 |
| replyDefault | 146.416 | 66.550 | +54.55% | 9/11 |
| replyAlternate | 325.833 | 147.350 | +54.78% | 11/11 |
| matchMixed | 343.384 | 154.517 | +55.00% | 11/11 |
| object-256-latin | 422.450 | 189.116 | +55.23% | 11/11 |
| responseHeadersDate | 998.533 | 446.034 | +55.33% | 11/11 |
| policyNewConditional | 3,781.034 | 1,687.816 | +55.36% | 11/11 |
| scalar-1024-mixed | 1,225.417 | 545.550 | +55.48% | 11/11 |
| newPlainUri | 4,932.666 | 2,194.250 | +55.52% | 11/11 |
| responseHeadersFields | 1,371.066 | 609.734 | +55.53% | 11/11 |
| noCacheEmpty | 157.650 | 69.783 | +55.74% | 10/11 |
| renderNewRepeated | 1,064.117 | 470.567 | +55.78% | 10/11 |
| inputCast | 131.800 | 58.266 | +55.79% | 11/11 |
| sessionNested | 121.934 | 53.883 | +55.81% | 10/11 |
| sessionMain | 122.633 | 53.917 | +56.03% | 11/11 |
| sessionDeep | 122.917 | 53.900 | +56.15% | 11/11 |
| policyRemoveImmutable | 1,670.966 | 724.150 | +56.66% | 11/11 |
| object-64-ascii | 328.966 | 142.317 | +56.74% | 11/11 |
| headerInitial | 611.167 | 262.717 | +57.01% | 10/11 |
| scalar-1024-escaped | 3,330.800 | 1,427.034 | +57.16% | 11/11 |
| object-256-escaped | 1,009.200 | 430.567 | +57.34% | 10/11 |
| newScriptPath | 3,540.667 | 1,507.867 | +57.41% | 11/11 |
| matchMalformed | 925.350 | 393.517 | +57.47% | 11/11 |
| formatContentProblem | 630.100 | 266.650 | +57.68% | 11/11 |
| preferredEmptyDefault | 132.433 | 55.983 | +57.73% | 11/11 |
| networkClient | 199.950 | 84.117 | +57.93% | 11/11 |
| globalsHeaders | 7,276.584 | 3,047.567 | +58.12% | 11/11 |
| expression context | 948.650 | 396.417 | +58.21% | 10/11 |
| responseHeadersRender | 1,079.767 | 449.850 | +58.34% | 11/11 |
| proxyClients | 828.217 | 342.417 | +58.66% | 11/11 |
| uriSign_many | 7,479.217 | 3,062.850 | +59.05% | 11/11 |
| languageNewEmpty | 2,166.867 | 886.866 | +59.07% | 11/11 |
| policySetMaxAge | 2,009.833 | 820.950 | +59.15% | 11/11 |
| renderRepeated | 779.700 | 317.183 | +59.32% | 10/11 |
| formatContentMissing | 610.100 | 247.350 | +59.46% | 11/11 |
| statusChanging | 181.333 | 73.483 | +59.48% | 11/11 |
| proxyClient | 864.384 | 349.717 | +59.54% | 11/11 |
| matchPlain | 925.033 | 373.784 | +59.59% | 11/11 |
| serverHeaders | 527.117 | 212.516 | +59.68% | 11/11 |
| matchExpressions | 1,873.734 | 750.067 | +59.97% | 11/11 |
| policySetPublic | 1,931.883 | 771.634 | +60.06% | 11/11 |
| matchBinary | 927.317 | 369.350 | +60.17% | 11/11 |
| matchEncoded | 927.867 | 369.517 | +60.18% | 11/11 |
| object-1024-escaped | 3,191.267 | 1,270.417 | +60.19% | 11/11 |
| serverMany | 2,309.367 | 918.867 | +60.21% | 11/11 |
| suffixParams | 140.767 | 55.867 | +60.31% | 11/11 |
| replyPresent | 171.516 | 67.767 | +60.49% | 11/11 |
| statusWriteAlternating | 510.416 | 201.400 | +60.54% | 11/11 |
| policyConditionalHit | 2,437.250 | 954.300 | +60.85% | 11/11 |
| scalar-3968-escaped | 12,281.616 | 4,785.484 | +61.04% | 11/11 |
| policyValidator | 199.133 | 77.316 | +61.17% | 11/11 |
| preferredMissing | 131.283 | 50.484 | +61.55% | 11/11 |
| rotated | 6,370.817 | 2,431.683 | +61.83% | 10/11 |
| proxyHost | 1,043.950 | 397.916 | +61.88% | 11/11 |
| replyMissing | 166.884 | 63.333 | +62.05% | 10/11 |
| responseCookieHeaders | 1,898.166 | 719.433 | +62.10% | 11/11 |
| policyDefaultHtml | 3,880.900 | 1,462.500 | +62.32% | 10/11 |
| object-8192-escaped | 24,619.434 | 9,242.133 | +62.46% | 11/11 |
| object-3968-escaped | 11,935.066 | 4,421.450 | +62.95% | 11/11 |
| policyDefaultJson | 4,436.666 | 1,638.783 | +63.06% | 11/11 |
| object-1024-latin | 955.434 | 352.817 | +63.07% | 11/11 |
| target varying age | 4,260.550 | 1,565.300 | +63.26% | 11/11 |
| newProxyClient | 3,077.067 | 1,129.984 | +63.28% | 11/11 |
| statusRedirectOther | 195.000 | 71.550 | +63.31% | 10/11 |
| formatNull | 448.550 | 164.217 | +63.39% | 11/11 |
| formatJsonApi | 497.983 | 182.067 | +63.44% | 10/11 |
| inputString | 119.083 | 43.417 | +63.54% | 11/11 |
| scalar-8192-escaped | 24,494.317 | 8,924.250 | +63.57% | 11/11 |
| proxyScheme | 818.533 | 297.667 | +63.63% | 11/11 |
| proxySecure | 792.800 | 285.767 | +63.95% | 11/11 |
| formatJson | 505.033 | 181.367 | +64.09% | 11/11 |
| override list empty | 94.917 | 34.066 | +64.11% | 11/11 |
| override list default | 94.817 | 34.000 | +64.14% | 11/11 |
| renderNestedCookie | 825.384 | 294.500 | +64.32% | 10/11 |
| formatLastAlias | 509.816 | 181.517 | +64.40% | 11/11 |
| newScriptUri | 6,896.966 | 2,453.900 | +64.42% | 11/11 |
| object-1024-mixed | 1,050.066 | 373.150 | +64.46% | 11/11 |
| policyNewPrivate | 3,758.900 | 1,331.983 | +64.56% | 11/11 |
| responseLocation | 187.000 | 66.250 | +64.57% | 11/11 |
| statusRedirectTarget | 187.650 | 66.316 | +64.66% | 11/11 |
| policyConditionalMiss | 959.400 | 338.150 | +64.75% | 11/11 |
| renderBinary | 505.317 | 177.950 | +64.78% | 11/11 |
| override list sparse | 148.267 | 52.150 | +64.83% | 11/11 |
| host | 568.616 | 198.600 | +65.07% | 11/11 |
| responseNewRender | 2,894.567 | 1,007.150 | +65.21% | 11/11 |
| renderEmpty | 498.983 | 172.733 | +65.38% | 10/11 |
| map 2 | 260.267 | 89.867 | +65.47% | 11/11 |
| formatExchange | 1,071.250 | 369.450 | +65.51% | 11/11 |
| proxyPort | 866.567 | 296.384 | +65.80% | 11/11 |
| responseNewJson | 3,798.417 | 1,297.417 | +65.84% | 11/11 |
| policyPublic | 278.783 | 91.617 | +67.14% | 11/11 |
| uriSign_last | 3,334.567 | 1,086.150 | +67.43% | 11/11 |
| headerMany | 4,389.567 | 1,426.383 | +67.51% | 11/11 |
| target set | 3,707.717 | 1,201.300 | +67.60% | 11/11 |
| scalar-3968-latin | 3,288.717 | 1,054.433 | +67.94% | 11/11 |
| policyTtl | 318.683 | 102.083 | +67.97% | 11/11 |
| target pair | 16,362.750 | 5,223.300 | +68.08% | 11/11 |
| safeNew | 6,045.900 | 1,927.250 | +68.12% | 11/11 |
| uriSign_encoded | 3,040.250 | 965.133 | +68.25% | 11/11 |
| policyExpired | 318.550 | 101.017 | +68.29% | 11/11 |
| uriSign_middle | 3,353.167 | 1,062.850 | +68.30% | 11/11 |
| formatUnknown | 551.283 | 173.933 | +68.45% | 11/11 |
| wrong version | 5,968.084 | 1,879.133 | +68.51% | 11/11 |
| object-3968-latin | 3,276.217 | 1,030.066 | +68.56% | 11/11 |
| uriForScript | 1,536.067 | 482.917 | +68.56% | 11/11 |
| uriSign_first | 2,682.233 | 827.466 | +69.15% | 11/11 |
| preferredFreshAccept | 4,477.684 | 1,367.984 | +69.45% | 11/11 |
| formatContentJson | 909.166 | 276.600 | +69.58% | 11/11 |
| responseCookie | 484.950 | 146.666 | +69.76% | 11/11 |
| responsePrepareJson | 5,179.583 | 1,558.900 | +69.90% | 11/11 |
| relative | 462.450 | 137.483 | +70.27% | 10/11 |
| object-8192-latin | 6,581.534 | 1,953.433 | +70.32% | 11/11 |
| sibling | 2,142.166 | 634.984 | +70.36% | 11/11 |
| formatSubtype | 664.917 | 196.550 | +70.44% | 11/11 |
| policyFresh | 332.617 | 98.017 | +70.53% | 11/11 |
| scalar-8192-latin | 6,208.734 | 1,812.717 | +70.80% | 11/11 |
| uriPlain | 2,017.767 | 588.367 | +70.84% | 11/11 |
| networkMissingPort | 319.417 | 92.850 | +70.93% | 11/11 |
| formatBinary | 667.350 | 193.616 | +70.99% | 11/11 |
| object-3968-mixed | 3,615.683 | 1,045.434 | +71.09% | 11/11 |
| target remove | 8,396.900 | 2,417.466 | +71.21% | 11/11 |
| formatUnknownSuffix | 694.167 | 199.767 | +71.22% | 11/11 |
| sign | 3,643.550 | 1,046.716 | +71.27% | 11/11 |
| object-256-ascii | 586.850 | 168.067 | +71.36% | 11/11 |
| object-8192-mixed | 6,939.866 | 1,983.100 | +71.42% | 11/11 |
| fallback-toArray | 2,135.234 | 609.884 | +71.44% | 11/11 |
| responsePrepare | 4,379.766 | 1,247.083 | +71.53% | 11/11 |
| override list one | 124.366 | 35.234 | +71.67% | 11/11 |
| uriScript | 2,674.850 | 754.484 | +71.79% | 11/11 |
| fallback-getPayload | 2,198.116 | 617.634 | +71.90% | 11/11 |
| networkIpv6 | 371.416 | 103.767 | +72.06% | 11/11 |
| scalar-3968-mixed | 3,860.034 | 1,077.616 | +72.08% | 11/11 |
| networkCustomPort | 366.117 | 102.000 | +72.14% | 11/11 |
| relativeParent | 389.117 | 108.200 | +72.19% | 11/11 |
| policyNoTtl | 291.167 | 80.833 | +72.24% | 11/11 |
| responseNoAge | 271.083 | 73.633 | +72.84% | 11/11 |
| proxyHttpHost | 2,815.217 | 761.417 | +72.95% | 11/11 |
| newProxyOrigin | 6,500.017 | 1,751.933 | +73.05% | 11/11 |
| proxyTrusted | 379.133 | 100.917 | +73.38% | 11/11 |
| scalar-8192-mixed | 6,966.134 | 1,832.400 | +73.70% | 11/11 |
| map 4 | 509.367 | 132.983 | +73.89% | 11/11 |
| policyNewShared | 4,063.867 | 1,058.800 | +73.95% | 11/11 |
| renderEmptyCookie | 763.700 | 197.700 | +74.11% | 11/11 |
| relativeOutside | 398.917 | 102.917 | +74.20% | 11/11 |
| policySetPrivate | 3,075.533 | 787.750 | +74.39% | 11/11 |
| policyNewJson | 7,873.066 | 2,007.484 | +74.50% | 11/11 |
| newProxyHeader | 8,022.017 | 2,039.816 | +74.57% | 11/11 |
| uriInvalidSignature | 4,671.684 | 1,177.150 | +74.80% | 11/11 |
| formatExact | 780.316 | 195.983 | +74.88% | 10/11 |
| policyNoFresh | 316.017 | 79.250 | +74.92% | 11/11 |
| relativeColon | 444.183 | 111.383 | +74.92% | 11/11 |
| uriLegacyRotation | 4,926.567 | 1,230.533 | +75.02% | 11/11 |
| formatCanonical | 787.400 | 196.516 | +75.04% | 11/11 |
| uriEscaped | 3,480.134 | 865.600 | +75.13% | 11/11 |
| responseCookieRender | 2,063.883 | 510.467 | +75.27% | 11/11 |
| networkServerPort | 401.217 | 99.100 | +75.30% | 11/11 |
| uriPort | 3,159.234 | 771.000 | +75.60% | 11/11 |
| uriForPath | 1,810.166 | 439.634 | +75.71% | 11/11 |
| networkIpv6Host | 1,056.400 | 256.200 | +75.75% | 11/11 |
| policySetSharedMaxAge | 3,376.983 | 811.784 | +75.96% | 11/11 |
| renderScalarCookies | 855.733 | 205.267 | +76.01% | 11/11 |
| scalar-1024-ascii | 1,830.184 | 437.200 | +76.11% | 11/11 |
| formatSuffix | 857.433 | 204.234 | +76.18% | 11/11 |
| networkSpoof | 1,664.883 | 392.917 | +76.40% | 11/11 |
| override list reference | 163.834 | 38.600 | +76.44% | 11/11 |
| policyNoValidator | 350.333 | 79.617 | +77.27% | 11/11 |
| renderBody | 1,240.200 | 277.867 | +77.60% | 11/11 |
| override list three | 176.250 | 38.867 | +77.95% | 11/11 |
| fragment | 2,147.500 | 468.467 | +78.19% | 11/11 |
| networkPort | 530.650 | 115.734 | +78.19% | 11/11 |
| preferredUnknown | 704.234 | 151.667 | +78.46% | 11/11 |
| map 8 | 980.617 | 210.633 | +78.52% | 11/11 |
| newUntrusted | 3,896.684 | 834.584 | +78.58% | 11/11 |
| querySingle | 720.333 | 153.666 | +78.67% | 11/11 |
| override list binary | 196.867 | 41.217 | +79.06% | 11/11 |
| renderMixedCookies | 1,107.683 | 231.867 | +79.07% | 11/11 |
| responseRender | 1,225.600 | 251.867 | +79.45% | 11/11 |
| proxyForwarded | 4,002.133 | 818.067 | +79.56% | 11/11 |
| proxyOrigin | 3,699.584 | 754.717 | +79.60% | 11/11 |
| renderNewSorted | 11,352.683 | 2,308.000 | +79.67% | 11/11 |
| responseRenderJson | 1,236.866 | 250.800 | +79.72% | 11/11 |
| policySetOptions | 4,713.117 | 950.950 | +79.82% | 11/11 |
| networkCustomHost | 1,075.867 | 215.967 | +79.93% | 11/11 |
| relativePeer | 393.350 | 78.517 | +80.04% | 11/11 |
| policyNoValidatorMatch | 675.616 | 133.667 | +80.22% | 11/11 |
| map 16 | 2,003.150 | 394.567 | +80.30% | 11/11 |
| languageNewIana | 6,368.166 | 1,242.750 | +80.48% | 11/11 |
| target quoted | 2,375.083 | 457.416 | +80.74% | 11/11 |
| map 64 | 8,595.983 | 1,623.450 | +81.11% | 11/11 |
| map 24 | 3,071.600 | 579.500 | +81.13% | 11/11 |
| queryFlag | 526.617 | 98.184 | +81.36% | 11/11 |
| map 32 | 4,284.700 | 782.100 | +81.75% | 11/11 |
| 32 attributes | 3,039.283 | 547.917 | +81.97% | 11/11 |
| header split | 2,589.333 | 459.667 | +82.25% | 11/11 |
| map 48 | 6,518.984 | 1,136.616 | +82.56% | 11/11 |
| override list scalar | 245.067 | 42.633 | +82.60% | 11/11 |
| target get | 2,998.300 | 515.400 | +82.81% | 11/11 |
| target has | 2,957.583 | 506.600 | +82.87% | 11/11 |
| target alternate | 3,175.816 | 543.867 | +82.87% | 11/11 |
| target all | 3,065.267 | 509.850 | +83.37% | 11/11 |
| queryList | 1,651.867 | 271.667 | +83.55% | 11/11 |
| acceptCharsets | 5,067.417 | 830.500 | +83.61% | 11/11 |
| languageNewDuplicate | 8,034.867 | 1,302.634 | +83.79% | 11/11 |
| target multiple | 3,329.633 | 532.100 | +84.02% | 11/11 |
| object-1024-ascii | 1,669.117 | 264.117 | +84.18% | 11/11 |
| languageNewList | 14,544.133 | 2,281.250 | +84.31% | 11/11 |
| absolute | 1,875.067 | 290.184 | +84.52% | 11/11 |
| renderSorted | 7,010.516 | 1,051.250 | +85.00% | 11/11 |
| querySorted | 1,126.784 | 167.400 | +85.14% | 11/11 |
| preferredParseAccept | 9,427.117 | 1,395.450 | +85.20% | 11/11 |
| languageDefault | 971.966 | 140.567 | +85.54% | 11/11 |
| override list many | 1,180.200 | 167.017 | +85.85% | 11/11 |
| languageNewScript | 10,086.917 | 1,390.017 | +86.22% | 11/11 |
| queryNormalize | 1,235.550 | 169.683 | +86.27% | 11/11 |
| languageNewChoice | 17,694.250 | 2,374.167 | +86.58% | 11/11 |
| readerFirstAccess | 21,047.650 | 2,734.350 | +87.01% | 11/11 |
| acceptValues | 7,318.250 | 925.383 | +87.36% | 11/11 |
| networkOrigin | 1,476.966 | 181.450 | +87.71% | 11/11 |
| acceptEncodings | 7,415.050 | 894.217 | +87.94% | 11/11 |
| networkHttpHost | 1,217.883 | 144.600 | +88.13% | 11/11 |
| scalar-3968-ascii | 6,061.566 | 711.083 | +88.27% | 11/11 |
| object-3968-ascii | 5,949.433 | 685.283 | +88.48% | 11/11 |
| proxyUntrusted | 3,671.150 | 414.850 | +88.70% | 11/11 |
| queryRepeat | 1,318.366 | 147.300 | +88.83% | 11/11 |
| newForwarded | 18,673.217 | 2,082.117 | +88.85% | 11/11 |
| acceptWildcard | 8,440.350 | 929.650 | +88.99% | 11/11 |
| object-8192-ascii | 12,501.467 | 1,245.166 | +90.04% | 11/11 |
| scalar-8192-ascii | 11,857.833 | 1,113.533 | +90.61% | 11/11 |
| languageScript | 3,687.884 | 198.733 | +94.61% | 11/11 |
| languageScriptRegion | 3,280.283 | 171.883 | +94.76% | 11/11 |
| languageMatch | 3,746.733 | 184.183 | +95.08% | 11/11 |
| languageRegion | 3,721.900 | 179.750 | +95.17% | 11/11 |
| languageParent | 3,918.500 | 187.166 | +95.22% | 11/11 |
| languageFallback | 4,170.766 | 187.650 | +95.50% | 11/11 |

</details>

### routing

Routing · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/routing.json)

<details>
<summary>All 1102 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| static prefix binary | 1,910.650 | 1,936.700 | -1.36% | 5/11 |
| route chain 0 | 52.150 | 52.117 | +0.06% | 7/11 |
| authority regular blog | 888.866 | 883.800 | +0.57% | 6/11 |
| optional path regular important | 1,042.050 | 1,030.134 | +1.14% | 7/11 |
| capture empty | 42.733 | 41.850 | +2.07% | 8/11 |
| text quote boundary | 975.184 | 953.883 | +2.18% | 8/11 |
| absent chain 0 | 42.316 | 41.350 | +2.28% | 11/11 |
| optional path regular provided | 1,096.167 | 1,065.366 | +2.81% | 8/11 |
| optional context regular important | 1,106.867 | 1,069.917 | +3.34% | 9/11 |
| static prefix variable | 1,675.867 | 1,616.817 | +3.52% | 8/11 |
| authority regular no host | 716.184 | 689.483 | +3.73% | 10/11 |
| static prefix important | 1,670.817 | 1,606.517 | +3.85% | 7/11 |
| scheme check http | 36.765 | 35.345 | +3.86% | 10/11 |
| emitted path regular letters | 1,045.434 | 1,000.200 | +4.33% | 9/11 |
| host inline | 746.400 | 713.800 | +4.37% | 10/11 |
| scheme check hit | 36.812 | 35.193 | +4.40% | 10/11 |
| query defaults regular loose | 1,223.584 | 1,169.100 | +4.45% | 11/11 |
| query defaults regular empty | 1,054.767 | 1,007.500 | +4.48% | 10/11 |
| parameters regular override | 1,038.534 | 991.484 | +4.53% | 9/11 |
| query defaults regular same | 1,212.983 | 1,153.850 | +4.88% | 10/11 |
| parameters regular partial | 1,177.817 | 1,113.433 | +5.47% | 10/11 |
| optional path regular context | 1,090.666 | 1,029.950 | +5.57% | 8/11 |
| emitted path compiled utf8 | 1,123.333 | 1,060.483 | +5.59% | 10/11 |
| compiled pattern symbols | 893.700 | 842.416 | +5.74% | 6/11 |
| add defaults empty | 35.434 | 33.350 | +5.88% | 11/11 |
| compile aliases 2 | 874.534 | 822.800 | +5.92% | 10/11 |
| optional path regular partial | 1,244.267 | 1,170.417 | +5.94% | 10/11 |
| path inline | 775.533 | 728.666 | +6.04% | 10/11 |
| parameters regular default | 1,191.167 | 1,118.900 | +6.07% | 10/11 |
| optional path regular empty | 790.367 | 742.166 | +6.10% | 11/11 |
| scheme check empty | 33.455 | 31.387 | +6.18% | 9/11 |
| compiled pattern required | 1,727.717 | 1,616.666 | +6.43% | 8/11 |
| optional context regular explicit | 1,159.950 | 1,085.350 | +6.43% | 8/11 |
| host trace host static 0 | 1,296.817 | 1,210.383 | +6.67% | 11/11 |
| match page | 1,026.666 | 957.683 | +6.72% | 8/11 |
| static prefix optional | 1,692.900 | 1,578.167 | +6.78% | 11/11 |
| capture null | 57.733 | 53.800 | +6.81% | 9/11 |
| capture replace | 84.300 | 78.550 | +6.82% | 9/11 |
| add options empty | 32.967 | 30.717 | +6.83% | 10/11 |
| emitted path regular optional | 1,170.166 | 1,090.150 | +6.84% | 8/11 |
| emitted path regular number | 1,053.884 | 978.850 | +7.12% | 11/11 |
| static prefix slash | 1,855.250 | 1,720.350 | +7.27% | 10/11 |
| optional path regular mixed | 1,479.483 | 1,370.783 | +7.35% | 9/11 |
| emitted path regular slash | 1,144.984 | 1,060.633 | +7.37% | 9/11 |
| generated path compiled bytes | 1,143.734 | 1,059.017 | +7.41% | 10/11 |
| optional path regular changed | 1,857.000 | 1,719.367 | +7.41% | 9/11 |
| emitted path regular slug | 1,046.800 | 967.833 | +7.54% | 9/11 |
| static prefix literal | 878.866 | 812.200 | +7.59% | 8/11 |
| optional context regular changed | 1,149.267 | 1,061.034 | +7.68% | 10/11 |
| parameters regular fixed | 704.267 | 650.134 | +7.69% | 11/11 |
| authority regular plain | 715.550 | 660.384 | +7.71% | 10/11 |
| authority regular no scheme | 755.350 | 696.283 | +7.82% | 9/11 |
| emitted path regular dot | 1,163.617 | 1,072.467 | +7.83% | 10/11 |
| parameters regular one | 1,077.250 | 991.550 | +7.96% | 11/11 |
| text quote short | 1,092.667 | 1,004.083 | +8.11% | 7/11 |
| generated path compiled escaped | 1,313.800 | 1,205.900 | +8.21% | 10/11 |
| prefix trace 1024 | 279,864.500 | 256,708.500 | +8.27% | 11/11 |
| match requirements trace host | 1,327.567 | 1,217.100 | +8.32% | 7/11 |
| compiled pattern optional | 1,649.750 | 1,512.150 | +8.34% | 9/11 |
| compiled pattern important | 1,628.817 | 1,490.983 | +8.46% | 10/11 |
| scheme check wide | 53.583 | 49.023 | +8.51% | 10/11 |
| localized regular base 16 | 726.584 | 664.683 | +8.52% | 10/11 |
| compiled pattern nested | 3,061.833 | 2,798.483 | +8.60% | 9/11 |
| optional path regular inner | 1,391.050 | 1,270.616 | +8.66% | 9/11 |
| authority regular network | 782.450 | 713.867 | +8.77% | 10/11 |
| emitted path regular string | 1,040.584 | 949.233 | +8.78% | 11/11 |
| prefix trace 256 | 66,813.632 | 60,932.000 | +8.80% | 10/11 |
| cycle 2 | 654.933 | 596.200 | +8.97% | 11/11 |
| host trace vars static 0 | 1,453.883 | 1,323.133 | +8.99% | 7/11 |
| optional path regular index | 716.833 | 652.283 | +9.00% | 10/11 |
| static prefix space | 1,888.616 | 1,718.250 | +9.02% | 7/11 |
| emitted path regular suffix | 1,426.700 | 1,296.566 | +9.12% | 8/11 |
| authority regular custom | 775.917 | 704.700 | +9.18% | 11/11 |
| localized regular base 1 | 725.400 | 658.783 | +9.18% | 11/11 |
| host trace mixed static 0 | 1,442.600 | 1,309.883 | +9.20% | 9/11 |
| localized regular base 512 | 724.950 | 658.217 | +9.21% | 10/11 |
| compiled method static PROPFIND 0 | 266.750 | 242.184 | +9.21% | 11/11 |
| require caret | 154.466 | 140.134 | +9.28% | 10/11 |
| require dollar | 153.800 | 139.500 | +9.30% | 10/11 |
| prefix trace 64 | 17,594.013 | 15,949.256 | +9.35% | 9/11 |
| optional path regular required | 1,246.967 | 1,130.084 | +9.37% | 9/11 |
| expression trace wide | 3,019.466 | 2,734.967 | +9.42% | 10/11 |
| replace default integer | 66.934 | 60.567 | +9.51% | 11/11 |
| optional path regular root | 746.784 | 675.217 | +9.58% | 9/11 |
| optional context regular important override | 1,095.017 | 989.883 | +9.60% | 10/11 |
| default pattern host last | 2,167.300 | 1,958.966 | +9.61% | 8/11 |
| optional path regular prefix | 1,291.367 | 1,167.183 | +9.62% | 8/11 |
| capture groups host number | 2,432.666 | 2,197.450 | +9.67% | 8/11 |
| parameters regular host | 1,440.834 | 1,301.050 | +9.70% | 10/11 |
| scheme trace https 0 | 1,404.567 | 1,268.100 | +9.72% | 11/11 |
| capture numbers | 57.100 | 51.550 | +9.72% | 8/11 |
| host match host static 0 | 1,161.750 | 1,048.016 | +9.79% | 11/11 |
| new inline | 1,252.250 | 1,128.783 | +9.86% | 11/11 |
| query defaults regular explicit | 1,573.983 | 1,418.117 | +9.90% | 11/11 |
| capture groups path escaped | 1,943.400 | 1,748.217 | +10.04% | 10/11 |
| host trace vars static 8 | 6,148.917 | 5,523.617 | +10.17% | 10/11 |
| generated path regular plain | 1,066.416 | 956.767 | +10.28% | 11/11 |
| emitted path compiled escaped | 1,220.116 | 1,094.200 | +10.32% | 10/11 |
| emitted path regular lookaround | 1,083.234 | 971.333 | +10.33% | 10/11 |
| replace option string | 63.083 | 56.550 | +10.36% | 10/11 |
| schemes keys | 170.467 | 152.766 | +10.38% | 11/11 |
| replace option flag | 63.116 | 56.516 | +10.46% | 10/11 |
| schemes list | 142.350 | 127.450 | +10.47% | 11/11 |
| host trace mixed dynamic 0 | 1,549.683 | 1,387.216 | +10.48% | 9/11 |
| authority regular http | 790.400 | 706.967 | +10.56% | 11/11 |
| parameters regular context | 1,043.400 | 933.000 | +10.58% | 11/11 |
| authority regular https | 784.500 | 701.484 | +10.58% | 11/11 |
| emitted path regular host | 1,412.500 | 1,263.000 | +10.58% | 9/11 |
| replace option mixed | 63.000 | 56.316 | +10.61% | 11/11 |
| host trace host static 8 | 6,001.653 | 5,364.924 | +10.61% | 10/11 |
| parameters regular nine | 3,023.450 | 2,702.067 | +10.63% | 9/11 |
| scheme trace wss 0 | 1,405.633 | 1,255.484 | +10.68% | 11/11 |
| compiled method static GET 0 | 279.683 | 249.733 | +10.71% | 11/11 |
| static prefix dot | 1,947.950 | 1,738.383 | +10.76% | 11/11 |
| replace default mixed | 66.750 | 59.550 | +10.79% | 10/11 |
| replace default flag | 66.750 | 59.534 | +10.81% | 10/11 |
| generated path regular static | 708.050 | 630.966 | +10.89% | 11/11 |
| emitted path regular several | 1,946.633 | 1,734.333 | +10.91% | 8/11 |
| static prefix unicode | 1,919.984 | 1,710.000 | +10.94% | 8/11 |
| replace default string | 66.934 | 59.550 | +11.03% | 11/11 |
| parameters regular four | 1,755.017 | 1,561.200 | +11.04% | 10/11 |
| parameters regular eight | 2,850.800 | 2,532.317 | +11.17% | 10/11 |
| capture groups host plain | 2,562.966 | 2,274.783 | +11.24% | 8/11 |
| default pattern host dash | 3,377.917 | 2,997.717 | +11.26% | 7/11 |
| compiled pattern unicode | 1,971.400 | 1,749.400 | +11.26% | 9/11 |
| parameters regular locale | 1,478.833 | 1,310.766 | +11.36% | 11/11 |
| parameters regular two | 1,326.834 | 1,176.000 | +11.37% | 9/11 |
| compiled method dynamic PROPFIND 0 | 517.233 | 458.383 | +11.38% | 11/11 |
| compiled method static POST 0 | 271.617 | 240.683 | +11.39% | 11/11 |
| capture groups host escaped | 2,426.233 | 2,149.133 | +11.42% | 11/11 |
| static prefix dash | 1,907.550 | 1,689.433 | +11.43% | 10/11 |
| expression match wide | 2,845.683 | 2,520.216 | +11.44% | 9/11 |
| host compiled host dynamic 32 | 661.950 | 585.733 | +11.51% | 10/11 |
| optional path regular string | 837.450 | 740.434 | +11.58% | 9/11 |
| default pattern path last | 1,851.250 | 1,636.667 | +11.59% | 10/11 |
| authority regular ipv6 | 1,191.216 | 1,052.100 | +11.68% | 9/11 |
| host trace mixed dynamic 32 | 21,721.667 | 19,182.787 | +11.69% | 8/11 |
| capture groups path number | 1,913.300 | 1,688.433 | +11.75% | 9/11 |
| localized regular missing 16 | 814.266 | 718.050 | +11.82% | 8/11 |
| replace default list | 66.783 | 58.883 | +11.83% | 10/11 |
| match requirements regular host | 1,211.800 | 1,068.067 | +11.86% | 9/11 |
| static prefix adjacent | 1,867.217 | 1,645.000 | +11.90% | 9/11 |
| compiled pattern literal | 915.100 | 805.583 | +11.97% | 10/11 |
| query defaults regular mixed | 1,540.350 | 1,355.350 | +12.01% | 10/11 |
| methods lower | 142.933 | 125.766 | +12.01% | 10/11 |
| host trace host dynamic 8 | 6,480.144 | 5,697.502 | +12.08% | 9/11 |
| schemes bytes 33 | 121.133 | 106.467 | +12.11% | 11/11 |
| compiled scheme static http 0 | 299.650 | 263.316 | +12.13% | 10/11 |
| replace option list | 63.167 | 55.484 | +12.16% | 10/11 |
| host trace vars dynamic 32 | 21,512.213 | 18,895.547 | +12.16% | 10/11 |
| host trace mixed static 32 | 20,224.453 | 17,747.227 | +12.25% | 9/11 |
| parameters regular reverse | 1,377.967 | 1,209.183 | +12.25% | 11/11 |
| match requirements trace tenant | 1,566.133 | 1,373.750 | +12.28% | 10/11 |
| authority regular tenant | 1,176.984 | 1,032.350 | +12.29% | 11/11 |
| host trace mixed static 8 | 6,157.794 | 5,401.022 | +12.29% | 11/11 |
| scheme trace http 0 | 1,425.633 | 1,250.350 | +12.30% | 9/11 |
| host compiled host dynamic 8 | 599.950 | 525.650 | +12.38% | 9/11 |
| host trace vars dynamic 8 | 6,574.159 | 5,759.477 | +12.39% | 10/11 |
| optional path regular equal | 840.734 | 736.266 | +12.43% | 10/11 |
| compiled pattern bytes | 802.117 | 702.266 | +12.45% | 10/11 |
| host trace host dynamic 32 | 21,388.893 | 18,723.333 | +12.46% | 10/11 |
| compiled pattern domain | 1,526.800 | 1,335.967 | +12.50% | 10/11 |
| host trace vars dynamic 0 | 1,558.900 | 1,363.783 | +12.52% | 9/11 |
| localized regular missing 512 | 816.100 | 713.750 | +12.54% | 11/11 |
| schemes mixed | 185.716 | 162.400 | +12.55% | 11/11 |
| prefix trace 8 | 3,410.400 | 2,981.600 | +12.57% | 11/11 |
| host trace mixed dynamic 8 | 6,589.502 | 5,760.227 | +12.58% | 11/11 |
| static prefix long | 3,958.866 | 3,456.550 | +12.69% | 9/11 |
| methods bytes 33 | 122.667 | 106.917 | +12.84% | 11/11 |
| localized regular missing 1 | 823.550 | 717.650 | +12.86% | 10/11 |
| compiled pattern format | 2,959.117 | 2,576.184 | +12.94% | 10/11 |
| compiled method static HEAD 0 | 278.566 | 242.450 | +12.97% | 9/11 |
| schemes bytes 64 | 121.583 | 105.717 | +13.05% | 11/11 |
| compiled method dynamic POST 0 | 523.934 | 455.517 | +13.06% | 9/11 |
| schemes bytes 63 | 126.684 | 110.067 | +13.12% | 11/11 |
| host trace host static 32 | 20,290.000 | 17,623.893 | +13.14% | 9/11 |
| methods keys | 165.483 | 143.683 | +13.17% | 11/11 |
| capture groups path plain | 2,079.250 | 1,804.650 | +13.21% | 10/11 |
| import aliases overlap 1 | 404.417 | 350.917 | +13.23% | 9/11 |
| host compiled plain static 0 | 273.117 | 236.884 | +13.27% | 10/11 |
| optional path regular two | 924.984 | 802.166 | +13.28% | 9/11 |
| authority regular network port | 848.400 | 735.683 | +13.29% | 9/11 |
| compiled pattern trailing | 1,881.766 | 1,630.900 | +13.33% | 9/11 |
| capture groups path angle | 2,093.250 | 1,814.167 | +13.33% | 9/11 |
| add options single | 50.467 | 43.733 | +13.34% | 10/11 |
| localized regular fallback 16 | 920.300 | 797.217 | +13.37% | 11/11 |
| schemes bytes 257 | 126.800 | 109.834 | +13.38% | 10/11 |
| schemes bytes 256 | 126.366 | 109.433 | +13.40% | 11/11 |
| import aliases hide 1 | 540.684 | 468.200 | +13.41% | 11/11 |
| host trace vars static 32 | 20,526.667 | 17,761.667 | +13.47% | 11/11 |
| capture groups host angle | 2,591.334 | 2,242.200 | +13.47% | 10/11 |
| cycle 4 | 886.200 | 766.667 | +13.49% | 11/11 |
| host compiled host dynamic 0 | 585.234 | 506.233 | +13.50% | 11/11 |
| capture groups path quote | 2,156.883 | 1,865.350 | +13.52% | 11/11 |
| schemes bytes 255 | 131.450 | 113.650 | +13.54% | 11/11 |
| import aliases disjoint 1 | 400.066 | 345.884 | +13.54% | 8/11 |
| import overlap 1 | 414.450 | 357.817 | +13.66% | 11/11 |
| text quote pattern | 2,814.325 | 2,429.522 | +13.67% | 8/11 |
| host match vars static 0 | 1,321.500 | 1,140.584 | +13.69% | 9/11 |
| methods bytes 63 | 127.500 | 109.916 | +13.79% | 11/11 |
| require wide | 162.083 | 139.667 | +13.83% | 10/11 |
| methods bytes 257 | 127.733 | 110.067 | +13.83% | 11/11 |
| host trace host dynamic 0 | 1,492.600 | 1,285.700 | +13.86% | 11/11 |
| methods bytes 256 | 127.350 | 109.667 | +13.89% | 10/11 |
| methods mixed | 179.583 | 154.633 | +13.89% | 11/11 |
| scheme trace wss 1 | 2,507.066 | 2,157.834 | +13.93% | 10/11 |
| schemes binary | 134.850 | 116.050 | +13.94% | 11/11 |
| add requirements empty | 35.733 | 30.734 | +13.99% | 11/11 |
| methods bytes 64 | 123.050 | 105.817 | +14.01% | 11/11 |
| localized regular fallback 512 | 919.750 | 790.867 | +14.01% | 11/11 |
| static prefix default | 1,969.583 | 1,693.567 | +14.01% | 11/11 |
| emitted path regular utf8 | 1,223.317 | 1,051.484 | +14.05% | 10/11 |
| methods bytes 255 | 132.517 | 113.650 | +14.24% | 11/11 |
| scheme match https 0 | 1,279.017 | 1,096.867 | +14.24% | 10/11 |
| encoding regular binary query | 1,189.800 | 1,019.567 | +14.31% | 10/11 |
| scheme trace https 1 | 2,505.766 | 2,147.234 | +14.31% | 10/11 |
| host match mixed dynamic 0 | 1,408.500 | 1,205.650 | +14.40% | 7/11 |
| host match mixed static 0 | 1,323.883 | 1,132.833 | +14.43% | 9/11 |
| authority regular port | 847.484 | 724.516 | +14.51% | 10/11 |
| optional context regular root | 818.583 | 699.167 | +14.59% | 10/11 |
| host match vars static 8 | 4,596.870 | 3,922.534 | +14.67% | 10/11 |
| scheme match wss 0 | 1,287.083 | 1,098.267 | +14.67% | 10/11 |
| match item | 1,448.883 | 1,235.383 | +14.74% | 9/11 |
| query defaults regular nested | 1,576.817 | 1,344.250 | +14.75% | 9/11 |
| methods empty | 86.100 | 73.384 | +14.77% | 11/11 |
| localized regular regional 1 | 824.550 | 702.433 | +14.81% | 11/11 |
| authority regular secure | 850.066 | 724.000 | +14.83% | 9/11 |
| compiled scheme static https 0 | 299.483 | 255.050 | +14.84% | 10/11 |
| compiled scheme static custom 0 | 299.000 | 254.550 | +14.87% | 11/11 |
| schemes bytes 200 | 127.617 | 108.634 | +14.88% | 11/11 |
| optional path regular extra keys | 1,442.500 | 1,227.733 | +14.89% | 11/11 |
| localized regular regional 512 | 824.067 | 700.716 | +14.97% | 11/11 |
| scheme trace http 1 | 2,545.334 | 2,164.334 | +14.97% | 11/11 |
| host match vars dynamic 0 | 1,407.083 | 1,195.516 | +15.04% | 8/11 |
| require both | 162.633 | 138.150 | +15.05% | 10/11 |
| host match host dynamic 0 | 1,324.200 | 1,124.800 | +15.06% | 11/11 |
| localized regular fallback 1 | 928.500 | 788.400 | +15.09% | 11/11 |
| localized regular exact 512 | 829.617 | 704.017 | +15.14% | 11/11 |
| default pattern path long | 4,277.583 | 3,629.200 | +15.16% | 7/11 |
| host compiled plain dynamic 0 | 516.650 | 438.017 | +15.22% | 10/11 |
| compiled method dynamic HEAD 0 | 535.383 | 453.883 | +15.22% | 10/11 |
| require binary | 161.050 | 136.383 | +15.32% | 10/11 |
| host match host static 8 | 4,493.982 | 3,804.152 | +15.35% | 11/11 |
| import disjoint 1 | 414.500 | 350.850 | +15.36% | 11/11 |
| static prefix multi | 3,068.484 | 2,596.967 | +15.37% | 9/11 |
| scheme match http 0 | 1,270.783 | 1,075.467 | +15.37% | 10/11 |
| methods bytes 200 | 128.417 | 108.667 | +15.38% | 11/11 |
| optional path regular several | 1,410.417 | 1,193.400 | +15.39% | 9/11 |
| compiled method dynamic GET 0 | 537.300 | 454.067 | +15.49% | 11/11 |
| compiled scheme dynamic custom 0 | 555.784 | 469.683 | +15.49% | 11/11 |
| match requirements regular tenant | 1,419.467 | 1,199.066 | +15.53% | 10/11 |
| host match vars dynamic 32 | 15,613.893 | 13,188.893 | +15.53% | 8/11 |
| compiled pattern alternate | 3,069.450 | 2,591.517 | +15.57% | 11/11 |
| optional path regular one | 840.784 | 709.866 | +15.57% | 11/11 |
| localized regular exact 1 | 834.967 | 704.500 | +15.63% | 10/11 |
| localized regular exact 16 | 839.233 | 707.983 | +15.64% | 11/11 |
| default pattern host adjacent | 3,119.750 | 2,629.900 | +15.70% | 9/11 |
| add defaults single | 53.767 | 45.283 | +15.78% | 11/11 |
| host match vars dynamic 8 | 5,014.289 | 4,222.625 | +15.79% | 9/11 |
| compiled scheme dynamic https 0 | 555.100 | 467.434 | +15.79% | 8/11 |
| schemes wide | 126.900 | 106.750 | +15.88% | 9/11 |
| host compiled vars dynamic 32 | 785.217 | 659.867 | +15.96% | 10/11 |
| generated path regular reserved | 1,322.634 | 1,111.417 | +15.97% | 11/11 |
| host match host dynamic 8 | 4,898.466 | 4,115.072 | +15.99% | 11/11 |
| compiled scheme dynamic http 0 | 556.483 | 467.284 | +16.03% | 11/11 |
| cache export flag | 71.217 | 59.716 | +16.15% | 9/11 |
| schemes bytes 1024 | 148.010 | 124.100 | +16.15% | 11/11 |
| host match mixed static 32 | 14,263.893 | 11,956.667 | +16.18% | 10/11 |
| emitted path regular spaces | 1,222.117 | 1,024.350 | +16.18% | 9/11 |
| schemes empty | 85.617 | 71.750 | +16.20% | 11/11 |
| capture groups path named | 2,156.433 | 1,806.967 | +16.21% | 10/11 |
| optional context regular null | 866.734 | 725.400 | +16.31% | 9/11 |
| host match vars static 32 | 14,238.880 | 11,912.787 | +16.34% | 10/11 |
| iterate 1 | 264.717 | 221.467 | +16.34% | 10/11 |
| localized regular parent 1 | 950.667 | 794.967 | +16.38% | 10/11 |
| localized regular regional 16 | 845.283 | 706.650 | +16.40% | 11/11 |
| match requirements trace host rejections | 5,549.216 | 4,636.367 | +16.45% | 10/11 |
| compiled pattern both | 3,743.467 | 3,126.850 | +16.47% | 9/11 |
| methods wide | 127.534 | 106.516 | +16.48% | 11/11 |
| capture groups host quote | 2,656.050 | 2,217.833 | +16.50% | 11/11 |
| default pattern path literal | 2,061.516 | 1,721.167 | +16.51% | 10/11 |
| optional context regular cast | 903.000 | 753.433 | +16.56% | 11/11 |
| methods bytes 1024 | 149.060 | 124.349 | +16.58% | 11/11 |
| emitted path regular escaped | 1,313.850 | 1,095.433 | +16.62% | 10/11 |
| import aliases restore 1 | 538.417 | 448.884 | +16.63% | 10/11 |
| default pattern path adjacent | 2,754.583 | 2,295.717 | +16.66% | 9/11 |
| host match host dynamic 32 | 15,516.107 | 12,928.333 | +16.68% | 10/11 |
| trace root | 1,124.700 | 936.900 | +16.70% | 10/11 |
| scheme match wss 1 | 2,148.700 | 1,789.567 | +16.71% | 9/11 |
| authority regular required | 879.866 | 732.217 | +16.78% | 9/11 |
| default pattern path dash | 3,005.617 | 2,501.216 | +16.78% | 8/11 |
| default pattern host optional | 3,348.633 | 2,786.483 | +16.79% | 9/11 |
| matcher entry nested | 255.933 | 212.933 | +16.80% | 11/11 |
| encoding regular unicode fragment | 1,186.733 | 987.266 | +16.81% | 9/11 |
| localized regular parent 16 | 938.600 | 780.717 | +16.82% | 10/11 |
| localized regular multi 16 | 938.967 | 780.883 | +16.84% | 11/11 |
| optional context regular overridden | 903.467 | 751.083 | +16.87% | 11/11 |
| capture binary | 106.967 | 88.867 | +16.92% | 10/11 |
| host compiled vars dynamic 8 | 725.217 | 602.266 | +16.95% | 10/11 |
| host trace plain static 0 | 1,182.033 | 981.500 | +16.97% | 11/11 |
| host compiled mixed dynamic 32 | 793.516 | 658.650 | +17.00% | 9/11 |
| capture groups host named | 2,696.400 | 2,237.867 | +17.01% | 10/11 |
| host match mixed dynamic 32 | 15,720.000 | 13,034.440 | +17.08% | 11/11 |
| generated path regular escaped | 1,405.584 | 1,165.317 | +17.09% | 11/11 |
| optional path regular custom | 878.200 | 727.800 | +17.13% | 9/11 |
| trace directory | 1,235.500 | 1,023.700 | +17.14% | 10/11 |
| localized regular multi 512 | 942.150 | 780.567 | +17.15% | 11/11 |
| host match mixed dynamic 8 | 5,028.430 | 4,165.917 | +17.15% | 11/11 |
| host match mixed static 8 | 4,659.144 | 3,859.809 | +17.16% | 11/11 |
| static prefix lang | 3,015.533 | 2,496.800 | +17.20% | 9/11 |
| scheme trace wss 32 | 38,863.880 | 32,172.773 | +17.22% | 10/11 |
| cache export integer | 81.700 | 67.584 | +17.28% | 10/11 |
| attributes trace static mapping | 1,230.866 | 1,017.067 | +17.37% | 8/11 |
| text quote punctuation | 2,222.389 | 1,836.335 | +17.37% | 10/11 |
| scheme trace wss 8 | 10,327.917 | 8,531.437 | +17.39% | 11/11 |
| scheme trace http 32 | 38,942.227 | 32,153.333 | +17.43% | 10/11 |
| schemes eight | 277.734 | 229.250 | +17.46% | 11/11 |
| generated path regular bytes | 1,221.533 | 1,007.666 | +17.51% | 11/11 |
| replace 1 | 345.217 | 284.716 | +17.53% | 10/11 |
| static prefix followed | 3,173.634 | 2,616.667 | +17.55% | 9/11 |
| default pattern host literal | 2,497.817 | 2,058.817 | +17.58% | 10/11 |
| schemes upper | 130.983 | 107.933 | +17.60% | 10/11 |
| query defaults regular fragment | 1,738.167 | 1,431.733 | +17.63% | 9/11 |
| encoding regular binary fragment | 1,186.300 | 977.017 | +17.64% | 10/11 |
| static conflict first batch | 8,236.378 | 6,783.122 | +17.64% | 11/11 |
| scheme trace https 8 | 10,364.921 | 8,531.888 | +17.68% | 11/11 |
| methods binary | 135.150 | 111.200 | +17.72% | 11/11 |
| scheme match https 1 | 2,140.100 | 1,760.567 | +17.73% | 10/11 |
| encoding regular binary both | 1,450.066 | 1,192.034 | +17.79% | 11/11 |
| localized regular multi 1 | 955.783 | 785.617 | +17.80% | 10/11 |
| require plain | 153.200 | 125.866 | +17.84% | 10/11 |
| compiled pattern leading | 2,975.566 | 2,444.616 | +17.84% | 10/11 |
| host compiled vars dynamic 0 | 710.816 | 583.967 | +17.85% | 10/11 |
| attributes trace static replace | 1,194.067 | 980.800 | +17.86% | 9/11 |
| require inner | 155.733 | 127.883 | +17.88% | 11/11 |
| host compiled host static 0 | 327.417 | 268.483 | +18.00% | 11/11 |
| query defaults regular one | 1,177.933 | 965.467 | +18.04% | 11/11 |
| host compiled mixed dynamic 0 | 716.400 | 587.150 | +18.04% | 11/11 |
| match requirements regular host rejections | 4,620.284 | 3,786.050 | +18.06% | 10/11 |
| scheme check case | 45.123 | 36.967 | +18.08% | 10/11 |
| methods eight | 278.133 | 227.850 | +18.08% | 10/11 |
| default pattern path unicode | 3,050.633 | 2,498.350 | +18.10% | 10/11 |
| match requirements trace root | 1,151.517 | 942.133 | +18.18% | 9/11 |
| default pattern host tilde | 3,414.967 | 2,793.783 | +18.19% | 8/11 |
| localized regular other 16 | 900.134 | 736.266 | +18.20% | 10/11 |
| scheme trace https 32 | 39,107.227 | 31,971.667 | +18.25% | 9/11 |
| host compiled mixed dynamic 8 | 733.800 | 599.800 | +18.26% | 11/11 |
| match requirements trace slash | 1,253.684 | 1,024.433 | +18.29% | 8/11 |
| import resource 1 | 359.033 | 292.967 | +18.40% | 10/11 |
| scheme match http 1 | 2,160.233 | 1,761.433 | +18.46% | 11/11 |
| matcher entry both | 239.284 | 195.084 | +18.47% | 10/11 |
| localized regular parent 512 | 952.634 | 776.566 | +18.48% | 11/11 |
| match requirements trace custom | 1,205.400 | 982.600 | +18.48% | 10/11 |
| optional context regular default | 888.900 | 724.550 | +18.49% | 10/11 |
| optional path regular extra | 1,351.150 | 1,101.267 | +18.49% | 10/11 |
| parameters regular fixed query | 1,177.784 | 958.817 | +18.59% | 11/11 |
| replace option integer | 67.734 | 55.133 | +18.60% | 11/11 |
| default pattern path tilde | 3,007.717 | 2,447.100 | +18.64% | 11/11 |
| encoding regular plain query | 1,190.433 | 968.167 | +18.67% | 10/11 |
| optional path regular encoded | 1,456.033 | 1,184.000 | +18.68% | 9/11 |
| default pattern host dot | 2,528.484 | 2,055.450 | +18.71% | 9/11 |
| match news | 1,793.050 | 1,456.600 | +18.76% | 9/11 |
| query defaults regular disjoint | 1,573.400 | 1,277.983 | +18.78% | 11/11 |
| optional context regular identical | 894.750 | 725.800 | +18.88% | 10/11 |
| attributes trace static canonical | 1,231.583 | 998.966 | +18.89% | 10/11 |
| encoding regular mixed query | 1,230.450 | 996.983 | +18.97% | 10/11 |
| parameters regular extra | 1,580.166 | 1,280.317 | +18.98% | 11/11 |
| expression trace 8 | 1,561.717 | 1,265.067 | +19.00% | 10/11 |
| trace end | 1,542.300 | 1,249.034 | +19.01% | 11/11 |
| trace file | 1,187.900 | 961.466 | +19.06% | 10/11 |
| match requirements trace fixed | 1,210.283 | 979.467 | +19.07% | 10/11 |
| default pattern host slash | 2,541.883 | 2,057.050 | +19.07% | 11/11 |
| methods bytes 4096 | 271.661 | 219.765 | +19.10% | 11/11 |
| expression trace 64 | 1,635.283 | 1,322.167 | +19.15% | 9/11 |
| new root | 537.466 | 433.983 | +19.25% | 11/11 |
| trace many | 108,702.055 | 87,598.178 | +19.41% | 11/11 |
| prefix match 256 | 31,017.103 | 24,982.923 | +19.45% | 11/11 |
| default pattern host unicode | 3,502.934 | 2,821.300 | +19.46% | 11/11 |
| localized regular other 1 | 909.150 | 731.800 | +19.51% | 11/11 |
| prefix trace 1 | 1,606.700 | 1,293.100 | +19.52% | 9/11 |
| attributes trace static plain | 1,191.583 | 958.717 | +19.54% | 10/11 |
| methods single | 131.500 | 105.783 | +19.56% | 11/11 |
| encoding regular unicode query | 1,228.067 | 987.817 | +19.56% | 11/11 |
| host match host static 32 | 14,711.667 | 11,818.333 | +19.67% | 11/11 |
| default pattern host long | 4,754.633 | 3,817.833 | +19.70% | 10/11 |
| encoding regular mixed both | 1,496.367 | 1,200.417 | +19.78% | 11/11 |
| authority regular fragment | 1,273.784 | 1,019.650 | +19.95% | 10/11 |
| attributes trace many canonical | 1,710.233 | 1,367.734 | +20.03% | 10/11 |
| matcher entry methods | 253.600 | 202.784 | +20.04% | 10/11 |
| schemes bytes 4096 | 266.245 | 212.848 | +20.06% | 11/11 |
| compiled pattern host | 2,683.216 | 2,144.983 | +20.06% | 11/11 |
| schemes lower | 128.817 | 102.933 | +20.09% | 11/11 |
| prefix match 64 | 8,641.295 | 6,900.378 | +20.15% | 10/11 |
| expression trace 1 | 1,412.550 | 1,127.200 | +20.20% | 9/11 |
| matcher entry numeric | 256.633 | 204.700 | +20.24% | 10/11 |
| generated path regular hidden | 1,439.716 | 1,148.283 | +20.24% | 10/11 |
| default pattern path optional | 3,146.217 | 2,509.200 | +20.25% | 11/11 |
| parameters regular query | 1,529.767 | 1,220.034 | +20.25% | 11/11 |
| prefix match 1024 | 124,305.556 | 99,032.444 | +20.33% | 11/11 |
| new relative | 552.483 | 439.716 | +20.41% | 11/11 |
| trace prefix | 28,702.164 | 22,838.332 | +20.43% | 11/11 |
| expression trace 32 | 1,615.150 | 1,284.700 | +20.46% | 9/11 |
| optional path regular four | 1,024.866 | 814.750 | +20.50% | 9/11 |
| new empty | 541.483 | 429.916 | +20.60% | 10/11 |
| attributes match static mapping | 1,084.433 | 860.850 | +20.62% | 11/11 |
| method trace PROPFIND 8 | 9,921.029 | 7,869.134 | +20.68% | 9/11 |
| authority regular query | 1,281.900 | 1,016.567 | +20.70% | 11/11 |
| default pattern host important | 4,339.267 | 3,439.100 | +20.74% | 11/11 |
| match requirements trace explicit head | 1,222.283 | 968.600 | +20.75% | 10/11 |
| attributes trace pair replace | 1,430.117 | 1,132.350 | +20.82% | 10/11 |
| methods list | 128.650 | 101.783 | +20.88% | 10/11 |
| new slashes | 563.200 | 444.500 | +21.08% | 11/11 |
| attributes trace single replace | 1,351.067 | 1,065.883 | +21.11% | 10/11 |
| expression match 64 | 1,422.917 | 1,121.450 | +21.19% | 9/11 |
| default pattern path important | 3,972.700 | 3,123.200 | +21.38% | 10/11 |
| host absent | 98.717 | 77.500 | +21.49% | 11/11 |
| matcher entry duplicates | 275.666 | 216.167 | +21.58% | 9/11 |
| match requirements trace one rejection | 2,142.583 | 1,679.717 | +21.60% | 10/11 |
| require mixed | 177.416 | 139.067 | +21.62% | 10/11 |
| scheme trace http 8 | 10,919.076 | 8,558.065 | +21.62% | 10/11 |
| trace wide | 1,597.634 | 1,249.766 | +21.77% | 9/11 |
| attributes match single mapping | 1,233.817 | 964.550 | +21.82% | 9/11 |
| construct empty | 538.966 | 421.233 | +21.84% | 10/11 |
| methods many | 1,481.217 | 1,157.434 | +21.86% | 11/11 |
| schemes many | 1,483.550 | 1,159.066 | +21.87% | 11/11 |
| cached host fallback 1 | 407.550 | 318.400 | +21.87% | 9/11 |
| capture host | 115.584 | 90.250 | +21.92% | 9/11 |
| default pattern path dot | 2,163.233 | 1,688.667 | +21.94% | 10/11 |
| host empty | 97.384 | 75.966 | +21.99% | 11/11 |
| new absolute | 560.650 | 436.700 | +22.11% | 10/11 |
| scheme check custom | 49.837 | 38.805 | +22.14% | 10/11 |
| matcher entry localized | 287.433 | 223.800 | +22.14% | 10/11 |
| matcher entry post | 236.334 | 183.933 | +22.17% | 10/11 |
| new requirements empty | 536.734 | 417.400 | +22.23% | 11/11 |
| new spaces | 571.950 | 444.700 | +22.25% | 11/11 |
| attributes trace pair mapping | 1,476.084 | 1,147.284 | +22.28% | 10/11 |
| default pattern host following | 4,382.650 | 3,405.966 | +22.29% | 11/11 |
| attributes trace single mapping | 1,372.184 | 1,066.133 | +22.30% | 9/11 |
| attributes trace single plain | 1,341.867 | 1,042.366 | +22.32% | 9/11 |
| matcher entry binary | 236.400 | 183.617 | +22.33% | 11/11 |
| static conflict few static | 17,722.826 | 13,765.101 | +22.33% | 11/11 |
| default pattern path slash | 2,189.300 | 1,698.367 | +22.42% | 10/11 |
| match requirements trace head | 1,389.133 | 1,075.683 | +22.56% | 9/11 |
| matcher entry get | 228.666 | 176.850 | +22.66% | 10/11 |
| match requirements trace several rejections | 4,957.633 | 3,833.800 | +22.67% | 10/11 |
| capture groups host letters | 2,841.500 | 2,196.733 | +22.69% | 10/11 |
| match requirements regular root | 1,002.316 | 774.383 | +22.74% | 10/11 |
| method trace PROPFIND 0 | 1,334.550 | 1,030.700 | +22.77% | 10/11 |
| schemes single | 124.133 | 95.867 | +22.77% | 11/11 |
| methods upper | 123.617 | 95.400 | +22.83% | 11/11 |
| matcher entry scheme | 229.400 | 177.000 | +22.84% | 10/11 |
| slash root | 991.866 | 765.284 | +22.84% | 11/11 |
| match requirements trace variable | 1,375.850 | 1,061.383 | +22.86% | 8/11 |
| capture groups host lookaround | 2,912.450 | 2,246.167 | +22.88% | 9/11 |
| scheme match https 32 | 31,519.453 | 24,304.453 | +22.89% | 11/11 |
| host trace plain dynamic 0 | 1,347.683 | 1,039.134 | +22.89% | 10/11 |
| schemes bytes 65536 | 2,068.000 | 1,594.316 | +22.91% | 11/11 |
| expression match 32 | 1,410.316 | 1,086.633 | +22.95% | 9/11 |
| attributes trace single canonical | 1,391.017 | 1,071.583 | +22.96% | 11/11 |
| default pattern path several | 5,145.000 | 3,962.867 | +22.98% | 8/11 |
| method trace PATCH 0 | 1,333.283 | 1,026.783 | +22.99% | 11/11 |
| trace item | 1,344.534 | 1,035.133 | +23.01% | 11/11 |
| methods bytes 65536 | 2,085.526 | 1,605.263 | +23.03% | 11/11 |
| attributes trace many replace | 1,675.850 | 1,289.617 | +23.05% | 10/11 |
| scheme match wss 32 | 31,690.560 | 24,378.333 | +23.07% | 10/11 |
| match requirements regular slash | 1,104.166 | 849.050 | +23.10% | 9/11 |
| attributes match static replace | 1,054.000 | 806.984 | +23.44% | 11/11 |
| default pattern path multiple | 5,354.584 | 4,099.433 | +23.44% | 11/11 |
| scheme match wss 8 | 8,419.072 | 6,443.292 | +23.47% | 10/11 |
| scheme match http 32 | 31,751.667 | 24,294.453 | +23.49% | 10/11 |
| scheme match https 8 | 8,414.560 | 6,438.025 | +23.49% | 10/11 |
| expression match 8 | 1,392.300 | 1,063.367 | +23.63% | 10/11 |
| encoding regular plain fragment | 1,210.217 | 924.150 | +23.64% | 11/11 |
| method trace HEAD 0 | 1,376.017 | 1,050.017 | +23.69% | 11/11 |
| capture groups path atomic | 2,349.966 | 1,792.250 | +23.73% | 9/11 |
| match requirements regular fixed | 1,068.017 | 814.500 | +23.74% | 10/11 |
| slash end | 1,409.834 | 1,075.100 | +23.74% | 11/11 |
| attributes trace pair plain | 1,423.700 | 1,085.183 | +23.78% | 9/11 |
| host match plain static 0 | 1,048.284 | 798.166 | +23.86% | 9/11 |
| method trace GET 0 | 1,377.384 | 1,048.233 | +23.90% | 11/11 |
| prefix match 8 | 2,170.300 | 1,651.300 | +23.91% | 10/11 |
| optional context regular unicode | 1,010.917 | 768.816 | +23.95% | 11/11 |
| encoding regular plain both | 1,430.734 | 1,087.250 | +24.01% | 11/11 |
| capture groups host atomic | 2,829.267 | 2,148.517 | +24.06% | 11/11 |
| method trace PROPFIND 32 | 37,776.120 | 28,666.107 | +24.12% | 8/11 |
| attributes trace pair canonical | 1,484.850 | 1,125.550 | +24.20% | 8/11 |
| matcher entry defaults | 242.884 | 184.017 | +24.24% | 11/11 |
| attributes match static plain | 1,057.983 | 799.883 | +24.40% | 11/11 |
| method trace PATCH 1 | 2,376.866 | 1,795.900 | +24.44% | 11/11 |
| capture groups path nested | 2,523.234 | 1,905.400 | +24.49% | 11/11 |
| default pattern path following | 4,063.267 | 3,064.050 | +24.59% | 10/11 |
| generate item | 1,443.683 | 1,088.183 | +24.62% | 11/11 |
| slash directory | 1,111.934 | 837.666 | +24.67% | 11/11 |
| new binary | 578.333 | 435.334 | +24.73% | 11/11 |
| compiled method dynamic PROPFIND 1 | 636.767 | 479.034 | +24.77% | 10/11 |
| cycle 8 | 1,423.667 | 1,070.334 | +24.82% | 11/11 |
| capture groups host nested | 3,083.133 | 2,316.867 | +24.85% | 10/11 |
| cache export regex | 147.284 | 110.533 | +24.95% | 11/11 |
| method trace GET 1 | 2,430.100 | 1,823.100 | +24.98% | 9/11 |
| method trace PROPFIND 1 | 2,393.933 | 1,795.166 | +25.01% | 11/11 |
| optional path regular six | 1,147.916 | 859.950 | +25.09% | 8/11 |
| scheme check late | 55.072 | 41.240 | +25.12% | 11/11 |
| construct single | 611.917 | 457.966 | +25.16% | 11/11 |
| slash wide | 1,456.083 | 1,088.417 | +25.25% | 11/11 |
| replace 2 | 481.967 | 360.116 | +25.28% | 10/11 |
| attributes match pair mapping | 1,334.667 | 997.067 | +25.29% | 8/11 |
| match requirements regular explicit head | 1,084.017 | 808.933 | +25.38% | 10/11 |
| trace extension | 1,461.334 | 1,090.234 | +25.39% | 11/11 |
| import aliases single 1 | 226.184 | 168.600 | +25.46% | 11/11 |
| default pattern host several | 5,607.083 | 4,177.117 | +25.50% | 11/11 |
| match requirements regular custom | 1,069.583 | 795.950 | +25.58% | 10/11 |
| slash file | 1,064.050 | 791.683 | +25.60% | 11/11 |
| host name | 103.900 | 77.266 | +25.63% | 10/11 |
| route chain 1 | 146.134 | 108.367 | +25.84% | 11/11 |
| compiled method dynamic POST 1 | 644.883 | 477.116 | +26.02% | 11/11 |
| attributes match static canonical | 1,121.784 | 829.866 | +26.02% | 10/11 |
| expression match 1 | 1,253.800 | 926.800 | +26.08% | 9/11 |
| attributes match pair replace | 1,288.016 | 952.000 | +26.09% | 10/11 |
| method trace PATCH 8 | 9,862.816 | 7,285.650 | +26.13% | 11/11 |
| attributes match single replace | 1,208.467 | 892.100 | +26.18% | 10/11 |
| capture groups path lookaround | 2,396.150 | 1,764.367 | +26.37% | 10/11 |
| localized regular other 512 | 991.333 | 729.933 | +26.37% | 11/11 |
| attributes match pair plain | 1,275.084 | 937.850 | +26.45% | 9/11 |
| method trace GET 32 | 38,922.227 | 28,622.773 | +26.46% | 10/11 |
| new requirements anchor | 654.100 | 480.983 | +26.47% | 10/11 |
| method trace PATCH 32 | 37,763.333 | 27,753.880 | +26.51% | 8/11 |
| capture groups path letters | 2,323.183 | 1,706.033 | +26.56% | 11/11 |
| absent chain 1 | 135.166 | 99.216 | +26.60% | 10/11 |
| path relative | 125.433 | 92.017 | +26.64% | 10/11 |
| capture groups host utf8 | 3,126.166 | 2,290.717 | +26.72% | 11/11 |
| host variable | 105.500 | 77.216 | +26.81% | 11/11 |
| method trace HEAD 32 | 38,208.333 | 27,936.107 | +26.88% | 11/11 |
| scheme match http 8 | 8,815.733 | 6,437.877 | +26.97% | 11/11 |
| attributes trace many mapping | 1,722.100 | 1,256.750 | +27.02% | 9/11 |
| attributes match single plain | 1,204.650 | 877.816 | +27.13% | 9/11 |
| prefix match 1 | 1,334.717 | 971.150 | +27.24% | 9/11 |
| generate cart | 1,039.433 | 756.100 | +27.26% | 10/11 |
| capture groups path utf8 | 2,522.250 | 1,833.134 | +27.32% | 11/11 |
| matcher entry empty | 218.616 | 158.817 | +27.35% | 11/11 |
| host match plain dynamic 0 | 1,196.183 | 868.700 | +27.38% | 10/11 |
| method trace HEAD 1 | 2,479.300 | 1,800.034 | +27.40% | 11/11 |
| matcher entry dynamic | 224.984 | 163.233 | +27.45% | 11/11 |
| matcher entry fixed | 226.150 | 164.017 | +27.47% | 11/11 |
| capture path | 121.350 | 88.000 | +27.48% | 10/11 |
| compiled method dynamic GET 1 | 659.933 | 477.250 | +27.68% | 10/11 |
| compiled method dynamic HEAD 1 | 663.883 | 480.066 | +27.69% | 10/11 |
| optional path regular query | 1,326.033 | 958.617 | +27.71% | 10/11 |
| attributes trace many plain | 1,673.900 | 1,209.550 | +27.74% | 8/11 |
| match requirements regular variable | 1,225.317 | 885.200 | +27.76% | 10/11 |
| slash many | 5,852.612 | 4,225.054 | +27.81% | 10/11 |
| attributes match single canonical | 1,258.116 | 908.217 | +27.81% | 11/11 |
| method match PROPFIND 0 | 1,193.567 | 860.134 | +27.94% | 11/11 |
| text quote plain | 1,735.133 | 1,249.766 | +27.97% | 11/11 |
| match requirements regular head | 1,232.067 | 885.700 | +28.11% | 9/11 |
| slash prefix | 2,396.084 | 1,721.166 | +28.17% | 11/11 |
| method match PATCH 0 | 1,193.050 | 855.050 | +28.33% | 11/11 |
| localized regular alias parent 16 | 1,122.983 | 804.083 | +28.40% | 11/11 |
| matcher entry host | 218.700 | 156.583 | +28.40% | 11/11 |
| iterate 2 | 368.266 | 263.633 | +28.41% | 10/11 |
| construct mixed | 757.250 | 541.667 | +28.47% | 11/11 |
| method match GET 0 | 1,223.833 | 874.766 | +28.52% | 11/11 |
| localized regular alias parent 512 | 1,122.016 | 801.916 | +28.53% | 11/11 |
| host capture middle mixed | 598.517 | 427.650 | +28.55% | 10/11 |
| all 1 | 147.683 | 105.483 | +28.57% | 10/11 |
| import single 1 | 238.400 | 170.250 | +28.59% | 11/11 |
| attributes match many replace | 1,524.000 | 1,088.033 | +28.61% | 10/11 |
| method trace HEAD 8 | 9,985.108 | 7,127.708 | +28.62% | 10/11 |
| match requirements regular one rejection | 1,813.717 | 1,294.250 | +28.64% | 10/11 |
| compiled method static PROPFIND 1 | 369.067 | 263.334 | +28.65% | 11/11 |
| localized regular alias 16 | 1,021.750 | 726.633 | +28.88% | 11/11 |
| host capture middle replace | 596.267 | 423.817 | +28.92% | 10/11 |
| cache export binary | 152.134 | 108.133 | +28.92% | 11/11 |
| attributes match pair canonical | 1,347.750 | 957.017 | +28.99% | 9/11 |
| generated path regular literal | 1,381.734 | 980.517 | +29.04% | 11/11 |
| localized regular alias 512 | 1,021.850 | 723.733 | +29.17% | 11/11 |
| localized regular alias 1 | 1,022.600 | 723.633 | +29.24% | 11/11 |
| encoding regular reserved fragment | 1,328.633 | 938.467 | +29.37% | 11/11 |
| path slashes | 134.816 | 95.183 | +29.40% | 11/11 |
| optional context regular query | 1,370.134 | 965.800 | +29.51% | 11/11 |
| compiled scheme dynamic https 1 | 694.800 | 489.650 | +29.53% | 11/11 |
| host capture pair mixed | 676.433 | 476.250 | +29.59% | 8/11 |
| localized regular alias parent 1 | 1,135.867 | 799.600 | +29.60% | 10/11 |
| slash item | 1,229.100 | 864.150 | +29.69% | 11/11 |
| compiled scheme dynamic custom 1 | 697.133 | 489.667 | +29.76% | 10/11 |
| slash extension | 1,305.517 | 916.250 | +29.82% | 11/11 |
| host compiled mixed static 0 | 598.000 | 419.634 | +29.83% | 9/11 |
| host capture first mixed | 614.934 | 431.150 | +29.89% | 10/11 |
| query defaults regular many | 1,534.334 | 1,075.166 | +29.93% | 11/11 |
| cached host first 1 | 707.083 | 495.400 | +29.94% | 10/11 |
| host capture middle append | 598.150 | 418.383 | +30.05% | 11/11 |
| attributes match many plain | 1,510.833 | 1,056.433 | +30.08% | 9/11 |
| compiled method static HEAD 1 | 381.783 | 266.717 | +30.14% | 11/11 |
| compiled method static POST 1 | 374.000 | 260.733 | +30.29% | 11/11 |
| method match HEAD 0 | 1,248.250 | 869.967 | +30.31% | 10/11 |
| cached host first 32 | 702.166 | 489.250 | +30.32% | 11/11 |
| default pattern host multiple | 6,322.733 | 4,404.800 | +30.33% | 11/11 |
| compiled pattern long | 3,011.767 | 2,097.983 | +30.34% | 11/11 |
| method match PATCH 32 | 30,985.560 | 21,570.560 | +30.39% | 10/11 |
| host capture pair replace | 668.534 | 465.000 | +30.44% | 9/11 |
| method trace GET 8 | 10,348.975 | 7,198.105 | +30.45% | 10/11 |
| new requirements single | 645.667 | 448.900 | +30.47% | 11/11 |
| new requirements absolute | 693.984 | 482.200 | +30.52% | 11/11 |
| compiled scheme dynamic http 1 | 700.833 | 486.866 | +30.53% | 11/11 |
| attributes match many mapping | 1,593.884 | 1,107.234 | +30.53% | 10/11 |
| cache export multibyte | 139.300 | 96.566 | +30.68% | 11/11 |
| cached host first 16 | 703.100 | 486.984 | +30.74% | 10/11 |
| add options named | 104.867 | 72.533 | +30.83% | 11/11 |
| require absolute | 202.950 | 140.350 | +30.85% | 11/11 |
| matcher entry canonical | 260.450 | 180.066 | +30.86% | 11/11 |
| cached host first 4 | 706.416 | 488.050 | +30.91% | 10/11 |
| attributes match many canonical | 1,573.200 | 1,085.233 | +31.02% | 9/11 |
| host compiled vars static 0 | 614.033 | 423.133 | +31.09% | 10/11 |
| add defaults mixed | 110.833 | 76.250 | +31.20% | 11/11 |
| host capture first append | 619.716 | 425.800 | +31.29% | 11/11 |
| method match GET 1 | 2,069.900 | 1,420.334 | +31.38% | 11/11 |
| import priority 1 | 385.750 | 264.084 | +31.54% | 10/11 |
| cached host fallback 4 | 718.400 | 491.800 | +31.54% | 10/11 |
| generated path regular dots | 1,032.683 | 706.100 | +31.62% | 11/11 |
| compiled method static GET 1 | 381.683 | 260.216 | +31.82% | 11/11 |
| add caret | 176.384 | 120.167 | +31.87% | 11/11 |
| cached host after 1 | 807.666 | 549.950 | +31.91% | 10/11 |
| method match PROPFIND 32 | 31,061.120 | 21,146.667 | +31.92% | 10/11 |
| encoding regular reserved both | 1,765.067 | 1,199.700 | +32.03% | 11/11 |
| host capture first replace | 625.433 | 424.667 | +32.10% | 11/11 |
| host capture pair append | 668.533 | 453.283 | +32.20% | 10/11 |
| add options mixed | 108.550 | 73.533 | +32.26% | 11/11 |
| capture both | 154.767 | 104.784 | +32.30% | 10/11 |
| text quote linked | 4,249.666 | 2,876.166 | +32.32% | 10/11 |
| method match PATCH 1 | 2,045.934 | 1,381.167 | +32.49% | 11/11 |
| add dollar | 177.000 | 119.467 | +32.50% | 11/11 |
| compiled scheme static custom 1 | 409.017 | 273.967 | +33.02% | 11/11 |
| path empty | 111.583 | 74.717 | +33.04% | 11/11 |
| text quote nul | 3,036.414 | 2,032.762 | +33.05% | 10/11 |
| match requirements regular several rejections | 4,018.083 | 2,689.867 | +33.06% | 10/11 |
| method match PROPFIND 1 | 2,061.266 | 1,378.034 | +33.15% | 11/11 |
| host capture triple replace | 756.933 | 505.616 | +33.20% | 10/11 |
| compiled scheme static https 1 | 409.300 | 273.383 | +33.21% | 11/11 |
| text quote slashes | 2,769.508 | 1,848.940 | +33.24% | 11/11 |
| static conflict short | 20,682.154 | 13,779.923 | +33.37% | 11/11 |
| host capture triple mixed | 757.167 | 503.883 | +33.45% | 11/11 |
| common prefix fixed | 2,721.200 | 1,809.366 | +33.51% | 10/11 |
| path root | 114.284 | 75.966 | +33.53% | 11/11 |
| method match HEAD 1 | 2,123.300 | 1,411.133 | +33.54% | 11/11 |
| capture new | 78.750 | 52.300 | +33.59% | 9/11 |
| compiled scheme static http 1 | 409.817 | 272.083 | +33.61% | 10/11 |
| method match GET 8 | 8,135.978 | 5,400.119 | +33.63% | 9/11 |
| path spaces | 147.234 | 97.250 | +33.95% | 11/11 |
| text quote dash | 3,008.203 | 1,983.544 | +34.06% | 9/11 |
| text quote dots | 3,018.307 | 1,985.544 | +34.22% | 9/11 |
| cache export name | 122.517 | 80.433 | +34.35% | 11/11 |
| import alias 1 | 295.717 | 193.216 | +34.66% | 11/11 |
| text quote mixed | 3,520.200 | 2,298.667 | +34.70% | 10/11 |
| construct named | 746.950 | 486.617 | +34.85% | 11/11 |
| method match PROPFIND 8 | 8,083.484 | 5,260.527 | +34.92% | 11/11 |
| method match GET 32 | 32,018.333 | 20,796.667 | +35.05% | 11/11 |
| cached host after 4 | 1,116.333 | 722.800 | +35.25% | 10/11 |
| method match PATCH 8 | 8,030.534 | 5,174.188 | +35.57% | 11/11 |
| method match HEAD 32 | 31,984.453 | 20,606.667 | +35.57% | 10/11 |
| static conflict slash | 29,239.919 | 18,811.161 | +35.67% | 11/11 |
| host capture triple append | 767.966 | 493.200 | +35.78% | 10/11 |
| cache export path | 125.967 | 80.800 | +35.86% | 11/11 |
| add both | 184.683 | 118.416 | +35.88% | 11/11 |
| add binary | 182.816 | 117.133 | +35.93% | 11/11 |
| common prefix variable | 3,856.900 | 2,470.066 | +35.96% | 9/11 |
| method match HEAD 8 | 8,188.477 | 5,213.899 | +36.33% | 10/11 |
| construct packed | 749.166 | 476.950 | +36.34% | 11/11 |
| new wide | 704.933 | 447.350 | +36.54% | 11/11 |
| set options single | 102.250 | 64.716 | +36.71% | 11/11 |
| text quote unicode | 2,577.481 | 1,609.894 | +37.54% | 8/11 |
| text quote binary | 2,705.682 | 1,682.673 | +37.81% | 10/11 |
| add inner | 176.367 | 109.617 | +37.85% | 11/11 |
| query defaults regular changed | 2,112.367 | 1,307.184 | +38.12% | 11/11 |
| query defaults regular numeric | 2,146.917 | 1,325.583 | +38.26% | 11/11 |
| iterate 8 | 780.817 | 478.017 | +38.78% | 11/11 |
| add plain | 174.167 | 106.267 | +38.99% | 10/11 |
| encoding regular unicode both | 1,929.633 | 1,175.384 | +39.09% | 11/11 |
| import aliases hide 4 | 1,295.100 | 787.316 | +39.21% | 11/11 |
| encoding regular mixed fragment | 1,653.367 | 1,001.567 | +39.42% | 11/11 |
| path absolute | 132.917 | 80.517 | +39.42% | 11/11 |
| add mixed | 198.684 | 120.284 | +39.46% | 11/11 |
| host tree pair | 4,747.666 | 2,852.000 | +39.93% | 11/11 |
| cached host fallback 16 | 1,929.224 | 1,154.378 | +40.16% | 11/11 |
| set requirements empty | 67.084 | 40.100 | +40.22% | 11/11 |
| add wide | 186.217 | 111.234 | +40.27% | 11/11 |
| path binary | 132.500 | 78.716 | +40.59% | 11/11 |
| common prefix incomplete | 1,867.267 | 1,108.734 | +40.62% | 11/11 |
| cached host after 16 | 2,337.340 | 1,384.615 | +40.76% | 11/11 |
| add options packed | 113.417 | 66.683 | +41.21% | 11/11 |
| set defaults empty | 66.600 | 38.950 | +41.52% | 10/11 |
| common prefix bytes | 1,798.566 | 1,046.600 | +41.81% | 10/11 |
| compile aliases 8 | 6,263.897 | 3,637.821 | +41.92% | 11/11 |
| common prefix one | 487.983 | 283.400 | +41.92% | 11/11 |
| common prefix order | 3,293.400 | 1,910.733 | +41.98% | 11/11 |
| cached host after 32 | 3,967.949 | 2,285.256 | +42.41% | 11/11 |
| static conflict middle | 68,944.964 | 39,587.786 | +42.58% | 11/11 |
| cached host fallback 32 | 3,551.808 | 2,037.923 | +42.62% | 11/11 |
| new requirements mixed | 927.567 | 530.650 | +42.79% | 11/11 |
| set options mixed | 163.150 | 93.200 | +42.87% | 11/11 |
| encoding regular reserved query | 1,857.550 | 1,059.667 | +42.95% | 11/11 |
| common prefix unrelated | 2,138.806 | 1,213.485 | +43.26% | 11/11 |
| static conflict unicode | 38,042.481 | 21,529.654 | +43.41% | 10/11 |
| text quote path | 2,388.255 | 1,350.390 | +43.46% | 11/11 |
| static conflict many static | 95,058.727 | 53,662.864 | +43.55% | 11/11 |
| import aliases restore 4 | 1,247.466 | 702.500 | +43.69% | 10/11 |
| set options named | 162.783 | 91.650 | +43.70% | 11/11 |
| replace 8 | 1,019.017 | 570.700 | +44.00% | 10/11 |
| static conflict reject | 49,794.500 | 27,867.432 | +44.04% | 11/11 |
| route chain 2 | 229.166 | 128.017 | +44.14% | 11/11 |
| set options empty | 63.667 | 35.400 | +44.40% | 11/11 |
| encoding regular long query | 4,097.533 | 2,264.000 | +44.75% | 10/11 |
| import aliases overlap 4 | 788.567 | 435.350 | +44.79% | 11/11 |
| add absolute | 225.000 | 122.550 | +45.53% | 11/11 |
| all 2 | 221.366 | 119.317 | +46.10% | 10/11 |
| generated path compiled long | 9,771.867 | 5,229.000 | +46.49% | 11/11 |
| import aliases disjoint 4 | 771.450 | 412.800 | +46.49% | 11/11 |
| set defaults mixed | 177.450 | 94.933 | +46.50% | 11/11 |
| absent chain 2 | 220.667 | 117.950 | +46.55% | 10/11 |
| static conflict host | 57,004.049 | 30,379.073 | +46.71% | 11/11 |
| add defaults named | 107.867 | 57.333 | +46.85% | 11/11 |
| add requirements anchor | 136.550 | 71.700 | +47.49% | 11/11 |
| static conflict late | 55,096.154 | 28,919.872 | +47.51% | 11/11 |
| capture wide | 791.800 | 413.566 | +47.77% | 10/11 |
| static conflict long | 51,837.136 | 26,873.114 | +48.16% | 11/11 |
| generated path regular mixed | 1,420.650 | 733.716 | +48.35% | 10/11 |
| import overlap 4 | 878.783 | 447.800 | +49.04% | 11/11 |
| new requirements packed | 1,002.100 | 509.783 | +49.13% | 11/11 |
| compiled method dynamic HEAD 8 | 1,275.234 | 646.266 | +49.32% | 11/11 |
| static conflict methods | 59,212.390 | 29,884.146 | +49.53% | 11/11 |
| optional path compiled six | 1,062.867 | 535.200 | +49.65% | 11/11 |
| import resource 4 | 601.200 | 300.900 | +49.95% | 11/11 |
| set options packed | 166.467 | 82.666 | +50.34% | 11/11 |
| prefix order short | 5,061.334 | 2,513.000 | +50.35% | 10/11 |
| generated path regular long | 9,892.200 | 4,911.267 | +50.35% | 11/11 |
| static conflict priority | 45,129.000 | 22,368.596 | +50.43% | 11/11 |
| common prefix deep | 104,402.513 | 51,448.718 | +50.72% | 11/11 |
| common prefix utf8 | 2,184.800 | 1,075.067 | +50.79% | 11/11 |
| capture collisions | 756.334 | 371.450 | +50.89% | 10/11 |
| cache string line | 797.019 | 390.557 | +51.00% | 11/11 |
| common prefix nested | 4,421.019 | 2,164.265 | +51.05% | 10/11 |
| cycle 32 | 6,220.622 | 3,034.590 | +51.22% | 10/11 |
| import disjoint 4 | 872.200 | 425.267 | +51.24% | 11/11 |
| static conflict binary | 59,770.308 | 29,081.205 | +51.35% | 11/11 |
| set options wide | 1,035.333 | 503.333 | +51.38% | 11/11 |
| compiled method dynamic PROPFIND 8 | 1,274.300 | 618.900 | +51.43% | 11/11 |
| add defaults packed | 107.034 | 51.817 | +51.59% | 11/11 |
| set defaults single | 101.450 | 48.683 | +52.01% | 11/11 |
| compiled method dynamic POST 8 | 1,280.167 | 608.500 | +52.47% | 11/11 |
| host tree small | 9,052.800 | 4,284.800 | +52.67% | 11/11 |
| text quote large | 6,631.724 | 3,119.573 | +52.96% | 11/11 |
| optional path compiled four | 955.000 | 448.950 | +52.99% | 11/11 |
| set requirements anchor | 181.666 | 85.200 | +53.10% | 11/11 |
| compiled method dynamic GET 8 | 1,287.234 | 603.366 | +53.13% | 10/11 |
| add requirements single | 127.300 | 59.516 | +53.25% | 11/11 |
| import priority 4 | 898.500 | 416.483 | +53.65% | 11/11 |
| common prefix siblings | 2,316.666 | 1,068.567 | +53.87% | 10/11 |
| cache string spill | 245.283 | 113.100 | +53.89% | 11/11 |
| compiled method static HEAD 8 | 943.166 | 433.934 | +53.99% | 11/11 |
| all 8 | 556.666 | 254.367 | +54.31% | 11/11 |
| common prefix escape | 2,354.700 | 1,055.700 | +55.17% | 11/11 |
| compiled scheme dynamic custom 8 | 1,387.566 | 614.567 | +55.71% | 11/11 |
| host tree mixed | 168,144.769 | 74,260.141 | +55.84% | 11/11 |
| compiled scheme dynamic https 8 | 1,386.600 | 612.300 | +55.84% | 11/11 |
| unrooted | 312.384 | 137.850 | +55.87% | 11/11 |
| import aliases hide 16 | 4,090.467 | 1,802.600 | +55.93% | 11/11 |
| compiled method static PROPFIND 8 | 931.866 | 410.166 | +55.98% | 11/11 |
| compiled scheme dynamic http 8 | 1,388.000 | 608.200 | +56.18% | 11/11 |
| add requirements absolute | 175.200 | 76.483 | +56.35% | 11/11 |
| empty | 289.350 | 125.700 | +56.56% | 11/11 |
| host tree requirements | 128,639.154 | 55,580.128 | +56.79% | 11/11 |
| host tree dump | 358,330.128 | 154,019.231 | +57.02% | 11/11 |
| compiled method static POST 8 | 934.700 | 399.066 | +57.31% | 11/11 |
| encoding regular long both | 7,326.133 | 3,105.267 | +57.61% | 11/11 |
| optional path compiled several | 1,320.066 | 557.034 | +57.80% | 11/11 |
| cache string boundary | 173.816 | 72.917 | +58.05% | 10/11 |
| compiled method static GET 8 | 939.300 | 393.166 | +58.14% | 11/11 |
| optional path compiled prefix | 1,185.683 | 493.350 | +58.39% | 10/11 |
| import aliases single 4 | 423.267 | 175.566 | +58.52% | 11/11 |
| host compiled vars static 8 | 1,078.000 | 446.750 | +58.56% | 11/11 |
| directory | 294.333 | 121.867 | +58.60% | 11/11 |
| host compiled mixed static 8 | 1,077.217 | 445.667 | +58.63% | 11/11 |
| host tree optional | 99,925.279 | 41,112.380 | +58.86% | 11/11 |
| static conflict many | 107,261.231 | 43,959.923 | +59.02% | 11/11 |
| set requirements absolute | 219.783 | 90.000 | +59.05% | 11/11 |
| cache string controller | 499.833 | 203.866 | +59.21% | 10/11 |
| root | 261.700 | 106.017 | +59.49% | 11/11 |
| import aliases restore 16 | 3,922.067 | 1,572.334 | +59.91% | 11/11 |
| encoding regular long fragment | 4,067.000 | 1,618.466 | +60.20% | 11/11 |
| optional path compiled equal | 751.367 | 298.150 | +60.32% | 11/11 |
| optional path compiled two | 838.417 | 332.550 | +60.34% | 11/11 |
| host tree binary | 17,484.644 | 6,903.045 | +60.52% | 11/11 |
| optional path compiled partial | 1,129.850 | 441.817 | +60.90% | 11/11 |
| optional path compiled custom | 755.116 | 294.933 | +60.94% | 11/11 |
| optional path compiled encoded | 1,348.650 | 526.434 | +60.97% | 11/11 |
| optional path compiled one | 740.433 | 288.167 | +61.08% | 11/11 |
| compiled scheme static custom 8 | 1,042.466 | 404.833 | +61.17% | 11/11 |
| compiled scheme static https 8 | 1,047.100 | 402.166 | +61.59% | 11/11 |
| compiled scheme static http 8 | 1,043.933 | 400.266 | +61.66% | 11/11 |
| import alias 4 | 533.683 | 203.117 | +61.94% | 11/11 |
| construct wide | 2,450.800 | 922.466 | +62.36% | 11/11 |
| import single 4 | 474.984 | 177.883 | +62.55% | 11/11 |
| text quote end | 4,341.000 | 1,619.166 | +62.70% | 11/11 |
| host tree dynamic | 302,203.526 | 111,898.513 | +62.97% | 11/11 |
| route chain 4 | 443.650 | 164.000 | +63.03% | 11/11 |
| double slash | 353.317 | 130.366 | +63.10% | 10/11 |
| optional path compiled string | 755.217 | 278.083 | +63.18% | 11/11 |
| host compiled host static 8 | 797.500 | 292.383 | +63.34% | 11/11 |
| optional path compiled required | 1,120.583 | 409.900 | +63.42% | 11/11 |
| absent chain 4 | 439.567 | 160.317 | +63.53% | 11/11 |
| common prefix group | 3,042.634 | 1,108.900 | +63.55% | 11/11 |
| add options wide | 750.000 | 272.733 | +63.64% | 11/11 |
| host tree priorities | 37,132.212 | 13,440.705 | +63.80% | 11/11 |
| host tree methods | 52,037.260 | 18,737.587 | +63.99% | 11/11 |
| host tree static | 34,604.436 | 12,444.974 | +64.04% | 11/11 |
| different | 389.134 | 139.817 | +64.07% | 11/11 |
| host tree utf8 | 34,770.032 | 12,485.840 | +64.09% | 11/11 |
| optional context compiled overridden | 819.167 | 293.917 | +64.12% | 11/11 |
| optional path compiled empty | 698.500 | 250.433 | +64.15% | 11/11 |
| optional path compiled mixed | 1,367.267 | 489.634 | +64.19% | 11/11 |
| localized compiled exact 1 | 777.117 | 278.200 | +64.20% | 11/11 |
| optional context compiled default | 805.283 | 287.700 | +64.27% | 11/11 |
| compiled method static HEAD 32 | 2,750.750 | 980.500 | +64.36% | 11/11 |
| compiled method dynamic HEAD 32 | 3,320.750 | 1,175.416 | +64.60% | 11/11 |
| backslash | 345.100 | 121.850 | +64.69% | 11/11 |
| binary | 329.183 | 115.933 | +64.78% | 11/11 |
| localized compiled base 1 | 630.067 | 221.834 | +64.79% | 11/11 |
| localized compiled regional 1 | 763.400 | 267.867 | +64.91% | 11/11 |
| host tree localized | 52,609.375 | 18,428.288 | +64.97% | 10/11 |
| emitted path compiled lookaround | 993.066 | 347.516 | +65.01% | 11/11 |
| parameters compiled partial | 1,076.750 | 375.450 | +65.13% | 10/11 |
| localized compiled exact 16 | 775.433 | 270.033 | +65.18% | 11/11 |
| optional context compiled identical | 808.416 | 279.550 | +65.42% | 11/11 |
| optional path compiled root | 657.483 | 227.316 | +65.43% | 11/11 |
| localized compiled exact 512 | 777.317 | 268.633 | +65.44% | 11/11 |
| capture groups host many | 7,475.717 | 2,574.683 | +65.56% | 11/11 |
| emitted path compiled letters | 946.250 | 325.133 | +65.64% | 11/11 |
| localized compiled regional 16 | 766.200 | 263.250 | +65.64% | 11/11 |
| host tree defaults | 70,504.282 | 24,166.667 | +65.72% | 11/11 |
| localized compiled alias 512 | 764.033 | 261.533 | +65.77% | 11/11 |
| localized compiled regional 512 | 768.433 | 262.983 | +65.78% | 11/11 |
| localized compiled alias 16 | 765.516 | 261.800 | +65.80% | 11/11 |
| prefix order eight | 10,864.718 | 3,714.343 | +65.81% | 11/11 |
| optional context compiled root | 736.184 | 251.366 | +65.86% | 11/11 |
| emitted path compiled optional | 1,069.866 | 365.233 | +65.86% | 11/11 |
| localized compiled other 16 | 703.466 | 239.900 | +65.90% | 10/11 |
| parameters compiled default | 1,091.300 | 371.583 | +65.95% | 11/11 |
| parameters compiled fixed | 606.184 | 206.050 | +66.01% | 11/11 |
| localized compiled alias 1 | 762.584 | 258.700 | +66.08% | 11/11 |
| generated path compiled static | 607.134 | 205.667 | +66.12% | 11/11 |
| first colon | 393.433 | 132.967 | +66.20% | 10/11 |
| optional context compiled cast | 820.650 | 276.550 | +66.30% | 11/11 |
| optional path compiled query | 1,149.283 | 385.917 | +66.42% | 11/11 |
| localized compiled parent 1 | 857.950 | 287.717 | +66.46% | 11/11 |
| import aliases overlap 16 | 2,557.800 | 857.400 | +66.48% | 11/11 |
| localized compiled parent 16 | 848.700 | 283.366 | +66.61% | 11/11 |
| localized compiled multi 1 | 861.517 | 287.467 | +66.63% | 11/11 |
| localized compiled parent 512 | 843.850 | 281.567 | +66.63% | 11/11 |
| host tree large | 205,099.346 | 68,424.692 | +66.64% | 11/11 |
| set requirements single | 175.267 | 58.183 | +66.80% | 11/11 |
| emitted path compiled slug | 938.350 | 311.500 | +66.80% | 11/11 |
| localized compiled other 1 | 703.917 | 232.867 | +66.92% | 11/11 |
| localized compiled multi 512 | 857.917 | 283.066 | +67.01% | 11/11 |
| localized compiled other 512 | 703.166 | 231.016 | +67.15% | 11/11 |
| localized compiled multi 16 | 858.516 | 280.950 | +67.27% | 11/11 |
| optional context compiled null | 781.900 | 255.134 | +67.37% | 11/11 |
| cache string local | 245.667 | 80.000 | +67.44% | 10/11 |
| parent | 386.584 | 125.783 | +67.46% | 11/11 |
| parameters compiled one | 960.667 | 312.200 | +67.50% | 11/11 |
| localized compiled alias parent 16 | 841.183 | 273.167 | +67.53% | 11/11 |
| localized compiled alias parent 512 | 838.967 | 272.117 | +67.57% | 11/11 |
| localized compiled missing 1 | 697.284 | 226.033 | +67.58% | 11/11 |
| host tree shared | 66,680.026 | 21,544.872 | +67.69% | 11/11 |
| optional path compiled inner | 1,276.567 | 411.000 | +67.80% | 11/11 |
| path wide | 278.184 | 89.317 | +67.89% | 11/11 |
| add requirements mixed | 391.700 | 125.750 | +67.90% | 11/11 |
| compiled method dynamic PROPFIND 32 | 3,345.668 | 1,071.416 | +67.98% | 11/11 |
| optional context compiled unicode | 926.100 | 295.500 | +68.09% | 11/11 |
| compiled method static PROPFIND 32 | 2,747.750 | 876.166 | +68.11% | 11/11 |
| localized compiled alias parent 1 | 849.083 | 270.683 | +68.12% | 11/11 |
| query defaults compiled empty | 968.667 | 308.534 | +68.15% | 11/11 |
| optional path compiled important | 934.050 | 296.817 | +68.22% | 11/11 |
| optional path compiled index | 620.700 | 197.200 | +68.23% | 10/11 |
| generated path compiled plain | 958.850 | 304.183 | +68.28% | 11/11 |
| optional context compiled query | 1,302.366 | 411.650 | +68.39% | 11/11 |
| authority compiled http | 693.967 | 219.284 | +68.40% | 11/11 |
| compiled method dynamic POST 32 | 3,289.250 | 1,036.166 | +68.50% | 11/11 |
| emitted path compiled number | 951.817 | 299.317 | +68.55% | 11/11 |
| iterate 32 | 4,057.533 | 1,275.600 | +68.56% | 11/11 |
| parameters compiled host | 1,337.700 | 420.517 | +68.56% | 11/11 |
| localized compiled base 512 | 634.967 | 199.550 | +68.57% | 11/11 |
| encoding compiled long both | 7,712.000 | 2,423.000 | +68.58% | 10/11 |
| localized compiled base 16 | 634.033 | 198.934 | +68.62% | 11/11 |
| optional path compiled changed | 1,708.450 | 533.800 | +68.76% | 11/11 |
| parameters compiled locale | 1,326.416 | 414.150 | +68.78% | 11/11 |
| emitted path compiled suffix | 1,313.750 | 409.567 | +68.82% | 11/11 |
| emitted path compiled spaces | 1,121.167 | 349.200 | +68.85% | 11/11 |
| authority compiled no host | 617.467 | 192.017 | +68.90% | 11/11 |
| optional path compiled context | 971.617 | 302.100 | +68.91% | 11/11 |
| authority compiled https | 688.917 | 214.200 | +68.91% | 11/11 |
| parameters compiled override | 924.600 | 287.016 | +68.96% | 11/11 |
| optional context compiled changed | 1,048.200 | 325.284 | +68.97% | 11/11 |
| set defaults named | 163.983 | 50.667 | +69.10% | 11/11 |
| authority compiled network | 679.116 | 209.733 | +69.12% | 11/11 |
| authority compiled plain | 615.783 | 189.517 | +69.22% | 11/11 |
| authority compiled no scheme | 655.400 | 201.450 | +69.26% | 11/11 |
| authority compiled ipv6 | 1,087.717 | 333.934 | +69.30% | 11/11 |
| compiled method static POST 32 | 2,748.916 | 843.000 | +69.33% | 11/11 |
| authority compiled tenant | 1,085.367 | 332.700 | +69.35% | 11/11 |
| import aliases disjoint 16 | 2,371.534 | 726.733 | +69.36% | 11/11 |
| authority compiled custom | 671.267 | 205.666 | +69.36% | 11/11 |
| capture groups path many | 7,144.900 | 2,188.750 | +69.37% | 11/11 |
| set requirements mixed | 439.117 | 134.434 | +69.39% | 11/11 |
| localized compiled fallback 1 | 772.900 | 236.534 | +69.40% | 11/11 |
| optional context compiled explicit | 1,059.033 | 324.100 | +69.40% | 11/11 |
| query defaults compiled same | 1,109.134 | 339.117 | +69.43% | 11/11 |
| localized compiled missing 16 | 697.150 | 213.033 | +69.44% | 11/11 |
| query defaults compiled loose | 1,142.184 | 348.200 | +69.51% | 11/11 |
| emitted path compiled string | 922.684 | 281.100 | +69.53% | 11/11 |
| parameters compiled two | 1,212.717 | 368.950 | +69.58% | 11/11 |
| compiled method dynamic GET 32 | 3,340.916 | 1,015.250 | +69.61% | 10/11 |
| common prefix optional | 3,830.900 | 1,159.733 | +69.73% | 11/11 |
| localized compiled missing 512 | 699.717 | 211.700 | +69.74% | 11/11 |
| optional path compiled provided | 1,049.683 | 316.900 | +69.81% | 11/11 |
| cache string joined | 995.533 | 300.066 | +69.86% | 10/11 |
| authority compiled port | 747.000 | 225.017 | +69.88% | 11/11 |
| cache string page | 407.767 | 122.750 | +69.90% | 10/11 |
| partial | 426.817 | 128.083 | +69.99% | 11/11 |
| authority compiled network port | 743.867 | 222.666 | +70.07% | 11/11 |
| import overlap 16 | 2,910.600 | 870.800 | +70.08% | 11/11 |
| authority compiled secure | 751.150 | 224.250 | +70.15% | 11/11 |
| compiled method static GET 32 | 2,749.832 | 820.916 | +70.15% | 11/11 |
| encoding compiled unicode both | 1,437.266 | 428.167 | +70.21% | 11/11 |
| parameters compiled reverse | 1,250.917 | 369.834 | +70.43% | 11/11 |
| set defaults packed | 168.633 | 49.633 | +70.57% | 11/11 |
| localized compiled fallback 16 | 767.650 | 225.350 | +70.64% | 11/11 |
| encoding compiled binary both | 1,354.750 | 396.750 | +70.71% | 10/11 |
| parameters compiled context | 913.050 | 266.983 | +70.76% | 11/11 |
| localized compiled fallback 512 | 772.516 | 224.834 | +70.90% | 11/11 |
| encoding compiled mixed fragment | 1,100.367 | 319.833 | +70.93% | 11/11 |
| emitted path compiled several | 1,823.967 | 529.984 | +70.94% | 11/11 |
| optional context compiled important | 999.850 | 289.867 | +71.01% | 10/11 |
| emitted path compiled host | 1,326.300 | 383.550 | +71.08% | 11/11 |
| emitted path compiled dot | 1,055.250 | 304.433 | +71.15% | 11/11 |
| parameters compiled query | 1,359.084 | 389.800 | +71.32% | 11/11 |
| parameters compiled eight | 2,657.316 | 760.533 | +71.38% | 11/11 |
| parameters compiled four | 1,634.483 | 465.984 | +71.49% | 11/11 |
| new requirements wide | 4,835.337 | 1,371.128 | +71.64% | 11/11 |
| parameters compiled nine | 3,058.617 | 866.167 | +71.68% | 11/11 |
| authority compiled required | 782.566 | 220.633 | +71.81% | 11/11 |
| optional path compiled extra | 1,173.517 | 329.467 | +71.92% | 11/11 |
| optional context compiled important override | 1,009.150 | 283.100 | +71.95% | 11/11 |
| space | 434.334 | 121.784 | +71.96% | 11/11 |
| emitted path compiled slash | 1,036.450 | 290.050 | +72.02% | 11/11 |
| query defaults compiled explicit | 1,471.616 | 411.417 | +72.04% | 11/11 |
| generated path compiled reserved | 1,228.750 | 343.017 | +72.08% | 11/11 |
| generated path compiled dots | 929.434 | 259.250 | +72.11% | 11/11 |
| authority compiled blog | 793.300 | 221.217 | +72.11% | 11/11 |
| import aliases overlap 1024 | 141,263.889 | 39,356.556 | +72.14% | 11/11 |
| encoding compiled unicode fragment | 1,100.700 | 306.484 | +72.16% | 11/11 |
| compiled scheme dynamic custom 32 | 3,666.082 | 1,019.584 | +72.19% | 11/11 |
| encoding compiled plain both | 1,230.234 | 341.933 | +72.21% | 10/11 |
| compiled scheme dynamic https 32 | 3,639.750 | 1,007.250 | +72.33% | 11/11 |
| static conflict large | 371,506.385 | 102,596.154 | +72.38% | 11/11 |
| import aliases hide 64 | 22,422.276 | 6,188.833 | +72.40% | 11/11 |
| compiled scheme dynamic http 32 | 3,634.832 | 999.416 | +72.50% | 11/11 |
| encoding compiled plain fragment | 1,011.250 | 277.600 | +72.55% | 11/11 |
| sibling | 353.667 | 96.450 | +72.73% | 11/11 |
| import priority 16 | 2,886.267 | 785.667 | +72.78% | 11/11 |
| query defaults compiled nested | 1,520.216 | 409.784 | +73.04% | 11/11 |
| compiled scheme static custom 32 | 3,084.334 | 824.000 | +73.28% | 11/11 |
| import disjoint 16 | 2,766.533 | 735.733 | +73.41% | 11/11 |
| import aliases overlap 64 | 8,952.186 | 2,377.942 | +73.44% | 11/11 |
| encoding compiled binary fragment | 1,093.017 | 290.233 | +73.45% | 11/11 |
| compiled scheme static https 32 | 3,084.166 | 813.334 | +73.63% | 11/11 |
| query defaults compiled mixed | 1,420.833 | 373.417 | +73.72% | 11/11 |
| query defaults compiled numeric | 1,500.733 | 393.250 | +73.80% | 11/11 |
| parameters compiled extra | 1,370.084 | 358.834 | +73.81% | 11/11 |
| import aliases overlap 256 | 34,697.667 | 9,073.718 | +73.85% | 11/11 |
| route chain 8 | 920.367 | 240.683 | +73.85% | 10/11 |
| compiled scheme static http 32 | 3,095.334 | 804.584 | +74.01% | 11/11 |
| generated path compiled hidden | 1,347.583 | 349.750 | +74.05% | 11/11 |
| other colon | 407.900 | 104.684 | +74.34% | 11/11 |
| encoding compiled mixed both | 1,819.067 | 466.234 | +74.37% | 11/11 |
| query defaults compiled one | 1,028.350 | 263.300 | +74.40% | 10/11 |
| absent chain 8 | 913.400 | 231.233 | +74.68% | 11/11 |
| query defaults compiled changed | 1,460.667 | 369.384 | +74.71% | 11/11 |
| encoding compiled mixed query | 1,158.033 | 292.533 | +74.74% | 11/11 |
| replace 32 | 6,418.867 | 1,612.533 | +74.88% | 11/11 |
| generated path compiled literal | 1,288.167 | 322.267 | +74.98% | 11/11 |
| cache export sparse | 818.667 | 202.266 | +75.29% | 11/11 |
| add requirements packed | 458.934 | 113.283 | +75.32% | 11/11 |
| encoding compiled unicode query | 1,127.333 | 277.117 | +75.42% | 11/11 |
| cache export defaults | 871.948 | 212.986 | +75.57% | 11/11 |
| import aliases restore 64 | 21,805.288 | 5,263.083 | +75.86% | 10/11 |
| import overlap 1024 | 166,504.667 | 39,828.778 | +76.08% | 11/11 |
| compile aliases 32 | 93,083.500 | 22,146.000 | +76.21% | 11/11 |
| cache string late | 1,361.500 | 321.834 | +76.36% | 11/11 |
| query defaults compiled many | 1,341.233 | 315.767 | +76.46% | 11/11 |
| import resource 16 | 1,491.600 | 349.867 | +76.54% | 11/11 |
| encoding compiled long query | 4,051.667 | 936.600 | +76.88% | 11/11 |
| set requirements packed | 514.083 | 118.000 | +77.05% | 11/11 |
| set requirements wide | 4,324.250 | 990.519 | +77.09% | 11/11 |
| import overlap 64 | 10,469.821 | 2,389.955 | +77.17% | 11/11 |
| import aliases disjoint 64 | 8,286.859 | 1,888.090 | +77.22% | 11/11 |
| import aliases disjoint 256 | 32,534.179 | 7,364.308 | +77.36% | 11/11 |
| encoding compiled long fragment | 4,268.800 | 963.666 | +77.43% | 11/11 |
| optional path compiled extra keys | 1,789.400 | 403.866 | +77.43% | 11/11 |
| authority compiled query | 1,198.116 | 264.483 | +77.93% | 11/11 |
| deep parent | 1,003.866 | 221.283 | +77.96% | 11/11 |
| import aliases disjoint 1024 | 137,240.778 | 30,134.222 | +78.04% | 11/11 |
| encoding compiled reserved both | 1,655.150 | 362.017 | +78.13% | 11/11 |
| import overlap 256 | 40,858.974 | 8,849.359 | +78.34% | 11/11 |
| query defaults compiled fragment | 2,035.184 | 440.150 | +78.37% | 11/11 |
| all 32 | 3,534.934 | 762.133 | +78.44% | 11/11 |
| host compiled mixed static 32 | 2,493.167 | 531.434 | +78.68% | 11/11 |
| host compiled vars static 32 | 2,502.917 | 529.000 | +78.86% | 11/11 |
| prefix order nested | 58,599.096 | 12,271.897 | +79.06% | 11/11 |
| generated path compiled mixed | 1,333.100 | 277.300 | +79.20% | 11/11 |
| cache export sequential | 466.587 | 95.688 | +79.49% | 11/11 |
| encoding compiled reserved query | 1,250.083 | 255.834 | +79.53% | 11/11 |
| add requirements wide | 4,145.163 | 842.147 | +79.68% | 11/11 |
| add defaults wide | 780.867 | 156.667 | +79.94% | 11/11 |
| import aliases hide 256 | 110,185.897 | 22,065.179 | +79.97% | 11/11 |
| prefix order dynamic | 38,629.225 | 7,721.014 | +80.01% | 11/11 |
| query defaults compiled disjoint | 1,791.617 | 353.450 | +80.27% | 11/11 |
| cycle 128 | 49,877.211 | 9,813.632 | +80.32% | 11/11 |
| import aliases single 16 | 1,160.533 | 224.733 | +80.64% | 10/11 |
| cache string binary | 834.784 | 161.315 | +80.68% | 11/11 |
| import disjoint 64 | 9,867.788 | 1,892.359 | +80.82% | 11/11 |
| prefix order middle | 41,373.299 | 7,915.816 | +80.87% | 11/11 |
| import disjoint 1024 | 158,037.000 | 30,189.778 | +80.90% | 11/11 |
| authority compiled fragment | 1,609.600 | 305.450 | +81.02% | 11/11 |
| common prefix wide | 36,679.750 | 6,916.667 | +81.14% | 11/11 |
| prefix order last | 41,759.068 | 7,870.469 | +81.15% | 11/11 |
| cache export generator | 2,394.329 | 450.620 | +81.18% | 11/11 |
| cache export entry | 1,726.308 | 320.846 | +81.41% | 11/11 |
| prefix order escape | 48,263.587 | 8,922.703 | +81.51% | 11/11 |
| prefix order first | 42,817.748 | 7,893.422 | +81.57% | 11/11 |
| cache string multibyte | 906.412 | 167.017 | +81.57% | 11/11 |
| prefix order parent | 45,313.101 | 8,337.862 | +81.60% | 11/11 |
| cache string early | 1,366.250 | 250.750 | +81.65% | 11/11 |
| prefix order group | 42,753.022 | 7,832.428 | +81.68% | 11/11 |
| cache export aliases | 11,358.500 | 2,009.115 | +82.31% | 11/11 |
| import disjoint 256 | 38,770.282 | 6,850.436 | +82.33% | 11/11 |
| prefix order class | 44,409.420 | 7,836.652 | +82.35% | 11/11 |
| import alias 16 | 1,423.200 | 250.667 | +82.39% | 11/11 |
| import aliases restore 256 | 109,017.103 | 19,061.974 | +82.51% | 11/11 |
| prefix order utf8 | 47,491.551 | 8,287.138 | +82.55% | 11/11 |
| prefix order wide | 39,881.410 | 6,934.026 | +82.61% | 11/11 |
| host compiled host static 32 | 2,183.150 | 378.800 | +82.65% | 11/11 |
| encoding compiled reserved fragment | 1,648.100 | 283.250 | +82.81% | 11/11 |
| encoding compiled binary query | 1,528.534 | 257.166 | +83.18% | 11/11 |
| prefix order bytes | 49,238.225 | 8,267.812 | +83.21% | 11/11 |
| parameters compiled fixed query | 1,548.150 | 258.284 | +83.32% | 11/11 |
| import single 16 | 1,363.000 | 226.134 | +83.41% | 11/11 |
| encoding compiled plain query | 1,540.250 | 254.516 | +83.48% | 11/11 |
| import aliases hide 1024 | 604,300.889 | 99,050.889 | +83.61% | 11/11 |
| prefix order barrier | 45,814.616 | 7,440.514 | +83.76% | 11/11 |
| cache export matcher | 28,648.769 | 4,593.218 | +83.97% | 11/11 |
| import aliases restore 1024 | 571,032.333 | 87,300.889 | +84.71% | 11/11 |
| new requirements plain | 3,679.087 | 554.487 | +84.93% | 11/11 |
| import priority 64 | 17,236.378 | 2,512.558 | +85.42% | 11/11 |
| cache export ids | 2,583.731 | 329.731 | +87.24% | 11/11 |
| route chain 32 | 5,430.288 | 690.705 | +87.28% | 11/11 |
| cache string regex | 1,534.500 | 193.918 | +87.36% | 11/11 |
| cache string path | 1,612.579 | 203.327 | +87.39% | 11/11 |
| add requirements plain | 2,898.772 | 364.183 | +87.44% | 11/11 |
| absent chain 32 | 4,766.292 | 589.744 | +87.63% | 11/11 |
| prefix order alphabet | 90,702.688 | 11,040.365 | +87.83% | 11/11 |
| cache export long | 1,667.616 | 200.450 | +87.98% | 11/11 |
| iterate 256 | 77,092.410 | 8,408.115 | +89.09% | 11/11 |
| cache string defaults | 2,458.484 | 258.426 | +89.49% | 11/11 |
| cache string large | 4,662.694 | 456.633 | +90.21% | 11/11 |
| import resource 64 | 5,197.917 | 504.808 | +90.29% | 11/11 |
| import priority 256 | 90,651.718 | 8,631.410 | +90.48% | 11/11 |
| cache string localized | 3,564.500 | 336.538 | +90.56% | 11/11 |
| import aliases single 64 | 4,279.115 | 381.942 | +91.07% | 11/11 |
| iterate 1024 | 431,857.474 | 35,892.526 | +91.69% | 11/11 |
| import priority 1024 | 491,569.444 | 40,800.889 | +91.70% | 11/11 |
| deep common | 3,566.917 | 293.400 | +91.77% | 11/11 |
| replace 256 | 138,057.692 | 11,273.513 | +91.83% | 11/11 |
| import alias 64 | 5,123.667 | 402.244 | +92.15% | 11/11 |
| cycle 512 | 528,737.500 | 40,862.500 | +92.27% | 11/11 |
| import single 64 | 5,066.237 | 383.545 | +92.43% | 11/11 |
| set defaults wide | 991.666 | 74.666 | +92.47% | 11/11 |
| replace 1024 | 657,072.368 | 47,379.421 | +92.79% | 11/11 |
| compile aliases 128 | 2,845,708.500 | 199,614.750 | +92.99% | 11/11 |
| all 256 | 73,823.718 | 4,949.782 | +93.30% | 11/11 |
| import aliases single 1024 | 68,388.889 | 4,518.556 | +93.39% | 11/11 |
| import aliases single 256 | 16,246.795 | 1,057.692 | +93.49% | 11/11 |
| import resource 256 | 19,785.256 | 1,161.333 | +94.13% | 11/11 |
| import resource 1024 | 80,634.222 | 4,435.111 | +94.50% | 11/11 |
| set requirements plain | 3,190.705 | 172.676 | +94.59% | 11/11 |
| import single 1024 | 80,800.889 | 4,365.778 | +94.60% | 11/11 |
| import single 256 | 19,476.487 | 1,052.333 | +94.60% | 11/11 |
| import alias 256 | 19,501.051 | 1,009.615 | +94.82% | 11/11 |
| absent chain 128 | 39,793.842 | 2,030.684 | +94.90% | 11/11 |
| route chain 128 | 48,219.316 | 2,394.737 | +95.03% | 11/11 |
| all 1024 | 405,728.105 | 18,945.158 | +95.33% | 11/11 |
| common prefix long | 48,026.867 | 2,212.234 | +95.39% | 11/11 |
| import alias 1024 | 80,115.778 | 3,453.778 | +95.69% | 11/11 |
| route chain 512 | 540,133.400 | 9,037.500 | +98.33% | 11/11 |
| absent chain 512 | 533,354.200 | 8,791.700 | +98.35% | 11/11 |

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

HttpKernel · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-named-arguments.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| zero | 100.017 | 104.800 | -4.78% | 2/11 |
| cached | 30.867 | 32.100 | -4.00% | 2/11 |
| object default | 256.500 | 251.367 | +2.00% | 10/11 |
| internal | 214.483 | 163.583 | +23.73% | 11/11 |
| invokable | 199.483 | 145.550 | +27.04% | 11/11 |
| first class | 199.350 | 145.416 | +27.05% | 10/11 |
| one | 198.900 | 144.817 | +27.19% | 10/11 |
| method | 199.283 | 143.133 | +28.18% | 11/11 |
| keyed tail | 296.333 | 197.083 | +33.49% | 10/11 |
| variadic | 282.433 | 174.883 | +38.08% | 11/11 |
| static | 282.216 | 172.400 | +38.91% | 10/11 |
| references | 284.866 | 171.700 | +39.73% | 11/11 |
| empty tail | 267.783 | 159.734 | +40.35% | 11/11 |
| supplied | 265.150 | 154.767 | +41.63% | 11/11 |
| inherited | 325.017 | 174.817 | +46.21% | 11/11 |
| defaults | 323.650 | 172.683 | +46.65% | 11/11 |
| three | 327.183 | 161.183 | +50.74% | 10/11 |
| sparse | 338.267 | 152.417 | +54.94% | 10/11 |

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

EventDispatcher · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/dispatcher-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| compiledEmpty | 70.271 | 74.479 | 75.825 | -7.90% | 0/11 |
| compiledStoppable | 132.467 | 136.954 | 132.400 | +0.05% | 6/11 |
| compiledFourListeners | 242.233 | 239.758 | 240.458 | +0.73% | 5/11 |
| compiledListener | 116.254 | 120.954 | 110.225 | +5.19% | 11/11 |
| compiledStopped | 100.300 | 105.175 | 93.942 | +6.34% | 11/11 |
| singleListener | 142.333 | 189.454 | 117.812 | +17.23% | 11/11 |

</details>

### foundation-calls

HttpFoundation · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/foundation-calls.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| parameterHookedError | 416.954 | 492.129 | 479.525 | -15.01% | 0/11 |
| duplicateFileError | 1,384.700 | 1,388.404 | 1,466.225 | -5.89% | 1/11 |
| streamJsonStrings1000 | 113,016.700 | 115,235.400 | 114,287.500 | -1.12% | 8/11 |
| eventStreamThree | 223.154 | 222.779 | 222.387 | +0.34% | 6/11 |
| streamJsonNumbers1000 | 110,235.450 | 110,872.900 | 107,587.500 | +2.40% | 8/11 |
| eventStreamEmpty | 55.700 | 54.750 | 54.029 | +3.00% | 7/11 |
| streamJsonEmptyArrays1000 | 272,333.350 | 285,462.500 | 261,700.000 | +3.90% | 10/11 |
| streamJsonText1000 | 1,070,143.750 | 1,102,943.750 | 1,008,125.000 | +5.80% | 10/11 |
| responseMultiHeaders | 1,521.604 | 1,547.263 | 1,407.379 | +7.51% | 10/11 |
| parameterHookedArray | 117.467 | 133.146 | 106.146 | +9.64% | 10/11 |
| duplicateSubclass | 1,231.750 | 1,317.946 | 1,083.371 | +12.05% | 10/11 |
| responseHeaders | 758.754 | 785.108 | 640.663 | +15.56% | 11/11 |
| sessionAttributeGet | 234.475 | 247.929 | 192.221 | +18.02% | 11/11 |
| streamJsonObjects1000 | 704,189.600 | 716,520.850 | 564,575.000 | +19.83% | 11/11 |
| streamJsonMap1000 | 566,752.100 | 586,695.850 | 421,683.300 | +25.60% | 11/11 |
| streamJson1000 | 502,487.500 | 513,841.700 | 349,891.650 | +30.37% | 11/11 |
| ipSubnetHit | 258.613 | 263.529 | 165.800 | +35.89% | 11/11 |
| responseCookies | 3,246.792 | 3,305.183 | 1,934.846 | +40.41% | 11/11 |
| ipSubnetMiss | 263.754 | 274.283 | 155.458 | +41.06% | 11/11 |
| streamJsonNested1000 | 1,013,864.550 | 1,028,004.150 | 579,745.850 | +42.82% | 11/11 |
| privateRanges | 8,487.042 | 8,201.209 | 2,730.625 | +67.83% | 11/11 |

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

FrameworkBundle · 2026-12-28 · [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| fpm_boot | 0.139 | 0.156 | -12.26% | 2/11 |
| warm_boot | 19.191 | 21.108 | -9.99% | 1/11 |
| cold_ten_requests | 54.418 | 55.130 | -1.31% | 4/11 |
| cold_boot | 210.094 | 210.149 | -0.03% | 4/11 |
| fpm_ten_requests | 1.026 | 0.876 | +14.59% | 11/11 |
| warm_ten_requests | 1.045 | 0.877 | +16.06% | 11/11 |

</details>
