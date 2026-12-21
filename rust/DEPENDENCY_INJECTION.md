# DependencyInjection runtime

## Service availability

[Container](../src/Symfony/Component/DependencyInjection/Container.php) now uses [Rust](src/dependency_injection.rs) for `has()` and `initialized()`. Both queries resolve one alias, even if a service is stored under the requested name. A null entry counts as absent. Zend performs the actual lookups so numeric keys, embedded zero bytes and invalid UTF-8 bytes keep their PHP behavior. No factory, file or service method runs during either check.

| Target after one alias | has | initialized |
| --- | --- | --- |
| `service_container` | true | false |
| Stored public instance, including an uninitialized lazy object | true | true |
| File or method declaration only | true | false |
| Only a factory or private instance, or unknown | false | false |

The [shared rule](src/dependency_injection/availability.rs) takes callbacks for the storage and declaration checks. A successful lookup stops further reads. The [Zend bridge](src/zend_bridge.c) remembers the property layout for one class per request and borrows the four live maps only during a call. It stores no services, alias targets or results. Every query after a set, a failed construction or a reset reads the new state.

The [PHP trait](../src/Symfony/Component/DependencyInjection/Internal/ContainerAvailability.php) supplies the same signatures with the extension off, during preload, with a temporary module and on a debug VM. An ordinary persistent release build registers the methods directly. Preloaded calls reuse the receiver and the typed identifier from the caller. The adapter verifies its scope and method name before remembering a method, and keeps no closure copy. Lazy containers, uninitialized or replaced properties, hooks, references to whole maps and non-string aliases use the private PHP methods in Container scope.

The trait is visible through `class_uses()`. The direct methods report `isInternal()` and have no PHP source location. The PHP trait indents the doc comment on `initialized()` by four extra spaces. A comparison of positional, extra, named and missing arguments, scalar coercion, strict calls, closures and reflection agreed after normalizing that indentation. Calling a public override still enters the subclass. Calling a parent method uses the container implementation.

### Validation

The [six additional cases](tests/ContainerAvailabilityTest.php) cover alias precedence, cycles, factories, files, service identity, lazy objects, references, hooks, public signatures, failed construction and reset. In a separate build, ignoring the alias caused two original and three additional tests to fail both with and without preload. All existing tests and fixtures stayed unchanged.

The complete original DI suite matched on 2,247 tests and 4,974 assertions including the same ten optional skips. Both backends passed ordinary and preloaded runs on PHP 8.5.6 and a PHP 8.5.14 debug build. The pinned Container was loaded through the existing Composer loader for the standalone reference check. An extra autoloader changes the resource count in ContainerBuilderTest. The full integration runs matched on 288 EventDispatcher, 1,709 Routing, 2,806 HttpKernel and 105 lifecycle tests. The broader boundary suite passed 4,198 tests and 45,945 assertions per backend.

Use the [integration runner](tools/test-event-dispatcher-integrations.py) settings for CLI OPcache. The DI suite rewrites generated files during a single run. With `opcache.revalidate_freq=0` and `opcache.file_update_protection=0`, pinned PHP and the PHP adapter both reported the same error and five failures in AbstractKernelTest on PHP 8.5.6. With the runner's two-second file update protection, pinned PHP and both adapters passed.

The [hook regression check](integration/container-availability.php) alternates a normal container, a child with four hooked maps and a child using magic access for 4,096 iterations. On PHP 8.5.6 tracing JIT, the pinned implementation and the first adapters sometimes skipped a getter when testing a nested offset. The PHP fallback now fetches each property before testing its offset. The second alias read stays separate so a getter can change its answer. The check runs with tracing JIT requested by the integration runner. The scoped PHP methods pass the map name to a private helper. Dynamic property lookup keeps the original `isset` operation on an unset or hooked map and avoids a fixed property offset when the receiver class changes.

A local replay compared 23,104 sequences per configuration, including parent callables, binary and numeric identifiers, aliases to the container, reference changes and invalid alias types. Both final adapters agreed with the pinned interpreter with OPcache off, enabled, preloaded, tracing JIT and tracing JIT with preload. The PHP 8.5.6 pinned JIT run itself differed from its interpreter on the hooked subclass. On the PHP 8.5.14 debug build all three backends agreed with and without tracing JIT and with tracing JIT plus preload. A separate 24,000-call replay of all four properties, including unset fields and throwing hooks, also matched the pinned interpreter. A private FPM worker per backend processed 64 requests of 361 sequences with 128 collection checks per configuration. All three agreed with and without preload.

### Cargo

A private Cargo workspace at 0.0.18 uses the same availability source. Its example checks an alias before service creation, after creation and after reset. The caller supplies storage and declaration lookups. The 23 modules include 20 unchanged extension source files. Debug and release each passed 138 tests. All 19 examples ran offline, and a separate consumer built and ran against the unpacked crate. The PHP application continues to own service instances, Doctrine and Twig.

### Availability measurements

The [benchmark](benchmarks/container-availability.php) compares the public methods with pinned PHP on macOS arm64 with PHP 8.5.6 and OPcache. The [runner](tools/benchmark-json-controller.py) accepts `--container-availability`. The table shows wall time medians from 33 alternating rounds of 154,000 queries per case. The workflow retains raw samples.

