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
The [listener read cases](tests/ListenerReadsTest.php) add six tests and 88 assertions and the [dispatch cache cases](tests/DispatchCacheTest.php) add six tests and 38 assertions. The [event lookup cases](tests/EventLookupTest.php) add seven tests and 64 assertions. The combined supplemental runner covers 3,011 cases and 18,522 assertions per backend, including the [header map cases](tests/HeaderMapTest.php), [request data cases](tests/RequestDataMethodsTest.php) and [compact JSON cases](tests/RequestObjectBodyTest.php).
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

## Argument and priority lookups

On the exact GenericEvent class, Zend checks the protected argument slot and Rust uses the same key lookup as the parameter bags. A stored null is present. The result is a dereferenced, copy-on-write PHP value. String coercion happens before borrowing the table, so a key object's conversion may replace it. A missing value uses the existing exception path. Subclasses, lazy objects, hooks and observed calls retain virtual presence checks and scoped property access. As for listener reads, reflection identifies the public methods as internal while the native trait is active.

The public PHP priority method checks the callable signature once. Rust searches numeric buckets in their current order without sorting, changing a PHP array cursor or taking references to entries. Removing a listener may leave holes. Sorting the dispatcher can change which registration of a duplicate comes first. The comparison preserves identity and equal first-class method closures. Array needles and pending removals use the existing scoped operation before any factory runs.

The [JIT probe](integration/event-lookup.php) checks 4,096 iterations with and without preload. Returning a missing result for a stored null and shifting priorities in an isolated extension caused three failures in the [boundary cases](tests/EventLookupTest.php). The test sources did not change. Separate runs of 16,384 scenarios per configuration matched pinned PHP, the PHP adapter and the previous and current extensions in CLI with OPcache off, on and under tracing JIT. Each FPM run used 64 requests in one worker, with and without preload. Dynamic loading after the PHP traits had been bound returned the same results.

## Cached dispatch

The public `dispatch()` method stays in PHP. Its private trait method enters Rust for the exact dispatcher and selects the current optimized list or an empty result. A cache miss with registered listeners still builds the optimized list through the scoped path. The original methods also handle subclasses, lazy dispatchers, observers, by-reference parameters, wrapped listeners and non-packed lists. A PHP trait keeps the same adapter usable without the extension, with an earlier release, during preload and with dynamic loading.

Zend pins the packed array through each callback. Rust prepares up to 32 call records on the stack before invoking any listener. Longer lists use the existing general Rust dispatcher. The plan contains borrowed function, receiver and scope pointers for this traversal only. A listener can remove entries, recursively dispatch, change propagation, suspend or throw without replacing the outer snapshot. Rust reuses one argument frame per traversal. Consecutive registrations of an identical closure reuse the checked target and each still receives its own invocation. Zend destroys each return value before checking for an exception, including a throwing destructor. Rust never retries a partially executed plan.

A verified two-instruction getter on the contracts Event class allows reading the private boolean directly. The class, method, opcodes, property declaration, type and offset must match. Overrides, hooks, lazy objects and uninitialized slots retain real method calls. Only class metadata lives past one dispatch and the request shutdown hook resets it.

The [cache probe](integration/dispatch-cache.php) checks weak arguments, exceptions and stopped events. During development a public internal method caused the tracing JIT to repeat a dispatch after an exception in a caller loop. The [replay check](integration/dispatch-replay.php) failed at iteration 38 on that prototype. Retaining the PHP frame passed 4,096 iterations. Suppressing propagation stops in a private build failed two [boundary cases](tests/DispatchCacheTest.php).

A separate local comparison matched pinned PHP, the PHP adapter and the previous and current extension on 16,384 scenarios per configuration. It covered CLI with and without OPcache, tracing JIT, dynamic loading and 64 requests in a reused FPM worker with and without preload. The cases varied names, event and dispatcher classes, listener counts up to 40, removals, propagation and exceptions. Cycles were collected every 128 iterations.

### Dispatch measurements

The strict comparison on macOS arm64 with PHP 8.5.6 recorded 23 lower native medians out of 23 across 11 rounds of 18,000 operations. Times are nanoseconds per warm call. The last column counts paired rounds with a lower native time.

| Operation | Pinned PHP | Extension | Faster rounds |
| --- | ---: | ---: | ---: |
| empty | 81.8 | 73.7 | 11/11 |
| missing | 47.1 | 38.0 | 11/11 |
| absent | 49.0 | 39.2 | 11/11 |
| argument | 63.7 | 37.6 | 11/11 |
| present | 43.0 | 37.3 | 11/11 |
| dispatch 1 | 145.2 | 129.5 | 11/11 |
| stoppable 1 | 162.8 | 129.6 | 11/11 |
| stopped 1 | 125.7 | 72.4 | 11/11 |
| has 1 | 82.4 | 43.4 | 11/11 |
| get 1 | 78.1 | 48.1 | 11/11 |
| priority 1 | 131.9 | 83.2 | 11/11 |
| dispatch 4 | 293.8 | 262.6 | 11/11 |
| stoppable 4 | 349.3 | 264.0 | 11/11 |
| stopped 4 | 123.3 | 71.4 | 11/11 |
| has 4 | 82.9 | 43.4 | 11/11 |
| get 4 | 78.1 | 48.0 | 11/11 |
| priority 4 | 131.9 | 83.7 | 11/11 |
| dispatch 16 | 822.6 | 775.9 | 11/11 |
| stoppable 16 | 1059.3 | 791.9 | 11/11 |
| stopped 16 | 123.7 | 72.1 | 10/11 |
| has 16 | 84.3 | 43.0 | 11/11 |
| get 16 | 80.6 | 49.5 | 11/11 |
| priority 16 | 133.7 | 84.3 | 11/11 |

The strict local run passed. The [preceding Linux build](https://github.com/taciclei/symfony/actions/runs/50446996829) had 17 lower native medians out of 23. Its 16-listener dispatch measured 1,118.2 ns against 1,051.4 ns for PHP. The [next Linux run](https://github.com/taciclei/symfony/actions/runs/50448518294/job/155661277196) at `141d36d35c` recorded lower native medians in all 23 cases over seven rounds of 10,000 calls. Sixteen registrations took 505.1 ns against 541.8 ns for the PHP source on that runner. Compare only the two backends within the same run. A separate local comparison with 16 distinct closures measured 784.7 ns against 829.9 ns for PHP. These timings cover warm calls. Larger groups, cold construction and application workloads need their own measurements.
