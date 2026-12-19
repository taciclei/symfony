# EventDispatcher component boundary

This inventory applies to the pinned Symfony 8.3 source in `baseline.json` and the PHP 8.5 extension.
It describes the native policy and the PHP code retained for compatibility.
It does not claim that every PHP method has become an internal Zend class or that Rust is faster on these workloads.

## Implementation inventory

| Surface | Rust responsibility | Retained PHP boundary |
| --- | --- | --- |
| EventDispatcher | Dispatch selection, registry operations, priority order, invocation, propagation, optimized lazy caches and subscriber declarations | Signatures, event class names, uninitialized-property detection, cache invalidation, protected hooks and scoped closures |
| EventDispatcherInterface, EventSubscriberInterface, AsEventListener | Existing contracts consumed by the native implementation | Interface declarations and reflection-visible attribute metadata |
| GenericEvent | Virtual presence checks, lookup, missing-argument selection and conditional removal | Direct property reads and writes, hooks, unset initialization, typed-reference assignment, ArrayAccess forwarding and ArrayIterator creation |
| ImmutableEventDispatcher | Delegation and mutation rejection | Constructor, signatures and original exception surface |
| ScopedEventDispatcher | Wrapped/parent selection, inherited listener merging, priority capping and merge publication | Scope markers, constructor and first-class parent callables |
| CompiledEventDispatcher | Dispatch selection, lazy service cache, optimization, introspection delegation, thawing and shutdown | Constructor, existing deprecations, closure scope and variadic arguments |
| Debug/WrappedListener | Invocation, priority cache, called/stopped flags and report assembly | Reflection metadata, callable conversion, direct getters, ClassStub metadata and stopwatch finally blocks |
| Debug/TraceableEventDispatcher | Listener preparation, invocation, trace aggregation, request reports, stable ordering and reset | Public delegation, disabled callback, request identity, logging, protected hooks and nested try/finally lifecycle |
| AddEventAliasesPass | Alias and hot/cold event merging | Constructor, property access and existing PHP container |
| RegisterListenersPass | Tag processing, reflection type inference, lazy registration, ordering preparation, validation and emission | DI object construction, reflection objects, PCRE method-name generation, scoped static access and exception formatting |
| ExtractingEventDispatcher | Subscriber extraction, declared-priority/constraint extraction and alias application | Static metadata declarations and the direct listener-record append |
| CompileListenersPass | Decorator traversal, atomic validation and ordered compiled map/locator construction | DI object construction and PHP container definitions |

The generic DI `BeforeAfterSorter`, Reflection, WeakMap, SplObjectStorage, Stopwatch, VarDumper and the contracts remain dependencies.
They are not replaced under the EventDispatcher component gate.
Persistent listeners and caches remain visible to Zend's garbage collector.
Rust references own transient Zend reference containers across user callbacks, and the C bridge exposes Zend operations that the Rust binding does not provide safely.
Native errors propagate without retrying the operation in PHP.

Argument assignment deliberately uses the original PHP property-offset operation.
Acquiring a reference after a null-coalescing initialization check reads a hooked property twice, which can select another backing array.
The new property tests catch that discrepancy while all previous reference, destructor and unset-property tests stay unchanged.

## Verification

The complete unchanged component suite passes in PHP and native modes: 288 tests and 636 assertions per backend.
The [listener read cases](tests/ListenerReadsTest.php) add six tests and 88 assertions and the [dispatch cache cases](tests/DispatchCacheTest.php) add six tests and 38 assertions. The combined supplemental runner now covers 2,982 cases and 18,323 assertions per backend.
The original 8,825 protected files and all previously committed supplemental tests and integration fixtures remain unchanged.

`tools/check-quality.py` checks formatting, Clippy, Rustdoc, dependencies, release compilation, guard tests and complete component-suite parity.
`tools/test-event-dispatcher-integrations.py` compares the complete original DependencyInjection and HttpKernel suites and the additional Kernel scenarios.
`tools/test-event-dispatcher-lifecycle.py` checks CLI cold/warm caches and a private persistent FPM worker, with normal and authoritative Composer autoload and OPcache.
The exact ten pre-existing DI skips are tracked by identity; no suite filters or exclusions were added.

The new dispatch and inference cases fail on the preceding implementation because their native path is absent.
The property-hook cases fail on the preceding implementation with a duplicate getter call and an incorrect target array.
Inverting the native dispatch empty-listener condition fails the protected-hook and listener-release cases.
Removing the inferred base Event exclusion fails both the union result and base-event rejection cases.
The original sources were restored, rebuilt and the complete component comparison passed afterwards.

Both Linux workflows passed after the package-source repair on `48efb4cea9`, including DI/HttpKernel and normal/authoritative CLI/FPM checks.
Both Linux workflows passed again on `32f943b15a`, including the final dispatch-selection, inference and property-hook changes.
The functional comparison passes at the boundary above. The performance requirement remains open for both EventDispatcher and [HttpFoundation](HTTP_FOUNDATION.md).
The native support matrix remains PHP 8.5 on macOS ARM64 and the validated Linux runner; ZTS, native Windows and other PHP versions are not inferred from upstream PHP-only jobs.

## Listener read performance

