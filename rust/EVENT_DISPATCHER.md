# EventDispatcher component boundary

This inventory applies to the pinned Symfony 8.3 source in `baseline.json` and the PHP 8.5 extension.
It describes the native policy and the PHP code retained for compatibility.
It does not claim that every PHP method has become an internal Zend class or that Rust is faster on these workloads.

## Implementation inventory

| Surface | Rust responsibility | Retained PHP boundary |
| --- | --- | --- |
| EventDispatcher | Dispatch selection, registry operations, priority order, invocation, propagation, optimized lazy caches and subscriber removal | Signatures, event class names, uninitialized-property detection, cache invalidation, protected hooks and scoped closures |
| EventDispatcherInterface, EventSubscriberInterface, AsEventListener | Existing contracts consumed by the native implementation | Interface declarations and reflection-visible attribute metadata |
| GenericEvent | Virtual presence checks, lookup, missing-argument selection and conditional removal | Direct property reads and writes, hooks, unset initialization, typed-reference assignment, ArrayAccess forwarding and ArrayIterator creation |
| ImmutableEventDispatcher | None | The original class |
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

[DispatcherSlots](src/dispatcher_slots.rs) binds a temporary array of references to the calling dispatcher's declared properties. Rust checks the PHP method scope, the receiver and the identity of each reference before clearing the argument. The receiver stays alive and Rust reacquires each slot when needed. Shared arrays and callback adapters keep their existing access protocol.

[Dispatch](src/dispatch.rs) releases the registry and cache snapshots before invoking a factory or listener. Otherwise an exception trace could retain a lazy wrapper from a different event. The [clone isolation cases](tests/DispatcherCloneIsolationTest.php) exercise cloning inside active calls and after a retained exception.

Argument assignment deliberately uses the original PHP property-offset operation.
Acquiring a reference after a null-coalescing initialization check reads a hooked property twice, which can select another backing array.
The new property tests catch that discrepancy while all previous reference, destructor and unset-property tests stay unchanged.

## Verification

The complete unchanged component suite passes in PHP and native modes: 288 tests and 636 assertions per backend.
The [listener read cases](tests/ListenerReadsTest.php) add six tests and 88 assertions and the [dispatch cache cases](tests/DispatchCacheTest.php) add six tests and 38 assertions. The [event lookup cases](tests/EventLookupTest.php) add seven tests and 64 assertions. The [repeated listener cases](tests/RepeatedListenerTest.php) add 13 tests and 81 assertions. The combined supplemental runner covers 3,079 cases and 19,038 assertions per backend, including the [header map cases](tests/HeaderMapTest.php), [request data cases](tests/RequestDataMethodsTest.php), [compact JSON cases](tests/RequestObjectBodyTest.php), [path matcher cases](tests/MatcherSubjectTest.php), [bag constructor cases](tests/ParameterBagConstructorTest.php) and [Accept list cases](tests/RequestAcceptListTest.php).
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

A sort that must run a factory, a pending removal, a null name or a lazy object takes the scoped path. A subclass uses the same reads, since it inherits the private slots at the same offsets. PHP keeps virtual calls and existing Rust operations handle callbacks and sorting. The two public methods reflect as internal when the native trait is active. The PHP trait supplies the same signatures without the extension, on older builds, with OPcache preload or after dynamic loading.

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

