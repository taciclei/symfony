# Symfony Rust performance

PHP baseline [`42c5c3beed`](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) from the 8.3 branch. Each row covers the measured workloads on the listed revisions. Positive percentages mean less elapsed time with the extension. Negative values mean more time.

## By component

| Component | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: | ---: |
| [EventDispatcher](#event-dispatcher) | 28/29 | 1 | +27.55% | -66.68% | +48.65% |
| [HttpFoundation](#http-foundation) | 776/787 | 11 | +34.76% | -813.74% | +94.95% |
| [Routing](#routing) | 1101/1102 | 1 | +22.43% | -1.78% | +98.33% |
| [HttpKernel](#kernel-events) | 118/121 | 3 | +28.21% | -4.58% | +74.97% |
| [Config](#config-resources) | 79/81 | 2 | +49.89% | -1.74% | +94.44% |
| [DependencyInjection](#compile-finalization) | 495/497 | 2 | +40.26% | -8.08% | +91.54% |

## Application workloads

The JSON controller spans several components. The FrameworkBundle workload includes Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.

| Workload | Faster / measured | Slower | Median time saved | Worst | Best |
| --- | ---: | ---: | ---: | ---: |
| [JSON controller](#json-controller) | 4/4 | 0 | +30.78% | +29.04% | +34.99% |
| [FrameworkBundle](#bundle) | 2/6 | 4 | -1.87% | -10.60% | +7.83% |

## How to read the results

Each case uses the median time per operation for each backend across alternating rounds with OPcache. Time saved is `100 × (1 − Rust median / PHP median)`. Faster pairs count rounds in which the extension took less time. Ties count toward the total only. Small differences can reflect system noise.

The [public call benchmarks](benchmarks/component-calls.php) also time the same branch without the extension in the Branch PHP column. The percentages still compare the extension with the pinned PHP source. In HttpFoundation, `sessionGet` reads Request::getSession() and `sessionAttributeGet` reads Session::get(). Each private range iteration creates a request. Each streaming iteration sends 1,000 rows to an output buffer.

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
| [event-dispatcher](#event-dispatcher) | 2026-12-23 | [`c8131abf90`](https://github.com/taciclei/symfony/commit/c8131abf9028c8a4cc134d22e0d88bee6d0ca42f) | 23/23 | +36.40% |
| [http-foundation](#http-foundation) | 2026-12-23 | [`45323f4baf`](https://github.com/taciclei/symfony/commit/45323f4bafa60b0ba9855a17097e5bf5f9354cf6) | 766/766 | +35.30% |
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
| [config-keys](#config-keys) | 2026-12-23 | [`316273f0f6`](https://github.com/taciclei/symfony/commit/316273f0f68982099b2f4e7187910ba34d04d8e2) | 16/16 | +50.75% |
| [config-values](#config-values) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 18/18 | +83.81% |
| [config-defaults](#config-defaults) | 2026-12-23 | [`bb6f9b9afa`](https://github.com/taciclei/symfony/commit/bb6f9b9afa2eabaecc7681cb30453cc5ef94c28e) | 16/17 | +73.33% |
| [config-arrays](#config-arrays) | 2026-12-23 | [`316273f0f6`](https://github.com/taciclei/symfony/commit/316273f0f68982099b2f4e7187910ba34d04d8e2) | 18/18 | +36.48% |
| [compile-finalization](#compile-finalization) | 2026-12-23 | [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) | 30/30 | +68.74% |
| [compile-finalization-preload](#compile-finalization-preload) | 2026-12-23 | [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) | 30/30 | +69.12% |
| [tracked-definitions](#tracked-definitions) | 2026-12-23 | [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) | 40/40 | +29.21% |
| [tracked-definitions-preload](#tracked-definitions-preload) | 2026-12-23 | [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) | 40/40 | +28.92% |
| [container-availability](#container-availability) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 26/26 | +50.10% |
| [container-availability-preload](#container-availability-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 26/26 | +38.52% |
| [container-service](#container-service) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 20/20 | +32.68% |
| [container-service-preload](#container-service-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 19/20 | +21.58% |
| [container-recovery](#container-recovery) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 10/10 | +10.32% |
| [container-recovery-preload](#container-recovery-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 10/10 | +7.74% |
| [container-locator](#container-locator) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 14/15 | +46.66% |
| [container-locator-preload](#container-locator-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 15/15 | +48.97% |
| [container-factory](#container-factory) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 17/17 | +29.48% |
| [container-factory-preload](#container-factory-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 17/17 | +32.27% |
| [container-runtime-locators](#container-runtime-locators) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 24/24 | +36.30% |
| [container-runtime-locators-preload](#container-runtime-locators-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 24/24 | +38.58% |
| [container-expression-factories](#container-expression-factories) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 24/24 | +8.85% |
| [container-expression-factories-preload](#container-expression-factories-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 24/24 | +8.71% |
| [container-locator-dumps](#container-locator-dumps) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 42/42 | +80.25% |
| [container-locator-dumps-preload](#container-locator-dumps-preload) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 42/42 | +80.20% |
| [dispatcher-calls](#dispatcher-calls) | 2026-12-23 | [`c8131abf90`](https://github.com/taciclei/symfony/commit/c8131abf9028c8a4cc134d22e0d88bee6d0ca42f) | 5/6 | +4.10% |
| [foundation-calls](#foundation-calls) | 2026-12-23 | [`45323f4baf`](https://github.com/taciclei/symfony/commit/45323f4bafa60b0ba9855a17097e5bf5f9354cf6) | 10/21 | -47.24% |
| [container-calls](#container-calls) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 1/1 | +22.10% |
| [json-controller](#json-controller) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 4/4 | +30.78% |
| [bundle](#bundle) | 2026-12-23 | [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) | 2/6 | -1.87% |

## Measurements

### event-dispatcher

EventDispatcher · 2026-12-23 · [`c8131abf90`](https://github.com/taciclei/symfony/commit/c8131abf9028c8a4cc134d22e0d88bee6d0ca42f) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/event-dispatcher.json)

<details>
<summary>All 23 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| dispatch 16 | 808.462 | 721.379 | +10.77% | 11/11 |
| empty | 81.404 | 71.083 | +12.68% | 11/11 |
| present | 43.021 | 36.983 | +14.03% | 11/11 |
| dispatch 4 | 286.967 | 245.433 | +14.47% | 11/11 |
| dispatch 1 | 144.433 | 122.529 | +15.17% | 11/11 |
| missing | 46.696 | 37.587 | +19.51% | 11/11 |
| absent | 48.454 | 38.117 | +21.33% | 11/11 |
| stoppable 1 | 158.971 | 122.921 | +22.68% | 11/11 |
| stoppable 4 | 342.762 | 248.329 | +27.55% | 11/11 |
| stoppable 16 | 1,044.400 | 736.425 | +29.49% | 11/11 |
| priority 16 | 128.954 | 82.529 | +36.00% | 11/11 |
| priority 1 | 129.733 | 82.513 | +36.40% | 11/11 |
| priority 4 | 131.233 | 82.987 | +36.76% | 11/11 |
| get 1 | 77.146 | 47.308 | +38.68% | 11/11 |
| get 16 | 77.037 | 47.237 | +38.68% | 11/11 |
| get 4 | 77.021 | 47.221 | +38.69% | 11/11 |
| argument | 63.550 | 37.375 | +41.19% | 11/11 |
| stopped 4 | 120.221 | 69.412 | +42.26% | 11/11 |
| stopped 1 | 121.638 | 70.129 | +42.35% | 11/11 |
| stopped 16 | 121.408 | 69.088 | +43.09% | 11/11 |
| has 16 | 80.979 | 42.225 | +47.86% | 11/11 |
| has 4 | 81.925 | 42.321 | +48.34% | 11/11 |
| has 1 | 82.325 | 42.271 | +48.65% | 11/11 |

</details>

### http-foundation

HttpFoundation · 2026-12-23 · [`45323f4baf`](https://github.com/taciclei/symfony/commit/45323f4bafa60b0ba9855a17097e5bf5f9354cf6) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/http-foundation.json)

<details>
<summary>All 766 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| limit empty | 744.917 | 734.667 | +1.38% | 9/11 |
| virtual expression | 251.416 | 245.633 | +2.30% | 8/11 |
| statusReference | 49.383 | 48.233 | +2.33% | 9/11 |
| bodyNoArray | 473.983 | 461.833 | +2.56% | 10/11 |
| limit override 2 | 502.750 | 489.750 | +2.59% | 9/11 |
| globalsFactory | 1,535.550 | 1,490.484 | +2.93% | 10/11 |
| matchOverride | 147.067 | 141.583 | +3.73% | 10/11 |
| virtual attribute | 129.916 | 124.816 | +3.93% | 11/11 |
| duplicateFormat | 1,079.717 | 1,031.216 | +4.49% | 9/11 |
| cloneEmpty | 668.950 | 637.650 | +4.68% | 11/11 |
| limit override 4 | 1,007.717 | 957.066 | +5.03% | 10/11 |
| early | 64.217 | 60.883 | +5.19% | 11/11 |
| bodyEncoding | 901.317 | 853.500 | +5.31% | 11/11 |
| limit override 64 | 15,945.600 | 15,087.134 | +5.38% | 11/11 |
| readerInheritedUri | 41.484 | 39.150 | +5.63% | 11/11 |
| missing | 477.000 | 449.634 | +5.74% | 9/11 |
| parameterMissing | 44.917 | 42.316 | +5.79% | 10/11 |
| duplicateOverride | 977.067 | 920.500 | +5.79% | 10/11 |
| limit override 16 | 4,009.733 | 3,772.967 | +5.90% | 11/11 |
| parameterPresentNull | 45.100 | 42.417 | +5.95% | 11/11 |
| limit override 1 | 228.900 | 215.267 | +5.96% | 11/11 |
| readerEmptyCharsets | 42.717 | 40.133 | +6.05% | 11/11 |
| inputMissing | 45.550 | 42.717 | +6.22% | 10/11 |
| cloneSharedInput | 695.467 | 651.967 | +6.25% | 11/11 |
| bodySyntax | 920.450 | 861.900 | +6.36% | 10/11 |
| inheritedBagHas | 47.517 | 44.484 | +6.38% | 10/11 |
| matchOverrideMiss | 138.666 | 129.767 | +6.42% | 11/11 |
| limit timestamps 2 | 633.150 | 592.234 | +6.46% | 11/11 |
| target create | 166.117 | 155.200 | +6.57% | 11/11 |
| inputPresentNull | 45.450 | 42.334 | +6.86% | 11/11 |
| limit peek 1 | 213.817 | 198.567 | +7.13% | 10/11 |
| localeClone | 764.400 | 708.450 | +7.32% | 11/11 |
| fixed relative | 116.334 | 107.734 | +7.39% | 11/11 |
| matchOverrideNumeric | 143.700 | 132.900 | +7.52% | 10/11 |
| readerEmptyEncodings | 43.983 | 40.550 | +7.81% | 10/11 |
| serverPresent | 45.917 | 42.284 | +7.91% | 11/11 |
| readerEmptyTypes | 43.267 | 39.816 | +7.97% | 11/11 |
| readerInheritedLanguages | 67.750 | 62.167 | +8.24% | 10/11 |
| limit ordinary 1 | 218.966 | 200.716 | +8.33% | 10/11 |
| duplicateNull | 1,034.400 | 947.916 | +8.36% | 10/11 |
| cloneSession | 726.584 | 665.134 | +8.46% | 11/11 |
| limit timestamps 1 | 239.050 | 218.767 | +8.48% | 11/11 |
| escaped-toArray | 544.083 | 496.000 | +8.84% | 11/11 |
| big-getPayload | 550.434 | 501.500 | +8.89% | 11/11 |
| policySetDate | 1,291.217 | 1,176.317 | +8.90% | 11/11 |
| missingRequestSession | 315.350 | 287.000 | +8.99% | 10/11 |
| escaped-getPayload | 562.066 | 511.300 | +9.03% | 11/11 |
| bodyEncodingPayload | 934.350 | 849.850 | +9.04% | 11/11 |
| statusReadStream | 38.916 | 35.350 | +9.16% | 10/11 |
| big-toArray | 533.600 | 484.250 | +9.25% | 11/11 |
| globalsGet | 1,173.266 | 1,064.733 | +9.25% | 11/11 |
| limit blocked 1 | 219.866 | 199.400 | +9.31% | 11/11 |
| bodySyntaxPayload | 949.683 | 860.566 | +9.38% | 11/11 |
| limit tie 1 | 218.433 | 197.816 | +9.44% | 9/11 |
| statusReadRedirect | 38.734 | 35.067 | +9.47% | 10/11 |
| duplicateCached | 937.617 | 847.767 | +9.58% | 11/11 |
| statusReadJson | 38.867 | 35.066 | +9.78% | 11/11 |
| statusRead | 38.850 | 35.033 | +9.82% | 11/11 |
| missingEmptySession | 321.100 | 289.450 | +9.86% | 11/11 |
| noCacheDirective | 70.650 | 63.567 | +10.03% | 10/11 |
| bodyScalar | 562.850 | 505.734 | +10.15% | 11/11 |
| duplicateNone | 969.067 | 870.017 | +10.22% | 11/11 |
| readerAlternatingLanguages | 136.466 | 122.500 | +10.23% | 11/11 |
| policySetEtag | 969.150 | 869.250 | +10.31% | 11/11 |
| scalar-16-escaped | 445.383 | 399.283 | +10.35% | 11/11 |
| matchOverrideAlternate | 290.417 | 260.233 | +10.39% | 11/11 |
| duplicatePost | 1,059.367 | 948.466 | +10.47% | 11/11 |
| pathCached | 45.267 | 40.516 | +10.49% | 11/11 |
| duplicateCookies | 1,072.867 | 960.184 | +10.50% | 10/11 |
| cloneHeaders | 782.317 | 699.867 | +10.54% | 11/11 |
| duplicateQuery | 1,060.634 | 946.116 | +10.80% | 11/11 |
| statusReadChild | 39.217 | 34.967 | +10.84% | 11/11 |
| max-toArray | 549.500 | 489.733 | +10.88% | 11/11 |
| relativePassthrough | 59.417 | 52.950 | +10.88% | 11/11 |
| duplicateRoute | 1,070.633 | 954.066 | +10.89% | 11/11 |
| parameterDefault | 54.083 | 48.050 | +11.16% | 11/11 |
| readerAlternatingPaths | 96.150 | 85.400 | +11.18% | 10/11 |
| bodyAsResource | 360.267 | 319.883 | +11.21% | 11/11 |
| languagesCached | 85.250 | 75.584 | +11.34% | 11/11 |
| stream-toArray | 622.966 | 551.834 | +11.42% | 11/11 |
| mimeList | 71.284 | 63.100 | +11.48% | 11/11 |
| false-toArray | 506.900 | 447.783 | +11.66% | 11/11 |
| statusCustomForbidden | 39.067 | 34.500 | +11.69% | 11/11 |
| limit timestamps 4 | 1,059.166 | 935.316 | +11.69% | 11/11 |
| matchOverrideMixed | 327.867 | 289.367 | +11.74% | 11/11 |
| readerInheritedPath | 44.767 | 39.483 | +11.80% | 11/11 |
| null-toArray | 513.383 | 451.934 | +11.97% | 11/11 |
| short-toArray | 528.467 | 464.700 | +12.07% | 11/11 |
| matchMissing | 89.350 | 78.567 | +12.07% | 11/11 |
| cloneThenWrite | 817.900 | 718.683 | +12.13% | 11/11 |
| serverMissing | 49.250 | 43.250 | +12.18% | 10/11 |
| statusJsonMissing | 40.217 | 35.317 | +12.18% | 10/11 |
| inheritedDirectiveHas | 53.234 | 46.617 | +12.43% | 11/11 |
| scalar-16-mixed | 419.333 | 366.850 | +12.52% | 11/11 |
| virtual 1 | 124.450 | 108.800 | +12.58% | 11/11 |
| fixed sibling | 249.300 | 217.900 | +12.60% | 11/11 |
| mimeUnknown | 63.834 | 55.717 | +12.72% | 10/11 |
| matchScalar | 92.400 | 80.650 | +12.72% | 11/11 |
| responseOk | 39.300 | 34.266 | +12.81% | 11/11 |
| headerEmpty | 67.500 | 58.817 | +12.86% | 11/11 |
| formatWriteString | 79.900 | 69.567 | +12.93% | 11/11 |
| rawDirectiveString | 59.150 | 51.500 | +12.93% | 11/11 |
| scalar-16-latin | 418.416 | 364.200 | +12.96% | 11/11 |
| matchOverridePair | 239.800 | 208.416 | +13.09% | 11/11 |
| readerRequestUri | 42.216 | 36.683 | +13.11% | 11/11 |
| baseCached | 41.884 | 36.384 | +13.13% | 11/11 |
| max-getPayload | 581.117 | 504.467 | +13.19% | 11/11 |
| false-getPayload | 535.650 | 464.767 | +13.23% | 11/11 |
| statusBinaryOk | 39.634 | 34.366 | +13.29% | 11/11 |
| virtual host | 123.134 | 106.667 | +13.37% | 11/11 |
| limit tie 2 | 465.000 | 401.667 | +13.62% | 11/11 |
| statusStreamJsonOk | 39.950 | 34.417 | +13.85% | 11/11 |
| formatListCycle | 187.400 | 161.350 | +13.90% | 11/11 |
| formatWriteList | 69.816 | 60.084 | +13.94% | 11/11 |
| short-getPayload | 555.300 | 477.766 | +13.96% | 11/11 |
| bodyScalarPayload | 597.650 | 514.183 | +13.97% | 11/11 |
| scalar-64-mixed | 455.933 | 392.183 | +13.98% | 11/11 |
| globalsParseFallback | 1,821.967 | 1,565.384 | +14.08% | 11/11 |
| readerCharsets | 51.933 | 44.617 | +14.09% | 10/11 |
| stackCreateEmpty | 79.950 | 68.650 | +14.13% | 11/11 |
| readerInheritedMethod | 50.450 | 43.316 | +14.14% | 11/11 |
| preferredNewRoute | 772.666 | 662.550 | +14.25% | 11/11 |
| rawDirectiveMiss | 45.500 | 39.000 | +14.29% | 11/11 |
| statusReassigned | 83.050 | 71.183 | +14.29% | 11/11 |
| stream-getPayload | 654.817 | 560.316 | +14.43% | 11/11 |
| rawDirectiveHit | 52.850 | 45.167 | +14.54% | 11/11 |
| formatCycle | 201.950 | 172.550 | +14.56% | 11/11 |
| policyPrivate | 100.550 | 85.816 | +14.65% | 10/11 |
| stackMain0 | 40.550 | 34.583 | +14.71% | 11/11 |
| localeChildPreserved | 63.783 | 54.234 | +14.97% | 11/11 |
| header render | 274.550 | 233.300 | +15.02% | 11/11 |
| null-getPayload | 543.350 | 461.634 | +15.04% | 11/11 |
| scalar-16-ascii | 428.983 | 364.167 | +15.11% | 11/11 |
| stackClone | 110.567 | 93.767 | +15.19% | 11/11 |
| renderHeadersEmpty | 81.900 | 69.400 | +15.26% | 11/11 |
| languageFirst | 77.867 | 65.933 | +15.33% | 11/11 |
| fixed root | 175.800 | 148.850 | +15.33% | 11/11 |
| duplicateServer | 1,437.566 | 1,216.900 | +15.35% | 11/11 |
| alternating hosts | 228.933 | 193.334 | +15.55% | 11/11 |
| missingStackSession | 350.717 | 296.167 | +15.55% | 11/11 |
| bodyForm | 118.250 | 99.650 | +15.73% | 11/11 |
| limit tie 4 | 944.934 | 793.916 | +15.98% | 11/11 |
| factoryInheritedReference | 154.383 | 129.667 | +16.01% | 11/11 |
| localePreserved | 63.984 | 53.700 | +16.07% | 11/11 |
| globalsEmpty | 1,149.017 | 964.133 | +16.09% | 11/11 |
| popEmpty | 40.834 | 34.183 | +16.29% | 11/11 |
| languageAbsent | 73.650 | 61.650 | +16.29% | 11/11 |
| limit ordinary 2 | 437.117 | 365.133 | +16.47% | 11/11 |
| limit peek 2 | 434.350 | 362.633 | +16.51% | 11/11 |
| limit peek 4 | 824.650 | 688.150 | +16.55% | 11/11 |
| mimeEmpty | 56.067 | 46.683 | +16.74% | 11/11 |
| limit ordinary 4 | 815.617 | 678.733 | +16.78% | 11/11 |
| limit reset 1 | 90.700 | 75.350 | +16.92% | 11/11 |
| readerTypes | 59.734 | 49.584 | +16.99% | 11/11 |
| computedDirectiveString | 58.333 | 48.400 | +17.03% | 11/11 |
| policyHasMaxAge | 55.000 | 45.600 | +17.09% | 10/11 |
| parameterMap | 43.883 | 36.366 | +17.13% | 11/11 |
| limit timestamps 16 | 3,535.450 | 2,924.650 | +17.28% | 11/11 |
| limit tie 16 | 3,783.450 | 3,128.834 | +17.30% | 11/11 |
| safeCached | 41.933 | 34.650 | +17.37% | 11/11 |
| limit tie 64 | 15,041.667 | 12,403.267 | +17.54% | 11/11 |
| safePlainCached | 42.050 | 34.650 | +17.60% | 11/11 |
| limit blocked 2 | 405.966 | 334.350 | +17.64% | 11/11 |
| stack empty | 39.600 | 32.583 | +17.72% | 11/11 |
| rawDirectiveNumeric | 55.483 | 45.650 | +17.72% | 11/11 |
| inputMap | 45.083 | 37.000 | +17.93% | 11/11 |
| pushPop | 97.383 | 79.866 | +17.99% | 11/11 |
| methodCached | 45.467 | 37.250 | +18.07% | 11/11 |
| pushPopNested | 98.383 | 80.484 | +18.19% | 11/11 |
| languagesEmpty | 48.800 | 39.917 | +18.20% | 11/11 |
| relativeSame | 81.984 | 67.017 | +18.26% | 11/11 |
| inheritedPopEmpty | 41.350 | 33.750 | +18.38% | 11/11 |
| statusCustomEmpty | 42.050 | 34.300 | +18.43% | 11/11 |
| fieldList | 104.700 | 85.283 | +18.55% | 11/11 |
| readerIntendedAndReal | 154.700 | 125.900 | +18.62% | 11/11 |
| inheritedEmpty | 41.800 | 34.017 | +18.62% | 11/11 |
| inheritedDirectiveGet | 60.166 | 48.933 | +18.67% | 11/11 |
| policyNoDirective | 51.133 | 41.533 | +18.77% | 11/11 |
| stackAliasedPushPop | 100.250 | 81.416 | +18.79% | 11/11 |
| factoryInherited | 154.083 | 125.000 | +18.87% | 11/11 |
| routeInherited | 48.750 | 39.450 | +19.08% | 11/11 |
| replyMap | 274.850 | 221.983 | +19.23% | 11/11 |
| responseEmpty | 42.600 | 34.400 | +19.25% | 11/11 |
| limit peek 16 | 3,203.067 | 2,585.200 | +19.29% | 11/11 |
| createGetMerge | 3,221.883 | 2,600.050 | +19.30% | 11/11 |
| statusAlternating | 105.433 | 84.900 | +19.48% | 11/11 |
| pushPopDeep | 99.217 | 79.883 | +19.49% | 11/11 |
| inputInitial | 72.984 | 58.600 | +19.71% | 11/11 |
| context fragment | 389.900 | 312.766 | +19.78% | 11/11 |
| matchGroup | 153.316 | 122.817 | +19.89% | 11/11 |
| limit reset 2 | 109.567 | 87.700 | +19.96% | 11/11 |
| limit ordinary 16 | 3,204.167 | 2,559.967 | +20.11% | 11/11 |
| limit timestamps 64 | 13,440.883 | 10,735.300 | +20.13% | 11/11 |
| context | 363.183 | 289.700 | +20.23% | 11/11 |
| header combine | 188.217 | 149.916 | +20.35% | 10/11 |
| limit ordinary 64 | 12,680.717 | 10,092.567 | +20.41% | 11/11 |
| rawDirectiveFlag | 53.900 | 42.866 | +20.47% | 10/11 |
| statusCustomClient | 44.416 | 35.233 | +20.68% | 11/11 |
| readerEncodings | 62.350 | 49.433 | +20.72% | 11/11 |
| inheritedClone | 115.283 | 91.383 | +20.73% | 11/11 |
| previousAbsent | 60.533 | 47.900 | +20.87% | 11/11 |
| suffixNull | 36.484 | 28.850 | +20.92% | 11/11 |
| localeChildExplicit | 109.200 | 86.317 | +20.96% | 11/11 |
| localeChildDefault | 111.784 | 88.317 | +20.99% | 11/11 |
| referencedSessionFactory | 153.784 | 121.384 | +21.07% | 11/11 |
| localeChangingExplicit | 184.450 | 145.584 | +21.07% | 11/11 |
| emptySessionInitialized | 46.516 | 36.683 | +21.14% | 11/11 |
| matchPrefix | 146.250 | 115.133 | +21.28% | 11/11 |
| localeSetPreserved | 49.200 | 38.633 | +21.48% | 11/11 |
| responseSuccess | 44.017 | 34.534 | +21.54% | 11/11 |
| localeExplicit | 110.717 | 86.766 | +21.63% | 10/11 |
| computedDirectiveAbsent | 48.783 | 38.200 | +21.69% | 10/11 |
| routeExplicitDefault | 48.517 | 37.966 | +21.75% | 10/11 |
| stackSparseClone | 119.250 | 93.167 | +21.87% | 11/11 |
| limit peek 64 | 12,734.433 | 9,945.800 | +21.90% | 11/11 |
| factoryRequest | 151.667 | 118.333 | +21.98% | 11/11 |
| serverOne | 139.800 | 109.017 | +22.02% | 11/11 |
| rawDirectiveAbsent | 49.217 | 38.367 | +22.05% | 11/11 |
| duplicateAll | 2,006.117 | 1,559.233 | +22.28% | 11/11 |
| scalar-64-latin | 453.616 | 352.567 | +22.28% | 11/11 |
| fieldMissing | 85.383 | 66.350 | +22.29% | 10/11 |
| localeDefault | 113.333 | 88.017 | +22.34% | 11/11 |
| localeChangingDefault | 188.533 | 146.316 | +22.39% | 11/11 |
| statusStreamSuccess | 44.417 | 34.384 | +22.59% | 11/11 |
| mimeJson | 78.183 | 60.483 | +22.64% | 11/11 |
| statusCustomInvalid | 44.450 | 34.350 | +22.72% | 11/11 |
| statusEarlyHints | 45.733 | 35.284 | +22.85% | 11/11 |
| statusGetter | 44.767 | 34.533 | +22.86% | 11/11 |
| responseClient | 44.850 | 34.550 | +22.97% | 11/11 |
| sessionAbsent | 45.833 | 35.300 | +22.98% | 11/11 |
| statusCustomServer | 45.000 | 34.650 | +23.00% | 11/11 |
| renderLarge | 862.817 | 663.900 | +23.05% | 11/11 |
| computedDirectiveFlag | 49.417 | 38.000 | +23.10% | 11/11 |
| responseServer | 44.933 | 34.550 | +23.11% | 11/11 |
| routeFormatCached | 48.850 | 37.484 | +23.27% | 11/11 |
| preferredRoute | 53.100 | 40.716 | +23.32% | 11/11 |
| responseRedirectClass | 44.766 | 34.317 | +23.34% | 11/11 |
| globalsBinary | 1,477.434 | 1,130.800 | +23.46% | 11/11 |
| responseInvalid | 45.083 | 34.500 | +23.47% | 11/11 |
| policySetVary | 1,053.067 | 805.600 | +23.50% | 11/11 |
| scalar-64-escaped | 588.966 | 450.150 | +23.57% | 11/11 |
| fileEmpty | 112.016 | 85.500 | +23.67% | 10/11 |
| inheritedBagGet | 56.400 | 43.017 | +23.73% | 11/11 |
| factoryAlternating | 361.766 | 275.583 | +23.82% | 11/11 |
| parameterNull | 54.867 | 41.783 | +23.85% | 11/11 |
| globalsReference | 1,483.767 | 1,129.800 | +23.86% | 11/11 |
| globalsPost | 1,482.316 | 1,124.600 | +24.13% | 11/11 |
| createGetParams | 2,859.850 | 2,160.900 | +24.44% | 11/11 |
| methodDefault | 80.783 | 61.016 | +24.47% | 11/11 |
| mimeRegistered | 78.250 | 59.100 | +24.47% | 11/11 |
| globalsDerived | 1,477.883 | 1,115.617 | +24.51% | 11/11 |
| globalsStore | 1,468.883 | 1,108.266 | +24.55% | 11/11 |
| limit blocked 4 | 765.467 | 577.334 | +24.58% | 11/11 |
| globalsLower | 1,482.800 | 1,117.733 | +24.62% | 11/11 |
| statusRedirectClass | 45.500 | 34.283 | +24.65% | 11/11 |
| bodyHandle | 73.100 | 54.767 | +25.08% | 11/11 |
| factoryOther | 285.484 | 213.634 | +25.17% | 11/11 |
| methodMixed | 97.033 | 72.600 | +25.18% | 11/11 |
| float-toArray | 616.666 | 461.333 | +25.19% | 11/11 |
| factoryMatch | 287.083 | 214.650 | +25.23% | 11/11 |
| localeSetExplicit | 93.916 | 70.066 | +25.39% | 11/11 |
| bodyStream | 159.600 | 119.066 | +25.40% | 11/11 |
| parameterNullArray | 58.150 | 43.350 | +25.45% | 11/11 |
| override list invalid | 299.300 | 222.817 | +25.55% | 11/11 |
| renderNewList | 2,524.467 | 1,879.216 | +25.56% | 11/11 |
| requestEmpty | 1,083.783 | 804.516 | +25.77% | 11/11 |
| virtual 2 | 242.900 | 180.234 | +25.80% | 11/11 |
| stackSparseCurrent | 51.567 | 38.233 | +25.86% | 11/11 |
| stackMain32 | 52.283 | 38.700 | +25.98% | 11/11 |
| safeNewPlain | 1,236.900 | 914.633 | +26.05% | 11/11 |
| preferredAccept | 54.017 | 39.883 | +26.17% | 11/11 |
| preferredInherited | 53.000 | 39.116 | +26.20% | 11/11 |
| localeNew | 1,166.783 | 861.117 | +26.20% | 11/11 |
| inputMissingArray | 61.400 | 45.216 | +26.36% | 11/11 |
| inheritedBagAll | 56.567 | 41.550 | +26.55% | 11/11 |
| stackMain2 | 53.117 | 39.000 | +26.58% | 11/11 |
| serverValue | 55.233 | 40.550 | +26.58% | 11/11 |
| stackSparseMain | 53.684 | 39.383 | +26.64% | 11/11 |
| responseHeadersNew | 1,177.900 | 862.450 | +26.78% | 11/11 |
| inheritedSessionPresent | 48.767 | 35.683 | +26.83% | 11/11 |
| stack main | 54.300 | 39.700 | +26.89% | 11/11 |
| parameterReference | 55.833 | 40.767 | +26.98% | 11/11 |
| localeNewExplicit | 1,286.300 | 937.883 | +27.09% | 11/11 |
| localeSetDefault | 96.700 | 70.483 | +27.11% | 11/11 |
| stackMain1 | 53.833 | 39.133 | +27.31% | 11/11 |
| responseNewJson | 3,452.267 | 2,505.950 | +27.41% | 11/11 |
| sessionLazy | 48.916 | 35.450 | +27.53% | 11/11 |
| networkTrusted | 104.350 | 75.616 | +27.54% | 11/11 |
| routeFormatNew | 1,142.884 | 827.600 | +27.59% | 11/11 |
| localeTwoRequests | 273.484 | 197.950 | +27.62% | 11/11 |
| responseSharedAge | 115.383 | 83.317 | +27.79% | 11/11 |
| stackCurrent1 | 54.950 | 39.650 | +27.84% | 11/11 |
| alternating paths | 272.284 | 196.283 | +27.91% | 11/11 |
| inputArray | 57.166 | 41.200 | +27.93% | 11/11 |
| methodReset | 153.066 | 110.066 | +28.09% | 11/11 |
| parameterValue | 58.016 | 41.650 | +28.21% | 11/11 |
| factoryStack | 218.233 | 156.667 | +28.21% | 11/11 |
| sessionPresent | 49.167 | 35.033 | +28.75% | 11/11 |
| bodyBinary | 58.350 | 41.533 | +28.82% | 10/11 |
| policyRevalidate | 68.850 | 48.950 | +28.90% | 11/11 |
| bodyZero | 58.333 | 41.467 | +28.91% | 11/11 |
| preferredFreshRoute | 1,173.983 | 834.450 | +28.92% | 11/11 |
| stackParent32 | 54.817 | 38.900 | +29.04% | 11/11 |
| etagsEmpty | 160.284 | 113.583 | +29.14% | 11/11 |
| duplicateFile | 1,884.017 | 1,333.717 | +29.21% | 11/11 |
| stackSparseParent | 57.783 | 40.884 | +29.25% | 11/11 |
| factoryNested | 219.283 | 155.116 | +29.26% | 11/11 |
| parameterArray | 58.034 | 40.983 | +29.38% | 11/11 |
| stackCurrent2 | 55.650 | 39.250 | +29.47% | 11/11 |
| stackParent1 | 51.850 | 36.567 | +29.48% | 11/11 |
| stackParent2 | 55.650 | 39.200 | +29.56% | 11/11 |
| fixed fragment | 356.966 | 251.166 | +29.64% | 11/11 |
| createEncoded | 3,079.083 | 2,163.000 | +29.75% | 11/11 |
| virtual path | 140.000 | 98.316 | +29.77% | 11/11 |
| float-getPayload | 665.900 | 467.050 | +29.86% | 11/11 |
| createPost | 3,093.416 | 2,169.400 | +29.87% | 11/11 |
| inheritedSubrequest | 172.050 | 120.567 | +29.92% | 11/11 |
| limit blocked 16 | 2,892.717 | 2,024.783 | +30.00% | 11/11 |
| virtual 4 | 464.000 | 324.500 | +30.06% | 11/11 |
| bodyEmpty | 58.500 | 40.900 | +30.09% | 11/11 |
| scalar-64-ascii | 500.466 | 349.600 | +30.15% | 11/11 |
| stackRequestSubclass | 57.183 | 39.917 | +30.19% | 11/11 |
| inheritedMain | 53.650 | 37.400 | +30.29% | 11/11 |
| renderNewInput | 2,450.400 | 1,707.917 | +30.30% | 11/11 |
| stackAliasedArray | 54.800 | 38.184 | +30.32% | 11/11 |
| etagsPresent | 271.183 | 188.333 | +30.55% | 11/11 |
| virtual 32 attributes | 2,549.634 | 1,768.267 | +30.65% | 11/11 |
| inheritedCurrent | 56.050 | 38.866 | +30.66% | 11/11 |
| stackCurrent32 | 54.817 | 38.000 | +30.68% | 11/11 |
| bodyString | 59.517 | 41.233 | +30.72% | 11/11 |
| object-16-escaped | 274.883 | 189.950 | +30.90% | 11/11 |
| limit blocked 64 | 11,296.433 | 7,798.683 | +30.96% | 11/11 |
| inheritedSessionDeferred | 59.900 | 41.350 | +30.97% | 11/11 |
| object-64-mixed | 281.200 | 194.083 | +30.98% | 11/11 |
| createPatch | 2,732.750 | 1,885.834 | +30.99% | 11/11 |
| responseNewStatus | 327.650 | 225.984 | +31.03% | 11/11 |
| basePlain | 129.617 | 89.217 | +31.17% | 11/11 |
| globalsFiles | 2,200.633 | 1,510.750 | +31.35% | 11/11 |
| fieldLong | 411.917 | 282.734 | +31.36% | 11/11 |
| baseScript | 135.483 | 92.917 | +31.42% | 11/11 |
| stackAliasedEntry | 58.866 | 40.200 | +31.71% | 11/11 |
| responseHeadersCase | 357.134 | 243.067 | +31.94% | 11/11 |
| stackParent0 | 49.500 | 33.684 | +31.95% | 11/11 |
| previousOther | 181.916 | 123.700 | +32.00% | 11/11 |
| inheritedParent | 56.317 | 38.067 | +32.41% | 11/11 |
| createRoot | 2,694.384 | 1,820.933 | +32.42% | 11/11 |
| inheritedSessionGet | 56.917 | 38.433 | +32.47% | 11/11 |
| createQuery | 3,435.883 | 2,318.100 | +32.53% | 11/11 |
| headerOne | 174.816 | 117.833 | +32.60% | 11/11 |
| stackCurrent0 | 50.850 | 34.267 | +32.61% | 11/11 |
| fieldNumeric | 102.684 | 69.150 | +32.66% | 11/11 |
| previousNullCookie | 180.983 | 121.866 | +32.66% | 11/11 |
| createNetwork | 3,030.284 | 2,037.234 | +32.77% | 11/11 |
| createAbsolute | 3,379.500 | 2,269.300 | +32.85% | 11/11 |
| policyImmutable | 72.716 | 48.717 | +33.00% | 11/11 |
| jsonImmutable | 72.183 | 48.333 | +33.04% | 11/11 |
| createPort | 3,508.850 | 2,348.350 | +33.07% | 11/11 |
| responseMutable | 68.316 | 45.650 | +33.18% | 11/11 |
| formatResetChild | 64.700 | 43.233 | +33.18% | 11/11 |
| fieldLower | 104.367 | 69.600 | +33.31% | 11/11 |
| createAuth | 3,853.317 | 2,564.283 | +33.45% | 11/11 |
| limit reset 4 | 162.484 | 108.117 | +33.46% | 11/11 |
| previousMatch | 184.434 | 122.633 | +33.51% | 11/11 |
| formatReset | 65.267 | 43.383 | +33.53% | 11/11 |
| fieldContains | 117.583 | 78.000 | +33.66% | 11/11 |
| bodyNewRequest | 1,813.584 | 1,202.417 | +33.70% | 11/11 |
| createPortRoot | 3,210.883 | 2,128.083 | +33.72% | 11/11 |
| fieldEmpty | 110.400 | 72.866 | +34.00% | 11/11 |
| routeReset | 103.817 | 68.400 | +34.11% | 11/11 |
| scalar-256-latin | 582.534 | 383.767 | +34.12% | 11/11 |
| xmlHttpEmpty | 142.283 | 93.617 | +34.20% | 11/11 |
| createIpv6 | 3,115.683 | 2,049.217 | +34.23% | 11/11 |
| stackLifecycle | 289.917 | 190.600 | +34.26% | 11/11 |
| xmlHttpHeader | 145.133 | 95.283 | +34.35% | 11/11 |
| sessionDeferred | 56.817 | 37.283 | +34.38% | 11/11 |
| sessionGet | 57.417 | 37.650 | +34.43% | 11/11 |
| policyLastModified | 1,421.000 | 929.200 | +34.61% | 11/11 |
| createFragment | 3,416.183 | 2,228.850 | +34.76% | 11/11 |
| policyDefaultJson | 4,311.467 | 2,810.567 | +34.81% | 11/11 |
| virtual 8 | 917.566 | 597.984 | +34.83% | 11/11 |
| matchEarly | 139.366 | 90.816 | +34.84% | 11/11 |
| referencedSessionGet | 58.150 | 37.767 | +35.05% | 11/11 |
| readerInheritedCacheable | 62.950 | 40.800 | +35.19% | 11/11 |
| override list last invalid | 345.767 | 223.316 | +35.41% | 11/11 |
| scalar-256-mixed | 617.800 | 398.266 | +35.53% | 11/11 |
| namedSessionInitialized | 63.233 | 40.750 | +35.56% | 11/11 |
| methodCacheable | 61.650 | 39.700 | +35.60% | 11/11 |
| matchMiss | 140.550 | 90.366 | +35.71% | 11/11 |
| factoryDeferred | 84.550 | 54.333 | +35.74% | 11/11 |
| responseHeadersSend | 385.300 | 247.400 | +35.79% | 11/11 |
| methodFirstPredicate | 170.183 | 109.150 | +35.86% | 11/11 |
| matchRoute | 149.550 | 95.683 | +36.02% | 11/11 |
| renderNewEmpty | 2,164.367 | 1,384.250 | +36.04% | 11/11 |
| suffixOther | 58.916 | 37.600 | +36.18% | 11/11 |
| previousNoCookie | 84.616 | 54.000 | +36.18% | 11/11 |
| object-16-mixed | 248.783 | 158.483 | +36.30% | 11/11 |
| stackCreate | 221.083 | 140.833 | +36.30% | 11/11 |
| virtual 16 | 1,872.117 | 1,191.767 | +36.34% | 11/11 |
| fieldNull | 112.384 | 71.450 | +36.42% | 11/11 |
| object-16-latin | 246.383 | 156.400 | +36.52% | 11/11 |
| path | 145.650 | 92.400 | +36.56% | 11/11 |
| queryEmpty | 98.817 | 62.666 | +36.58% | 11/11 |
| methodSafe | 62.367 | 39.500 | +36.67% | 11/11 |
| fieldAbsent | 95.567 | 60.333 | +36.87% | 11/11 |
| fieldStrict | 117.483 | 74.167 | +36.87% | 11/11 |
| fieldPresent | 106.950 | 67.466 | +36.92% | 11/11 |
| policyGetDate | 1,446.183 | 912.000 | +36.94% | 11/11 |
| newPlainPath | 1,960.917 | 1,233.700 | +37.09% | 11/11 |
| fieldBinary | 111.316 | 70.016 | +37.10% | 11/11 |
| referencedSessionPresent | 59.850 | 37.600 | +37.18% | 11/11 |
| routeFormatAbsent | 81.666 | 51.300 | +37.18% | 11/11 |
| sessionInitialized | 59.200 | 37.183 | +37.19% | 11/11 |
| virtual 32 | 3,802.900 | 2,387.534 | +37.22% | 11/11 |
| methodIdempotent | 63.167 | 39.366 | +37.68% | 11/11 |
| policyNoVary | 145.100 | 90.383 | +37.71% | 11/11 |
| uriCheck_many | 6,027.850 | 3,749.333 | +37.80% | 11/11 |
| methodUncacheable | 61.384 | 38.083 | +37.96% | 11/11 |
| virtual 24 | 2,830.084 | 1,753.600 | +38.04% | 11/11 |
| responseMaxAge | 146.600 | 90.750 | +38.10% | 11/11 |
| fieldGet | 115.933 | 71.717 | +38.14% | 11/11 |
| virtual 64 | 7,972.116 | 4,912.950 | +38.37% | 11/11 |
| target empty | 155.867 | 95.950 | +38.44% | 11/11 |
| virtual 48 | 5,681.267 | 3,490.833 | +38.56% | 11/11 |
| statusUnknown | 103.733 | 63.683 | +38.61% | 11/11 |
| one attribute | 151.784 | 93.150 | +38.63% | 11/11 |
| object-16-ascii | 254.750 | 155.850 | +38.82% | 11/11 |
| fieldDefault | 106.917 | 65.300 | +38.92% | 11/11 |
| header render quoted | 345.567 | 210.783 | +39.00% | 11/11 |
| bodyNoPayload | 180.350 | 109.916 | +39.05% | 11/11 |
| bodyCollection | 26,446.100 | 16,106.183 | +39.10% | 11/11 |
| replyList | 136.767 | 82.950 | +39.35% | 11/11 |
| bodyNested | 548.550 | 332.650 | +39.36% | 11/11 |
| readerInheritedIdempotent | 67.384 | 40.834 | +39.40% | 11/11 |
| renderHeader | 358.700 | 217.283 | +39.42% | 11/11 |
| bodyCollectionPayload | 26,497.284 | 16,020.150 | +39.54% | 11/11 |
| methodReal | 87.350 | 52.800 | +39.55% | 11/11 |
| methodUnsafe | 64.400 | 38.733 | +39.86% | 11/11 |
| methodNonIdempotent | 63.667 | 38.283 | +39.87% | 11/11 |
| limit reset 16 | 401.533 | 240.984 | +39.98% | 11/11 |
| bodyArray | 236.566 | 141.817 | +40.05% | 11/11 |
| serverEmpty | 79.150 | 47.267 | +40.28% | 11/11 |
| bodyStreamPayload | 425.317 | 253.033 | +40.51% | 11/11 |
| matchNumeric | 146.167 | 86.367 | +40.91% | 11/11 |
| bodyNestedPayload | 653.550 | 385.800 | +40.97% | 11/11 |
| networkMissingProtocol | 137.033 | 80.650 | +41.15% | 11/11 |
| methodExact | 72.900 | 42.833 | +41.24% | 11/11 |
| bodyStreamJson | 316.816 | 185.817 | +41.35% | 11/11 |
| stackAlternating | 167.534 | 97.866 | +41.58% | 11/11 |
| responseNoRevalidation | 91.350 | 53.316 | +41.64% | 11/11 |
| statusNamed | 108.083 | 63.000 | +41.71% | 11/11 |
| object-64-escaped | 419.866 | 243.984 | +41.89% | 11/11 |
| responseProxyRevalidate | 97.417 | 56.484 | +42.02% | 11/11 |
| jsonProxyRevalidate | 95.450 | 55.250 | +42.12% | 11/11 |
| scalar-256-escaped | 1,105.200 | 637.900 | +42.28% | 11/11 |
| responsePrepareJson | 4,876.867 | 2,809.283 | +42.40% | 11/11 |
| networkProtocol | 153.217 | 88.067 | +42.52% | 11/11 |
| networkLocal | 127.767 | 73.300 | +42.63% | 11/11 |
| requestServer | 2,119.833 | 1,211.700 | +42.84% | 11/11 |
| uriCheck_middle | 3,340.750 | 1,907.517 | +42.90% | 11/11 |
| limit reset 64 | 1,338.034 | 763.934 | +42.91% | 11/11 |
| routeFormatNull | 79.283 | 45.250 | +42.93% | 11/11 |
| routeEmptyDefault | 80.550 | 45.767 | +43.18% | 11/11 |
| statusBinary | 104.417 | 59.183 | +43.32% | 11/11 |
| bodyPayload | 345.633 | 195.900 | +43.32% | 11/11 |
| renderNewBody | 3,595.234 | 2,036.100 | +43.37% | 11/11 |
| networkMissingIp | 159.350 | 90.117 | +43.45% | 11/11 |
| uriCheck_last | 3,362.000 | 1,892.167 | +43.72% | 11/11 |
| serverBasic | 758.917 | 426.566 | +43.79% | 11/11 |
| uriNewSigner | 3,122.684 | 1,751.750 | +43.90% | 11/11 |
| uriCheck_encoded | 3,241.050 | 1,814.450 | +44.02% | 11/11 |
| readerInheritedExact | 82.117 | 45.833 | +44.19% | 11/11 |
| readerPredicates | 187.984 | 104.433 | +44.45% | 11/11 |
| policySetNotModified | 1,779.100 | 979.717 | +44.93% | 11/11 |
| statusEmpty | 97.916 | 53.867 | +44.99% | 11/11 |
| policyHasVary | 177.100 | 96.700 | +45.40% | 11/11 |
| responseCustom | 97.850 | 53.416 | +45.41% | 11/11 |
| check | 3,746.050 | 2,029.317 | +45.83% | 11/11 |
| matchAlternate | 295.984 | 160.167 | +45.89% | 11/11 |
| sessionAlternating | 111.883 | 60.333 | +46.07% | 11/11 |
| uriCheck_first | 3,045.350 | 1,635.166 | +46.31% | 11/11 |
| policyEtag | 176.733 | 94.267 | +46.66% | 11/11 |
| networkHttps | 189.684 | 100.833 | +46.84% | 11/11 |
| noCachePragma | 161.350 | 85.733 | +46.87% | 11/11 |
| policyVary | 392.833 | 208.217 | +47.00% | 11/11 |
| methodFold | 83.817 | 44.400 | +47.03% | 11/11 |
| preferredFreshAccept | 4,060.900 | 2,148.183 | +47.10% | 11/11 |
| newProxyScheme | 2,026.816 | 1,071.033 | +47.16% | 11/11 |
| long-toArray | 1,199.750 | 633.916 | +47.16% | 11/11 |
| object-64-latin | 286.483 | 151.317 | +47.18% | 11/11 |
| long-getPayload | 1,221.016 | 644.267 | +47.24% | 11/11 |
| readerNamedPredicate | 85.116 | 44.150 | +48.13% | 11/11 |
| newScheme | 2,708.817 | 1,402.084 | +48.24% | 11/11 |
| uriExactDeadline | 2,949.366 | 1,526.134 | +48.26% | 11/11 |
| responseStatus | 104.517 | 53.717 | +48.60% | 11/11 |
| suffixAbsent | 78.367 | 40.200 | +48.70% | 11/11 |
| replyContains | 153.250 | 78.300 | +48.91% | 11/11 |
| networkSecure | 173.566 | 88.550 | +48.98% | 11/11 |
| networkClients | 199.200 | 101.150 | +49.22% | 11/11 |
| methodForbidden | 290.500 | 147.083 | +49.37% | 11/11 |
| methodPost | 258.934 | 130.983 | +49.41% | 11/11 |
| methodBinary | 83.534 | 42.250 | +49.42% | 11/11 |
| responseHeadersEtag | 1,285.433 | 646.634 | +49.70% | 11/11 |
| networkOff | 174.367 | 87.333 | +49.91% | 11/11 |
| methodOverride | 360.716 | 180.634 | +49.92% | 11/11 |
| suffixJson | 108.767 | 54.200 | +50.17% | 11/11 |
| renderListCookie | 808.183 | 400.317 | +50.47% | 11/11 |
| inputNull | 85.284 | 42.150 | +50.58% | 11/11 |
| createMany | 8,783.633 | 4,331.084 | +50.69% | 11/11 |
| matchLate | 238.317 | 117.283 | +50.79% | 11/11 |
| methodDifferent | 80.183 | 39.433 | +50.82% | 11/11 |
| responseHeadersDate | 932.683 | 457.400 | +50.96% | 11/11 |
| map 1 | 130.250 | 63.817 | +51.00% | 11/11 |
| matchSequence | 747.533 | 364.950 | +51.18% | 11/11 |
| policySessionCookie | 949.867 | 462.350 | +51.32% | 11/11 |
| scalar-1024-latin | 1,089.400 | 530.033 | +51.35% | 11/11 |
| scalar-256-ascii | 756.916 | 367.867 | +51.40% | 11/11 |
| inputDefault | 91.033 | 44.183 | +51.46% | 11/11 |
| methodDispatch | 631.833 | 305.534 | +51.64% | 11/11 |
| responseNewFields | 1,700.566 | 821.950 | +51.67% | 11/11 |
| networkHttp | 193.467 | 93.267 | +51.79% | 11/11 |
| newScriptBase | 3,533.850 | 1,702.000 | +51.84% | 11/11 |
| sessionAlternatingPresence | 120.800 | 57.800 | +52.15% | 11/11 |
| newPlainUri | 4,595.700 | 2,186.133 | +52.43% | 11/11 |
| matchPair | 244.533 | 115.966 | +52.58% | 11/11 |
| renderHeaders | 764.767 | 359.150 | +53.04% | 11/11 |
| replyGet | 153.667 | 71.934 | +53.19% | 11/11 |
| policyAge | 193.266 | 90.234 | +53.31% | 11/11 |
| statusWrite | 91.167 | 42.467 | +53.42% | 11/11 |
| object-256-mixed | 435.916 | 202.983 | +53.44% | 11/11 |
| object-256-escaped | 930.450 | 432.750 | +53.49% | 11/11 |
| preferredNewAccept | 1,876.533 | 871.717 | +53.55% | 11/11 |
| policyNewConditional | 3,630.350 | 1,676.433 | +53.82% | 11/11 |
| statusWriteJson | 90.667 | 41.817 | +53.88% | 11/11 |
| policySetMaxAge | 1,803.150 | 831.517 | +53.89% | 11/11 |
| responseHeadersFields | 1,342.983 | 618.234 | +53.97% | 11/11 |
| replyAlternate | 323.984 | 148.950 | +54.03% | 11/11 |
| statusWriteStream | 91.316 | 41.884 | +54.13% | 11/11 |
| statusWriteRedirect | 91.134 | 41.717 | +54.22% | 11/11 |
| inputValue | 91.450 | 41.816 | +54.27% | 11/11 |
| inputNumeric | 93.033 | 42.483 | +54.34% | 11/11 |
| uriSign_many | 6,729.500 | 3,068.933 | +54.40% | 11/11 |
| responseHeadersExplicit | 2,258.950 | 1,028.416 | +54.47% | 11/11 |
| inputLeadingZero | 93.784 | 42.684 | +54.49% | 11/11 |
| policyRemoveImmutable | 1,637.933 | 744.983 | +54.52% | 11/11 |
| statusWriteChild | 92.366 | 41.933 | +54.60% | 11/11 |
| object-256-latin | 413.383 | 187.583 | +54.62% | 11/11 |
| noCacheEmpty | 154.400 | 70.000 | +54.66% | 11/11 |
| matchMixed | 339.600 | 153.684 | +54.75% | 11/11 |
| object-64-ascii | 325.150 | 146.550 | +54.93% | 11/11 |
| scalar-1024-mixed | 1,194.683 | 536.666 | +55.08% | 11/11 |
| scalar-1024-escaped | 3,173.883 | 1,421.266 | +55.22% | 11/11 |
| replyDefault | 145.583 | 65.150 | +55.25% | 11/11 |
| inputBinary | 90.817 | 40.566 | +55.33% | 11/11 |
| proxyClients | 808.266 | 358.417 | +55.66% | 11/11 |
| override list sparse | 145.516 | 64.466 | +55.70% | 11/11 |
| preferredEmptyDefault | 127.600 | 56.150 | +56.00% | 11/11 |
| renderNewRepeated | 1,045.300 | 458.366 | +56.15% | 11/11 |
| policySetPublic | 1,799.200 | 786.234 | +56.30% | 11/11 |
| networkClient | 194.367 | 84.667 | +56.44% | 11/11 |
| inputCast | 129.084 | 56.117 | +56.53% | 11/11 |
| sessionDeep | 119.083 | 51.683 | +56.60% | 11/11 |
| proxyClient | 844.766 | 365.600 | +56.72% | 11/11 |
| newScriptPath | 3,435.283 | 1,480.650 | +56.90% | 11/11 |
| policyNewJson | 7,540.683 | 3,240.250 | +57.03% | 11/11 |
| matchMalformed | 914.267 | 390.067 | +57.34% | 11/11 |
| languageNewEmpty | 2,082.833 | 887.567 | +57.39% | 11/11 |
| sessionNested | 120.817 | 51.016 | +57.77% | 11/11 |
| object-1024-escaped | 3,020.233 | 1,269.700 | +57.96% | 11/11 |
| sessionMain | 120.234 | 50.533 | +57.97% | 11/11 |
| expression context | 946.350 | 396.433 | +58.11% | 11/11 |
| globalsHeaders | 6,956.700 | 2,908.400 | +58.19% | 11/11 |
| statusChanging | 175.500 | 72.966 | +58.42% | 11/11 |
| headerInitial | 597.600 | 248.217 | +58.46% | 11/11 |
| matchPlain | 905.366 | 375.166 | +58.56% | 11/11 |
| formatContentProblem | 614.600 | 253.767 | +58.71% | 11/11 |
| policyConditionalHit | 2,378.433 | 977.866 | +58.89% | 11/11 |
| proxyHost | 1,027.217 | 421.383 | +58.98% | 11/11 |
| matchExpressions | 1,816.034 | 743.484 | +59.06% | 11/11 |
| serverMany | 2,210.217 | 897.450 | +59.40% | 11/11 |
| serverHeaders | 524.867 | 212.316 | +59.55% | 11/11 |
| matchBinary | 902.800 | 364.533 | +59.62% | 11/11 |
| responseHeadersRender | 1,062.550 | 428.650 | +59.66% | 11/11 |
| statusWriteAlternating | 497.500 | 200.217 | +59.76% | 11/11 |
| matchEncoded | 923.434 | 371.467 | +59.77% | 11/11 |
| preferredMissing | 128.367 | 51.400 | +59.96% | 11/11 |
| replyPresent | 168.184 | 66.467 | +60.48% | 11/11 |
| formatContentMissing | 589.450 | 232.183 | +60.61% | 11/11 |
| policyValidator | 194.534 | 76.533 | +60.66% | 11/11 |
| rotated | 5,741.166 | 2,258.217 | +60.67% | 11/11 |
| object-8192-escaped | 22,609.117 | 8,892.550 | +60.67% | 11/11 |
| suffixParams | 141.534 | 55.500 | +60.79% | 11/11 |
| scalar-3968-escaped | 11,127.500 | 4,359.383 | +60.82% | 11/11 |
| object-3968-escaped | 11,065.383 | 4,315.083 | +61.00% | 11/11 |
| replyMissing | 164.167 | 63.733 | +61.18% | 11/11 |
| proxyScheme | 814.450 | 315.600 | +61.25% | 11/11 |
| proxySecure | 780.700 | 302.233 | +61.29% | 11/11 |
| newScriptUri | 6,279.583 | 2,430.884 | +61.29% | 11/11 |
| scalar-8192-escaped | 22,645.133 | 8,749.250 | +61.36% | 11/11 |
| newProxyClient | 3,031.367 | 1,170.550 | +61.39% | 11/11 |
| renderRepeated | 780.883 | 300.433 | +61.53% | 11/11 |
| override list empty | 92.067 | 35.417 | +61.53% | 11/11 |
| responseCookieHeaders | 1,878.517 | 713.783 | +62.00% | 11/11 |
| target varying age | 3,896.500 | 1,475.117 | +62.14% | 11/11 |
| statusRedirectOther | 191.967 | 72.617 | +62.17% | 11/11 |
| policyDefaultHtml | 3,812.350 | 1,434.400 | +62.37% | 11/11 |
| renderNestedCookie | 805.384 | 302.400 | +62.45% | 11/11 |
| object-1024-latin | 937.766 | 350.634 | +62.61% | 11/11 |
| policyNewPrivate | 3,706.417 | 1,377.017 | +62.85% | 11/11 |
| responseLocation | 182.417 | 67.400 | +63.05% | 11/11 |
| statusRedirectTarget | 183.234 | 67.166 | +63.34% | 11/11 |
| proxyPort | 867.783 | 317.033 | +63.47% | 11/11 |
| safeNew | 5,911.250 | 2,139.500 | +63.81% | 11/11 |
| object-1024-mixed | 1,027.183 | 370.100 | +63.97% | 11/11 |
| uriForScript | 1,408.317 | 506.933 | +64.00% | 11/11 |
| uriSign_middle | 3,074.450 | 1,095.567 | +64.37% | 11/11 |
| map 2 | 254.016 | 89.916 | +64.60% | 11/11 |
| inputString | 118.583 | 41.900 | +64.67% | 11/11 |
| formatExchange | 1,022.283 | 359.250 | +64.86% | 11/11 |
| formatNull | 449.200 | 156.266 | +65.21% | 11/11 |
| policyConditionalMiss | 929.750 | 323.316 | +65.23% | 11/11 |
| host | 561.467 | 194.467 | +65.36% | 11/11 |
| renderBinary | 496.700 | 171.934 | +65.38% | 11/11 |
| formatJsonApi | 491.550 | 170.084 | +65.40% | 11/11 |
| scalar-3968-latin | 3,069.533 | 1,051.816 | +65.73% | 11/11 |
| responseNewRender | 2,855.517 | 971.000 | +66.00% | 11/11 |
| renderEmpty | 487.467 | 165.717 | +66.00% | 11/11 |
| override list default | 92.550 | 31.433 | +66.04% | 11/11 |
| uriSign_encoded | 2,983.850 | 1,008.967 | +66.19% | 11/11 |
| policyPublic | 274.300 | 92.750 | +66.19% | 11/11 |
| wrong version | 5,666.867 | 1,909.733 | +66.30% | 11/11 |
| uriSign_last | 3,148.483 | 1,059.567 | +66.35% | 11/11 |
| formatJson | 502.650 | 169.016 | +66.37% | 11/11 |
| formatLastAlias | 512.233 | 171.017 | +66.61% | 11/11 |
| object-3968-latin | 3,042.750 | 1,010.283 | +66.80% | 11/11 |
| policyTtl | 310.566 | 102.350 | +67.04% | 11/11 |
| policyExpired | 309.417 | 101.900 | +67.07% | 11/11 |
| target set | 3,667.733 | 1,207.400 | +67.08% | 11/11 |
| object-8192-latin | 6,002.650 | 1,953.150 | +67.46% | 11/11 |
| sibling | 2,039.017 | 646.934 | +68.27% | 10/11 |
| target pair | 15,616.666 | 4,879.834 | +68.75% | 11/11 |
| target remove | 7,794.233 | 2,434.400 | +68.77% | 11/11 |
| uriSign_first | 2,616.517 | 812.917 | +68.93% | 11/11 |
| headerMany | 4,293.617 | 1,325.983 | +69.12% | 11/11 |
| uriPlain | 1,921.400 | 591.317 | +69.22% | 11/11 |
| sign | 3,421.050 | 1,051.100 | +69.28% | 11/11 |
| scalar-8192-latin | 5,906.500 | 1,803.367 | +69.47% | 11/11 |
| newProxyHeader | 7,189.984 | 2,182.017 | +69.65% | 11/11 |
| uriLegacyRotation | 4,328.166 | 1,312.967 | +69.66% | 11/11 |
| networkMissingPort | 308.183 | 93.350 | +69.71% | 11/11 |
| override list one | 121.183 | 36.317 | +70.03% | 11/11 |
| networkIpv6 | 362.300 | 108.283 | +70.11% | 11/11 |
| object-3968-mixed | 3,449.700 | 1,030.983 | +70.11% | 11/11 |
| formatUnknown | 548.867 | 163.917 | +70.14% | 11/11 |
| policyFresh | 327.850 | 97.833 | +70.16% | 11/11 |
| newProxyOrigin | 6,122.483 | 1,817.250 | +70.32% | 11/11 |
| networkCustomPort | 356.134 | 105.683 | +70.32% | 11/11 |
| responseNoAge | 264.400 | 78.450 | +70.33% | 11/11 |
| scalar-3968-mixed | 3,538.116 | 1,049.567 | +70.34% | 11/11 |
| proxyHttpHost | 2,816.633 | 833.333 | +70.41% | 11/11 |
| relative | 459.516 | 135.383 | +70.54% | 11/11 |
| uriScript | 2,619.750 | 770.800 | +70.58% | 11/11 |
| object-256-ascii | 574.467 | 168.850 | +70.61% | 11/11 |
| fallback-toArray | 2,091.400 | 611.516 | +70.76% | 11/11 |
| fallback-getPayload | 2,138.750 | 624.117 | +70.82% | 11/11 |
| formatContentJson | 887.117 | 258.483 | +70.86% | 11/11 |
| responseCookie | 470.784 | 136.617 | +70.98% | 11/11 |
| responsePrepare | 4,298.067 | 1,244.516 | +71.04% | 11/11 |
| uriInvalidSignature | 4,219.866 | 1,214.983 | +71.21% | 11/11 |
| policyNewShared | 3,667.983 | 1,055.383 | +71.23% | 11/11 |
| object-8192-mixed | 6,821.766 | 1,957.883 | +71.30% | 11/11 |
| relativeOutside | 390.600 | 111.200 | +71.53% | 11/11 |
| renderEmptyCookie | 727.516 | 206.200 | +71.66% | 11/11 |
| relativeParent | 384.350 | 108.300 | +71.82% | 11/11 |
| proxyTrusted | 378.483 | 106.100 | +71.97% | 11/11 |
| preferredParseAccept | 8,330.284 | 2,333.150 | +71.99% | 11/11 |
| formatUnknownSuffix | 685.567 | 190.800 | +72.17% | 11/11 |
| formatBinary | 660.267 | 182.450 | +72.37% | 11/11 |
| formatSubtype | 668.500 | 184.583 | +72.39% | 11/11 |
| policyNoTtl | 288.383 | 79.317 | +72.50% | 11/11 |
| uriPort | 2,967.617 | 808.100 | +72.77% | 11/11 |
| policySetPrivate | 2,930.467 | 784.784 | +73.22% | 11/11 |
| map 4 | 497.134 | 131.584 | +73.53% | 11/11 |
| scalar-8192-mixed | 6,947.067 | 1,811.850 | +73.92% | 11/11 |
| policySetSharedMaxAge | 3,204.734 | 831.650 | +74.05% | 11/11 |
| responseCookieRender | 2,013.267 | 520.933 | +74.12% | 11/11 |
| relativeColon | 433.416 | 112.067 | +74.14% | 11/11 |
| uriForPath | 1,794.350 | 463.833 | +74.15% | 11/11 |
| uriEscaped | 3,430.766 | 885.434 | +74.19% | 11/11 |
| networkIpv6Host | 1,027.834 | 263.150 | +74.40% | 11/11 |
| policyNoFresh | 308.417 | 78.750 | +74.47% | 11/11 |
| networkServerPort | 387.616 | 98.617 | +74.56% | 11/11 |
| networkSpoof | 1,622.933 | 400.434 | +75.33% | 11/11 |
| scalar-1024-ascii | 1,800.800 | 438.050 | +75.67% | 11/11 |
| renderScalarCookies | 834.034 | 199.784 | +76.05% | 11/11 |
| override list reference | 161.967 | 38.666 | +76.13% | 11/11 |
| formatExact | 768.067 | 182.100 | +76.29% | 11/11 |
| formatCanonical | 782.316 | 184.500 | +76.42% | 11/11 |
| proxyForwarded | 3,769.583 | 879.734 | +76.66% | 11/11 |
| proxyOrigin | 3,618.033 | 830.883 | +77.03% | 11/11 |
| policyNoValidator | 339.150 | 77.333 | +77.20% | 11/11 |
| formatSuffix | 855.167 | 193.250 | +77.40% | 11/11 |
| fragment | 2,124.934 | 479.850 | +77.42% | 11/11 |
| override list three | 171.550 | 38.717 | +77.43% | 11/11 |
| newUntrusted | 3,778.000 | 851.300 | +77.47% | 11/11 |
| networkPort | 529.067 | 119.183 | +77.47% | 11/11 |
| languageNewIana | 5,690.800 | 1,277.900 | +77.54% | 11/11 |
| preferredUnknown | 686.017 | 152.900 | +77.71% | 11/11 |
| queryFlag | 517.333 | 114.100 | +77.94% | 11/11 |
| override list binary | 192.433 | 42.200 | +78.07% | 11/11 |
| renderBody | 1,233.833 | 269.600 | +78.15% | 11/11 |
| renderMixedCookies | 1,070.934 | 233.984 | +78.15% | 11/11 |
| querySingle | 707.450 | 153.733 | +78.27% | 11/11 |
| map 8 | 970.050 | 208.850 | +78.47% | 11/11 |
| renderNewSorted | 10,053.483 | 2,115.633 | +78.96% | 11/11 |
| relativePeer | 385.984 | 80.466 | +79.15% | 11/11 |
| networkCustomHost | 1,059.050 | 217.867 | +79.43% | 11/11 |
| target quoted | 2,269.767 | 466.300 | +79.46% | 11/11 |
| responseRenderJson | 1,209.783 | 248.483 | +79.46% | 11/11 |
| responseRender | 1,234.033 | 251.100 | +79.65% | 11/11 |
| policySetOptions | 4,587.616 | 929.866 | +79.73% | 11/11 |
| header split | 2,540.950 | 504.850 | +80.13% | 11/11 |
| languageNewList | 12,536.616 | 2,468.633 | +80.31% | 11/11 |
| map 16 | 1,993.383 | 387.267 | +80.57% | 11/11 |
| map 32 | 4,039.350 | 782.134 | +80.64% | 11/11 |
| map 24 | 2,985.117 | 572.700 | +80.81% | 11/11 |
| policyNoValidatorMatch | 668.984 | 128.166 | +80.84% | 11/11 |
| map 48 | 6,021.334 | 1,141.300 | +81.05% | 11/11 |
| languageNewDuplicate | 7,165.500 | 1,341.850 | +81.27% | 11/11 |
| target get | 2,867.600 | 534.884 | +81.35% | 11/11 |
| target alternate | 2,950.850 | 545.233 | +81.52% | 11/11 |
| 32 attributes | 3,000.416 | 553.600 | +81.55% | 11/11 |
| map 64 | 8,467.733 | 1,545.517 | +81.75% | 11/11 |
| target multiple | 2,916.034 | 531.966 | +81.76% | 11/11 |
| queryList | 1,624.050 | 292.533 | +81.99% | 11/11 |
| queryNormalize | 1,072.817 | 192.100 | +82.09% | 11/11 |
| target all | 2,866.167 | 509.666 | +82.22% | 11/11 |
| override list scalar | 242.466 | 42.983 | +82.27% | 11/11 |
| target has | 2,912.400 | 515.866 | +82.29% | 11/11 |
| acceptCharsets | 5,026.016 | 853.850 | +83.01% | 11/11 |
| absolute | 1,758.167 | 290.767 | +83.46% | 11/11 |
| object-1024-ascii | 1,637.283 | 268.200 | +83.62% | 11/11 |
| languageNewChoice | 16,190.584 | 2,629.716 | +83.76% | 11/11 |
| renderSorted | 6,537.284 | 1,054.617 | +83.87% | 11/11 |
| languageNewScript | 9,064.350 | 1,430.650 | +84.22% | 11/11 |
| querySorted | 1,092.750 | 171.333 | +84.32% | 11/11 |
| languageDefault | 955.700 | 145.917 | +84.73% | 11/11 |
| override list many | 1,153.984 | 166.434 | +85.58% | 11/11 |
| readerFirstAccess | 20,033.800 | 2,705.517 | +86.50% | 11/11 |
| networkOrigin | 1,397.400 | 188.434 | +86.52% | 11/11 |
| acceptValues | 7,075.683 | 943.516 | +86.67% | 11/11 |
| queryRepeat | 1,302.150 | 166.566 | +87.21% | 11/11 |
| newForwarded | 17,386.384 | 2,212.933 | +87.27% | 11/11 |
| acceptEncodings | 7,098.616 | 900.017 | +87.32% | 11/11 |
| proxyUntrusted | 3,417.433 | 431.600 | +87.37% | 11/11 |
| scalar-3968-ascii | 5,675.600 | 705.283 | +87.57% | 11/11 |
| networkHttpHost | 1,187.866 | 144.766 | +87.81% | 11/11 |
| object-3968-ascii | 5,599.700 | 680.867 | +87.84% | 11/11 |
| acceptWildcard | 8,125.850 | 942.684 | +88.40% | 11/11 |
| object-8192-ascii | 11,278.917 | 1,246.167 | +88.95% | 11/11 |
| scalar-8192-ascii | 11,262.717 | 1,094.550 | +90.28% | 11/11 |
| languageScriptRegion | 3,195.300 | 184.650 | +94.22% | 11/11 |
| languageScript | 3,581.983 | 204.766 | +94.28% | 11/11 |
| languageMatch | 3,502.100 | 190.534 | +94.56% | 11/11 |
| languageRegion | 3,660.084 | 189.717 | +94.82% | 11/11 |
| languageFallback | 3,895.433 | 197.983 | +94.92% | 11/11 |
| languageParent | 3,849.617 | 194.250 | +94.95% | 11/11 |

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

Config · 2026-12-23 · [`316273f0f6`](https://github.com/taciclei/symfony/commit/316273f0f68982099b2f4e7187910ba34d04d8e2) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-keys.json)

<details>
<summary>All 16 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| config empty | 78.383 | 76.833 | +1.98% | 7/11 |
| config rename | 173.700 | 164.334 | +5.39% | 10/11 |
| config partition | 533.533 | 448.383 | +15.96% | 11/11 |
| config single | 121.450 | 101.400 | +16.51% | 11/11 |
| config long | 10,811.934 | 6,702.884 | +38.00% | 11/11 |
| config negative | 2,814.533 | 1,728.166 | +38.60% | 11/11 |
| config xml | 3,110.684 | 1,580.817 | +49.18% | 11/11 |
| config wrap | 3,004.633 | 1,514.050 | +49.61% | 11/11 |
| config plain | 831.967 | 400.317 | +51.88% | 11/11 |
| config dashes | 2,360.850 | 1,114.200 | +52.81% | 11/11 |
| config normalize | 3,490.650 | 1,642.600 | +52.94% | 11/11 |
| config mixed | 980.700 | 391.150 | +60.12% | 11/11 |
| config binary | 2,305.583 | 879.766 | +61.84% | 11/11 |
| config collisions | 2,856.800 | 1,042.600 | +63.50% | 11/11 |
| config sparse | 974.550 | 336.266 | +65.50% | 11/11 |
| config packed | 1,103.134 | 113.117 | +89.75% | 11/11 |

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

Config · 2026-12-23 · [`316273f0f6`](https://github.com/taciclei/symfony/commit/316273f0f68982099b2f4e7187910ba34d04d8e2) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/config-arrays.json)

<details>
<summary>All 18 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| arrays empty | 49.400 | 47.700 | +3.44% | 8/11 |
| arrays merge empty | 84.634 | 79.633 | +5.91% | 11/11 |
| arrays merge single | 131.633 | 117.817 | +10.50% | 9/11 |
| arrays absent | 68.250 | 60.334 | +11.60% | 11/11 |
| arrays normalize | 486.050 | 417.733 | +14.06% | 11/11 |
| arrays merge auto | 182.534 | 143.650 | +21.30% | 11/11 |
| arrays scalar | 158.033 | 106.933 | +32.33% | 11/11 |
| arrays plural | 134.517 | 87.000 | +35.32% | 11/11 |
| arrays merge public | 935.216 | 596.550 | +36.21% | 11/11 |
| arrays wrap | 173.800 | 109.950 | +36.74% | 11/11 |
| arrays map | 174.400 | 108.950 | +37.53% | 11/11 |
| arrays merge existing | 1,169.516 | 726.450 | +37.88% | 11/11 |
| arrays merge mixed | 1,033.434 | 641.850 | +37.89% | 11/11 |
| arrays list | 163.250 | 96.400 | +40.95% | 11/11 |
| arrays merge new | 798.750 | 451.550 | +43.47% | 11/11 |
| arrays chain | 255.234 | 133.034 | +47.88% | 11/11 |
| arrays many | 3,128.584 | 1,436.067 | +54.10% | 11/11 |
| arrays misses | 572.334 | 170.250 | +70.25% | 11/11 |

</details>

### compile-finalization

DependencyInjection · 2026-12-23 · [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/compile-finalization.json)

<details>
<summary>All 30 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| finalize tracked 4 | 27,274.840 | 21,649.900 | +20.62% | 30/31 |
| finalize tracked 64 | 33,298.859 | 22,926.406 | +31.15% | 31/31 |
| finalize sparse 4 | 1,562.562 | 947.428 | +39.37% | 31/31 |
| finalize removed 4 | 1,660.892 | 982.069 | +40.87% | 31/31 |
| finalize hidden 4 | 1,507.629 | 884.485 | +41.33% | 31/31 |
| finalize numeric 4 | 1,606.776 | 939.448 | +41.53% | 31/31 |
| finalize private 4 | 1,649.383 | 945.435 | +42.68% | 31/31 |
| finalize aliases 4 | 1,627.305 | 923.881 | +43.23% | 31/31 |
| finalize mixed 4 | 1,654.523 | 938.728 | +43.26% | 31/31 |
| finalize public 4 | 1,569.140 | 884.723 | +43.62% | 31/31 |
| finalize tracked 256 | 53,919.188 | 29,648.375 | +45.01% | 31/31 |
| finalize sparse 64 | 4,512.312 | 1,656.891 | +63.28% | 31/31 |
| finalize removed 64 | 6,145.922 | 2,231.125 | +63.70% | 31/31 |
| finalize compile 4 | 288,583.219 | 96,678.375 | +66.50% | 31/31 |
| finalize aliases 64 | 5,842.469 | 1,850.281 | +68.33% | 31/31 |
| finalize removed 256 | 21,705.750 | 6,695.438 | +69.15% | 31/31 |
| finalize numeric 64 | 5,511.047 | 1,604.094 | +70.89% | 31/31 |
| finalize hidden 64 | 3,918.672 | 1,087.984 | +72.24% | 31/31 |
| finalize sparse 256 | 13,979.125 | 3,789.062 | +72.89% | 31/31 |
| finalize mixed 64 | 6,105.500 | 1,572.922 | +74.24% | 31/31 |
| finalize private 64 | 6,246.125 | 1,595.641 | +74.45% | 31/31 |
| finalize public 64 | 4,906.312 | 1,244.797 | +74.63% | 31/31 |
| finalize aliases 256 | 19,221.438 | 4,843.688 | +74.80% | 31/31 |
| finalize compile 64 | 2,533,708.500 | 612,750.000 | +75.82% | 31/31 |
| finalize compile 256 | 9,672,083.500 | 2,231,020.500 | +76.93% | 31/31 |
| finalize numeric 256 | 17,377.562 | 3,523.438 | +79.72% | 31/31 |
| finalize mixed 256 | 20,796.938 | 3,554.688 | +82.91% | 31/31 |
| finalize private 256 | 20,481.812 | 3,463.562 | +83.09% | 31/31 |
| finalize public 256 | 15,572.938 | 2,119.875 | +86.39% | 31/31 |
| finalize hidden 256 | 11,341.188 | 1,487.125 | +86.89% | 31/31 |

</details>

### compile-finalization-preload

DependencyInjection · 2026-12-23 · [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/compile-finalization-preload.json)

<details>
<summary>All 30 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| finalize tracked 4 | 26,586.835 | 20,768.025 | +21.89% | 31/31 |
| finalize tracked 64 | 32,734.375 | 22,812.359 | +30.31% | 31/31 |
| finalize sparse 4 | 1,545.779 | 935.577 | +39.48% | 31/31 |
| finalize removed 4 | 1,629.023 | 971.598 | +40.36% | 31/31 |
| finalize hidden 4 | 1,480.843 | 859.269 | +41.97% | 31/31 |
| finalize aliases 4 | 1,589.597 | 916.053 | +42.37% | 31/31 |
| finalize mixed 4 | 1,625.255 | 926.162 | +43.01% | 31/31 |
| finalize numeric 4 | 1,601.396 | 911.366 | +43.09% | 31/31 |
| finalize private 4 | 1,629.586 | 913.704 | +43.93% | 31/31 |
| finalize public 4 | 1,558.122 | 868.108 | +44.28% | 31/31 |
| finalize tracked 256 | 53,185.000 | 27,416.750 | +48.45% | 30/31 |
| finalize removed 64 | 6,091.125 | 2,187.578 | +64.09% | 31/31 |
| finalize sparse 64 | 4,558.031 | 1,624.328 | +64.36% | 31/31 |
| finalize compile 4 | 285,816.312 | 93,684.844 | +67.22% | 31/31 |
| finalize aliases 64 | 5,827.453 | 1,807.875 | +68.98% | 31/31 |
| finalize numeric 64 | 5,403.750 | 1,661.344 | +69.26% | 31/31 |
| finalize removed 256 | 21,505.188 | 6,591.062 | +69.35% | 31/31 |
| finalize hidden 64 | 3,809.938 | 1,074.203 | +71.81% | 31/31 |
| finalize public 64 | 4,949.844 | 1,274.812 | +74.25% | 31/31 |
| finalize private 64 | 6,117.219 | 1,573.625 | +74.28% | 31/31 |
| finalize mixed 64 | 6,088.562 | 1,549.531 | +74.55% | 31/31 |
| finalize sparse 256 | 13,950.250 | 3,476.688 | +75.08% | 31/31 |
| finalize aliases 256 | 18,838.562 | 4,583.500 | +75.67% | 31/31 |
| finalize compile 64 | 2,523,083.500 | 588,791.500 | +76.66% | 31/31 |
| finalize compile 256 | 9,573,270.500 | 2,165,020.500 | +77.38% | 31/31 |
| finalize numeric 256 | 17,463.625 | 3,700.438 | +78.81% | 31/31 |
| finalize private 256 | 20,336.000 | 3,489.750 | +82.84% | 31/31 |
| finalize mixed 256 | 20,830.688 | 3,377.688 | +83.79% | 31/31 |
| finalize public 256 | 15,349.000 | 2,091.188 | +86.38% | 31/31 |
| finalize hidden 256 | 11,260.438 | 1,276.000 | +88.67% | 31/31 |

</details>

### tracked-definitions

DependencyInjection · 2026-12-23 · [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/tracked-definitions.json)

<details>
<summary>All 40 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| tracking all 1024 | 286,760.500 | 256,843.750 | +10.43% | 27/31 |
| tracking all 64 | 44,488.344 | 36,895.875 | +17.07% | 30/31 |
| tracking all 256 | 96,544.312 | 79,666.750 | +17.48% | 31/31 |
| tracking every16 4 | 27,100.074 | 21,875.086 | +19.28% | 28/31 |
| tracking sparse 4 | 27,087.271 | 21,754.812 | +19.69% | 31/31 |
| tracking first 4 | 27,158.648 | 21,734.459 | +19.97% | 31/31 |
| tracking numeric 4 | 27,055.059 | 21,639.787 | +20.02% | 27/31 |
| tracking all 4 | 28,305.519 | 22,550.403 | +20.33% | 30/31 |
| tracking alternate 64 | 38,953.688 | 31,023.406 | +20.36% | 31/31 |
| tracking alternate 4 | 27,830.926 | 22,081.529 | +20.66% | 30/31 |
| tracking middle 4 | 27,415.931 | 21,698.036 | +20.86% | 30/31 |
| tracking last 4 | 27,291.476 | 21,565.397 | +20.98% | 30/31 |
| tracking alternate 1024 | 198,854.500 | 154,760.500 | +22.17% | 30/31 |
| tracking sparse 64 | 31,216.125 | 24,094.531 | +22.81% | 29/31 |
| tracking alternate 256 | 72,377.500 | 55,770.875 | +22.94% | 31/31 |
| tracking ordinary 4 | 27,073.852 | 20,795.820 | +23.19% | 29/31 |
| tracking numeric 64 | 33,370.469 | 24,456.984 | +26.71% | 29/31 |
| tracking every16 64 | 33,755.906 | 24,600.875 | +27.12% | 31/31 |
| tracking first 64 | 32,841.844 | 23,734.359 | +27.73% | 30/31 |
| tracking last 64 | 32,317.125 | 22,939.469 | +29.02% | 31/31 |
| tracking middle 64 | 32,759.734 | 23,130.109 | +29.39% | 31/31 |
| tracking ordinary 64 | 32,451.078 | 22,871.656 | +29.52% | 29/31 |
| tracking numeric 256 | 48,104.312 | 32,739.562 | +31.94% | 30/31 |
| tracking sparse 256 | 45,830.688 | 30,075.688 | +34.38% | 31/31 |
| tracking compile 4 | 811,260.562 | 509,231.812 | +37.23% | 30/31 |
| tracking every16 256 | 49,903.750 | 30,992.250 | +37.90% | 31/31 |
| tracking middle 256 | 48,276.188 | 27,007.812 | +44.06% | 30/31 |
| tracking ordinary 256 | 47,020.688 | 26,255.062 | +44.16% | 31/31 |
| tracking first 256 | 46,940.000 | 26,013.062 | +44.58% | 31/31 |
| tracking last 256 | 48,294.000 | 26,429.750 | +45.27% | 31/31 |
| tracking numeric 1024 | 116,989.500 | 61,260.500 | +47.64% | 27/31 |
| tracking sparse 1024 | 91,396.000 | 47,219.000 | +48.34% | 29/31 |
| tracking every16 1024 | 126,937.500 | 58,927.000 | +53.58% | 30/31 |
| tracking compile 64 | 2,178,187.500 | 888,500.000 | +59.21% | 30/31 |
| tracking middle 1024 | 107,541.500 | 40,250.250 | +62.57% | 28/31 |
| tracking ordinary 1024 | 104,948.000 | 38,093.750 | +63.70% | 31/31 |
| tracking last 1024 | 107,614.750 | 38,948.000 | +63.81% | 31/31 |
| tracking first 1024 | 115,354.500 | 41,520.750 | +64.01% | 28/31 |
| tracking compile 256 | 6,391,875.000 | 2,063,978.500 | +67.71% | 31/31 |
| tracking compile 1024 | 23,039,208.500 | 6,584,187.500 | +71.42% | 31/31 |

</details>

### tracked-definitions-preload

DependencyInjection · 2026-12-23 · [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f) · PHP 8.5.6 Darwin arm64 NTS · 31 rounds · 4,096 iteration budget · [Samples](performance/tracked-definitions-preload.json)

<details>
<summary>All 40 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| tracking all 1024 | 278,020.750 | 239,312.250 | +13.92% | 30/31 |
| tracking all 256 | 90,437.375 | 75,375.062 | +16.65% | 31/31 |
| tracking all 64 | 41,623.750 | 34,519.562 | +17.07% | 31/31 |
| tracking alternate 1024 | 188,958.500 | 153,281.500 | +18.88% | 31/31 |
| tracking alternate 4 | 26,203.032 | 21,085.978 | +19.53% | 31/31 |
| tracking all 4 | 26,896.313 | 21,580.937 | +19.76% | 31/31 |
| tracking alternate 64 | 36,162.141 | 29,015.031 | +19.76% | 31/31 |
| tracking sparse 4 | 25,692.868 | 20,520.221 | +20.13% | 31/31 |
| tracking numeric 4 | 25,756.999 | 20,528.524 | +20.30% | 31/31 |
| tracking alternate 256 | 66,367.125 | 52,705.812 | +20.58% | 31/31 |
| tracking every16 4 | 25,764.060 | 20,457.932 | +20.60% | 31/31 |
| tracking middle 4 | 25,887.081 | 20,529.571 | +20.70% | 31/31 |
| tracking first 4 | 25,864.695 | 20,508.706 | +20.71% | 31/31 |
| tracking last 4 | 25,875.008 | 20,510.836 | +20.73% | 30/31 |
| tracking ordinary 4 | 25,293.345 | 19,759.433 | +21.88% | 31/31 |
| tracking sparse 64 | 29,662.797 | 22,458.984 | +24.29% | 31/31 |
| tracking every16 64 | 31,154.953 | 23,283.812 | +25.26% | 31/31 |
| tracking numeric 64 | 31,043.594 | 22,767.562 | +26.66% | 31/31 |
| tracking first 64 | 30,339.172 | 21,792.969 | +28.17% | 31/31 |
| tracking last 64 | 30,271.484 | 21,544.203 | +28.83% | 31/31 |
| tracking middle 64 | 30,555.328 | 21,693.453 | +29.00% | 31/31 |
| tracking ordinary 64 | 29,736.984 | 21,009.125 | +29.35% | 31/31 |
| tracking sparse 256 | 40,309.812 | 26,518.250 | +34.21% | 30/31 |
| tracking numeric 256 | 45,171.938 | 28,572.938 | +36.75% | 31/31 |
| tracking compile 4 | 759,856.688 | 471,507.812 | +37.95% | 31/31 |
| tracking every16 256 | 48,101.688 | 28,994.938 | +39.72% | 31/31 |
| tracking middle 256 | 44,276.062 | 24,747.250 | +44.11% | 31/31 |
| tracking last 256 | 44,330.688 | 24,724.000 | +44.23% | 31/31 |
| tracking first 256 | 43,955.750 | 24,471.312 | +44.33% | 31/31 |
| tracking ordinary 256 | 43,750.000 | 24,101.562 | +44.91% | 31/31 |
| tracking sparse 1024 | 84,635.500 | 44,260.500 | +47.70% | 31/31 |
| tracking numeric 1024 | 103,239.250 | 51,031.250 | +50.57% | 31/31 |
| tracking every16 1024 | 112,791.500 | 52,646.250 | +53.32% | 31/31 |
| tracking compile 64 | 2,046,375.000 | 819,354.000 | +59.96% | 31/31 |
| tracking middle 1024 | 98,770.500 | 38,145.750 | +61.38% | 31/31 |
| tracking first 1024 | 97,343.750 | 36,885.250 | +62.11% | 31/31 |
| tracking last 1024 | 99,469.000 | 37,417.000 | +62.38% | 31/31 |
| tracking ordinary 1024 | 97,468.500 | 35,697.750 | +63.38% | 31/31 |
| tracking compile 256 | 6,117,063.000 | 1,954,437.500 | +68.05% | 31/31 |
| tracking compile 1024 | 22,393,687.500 | 6,381,249.500 | +71.50% | 31/31 |

</details>

### container-availability

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-availability.json)

<details>
<summary>All 26 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| init own | 31.436 | 21.739 | +30.85% | 15/15 |
| init self | 34.811 | 22.086 | +36.55% | 15/15 |
| has alias | 45.934 | 27.386 | +40.38% | 15/15 |
| has numeric | 46.797 | 27.884 | +40.42% | 15/15 |
| has shared | 41.554 | 23.609 | +43.19% | 15/15 |
| has binary | 42.143 | 23.683 | +43.80% | 15/15 |
| init missing | 46.959 | 26.046 | +44.53% | 15/15 |
| has own | 44.767 | 24.319 | +45.68% | 15/15 |
| init numeric | 52.124 | 27.461 | +47.32% | 15/15 |
| init alias | 51.040 | 26.832 | +47.43% | 15/15 |
| init lazy | 51.236 | 26.107 | +49.05% | 15/15 |
| init file | 44.617 | 22.660 | +49.21% | 15/15 |
| init shared | 45.861 | 22.951 | +49.96% | 15/15 |
| init binary | 46.299 | 23.040 | +50.24% | 15/15 |
| init method | 44.909 | 22.277 | +50.39% | 15/15 |
| init factory | 44.795 | 22.221 | +50.40% | 15/15 |
| has self | 50.865 | 24.871 | +51.10% | 15/15 |
| init empty | 41.766 | 19.993 | +52.13% | 15/15 |
| init unknown | 49.789 | 22.785 | +54.24% | 15/15 |
| has file | 58.778 | 24.951 | +57.55% | 15/15 |
| has missing | 70.308 | 29.244 | +58.41% | 15/15 |
| has lazy | 78.032 | 29.947 | +61.62% | 15/15 |
| has factory | 67.852 | 25.375 | +62.60% | 15/15 |
| has method | 69.611 | 25.936 | +62.74% | 15/15 |
| has unknown | 74.070 | 26.441 | +64.30% | 15/15 |
| has empty | 65.207 | 21.047 | +67.72% | 15/15 |

</details>

### container-availability-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-availability-preload.json)

<details>
<summary>All 26 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| init own | 31.113 | 27.322 | +12.19% | 15/15 |
| init self | 35.065 | 27.037 | +22.90% | 15/15 |
| has numeric | 46.433 | 33.261 | +28.37% | 15/15 |
| has alias | 45.715 | 32.459 | +29.00% | 15/15 |
| has binary | 41.710 | 29.340 | +29.66% | 15/15 |
| has shared | 41.261 | 28.683 | +30.48% | 15/15 |
| init missing | 47.090 | 31.704 | +32.67% | 15/15 |
| has own | 44.905 | 29.706 | +33.85% | 15/15 |
| init alias | 50.855 | 32.836 | +35.43% | 15/15 |
| init numeric | 51.725 | 33.183 | +35.85% | 15/15 |
| init lazy | 50.948 | 32.324 | +36.55% | 15/15 |
| init shared | 46.058 | 28.497 | +38.13% | 15/15 |
| init file | 44.390 | 27.392 | +38.29% | 15/15 |
| init binary | 46.731 | 28.628 | +38.74% | 15/15 |
| init factory | 44.523 | 27.273 | +38.74% | 15/15 |
| init method | 44.658 | 27.271 | +38.93% | 15/15 |
| has self | 50.512 | 30.175 | +40.26% | 15/15 |
| init empty | 41.647 | 24.562 | +41.02% | 15/15 |
| init unknown | 49.683 | 28.626 | +42.38% | 15/15 |
| has file | 58.756 | 30.118 | +48.74% | 15/15 |
| has missing | 70.469 | 34.766 | +50.66% | 15/15 |
| has lazy | 78.121 | 36.116 | +53.77% | 15/15 |
| has method | 69.313 | 31.426 | +54.66% | 15/15 |
| has factory | 67.944 | 30.770 | +54.71% | 15/15 |
| has unknown | 74.352 | 32.509 | +56.28% | 15/15 |
| has empty | 65.688 | 26.645 | +59.44% | 15/15 |

</details>

### container-service

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-service.json)

<details>
<summary>All 20 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| lazy | 234.596 | 198.598 | +15.34% | 15/15 |
| binary | 35.755 | 30.133 | +15.72% | 15/15 |
| overlap | 35.784 | 30.084 | +15.93% | 15/15 |
| declared | 232.284 | 194.131 | +16.42% | 15/15 |
| shared | 35.997 | 30.016 | +16.61% | 15/15 |
| default declared | 230.804 | 191.011 | +17.24% | 15/15 |
| default shared | 35.911 | 27.586 | +23.18% | 15/15 |
| aliased factory | 102.833 | 77.127 | +25.00% | 15/15 |
| factory | 102.482 | 75.222 | +26.60% | 15/15 |
| numeric | 56.060 | 38.498 | +31.33% | 15/15 |
| alias | 57.670 | 38.045 | +34.03% | 15/15 |
| self | 58.900 | 36.910 | +37.33% | 15/15 |
| default alias | 58.281 | 34.987 | +39.97% | 15/15 |
| own | 59.228 | 32.819 | +44.59% | 15/15 |
| default own | 59.166 | 30.242 | +48.89% | 15/15 |
| missing | 170.302 | 41.354 | +75.72% | 15/15 |
| skipped | 168.616 | 39.681 | +76.47% | 15/15 |
| unknown | 167.058 | 38.768 | +76.79% | 15/15 |
| null | 168.062 | 37.476 | +77.70% | 15/15 |
| empty | 162.624 | 32.299 | +80.14% | 15/15 |

</details>

### container-service-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-service-preload.json)

<details>
<summary>All 20 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| default shared | 35.373 | 35.570 | -0.56% | 6/15 |
| binary | 35.481 | 35.233 | +0.70% | 10/15 |
| shared | 35.483 | 35.226 | +0.73% | 10/15 |
| overlap | 35.665 | 35.204 | +1.29% | 11/15 |
| aliased factory | 102.554 | 89.755 | +12.48% | 15/15 |
| factory | 101.563 | 85.827 | +15.49% | 15/15 |
| lazy | 233.558 | 186.079 | +20.33% | 15/15 |
| missing | 167.262 | 132.727 | +20.65% | 15/15 |
| unknown | 163.899 | 129.575 | +20.94% | 15/15 |
| numeric | 56.334 | 44.184 | +21.57% | 15/15 |
| skipped | 168.224 | 131.896 | +21.59% | 15/15 |
| null | 164.798 | 128.716 | +21.89% | 15/15 |
| declared | 231.233 | 180.438 | +21.97% | 15/15 |
| default declared | 230.295 | 179.228 | +22.17% | 15/15 |
| default alias | 57.419 | 44.628 | +22.28% | 15/15 |
| alias | 57.642 | 44.167 | +23.38% | 15/15 |
| self | 58.330 | 44.294 | +24.06% | 15/15 |
| empty | 159.850 | 121.324 | +24.10% | 15/15 |
| default own | 58.953 | 40.332 | +31.59% | 15/15 |
| own | 59.174 | 39.656 | +32.98% | 15/15 |

</details>

### container-recovery

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 35,500 iteration budget · [Samples](performance/container-recovery.json)

<details>
<summary>All 10 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| long | 1,724.189 | 1,650.353 | +4.28% | 15/15 |
| public | 641.062 | 604.222 | +5.75% | 15/15 |
| both | 661.784 | 623.036 | +5.86% | 15/15 |
| private | 641.479 | 597.502 | +6.86% | 15/15 |
| empty | 625.987 | 571.050 | +8.78% | 15/15 |
| sparse | 608.043 | 535.877 | +11.87% | 15/15 |
| numeric | 606.083 | 527.306 | +13.00% | 15/15 |
| short | 574.781 | 499.477 | +13.10% | 15/15 |
| nested | 1,550.930 | 1,342.228 | +13.46% | 15/15 |
| success | 225.012 | 179.689 | +20.14% | 15/15 |

</details>

### container-recovery-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 35,500 iteration budget · [Samples](performance/container-recovery-preload.json)

<details>
<summary>All 10 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| long | 1,720.981 | 1,676.164 | +2.60% | 15/15 |
| public | 639.634 | 604.595 | +5.48% | 14/15 |
| both | 662.075 | 624.122 | +5.73% | 14/15 |
| private | 640.391 | 598.346 | +6.57% | 14/15 |
| numeric | 600.786 | 554.840 | +7.65% | 15/15 |
| sparse | 607.101 | 559.603 | +7.82% | 14/15 |
| short | 574.356 | 526.644 | +8.31% | 15/15 |
| empty | 626.394 | 571.833 | +8.71% | 15/15 |
| nested | 1,547.763 | 1,396.055 | +9.80% | 15/15 |
| success | 224.134 | 172.013 | +23.25% | 15/15 |

</details>

### container-locator

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-locator.json)

<details>
<summary>All 15 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| custom | 105.431 | 113.944 | -8.08% | 9/15 |
| cached types | 41.140 | 41.090 | +0.12% | 7/15 |
| file | 297.599 | 213.894 | +28.13% | 10/15 |
| null | 82.354 | 48.411 | +41.22% | 15/15 |
| method | 360.258 | 200.323 | +44.39% | 15/15 |
| constant | 86.186 | 47.711 | +44.64% | 15/15 |
| object | 88.150 | 47.038 | +46.64% | 15/15 |
| binary | 88.159 | 47.021 | +46.66% | 14/15 |
| numeric | 161.291 | 74.376 | +53.89% | 14/15 |
| container | 138.954 | 63.526 | +54.28% | 13/15 |
| public | 160.644 | 69.277 | +56.88% | 14/15 |
| skipped | 150.240 | 64.126 | +57.32% | 15/15 |
| private | 168.450 | 67.609 | +59.86% | 15/15 |
| new types | 1,229.271 | 485.699 | +60.49% | 15/15 |
| optional | 177.672 | 61.982 | +65.11% | 14/15 |

</details>

### container-locator-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 150,000 iteration budget · [Samples](performance/container-locator-preload.json)

<details>
<summary>All 15 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| cached types | 33.781 | 33.538 | +0.72% | 7/15 |
| file | 176.195 | 158.639 | +9.96% | 14/15 |
| method | 181.242 | 159.704 | +11.88% | 14/15 |
| custom | 90.516 | 74.855 | +17.30% | 15/15 |
| constant | 70.057 | 39.486 | +43.64% | 15/15 |
| null | 73.660 | 40.131 | +45.52% | 15/15 |
| binary | 73.404 | 38.259 | +47.88% | 15/15 |
| object | 74.216 | 37.871 | +48.97% | 15/15 |
| container | 112.071 | 52.055 | +53.55% | 15/15 |
| new types | 684.824 | 303.199 | +55.73% | 15/15 |
| numeric | 139.908 | 61.578 | +55.99% | 15/15 |
| skipped | 108.151 | 47.191 | +56.37% | 15/15 |
| public | 136.889 | 58.010 | +57.62% | 15/15 |
| private | 135.974 | 55.381 | +59.27% | 15/15 |
| optional | 131.696 | 50.839 | +61.40% | 15/15 |

</details>

### container-factory

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 11,000 iteration budget · [Samples](performance/container-factory.json)

<details>
<summary>All 17 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| cached types | 28.280 | 26.568 | +6.05% | 14/15 |
| empty miss | 852.333 | 781.598 | +8.30% | 15/15 |
| cycle | 943.049 | 784.640 | +16.80% | 15/15 |
| iterator | 2,045.178 | 1,607.705 | +21.39% | 15/15 |
| invoke | 168.189 | 129.621 | +22.93% | 15/15 |
| missing | 1,127.178 | 858.432 | +23.84% | 15/15 |
| self | 129.314 | 94.273 | +27.10% | 15/15 |
| fresh | 129.261 | 92.913 | +28.12% | 15/15 |
| object | 130.902 | 92.314 | +29.48% | 15/15 |
| null | 123.610 | 86.508 | +30.02% | 15/15 |
| binary | 131.818 | 91.856 | +30.32% | 15/15 |
| context | 132.883 | 92.167 | +30.64% | 15/15 |
| nested | 255.705 | 176.034 | +31.16% | 15/15 |
| numeric | 146.061 | 99.489 | +31.89% | 15/15 |
| 110 numbers | 2,119.295 | 1,429.182 | +32.56% | 15/15 |
| chain | 386.830 | 258.348 | +33.21% | 15/15 |
| new types | 1,588.958 | 304.220 | +80.85% | 15/15 |

</details>

### container-factory-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 11,000 iteration budget · [Samples](performance/container-factory-preload.json)

<details>
<summary>All 17 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| empty miss | 851.519 | 789.758 | +7.25% | 15/15 |
| cached types | 28.890 | 23.845 | +17.46% | 15/15 |
| cycle | 949.008 | 776.447 | +18.18% | 15/15 |
| iterator | 2,085.311 | 1,593.633 | +23.58% | 15/15 |
| missing | 1,129.943 | 858.936 | +23.98% | 15/15 |
| invoke | 171.208 | 128.985 | +24.66% | 15/15 |
| nested | 260.901 | 177.314 | +32.04% | 15/15 |
| 110 numbers | 2,117.288 | 1,438.485 | +32.06% | 15/15 |
| fresh | 133.193 | 90.208 | +32.27% | 15/15 |
| object | 136.481 | 91.629 | +32.86% | 15/15 |
| binary | 134.163 | 89.932 | +32.97% | 15/15 |
| self | 131.557 | 87.818 | +33.25% | 15/15 |
| numeric | 146.231 | 97.197 | +33.53% | 15/15 |
| context | 138.140 | 91.769 | +33.57% | 15/15 |
| null | 128.277 | 83.886 | +34.61% | 15/15 |
| chain | 406.064 | 256.799 | +36.76% | 15/15 |
| new types | 1,596.636 | 301.530 | +81.11% | 15/15 |

</details>

### container-runtime-locators

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 16,384 iteration budget · [Samples](performance/container-runtime-locators.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| runtime locator literal 1 | 484.906 | 476.496 | +1.73% | 10/15 |
| runtime locator named 1 | 496.836 | 477.262 | +3.94% | 9/15 |
| runtime locator sparse 1 | 484.126 | 463.704 | +4.22% | 13/15 |
| runtime locator typed 1 | 509.089 | 481.789 | +5.36% | 12/15 |
| runtime locator mixed 1 | 510.022 | 481.247 | +5.64% | 14/15 |
| runtime locator numeric 1 | 477.506 | 440.257 | +7.80% | 13/15 |
| runtime locator sparse 8 | 968.689 | 744.710 | +23.12% | 15/15 |
| runtime locator literal 8 | 934.387 | 716.044 | +23.37% | 15/15 |
| runtime locator named 8 | 1,043.009 | 748.861 | +28.20% | 15/15 |
| runtime locator numeric 8 | 946.452 | 666.951 | +29.53% | 15/15 |
| runtime locator mixed 8 | 1,105.774 | 761.353 | +31.15% | 15/15 |
| runtime locator typed 8 | 1,157.776 | 761.800 | +34.20% | 15/15 |
| runtime locator sparse 64 | 4,508.953 | 2,777.672 | +38.40% | 15/15 |
| runtime locator sparse 256 | 17,009.109 | 10,256.516 | +39.70% | 15/15 |
| runtime locator literal 64 | 4,650.391 | 2,600.746 | +44.07% | 15/15 |
| runtime locator numeric 64 | 4,583.660 | 2,433.430 | +46.91% | 15/15 |
| runtime locator literal 256 | 17,675.781 | 9,162.109 | +48.17% | 15/15 |
| runtime locator numeric 256 | 17,091.797 | 8,695.953 | +49.12% | 15/15 |
| runtime locator named 64 | 5,631.996 | 2,844.562 | +49.49% | 15/15 |
| runtime locator mixed 64 | 6,084.148 | 2,910.645 | +52.16% | 15/15 |
| runtime locator named 256 | 21,950.516 | 10,393.234 | +52.65% | 15/15 |
| runtime locator mixed 256 | 23,169.266 | 10,617.844 | +54.17% | 15/15 |
| runtime locator typed 64 | 6,482.422 | 2,939.777 | +54.65% | 15/15 |
| runtime locator typed 256 | 25,177.734 | 10,660.797 | +57.66% | 15/15 |

</details>

### container-runtime-locators-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 16,384 iteration budget · [Samples](performance/container-runtime-locators-preload.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| runtime locator named 1 | 425.336 | 423.897 | +0.34% | 12/15 |
| runtime locator literal 1 | 443.075 | 429.171 | +3.14% | 11/15 |
| runtime locator sparse 1 | 440.125 | 418.833 | +4.84% | 12/15 |
| runtime locator typed 1 | 456.932 | 423.719 | +7.27% | 15/15 |
| runtime locator mixed 1 | 469.991 | 434.344 | +7.58% | 14/15 |
| runtime locator numeric 1 | 435.997 | 398.115 | +8.69% | 14/15 |
| runtime locator literal 8 | 850.830 | 661.214 | +22.29% | 15/15 |
| runtime locator sparse 8 | 897.807 | 671.651 | +25.19% | 15/15 |
| runtime locator named 8 | 951.009 | 680.562 | +28.44% | 15/15 |
| runtime locator numeric 8 | 853.373 | 604.492 | +29.16% | 15/15 |
| runtime locator mixed 8 | 992.656 | 700.419 | +29.44% | 15/15 |
| runtime locator typed 8 | 1,076.864 | 667.500 | +38.01% | 15/15 |
| runtime locator sparse 64 | 4,159.180 | 2,530.926 | +39.15% | 15/15 |
| runtime locator sparse 256 | 15,671.219 | 9,223.953 | +41.14% | 15/15 |
| runtime locator literal 64 | 4,270.672 | 2,368.816 | +44.53% | 15/15 |
| runtime locator numeric 64 | 4,116.051 | 2,195.801 | +46.65% | 15/15 |
| runtime locator numeric 256 | 14,500.000 | 7,718.750 | +46.77% | 15/15 |
| runtime locator literal 256 | 16,158.203 | 8,317.047 | +48.53% | 15/15 |
| runtime locator named 64 | 5,125.977 | 2,604.004 | +49.20% | 15/15 |
| runtime locator mixed 64 | 5,378.578 | 2,653.156 | +50.67% | 15/15 |
| runtime locator named 256 | 19,710.938 | 9,398.438 | +52.32% | 15/15 |
| runtime locator mixed 256 | 20,638.016 | 9,733.078 | +52.84% | 15/15 |
| runtime locator typed 64 | 5,997.070 | 2,652.020 | +55.78% | 15/15 |
| runtime locator typed 256 | 23,715.484 | 9,636.062 | +59.37% | 15/15 |

</details>

### container-expression-factories

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 2,048 iteration budget · [Samples](performance/container-expression-factories.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| expression frozen named | 5,312.235 | 5,132.772 | +3.38% | 14/15 |
| expression frozen unused | 4,934.774 | 4,706.238 | +4.63% | 15/15 |
| expression frozen parameter | 4,778.097 | 4,543.722 | +4.91% | 15/15 |
| expression default sparse | 5,515.340 | 5,185.486 | +5.98% | 15/15 |
| expression default unused | 4,955.994 | 4,640.381 | +6.37% | 15/15 |
| expression default named | 5,402.344 | 5,043.518 | +6.64% | 14/15 |
| expression default scalar | 4,951.029 | 4,606.465 | +6.96% | 15/15 |
| expression frozen nested | 5,092.468 | 4,697.672 | +7.75% | 13/15 |
| expression frozen sparse | 5,557.780 | 5,125.712 | +7.77% | 15/15 |
| expression default placeholder | 4,964.172 | 4,563.008 | +8.08% | 15/15 |
| expression frozen service | 5,293.213 | 4,849.772 | +8.38% | 15/15 |
| expression frozen empty | 4,387.105 | 4,005.798 | +8.69% | 15/15 |
| expression frozen scalar | 5,055.074 | 4,599.854 | +9.01% | 15/15 |
| expression frozen placeholder | 4,966.410 | 4,516.744 | +9.05% | 14/15 |
| expression default service | 5,282.308 | 4,714.375 | +10.75% | 15/15 |
| expression default empty | 4,437.012 | 3,956.930 | +10.82% | 15/15 |
| expression default parameter | 4,852.885 | 4,316.406 | +11.05% | 15/15 |
| expression default nested | 5,433.187 | 4,771.952 | +12.17% | 13/15 |
| expression frozen typed | 5,473.917 | 4,782.938 | +12.62% | 15/15 |
| expression default typed | 5,502.523 | 4,736.287 | +13.93% | 15/15 |
| expression default count | 5,823.263 | 4,892.130 | +15.99% | 15/15 |
| expression frozen count | 5,894.430 | 4,896.057 | +16.94% | 15/15 |
| expression default many | 8,920.492 | 6,825.542 | +23.48% | 15/15 |
| expression frozen many | 8,951.294 | 6,834.188 | +23.65% | 15/15 |

</details>

### container-expression-factories-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 2,048 iteration budget · [Samples](performance/container-expression-factories-preload.json)

<details>
<summary>All 24 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| expression default typed | 5,561.198 | 5,252.930 | +5.54% | 13/15 |
| expression default empty | 4,690.308 | 4,359.884 | +7.04% | 14/15 |
| expression default placeholder | 5,222.798 | 4,834.920 | +7.43% | 11/15 |
| expression frozen scalar | 5,249.309 | 4,854.024 | +7.53% | 13/15 |
| expression frozen named | 5,760.539 | 5,325.684 | +7.55% | 15/15 |
| expression default nested | 5,542.013 | 5,122.396 | +7.57% | 14/15 |
| expression default scalar | 5,374.512 | 4,965.271 | +7.61% | 14/15 |
| expression frozen typed | 5,595.602 | 5,156.087 | +7.85% | 14/15 |
| expression default sparse | 6,029.744 | 5,550.781 | +7.94% | 14/15 |
| expression frozen sparse | 5,961.060 | 5,469.096 | +8.25% | 11/15 |
| expression frozen unused | 5,295.512 | 4,854.289 | +8.33% | 14/15 |
| expression default named | 5,898.905 | 5,393.738 | +8.56% | 12/15 |
| expression frozen empty | 4,744.161 | 4,324.178 | +8.85% | 13/15 |
| expression default service | 5,447.652 | 4,926.636 | +9.56% | 13/15 |
| expression frozen service | 5,811.442 | 5,172.119 | +11.00% | 12/15 |
| expression default unused | 5,303.264 | 4,689.738 | +11.57% | 14/15 |
| expression frozen count | 6,235.962 | 5,502.523 | +11.76% | 14/15 |
| expression frozen nested | 5,790.894 | 5,092.692 | +12.06% | 13/15 |
| expression default parameter | 5,434.367 | 4,712.830 | +13.28% | 14/15 |
| expression frozen parameter | 5,455.383 | 4,726.888 | +13.35% | 13/15 |
| expression frozen placeholder | 5,689.087 | 4,842.977 | +14.87% | 14/15 |
| expression default count | 6,324.381 | 5,355.917 | +15.31% | 14/15 |
| expression default many | 9,354.309 | 7,170.735 | +23.34% | 15/15 |
| expression frozen many | 9,882.304 | 7,293.213 | +26.20% | 15/15 |

</details>

### container-locator-dumps

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 4,096 iteration budget · [Samples](performance/container-locator-dumps.json)

<details>
<summary>All 42 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| container dump 1 files | 66,680.310 | 46,763.274 | +29.87% | 14/15 |
| container dump 1 single | 44,639.018 | 26,568.956 | +40.48% | 15/15 |
| locator dump mixed 1 fresh | 1,320.546 | 747.955 | +43.36% | 15/15 |
| container dump 8 files | 171,229.156 | 93,825.516 | +45.20% | 15/15 |
| container dump 8 single | 139,241.547 | 68,179.031 | +51.04% | 14/15 |
| container dump 64 files | 973,479.214 | 468,273.786 | +51.90% | 15/15 |
| locator dump literal 1 fresh | 1,698.334 | 816.000 | +51.95% | 14/15 |
| locator dump mixed 1 warm | 880.890 | 399.821 | +54.61% | 15/15 |
| container dump 64 single | 871,110.143 | 381,068.429 | +56.25% | 15/15 |
| locator dump literal 1 warm | 988.729 | 421.092 | +57.41% | 15/15 |
| locator dump optional 1 fresh | 2,250.305 | 904.785 | +59.79% | 15/15 |
| locator dump plain 1 fresh | 2,530.294 | 1,004.964 | +60.28% | 15/15 |
| locator dump numeric 1 fresh | 2,378.998 | 934.692 | +60.71% | 15/15 |
| locator dump typed 1 fresh | 2,607.646 | 1,014.598 | +61.09% | 15/15 |
| locator dump plain 1 warm | 1,606.038 | 510.213 | +68.23% | 15/15 |
| locator dump optional 1 warm | 1,554.840 | 471.537 | +69.67% | 15/15 |
| locator dump typed 1 warm | 1,623.545 | 490.468 | +69.79% | 14/15 |
| locator dump numeric 1 warm | 1,666.046 | 493.591 | +70.37% | 15/15 |
| locator dump typed 8 fresh | 15,910.727 | 3,351.889 | +78.93% | 15/15 |
| locator dump plain 8 fresh | 15,681.805 | 3,267.904 | +79.16% | 15/15 |
| locator dump mixed 8 fresh | 11,951.984 | 2,399.170 | +79.93% | 15/15 |
| locator dump typed 64 fresh | 121,566.406 | 23,606.125 | +80.58% | 15/15 |
| locator dump numeric 8 fresh | 14,197.754 | 2,708.658 | +80.92% | 15/15 |
| locator dump optional 8 fresh | 13,427.490 | 2,489.826 | +81.46% | 15/15 |
| locator dump plain 64 fresh | 120,157.562 | 21,723.953 | +81.92% | 15/15 |
| locator dump literal 8 fresh | 10,160.645 | 1,834.066 | +81.95% | 15/15 |
| locator dump mixed 64 fresh | 88,241.531 | 14,498.047 | +83.57% | 15/15 |
| locator dump numeric 64 fresh | 108,718.750 | 17,290.359 | +84.10% | 15/15 |
| locator dump optional 64 fresh | 100,436.844 | 15,607.422 | +84.46% | 15/15 |
| locator dump plain 8 warm | 10,911.865 | 1,515.463 | +86.11% | 15/15 |
| locator dump typed 8 warm | 11,070.557 | 1,521.320 | +86.26% | 15/15 |
| locator dump literal 8 warm | 5,982.504 | 814.941 | +86.38% | 15/15 |
| locator dump mixed 8 warm | 8,318.359 | 1,110.758 | +86.65% | 15/15 |
| locator dump literal 64 fresh | 76,619.141 | 9,681.641 | +87.36% | 15/15 |
| locator dump numeric 8 warm | 11,450.033 | 1,384.686 | +87.91% | 15/15 |
| locator dump optional 8 warm | 10,816.895 | 1,307.861 | +87.91% | 15/15 |
| locator dump typed 64 warm | 86,759.125 | 10,395.828 | +88.02% | 15/15 |
| locator dump plain 64 warm | 87,060.547 | 10,182.938 | +88.30% | 15/15 |
| locator dump mixed 64 warm | 64,430.344 | 6,595.062 | +89.76% | 15/15 |
| locator dump numeric 64 warm | 89,436.844 | 8,945.312 | +90.00% | 15/15 |
| locator dump optional 64 warm | 83,729.172 | 8,095.703 | +90.33% | 15/15 |
| locator dump literal 64 warm | 44,710.938 | 3,781.891 | +91.54% | 15/15 |

</details>

### container-locator-dumps-preload

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 15 rounds · 4,096 iteration budget · [Samples](performance/container-locator-dumps-preload.json)

<details>
<summary>All 42 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| container dump 1 files | 71,647.496 | 55,362.832 | +22.73% | 14/15 |
| container dump 1 single | 49,584.442 | 31,810.106 | +35.85% | 15/15 |
| locator dump mixed 1 fresh | 1,448.730 | 871.043 | +39.88% | 14/15 |
| container dump 8 files | 192,160.156 | 106,098.312 | +44.79% | 15/15 |
| container dump 8 single | 153,949.219 | 77,886.719 | +49.41% | 15/15 |
| locator dump literal 1 fresh | 1,954.915 | 941.172 | +51.86% | 15/15 |
| container dump 64 single | 957,797.571 | 454,705.357 | +52.53% | 15/15 |
| container dump 64 files | 1,131,660.714 | 535,586.357 | +52.67% | 14/15 |
| locator dump mixed 1 warm | 988.464 | 441.457 | +55.34% | 15/15 |
| locator dump literal 1 warm | 1,089.091 | 485.962 | +55.38% | 15/15 |
| locator dump plain 1 fresh | 2,814.423 | 1,154.195 | +58.99% | 15/15 |
| locator dump optional 1 fresh | 2,469.574 | 992.106 | +59.83% | 15/15 |
| locator dump numeric 1 fresh | 2,662.944 | 1,061.646 | +60.13% | 14/15 |
| locator dump typed 1 fresh | 2,833.282 | 1,128.988 | +60.15% | 15/15 |
| locator dump plain 1 warm | 1,840.851 | 587.504 | +68.09% | 15/15 |
| locator dump numeric 1 warm | 1,864.980 | 572.510 | +69.30% | 15/15 |
| locator dump optional 1 warm | 1,715.546 | 523.366 | +69.49% | 15/15 |
| locator dump typed 1 warm | 1,845.103 | 528.768 | +71.34% | 15/15 |
| locator dump plain 8 fresh | 17,552.410 | 3,665.689 | +79.12% | 15/15 |
| locator dump typed 8 fresh | 18,610.678 | 3,827.881 | +79.43% | 15/15 |
| locator dump typed 64 fresh | 135,230.469 | 26,817.047 | +80.17% | 14/15 |
| locator dump mixed 8 fresh | 13,301.432 | 2,630.209 | +80.23% | 15/15 |
| locator dump optional 8 fresh | 14,403.238 | 2,791.828 | +80.62% | 15/15 |
| locator dump numeric 8 fresh | 16,896.078 | 3,209.961 | +81.00% | 15/15 |
| locator dump plain 64 fresh | 134,208.328 | 25,129.547 | +81.28% | 15/15 |
| locator dump numeric 64 fresh | 118,236.328 | 20,873.703 | +82.35% | 15/15 |
| locator dump literal 8 fresh | 11,282.553 | 1,979.248 | +82.46% | 15/15 |
| locator dump mixed 64 fresh | 101,373.047 | 16,355.469 | +83.87% | 15/15 |
| locator dump optional 64 fresh | 111,423.828 | 16,711.594 | +85.00% | 15/15 |
| locator dump typed 8 warm | 12,215.982 | 1,769.207 | +85.52% | 15/15 |
| locator dump plain 8 warm | 12,145.752 | 1,682.129 | +86.15% | 14/15 |
| locator dump numeric 8 warm | 12,585.855 | 1,671.793 | +86.72% | 15/15 |
| locator dump literal 8 warm | 6,731.039 | 893.311 | +86.73% | 15/15 |
| locator dump mixed 8 warm | 9,381.184 | 1,236.816 | +86.82% | 15/15 |
| locator dump literal 64 fresh | 84,623.047 | 11,052.078 | +86.94% | 15/15 |
| locator dump plain 64 warm | 96,037.109 | 12,102.859 | +87.40% | 15/15 |
| locator dump optional 8 warm | 11,846.354 | 1,412.027 | +88.08% | 15/15 |
| locator dump typed 64 warm | 99,186.188 | 11,786.453 | +88.12% | 15/15 |
| locator dump numeric 64 warm | 100,537.109 | 10,807.297 | +89.25% | 15/15 |
| locator dump mixed 64 warm | 75,431.641 | 7,819.016 | +89.63% | 15/15 |
| locator dump optional 64 warm | 90,804.047 | 8,784.500 | +90.33% | 15/15 |
| locator dump literal 64 warm | 49,885.422 | 4,292.969 | +91.39% | 15/15 |

</details>

### dispatcher-calls

EventDispatcher · 2026-12-23 · [`c8131abf90`](https://github.com/taciclei/symfony/commit/c8131abf9028c8a4cc134d22e0d88bee6d0ca42f) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/dispatcher-calls.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| compiledStoppable | 130.996 | 132.363 | 218.346 | -66.68% | 0/11 |
| compiledFourListeners | 239.637 | 243.529 | 238.262 | +0.57% | 7/11 |
| compiledListener | 115.742 | 122.533 | 111.329 | +3.81% | 11/11 |
| compiledEmpty | 72.329 | 70.583 | 69.162 | +4.38% | 9/11 |
| compiledStopped | 99.658 | 102.021 | 93.196 | +6.48% | 11/11 |
| singleListener | 140.688 | 192.000 | 117.129 | +16.75% | 11/11 |

</details>

### foundation-calls

HttpFoundation · 2026-12-23 · [`45323f4baf`](https://github.com/taciclei/symfony/commit/45323f4bafa60b0ba9855a17097e5bf5f9354cf6) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/foundation-calls.json)

<details>
<summary>All 21 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| eventStreamEmpty | 54.475 | 54.029 | 497.762 | -813.74% | 0/11 |
| eventStreamThree | 221.304 | 220.908 | 1,035.046 | -367.70% | 0/11 |
| responseHeaders | 757.692 | 777.600 | 2,593.058 | -242.23% | 0/11 |
| parameterHookedArray | 115.146 | 142.729 | 343.275 | -198.12% | 0/11 |
| responseMultiHeaders | 1,507.175 | 1,530.025 | 4,471.296 | -196.67% | 0/11 |
| responseCookies | 3,227.771 | 3,279.496 | 7,773.087 | -140.82% | 0/11 |
| duplicateFileError | 1,372.146 | 1,410.008 | 2,885.833 | -110.32% | 0/11 |
| streamJsonObjects1000 | 693,893.750 | 727,316.650 | 1,408,697.900 | -103.01% | 0/11 |
| parameterHookedError | 411.508 | 502.658 | 759.533 | -84.57% | 0/11 |
| streamJsonStrings1000 | 113,468.750 | 115,762.500 | 170,322.900 | -50.11% | 0/11 |
| streamJsonNumbers1000 | 108,043.750 | 110,760.400 | 159,079.150 | -47.24% | 0/11 |
| duplicateSubclass | 1,224.079 | 1,322.596 | 1,092.812 | +10.72% | 11/11 |
| sessionAttributeGet | 232.150 | 262.179 | 200.254 | +13.74% | 11/11 |
| streamJsonText1000 | 1,075,306.250 | 1,097,502.100 | 915,502.100 | +14.86% | 11/11 |
| ipSubnetHit | 256.042 | 267.871 | 175.554 | +31.44% | 11/11 |
| streamJsonMap1000 | 562,556.250 | 593,695.850 | 379,429.200 | +32.55% | 11/11 |
| streamJsonEmptyArrays1000 | 269,475.000 | 286,806.250 | 172,593.750 | +35.95% | 11/11 |
| ipSubnetMiss | 265.942 | 277.871 | 168.225 | +36.74% | 11/11 |
| streamJson1000 | 492,506.250 | 524,281.250 | 263,145.850 | +46.57% | 11/11 |
| streamJsonNested1000 | 1,012,070.800 | 1,046,089.550 | 452,335.400 | +55.31% | 11/11 |
| privateRanges | 8,302.208 | 8,511.125 | 2,642.458 | +68.17% | 11/11 |

</details>

### container-calls

DependencyInjection · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 10,000 iteration budget · [Samples](performance/container-calls.json)

<details>
<summary>All 1 cases, slowest relative results first</summary>

| Case | PHP (ns) | Branch PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: |
| sharedService | 56.158 | 82.842 | 43.746 | +22.10% | 11/11 |

</details>

### json-controller

JSON controller · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 2,500 iteration budget · [Samples](performance/json-controller.json)

<details>
<summary>All 4 cases, slowest relative results first</summary>

| Case | PHP (ns) | With Rust (ns) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| invalid | 22,601.466 | 16,038.116 | +29.04% | 11/11 |
| float | 21,997.400 | 15,293.750 | +30.47% | 11/11 |
| item | 22,109.950 | 15,235.683 | +31.09% | 11/11 |
| list | 33,842.767 | 22,002.734 | +34.99% | 11/11 |

</details>

### bundle

FrameworkBundle · 2026-12-23 · [`e9422ca3f8`](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee) · PHP 8.5.6 Darwin arm64 NTS · 11 rounds · 64 iteration budget · [Samples](performance/bundle.json)

<details>
<summary>All 6 cases, slowest relative results first</summary>

| Case | PHP (ms) | With Rust (ms) | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| warm_boot | 18.573 | 20.542 | -10.60% | 0/11 |
| fpm_boot | 0.147 | 0.160 | -8.93% | 3/11 |
| cold_ten_requests | 53.554 | 54.920 | -2.55% | 2/11 |
| cold_boot | 207.901 | 210.383 | -1.19% | 5/11 |
| fpm_ten_requests | 1.003 | 0.934 | +6.92% | 11/11 |
| warm_ten_requests | 1.011 | 0.932 | +7.83% | 11/11 |

</details>
