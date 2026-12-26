# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 26/29 | 3 | +28.00% | -43.84% | +48.55% |
| [HttpFoundation](#http-foundation) | 781/787 | 6 | +34.02% | -38.30% | +94.96% |
| [Routing](#routing) | 1096/1102 | 6 | +25.41% | -12.27% | +98.31% |
| [HttpKernel](#kernel-events) | 119/121 | 2 | +27.49% | -4.24% | +75.39% |
| [Config](#config-resources) | 80/81 | 1 | +51.41% | -0.69% | +94.59% |
| [DependencyInjection](#compile-finalization) | 495/497 | 2 | +39.50% | -0.75% | +91.62% |
| [Serializer](#serializer-calls) | 15/15 | 0 | +82.76% | +60.44% | +94.37% |
| [Validator](#validator-calls) | 7/8 | 1 | +89.98% | -0.57% | +96.75% |
| [PropertyAccess](#property-calls) | 3/4 | 1 | +31.75% | -0.09% | +81.17% |
| [Yaml](#yaml-calls) | 3/4 | 1 | +47.23% | -1.88% | +96.45% |
| [JsonPath](#json-path-calls) | 7/8 | 1 | +67.62% | -1.04% | +86.78% |
| [JsonStreamer](#json-streamer-calls) | 6/6 | 0 | +52.97% | +25.80% | +55.84% |
| [Mime](#mime-calls) | 5/5 | 0 | +39.03% | +23.03% | +91.40% |
| [ErrorHandler](#error-calls) | 3/3 | 0 | +36.31% | +25.39% | +62.94% |
| [ObjectMapper](#object-mapper-calls) | 7/7 | 0 | +85.86% | +53.06% | +91.33% |
| [Uid](#uid-calls) | 8/8 | 0 | +69.99% | +22.87% | +86.61% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +40.89% | +39.31% | +45.65% |
| [FrameworkBundle](#bundle) | 2/6 | 4 | -1.18% | -10.44% | +15.38% |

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
| [event-dispatcher](#event-dispatcher) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 23/23 | +35.18% |
| [http-foundation](#http-foundation) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 766/766 | +34.53% |
| [routing](#routing) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 1096/1102 | +25.41% |
| [kernel-events](#kernel-events) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 8/8 | +31.08% |
| [kernel-controllers](#kernel-controllers) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 11/11 | +8.02% |
| [kernel-arguments](#kernel-arguments) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 21/21 | +36.61% |
| [kernel-optional-arguments](#kernel-optional-arguments) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 14/14 | +26.08% |
| [kernel-exception-status](#kernel-exception-status) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 16/16 | +27.91% |
| [kernel-resolver-chain](#kernel-resolver-chain) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 19/19 | +27.37% |
| [kernel-named-arguments](#kernel-named-arguments) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 16/18 | +28.16% |
| [kernel-metadata](#kernel-metadata) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 14/14 | +30.47% |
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
| [dispatcher-calls](#dispatcher-calls) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 3/6 | +1.91% |
| [foundation-calls](#foundation-calls) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 15/21 | +11.49% |
| [container-calls](#container-calls) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 1/1 | +22.28% |
| [serializer-calls](#serializer-calls) | 2026-12-26 | [`1c2dbb914a`](https://github.com/taciclei/symfony/commit/1c2dbb914a7b5e738765ffd873d42640e9600eda) | 15/15 | +82.76% |
| [validator-calls](#validator-calls) | 2026-12-26 | [`83a9615da5`](https://github.com/taciclei/symfony/commit/83a9615da5acb78c7292d12247c99a5e944bcc82) | 7/8 | +89.98% |
| [property-calls](#property-calls) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 3/4 | +31.75% |
| [yaml-calls](#yaml-calls) | 2026-12-25 | [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) | 3/4 | +47.23% |
| [json-path-calls](#json-path-calls) | 2026-12-26 | [`c5ca051027`](https://github.com/taciclei/symfony/commit/c5ca051027d633e21f9a897b4e668b45d86361b6) | 7/8 | +67.62% |
| [json-streamer-calls](#json-streamer-calls) | 2026-12-26 | [`bc425af819`](https://github.com/taciclei/symfony/commit/bc425af819f045c13c2fa2e6473d5e4d4fcd6ce3) | 6/6 | +52.97% |
| [mime-calls](#mime-calls) | 2026-12-26 | [`6b32f4167b`](https://github.com/taciclei/symfony/commit/6b32f4167b7077aa0900fdc5917845ffe814011d) | 5/5 | +39.03% |
| [error-calls](#error-calls) | 2026-12-26 | [`ea0944bed2`](https://github.com/taciclei/symfony/commit/ea0944bed232e3c54295ae16eb4532698ac33c87) | 3/3 | +36.31% |
| [object-mapper-calls](#object-mapper-calls) | 2026-12-26 | [`d8f2e007ae`](https://github.com/taciclei/symfony/commit/d8f2e007aefbcfd9ccb50010ac1777167244f0f9) | 7/7 | +85.86% |
| [uid-calls](#uid-calls) | 2026-12-26 | [`c3f9a68ecd`](https://github.com/taciclei/symfony/commit/c3f9a68ecd787e73ade67f6183f103c3250590eb) | 8/8 | +69.99% |
| [json-controller](#json-controller) | 2026-12-26 | [`5ee321a0ea`](https://github.com/taciclei/symfony/commit/5ee321a0eab18e85a44636f96b3d2d84cf599984) | 4/4 | +40.89% |
| [bundle](#bundle) | 2026-12-26 | [`5ee321a0ea`](https://github.com/taciclei/symfony/commit/5ee321a0eab18e85a44636f96b3d2d84cf599984) | 2/6 | -1.18% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty | 80.329 | 73.475 | +8.53% | 11/11 |
| present | 43.083 | 37.871 | +12.10% | 11/11 |
| dispatch 1 | 142.250 | 124.296 | +12.62% | 11/11 |
| dispatch 16 | 808.812 | 700.504 | +13.39% | 11/11 |
| dispatch 4 | 287.850 | 240.412 | +16.48% | 11/11 |
| missing | 46.250 | 37.783 | +18.31% | 11/11 |
| absent | 48.454 | 38.421 | +20.71% | 11/11 |
| stoppable 1 | 158.729 | 125.654 | +20.84% | 11/11 |
| stoppable 4 | 342.017 | 246.242 | +28.00% | 11/11 |
| stoppable 16 | 1,034.046 | 725.312 | +29.86% | 11/11 |
| priority 16 | 129.400 | 84.517 | +34.69% | 11/11 |
| priority 4 | 129.979 | 84.254 | +35.18% | 11/11 |
| priority 1 | 131.050 | 84.000 | +35.90% | 11/11 |
| get 16 | 77.808 | 48.892 | +37.16% | 11/11 |
| get 4 | 77.767 | 47.975 | +38.31% | 11/11 |
| get 1 | 78.029 | 47.763 | +38.79% | 11/11 |
| stopped 16 | 121.654 | 73.138 | +39.88% | 11/11 |
| stopped 4 | 120.592 | 72.133 | +40.18% | 11/11 |
| argument | 62.971 | 37.525 | +40.41% | 11/11 |
| stopped 1 | 121.950 | 72.554 | +40.50% | 11/11 |
| has 16 | 82.775 | 43.163 | +47.86% | 11/11 |
| has 4 | 81.621 | 42.108 | +48.41% | 11/11 |
| has 1 | 83.167 | 42.788 | +48.55% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| renderHeadersEmpty | 80.083 | 79.750 | +0.42% | 6/11 |
| virtual expression | 247.866 | 243.700 | +1.68% | 10/11 |
| statusReference | 48.700 | 47.317 | +2.84% | 10/11 |
| limit empty | 734.550 | 710.550 | +3.27% | 10/11 |
| early | 62.667 | 60.467 | +3.51% | 10/11 |
| virtual attribute | 127.317 | 122.567 | +3.73% | 10/11 |
| bodyNoArray | 465.317 | 445.767 | +4.20% | 10/11 |
| inputPresentNull | 44.550 | 42.583 | +4.41% | 11/11 |
| parameterMissing | 44.617 | 42.550 | +4.63% | 9/11 |
| limit override 2 | 488.417 | 465.000 | +4.79% | 11/11 |
| noCacheDirective | 69.567 | 66.116 | +4.96% | 10/11 |
| missingRequestSession | 300.183 | 285.267 | +4.97% | 11/11 |
| duplicateOverride | 942.300 | 894.816 | +5.04% | 11/11 |
| missing | 469.950 | 446.050 | +5.09% | 11/11 |
| limit timestamps 1 | 230.266 | 218.484 | +5.12% | 11/11 |
| inheritedBagHas | 46.383 | 43.933 | +5.28% | 10/11 |
| fixed relative | 112.366 | 106.284 | +5.41% | 11/11 |
| readerInheritedPath | 44.250 | 41.850 | +5.42% | 11/11 |
| bodyEncoding | 874.133 | 826.084 | +5.50% | 11/11 |
| limit override 4 | 973.583 | 918.816 | +5.63% | 11/11 |
| matchOverride | 143.383 | 135.300 | +5.64% | 11/11 |
| limit override 64 | 15,523.484 | 14,633.867 | +5.73% | 11/11 |
| bodySyntax | 891.917 | 839.483 | +5.88% | 11/11 |
| parameterPresentNull | 44.667 | 42.034 | +5.90% | 10/11 |
| matchOverrideMiss | 134.433 | 126.434 | +5.95% | 11/11 |
| cloneSharedInput | 673.866 | 633.717 | +5.96% | 11/11 |
| limit override 16 | 3,885.600 | 3,653.933 | +5.96% | 11/11 |
| target create | 164.033 | 154.250 | +5.96% | 11/11 |
| cloneEmpty | 656.767 | 616.650 | +6.11% | 11/11 |
| limit timestamps 2 | 616.967 | 578.966 | +6.16% | 11/11 |
| readerInheritedUri | 41.017 | 38.467 | +6.22% | 11/11 |
| escaped-toArray | 521.450 | 488.867 | +6.25% | 11/11 |
| limit override 1 | 226.183 | 211.900 | +6.31% | 10/11 |
| limit blocked 1 | 209.833 | 196.383 | +6.41% | 10/11 |
| duplicateNull | 986.267 | 922.550 | +6.46% | 11/11 |
| limit ordinary 1 | 210.717 | 197.017 | +6.50% | 10/11 |
| limit tie 1 | 210.816 | 196.617 | +6.74% | 11/11 |
| bodyAsResource | 353.267 | 329.283 | +6.79% | 11/11 |
| limit peek 1 | 210.367 | 195.633 | +7.00% | 10/11 |
| missingEmptySession | 309.816 | 287.267 | +7.28% | 11/11 |
| big-toArray | 509.150 | 471.783 | +7.34% | 11/11 |
| duplicateFormat | 1,059.400 | 980.050 | +7.49% | 11/11 |
| inputMissing | 45.333 | 41.867 | +7.65% | 9/11 |
| readerEmptyCharsets | 42.084 | 38.834 | +7.72% | 11/11 |
| virtual 1 | 118.033 | 108.900 | +7.74% | 11/11 |
| localeClone | 744.584 | 685.033 | +8.00% | 11/11 |
| serverPresent | 45.683 | 41.900 | +8.28% | 11/11 |
| matchOverrideNumeric | 139.200 | 127.616 | +8.32% | 11/11 |
| policySetDate | 1,247.600 | 1,142.683 | +8.41% | 11/11 |
| statusReadJson | 38.050 | 34.850 | +8.41% | 11/11 |
| bodyScalar | 545.484 | 499.450 | +8.44% | 11/11 |
| readerEmptyEncodings | 42.200 | 38.633 | +8.45% | 10/11 |
| bodyEncodingPayload | 905.267 | 827.933 | +8.54% | 11/11 |
| bodySyntaxPayload | 921.467 | 842.434 | +8.58% | 11/11 |
| readerEmptyTypes | 42.300 | 38.667 | +8.59% | 11/11 |
| cloneSession | 706.917 | 645.083 | +8.75% | 11/11 |
| statusReadRedirect | 38.150 | 34.683 | +9.09% | 11/11 |
| globalsGet | 1,150.050 | 1,044.683 | +9.16% | 11/11 |
| statusReadChild | 38.250 | 34.716 | +9.24% | 11/11 |
| statusReadStream | 38.366 | 34.700 | +9.56% | 11/11 |
| statusRead | 37.967 | 34.317 | +9.61% | 11/11 |
| escaped-getPayload | 557.000 | 502.967 | +9.70% | 11/11 |
| false-toArray | 488.833 | 441.150 | +9.75% | 11/11 |
| matchOverrideAlternate | 280.250 | 252.667 | +9.84% | 11/11 |
| readerInheritedLanguages | 67.317 | 60.683 | +9.85% | 11/11 |
| null-toArray | 491.983 | 442.767 | +10.00% | 11/11 |
| fixed sibling | 240.550 | 216.317 | +10.07% | 11/11 |
| pathCached | 44.500 | 40.017 | +10.07% | 11/11 |
| policySetEtag | 939.100 | 844.017 | +10.12% | 11/11 |
| duplicateCached | 918.717 | 825.667 | +10.13% | 11/11 |
| statusCustomForbidden | 38.400 | 34.450 | +10.29% | 11/11 |
| stream-toArray | 603.250 | 539.767 | +10.52% | 11/11 |
| duplicateQuery | 1,037.933 | 927.833 | +10.61% | 11/11 |
| mimeList | 69.434 | 62.050 | +10.63% | 11/11 |
| parameterDefault | 52.884 | 47.216 | +10.72% | 11/11 |
| duplicateRoute | 1,036.616 | 923.617 | +10.90% | 11/11 |
| short-toArray | 511.167 | 455.350 | +10.92% | 11/11 |
| cloneHeaders | 764.767 | 680.900 | +10.97% | 11/11 |
| duplicatePost | 1,034.117 | 920.383 | +11.00% | 11/11 |
| max-toArray | 527.483 | 469.417 | +11.01% | 11/11 |
| duplicateCookies | 1,042.134 | 926.233 | +11.12% | 11/11 |
| statusJsonMissing | 38.816 | 34.450 | +11.25% | 11/11 |
| matchMissing | 86.350 | 76.633 | +11.25% | 11/11 |
| languagesCached | 83.383 | 73.934 | +11.33% | 11/11 |
| big-getPayload | 543.900 | 482.033 | +11.37% | 11/11 |
| statusStreamJsonOk | 38.683 | 34.266 | +11.42% | 10/11 |
| scalar-16-escaped | 435.850 | 385.833 | +11.48% | 11/11 |
| statusBinaryOk | 38.533 | 34.083 | +11.55% | 11/11 |
| cloneThenWrite | 799.684 | 707.300 | +11.55% | 11/11 |
| bodyScalarPayload | 574.333 | 507.150 | +11.70% | 11/11 |
| readerAlternatingPaths | 95.017 | 83.800 | +11.81% | 11/11 |
| baseCached | 41.150 | 36.283 | +11.83% | 11/11 |
| responseOk | 38.483 | 33.917 | +11.87% | 11/11 |
| limit timestamps 4 | 1,029.150 | 904.967 | +12.07% | 11/11 |
| formatCycle | 193.650 | 169.983 | +12.22% | 11/11 |
| globalsParseFallback | 1,751.350 | 1,536.783 | +12.25% | 11/11 |
| statusReassigned | 79.950 | 70.134 | +12.28% | 11/11 |
| formatWriteList | 67.200 | 58.933 | +12.30% | 11/11 |
| readerRequestUri | 41.016 | 35.883 | +12.51% | 11/11 |
| duplicateNone | 958.183 | 837.033 | +12.64% | 11/11 |
| mimeUnknown | 62.766 | 54.583 | +13.04% | 11/11 |
| formatWriteString | 77.866 | 67.600 | +13.18% | 11/11 |
| serverMissing | 48.667 | 42.234 | +13.22% | 11/11 |
| readerCharsets | 50.117 | 43.434 | +13.34% | 11/11 |
| stream-getPayload | 638.467 | 553.233 | +13.35% | 11/11 |
| stackCreateEmpty | 76.833 | 66.566 | +13.36% | 11/11 |
| limit tie 4 | 919.733 | 796.650 | +13.38% | 11/11 |
| limit tie 2 | 458.833 | 397.300 | +13.41% | 10/11 |
| scalar-16-latin | 406.783 | 352.167 | +13.43% | 11/11 |
| scalar-64-mixed | 445.300 | 385.434 | +13.44% | 11/11 |
| formatListCycle | 183.100 | 158.250 | +13.57% | 11/11 |
| null-getPayload | 526.083 | 454.234 | +13.66% | 11/11 |
| localeChildPreserved | 62.100 | 53.600 | +13.69% | 11/11 |
| scalar-16-mixed | 410.017 | 352.667 | +13.99% | 11/11 |
| false-getPayload | 524.916 | 451.484 | +13.99% | 11/11 |
| matchOverridePair | 231.083 | 198.733 | +14.00% | 11/11 |
| missingStackSession | 340.666 | 292.966 | +14.00% | 11/11 |
| inheritedDirectiveHas | 52.900 | 45.367 | +14.24% | 11/11 |
| policyPrivate | 97.783 | 83.833 | +14.27% | 11/11 |
| relativePassthrough | 59.550 | 51.050 | +14.27% | 11/11 |
| readerAlternatingLanguages | 134.666 | 115.433 | +14.28% | 11/11 |
| headerEmpty | 65.816 | 56.283 | +14.48% | 11/11 |
| stackClone | 106.517 | 91.033 | +14.54% | 11/11 |
| localePreserved | 62.483 | 53.350 | +14.62% | 11/11 |
| preferredNewRoute | 758.850 | 647.783 | +14.64% | 11/11 |
| short-getPayload | 546.216 | 465.533 | +14.77% | 11/11 |
| max-getPayload | 563.217 | 479.000 | +14.95% | 11/11 |
| bodyForm | 116.750 | 99.250 | +14.99% | 11/11 |
| languageFirst | 77.317 | 65.650 | +15.09% | 11/11 |
| inheritedDirectiveGet | 57.934 | 49.167 | +15.13% | 11/11 |
| header render | 264.950 | 224.616 | +15.22% | 11/11 |
| limit ordinary 4 | 803.050 | 679.633 | +15.37% | 11/11 |
| limit peek 4 | 804.266 | 679.433 | +15.52% | 11/11 |
| matchOverrideMixed | 328.083 | 277.133 | +15.53% | 11/11 |
| policyHasMaxAge | 52.633 | 44.433 | +15.58% | 11/11 |
| limit ordinary 2 | 420.833 | 355.167 | +15.60% | 11/11 |
| rawDirectiveString | 57.916 | 48.816 | +15.71% | 11/11 |
| limit peek 2 | 420.283 | 354.200 | +15.72% | 11/11 |
| matchScalar | 90.883 | 76.567 | +15.75% | 11/11 |
| rawDirectiveMiss | 44.334 | 37.334 | +15.79% | 11/11 |
| scalar-16-ascii | 418.700 | 352.200 | +15.88% | 11/11 |
| limit reset 1 | 88.317 | 74.267 | +15.91% | 11/11 |
| stackMain0 | 40.133 | 33.684 | +16.07% | 11/11 |
| readerInheritedMethod | 49.834 | 41.783 | +16.15% | 11/11 |
| parameterMap | 43.117 | 36.133 | +16.20% | 11/11 |
| popEmpty | 40.100 | 33.600 | +16.21% | 11/11 |
| virtual host | 122.667 | 102.734 | +16.25% | 11/11 |
| bodyStream | 158.634 | 132.816 | +16.27% | 11/11 |
| computedDirectiveString | 57.284 | 47.950 | +16.29% | 11/11 |
| factoryInheritedReference | 150.584 | 125.967 | +16.35% | 11/11 |
| fixed root | 172.083 | 143.467 | +16.63% | 11/11 |
| limit tie 16 | 3,669.283 | 3,058.000 | +16.66% | 11/11 |
| inheritedEmpty | 39.967 | 33.266 | +16.76% | 11/11 |
| inheritedPopEmpty | 39.950 | 33.233 | +16.81% | 11/11 |
| globalsEmpty | 1,130.183 | 939.634 | +16.86% | 11/11 |
| safeCached | 41.416 | 34.433 | +16.86% | 11/11 |
| stack empty | 38.933 | 32.283 | +17.08% | 11/11 |
| policyNoDirective | 49.066 | 40.667 | +17.12% | 11/11 |
| stackAliasedPushPop | 95.833 | 79.367 | +17.18% | 11/11 |
| limit tie 64 | 14,662.767 | 12,142.467 | +17.19% | 10/11 |
| duplicateServer | 1,420.017 | 1,175.633 | +17.21% | 10/11 |
| rawDirectiveHit | 51.867 | 42.900 | +17.29% | 11/11 |
| alternating hosts | 228.550 | 188.817 | +17.38% | 11/11 |
| languageAbsent | 72.800 | 60.133 | +17.40% | 11/11 |
| responseEmpty | 41.034 | 33.850 | +17.51% | 11/11 |
| mimeEmpty | 55.400 | 45.633 | +17.63% | 11/11 |
| methodCached | 44.617 | 36.666 | +17.82% | 11/11 |
| limit timestamps 16 | 3,447.433 | 2,833.117 | +17.82% | 11/11 |
| statusCustomEmpty | 41.550 | 34.067 | +18.01% | 11/11 |
| rawDirectiveNumeric | 54.750 | 44.883 | +18.02% | 11/11 |
| safePlainCached | 41.867 | 34.316 | +18.03% | 11/11 |
| inputMap | 44.283 | 36.233 | +18.18% | 11/11 |
| routeInherited | 47.467 | 38.833 | +18.19% | 11/11 |
| globalsFactory | 1,502.133 | 1,227.666 | +18.27% | 11/11 |
| inputInitial | 70.417 | 57.500 | +18.34% | 10/11 |
| limit timestamps 64 | 13,107.233 | 10,690.316 | +18.44% | 11/11 |
| readerTypes | 58.383 | 47.516 | +18.61% | 11/11 |
| factoryInherited | 150.316 | 122.250 | +18.67% | 11/11 |
| pushPop | 95.534 | 77.650 | +18.72% | 11/11 |
| relativeSame | 80.517 | 65.400 | +18.77% | 11/11 |
| pushPopDeep | 95.767 | 77.783 | +18.78% | 11/11 |
| limit reset 2 | 107.166 | 86.900 | +18.91% | 11/11 |
| serverOne | 138.783 | 112.517 | +18.93% | 11/11 |
| inheritedClone | 109.634 | 88.883 | +18.93% | 11/11 |
| languagesEmpty | 48.283 | 39.050 | +19.12% | 11/11 |
| pushPopNested | 96.067 | 77.567 | +19.26% | 11/11 |
| limit blocked 2 | 399.300 | 322.217 | +19.30% | 11/11 |
| localeExplicit | 106.866 | 86.134 | +19.40% | 11/11 |
| replyMap | 268.317 | 215.900 | +19.54% | 11/11 |
| localeChildExplicit | 106.733 | 85.833 | +19.58% | 11/11 |
| context | 358.550 | 288.134 | +19.64% | 11/11 |
| readerIntendedAndReal | 152.666 | 122.634 | +19.67% | 11/11 |
| statusAlternating | 104.033 | 83.466 | +19.77% | 11/11 |
| fieldList | 102.750 | 82.400 | +19.81% | 11/11 |
| policySetVary | 1,015.483 | 813.467 | +19.89% | 11/11 |
| emptySessionInitialized | 45.084 | 36.017 | +20.11% | 11/11 |
| localeDefault | 110.750 | 88.234 | +20.33% | 11/11 |
| limit ordinary 16 | 3,111.483 | 2,477.933 | +20.36% | 10/11 |
| limit peek 16 | 3,110.716 | 2,473.683 | +20.48% | 10/11 |
| previousAbsent | 59.116 | 46.834 | +20.78% | 11/11 |
| statusRedirectClass | 43.700 | 34.616 | +20.79% | 11/11 |
| context fragment | 381.200 | 301.800 | +20.83% | 11/11 |
| renderNewInput | 2,341.666 | 1,852.417 | +20.89% | 11/11 |
| duplicateAll | 1,929.967 | 1,523.583 | +21.06% | 10/11 |
| localeChildDefault | 111.067 | 87.667 | +21.07% | 11/11 |
| rawDirectiveFlag | 52.483 | 41.417 | +21.09% | 11/11 |
| suffixNull | 35.767 | 28.217 | +21.11% | 11/11 |
| readerEncodings | 60.350 | 47.567 | +21.18% | 11/11 |
| limit ordinary 64 | 12,323.000 | 9,705.500 | +21.24% | 11/11 |
| limit peek 64 | 12,352.333 | 9,724.884 | +21.27% | 10/11 |
| statusCustomClient | 43.900 | 34.467 | +21.49% | 11/11 |
| stackSparseClone | 114.817 | 90.100 | +21.53% | 11/11 |
| computedDirectiveFlag | 47.717 | 37.367 | +21.69% | 11/11 |
| matchPrefix | 142.117 | 111.217 | +21.74% | 11/11 |
| fieldMissing | 83.233 | 65.134 | +21.75% | 11/11 |
| localeSetPreserved | 48.250 | 37.717 | +21.83% | 11/11 |
| rawDirectiveAbsent | 48.317 | 37.683 | +22.01% | 11/11 |
| responseServer | 43.384 | 33.816 | +22.05% | 11/11 |
| computedDirectiveAbsent | 47.967 | 37.366 | +22.10% | 11/11 |
| statusEarlyHints | 44.084 | 34.317 | +22.16% | 10/11 |
| routeExplicitDefault | 47.767 | 37.166 | +22.19% | 11/11 |
| renderNewList | 2,428.800 | 1,887.117 | +22.30% | 11/11 |
| responseClient | 43.416 | 33.733 | +22.30% | 11/11 |
| statusGetter | 43.733 | 33.967 | +22.33% | 11/11 |
| responseRedirectClass | 43.633 | 33.883 | +22.35% | 11/11 |
| responseInvalid | 43.583 | 33.816 | +22.41% | 11/11 |
| matchGroup | 150.517 | 116.767 | +22.42% | 11/11 |
| limit blocked 4 | 743.684 | 576.583 | +22.47% | 11/11 |
| statusCustomServer | 43.883 | 34.017 | +22.48% | 11/11 |
| statusStreamSuccess | 43.884 | 34.017 | +22.48% | 11/11 |
| responseSuccess | 43.616 | 33.800 | +22.51% | 11/11 |
| sessionAbsent | 44.617 | 34.566 | +22.53% | 11/11 |
| mimeJson | 77.717 | 60.117 | +22.65% | 11/11 |
| statusCustomInvalid | 44.067 | 34.084 | +22.65% | 11/11 |
| scalar-64-latin | 446.883 | 345.284 | +22.74% | 11/11 |
| mimeRegistered | 75.667 | 58.200 | +23.08% | 11/11 |
| globalsBinary | 1,434.050 | 1,102.334 | +23.13% | 11/11 |
| localeChangingExplicit | 184.417 | 141.717 | +23.15% | 11/11 |
| methodDefault | 78.950 | 60.550 | +23.31% | 11/11 |
| factoryOther | 276.800 | 212.200 | +23.34% | 11/11 |
| globalsStore | 1,424.700 | 1,091.984 | +23.35% | 11/11 |
| globalsDerived | 1,427.366 | 1,093.500 | +23.39% | 11/11 |
| referencedSessionFactory | 151.200 | 115.783 | +23.42% | 11/11 |
| createAuth | 3,661.817 | 2,803.600 | +23.44% | 11/11 |
| parameterNull | 53.816 | 41.200 | +23.44% | 11/11 |
| globalsLower | 1,434.150 | 1,096.633 | +23.53% | 11/11 |
| factoryMatch | 278.117 | 212.634 | +23.55% | 11/11 |
| virtual 2 | 232.066 | 177.217 | +23.64% | 11/11 |
| routeFormatCached | 47.550 | 36.267 | +23.73% | 11/11 |
| globalsPost | 1,433.433 | 1,093.184 | +23.74% | 11/11 |
| globalsReference | 1,435.367 | 1,094.533 | +23.75% | 11/11 |
| parameterNullArray | 57.417 | 43.750 | +23.80% | 11/11 |
| override list invalid | 287.083 | 218.433 | +23.91% | 11/11 |
| localeChangingDefault | 189.650 | 143.466 | +24.35% | 11/11 |
| scalar-64-escaped | 576.700 | 436.083 | +24.38% | 11/11 |
| factoryRequest | 150.150 | 113.283 | +24.55% | 11/11 |
| localeNew | 1,137.817 | 855.884 | +24.78% | 11/11 |
| inheritedBagGet | 56.167 | 42.217 | +24.84% | 11/11 |
| requestEmpty | 1,047.167 | 785.783 | +24.96% | 10/11 |
| methodMixed | 93.200 | 69.850 | +25.05% | 11/11 |
| bodyHandle | 70.650 | 52.917 | +25.10% | 11/11 |
| inputMissingArray | 58.633 | 43.900 | +25.13% | 11/11 |
| localeSetExplicit | 92.983 | 69.616 | +25.13% | 11/11 |
| fileEmpty | 109.883 | 82.217 | +25.18% | 10/11 |
| inheritedSessionPresent | 47.434 | 35.417 | +25.33% | 11/11 |
| createPort | 3,347.983 | 2,498.750 | +25.37% | 11/11 |
| localeSetDefault | 94.350 | 70.316 | +25.47% | 11/11 |
| header combine | 184.600 | 137.217 | +25.67% | 11/11 |
| safeNewPlain | 1,199.583 | 891.117 | +25.71% | 11/11 |
| createAbsolute | 3,278.050 | 2,429.917 | +25.87% | 11/11 |
| float-toArray | 604.683 | 447.250 | +26.04% | 11/11 |
| methodReset | 149.800 | 110.767 | +26.06% | 11/11 |
| localeNewExplicit | 1,242.217 | 918.033 | +26.10% | 11/11 |
| renderLarge | 846.533 | 625.283 | +26.14% | 11/11 |
| serverValue | 54.250 | 40.034 | +26.21% | 11/11 |
| createFragment | 3,278.616 | 2,417.966 | +26.25% | 11/11 |
| fixed fragment | 341.416 | 251.450 | +26.35% | 11/11 |
| renderNewEmpty | 2,100.583 | 1,546.517 | +26.38% | 11/11 |
| parameterReference | 55.083 | 40.550 | +26.38% | 11/11 |
| createQuery | 3,279.300 | 2,410.900 | +26.48% | 11/11 |
| createGetMerge | 3,125.017 | 2,297.167 | +26.49% | 10/11 |
| inheritedBagAll | 55.500 | 40.750 | +26.58% | 11/11 |
| stackSparseMain | 51.783 | 38.016 | +26.59% | 11/11 |
| routeFormatNew | 1,111.650 | 815.917 | +26.60% | 11/11 |
| preferredInherited | 52.200 | 38.300 | +26.63% | 11/11 |
| stackMain1 | 51.600 | 37.800 | +26.74% | 11/11 |
| preferredRoute | 52.366 | 38.350 | +26.77% | 11/11 |
| responseHeadersNew | 1,140.400 | 835.134 | +26.77% | 11/11 |
| stackMain32 | 51.317 | 37.484 | +26.96% | 11/11 |
| stack main | 53.484 | 38.933 | +27.21% | 11/11 |
| sessionLazy | 47.583 | 34.616 | +27.25% | 11/11 |
| preferredAccept | 52.733 | 38.350 | +27.28% | 11/11 |
| factoryAlternating | 360.350 | 261.916 | +27.32% | 11/11 |
| sessionPresent | 47.550 | 34.516 | +27.41% | 11/11 |
| stackMain2 | 51.933 | 37.650 | +27.50% | 11/11 |
| baseScript | 132.834 | 95.984 | +27.74% | 11/11 |
| networkTrusted | 101.934 | 73.650 | +27.75% | 11/11 |
| stackSparseCurrent | 50.633 | 36.583 | +27.75% | 11/11 |
| parameterArray | 56.300 | 40.667 | +27.77% | 11/11 |
| stackAliasedArray | 52.567 | 37.933 | +27.84% | 11/11 |
| inheritedMain | 51.433 | 37.100 | +27.87% | 11/11 |
| createPortRoot | 3,099.750 | 2,234.016 | +27.93% | 11/11 |
| basePlain | 127.750 | 92.017 | +27.97% | 11/11 |
| createEncoded | 2,955.467 | 2,125.884 | +28.07% | 11/11 |
| inputArray | 56.200 | 40.417 | +28.08% | 11/11 |
| parameterValue | 57.050 | 40.966 | +28.19% | 10/11 |
| localeTwoRequests | 269.916 | 193.550 | +28.29% | 11/11 |
| duplicateFile | 1,817.167 | 1,297.767 | +28.58% | 11/11 |
| createIpv6 | 2,994.200 | 2,137.333 | +28.62% | 11/11 |
| alternating paths | 267.783 | 190.850 | +28.73% | 11/11 |
| float-getPayload | 641.717 | 457.100 | +28.77% | 11/11 |
| preferredFreshRoute | 1,154.983 | 822.133 | +28.82% | 11/11 |
| stackSparseParent | 55.166 | 39.250 | +28.85% | 11/11 |
| virtual 4 | 451.366 | 320.417 | +29.01% | 11/11 |
| inheritedSubrequest | 164.950 | 116.817 | +29.18% | 11/11 |
| createNetwork | 2,930.784 | 2,072.966 | +29.27% | 11/11 |
| stackCurrent1 | 53.567 | 37.883 | +29.28% | 11/11 |
| policyRevalidate | 67.767 | 47.917 | +29.29% | 11/11 |
| stackParent32 | 53.400 | 37.733 | +29.34% | 11/11 |
| stackParent1 | 50.400 | 35.600 | +29.37% | 11/11 |
| object-16-escaped | 267.767 | 189.134 | +29.37% | 11/11 |
| createGetParams | 2,781.517 | 1,964.567 | +29.37% | 11/11 |
| etagsEmpty | 158.834 | 112.133 | +29.40% | 11/11 |
| limit blocked 16 | 2,803.050 | 1,977.950 | +29.44% | 11/11 |
| inheritedCurrent | 54.467 | 38.434 | +29.44% | 11/11 |
| stackCurrent32 | 53.900 | 38.033 | +29.44% | 11/11 |
| bodyBinary | 57.566 | 40.600 | +29.47% | 11/11 |
| scalar-64-ascii | 485.300 | 341.700 | +29.59% | 11/11 |
| stackRequestSubclass | 54.667 | 38.466 | +29.63% | 11/11 |
| createPatch | 2,655.283 | 1,862.966 | +29.84% | 11/11 |
| responseHeadersCase | 344.484 | 241.583 | +29.87% | 11/11 |
| factoryStack | 216.566 | 151.833 | +29.89% | 11/11 |
| bodyString | 57.633 | 40.384 | +29.93% | 11/11 |
| stackCurrent2 | 53.984 | 37.750 | +30.07% | 11/11 |
| stackParent2 | 54.267 | 37.933 | +30.10% | 11/11 |
| object-64-mixed | 271.266 | 189.433 | +30.17% | 11/11 |
| bodyZero | 57.700 | 40.250 | +30.24% | 11/11 |
| bodyEmpty | 57.584 | 40.150 | +30.28% | 11/11 |
| createPost | 3,003.650 | 2,093.383 | +30.31% | 11/11 |
| factoryNested | 215.333 | 149.884 | +30.39% | 11/11 |
| createRoot | 2,636.900 | 1,835.283 | +30.40% | 11/11 |
| previousOther | 175.000 | 121.800 | +30.40% | 11/11 |
| virtual path | 140.033 | 97.316 | +30.50% | 11/11 |
| stackAliasedEntry | 56.533 | 39.217 | +30.63% | 11/11 |
| responseSharedAge | 113.500 | 78.650 | +30.70% | 11/11 |
| etagsPresent | 268.417 | 185.984 | +30.71% | 11/11 |
| previousNullCookie | 177.016 | 122.284 | +30.92% | 11/11 |
| inheritedSessionDeferred | 59.017 | 40.717 | +31.01% | 11/11 |
| previousMatch | 177.100 | 122.133 | +31.04% | 11/11 |
| limit blocked 64 | 11,048.683 | 7,595.650 | +31.25% | 11/11 |
| inheritedParent | 54.350 | 37.333 | +31.31% | 11/11 |
| responseNewStatus | 321.700 | 220.466 | +31.47% | 11/11 |
| virtual 32 attributes | 2,492.367 | 1,698.067 | +31.87% | 11/11 |
| stackParent0 | 49.283 | 33.533 | +31.96% | 11/11 |
| fieldLong | 403.416 | 274.400 | +31.98% | 11/11 |
| stackCurrent0 | 49.117 | 33.383 | +32.03% | 11/11 |
| stackLifecycle | 275.234 | 187.017 | +32.05% | 11/11 |
| inheritedSessionGet | 55.734 | 37.834 | +32.12% | 11/11 |
| fieldLower | 101.867 | 69.117 | +32.15% | 11/11 |
| xmlHttpEmpty | 136.600 | 92.450 | +32.32% | 11/11 |
| globalsFiles | 2,163.050 | 1,458.250 | +32.58% | 11/11 |
| limit reset 4 | 158.433 | 106.200 | +32.97% | 11/11 |
| bodyNewRequest | 1,757.783 | 1,177.300 | +33.02% | 11/11 |
| formatReset | 63.100 | 42.133 | +33.23% | 11/11 |
| headerOne | 172.016 | 114.800 | +33.26% | 11/11 |
| responseHeadersSend | 370.017 | 246.867 | +33.28% | 11/11 |
| scalar-256-mixed | 592.834 | 395.216 | +33.33% | 11/11 |
| virtual 8 | 886.466 | 590.384 | +33.40% | 11/11 |
| newPlainPath | 1,920.783 | 1,277.800 | +33.48% | 11/11 |
| sessionDeferred | 55.583 | 36.967 | +33.49% | 11/11 |
| formatResetChild | 63.383 | 42.133 | +33.53% | 11/11 |
| policyImmutable | 70.716 | 47.000 | +33.54% | 11/11 |
| fieldNumeric | 101.200 | 67.150 | +33.65% | 11/11 |
| sessionGet | 55.933 | 37.067 | +33.73% | 11/11 |
| xmlHttpHeader | 142.583 | 94.383 | +33.80% | 11/11 |
| scalar-256-latin | 568.450 | 376.234 | +33.81% | 11/11 |
| fieldContains | 115.967 | 76.517 | +34.02% | 11/11 |
| routeReset | 101.283 | 66.733 | +34.11% | 11/11 |
| responseMutable | 66.434 | 43.684 | +34.24% | 11/11 |
| matchEarly | 135.350 | 88.984 | +34.26% | 11/11 |
| previousNoCookie | 82.850 | 54.333 | +34.42% | 11/11 |
| matchMiss | 136.383 | 89.350 | +34.49% | 11/11 |
| methodIdempotent | 60.267 | 39.467 | +34.51% | 11/11 |
| referencedSessionGet | 56.383 | 36.900 | +34.55% | 11/11 |
| jsonImmutable | 71.983 | 47.100 | +34.57% | 11/11 |
| override list last invalid | 336.850 | 220.183 | +34.63% | 11/11 |
| methodFirstPredicate | 167.950 | 109.700 | +34.68% | 11/11 |
| stackCreate | 211.700 | 138.233 | +34.70% | 11/11 |
| methodCacheable | 60.316 | 39.383 | +34.71% | 11/11 |
| bodyStreamJson | 310.683 | 202.817 | +34.72% | 10/11 |
| renderHeader | 349.650 | 227.783 | +34.85% | 11/11 |
| policyGetDate | 1,391.900 | 905.767 | +34.93% | 11/11 |
| readerInheritedCacheable | 61.434 | 39.850 | +35.13% | 11/11 |
| factoryDeferred | 83.200 | 53.850 | +35.28% | 11/11 |
| namedSessionInitialized | 61.867 | 39.966 | +35.40% | 11/11 |
| fieldEmpty | 109.883 | 70.900 | +35.48% | 11/11 |
| methodSafe | 60.250 | 38.834 | +35.55% | 11/11 |
| queryEmpty | 97.283 | 62.600 | +35.65% | 11/11 |
| object-16-mixed | 243.900 | 156.750 | +35.73% | 11/11 |
| virtual 16 | 1,808.767 | 1,160.633 | +35.83% | 11/11 |
| policyLastModified | 1,395.167 | 895.050 | +35.85% | 11/11 |
| fieldStrict | 115.084 | 73.800 | +35.87% | 11/11 |
| suffixOther | 56.950 | 36.500 | +35.91% | 11/11 |
| object-16-latin | 240.550 | 153.983 | +35.99% | 11/11 |
| fieldNull | 110.250 | 70.484 | +36.07% | 11/11 |
| fieldAbsent | 93.717 | 59.833 | +36.16% | 11/11 |
| sessionInitialized | 57.617 | 36.734 | +36.24% | 11/11 |
| referencedSessionPresent | 57.750 | 36.750 | +36.36% | 11/11 |
| path | 143.267 | 90.634 | +36.74% | 11/11 |
| serverEmpty | 77.167 | 48.800 | +36.76% | 11/11 |
| virtual 24 | 2,714.900 | 1,716.833 | +36.76% | 11/11 |
| virtual 32 | 3,670.016 | 2,314.450 | +36.94% | 11/11 |
| limit reset 16 | 385.433 | 242.783 | +37.01% | 11/11 |
| fieldGet | 114.217 | 71.817 | +37.12% | 11/11 |
| fieldBinary | 109.150 | 68.566 | +37.18% | 11/11 |
| methodUncacheable | 60.266 | 37.800 | +37.28% | 11/11 |
| target empty | 152.283 | 95.300 | +37.42% | 11/11 |
| matchRoute | 145.767 | 90.983 | +37.58% | 11/11 |
| routeFormatAbsent | 80.184 | 50.017 | +37.62% | 11/11 |
| uriCheck_many | 5,846.450 | 3,641.984 | +37.71% | 11/11 |
| replyList | 130.550 | 81.316 | +37.71% | 11/11 |
| virtual 48 | 5,453.500 | 3,395.517 | +37.74% | 11/11 |
| bodyStreamPayload | 415.467 | 258.633 | +37.75% | 11/11 |
| virtual 64 | 7,615.800 | 4,731.184 | +37.88% | 11/11 |
| policyNoVary | 138.700 | 86.083 | +37.94% | 11/11 |
| fieldPresent | 104.433 | 64.600 | +38.14% | 11/11 |
| methodReal | 84.767 | 52.383 | +38.20% | 11/11 |
| object-16-ascii | 247.733 | 152.766 | +38.33% | 11/11 |
| methodUnsafe | 61.683 | 37.900 | +38.56% | 11/11 |
| bodyNoPayload | 176.233 | 108.167 | +38.62% | 11/11 |
| one attribute | 148.034 | 90.850 | +38.63% | 11/11 |
| renderNewBody | 3,497.267 | 2,142.517 | +38.74% | 11/11 |
| header render quoted | 332.366 | 203.233 | +38.85% | 11/11 |
| bodyNested | 539.267 | 329.500 | +38.90% | 11/11 |
| responseMaxAge | 140.717 | 85.933 | +38.93% | 11/11 |
| methodNonIdempotent | 61.883 | 37.717 | +39.05% | 11/11 |
| statusUnknown | 102.200 | 62.100 | +39.24% | 11/11 |
| readerInheritedIdempotent | 66.400 | 40.266 | +39.36% | 11/11 |
| bodyCollectionPayload | 25,895.416 | 15,684.067 | +39.43% | 11/11 |
| bodyCollection | 25,757.133 | 15,568.734 | +39.56% | 11/11 |
| fieldDefault | 105.450 | 63.633 | +39.66% | 11/11 |
| object-64-escaped | 404.767 | 243.834 | +39.76% | 11/11 |
| bodyArray | 231.616 | 138.967 | +40.00% | 11/11 |
| networkMissingProtocol | 134.700 | 80.634 | +40.14% | 11/11 |
| methodExact | 71.167 | 42.334 | +40.51% | 11/11 |
| bodyNestedPayload | 645.500 | 382.766 | +40.70% | 11/11 |
| limit reset 64 | 1,297.866 | 766.950 | +40.91% | 11/11 |
| statusNamed | 104.700 | 61.750 | +41.02% | 11/11 |
| responseNoRevalidation | 89.766 | 52.450 | +41.57% | 11/11 |
| serverBasic | 727.100 | 424.833 | +41.57% | 11/11 |
| matchNumeric | 143.850 | 84.000 | +41.61% | 11/11 |
| scalar-256-escaped | 1,072.184 | 621.567 | +42.03% | 11/11 |
| uriCheck_last | 3,235.350 | 1,873.950 | +42.08% | 11/11 |
| statusBinary | 100.967 | 58.400 | +42.16% | 11/11 |
| bodyPayload | 339.467 | 196.284 | +42.18% | 11/11 |
| stackAlternating | 161.716 | 93.350 | +42.28% | 11/11 |
| responseProxyRevalidate | 93.450 | 53.867 | +42.36% | 11/11 |
| uriCheck_middle | 3,231.167 | 1,859.433 | +42.45% | 11/11 |
| jsonProxyRevalidate | 94.050 | 54.066 | +42.51% | 11/11 |
| networkProtocol | 150.866 | 86.633 | +42.58% | 11/11 |
| networkLocal | 126.417 | 72.500 | +42.65% | 11/11 |
| routeEmptyDefault | 79.117 | 45.334 | +42.70% | 11/11 |
| routeFormatNull | 77.933 | 44.600 | +42.77% | 11/11 |
| networkMissingIp | 152.700 | 86.617 | +43.28% | 11/11 |
| requestServer | 2,061.250 | 1,167.300 | +43.37% | 11/11 |
| readerPredicates | 182.983 | 103.516 | +43.43% | 11/11 |
| uriCheck_encoded | 3,166.184 | 1,773.634 | +43.98% | 11/11 |
| responseCustom | 96.183 | 53.100 | +44.79% | 11/11 |
| statusEmpty | 96.200 | 52.934 | +44.98% | 11/11 |
| methodFold | 80.950 | 44.366 | +45.19% | 11/11 |
| policySetNotModified | 1,741.084 | 952.867 | +45.27% | 11/11 |
| readerInheritedExact | 81.467 | 44.484 | +45.40% | 11/11 |
| policyHasVary | 174.016 | 94.983 | +45.42% | 11/11 |
| check | 3,651.450 | 1,992.650 | +45.43% | 11/11 |
| noCachePragma | 159.434 | 86.883 | +45.51% | 11/11 |
| uriNewSigner | 3,046.384 | 1,649.667 | +45.85% | 11/11 |
| policyEtag | 173.100 | 93.500 | +45.98% | 11/11 |
| uriCheck_first | 2,970.300 | 1,603.050 | +46.03% | 11/11 |
| policyVary | 371.334 | 200.167 | +46.10% | 11/11 |
| matchAlternate | 288.217 | 154.700 | +46.33% | 11/11 |
| object-64-latin | 276.867 | 147.750 | +46.63% | 11/11 |
| networkHttps | 185.850 | 98.766 | +46.86% | 11/11 |
| methodForbidden | 278.800 | 147.234 | +47.19% | 11/11 |
| long-toArray | 1,177.283 | 620.734 | +47.27% | 11/11 |
| methodBinary | 80.783 | 42.583 | +47.29% | 11/11 |
| newProxyScheme | 1,962.583 | 1,034.150 | +47.31% | 11/11 |
| networkOff | 167.167 | 87.233 | +47.82% | 11/11 |
| suffixAbsent | 75.417 | 39.266 | +47.93% | 11/11 |
| long-getPayload | 1,213.683 | 631.317 | +47.98% | 11/11 |
| networkSecure | 166.983 | 86.600 | +48.14% | 11/11 |
| networkClients | 192.700 | 99.700 | +48.26% | 11/11 |
| newScheme | 2,624.950 | 1,355.583 | +48.36% | 11/11 |
| uriExactDeadline | 2,872.200 | 1,482.816 | +48.37% | 11/11 |
| readerNamedPredicate | 83.833 | 43.266 | +48.39% | 11/11 |
| methodOverride | 349.933 | 179.450 | +48.72% | 11/11 |
| sessionAlternating | 115.467 | 59.117 | +48.80% | 11/11 |
| suffixJson | 104.150 | 53.300 | +48.82% | 11/11 |
| policySessionCookie | 925.900 | 472.166 | +49.00% | 11/11 |
| replyContains | 148.717 | 75.733 | +49.08% | 11/11 |
| responseStatus | 103.234 | 52.534 | +49.11% | 11/11 |
| renderListCookie | 783.616 | 398.716 | +49.12% | 11/11 |
| methodDifferent | 76.800 | 38.783 | +49.50% | 11/11 |
| responseHeadersEtag | 1,232.116 | 618.600 | +49.79% | 11/11 |
| methodPost | 252.967 | 126.933 | +49.82% | 11/11 |
| inputNull | 83.233 | 41.400 | +50.26% | 11/11 |
| responseHeadersDate | 892.950 | 443.517 | +50.33% | 11/11 |
| map 1 | 124.600 | 61.483 | +50.66% | 11/11 |
| methodDispatch | 621.750 | 306.583 | +50.69% | 11/11 |
| newPlainUri | 4,435.167 | 2,175.717 | +50.94% | 11/11 |
| scalar-256-ascii | 729.233 | 357.050 | +51.04% | 11/11 |
| responseNewFields | 1,638.750 | 802.233 | +51.05% | 11/11 |
| networkHttp | 187.550 | 91.500 | +51.21% | 11/11 |
| newScriptBase | 3,443.250 | 1,678.633 | +51.25% | 11/11 |
| inputDefault | 89.066 | 43.367 | +51.31% | 11/11 |
| renderHeaders | 750.250 | 365.067 | +51.34% | 11/11 |
| object-256-mixed | 420.917 | 203.916 | +51.55% | 11/11 |
| matchLate | 234.083 | 112.617 | +51.89% | 11/11 |
| createMany | 8,470.534 | 4,073.167 | +51.91% | 11/11 |
| replyGet | 149.767 | 71.800 | +52.06% | 11/11 |
| scalar-1024-latin | 1,063.400 | 507.567 | +52.27% | 11/11 |
| matchSequence | 731.467 | 348.900 | +52.30% | 11/11 |
| matchPair | 237.467 | 113.250 | +52.31% | 11/11 |
| object-256-escaped | 904.500 | 428.716 | +52.60% | 11/11 |
| statusWriteChild | 90.134 | 42.533 | +52.81% | 11/11 |
| responseHeadersExplicit | 2,164.817 | 1,020.134 | +52.88% | 11/11 |
| sessionAlternatingPresence | 122.417 | 57.584 | +52.96% | 11/11 |
| replyAlternate | 312.234 | 146.583 | +53.05% | 11/11 |
| inputLeadingZero | 89.583 | 42.033 | +53.08% | 11/11 |
| noCacheEmpty | 150.883 | 70.616 | +53.20% | 11/11 |
| inputNumeric | 89.067 | 41.650 | +53.24% | 11/11 |
| statusWriteRedirect | 90.550 | 42.333 | +53.25% | 11/11 |
| policyNewConditional | 3,538.467 | 1,649.850 | +53.37% | 11/11 |
| statusWriteJson | 90.200 | 42.017 | +53.42% | 11/11 |
| object-256-latin | 404.000 | 187.417 | +53.61% | 11/11 |
| policyAge | 185.050 | 85.583 | +53.75% | 11/11 |
| inputValue | 88.634 | 40.934 | +53.82% | 11/11 |
| replyDefault | 139.534 | 64.434 | +53.82% | 11/11 |
| statusWrite | 90.017 | 41.366 | +54.05% | 11/11 |
| matchMixed | 329.950 | 151.350 | +54.13% | 11/11 |
| statusWriteStream | 89.983 | 41.267 | +54.14% | 11/11 |
| inputBinary | 87.366 | 39.984 | +54.23% | 11/11 |
| preferredNewAccept | 1,837.166 | 840.484 | +54.25% | 11/11 |
| object-64-ascii | 314.016 | 143.350 | +54.35% | 11/11 |
| uriSign_many | 6,608.616 | 2,999.733 | +54.61% | 11/11 |
| policySetMaxAge | 1,755.916 | 796.833 | +54.62% | 11/11 |
| responseHeadersFields | 1,312.616 | 594.150 | +54.74% | 11/11 |
| renderNewRepeated | 1,021.050 | 458.216 | +55.12% | 11/11 |
| scalar-1024-mixed | 1,175.400 | 527.483 | +55.12% | 11/11 |
| policyRemoveImmutable | 1,601.367 | 713.633 | +55.44% | 11/11 |
| proxyClients | 786.633 | 349.616 | +55.56% | 11/11 |
| scalar-1024-escaped | 3,105.534 | 1,376.200 | +55.69% | 11/11 |
| newScriptPath | 3,342.483 | 1,480.467 | +55.71% | 11/11 |
| matchMalformed | 881.816 | 388.567 | +55.94% | 11/11 |
| networkClient | 190.717 | 83.934 | +55.99% | 11/11 |
| preferredEmptyDefault | 127.133 | 55.283 | +56.52% | 11/11 |
| inputCast | 126.100 | 54.833 | +56.52% | 11/11 |
| serverHeaders | 503.200 | 218.500 | +56.58% | 10/11 |
| expression context | 909.034 | 393.450 | +56.72% | 11/11 |
| proxyClient | 815.767 | 352.850 | +56.75% | 11/11 |
| languageNewEmpty | 2,007.033 | 865.850 | +56.86% | 11/11 |
| policySetPublic | 1,745.633 | 747.450 | +57.18% | 11/11 |
| responseHeadersRender | 1,037.400 | 443.350 | +57.26% | 11/11 |
| sessionMain | 116.917 | 49.883 | +57.33% | 11/11 |
| sessionNested | 117.334 | 50.050 | +57.34% | 11/11 |
| sessionDeep | 117.650 | 49.933 | +57.56% | 11/11 |
| headerInitial | 585.417 | 246.200 | +57.94% | 11/11 |
| matchPlain | 879.984 | 368.866 | +58.08% | 11/11 |
| formatContentProblem | 607.883 | 254.767 | +58.09% | 11/11 |
| renderRepeated | 746.234 | 312.150 | +58.17% | 11/11 |
| globalsHeaders | 6,703.516 | 2,802.933 | +58.19% | 11/11 |
| matchExpressions | 1,775.350 | 741.734 | +58.22% | 11/11 |
| object-1024-escaped | 2,951.566 | 1,230.517 | +58.31% | 11/11 |
| policyConditionalHit | 2,317.984 | 953.916 | +58.85% | 11/11 |
| matchBinary | 889.817 | 366.033 | +58.86% | 11/11 |
| matchEncoded | 891.733 | 366.300 | +58.92% | 11/11 |
| serverMany | 2,166.917 | 882.167 | +59.29% | 10/11 |
| statusChanging | 172.967 | 70.233 | +59.39% | 11/11 |
| statusWriteAlternating | 487.033 | 197.683 | +59.41% | 11/11 |
| formatContentMissing | 583.233 | 234.016 | +59.88% | 11/11 |
| preferredMissing | 125.666 | 50.333 | +59.95% | 11/11 |
| policyValidator | 189.266 | 75.717 | +59.99% | 11/11 |
| suffixParams | 136.316 | 54.267 | +60.19% | 11/11 |
| proxyScheme | 782.734 | 311.300 | +60.23% | 11/11 |
| replyPresent | 164.684 | 65.450 | +60.26% | 11/11 |
| object-8192-escaped | 21,954.584 | 8,693.733 | +60.40% | 11/11 |
| object-3968-escaped | 10,767.383 | 4,254.283 | +60.49% | 11/11 |
| scalar-3968-escaped | 10,820.600 | 4,267.850 | +60.56% | 11/11 |
| rotated | 5,653.533 | 2,227.400 | +60.60% | 11/11 |
| newScriptUri | 6,126.617 | 2,403.617 | +60.77% | 11/11 |
| proxyHost | 999.083 | 391.350 | +60.83% | 11/11 |
| proxySecure | 757.450 | 295.400 | +61.00% | 11/11 |
| scalar-8192-escaped | 21,914.600 | 8,506.933 | +61.18% | 11/11 |
| responseCookieHeaders | 1,822.450 | 707.100 | +61.20% | 11/11 |
| newProxyClient | 2,905.566 | 1,121.650 | +61.40% | 11/11 |
| statusRedirectOther | 186.883 | 72.133 | +61.40% | 11/11 |
| replyMissing | 159.900 | 61.667 | +61.43% | 11/11 |
| policyDefaultHtml | 3,641.550 | 1,402.417 | +61.49% | 11/11 |
| target varying age | 3,765.584 | 1,443.633 | +61.66% | 11/11 |
| policyDefaultJson | 4,142.034 | 1,580.600 | +61.84% | 11/11 |
| responseNewJson | 3,359.750 | 1,278.250 | +61.95% | 11/11 |
| object-1024-latin | 915.984 | 344.517 | +62.39% | 11/11 |
| renderNestedCookie | 772.733 | 289.500 | +62.54% | 11/11 |
| formatNull | 427.150 | 159.734 | +62.60% | 11/11 |
| formatExchange | 997.500 | 369.267 | +62.98% | 11/11 |
| statusRedirectTarget | 178.917 | 66.100 | +63.06% | 11/11 |
| responseLocation | 180.084 | 66.084 | +63.30% | 11/11 |
| policyNewPrivate | 3,597.584 | 1,319.367 | +63.33% | 11/11 |
| policyConditionalMiss | 911.566 | 333.633 | +63.40% | 11/11 |
| object-1024-mixed | 1,004.450 | 367.050 | +63.46% | 11/11 |
| inputString | 113.366 | 41.417 | +63.47% | 11/11 |
| override list default | 90.400 | 32.950 | +63.55% | 11/11 |
| override list empty | 90.233 | 32.883 | +63.56% | 11/11 |
| proxyPort | 831.600 | 302.833 | +63.58% | 11/11 |
| uriSign_middle | 2,989.050 | 1,081.617 | +63.81% | 11/11 |
| renderBinary | 486.983 | 175.767 | +63.91% | 11/11 |
| formatJsonApi | 477.517 | 172.316 | +63.91% | 11/11 |
| renderEmpty | 480.216 | 172.783 | +64.02% | 11/11 |
| override list sparse | 141.117 | 50.300 | +64.36% | 11/11 |
| uriForScript | 1,376.466 | 490.516 | +64.36% | 11/11 |
| host | 544.783 | 193.366 | +64.51% | 11/11 |
| uriSign_last | 3,051.333 | 1,074.284 | +64.79% | 11/11 |
| formatJson | 490.050 | 171.150 | +65.07% | 11/11 |
| formatLastAlias | 489.566 | 170.283 | +65.22% | 11/11 |
| responseNewRender | 2,749.233 | 955.917 | +65.23% | 11/11 |
| uriSign_encoded | 2,887.250 | 1,001.167 | +65.32% | 11/11 |
| map 2 | 248.516 | 85.983 | +65.40% | 11/11 |
| wrong version | 5,498.166 | 1,880.700 | +65.79% | 11/11 |
| target set | 3,541.767 | 1,204.317 | +66.00% | 11/11 |
| scalar-3968-latin | 3,003.384 | 1,017.767 | +66.11% | 11/11 |
| object-3968-latin | 2,947.467 | 996.600 | +66.19% | 11/11 |
| policyPublic | 269.000 | 90.767 | +66.26% | 11/11 |
| preferredFreshAccept | 3,943.417 | 1,322.700 | +66.46% | 11/11 |
| safeNew | 5,728.167 | 1,892.966 | +66.95% | 11/11 |
| object-8192-latin | 5,714.067 | 1,885.900 | +67.00% | 11/11 |
| policyExpired | 306.717 | 100.917 | +67.10% | 11/11 |
| policyTtl | 305.733 | 100.000 | +67.29% | 11/11 |
| responsePrepareJson | 4,807.083 | 1,561.150 | +67.52% | 11/11 |
| sign | 3,300.900 | 1,069.334 | +67.60% | 11/11 |
| uriPlain | 1,845.367 | 595.450 | +67.73% | 11/11 |
| formatContentJson | 864.167 | 278.616 | +67.76% | 11/11 |
| sibling | 1,993.716 | 642.134 | +67.79% | 11/11 |
| target pair | 15,065.250 | 4,835.233 | +67.90% | 11/11 |
| uriSign_first | 2,568.683 | 823.366 | +67.95% | 11/11 |
| target remove | 7,532.417 | 2,394.850 | +68.21% | 11/11 |
| formatUnknown | 528.283 | 162.517 | +69.24% | 11/11 |
| networkCustomPort | 346.750 | 106.600 | +69.26% | 11/11 |
| headerMany | 4,191.684 | 1,286.567 | +69.31% | 11/11 |
| object-3968-mixed | 3,299.783 | 1,007.650 | +69.46% | 11/11 |
| uriLegacyRotation | 4,198.967 | 1,279.466 | +69.53% | 11/11 |
| scalar-8192-latin | 5,735.800 | 1,745.233 | +69.57% | 11/11 |
| networkMissingPort | 306.034 | 93.000 | +69.61% | 11/11 |
| responseNoAge | 259.300 | 78.650 | +69.67% | 11/11 |
| newProxyOrigin | 5,849.634 | 1,766.817 | +69.80% | 11/11 |
| policyFresh | 319.183 | 96.183 | +69.87% | 11/11 |
| relative | 446.050 | 133.767 | +70.01% | 11/11 |
| scalar-3968-mixed | 3,443.367 | 1,032.600 | +70.01% | 11/11 |
| networkIpv6 | 358.283 | 107.183 | +70.08% | 11/11 |
| object-256-ascii | 561.767 | 167.883 | +70.12% | 11/11 |
| responseCookie | 465.233 | 138.367 | +70.26% | 11/11 |
| newProxyHeader | 6,970.800 | 2,072.217 | +70.27% | 11/11 |
| responsePrepare | 4,156.317 | 1,234.467 | +70.30% | 11/11 |
| uriScript | 2,533.366 | 749.400 | +70.42% | 11/11 |
| object-8192-mixed | 6,541.783 | 1,917.633 | +70.69% | 11/11 |
| uriInvalidSignature | 4,093.517 | 1,198.750 | +70.72% | 11/11 |
| formatSubtype | 638.883 | 186.283 | +70.84% | 11/11 |
| fallback-getPayload | 2,073.400 | 602.467 | +70.94% | 11/11 |
| fallback-toArray | 2,037.200 | 591.133 | +70.98% | 11/11 |
| policyNewShared | 3,534.233 | 1,020.517 | +71.12% | 11/11 |
| proxyHttpHost | 2,698.317 | 779.100 | +71.13% | 11/11 |
| override list one | 118.617 | 34.117 | +71.24% | 11/11 |
| relativeParent | 370.567 | 106.284 | +71.32% | 11/11 |
| proxyTrusted | 364.550 | 104.000 | +71.47% | 11/11 |
| formatBinary | 641.383 | 182.533 | +71.54% | 11/11 |
| policyNoTtl | 281.250 | 79.684 | +71.67% | 11/11 |
| formatUnknownSuffix | 666.500 | 188.283 | +71.75% | 11/11 |
| renderEmptyCookie | 707.534 | 196.667 | +72.20% | 11/11 |
| relativeOutside | 380.883 | 104.033 | +72.69% | 11/11 |
| policyNewJson | 7,294.766 | 1,981.000 | +72.84% | 11/11 |
| uriPort | 2,875.583 | 774.750 | +73.06% | 11/11 |
| scalar-8192-mixed | 6,581.050 | 1,760.650 | +73.25% | 11/11 |
| map 4 | 478.400 | 127.983 | +73.25% | 11/11 |
| networkServerPort | 377.200 | 99.900 | +73.52% | 11/11 |
| policySetPrivate | 2,849.516 | 749.733 | +73.69% | 11/11 |
| uriEscaped | 3,324.467 | 873.500 | +73.73% | 11/11 |
| formatExact | 746.400 | 195.266 | +73.84% | 11/11 |
| responseCookieRender | 1,959.834 | 511.217 | +73.92% | 11/11 |
| uriForPath | 1,724.183 | 449.450 | +73.93% | 11/11 |
| policyNoFresh | 302.883 | 78.784 | +73.99% | 11/11 |
| networkIpv6Host | 1,010.650 | 261.483 | +74.13% | 11/11 |
| formatCanonical | 764.766 | 197.766 | +74.14% | 11/11 |
| policySetSharedMaxAge | 3,097.367 | 797.250 | +74.26% | 11/11 |
| relativeColon | 424.266 | 108.967 | +74.32% | 11/11 |
| networkSpoof | 1,581.133 | 403.466 | +74.48% | 11/11 |
| renderScalarCookies | 812.000 | 203.883 | +74.89% | 11/11 |
| formatSuffix | 825.284 | 206.000 | +75.04% | 11/11 |
| scalar-1024-ascii | 1,733.516 | 423.900 | +75.55% | 11/11 |
| override list reference | 157.266 | 37.500 | +76.16% | 11/11 |
| policyNoValidator | 332.567 | 78.483 | +76.40% | 11/11 |
| networkPort | 509.017 | 120.000 | +76.43% | 11/11 |
| fragment | 2,055.084 | 484.417 | +76.43% | 11/11 |
| renderBody | 1,183.017 | 270.183 | +77.16% | 11/11 |
| languageNewIana | 5,500.684 | 1,232.784 | +77.59% | 11/11 |
| proxyForwarded | 3,685.966 | 824.884 | +77.62% | 11/11 |
| renderMixedCookies | 1,043.700 | 232.617 | +77.71% | 11/11 |
| newUntrusted | 3,681.167 | 820.267 | +77.72% | 11/11 |
| override list three | 169.116 | 37.450 | +77.86% | 11/11 |
| proxyOrigin | 3,528.400 | 779.084 | +77.92% | 11/11 |
| map 8 | 937.934 | 202.583 | +78.40% | 11/11 |
| networkCustomHost | 1,032.150 | 222.550 | +78.44% | 11/11 |
| responseRender | 1,176.134 | 252.983 | +78.49% | 11/11 |
| responseRenderJson | 1,175.116 | 251.983 | +78.56% | 11/11 |
| preferredUnknown | 671.950 | 142.350 | +78.82% | 11/11 |
| override list binary | 187.783 | 39.666 | +78.88% | 11/11 |
| target quoted | 2,160.767 | 455.100 | +78.94% | 11/11 |
| renderNewSorted | 9,830.867 | 2,053.883 | +79.11% | 11/11 |
| querySingle | 691.950 | 143.450 | +79.27% | 11/11 |
| policyNoValidatorMatch | 650.967 | 134.683 | +79.31% | 11/11 |
| relativePeer | 371.667 | 76.383 | +79.45% | 11/11 |
| policySetOptions | 4,371.967 | 897.750 | +79.47% | 11/11 |
| header split | 2,449.250 | 488.783 | +80.04% | 11/11 |
| map 16 | 1,920.733 | 380.017 | +80.22% | 11/11 |
| queryFlag | 504.500 | 99.284 | +80.32% | 10/11 |
| map 32 | 3,899.534 | 753.300 | +80.68% | 11/11 |
| map 24 | 2,897.434 | 556.117 | +80.81% | 11/11 |
| target alternate | 2,855.900 | 540.816 | +81.06% | 11/11 |
| map 48 | 5,805.250 | 1,095.784 | +81.12% | 11/11 |
| languageNewDuplicate | 6,896.633 | 1,288.684 | +81.31% | 11/11 |
| target multiple | 2,808.167 | 519.700 | +81.49% | 11/11 |
| target get | 2,803.384 | 517.333 | +81.55% | 11/11 |
| map 64 | 8,144.183 | 1,498.983 | +81.59% | 11/11 |
| target has | 2,800.983 | 508.000 | +81.86% | 11/11 |
| 32 attributes | 2,918.750 | 527.333 | +81.93% | 11/11 |
| languageNewList | 12,161.933 | 2,185.400 | +82.03% | 11/11 |
| target all | 2,788.317 | 499.733 | +82.08% | 11/11 |
| queryList | 1,573.716 | 278.233 | +82.32% | 11/11 |
| override list scalar | 234.250 | 41.150 | +82.43% | 11/11 |
| absolute | 1,717.516 | 296.650 | +82.73% | 11/11 |
| preferredParseAccept | 8,002.283 | 1,353.417 | +83.09% | 11/11 |
| acceptCharsets | 4,841.017 | 816.350 | +83.14% | 11/11 |
| object-1024-ascii | 1,582.334 | 260.183 | +83.56% | 11/11 |
| queryNormalize | 1,041.433 | 169.933 | +83.68% | 11/11 |
| renderSorted | 6,352.884 | 1,019.983 | +83.94% | 11/11 |
| languageDefault | 931.600 | 146.417 | +84.28% | 11/11 |
| languageNewScript | 8,769.266 | 1,378.217 | +84.28% | 11/11 |
| querySorted | 1,057.400 | 162.500 | +84.63% | 11/11 |
| languageNewChoice | 15,751.100 | 2,304.617 | +85.37% | 11/11 |
| override list many | 1,131.000 | 161.217 | +85.75% | 11/11 |
| readerFirstAccess | 19,380.834 | 2,679.800 | +86.17% | 11/11 |
| networkOrigin | 1,360.117 | 185.317 | +86.37% | 11/11 |
| acceptValues | 6,804.584 | 906.717 | +86.67% | 11/11 |
| proxyUntrusted | 3,329.116 | 436.150 | +86.90% | 11/11 |
| acceptEncodings | 6,828.117 | 875.033 | +87.18% | 11/11 |
| networkHttpHost | 1,154.534 | 147.516 | +87.22% | 11/11 |
| newForwarded | 16,865.067 | 2,095.083 | +87.58% | 11/11 |
| scalar-3968-ascii | 5,514.450 | 684.500 | +87.59% | 11/11 |
| object-3968-ascii | 5,454.950 | 667.100 | +87.77% | 11/11 |
| queryRepeat | 1,251.234 | 150.450 | +87.98% | 11/11 |
| acceptWildcard | 7,832.250 | 916.133 | +88.30% | 11/11 |
| object-8192-ascii | 10,977.300 | 1,209.600 | +88.98% | 11/11 |
| scalar-8192-ascii | 10,915.383 | 1,067.650 | +90.22% | 11/11 |
| languageScript | 3,509.500 | 200.633 | +94.28% | 11/11 |
| languageScriptRegion | 3,131.716 | 177.550 | +94.33% | 11/11 |
| languageMatch | 3,411.600 | 187.900 | +94.49% | 11/11 |
| languageRegion | 3,516.150 | 187.983 | +94.65% | 11/11 |
| languageParent | 3,755.900 | 196.633 | +94.76% | 11/11 |
| languageFallback | 3,801.633 | 191.717 | +94.96% | 11/11 |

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

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-events.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| all | 3,638.900 | 3,279.667 | +9.87% | 11/11 |
| observed | 3,405.634 | 3,038.950 | +10.77% | 11/11 |
| response | 3,083.266 | 2,282.450 | +25.97% | 11/11 |
| exception | 4,019.000 | 2,826.483 | +29.67% | 11/11 |
| controller | 3,179.150 | 2,146.067 | +32.50% | 11/11 |
| nested | 5,589.300 | 3,625.766 | +35.13% | 11/11 |
| plain | 2,948.200 | 1,878.450 | +36.28% | 11/11 |
| early | 1,521.017 | 901.950 | +40.70% | 11/11 |

</details>

### kernel-controllers

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-controllers.json)

<details>
<summary>All 11 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| method | 518.350 | 504.966 | +2.58% | 11/11 |
| class | 313.934 | 300.950 | +4.14% | 10/11 |
| class pair | 298.200 | 282.783 | +5.17% | 11/11 |
| allowed | 303.267 | 282.300 | +6.91% | 11/11 |
| pair | 234.850 | 218.600 | +6.92% | 11/11 |
| invokable | 186.500 | 171.550 | +8.02% | 11/11 |
| function | 176.233 | 161.317 | +8.46% | 11/11 |
| closure | 179.917 | 164.466 | +8.59% | 11/11 |
| flag false | 184.134 | 162.066 | +11.98% | 11/11 |
| missing | 57.483 | 49.033 | +14.70% | 11/11 |
| null | 62.950 | 49.133 | +21.95% | 11/11 |

</details>

### kernel-arguments

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-arguments.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| skip variadic | 49.150 | 48.866 | +0.58% | 8/11 |
| missing | 96.150 | 86.200 | +10.35% | 11/11 |
| shadowed | 70.484 | 60.983 | +13.48% | 11/11 |
| empty | 88.850 | 73.667 | +17.09% | 11/11 |
| other class | 146.383 | 116.117 | +20.68% | 11/11 |
| request | 107.200 | 83.517 | +22.09% | 11/11 |
| nullable | 148.633 | 107.767 | +27.49% | 11/11 |
| stringify | 194.850 | 139.767 | +28.27% | 11/11 |
| controller | 4,521.934 | 3,176.133 | +29.76% | 11/11 |
| untyped | 166.750 | 107.366 | +35.61% | 11/11 |
| union | 175.717 | 111.384 | +36.61% | 11/11 |
| string | 191.500 | 109.584 | +42.78% | 11/11 |
| object | 210.083 | 117.083 | +44.27% | 11/11 |
| keys | 140.184 | 74.300 | +47.00% | 11/11 |
| variadic | 140.400 | 74.317 | +47.07% | 11/11 |
| bool | 232.333 | 116.100 | +50.03% | 11/11 |
| float text | 287.216 | 128.900 | +55.12% | 11/11 |
| padded | 277.266 | 121.900 | +56.04% | 11/11 |
| float | 257.150 | 109.566 | +57.39% | 11/11 |
| int | 257.833 | 108.817 | +57.80% | 11/11 |
| negative | 280.000 | 117.517 | +58.03% | 11/11 |

</details>

### kernel-optional-arguments

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-optional-arguments.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| other class | 87.950 | 79.767 | +9.30% | 11/11 |
| concrete shadow | 129.483 | 111.766 | +13.68% | 11/11 |
| no session | 52.516 | 44.616 | +15.04% | 11/11 |
| shadowed | 114.584 | 94.750 | +17.31% | 11/11 |
| scalar | 81.550 | 60.600 | +25.69% | 11/11 |
| null | 81.550 | 60.383 | +25.96% | 11/11 |
| array | 81.516 | 60.333 | +25.99% | 11/11 |
| object | 84.000 | 62.017 | +26.17% | 11/11 |
| nullable | 92.584 | 60.234 | +34.94% | 11/11 |
| untyped | 63.550 | 40.717 | +35.93% | 11/11 |
| concrete | 217.183 | 138.100 | +36.41% | 11/11 |
| ready | 204.816 | 125.066 | +38.94% | 11/11 |
| none | 78.000 | 40.766 | +47.74% | 11/11 |
| variadic | 92.833 | 40.750 | +56.10% | 11/11 |

</details>

### kernel-exception-status

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-exception-status.json)

<details>
<summary>All 16 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| client | 3,424.283 | 2,525.184 | +26.26% | 11/11 |
| allowed | 3,414.933 | 2,505.283 | +26.64% | 11/11 |
| server | 3,455.683 | 2,521.050 | +27.05% | 11/11 |
| temporary | 3,478.817 | 2,536.350 | +27.09% | 11/11 |
| created | 3,500.600 | 2,549.167 | +27.18% | 11/11 |
| permanent | 3,482.867 | 2,527.034 | +27.44% | 11/11 |
| redirect | 3,494.484 | 2,534.784 | +27.46% | 11/11 |
| http redirect | 3,486.633 | 2,527.250 | +27.52% | 11/11 |
| replaced | 4,073.517 | 2,920.217 | +28.31% | 11/11 |
| http | 4,020.116 | 2,881.667 | +28.32% | 11/11 |
| empty | 3,657.300 | 2,621.333 | +28.33% | 11/11 |
| ok | 3,676.233 | 2,628.950 | +28.49% | 11/11 |
| subrequest | 3,656.383 | 2,612.317 | +28.55% | 11/11 |
| not modified | 3,656.617 | 2,608.033 | +28.68% | 11/11 |
| multiple | 3,671.050 | 2,618.133 | +28.68% | 11/11 |
| json | 3,697.950 | 2,600.384 | +29.68% | 11/11 |

</details>

### kernel-resolver-chain

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-resolver-chain.json)

<details>
<summary>All 19 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| custom fallback | 1,226.800 | 1,179.067 | +3.89% | 11/11 |
| default | 1,675.133 | 1,552.383 | +7.33% | 11/11 |
| variadic | 1,500.900 | 1,351.300 | +9.97% | 11/11 |
| named key | 1,201.017 | 1,026.833 | +14.50% | 11/11 |
| with tail | 2,200.683 | 1,800.067 | +18.20% | 11/11 |
| nullable | 1,067.900 | 866.200 | +18.89% | 11/11 |
| partial | 3,444.633 | 2,665.783 | +22.61% | 11/11 |
| request | 1,208.366 | 898.083 | +25.68% | 11/11 |
| custom first | 959.350 | 706.083 | +26.40% | 11/11 |
| int | 1,232.366 | 895.066 | +27.37% | 11/11 |
| typed | 2,901.433 | 1,868.717 | +35.59% | 11/11 |
| four | 3,786.667 | 2,357.683 | +37.74% | 11/11 |
| one | 1,023.716 | 570.750 | +44.25% | 11/11 |
| custom next | 1,015.067 | 565.133 | +44.33% | 11/11 |
| three | 2,428.500 | 1,206.833 | +50.31% | 11/11 |
| method | 1,917.017 | 909.167 | +52.57% | 11/11 |
| invokable | 2,121.500 | 919.217 | +56.67% | 11/11 |
| cache | 2,128.567 | 920.583 | +56.75% | 11/11 |
| zero | 284.233 | 120.800 | +57.50% | 11/11 |

</details>

### kernel-named-arguments

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-named-arguments.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| zero | 96.400 | 100.483 | -4.24% | 0/11 |
| cached | 29.933 | 30.167 | -0.78% | 3/11 |
| object default | 245.967 | 241.183 | +1.94% | 11/11 |
| method | 191.700 | 153.417 | +19.97% | 11/11 |
| internal | 205.367 | 162.600 | +20.82% | 11/11 |
| first class | 191.983 | 145.883 | +24.01% | 11/11 |
| invokable | 191.834 | 145.433 | +24.19% | 11/11 |
| one | 191.350 | 144.800 | +24.33% | 11/11 |
| keyed tail | 284.967 | 207.633 | +27.14% | 11/11 |
| static | 271.500 | 192.250 | +29.19% | 11/11 |
| variadic | 271.600 | 185.550 | +31.68% | 11/11 |
| references | 274.250 | 178.484 | +34.92% | 11/11 |
| empty tail | 257.766 | 166.067 | +35.57% | 11/11 |
| supplied | 255.033 | 157.367 | +38.30% | 11/11 |
| inherited | 314.250 | 188.850 | +39.90% | 11/11 |
| defaults | 309.867 | 175.566 | +43.34% | 11/11 |
| three | 315.100 | 167.650 | +46.79% | 11/11 |
| sparse | 324.984 | 154.434 | +52.48% | 11/11 |

</details>

### kernel-metadata

HttpKernel · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/kernel-metadata.json)

<details>
<summary>All 14 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| closure | 1,265.733 | 1,146.534 | +9.42% | 11/11 |
| mixed | 1,139.217 | 959.250 | +15.80% | 11/11 |
| method | 804.933 | 673.100 | +16.38% | 11/11 |
| variadic | 1,432.033 | 1,182.366 | +17.43% | 11/11 |
| attribute | 855.000 | 669.200 | +21.73% | 11/11 |
| defaults | 841.550 | 641.884 | +23.73% | 11/11 |
| six | 1,670.950 | 1,199.383 | +28.22% | 11/11 |
| three | 1,023.817 | 688.767 | +32.73% | 11/11 |
| invokable | 789.683 | 496.416 | +37.14% | 11/11 |
| function | 482.966 | 303.333 | +37.19% | 11/11 |
| one | 572.367 | 334.566 | +41.55% | 11/11 |
| named | 524.350 | 288.567 | +44.97% | 11/11 |
| zero | 308.633 | 121.334 | +60.69% | 11/11 |
| empty closure | 218.850 | 53.867 | +75.39% | 11/11 |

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

EventDispatcher · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/dispatcher-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| compiledStoppable | 131.033 | 132.887 | 188.479 | -43.84% | 0/11 |
| compiledEmpty | 70.354 | 73.021 | 72.658 | -3.27% | 1/11 |
| compiledFourListeners | 235.412 | 236.375 | 236.475 | -0.45% | 5/11 |
| compiledListener | 115.567 | 117.412 | 110.633 | +4.27% | 11/11 |
| compiledStopped | 99.929 | 103.342 | 93.229 | +6.70% | 11/11 |
| singleListener | 138.479 | 184.938 | 118.312 | +14.56% | 11/11 |

</details>

### foundation-calls

HttpFoundation · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/foundation-calls.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| duplicateFileError | 1,346.713 | 1,369.375 | 1,862.537 | -38.30% | 0/11 |
| parameterHookedArray | 113.713 | 135.300 | 137.517 | -20.93% | 0/11 |
| parameterHookedError | 404.467 | 483.663 | 479.379 | -18.52% | 0/11 |
| streamJsonEmptyArrays1000 | 263,912.500 | 274,187.500 | 267,635.400 | -1.41% | 1/11 |
| streamJsonNumbers1000 | 105,906.250 | 106,083.350 | 106,083.350 | -0.17% | 5/11 |
| eventStreamThree | 214.896 | 214.796 | 215.183 | -0.13% | 4/11 |
| streamJsonStrings1000 | 111,125.000 | 111,039.550 | 111,091.700 | +0.03% | 6/11 |
| eventStreamEmpty | 53.654 | 53.742 | 52.879 | +1.44% | 9/11 |
| streamJsonText1000 | 1,037,968.750 | 1,053,637.500 | 976,704.200 | +5.90% | 11/11 |
| responseMultiHeaders | 1,477.104 | 1,499.875 | 1,384.846 | +6.25% | 11/11 |
| duplicateSubclass | 1,196.021 | 1,291.392 | 1,058.600 | +11.49% | 11/11 |
| sessionAttributeGet | 226.129 | 237.692 | 195.104 | +13.72% | 11/11 |
| responseHeaders | 743.350 | 756.900 | 640.379 | +13.85% | 11/11 |
| streamJsonObjects1000 | 673,897.950 | 686,972.900 | 557,602.050 | +17.26% | 11/11 |
| streamJsonMap1000 | 547,020.800 | 559,210.400 | 418,264.600 | +23.54% | 11/11 |
| streamJson1000 | 477,710.400 | 489,541.650 | 353,541.650 | +25.99% | 11/11 |
| ipSubnetHit | 249.333 | 255.408 | 166.417 | +33.26% | 11/11 |
| ipSubnetMiss | 256.692 | 262.062 | 161.142 | +37.22% | 11/11 |
| responseCookies | 3,154.717 | 3,188.562 | 1,864.796 | +40.89% | 11/11 |
| streamJsonNested1000 | 976,966.650 | 989,000.000 | 573,733.350 | +41.27% | 11/11 |
| privateRanges | 7,954.083 | 8,096.792 | 2,675.417 | +66.36% | 11/11 |

</details>

### container-calls

DependencyInjection · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/container-calls.json)

<details>
<summary>All 1 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| sharedService | 54.433 | 81.946 | 42.304 | +22.28% | 11/11 |

</details>

### serializer-calls

Serializer · 2026-12-26 · [`1c2dbb914a`](https://github.com/taciclei/symfony/commit/1c2dbb914a7b5e738765ffd873d42640e9600eda) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/serializer-calls.json)

<details>
<summary>All 15 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| messageStampsEncode | 11,985.312 | 11,970.121 | 4,741.483 | +60.44% | 11/11 |
| messageEncode | 4,724.637 | 4,717.729 | 1,719.642 | +63.60% | 11/11 |
| serializeArrays20 | 15,210.209 | 15,752.667 | 4,287.792 | +71.81% | 11/11 |
| messageStampsDecode | 34,123.838 | 33,838.604 | 9,039.692 | +73.51% | 11/11 |
| csvEncode100 | 87,108.875 | 86,977.917 | 21,279.916 | +75.57% | 11/11 |
| csvDecode100 | 97,923.583 | 96,836.167 | 22,586.792 | +76.93% | 11/11 |
| messageDecode | 12,763.133 | 12,712.458 | 2,663.492 | +79.13% | 11/11 |
| serializeObject | 11,332.992 | 11,310.425 | 1,953.779 | +82.76% | 11/11 |
| deserializeObject | 23,057.329 | 22,832.025 | 3,928.517 | +82.96% | 11/11 |
| deserializeList20 | 234,281.458 | 234,679.333 | 30,601.334 | +86.94% | 11/11 |
| normalizeValues100 | 134,137.292 | 136,334.875 | 17,080.208 | +87.27% | 11/11 |
| xmlDecode100 | 720,610.792 | 715,442.292 | 71,438.709 | +90.09% | 11/11 |
| serializeList20 | 214,199.167 | 215,303.667 | 21,085.083 | +90.16% | 11/11 |
| normalizeGetters20 | 123,258.750 | 124,345.583 | 11,813.541 | +90.42% | 11/11 |
| xmlEncode100 | 613,658.250 | 617,451.250 | 34,532.042 | +94.37% | 11/11 |

</details>

### validator-calls

Validator · 2026-12-26 · [`83a9615da5`](https://github.com/taciclei/symfony/commit/83a9615da5acb78c7292d12247c99a5e944bcc82) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/validator-calls.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| validValue | 2,809.379 | 2,827.808 | 2,825.458 | -0.57% | 1/11 |
| validListConstraint20 | 186,996.667 | 186,252.375 | 185,778.042 | +0.65% | 10/11 |
| invalidObject | 13,799.413 | 13,892.217 | 3,710.550 | +73.11% | 11/11 |
| invalidField | 11,426.992 | 11,559.208 | 1,613.650 | +85.88% | 11/11 |
| validObject | 10,408.050 | 10,450.804 | 616.354 | +94.08% | 11/11 |
| validGroups | 11,525.492 | 11,550.871 | 615.042 | +94.66% | 11/11 |
| invalidList20 | 198,114.125 | 197,787.042 | 9,715.333 | +95.10% | 11/11 |
| validList20 | 186,005.042 | 185,534.000 | 6,051.000 | +96.75% | 11/11 |

</details>

### property-calls

PropertyAccess · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/property-calls.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| parsePath | 1,209.500 | 1,212.567 | 1,210.596 | -0.09% | 4/11 |
| readProperty | 226.046 | 225.204 | 224.150 | +0.84% | 8/11 |
| readNested | 955.392 | 956.583 | 356.754 | +62.66% | 11/11 |
| readIndex | 814.858 | 815.150 | 153.463 | +81.17% | 11/11 |

</details>

### yaml-calls

Yaml · 2026-12-25 · [`3bf02c2b73`](https://github.com/taciclei/symfony/commit/3bf02c2b734d89be4de47a1568292034da6b3722) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/yaml-calls.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| parseText | 20,251.142 | 20,460.117 | 20,632.617 | -1.88% | 0/11 |
| dumpServices20 | 182,082.584 | 181,985.668 | 181,472.418 | +0.34% | 10/11 |
| parseInline | 14,364.004 | 14,366.425 | 844.254 | +94.12% | 11/11 |
| parseServices20 | 566,792.584 | 568,378.334 | 20,115.584 | +96.45% | 11/11 |

</details>

### json-path-calls

JsonPath · 2026-12-26 · [`c5ca051027`](https://github.com/taciclei/symfony/commit/c5ca051027d633e21f9a897b4e668b45d86361b6) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/json-path-calls.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| filterMatch100 | 537,123.332 | 536,652.664 | 542,734.836 | -1.04% | 4/11 |
| itemOf100 | 80,414.250 | 80,881.250 | 75,551.000 | +6.05% | 11/11 |
| names100 | 105,772.418 | 107,469.584 | 78,702.168 | +25.59% | 11/11 |
| descendant100 | 206,257.500 | 207,169.168 | 85,530.664 | +58.53% | 11/11 |
| smallDescendant | 4,508.004 | 4,530.279 | 1,050.375 | +76.70% | 11/11 |
| smallPath | 5,300.188 | 5,352.046 | 1,033.975 | +80.49% | 11/11 |
| filter100 | 443,117.332 | 444,865.000 | 83,480.832 | +81.16% | 11/11 |
| filterTwice100 | 651,733.836 | 652,643.168 | 86,131.332 | +86.78% | 11/11 |

</details>

### json-streamer-calls

JsonStreamer · 2026-12-26 · [`bc425af819`](https://github.com/taciclei/symfony/commit/bc425af819f045c13c2fa2e6473d5e4d4fcd6ce3) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/json-streamer-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| listOf1 | 19,404.062 | 19,744.033 | 14,398.462 | +25.80% | 11/11 |
| object1000 | 1,902,063.320 | 1,937,076.680 | 1,205,741.660 | +36.61% | 11/11 |
| listOf20 | 228,843.667 | 232,469.583 | 111,438.958 | +51.30% | 11/11 |
| iterable1000 | 11,084,470.840 | 11,342,465.000 | 5,028,467.500 | +54.64% | 11/11 |
| indentedList1000 | 11,624,476.660 | 12,222,310.000 | 5,243,332.500 | +54.89% | 11/11 |
| listOf1000 | 11,464,593.320 | 11,582,184.160 | 5,062,685.000 | +55.84% | 11/11 |

</details>

### mime-calls

Mime · 2026-12-26 · [`6b32f4167b`](https://github.com/taciclei/symfony/commit/6b32f4167b7077aa0900fdc5917845ffe814011d) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/mime-calls.json)

<details>
<summary>All 5 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| formFile | 22,742.729 | 22,886.925 | 17,504.596 | +23.03% | 11/11 |
| form20 | 193,655.250 | 195,491.500 | 143,143.625 | +26.08% | 11/11 |
| headers | 13,820.596 | 13,892.425 | 8,426.904 | +39.03% | 11/11 |
| headersAccents | 33,585.475 | 33,574.304 | 13,950.629 | +58.46% | 11/11 |
| longHeader | 10,978.046 | 10,973.117 | 944.604 | +91.40% | 11/11 |

</details>

### error-calls

ErrorHandler · 2026-12-26 · [`ea0944bed2`](https://github.com/taciclei/symfony/commit/ea0944bed232e3c54295ae16eb4532698ac33c87) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/error-calls.json)

<details>
<summary>All 3 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| trace5 | 1,423.725 | 1,438.717 | 1,062.296 | +25.39% | 11/11 |
| trace50 | 11,939.854 | 11,991.521 | 7,605.042 | +36.31% | 11/11 |
| logException | 1,953.338 | 1,952.146 | 723.921 | +62.94% | 11/11 |

</details>

### object-mapper-calls

ObjectMapper · 2026-12-26 · [`d8f2e007ae`](https://github.com/taciclei/symfony/commit/d8f2e007aefbcfd9ccb50010ac1777167244f0f9) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/object-mapper-calls.json)

<details>
<summary>All 7 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| setters | 4,921.808 | 4,681.754 | 2,310.342 | +53.06% | 11/11 |
| existingObject | 4,659.746 | 3,615.146 | 2,012.996 | +56.80% | 11/11 |
| renamed | 3,039.225 | 2,824.463 | 615.892 | +79.74% | 11/11 |
| properties | 4,787.475 | 3,756.967 | 676.858 | +85.86% | 11/11 |
| getters | 11,616.688 | 10,484.929 | 1,585.571 | +86.35% | 11/11 |
| list100 | 1,163,266.670 | 1,055,341.660 | 156,103.340 | +86.58% | 11/11 |
| gettersToConstructor | 19,984.283 | 19,622.521 | 1,732.092 | +91.33% | 11/11 |

</details>

### uid-calls

Uid · 2026-12-26 · [`c3f9a68ecd`](https://github.com/taciclei/symfony/commit/c3f9a68ecd787e73ade67f6183f103c3250590eb) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/uid-calls.json)

<details>
<summary>All 8 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| uuidFromBinary | 518.421 | 525.704 | 399.850 | +22.87% | 11/11 |
| ulidFromBinary | 501.875 | 497.913 | 216.613 | +56.84% | 11/11 |
| uuidToBase32 | 485.117 | 477.867 | 197.429 | +59.30% | 11/11 |
| uuidFromBase58 | 1,394.033 | 1,396.171 | 474.483 | +65.96% | 11/11 |
| ulidToRfc4122 | 563.433 | 566.958 | 146.421 | +74.01% | 11/11 |
| ulidToBinary | 390.054 | 384.008 | 89.612 | +77.03% | 11/11 |
| uuidToBase58 | 1,595.537 | 1,571.362 | 218.613 | +86.30% | 11/11 |
| list100 | 259,994.580 | 255,155.000 | 34,811.660 | +86.61% | 11/11 |

</details>

### json-controller

JSON controller · 2026-12-26 · [`5ee321a0ea`](https://github.com/taciclei/symfony/commit/5ee321a0eab18e85a44636f96b3d2d84cf599984) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/json-controller.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| invalid | 22,935.616 | 13,918.734 | +39.31% | 11/11 |
| float | 22,252.633 | 13,255.117 | +40.43% | 11/11 |
| item | 22,522.017 | 13,208.350 | +41.35% | 11/11 |
| list | 34,355.917 | 18,671.866 | +45.65% | 11/11 |

</details>

### bundle

FrameworkBundle · 2026-12-26 · [`5ee321a0ea`](https://github.com/taciclei/symfony/commit/5ee321a0eab18e85a44636f96b3d2d84cf599984) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| fpm_boot | 0.138 | 0.152 | -10.44% | 2/11 |
| warm_boot | 18.751 | 19.884 | -6.05% | 0/11 |
| cold_ten_requests | 53.891 | 55.073 | -2.19% | 3/11 |
| cold_boot | 209.446 | 209.775 | -0.16% | 5/11 |
| warm_ten_requests | 1.000 | 0.862 | +13.79% | 11/11 |
| fpm_ten_requests | 0.992 | 0.840 | +15.38% | 11/11 |

</details>