The public `dispatch()` method stays in PHP. Its private trait method enters Rust for the exact dispatcher and selects the current optimized list or an empty result. A cache miss builds the optimized list natively when every listener is a closure, a public method or a lazy factory. [Subclasses and lazy listeners](#subclasses-and-lazy-listeners) have their own rules. The original methods handle lazy dispatchers, observers, by-reference parameters, wrapped listeners and non-packed lists. A PHP trait keeps the same adapter usable without the extension, with an earlier release, during preload and with dynamic loading.

Zend keeps the packed array alive through each callback. A listener can remove entries, recursively dispatch, change propagation, suspend or throw without replacing the outer snapshot. Rust releases its borrow of the list before calling any PHP code. Each traversal has its own storage.

A verified two-instruction getter on the contracts Event class allows reading the private boolean directly. The class, method, opcodes, property declaration, type and offset must match. Overrides, hooks, lazy objects and uninitialized slots retain real method calls. Only class metadata lives past one dispatch and the request shutdown hook resets it.

The [Zend bridge](src/zend_bridge.c) retains up to eight propagation methods and property offsets by exact event class. The registry and current object still supply the listeners and stopped flag for each dispatch. New classes replace older entries in insertion order. The [Rust loop](src/dispatch.rs) receives the method and offset by value before invoking a listener. A nested dispatch or a suspended fiber may replace every cached class without changing the checks for the outer event.

The [reuse cases](tests/KernelEventReuseTest.php) cycle through two or three classes. Ignoring the propagation method on a cache hit in a separate build caused both cases to fail with and without preload. The [eviction cases](tests/KernelPropagationTest.php) use ten classes to exercise nested dispatch, a virtual getter that throws, event collection and suspension. Those cases alone passed with the broken build because the longer sequence displaced every entry before reuse. The [kernel comparison](HTTP_KERNEL.md#alternating-events-and-empty-closures) measures a complete request including termination.

The [cache probe](integration/dispatch-cache.php) checks weak arguments, exceptions and stopped events. During development a public internal method caused the tracing JIT to repeat a dispatch after an exception in a caller loop. The [replay check](integration/dispatch-replay.php) failed at iteration 38 on that prototype. Retaining the PHP frame passed 4,096 iterations. Suppressing propagation stops in a private build failed two [boundary cases](tests/DispatchCacheTest.php).

A separate local comparison matched pinned PHP, the PHP adapter and the previous and current extension on 16,384 scenarios per configuration. It covered CLI with and without OPcache, tracing JIT, dynamic loading and 64 requests in a reused FPM worker with and without preload. The cases varied names, event and dispatcher classes, listener counts up to 40, removals, propagation and exceptions. Cycles were collected every 128 iterations.

## Subclasses and lazy listeners

A subclass keeps its virtual `callListeners()`. The [Zend bridge](src/zend_bridge.c) calls an override as a normal method and only skips the inherited implementation. An overridden `getListeners()` still takes the scoped path. The bridge runs closures and public methods from the sorted list directly. Any other listener in the list sends the whole list to `callListeners()` before the first callback.

A lazy listener leaves a PHP reference in the optimized cache, even after its first call. [Rust](src/dispatch/lazy.rs) reads that reference again when the dispatch reaches it, since an earlier callback may have replaced it. Until its first call the cache holds the same wrapper closure that `optimizeListeners()` declares. Rust builds this first list and hands it to `callListeners()`, so the first dispatch keeps its frames. A later dispatch can still meet a wrapper after a stopped event. Rust then runs the factory at the same point without entering the wrapper.

The native entry points release the dispatcher from their own arguments. An exception trace copies arguments and used to keep a clone alive. That clone could share a priority list with its original when a factory had cloned the dispatcher during a sort.

`removeListener()` updates the live arrays [directly](src/dispatch/direct.rs). `addListener()` and `addSubscriber()` run the original PHP code: a call to Rust costs more than their array writes, which slowed down applications that create many dispatchers, such as forms. A removal that involves a lazy listener keeps the previous path. Each match leaves its priority group before the group is removed, because an active sort can hold the group by reference.

Local medians in nanoseconds per call on macOS arm64 with PHP 8.5.6 and CLI OPcache. The rows with a new dispatcher include its construction and registration.

| Operation | Original Symfony | Previous extension | Extension |
| --- | ---: | ---: | ---: |
| Warm lazy listener | 138 | 702 | 118 |
| Five warm lazy listeners | 284 | 1,146 | 283 |
| Subclass, one listener | 189 | 703 | 134 |
| Subclass overriding `getListeners()` | 222 | 747 | 641 |
| Subclass overriding `callListeners()` | 190 | 717 | 178 |
| New dispatcher, first closure | 569 | 1,839 | 936 |
| New dispatcher, first lazy listener | 896 | 2,652 | 1,743 |
| New dispatcher, first `getListeners()` | 678 | 1,107 | 772 |
| `addListener()` then `removeListener()` | 289 | 706 | 432 |

Registration, removal, first calls and an overridden `getListeners()` remain slower than the original. Most of that cost is in the PHP adapters, which pass references and closures.

A comparison against the original component agreed on 54,000 random scenarios, including the private arrays after each operation. It covered ten dispatcher classes, reentrant factories, removal during a sort, exceptions, clones and stopped events.

### Registration and first dispatch

`callListeners()` uses the checked call path from its first call, and [Rust](src/subscriber.rs) removes the usual subscriber declarations directly from the registry. A dispatcher that overrides `removeListener()`, a numeric event name and an unusual declaration keep the method calls.

| Operation (ns) | PHP | Previous extension | Extension |
| --- | ---: | ---: | ---: |
| First dispatch, one listener | 450 | 679 | 524 |
| First dispatch, five listeners | 1,067 | 1,690 | 1,169 |
| First dispatch, twenty listeners | 3,122 | 4,914 | 3,191 |
| Add a subscriber with four listeners | 578 | 1,699 | 1,074 |
| Remove it | 1,340 | 2,412 | 1,670 |

The rows of this page that register a listener or a subscriber were measured before registration returned to PHP. Adding a subscriber with two listeners to a new dispatcher now takes 410 ns with the extension and 424 ns without it. A random comparison of 100,000 sequences found no difference with PHP. The previous extension threw an `Exception` instead of an `Error` in 3,540 of them, when a listener replaced the event with an object that cannot be stopped. The [tests](tests/SubscriberDirectRegistrationTest.php) run on both backends.

## Compiled listeners

[CompiledEventDispatcher](../src/Symfony/Component/EventDispatcher/CompiledEventDispatcher.php) reads the current delegate before consulting its cache. [Rust](src/compiled.rs) resolves a service only when reached. It releases the reference to the service cache before calling the locator and opens the current property again when the locator returns. The listener cache is opened only for publication. This lets a locator or a listener clone the dispatcher and call `shutdown()` on its copy without resetting the original. A reset on the original still takes effect.

PHP builds the lists that a first dispatch in Rust cannot store. Once a list is resolved, PHP calls the listeners of an ordinary event itself, because a call from Rust costs as much as one from PHP. For stoppable events Rust checks propagation before each listener and calls it.

The [direct handler](src/zend_bridge.c) reads the event and its name from the frame of `dispatch()`, and [Rust](src/dispatch/compiled.rs) prepares one listener at a time. An event stopped early costs the same for 1 or 100 listeners. A listener with a by-reference parameter ends the work of Rust, and PHP continues at its position. An exception ends the dispatch without retrying the call.

[Eight tests](tests/CompiledListenerTest.php) exercise clone isolation, suspension, exceptions, reentrant construction, references and propagation. Two fail against the [previous sources and binary](https://github.com/taciclei/symfony/commit/af26228facb185e00ce54ee028da4827d8291b31). A separate local comparison ran 4,096 seeded scenarios with four dispatches each. The PHP adapter, the candidate and the previous binary with the updated adapter matched the pinned results on PHP 8.5.6. The PHP 8.5.14 debug build matched its own reference.

A separate macOS arm64 run instrumented PHP 8.5.14 NTS and the existing C bridge with AddressSanitizer. With `USE_ZEND_ALLOC=0` it passed all 288 EventDispatcher tests, 69 boundary cases and the 4,096 generated scenarios. This local run used a release Rust build and disabled leak detection. It leaves sanitizer CI and threaded PHP validation open.

The [six public workloads](PERFORMANCE.md#dispatcher-calls) check both returned event identity and the expected number of calls. Each workload warms its cache once. They exclude initial resolution. Events that continue through a propagation check still pay for the transition into the extension. Small differences on ordinary lists can change sign between runs.

In a [separate comparison](performance/compiled-listener-comparison.csv) on PHP 8.5.6 NTS with CLI OPcache on macOS arm64, `compiledStoppable` took 132.81 ns with pinned Symfony, 234.73 ns with `ac57110677` and 222.11 ns with `c8131abf90`. These are medians over 21 rounds of 65,000 calls, rotating the three processes. The new path took less time in all 21 rounds against the previous extension. Its median was still 67.2% higher than pinned PHP. The PHP adapter built a reference array and entered the extension for the call.

Without this array, and with ordinary events left to PHP, the lowest of 11 rounds of 20,000 calls and the instructions per call are:

| Dispatch | Pinned PHP | Before | Now |
| --- | ---: | ---: | ---: |
| `compiledStoppable` | 132 ns | 191 ns | 136 ns |
| `compiledFourListeners` | 242 ns | 238 ns | 238 ns |
| `compiledEmpty` | 71 ns | 76 ns | 76 ns |
| Stoppable, one listener | 1,958 | 2,852 | 1,960 |
| Stoppable, 4 listeners | 4,519 | 4,773 | 3,682 |
| Stoppable, 100 listeners | 85,060 | 205,889 | 56,709 |
| Already stopped, 100 listeners | 1,485 | 14,013 | 1,385 |

An empty dispatch has the same number of instructions as in PHP. The remaining difference is 2 to 5 ns.

The 4,096 seeded scenarios matched pinned PHP with JIT off, with tracing JIT and on PHP 8.5.14 debug. The 288 original EventDispatcher tests and 79 additional listener and clone cases passed on the debug build. These tests and the same scenarios also passed with AddressSanitizer enabled for PHP 8.5.14 and the Zend bridge. The Rust library used its normal release settings. This run disabled Zend's allocator and leak detection.

Medians in ns over five fresh processes per version on PHP 8.5.6 with CLI OPcache, macOS arm64:

| Stoppable event | Pinned PHP | Previous extension | Extension |
| --- | ---: | ---: | ---: |
| One listener | 103 | 192 | 161 |
| Two listeners | 156 | 366 | 209 |
| Four listeners | 279 | 602 | 290 |
| Ten listeners | 594 | 1,321 | 501 |
| Four listeners, custom propagation check | 281 | 605 | 375 |
| One by-reference listener | 109 | 214 | 225 |

Short lists remain slower than pinned PHP. The adapter creates an array with two references before each call, which takes about 42 ns in an isolated measurement. A random comparison of 12,000 dispatchers matched pinned PHP for calls, propagation checks, exceptions, Fibers, clones and shutdowns.

### First dispatch

PHP-FPM builds the dispatcher again for each request, so the first dispatch of an event matters more than the following ones. PHP creates one wrapper per listener, and each wrapper fetches its service, replaces itself and calls the listener. The extension used to create these wrappers through callbacks. [Rust](src/dispatch/compiled.rs) now fetches and calls the listeners in one pass and stores the resolved list at the end.

| First dispatch (ns) | Pinned PHP | Previous extension | Extension |
| --- | ---: | ---: | ---: |
| No listener | 130 | 310 | 169 |
| One listener | 558 | 2,169 | 569 |
| Five listeners | 2,116 | 9,131 | 1,823 |
| Twenty listeners | 7,831 | 34,754 | 6,578 |

These are the lowest of 22 rounds on PHP 8.5.6 with CLI OPcache, macOS arm64, with a small locator written in PHP.

A nested dispatch of the same event runs the listeners that are already resolved, as in PHP. The two dispatches share the listeners that they resolve, and the first one to finish stores the list. A shutdown is detected by a number that Rust writes next to the services, because the services may be fetched again before the dispatch continues. Before, Rust could ask the locator twice for a service, or keep a listener that PHP forgets. The state of a first dispatch lives on the heap: after a [fatal error](tests/CompiledFatalErrorTest.php), a shutdown function can dispatch the same event while the frame and the fiber that ran it are gone.

A by-reference parameter, a magic, static or inaccessible method and a generator in the map use the wrappers of PHP from that listener on. An exception stores nothing, and the next dispatch starts again with the services already fetched. After a stopped event, the next dispatch uses the wrappers of PHP, so that an event stopped each time does not repeat the first dispatch. A nested dispatch that is stopped builds these wrappers at once, for the outer dispatch. The dispatcher no longer raises a warning when a listener declares its third parameter by reference.

The tests of the [first](tests/CompiledFirstDispatchTest.php) and [following](tests/CompiledRepeatedDispatchTest.php) dispatches run on both backends. The [shutdown tests](tests/CompiledShutdownTest.php) cover the nested cases. A local comparison of 50,000 random dispatchers, with nested dispatches, exceptions and shutdowns, found 5 differences, against about 200 before. They need an event that was stopped or failed, then a listener of the same event that shuts the dispatcher down: Rust then asks for a service that PHP still has in its list. A clone made during a first dispatch can also ask for a service again. Scenarios that combine shutdowns, clones, failures and listeners that replace the event with null differ in 0.5% of cases, against 3% before.

## Uncommon calls

A native call only pays off when it replaces more work than it adds. These calls now run the PHP of Symfony, because Rust was slower for them: `addListener()`, `removeListener()`, `addSubscriber()` and `shutdown()` of a compiled dispatcher, every read of a `ScopedEventDispatcher`, and the deletion of an argument of a `GenericEvent`. The functions of the extension are still registered for older sources.

Rust now answers `hasListeners()` without a name, unless a subclass can override that call, and `getListenerPriority()` for an array. A lazy listener still resolves in PHP order.

A dispatch of a compiled event that fails keeps its wrappers in memory from the second failure, as PHP does from the first one. The first failure costs nothing more.

Instructions per call on macOS with PHP 8.5, against the original PHP and the previous extension:

| Call | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| Every listener of a dispatcher | 4,821 | 30,415 | 5,485 |
| `hasListeners()` without a name | 2,466 | 12,098 | 1,032 |
| Priority of an array | 2,389 | 6,236 | 1,635 |
| Add and remove a listener | 4,626 | 6,321 | 4,680 |
| Compiled event that fails again | 8,502 | 15,329 | 9,375 |

A listener that throws keeps 10% to 21% more instructions than PHP: the native frame is part of the trace. A listener that takes the event by reference also stays slower.

When Rust refuses a list that is already resolved, `EventDispatcher` now calls these listeners in PHP instead of trying again through three adapters. `ScopedEventDispatcher` reads its own list and calls it without the generic path for subclasses, with or without the extension.

| Instructions per call | PHP | Before | Now | Now, no extension |
| --- | ---: | ---: | ---: | ---: |
| Listener by reference | 2,998 | 11,939 | 3,715 | 3,064 |
| Scoped dispatcher, one listener | 4,953 | 11,248 | 3,866 | 4,126 |
| First compiled dispatch, one listener | 10,724 | 10,423 | 10,105 | 10,789 |
| First compiled dispatch, event already stopped | 5,361 | 5,477 | 5,101 | 5,426 |

The [tests](tests/ResolvedReferenceListenerTest.php) run on both backends.

## Repeated listeners

Rust groups consecutive registrations of the same closure by object identity. It resolves every group before the first call. By-reference parameters, references in the list, generators, deprecated targets and unsupported handlers return the entire list to the scoped dispatcher. Up to 32 entries use stack storage. Zend allocates temporary storage for 33 to 4,096 entries and frees it after the traversal. Longer lists use the general dispatcher.

Each registration still gets a propagation check and its own Zend VM frame with the event, name and dispatcher. Zend retains the closure, passes the bound receiver or class scope, restores the previous execution context and releases the return value before the next registration. Exceptions from the callback or the destructor end the traversal without retrying any calls.

The [13 additional cases](tests/RepeatedListenerTest.php) cover the storage limits, bound receivers, argument order, propagation, a late by-reference parameter, exceptions and removal during Fiber suspension. Limiting each group to one invocation in an isolated build caused nine failures. A separate comparison agreed on 16,384 sequences per configuration across pinned PHP, the PHP adapter and both extension versions. It covered CLI with OPcache off, on and under tracing JIT, dynamic loading and 64 requests in a reused FPM worker with and without preload. Additional scope and return checks agreed with JIT disabled and in tracing and function modes.

A local comparison on PHP 8.5.6 with OPcache on macOS arm64 timed 11 rounds of 4,500 warm dispatches. Closures updated a counter checked after each workload. The extension had a lower median than pinned PHP in 35 of 35 workloads and a lower median than `dbee42c283` in 35 of 35. Times are nanoseconds per dispatch. The final column compares the extension against pinned PHP in paired rounds.

| Registrations | Pinned PHP | Previous extension | Extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Same closure × 1 | 149.6 | 137.8 | 131.2 | 11/11 |
| Same closure × 16 | 902.7 | 887.0 | 796.4 | 11/11 |
| Distinct × 16 | 885.2 | 886.4 | 843.9 | 10/11 |
| Distinct × 32 | 1,661.2 | 1,703.8 | 1,585.2 | 10/11 |
| Distinct × 33 | 1,717.0 | 4,987.0 | 1,626.2 | 10/11 |
| Same closure × 64 | 3,236.3 | 9,156.6 | 2,828.4 | 11/11 |
| Distinct × 64 | 3,245.9 | 9,085.4 | 3,108.1 | 9/11 |
| Pairs × 64 | 3,280.1 | 9,138.7 | 3,177.2 | 7/11 |
| Alternating × 64 | 3,278.6 | 9,103.1 | 3,098.6 | 8/11 |
| Groups of eight × 64 | 3,244.3 | 9,148.8 | 2,947.5 | 9/11 |
| Distinct × 96 | 4,807.2 | 13,389.5 | 4,578.8 | 10/11 |

### PHP debug builds

On PHP compiled with `--enable-debug`, Zend aborts the process if a fixed-arity internal method accepts an extra positional argument. Symfony accepts these arguments. The extension leaves the public EventDispatcher and HttpFoundation traits to PHP on that build, keeping the private dispatch and priority methods native when preload is off. Release builds register the same methods as before.

The PHP 8.5.14 debug run passed 314 tests with 819 assertions across the original EventDispatcher suite and the dispatch cache, event lookup and repeated listener cases. The native dispatcher also matched the 16,384-sequence comparison. A separate set of 16 extra-argument calls passed. With the five additional files checking public method reflection, 353 tests and 5,040 assertions passed under preload. Without preload, five tests expect `ReflectionMethod::isInternal()` to return true on a loaded extension. The debug PHP adapters return false.

A separate run of the full supplemental suite on that debug VM stops at the throwing destructor in `JsonResponseBoundaryTest::testTemporaryDataIsReleasedBeforeTypedContentCall`. The same Zend assertion reproduced with the original pinned response classes and no extension. The release VM completed both full suites. The optimized library for PHP 8.5.6 was byte-identical before and after the debug registration change.

### Dispatch measurements

The strict comparison on macOS arm64 with PHP 8.5.6 recorded 23 lower native medians out of 23 across 11 rounds of 18,000 operations. Times are nanoseconds per warm call. The last column counts paired rounds with a lower native time.

| Operation | Pinned PHP | Extension | Faster rounds |
| --- | ---: | ---: | ---: |
| empty | 80.9 | 73.9 | 11/11 |
| missing | 46.8 | 38.5 | 11/11 |
| absent | 49.4 | 38.7 | 11/11 |
| argument | 63.6 | 37.5 | 11/11 |
| present | 43.2 | 37.2 | 11/11 |
| dispatch 1 | 145.1 | 125.8 | 11/11 |
| stoppable 1 | 161.0 | 125.0 | 11/11 |
| stopped 1 | 123.3 | 73.7 | 11/11 |
| has 1 | 84.9 | 43.7 | 11/11 |
| get 1 | 77.9 | 47.7 | 11/11 |
| priority 1 | 133.5 | 83.4 | 11/11 |
| dispatch 4 | 290.1 | 233.5 | 11/11 |
| stoppable 4 | 347.9 | 238.9 | 11/11 |
| stopped 4 | 123.3 | 73.8 | 11/11 |
| has 4 | 84.3 | 43.1 | 10/11 |
| get 4 | 79.3 | 49.1 | 10/11 |
| priority 4 | 131.1 | 85.1 | 11/11 |
| dispatch 16 | 822.8 | 665.3 | 10/11 |
| stoppable 16 | 1064.5 | 681.7 | 11/11 |
| stopped 16 | 120.6 | 73.1 | 11/11 |
| has 16 | 83.7 | 43.0 | 11/11 |
| get 16 | 79.9 | 48.0 | 11/11 |
| priority 16 | 131.6 | 86.4 | 11/11 |

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50452234925/job/155673077374) at `dbee42c283` recorded 22 lower native medians in 23 cases. Dispatch with 16 registrations measured 1,063.4 ns against 1,054.1 ns for PHP. The earlier [Linux run](https://github.com/taciclei/symfony/actions/runs/50448518294/job/155661277196) at `141d36d35c` recorded 23 of 23. Compare both backends within the same run. Cross-platform performance, cold construction and application workloads still need validation.