For a named read on the exact dispatcher, Zend checks the declaring class and private property offsets once per request. Rust borrows the live priority groups, sorted entries or pending removal map. It returns an empty result for a missing group, a copy-on-write snapshot on a cache hit, or a request for scoped handling. No listener or array is retained across calls. The same key lookup handles numeric strings in ParameterBag.

A cold sort, pending removal during a presence check, a null name, a lazy object or a subclass takes the scoped path. PHP keeps virtual calls and existing Rust operations handle callbacks and sorting. The two public methods reflect as internal when the native trait is active. The PHP trait supplies the same signatures without the extension, on older builds, with OPcache preload or after dynamic loading.

Run the comparison from the repository root with the locked test runtime and a release extension.

```sh
python3 rust/tools/benchmark-event-dispatcher.py --rounds 11 --iterations 18000 --json /tmp/event-dispatcher.json
```

The runner reads the three pinned component files from Git, alternates isolated PHP processes with CLI OPcache and checks return values and listener counts. It exits unsuccessfully if any native median is at least the PHP median. CI uses `--report-only` for timing differences on shared workers and uploads all samples. Incorrect results and process errors still fail the job.

On macOS arm64 with PHP 8.5.6, all eight named reads improved in each of 11 rounds. The other 15 cases still missed the target, so the strict comparison exited with status 1. Selected medians in nanoseconds per call follow.

| Operation | Pinned PHP | Extension |
| --- | ---: | ---: |
| `hasListeners()` on a missing name | 46.6 | 37.7 |
| `getListeners()` on a missing name | 47.7 | 38.4 |
| `hasListeners()` with one listener | 82.6 | 42.4 |
| `getListeners()` with one cached listener | 78.5 | 47.2 |
| `dispatch()` with one listener | 143.8 | 597.0 |

This measurement preceded the dispatch changes below. These are warm method calls. Cold setup, subscribers, debug dispatchers and full HTTP workloads require separate measurements.

[The JIT probe](integration/listener-reads.php) checks 4,096 changes with and without preload. A separate local comparison agreed across 16,384 scenarios per configuration on pinned PHP, the PHP adapter, the previous extension and the new build. It covered CLI, tracing JIT and a reused FPM worker with and without preload. Skipping a pending removal in a private build failed the new factory test.

## Cached dispatch

The public `dispatch()` method stays in PHP. Its private trait method enters Rust for the exact dispatcher and selects the current optimized list or an empty result. A cache miss with registered listeners still builds the optimized list through the scoped path. The original methods also handle subclasses, lazy dispatchers, observers, by-reference parameters, wrapped listeners and non-packed lists. A PHP trait keeps the same adapter usable without the extension, with an earlier release, during preload and with dynamic loading.

Zend pins the packed array through each callback. Rust prepares up to 32 call records on the stack before invoking any listener. Longer lists use the existing general Rust dispatcher. The plan contains borrowed function, receiver and scope pointers for this traversal only. A listener can remove entries, recursively dispatch, change propagation, suspend or throw without replacing the outer snapshot. Rust checks for an exception after every invocation and never retries a partially executed plan.

A verified two-instruction getter on the contracts Event class allows reading the private boolean directly. The class, method, opcodes, property declaration, type and offset must match. Overrides, hooks, lazy objects and uninitialized slots retain real method calls. Only class metadata lives past one dispatch and the request shutdown hook resets it.

The [cache probe](integration/dispatch-cache.php) checks weak arguments, exceptions and stopped events. During development a public internal method caused the tracing JIT to repeat a dispatch after an exception in a caller loop. The [replay check](integration/dispatch-replay.php) failed at iteration 38 on that prototype. Retaining the PHP frame passed 4,096 iterations. Suppressing propagation stops in a private build failed two [boundary cases](tests/DispatchCacheTest.php).

A separate local comparison matched pinned PHP, the PHP adapter and the previous and current extension on 16,384 scenarios per configuration. It covered CLI with and without OPcache, tracing JIT, dynamic loading and 64 requests in a reused FPM worker with and without preload. The cases varied names, event and dispatcher classes, listener counts up to 40, removals, propagation and exceptions. Cycles were collected every 128 iterations.

### Dispatch measurements

The same strict runner with 11 rounds of 18,000 operations on macOS arm64 and PHP 8.5.6 recorded 18 lower native medians out of 23. Timings are nanoseconds per warm call. The last column counts paired rounds with a lower native time.

| Operation | Pinned PHP | Extension | Faster rounds |
| --- | ---: | ---: | ---: |
| empty | 82.0 | 74.9 | 11/11 |
| dispatch 1 | 145.0 | 128.4 | 11/11 |
| stoppable 1 | 161.6 | 127.6 | 11/11 |
| stopped 1 | 122.3 | 71.4 | 11/11 |
| dispatch 4 | 295.3 | 264.0 | 11/11 |
| stoppable 4 | 350.4 | 269.1 | 11/11 |
| stopped 4 | 121.9 | 70.9 | 11/11 |
| dispatch 16 | 825.4 | 781.2 | 11/11 |
| stoppable 16 | 1060.9 | 800.7 | 11/11 |
| stopped 16 | 121.4 | 72.1 | 11/11 |

The strict command exited with status 1. The cases without a lower native median were `argument`, `present`, `priority 1`, `priority 4`, `priority 16`. Larger groups, cold construction and application workloads need their own measurements.