| Query | Pinned PHP ns | Extension ns | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| has empty | 76.62 | 30.92 | 59.65% | 33 |
| init empty | 48.49 | 27.59 | 43.10% | 33 |
| has own | 52.67 | 35.37 | 32.85% | 33 |
| init own | 36.43 | 28.84 | 20.84% | 33 |
| has shared | 48.54 | 33.16 | 31.69% | 33 |
| init shared | 53.81 | 35.35 | 34.32% | 33 |
| has alias | 53.63 | 35.43 | 33.93% | 33 |
| init alias | 59.51 | 36.59 | 38.52% | 33 |
| has self | 56.08 | 36.30 | 35.26% | 33 |
| init self | 40.44 | 29.21 | 27.77% | 33 |
| has lazy | 91.69 | 47.91 | 47.75% | 33 |
| init lazy | 59.75 | 35.98 | 39.77% | 33 |
| has file | 68.12 | 40.64 | 40.34% | 33 |
| init file | 51.99 | 34.67 | 33.30% | 33 |
| has method | 81.41 | 45.54 | 44.06% | 33 |
| init method | 52.41 | 34.74 | 33.71% | 33 |
| has factory | 79.55 | 45.79 | 42.44% | 33 |
| init factory | 52.40 | 34.88 | 33.43% | 33 |
| has missing | 82.38 | 47.41 | 42.45% | 32 |
| init missing | 55.16 | 34.17 | 38.06% | 32 |
| has unknown | 86.37 | 43.01 | 50.20% | 33 |
| init unknown | 58.20 | 34.72 | 40.34% | 33 |
| has numeric | 54.28 | 35.29 | 34.99% | 33 |
| init numeric | 61.27 | 37.86 | 38.21% | 33 |
| has binary | 49.47 | 35.46 | 28.32% | 33 |
| init binary | 54.74 | 36.38 | 33.55% | 33 |

The first implementation passed two arguments across the PHP boundary on every call. Checking whether the container itself was initialized took 26.75% more user CPU time than pinned PHP without preload. Direct methods removed that cost, but passing two arguments during preload left four slower cases. Reusing the typed method frame on preload addressed those four cases.

A second comparison rotated pinned PHP, the preceding extension at `5b6dc3f0e2` and the candidate over 21 rounds of 157,000 queries. These medians use process user CPU time.

| Query | Preload | PHP ns | Previous ns | Extension ns | Time saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| has empty | Off | 67.34 | 67.18 | 29.38 | 56.38% |
| has shared | Off | 42.94 | 42.64 | 30.66 | 28.60% |
| has alias | Off | 47.10 | 46.99 | 31.45 | 33.22% |
| init alias | Off | 52.57 | 52.29 | 32.15 | 38.85% |
| init own | Off | 32.17 | 32.06 | 27.60 | 14.22% |
| has missing | Off | 72.29 | 72.39 | 42.18 | 41.65% |
| has numeric | Off | 48.10 | 47.85 | 32.89 | 31.61% |
| has empty | On | 76.25 | 76.43 | 37.41 | 50.94% |
| has shared | On | 48.47 | 48.36 | 39.01 | 19.51% |
| has alias | On | 53.45 | 53.39 | 40.18 | 24.82% |
| init alias | On | 59.94 | 59.48 | 41.53 | 30.71% |
| init own | On | 36.41 | 36.73 | 36.32 | 0.24% |
| has missing | On | 82.19 | 82.45 | 51.98 | 36.76% |
| has numeric | On | 54.50 | 54.56 | 41.52 | 23.82% |

All 26 extension medians were lower in both settings. The smallest difference was 0.24% on the preloaded container identity check. Treat that result as a tie. The other comparisons showed lower medians in all 16 exception, 8 kernel, 19 resolver chain, 4 JSON and 23 dispatch cases. Skipping a variadic argument took 3.12% longer. The empty signature and cached named argument took 5.53% and 1.95% longer respectively.

The [Linux run at 16f1e2765d](https://github.com/taciclei/symfony/actions/runs/50781418188/job/156709077608) compared seven rounds per case. The extension reduced median time by 7.20% to 46.06% across the 26 availability queries. Other workloads still have slower cases, including two HTTP, two resolver chain and two named argument scenarios. Routing showed lower medians in 1,102 of 1,102 Linux cases and 1,073 of 1,102 cases in a separate nine-round macOS run under concurrent load. A local nine-round replay after the scoped PHP change retained lower medians for all 26 availability queries. The cross-platform performance check remains open.

### Application check

The cached storefront passed four cache phases across four backend sequences with and without preload. Doctrine ORM, SQLite and Twig remain in the application. This slice changes the two availability queries. It leaves service retrieval, creation, compilation and the rest of the request cycle as they were in the preceding extension.

One preloaded benchmark attempt stopped after an unexpected route reload. A separate timing check reproduced early invalidation in both pinned PHP and the extension. With a two-second delay between starting the cache build and recording the resource, the file no longer had a content hash and its timestamp matched the adjusted metadata timestamp. Symfony then considered that file stale. This is a possible explanation. The failed run did not capture the timestamps. No cache or test settings were relaxed.

The unchanged benchmark completed on repeat. Each of the 31 rounds ran 54 sequences of 18 requests on each backend. These timings include the full application and vary with host load.

| Preload | PHP ms per sequence | Extension ms per sequence | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Off | 6.026 | 5.746 | 4.64% | 22 |
| On | 6.684 | 6.336 | 5.21% | 20 |
