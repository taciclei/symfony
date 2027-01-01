# Symfony Rust core

This project replaces Symfony internals one component at a time with a PHP extension written in Rust.
Applications keep the Symfony PHP API, and Doctrine, Twig and other external libraries remain PHP dependencies.

An optional [application server](server/README.md) keeps the kernel in memory between requests. It is a separate program and does not require the extension. [Packages](PACKAGE.md) explains how to build and install binaries of both.

An experimental [library](app/README.md) writes new JSON APIs in Rust with the behavior of Symfony, without PHP. It cannot run an existing PHP application.

[Performance by component](PERFORMANCE.md) tracks elapsed time against the pinned PHP implementation. Each workload links to the measured revision and raw samples. Application timings are reported separately.

The [public call comparisons](tools/benchmark-component-calls.py) use three fresh PHP processes per round. The baseline uses the pinned component. The other two runs use the same branch with the extension disabled and enabled. Each runs the same [checked workload](benchmarks/component-calls.php) and alternates execution order by round.

| Suite | Measured calls |
| --- | --- |
| [dispatcher-calls](PERFORMANCE.md#dispatcher-calls) | A single listener through EventDispatcher and five compiled cases covering listener count and propagation |
| [container-calls](PERFORMANCE.md#container-calls) | A shared service already registered in the container |
| [foundation-calls](PERFORMANCE.md#foundation-calls) | A session attribute in MockArraySessionStorage, IPv4 subnet hit and miss, a new request behind two private proxies, eight JSON streams of 1,000 items, three header sets, two server event producers and two parameter reads through a property hook |

The private proxy case uses one tenth of the iteration budget. Each JSON stream uses one five-hundredth of the budget and includes the PHP output buffer. The eight streams cover two-field rows, numbers, strings, empty arrays, nested data, a string-keyed map, longer UTF-8 text and rows containing an object. Each uses the same generator and checks the complete output against the PHP encoder. The benchmark checks the response bytes and listener invocation counts. The [header and event cases](HTTP_FOUNDATION.md#header-and-event-callback-measurements) time repeated calls on existing responses. The event receiver counts deliveries without writing to a socket.

Refresh all three groups with `python3 rust/tools/report-performance.py --refresh dispatcher-calls container-calls foundation-calls --extension "$extension"`. Slower calls count against each component in the summary.

The [JSON API calls](benchmarks/api-calls.php) cover Serializer with the messages of Messenger, Validator, PropertyAccess, Yaml, [JsonPath](JSON_PATH.md), [JsonStreamer](JSON_STREAMER.md), [Mime](MIME.md), [error responses](ERROR_HANDLER.md), [ObjectMapper](OBJECT_MAPPER.md) and [Uid](UID.md). The runner stops when a result differs from pinned PHP. Refresh them with `python3 rust/tools/report-performance.py --refresh serializer-calls validator-calls property-calls yaml-calls json-path-calls --extension "$extension"`.

The [container availability](PERFORMANCE.md#container-availability), [retrieval](PERFORMANCE.md#container-service) and [construction and recovery](PERFORMANCE.md#container-recovery) suites exercise `has()`, `initialized()` and `get()` with and without compiler preload. Run `python3 rust/tools/report-performance.py --refresh container-availability container-availability-preload container-service container-service-preload container-recovery container-recovery-preload --extension "$extension"` to refresh all six suites. The DI notes compare [service retrieval](DEPENDENCY_INJECTION.md#native-get-handler), [availability](DEPENDENCY_INJECTION.md#rust-handlers-and-live-maps) and [construction](DEPENDENCY_INJECTION.md#rust-construction-and-rollback-handlers) with the preceding extension.

The [scoped container calls](DEPENDENCY_INJECTION.md#scoped-calls-and-shared-service-lookups) check argument conversions and private reader scope in Rust. The [lookup comparison](DEPENDENCY_INJECTION.md#measurements-of-scoped-calls) measures repeated and alternating identifiers against pinned PHP and the previous extension.

The [generated locator](DEPENDENCY_INJECTION.md#generated-service-locators) uses the same Rust checks for user closures as `Container::get()`. Run `python3 rust/tools/report-performance.py --refresh container-locator container-locator-preload --extension "$extension"` to update its [ordinary](PERFORMANCE.md#container-locator) and [compiler-preloaded](PERFORMANCE.md#container-locator-preload) measurements. The benchmark also times cached type reads that remain entirely in PHP.

The [shared Rust map builder](DEPENDENCY_INJECTION.md#building-locator-maps-in-rust) handles [runtime construction](PERFORMANCE.md#container-runtime-locators), [expression factories](PERFORMANCE.md#container-expression-factories) and [locator dumps](PERFORMANCE.md#container-locator-dumps). The [comparison](DEPENDENCY_INJECTION.md#locator-map-performance) includes the previous extension. Refresh the six suites with `python3 rust/tools/report-performance.py --refresh container-runtime-locators container-runtime-locators-preload container-expression-factories container-expression-factories-preload container-locator-dumps container-locator-dumps-preload --extension "$extension"`.

The [runtime service locator](DEPENDENCY_INJECTION.md#runtime-service-factories) reads live factories, detects recursion and builds maps of closure return types in Rust. PHP invokes each closure and releases it before clearing the active service. Refresh the [ordinary](PERFORMANCE.md#container-factory) and [compiler-preloaded](PERFORMANCE.md#container-factory-preload) results with `python3 rust/tools/report-performance.py --refresh container-factory container-factory-preload --extension "$extension"`. The [three-way comparison](DEPENDENCY_INJECTION.md#runtime-factory-measurements) separates gains against PHP from changes since the previous extension.

The reference is the exact `8.3` fork commit in [baseline.json](baseline.json).
The earlier proposed `7.4` target is superseded: implementations must pass the tests already present in this fork, without changing those tests.

The first milestone is a complete MVC request cycle with native dependency injection, including container compilation, and unchanged PHP Doctrine and Twig integration.
A pilot that still uses the PHP container is an intermediate result.
Long-term validation targets include unmodified API Platform and Sylius applications, with their own unchanged tests and measured performance against production-configured PHP.
These application compatibility gates have not yet been reached; [DEVELOPMENT_PLAN.md](DEVELOPMENT_PLAN.md) defines their acceptance criteria.

## Compatibility with unmodified Symfony

Loading the extension alone leaves the ordinary Symfony methods in place. Native dispatch requires the framework adapters in this fork. Applications can keep their existing controller, service and template code. The [cached controller check](tools/test-cached-controller.py) exercises Doctrine ORM, SQLite and Twig in both modes. This check does not establish compatibility with every application or package version.

A clean checkout of `42c5c3beed` with PHP 8.5.6 produced identical case names, assertion counts and skips with and without the extension at `f9f3199808`.

| Original suite | Cases per backend | Assertions | Existing skips |
| --- | ---: | ---: | ---: |
| DependencyInjection | 2,247 | 4,974 | 10 |
| HttpFoundation | 2,425 | 4,657 | 14 |
| EventDispatcher | 288 | 636 | 0 |

The fork also checks its own adapter calls. Five [proxy tests](tests/RequestProxyBoundaryTest.php) specifically expect Rust frames when the module is loaded. Those checks fail on an unmodified checkout with the module loaded because its PHP code never calls the adapters. The two suites for [service selection](tests/ContainerServiceSelectionTest.php) and [proxy handling](tests/RequestProxyBoundaryTest.php) pass all 23 cases on this fork, including the two checks for the original factory and destructor stacks. No test exclusions were added.

## Rust and Zend

The extension still includes substantial [C code](src/zend_bridge.c). It registers PHP entry points, uses macros from the matching PHP headers and still implements some behavior scheduled for migration. Clippy analyzes Rust source only. In Rust, calls into Zend also rely on the documented invariants of each `unsafe` block.

New Symfony logic belongs in Rust. [Private service flag writes](DEPENDENCY_INJECTION.md#private-service-flags-in-rust) are one example of replacing a C operation while retaining PHP's existing interface. The [source check](tests/test_zend_bridge.py) tracks the line count and detects additional C sources under `rust/src`. It measures the size of this boundary. Correctness is checked separately with the PHP comparison suites, debug builds and integration probes.

## Current implementation

When `symfony_rust` is loaded, EventDispatcher uses Rust for:

- dispatch selection, listener registration and invocation;
- `getListeners()`, `hasListeners()` and `getListenerPriority()`;
- listener removal, including deferred removals through PHP WeakMap;
- priority sorting, lazy factory resolution during introspection and sorting restarts after reentrant mutations;
- optimized cache construction, lazy resolution on the first invocation and replacement of the wrapper with the resolved callable;
- subscriber registration and removal, declaration formats and default-priority ordering constraints;
- GenericEvent argument lookup, presence checks and conditional removal;
- immutable dispatcher delegation and mutation rejection, and scoped dispatcher selection and merging;
- compiled dispatch, lazy service caching, ordered cache construction, thawing, introspection delegation and shutdown;
- debug listener invocation and flags, cached priority lookup, trace preparation and cleanup, invocation aggregation, request-specific reports, uncalled-listener ordering and reset;
- compiler-pass alias merging, tagged listener/subscriber registration, event-specific ordering preparation and compiled dispatcher map construction.

The original PHP paths remain available when the extension is absent, so both backends run the same suite.
Native operations propagate errors without switching back to PHP.
The registry remains in Zend-owned arrays, preserving PHP array keys, references, copy-on-write, callable identity and garbage collection.
PHP owns cache invalidation. The native listener read methods mirror the PHP signatures. Preload and dynamic loading use the PHP traits. [Debug PHP builds](EVENT_DISPATCHER.md#php-debug-builds) also keep the public PHP traits to preserve extra positional arguments.

[Cached dispatch](EVENT_DISPATCHER.md#cached-dispatch) keeps the public PHP call frame across exceptions under tracing JIT. Rust selects optimized or virtual listener lookup, invokes eligible closures and preserves the protected hook for subclasses. For [repeated listeners](EVENT_DISPATCHER.md#repeated-listeners), Rust resolves consecutive occurrences of the same closure once and checks propagation before every call. The [status hook check](HTTP_FOUNDATION.md#throwing-status-hooks-under-tracing-jit) exercises exceptions on both reads of a virtual response status.
`src/registry.rs` implements registry policy in Rust.
`src/zend_bridge.c` exposes Zend reference iteration, typed assignment, callable comparison and sorting macros using the matching PHP headers.
The native iterators retain PHP references across callbacks and release their Zend cursor on normal and exceptional exits.
This preserves factories that add or remove listeners during traversal.

The optimized path retains small PHP closures for by-reference captures, variadic argument collection and first-class callable creation in EventDispatcher's scope.
These closures delegate the optimization and first-call policy to Rust; Zend sees all captured values and can collect cycles.
The native path preserves stopped propagation without resolving services, factory and listener exceptions, cache invalidation during autoloading, cloned caches and the different argument-reference behavior of cold and warm calls.
WrappedListener objects retain their identity in the optimized cache.

`src/subscriber.rs` reads declarations and calls the dispatcher's public methods, preserving subclass overrides, argument counts, weak scalar coercions and late static binding.
The PHP default-priority callback preserves its argument types and exception formatting; Rust checks the constraints using Zend's array-cast semantics.
Array declarations are traversed natively; other groups use a small PHP generator to preserve object-iteration scope and engine warnings.
Attribute classes retain their PHP reflection metadata; the native compiler passes consume the tags produced by the existing PHP DI autoconfiguration.

[Argument and priority lookups](EVENT_DISPATCHER.md#argument-and-priority-lookups) borrow Zend arrays only when the operation cannot invoke a PHP callback. Rust reads the current priority order and preserves equal method closures. Array listeners and deferred removals retain scoped resolution.
For a plain GenericEvent, Rust distinguishes a stored null from a missing argument in a single lookup. Subclasses keep virtual `hasArgument()` calls and read the property afterwards so initialization, replacement and unsetting stay observable.
Property access and initialization, argument assignment, exception formatting, mixed-key unsetting, direct getters, ArrayAccess forwarding and ArrayIterator construction remain PHP engine glue.
A direct property-offset assignment preserves typed references, destructor reentry and property hooks without an extra getter call or a changed target array.
New hook tests reproduce both failures of the previous native reference-acquisition path; the existing unset-property test still passes without an initialization guard.

`src/scoped.rs` implements the immutable and scoped dispatchers.
The scoped merge publishes its marker before looking up inherited listeners, caps priorities without changing inherited order, and retains the wrapped dispatcher's ownership of untouched events.
PHP first-class parent callables preserve parent-method scope without recursively invoking overrides.

[Compiled dispatch](EVENT_DISPATCHER.md#compiled-listeners) preserves map order without sorting, resolves services only when reached, caches them across methods and events, and replaces cold wrappers before calling the listener.
It implements thawing into the normal dispatcher and shutdown in the original release order.
PHP closures retain callable scope, variadic arguments and visible captures; constructors, method signatures and the existing mutation deprecations remain PHP.
Non-array map groups use a PHP generator for the original iteration scope and engine warnings.

`src/values.rs` uses an owned `Property` wrapper for transient Zend references, `Result` propagation and checked PHP method calls.
No long-lived PHP object graph is stored in an opaque Rust collection.
The checked call boundary stops before changing caches when Zend leaves an exception pending.

`src/wrapped.rs` and `src/debug.rs` implement debug execution, tracking and reporting without adding unsafe code.
Original listener identity is retained in Zend arrays; repeat invocations increment an aggregate counter instead of retaining each wrapper.
Request buckets, recursive dispatch depth, stopped propagation, stale stack entries, stable report keys and reset release order keep the reference behavior.
The wrappers retain PHP reflection metadata, deferred ClassStub construction, object and callable scope, request identification, disabled-mode delegation and protected hooks.
PHP `try/finally` blocks keep stopwatch cleanup and exception chaining, including a cleanup exception that supersedes a listener exception.
Small PHP callbacks preserve magic introspection, invalid-callable errors, typed property errors after a reentrant reset, and SplObjectStorage iteration.
The native reporting comparator works on byte strings and does not overflow at extreme integer priorities.

`src/compiler.rs` and `src/compiler/` implement the three EventDispatcher compiler passes against the existing PHP container.
Alias merging retains PHP numeric-key and duplicate-value rules.
Native reflection traversal selects named event types, including unions and nullable declarations, while rejecting unsupported declarations and filtering the base Event type.
Registration preserves explicit and inferred event names, subscriber formats, lazy service references, dispatcher selection, hot-path tags and no-preload tags.
Constraint preparation groups calls by dispatcher and event, preserves explicit priorities and resolves service, method, class and container aliases before emitting any calls.
The generic `DependencyInjection\Compiler\BeforeAfterSorter` remains a PHP dependency until the DI stage.
Seed and priority-bucket sorting use Zend's sorting functions so PHP comparison and callback failures retain their original behavior.
Compilation follows decorator chains, validates every call before mutating a dispatcher, retains Reference object identity and sorts priority buckets with PHP's regular comparison rules.
PHP closures retain reflection metadata, PCRE method-name generation, DI object construction, scoped property access, deprecation formatting and exception chaining.
A dumped-container test compares two generated artifacts and exercises lazy dispatch and stopped propagation through the generated container.

At `93bc03f31a` the [Linux workflow](https://github.com/taciclei/symfony/actions/runs/50485225863) passed all 15 Rust jobs. The [performance comparison](https://github.com/taciclei/symfony/actions/runs/50485225863/job/155776004849) measured lower native medians on all 23 EventDispatcher and 731 HttpFoundation cases. The [development plan](DEVELOPMENT_PLAN.md#stage-1-eventdispatcher) records the macOS repeats and run-to-run variation.
The class-by-class native and PHP boundary is recorded in [EVENT_DISPATCHER.md](EVENT_DISPATCHER.md).

HttpFoundation now delegates ParameterBag and InputBag lookup, conversion policy, filter option handling and nested array traversal to Rust.
[Fresh parameter bags](HTTP_FOUNDATION.md#parameter-bag-construction) use Rust to share the input array until the first write. The [JIT probe](integration/parameter-constructor.php) checks the selected constructor and element references in both preload modes.
InputBag also delegates scalar validation, bulk writes and replacement sequencing, preserving incremental writes, typed references and destructor reentry.
A Rust enum keeps the bags' distinct array-flag and raw-value policies explicit while sharing the filtering engine.
Its explicit traversal stack preserves cycles, shared references, typed assignments and callback reentry without recursive native calls.
Scoped property access, Zend filtering/PCRE, enum return checks and direct property operations remain documented compatibility boundaries.
Internal decisions, validation policy and loops belong in Rust whenever PHP behavior can be preserved; retained PHP needs a specific engine or extension-point purpose.
The complete unchanged HttpFoundation suite and the new boundary cases are compared with an isolated Redis cluster and a compatible locked PHPUnit runtime, as recorded in [HTTP_FOUNDATION.md](HTTP_FOUNDATION.md).
HeaderBag and ResponseHeaderBag now use Rust for normalization, traversal, append/replacement policy, dates, cache-control decisions, preserved names and cookie selection/removal.
[Native HeaderBag construction](HTTP_FOUNDATION.md#native-headerbag-construction) installs an ordinary normalized map in one write. Ordered setters and cache parsing retain PHP visibility when intermediate changes matter.
Scoped PHP property operations retain hooks and references; Cookie and HeaderUtils are covered in their own slices below.
ServerBag and FileBag now use Rust for server-header/authentication policy, upload normalization, recursive conversion and incremental writes.
Zend coercions, scoped property/offset operations and UploadedFile construction remain compatibility boundaries.
Request now delegates initialization order, duplicate replacement/format policy, factory selection and URI creation policy to Rust.
PHP keeps cloning, property operations, finally guards and late static return checks.
URI validation order, server precedence, body/query selection and query reconstruction now run in Rust.
Zend URL/query codecs and scoped server writes preserve PHP parsing, typed references, partial writes and destructor exceptions; the shared private host validator uses Rust policy with Zend IP validation and PCRE diagnostics.
Request now also uses Rust for strict globals method selection, content resource/cache policy, form precedence, empty-body handling and decoded-array validation.
[Request data methods](HTTP_FOUNDATION.md#request-data-methods) pass ordinary body reads, cached preferences and client address lists directly to Rust. PHP keeps scoped access for lazy objects, custom input streams and overrides.
[Compact JSON](HTTP_FOUNDATION.md#compact-json-objects-and-lists) can start with an object or a list. Rust preserves the decimal digits of integers outside the PHP range. PHP still interprets escapes, floating point values and invalid input. The [JSON controller comparison](tools/benchmark-json-controller.py) exercises both components on a routed POST with PHP DI.
PHP retains SAPI body parsing, stream operations, JSON decoding and scoped exception/cleanup boundaries.
Global publication order, header traversal, request-order filtering and method override/cache policy now also run in Rust, together with method predicates and query normalization selection/sorting.
Scoped global writes, PHP comparison/codecs, late static normalization and transient-value cleanup preserve references, partial writes and destructor reentry.
[Proxy configuration](HTTP_FOUNDATION.md#proxy-configuration-cost) publishes the list and mask in PHP so destructors see the original caller. Rust handles forwarded-header reconciliation, client address filtering, HTTPS, port and host selection, host validation and trusted host compilation.
IP validation, CIDR matching, PCRE execution, scalar conversion and scoped PHP property operations remain explicit boundaries.
URI/path preparation, proxy prefixes, encoded-prefix selection, relative paths, query selection, userinfo and URI assembly now run in Rust.
PHP retains cache property operations, virtual/protected calls, platform path/URL codecs and PCRE execution, including configured limits.
Formats, locale normalization/selection and HTTP preference policy now run in Rust with AcceptHeader covered by its own native slice below.
Request session selection, locale activation and text rendering now use Rust as well.
Response now delegates construction, status policy, preparation, secure-cookie traversal, download compatibility, safe-content policy and text framing to Rust.
Its cache policy, freshness selection, TTL arithmetic, ETag matching, conditional responses and Vary traversal also run in Rust.
Header emission policy, informational-header tracking, send sequencing and output-buffer selection now run in Rust at the PHP SAPI boundary.
JsonResponse validation/update policy and RedirectResponse initialization, cache selection and HTML framing now use Rust as well.
StreamedResponse send guards and chunk traversal, together with StreamedJsonResponse placeholder expansion and incremental JSON framing, now use Rust while preserving Zend iteration, references and PHP codecs.
EventStreamResponse header defaults, callback selection, retry tracking and abort-aware emission now use Rust; ServerEvent delegates head framing and data selection while retaining its PHP generator and codecs.
BinaryFileResponse initialization, filename fallback, preparation, range/sendfile policy, chunked sending and final deletion now use Rust, preserving filesystem codecs, property hooks and PHP cleanup.
Cookie parsing, validation, expiration selection, initialization and header framing now use Rust, retaining PHP cloning, typed property operations, date/URL/PCRE codecs and namespace clock calls.
HeaderUtils grouping, combination, formatting, disposition policy and query reconstruction now use Rust, retaining PHP PCRE/URL codecs, scoped conversion and parse_str limits. Grouping uses an explicit native frame stack. [Header maps](HTTP_FOUNDATION.md#header-map-construction) pass plain pairs directly to Rust after Zend checks the active lowercase function. Conversion hooks and sparse arrays keep scoped evaluation.
AcceptHeaderItem constructor traversal, factory sequence, quality selection and rendering now use Rust, retaining typed PHP calls, private property scope and float formatting.
AcceptHeader now uses Rust for construction traversal, filtering, lookup selection, canonicalization, matching, specificity and sorting policy; Zend retains sorting algorithms and PHP comparison/coercion semantics.
File now uses Rust for construction guards, byte-based name/target selection, directory checks, transfer sequencing, strict-false content failures and MIME guards; PHP retains SPL, filesystem/stream operations, MimeTypes and scoped error-handler cleanup.
UploadedFile now uses Rust for initialization, validity, transfer/error selection, message policy and size parsing/scaling, retaining PHP upload registration, numeric codecs, private scope and exact mixed-type min behavior.
IpUtils now uses Rust for subnet/private-address policy, embedded hosts, anonymization and LRU selection, preserving IP codecs, scoped cache state, references and exception cleanup.
[Ordinary request stacks](HTTP_FOUNDATION.md#request-stack-reads) use a borrowed array for current, parent and main lookups. Subclasses keep scoped callbacks for property access.
[RequestStack construction and removal](HTTP_FOUNDATION.md#request-stack-construction-and-removal) use Rust to validate dense inputs and select the last entry. Zend separates shared arrays at the first write. Subclasses, references, lazy objects and local overrides retain scoped PHP operations. Rust also selects the request for session capture. PHP keeps virtual dispatch and the bound format reset.

[Format registration and reset](HTTP_FOUNDATION.md#format-registration-and-reset) restore the original public method order of `RequestStack`. Registering a string and clearing the registry took 170.3 ns, compared with 613.7 ns in the previous extension and 197.1 ns in pinned PHP over 13 rounds.

[Preloaded session methods](HTTP_FOUNDATION.md#preloaded-session-methods) reuse Rust selection for Request and RequestStack. Reading a ready session from the main stack under preload took 65.0 ns, compared with 95.3 ns in the previous extension and 122.1 ns in pinned PHP over 13 rounds.

[Session exception construction and inherited factories](HTTP_FOUNDATION.md#session-exception-construction-and-inherited-factories) preserve the public reader in exception traces and check the setter only for deferred subclass factories. Reading and comparing the sessions of two different subclasses took 59.9 ns, compared with 112.7 ns in the previous extension and 114.4 ns in pinned PHP over 13 rounds.

[Request bag cloning](HTTP_FOUNDATION.md#request-bag-cloning) checks all seven properties in Rust before the first copy. It uses Zend's clone handler and preserves the setter sequence. The [format decision](HTTP_FOUNDATION.md#inherited-request-formats-and-bulk-writes) now supports inherited methods. The measured subclass duplication took 10.84% less time than PHP. Failed file replacements still took 112.79% more time than PHP.

[Single attribute rules](HTTP_FOUNDATION.md#single-attribute-rules) skip retaining the complete attribute map while preserving PHP getters and PCRE warnings. Checking a missing attribute took 78.4 ns, compared with 82.1 ns in the previous extension and 86.7 ns in pinned PHP over 13 rounds.

[Borrowed attribute pairs](HTTP_FOUNDATION.md#borrowed-attribute-pairs) keep literal comparisons in Rust and retain both strings before PCRE or PHP can run. Two matching rules took 115.4 ns, compared with 124.1 ns in the previous extension and 238.8 ns in pinned PHP over 13 rounds.

[MIME registry access](HTTP_FOUNDATION.md#mime-registry-access) uses the current Request map and leaves typed references in PHP. Registering a string took 67.9 ns, compared with 74.8 ns in the previous extension and 78.1 ns in pinned PHP over 13 rounds.
[URL guards and virtual methods](HTTP_FOUNDATION.md#url-guards-and-virtual-methods) use request-local Rust classification for network paths, separators and ASCII schemes. PHP keeps custom function bindings and snapshots virtual results. The native directory and query operations preserve the current URI, front controller and byte offsets. The [URL plan probe](integration/url-plan.php) compares both native call forms, then alternates absolute, external and relative calls for 4,096 iterations under tracing JIT with and without preload.
AttributeBag now uses Rust for isolation/debug selection, lookup, writes, traversal, removal, clearing and implicit-change reporting. PHP retains reference binding, scoped assignments, the external DeepClone codec and serialization/deprecation hooks.
FlashBag and AutoExpireFlashBag now use Rust for presence/lookup selection, consumption, clearing and expiration promotion, preserving virtual hooks, scoped reference writes, PHP truthiness and diagnostics.
SessionBagProxy now uses Rust for reporter selection, usage guards, bag selection, empty checks and initialization sequencing, preserving typed reference increments, scoped callbacks and binding order.
Session now uses Rust for construction sequencing, usage guards, by-reference empty traversal, invalidation, save policy, strict identifier comparison and bag selection. PHP retains scoped state, reference binding, engine operations and direct forwarding.
MetadataBag now uses Rust for creation guards, clock fallback, checked elapsed-time arithmetic, threshold decisions, publication order and lifetime selection. PHP retains external clocks, reference binding, scoped operations and chained typed assignments.

SessionUtils now uses Rust for header traversal, byte matching, last-cookie selection and ordered removal/reissue. PHP retains URL encoding, namespace hooks, SAPI calls, scoped iteration and return coercion. Request-local resolution caches and sensitive argument metadata preserve PHP behavior.

NativeSessionStorage start/regenerate guards and sequencing now use Rust. PHP retains PCRE, session functions, scoped diagnostics, virtual methods and return coercion. Bag registration/lookup, clearing, loading, pruning and save/restoration sequencing now use Rust as well. PHP retains reference binding, scoped writes, namespace hooks and the session engine. Construction defaults, shutdown registration, option filtering and handler-selection policy now use Rust as well. Direct properties, forwarding, object construction and PHP session engine operations remain PHP boundaries.
AbstractProxy activity/mutation guards and SessionHandlerProxy construction, identifier generation, optional validation and timestamp fallback now use Rust. PHP retains direct forwarding, scoped type checks, engine calls and return coercion.
MockArraySessionStorage lifecycle and bag traversal, MockFileSessionStorage directory/ID/file policy, PhpBridgeSessionStorage lifecycle and the conditional cookie policy of NativeSessionStorageFactory/PhpBridgeSessionStorageFactory now use Rust. PHP retains typed property/reference operations, scoped callbacks, codecs, filesystem/session operations and direct construction/forwarding.
[HttpClient](HTTP_CLIENT.md) stays in PHP, with cheaper reads of the state of curl. [HttpFoundation](HTTP_FOUNDATION.md) documents the remaining Zend and PHP operations. [Routing](ROUTING.md) checks [methods after matching](ROUTING.md#method-decisions-after-matching), selects values for [optional segments](ROUTING.md#optional-segments-and-context-parameters), generates [URL authorities](ROUTING.md#url-authorities), quotes [path and host text](ROUTING.md#route-text-quoting), scans [long cache strings](ROUTING.md#long-cache-strings), builds [matcher entries](ROUTING.md#compiled-matcher-entries), skips [disjoint route prefixes](ROUTING.md#static-routes-after-dynamic-patterns), checks [host restrictions](ROUTING.md#collections-without-host-restrictions), writes [cache literals](ROUTING.md#cache-export-for-matchers-and-generators), searches [sibling routes](ROUTING.md#sibling-search-in-the-matcher), compares [matcher prefixes](ROUTING.md#common-prefixes-in-the-matcher), determines [static prefixes](ROUTING.md#compiled-static-prefixes), assembles [compiled expressions](ROUTING.md#compiled-expressions), builds [default requirements](ROUTING.md#default-requirements), converts [capture groups](ROUTING.md#capture-groups), prepares [validation patterns](ROUTING.md#path-and-host-validation-patterns), handles [optional path segments](ROUTING.md#optional-path-segments), filters [query defaults](ROUTING.md#query-defaults), checks [generation parameters](ROUTING.md#generation-parameters), selects [localized routes](ROUTING.md#localized-url-generation), encodes [generated URL paths](ROUTING.md#generated-url-paths), reuses PHP's [cached host patterns](ROUTING.md#cached-host-patterns), builds [request attributes](ROUTING.md#request-attributes), merges [compiled host captures](ROUTING.md#compiled-host-captures), encodes [query strings and fragments](ROUTING.md#query-strings-and-fragments), sorts prioritized collections, merges [imported routes](ROUTING.md#collection-imports) and [aliases](ROUTING.md#alias-imports), resolves [alias chains](ROUTING.md#route-aliases), updates [route defaults and options](ROUTING.md#route-defaults-and-options) and [requirement maps](ROUTING.md#route-requirement-maps), merges [captures](ROUTING.md#route-capture-defaults), checks [static prefixes](ROUTING.md#static-prefix-selection), [HTTP methods](ROUTING.md#http-method-selection) and [schemes](ROUTING.md#scheme-selection), selects [compiled routes](ROUTING.md#compiled-route-selection) by host, method and [scheme](ROUTING.md#compiled-schemes), prepares [optional trailing slashes](ROUTING.md#optional-trailing-slashes) and [reuses expressions](ROUTING.md#prepared-route-expressions), normalizes [methods and schemes](ROUTING.md#http-methods-and-schemes), processes [path and host patterns](ROUTING.md#route-paths-and-hosts), strips [requirement anchors](ROUTING.md#route-requirement-anchors) and shares a Rust [relative path implementation](src/relative_path.rs) with Request. The [HttpKernel lifecycle](HTTP_KERNEL.md) uses Rust to check live listener registrations for six events and retains PHP controller metadata and custom dispatchers. Three [controller argument resolvers](HTTP_KERNEL.md#controller-arguments) now use Rust for request attributes, variadic arrays and direct request injection. [Controller selection](HTTP_KERNEL.md#controller-selection) reads live request attributes before and after the factory call. [Default and session resolution](HTTP_KERNEL.md#default-values-and-sessions) now retain PHP callbacks around native selection. [Controller metadata](HTTP_KERNEL.md#controller-argument-metadata) now reuses named parameter lists and calls the PHP constructor for every new argument. [Named arguments](HTTP_KERNEL.md#named-controller-arguments) on controller events preserve sparse positions, variadic keys, references and defaults. The [resolver chain](HTTP_KERNEL.md#controller-resolver-chain) uses the same [selection rule](src/http_kernel/chain.rs) with PHP values and standalone Rust types. [Exception responses](HTTP_KERNEL.md#exception-response-status) share the HTTP status rule with HttpFoundation. The HTTP pilot passed with the PHP container. [Service availability](DEPENDENCY_INJECTION.md#service-availability) and [retrieval](DEPENDENCY_INJECTION.md#service-retrieval) share a [Rust lookup](src/values/string_slot.rs) with Config. Each call reads the current map. Rust selects a public instance, the container, a factory or the normal creation path. The [measurements](DEPENDENCY_INJECTION.md#retrieval-measurements) cover both startup modes. Rust also [selects the declaration](DEPENDENCY_INJECTION.md#starting-service-construction) and marks a new lookup as loading. Rust [detects circular references and selects cleanup](DEPENDENCY_INJECTION.md#cycles-and-failed-construction). During [service reset](DEPENDENCY_INJECTION.md#service-reset-and-shutdown), Rust selects which initialized services receive the shutdown signal. [Tagged methods](DEPENDENCY_INJECTION.md#tagged-reset-methods) are planned for each live service just before PHP runs its callbacks. [Runtime service factories](DEPENDENCY_INJECTION.md#runtime-service-factories) use live entries for each call and cache only their declared types. [Generated service locators](DEPENDENCY_INJECTION.md#generated-service-locators) use Rust for inline values, registry checks and optional misses while preserving the PHP iterator and custom factories. During compilation Rust [scans parameter placeholders](DEPENDENCY_INJECTION.md#compiler-parameter-placeholders) and [escapes and unescapes values](DEPENDENCY_INJECTION.md#parameter-escaping). Rust also [normalizes, looks up and removes method calls](DEPENDENCY_INJECTION.md#service-definition-method-calls) on service definitions. During [container serialization](DEPENDENCY_INJECTION.md#container-serialization), Rust selects the fields and PHP serializes the object graph. The [child definition pass](DEPENDENCY_INJECTION.md#child-definition-inheritance) merges inherited arguments and properties in Rust. Builder lookups and compiler references share [service alias traversal](DEPENDENCY_INJECTION.md#service-alias-resolution). The [invalid reference pass](DEPENDENCY_INJECTION.md#invalid-references) also processes arrays of optional dependencies in Rust. [Autowiring](DEPENDENCY_INJECTION.md#autowiring-types-and-named-aliases) filters composite type hints, normalizes target names and checks shared alias targets in Rust. [Autoconfiguration](DEPENDENCY_INJECTION.md#autoconfiguration-rules-and-tag-order) selects matching rules and orders tags by specificity. [Attribute autoconfiguration](DEPENDENCY_INJECTION.md#attribute-autoconfiguration) selects eligible services, callback targets and inherited configurators. [Definition validation](DEPENDENCY_INJECTION.md#definition-and-tag-validation) checks services and nested tag attributes before PHP resolves public names. [Reference validation](DEPENDENCY_INJECTION.md#service-reference-validation) checks the live targets of constructor arguments and properties.
[Argument validation](DEPENDENCY_INJECTION.md#constructor-and-method-argument-validation) checks the order of positional and named keys for every constructor and method call.
[Compiler pass order](DEPENDENCY_INJECTION.md#compiler-pass-order) sorts priorities within each phase and preserves registration order for ties.
The [build parameter pass](DEPENDENCY_INJECTION.md#build-parameters-and-compiler-logs) selects names in Rust and preserves PHP callbacks and deferred array resolution.
[Class resolution](DEPENDENCY_INJECTION.md#class-resolution) uses Rust to identify definitions that need an identifier check after parent traversal.
[Factory class resolution](DEPENDENCY_INJECTION.md#factory-class-resolution) uses Rust to fill in implicit receivers and verifies that both runtimes can load the same compiled controllers.
The [named argument pass](DEPENDENCY_INJECTION.md#named-service-arguments) uses Rust to match method parameters and expand variadic values. The [catalog check](integration/di-named-arguments.php) routes a request to a controller from the compiled container.
[Service bindings](DEPENDENCY_INJECTION.md#service-bindings) select typed targets, parameter names and class defaults in Rust. The [controller example](integration/di-service-bindings.php) checks constructor and method bindings after moving the generated container.
[Tagged service locators](DEPENDENCY_INJECTION.md#tagged-service-locators) use Rust to select keys for ordinary references. The [catalog controller](integration/di-locator-tags.php) checks that services stay lazy across requests and container resets.
[Decorator tag transfer](DEPENDENCY_INJECTION.md#decorator-tag-transfer) keeps behavior tags on the inner service. The [measurements](DEPENDENCY_INJECTION.md#decorator-tag-measurements) separate first calls from repeated passes.
[Service decorators](DEPENDENCY_INJECTION.md#service-decorator-order) use Rust to order priorities, delay nested wrappers and inspect inner references. A [compiled controller](integration/di-decorator-order.php) checks a three-layer service across moved caches.
[Service and resource tag lookups](DEPENDENCY_INJECTION.md#service-and-resource-tags) scan ordinary definitions in Rust. The [catalog controller](integration/di-tagged-services.php) reads tags before and after another compiler pass changes the service list.
[Tagged iterators](DEPENDENCY_INJECTION.md#tagged-iterator-order) use Rust to order tags and select [service references](DEPENDENCY_INJECTION.md#tagged-service-references). Measure the iterator pass and compilation with `--container-tagged-references` and optionally `--preload-compiler`. A [controller](integration/di-tagged-order.php) checks lazy iteration after moving the compiled cache.
[Ordering constraints](DEPENDENCY_INJECTION.md#before-and-after-constraints) use an iterative Rust traversal for ordinary service and decorator graphs. A [controller](integration/di-order-constraints.php) checks two occurrences of an aliased service. The [measurements](DEPENDENCY_INJECTION.md#first-and-second-calls) include the remaining slowdown on the first small group.
[Container factory and local variable names](DEPENDENCY_INJECTION.md#generated-factory-and-local-variable-names) use Rust for ordinary cache misses and local counters. PHP writes the cache. A [controller](integration/di-dumper-names.php) checks collisions with inherited method names in both single and split caches.
[Inherited method names](DEPENDENCY_INJECTION.md#inherited-method-names) use Rust for ordinary base classes. The [benchmark](benchmarks/di-inherited-methods.php) measures table initialization and full container dumps.
[Container alias maps](DEPENDENCY_INJECTION.md#generated-alias-map) use Rust to resolve indirect targets and export regular alias rows. A [controller](integration/di-alias-controller.php) checks both cache layouts and service resets.
[Method and file maps](DEPENDENCY_INJECTION.md#generated-method-and-file-maps) share name reservations in Rust. A [controller check](integration/di-factory-controller-maps.php) exercises both paths after a cache move.
[Synthetic and removed service IDs](DEPENDENCY_INJECTION.md#synthetic-and-removed-service-ids) use Rust for selection and PHP source generation. A [controller](integration/di-service-ids-controller.php) checks private service restrictions and a fresh synthetic context after each reset.
[Private service construction](DEPENDENCY_INJECTION.md#private-service-construction) uses Rust to choose direct constructors for eligible definitions. The [controller check](integration/di-trivial-instance-controller.php) covers sharing and reset. Run the [benchmark](DEPENDENCY_INJECTION.md#private-service-measurements) with `--container-trivial-instance`.
[Class literals](DEPENDENCY_INJECTION.md#class-literals) use Rust to generate qualified names in direct constructors and static factory calls. The [controller check](integration/di-literal-class-controller.php) covers both. Run the [benchmark](DEPENDENCY_INJECTION.md#class-literal-measurements) with `--container-literal-class`.
[Inline definition traversal](DEPENDENCY_INJECTION.md#inline-definition-traversal) counts uses and tracks the first dependency phase. The [controller check](integration/di-inline-graph-controller.php) covers a shared catalog across resets. Run the [benchmark](DEPENDENCY_INJECTION.md#inline-definition-measurements) with `--container-inline-graph`.
[Inline variables](DEPENDENCY_INJECTION.md#inline-variables) select shared dependencies for temporary variables. The [controller check](integration/di-inline-variables-controller.php) verifies object lifetimes across cache formats and resets. Run the [benchmark](DEPENDENCY_INJECTION.md#inline-variable-measurements) with `--container-inline-variables`.
[Service calls](DEPENDENCY_INJECTION.md#service-call-expressions) resolve references and reuse reserved factory names. The [controller check](integration/di-service-calls-controller.php) replaces a synthetic tenant after each reset. Run the [benchmark](DEPENDENCY_INJECTION.md#service-call-measurements) with `--container-service-calls`.
[Constructor arguments](DEPENDENCY_INJECTION.md#constructor-arguments) preserve argument order and names for constructors, factories and setters. The [controller check](integration/di-constructor-arguments-controller.php) verifies both cache layouts after each reset. Run the [benchmark](DEPENDENCY_INJECTION.md#constructor-argument-measurements) with `--container-constructor-arguments`.
[Instance expressions](DEPENDENCY_INJECTION.md#instance-expressions) reuse exported classes and local variables. The [controller check](integration/di-instance-expressions-controller.php) compares constructors with static factories. Run the [benchmark](DEPENDENCY_INJECTION.md#instance-expression-measurements) with `--container-instance-expressions`.
[Service setup](DEPENDENCY_INJECTION.md#service-setup) renders property writes, setters and configurators. The [controller check](integration/di-service-setup-controller.php) executes both cache layouts. Use `--container-service-setup` to [measure generation](DEPENDENCY_INJECTION.md#service-setup-measurements).
[Optional service conditions](DEPENDENCY_INJECTION.md#optional-service-conditions) preserve initialization and availability checks for setters and iterators. The [controller check](integration/di-service-conditionals-controller.php) verifies the current tenant through resets. Run the [benchmark](DEPENDENCY_INJECTION.md#optional-service-measurements) with `--container-service-conditionals`.
[Object factories](DEPENDENCY_INJECTION.md#object-factories) render service and local factory calls. The [controller check](integration/di-object-factories-controller.php) exercises both a named method and an invokable service across resets. Run the [benchmark](DEPENDENCY_INJECTION.md#object-factory-measurements) with `--container-object-factories`.
[Circular services](DEPENDENCY_INJECTION.md#circular-services) publish the final replacement during setup. The [controller check](integration/di-circular-services-controller.php) forces a failure and retries each cycle. Run the [benchmark](DEPENDENCY_INJECTION.md#circular-service-measurements) with `--container-circular-services`.
[Service blocks](DEPENDENCY_INJECTION.md#service-blocks) preserve binary data and PHP line handling. The [integration check](integration/di-service-blocks.php) covers independent namespace bindings under the tracing JIT.
[Service accessors](DEPENDENCY_INJECTION.md#service-accessors) follow changes in service visibility. The [controller](integration/di-service-accessors-controller.php) checks that failed setup clears both private entries and permits a retry.
[Behavior tags](DEPENDENCY_INJECTION.md#merging-behavior-tags) preserve the first occurrence and its index across bundle additions. Run `--container-behavior-tags` with and without `--preload-compiler` to [measure the pass](DEPENDENCY_INJECTION.md#behavior-tag-measurements).
[Reset method compilation](DEPENDENCY_INJECTION.md#compiling-reset-methods) prepares shared and tracked services. Run `--container-resettable-pass` with and without `--preload-compiler` to [measure the pass](DEPENDENCY_INJECTION.md#reset-compiler-measurements).
[Service tag enumeration](DEPENDENCY_INJECTION.md#listing-service-tags) reads all or unused tags without copying attributes. Use `--container-service-tag-names` with optional `--preload-compiler` to [measure both methods](DEPENDENCY_INJECTION.md#service-tag-measurements).
[Service ID enumeration](DEPENDENCY_INJECTION.md#listing-service-ids) reads the current builder and runtime maps in Rust. Use `--container-listed-service-ids` with optional `--preload-compiler` to [measure repeated calls](DEPENDENCY_INJECTION.md#service-id-listing-measurements).
[Bulk definition registration](DEPENDENCY_INJECTION.md#registering-definitions-in-bulk) handles both additions and resets, including excluded definitions and child services. Use `--container-bulk-definitions` with optional `--preload-compiler` to [measure these operations and compilation](DEPENDENCY_INJECTION.md#bulk-definition-measurements).
[Service alias imports](DEPENDENCY_INJECTION.md#importing-service-aliases) preserve identity and ordered replacements during merges and resets. Use `--container-alias-imports` with optional `--preload-compiler` to [measure imports and compilation](DEPENDENCY_INJECTION.md#alias-import-measurements).
[Service definition imports](DEPENDENCY_INJECTION.md#importing-service-definitions) preserve the order of replacements and exclusions across bundle merges. Use `--container-definition-imports` with optional `--preload-compiler` to compare merge time and compilation.
[Lazy resource tracking](DEPENDENCY_INJECTION.md#tracking-lazy-definitions) checks live service flags after each reflection callback. Measure the traversal and full compilation using `--container-tracked-definitions` with optional `--preload-compiler`.
[Container finalization](DEPENDENCY_INJECTION.md#finalizing-private-services-and-aliases) collects private service and alias IDs in Rust after PHP freezes the parameter bag. Use `--container-compile-finalization` with optional `--preload-compiler` to measure the final scans and full compilation.
[Compiler pass resources](DEPENDENCY_INJECTION.md#compiler-pass-resources) retain the first and last visits to common source files. Use `--container-pass-resources` with the [benchmark runner](tools/benchmark-json-controller.py) to measure fresh compilations with public services, application passes and unshared pairs.
[Service includes](DEPENDENCY_INJECTION.md#service-includes) deduplicate files for services, proxies and the shared loader. Use `--container-service-includes` with the [benchmark runner](tools/benchmark-json-controller.py) for file generation and complete container dumps.
[Proxy candidates](DEPENDENCY_INJECTION.md#proxy-candidates) use Rust up to the first possible PHP callback and inspect each later definition as it is visited. Use `--container-proxy-candidates` with the [benchmark runner](tools/benchmark-json-controller.py) for individual checks, scans and complete dumps.
[Instance sharing](DEPENDENCY_INJECTION.md#instance-sharing) handles shared returns, withers and reentrant factories. Use `--container-instance-sharing` with the [benchmark runner](tools/benchmark-json-controller.py) to compare generated assignments and full dumps.
[Instance statements](DEPENDENCY_INJECTION.md#instance-statements) combine cached classes, static factories, arguments and return prefixes. Use `--container-instance-statements` with the [benchmark runner](tools/benchmark-json-controller.py) for individual statements and complete dumps with and without a target directory.
[Relative paths](DEPENDENCY_INJECTION.md#relative-paths) support cached POSIX expressions and statements in single and split containers. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-relative-paths` to include both forms.
[Simple root services](DEPENDENCY_INJECTION.md#simple-root-services) can skip both searches for temporary variables when the inputs contain only scalar values and arrays. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-simple-roots` for inline bodies, service methods and complete dumps.
[Function calls](DEPENDENCY_INJECTION.md#function-calls) cover ordinary function factories and string configurators. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-function-calls` to compare 24 calls and 12 complete container dumps.
[Special factories](DEPENDENCY_INJECTION.md#special-factories) cover `current` and literal `Closure::fromCallable` definitions. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-special-factories` to measure statements and complete container dumps.
[Dynamic factories](DEPENDENCY_INJECTION.md#dynamic-factories) cover calls on local variables and service references. Use `--container-dynamic-factories` with the [benchmark](tools/benchmark-json-controller.py) for statements and complete container dumps.
[References in root services](DEPENDENCY_INJECTION.md#references-in-root-services) can skip the temporary variable pass. Use `--container-reference-roots` with the [benchmark](tools/benchmark-json-controller.py) to measure root bodies, service methods and full dumps.
[Parameter interpolation](DEPENDENCY_INJECTION.md#parameter-interpolation-in-generated-php) preserves whole parameter types and handles percent escapes. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-dumper-text` to compare individual exports and complete dumps.
[Constructor and factory checks](DEPENDENCY_INJECTION.md#reusing-the-first-constructor-and-factory-checks) can be reused in the same request. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-instance-statements` to measure repeated generation.
[Eager service classes](DEPENDENCY_INJECTION.md#eager-service-classes) keep the export cache in PHP. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-service-classes` to compare cached and new names and complete container dumps.
[Circular references during compilation](DEPENDENCY_INJECTION.md#circular-references-during-compilation) use an explicit Rust stack. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-reference-cycles` to measure graph checks and full compilation.
[Service reference analysis](DEPENDENCY_INJECTION.md#service-reference-analysis) preserves lazy, weak and constructor flags across nested definitions. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-reference-analysis` to measure [graph construction](DEPENDENCY_INJECTION.md#building-service-reference-graphs) and full compilation. Add `--preload-compiler` to compare both backends after loading the standard passes.
[Service graph aliases](DEPENDENCY_INJECTION.md#linking-service-aliases) resolve shared chains in Rust. Use `--container-graph-aliases` with and without `--preload-compiler` for the [alias measurements](DEPENDENCY_INJECTION.md#alias-graph-measurements).
[Graph cleanup](DEPENDENCY_INJECTION.md#clearing-service-graphs) checks the node order in Rust before Zend releases each list. Use `--container-graph-cleanup` with and without `--preload-compiler` for the [cleanup measurements](DEPENDENCY_INJECTION.md#graph-cleanup-measurements).
[Unused service removal](DEPENDENCY_INJECTION.md#unused-service-removal) uses a Rust queue for reachable services. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-unused-definitions` to compare the pass and full compilation.
[Alias replacement](DEPENDENCY_INJECTION.md#alias-replacement) locates reference changes in Rust. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-alias-replacement` to compare the pass and full compilation.
[Required service references](DEPENDENCY_INJECTION.md#required-service-references) use Rust for lookup and ordered suggestions. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-required-references` to measure the pass and full compilation.
[Service inlining](DEPENDENCY_INJECTION.md#service-inlining) uses Rust to plan replacements and skip unchanged rounds. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-inline-services` to measure the pass and full compilation.
[Service subscriber resolution](DEPENDENCY_INJECTION.md#service-subscriber-resolution) uses Rust to locate references to replace. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-service-subscribers` to measure the pass and full compilation.
[Subscriber registration](DEPENDENCY_INJECTION.md#subscriber-registration) uses Rust to check service types, prepare names and skip unchanged definitions. Measure it with `--container-subscriber-registration` in the [benchmark runner](tools/benchmark-json-controller.py).
[Hot path propagation](DEPENDENCY_INJECTION.md#hot-path-propagation) follows strong service references in Rust. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-hot-path` to measure the pass and full compilation.
[Preload exclusions](DEPENDENCY_INJECTION.md#preload-exclusions) follow strong service references from public roots. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-no-preload` to measure the pass and full compilation.
[Tagged iterator resolution](DEPENDENCY_INJECTION.md#tagged-iterator-resolution) uses Rust to skip ordinary definitions. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-tagged-iterators` to measure traversal and full compilation.
[Tagged class map resolution](DEPENDENCY_INJECTION.md#tagged-class-map-resolution) uses the shared traversal and priority sort. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-tagged-class-maps` to compare traversal, duplicate keys and full compilation.
[Compiler parameter resolution](DEPENDENCY_INJECTION.md#compiler-parameter-resolution) resolves direct scalar placeholders in Rust. Run the [benchmark](tools/benchmark-json-controller.py) with `--container-parameter-resolution` to compare sparse and dense parameters and full compilation.
[Required methods and properties](DEPENDENCY_INJECTION.md#required-methods-and-properties) use Rust to find marked members, including method prototypes. Compare both passes with `--container-required-members`.
[Lazy proxy resolution](DEPENDENCY_INJECTION.md#lazy-proxy-resolution) follows aliases in Rust. Compare the pass and complete compilations with `--container-lazy-proxy`.
[Abstract definitions and private aliases](DEPENDENCY_INJECTION.md#abstract-definitions-and-private-aliases) use a resumable Rust walk. Compare both passes and full compilations with `--container-removals`.
[Conditional service removal](DEPENDENCY_INJECTION.md#missing-dependencies) checks conditional services and follows aliases in Rust. Compare both traversal orders and full compilations with `--container-missing-dependencies`.
[Processor type registration](DEPENDENCY_INJECTION.md#processor-type-registration) parses declarations in Rust. Compare `--container-processor-types` with and without `--preload-compiler`. The [optional preload script](preload/di-compiler.php) loads standard compiler passes after Composer.
[Configuration placeholder validation](DEPENDENCY_INJECTION.md#configuration-placeholder-values) builds typed examples and walks nested defaults in Rust. Use `--container-placeholder-values` with or without `--preload-compiler` to [measure the pass](DEPENDENCY_INJECTION.md#configuration-placeholder-measurements).
[Decorator stack resolution](DEPENDENCY_INJECTION.md#decorator-stack-resolution) collects ordinary stacks, expands references and identifies cycles in Rust. Use `--container-decorator-stacks` with or without `--preload-compiler` to [measure the pass](DEPENDENCY_INJECTION.md#decorator-stack-measurements).
[Inline service attributes](DEPENDENCY_INJECTION.md#inline-service-attributes) use Rust to select definitions and parameter sources. Run `--container-autowire-inline` with or without `--preload-compiler` to [measure the pass](DEPENDENCY_INJECTION.md#inline-service-measurements).
[Decorator attributes](DEPENDENCY_INJECTION.md#decorator-attributes-and-composer-discovery) use Rust for eligibility, reflection groups, constraints and Composer initializer selection. Use `--container-decorator-attributes` to [measure the pass](DEPENDENCY_INJECTION.md#decorator-attribute-measurements).
[Tag decorators](DEPENDENCY_INJECTION.md#tag-decorators) can reuse a scalar snapshot across several targets. Measure the [complete pass](DEPENDENCY_INJECTION.md#tag-decorator-measurements) with `--container-tag-decorators`.
[Callable services](DEPENDENCY_INJECTION.md#callable-services) use Rust to select methods and resolve inherited rules. [Measure both passes](DEPENDENCY_INJECTION.md#callable-service-measurements) with `--container-callable-services`.
[Factory builder cycles](DEPENDENCY_INJECTION.md#factory-builder-cycles) follow eager dependencies in Rust and retain PHP exception paths. [Measure the pass](DEPENDENCY_INJECTION.md#factory-builder-measurements) with `--container-factory-builder-cycles`.
[Automatic aliases](DEPENDENCY_INJECTION.md#automatic-aliases) resolve string parameters in Rust and check the live container after each change. [Measure the pass](DEPENDENCY_INJECTION.md#automatic-alias-measurements) with `--container-auto-aliases`.
[References to private services](DEPENDENCY_INJECTION.md#references-to-private-services) use Rust to select nested references and preserve public deprecation notices. [Measure the pass](DEPENDENCY_INJECTION.md#private-reference-measurements) with `--container-private-references`.
[Definition errors](DEPENDENCY_INJECTION.md#definition-errors) use Rust to find the first service error that stops compilation. PHP evaluates its message. [Measure the pass](DEPENDENCY_INJECTION.md#definition-error-measurements) with `--container-definition-errors`.
[Extensions that implement compiler passes](DEPENDENCY_INJECTION.md#extensions-that-implement-compiler-passes) use Rust to check the schedule by object identity. PHP runs the callbacks. [Measure selection](DEPENDENCY_INJECTION.md#extension-pass-measurements) with `--container-extension-passes`.
[Restoring services after loading extensions](DEPENDENCY_INJECTION.md#restoring-services-after-loading-extensions) uses Rust to select changed services and aliases. [Measure the pass](DEPENDENCY_INJECTION.md#extension-merge-measurements) with `--container-extension-merge`.
[Environment variables in overwritten services](DEPENDENCY_INJECTION.md#environment-variables-in-overwritten-services) use Rust to select definitions for PHP serialization. [Measure the complete pass](DEPENDENCY_INJECTION.md#override-scan-measurements) with `--container-extension-merge`.
[Resolving service arguments](DEPENDENCY_INJECTION.md#resolving-service-arguments) uses Rust to skip literals and load cached services and ordinary parameters. [Measure the complete call](DEPENDENCY_INJECTION.md#service-argument-measurements) with `--container-runtime-resolution`.
[Service publication](DEPENDENCY_INJECTION.md#service-publication-after-method-calls) uses Rust to locate the last method that replaces the instance and classify setter arguments. [Measure construction](DEPENDENCY_INJECTION.md#service-publication-measurements) with `--container-runtime-withers`.
[Constructor argument keys](DEPENDENCY_INJECTION.md#constructor-argument-keys) use one Rust pass after service resolution. [Measure named arguments](DEPENDENCY_INJECTION.md#constructor-key-measurements) with `--container-constructor-keys`.
[Factory and configurator targets](DEPENDENCY_INJECTION.md#factory-and-configurator-targets) use live service lookups in Rust. [Measure service creation](DEPENDENCY_INJECTION.md#factory-and-configurator-measurements) with `--container-runtime-receivers`.
[Runtime service locators](DEPENDENCY_INJECTION.md#runtime-service-locators) prepare both maps in Rust and leave service instantiation to the builder. [Measure locator construction](DEPENDENCY_INJECTION.md#runtime-locator-measurements) with named, numeric, typed, mixed, sparse and literal entries.
[Expression factories](DEPENDENCY_INJECTION.md#expression-factory-arguments) prepare deferred arguments in Rust and evaluate expressions through PHP providers. [Measure service creation](DEPENDENCY_INJECTION.md#expression-factory-measurements) with the default and frozen parameter bags.
[Service locator dumps](DEPENDENCY_INJECTION.md#service-locator-dumps) generate both maps before updating the dumper caches. [Measure fresh maps, warm maps and complete containers](DEPENDENCY_INJECTION.md#service-locator-dump-measurements) with `--container-locator-dumps`.
[Rewindable service iterators](DEPENDENCY_INJECTION.md#rewindable-service-iterators) reuse generated guards for the lazy count. [Measure fresh iterators, warm iterators and complete dumps](DEPENDENCY_INJECTION.md#iterator-dump-measurements) with `--container-iterator-dumps`.
[Service closure dumps](DEPENDENCY_INJECTION.md#service-closure-dumps) preserve the declared ID and resolve the target for the closure body. [Measure fresh closures, warm closures and complete containers](DEPENDENCY_INJECTION.md#service-closure-dump-measurements) with `--container-closure-dumps`.
[Environment closure dumps](DEPENDENCY_INJECTION.md#environment-closure-dumps) generate lazy environment lookups and defaults in Rust. [Measure fresh and cached expressions and complete dumps](DEPENDENCY_INJECTION.md#environment-closure-dump-measurements) with `--container-env-closure-dumps`.
[Tagged class map and array dumps](DEPENDENCY_INJECTION.md#tagged-class-map-and-array-dumps) share a Rust renderer for resolved maps, nested arrays and service references. [Measure fresh and cached exports and complete dumps](DEPENDENCY_INJECTION.md#class-map-dump-measurements) with `--container-class-map-dumps`.
[Parameter expressions](DEPENDENCY_INJECTION.md#parameter-expressions) generate literals, array slots and runtime lookups for frozen bags. [Measure fresh and cached exports and complete dumps](DEPENDENCY_INJECTION.md#parameter-expression-measurements) with `--container-parameter-dumps`.
[Default parameter exports](DEPENDENCY_INJECTION.md#default-parameter-exports) preserve the order of cached keys and values and mark nested enum cases. [Measure fresh and cached exports and complete dumps](DEPENDENCY_INJECTION.md#default-parameter-export-measurements) with `--container-parameter-exports`.
[Parameter defaults](DEPENDENCY_INJECTION.md#static-and-dynamic-parameter-defaults) group static and deferred rows in Rust and remove unused method branches. [Measure method generation and complete dumps](DEPENDENCY_INJECTION.md#parameter-defaults-measurements) with `--container-parameter-defaults`.
[Parameter metadata](DEPENDENCY_INJECTION.md#parameter-metadata) keeps messages literal and preserves deprecation argument order. [Measure the two constants and complete dumps](DEPENDENCY_INJECTION.md#parameter-metadata-measurements) with `--container-parameter-metadata`.
[Container headers](DEPENDENCY_INJECTION.md#container-headers) assemble both parameter constants, the property and the constructor signature. [Measure the header and complete dumps](DEPENDENCY_INJECTION.md#container-header-measurements) with `--container-header`.
[Expression factory dumps](DEPENDENCY_INJECTION.md#expression-factory-dumps) build the argument locator in Rust and preserve PHP expression providers. Use `--container-expression-dumps` to [measure direct factories and complete dumps](DEPENDENCY_INJECTION.md#expression-factory-measurements). With `--preload-compiler`, this workload also loads [the dumper dependencies](preload/di-dumper.php).
[Preload classes](DEPENDENCY_INJECTION.md#preload-classes) follow the order of tags, service classes and nested factories. Use `--container-preload-classes` with the [benchmark runner](tools/benchmark-json-controller.py) to compare collection and complete dumps.
[Constructor tables](DEPENDENCY_INJECTION.md#constructor-tables) build the synthetic, method and file maps together. Use `--container-factory-tables` with the [benchmark runner](tools/benchmark-json-controller.py) to measure class generation and full dumps.
[Service headers](DEPENDENCY_INJECTION.md#service-headers) cover reserved factory names and the choice between inline and separate files. The [benchmark](benchmarks/di-service-headers.php) runs with `--container-service-headers`.
[Lazy proxy factories](DEPENDENCY_INJECTION.md#lazy-proxy-factories) emit initialization code for shared and unshared services. The [controller](integration/di-proxy-factories-controller.php) checks deferred construction and resets after moving the cache. Run the [benchmark](benchmarks/di-proxy-factories.php) with `--container-proxy-factories`.
[Unshared factories](DEPENDENCY_INJECTION.md#unshared-factories) create a new object on every call. The [controller](integration/di-unshared-factories-controller.php) retries failed setup and checks that price changes stay local to each instance.

[Config](CONFIG.md) normalizes array keys, groups wrapped options, applies XML remapping rules, merges simple values and finalizes standard configuration trees in Rust. [Value normalization](CONFIG.md#value-normalization-and-prototypes) also covers ordinary leaves and prototyped arrays. [Resource tracking](CONFIG.md#resource-cache-metadata-and-freshness) prepares JSON metadata and reads cached freshness decisions in Rust. PHP handles custom attributes, recursive child merges, dynamic defaults and custom validation. PHP owns service instances, runs callbacks and destructors, and orchestrates the compiler passes. The [schedule](DEVELOPMENT_PLAN.md#remaining-effort-after-the-http-component-checks) separates the first HTTP pilot from the MVC milestone with native DI.

## Build

The initial test runtime uses PHP 8.5 with SimpleXML and Rust 1.98 or newer. The additional session tests use an empty XML element to exercise an object that casts to false.
Install matching PHP development headers, `php-config`, Composer, Python 3.9 or newer and libclang.
The library must be built for the PHP binary that will load it.

From the repository root:

```sh
composer install --working-dir=rust/test-runtime --no-interaction
CC=/usr/bin/cc PHP_CONFIG="$(command -v php-config)" cargo build --manifest-path rust/Cargo.toml --locked
```

The build produces `rust/target/debug/libsymfony_rust.so` on Linux or `rust/target/debug/libsymfony_rust.dylib` on macOS.
It does not install or enable the extension in the system PHP configuration.

## Validate

```sh
python3 rust/tools/test-event-dispatcher.py --extension rust/target/debug/libsymfony_rust.so
```

On macOS, use the `.dylib` path instead.
Use `--php /absolute/path/to/php` if PHP is not on PATH.

The command:

1. Verifies all existing test files, fixtures, PHPUnit configurations and Git attribute files against the reference commit.
2. Refuses a PHP baseline that already has the extension loaded, or a native run where the extension failed to load.
3. Runs the entire original EventDispatcher suite and XML configuration, without a test filter or excluded group.
4. Runs additional boundary tests from `rust/tests/`, separately from the original suite.
5. Rejects empty suites, skipped tests, warnings, failures and mismatched test identities or assertion counts.
6. Verifies the protected files again after execution.

JUnit reports are written under ignored `rust/reports/`.
The tests load the source components from this checkout; Composer supplies only the test runner and required external dependencies.
The native boundary test also checks the listener's call stack, so loading an unused extension cannot produce a successful native validation.

```sh
python3 rust/tools/check-tests.py
python3 -m unittest discover -s rust/tests -p 'test_*.py' -v
CC=/usr/bin/cc cargo fmt --manifest-path rust/Cargo.toml --check
CC=/usr/bin/cc PHP_CONFIG="$(command -v php-config)" cargo clippy --manifest-path rust/Cargo.toml --locked -- -D warnings
```

The integrity check accounts for the checkout filters declared by the unchanged `.gitattributes` files, including the fixture intentionally checked out with CRLF line endings.
It does not edit any protected file.

### Native Composer package

#### FrameworkBundle applications

Use individual Symfony packages. [FrameworkExtension](../src/Symfony/Bundle/FrameworkBundle/DependencyInjection/FrameworkExtension.php#L99) rejects `symfony/symfony` as a dependency of an application. The repository itself keeps that name. The [example project](bundle-runtime/composer.json) requires FrameworkBundle, TwigBundle, DoctrineBundle, Doctrine ORM and Twig. It uses a local path repository at `../components/*` and an authoritative Composer class map.

When the exported repository is configured and its versions match the application's constraints, Composer can resolve the same component names and check the extension transitively. Bundles still use the PHP contracts and autoload metadata from those packages.

The [exporter](tools/export-native.py) reads the committed Git revision. With `--components` it assigns local versions `8.3.x-dev` to the framework packages and `3.9.x-dev` to Contracts. The exported Config, DependencyInjection, EventDispatcher, HttpFoundation, HttpKernel and Routing manifests each require `ext-symfony_rust`. Each component still supplies its PHP interfaces, exceptions, autoload rules and remaining implementation. Doctrine and Twig run in PHP.

Build the matching extension separately. Composer checks its presence during installation and the example enables `platform-check` for autoloading. The [application check](bundle-runtime/check.php) also verifies native selection of required methods and properties during a cold boot. From the repository root with PHP 8.5 and PDO SQLite, run the following in a fresh directory.

```sh
directory=$(mktemp -d)
extension="$PWD/rust/target/release/libsymfony_rust.so"
if [ "$(uname -s)" = Darwin ]; then extension="$PWD/rust/target/release/libsymfony_rust.dylib"; fi
python3 rust/tools/export-native.py --components "$directory/components"
cp -R rust/bundle-runtime "$directory/app"
php -d extension="$extension" "$(command -v composer)" install --working-dir="$directory/app" --no-plugins --no-scripts --classmap-authoritative
php -d extension="$extension" "$directory/app/check.php" rust
```

The [installation test](tools/test-bundle-install.py) also runs the PHP version in the same location. It restores the original six component manifests and resolves those packages offline. Each of the four phases starts with a fresh vendor directory. Both backends build their own production container and reuse the other backend's container. The test compares response status, selected headers, rendered output and database state. It checks hashes and timestamps of the container and generated PHP factories. Both kernel jobs run this test.

```sh
python3 rust/tools/test-bundle-install.py --extension "$extension"
python3 rust/tools/test-bundle-install.py --extension "$extension" --preload
```

Keep the original Composer configuration and lock for rollback. Restore them and reinstall into a fresh vendor directory before running without the extension. These packages are local to the export. No packages have been published to a registry.

#### Low-level component pilot

The original [storefront](mvc-runtime/composer.json) wires components directly without FrameworkBundle. Its export keeps the monorepo name `symfony/symfony`, autoload rules and component replacements. The only change to its package metadata is a requirement for `ext-symfony_rust`. The checkout and reference lock remain usable with PHP alone.

```sh
directory=$(mktemp -d)
python3 rust/tools/export-native.py "$directory/symfony"
```

Use the pilot's `8.3.x-dev` mapping and separate Contracts repository. The [low-level installation test](tools/test-native-install.py) updates the lock for `symfony/symfony` with the extension loaded and checks a native operation in the installed container.

### Storefront page performance

[Measure a full product page](tools/benchmark-storefront.py) over a local FastCGI socket. Each exchange starts the PHP request, loads the application, boots the compiled production kernel, reads a product and category with Doctrine, renders Twig, terminates the kernel and returns the page to the client. The [entry point](benchmarks/storefront.php) attaches a prebuilt SQLite catalog to the existing in-memory connection and enables read-only queries. The measured interval includes that setup. Controllers, mapping and templates are identical between deployments.

```sh
extension=rust/target/release/libsymfony_rust.so
if [ "$(uname -s)" = Darwin ]; then extension=rust/target/release/libsymfony_rust.dylib; fi
python3 rust/tools/benchmark-storefront.py --extension "$extension" --fpm php-fpm --rounds 7 --requests 600 --seconds 3 --json /tmp/store.json
python3 rust/tools/benchmark-storefront.py --extension "$extension" --fpm php-fpm --rounds 7 --requests 600 --seconds 3 --preload --json /tmp/store-preload.json
```

Each backend uses one persistent worker. After 15 warmups, the driver alternates backend order. It rejects an unexpected status, HTML, content type, FastCGI error, restart or cache rebuild. Serial throughput is the median completed pages per second over seven batches of 600 with one request in flight. Each paced batch targets 50 requests per second for three seconds. The nearest-rank p50 and p95 include the complete FastCGI exchange. Scheduled p95 also counts late starts, including driver scheduling delay. The JSON retains individual durations, counts missed 20 ms deadlines and records worker resident memory after each batch. RSS includes shared pages and excludes the FPM master and client.

Add `--require-gain` to fail after writing the report unless the extension increases serial throughput, reduces p50, p95 and median worker RSS, and misses no more deadlines than PHP. Correctness failures always stop the run.

#### First storefront measurements

On macOS arm64 with PHP 8.5.6 and OPcache, the two revisions [42c5c3beed](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) and [db3b884b3d](https://github.com/taciclei/symfony/commit/db3b884b3d4e3d373fb90649039949f4ff9a2f50) served 21,000 measured pages across four workers. All pages matched, all workers survived and all paced requests finished within the 20 ms budget measured from scheduled arrival. Other local jobs ran during this sample.

| Backend | Preload | Serial pages/s | p50 ms | p95 ms | Scheduled p95 ms | Worker RSS MiB |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| PHP | Off | 714.6 | 2.180 | 6.481 | 9.511 | 24.05 |
| Extension | Off | 701.8 | 2.111 | 6.044 | 9.018 | 26.75 |
| PHP | On | 763.2 | 1.807 | 2.043 | 6.279 | 26.66 |
| Extension | On | 722.1 | 1.913 | 2.242 | 6.346 | 28.94 |

Both configurations missed the throughput and memory targets. Preloading also left the extension behind on both latency percentiles. Keep the application performance check open. In a separate instrumented run with 800 warm samples per worker, request creation took about 7 µs longer and kernel handling took 71 µs longer without preload and 50 µs longer with preload. These medians describe individual phases and do not add up to client latency.

### FrameworkBundle boot and service reset

The [benchmark](tools/benchmark-bundle.py) installs the pinned PHP revision and the current commit separately with the same third-party lock and an authoritative class map. Build the release extension first. Use the PHP-FPM executable matching the CLI and extension. Omitting `--fpm` runs the CLI checks alone.

```sh
extension=rust/target/release/libsymfony_rust.so
if [ "$(uname -s)" = Darwin ]; then extension=rust/target/release/libsymfony_rust.dylib; fi
python3 rust/tools/benchmark-bundle.py --extension "$extension" --fpm php-fpm --json /tmp/bundle.json
python3 rust/tools/benchmark-bundle.py --extension "$extension" --fpm php-fpm --preload --json /tmp/bundle-preloaded.json
```

The [request cycle](benchmarks/bundle-cycle.php) obtains the controller's entity manager through the Doctrine registry. The next request must receive a distinct product instance, detach the old one and load the category during rendering. There is no manual clear between requests. The check also verifies the database after deletion, response codes, selected headers, rendered output and stable container files. It rejects a missing native DI helper, an unexpected cache state or a restarted worker.

Each round alternates backend order. A new CLI process builds the production container and handles ten requests. A second process loads the generated container. With `--fpm`, a private persistent worker per backend also uses that container. Each warm sample runs three untimed batches followed by 64 timed batches. One batch includes ten calls from request creation through termination. Boot times cover `Kernel::boot()`. PHP startup, preload, schema creation, verification and shutdown are outside these timers.

The [CLI preload](bundle-runtime/preload-http.php) includes the HTTP and container classes involved in startup. PHP-FPM uses the application's generated preload file. Both backends use the same preload policy. The private workers in CI run three rounds at four iterations to check behavior. Performance comparisons use dedicated local runs.

#### First bundle measurements

Medians in milliseconds over 31 paired rounds on macOS arm64, PHP 8.5.6 with OPcache, comparing `42c5c3beed` and `22a1e6f43a`. Each request row covers ten requests.

| Work | PHP | Extension | PHP with preload | Extension with preload |
| --- | ---: | ---: | ---: | ---: |
| CLI boot, fresh container | 186.297 | 184.963 | 177.862 | 176.368 |
| First ten requests | 48.165 | 48.821 | 47.704 | 48.765 |
| CLI boot, compiled container | 17.012 | 18.198 | 10.072 | 10.165 |
| Repeated CLI requests | 0.929 | 0.893 | 0.933 | 0.919 |
| PHP-FPM boot, compiled container | 0.120 | 0.142 | 0.073 | 0.075 |
| Repeated PHP-FPM requests | 0.925 | 0.889 | 0.926 | 0.915 |

Repeated requests took 1.24% to 3.88% less time with the extension. The first ten requests took 1.36% to 2.23% longer. Tracing autoloads on a compiled CLI boot identified Request and its HTTP dependencies as the largest source of extra loading time. Preloading narrowed the median CLI boot gap from 1.186 ms to 0.094 ms. This shifts work to process startup. Boot with a compiled container and the first batch still need improvement.

### Cached controller application

The [storefront](ROUTING.md#cached-storefront-controllers) runs the same PHP controllers with and without the extension. It uses a separate Composer project with PHP 8.5, PDO SQLite, Doctrine ORM and Twig. Each run uses a temporary directory, an in-memory database and fresh PHP processes. Run the following from the repository root after building the release extension.

```sh
composer install --working-dir=rust/mvc-runtime --no-interaction --no-plugins --no-scripts
extension=rust/target/release/libsymfony_rust.so
if [ "$(uname -s)" = Darwin ]; then extension=rust/target/release/libsymfony_rust.dylib; fi
python3 rust/tools/test-cached-controller.py --extension "$extension"
python3 rust/tools/test-cached-controller.py --extension "$extension" --preload
python3 rust/tools/test-native-install.py --extension "$extension"
python3 rust/tools/test-native-install.py --extension "$extension" --preload
python3 rust/tools/benchmark-cached-controller.py --extension "$extension" --rounds 31 --iterations 54
python3 rust/tools/benchmark-cached-controller.py --extension "$extension" --rounds 31 --iterations 54 --preload
```

The installation test uses the Composer cache populated by the initial install. It copies the storefront into a temporary project, resolves only the local framework package and compares all four phases with PHP before and after rollback. Both kernel jobs run it in CI.

The benchmark requires the Git commit in `rust/baseline.json`, tar and Composer. It installs the locked PHP dependencies in a temporary copy of the reference. Add `--json PATH` to retain the sample times and digests.

## Recorded local checks

On macOS ARM64, PHP 8.5.6 and PHPUnit 13.5.1:

| Check | Result |
| --- | --- |
| Original PHP EventDispatcher suite | 288 tests, 636 assertions |
| Same suite with the native registry and invocation | 288 tests, 636 assertions |
| Additional boundary suite, each backend | 3,079 tests, 19,038 assertions, including [native response status accessors](HTTP_FOUNDATION.md#native-response-status-accessors) and [native request readers](HTTP_FOUNDATION.md#native-request-readers) |
| Unchanged HttpKernel debug adapter tests, each backend | 5 tests, 13 assertions |
| Protected upstream files | 8,825 unchanged |
| Empty native loop before implementation | 31 original tests failed |
| Empty native registration before implementation | 138 original test failures, 6 errors |
| Disabled native `getListeners()` | 83 original failures, 5 errors |
| Disabled native `hasListeners()` | 66 original failures, 2 errors |
| Disabled native priority lookup | 30 original failures |
| Disabled native removal | 64 original failures |
| Reversed native priority order | 33 original failures |
| Empty native optimized cache | 12 original failures |
| Disabled first-call factory resolution | 4 original errors |
| Disabled lazy callable cache replacement | 3 boundary failures; original suite still passes |
| Converting WrappedListener instead of retaining it | 1 boundary failure; original suite still passes |
| Disabled subscriber registration | 42 original failures |
| Disabled subscriber removal | 24 original failures |
| Disabled subscriber ordering-constraint checks | 6 original failures |
| Disabled GenericEvent presence checks | 3 original failures, 2 errors |
| Disabled GenericEvent assignment | 2 original failures |
| Disabled GenericEvent conditional removal | 1 original failure |
| Wrong immutable mutation exception class | 4 original failures |
| Disabled scoped merging | 44 original failures |
| Empty compiled optimized cache | 4 original failures |
| Disabled compiled service cache | 3 boundary failures; original suite still passes |
| Disabled compiled callable cache replacement | 2 boundary failures; original suite still passes |
| Disabled compiled shutdown | 2 original failures |
| Empty compiled thaw | 3 original failures, 2 errors |
| Disabled wrapped-listener preparation | 14 original failures, 2 errors |
| Disabled wrapped-listener invocation | 12 original failures |
| Disabled wrapped propagation flag | 1 original failure |
| Empty wrapped-listener info | 6 original failures, 6 errors |
| Empty trace preparation | 21 original failures, 2 errors |
| Disabled trace post-processing | 14 original failures, 2 errors |
| Disabled invocation aggregation | 12 original failures, 2 errors |
| Empty called-listener report | 12 original failures, 2 errors |
| Empty orphaned-event report | 3 original failures |
| Empty debug listener map | 2 original failures, 2 errors |
| Empty uncalled-listener report | 2 original failures, 2 errors |
| Reversed debug report priority order | 1 original failure |
| Disabled compiler alias merging | 5 original failures |
| Disabled tagged listener registration | 59 original failures |
| Disabled compiled map construction | 6 original failures |
| Disabled compiler subscriber extraction | 23 original failures |
| Disabled subscriber constraint extraction | 3 original failures |
| Empty compiler subscriber event map | 23 original failures |
| Disabled listener call emission | 45 original failures |
| Disabled constraint target validation | 2 original failures |
| Disabled compiler listener ordering | 28 original failures |
| Reversed compiled map priorities | 1 original failure |
| Disabled hot-path and no-preload marking | 6 original failures |
| Extra ArrayAccess read during compiler extraction | 1 boundary failure; original suite still passes |

The empty native implementations verified that the existing suite exercises registration and invocation.
Additional mutation checks independently disable introspection and removal, and reverse priority ordering, to verify the new native paths.
The debug checks independently disable preparation, invocation, tracking, aggregation, reporting and reset, and reverse report priority order.
Twelve compiler mutations separately exercise alias merging, registration, compilation, subscriber extraction, constraints, event maps, emission, target validation, ordering, bucket priorities, tagging and ArrayAccess behavior.
The compiled checks separately disable service sharing and callable replacement; these only fail the additional suite.
All mutations were made to Rust source, restored from the validated commit and followed by a successful full comparison without changing any test.
The optimized-cache checks show why additional tests are necessary: the original suite alone does not detect repeated conversion of resolved callables or a changed debug-listener identity in the private cache.
Boundary tests cover binary and numeric event names, priority extremes, duplicates, cache invalidation, cloned registries, lazy registration, subclass overrides, garbage collection, exception identity, lazy iteration, iterator destruction, reentrant dispatch and reference arguments.
Registry tests also cover reentrant factories, event snapshots, deferred weak references, typed-property references and native factory exception identity.
Optimized listener tests cover cache warming, failed factory retries, recursive dispatch, callable visibility, magic methods, propagation stops, autoload mutations, cold and warm argument references, clone sharing and closure collection.
GenericEvent and specialized-dispatcher tests cover null, numeric and binary keys, typed references, uninitialized properties, subclass overrides, scoped snapshots and merge failures, compiled service sharing, failed fetch retries, recursion, cache replacement, shutdown during service lookup and cycle collection.
Debug tests cover native path selection, priority failures and retries, stopwatch exception chains, protected hooks, disabled tracing, request buckets, strict closure identity, stable binary-name sorting, partial collection after logger errors, reset during lookup, magic introspection and collected-listener release.
Compiler-pass tests cover reflection type inference and native path selection, numeric and binary keys, alias chains, missing priorities, decorator traversal, atomic validation, Reference identity, pass reuse, distinct dispatcher selection, deterministic container dumping, lazy runtime dispatch and ArrayAccess calls before typed constraint errors.
The supplemental HttpKernel result covers its debug adapter test file, not the entire HttpKernel component.
Subscriber tests cover all declaration formats, virtual calls, argument counts, live referenced declarations, late static binding, binary event names, partial registration on exceptions, ArrayAccess calls, traversable groups and PHP warnings for invalid input.
The Linux workflow compares both backends on PHP 8.5 and now includes the integration and private FPM gates below.
FPM evidence covers macOS ARM64 with PHP 8.5.6 and the Ubuntu 24.04 runner with PHP 8.5.13.
The Linux push and pull-request workflows passed on `48efb4cea9`; the latest native source has also passed the complete local release checks.
Thread-safe PHP (ZTS) is [tested on Linux](threads/README.md) with PHP 8.5. Native Windows and other native PHP versions remain unvalidated.

Static analysis reads `rust/stubs/symfony_rust.php` through the PHPStan and Psalm configurations.
These declarations are not autoloaded and do not implement a PHP substitute for the extension.

On a fork with only the current release branch, the high-dependency unit job takes Symfony packages and their split bridges from an isolated snapshot of the tested Git index. Package export rules are omitted from this snapshot so that Composer keeps cross-component fixtures. The pull request checkout and the original tests stay intact. The [six PHP jobs](https://github.com/taciclei/symfony/actions/runs/50165700364) and [Linux compatibility checks](https://github.com/taciclei/symfony/actions/runs/50165700359/job/154700188972) passed on `3306526309`.

See [session callbacks and exception lifetimes](HTTP_FOUNDATION.md#session-callbacks-and-exception-lifetimes) for the adapter checks, scoped PHPStan comparison and outstanding performance results.

## Rust quality gates

Install the pinned dependency checker:

```sh
CC=/usr/bin/cc cargo install cargo-deny --version 0.22.3 --locked
python3 rust/tools/check-quality.py
```

The command accepts `--php`, `--php-config` and `--cargo-deny` for explicit executable paths.
It runs the same gates as the Linux workflow:

| Gate | Failure condition |
| --- | --- |
| `cargo test --locked --lib` | A failing, empty, ignored or filtered Rust test run |
| `cargo fmt --check` | Unformatted Rust source |
| Clippy on all targets with `-D warnings` | Any Rust warning, including an undocumented unsafe block |
| `cargo doc --no-deps` with `RUSTDOCFLAGS=-D warnings` | Documentation warnings |
| `cargo deny` | Vulnerability, unsoundness or unmaintained advisories, yanked versions, unapproved licenses or sources, or wildcard requirements |
| [Zend bridge size](tests/test_zend_bridge.py) | A new C source or header in `rust/src` or more than 22,541 lines in `zend_bridge.c` |
| C bridge compilation | Warnings in the bridge; PHP headers are system includes |
| Release build and PHP/native comparison | Any original or additional test failure, skip or assertion mismatch |
| Test integrity and its Python tests | Any changed original test, fixture, PHPUnit configuration or attribute file |

`deny.toml` contains the explicit license and source policy and no ignored advisory.
Duplicate transitive crate versions are reported as warnings so the upstream dependency graph stays visible.
Run `python3 rust/tools/test-rust.py` to run the Rust unit suite covering cache target tokens, response status codes and reason phrases, HTTP methods, MIME types, locales, ports, form encoding, signature placement and Base64 normalization without starting a PHP request. Building the test executable still needs the matching PHP development headers.
CI runs this step in the Rust quality job alongside the release build. It streams the individual test results and publishes the count after Cargo succeeds.
The registry integration tests run inside PHP against the real optimized extension; they exercise the Zend boundary and its object lifetimes.
The quality runner sets `CC=/usr/bin/cc`, uses the selected PHP headers and stops at the first failed gate.
It writes the release library under `rust/target/release/` without enabling it globally.

Pull requests start the Linux workflow regardless of the changed file list. Direct pushes to `8.3` keep their path filters.
The workflow starts two independent PHP jobs alongside the validation tools, Rust checks, service preparation and release build. Both contribute to the required compatibility result.

The [core preload job](tools/test-event-dispatcher-integrations.py) runs EventDispatcher, Routing, Config, DependencyInjection, HttpKernel and the supplemental lifecycle suite with preloading. The Config suite checks the [preloaded array node](integration/config-preload.php) and [namespaced functions](integration/config-functions.php). It uses the integration runtime alone. The process verifies that EventDispatcher, ContainerBuilder and HttpKernel are already loaded without autoloading. It checks the extension state and the expected skip inventory. OPcache revalidates timestamps on each access because the kernel tests rewrite and backdate a temporary bundle configuration at the same path.

After the build, separate runners compare ordinary and preloaded execution in parallel. Each runs both PHP and the verified extension in its own checkout and compares test identities, assertions and skip states. A failure in either mode fails compatibility and leaves the other mode running. The preloaded reports use distinct filenames, and Actions displays the results for each component.

To reproduce the early job and the comparison after installing the integration runtime, run

```sh
python3 rust/tools/test-event-dispatcher-integrations.py --preload --php-only --routing --config
python3 rust/tools/test-event-dispatcher-integrations.py --preload --extension rust/target/release/libsymfony_rust.so --routing --config
```

The [early HTTP checks](tools/ci-responses.sh) run 48 in-memory session tests with 199 assertions per backend before preloading. The PHP job starts during compilation. The native job runs the same tests on the verified release artifact alongside the EventDispatcher comparison. Each has a separate runner, so an HTTP failure leaves EventDispatcher running. Neither HTTP job needs Redis or MongoDB. The compatibility summary fails if a required job is missing, skipped, cancelled or unsuccessful. The [session probe](integration/session-methods.php) alternates 4,096 first reads through Request and RequestStack under the tracing JIT and checks that every factory runs exactly once.

A [routed controller](integration/request-controller.php) verifies all 13 readers through RouterListener and HttpKernel. It exercises both the compiled ContainerBuilder and its generated PHP class. Each container handles 15 main requests, including five HTTP 405 responses with the expected Allow header and one HTTP 400 response. Nine subrequests check parent state and stack restoration. The probe runs before and after preload, alongside PHPUnit.

The [request reader probe](integration/request-readers.php) reinitializes one Request 4,096 times with alternating methods, URLs and negotiation headers. It checks all 13 method origins and replaces the path and language caches while the tracing JIT is active.
The [Accept list probe](integration/accept-list.php) checks duplicate order, media parameters, cache isolation and the native result after autoloading. It runs 4,096 iterations per backend with and without preload. See [Accept lists](HTTP_FOUNDATION.md#accept-lists) for limits and measurements.
The [function binding probe](integration/accept-functions.php) runs four isolated processes per mode. It checks that late namespace declarations affect only the calls that PHP has yet to resolve. See [Accept function bindings](HTTP_FOUNDATION.md#accept-function-bindings).
The [limiter reset probe](integration/limiter-reset.php) checks the selected implementation, the lifetime of unvisited receivers and callback counts across 4,096 resets with and without preload. See [request limiter reset](HTTP_FOUNDATION.md#request-limiter-reset).
The [JSON scalar probe](integration/scalar-functions.php) compares seven orders of function declarations before and after preload. See [JSON scalar diagnostics](HTTP_FOUNDATION.md#json-scalar-diagnostics).

The [cache directive probe](integration/cache-directives.php) checks 4,096 map replacements under the tracing JIT with and without preloading. It compares raw and computed values, including present null entries and changes through a reference.

The [initial header probe](integration/initial-headers.php) constructs 4,096 header bags per backend before and after preload. It checks normalized names, binary bytes, collisions, references and the extension helper’s parameter metadata and errors. See the [constructor comparison](HTTP_FOUNDATION.md#headerbag-constructor-arguments).

The [URL probe](integration/url-parts.php) runs 4,096 path and query combinations in each HTTP mode. The extension job also runs the [trace checks](integration/sensitive-traces.php) with exception arguments enabled. These require Zend to redact sensitive inputs even when a native helper rejects the call. See [URL arguments and exception traces](HTTP_FOUNDATION.md#url-arguments-and-exception-traces).

The [response status probe](integration/response-assignment.php) alternates 4,096 assignments across eight receivers with the tracing JIT active. It checks validation overrides, hooked text, a lazy proxy and live references to status descriptions. A [runner test](tests/test_ci_response_assignment.py) checks that the probe and the [boundary suite](tests/ResponseAssignmentTest.php) run in all four combinations of backend and preload.

Both jobs run 1,692 HTTP tests with 9,546 assertions and 54 signer boundary tests with 196 assertions before and after OPcache preload. The main group covers the six upstream bag test files, Request, RequestStack, RequestMatcher, Response, UriSigner and additional boundary cases. The signer boundary group uses the same strict PHPUnit options as the complete comparison. The first run exercises the release build's internal methods and the second covers the preloaded PHP adapters.

Each invocation of [the HTTP runner](tools/ci-responses.sh) sets a private temporary directory for PHP and its children. Parallel runs of `FileBagTest` can then create and remove their fixtures independently. The runner removes this directory even on failure and reports each group separately in the Actions summary. If a PHPUnit process exits on a signal, the runner also reports the last class and method started. The temporary event stream stays private and contains a fresh trace for each process. The last test name helps locate an interruption and does not establish its cause. The full comparison with private services runs separately.

The preload check uses the locked PHP runtime.
It verifies that Request, RequestStack and the response classes are preloaded. It checks strict HTTP method, response status, locale, format, session, cache and parameter arguments, namespace overrides and a Locale class registered after the first write. The [parameter probe](integration/parameter-methods.php) checks reflected defaults, repeated includes and 4,096 map replacements under JIT with and without preloading. The [string input probe](integration/input-string.php) exercises 4,096 scalar casts and default arguments in each mode. The [format probe](integration/request-formats.php) verifies method origin, reference-safe coercion, exception identity and 4,096 negotiations under the tracing JIT, both with and without preloading. It also exercises 4,096 stack sequences under the tracing JIT twice, with and without preloading.
The EventDispatcher job repeats the check with the verified release extension. The native job also checks [bag allocation](integration/request-bag-layout.php) on fresh, partially initialized and lazy requests. It verifies [parameter names, arity and argument redaction](integration/request-bag-arguments.php) on the native call frame. Both runs contribute to the required compatibility result.
Both jobs check repeated inclusion of the PHP trait files with OPcache enabled. Their GitHub Actions summaries display each result, the JIT iteration counts and the PHPUnit totals. A failing command stops its job with its original exit status. [Coverage checks](tests/test_ci_http_modes.py) verify that all four runs use the same PHPUnit arguments. [Regression tests](tests/test_ci_responses.py) simulate a failure at each step on both backends and verify that diagnostic output stays in the logs.

Run these checks from the repository root after installing the test runtime. The second command uses the Linux release library. Use the corresponding `.dylib` on macOS.

```sh
bash rust/tools/ci-responses.sh
bash rust/tools/ci-responses.sh rust/target/release/libsymfony_rust.so
```

Each Rust job checks that bindgen can load the runner's libclang 18. If needed, it installs libclang alongside the toolchain.
Both jobs fingerprint the selected shared library and pass the same path to bindgen.
Separate debug and release caches reuse compiled dependencies across pushes.
The key includes the platform, Rust and C compilers, libclang, PHP version and headers, Cargo manifest and lockfile.
On a cache miss the job removes the local crate after its checks or artifact upload, before saving dependencies.
The build checks the original tests before compiling. It publishes one extension per build attempt.
Every native comparison job downloads that build from its own workflow run and verifies its SHA-256 digest.
The default local command still runs every stage of `check-quality.py`.

The validation job checks out the Python tools, their tests and the workflows they exercise. Rust quality only needs the `rust/` directory.
The core preload job, the build and all seven comparison jobs use a complete working tree and two levels of Git history on public repositories.
This normally includes the merge commit and its pinned base parent.
If the commit in `rust/baseline.json` is absent, [the CI helper](tools/fetch-baseline.py) fetches that exact commit from `origin` at depth one, without changing HEAD or FETCH_HEAD.
The job fails if the commit is unavailable. Private repositories retain full history so the helper can run without stored checkout credentials.
The local integrity checker still runs offline and compares every protected file against the same pinned tree.

Four jobs can start after the build without waiting for MongoDB, Redis, Memcached or PHP-FPM.

- EventDispatcher and its additional boundary tests use the test runtime.
- DependencyInjection, HttpKernel and their lifecycle tests use the integration runtime.
- A separate runner repeats those comparisons with OPcache preload and includes EventDispatcher.
- HttpFoundation benchmarks run independently on the same verified release artifact. Five rounds of 3,000 operations compare each case against pinned PHP with CLI OPcache. A job summary lists ties and slower cases by ratio. The `http-foundation-<attempt>` artifact contains all samples for both backends. PHP failures, invalid samples, missing cases and result mismatches fail this job. CI uses `--report-only` for timing differences on shared runners. The default local comparison remains strict.

Three jobs run with private services.

- HttpFoundation uses MongoDB, Redis and Memcached with PHP CLI.
- CLI and private FPM use the standard Composer autoloader.
- A separate runner repeats the lifecycle checks with the authoritative class map and OPcache.

The [HttpFoundation runner](tools/test-http-foundation.py) uses `--workers 4` in CI. The unchanged Symfony suite runs as a single PHPUnit process alongside separate boundary suites. Each process has its own JUnit report. Parallel execution announces each suite before launching PHPUnit, disables history writes and groups the output with its exit code and elapsed time. The Actions summary reports the combined test, assertion and skip counts after every comparison succeeds. All processes for one backend exit before the next backend starts. The comparison checks the same identities, assertion counts, skip inventory and totals. Local runs default to one worker.

The [lifecycle runner](tools/test-event-dispatcher-lifecycle.py) runs 43 independent CLI groups with `--cli-workers 4` on both CI runners. Local runs default to one worker. Each group keeps its PHP and native subprocesses in order. A failed group fails the job. The kernel cache checks and the FPM requests start only after all groups pass and retain their original order.

The [service preparation job](tools/ci-services.sh) downloads Ubuntu packages once per workflow run, in parallel with the Rust build. Each integration runner checks the SHA-256 digest and unpacks the binaries as its own user. The helper limits the extra library path to Redis, its CLI and Memcached. The runners start independent processes with separate state. The EventDispatcher and kernel jobs only depend on the Rust build.

The [workflow](../.github/workflows/rust-event-dispatcher.yml) checks out the pinned `setup-php` revision once for these three jobs. Its runtime files travel in the same service archive. After verifying the archive, each runner invokes the pinned Node entry point directly from its temporary directory with the original PHP version and extensions. This avoids three separate action downloads during runner startup. The early PHP suites still start independently.

[Runtime setup](tools/ci-runtime.sh) checks for Redis and Memcached server binaries first. The two lifecycle jobs reuse PHP-FPM when it matches the CLI version and loads OPcache, sessions, PDO SQLite, Memcached and MongoDB. Otherwise they install PHP-FPM from the Ubuntu PHP repository. APT only runs when a package is needed. For standalone setup, `--prefer-runner-index` asks APT to download the missing servers and their dependencies with the existing package lists first. If that fails or PHP-FPM needs a new repository, setup refreshes the lists before installing. An installation failure stops the job. The suites still launch their own services and verify the shared extension before comparing results.

Each of these three jobs fetches [MongoDB](tools/ci-mongodb.sh) while Composer installs both PHP runtimes. Both tasks must pass. The previous [authoritative job](https://github.com/taciclei/symfony/actions/runs/50266720008/job/155039062028) spent 302 seconds initializing its service container, including a wait of nearly 288 seconds for a single image layer.

The Ubuntu 24.04 amd64 runners download the 43 MB server package directly. The script checks the pinned SHA-256 digest before extraction, runs `mongod --version` and publishes its private path only after success. No package scripts run. To update the pin, verify the signature on the [MongoDB 8.0 repository metadata](https://repo.mongodb.org/apt/ubuntu/dists/noble/mongodb-org/8.0/Release) with the MongoDB 8.0 release key, verify the SHA-256 of `multiverse/binary-amd64/Packages.gz` against that metadata and use the version and SHA-256 from the `mongodb-org-server` entry.

The HttpFoundation and lifecycle runners use `--mongodb-server`. The [service helper](tools/mongodb_service.py) starts each process on loopback with a private data directory, checks readiness through the PHP driver and stops the server on exit. Session and MongoDB subprocesses load `rust/test-runtime/vendor/autoload.php` directly. The main integration suites use `vendor/autoload.php`. The workflow loads each in a separate PHP process before starting the comparisons.
Both matrices keep the remaining comparisons running after a failure.
The `compatibility` job summarizes all prerequisites and requires every result to succeed.
A newer revision of the same PR cancels the previous run.

## Extension lifecycle and rollback

The extension registers `SYMFONY_RUST_ABI_1` once during module startup. PHP checks for this marker before selecting native helpers in all six components. A pre-marker binary leaves these calls on the PHP implementation, including compiler pass discovery. A previously loaded binary may still provide its own internal traits. PHP then defines `SYMFONY_RUST_TRAITS_0` and declares only the missing ones. Install the matching build and restart PHP to replace them. Change the marker in Rust and the PHP guards together for an incompatible ABI change. Guard new optional entry points with `function_exists()` within the same ABI. The [compatibility check](tools/check-abi.py) compares the functions with [those recorded](abi.json) for the marker.

`SYMFONY_RUST_TRAITS_1` tells PHP that the extension supplies [all the traits of this list](src/runtime.rs). Classes such as `Request` then test one constant, which OPcache resolves when it compiles the file, instead of looking for each trait in every request. A process that uses `opcache.preload`, a module loaded with `dl()` and a debug build of PHP keep the PHP traits, so they do not have this constant. When you add a native trait for a file of `Internal/`, add its name to the list. With an older extension, the constant is missing and each file of `Internal/` still checks its own trait. [These tests](tests/StartupTraitsTest.php) check where the traits come from.

The [runtime check](tools/check-runtime.py) accepts `--previous-extension` with a pre-marker binary built for the same PHP version. It tests container compilation with the compiler helper unavailable.

The [Rust module](src/runtime.rs) contributes its build identifier to Zend's system ID during persistent module startup. [Cargo](build.rs) derives the identifier from the extension sources, build script, manifest and lockfile. OPcache then keeps files compiled with this extension apart from files compiled without it or with a different source build.

When upgrading from builds that predate this separation, stop workers using the old build, clear their application-specific OPcache file cache or select a fresh directory, then start the new workers. Do the same for rollback to a legacy build. Restart persistent workers when changing the extension. Keep application sources and the installed binary together.

A session handler registered with `session_set_save_handler($handler, false)` can compile routes and match paths during session shutdown. The module releases its request caches in Zend's post-deactivation hook after user callbacks finish and before the request heap goes away. Request startup resets Rust resolution flags without releasing allocations from another request.

Run the [lifecycle check](tools/check-runtime.py) with a release build. It starts five processes across both backends in a private OPcache directory. A separate check verifies eight late writes and a final request in one PHP-FPM worker per backend.

```sh
python3 rust/tools/check-runtime.py --extension "$extension" --fpm php-fpm
```

## Integration, lifecycle and autoload validation

The additional runtime in `integration-runtime/` installs this checkout and its Contracts package through Composer path repositories, with locked third-party dependencies including unchanged PHP Twig and Doctrine packages.
It uses the dedicated checkout's root `vendor/`, as required by upstream subprocess and dumped-container fixtures.
Finish the component suites before switching this shared loader to authoritative mode. The production class map excludes test parents such as `ResponseTestCase`. The subshell below restores PSR-4 loading on exit, including when a lifecycle check fails.

Run the commands in a dedicated checkout without an existing application dependency installation.

```sh
composer install --working-dir=rust/integration-runtime --no-interaction
python3 rust/tools/test-http-foundation.py --extension rust/target/release/libsymfony_rust.so --mongodb-server mongod
python3 rust/tools/test-event-dispatcher-integrations.py --extension rust/target/release/libsymfony_rust.so
python3 rust/tools/test-event-dispatcher-lifecycle.py --php-fpm /usr/sbin/php-fpm8.5 --extension rust/target/release/libsymfony_rust.so --mongodb-server mongod
(
    set -e
    trap 'composer dump-autoload --working-dir=rust/integration-runtime --no-interaction' EXIT
    composer dump-autoload --working-dir=rust/integration-runtime --classmap-authoritative --strict-ambiguous --no-interaction
    python3 rust/tools/test-event-dispatcher-lifecycle.py --php-fpm /usr/sbin/php-fpm8.5 --extension rust/target/release/libsymfony_rust.so --mongodb-server mongod --authoritative
)
```

On macOS use the `.dylib` extension and the matching `php-fpm` binary.
The isolated CLI processes use `-n` and need PDO. On Ubuntu, PHP loads PDO from an INI file. CI checks for PDO without that file and supplies `-d extension=pdo` only when needed. It verifies that the isolated CLI loads no INI files. Normal CLI and FPM processes keep their configuration. Both lifecycle steps enable startup diagnostics in a temporary INI directory so the upload limit cases see the expected warnings.
The lifecycle runner also checks Locale absence and Exception/Error behavior in isolated CLI processes using `-n`.
If the normal PHP CLI statically includes intl, pass `--locale-php /path/to/minimal/sapi/cli/php`; the alternate CLI must match the extension's PHP ABI and exclude static intl.
This does not change extensions in any original component suite, and an unsuitable CLI fails the gate rather than skipping it.
For the local PHP 8.5.6 run, the separate CLI was built from `https://www.php.net/distributions/php-8.5.6.tar.xz`, SHA-256 `826c600b7c6f956bd335558ca3bdbcab23b22126c1cc8d9348be2280a2204bb7`, matching the installed Homebrew source receipt.
Configure that verified source with `CC=/usr/bin/cc ./configure --disable-all --enable-cli --disable-cgi --disable-phpdbg --without-pear`, then `CC=/usr/bin/cc make -j6`.
The resulting `sapi/cli/php` is used only for these isolated probes; it is not installed over system PHP.

The integration runner accepts `--php`; the lifecycle runner accepts both `--php` and `--php-fpm`.
Native integration processes inherit a temporary extension INI through `PHP_INI_SCAN_DIR`, so their PHP subprocesses use the same backend without changing global configuration.

Recorded locally with PHP 8.5.6 and the integration runtime locked to PHPUnit 13.3.6, in each backend:

| Gate | Result |
| --- | --- |
| Complete DependencyInjection suite | 2,247 cases, 4,974 assertions, 10 identical upstream skips |
| Complete HttpKernel suite | 2,806 tests, 6,353 assertions, no skips |
| Additional Kernel lifecycle tests | 2 tests, each exercising 50 main requests with subrequests, exceptions, early responses, termination and shutdown |
| CLI with OPcache | Cold and warm compiled/debug kernels, normal and authoritative Composer autoload |
| Private FPM with OPcache | 30 requests per backend and autoload mode, one worker per run, including five uncaught exceptions, five listener exits and subsequent recovery |
| Authoritative autoload | 8,461 mapped classes, no ambiguity, missing classes stay missing, EventDispatcher resolves to this checkout |

The DI skips are preserved from the pinned source: eight INI conversions explicitly marked unsupported, and two feature guards referencing an unimported `SubscribedService` class.
The runner executes every case, compares names, assertions and skip states, and rejects any change to that exact skip inventory.
There are no added filters, excluded groups or edits to upstream tests.
These skips are not counted as passing assertions.

Three independent Rust mutations disable compiled shutdown, debug reset and compiler registration; the new Kernel scenarios fail in each case.
Disabling the integration report skip check makes two new guard tests fail.
All source mutations are restored before publication and followed by passing checks.

The additional application uses the real Kernel, ServicesBundle autoconfiguration, compiler passes, resetter, compiled and traceable dispatchers, request stack and PHP Twig.
It verifies shared listener identity, reset timing across nested requests, request-specific debug reports, exception handling, early responses and collection of listener/request objects after shutdown.
It also checks that a retained compiled dispatcher releases its service cache when the Kernel shuts down.
Cold/warm checks compare container-cache contents and modification times to reject unexpected recompilation.
The FPM harness starts a private single-worker pool on a temporary Unix socket, checks worker identity on every response and shuts down the pool itself.
It never edits global PHP configuration or starts the system FPM service.
The memory limits are smoke-test bounds (1 MiB within the repeated CLI scenario and 32 MiB FPM RSS spread after warmup), not a proof of leak freedom or a performance benchmark.

Composer remains the autoloader; no native autoload speedup is claimed.
A future Rust loading path must preserve these contracts and be measured against optimized Composer with OPcache.
Broader application coverage, longer stress runs and additional PHP/SAPI platforms remain separate gates.

## Compatibility policy

Existing tests and their fixtures are immutable throughout the port.
Do not delete a test, change an expectation, add a skip or change a suite configuration to accommodate native behavior.
Fix the implementation or its dependency setup instead.
Add native-specific tests only under `rust/tests/`.
Run other components' complete suites separately when the port reaches their dependencies; do not run the whole monorepo in one command.

Changes to the reference version are a separate migration with a reviewed test inventory.
Do not advance the reference commit to conceal a test change.

## Running the Rust workflow

The [Rust Symfony core workflow](../.github/workflows/rust-event-dispatcher.yml) tests the merge result on pull requests affecting `rust/`, EventDispatcher, HttpFoundation, DependencyInjection, HttpKernel, Symfony Contracts, the root Composer manifest or the workflow itself. On these paths, a push to `8.3` also runs the workflow. A push to a feature branch alone requires local validation until a pull request is open. Each pull request has its own concurrency group, so an update cancels the previous revision of that PR. Draft pull requests run the same checks.

For manual runs, GitHub requires the workflow with `workflow_dispatch` on the default branch. Once available, run `gh workflow run rust-event-dispatcher.yml --ref <branch>` in the fork. A manual run checks the named ref. The automatic PR job checks the merge result.

On Ubuntu x86-64 the job downloads the cargo-deny 0.22.3 release and checks the archive against the pinned SHA-256 digest before extraction. Update both the version and digest when changing the tool. `check-quality.py` runs the Python guard suite once, alongside the locked Rust checks and the PHP comparisons. All component suites and both Composer loading modes remain enabled.

If a push produces no checks, inspect the fork’s Actions page as well as the workflow state. A fork-wide usage suspension can coexist with an active workflow. Confirm recovery with a run for the new PR revision.

### Seeing when the PHP tests start

The [PHP unit matrix](../.github/workflows/unit-tests.yml) starts independently of the Rust build. On PHP 8.4 it installs zopfli and ffmpeg alongside the Composer update and PHPUnit installation. Both paths must succeed before testing. The install step groups the APT output separately.

The Run tests step queues EventDispatcher, HttpFoundation, HttpKernel and DependencyInjection first whenever they are in the selected set. FrameworkBundle, SecurityBundle, HttpClient, Mime and Process follow so that long suites can run alongside shorter ones. This preserves the suite selection, dependency modes and worker count. Each job summary gives the start offset, duration and exit code for the four core suites and any failing suite. The offset is measured from the start of Run tests. The full logs remain grouped by component.

### Static analysis on pull requests

The [static analysis workflow](../.github/workflows/static-analysis.yml) builds Psalm's baseline on the first parent of the merge commit. One Psalm invocation checks the PR and emits GitHub annotations. A nonzero exit fails the job. The same run saves its full JSON report as a seven-day artifact on failure. The previous failure path ran the analysis twice and could replace the first exit code. Psalm and PHPStan both require a successful Symfony version lookup before exporting the Composer root version.
PHPStan checks each report against the process exit code and the number of file diagnostics before comparing the two revisions. A missing report, an incomplete analysis or an unexpected exit fails the job.

## CI findings

The [core integration runner](tools/test-event-dispatcher-integrations.py) uses `--ci-ini` on Linux. [One runner](https://github.com/taciclei/symfony/actions/runs/50487304581/job/155782364379) had 32 stale extension directives. Startup warnings broke 31 isolated HttpKernel tests in the PHP reference after Routing and DI passed. The [INI check](tools/integration_ini.py) requires every configured integration module. When startup reports unavailable libraries, it copies the configuration to a temporary directory, removing only directives for those missing files. It requires a clean startup with the same PHP and Zend modules in the same order. Both backends and their children inherit the copy. A local replay with the 32 directives passed all 2,806 HttpKernel cases before and after preload.


On commit `b81fa57bb1`, the new Linux job failed before building because `php8.5-fpm` was unavailable in the runner's configured package sources.
The workflow now enables the PHP package source used by setup-php before installing FPM.
Both subsequent Linux workflows passed on `48efb4cea9`, including the full DI/HttpKernel comparison and normal/authoritative CLI/FPM scenarios: [push](https://github.com/taciclei/symfony/actions/runs/48119577748), [pull request](https://github.com/taciclei/symfony/actions/runs/48119594990).

PHPStan reported the GenericEvent initialization guard on `b81fa57bb1`.
Property-hook regression tests established that the preceding native assignment path could read a getter twice and write to the wrong array.
Keeping the direct property-offset assignment in PHP fixes that runtime defect and removes the guard without suppressions; the existing unset-property and typed-reference tests remain unchanged.

Fabbot requests a period in an intentional exception message in the already committed `rust/integration/Scenario.php` fixture.
That fixture remains unchanged under the test immutability rule.
Psalm and the completed upstream integration, PHP 8.4 high/low-dependency, PHP 8.5 through 8.7 and Windows jobs passed on `b81fa57bb1`.
The new Linux integration/FPM results are recorded separately from those upstream PHP results.

Both native workflows also passed on `32f943b15a`: [push](https://github.com/taciclei/symfony/actions/runs/48121487071), [pull request](https://github.com/taciclei/symfony/actions/runs/48121498628).
PHPStan, Psalm, upstream integration, PHP 8.4 high/low-dependency and PHP 8.5 through 8.7 checks passed on that revision.
The Windows all-extensions job passed; the minimal-extensions job failed the unchanged AmpHttpClient timeout assertion (1.95035 seconds against a 1-second bound), outside the EventDispatcher changes.
The intentional frozen fixture punctuation finding remains separate.
Both native workflows on `6b779ba82c` passed quality and complete EventDispatcher/boundary checks, then failed in the PHP HttpFoundation baseline because mongodb was enabled without a MongoDB server.
The fix at the time declared the extension explicitly and started a digest-pinned MongoDB service with a readiness check and `MONGODB_URI`.
The InputBag pull-request workflow validated this service without editing tests, disabling extensions or broadening the skip inventory.
PHPStan, Psalm, upstream integration, all listed PHP versions and both Windows jobs passed on that revision.
On InputBag revision `6a10dd2b64`, the native [pull-request workflow](https://github.com/taciclei/symfony/actions/runs/48152129229) passed all gates, including 2,425 HttpFoundation cases and 4,662 assertions per backend with MongoDB.
The native push workflow failed seven RedisArray assertions in the PHP baseline.
The runner bounds its random port to the positive range accepted by RedisArray's signed-short parser and probes RedisArray connectivity before the suites.
Both Linux workflows passed on header revision `1441bb5dff`, validating that correction.
PHPStan, Psalm, upstream integration, all listed PHP versions and both Windows jobs passed on the InputBag revision.
The same revision passed PHPStan, Psalm, upstream integrations and both Windows jobs; only the frozen fixture punctuation finding remains.
The next local audit rejected withdrawn Serde 1.0.229 packages; the lock now selects 1.0.230 without suppressing the audit.
ServerBag/FileBag results and their exact boundaries are recorded in [HTTP_FOUNDATION.md](HTTP_FOUNDATION.md).

Request construction and URI creation are implemented at their documented engine boundary, with nine construction cases and 23 URI cases in new boundary files.
The complete unchanged suites are rerun locally.
No GitHub Actions run was returned for server/file revision `80767f4344`, construction revision `abc23e5da2`, URI revision `6f24ca27f2`, body revision `306a7e58b7`, method/publication revision `afc83d3fa9`, network/trust revision `69230e2fd6`, path revision `be6fad89cc`, negotiation revision `afb365fcf1`, state/rendering revision `5c43708cdf9`, Response revision `c2cf7b3432`, cache revision `d07788d15a`, transport revision `0f69d90b1f`, JSON/redirect revision `4508b225ca` or streamed revision `8e13dbfd16` despite enabled workflows; remote validation remains distinct from the passing local gates.

Request body/global selection adds 33 cases and 131 assertions in two new files.
The private FPM gate now also sends 34 real bodies per backend and autoload mode, covering form methods, multipart uploads, JSON, parse failure fallback, a multi-record FastCGI body and repeated string/resource reads.
A destructor regression after a JSON error is covered before and after adding scoped content cleanup; previously committed tests and fixtures remain unchanged.

Method policy and global publication add 35 cases and 89 assertions in two new files.
The private FPM gate adds 13 method/publication requests per backend and autoload mode, including header/parameter precedence, invalid/forbidden overrides, request_order fallbacks, duplicate groups and numeric-key merging.
The publication iterator retains the copied current row across destruction of the preceding row and retains the last row until after global publication.

Request network/trust adds 47 cases and 107 assertions in three new boundary files.
The private FPM gate adds eight requests per backend and autoload mode for trusted and untrusted proxies, subrequest masks, conflicting headers, host allow lists and request isolation.
A deterministic comparison of 4,013 binary host/header combinations reports no backend differences.

Request paths and URI assembly add 42 cases and 102 assertions in two new boundary files; three PCRE regressions add seven assertions in a third file.
The new PCRE cases expose a compatibility gap in the earlier host port: replacing its regexps with byte checks lost configured-limit failures and error state.
Host port removal and hostname matching now retain Zend PCRE execution; Rust still owns selection, normalization policy and trust handling.
The FPM gate adds eight path requests per backend and autoload mode, bringing each worker to 93 requests.
A deterministic comparison of 5,000 path/server/header combinations reports no backend differences.

Request formats and negotiation add 62 cases and 166 assertions in three new boundary files.
They cover registry initialization/precedence, typed references, suffix fallback, virtual overrides, partial cache writes, sparse locale keys, PCRE limits, property hooks and Stringable lifetime.
The preceding Request routing fails 26 native-path assertions; targeted policy mutations and retained locale ownership are rejected by the new cases.
Removing exact language matches is rejected by the FPM gate.
Eight new negotiation requests bring each worker to 101 requests per backend and autoload mode.
A deterministic comparison of 3,000 binary locale/media-type combinations reports identical results.
Native format/language selection and cache policy retain the AcceptHeader contract; its own native slice follows below.

Request session/locale policy and text rendering add 26 cases and 63 assertions in three new files.
The preceding Request routing fails seven native-path assertions. Ownership, evaluation-order, framing and exception-cleanup mutations are rejected before restoration.
The FPM gate adds eight real NativeSessionStorage requests per backend/autoload mode, bringing each worker to 109 requests with stable session ids, persisted counters and factory failure recovery.
Four isolated CLI scenarios per backend validate Locale absence, autoload avoidance, successful activation, ignored Exception and propagating Error.
Request's remaining direct PHP operations are inventoried in HTTP_FOUNDATION.md; Response replacement is in progress within HttpFoundation.

Response construction, status policy, preparation and rendering add 39 cases and 107 assertions in two new files.
Virtual setters and predicates, repeated property reads, PHP comparison rules, binary framing and header snapshots retain their original behavior.
Eight new FPM requests bring each backend/worker/autoload mode to 117 requests, covering status recovery, HEAD, empty responses, secure cookies, protocol changes and request-local MIME settings.
The preceding Response routing fails 18 native-path assertions. Targeted mutations to validation order, repeated reads, HEAD length truthiness, framing, Vary arguments, cleanup and IE parsing are rejected; the FPM gate also rejects a changed expiration value.
The following slices cover Response cache and transport policy; specialized responses and the remaining HttpFoundation dependencies follow.

Response caching and conditional responses add 65 cases and 185 assertions in three new files.
Rust validates every option before mutation, preserves setter order and live option references, and applies the original public/private precedence.
Expiration captures its header receiver before a virtual maximum-age call, while subsequent header operations reread the property.
Checked TTL arithmetic preserves PHP overflow into floats and the resulting typed return/argument errors.
ETag matching preserves weak prefixes, strict comparisons, repeated Stringable conversion, null diagnostics and date precedence.
Vary traversal retains Zend PCRE limits and array_merge diagnostics; scoped cleanup preserves temporary date and current-item lifetimes.
Eight new FPM cache requests bring each backend/worker/autoload mode to 125 requests. The complete unchanged suites remain the component gate.
The preceding Response routing fails 31 native-path cases. Mutations to validation order, overflow, header receiver order, tag conversion, validator precedence, Vary splitting and date cleanup are rejected; FPM also rejects changing 304 to 200.

Response transport adds 8 PHPUnit cases and 21 assertions, 18 isolated CLI scenarios and 15 real FPM exchanges per backend and autoload mode.
Rust keeps header ordering, Content-Type replacement, informational-header differences, cookie traversal, virtual send order, finish-function precedence and buffer capability checks.
PHP retains SAPI calls, direct echo in sendContent, string conversion, array_diff and scoped object iteration. Finally cleanup releases temporary header values before propagating an exception.
The normal FPM worker now handles 136 requests. A second private worker starts with fastcgi_finish_request disabled and handles 4 more requests, covering late-static buffer closure, a nonremovable buffer, flush=false and recovery.
Wire checks assert repeated headers, cookies, HEAD/204/304 bodies, status overrides, rejected header newlines and already-sent diagnostics. A file written after send returns proves continuation after fastcgi_finish_request.
The isolated CLI probes exercise supported informational-header policy; FPM verifies the unsupported-SAPI branch. Real FrankenPHP early hints remain an optional upstream case.
The preceding routing fails 3 PHPUnit native-path cases and the CLI header marker. Independent mutations to informational state, additive headers, cleanup, finish precedence, buffer flags and virtual/static dispatch are rejected, including a wire check that detects a lost duplicate header.
All existing tests, fixtures and expectation modules remain unchanged. Specialized responses and the remaining HttpFoundation dependencies are next; the MVC/DI milestone remains incomplete.

JsonResponse and RedirectResponse add 53 boundary cases and 142 assertions plus 10 real FPM exchanges per backend and autoload mode.
JSON policy preserves raw-input validation after parent initialization, null-to-object defaults, virtual setter selection, JSONP byte splitting and reserved names, Unicode PCRE limits, exact exception unwrapping and options reread after user serialization.
Content-Type selection observes live headers and distinguishes the exact text/javascript value from custom media types.
A hooked data property can return a temporary Stringable. PHP destroys it during typed argument conversion before setContent; passing it through an owned Rust argument delayed destruction. Two new cases reproduce that defect and pass with the original scoped PHP call, including the observable content write before a destructor exception reaches the caller.
Redirects retain target publication before status validation, the original constructor status for permanent-cache policy, explicit null/mixed-case cache headers, HTML escaping, raw Location bytes and repeated live header reads.
Rust builds the redirect HTML; PHP retains JSON and HTML codecs, scoped property operations, typed call conversion, static factories and simple direct delegation.
The normal FPM worker now handles 146 requests, followed by the existing four-request fallback pool. New wire checks cover JSON/JSONP, raw JSON, invalid UTF-8, rejected callbacks, permanent redirects, failed construction and recovery.
The preceding routing fails 19 native-path cases. Independent mutations to raw validation, options, reserved names, exception class/prefix, media types, JSONP null handling, redirect status and HTML framing are rejected; FPM rejects loss of explicit permanent-cache headers.
All existing tests, fixtures and expectation modules remain unchanged. Streamed responses follow below; event streams, binary responses, Cookie, HeaderUtils and the remaining HttpFoundation dependencies precede Routing and native DI.

StreamedResponse and StreamedJsonResponse add 36 boundary cases and 81 assertions, six CLI scenarios and ten FPM exchanges per backend and autoload mode.
Rust owns callable/iterable selection, one-shot state, informational/final header guards, chunk traversal, JSON branch selection, placeholder policy and list/map framing.
PHP keeps scoped properties and callable invocation, echo, suppressed ob_flush, flush, array_walk_recursive and JSON codecs.
Native iterator traversal preserves current-before-key order, live references, unused-key avoidance and iterator destruction before the closing JSON delimiter.
The FPM generator requires a client acknowledgment of its first emitted piece before producing the next; this rejects implementations that buffer the entire stream.
The normal FPM worker now handles 156 requests, followed by four requests in the separate fallback pool.
The wire checks also cover nested JSON, mixed keys, encoding/iterator failures, HEAD/204 suppression and recovery.
Restoring the preceding routing fails eight native-path cases. Independent mutations to state guards, warning suppression, current references, unused keys, iterator cleanup, first-key selection, numeric-key options, placeholder order and exception cleanup are rejected; FPM also rejects loss of incremental flushing.
The unchanged component suites and normal/authoritative lifecycle gates remain required. EventStreamResponse and BinaryFileResponse follow below; the full HttpFoundation and MVC/DI milestones remain open.

EventStreamResponse and ServerEvent add 17 boundary cases and 58 assertions, ten isolated CLI scenarios and eight FPM exchanges per backend and autoload mode.
Native event traversal stops after an aborted connection without advancing the iterator or reading unused keys; PHP cleanup preserves unvisited-object release when exception arguments are captured.
Retry state is written before a virtual setter can fail. Header defaults use exact-key union, including explicit null values and the original case-sensitive precedence.
ServerEvent retains a real PHP Generator, including lazy reads after the header yield, send/throw behavior, keys and return value. PHP owns the suspended data foreach and the PCRE/string codecs; Rust owns field selection, header framing and data-mode policy.
The namespace function probes exposed premature native string validation after is_iterable returned false for a Stringable iterable; strict empty-string selection now preserves the original PHP conversion.
Restoring the preceding routing fails four native-path cases. Mutations to cleanup, null defaults, callback replacement, retry state, field truthiness, zero data and connection abort are rejected; disabling SSE output-buffer closure and flushing fails the real FPM acknowledgment check.
The normal FPM worker now handles 164 requests, followed by the unchanged four-request fallback pool. SSE wire checks cover per-part close/flush ordering, nested lazy data, retries, partial failure, HEAD/204 suppression and recovery.
The CLI abort probes control connection_aborted; real transport disconnection under every web server is not certified. BinaryFileResponse follows below; remaining HttpFoundation dependencies precede Routing and native DI.


BinaryFileResponse adds 57 boundary cases and 173 assertions, 13 isolated CLI scenarios and 14 FPM exchanges per backend and autoload mode.
Rust selects files and optional initialization, validates chunks/content, constructs filename fallbacks, prepares ranges/sendfile headers and controls the read/write/delete sequence.
PHP keeps scoped property and parameter operations, filesystem/stream calls, namespace hooks, multibyte/PCRE/URL codecs and finally cleanup. Automatic ETag remains the original hashing/base64 expression and virtual setter; File and HeaderUtils remain dependencies.
Checked integer arithmetic falls back to PHP for overflow and mixed stat values, including the original min/max type selection. Retained exception arguments cannot keep temporary stat objects alive after prepare fails.
Partial writes, zero writes, false reads/writes, connection aborts and open failures preserve exact call order. Deletion still runs after suppressed/failed output, rereads the pathname, and can replace an earlier exception while retaining its previous chain.
Restoring the preceding routing fails 27 native-path cases. Independent mutations to cleanup, temporary publication, chunk validation, filename selection, header receivers, numeric limits, If-Range, chunk rereads, zero data, write/abort handling and deletion fail the new controls. A wrong native range offset also fails the real FPM body check.
The normal worker now handles 178 requests per backend and autoload mode, plus the unchanged separate four-request fallback pool. Binary wire checks compare exact status, ordered headers, bytes, temporary-file cursors, deletion and recovery.
All existing tests, fixtures and expectation modules remain unchanged. Cookie and header helpers follow below; file/IP helpers and Session storage remain before the HttpFoundation gate; Routing and native DI follow.


Cookie adds 38 boundary cases and 91 assertions, 13 isolated CLI scenarios and eight FPM exchanges per backend and autoload mode. The 151 original Cookie cases remain unchanged and pass with 297 assertions.
Rust validates reserved characters and prefixes, parses raw headers, normalizes SameSite and paths, selects expiration conversion and frames Set-Cookie text with the original virtual getter order.
PHP retains constructor promotion, direct getters/assignments, clone operations, late static construction, the create factory's new self behavior, typed returns, namespace clock calls and date/URL/PCRE codecs.
The constructor and withPath keep their different treatment of "0". A throwing destructor of the temporary withSameSite clone prevents SameSite publication while retaining preceding expiration/path writes.
Checked arithmetic preserves Max-Age saturation and delegates overflow to PHP, including a float-to-int return failure. Relative dates retain the current DST offset during a repeated hour.
Restoring the preceding routing fails 13 native-path cases; independent mutations to validation, clone lifetime, publication order, trimming, duplicate attributes, expiration, clock order, getter reads and zero values fail the new checks. Incorrect cookie-name escaping also fails the FPM wire comparison.
At the Cookie slice, the normal FPM worker handled 186 requests per backend and autoload mode, plus the unchanged four-request fallback pool. That isolated CLI set had 64 cases per backend and autoload mode.
Cookie wire checks cover ordered/repeated Set-Cookie headers, binary values, secure defaults, replacement, deletion, partial failure, HEAD and recovery. Existing tests, fixtures and expectation modules remain untouched.
HeaderUtils and AcceptHeader follow below; remaining file/IP/session helpers are next; full HttpFoundation, MVC/DI and performance gates remain open.

HeaderUtils adds 39 boundary cases and 58 assertions, 13 isolated CLI scenarios and seven FPM exchanges per backend and autoload mode. The 68 original HeaderUtils cases remain unchanged and pass with 93 assertions.
Rust owns split validation, grouping, combine/toString traversal, quote selection/framing, Content-Disposition validation and query segmentation/reconstruction. Grouping uses an explicit frame stack and preserves 512 tested levels without recursive Rust calls.
PHP retains the original PCRE matching/unquote expressions, addcslashes, URL/hex codecs, typed calls, scoped offsets and suppressed parse_str. Configured PCRE/input limits, warning state and PHP array-key conversion remain observable.
Live references and ArrayAccess conversion keep their order. Scoped cleanup releases fresh intermediate values when later conversion fails, including when exception arguments are retained.
The port preserves repeated separators, the falsey separator tail "0", the warning for an empty quoted part, the original quote pattern's final-newline behavior, binary keys, malformed brackets and literal ampersands under custom separators.
Restoring the preceding routing fails ten native-path cases. Independent mutations to cleanup, warning suppression, strict booleans, PCRE limits, grouping, disposition, NUL handling, trimming and query encoding fail the new controls; incorrect quoting also fails the real FPM Accept response.
At the HeaderUtils slice, the normal FPM worker handled 193 requests per backend and autoload mode, plus the unchanged four-request fallback pool. That isolated CLI set had 77 scenarios per backend and autoload mode.
Wire checks cover Forwarded, Accept, quoted cache directives, downloads, query names, failure and recovery. They retain Request's original distinction between parsed parameter names and normalized query-string names. Existing tests, fixtures and expectation modules remain unchanged.
AcceptHeader follows below; remaining file/IP/session helpers follow; HttpFoundation, MVC/DI, broader runtime support and performance gates remain open.

AcceptHeaderItem adds 23 boundary cases and 52 assertions, seven CLI scenarios and six FPM exchanges per backend and autoload mode. The 72 unchanged AcceptHeader/AcceptHeaderItem cases pass with 92 assertions.
Rust owns constructor traversal, factory sequencing, exact q selection and rendering policy. PHP retains promoted/private fields, virtual setter coercion, array_shift, scoped HeaderUtils calls, float casting/string formatting and scoped cleanup.
Checks retain live referenced values, discarded setter-return destruction, partial writes, self construction, binary names, negative zero, infinities, NaN and configured precision. The prefix is captured before attribute conversion can mutate the item; private fields do not dispatch virtual getters.
Restoring the previous routing fails three native-path cases and a CLI marker. Independent mutations to casting, name comparison, thresholds, factory order, formatting, temporary lifetime and prefix capture fail; a missing quality also fails the existing FPM Accept response.
At the AcceptHeaderItem slice, the normal FPM worker handled 199 requests per backend and autoload mode, plus the separate four-request fallback pool. That isolated CLI set contained 84 scenarios. All earlier committed tests, fixtures and expectation modules remain unchanged.
AcceptHeader collection policy follows. The full HttpFoundation component, MVC/DI milestone and performance gates remain open.

AcceptHeader adds 35 boundary cases and 64 assertions, twelve CLI scenarios and eight FPM exchanges per backend and autoload mode. The 72 original AcceptHeader/AcceptHeaderItem cases remain unchanged and pass with 92 assertions.
Rust owns collection traversal, candidate selection, canonical-key policy, wildcards, parameter matching, specificity and comparison/cache decisions. Zend retains uasort/usort, PHP spaceship comparisons, key sorting and key-case conversion; scoped PHP calls preserve typed arguments, references, virtual getters, string conversion and exception cleanup.
Checks retain exact-key precedence, duplicate positions and indices, selected reference containers, null-flag early returns, subtype-first scoring, NaN, reentrant sorting and publication before destruction. Canonical formatting reads the item value last and does not pre-convert Stringable values to decide quoting.
Routing rollback and independent mutations verify selection, cleanup, cache/ordering rules, normalization and lifetime. Incorrect quoting also fails the real FPM canonical-key response. All earlier committed tests, fixtures and expectations remain unchanged.
The normal worker now handles 207 requests per backend and autoload mode, plus the four-request fallback pool. The isolated CLI set contains 96 scenarios; normal and authoritative Composer loading both pass.
File/IP helpers, RequestStack and Session storage follow. Full HttpFoundation, MVC/DI and performance gates remain open.

File adds 19 boundary cases and 40 assertions, seventeen CLI scenarios and seven FPM exchanges per backend and autoload mode. The 49 original File/UploadedFile cases pass unchanged with 82 assertions.
Rust owns existence and directory guards, name selection, transfer decisions, content failure policy and MIME guards. PHP retains SPL path handling, streams, filesystem operations, error-handler cleanup and optional Mime providers. Protected hooks, empty/zero names, directory races, exact warnings/errors and provider evaluation order remain observable.
Actual multipart FPM uploads cover binary, empty and zero content, Request/FileBag conversion, upload registration, move_uploaded_file, destination content and loss of upload validity. Local moves, collisions, missing files and recovery run in the same worker. UploadedFile's own constructor, error and size policy follows below.
Routing rollback and independent implementation mutations validate the new boundaries without changing any committed test, fixture or expectation module. The normal worker now handles 214 requests per backend and autoload mode, plus the existing four-request fallback pool. The isolated CLI set contains 113 scenarios; both normal and authoritative Composer loading pass.
UploadedFile, IP helpers, RequestStack and Session storage follow. Full HttpFoundation, MVC/DI and measured performance remain open.

UploadedFile adds 59 boundary cases and 80 assertions, twenty-two CLI scenarios and eight FPM exchanges per backend and autoload mode. All 49 original File/UploadedFile cases remain unchanged with 82 assertions. A local differential probe checks identical serialized values and types for 918 numeric inputs.
Rust owns initialization/publication order, falsey metadata defaults, validity short circuits, fresh test-mode selection, error classes/templates, client-MIME guards and size policy. An explicit Size enum uses checked integer multiplication and switches to floating-point arithmetic only at overflow. PHP retains numeric codecs, mixed-type min, upload registration, scoped parent/virtual calls and error-handler cleanup.
FPM checks actual uploads, form limits, empty fields, local test transfers, unregistered files, unknown errors, client MIME and recovery. CLI checks exact callback order, warning/exception cleanup, message templates, INI limits and overflow result types, including the configuration warning.
Routing rollback and independent implementation mutations validate publication, selection, cleanup, messages and numeric behavior. All committed tests, fixtures and expectation modules remain unchanged. Each normal worker now handles 222 requests per backend and autoload mode, plus the four-request fallback pool. The isolated CLI set contains 135 scenarios; normal and authoritative loading both pass.
IpUtils follows below; RequestStack and Session storage remain ahead of the full HttpFoundation gate.

IpUtils adds 52 boundary cases and 95 assertions, twenty-six isolated CLI scenarios and eight FPM exchanges per backend and autoload mode. All 174 original IpUtils cases remain unchanged, with 193 assertions and the same optional alternate-IPv6-build skip.
Rust handles address-family dispatch, subnet traversal, strict CIDR spelling, prefix masks, private-address selection, embedded IPv4 decoding, anonymization and LRU policy. PHP retains IP codecs, typed self calls, namespace hooks and scoped cache assignments; private/trusted subnet constants are unchanged.
The cache preserves false hits, numeric keys, retained references and destructor reentry. A throwing displaced destructor that clears the cache releases fresh selected objects even when exception arguments remain visible. Mapped IPv4 fallback remains distinct from private-host extraction for NAT64, 6to4 and Teredo.
The supplemental suite now contains 1,116 cases and 2,763 assertions. Each normal worker handles 230 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 161 scenarios. Normal and authoritative loading compare the same expectations.
Implementation mutations exercise routing, cache order/lifetime, CIDR masks, codec order, embedded prefixes and anonymization. All original and previously committed supplemental tests, fixtures and expectation modules remain unchanged. RequestStack and Session storage are next; full HttpFoundation, MVC/DI and measured performance remain open.

RequestStack adds 12 boundary cases and 42 assertions, eleven isolated CLI scenarios and eight FPM exchanges per backend and autoload mode. Its six original cases pass unchanged with 15 assertions. The supplemental suite now contains 1,128 cases and 2,805 assertions.
Construction retains virtual push calls, partial writes and later referenced entries. Current/parent selection uses count offsets, with fresh property reads and temporary release before indexing. Session lookup captures the selected request across reentrant changes, short circuits missing sessions and releases popped requests after either callback throws, including when exception arguments remain visible.
Real HttpKernel requests exercise nested controllers, child exceptions, lazy and missing sessions, format reset, cloned stacks and streamed callbacks that reenter the stack after handle returns. Both normal and exceptional streamed callbacks leave the stack empty. Each normal worker now handles 238 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 172 scenarios.
Direct push remains a scoped PHP append; array_pop retains PHP array/reference/pointer semantics, and format reset retains its cached Request-bound closure. Native policy introduces no public/protected API or hidden persistent PHP ownership. All committed tests and fixtures remain unchanged. Session policy/storage and the remaining HttpFoundation dependencies follow before Routing; MVC/DI, broader runtime coverage and measured performance remain open.

AttributeBag adds 18 boundary cases and 60 assertions, twenty-one isolated CLI scenarios and eight persisted-session FPM exchanges per backend and autoload mode. All 44 original AttributeBag cases pass unchanged with 84 assertions. The supplemental suite now contains 1,146 cases and 2,865 assertions.
Rust preserves null cache hits, clone-before-publication, fresh debug flags after assignment, virtual replacement writes and the different live/snapshot rules of isolated and debug traversal. Change reports retain strict and serialized comparisons, publish the new payload before deprecation and release old/current payloads in the original order after failure. Reference slots with finally cleanup keep temporary objects collectible when exception arguments are visible.
FPM uses real Session/NativeSessionStorage files and cookies across requests, checking isolated mutation, explicit writes, shared debug reports, partial replacement, removal, clearing and recovery. Strict-mode session identifiers rotate after empty data is removed. Each normal worker handles 246 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 193 scenarios.
Thirty-one implementation mutations are rejected, including direct storage of the application object in the persisted-session comparison. Every previously committed test, fixture and expectation module remains unchanged. DeepClone stays an external PHP library; scoped property operations, initialization reference binding, direct count/getters and the existing iterator stay PHP. Flash bags, session proxies, Session and storage handlers follow before the complete HttpFoundation gate. MVC/DI and measured performance remain open.

FlashBag and AutoExpireFlashBag add 18 boundary cases and 83 assertions, fourteen CLI scenarios and fourteen FPM exchanges per backend and autoload mode. All 25 original flash-bag cases pass unchanged with 60 assertions. The supplemental suite now contains 1,164 cases and 2,948 assertions.
Presence keeps empty/null entries distinct from missing keys and reads truthiness from fresh state. Peek/get retain virtual has, while only AutoExpireFlashBag applies the extra isset guard. Normal all calls virtual peekAll; automatic expiration reads display directly and retains new messages. Initialization promotes new before clearing it, preserving reference binding, destructor reentry and partial publication after failure. Scoped cleanup releases selected messages after exceptions.
Real persisted sessions compare immediate and delayed display, unread-message expiration, consumption, virtual failures and recovery. Each normal worker now handles 260 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 207 scenarios. Direct appends, casts, reference binding, setters/getters, namespace array_keys and virtual clear forwarding remain PHP engine boundaries. SessionBagProxy, Session and storage handlers follow; full HttpFoundation, MVC/DI and measured performance remain open.

SessionBagProxy adds 41 boundary cases and 134 assertions, sixteen CLI scenarios and eight FPM exchanges per backend and autoload mode. The 39 original Session cases pass unchanged with 59 assertions. The supplemental suite now contains 1,205 cases and 3,082 assertions.
Rust selects nullable reporter conversion, increments before reporting, suppresses reports only below zero and reads the bag after callbacks. Empty checks skip usage for missing/null storage and select the key again after reporting. Initialization binds the input before calling the current bag, preserving partial writes, displaced destructors and shared counters across clones/proxies. PHP retains first-class callable scope, typed increments and reference binding, including exact overflow and uninitialized-property errors.
Real persisted sessions cover negative counters, nested and throwing reporters, missing data, reference rebinding and recovery. Rebinding the proxy's input preserves PHP's distinction between the new active array and the old storage array. Each normal worker now handles 268 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 223 scenarios. Every previously committed test, fixture and expectation module remains unchanged. Session and storage handlers follow before the complete HttpFoundation gate; MVC/DI and measured performance remain open.

Session adds 27 boundary cases and 93 assertions, eighteen CLI scenarios and eight FPM exchanges per backend and autoload mode. All 39 original Session cases remain unchanged and pass with 59 assertions. The supplemental suite now contains 1,232 cases and 3,175 assertions.
Construction preserves default/supplied objects, virtual registration order, partial publication and exception-trace lifetimes. Metadata and save read storage after reporting; empty reads data after callbacks and traverses by reference. Invalidation clears before virtual migration, identifier comparison remains strict, and bag lookup preserves namespace hooks, PHP visibility and temporary release.
Real persisted sessions compare lazy start, negative/shared counters, nested and throwing reporters, metadata access, invalidation with identifier rotation, clearing and recovery. Each normal worker now handles 276 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 241 scenarios. Every previously committed test, fixture and expectation module remains unchanged. Metadata, storage handlers and remaining helpers follow before the complete HttpFoundation gate. MVC/DI and measured performance remain open.

MetadataBag adds 33 boundary cases and 98 assertions, twenty CLI scenarios and eight FPM exchanges per backend and autoload mode. All 12 original MetadataBag cases remain unchanged and pass with 29 assertions. The supplemental suite now contains 1,265 cases and 3,273 assertions. The isolated test runtime adds the same PHP PSR Clock interface already required by Symfony.
The Elapsed enum preserves integer precision and promotes overflow to float; unusual PHP operands retain their engine conversions and errors. Initialization reads input data after the clock and publishes into the current metadata property. Stamping preserves chained-assignment coercion, partial writes and explicit/configured/INI lifetime precedence. Scoped cleanup preserves exception and destructor lifetimes.
Real persisted sessions compare threshold boundaries, a backward clock, explicit zero lifetime, identifier regeneration with a changed lifetime, clock failure and recovery. Each normal worker now handles 284 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 261 scenarios. Every previously committed test, fixture and expectation module remains unchanged. Session utilities, storage handlers and remaining helpers follow before the complete HttpFoundation gate; MVC/DI and measured performance remain open.

SessionUtils adds 27 boundary cases and 118 assertions, twenty-six CLI scenarios and eight FPM exchanges per backend and autoload mode. The supplemental suite now contains 1,292 cases and 3,391 assertions.
The CookieMatch enum ties each byte predicate to its function, callback and strict result. Three request-local caches preserve late namespace function resolution. Selection returns the last cookie with the requested name while removing only exact identifiers followed by a semicolon. PHP retains codecs, SAPI calls, scoped iteration and return coercion; sensitive native arguments and explicit cleanup preserve exception and destructor behavior.
Real FPM responses compare duplicate cookies, preserved order, encoded identifiers, namespace overrides and recovery across requests. Each normal worker now handles 292 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 287 scenarios. Every previously committed test, fixture and expectation module remains unchanged. Storage handlers and remaining helpers follow before the complete HttpFoundation gate; MVC/DI and measured performance remain open.

NativeSessionStorage activation and regeneration add 35 boundary cases and 116 assertions, sixteen CLI scenarios and nine FPM exchanges per backend and autoload mode. The 22 original NativeSessionStorage cases remain unchanged with 46 assertions. The supplemental suite now contains 1,327 cases and 3,507 assertions.
Rust preserves strict status checks, cookie truthiness, proxy/files selection, activation guards, lifetime restart order and conditional metadata stamping. PHP retains PCRE state and limits, virtual methods, session engine calls and return coercion. Sensitive callback arguments and scoped cleanup preserve exception and destructor lifetimes.
Real FPM sessions compare emitted cookies, file persistence, data retention after regeneration, requested deletion, changed lifetime, failed loading, externally started sessions, empty storage, invalid identifiers and recovery. Each normal worker now handles 301 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 303 scenarios. Every previously committed test, fixture and expectation module remains unchanged. Bag load/save and storage configuration are covered below; full HttpFoundation, MVC/DI and measured performance remain open.

NativeSessionStorage bag management adds 36 boundary cases and 138 assertions, 25 isolated CLI scenarios and six FPM exchanges per backend and autoload mode. The supplemental suite now contains 1,363 cases and 3,645 assertions. All original and previously committed supplemental tests, fixtures and expectation modules remain unchanged.
Rust selects registration/lookup guards, traverses bag snapshots, normalizes entries, prunes empty data, checks metadata-only storage and sequences save/restoration. PHP retains typed writes, by-reference initialization, namespace calls, diagnostic handlers and session serialization. Checks preserve later referenced bag replacements, partial failures, strict key types, virtual dispatch, error-handler restoration and object release with exception arguments visible or hidden.
Real FPM sessions compare lazy loading, an externally started session, persisted data, empty-bag pruning, write-handler failure, shared references, clear and recovery. Each normal worker handles 307 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 328 scenarios. Storage configuration is covered below. Session proxies, other storages and handlers follow before the complete HttpFoundation gate; MVC/DI and measured performance remain open.

NativeSessionStorage configuration adds 39 boundary cases and 94 assertions, 31 isolated CLI scenarios and six FPM exchanges per backend and autoload mode. The supplemental suite now contains 1,402 cases and 3,739 assertions. All original and previously committed supplemental tests, fixtures and expectation modules remain unchanged.
Rust applies constructor defaults without replacing supplied nulls, sequences shutdown registration and virtual setters, filters session options, preserves exact secure=auto handling and selects handler wrapping/registration. PHP retains session-module availability, namespace calls, class scope, object construction, direct metadata/property access and engine operations. Checks preserve reference updates, raw keys, partial failures, current handler reads and object release with exception arguments visible or hidden.
FPM compares actual cookie settings, repeated construction, ignored active-session configuration, published-but-unregistered handlers, failed registration and recovery over real session files. Each normal worker handles 313 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 359 scenarios. Session proxies, other storages and handlers follow before the complete HttpFoundation gate; MVC/DI and measured performance remain open.

Configuration callbacks that accept INI values by reference can retain those references after setOptions returns or throws. Six isolated reference probes preserve scalar/object values, callback replacements, typed properties and destruction after releasing the caller-owned reference. A private temporary group detaches native exception arguments before local references are unset; cleanup does not overwrite escaped values.

Session storage proxies add 37 boundary cases and 116 assertions, 18 isolated CLI scenarios and six FPM exchanges per backend and autoload mode. The supplemental suite contains 1,439 cases and 3,855 assertions. The 24 original proxy cases retain 43 assertions. Eighteen implementation mutations verify routing, guards, wrapper publication, timestamp fallback, sensitivity, parameter references and cleanup.

CLI checks compare typed escaped references, namespace functions, current handler reads, exact errors and destructor lifetimes. FPM checks compare actual files/cookies, lazy timestamps, fallback writes, regeneration, active guards, callback failure and recovery. Each normal worker handles 319 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 377 scenarios. Other storages, handlers and helpers remain before complete HttpFoundation validation. MVC/DI and measured performance remain open.

Mock storage, PHP bridge and storage factories add 37 boundary cases and 106 assertions, 42 isolated CLI scenarios and twelve FPM exchanges per backend and autoload mode. The supplemental suite contains 1,476 cases and 3,961 assertions. Forty implementation mutations check guards, order, framing, pruning, routing, sensitivity, escaped references and cleanup.

File saving preserves the distinction between failure during pruning and failure during persistence: only the latter publishes the pruned local data through the original finally block. Mock storage leaves the PHP session engine untouched; bridge clearing preserves foreign session data. FPM compares real files, regeneration, failed serialization, empty-session deletion, secure cookies, external attachment and recovery. Each normal worker handles 331 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 419 scenarios. Session handler implementations and remaining helpers follow. Complete HttpFoundation, MVC/DI and measured performance remain open.

Common session handler policies add 47 boundary cases and 245 assertions, 33 isolated CLI scenarios and seven FPM exchanges per backend and autoload mode. The supplemental suite contains 1,523 cases and 4,206 assertions. Forty-five implementation mutations check guards, prefetch consumption, call order, native routing, sensitivity and reference cleanup.

AbstractSessionHandler delegates prefetch, empty-data, cookie and ID policy to Rust. StrictSessionHandler keeps exactly-once deletion, MigratingSessionHandler keeps ordered dual operations and MarshallingSessionHandler retains PHP codecs and failed-output references. IdentityMarshaller traverses string values in Rust. Deferred exceptions, partial writes, magic properties, raw IDs and original return contracts remain covered. PHP owns scoped property/reference operations, codecs, catches and engine calls; direct forwarding, serialization rejection and NullSessionHandler constants/no-ops remain PHP.

FPM compares real persisted files, lazy writes, regeneration, a failed second write after the first succeeds, recovery, clearing and cookie invalidation. Each normal worker handles 338 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 452 scenarios. NativeFileSessionHandler and SessionHandlerFactory are covered below; database-specific handlers and remaining helpers follow. Complete HttpFoundation, MVC/DI and measured performance remain open.

Native file sessions and the handler factory add 34 boundary cases and 173 assertions, 46 isolated CLI scenarios and 15 FPM exchanges per backend and autoload mode. The supplemental suite contains 1,557 cases and 4,379 assertions. Twenty-seven restored implementation mutations verify native routing, path and DSN decisions, query precedence, reference preservation, option filtering and private cleanup.

Rust selects directory/INI guards, traverses session files, matches DSN bytes, merges query options and filters cache-handler options. PHP retains actual filesystem/session operations, SPL iterators, codecs, constructors and external Cache/Doctrine calls. Per-call-site function resolution preserves late namespace overrides; scoped cleanup retains escaped references and the original exceptions. Doctrine remains PHP.

Real FPM checks compare file and SQLite persistence, ID regeneration, warm reads, directory failures, recovery, clearing, SQL deletion and cookie headers. Each normal worker handles 353 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 498 scenarios. All existing tests, fixtures and expectation modules remain unchanged. Database-specific handlers and remaining helpers follow; complete HttpFoundation, MVC/DI and measured performance remain open.

RedisSessionHandler adds 32 boundary cases and 127 assertions, 36 isolated CLI scenarios and nine FPM exchanges per backend and autoload mode. The supplemental suite contains 1,589 cases and 4,506 assertions. Thirty-three restored implementation mutations verify option checks, error/empty selection, TTL fallback, shared unlink state, scan traversal, native routing and reference cleanup.

Rust selects option, read/write, expiration, deletion, scan and reset policy. PHP retains external clients, key expressions, codecs, casts, scoped property/reference operations, destructuring, exception catches and return contracts. Zero/null unlink results differ from strict false; reentrant calls keep the original static-cache behavior. Empty scan batches continue when the cursor is nonzero. Cleanup preserves promoted clients, referenced cursors and object destruction after partial failures. Constant close/gc methods remain PHP.

FPM now also uses redis-server and redis-cli through the existing private Redis fixture. Real Predis sessions compare persisted values, TTL refresh, unlink failure with real DEL fallback, regeneration, write failure, recovery, clearing and cookie headers; foreign keys survive. Each normal worker handles 362 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 534 scenarios. Every existing test, fixture and expectation module remains unchanged. Memcached follows below; PDO, MongoDB and remaining helpers follow; complete HttpFoundation, MVC/DI and measured performance remain open.

## Memcached handler validation

MemcachedSessionHandler adds 32 boundary cases and 103 assertions, 32 isolated CLI scenarios and ten FPM exchanges per backend and autoload mode. The supplemental suite contains 1,621 cases and 4,609 assertions. Twenty-nine restored implementation mutations verify options, precedence, expiration arithmetic, read/delete status checks, native routing, escaped aliases and constructor cleanup.

Rust owns option selection, strict versus loose result policy, empty timestamp guards and checked TTL arithmetic. PHP retains the external client, typed properties, Closure execution, mixed operators, namespace functions, codecs, actual key expressions and direct forwarding. The external Memcached module is unchanged. The exclusive 30-day threshold, 2038 ceiling, warm function caches and ignored touch failure remain compatible.

The full HttpFoundation runner now requires Memcached coverage and accepts `--memcached-extension /absolute/path/to/memcached.so` for a privately built module. The 17 original Memcached cases pass unchanged with 44 assertions. Full HttpFoundation reports 2,423 cases, 4,626 assertions and 26 inventoried optional skips per backend. The remaining skips cover MongoDB, Relay, igbinary, FrankenPHP early hints and the alternate IPv6 build. Local validation uses PHP memcached 3.4.0, libmemcached 1.2.0 and Memcached 1.6.47 without modifying global PHP configuration.

Lifecycle validation also requires a Memcached server. Use `--memcached-server /absolute/path/to/memcached` and `--memcached-extension /absolute/path/to/memcached.so` when they are private builds. The runner starts and stops an isolated loopback instance, validates actual expiration and persisted data, and checks cookie headers, regeneration, write failure, recovery and empty sessions. CI installs the server alongside its existing extension. Each normal worker handles 372 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 566 scenarios. Normal and authoritative Composer loading run the same checks. All existing tests, fixtures and expectation modules remain unchanged. PDO, MongoDB and remaining helpers follow; complete HttpFoundation, MVC/DI and measured performance remain open.

## PDO configuration and connection validation

PdoSessionHandler constructor and URL conversion add 40 boundary cases and 111 assertions, 23 isolated CLI scenarios and eleven FPM exchanges per backend and autoload mode. The supplemental suite contains 1,661 cases and 4,720 assertions. Thirty-two restored implementation mutations verify strict error-mode checks, typed option order, aliases, DSN framing, independent function caches, lazy guards, native routing and reference cleanup.

Rust selects connection paths, applies option defaults, maps driver aliases, frames byte-preserving DSNs and sequences lazy connection/open guards. PDO attributes and construction, PCRE, URL/query codecs, mixed operators, ArrayAccess and scoped PHP property/reference operations remain explicit boundaries. Explicit options still override URL credentials, and unknown options remain ignored. Warm namespace call sites, false parsing, unsupported schemes, string-zero query values, partial writes and object lifetimes keep their existing behavior.

Actual SQLite sessions validate URL/save-path/injected connections, identity reuse, errors and recovery, persistence, regeneration, deletion and cookies. Supplied PDO instances survive close; lazy instances are released. Each normal worker handles 383 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 589 scenarios. Normal and authoritative Composer loading use the same expectations. Every existing test, fixture and expectation module remains unchanged. PDO schema/SQL/transaction policy and locking, MongoDB and remaining helpers follow; complete HttpFoundation, MVC/DI, other database platforms and measured performance remain open.

## PDO transaction and close validation

PdoSessionHandler transaction guards and close policy add 24 boundary cases and 110 assertions, 15 isolated CLI scenarios and nine FPM exchanges per backend and autoload mode. The supplemental suite contains 1,685 cases and 4,830 assertions. Twenty-eight restored implementation mutations check transaction selection, publication, strict-false DSNs, unlock/GC sequencing, exception scope, native routing, sensitivity and cleanup.

Rust selects SQLite/manual and other PDO transaction paths, preserves MySQL isolation setup, and drains unlock statements before deferred collection and lazy disconnection. PHP retains actual PDO calls, namespace hooks, SQL/property expressions, the PDOException catch boundary and typed cleanup. Failed operations retain partial state. Reentrant callbacks, destructor-added unlocks, escaped queue references and objects captured by exception traces keep the PHP behavior.

Real SQLite checks exercise commit and rollback, failed reads, deferred collection, cookie deletion and recovery across repeated FPM requests. Each normal worker handles 392 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 604 scenarios. Normal and authoritative loading use the same checks. All existing tests, fixtures and expectation modules remain unchanged. PDO schema/SQL policy and lock acquisition, MongoDB and remaining helpers follow; complete HttpFoundation, MVC/DI, remote database validation and measured performance remain open.

## PDO schema and DDL validation

PdoSessionHandler schema and DDL policy adds 34 boundary cases and 192 assertions, 15 isolated CLI scenarios and eight FPM exchanges per backend and autoload mode. The supplemental suite contains 1,719 cases and 5,022 assertions. Thirty-two restored implementation mutations verify driver/column mappings, guard and mutation order, exact SQL, exception scope, native routing, sensitivity, escaped aliases and cleanup.

Rust selects schema paths and ordered column/type plans, and frames CREATE TABLE/INDEX byte strings for MySQL, SQLite, PostgreSQL, Oracle and SQL Server. PHP retains Doctrine editors and legacy APIs, actual PDO calls, scoped property expressions, namespace hooks and the original catch boundary. Real SQLite checks compare columns, indexes, persisted bytes, existing/different schemas, duplicate tables, partial index failure and recovery. Doctrine and Twig remain PHP.

The isolated test runtime now includes doctrine/dbal ^4.3, locked to 4.6.0 with doctrine/deprecations 1.2.0, without changing any previously locked package or production dependency. Both retained Doctrine paths run against the real library. Each normal worker handles 400 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 619 scenarios. Normal and authoritative loading pass the same checks. All existing tests, fixtures and expectation modules remain unchanged. PDO read/write SQL and advisory lock acquisition, MongoDB and remaining helpers follow; complete HttpFoundation, MVC/DI, remote database validation and performance measurements remain open.

## PDO lock acquisition and SELECT validation

PdoSessionHandler locking SELECT construction, advisory acquisition plans and signed integer key conversion now use Rust. PHP retains actual PDO calls, scoped property/reference operations, namespace hooks and the original short-key diagnostics. The port preserves transaction-before-driver ordering, raw column bytes, MySQL's first 64 bytes and 50-second timeout, PostgreSQL signed keys, unexecuted release statements and partial failures.

The slice adds 44 boundary cases and 219 assertions, 21 isolated CLI scenarios and nine FPM exchanges per backend and autoload mode. The supplemental suite contains 1,763 cases and 5,241 assertions. Thirty-one restored implementation mutations verify SQL, sequencing, keys, bindings, native routing, caches, sensitivity and cleanup. Real SQLite checks include contention between two connections, persistence, no-lock reads, expiration, missing tables and recovery.

Each normal worker handles 409 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 640 scenarios. Normal and authoritative Composer loading use the same checks. Every existing test, fixture and expectation module remains unchanged. PDO read/write loops, mutation SQL and collision retries follow. Remote advisory locks, 32-bit PHP, complete HttpFoundation, MVC/DI and measured speedups remain unvalidated. Doctrine, Twig and external database clients remain PHP.

## PDO statement preparation validation

PdoSessionHandler INSERT/UPDATE/MERGE SQL framing, driver/version selection, stream sequencing and ordered binding now use Rust. Typed SQL parts preserve raw column bytes and repeated reads. PHP retains actual PDO and stream calls, version comparison, scoped references and expiry expressions. SQL Server ID/LOB bindings keep their shared references, and the binding driver is still read after prepare.

The slice adds 31 boundary cases and 381 assertions, 22 isolated CLI scenarios and nine FPM exchanges per backend and autoload mode. The supplemental suite contains 1,794 cases and 5,622 assertions. Thirty-four restored implementation mutations check SQL, stream order, version gates, parameter plans, aliases, native routing, sensitivity and cleanup. Real SQLite checks execute statements after handler destruction and compare binary persistence, expiry, duplicate/missing errors and recovery.

Each normal worker handles 418 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 662 scenarios. Normal and authoritative loading use the same checks. All existing tests, fixtures and expectation modules remain unchanged. PDO read/write loops, collision retries and remaining mutation policy follow. Remote database execution, complete HttpFoundation, MVC/DI and measured speedups remain unvalidated. Doctrine, Twig and external database clients remain PHP.

## PDO read/write validation

PdoSessionHandler read/write loops, TTL selection, expiry/resource decisions and SQLSTATE collision recovery now use Rust. PHP retains actual PDO/stream calls, casts, namespace hooks, scoped references and the original exception catch boundaries. TTL errors stay outside the write rollback catch, while duplicate reads restart the transaction before selecting again.

The slice adds 34 boundary cases and 182 assertions, 22 isolated CLI scenarios and 11 FPM exchanges per backend and autoload mode. The supplemental suite contains 1,828 cases and 5,804 assertions. Thirty-one restored implementation mutations check TTL, SQLSTATE handling, operation order, read guards, expiry, resources, late namespace hooks, native routing, sensitivity and cleanup. Real SQLite requests compare binary persistence, expiry, failures and recovery.

Each normal worker handles 429 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 684 scenarios. Normal and authoritative loading use the same checks. All existing tests, fixtures and expectation modules remain unchanged. PDO deletion/timestamp/clear policy follows. Remote database concurrency, complete HttpFoundation, MVC/DI and measured speedups remain unvalidated. Doctrine, Twig and external database clients remain PHP.

## PDO mutation validation

PdoSessionHandler deletion, timestamp guards/binding, checked standard-clock expiry and DELETE/UPDATE/clear/deferred-GC SQL framing now use Rust. PHP retains actual PDO calls, scoped references, codecs, original catch scopes and complete custom-clock expressions. Reference-returning clocks, virtual destroy/getConnection overrides, empty-session guards and deletion cookies retain their behavior.

The slice adds 41 boundary cases and 196 assertions, 31 isolated CLI scenarios and 13 FPM exchanges per backend and autoload mode. The supplemental suite contains 1,869 cases and 6,000 assertions. Thirty-seven restored implementation mutations check SQL, bindings, false results, expiry/overflow, clock ordering/caches/references, exception scope, receiver selection, sensitivity and cleanup. SQLite requests compare lazy timestamps, expired empty sessions, deletion, clearing, deferred collection, exact cookies and recovery.

Each normal worker handles 442 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 715 scenarios. Normal and authoritative loading use the same checks. All existing tests, fixtures and expectation modules remain unchanged. MongoDB and remaining HttpFoundation helpers follow. Remote database concurrency, complete HttpFoundation, MVC/DI and measured speedups remain unvalidated. Doctrine, Twig and external database clients remain PHP.

## MongoDB test environment

The complete HttpFoundation runner now requires the external MongoDB PHP extension and a reachable dedicated server. Use `--mongodb-extension /absolute/path/to/mongodb.so` for a privately built module and `--mongodb-server /absolute/path/to/mongod` for an isolated server. The runner binds the server to loopback on a temporary port, stores its database in the test temporary directory, waits for a successful PHP driver ping and stops it on success or failure. A private server takes precedence over an inherited `MONGODB_URI`. No global PHP configuration changes.

Alternatively, set `MONGODB_URI` to an existing disposable test service. The runner probes that service but does not stop it. The original tests use and drop the `sf-test.session-test` collection, so this endpoint must be dedicated to tests. Missing extensions, missing endpoints and failed readiness are errors before PHPUnit starts; they cannot become optional skips.

Local validation uses MongoDB Community 8.0.40 for macOS ARM64 and PHP mongodb 2.5.10, built for PHP 8.5.6. The server archive is verified against the SHA-256 published in [MongoDB's release metadata](https://downloads.mongodb.org/full.json); the PHP module comes from [PECL](https://pecl.php.net/package/mongodb/2.5.10). Both remain external dependencies. The 14 unchanged MongoDB cases now execute locally with 31 assertions. Full HttpFoundation reports 2,425 cases, 4,657 assertions and 14 inventoried optional skips in each backend. Remaining skips cover Relay, igbinary, FrankenPHP early hints and the alternate IPv6 build. The skip ledger is unchanged.

Ten new Python guards cover the required extension, endpoint selection, readiness, private startup and process cleanup. Nine restored helper mutations and a removed extension requirement verify those guards. Real process probes also check missing/unreachable endpoints, preservation of a supplied service and shutdown of the private server. The native handler validation below uses this environment.

## MongoDB handler validation

MongoDbSessionHandler now delegates option validation/defaults, publication order, TTL selection, checked standard-clock arithmetic, timestamp guards, document assembly, driver-operation sequencing and first-document traversal to Rust. Private Document and Operation enums select the query/update/delete plans. PHP retains scoped coercion and references, namespace hooks, BSON construction, actual driver calls and its constant close method. The external MongoDB driver and Client library are not rewritten.

Option merging uses Zend's array operation: besides numeric-key renumbering, it removes reference containers that no longer have another alias. Copying these containers in Rust would change both the stored options and the caller's observable reference state. Ordinary clock arithmetic uses checked PHP-width addition and multiplication; overflow becomes a PHP float and the BSON constructor retains its own validation. Custom clocks keep the original PHP expression, and late namespace functions respect the original call-site caches.

The slice adds 25 boundary cases with 88 assertions and 33 isolated process cases with 297 assertions. They cover publication failures, option references, namespace replacements, raw input bytes, field collisions and numeric keys, exact driver arguments, nullable collection counts, cursor termination, codec destruction and exception lifetimes. The process cases load the extension path explicitly through `SYMFONY_RUST_TEST_EXTENSION`, set by the comparison runners, and reject an incorrect backend. These probes are separate from the unchanged upstream tests. Thirty-seven restored implementation mutations verify the native decisions and entry routes. The full supplemental suite contains 1,927 cases and 6,385 assertions in each backend.

Seventeen FPM exchanges use the real MongoDB server and PHP driver. They compare persisted binary values, timestamp updates without replacing data, missing/expired sessions, single deletion, full clearing, garbage collection, write/delete/namespace errors and recovery. The PHP session engine also exercises serialization, lazy writes, empty-session deletion and cookie headers across repeated requests in one worker. Each run creates a unique test database and drops only that database in a finally block, including when CI supplies a shared service. Both normal and authoritative Composer loading use the same fixtures.

The lifecycle runner accepts `--mongodb-extension /absolute/path/to/mongodb.so` and `--mongodb-server /absolute/path/to/mongod`, or a dedicated `MONGODB_URI` when the service is managed externally. CI passes the verified server binary to both lifecycle steps. Local dependencies are kept in a private development cache; global PHP configuration remains unchanged. Complete HttpFoundation, MVC/DI, other runtime platforms and measured performance remain open. Request matchers, URI signing and the remaining HTTP helpers follow.

## Request matcher runtime validation

ChainRequestMatcher and method/scheme, port, header, query and IP matching now delegate their runtime decisions to Rust. Native traversal preserves early exits, snapshots and live element references. Method/scheme/port callbacks use Zend calls that retain reference returns until later operands have been read. Query matching uses byte-exact Rust set inclusion for string/integer inputs and keeps mixed-value coercion and namespace overrides at the PHP engine boundary.

The new boundary file has 48 cases and 103 assertions. Eighteen isolated process cases add 162 assertions and cover namespace caches, reference arguments, invalid values, warnings, iterator failures and destruction. Ten repeated FPM requests compare the full ordered matcher chain, HEAD behavior, strict ports, required headers/query keys, trusted proxy addresses, errors and recovery. Each native check also requires the expected native entry routes. Existing tests, fixtures and expectation modules are unchanged.

Thirty-two restored implementation mutations verify guards, strict comparison, reference returns, operand order, live reads, early exits, cleanup, exact query keys, namespace caches, null addresses, sensitive arguments and routing through all seven classes.

The complete local HttpFoundation comparison passes with 2,425 original cases, 4,657 assertions and 14 inventoried optional skips per backend. The supplemental suite contains 1,993 cases and 6,650 assertions. Rust quality gates, 25 Python guards, scoped PHP style and the unchanged EventDispatcher, DependencyInjection, HttpKernel and kernel lifecycle comparisons pass. Normal and authoritative Composer loading each pass 766 isolated CLI cases plus four kernel runs per backend, and 469 requests in each normal FPM worker plus four in its fallback pool. Authoritative generation contains 8,461 classes without ambiguity; normal loading is restored afterwards.

## Request matcher list validation

Method, scheme, header, query and IP lists now use Rust for ordered assembly. Method and scheme rules use byte-wise ASCII case conversion before splitting. Rust accumulates ordinary string chunks without recopying previous prefixes, and method rules add HEAD only when GET is present and HEAD is absent. PHP retains scoped property operations, PCRE, mixed conversions, namespace overrides and their diagnostics.

The same new scenarios run in isolated CLI processes and repeated FPM requests. A late declaration of split and merge functions after a first call produces different results in CLI and an OPcache-enabled FPM worker. Both expectations come from the original PHP constructors in their respective environments.

The full comparison on macOS arm64 with PHP 8.5.6 covers 2,425 HttpFoundation cases with 4,657 assertions and 14 unchanged optional skips per backend. The supplemental suite passes 2,074 tests with 6,979 assertions in each mode. All 8,825 protected upstream files and the previously committed supplemental tests remain unchanged. The 81 new cases include 53 boundary tests and 28 process tests. Both autoload modes pass 794 isolated CLI scenarios, four kernel runs, 497 FPM requests and four fallback requests per backend.

In the local CLI benchmark, constructing a matcher from a single string takes about twice as long with the extension. With 1,024 entries, construction is about 8.6 times faster for methods and 11 times faster for headers. See [constructor measurements](HTTP_FOUNDATION.md#constructor-measurements) for inputs and timings.

## Request matcher pattern validation

Rust builds host and attribute patterns, checks attributes and [selects readers and decodes expression paths](HTTP_FOUNDATION.md#expression-reader-selection-and-path-reuse). The [path matcher](HTTP_FOUNDATION.md#path-request-matching) uses the same decoder, compares simple patterns in Rust and reuses compiled PCRE patterns. PHP retains namespace overrides, warnings, expression evaluation and direct JSON validation. The same scenarios run in separate CLI processes and repeated requests on a single FPM worker.

A decoder closure created on each call picked up a late namespace override under FPM with OPcache. Reusing the closure with the request as an explicit argument restores the original behavior. Separate lifetime tests check that it releases each request.

The 35 boundary cases cover byte strings, non-string attributes, references, reentrant construction, ordered reads and request lifetime. Another 34 cases run in isolated processes and on a reused FPM worker. The original implementation, PHP fallback and native path agree on all 34, including the late decoder case under OPcache.

The additional 33 cases cover cache bounds, key identity, stale references, replaced bags, lazy policy changes, reentrant matching and request lifetime. They pass with 129 assertions per backend. In a private build, the tests detected nine implementation mutations affecting modifiers, entry and byte limits, reference handling, match results, packed keys, DNS normalization, context order and the rule count. Restoring the source returned the targeted suite to 223 tests and 762 assertions.

Rust checks the identity of a prepared rule array and matches an ordinary bag in one call. Overridden getters run in order against the current bag. Each expression receives a fresh copy of the named context with the current request and inputs. The 19 additional attribute cases pass with 98 assertions per backend.

The 20 short rule and expression cases pass with 118 assertions against the original PHP sources, the fallback and the extension. The five focused suites caught eight injected defects in isolated builds and passed all 141 tests with 711 assertions after restoration. The three implementations also agreed on 16,384 expression evaluations with CLI OPcache off and on and in a single PHP-FPM worker per implementation. Each worker served 64 requests with 256 evaluations each and passed 128 object lifetime checks.

Rust reuses compiled PCRE patterns for attribute matching when the PHP 8.5 cache contains an entry for the current locale. Expression matching reuses the reader and empty fields and supplies a fresh request each time. The 15 new cases pass with 141 assertions against the original PHP sources, the fallback and the extension. They exercise cache eviction, locale changes, limits, warnings, bound readers and suspended fibers. The six focused suites detected seven injected defects. They passed all 156 tests with 852 assertions after restoration and in a separate build with direct PCRE cache access disabled.

On macOS arm64 with PHP 8.5.6, the two backends agree on 2,425 HttpFoundation cases, 4,657 assertions and 14 inventoried optional skips. The supplemental suite passes 2,497 tests with 9,413 assertions per backend. Normal and authoritative Composer loading each pass 913 isolated CLI cases, four kernel runs, 616 requests in a single FPM worker and four requests in the fallback pool for each backend. The authoritative map contains 8,461 classes without ambiguity. Normal loading is restored and checked. All 8,825 protected upstream files and the previously committed supplemental tests remain unchanged.

Compared with revision `85a9c3fd1b`, matching 32 attributes on an ordinary request went from 2,089.8 to 1,622.8 ns with the extension. PHP took 2,936.4 ns. Building an expression context went from 888.2 to 850.2 ns on an ordinary request and from 425.0 to 382.9 ns on a subclass. PHP took 914.3 and 249.8 ns respectively. The standard matcher cases without a gain were one attribute, virtual attribute and virtual expression. With distinct patterns, the ordinary two-rule case took 229.7 ns with the extension and 251.2 ns with PHP. For 64 rules, the native median went from 4,618.2 to 3,632.8 ns on an ordinary bag. The PHP median was 8,284.7 ns. The extension led in all seven process pairs for the ordinary two-rule and 64-rule cases and for the standard 32-attribute case. Additional cases without a gain were map 1, virtual 1 and virtual 2. See [matcher measurements](HTTP_FOUNDATION.md#matcher-measurements) for the inputs and timings.

## URI signer validation

The extension validates secret lists, coordinates signing, assembles canonical URL bytes and the versioned payload, normalizes requests and selects the verification result. For builtin codecs, Rust computes HMAC-SHA256 and produces unpadded URL-safe Base64. PHP retains parsing, date operations and the same public exceptions. The extension uses PHP’s constant-time comparison for ordinary signed queries and keeps the scoped `hash_equals` call for overrides. Namespace overrides and disabled functions use the original PHP call sites. A valid signature from an earlier key remains usable during rotation until the deadline.

The isolated and repeated-worker scenarios cover namespace overrides, secret references, warning suppression, expiration, malformed input, callback failures and recovery. The late comparison override has separate CLI and FPM expectations from the original implementation.

The four signer suites cover 126 cases and 589 assertions per backend, including fixed HMAC vectors, block boundaries, binary strings, late references, disabled functions and sensitive parameters. The [canonical signed URL checks](HTTP_FOUNDATION.md#canonical-signed-urls) cover ordering, rotation, padding, clocks and suspended verification. Replacing the form encoding of a space with `%20` makes two of the new tests fail.

Use `--uri-canonical` to add 14 signed URL scenarios to the five existing measurements. The [paired results](HTTP_FOUNDATION.md#canonical-signed-urls) compare the pinned PHP sources, the previous release build and the new implementation. The [original measurements](HTTP_FOUNDATION.md#uri-signer-measurements) remain available for context.

## Targeted cache control

[Targeted cache control](HTTP_FOUNDATION.md#targeted-cache-control) now uses Rust for simple directive parsing, combination, mutation and rendering. Rust also validates [cache target names](HTTP_FOUNDATION.md#cache-target-names) after PHP resolves the first regular expression call. PHP keeps virtual bag operations and reports invalid targets. The 18 additional tests pass with 615 assertions per backend, covering all 256 byte values in both names and values, quoted delimiters, function overrides and custom PCRE limits.

## URL resolution and performance

`UrlHelper` now uses Rust to resolve local URLs against a main request or routing context. The extension also reduces repeated proxy checks for ordinary requests, optimizes stack lookups and compares relative paths without building segment arrays. PHP keeps PCRE, user overrides and the public signatures.

Rust borrows the path and query from one request URI and assembles short URLs in a stack buffer. The [boundary checks](HTTP_FOUNDATION.md#url-resolution) cover reference returns, lazy proxies and changes to the routing context between calls.

Run the comparison from the repository root after installing the test runtime and building the release extension.

```sh
python3 rust/tools/benchmark-http-foundation.py --php "$(command -v php)" --json /tmp/symfony-http-foundation-samples.json
python3 rust/tools/benchmark-http-foundation.py --php "$(command -v php)" --attribute-sizes --json /tmp/symfony-http-foundation-sizes.json
python3 rust/tools/benchmark-http-foundation.py --php "$(command -v php)" --targeted-cache --attribute-sizes --json /tmp/symfony-http-foundation-full.json
python3 rust/tools/benchmark-http-foundation.py --php "$(command -v php)" --targeted-cache --attribute-sizes --request-limits --json /tmp/symfony-http-foundation-limits.json
python3 rust/tools/benchmark-http-foundation.py --php "$(command -v php)" --targeted-cache --attribute-sizes --request-limits --request-stack --json /tmp/symfony-http-foundation-stack.json
python3 rust/tools/benchmark-http-foundation.py --php "$(command -v php)" --all --json /tmp/symfony-http-foundation-lifecycle.json --summary /tmp/symfony-http-foundation.md
```

The direct lookup is limited to PHP 8.5 builds with PCRE2 headers. The build uses PHP’s include paths and optionally discovers system headers with `pkg-config`. Other builds keep calling the internal PHP function. Both paths use PHP’s own PCRE engine.

Use `--request-replacements` to compare [subrequest duplication](HTTP_FOUNDATION.md#subrequest-bag-replacement) with unchanged bags, individual replacements, header rebuilding and route format inheritance.

Use `--request-globals` for 12 [request construction cases](HTTP_FOUNDATION.md#request-construction-from-globals) with ordinary forms, empty file fields, custom factories, subclasses and body parsing. The [application compatibility checks](DEVELOPMENT_PLAN.md#api-platform-and-sylius-package-checks) record the separate Doctrine ORM versions used with API Platform and Sylius.

The optional `--request-creation` group adds 28 scenarios covering initial bags, server fields, URL forms, query replacement and URI factories. See [request bag bindings](HTTP_FOUNDATION.md#request-bag-bindings) for measurements of the same operations with cached property metadata. The runner compares snapshots across backends and rounds. See [request URLs and query replacement](HTTP_FOUNDATION.md#request-urls-and-query-replacement) for the comparison with the previous release.

The optional `--request-sessions` group adds 13 checks for direct reads, lazy factories, nested stacks and cookie lookup. See the [session measurements](HTTP_FOUNDATION.md#request-and-stack-session-reads) for the comparison with pinned PHP and the previous extension. The session run recorded lower extension medians in 143 of 161 cases.

Use `--parameter-methods` for ten [additional reads](HTTP_FOUNDATION.md#native-parameter-methods) covering inherited bags, full maps, missing keys and explicit nulls.

The optional `--bag-reads` group covers 18 [parameter, server and input lookups](HTTP_FOUNDATION.md#parameter-and-input-bag-reads). The first run including these reads measured lower extension medians in 153 of 179 cases.

The optional `--header-lookups` group covers 22 [request and response header reads](HTTP_FOUNDATION.md#request-and-response-header-lookups). The first run including these reads measured lower extension medians in 175 of 201 cases.

The optional `--request-readers` group adds 20 [native request reader cases](HTTP_FOUNDATION.md#native-request-readers). These include inherited methods and the first access to several fields on a fresh request.

The optional `--request-methods` group covers 20 [method reads and predicates](HTTP_FOUNDATION.md#request-method-reads-and-predicates), including the first predicate after a reset, POST overrides and a sequence of checks on the same request. The first run including these reads measured lower extension medians in 195 of 221 cases.
Add `--request-override-list` for eleven [configuration cases](HTTP_FOUNDATION.md#override-list-measurements), including the default used at kernel boot, sparse lists and rejected writes.

The optional `--request-network` group covers 39 [network reads](HTTP_FOUNDATION.md#request-network-reads), including untrusted peers and fresh request caches with a warm IP decision cache. The first run including these reads measured lower extension medians in 237 of 260 cases.

The optional `--request-formats` group covers 36 [MIME and preference reads](HTTP_FOUNDATION.md#request-mime-and-preference-reads), including custom aliases, structured suffixes and Accept negotiation. The first run including these reads measured lower extension medians in 271 of 296 cases.

The optional `--request-body` group covers 25 [body reads](HTTP_FOUNDATION.md#request-body-reads), including JSON collections, streams, error chains and reading an integer from a new POST request. The first run including these reads measured lower extension medians in 293 of 321 cases.
The `--request-json` group adds 20 [scalar diagnostics](HTTP_FOUNDATION.md#json-scalar-diagnostics) and 48 string inputs with different sizes, encodings and escapes. Both groups run under `--all`.

The optional `--request-paths` group covers 28 [path and query reads](HTTP_FOUNDATION.md#request-path-and-query-reads), including cold request construction, cached paths, relative references, repeated fields and list parameters. The first run including these reads measured lower extension medians in 323 of 349 cases.

Combine `--request-negotiation` and `--cache-policies` for [entity tag parsing and conditional responses](HTTP_FOUNDATION.md#request-entity-tags). The [component report](PERFORMANCE.md#http-foundation) includes both groups.

The optional `--request-negotiation` group covers 28 [language and cache preference reads](HTTP_FOUNDATION.md#request-language-and-cache-preferences), including initial and cached values, script and region preferences, HTTPS policy, XMLHttpRequest and ETags. The first run including these reads measured lower extension medians in 350 of 377 cases.

The optional `--request-render` group covers 28 [request and header rendering cases](HTTP_FOUNDATION.md#request-and-header-rendering), including repeated fields, nested cookies, initial input, cached renders, locale activation and route formats. The first run including these reads measured lower extension medians in 374 of 405 cases.

Use `--request-format-dispatch` for eight [format dispatch cases](HTTP_FOUNDATION.md#native-request-format-methods) covering inherited methods, explicit defaults, route resets and first calls on new requests.

Use `--request-locales` for 11 [locale update cases](HTTP_FOUNDATION.md#native-request-locale-setters) covering inheritance, explicit values, alternating writes, cloning and construction. Combine it with `--request-render` to include the four existing locale cases.

Use `--stack-methods` for [inherited, aliased and sparse request stacks](HTTP_FOUNDATION.md#native-request-stack-methods). The first full run with these cases measured lower extension medians in 523 of 544 cases on macOS, including all 38 stack scenarios. The performance gate remains open.

Use `--response-assignment` for 16 [status reads and writes](HTTP_FOUNDATION.md#native-response-status-accessors) on plain, JSON, redirect, streamed and custom responses, including a mix of four response classes.

Use `--response-status` for [inherited predicates and redirect targets](HTTP_FOUNDATION.md#native-response-status-predicates). The first run including these predicates measured lower extension medians in 501 of 528 cases, including all 17 new cases.

The optional `--response-reads` group covers 32 [response cases](HTTP_FOUNDATION.md#response-reads-and-rendering), including status predicates, headers, cache lifetimes, session cookies, construction, JSON, preparation and rendering. The first run including these reads measured lower extension medians in 402 of 437 cases.

Use `--cache-policies` for 40 [response cache cases](HTTP_FOUNDATION.md#response-cache-policies-and-conditional-requests) covering reads, writes, validation, cookies and complete responses. The first run including these policies measured lower extension medians in 437 of 477 cases.

Use `--matcher-reads` for 24 [attribute matcher and expression cases](HTTP_FOUNDATION.md#attribute-matchers-and-expression-paths) covering alternating rules, overridden getters, PCRE behavior and percent decoding. The [paired reader](HTTP_FOUNDATION.md#missing-and-non-string-attributes) rejects missing and non-string values before copying either input. The first strict comparison with this optimization measured lower extension medians in 469 of 501 cases.

Use `--session-dispatch` for ten [first access, missing session and cookie cases](HTTP_FOUNDATION.md#deferred-sessions-and-request-stacks). The first run including these cases measured lower extension medians in 476 of 511 cases, including 7 of 10 new cases.

The optional `--request-stack-lifecycle` group adds eight operations, including empty removal, clone isolation, construction and a complete nested request cycle. It verifies object identity and the remaining stack contents. These cases participate in the same strict comparison.

The runner extracts the original HttpFoundation PHP files from the Git commit in `rust/baseline.json` into a temporary directory. It checks which classes are loaded, verifies the results and alternates fresh PHP and native processes with CLI OPcache. It reports the median time per operation and returns a failing status when any measured operation has no gain. Use `--report-only` for exploratory measurements. The complete reference commit must be available locally. Timings are separate from functional CI because runner load affects small measurements.

The extension ran all 15 changed header and targeted cache operations faster in every process pair in two separate runs. Reading three directives took 2,877.2 ns with PHP and 506.6 ns with the extension. Changing the age and reading it back took 3,869.5 ns with PHP and 1,467.6 ns with the extension. Combining three pairs had the smallest gain, from 188.3 to 175.9 ns.

In the earlier targeted cache run with `--targeted-cache --attribute-sizes`, 53 of 64 scenarios had lower medians. That includes the unchanged PHP constructor, a control with a difference below 0.1%. Excluding that control, 52 of 63 operations had lower medians. The extension led in 20 of the 30 standard cases and 17 of the 18 additional attribute cases. A separate run of the standard benchmark found 19 lower medians. Alternating paths changed direction and the one-rule virtual case led in only two of seven pairs despite a lower median. The strict comparison exits with status 1. HttpFoundation still falls short of the speed requirement.

[URL resolution](HTTP_FOUNDATION.md#url-resolution) documents the optimized paths and limits. Component completion requires evidence of a speedup. The 30 standard scenarios cover URL resolution, URI signing and matching on ordinary requests and subclasses. The second command adds 18 scenarios with distinct patterns and both ordinary and overridden attribute reads, from one to 64 rules. The third command adds 16 [targeted cache and header cases](HTTP_FOUNDATION.md#targeted-cache-measurements), including repeated and changing inputs. The fourth command adds 36 [request rate limiting cases](HTTP_FOUNDATION.md#request-rate-limiting) covering empty inputs, decisions from up to 64 limiters and PHP reset controls.

All 31 `consume()` and `peek()` cases, including empty input, had lower medians in two runs. The extension was faster in 405 of 434 process pairs. With 64 limiters, the median fell by 19.8% for ordinary results, 29.2% with an initial denial and 6.3% with overridden getters. These measurements cover the selection policy only.

With `--targeted-cache --attribute-sizes --request-limits`, 84 of 100 scenarios had lower medians. Excluding the unchanged constructor and five PHP `reset()` controls, 82 of 94 improved. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

The fifth command adds 12 [request stack comparisons](HTTP_FOUNDATION.md#request-stack-measurements). Current and parent reads took about 49–53 ns in a longer run, down from 346–350 ns with the previous extension.

The seven-round comparison with 10,000 operations per case found 91 lower medians across 112 scenarios and 7 across the 12 additional stack scenarios. Empty current reads changed direction in this shorter run at 49.9 ns with the extension and 48.0 ns with PHP. All four main request scenarios remained slower. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

The sixth command includes the lifecycle group. [Request stack construction and removal](HTTP_FOUNDATION.md#request-stack-construction-and-removal) can share a dense input array until the first write. Rust selects the last entry for removal and Zend separates shared arrays. The 13-round comparison measured 94.1 ns in PHP and 87.2 ns with the extension for a push and pop. A complete nested cycle took 270.8 ns in PHP and 241.5 ns with the extension. Empty removal remained slower.

The seven-round run at 10,000 iterations per case found lower medians for 102 of 120 scenarios, including 6 of 8 stack lifecycle cases and 9 of 12 stack reads. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.
