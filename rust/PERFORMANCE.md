# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 29/29 | 0 | +28.11% | +1.55% | +50.48% |
| [HttpFoundation](#http-foundation) | 791/792 | 1 | +35.72% | -0.26% | +95.22% |
| [Routing](#routing) | 1101/1102 | 1 | +43.16% | -1.72% | +98.28% |
| [HttpKernel](#kernel-events) | 119/121 | 2 | +29.08% | -3.47% | +75.39% |
| [Config](#config-resources) | 80/81 | 1 | +51.41% | -2.76% | +94.59% |
| [DependencyInjection](#compile-finalization) | 495/497 | 2 | +39.50% | -0.75% | +91.62% |
| [Serializer](#serializer-calls) | 30/30 | 0 | +87.20% | +58.93% | +97.46% |
| [Validator](#validator-calls) | 12/12 | 0 | +94.09% | +72.34% | +96.59% |
| [PropertyAccess](#property-calls) | 9/9 | 0 | +67.33% | +53.08% | +84.57% |
| [Yaml](#yaml-calls) | 4/5 | 1 | +94.69% | -0.42% | +96.87% |
| [JsonPath](#json-path-calls) | 8/8 | 0 | +68.62% | +1.51% | +86.69% |
| [JsonStreamer](#json-streamer-calls) | 9/9 | 0 | +51.40% | +2.29% | +68.28% |
| [Mime](#mime-calls) | 5/5 | 0 | +39.00% | +22.93% | +91.47% |
| [ErrorHandler](#error-calls) | 3/3 | 0 | +38.28% | +26.62% | +62.58% |
| [ObjectMapper](#object-mapper-calls) | 7/7 | 0 | +85.99% | +53.21% | +91.42% |
| [Uid](#uid-calls) | 8/8 | 0 | +79.81% | +73.75% | +91.45% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +40.57% | +39.42% | +47.52% |
| [FrameworkBundle](#bundle) | 2/6 | 4 | -0.39% | -4.47% | +21.00% |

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
| [event-dispatcher](#event-dispatcher) | 2026-12-31 | [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) | 23/23 | +37.56% |
| [http-foundation](#http-foundation) | 2026-12-31 | [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) | 766/766 | +36.12% |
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
| [dispatcher-calls](#dispatcher-calls) | 2026-12-31 | [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) | 6/6 | +5.00% |
| [foundation-calls](#foundation-calls) | 2026-12-31 | [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) | 20/21 | +15.73% |
| [container-calls](#container-calls) | 2026-12-30 | [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) | 1/1 | +21.71% |
| [serializer-calls](#serializer-calls) | 2027-01-02 | [`d016e209f2`](https://github.com/taciclei/symfony/commit/d016e209f2d247788ac06e57fe811bf4091cac94) | 30/30 | +87.20% |
| [validator-calls](#validator-calls) | 2027-01-02 | [`301f17dacc`](https://github.com/taciclei/symfony/commit/301f17dacc9ddd2689840f67db4e85bdb68cbb93) | 12/12 | +94.09% |
| [property-calls](#property-calls) | 2027-01-02 | [`f346b81afe`](https://github.com/taciclei/symfony/commit/f346b81afecaf9d7823296df0d1e6adacd606bfb) | 9/9 | +67.33% |
| [yaml-calls](#yaml-calls) | 2027-01-02 | [`7b066000cf`](https://github.com/taciclei/symfony/commit/7b066000cfffc9e1c4b70c1f0af6d0e6a57eb36a) | 4/5 | +94.69% |
| [json-path-calls](#json-path-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 8/8 | +68.62% |
| [json-streamer-calls](#json-streamer-calls) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 9/9 | +51.40% |
| [mime-calls](#mime-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 5/5 | +39.00% |
| [error-calls](#error-calls) | 2026-12-27 | [`00ae85efd8`](https://github.com/taciclei/symfony/commit/00ae85efd84aabf7dbdc4f4605e86eec63be5bba) | 3/3 | +38.28% |
| [object-mapper-calls](#object-mapper-calls) | 2026-12-31 | [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) | 7/7 | +85.99% |
| [uid-calls](#uid-calls) | 2026-12-30 | [`b98046594b`](https://github.com/taciclei/symfony/commit/b98046594b1c9d99cc0fb624c99162ee69a22e83) | 8/8 | +79.81% |
| [http-calls](#http-calls) | 2027-01-02 | [`a238cc1bad`](https://github.com/taciclei/symfony/commit/a238cc1bad55301836b4fec142cc5137f302357c) | 5/5 | +85.22% |
| [json-controller](#json-controller) | 2026-12-28 | [`fbddfe7693`](https://github.com/taciclei/symfony/commit/fbddfe769323ce8d5a0a0c0ebc17ff0f6e25c0da) | 4/4 | +40.57% |
| [bundle](#bundle) | 2026-12-31 | [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) | 2/6 | -0.39% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-31 · [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty | 83.850 | 76.829 | +8.37% | 11/11 |
| dispatch 1 | 146.817 | 128.963 | +12.16% | 11/11 |
| present | 44.763 | 38.663 | +13.63% | 11/11 |
| dispatch 16 | 841.421 | 726.013 | +13.72% | 11/11 |
| dispatch 4 | 297.167 | 252.033 | +15.19% | 11/11 |
| stoppable 1 | 160.275 | 130.983 | +18.28% | 11/11 |
| missing | 48.288 | 39.171 | +18.88% | 11/11 |
| absent | 50.317 | 39.871 | +20.76% | 11/11 |
| stoppable 4 | 354.342 | 254.729 | +28.11% | 11/11 |
| stoppable 16 | 1,071.100 | 743.587 | +30.58% | 11/11 |
| priority 4 | 134.433 | 84.100 | +37.44% | 11/11 |
| priority 16 | 134.317 | 83.862 | +37.56% | 11/11 |
| priority 1 | 134.600 | 83.304 | +38.11% | 11/11 |
| stopped 16 | 124.325 | 75.200 | +39.51% | 11/11 |
| get 1 | 80.442 | 48.621 | +39.56% | 11/11 |
| stopped 4 | 124.350 | 75.133 | +39.58% | 11/11 |
| get 16 | 80.733 | 48.550 | +39.86% | 11/11 |
| get 4 | 80.733 | 48.542 | +39.87% | 11/11 |
| stopped 1 | 125.075 | 74.846 | +40.16% | 11/11 |
| argument | 65.875 | 39.100 | +40.65% | 11/11 |
| has 16 | 84.250 | 42.558 | +49.49% | 11/11 |
| has 4 | 84.625 | 42.050 | +50.31% | 11/11 |
| has 1 | 84.987 | 42.083 | +50.48% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-31 · [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| renderHeadersEmpty | 83.667 | 82.967 | +0.84% | 6/11 |
| virtual expression | 257.284 | 253.384 | +1.52% | 11/11 |
| limit empty | 764.150 | 747.950 | +2.12% | 8/11 |
| statusReference | 50.634 | 49.334 | +2.57% | 8/11 |
| virtual attribute | 131.400 | 127.683 | +2.83% | 10/11 |
| missing | 478.083 | 463.117 | +3.13% | 9/11 |
| missingRequestSession | 312.633 | 299.066 | +4.34% | 10/11 |
| early | 65.817 | 62.766 | +4.63% | 11/11 |
| bodyNoArray | 485.233 | 461.250 | +4.94% | 11/11 |
| fixed relative | 115.667 | 109.600 | +5.25% | 10/11 |
| limit override 2 | 508.467 | 480.133 | +5.57% | 8/11 |
| bodyEncoding | 910.233 | 858.184 | +5.72% | 9/11 |
| readerInheritedPath | 46.300 | 43.650 | +5.72% | 10/11 |
| bodySyntax | 929.817 | 876.416 | +5.74% | 10/11 |
| limit override 4 | 1,016.383 | 955.117 | +6.03% | 10/11 |
| limit override 16 | 4,061.050 | 3,810.384 | +6.17% | 9/11 |
| matchOverrideMiss | 140.200 | 131.350 | +6.31% | 9/11 |
| cloneSharedInput | 704.617 | 659.783 | +6.36% | 10/11 |
| matchOverride | 149.234 | 139.650 | +6.42% | 10/11 |
| readerInheritedUri | 42.817 | 40.066 | +6.42% | 11/11 |
| target create | 169.683 | 158.600 | +6.53% | 11/11 |
| missingEmptySession | 320.983 | 299.950 | +6.55% | 10/11 |
| duplicateOverride | 981.717 | 917.150 | +6.58% | 9/11 |
| limit override 64 | 16,367.550 | 15,281.200 | +6.64% | 7/11 |
| cloneEmpty | 686.383 | 640.484 | +6.69% | 10/11 |
| limit tie 1 | 218.800 | 203.750 | +6.88% | 9/11 |
| limit override 1 | 236.267 | 219.984 | +6.89% | 10/11 |
| limit peek 1 | 219.583 | 204.017 | +7.09% | 11/11 |
| limit timestamps 1 | 239.450 | 222.434 | +7.11% | 10/11 |
| readerInheritedLanguages | 69.967 | 64.983 | +7.12% | 11/11 |
| limit blocked 1 | 218.300 | 202.550 | +7.21% | 9/11 |
| big-toArray | 531.550 | 491.650 | +7.51% | 10/11 |
| escaped-toArray | 542.250 | 500.200 | +7.75% | 10/11 |
| duplicateNull | 1,026.400 | 945.933 | +7.84% | 10/11 |
| limit ordinary 1 | 221.367 | 203.550 | +8.05% | 11/11 |
| readerEmptyCharsets | 43.966 | 40.333 | +8.26% | 11/11 |
| limit timestamps 2 | 643.700 | 589.984 | +8.34% | 11/11 |
| noCacheDirective | 72.350 | 66.250 | +8.43% | 11/11 |
| bodySyntaxPayload | 956.600 | 875.267 | +8.50% | 11/11 |
| virtual 1 | 123.000 | 112.483 | +8.55% | 11/11 |
| readerEmptyEncodings | 44.083 | 40.284 | +8.62% | 11/11 |
| statusReadRedirect | 39.700 | 36.267 | +8.65% | 8/11 |
| bodyEncodingPayload | 941.434 | 859.933 | +8.66% | 11/11 |
| duplicateFormat | 1,103.150 | 1,007.566 | +8.66% | 9/11 |
| readerEmptyTypes | 44.133 | 40.300 | +8.69% | 11/11 |
| matchOverrideNumeric | 145.400 | 132.766 | +8.69% | 11/11 |
| statusReadJson | 39.500 | 36.050 | +8.73% | 8/11 |
| bodyScalar | 567.350 | 516.583 | +8.95% | 9/11 |
| statusRead | 39.433 | 35.867 | +9.04% | 10/11 |
| cloneSession | 736.050 | 668.700 | +9.15% | 8/11 |
| statusReadStream | 39.750 | 36.067 | +9.27% | 9/11 |
| mimeList | 72.250 | 65.283 | +9.64% | 11/11 |
| cloneThenWrite | 833.217 | 751.817 | +9.77% | 9/11 |
| null-toArray | 515.033 | 464.133 | +9.88% | 9/11 |
| pathCached | 46.200 | 41.616 | +9.92% | 11/11 |
| statusReadChild | 39.883 | 35.884 | +10.03% | 10/11 |
| matchOverrideAlternate | 291.617 | 261.966 | +10.17% | 9/11 |
| false-toArray | 509.550 | 457.583 | +10.20% | 10/11 |
| localeClone | 792.400 | 708.867 | +10.54% | 10/11 |
| max-toArray | 551.900 | 493.133 | +10.65% | 9/11 |
| globalsGet | 1,204.317 | 1,075.517 | +10.69% | 10/11 |
| duplicateCached | 952.266 | 849.517 | +10.79% | 10/11 |
| parameterDefault | 55.216 | 49.250 | +10.81% | 11/11 |
| stream-toArray | 625.666 | 556.616 | +11.04% | 8/11 |
| short-toArray | 531.166 | 471.500 | +11.23% | 10/11 |
| duplicateRoute | 1,081.800 | 958.966 | +11.35% | 10/11 |
| big-getPayload | 568.183 | 503.517 | +11.38% | 10/11 |
| statusCustomForbidden | 40.117 | 35.550 | +11.38% | 11/11 |
| escaped-getPayload | 578.917 | 512.117 | +11.54% | 10/11 |
| fixed sibling | 249.316 | 220.516 | +11.55% | 10/11 |
| readerAlternatingPaths | 99.783 | 88.250 | +11.56% | 11/11 |
| duplicatePost | 1,078.333 | 953.483 | +11.58% | 9/11 |
| duplicateCookies | 1,085.967 | 959.767 | +11.62% | 9/11 |
| statusBinaryOk | 40.100 | 35.417 | +11.68% | 11/11 |
| cloneHeaders | 797.217 | 703.050 | +11.81% | 8/11 |
| statusReassigned | 82.950 | 73.150 | +11.81% | 10/11 |
| stackClone | 111.166 | 98.000 | +11.84% | 10/11 |
| statusStreamJsonOk | 40.350 | 35.550 | +11.90% | 11/11 |
| globalsParseFallback | 1,826.033 | 1,608.733 | +11.90% | 11/11 |
| matchMissing | 90.083 | 79.250 | +12.03% | 10/11 |
| bodyAsResource | 369.150 | 324.350 | +12.14% | 11/11 |
| formatWriteList | 70.117 | 61.534 | +12.24% | 11/11 |
| bodyScalarPayload | 597.417 | 523.766 | +12.33% | 8/11 |
| statusJsonMissing | 40.517 | 35.517 | +12.34% | 11/11 |
| inheritedBagHas | 48.183 | 42.183 | +12.45% | 11/11 |
| inputMissing | 46.316 | 40.483 | +12.59% | 11/11 |
| responseOk | 40.350 | 35.267 | +12.60% | 11/11 |
| readerRequestUri | 42.867 | 37.466 | +12.60% | 11/11 |
| baseCached | 42.950 | 37.533 | +12.61% | 11/11 |
| duplicateQuery | 1,087.667 | 949.883 | +12.67% | 9/11 |
| max-getPayload | 590.000 | 514.866 | +12.73% | 6/11 |
| serverPresent | 46.434 | 40.516 | +12.74% | 11/11 |
| stackCreateEmpty | 80.200 | 69.817 | +12.95% | 8/11 |
| readerCharsets | 52.150 | 45.384 | +12.97% | 11/11 |
| duplicateNone | 991.083 | 862.033 | +13.02% | 8/11 |
| parameterMissing | 46.483 | 40.383 | +13.12% | 10/11 |
| parameterPresentNull | 46.550 | 40.434 | +13.14% | 10/11 |
| inputPresentNull | 46.550 | 40.400 | +13.21% | 11/11 |
| languageFirst | 80.383 | 69.733 | +13.25% | 11/11 |
| readerInheritedMethod | 51.883 | 44.984 | +13.30% | 11/11 |
| policySetDate | 1,302.550 | 1,129.050 | +13.32% | 11/11 |
| readerAlternatingLanguages | 140.666 | 121.617 | +13.54% | 11/11 |
| missingStackSession | 353.733 | 305.500 | +13.64% | 11/11 |
| relativePassthrough | 61.867 | 53.383 | +13.71% | 11/11 |
| serverMissing | 50.800 | 43.833 | +13.71% | 11/11 |
| scalar-16-escaped | 451.667 | 389.533 | +13.76% | 9/11 |
| limit timestamps 4 | 1,073.100 | 924.850 | +13.82% | 11/11 |
| inheritedDirectiveHas | 54.816 | 47.217 | +13.86% | 10/11 |
| formatWriteString | 81.467 | 70.066 | +13.99% | 11/11 |
| mimeUnknown | 65.516 | 56.300 | +14.07% | 11/11 |
| null-getPayload | 551.416 | 473.150 | +14.19% | 11/11 |
| stream-getPayload | 662.567 | 567.034 | +14.42% | 10/11 |
| inheritedDirectiveGet | 59.917 | 51.233 | +14.49% | 9/11 |
| policyPrivate | 101.967 | 87.100 | +14.58% | 11/11 |
| matchOverridePair | 240.683 | 205.484 | +14.62% | 10/11 |
| matchOverrideMixed | 334.450 | 285.500 | +14.64% | 10/11 |
| false-getPayload | 551.066 | 469.583 | +14.79% | 9/11 |
| scalar-64-mixed | 463.300 | 394.750 | +14.80% | 9/11 |
| localeChildPreserved | 64.734 | 55.133 | +14.83% | 11/11 |
| scalar-16-latin | 426.416 | 362.917 | +14.89% | 11/11 |
| policyHasMaxAge | 54.716 | 46.567 | +14.89% | 10/11 |
| languagesCached | 87.133 | 74.100 | +14.96% | 11/11 |
| short-getPayload | 567.100 | 481.783 | +15.04% | 11/11 |
| rawDirectiveString | 60.433 | 51.266 | +15.17% | 10/11 |
| preferredNewRoute | 789.766 | 669.683 | +15.20% | 10/11 |
| virtual host | 126.500 | 107.133 | +15.31% | 11/11 |
| scalar-16-mixed | 427.250 | 361.333 | +15.43% | 11/11 |
| headerEmpty | 68.617 | 57.933 | +15.57% | 11/11 |
| localePreserved | 64.650 | 54.516 | +15.67% | 11/11 |
| limit reset 1 | 91.667 | 77.284 | +15.69% | 10/11 |
| rawDirectiveMiss | 46.250 | 38.883 | +15.93% | 10/11 |
| limit tie 2 | 478.117 | 401.550 | +16.01% | 10/11 |
| bodyForm | 121.333 | 101.667 | +16.21% | 11/11 |
| limit tie 4 | 958.050 | 801.467 | +16.34% | 10/11 |
| inheritedEmpty | 41.684 | 34.867 | +16.35% | 11/11 |
| inheritedPopEmpty | 41.667 | 34.850 | +16.36% | 10/11 |
| fixed root | 177.767 | 148.683 | +16.36% | 10/11 |
| rawDirectiveNumeric | 56.950 | 47.617 | +16.39% | 10/11 |
| matchScalar | 95.016 | 79.433 | +16.40% | 10/11 |
| factoryInheritedReference | 156.800 | 131.083 | +16.40% | 11/11 |
| readerTypes | 60.133 | 50.233 | +16.46% | 11/11 |
| mimeEmpty | 57.617 | 48.067 | +16.58% | 11/11 |
| popEmpty | 41.767 | 34.800 | +16.68% | 11/11 |
| stackMain0 | 41.734 | 34.767 | +16.69% | 11/11 |
| parameterMap | 44.883 | 37.317 | +16.86% | 10/11 |
| stackAliasedPushPop | 100.150 | 83.216 | +16.91% | 11/11 |
| alternating hosts | 237.083 | 196.717 | +17.03% | 11/11 |
| safeCached | 43.233 | 35.850 | +17.08% | 11/11 |
| rawDirectiveHit | 54.167 | 44.817 | +17.26% | 11/11 |
| scalar-16-ascii | 435.850 | 360.450 | +17.30% | 11/11 |
| stack empty | 40.517 | 33.500 | +17.32% | 11/11 |
| inputMap | 45.750 | 37.817 | +17.34% | 11/11 |
| limit ordinary 2 | 438.366 | 362.334 | +17.34% | 10/11 |
| responseEmpty | 43.017 | 35.516 | +17.44% | 11/11 |
| limit peek 2 | 437.917 | 361.550 | +17.44% | 10/11 |
| computedDirectiveString | 60.017 | 49.500 | +17.52% | 10/11 |
| safePlainCached | 43.417 | 35.766 | +17.62% | 11/11 |
| duplicateServer | 1,471.967 | 1,212.134 | +17.65% | 11/11 |
| factoryInherited | 155.867 | 128.067 | +17.84% | 10/11 |
| inheritedClone | 114.366 | 93.917 | +17.88% | 10/11 |
| policyNoDirective | 51.216 | 42.050 | +17.90% | 11/11 |
| relativeSame | 83.533 | 68.566 | +17.92% | 11/11 |
| languageAbsent | 76.000 | 62.350 | +17.96% | 11/11 |
| limit tie 16 | 3,819.667 | 3,125.300 | +18.18% | 10/11 |
| inputInitial | 73.300 | 59.950 | +18.21% | 10/11 |
| globalsEmpty | 1,194.917 | 976.300 | +18.30% | 11/11 |
| statusCustomEmpty | 43.383 | 35.433 | +18.33% | 10/11 |
| pushPop | 99.567 | 81.233 | +18.41% | 10/11 |
| limit peek 4 | 835.317 | 681.166 | +18.45% | 9/11 |
| limit tie 64 | 15,252.267 | 12,428.200 | +18.52% | 11/11 |
| globalsFactory | 1,568.050 | 1,277.017 | +18.56% | 11/11 |
| limit ordinary 4 | 837.216 | 681.633 | +18.58% | 10/11 |
| formatCycle | 201.633 | 163.433 | +18.95% | 10/11 |
| methodCached | 46.500 | 37.683 | +18.96% | 10/11 |
| pushPopNested | 100.217 | 81.083 | +19.09% | 10/11 |
| readerEncodings | 62.100 | 50.167 | +19.22% | 11/11 |
| pushPopDeep | 100.417 | 81.117 | +19.22% | 10/11 |
| replyMap | 280.566 | 226.450 | +19.29% | 11/11 |
| routeInherited | 49.350 | 39.800 | +19.35% | 11/11 |
| languagesEmpty | 50.150 | 40.384 | +19.47% | 11/11 |
| limit timestamps 16 | 3,591.500 | 2,884.117 | +19.70% | 10/11 |
| formatListCycle | 190.416 | 152.516 | +19.90% | 10/11 |
| limit reset 2 | 111.334 | 89.100 | +19.97% | 10/11 |
| emptySessionInitialized | 47.133 | 37.600 | +20.23% | 11/11 |
| statusAlternating | 108.533 | 86.550 | +20.25% | 11/11 |
| fieldList | 107.250 | 85.383 | +20.39% | 11/11 |
| localeExplicit | 111.300 | 88.417 | +20.56% | 11/11 |
| stackSparseClone | 120.016 | 95.150 | +20.72% | 11/11 |
| previousAbsent | 61.566 | 48.583 | +21.09% | 11/11 |
| suffixNull | 37.366 | 29.450 | +21.19% | 9/11 |
| limit blocked 2 | 416.400 | 328.150 | +21.19% | 10/11 |
| computedDirectiveFlag | 49.850 | 39.150 | +21.46% | 9/11 |
| rawDirectiveFlag | 54.784 | 43.000 | +21.51% | 10/11 |
| localeChildExplicit | 112.617 | 88.383 | +21.52% | 11/11 |
| responseClient | 45.500 | 35.600 | +21.76% | 10/11 |
| localeChildDefault | 115.817 | 90.583 | +21.79% | 11/11 |
| limit timestamps 64 | 13,799.167 | 10,784.150 | +21.85% | 11/11 |
| rawDirectiveAbsent | 50.300 | 39.300 | +21.87% | 10/11 |
| fieldMissing | 87.083 | 67.983 | +21.93% | 11/11 |
| statusRedirectClass | 45.616 | 35.600 | +21.96% | 11/11 |
| statusStreamSuccess | 45.433 | 35.450 | +21.97% | 11/11 |
| responseSuccess | 45.584 | 35.566 | +21.98% | 11/11 |
| localeDefault | 116.117 | 90.500 | +22.06% | 11/11 |
| limit peek 16 | 3,244.966 | 2,527.784 | +22.10% | 9/11 |
| duplicateAll | 2,005.734 | 1,561.667 | +22.14% | 9/11 |
| responseInvalid | 45.433 | 35.366 | +22.16% | 11/11 |
| computedDirectiveAbsent | 50.117 | 39.000 | +22.18% | 10/11 |
| statusGetter | 45.633 | 35.500 | +22.21% | 11/11 |
| responseServer | 45.517 | 35.400 | +22.23% | 11/11 |
| statusCustomInvalid | 45.583 | 35.450 | +22.23% | 11/11 |
| statusEarlyHints | 45.734 | 35.566 | +22.23% | 11/11 |
| statusCustomClient | 45.816 | 35.617 | +22.26% | 11/11 |
| sessionAbsent | 46.483 | 36.134 | +22.27% | 11/11 |
| responseRedirectClass | 45.500 | 35.366 | +22.27% | 10/11 |
| readerIntendedAndReal | 159.367 | 123.767 | +22.34% | 11/11 |
| routeExplicitDefault | 49.533 | 38.467 | +22.34% | 11/11 |
| limit ordinary 16 | 3,245.216 | 2,513.250 | +22.56% | 11/11 |
| statusCustomServer | 45.867 | 35.433 | +22.75% | 11/11 |
| referencedSessionFactory | 158.967 | 122.300 | +23.07% | 11/11 |
| header render | 278.767 | 214.400 | +23.09% | 10/11 |
| fileEmpty | 113.233 | 87.000 | +23.17% | 11/11 |
| factoryRequest | 156.383 | 120.134 | +23.18% | 9/11 |
| localeSetPreserved | 50.183 | 38.534 | +23.21% | 10/11 |
| bodyHandle | 73.500 | 56.350 | +23.33% | 11/11 |
| limit ordinary 64 | 12,900.967 | 9,890.717 | +23.33% | 11/11 |
| globalsDerived | 1,484.016 | 1,137.633 | +23.34% | 9/11 |
| renderNewInput | 2,453.867 | 1,879.867 | +23.39% | 10/11 |
| globalsLower | 1,495.233 | 1,144.100 | +23.48% | 10/11 |
| mimeRegistered | 79.100 | 60.500 | +23.51% | 11/11 |
| limit peek 64 | 12,872.484 | 9,837.050 | +23.58% | 11/11 |
| parameterNull | 56.217 | 42.950 | +23.60% | 11/11 |
| scalar-64-latin | 463.600 | 354.000 | +23.64% | 11/11 |
| matchPrefix | 148.250 | 113.183 | +23.65% | 11/11 |
| mimeJson | 80.734 | 61.617 | +23.68% | 11/11 |
| requestEmpty | 1,088.916 | 831.017 | +23.68% | 10/11 |
| localeChangingDefault | 197.534 | 150.250 | +23.94% | 10/11 |
| renderNewList | 2,537.367 | 1,927.416 | +24.04% | 11/11 |
| serverOne | 144.183 | 109.317 | +24.18% | 11/11 |
| globalsPost | 1,494.633 | 1,131.284 | +24.31% | 11/11 |
| globalsStore | 1,487.034 | 1,124.217 | +24.40% | 10/11 |
| context | 370.233 | 279.683 | +24.46% | 10/11 |
| globalsBinary | 1,500.533 | 1,132.767 | +24.51% | 10/11 |
| virtual 2 | 244.717 | 184.233 | +24.72% | 10/11 |
| override list invalid | 300.350 | 225.533 | +24.91% | 11/11 |
| inheritedBagGet | 58.100 | 43.617 | +24.93% | 11/11 |
| localeNew | 1,184.650 | 889.166 | +24.94% | 11/11 |
| routeFormatCached | 49.666 | 37.267 | +24.97% | 11/11 |
| localeSetExplicit | 96.100 | 71.984 | +25.10% | 11/11 |
| inputMissingArray | 61.150 | 45.750 | +25.18% | 11/11 |
| factoryMatch | 288.933 | 216.117 | +25.20% | 11/11 |
| limit blocked 4 | 773.300 | 577.866 | +25.27% | 11/11 |
| inheritedSessionPresent | 49.133 | 36.700 | +25.31% | 10/11 |
| globalsReference | 1,513.483 | 1,129.300 | +25.38% | 11/11 |
| context fragment | 397.233 | 296.033 | +25.48% | 11/11 |
| localeChangingExplicit | 195.900 | 145.917 | +25.51% | 11/11 |
| createQuery | 3,454.317 | 2,571.933 | +25.54% | 11/11 |
| parameterNullArray | 59.967 | 44.583 | +25.65% | 11/11 |
| serverValue | 56.034 | 41.650 | +25.67% | 10/11 |
| scalar-64-escaped | 598.250 | 444.616 | +25.68% | 11/11 |
| factoryOther | 287.400 | 213.533 | +25.70% | 10/11 |
| matchGroup | 157.383 | 116.800 | +25.79% | 11/11 |
| localeSetDefault | 98.167 | 72.716 | +25.93% | 11/11 |
| safeNewPlain | 1,250.350 | 924.517 | +26.06% | 11/11 |
| renderLarge | 880.100 | 648.900 | +26.27% | 10/11 |
| createAbsolute | 3,468.850 | 2,556.816 | +26.29% | 10/11 |
| createGetMerge | 3,274.400 | 2,410.250 | +26.39% | 11/11 |
| routeFormatNew | 1,154.833 | 849.883 | +26.41% | 10/11 |
| stack main | 55.133 | 40.534 | +26.48% | 11/11 |
| stackSparseMain | 54.050 | 39.717 | +26.52% | 11/11 |
| createPort | 3,529.700 | 2,590.317 | +26.61% | 11/11 |
| createFragment | 3,449.917 | 2,528.233 | +26.72% | 11/11 |
| float-toArray | 629.800 | 460.217 | +26.93% | 11/11 |
| parameterReference | 57.616 | 42.083 | +26.96% | 11/11 |
| sessionPresent | 49.467 | 36.100 | +27.02% | 11/11 |
| factoryAlternating | 374.800 | 273.183 | +27.11% | 11/11 |
| renderNewEmpty | 2,180.967 | 1,589.134 | +27.14% | 11/11 |
| sessionLazy | 49.617 | 36.133 | +27.18% | 11/11 |
| inheritedBagAll | 57.934 | 42.134 | +27.27% | 11/11 |
| localeNewExplicit | 1,320.533 | 960.317 | +27.28% | 10/11 |
| preferredAccept | 54.533 | 39.450 | +27.66% | 11/11 |
| preferredRoute | 54.517 | 39.434 | +27.67% | 11/11 |
| bodyStream | 166.800 | 120.650 | +27.67% | 11/11 |
| stackMain32 | 53.517 | 38.683 | +27.72% | 11/11 |
| stackMain1 | 53.867 | 38.900 | +27.78% | 11/11 |
| preferredInherited | 54.467 | 39.333 | +27.78% | 11/11 |
| parameterArray | 58.717 | 42.400 | +27.79% | 11/11 |
| createEncoded | 3,102.933 | 2,239.567 | +27.82% | 10/11 |
| policySetVary | 1,062.166 | 766.483 | +27.84% | 11/11 |
| createPortRoot | 3,260.100 | 2,352.400 | +27.84% | 9/11 |
| parameterValue | 59.017 | 42.566 | +27.87% | 11/11 |
| inputArray | 58.584 | 42.233 | +27.91% | 11/11 |
| inheritedMain | 53.684 | 38.700 | +27.91% | 10/11 |
| stackMain2 | 53.867 | 38.616 | +28.31% | 11/11 |
| methodDefault | 82.150 | 58.816 | +28.40% | 11/11 |
| stackAliasedArray | 54.917 | 39.283 | +28.47% | 11/11 |
| createIpv6 | 3,142.083 | 2,247.517 | +28.47% | 11/11 |
| methodMixed | 97.100 | 69.450 | +28.48% | 11/11 |
| fixed fragment | 355.083 | 253.717 | +28.55% | 10/11 |
| stackSparseParent | 57.400 | 40.966 | +28.63% | 11/11 |
| stackSparseCurrent | 52.934 | 37.750 | +28.68% | 11/11 |
| preferredFreshRoute | 1,202.150 | 855.783 | +28.81% | 11/11 |
| inheritedSubrequest | 173.000 | 123.134 | +28.82% | 11/11 |
| baseScript | 137.283 | 97.700 | +28.83% | 11/11 |
| float-getPayload | 666.483 | 474.234 | +28.85% | 11/11 |
| methodReset | 155.467 | 110.550 | +28.89% | 10/11 |
| createAuth | 3,858.267 | 2,741.983 | +28.93% | 10/11 |
| createPost | 3,146.733 | 2,232.566 | +29.05% | 11/11 |
| alternating paths | 276.183 | 195.750 | +29.12% | 11/11 |
| createGetParams | 2,913.783 | 2,057.200 | +29.40% | 10/11 |
| inheritedCurrent | 56.684 | 39.984 | +29.46% | 11/11 |
| stackRequestSubclass | 56.784 | 40.000 | +29.56% | 11/11 |
| bodyString | 60.117 | 42.250 | +29.72% | 11/11 |
| factoryNested | 224.434 | 157.550 | +29.80% | 11/11 |
| localeTwoRequests | 286.316 | 200.867 | +29.84% | 10/11 |
| bodyZero | 60.067 | 42.100 | +29.91% | 11/11 |
| virtual 4 | 473.900 | 332.067 | +29.93% | 9/11 |
| etagsPresent | 279.216 | 195.633 | +29.93% | 11/11 |
| createNetwork | 3,102.716 | 2,171.850 | +30.00% | 11/11 |
| bodyEmpty | 60.100 | 42.050 | +30.03% | 11/11 |
| basePlain | 133.417 | 93.283 | +30.08% | 11/11 |
| stackParent32 | 55.684 | 38.933 | +30.08% | 11/11 |
| bodyBinary | 60.133 | 42.033 | +30.10% | 11/11 |
| stackParent1 | 52.517 | 36.700 | +30.12% | 11/11 |
| createRoot | 2,770.817 | 1,934.917 | +30.17% | 11/11 |
| factoryStack | 225.384 | 157.350 | +30.19% | 10/11 |
| header combine | 191.750 | 133.600 | +30.33% | 10/11 |
| createPatch | 2,801.633 | 1,951.017 | +30.36% | 11/11 |
| scalar-64-ascii | 505.250 | 350.833 | +30.56% | 11/11 |
| virtual path | 144.650 | 100.417 | +30.58% | 11/11 |
| etagsEmpty | 164.700 | 114.133 | +30.70% | 11/11 |
| policyRevalidate | 70.350 | 48.700 | +30.77% | 11/11 |
| responseNewStatus | 332.250 | 229.933 | +30.80% | 11/11 |
| stackAliasedEntry | 58.984 | 40.767 | +30.88% | 11/11 |
| inheritedParent | 56.050 | 38.667 | +31.01% | 11/11 |
| stackCurrent2 | 56.433 | 38.884 | +31.10% | 11/11 |
| stackCurrent1 | 56.167 | 38.667 | +31.16% | 11/11 |
| virtual 32 attributes | 2,601.916 | 1,787.916 | +31.28% | 11/11 |
| stackCurrent32 | 56.400 | 38.634 | +31.50% | 11/11 |
| inheritedSessionDeferred | 61.800 | 42.300 | +31.55% | 11/11 |
| networkTrusted | 107.050 | 73.217 | +31.61% | 9/11 |
| stackParent2 | 56.533 | 38.634 | +31.66% | 11/11 |
| limit blocked 16 | 2,921.100 | 1,995.233 | +31.70% | 10/11 |
| inheritedSessionGet | 58.200 | 39.550 | +32.04% | 11/11 |
| stackLifecycle | 287.367 | 194.900 | +32.18% | 10/11 |
| stackCurrent0 | 51.267 | 34.750 | +32.22% | 11/11 |
| xmlHttpEmpty | 141.516 | 95.800 | +32.30% | 11/11 |
| duplicateFile | 1,892.716 | 1,278.500 | +32.45% | 10/11 |
| stackParent0 | 51.250 | 34.616 | +32.46% | 11/11 |
| limit reset 4 | 164.350 | 110.783 | +32.59% | 11/11 |
| headerOne | 178.700 | 120.100 | +32.79% | 11/11 |
| bodyNewRequest | 1,833.200 | 1,228.200 | +33.00% | 10/11 |
| fieldLong | 423.666 | 282.234 | +33.38% | 11/11 |
| limit blocked 64 | 11,609.917 | 7,716.483 | +33.54% | 11/11 |
| previousOther | 182.417 | 121.100 | +33.61% | 9/11 |
| virtual 8 | 923.383 | 612.517 | +33.67% | 11/11 |
| object-64-mixed | 282.450 | 187.333 | +33.68% | 11/11 |
| previousNullCookie | 184.200 | 122.033 | +33.75% | 10/11 |
| sessionGet | 58.317 | 38.617 | +33.78% | 11/11 |
| sessionDeferred | 58.117 | 38.383 | +33.96% | 11/11 |
| previousMatch | 185.550 | 122.184 | +34.15% | 10/11 |
| scalar-256-mixed | 619.467 | 407.117 | +34.28% | 11/11 |
| readerInheritedCacheable | 63.900 | 41.950 | +34.35% | 11/11 |
| referencedSessionGet | 58.834 | 38.617 | +34.36% | 11/11 |
| scalar-256-latin | 592.817 | 388.634 | +34.44% | 10/11 |
| object-16-escaped | 277.784 | 181.933 | +34.51% | 10/11 |
| fieldContains | 120.600 | 78.800 | +34.66% | 11/11 |
| fieldLower | 106.216 | 69.267 | +34.79% | 11/11 |
| matchEarly | 141.217 | 92.083 | +34.79% | 10/11 |
| responseMutable | 68.934 | 44.900 | +34.86% | 11/11 |
| responseHeadersNew | 1,199.867 | 781.300 | +34.88% | 11/11 |
| stackCreate | 220.700 | 143.517 | +34.97% | 10/11 |
| override list last invalid | 349.817 | 227.383 | +35.00% | 11/11 |
| newPlainPath | 1,988.234 | 1,291.183 | +35.06% | 10/11 |
| fieldNumeric | 105.700 | 68.567 | +35.13% | 11/11 |
| routeReset | 105.150 | 68.000 | +35.33% | 11/11 |
| xmlHttpHeader | 148.450 | 96.000 | +35.33% | 11/11 |
| namedSessionInitialized | 64.616 | 41.767 | +35.36% | 11/11 |
| responseSharedAge | 118.284 | 76.417 | +35.40% | 11/11 |
| queryEmpty | 100.434 | 64.817 | +35.46% | 11/11 |
| methodFirstPredicate | 174.766 | 112.583 | +35.58% | 11/11 |
| virtual 16 | 1,879.150 | 1,205.234 | +35.86% | 11/11 |
| policyGetDate | 1,455.800 | 931.017 | +36.05% | 11/11 |
| policyLastModified | 1,456.083 | 930.583 | +36.09% | 11/11 |
| globalsFiles | 2,251.833 | 1,437.616 | +36.16% | 10/11 |
| matchMiss | 142.267 | 90.817 | +36.16% | 11/11 |
| sessionInitialized | 60.150 | 38.384 | +36.19% | 11/11 |
| jsonImmutable | 74.584 | 47.550 | +36.25% | 11/11 |
| policyImmutable | 73.800 | 46.983 | +36.34% | 11/11 |
| virtual 24 | 2,834.950 | 1,799.667 | +36.52% | 11/11 |
| serverEmpty | 80.400 | 50.967 | +36.61% | 11/11 |
| referencedSessionPresent | 60.600 | 38.400 | +36.63% | 11/11 |
| fieldEmpty | 113.767 | 72.050 | +36.67% | 11/11 |
| fieldAbsent | 97.800 | 61.933 | +36.67% | 11/11 |
| factoryDeferred | 85.783 | 54.234 | +36.78% | 11/11 |
| fieldStrict | 120.250 | 75.833 | +36.94% | 10/11 |
| methodIdempotent | 62.884 | 39.633 | +36.97% | 10/11 |
| limit reset 16 | 402.100 | 253.034 | +37.07% | 10/11 |
| virtual 32 | 3,830.767 | 2,410.300 | +37.08% | 11/11 |
| path | 149.483 | 94.050 | +37.08% | 11/11 |
| methodCacheable | 62.933 | 39.567 | +37.13% | 11/11 |
| suffixOther | 59.266 | 37.217 | +37.20% | 9/11 |
| virtual 48 | 5,675.334 | 3,556.700 | +37.33% | 11/11 |
| previousNoCookie | 86.150 | 53.934 | +37.40% | 10/11 |
| methodSafe | 62.833 | 39.283 | +37.48% | 10/11 |
| responseHeadersCase | 358.517 | 223.667 | +37.61% | 11/11 |
| target empty | 159.167 | 99.033 | +37.78% | 11/11 |
| methodUncacheable | 62.850 | 39.050 | +37.87% | 10/11 |
| replyList | 137.300 | 85.150 | +37.98% | 11/11 |
| object-16-mixed | 253.533 | 157.184 | +38.00% | 11/11 |
| renderHeader | 366.450 | 227.133 | +38.02% | 11/11 |
| fieldPresent | 108.650 | 67.316 | +38.04% | 11/11 |
| statusUnknown | 106.383 | 65.850 | +38.10% | 11/11 |
| matchRoute | 152.584 | 94.150 | +38.30% | 11/11 |
| fieldNull | 115.350 | 70.917 | +38.52% | 11/11 |
| virtual 64 | 8,039.517 | 4,942.100 | +38.53% | 11/11 |
| methodUnsafe | 64.367 | 39.434 | +38.74% | 10/11 |
| fieldGet | 118.684 | 72.684 | +38.76% | 11/11 |
| uriCheck_many | 6,130.450 | 3,745.150 | +38.91% | 11/11 |
| routeFormatAbsent | 83.350 | 50.833 | +39.01% | 11/11 |
| fieldDefault | 109.717 | 66.750 | +39.16% | 11/11 |
| object-16-latin | 251.067 | 152.383 | +39.31% | 11/11 |
| methodNonIdempotent | 64.483 | 39.134 | +39.31% | 11/11 |
| one attribute | 153.216 | 92.984 | +39.31% | 11/11 |
| statusNamed | 108.967 | 66.084 | +39.35% | 11/11 |
| bodyNoPayload | 184.750 | 111.667 | +39.56% | 11/11 |
| readerInheritedIdempotent | 69.334 | 41.850 | +39.64% | 11/11 |
| fieldBinary | 114.100 | 68.700 | +39.79% | 11/11 |
| methodReal | 88.184 | 52.700 | +40.24% | 10/11 |
| renderNewBody | 3,646.183 | 2,171.917 | +40.43% | 11/11 |
| responseHeadersSend | 385.100 | 229.067 | +40.52% | 10/11 |
| policyNoVary | 145.967 | 86.566 | +40.69% | 10/11 |
| methodExact | 74.267 | 43.666 | +41.20% | 11/11 |
| object-16-ascii | 257.617 | 151.050 | +41.37% | 10/11 |
| statusBinary | 106.333 | 62.217 | +41.49% | 11/11 |
| limit reset 64 | 1,350.933 | 790.134 | +41.51% | 11/11 |
| matchNumeric | 149.416 | 86.550 | +42.07% | 11/11 |
| stackAlternating | 168.800 | 97.350 | +42.33% | 10/11 |
| scalar-256-escaped | 1,128.016 | 648.083 | +42.55% | 11/11 |
| requestServer | 2,150.266 | 1,230.233 | +42.79% | 10/11 |
| object-64-escaped | 421.150 | 239.916 | +43.03% | 11/11 |
| bodyArray | 242.316 | 137.300 | +43.34% | 10/11 |
| networkMissingProtocol | 140.567 | 79.567 | +43.40% | 11/11 |
| responseMaxAge | 146.516 | 82.733 | +43.53% | 11/11 |
| bodyNested | 561.617 | 317.116 | +43.54% | 11/11 |
| responseNoRevalidation | 93.933 | 52.966 | +43.61% | 11/11 |
| responseCustom | 100.383 | 56.233 | +43.98% | 10/11 |
| bodyStreamJson | 327.084 | 183.117 | +44.02% | 11/11 |
| statusEmpty | 100.300 | 55.917 | +44.25% | 11/11 |
| jsonProxyRevalidate | 98.033 | 54.600 | +44.30% | 10/11 |
| responseProxyRevalidate | 97.617 | 54.350 | +44.32% | 11/11 |
| uriCheck_last | 3,413.517 | 1,899.333 | +44.36% | 11/11 |
| routeEmptyDefault | 82.433 | 45.750 | +44.50% | 11/11 |
| bodyStreamPayload | 433.967 | 240.833 | +44.50% | 11/11 |
| networkProtocol | 157.233 | 87.134 | +44.58% | 11/11 |
| uriCheck_middle | 3,418.550 | 1,885.950 | +44.83% | 11/11 |
| header render quoted | 347.567 | 191.200 | +44.99% | 11/11 |
| bodyPayload | 354.667 | 194.367 | +45.20% | 11/11 |
| networkLocal | 132.050 | 72.350 | +45.21% | 10/11 |
| routeFormatNull | 82.083 | 44.900 | +45.30% | 11/11 |
| uriCheck_encoded | 3,301.084 | 1,798.933 | +45.50% | 11/11 |
| readerInheritedExact | 84.400 | 45.933 | +45.58% | 11/11 |
| bodyNestedPayload | 671.617 | 364.083 | +45.79% | 11/11 |
| readerPredicates | 192.617 | 103.867 | +46.08% | 11/11 |
| methodFold | 84.050 | 45.000 | +46.46% | 11/11 |
| bodyCollectionPayload | 27,397.666 | 14,655.867 | +46.51% | 11/11 |
| matchAlternate | 298.983 | 159.933 | +46.51% | 10/11 |
| bodyCollection | 26,967.334 | 14,393.717 | +46.63% | 11/11 |
| noCachePragma | 165.134 | 87.700 | +46.89% | 11/11 |
| networkMissingIp | 159.233 | 84.534 | +46.91% | 10/11 |
| check | 3,806.933 | 2,013.533 | +47.11% | 11/11 |
| policySetNotModified | 1,821.550 | 962.783 | +47.14% | 11/11 |
| long-toArray | 1,226.350 | 646.450 | +47.29% | 11/11 |
| policyHasVary | 181.134 | 95.400 | +47.33% | 10/11 |
| uriNewSigner | 3,184.384 | 1,672.850 | +47.47% | 11/11 |
| readerNamedPredicate | 87.483 | 45.867 | +47.57% | 11/11 |
| policySetEtag | 975.917 | 511.383 | +47.60% | 11/11 |
| uriCheck_first | 3,093.167 | 1,617.433 | +47.71% | 11/11 |
| responseStatus | 107.834 | 55.834 | +48.22% | 11/11 |
| policyEtag | 179.733 | 93.017 | +48.25% | 11/11 |
| formatReset | 65.433 | 33.767 | +48.40% | 11/11 |
| sessionAlternating | 119.317 | 61.517 | +48.44% | 11/11 |
| long-getPayload | 1,270.917 | 654.616 | +48.49% | 11/11 |
| formatResetChild | 65.517 | 33.533 | +48.82% | 10/11 |
| suffixAbsent | 78.450 | 40.033 | +48.97% | 9/11 |
| methodForbidden | 290.000 | 147.150 | +49.26% | 10/11 |
| methodBinary | 84.617 | 42.900 | +49.30% | 11/11 |
| replyContains | 155.266 | 78.650 | +49.35% | 11/11 |
| networkHttps | 193.083 | 97.550 | +49.48% | 11/11 |
| object-64-latin | 288.600 | 145.783 | +49.49% | 10/11 |
| suffixJson | 108.450 | 54.417 | +49.82% | 10/11 |
| policyVary | 387.100 | 193.633 | +49.98% | 11/11 |
| inputNull | 86.466 | 43.184 | +50.06% | 11/11 |
| methodDifferent | 79.817 | 39.850 | +50.07% | 11/11 |
| uriExactDeadline | 3,019.216 | 1,492.367 | +50.57% | 11/11 |
| networkSecure | 174.300 | 85.533 | +50.93% | 11/11 |
| policySessionCookie | 963.684 | 472.650 | +50.95% | 11/11 |
| serverBasic | 754.917 | 370.033 | +50.98% | 11/11 |
| networkOff | 174.900 | 85.683 | +51.01% | 11/11 |
| methodPost | 263.384 | 128.717 | +51.13% | 10/11 |
| inputDefault | 92.916 | 45.250 | +51.30% | 11/11 |
| scalar-256-ascii | 759.334 | 367.500 | +51.60% | 11/11 |
| createMany | 9,023.584 | 4,358.234 | +51.70% | 11/11 |
| methodOverride | 363.933 | 174.950 | +51.93% | 11/11 |
| networkClients | 202.584 | 97.383 | +51.93% | 10/11 |
| matchLate | 243.333 | 116.884 | +51.97% | 11/11 |
| newScriptBase | 3,605.534 | 1,729.017 | +52.05% | 10/11 |
| map 1 | 131.433 | 62.883 | +52.16% | 11/11 |
| methodDispatch | 640.900 | 305.350 | +52.36% | 10/11 |
| matchPair | 247.983 | 117.983 | +52.42% | 11/11 |
| scalar-1024-latin | 1,108.217 | 526.884 | +52.46% | 11/11 |
| responseHeadersEtag | 1,291.100 | 608.700 | +52.85% | 11/11 |
| statusWriteRedirect | 93.800 | 44.117 | +52.97% | 9/11 |
| renderHeaders | 787.184 | 369.833 | +53.02% | 11/11 |
| object-256-mixed | 438.400 | 205.684 | +53.08% | 11/11 |
| sessionAlternatingPresence | 127.084 | 59.583 | +53.11% | 11/11 |
| newScheme | 2,740.667 | 1,284.117 | +53.15% | 11/11 |
| responseHeadersDate | 932.983 | 436.350 | +53.23% | 11/11 |
| inputNumeric | 93.050 | 43.467 | +53.29% | 11/11 |
| matchSequence | 757.700 | 353.833 | +53.30% | 11/11 |
| inputLeadingZero | 93.833 | 43.783 | +53.34% | 11/11 |
| responseNewFields | 1,706.333 | 794.850 | +53.42% | 11/11 |
| newProxyScheme | 2,066.450 | 960.284 | +53.53% | 11/11 |
| replyGet | 156.483 | 72.650 | +53.57% | 10/11 |
| statusWriteStream | 94.116 | 43.684 | +53.59% | 11/11 |
| statusWriteJson | 94.033 | 43.633 | +53.60% | 10/11 |
| statusWriteChild | 93.933 | 43.583 | +53.60% | 11/11 |
| statusWrite | 93.950 | 43.400 | +53.81% | 10/11 |
| inputValue | 92.584 | 42.650 | +53.93% | 11/11 |
| inputBinary | 90.600 | 41.733 | +53.94% | 10/11 |
| object-256-escaped | 942.083 | 433.867 | +53.95% | 11/11 |
| networkHttp | 195.333 | 89.700 | +54.08% | 11/11 |
| noCacheEmpty | 157.450 | 72.017 | +54.26% | 11/11 |
| replyAlternate | 325.300 | 148.750 | +54.27% | 11/11 |
| newPlainUri | 4,626.434 | 2,112.250 | +54.34% | 10/11 |
| replyDefault | 146.667 | 66.150 | +54.90% | 11/11 |
| scalar-1024-mixed | 1,222.983 | 549.567 | +55.06% | 11/11 |
| object-256-latin | 420.717 | 188.950 | +55.09% | 11/11 |
| scalar-1024-escaped | 3,237.650 | 1,447.900 | +55.28% | 11/11 |
| policySetMaxAge | 1,827.500 | 816.250 | +55.34% | 11/11 |
| policyAge | 193.900 | 86.000 | +55.65% | 10/11 |
| preferredNewAccept | 1,910.650 | 846.350 | +55.70% | 11/11 |
| uriSign_many | 6,941.450 | 3,074.334 | +55.71% | 11/11 |
| responseHeadersExplicit | 2,260.317 | 993.817 | +56.03% | 11/11 |
| renderListCookie | 815.150 | 357.950 | +56.09% | 11/11 |
| matchMixed | 350.633 | 153.300 | +56.28% | 11/11 |
| headerInitial | 612.483 | 267.117 | +56.39% | 11/11 |
| object-64-ascii | 325.800 | 141.600 | +56.54% | 11/11 |
| renderNewRepeated | 1,074.650 | 466.783 | +56.56% | 11/11 |
| inputCast | 131.867 | 57.250 | +56.58% | 11/11 |
| globalsHeaders | 7,014.100 | 3,043.183 | +56.61% | 11/11 |
| sessionDeep | 121.800 | 52.733 | +56.71% | 11/11 |
| newScriptPath | 3,507.016 | 1,517.866 | +56.72% | 11/11 |
| policyRemoveImmutable | 1,669.767 | 716.767 | +57.07% | 10/11 |
| matchMalformed | 925.133 | 393.217 | +57.50% | 11/11 |
| sessionMain | 121.650 | 51.600 | +57.58% | 11/11 |
| languageNewEmpty | 2,094.067 | 886.333 | +57.67% | 11/11 |
| sessionNested | 122.816 | 51.900 | +57.74% | 11/11 |
| networkClient | 200.083 | 84.417 | +57.81% | 10/11 |
| responseHeadersFields | 1,369.184 | 575.934 | +57.94% | 10/11 |
| preferredEmptyDefault | 132.550 | 55.733 | +57.95% | 11/11 |
| object-1024-escaped | 3,085.067 | 1,282.600 | +58.43% | 11/11 |
| responseHeadersRender | 1,079.050 | 448.016 | +58.48% | 11/11 |
| policySetPublic | 1,817.184 | 754.450 | +58.48% | 11/11 |
| expression context | 953.584 | 394.933 | +58.58% | 11/11 |
| matchExpressions | 1,848.117 | 763.434 | +58.69% | 11/11 |
| statusChanging | 181.433 | 74.583 | +58.89% | 11/11 |
| serverMany | 2,251.867 | 924.050 | +58.97% | 11/11 |
| matchEncoded | 926.184 | 377.733 | +59.22% | 11/11 |
| serverHeaders | 525.033 | 213.950 | +59.25% | 11/11 |
| renderRepeated | 783.050 | 317.333 | +59.47% | 11/11 |
| matchPlain | 925.450 | 374.916 | +59.49% | 11/11 |
| statusWriteAlternating | 506.767 | 202.517 | +60.04% | 11/11 |
| formatContentProblem | 630.884 | 251.350 | +60.16% | 11/11 |
| replyPresent | 171.383 | 67.733 | +60.48% | 11/11 |
| scalar-3968-escaped | 11,309.366 | 4,466.883 | +60.50% | 11/11 |
| object-3968-escaped | 11,227.667 | 4,432.083 | +60.53% | 11/11 |
| object-8192-escaped | 23,040.317 | 9,072.050 | +60.63% | 11/11 |
| matchBinary | 947.933 | 373.083 | +60.64% | 11/11 |
| policyConditionalHit | 2,418.366 | 946.383 | +60.87% | 10/11 |
| suffixParams | 141.667 | 55.416 | +60.88% | 10/11 |
| policyNewConditional | 3,719.867 | 1,442.616 | +61.22% | 11/11 |
| scalar-8192-escaped | 23,116.367 | 8,900.867 | +61.50% | 11/11 |
| preferredMissing | 131.283 | 50.517 | +61.52% | 11/11 |
| responseCookieHeaders | 1,895.133 | 727.267 | +61.62% | 11/11 |
| formatContentMissing | 608.166 | 232.083 | +61.84% | 10/11 |
| policyValidator | 198.884 | 75.884 | +61.85% | 11/11 |
| override list empty | 94.050 | 35.766 | +61.97% | 11/11 |
| replyMissing | 167.050 | 63.433 | +62.03% | 11/11 |
| rotated | 5,875.300 | 2,225.717 | +62.12% | 11/11 |
| override list default | 94.234 | 35.533 | +62.29% | 11/11 |
| object-1024-latin | 953.833 | 355.867 | +62.69% | 11/11 |
| override list sparse | 147.700 | 54.383 | +63.18% | 11/11 |
| statusRedirectOther | 194.400 | 71.534 | +63.20% | 11/11 |
| inputString | 118.417 | 43.034 | +63.66% | 10/11 |
| newScriptUri | 6,429.250 | 2,329.234 | +63.77% | 11/11 |
| responseNewJson | 3,539.150 | 1,274.900 | +63.98% | 11/11 |
| object-1024-mixed | 1,045.534 | 375.867 | +64.05% | 11/11 |
| policyNewPrivate | 3,743.517 | 1,339.833 | +64.21% | 11/11 |
| statusRedirectTarget | 185.917 | 66.250 | +64.37% | 11/11 |
| policyConditionalMiss | 950.783 | 338.617 | +64.39% | 11/11 |
| responseLocation | 187.034 | 66.317 | +64.54% | 10/11 |
| policyDefaultJson | 4,337.250 | 1,537.233 | +64.56% | 11/11 |
| renderBinary | 504.500 | 177.333 | +64.85% | 11/11 |
| target varying age | 3,949.767 | 1,378.916 | +65.09% | 11/11 |
| renderNestedCookie | 804.616 | 279.450 | +65.27% | 11/11 |
| policyDefaultHtml | 3,900.150 | 1,348.633 | +65.42% | 11/11 |
| renderEmpty | 497.200 | 171.650 | +65.48% | 11/11 |
| formatExchange | 1,038.400 | 354.734 | +65.84% | 11/11 |
| host | 567.950 | 193.334 | +65.96% | 11/11 |
| map 2 | 259.334 | 87.984 | +66.07% | 11/11 |
| scalar-3968-latin | 3,138.917 | 1,062.733 | +66.14% | 10/11 |
| object-3968-latin | 3,068.650 | 1,034.166 | +66.30% | 11/11 |
| formatNull | 446.500 | 150.066 | +66.39% | 11/11 |
| formatJsonApi | 502.267 | 168.066 | +66.54% | 11/11 |
| uriSign_middle | 3,145.633 | 1,051.234 | +66.58% | 11/11 |
| newProxyClient | 3,020.567 | 1,007.400 | +66.65% | 11/11 |
| preferredFreshAccept | 4,099.717 | 1,362.050 | +66.78% | 11/11 |
| formatJson | 504.100 | 166.716 | +66.93% | 11/11 |
| policyPublic | 279.700 | 92.433 | +66.95% | 11/11 |
| headerMany | 4,403.416 | 1,452.534 | +67.01% | 11/11 |
| wrong version | 5,745.284 | 1,888.333 | +67.13% | 11/11 |
| formatLastAlias | 508.950 | 166.317 | +67.32% | 9/11 |
| responseNewRender | 2,875.633 | 938.100 | +67.38% | 11/11 |
| safeNew | 6,018.333 | 1,956.983 | +67.48% | 11/11 |
| object-8192-latin | 6,047.666 | 1,958.033 | +67.62% | 11/11 |
| uriSign_encoded | 3,029.750 | 972.400 | +67.90% | 11/11 |
| uriSign_last | 3,247.534 | 1,036.200 | +68.09% | 11/11 |
| policyTtl | 318.900 | 100.517 | +68.48% | 11/11 |
| responsePrepareJson | 4,962.766 | 1,548.900 | +68.79% | 11/11 |
| policyExpired | 319.900 | 99.283 | +68.96% | 11/11 |
| uriForScript | 1,443.350 | 444.984 | +69.17% | 11/11 |
| target set | 3,706.100 | 1,142.283 | +69.18% | 11/11 |
| responseCookie | 483.300 | 148.450 | +69.28% | 11/11 |
| object-3968-mixed | 3,441.566 | 1,048.550 | +69.53% | 11/11 |
| override list one | 123.700 | 37.583 | +69.62% | 11/11 |
| scalar-8192-latin | 5,983.933 | 1,814.633 | +69.67% | 11/11 |
| sign | 3,426.916 | 1,037.200 | +69.73% | 11/11 |
| relative | 462.717 | 137.750 | +70.23% | 11/11 |
| scalar-3968-mixed | 3,594.333 | 1,070.017 | +70.23% | 11/11 |
| target pair | 15,782.816 | 4,640.367 | +70.60% | 11/11 |
| object-8192-mixed | 6,808.100 | 1,995.433 | +70.69% | 11/11 |
| uriSign_first | 2,699.500 | 789.967 | +70.74% | 11/11 |
| policyFresh | 331.350 | 96.517 | +70.87% | 11/11 |
| fallback-getPayload | 2,156.667 | 627.150 | +70.92% | 10/11 |
| networkMissingPort | 317.017 | 92.183 | +70.92% | 11/11 |
| formatContentJson | 899.967 | 261.600 | +70.93% | 11/11 |
| fallback-toArray | 2,120.650 | 614.450 | +71.03% | 10/11 |
| target remove | 7,936.717 | 2,294.600 | +71.09% | 11/11 |
| object-256-ascii | 585.000 | 168.883 | +71.13% | 11/11 |
| relativeParent | 388.050 | 111.850 | +71.18% | 11/11 |
| formatUnknown | 549.267 | 158.284 | +71.18% | 11/11 |
| sibling | 2,065.100 | 592.100 | +71.33% | 11/11 |
| responsePrepare | 4,331.850 | 1,232.700 | +71.54% | 11/11 |
| networkCustomPort | 364.000 | 102.666 | +71.79% | 11/11 |
| proxyScheme | 811.817 | 228.834 | +71.81% | 11/11 |
| policyNewShared | 3,715.600 | 1,046.767 | +71.83% | 11/11 |
| networkIpv6 | 372.617 | 104.033 | +72.08% | 11/11 |
| proxySecure | 789.000 | 220.250 | +72.08% | 11/11 |
| uriLegacyRotation | 4,429.233 | 1,231.167 | +72.20% | 11/11 |
| proxyClients | 825.800 | 229.400 | +72.22% | 11/11 |
| formatSubtype | 663.050 | 181.950 | +72.56% | 11/11 |
| proxyClient | 876.284 | 240.434 | +72.56% | 11/11 |
| policyNoTtl | 291.300 | 78.500 | +73.05% | 11/11 |
| proxyTrusted | 379.483 | 102.250 | +73.06% | 11/11 |
| formatBinary | 664.800 | 178.967 | +73.08% | 11/11 |
| uriInvalidSignature | 4,296.617 | 1,156.533 | +73.08% | 11/11 |
| renderEmptyCookie | 734.234 | 196.400 | +73.25% | 11/11 |
| uriPlain | 1,927.067 | 515.000 | +73.28% | 11/11 |
| proxyHost | 1,038.784 | 276.633 | +73.37% | 11/11 |
| formatUnknownSuffix | 694.833 | 184.183 | +73.49% | 11/11 |
| relativeOutside | 399.933 | 105.883 | +73.52% | 11/11 |
| scalar-8192-mixed | 6,942.333 | 1,833.033 | +73.60% | 11/11 |
| proxyPort | 866.700 | 228.084 | +73.68% | 11/11 |
| map 4 | 500.466 | 131.250 | +73.77% | 11/11 |
| responseNoAge | 269.300 | 70.233 | +73.92% | 11/11 |
| policySetPrivate | 2,958.600 | 768.433 | +74.03% | 11/11 |
| networkServerPort | 387.200 | 100.467 | +74.05% | 11/11 |
| uriScript | 2,640.183 | 680.416 | +74.23% | 11/11 |
| newProxyHeader | 7,257.967 | 1,858.767 | +74.39% | 11/11 |
| relativeColon | 440.583 | 112.417 | +74.48% | 11/11 |
| responseCookieRender | 2,044.467 | 519.266 | +74.60% | 11/11 |
| override list reference | 163.283 | 41.200 | +74.77% | 11/11 |
| policyNewJson | 7,680.934 | 1,917.783 | +75.03% | 11/11 |
| policySetSharedMaxAge | 3,245.834 | 802.850 | +75.27% | 11/11 |
| policyNoFresh | 316.750 | 77.984 | +75.38% | 11/11 |
| renderScalarCookies | 839.033 | 202.417 | +75.87% | 11/11 |
| scalar-1024-ascii | 1,820.066 | 437.800 | +75.95% | 11/11 |
| networkIpv6Host | 1,059.150 | 252.800 | +76.13% | 11/11 |
| newProxyOrigin | 6,138.517 | 1,464.750 | +76.14% | 11/11 |
| networkSpoof | 1,651.733 | 393.517 | +76.18% | 10/11 |
| override list three | 176.367 | 41.083 | +76.71% | 11/11 |
| formatExact | 777.350 | 180.833 | +76.74% | 11/11 |
| uriPort | 3,017.684 | 695.817 | +76.94% | 11/11 |
| formatCanonical | 793.867 | 182.167 | +77.05% | 11/11 |
| policyNoValidator | 347.833 | 79.766 | +77.07% | 11/11 |
| uriForPath | 1,795.334 | 408.600 | +77.24% | 11/11 |
| uriEscaped | 3,500.650 | 795.033 | +77.29% | 11/11 |
| formatSuffix | 856.266 | 190.384 | +77.77% | 11/11 |
| networkPort | 526.600 | 117.084 | +77.77% | 11/11 |
| renderBody | 1,243.000 | 276.200 | +77.78% | 11/11 |
| override list binary | 196.200 | 43.200 | +77.98% | 11/11 |
| languageNewIana | 5,740.916 | 1,251.817 | +78.19% | 11/11 |
| fragment | 2,134.634 | 465.233 | +78.21% | 11/11 |
| renderNewSorted | 10,377.884 | 2,235.833 | +78.46% | 11/11 |
| newUntrusted | 3,850.100 | 828.450 | +78.48% | 11/11 |
| map 8 | 976.600 | 207.200 | +78.78% | 11/11 |
| renderMixedCookies | 1,083.750 | 229.800 | +78.80% | 11/11 |
| responseRender | 1,228.450 | 254.617 | +79.27% | 11/11 |
| querySingle | 720.017 | 149.100 | +79.29% | 11/11 |
| policySetOptions | 4,574.550 | 940.750 | +79.44% | 11/11 |
| relativePeer | 386.650 | 79.117 | +79.54% | 11/11 |
| responseRenderJson | 1,229.917 | 249.567 | +79.71% | 11/11 |
| target quoted | 2,284.716 | 463.367 | +79.72% | 11/11 |
| networkCustomHost | 1,071.084 | 213.966 | +80.02% | 11/11 |
| policyNoValidatorMatch | 677.483 | 134.100 | +80.21% | 11/11 |
| preferredUnknown | 698.934 | 137.167 | +80.37% | 11/11 |
| map 16 | 2,016.383 | 393.434 | +80.49% | 11/11 |
| proxyHttpHost | 2,823.833 | 543.917 | +80.74% | 11/11 |
| map 32 | 4,120.950 | 782.700 | +81.01% | 11/11 |
| queryFlag | 522.666 | 98.750 | +81.11% | 11/11 |
| map 24 | 3,060.517 | 574.467 | +81.23% | 11/11 |
| map 48 | 6,078.417 | 1,139.283 | +81.26% | 11/11 |
| override list scalar | 244.283 | 44.700 | +81.70% | 11/11 |
| target alternate | 3,008.767 | 549.084 | +81.75% | 11/11 |
| map 64 | 8,531.450 | 1,556.084 | +81.76% | 11/11 |
| target multiple | 2,927.833 | 526.950 | +82.00% | 11/11 |
| languageNewDuplicate | 7,223.966 | 1,298.433 | +82.03% | 11/11 |
| 32 attributes | 3,054.517 | 547.050 | +82.09% | 11/11 |
| header split | 2,565.800 | 457.550 | +82.17% | 11/11 |
| target get | 2,937.667 | 521.816 | +82.24% | 11/11 |
| languageNewList | 12,883.916 | 2,255.800 | +82.49% | 11/11 |
| target all | 2,941.667 | 508.184 | +82.72% | 11/11 |
| target has | 2,969.983 | 511.333 | +82.78% | 11/11 |
| queryList | 1,651.450 | 281.533 | +82.95% | 11/11 |
| acceptCharsets | 5,052.267 | 826.550 | +83.64% | 11/11 |
| renderSorted | 6,645.716 | 1,070.734 | +83.89% | 11/11 |
| object-1024-ascii | 1,651.783 | 265.834 | +83.91% | 11/11 |
| absolute | 1,786.666 | 287.433 | +83.91% | 11/11 |
| preferredParseAccept | 8,435.434 | 1,354.117 | +83.95% | 11/11 |
| queryNormalize | 1,082.200 | 168.867 | +84.40% | 11/11 |
| querySorted | 1,099.384 | 169.800 | +84.55% | 11/11 |
| proxyForwarded | 3,840.866 | 586.917 | +84.72% | 11/11 |
| languageDefault | 965.766 | 144.750 | +85.01% | 11/11 |
| proxyOrigin | 3,674.550 | 544.566 | +85.18% | 11/11 |
| languageNewScript | 9,446.700 | 1,390.850 | +85.28% | 11/11 |
| override list many | 1,181.267 | 169.566 | +85.65% | 11/11 |
| languageNewChoice | 16,614.850 | 2,375.366 | +85.70% | 11/11 |
| readerFirstAccess | 20,537.300 | 2,706.217 | +86.82% | 11/11 |
| acceptValues | 7,188.133 | 919.217 | +87.21% | 11/11 |
| networkOrigin | 1,421.100 | 179.250 | +87.39% | 11/11 |
| acceptEncodings | 7,173.150 | 893.450 | +87.54% | 11/11 |
| scalar-3968-ascii | 5,765.650 | 711.883 | +87.65% | 11/11 |
| object-3968-ascii | 5,704.567 | 690.417 | +87.90% | 11/11 |
| proxyUntrusted | 3,492.667 | 421.183 | +87.94% | 11/11 |
| networkHttpHost | 1,203.467 | 144.100 | +88.03% | 11/11 |
| acceptWildcard | 8,174.150 | 927.083 | +88.66% | 11/11 |
| queryRepeat | 1,305.567 | 147.550 | +88.70% | 11/11 |
| object-8192-ascii | 11,585.117 | 1,274.083 | +89.00% | 11/11 |
| newForwarded | 17,713.533 | 1,800.500 | +89.84% | 11/11 |
| scalar-8192-ascii | 11,473.850 | 1,106.333 | +90.36% | 11/11 |
| languageScript | 3,685.700 | 202.367 | +94.51% | 11/11 |
| languageScriptRegion | 3,303.950 | 175.033 | +94.70% | 11/11 |
| languageMatch | 3,556.000 | 186.467 | +94.76% | 11/11 |
| languageRegion | 3,645.600 | 187.483 | +94.86% | 11/11 |
| languageParent | 3,908.584 | 190.166 | +95.13% | 11/11 |
| languageFallback | 3,987.800 | 190.767 | +95.22% | 11/11 |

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

EventDispatcher · 2026-12-31 · [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/dispatcher-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| compiledStoppable | 132.550 | 132.654 | 130.496 | +1.55% | 7/11 |
| compiledEmpty | 71.933 | 70.108 | 70.667 | +1.76% | 7/11 |
| compiledFourListeners | 242.829 | 235.583 | 237.312 | +2.27% | 10/11 |
| compiledListener | 118.562 | 120.025 | 109.408 | +7.72% | 11/11 |
| compiledStopped | 101.283 | 102.383 | 91.825 | +9.34% | 10/11 |
| singleListener | 141.400 | 195.058 | 118.096 | +16.48% | 11/11 |

</details>

### foundation-calls

HttpFoundation · 2026-12-31 · [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/foundation-calls.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| eventStreamThree | 223.833 | 225.542 | 224.408 | -0.26% | 7/11 |
| streamJsonNumbers1000 | 110,472.950 | 113,662.500 | 110,381.250 | +0.08% | 5/11 |
| eventStreamEmpty | 55.888 | 55.767 | 55.579 | +0.55% | 9/11 |
| streamJsonStrings1000 | 116,097.900 | 115,910.450 | 115,429.150 | +0.58% | 9/11 |
| duplicateFileError | 1,408.267 | 1,433.963 | 1,387.888 | +1.45% | 9/11 |
| streamJsonEmptyArrays1000 | 274,210.400 | 288,062.500 | 264,929.150 | +3.38% | 10/11 |
| streamJsonText1000 | 1,097,185.400 | 1,110,156.250 | 1,025,381.250 | +6.54% | 11/11 |
| responseMultiHeaders | 1,544.350 | 1,556.625 | 1,388.508 | +10.09% | 11/11 |
| parameterHookedArray | 118.179 | 137.192 | 104.583 | +11.50% | 11/11 |
| duplicateSubclass | 1,250.954 | 1,340.800 | 1,091.854 | +12.72% | 11/11 |
| responseHeaders | 776.013 | 781.483 | 653.983 | +15.73% | 11/11 |
| parameterHookedError | 425.500 | 499.600 | 352.288 | +17.21% | 11/11 |
| sessionAttributeGet | 238.054 | 250.067 | 194.804 | +18.17% | 11/11 |
| streamJsonObjects1000 | 709,435.450 | 726,895.850 | 571,783.350 | +19.40% | 10/11 |
| streamJsonMap1000 | 579,231.250 | 587,377.100 | 425,406.250 | +26.56% | 11/11 |
| streamJson1000 | 500,000.000 | 516,881.250 | 359,881.250 | +28.02% | 11/11 |
| ipSubnetHit | 263.221 | 268.229 | 167.271 | +36.45% | 11/11 |
| responseCookies | 3,309.921 | 3,340.529 | 1,954.250 | +40.96% | 11/11 |
| ipSubnetMiss | 272.183 | 275.462 | 159.600 | +41.36% | 11/11 |
| streamJsonNested1000 | 1,027,493.750 | 1,038,772.900 | 597,912.500 | +41.81% | 11/11 |
| privateRanges | 8,448.708 | 8,421.667 | 2,591.417 | +69.33% | 11/11 |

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

Serializer · 2027-01-02 · [`d016e209f2`](https://github.com/taciclei/symfony/commit/d016e209f2d247788ac06e57fe811bf4091cac94) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/serializer-calls.json)

<details>
<summary>All 30 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| denormalizeErrors3 | 18,338.833 | 18,404.717 | 7,532.650 | +58.93% | 11/11 |
| denormalizeValues20 | 127,814.875 | 127,587.834 | 40,689.750 | +68.17% | 11/11 |
| denormalizeUntyped20 | 88,110.958 | 86,632.333 | 23,644.500 | +73.17% | 11/11 |
| messageStampsDecode | 32,156.992 | 32,027.104 | 8,550.858 | +73.41% | 11/11 |
| csvEncode100 | 83,334.875 | 83,673.167 | 20,557.250 | +75.33% | 11/11 |
| messageEncode | 4,564.854 | 4,488.642 | 1,112.575 | +75.63% | 11/11 |
| csvDecode100 | 93,035.417 | 93,284.167 | 21,812.125 | +76.56% | 11/11 |
| messageStampsEncode | 11,558.008 | 11,331.038 | 2,636.942 | +77.19% | 11/11 |
| messageDecode | 12,162.017 | 12,168.592 | 2,539.646 | +79.12% | 11/11 |
| deserializeObject | 21,761.546 | 21,729.912 | 3,823.454 | +82.43% | 11/11 |
| serializeArrays20 | 14,696.333 | 14,492.708 | 2,235.125 | +84.79% | 11/11 |
| populateNested | 30,104.921 | 29,977.096 | 4,167.558 | +86.16% | 11/11 |
| normalizeValues100 | 129,435.291 | 126,863.583 | 17,482.125 | +86.49% | 11/11 |
| deserializeList20 | 223,451.542 | 224,099.750 | 29,235.708 | +86.92% | 11/11 |
| populateObject | 23,002.463 | 23,155.292 | 2,965.875 | +87.11% | 11/11 |
| denormalizeArguments20 | 183,376.708 | 183,010.709 | 23,310.167 | +87.29% | 11/11 |
| denormalizeTypes20 | 255,945.083 | 257,498.417 | 27,724.542 | +89.17% | 11/11 |
| requireAll | 10,107.642 | 10,045.108 | 1,052.821 | +89.58% | 11/11 |
| xmlDecode100 | 662,397.167 | 665,222.583 | 68,365.417 | +89.68% | 11/11 |
| denormalizePaths20 | 300,302.042 | 300,099.125 | 30,522.375 | +89.84% | 11/11 |
| serializeObject | 10,878.383 | 10,761.883 | 936.192 | +91.39% | 11/11 |
| normalizeCallbacks20 | 305,857.500 | 304,890.500 | 19,985.625 | +93.47% | 11/11 |
| normalizeGetters20 | 118,192.375 | 117,391.417 | 6,956.458 | +94.11% | 11/11 |
| xmlEncode100 | 583,087.833 | 582,396.583 | 33,460.958 | +94.26% | 11/11 |
| normalizeTypes20 | 82,404.792 | 81,476.125 | 4,672.834 | +94.33% | 11/11 |
| chosenAttributes20 | 128,322.166 | 127,422.542 | 6,805.958 | +94.70% | 11/11 |
| denormalizeMethods20 | 801,923.084 | 805,442.708 | 33,434.000 | +95.83% | 11/11 |
| normalizePaths20 | 144,781.333 | 142,842.667 | 5,632.500 | +96.11% | 11/11 |
| serializeList20 | 205,270.375 | 204,349.917 | 6,330.042 | +96.92% | 11/11 |
| serializeDepth20 | 281,621.125 | 279,793.583 | 7,162.250 | +97.46% | 11/11 |

</details>

### validator-calls

Validator · 2027-01-02 · [`301f17dacc`](https://github.com/taciclei/symfony/commit/301f17dacc9ddd2689840f67db4e85bdb68cbb93) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/validator-calls.json)

<details>
<summary>All 12 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| invalidObject | 13,727.925 | 13,619.292 | 3,797.742 | +72.34% | 11/11 |
| validCallback3 | 21,166.625 | 21,316.883 | 4,756.775 | +77.53% | 11/11 |
| validValue | 2,747.358 | 2,800.733 | 422.613 | +84.62% | 11/11 |
| invalidField | 11,328.796 | 11,244.917 | 1,690.112 | +85.08% | 11/11 |
| validCollection | 18,988.042 | 18,870.083 | 1,295.050 | +93.18% | 11/11 |
| validObject | 10,346.175 | 10,272.004 | 638.117 | +93.83% | 11/11 |
| validGroups | 11,430.500 | 11,380.304 | 646.692 | +94.34% | 11/11 |
| invalidList20 | 196,149.917 | 195,258.875 | 10,155.167 | +94.82% | 11/11 |
| validCallback50 | 247,569.084 | 249,173.582 | 12,596.582 | +94.91% | 11/11 |
| validCodes20 | 771,244.084 | 770,014.584 | 30,204.668 | +96.08% | 11/11 |
| validListConstraint20 | 185,362.125 | 184,835.500 | 6,470.750 | +96.51% | 11/11 |
| validList20 | 183,628.292 | 183,474.375 | 6,268.417 | +96.59% | 11/11 |

</details>

### property-calls

PropertyAccess · 2027-01-02 · [`f346b81afe`](https://github.com/taciclei/symfony/commit/f346b81afecaf9d7823296df0d1e6adacd606bfb) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/property-calls.json)

<details>
<summary>All 9 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| readProperty | 222.358 | 220.704 | 104.333 | +53.08% | 11/11 |
| writeSetter | 394.283 | 400.854 | 184.537 | +53.20% | 11/11 |
| writeProperty | 383.400 | 393.779 | 154.475 | +59.71% | 11/11 |
| parsePath | 1,204.558 | 1,211.192 | 430.517 | +64.26% | 11/11 |
| writeKey | 886.283 | 902.421 | 289.546 | +67.33% | 11/11 |
| readable | 916.017 | 924.071 | 180.213 | +80.33% | 11/11 |
| writeNested | 1,145.529 | 1,151.625 | 218.758 | +80.90% | 11/11 |
| readNested | 946.658 | 911.667 | 152.033 | +83.94% | 11/11 |
| readIndex | 806.371 | 785.800 | 124.400 | +84.57% | 11/11 |

</details>

### yaml-calls

Yaml · 2027-01-02 · [`7b066000cf`](https://github.com/taciclei/symfony/commit/7b066000cfffc9e1c4b70c1f0af6d0e6a57eb36a) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/yaml-calls.json)

<details>
<summary>All 5 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| dumpServices20 | 181,211.000 | 183,245.500 | 181,975.584 | -0.42% | 3/11 |
| parseInline | 14,361.267 | 14,403.667 | 820.837 | +94.28% | 11/11 |
| parseText | 20,558.708 | 20,412.450 | 1,091.858 | +94.69% | 11/11 |
| parseNamedServices20 | 573,519.750 | 573,059.168 | 18,045.250 | +96.85% | 11/11 |
| parseServices20 | 571,155.334 | 569,969.500 | 17,890.166 | +96.87% | 11/11 |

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

ObjectMapper · 2026-12-31 · [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/object-mapper-calls.json)

<details>
<summary>All 7 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| setters | 4,984.075 | 4,743.083 | 2,331.883 | +53.21% | 11/11 |
| existingObject | 4,732.446 | 3,663.287 | 2,052.975 | +56.62% | 11/11 |
| renamed | 3,063.858 | 2,857.021 | 626.538 | +79.55% | 11/11 |
| properties | 4,864.450 | 3,796.267 | 681.633 | +85.99% | 11/11 |
| getters | 11,713.000 | 10,622.146 | 1,587.921 | +86.44% | 11/11 |
| list100 | 1,177,660.000 | 1,064,335.410 | 157,004.170 | +86.67% | 11/11 |
| gettersToConstructor | 20,289.787 | 19,852.362 | 1,741.487 | +91.42% | 11/11 |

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

### http-calls

HttpFoundation · 2027-01-02 · [`a238cc1bad`](https://github.com/taciclei/symfony/commit/a238cc1bad55301836b4fec142cc5137f302357c) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/http-calls.json)

<details>
<summary>All 5 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| cookieDeleted | 655.413 | 658.888 | 332.954 | +49.20% | 11/11 |
| cookieWithDate | 860.112 | 858.833 | 384.167 | +55.34% | 11/11 |
| acceptWildcard | 3,805.117 | 3,961.658 | 562.358 | +85.22% | 11/11 |
| acceptItems | 8,950.017 | 9,448.533 | 1,234.483 | +86.21% | 11/11 |
| acceptGet | 2,171.412 | 2,301.421 | 298.692 | +86.24% | 11/11 |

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

FrameworkBundle · 2026-12-31 · [`0d40efeff9`](https://github.com/taciclei/symfony/commit/0d40efeff91a98e5b72de3eb4c4160e901848a85) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| fpm_boot | 0.146 | 0.153 | -4.47% | 3/11 |
| cold_ten_requests | 52.499 | 54.372 | -3.57% | 2/11 |
| cold_boot | 204.339 | 205.748 | -0.69% | 5/11 |
| warm_boot | 18.345 | 18.360 | -0.09% | 4/11 |
| fpm_ten_requests | 1.005 | 0.799 | +20.47% | 11/11 |
| warm_ten_requests | 0.999 | 0.789 | +21.00% | 11/11 |

</details>
