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
The EventDispatcher supplemental cases total 198 tests and 487 assertions per backend; later request data bag, construction, URI, body, method, publication, network, path, negotiation and state/rendering additions bring the combined runner to 576 cases and 1,516 assertions.
The three new files add two property-hook regressions, four dispatch-selection cases and ten reflection-inference cases.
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
The native implementation inventory and its component gate are complete at the boundary above.
HttpFoundation now starts with the ParameterBag slice documented separately in `HTTP_FOUNDATION.md`; each new revision has its own CI result.
The native support matrix remains PHP 8.5 on macOS ARM64 and the validated Linux runner; ZTS, native Windows and other PHP versions are not inferred from upstream PHP-only jobs.
