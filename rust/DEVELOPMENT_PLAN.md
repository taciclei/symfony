# Component-by-component development plan

## Goal and constraints

Replace the Symfony core with a Rust PHP extension while preserving the PHP API used by existing applications.
Keep Doctrine, Twig, their bundles and other external libraries in PHP.
Keep every existing Symfony test, fixture and suite configuration unchanged.
Complete and validate one component before starting the next component's replacement.

Write new Symfony behavior in Rust. Move existing C operations into Rust as their components are ported. Reuse existing PHP entry points, isolate calls to Zend and document the ownership and lifetime assumptions of unsafe code. The bridge still contains C implementations that need migration. See the [quality checks](README.md#rust-quality-gates).

The source and test reference is `taciclei/symfony`, branch `8.3`, commit `42c5c3beede03d0783a2d9d49161a53ca8957fcd`.
This supersedes the initial planning assumption of Symfony 7.4 LTS.
The first local validation platform is macOS ARM64 with PHP 8.5; Linux CLI and FPM are required before a production release.
Supporting another Symfony branch is a later compatibility project, not an implicit promise.

## First milestone: MVC with a native dependency injection container

Deliver a working application whose unchanged PHP controllers, Doctrine models and Twig templates run on the native Symfony request cycle and dependency injection container.
A pilot that still uses the PHP container is an intermediate check, not completion of this milestone.

| Area | Required result |
| --- | --- |
| Request cycle | Native EventDispatcher, HttpFoundation, Routing and HttpKernel pass their complete original suites and route requests to the expected controllers |
| Controllers | Existing controller services, argument resolvers, request attributes, subrequests, exceptions and responses keep their behavior |
| Model | Unmodified PHP Doctrine entities and repositories persist and load data, including relations, transactions and lazy objects |
| View | Unmodified PHP Twig renders templates, inheritance, includes, filters and escaped output through the existing integration |
| DI runtime | Native service lookup and construction preserve aliases, shared and non-shared services, factories, configurators, decorators, lazy services, locators and reset behavior |
| DI compilation | Native definition processing, autowiring, autoconfiguration, compiler-pass execution and cache generation work with PHP application and bundle extensions |
| Configuration and bundles | The required Config and FrameworkBundle integration works with unchanged DoctrineBundle and TwigBundle extensions |
| Installation | The native distribution requires `ext-symfony_rust` in Composer; the isolated PHP reference runtime remains available for compatibility comparisons |

Use a small CRUD application with a relational database as the acceptance target: list, show, create, update and delete an entity through controller services and Twig pages.
Exercise validation failures, missing records, method restrictions, redirects, escaped user content, transactions, cold cache generation, warm cache use and service reset across repeated requests.
SQLite is the initial reproducible database for the pilot; support for other database platforms must be validated explicitly.
Run the same application code and functional expectations with both backends and compare status codes, headers, rendered output and persisted state.
Check that disabling a required native path fails the native acceptance gate.

The milestone requires the component gates below, a passing application acceptance suite, Rust quality gates and Linux CLI/FPM lifecycle evidence.
Passing a CRUD demo alone does not complete a component port or establish compatibility with every existing Symfony application.
The replacement order remains EventDispatcher, HttpFoundation, Routing, HttpKernel, DI runtime, DI compilation with Config, then the required FrameworkBundle integration.
Doctrine, Twig, domain models, controllers and application-specific compiler passes remain PHP code.
No completion date is inferred from the initial estimates; re-estimate using the completed component gates and the first application results.

### Local installation and rollback

A FrameworkBundle application uses [standalone packages](README.md#frameworkbundle-applications). [FrameworkExtension](../src/Symfony/Bundle/FrameworkBundle/DependencyInjection/FrameworkExtension.php#L99) rejects `symfony/symfony` as an application dependency. Keep the monorepo name for the source checkout and the [low-level pilot](tools/test-native-install.py), which wires components directly. Its original rollback check kept 28 other locked packages identical. Porting a method or compiler pass leaves the component's PHP interfaces, exceptions, extension points and autoload entries in place.

The [bundle installation test](tools/test-bundle-install.py) uses the six component manifests that require the extension. On PHP 8.5.6 with Composer 2.9.8, 23 of the 46 locked packages came from the local export. Installing the native lock and loading its authoritative autoloader both failed as expected without the extension. A separate check rejected a missing native operation. Rolling back the six manifests to PHP left the other 40 locked packages unchanged. Controllers, entities and templates remained identical throughout.

[Extension lifecycle and rollback](README.md#extension-lifecycle-and-rollback) covers persistent OPcache file separation and request cache cleanup after late session writes. The [runtime check](tools/check-runtime.py) runs in the standard PHP-FPM job.

## Long-term compatibility gate: API Platform and Sylius

The target is to run unmodified applications built on Symfony, including API Platform and Sylius.
Only installation of the native Symfony distribution and its PHP extension may be required; controllers, entities, repositories, templates, bundle configuration and business code must not need native-specific changes.
Treat service identifiers, compiler passes, autoconfiguration, attributes, decoration, lazy objects, events, exceptions and public/protected extension points as compatibility contracts.

Pin representative upstream application releases and their dependency locks after verifying that they support the Symfony branch being ported.
Run their original tests unchanged against both backends, then add application scenarios for API serialization, validation, authentication, persistence and transactions, and for catalog, cart and checkout flows.
Do not mark a project compatible on the strength of the small MVC pilot alone.
Keep native component coverage, application compatibility and supported PHP/SAPI versions as separate recorded results.

Measure cold container compilation, warm requests, CPU time, resident memory, throughput and p50/p95 latency on identical workloads and data.
Use PHP OPcache and the usual production caches in the PHP reference, and keep database and external-service conditions equivalent.
Publish measured gains and regressions per scenario; Rust is the implementation choice, not evidence of a speedup.

### Symfony Demo check

[Symfony Demo 3.2.0](https://github.com/symfony/demo/tree/v3.2.0) ran on macOS arm64 and PHP 8.5.6 with 50 packages from this repository. Its application code was not changed.

- Its 54 tests passed with and without the extension.
- Both modes generated the same 698 production cache files.
- 60 requests returned the same status, headers and body in both modes: public pages, sign-in, administration, invalid forms and errors. Random tokens, identifiers and times were ignored.

The extension did not make this application noticeably faster. These are medians for one client and one PHP process, in ms. The PHP-FPM columns use OPcache without timestamp checks and without preloading:

| Page | FPM, PHP | FPM, extension | Server, PHP | Server, extension |
| --- | ---: | ---: | ---: | ---: |
| Post list | 6.81 | 6.82 | 2.32 | 2.23 |
| Post | 7.41 | 7.41 | 2.28 | 2.21 |
| RSS feed | 3.91 | 3.91 | 0.96 | 0.91 |
| Sign-in | 4.70 | 4.70 | 1.08 | 1.05 |
| Page not found | 3.93 | 3.93 | 0.73 | 0.71 |

The FPM client opened a connection for each request, and the server client kept one open. Cache warmup took 0.79 s with PHP and 0.78 s with the extension. In a profile of the post page, 88% of the samples were inside Twig rendering, which includes Markdown, HTML sanitizing and lazy Doctrine queries. The ported components have little time left to save there.

The application server gives most of the gain on such pages, because it keeps the kernel in memory. The extension helps more when an application spends its time in the ported code, such as [JSON payloads](SERIALIZER.md).

### API Platform and Sylius package checks

Local checks on PHP 8.5.6 used the [split packages](README.md#frameworkbundle-applications) at `8.3.x-dev`, six native manifests and the PHP reference at `42c5c3beed`. Composer used local path repositories with development versions allowed, stable releases preferred and scripts and plugins disabled. Applications locked to another Symfony minor or restricted to stable packages need a compatible distribution. The extension alone cannot change their locks.

| Consumer | PHP dependencies | Observed scope |
| --- | --- | --- |
| [API Platform Symfony 5.1.0](https://github.com/api-platform/symfony/blob/v5.1.0/composer.json) and its Doctrine ORM adapter | ORM 3.8.0 and Twig 3.32.1 | 72 packages. FrameworkBundle, ApiPlatformBundle, DoctrineBundle and TwigBundle loaded. |
| [Sylius 2.3.6](https://github.com/Sylius/Sylius/blob/v2.3.6/composer.json) with API Platform 5.1.0 | ORM 3.6.9 and Twig 3.32.1 | 175 packages. The same API probe and a separate controller using the Sylius product, variant, order and item models passed. |
| [Sylius Standard 2.3.1](https://github.com/Sylius/Sylius-Standard/blob/v2.3.1/composer.json) dependencies with Sylius 2.3.6 | ORM 3.6.9 | Composer resolved both production and development requirements. Installation recipes and application boot remain unverified. |

A follow-up [subrequest check](HTTP_FOUNDATION.md#subrequest-bag-replacement) used `Request::duplicate()` and `HttpKernelInterface::SUB_REQUEST` for the item, collection and missing product. All 24 subresponses matched between the two backends and dependency sets, with fresh and warm containers. The parent URI and query parameters stayed intact.

The storefront pilot keeps ORM 3.8.0. Sylius 2.3.6 excludes ORM versions from 3.7 onwards, so the Sylius check uses a separate lock. Each PHP and native pair kept identical package versions. Each backend and stack ran 12 SQLite API requests with a fresh container and 12 with a reused container, including three through `Request::createFromGlobals()` per run. The status codes and response bodies agreed across 96 requests for a product, a collection and a missing item. The Sylius controller separately returned matching totals of 1,250, 2,500 and 6,250 euro cents for quantities 1, 2 and 5. These local checks leave the full upstream suites, Sylius bundles, payment plugins and checkout open.

## Component performance requirement

Each native component must be faster than the pinned PHP implementation on representative workloads before its port is considered complete. An earlier functional gate alone does not meet this requirement. Measure the same application calls with a release extension, the same PHP version, dependencies, OPcache and fixtures. Verify the source classes, inputs and returned values. Alternate the order of the implementations across fresh processes and keep individual timings.

Measure new code during development. Investigate and optimize regressions immediately, then repeat both the compatibility checks and the timings. Record any unresolved case and keep the performance gate open. Do not mask a slower scenario with an aggregate score, move it out of the measured workload, disable the native implementation or change an existing test to claim a gain. The automated [HttpFoundation comparison](README.md#url-resolution-and-performance) covers 30 URL, signing and request matcher scenarios. Add `--attribute-sizes` to measure 18 more cases from one to 64 rules on both ordinary and overridden bags. Use `--targeted-cache`, `--request-limits` and `--request-stack` to add 16 header and cache operations, 36 rate limiter cases and 12 request stack reads. Add `--request-stack-lifecycle` for eight construction, removal, clone and subrequest scenarios. Add `--request-creation` for 28 initial bag, header, URL and factory scenarios. Add `--request-sessions` for 13 session reads, factory checks and previous-session probes. Add `--bag-reads` for 18 parameter, server and input lookups. Add `--header-lookups` for 22 request and response header reads. Add `--request-methods` for 20 method lookups, overrides and predicates. Add `--request-readers` for 20 cached, inherited and first reads. Add `--request-network` for 39 network reads with and without a configured proxy. Add `--request-formats` for 36 MIME, format and content negotiation cases. Add `--request-format-dispatch` for eight inherited, fresh and repeated format reads. Add `--request-body` for 25 string, stream, form and JSON cases. Add `--request-json` for 68 collection, scalar and string cases. Add `--request-paths` for 28 path, query and URL cases. Add `--request-negotiation` for 28 language, cache and conditional header cases. Add `--request-render` for 28 rendering, route format and locale cases. Add `--response-assignment` for 16 status reads and writes across response classes. Add `--response-reads` for 32 response, header, cache, JSON and cookie cases. Add `--cache-policies` for 40 cache, date, cookie and conditional response cases and `--cache-directives` for 16 raw and computed directive reads. Add `--matcher-reads` for 24 alternating attribute and expression cases. Add `--uri-canonical` for 14 signed URL scenarios. Keep each slower case visible in the strict result. Component acceptance also requires representative workloads for the rest of HttpFoundation and independent measurements for EventDispatcher.

Update [performance by component](PERFORMANCE.md) after each measured change. Refresh the affected suites with [the report tool](tools/report-performance.py) against the validated source commit. Add a suite for a new workload. Commit its paired timings and regenerated report together, including unchanged and slower cases. Each suite records its own revision, so updating one component preserves the provenance of other measurements.

### Comparing the storefront with Laravel Rust

Preserve the same PHP controllers, Doctrine entities and Twig templates on both Symfony installations. Track the [complete page](README.md#storefront-page-performance) separately from repeated requests inside one kernel. Use `--require-gain` for the local performance check. Track slower scenarios even when a compiler pass improves.

[Laravel Rust](https://laravel.com/rust) reports a comparison with Laravel PHP on Laravel Cloud. Its peak uses a ten-second error-free window during a twenty-minute ramp. It measures latency and memory at 50 requests per second and reports wake time across nine regions. A local FastCGI request provides no measurement of scale-to-zero recovery.

For a direct comparison, pin a Laravel Rust release and both Symfony revisions. Serve equivalent status codes, escaped HTML and records. Match SQL work, data, caching policy, CPU, memory limit, network, database placement and load generator. Publish versions, concurrency, errors, raw samples, p50, p95, peak throughput, resident memory and startup measurements. Keep a local process start separate from a cloud restore. Only claim a lead on workloads reproduced under the same conditions.

## Delivery rule for each slice

1. Read the original implementation and its original tests.
2. Record the behavior and PHP extension points that must remain valid.
3. Establish a successful PHP baseline with the complete component suite.
4. Add any missing boundary scenarios in `rust/tests/`; never rewrite upstream expectations.
5. Connect a small native replacement and demonstrate that a broken native implementation fails the relevant tests.
6. Implement the native behavior and rerun the complete unchanged component suite.
7. Check protected files, test identities, assertions, skipped tests, exceptions, references and object lifetimes.
8. Commit the validated slice and update its status before continuing within the same component.

The AI writes code, supporting tests and documentation using these observable contracts.
Architecture decisions and any proposed compatibility limitation receive explicit technical review.
Generated tests complement the original suite; they do not replace it or redefine the expected behavior.

## Stage 0: establish the reference and tooling

Estimated effort: 2 to 4 weeks for a complete extension foundation, recalibrated from actual results.

- Pin the source commit and dependency locks.
- Set up an isolated Rust extension build and a PHP test runtime.
- Add integrity checks for all original tests, fixtures and PHPUnit configurations.
- Run identical test identities in separate PHP and native processes.
- Validate callback exceptions, binary strings, references, iterators and request-local ownership.
- Establish Linux CI and then FPM request-lifecycle checks.

Exit: a native slice is called by the original suite and passes it without test changes; platform coverage is stated precisely.

## Stage 1: EventDispatcher

Estimated effort: 2 to 4 weeks after the extension foundation, subject to the additional APIs in this pinned branch.

| Slice | Work | Status |
| --- | --- | --- |
| ED-01 | Native dispatch selection, listener invocation, propagation stops and PHP callbacks | Implemented; optimized lookup and subclass/protected hooks pass the complete local comparison |
| ED-02 | Listener storage, registration, introspection and removals | Implemented; unchanged component and boundary suites pass locally |
| ED-03 | Stable priority sorting, lazy listeners, deferred removals and reentrant mutation | Implemented, including native optimized cache construction, first-call resolution and cache replacement; PHP closures retain reference captures, variadic argument collection and callable scope |
| ED-04 | Subscriber formats, attributes and constraint handling | Runtime formats, native reflection type inference and default-priority constraints implemented; attributes retain PHP metadata and compiler passes consume existing DI autoconfiguration |
| ED-05 | GenericEvent, immutable/scoped/compiled dispatchers and debug adapters | GenericEvent, specialized dispatchers and debug execution/tracking/reporting implemented; PHP engine glue, reflection metadata, protected hooks and exception lifecycle retained |
| ED-06 | Compiler passes against the existing PHP container, dependent suites and lifecycle validation | Three passes implemented; complete DI and HttpKernel suites compared locally, with the same 10 existing DI skips; CLI and private FPM lifecycle checks pass with normal and authoritative Composer autoload; both Linux workflows passed all these gates on `32f943b15a` |

Preserve subclass overrides and protected extension points.
Do not store PHP objects in opaque Rust containers unless the Zend garbage collector can see every relevant reference.
Retain object identity, PHP callable comparison and WeakMap behavior where the original implementation relies on them.

Exit: the intended component internals are native, all original component tests pass, integration suites pass, and remaining PHP code is documented as compatibility glue or a clearly identified dependency.
At `93bc03f31a` all [15 Rust workflow jobs](https://github.com/taciclei/symfony/actions/runs/50485225863) passed. The [Linux comparison](https://github.com/taciclei/symfony/actions/runs/50485225863/job/155776004849) measured lower native medians on all 23 EventDispatcher and 731 HttpFoundation workloads. The macOS run recorded 23 gains out of 23 for EventDispatcher and four out of four on the [JSON controller workloads](tools/benchmark-json-controller.py) with PHP routing, kernel and DI.

The first macOS HttpFoundation run recorded 730 gains in five rounds of 3,000 operations. The difference on `virtual expression` was 0.25 ns in favor of PHP. The full repeat recorded 731 gains in seven rounds of 3,600 operations and the separate 17-round repeat of the original 30 cases recorded 30 gains at 24,000 operations. All comparisons retain individual timings and include the slower samples.

The [dispatcher clone tests](tests/DispatcherCloneDuringDispatchTest.php) cover cold and warm dispatch. The scoped selector reads snapshots and releases the optimization step's property references before the listener runs. Subclass listeners run in PHP scope so invalid callables keep PHP's error type and message.

[Compiled listener caches](EVENT_DISPATCHER.md#compiled-listeners) now release property references before user callbacks. Rust prepares a direct closure for a complete singleton. The [public measurements](PERFORMANCE.md#dispatcher-calls) include one and four listeners, empty lists, active stoppable events and stopped events.

## Stage 2: HttpFoundation

Estimated effort: 3 to 5 weeks.
Dependency: EventDispatcher complete.

ParameterBag and InputBag lookup, conversion policy and filtering now run in Rust at the documented PHP engine boundary.
InputBag validation, incremental writes and replacement sequencing also run natively, with typed property operations retained at the engine boundary.
The compatible locked PHPUnit runtime and private Redis cluster allow complete unchanged PHP/native suite comparisons.
[HTTP_FOUNDATION.md](HTTP_FOUNDATION.md) records the exact optional skip inventory, retained engine operations and ordered slices.
HeaderBag and ResponseHeaderBag policy and traversal now run in Rust at the documented property, date and string-conversion boundaries.
[Native HeaderBag construction](HTTP_FOUNDATION.md#native-headerbag-construction) now handles eligible fresh bags. The adapter preserves virtual setters and the visibility of fields during cache parsing.
Cookie and HeaderUtils policy are implemented in their slices below.
ServerBag extraction/authentication policy and FileBag normalization/conversion now run in Rust with scoped PHP/Zend operations and UploadedFile as explicit boundaries.
Request initialization order, duplication replacement/format policy and factory selection now run in Rust, retaining Zend clone handlers, property operations, PHP finally guards and static return checks.
Request URI validation order, server precedence, method/body selection and query reconstruction now run in Rust, retaining Zend URL/query codecs, scoped server operations and the shared private host validator.
[Construction from globals](HTTP_FOUNDATION.md#request-construction-from-globals) now reads ordinary methods directly in Rust. Inherited setters, factory cleanup and the single PHP body parser call site are covered by the request and upload probes.

Strict createFromGlobals method selection, getContent stream/cache policy, getPayload form precedence and toArray decoded-array validation now run in Rust, retaining SAPI, stream and JSON engine operations and scoped PHP exception cleanup.
Global publication order, header traversal, request-order filtering, method override/cache policy, method predicates and query normalization selection/sorting now run in Rust, preserving PHP references, scalar conversion, codecs and scoped cleanup.
[Proxy configuration](HTTP_FOUNDATION.md#proxy-configuration-cost) publishes the list and mask in PHP so destructors see the original caller. Rust handles forwarded-header reconciliation, client address filtering, HTTPS, port and host selection, host validation and trusted host compilation.
URI/path preparation, prefix selection, relative-path guards and URI/query/userinfo assembly now run in Rust, retaining PHP cache operations, platform codecs, scoped hooks and PCRE limits/diagnostics.
Format registration/resolution, preferred formats, locale normalization/combinations, language selection and HTTP preference policy now run in Rust, retaining AcceptHeader parsing, PCRE, PHP caches and mapping/unpacking semantics.
[Valueless Forwarded parameters](tests/ForwardedFlagTest.php) keep their original boolean value through validation. The Rust parser uses PHP's string conversion only when examining address and port syntax. The same tests cover mixed lists, cache hits and the all-invalid fallback.
[Request entity tags](HTTP_FOUNDATION.md#request-entity-tags) share a Rust parser with conditional responses. PHP preserves custom header reads and PCRE diagnostics.
Request session selection, locale activation and text rendering now run in Rust, preserving lazy factory lifetime, virtual setter checks, live references, direct iterator traversal and scoped exception cleanup.
Request policy slices are implemented at the PHP/Zend boundaries inventoried in HTTP_FOUNDATION.md. Response construction, status policy, preparation and rendering now run in Rust at their documented boundaries. Response cache/conditional policy, freshness selection, TTL arithmetic and Vary traversal are now implemented as well. Response transport and output-buffer policy now run in Rust with real wire checks, isolated informational-response probes and normal/authoritative CLI/FPM validation. PHP retains the SAPI operations and direct echo. JsonResponse validation/update policy and RedirectResponse initialization, cache selection and HTML framing now use Rust, preserving PHP codecs and typed conversion lifetimes. StreamedResponse send guards/chunk traversal and StreamedJsonResponse placeholder/iteration/framing policy now use Rust, retaining scoped state/callables, Zend iteration and JSON/array-walk engine operations. Incremental delivery is checked with a real FPM client acknowledgment before the generator continues. EventStreamResponse now delegates header defaults, callback selection, retry tracking and abort-aware event/part traversal to Rust; ServerEvent delegates head framing and data policy while preserving its actual PHP Generator and codecs. CLI abort probes and acknowledged FPM delivery cover this SSE slice. BinaryFileResponse initialization, filename fallback, range/sendfile preparation, chunked sending and final deletion now use Rust, with PHP filesystem/codecs, scoped hooks and cleanup retained. Boundary checks preserve overflow/min-max behavior, partial writes and failure/deletion order; CLI and FPM checks cover exact output and repeated-worker recovery. Cookie parsing, validation, expiration selection, initialization and wire framing now use Rust, preserving direct PHP cloning/properties, date and URL codecs, clock mocks, DST and overflow behavior. HeaderUtils grouping, combination, rendering, disposition and query reconstruction now use Rust, with an explicit grouping stack and retained PHP codecs, conversion, warning suppression and input limits. AcceptHeaderItem constructor traversal, factory sequence, quality policy and rendering now use Rust, preserving scoped PHP coercion, float formatting and temporary cleanup. AcceptHeader construction/filtering, canonicalization, matching, specificity and sort/cache policy now use Rust, preserving Zend sorting, comparisons, live references and scoped cleanup. File construction guards, byte names/target paths, directory checks, content failure policy, transfer sequencing and MIME guards now use Rust, preserving SPL, filesystem/stream operations, optional Mime providers and scoped handler cleanup. Real multipart FPM uploads validate the existing UploadedFile API over these native File operations. UploadedFile initialization, validity, transfer/error selection, messages and size parsing/scaling now use Rust. Its Size enum preserves integer-to-float promotion with checked arithmetic; PHP retains numeric codecs, mixed-type min, upload registration and scoped cleanup. Real FPM form-size failures, empty fields and rejected local files validate the upload boundary. IpUtils family dispatch, CIDR matching, private/embedded address policy, anonymization and LRU policy now use Rust, retaining PHP IP codecs, typed self calls, original ranges and scoped cache state. Boundary, CLI and repeated-worker FPM checks preserve mapped-proxy trust, exact mask spelling, warnings, references and destructor/exception lifetime. RequestStack construction traversal, count-based selection, empty guards and session capture now use Rust, preserving virtual push, live references, scoped property reads, namespace array_pop and format reset. Real HttpKernel/FPM checks cover nested controllers, exception cleanup, lazy sessions and streamed callbacks that reenter and release the stack after handle returns. AttributeBag isolation/debug selection, lookup/write/traversal policy, cache management and implicit-change reporting now use Rust. PHP retains reference binding, scoped assignments, the external DeepClone codec and serialization/deprecation hooks. Boundary and CLI checks preserve null cache hits, clone publication, live/snapshot reads, partial writes and destructor cleanup. Real file-backed FPM sessions validate persisted isolated/shared values, reports during save, failures, removal, clear and strict-mode identifier rotation. FlashBag and AutoExpireFlashBag presence, lookup, consumption, clearing and expiration policy now use Rust. PHP retains scoped state, reference binding, virtual hooks, direct writes and engine diagnostics. Boundary/CLI checks preserve truthiness, separate property reads, guard differences, partial publication and temporary cleanup; repeated FPM sessions compare immediate/delayed display, unread-message expiration, consumption, virtual failure and recovery. SessionBagProxy reporter selection, usage guards, bag selection, empty checks and initialization sequencing now use Rust, retaining PHP callable scope, typed increments and reference binding. Boundary and CLI checks preserve reentrant reconstruction, negative/null counters, exact engine errors and partial writes. Repeated FPM sessions compare shared counts, nested/throwing reporters, proxy-data removal, reference rebinding and persistence. Session construction sequencing, usage guards, by-reference empty traversal, invalidation, save policy, strict identifier comparison and bag selection now use Rust. PHP retains scoped state, typed reference operations, callable/object construction and direct forwarding. Boundary and isolated CLI checks preserve namespace hooks, magic properties, exact errors, partial publication and exception lifetimes. Repeated FPM requests validate lazy start, shared counts, nested/throwing reporters, identifier rotation on invalidation, clearing and recovery. MetadataBag creation guards, clock fallback, checked elapsed-time arithmetic, threshold decisions, publication order and lifetime selection now use Rust. PHP retains the external clock interface, scoped access, reference binding and chained typed assignment. Boundary/CLI checks preserve numeric conversions, warning callbacks, partial writes and temporary lifetimes; repeated FPM requests validate persisted timestamps, threshold boundaries, backward clocks, lifetime changes, identifier regeneration and clock failure recovery. SessionUtils header traversal, byte matching, last-cookie selection and ordered removal/reissue now use Rust. PHP retains URL encoding, namespace hooks, SAPI calls, scoped iteration and return coercion. Boundary/CLI checks preserve call-site caches, raw bytes, strict comparisons, repeated conversions and exception/destructor lifetimes; repeated FPM requests compare actual cookie headers and request-local cache reset. NativeSessionStorage start/regenerate guards and sequencing now use Rust. Boundary/CLI checks preserve strict status checks, cookie truthiness, PCRE state, virtual restart order, metadata replacement, errors and temporary lifetimes. Repeated FPM requests compare real cookie headers, session files, data retention, requested destruction and recovery. NativeSessionStorage bag registration/lookup, clearing, loading, empty pruning and save/restoration sequencing now use Rust. PHP retains reference binding, typed writes, namespace hooks, diagnostics and the session engine. Boundary and isolated CLI checks preserve snapshot/reference traversal, partial writes, strict key types, virtual calls and exception/destructor lifetimes. Repeated FPM requests validate lazy/external attachment, persisted data, empty pruning, write failure, shared references, clearing and recovery. NativeSessionStorage constructor defaults, shutdown sequencing, option filtering and handler selection/registration now use Rust. PHP retains session availability, namespace hooks, scoped property/reference operations, object construction and direct forwarding. Repeated FPM requests validate cookie settings, repeated construction, active-session guards, handler publication, failed registration and recovery. Escaped references from INI callbacks survive cleanup and exceptions; private temporary groups avoid extending lifetimes through native exception arguments. AbstractProxy activity/mutation guards and SessionHandlerProxy wrapper publication, save-handler classification, identifier generation, validation and timestamp fallback now use Rust. PHP retains direct forwarding, scoped type checks, namespace calls and return coercion. Boundary/CLI checks preserve logical conversion versus typed returns, fresh handler reads, escaped references and destructor lifetimes. Repeated FPM requests compare lazy updates, fallback writes, regeneration, active guards and recovery after a handler error. MockArraySessionStorage lifecycle, bag traversal and initialization now use Rust. MockFileSessionStorage directory/ID policy, loading, pruning, persistence selection and path framing now use Rust. PhpBridgeSessionStorage initialization, start and clear, plus conditional cookie policy in native/bridge factories, also use Rust. PHP retains scoped reference/property operations, codecs, filesystem/session calls and direct construction/forwarding. Boundary/CLI checks preserve partial publication, namespace hooks, iterator behavior, aliases and destructor lifetimes; FPM checks compare real mock files, unchanged session globals, external PHP sessions, secure cookies and failure recovery. AbstractSessionHandler prefetch, read/write, empty-data, cookie and ID policy now use Rust. StrictSessionHandler construction/deletion/clear guards, MigratingSessionHandler wrapping and ordered dual operations, MarshallingSessionHandler codec/failure selection and IdentityMarshaller string traversal also use Rust. PHP retains codecs, exception catch/throw, scoped references/properties, direct forwarding and constant/no-op handlers. CLI checks preserve deferred exception identity, magic property access, escaped typed references and destruction; FPM compares prefetch, lazy writes, real files/cookies, partial dual-write failure, regeneration, clearing and recovery. NativeFileSessionHandler directory/INI policy and session-file traversal now use Rust. SessionHandlerFactory connection/DSN selection, query union, optional dependency guards and cache option filtering also use Rust. PHP retains filesystem/session operations, SPL iteration, codecs, scoped references and external Cache/Doctrine APIs. Boundary/CLI checks preserve raw bytes, per-call-site namespace caches, option precedence, escaped aliases and exception lifetimes; FPM compares actual file and SQLite persistence, regeneration, deletion, directory failures and recovery. RedisSessionHandler option, read/write, TTL, strict unlink/fallback, scan traversal and reset policy now use Rust. PHP retains external clients, codecs, casts, referenced cursors, destructuring and scoped cleanup. Boundary/CLI checks cover all client families, late namespace functions, reentrant deletion and exception lifetimes; real Redis/FPM requests compare persistence, TTL refresh, fallback deletion, regeneration, write failure, recovery and clearing. MemcachedSessionHandler option selection, read/delete status policy, empty timestamp guards and checked TTL arithmetic now use Rust. PHP retains the external client, scoped assignments, mixed operators, namespace hooks and direct forwarding. The original Memcached suite runs locally with the real extension; repeated FPM sessions compare persistence, relative/absolute expiration, refresh, regeneration, write failure, recovery, empty sessions and cookie headers. PdoSessionHandler constructor selection, option traversal, URL alias/framing policy and lazy connection/open guards now use Rust. PDO construction and attributes, codecs, mixed values, ArrayAccess and scoped reference/property operations remain PHP boundaries. Real SQLite/FPM sessions validate URL/save-path/injected connections, identity reuse, errors, recovery, persistence, regeneration and cookies. PDO transaction guards, driver-specific begin/commit/rollback sequencing, unlock traversal, deferred collection and lazy disconnection now also use Rust. PHP retains actual PDO operations, scoped properties, namespace callbacks, the original PDOException catch boundary and cleanup. SQLite/FPM checks cover successful commits, actual rollback after commit/read failures, deferred collection, deletion and recovery. PDO schema guards, column/type policy and CREATE TABLE/INDEX byte framing now also use Rust. Doctrine editors and legacy mutations remain PHP calls, with separate native type mappings for Doctrine and direct SQL. Real SQLite/FPM checks exercise both Doctrine paths and direct PDO creation, existing/different schemas, partial index failure and recovery. PDO locking SELECT construction, advisory acquisition plans and signed integer key conversion now also use Rust. PHP retains actual PDO calls, namespace hooks, short-key diagnostics and scoped state cleanup. Real SQLite/FPM checks exercise competing connections, unlocked reads, expired/missing rows and recovery. PDO INSERT/UPDATE/MERGE SQL framing, driver/version selection, stream sequencing and ordered parameter binding now also use Rust. PHP retains actual PDO and stream calls, version comparison, scoped references and expiry expressions. Real SQLite/FPM checks execute retained statements after handler destruction and compare persisted binary values, expiry, duplicate/missing errors and recovery. PDO read/write loops, TTL selection, expiry/resource decisions and SQLSTATE collision retries now also use Rust. PHP retains PDO/stream operations, casts, namespace hooks, scoped references and the original exception catch boundaries. Real SQLite/FPM checks compare binary persistence, expiration, TTL/SQL errors, rollback state and recovery. PDO deletion, timestamp guards/binding, checked standard-clock expiry and DELETE/UPDATE/clear/deferred-GC SQL framing now also use Rust. PHP retains the original catch scopes, virtual destroy/connection calls, codecs and custom-clock expressions that can return references. Real SQLite/FPM checks cover lazy timestamps, expired empty sessions, deletion, clearing, collection, cookie headers and recovery. MongoDB handler option/default policy, TTL/clock arithmetic, document plans, operation sequences and first-document traversal now use Rust. PHP retains Zend array/reference normalization, scoped coercion and external BSON/driver operations. Real MongoDB/FPM requests cover persistence, expiry, cookies, lazy sessions, errors and recovery. ChainRequestMatcher and method/scheme, port, header/query and IP runtime matching now use Rust, retaining reference-returning virtual calls and engine coercion boundaries. Method, scheme, header, query and IP list construction now uses Rust for case conversion, chunk assembly and the GET/HEAD decision. PHP retains PCRE, typed conversions, namespace overrides and scoped property access. Rust now frames host, path and attribute patterns, checks attributes in order and assembles the expression context. PHP retains PCRE, URL decoding, the ExpressionLanguage call and direct JSON validation. UriSigner secret validation, signing order, canonical URL assembly, version framing, request normalization and verification status selection now run in Rust. Rust computes HMAC-SHA256 and URL-safe Base64 when the four signing codecs resolve to their PHP builtins. PHP retains the query and date codecs, comparison, namespace overrides and the public exception mapping. UrlHelper resolves request URLs, relative paths and request contexts through the extension. Ordinary request authorities share a validated native path. The [URL measurements](HTTP_FOUNDATION.md#url-measurements), URI signer and request matcher measurements compare with the pinned PHP implementation. URL resolution now borrows request URI slices, resolves virtual getters on the live receiver and reads initialized context fields through Zend metadata. Bounded pattern reuse, prepared attribute rules and guarded DNS normalization are implemented. Rust checks rule identity and reads ordinary attribute bags in one call. It preserves ordered virtual reads, reuses compiled attribute patterns on supported PHP 8.5 builds and creates a fresh expression context from a shared reader and field names. Short rule lists and overridden expression inputs still need optimization. The [matcher results](HTTP_FOUNDATION.md#matcher-measurements) include ordinary and overridden getters. The performance requirement is still open for HttpFoundation, including URL resolution, request stack access and matching. Recheck small signing differences across runs. Rust compares ordinary request rate limits. PHP retains limiter callbacks, virtual getters and reset aggregation. The MongoDB test environment now requires the real PHP driver and a private or explicitly supplied test server, with readiness and cleanup guards. All 14 original MongoDB cases run locally without changing the existing tests or skip ledger.

[Accept lists](HTTP_FOUNDATION.md#accept-lists) use Rust for duplicate replacement, stable quality order and common quoted parameters. The [JIT probe](integration/accept-list.php) checks direct parsing and cached values with and without preload. The [function binding check](HTTP_FOUNDATION.md#accept-function-bindings) covers late declarations and transitions back to PHP.

The [parameter bag constructor](HTTP_FOUNDATION.md#parameter-bag-construction) shares arrays in Rust on fresh ParameterBag, InputBag and ServerBag instances. Zend retains assignment semantics for lazy objects, hooks and references.

- Port parameter bags and header collections while preserving PHP array keys, null handling and byte strings.
- Port request construction, URL handling, HTTP methods, bodies and upload metadata.
- Port responses, cookies, redirects, file responses and streamed responses.
- Preserve PHP session handler integration and mutable Request/Response objects.
- Test trusted hosts/proxies, malformed input, repeated headers and encoding boundaries.

[Targeted cache control](HTTP_FOUNDATION.md#targeted-cache-control) now uses Rust for simple directive parsing, combination, mutation and rendering. Rust also validates [cache target names](HTTP_FOUNDATION.md#cache-target-names) after PHP resolves the first regular expression call. PHP keeps virtual bag operations and reports invalid targets. The 18 additional tests pass with 615 assertions per backend, covering all 256 byte values in both names and values, quoted delimiters, function overrides and custom PCRE limits.

The extension ran all 15 changed header and targeted cache operations faster in every process pair in two separate runs. Reading three directives took 2,877.2 ns with PHP and 506.6 ns with the extension. Changing the age and reading it back took 3,869.5 ns with PHP and 1,467.6 ns with the extension. Combining three pairs had the smallest gain, from 188.3 to 175.9 ns.

In the earlier targeted cache run with `--targeted-cache --attribute-sizes`, 53 of 64 scenarios had lower medians. That includes the unchanged PHP constructor, a control with a difference below 0.1%. Excluding that control, 52 of 63 operations had lower medians. The extension led in 20 of the 30 standard cases and 17 of the 18 additional attribute cases. A separate run of the standard benchmark found 19 lower medians. Alternating paths changed direction and the one-rule virtual case led in only two of seven pairs despite a lower median. The strict comparison exits with status 1. HttpFoundation still falls short of the speed requirement.

The [request rate limiter](HTTP_FOUNDATION.md#request-rate-limiting) passes 18 additional cases with 56 assertions per backend, including lazy objects and callback mutations. All 31 `consume()` and `peek()` cases, including empty input, had lower medians in two runs. The extension was faster in 405 of 434 process pairs. With 64 limiters, the median fell by 19.8% for ordinary results, 29.2% with an initial denial and 6.3% with overridden getters. These measurements cover the selection policy only.

[Request limiter reset](HTTP_FOUNDATION.md#request-limiter-reset) traverses the returned array in Rust and invokes the original PHP callbacks. Ten additional tests with 35 assertions cover overrides, references, sparse arrays, exceptions, reentry and suspension.

With `--targeted-cache --attribute-sizes --request-limits`, 84 of 100 scenarios had lower medians. Excluding the unchanged constructor and five PHP `reset()` controls, 82 of 94 improved. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

[Request stack reads](HTTP_FOUNDATION.md#request-stack-reads) now use direct Rust selection for ordinary stacks. The current and parent medians dropped from 346–350 ns to 49–53 ns. They led the pinned PHP source at every measured depth in the long comparison. Main reads improved over the previous extension and remain slower than PHP. All 2,425 HttpFoundation tests matched across both backends with 14 optional skips on macOS ARM64.

The seven-round comparison with 10,000 operations per case found 91 lower medians across 112 scenarios and 7 across the 12 additional stack scenarios. Empty current reads changed direction in this shorter run at 49.9 ns with the extension and 48.0 ns with PHP. All four main request scenarios remained slower. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

[Request stack construction and removal](HTTP_FOUNDATION.md#request-stack-construction-and-removal) can share a dense input array until the first write. Rust selects the last entry for removal and Zend separates shared arrays. The 13-round comparison measured 94.1 ns in PHP and 87.2 ns with the extension for a push and pop. A complete nested cycle took 270.8 ns in PHP and 241.5 ns with the extension. Empty removal remained slower.
[Preloaded stack reads and removal](HTTP_FOUNDATION.md#preloaded-request-stack-reads-and-removal) use the same Rust logic as the native trait. An inherited main request read took 46.5 ns, compared with 355.1 ns in the previous extension and 51.8 ns in pinned PHP over 11 rounds.
[Format registration and reset](HTTP_FOUNDATION.md#format-registration-and-reset) restore the original public method order of `RequestStack`. Registering a string and clearing the registry took 170.3 ns, compared with 613.7 ns in the previous extension and 197.1 ns in pinned PHP over 13 rounds.

The seven-round run at 10,000 iterations per case found lower medians for 102 of 120 scenarios, including 6 of 8 stack lifecycle cases and 9 of 12 stack reads. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

[URL classification and path assembly](HTTP_FOUNDATION.md#url-guards-and-virtual-methods) now run in Rust for ordinary calls. PHP retains namespace overrides and virtual calls. The root path changed from 1679.0 ns to 530.1 ns and the sibling path from 1940.8 ns to 963.1 ns across 13 rounds. The strict comparison recorded lower medians for 103 of 120 scenarios. The performance requirement remains open.
[URL planning calls](HTTP_FOUNDATION.md#url-planning-calls) now pass a helper and path to Rust. The relative path no longer repeats the prefix test after function binding. PHP preserves application-defined stack and request methods. All ten focused cases beat pinned PHP in each of 11 rounds. The full comparison reached 640 of 647 lower medians, leaving the performance requirement open.
[Request-local URL bindings](HTTP_FOUNDATION.md#request-local-url-bindings) isolate the absolute and relative methods while sharing resolved functions across helpers in the same request. Returning an external network path unchanged took 59.7 ns, compared with 64.2 ns in the previous extension and 63.0 ns in pinned PHP over 11 rounds.
The [URL and exception probes](HTTP_FOUNDATION.md#url-arguments-and-exception-traces) exercise both URL helpers with JIT, OPcache preload, recursive callbacks and argument redaction.

[Streamed JSON rows](HTTP_FOUNDATION.md#streamed-json-rows) use Rust to select direct encoding or ordered object expansion while PHP retains the encoder and output buffers. The [public comparison](PERFORMANCE.md#foundation-calls) checks eight row shapes with and without the extension. [Iterator and callback measurements](HTTP_FOUNDATION.md#iterator-and-callback-measurements) show lower medians for all eight shapes against the previous extension. Numbers, strings and rows containing objects remain slower than pinned PHP.
[Cached IPv4 checks](HTTP_FOUNDATION.md#cached-ipv4-range-checks) replay complete hits in the PHP cache with one Rust call. The [public comparison](PERFORMANCE.md#foundation-calls) includes matching and nonmatching subnets plus a request with private proxy ranges.
[Started session attribute reads](HTTP_FOUNDATION.md#reading-attributes-in-a-started-session) use a direct Rust registry lookup for the two standard storage implementations. [Property positions](HTTP_FOUNDATION.md#reusing-session-property-positions) are resolved per request while the registered bag and counter are read on every access. The [public calls](PERFORMANCE.md#foundation-calls) measure retrieval from an existing session separately from Request::getSession().
[The HttpFoundation runner](tools/test-http-foundation.py) now includes twelve more existing regression suites, including warm session reads and streamed JSON rows. The expanded comparison matched 5,523 tests, 25,442 assertions and 14 expected skips across 169 suites per backend. The added 141 cases also ran in the full boundary suite.
[Session callbacks](HTTP_FOUNDATION.md#session-callbacks-and-exception-lifetimes) preserve repeated magic reads and release temporary receivers on exceptions. The new extension also accepts the preceding bag callback table. The focused PHPStan comparison reproduced 33 additional diagnostics on `3306526309` and found none on the updated adapters. The latest strict comparison found lower medians for 105 of 120 scenarios. Session lookups, cookies and request construction require additional performance work.

[Initial request headers](HTTP_FOUNDATION.md#initial-request-headers) now use direct Rust extraction and normalization for ordinary bags. Observable conversions, side effects and overrides retain their ordered calls. The strict comparison measured lower medians in 11 of 18 new scenarios and 119 of 138 overall. The next change covers bag publication and URI assembly.

[HeaderBag constructor arguments](HTTP_FOUNDATION.md#headerbag-constructor-arguments) pass directly from Zend to Rust in a regular frame that protects sensitive arguments. CI checks the resulting header maps before and after preload under the tracing JIT.

[Request preparation and bag publication](HTTP_FOUNDATION.md#request-preparation-and-bag-publication) now build common server maps in Rust and invoke real Zend constructors and set hooks on fresh requests. The strict comparison measured lower medians in 17 of 18 construction and header scenarios and 120 of 138 overall. More complex URL forms and the remaining slower scenarios keep the performance gate open.

[Request URLs and query replacement](HTTP_FOUNDATION.md#request-urls-and-query-replacement) cover explicit ports, IPv4, bracketed IPv6, network paths, fragments and parameter merging. The strict comparison retained the previous 138 cases and recorded lower extension medians in 10 of 10 additional cases and 132 of 148 overall. The component performance gate remains open.

[Expression matcher contexts](HTTP_FOUNDATION.md#expression-matcher-context-construction) now use Rust to select safe direct reads and Zend to fill a fresh six-field array. The ordered PHP reader handles reference returns and namespace overrides. The strict run measured lower extension medians in 134 of 148 cases. Overridden expression getters remained slower than pinned PHP in that run. The [updated matcher measurements](HTTP_FOUNDATION.md#expression-reader-selection-and-path-reuse) track the native reader decisions and bounded path reuse.

[Request and stack session reads](HTTP_FOUNDATION.md#request-and-stack-session-reads) select ready sessions in Rust and preserve callbacks for factories, hooks and overrides. The first run with 13 session scenarios measured lower extension medians in 143 of 161 cases.

[Parameter and input bag reads](HTTP_FOUNDATION.md#parameter-and-input-bag-reads) use Rust for value selection on initialized maps. The 18 new workloads include server parameters, references, missing values, scalar inputs and nested arrays. The first comparison including these reads measured lower extension medians in 153 of 179 cases.

[Header lookups](HTTP_FOUNDATION.md#request-and-response-header-lookups) select fields and compare list values in Rust while preserving cookie serialization and virtual access. The first comparison including these reads measured lower extension medians in 175 of 201 cases, including all 22 new cases.

[Request methods](HTTP_FOUNDATION.md#request-method-reads-and-predicates) resolve real and intended methods and classify them in Rust. Reentrant header access, virtual getters and failed overrides retain Symfony's observable cache writes. The first comparison including these reads measured lower extension medians in 195 of 221 cases, including all 20 new cases.
[HTTP method override configuration](HTTP_FOUNDATION.md#http-method-override-configuration) now validates ordinary lists in Rust during bundle boot. All eleven [configuration cases](HTTP_FOUNDATION.md#override-list-measurements) improved against both pinned PHP and the prior extension.

[Request network reads](HTTP_FOUNDATION.md#request-network-reads) use live server and header fields in Rust. Proxy reads can reuse recent IP decisions across [multiple rules and forwarded IPv4 addresses](HTTP_FOUNDATION.md#multiple-proxy-rules-and-forwarded-addresses) when every lookup preserves eviction order. In 18 paired rounds, creating a request and reading the client through private proxies took 67.12% less time than pinned PHP and 77.17% less than the previous extension. Complex input retains the existing PHP callbacks and error order. The first comparison including these reads measured lower extension medians in 237 of 260 cases, including all 39 new cases.

[MIME and preference reads](HTTP_FOUNDATION.md#request-mime-and-preference-reads) scan the live PHP registry in Rust and sort simple Accept lists by quality. Dynamic registry updates, hooked bags, invalid rows and complex headers keep Symfony's PHP behavior. The first comparison including these reads measured lower extension medians in 271 of 296 cases, including all 36 new cases.

[Body reads](HTTP_FOUNDATION.md#request-body-reads) select strings, streams and form data in Rust. Compact JSON lists and ordinary integer fields have direct readers. PHP retains observable hooks, complex values and error handling. The first run including these reads measured lower extension medians in 293 of 321 cases, including all 25 additional cases.

[JSON scalar diagnostics](HTTP_FOUNDATION.md#json-scalar-diagnostics) classify common scalar tokens in Rust. Each reader preserves its own first use of the decoder and type function. The 34 new cases cover numeric limits, exception chaining, form precedence, escaped keys and UTF-8 boundaries. The same Rust string reader handles keys and values in compact collections.
[JSON request integers](HTTP_FOUNDATION.md#json-request-integers) now use block scans for wide tokens and a single pass for small integers in compact collections. Detector limits, fallback behavior and decoder errors are covered by additional cases.

[Path and query reads](HTTP_FOUNDATION.md#request-path-and-query-reads) use Rust for origin-form paths, common script prefixes, relative references and bounded query normalization. The first run including these reads measured lower extension medians in 323 of 349 cases, including 26 of 28 additional cases.

[Language and cache preferences](HTTP_FOUNDATION.md#request-language-and-cache-preferences) use Rust for locale selection, simple safe-content preferences and cache directives. The first run including these reads measured lower extension medians in 350 of 377 cases, including all 28 additional cases.

[Request and header rendering](HTTP_FOUNDATION.md#request-and-header-rendering) uses Rust for header ordering and alignment, cookie encoding and cached requests. Direct readers also handle route formats and locale precedence. The first run including these reads measured lower extension medians in 374 of 405 cases, including 26 of 28 additional cases.

[Response reads and rendering](HTTP_FOUNDATION.md#response-reads-and-rendering) cover status changes, initial headers, cache directives, session cookies, JSON content types, preparation and rendering. The first run including these reads measured lower extension medians in 402 of 437 cases, including 25 of 32 additional cases.

[Response cache policies and conditional requests](HTTP_FOUNDATION.md#response-cache-policies-and-conditional-requests) cover freshness, directive updates, HTTP dates, Vary, validators and 304 responses. The first run including these policies measured lower extension medians in 437 of 477 cases, including 37 of 40 additional cases.

[Path request matching](HTTP_FOUNDATION.md#path-request-matching) uses Rust for URL decoding, literal byte comparisons and selection of compiled PCRE patterns. PHP keeps namespace binding, request getters, compilation and diagnostics. The [JIT probe](integration/path-match.php) exercises early and late overrides in both preload modes.

[Attribute matchers and expression paths](HTTP_FOUNDATION.md#attribute-matchers-and-expression-paths) cover alternating rules, ordinary and virtual bags, PCRE fallback and raw path decoding. The first run including these cases measured lower extension medians in 461 of 501 cases.

[Missing and non-string attributes](HTTP_FOUNDATION.md#missing-and-non-string-attributes) now stop the paired reader before either input is copied. The strict comparison measured lower extension medians in 469 of 501 cases, including 24 of the 24 matcher cases. The HttpFoundation performance gate remains open.

[Deferred sessions and request stacks](HTTP_FOUNDATION.md#deferred-sessions-and-request-stacks) select the current receiver, detect factories and skip empty cookie maps in Rust. PHP retains the typed setter and callbacks. The strict comparison measured lower extension medians in 476 of 511 cases, including 7 of 10 new cases. HttpFoundation remains in progress.

[Response status predicates](HTTP_FOUNDATION.md#native-response-status-predicates) use Rust for ten comparisons and redirect selection. PHP validates the redirect argument and supplies the method adapters under OPcache preloading. At that revision CI ran 977 request and response tests in parallel with the build and repeated them with the release extension. The strict run measured lower extension medians in 501 of 528 cases, including all 17 new cases. The performance gate remains open.

[Request stack methods](HTTP_FOUNDATION.md#native-request-stack-methods) move three lookups and removal to native methods during normal startup. PHP adapters handle preloading and preserve scoped reads under the tracing JIT. CI exercises stack inheritance with JIT before and after preloading. The first full run measured lower extension medians in 523 of 544 cases on macOS, including all 38 stack scenarios. The performance gate remains open.

[Stack loading and empty reads](HTTP_FOUNDATION.md#empty-stacks-and-repeated-includes) share the Rust lookup across native and PHP methods. CI verifies repeated includes with OPcache and reports test counts for each backend. In the 66-case local comparison the extension had lower medians in 38 of 38 stack scenarios.

[Request locale setters](HTTP_FOUNDATION.md#native-request-locale-setters) use Rust to decide when to activate a locale. CI checks strict arguments, late registration and namespace overrides. These cases run with and without preloading in each mode.

[Request bag bindings](HTTP_FOUNDATION.md#request-bag-bindings) reuse constructor and setter metadata within one PHP request. Every new object still receives six distinct bags. CI verifies that partially initialized and lazy objects keep their PHP behavior.

[Request bag arguments](HTTP_FOUNDATION.md#request-bag-arguments) pass directly from the Zend call frame to Rust. The extension validates every input before publication and preserves the original exception if a constructor or property hook fails.

[Native request format methods](HTTP_FOUNDATION.md#native-request-format-methods) distinguish a cached route from a preferred response format. Rust checks the live cache and resolves the route or acceptable types. Private PHP methods preserve virtual calls, property hooks and partial writes. The comparison covers omitted and explicit defaults with and without preloading.

[Preloaded array reads](HTTP_FOUNDATION.md#preloaded-parameter-arrays) call Rust directly from the public trait when eligible. Keeping the original PHP method available preserves property hooks and errors.

[Native parameter methods](HTTP_FOUNDATION.md#native-parameter-methods) cover `ParameterBag::get()`, `has()`, `all()`, `InputBag::get()` and [`InputBag::getString()`](HTTP_FOUNDATION.md#string-input-reads). Rust distinguishes missing, null, scalar and array values. PHP handles hooked properties, lazy objects and exception formatting.

[Native session methods](HTTP_FOUNDATION.md#native-session-methods) cover presence and retrieval on Request and retrieval on RequestStack. Rust distinguishes a missing session, a ready object, a pending factory and a read that requires PHP dispatch. CI runs 48 session tests before preloading on each backend.

[Preloaded session methods](HTTP_FOUNDATION.md#preloaded-session-methods) reuse Rust selection for Request and RequestStack. Reading a ready session from the main stack under preload took 65.0 ns, compared with 95.3 ns in the previous extension and 122.1 ns in pinned PHP over 13 rounds.

[Session exception construction and inherited factories](HTTP_FOUNDATION.md#session-exception-construction-and-inherited-factories) preserve the public reader in exception traces and check the setter only for deferred subclass factories. Reading and comparing the sessions of two different subclasses took 59.9 ns, compared with 112.7 ns in the previous extension and 114.4 ns in pinned PHP over 13 rounds.

[Request bag cloning](HTTP_FOUNDATION.md#request-bag-cloning) checks all seven properties in Rust before the first copy. It uses Zend's clone handler and preserves the setter sequence. The [format decision](HTTP_FOUNDATION.md#inherited-request-formats-and-bulk-writes) now supports inherited methods. The measured subclass duplication took 10.84% less time than PHP. Failed file replacements still took 112.79% more time than PHP.

[Single attribute rules](HTTP_FOUNDATION.md#single-attribute-rules) skip retaining the complete attribute map while preserving PHP getters and PCRE warnings. Checking a missing attribute took 78.4 ns, compared with 82.1 ns in the previous extension and 86.7 ns in pinned PHP over 13 rounds.

[Borrowed attribute pairs](HTTP_FOUNDATION.md#borrowed-attribute-pairs) keep literal comparisons in Rust and retain both strings before PCRE or PHP can run. Two matching rules took 115.4 ns, compared with 124.1 ns in the previous extension and 238.8 ns in pinned PHP over 13 rounds.

[MIME registry access](HTTP_FOUNDATION.md#mime-registry-access) uses the current Request map and leaves typed references in PHP. Registering a string took 67.9 ns, compared with 74.8 ns in the previous extension and 78.1 ns in pinned PHP over 13 rounds.

[Native cache directives](HTTP_FOUNDATION.md#native-cache-directives) cover presence and value reads on both header bags and the response checks for immutability and revalidation. Both the direct Rust lookup and the virtual bag calls check `must-revalidate` before `proxy-revalidate`.

[Native request readers](HTTP_FOUNDATION.md#native-request-readers) cover the intended and real methods, four method predicates, the path, base path and request URI, plus the four negotiated lists. The [controller check](integration/request-controller.php) runs against both forms of the compiled PHP container. Native DI compilation and runtime are still pending. The component performance gate remains open.

[Canonical signed URLs](HTTP_FOUNDATION.md#canonical-signed-urls) use one sort and one encoding pass in Rust for ordinary flat string queries. The scoped adapters preserve PHP callbacks and complex inputs. The signer boundary group still runs 54 tests before and after preload.

[Response status accessors](HTTP_FOUNDATION.md#native-response-status-accessors) now use Zend methods for ordinary reads and Rust for code validation and reason selection. The scoped path preserves references, hooks and overridden validators. CI runs 1,692 focused HTTP tests and the tracing JIT probes on PHP and Rust before and after preload. The performance job compares 731 workloads. The [path and MIME checks](HTTP_FOUNDATION.md#request-path-reads-and-structured-mime-suffixes) also cover preloaded request readers, the static suffix method and late binding of PHP functions.

Exit: the complete original suite passes; representative HTTP exchanges match the reference, including errors and streamed output.

The stage 2 comparison at `93bc03f31a` covered the unchanged suite, ordinary and authoritative autoloading, CLI and private FPM workers, headers, streamed output, errors and repeated requests. The macOS suite matched on 2,425 tests, 4,657 assertions and 14 inventoried optional skips. The results above satisfy the performance requirement for the measured workloads at this revision. Continue checking both components during the Routing port.

## Stage 3: Routing

Estimated effort: 2 to 4 weeks.
Dependency: HttpFoundation complete.

[Prioritized collections](ROUTING.md#route-collection-priorities), [relative references](ROUTING.md#relative-url-generation), [path and host patterns](ROUTING.md#route-paths-and-hosts), [requirement anchors](ROUTING.md#route-requirement-anchors), [method and scheme normalization](ROUTING.md#http-methods-and-schemes), [long tokens](ROUTING.md#long-methods-and-schemes) and [route aliases](ROUTING.md#route-aliases) use Rust. [Matcher defaults](ROUTING.md#route-capture-defaults) merge named captures in Rust. The standard and traceable URL matchers prepare [optional trailing slashes](ROUTING.md#optional-trailing-slashes) in Rust. Request and UrlGenerator share the path calculation and keep their separate rules for unrooted targets. Rust selects how to write [route defaults and options](ROUTING.md#route-defaults-and-options) in bulk and when [replacing one entry](ROUTING.md#single-route-values). Rust also validates and merges [requirement maps](ROUTING.md#route-requirement-maps) after PHP binds the string functions. [Collection imports](ROUTING.md#collection-imports) use Rust to select table sharing, appending or an ordered merge with priorities. PHP still handles single-value setters, observable conflicts, resource callbacks, PCRE, route compilation, the remaining candidate checks and the rest of URL generation. The original Routing suite runs in both modes and with OPcache preload.

At `013ae5531f`, the [15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50488170795) passed after an isolated INI check for integration workers. The [comparison](https://github.com/taciclei/symfony/actions/runs/50488170795/job/155784920248) recorded lower native medians on 18 of 18 priority cases, 23 of 23 EventDispatcher cases and 729 of 731 HttpFoundation cases. Keep `bodyNoArray` and `readerEmptyCharsets` visible in cross-platform reviews. The local 17-round repeat covered 75 scenarios and found lower native medians in all 75.

At `ca64171d53`, the [15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50489290994) passed. The [performance comparison](https://github.com/taciclei/symfony/actions/runs/50489290994/job/155788390920) recorded 36 gains out of 36 Routing cases, 23 out of 23 for EventDispatcher and 730 out of 731 for HttpFoundation. Reading a JSON response status measured 40.0 ns with the extension and 37.2 ns with PHP. The preceding run measured 25.1 ns and 27.2 ns respectively.

At `e16ed311eb`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50490823199) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50490823199/job/155793318331) recorded 56 gains across 59 Routing cases, 23 across 23 EventDispatcher cases and 725 across 731 HTTP cases. The three Routing exceptions all included inline requirements. Track `path inline`, `new inline` and `host inline` after the requirement changes.

At `df837a9bba`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50491881084) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50491881084/job/155796360039) recorded 77 gains across 77 Routing cases including the three inline cases. EventDispatcher recorded 23 gains across 23 cases. HttpFoundation recorded 728 gains across 731 cases. The [follow-up](ROUTING.md#http-methods-and-schemes) includes the three slower HTTP cases.

At `4255d843a8`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50515321804) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50515321804/job/155868745017) recorded lower native medians on 98 of 99 Routing, 23 of 23 dispatch and 729 of 731 HTTP cases. The [follow-up](ROUTING.md#route-aliases) includes the three slower cases and a direct path for empty method and scheme lists.

At `6605ab221e`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50517311332) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50517311332/job/155874895332) recorded 125 gains in 125 Routing cases including empty scheme lists. It also measured 23 gains across 23 dispatch cases and 730 across 731 HTTP cases. The [local follow-up](ROUTING.md#route-capture-defaults) includes `bodyForm`.

At `4fbe96086a`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50518685407) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50518685407/job/155879229460) recorded 136 gains across 139 Routing cases, 23 across 23 dispatch cases and 728 across 731 HTTP cases. The [local follow-up](ROUTING.md#optional-trailing-slashes) covers all six exceptions.

At `1302dd5454`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50520196815) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50520196815/job/155883868184) recorded 156 gains across 157 Routing cases, 23 across 23 dispatch cases and 729 across 731 HTTP cases. The [local follow-up](ROUTING.md#route-defaults-and-options) includes the three cases with higher native medians on Linux.

At `0edf48bef8`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50521717673) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50521717673/job/155888596053) recorded lower native medians on 186 of 187 Routing cases, 23 of 23 dispatch cases and 729 of 731 HTTP cases. The [follow-up](ROUTING.md#long-methods-and-schemes) covers all three exceptions and the new length checks.

At `46ce14bfa6`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50522378742) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50522378742/job/155890701709) recorded lower native medians on 204 of 207 Routing cases including all 20 new length cases, 23 of 23 dispatch cases and 729 of 731 HTTP cases. The [local comparison](ROUTING.md#route-requirement-maps) covers the five exceptions.

At `56490b7270`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50581789859) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50581789859/job/156076584463) recorded lower native medians on 230 of 231 Routing, 23 of 23 dispatch and 730 of 731 HTTP cases. The [next measurements](ROUTING.md#single-route-values) cover the two exceptions, a single option update and a form payload.

At `9ced9a6e20`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50584197720) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50584197720/job/156083936142) recorded lower native medians on 235 of 241 Routing cases, all 23 dispatch cases and 728 of 731 HTTP cases. The single option case improved from 38.9 ns to 35.7 ns. The [import measurements](ROUTING.md#collection-imports) include follow-up checks for the nine slower cases.

At `1441056d27`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50585998426) passed. The [benchmarks](https://github.com/taciclei/symfony/actions/runs/50585998426/job/156089526882) recorded lower native medians on all 36 import, 731 HTTP and 23 dispatch cases. Routing improved in 274 of 277 cases. The three exceptions were an inline host, a direct route and a missing name without aliases. [Route cache invalidation](ROUTING.md#route-cache-invalidation) now relies on the native check for an empty compilation cache when a batch update succeeds.

At `f06d0556d0`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50596740199) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50596740199/job/156122601563) recorded lower native medians on 276 of 277 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases. All ten alternating route updates improved. The higher medians were capture replacement and writing a format string.

[Alias imports](ROUTING.md#alias-imports) now use the same Rust preflight as routes. A shared table allows safe removal of a conflicting name. PHP handles final releases that can trigger user code.

At `459a63e148`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50597442227) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50597442227/job/156124840995) recorded lower native medians on 306 of 307 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases. All 66 import cases improved. The two higher medians were `capture null` and `bodyForm`.

[Static prefix selection](ROUTING.md#static-prefix-selection) now rejects candidates in Rust for both the regular and traceable URL matcher. PHP keeps custom compiled routes and resolves namespaced functions on first use.

At `9f88b878fa`, the [15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50598518165) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50598518165/job/156128148796) recorded lower native medians on all 317 Routing, 23 dispatch and 731 HTTP cases, including all ten new prefix cases. Matching after 1,024 rejected prefixes measured 96.5 µs with the extension and 122.9 µs in PHP.

[Prepared route expressions](ROUTING.md#prepared-route-expressions) can now be reused within one request. PHP still resolves custom functions, calls the route compiler and runs PCRE.

At `5505de44b5`, the [15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50600063032) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50600063032/job/156132974371) recorded lower native medians on 322 of 327 Routing, 23 of 23 dispatch and 729 of 731 HTTP cases. The slower cases are listed under [HTTP method selection](ROUTING.md#http-method-selection).

[HTTP method selection](ROUTING.md#http-method-selection) now handles HEAD and GET in one scan. Tests compare the standard, traceable and compiled matchers for static and dynamic routes.

At `92b928a1e4`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50601331026) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50601331026/job/156136946451) recorded lower native medians on all 359 Routing, 23 dispatch and 731 HTTP cases, including all 32 method comparisons.

[Scheme selection](ROUTING.md#scheme-selection) now folds only the requested scheme. Restored data, lazy routes, changes of context and overridden methods are covered.

At `4bbeef3fb3`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50602169840) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50602169840/job/156139648603) recorded lower native medians on 386 of 390 Routing, 23 of 23 dispatch and 730 of 731 HTTP cases, including all 31 scheme comparisons. The slower cases were `route chain 0`, `absent chain 0`, `capture null`, `capture replace` and `mimeUnknown`.

[Compiled route selection](ROUTING.md#compiled-route-selection) now handles literal hosts, HTTP methods and ordered captures. The host comparisons exercise the standard, traceable and compiled matchers.

At `268ebfba79`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50604021030) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50604021030/job/156145433369) recorded lower native medians on 476 of 482 Routing, 23 of 23 dispatch and 729 of 731 HTTP cases. The native selector was faster for all 32 compiled method cases.

[Compiled schemes](ROUTING.md#compiled-schemes) now preserve scheme precedence, method errors, custom contexts and redirect order. The host lookup uses the same condition as its initialization.

At `55699d4379`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50604954747) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50604954931/job/156148096413) passed. The [Linux comparison](https://github.com/taciclei/symfony/actions/runs/50604954747/job/156148445013) recorded lower native medians on 503 of 506 Routing, all 23 dispatch and 729 of 731 HTTP cases, including all 24 compiled scheme comparisons.

[Query strings and fragments](ROUTING.md#query-strings-and-fragments) now share byte-oriented Rust code between the two URL generators. PHP retains recursive conversions, query construction, object handling and custom functions.

At `f4f0ff367e`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50606188315) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50606188338/job/156151916024) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50606188315/job/156152155358) recorded improvements in all 36 encoding cases, 526 of 542 Routing cases overall, all 23 dispatch and 726 of 731 HTTP cases.

[Compiled host captures](ROUTING.md#compiled-host-captures) now use the Rust merger directly for the standard matcher with PHP's built-in regular expression engine. The same code handles individual named replacements.

At `e4a2f339c9`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50607511578) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50607511587/job/156156108328) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50607511578/job/156156440629) recorded improvements on 536 of 554 Routing, all 23 dispatch and all 731 HTTP cases. Seven of the twelve new compiled host comparisons were slower.

[Request attributes](ROUTING.md#request-attributes) use Rust for the ordinary and traceable matchers with path captures. PHP retains the protected extension points and writes through references.

At `d6720376b4`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50608605747) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50608605744/job/156159594518) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50608605747/job/156159848962) recorded gains on 575 of 586 Routing, all 23 dispatch and 730 of 731 HTTP cases. All 32 request attribute cases improved.

[Cached host patterns](ROUTING.md#cached-host-patterns) use PHP's locale-specific PCRE cache from the Rust candidate loop. All eleven slower Linux host cases improved on macOS with and without preload. Verify the effect on Linux.

At `e98daf0aed`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50609706090) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50609706215/job/156163056898) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50609706090/job/156163326291) recorded gains on all 598 Routing, all 23 dispatch and 730 of 731 HTTP cases. This includes all eleven host cases that were slower on the previous revision.

[Generated URL paths](ROUTING.md#generated-url-paths) use a Rust byte encoder after parameter validation. The PHP generators retain custom translation maps and the original function bindings. The compiled generator accepts both table formats.

At `0de6532b57`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50611286921) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50611286922/job/156168000790) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50611286921/job/156168288817) recorded gains on 615 of 618 Routing, all 23 dispatch and 729 of 731 HTTP cases.

[Localized URL generation](ROUTING.md#localized-url-generation) now selects canonical names in Rust in both generators. PHP retains the locale fallback loop and handles deprecated aliases, cycles and user overrides.

At `abe8de730a`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50613434978) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50613434979/job/156174779617) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50613434978/job/156175063347) recorded gains on 675 of 678 Routing cases, including all 60 localized cases, all 23 dispatch cases and 728 of 731 HTTP cases.

[Generation parameters](ROUTING.md#generation-parameters) now use Rust to recognize fixed paths, complete parameter maps and one value supplied by the context or defaults. Both generators retain PHP callbacks, exceptions and parameter validation.

At `79927962c0`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50615063857) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50615063900/job/156179877374) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50615063857/job/156180211115) recorded gains on 708 of 710 Routing cases including all 32 generation parameter cases, all 23 dispatch cases and 730 of 731 HTTP cases.

[Query defaults](ROUTING.md#query-defaults) now use Rust for scalar comparisons in both generators. Zend supplies PHP equality and PHP retains the original callbacks for references, objects and more complex arrays.

At `b6cabfaed1`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50618360504) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50618360479/job/156190170159) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50618360504/job/156190415920) recorded gains on 733 of 734 Routing cases including all 24 query default cases, all 23 dispatch cases and 728 of 731 HTTP cases.

[Optional path segments](ROUTING.md#optional-path-segments) now use Rust to verify multiple defaults and omit a suffix before the remaining prefix is rendered. PHP still resolves context overrides and validates emitted segments.

At `2d7e6a2eb1`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50628267144) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50628267055/job/156221040477) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50628267144/job/156221312276) recorded gains on 781 of 782 Routing cases including all 48 optional paths, all 23 dispatch cases and 730 of 731 HTTP cases.

[Path and host validation patterns](ROUTING.md#path-and-host-validation-patterns) now use the same Rust module in both generators. Rust removes lookarounds and wraps each supported requirement. PHP retains PCRE matching, string conversions, validation order, logging and exceptions.

At `59728cd6c9`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50630075161) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50630075141/job/156226634354) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50630075161/job/156226923794) recorded gains on all 810 Routing cases including 28 validation patterns, all 23 dispatch cases and 730 of 731 HTTP cases.

[Capture groups](ROUTING.md#capture-groups) in path and host requirements now use a standalone Rust byte scanner. The PHP compiler retains its original conversion for custom functions, PCRE errors, nonstandard limits and observed execution.

At `2379e573ab`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50631615839) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50631615852/job/156231456473) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50631615839/job/156231725903) recorded gains on 828 of 834 Routing cases, all 23 dispatch cases and 726 of 731 HTTP cases.

[Default requirements](ROUTING.md#default-requirements) for paths and hosts now use a standalone Rust renderer. It accounts for adjacent variables, escapes the next separator and selects the quantifier. Subclasses keep their PHP separator rules.

At `feafae9f7e`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50633142454) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50633142567/job/156236314762) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50633142454/job/156236597789) recorded gains on 861 of 862 Routing cases, all 23 dispatch cases and all 731 HTTP cases.

[Path and host expressions](ROUTING.md#compiled-expressions) now use the same Rust renderer. It quotes text, renders named captures and nests optional path segments. PHP retains the route callbacks, custom functions and UTF-8 token flags.

At `0855e42006`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50634409158) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50634409132/job/156240308869) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50634409158/job/156240603276) recorded gains on 875 of 878 Routing cases, all 23 dispatch cases and all 731 HTTP cases.

The [compiled static prefix](ROUTING.md#compiled-static-prefixes) now uses Rust to select the literal bytes, separator or combination. Route subclasses retain their PHP default lookups, including changes made between calls.

At `100ca8b630`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50635612670) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50635612743/job/156244045877) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50635612670/job/156244341947) recorded gains on 893 of 894 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases.

The [common prefix scan](ROUTING.md#common-prefixes-in-the-matcher) now returns the shared pattern and its literal prefix for the compiled matcher. PHP keeps the fixed-length probe and handles function overrides.

At `815de73c9c`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50636664781) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50636664722/job/156247329578) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50636664781/job/156247649673) recorded gains on 908 of 910 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases.

The [sibling search](ROUTING.md#sibling-search-in-the-matcher) now skips disjoint prefixes in Rust. PHP still nests and merges the routes in the order established by the original implementation.

At `7fed030bd6`, [all 15 Rust jobs](https://github.com/taciclei/symfony/actions/runs/50638143234) and [PHPStan](https://github.com/taciclei/symfony/actions/runs/50638143497/job/156251967944) passed. The [Linux run](https://github.com/taciclei/symfony/actions/runs/50638143234/job/156252213527) recorded gains on all 926 Routing cases, all 23 dispatch cases and 727 of 731 HTTP cases.

The [cache exporter](ROUTING.md#cache-export-for-matchers-and-generators) now writes PHP literals for both route dumpers in Rust. PHP handles unsupported values and preserves function binding and exceptions.

The [host check](ROUTING.md#collections-without-host-restrictions) now detects collections of plain routes without host restrictions in Rust. PHP still groups and orders routes for mixed hosts and handles observable property reads.

The [static route scan](ROUTING.md#static-routes-after-dynamic-patterns) now skips disjoint prefixes in Rust. PHP retains the first check, evaluates possible matches and applies the host, slash and route ordering rules.

The [compiled matcher entries](ROUTING.md#compiled-matcher-entries) now use Rust for plain routes without conditions. PHP retains observable getters and callbacks. The original Routing suite and the additional tests detect a deliberately incorrect Rust implementation of canonical names.

The [cached storefront](ROUTING.md#cached-storefront-controllers) exercises localized CRUD controllers with Doctrine ORM, SQLite and Twig. Cache generation, reuse, invalidation and reuse after rebuilding agree across both backends. HttpKernel and the compiled service container are still PHP implementations. This is an intermediate application check for the MVC milestone.

[Long cache strings](ROUTING.md#long-cache-strings) now use a block scan for PHP literals. A standalone Cargo consumer also exercises the same source with binary inputs and no PHP runtime.

[Route text quoting](ROUTING.md#route-text-quoting) uses a compile-time byte table. All 256 bytes produce the same path and host expressions as PHP. The [cache scan](ROUTING.md#cache-scanner-on-x86-64) now uses vectorizable comparisons on x86-64 as well as arm64.

At `0dc3eaaef7`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50739824652) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50739824652/job/156572624893) found lower native medians for 1,021 of 1,022 Routing, 23 of 23 EventDispatcher and 729 of 731 HttpFoundation cases. The extension beat PHP in all 16 cache string and all 16 text quoting cases. The remaining exceptions were `match page`, `bodyForm` and `bodySyntax`.

[URL authorities](ROUTING.md#url-authorities) now use Rust for standard request contexts. PHP keeps custom port getters and the choice of reference type.

At `ab39cc68f4`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50741207885) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50741207885/job/156577084459) found gains in 1,039 of 1,054 Routing, 23 of 23 EventDispatcher and 726 of 731 HTTP cases. Five slower cases involved a single optional variable.

[Optional segments](ROUTING.md#optional-segments-and-context-parameters) now use Rust to select a value or omit the segment without merging context parameters. On Linux, 5 of the five previously slower single-variable cases improved over PHP.

At `8ba142be12`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50743962864) passed. The [comparison](https://github.com/taciclei/symfony/actions/runs/50743962864/job/156585817122) found gains in 1,078 of 1,078 Routing cases, 23 of 23 dispatch cases and 729 of 731 HTTP cases. The new context parameter group improved in all 24 cases. Linux still showed slower medians for `bodyForm` and `bodyNoArray`. The 19-round local comparison measured `bodyForm` at 117.4 ns in PHP and 99.8 ns with Rust and `bodyNoArray` at 468.3 ns in PHP and 451.2 ns with Rust.

[Route matching after captures](ROUTING.md#method-decisions-after-matching) now resolves requests with no condition or scheme restriction in Rust and preserves the PHP trace and allowed method list.

At `91a0087c4d`, the [15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50745358686) passed, including the complete Routing comparison. The [Linux measurements](https://github.com/taciclei/symfony/actions/runs/50745358686/job/156590149612) put 1,101 of 1,102 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases ahead of PHP. The other medians differed by 0.24 ns for the static PROPFIND case and 1.2 ns for form bodies. Both were faster than PHP in a separate 19-round macOS comparison. Cross-platform timing remains under observation.

The [cached storefront](ROUTING.md#cached-storefront-controllers) checked controller choice, 404 and 405 results, localized links, cache regeneration and reuse across backends. All 1,709 upstream Routing tests passed with both engines. This covers the functional exit criteria for proceeding to HttpKernel. The adapters retain PCRE evaluation, PHP route loaders and custom matchers.

- Port matching and URL generation, including hosts, methods, schemes and localized routes.
- Keep PHP attributes and supported configuration loaders usable.
- Preserve PCRE semantics; do not silently substitute Rust regex syntax for existing route requirements.
- Make compiled route data deterministic and invalidate caches correctly.

Exit: original tests pass, including the same route selection, parameters, generated URLs and 404/405 behavior.

## Stage 4: HttpKernel

Estimated effort: 2 to 4 weeks.
Dependency: the preceding components complete.

The [first lifecycle change](HTTP_KERNEL.md) selects six dispatch points using the live registry. Controller metadata, custom dispatchers and extension points stay visible to PHP. A private Cargo example uses the same [selection rule](src/http_kernel/events.rs) without Zend.

At `9ab967b9d6`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50752143996) passed. The [Linux measurements](https://github.com/taciclei/symfony/actions/runs/50752143996/job/156611894794) showed lower extension medians for 7 of 8 kernel cases, 1,093 of 1,102 Routing cases, all 23 dispatch cases and all 731 HTTP cases. The six-listener scenario took 2.3% longer on Linux. It was faster on the next local run, as were all 61 cases in the three affected Routing groups. Keep the cross-platform performance gate open.

[Three argument resolvers](HTTP_KERNEL.md#controller-arguments) now read request attributes in Rust. PHP preserves override order, namespace binding and class loading. The [measurements](HTTP_KERNEL.md#resolver-measurements) include both individual resolver calls and a complete four-parameter controller.

At `9a6bacc3cc`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50754680203) passed. The [Linux measurements](https://github.com/taciclei/symfony/actions/runs/50754680203/job/156619802573) showed lower extension medians in 21 of 21 argument cases, 7 of 8 kernel cases, 1,102 of 1,102 Routing cases, all 23 dispatch cases and 726 of 731 HTTP cases. The six-listener request took 0.72% longer. The five HTTP cases had lower medians in a local repeat. A later local run showed slower medians for two host and four body scenarios. A separate 25-round repeat measured lower extension medians in all 55 cases, including those six and the earlier slow virtual attribute read. Keep the cross-platform performance gate open.

[Controller selection](HTTP_KERNEL.md#controller-selection) now reads the callable and the later check flag independently in Rust. PHP retains factories, the container, callable validation and application overrides. The [controller measurements](HTTP_KERNEL.md#controller-measurements) include all eleven lookup cases, the variadic guard and the preloaded storefront.

At `a2318a1181`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50757741710) passed. The [Linux measurements](https://github.com/taciclei/symfony/actions/runs/50757741710/job/156629838984) showed lower extension medians in all 11 controller, 21 argument and 23 dispatch scenarios. They also showed lower medians in 7 of 8 kernel cases, 1,096 of 1,102 Routing cases and 729 of 731 HTTP cases. The six-listener request took 0.39% longer. The Routing differences concerned aliases and scheme checks. The two HTTP differences concerned an early URL return and a missing parameter with a default.

[Default and session resolution](HTTP_KERNEL.md#default-values-and-sessions) now use Rust for default selection, attribute shadowing and lookup of an initialized session. The [measurements](HTTP_KERNEL.md#default-and-session-measurements) include both direct and concrete session types, explicit nulls and variadics.

At `1e1ee981a2`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50760490903) passed. The [Linux measurements](https://github.com/taciclei/symfony/actions/runs/50760490903/job/156638976804) showed lower extension medians in all 14 default and session, 11 controller, 23 dispatch and 731 HTTP cases. They also showed lower medians in 20 of 21 earlier argument cases, 6 of 8 kernel cases and 1,098 of 1,102 Routing cases. Skipping a variadic argument took 1.50% longer. The four and six listener sequences took 2.65% and 7.59% longer respectively. The four Routing differences concerned scheme matching and tracing.

[Controller metadata](HTTP_KERNEL.md#controller-argument-metadata) now reuses the PHP cache for named callables and creates fresh objects for simple lists. The [measurements](HTTP_KERNEL.md#metadata-measurements) cover named, anonymous and reflected signatures, variadics, attributes and defaults.

At `2fa0c4d544`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50763151211) passed. The [Linux comparison](https://github.com/taciclei/symfony/actions/runs/50763151211/job/156647879972) showed lower extension medians in 14 of 14 metadata, 14 of 14 default and session, 11 of 11 controller, 20 of 21 argument, 7 of 8 kernel, 23 of 23 dispatch, 1,100 of 1,102 Routing and 728 of 731 HTTP cases. The slower cases concerned a submitted form, two inherited session factories, two scheme checks, the variadic guard and the request with six listeners.

[Alternating kernel events and empty closures](HTTP_KERNEL.md#alternating-events-and-empty-closures) now reuse class information in the Zend adapter. The [measurements](HTTP_KERNEL.md#propagation-and-closure-measurements) include the previous extension, pinned PHP, propagation during suspension and variadic-only controllers.

At `d155aa9ab5`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50764520785) passed. The [Linux comparison](https://github.com/taciclei/symfony/actions/runs/50764520785/job/156652291842) showed lower extension medians in 14 of 14 metadata, 14 of 14 default and session, 11 of 11 controller, 21 of 21 argument, 8 of 8 kernel, 23 of 23 dispatch, 1,102 of 1,102 Routing and 730 of 731 HTTP cases. The only slower median was the submitted form payload.

[Named controller arguments](HTTP_KERNEL.md#named-controller-arguments) now use the live signature to map positions, defaults and variadic tails. The [measurements](HTTP_KERNEL.md#named-argument-measurements) include cache hits, mixed keys and defaults that run application code.

At `71d137f360`, [all 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50771905982) passed. The [PHP 8.4 job](https://github.com/taciclei/symfony/actions/runs/50771905920) stopped before PHPUnit when a third-party package feed returned HTTP 403. The [workflow](../.github/workflows/unit-tests.yml) now uses the Ubuntu package sources for zopfli and ffmpeg on runners providing `ubuntu.sources`. Both installation steps still propagate failures.

[All 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50773576960) passed at `6fdce315f2`, as did all [six unit test jobs](https://github.com/taciclei/symfony/actions/runs/50773576784) and [three integration jobs](https://github.com/taciclei/symfony/actions/runs/50773576654). The [Linux comparison](https://github.com/taciclei/symfony/actions/runs/50773576960/job/156682674373) showed lower extension medians in 16 of 18 named argument, 14 of 14 metadata, 14 of 14 default and session, 11 of 11 controller, 21 of 21 argument, 8 of 8 kernel, 23 of 23 dispatch, 1,100 of 1,102 Routing and 729 of 731 HTTP cases. The two slower named cases were the empty signature and a previously cached result. They took 7.98 ns and 0.34 ns longer respectively.

The [controller resolver chain](HTTP_KERNEL.md#controller-resolver-chain) now resolves consecutive request attributes and direct request arguments in Rust. PHP continues at the first unhandled resolver. The [comparison](HTTP_KERNEL.md#resolver-chain-measurements) covers complete and partial resolution, defaults and custom chains.

[All 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50776136010) passed at `0e5617836c`, together with the [unit](https://github.com/taciclei/symfony/actions/runs/50776136178), [integration](https://github.com/taciclei/symfony/actions/runs/50776135966) and [Windows](https://github.com/taciclei/symfony/actions/runs/50776136199) suites. The [Linux comparison](https://github.com/taciclei/symfony/actions/runs/50776136010/job/156691267075) showed lower extension medians in 19 of 19 resolver chain, 16 of 18 named argument, 14 of 14 metadata, 14 of 14 default and session, 11 of 11 controller, 21 of 21 argument, 8 of 8 kernel, 23 of 23 dispatch, 1,102 of 1,102 Routing and 729 of 731 HTTP cases. The slower cases were empty and cached named arguments, a referenced status and a submitted form.

[Exception response handling](HTTP_KERNEL.md#exception-response-status) now shares the Rust redirect rule with HttpFoundation. Custom codes bypass status inspection. PHP keeps virtual predicates, exception headers, controller invocation, listener callbacks and request stack cleanup. The [measurements](HTTP_KERNEL.md#exception-response-measurements) compare the previous extension separately from pinned PHP.

The stage 4 application check passed with the PHP service container. The full original HttpKernel suite, nested requests, termination and exceptional paths matched with and without preload. The cached storefront reused and rebuilt the cache with unchanged controllers, Doctrine repositories and Twig templates. DI runtime work can now begin. The MVC milestone still requires native DI and FrameworkBundle integration.

Exit: complete original HttpKernel tests and application tests pass; the pilot uses the native HTTP core but still has a PHP container.

## Stage 5: DependencyInjection runtime

Estimated effort: 3 to 5 weeks.
Dependency: HttpKernel complete.

[All 15 Linux jobs](https://github.com/taciclei/symfony/actions/runs/50777996974) passed at `5b6dc3f0e2`, together with the [unit](https://github.com/taciclei/symfony/actions/runs/50777996780), [integration](https://github.com/taciclei/symfony/actions/runs/50777997117) and [Windows](https://github.com/taciclei/symfony/actions/runs/50777996904) suites. The [Linux comparison](https://github.com/taciclei/symfony/actions/runs/50777996974/job/156697686205) showed lower extension medians in 16 of 16 exception status, 18 of 19 resolver chain, 16 of 18 named argument, 14 of 14 metadata, 14 of 14 default and session, 11 of 11 controller, 21 of 21 argument, 8 of 8 kernel, 23 of 23 dispatch, 1,096 of 1,102 Routing and 731 of 731 HTTP cases.

[Service availability](DEPENDENCY_INJECTION.md#service-availability) now checks one alias, the live instance and declaration maps, and the container identifier in Rust. The [public handlers](src/dependency_injection/lookup/checks.rs) and their preloaded callers share request-local metadata with `get()`. Hooks and unusual alias values retain PHP behavior. The report includes [ordinary](PERFORMANCE.md#container-availability) and [preloaded](PERFORMANCE.md#container-availability-preload) availability checks as well as [ordinary](PERFORMANCE.md#container-service) and [preloaded](PERFORMANCE.md#container-service-preload) service retrieval. The [Linux run on 8c9fb26a65](https://github.com/taciclei/symfony/actions/runs/50783407018/job/156715843848) showed gains on 23 of 26 availability queries. The follow-up avoids a separate count call on each map and uses the first Zend bucket for already hashed names.

The [native get method](src/dependency_injection/lookup/direct.rs) now selects an existing instance before checking a single alias, then the container, a factory or the normal creation path. Rust validates the [factory](src/dependency_injection/lookup/direct/factory.rs) and invokes it through Zend. The [compatibility check](DEPENDENCY_INJECTION.md#native-method-and-earlier-php-adapter) covers both the current PHP trait and an earlier revision of the adapter. The [preloaded path](src/dependency_injection/lookup.rs) checks live service maps in Rust and returns the resolved identifier for direct factory calls from PHP. DI and Config now share the [Rust lookup](src/values/string_slot.rs). The [preloaded reader](DEPENDENCY_INJECTION.md#scoped-calls-and-shared-service-lookups) follows the live service table through collisions. Rust checks arguments, private method scope and factory results. The [measurements](DEPENDENCY_INJECTION.md#measurements-of-scoped-calls) include repeated calls and alternating sets of up to 512 services. A repeated shared lookup with preload remains open. The probe covers shared and non-shared services, reentry, references, fibers and changing maps. PHP still invokes user code in the container frame and runs the finally block.

[Optional lookups](DEPENDENCY_INJECTION.md#optional-service-lookups) now return null in Rust when the original maker would skip construction. The loading guard, declared services, custom property access and numeric array keys retain PHP behavior. The [new checks](tests/ContainerOptionalServiceTest.php) include reentry and late changes to factories and declaration maps.

[Construction](DEPENDENCY_INJECTION.md#starting-service-construction) and rollback now enter [Rust](src/dependency_injection/lookup/maker.rs) directly. Both paths check the active private caller and receiver. Only class metadata survives between calls. Zend separates the loading map on write and records the resolved identifier before PHP runs the chosen method or file. The [new tests](tests/ContainerCreationTest.php) cover reentry, suspended construction, numeric keys and failed loads. PHP still constructs exceptions and invokes callbacks.

[Cycles and failed construction](DEPENDENCY_INJECTION.md#cycles-and-failed-construction) now distinguish active guards from null references in Rust. Zend builds repeated paths in one array. Rust checks for partial services and PHP calls destructors in the original scope. The [recovery cases](tests/ContainerRecoveryTest.php) and [paired timings](PERFORMANCE.md#container-recovery) cover cycles and failure handling. [Stock Symfony checks](DEPENDENCY_INJECTION.md#original-container-and-native-entry-points) distinguish extension coexistence from native execution.

[Service reset](DEPENDENCY_INJECTION.md#service-reset-and-shutdown) now checks the live state of each resettable service and selects the shutdown argument in Rust. PHP invokes the dedicated resetter directly, keeps custom lazy checks and preserves the order of callbacks, errors and cleanup. The [reset benchmark](benchmarks/container-reset.php) covers ordinary and shutdown calls.

[Generated service locators](DEPENDENCY_INJECTION.md#generated-service-locators) now validate the caller, read inline values and both registries, and invoke ordinary factories in [Rust](src/dependency_injection/lookup/arguments.rs). The same [callback checks](src/dependency_injection/lookup/callback.rs) protect `Container::get()`. PHP retains the public method for OPcache iteration and handles custom argument unpacking. Unshared methods and files go straight to the validated callback. The [comparison](DEPENDENCY_INJECTION.md#locator-map-performance) covers both startup modes and retains slower cases.

[Behavior tags](DEPENDENCY_INJECTION.md#merging-behavior-tags) merge in Rust before conditional definitions and decoration. PHP handles references, conversions and string keys. [First calls and repeated passes](DEPENDENCY_INJECTION.md#behavior-tag-measurements) are tracked separately.

[Reset method compilation](DEPENDENCY_INJECTION.md#compiling-reset-methods) converts `kernel.reset` declarations into ordered tuples in Rust. PHP preserves tracking writes and error order. [First calls and repeated passes](DEPENDENCY_INJECTION.md#reset-compiler-measurements) have separate measurements.

[Tagged reset methods](DEPENDENCY_INJECTION.md#tagged-reset-methods) now use Rust to select the ordered calls and shutdown arguments for each live service. PHP keeps callback invocation, custom proxy checks, optional lookups and mutable descriptors. The [benchmark](benchmarks/container-tagged-reset.php) covers shared and tracked services.

[Runtime service factories](DEPENDENCY_INJECTION.md#runtime-service-factories) now use [Rust](src/dependency_injection/lookup/factories.rs) to verify private fields and callers, select live closures, build mixed-key cycle paths, read return types and prepare missing-service messages. PHP owns callback invocation, cleanup and per-instance type caching. All 17 [factory measurements](DEPENDENCY_INJECTION.md#runtime-factory-measurements) improved against PHP in both startup modes. The full DI suite and 18 combinations of generated containers and runtimes matched.

[Generated container compatibility](DEPENDENCY_INJECTION.md#generated-container-compatibility) is now part of the integration runner. Each backend compiles the same application, then both backends run each relocated cache for 20 resets. Both modes passed locally with and without preload, along with the complete original DI suite and the cached Doctrine and Twig application. This completes the local runtime checks for Stage 5. The PHP compiler remains active during Stage 6.

Compatibility requirements for the compiler work follow.

- Preserve PHP factories, configurators, decoration, lazy services and service locators.
- Keep PHP service instances and their identity under PHP ownership.
- Preserve circular-reference errors and service reset behavior.
- Keep original container compilation available until Stage 6 is complete.

Exit: runtime behavior passes the relevant original tests and application tests; DependencyInjection remains in progress until Stage 6 finishes.

## Stage 6: DependencyInjection compilation and Config

Estimated effort: 6 to 10 weeks.
Dependency: runtime slice validated; Config is the dependency required to complete the same container migration.

Before the first compiler change, all 783 unchanged Config cases and 1,396 assertions matched locally with and without the extension and with and without core preload. The [relocated container test](DEPENDENCY_INJECTION.md#generated-container-compatibility) exercises PHP compiler pass priorities and visible mutations. PHP still orchestrates compilation.

[Parameter placeholders](DEPENDENCY_INJECTION.md#compiler-parameter-placeholders) now use Rust to distinguish typed references from embedded substitutions and deferred escapes. PHP retains live getter calls and compiler pass traversal. The [measurements](DEPENDENCY_INJECTION.md#placeholder-measurements) include a pass over twelve definitions. The complete Config and DI suites passed locally in both modes.

[Escaping parameter values](DEPENDENCY_INJECTION.md#parameter-escaping) uses Rust for non-overlapping percent replacement and Zend for array reconstruction. PHP retains custom recursive methods. All 34 [escaping cases](DEPENDENCY_INJECTION.md#escaping-measurements) had lower local medians with the extension.

[Service definition method calls](DEPENDENCY_INJECTION.md#service-definition-method-calls) now use Rust for normalization, exact lookup and removal. PHP retains custom adders, invalid inputs and calls appended by destructors. The [measurements](DEPENDENCY_INJECTION.md#method-call-measurements) include a local comparison of two compiler passes over twelve definitions.

[Container serialization](DEPENDENCY_INJECTION.md#container-serialization) now uses a Rust field selector for definitions, aliases, references and argument objects. PHP retains object identity, the wire format and restoration of defaults. The [measurements](DEPENDENCY_INJECTION.md#serialization-measurements) include repeated registration of a twelve-service locator.

[Child definition inheritance](DEPENDENCY_INJECTION.md#child-definition-inheritance) uses Rust to merge arguments and properties in registration order. PHP keeps ancestor traversal, application overrides and observable failure paths. All twelve [measured cases](DEPENDENCY_INJECTION.md#inheritance-measurements) had lower local medians for the complete pass.

[Service alias resolution](DEPENDENCY_INJECTION.md#service-alias-resolution) follows live chains in Rust for builder lookups and compiler references. PHP handles callbacks, deprecation notices and caller-specific cycle paths. [Measurements](DEPENDENCY_INJECTION.md#alias-measurements) cover successful and missing definitions and a full pass over 24 references.

The [invalid reference pass](DEPENDENCY_INJECTION.md#invalid-references) uses Rust to resolve optional services in constructor arguments, properties and method calls. PHP keeps custom callbacks and creation of typed error definitions. [Measurements](DEPENDENCY_INJECTION.md#invalid-reference-measurements) cover 16 complete pass workloads.

[Config array normalization](CONFIG.md#array-keys-and-wrapped-options) now handles key collisions, negative indices and grouping in Rust. The [integration runner](tools/test-event-dispatcher-integrations.py) compares all 783 Config tests in CI with and without preload. [Measurements](CONFIG.md#measurements) cover individual key shapes, wrapped options and public normalization.

[XML remapping and merging](CONFIG.md#xml-remapping-and-merging) use Rust for ordered singular-to-plural conversions and direct assignments. PHP retains recursive child merges, custom attributes and error reporting.

[Defaults and finalization](CONFIG.md#defaults-and-finalization) now walk standard child trees in Rust. The adapter preserves dynamic defaults, custom validation, reference writes and exceptions in PHP. The [measurements](CONFIG.md#default-value-measurements) include the remaining empty-node overhead.

[Value normalization and prototypes](CONFIG.md#value-normalization-and-prototypes) now apply ordered replacements, validate ordinary leaves, append lists and expand defaults in Rust. The adapter preserves callback order, failing names and the PHP array cursor. The [measurements](CONFIG.md#value-normalization-measurements) include list, map and keyed inputs.

[Resource tracking](CONFIG.md#resource-cache-metadata-and-freshness) now prepares the JSON metadata and checks cached decisions in Rust. PHP keeps the serialized file intact, runs custom checkers and populates the cache. The [measurements](CONFIG.md#resource-cache-measurements) distinguish conversion, reads and writes to disk.

[Autowiring types and named aliases](DEPENDENCY_INJECTION.md#autowiring-types-and-named-aliases) use Rust to normalize target names, filter scalar hints, parse service IDs and match common aliases. PHP retains reflection, diagnostics and user-defined lookups. The [measurements](DEPENDENCY_INJECTION.md#autowiring-measurements) separate individual lookups from a complete compiler pass.

[Autoconfiguration](DEPENDENCY_INJECTION.md#autoconfiguration-rules-and-tag-order) selects inherited and unresolved rules, groups automatic definitions and sorts tags in Rust. PHP keeps explicit rule validation, reflection, cloning and lazy tag callbacks. The [measurements](DEPENDENCY_INJECTION.md#autoconfiguration-measurements) cover matching, merging and a complete pass.

[Attribute autoconfiguration](DEPENDENCY_INJECTION.md#attribute-autoconfiguration) filters definitions, selects callback targets and resolves cached configurators through loaded parent classes in Rust. PHP still reflects the callable, loads attribute classes and invokes application code. The [measurements](DEPENDENCY_INJECTION.md#attribute-measurements) include a complete pass on a fresh container.

[Definition and tag validation](DEPENDENCY_INJECTION.md#definition-and-tag-validation) now checks ordinary services and nested tag attributes in Rust. PHP resolves environment placeholders and reports errors in pass order. The [measurements](DEPENDENCY_INJECTION.md#definition-validation-measurements) cover small containers and 128 mixed services.

[Service reference validation](DEPENDENCY_INJECTION.md#service-reference-validation) now checks arguments and properties against the current definitions in Rust. PHP retains traversal of custom objects and the first abstract target error. The [measurements](DEPENDENCY_INJECTION.md#reference-validation-measurements) include inline services, method calls and factories.

[Argument validation](DEPENDENCY_INJECTION.md#constructor-and-method-argument-validation) checks constructor and method lists independently in Rust.
The PHP pass still reports errors and visits custom definitions.
The [measurements](DEPENDENCY_INJECTION.md#argument-validation-measurements) cover positional, named and mixed lists.

[Compiler pass order](DEPENDENCY_INJECTION.md#compiler-pass-order) now uses Rust to sort each phase by descending priority.
PHP executes the resulting list and passes the live container to every callback.
The [measurements](DEPENDENCY_INJECTION.md#compiler-pass-order-measurements) include individual phases and complete lists.

[The build parameter pass](DEPENDENCY_INJECTION.md#build-parameters-and-compiler-logs) selects the names to inspect in Rust.
PHP preserves arrays for placeholder resolution and records each removal before it logs the result.
The [measurements](DEPENDENCY_INJECTION.md#build-parameter-measurements) include mixed runtime and build parameters.

[Class resolution](DEPENDENCY_INJECTION.md#class-resolution) checks the live service definition in Rust after PHP walks its parents.
Overrides, class name matching, reflection and autoloading stay visible to PHP.
The [benchmarks](DEPENDENCY_INJECTION.md#class-resolution-measurements) include child definitions and mixed containers of 32 and 256 services.

[Factory class resolution](DEPENDENCY_INJECTION.md#factory-class-resolution) fills in missing factory receivers in Rust for ordinary definitions.
PHP preserves nested callbacks and observable writes. A [controller check](integration/di-factory-class.php) moves the generated cache and verifies both runtimes across service resets.
The [benchmarks](DEPENDENCY_INJECTION.md#factory-class-measurements) include explicit, implicit, nested and mixed factories.

The [named argument pass](DEPENDENCY_INJECTION.md#named-service-arguments) maps names and variadic values to positions in Rust after PHP selects the method.
PHP keeps type lookup, gaps, callback order and diagnostics.
The [catalog application](integration/di-named-arguments.php) serves routed requests from a moved cache in both runtimes.
The [benchmarks](DEPENDENCY_INJECTION.md#named-argument-measurements) cover constructors, factories, method calls and mixed containers.

[Service bindings](DEPENDENCY_INJECTION.md#service-bindings) now select arguments by type, target and name in Rust.
PHP retains the reflection calls, binding usage and errors.
The [controller check](integration/di-service-bindings.php) exercises a parsed target, a class binding and a method call across moved caches.
The [measurements](DEPENDENCY_INJECTION.md#service-binding-measurements) include mixed containers and cold compilation.

[Tagged service locators](DEPENDENCY_INJECTION.md#tagged-service-locators) now inherit reference names at consecutive integer keys in Rust.
PHP keeps wrapper construction, key conversion, collisions and sorting.
The [controller check](integration/di-locator-tags.php) exercises both tagged and inline locators after moving the application cache.
The [measurements](DEPENDENCY_INJECTION.md#locator-tag-measurements) cover the pass, compilation and cached requests.

[Decorator tag transfer](DEPENDENCY_INJECTION.md#decorator-tag-transfer) preserves keep-list order and role collisions. The [40 workloads](DEPENDENCY_INJECTION.md#decorator-tag-measurements) improved over pinned PHP with and without preload. Five of eight first PHP-FPM calls took longer.

[Service decorators](DEPENDENCY_INJECTION.md#service-decorator-order) now use Rust for stable priority sorting and nested tag dependencies.
The native argument scan identifies a direct first reference to `.inner` and unchanged trees.
PHP still collects explicit ordering constraints and handles alias changes, tag writes and callback effects.
The [controller](integration/di-decorator-order.php) and [measurements](DEPENDENCY_INJECTION.md#decorator-measurements) cover compiled chains and resets.

[Service and resource tags](DEPENDENCY_INJECTION.md#service-and-resource-tags) now use a live Rust scan for ordinary definitions and literal resource classes.
PHP retains tag usage tracking, dynamic class resolution, reflection and error handling.
The [catalog controller](integration/di-tagged-services.php) checks mutations between lookups.
See the [query and compilation measurements](DEPENDENCY_INJECTION.md#tag-lookup-measurements) for the scope of the gains.

[Tagged iterators](DEPENDENCY_INJECTION.md#tagged-iterator-order) use Rust for ordinary unindexed rows and stable ordering of integer and integral string priorities.
For [tagged references](DEPENDENCY_INJECTION.md#tagged-service-references), Rust selects plain, typed and named entries in the same pass. Zend initializes standard objects for loaded classes. PHP keeps autoloading, reflection, defaults, custom comparators, constraints and alternate constructors.
All 24 [repeated pass cases](DEPENDENCY_INJECTION.md#tagged-reference-measurements) improved against PHP and the preceding extension. The first call without preload remains slower than the preceding extension in some cases.
The [compiled controller](integration/di-tagged-order.php) checks repeated lazy services and exclusions.
The [JIT regression check](integration/tagged-order-constraints.php) exercises long priority chains in both directions.

[Before and after constraints](DEPENDENCY_INJECTION.md#before-and-after-constraints) now use iterative Rust graph traversal and priority propagation for ordinary string IDs.
PHP keeps cycle paths, conflicting-priority diagnostics and custom namespace functions.
A [controller](integration/di-order-constraints.php) checks ordering through an alias in a moved container.
All 16 repeated measurements improved. The [first sort of four services](DEPENDENCY_INJECTION.md#first-and-second-calls) remains slower than pinned PHP.

[Factory and variable names](DEPENDENCY_INJECTION.md#generated-factory-and-local-variable-names) now use Rust for ordinary service IDs, method collisions and reserved locals.
PHP owns the maps, counter and generated source. The [cache check](integration/di-dumper-names.php) compares single and split caches before running both after a directory move.
The [measurements](DEPENDENCY_INJECTION.md#dumper-measurements) separate repeated dumps from the first dump in a fresh process.

[Inherited method names](DEPENDENCY_INJECTION.md#inherited-method-names) now use Rust to check which factory names the base class reserves.
[Reflection checks](integration/di-inherited-methods.php) cover overrides and fallback. The [measurements](DEPENDENCY_INJECTION.md#method-table-measurements) include full repeated dumps.
The [first PHP-FPM dump](DEPENDENCY_INJECTION.md#initial-dump-with-inherited-methods) still costs more than pinned PHP at four services.

[Container aliases](DEPENDENCY_INJECTION.md#generated-alias-map) now use Rust to follow chains and emit rows for the generated constructor.
The [controller](integration/di-alias-controller.php) resolves the same service through two public aliases after moving the compiled cache.
[Repeated dumps](DEPENDENCY_INJECTION.md#alias-map-measurements) improved at four and 64 services. The [first PHP-FPM dump](DEPENDENCY_INJECTION.md#first-dump-with-service-aliases) still takes longer at four.

[Method and file maps](DEPENDENCY_INJECTION.md#generated-method-and-file-maps) now use Rust to select public factories, reserve names and emit rows.
Two [controllers](integration/di-factory-controller-maps.php) alternate between the compiled class and a service file after moving the cache.
[Repeated dumps](DEPENDENCY_INJECTION.md#factory-map-measurements) improved at all four measured sizes. The [first dump](DEPENDENCY_INJECTION.md#first-dump-with-public-factories) remains slower in some small containers.

[Synthetic and removed IDs](DEPENDENCY_INJECTION.md#synthetic-and-removed-service-ids) now use Rust for selection and emission. PHP keeps sorting and observable application calls.
A [controller](integration/di-service-ids-controller.php) checks that a removed private service cannot be replaced and a synthetic context must be supplied after every reset.
[Repeated dumps](DEPENDENCY_INJECTION.md#service-id-measurements) improved at all four sizes. The [first PHP-FPM dump](DEPENDENCY_INJECTION.md#first-dump-with-synthetic-services) remains slower at four services.

[Private service construction](DEPENDENCY_INJECTION.md#private-service-construction) now uses Rust for the decision to generate a direct constructor or a separate factory on ordinary definitions. PHP resolves references, custom getters and exports that may call user code.
[Two controllers](integration/di-trivial-instance-controller.php) verify sharing and release of private dependencies with both cache layouts.
[Repeated dumps](DEPENDENCY_INJECTION.md#private-service-measurements) and first PHP-FPM dumps were faster at all measured sizes. [First CLI dumps](DEPENDENCY_INJECTION.md#first-dump-with-shared-private-services) including class loading still cost more with four private services.
[Class literals](DEPENDENCY_INJECTION.md#class-literals) now use Rust for ordinary quoted names after the first successful conversion. PHP handles dynamic expressions and diagnostics.
[Inline definition traversal](DEPENDENCY_INJECTION.md#inline-definition-traversal) now counts shared definitions and resolved service references in Rust. PHP retains live storage, overridden methods, lazy proxies and namespace callbacks.
[Inline variables](DEPENDENCY_INJECTION.md#inline-variables) now select shared targets and skip redundant references in Rust. PHP still emits the assignments and handles live callbacks and circular construction.
[Service calls](DEPENDENCY_INJECTION.md#service-call-expressions) now resolve aliases, render synthetic and optional dependencies and reuse reserved factory names in Rust. PHP retains constructor expressions, name allocation and application callbacks.
[Constructor arguments](DEPENDENCY_INJECTION.md#constructor-arguments) now cover positional and named arguments, nested arrays and common references for constructors, factories and setters. PHP handles interpolation, user code and ambiguous parameter matches.
[Instance expressions](DEPENDENCY_INJECTION.md#instance-expressions) now assemble constructors and static factories from cached class names. Inlined definitions reuse their assigned variables when available.
[Service setup](DEPENDENCY_INJECTION.md#service-setup) generates property writes, setters, replacement methods and array configurators in Rust. The controller test exercises their order in both cache layouts.
[Optional service conditions](DEPENDENCY_INJECTION.md#optional-service-conditions) now collect, deduplicate and render initialization and availability checks in Rust. PHP joins the expressions at the original namespace call site.
[Object factories](DEPENDENCY_INJECTION.md#object-factories) now reuse the receiver logic of object configurators for service references and local definitions. PHP keeps method validation, the argument join and the fallback.
[Circular services](DEPENDENCY_INJECTION.md#circular-services) now emit the shared assignment on the final wither in Rust. The cleanup guard now uses the service accessor renderer. PHP handles retries after a failed setup.
[Method calls through reflection](DEPENDENCY_INJECTION.md#method-calls-through-reflection) keep independent PHP namespace bindings for closures. Ordinary service setup uses the native batch renderer.
[Service blocks](DEPENDENCY_INJECTION.md#service-blocks) now use Rust for indentation in four paths. Reflected wrappers keep PHP namespace resolution with the tracing JIT.
[Function checks](DEPENDENCY_INJECTION.md#function-checks-during-service-generation) now look up each required name once per batch. The first dump of a small container under PHP-FPM still needs work.
[Service accessors](DEPENDENCY_INJECTION.md#service-accessors) now use Rust to select the public or private array and generate cleanup guards for services shared before setup. The first dump of a small container under PHP-FPM still needs optimization.
[Argument emission](DEPENDENCY_INJECTION.md#argument-emission) now stops writing bytes when PHP must bind a dumper function. The writer still checks the remaining arguments and their total size. Small first dumps in PHP-FPM remain slower than pinned PHP.
[Service tag enumeration](DEPENDENCY_INJECTION.md#listing-service-tags) now uses a single Rust scan for each list. PHP handles custom getters and lazy definitions. All 92 [repeated calls](DEPENDENCY_INJECTION.md#service-tag-measurements) improved over PHP with and without compiler preload. The first scan of a small builder can still cost more than PHP.
[Service ID enumeration](DEPENDENCY_INJECTION.md#listing-service-ids) now preserves both sets of duplicate positions in Rust. PHP handles custom definition getters and property hooks. All 52 [repeated calls](DEPENDENCY_INJECTION.md#service-id-listing-measurements) improved in both preload modes. The first lookup in a runtime container with zero or one loaded service still costs more than PHP.
[Bulk definition registration](DEPENDENCY_INJECTION.md#registering-definitions-in-bulk) now shares the Rust collision checks used by aliases. PHP keeps setter callbacks, error order and resets. All 48 [addition, reset and compilation cases](DEPENDENCY_INJECTION.md#bulk-definition-measurements) improved against PHP in both preload modes.
[Service alias imports](DEPENDENCY_INJECTION.md#importing-service-aliases) now use Rust to check IDs and select array union, ordered writes or the original setters. All 48 [import and compilation cases](DEPENDENCY_INJECTION.md#alias-import-measurements) improved against PHP in both preload modes.
[Service definition imports](DEPENDENCY_INJECTION.md#importing-service-definitions) now use Rust to distinguish new services from ordinary replacements and operations that can run PHP callbacks. All 48 [merge and compilation cases](DEPENDENCY_INJECTION.md#definition-import-measurements) improved against PHP in both compiler preload modes.
[Tracked definitions](DEPENDENCY_INJECTION.md#tracking-lazy-definitions) now use Rust to select one resource visit at a time. PHP keeps reflection callbacks and traversal when visits are frequent. All 40 [tracking and compilation cases](DEPENDENCY_INJECTION.md#lazy-definition-measurements) improved against PHP with and without compiler preload. Small and densely lazy workloads sometimes cost more than the previous extension.
[Finalization](DEPENDENCY_INJECTION.md#finalizing-private-services-and-aliases) now processes private definitions and aliases in Rust, preserving the first occurrence of each ID. PHP retains callbacks and parameter resolution. All 30 [compilation cases](DEPENDENCY_INJECTION.md#finalization-measurements) improved against PHP with and without compiler preload. Full compiler gains against the preceding extension remain within measurement noise.
[Private service flags](DEPENDENCY_INJECTION.md#private-service-flags-in-rust) now use one Rust writer for compilation and dumping. Existing PHP entry points remain unchanged. The [quality suite](tests/test_zend_bridge.py) checks the remaining C source size as the port proceeds.
[Compiler pass resources](DEPENDENCY_INJECTION.md#compiler-pass-resources) now use a Rust plan to select repeated interface and parent files while preserving registration order and the final metadata refresh.
[Unshared factories](DEPENDENCY_INJECTION.md#unshared-factories) now use Rust to emit the public or private key and generate a closure that creates a fresh object per call.
[Constructor and factory buffers](DEPENDENCY_INJECTION.md#constructor-and-factory-buffers) now validate initial targets without allocating and append class names to the expression buffer on subsequent calls.
[Lazy proxy factories](DEPENDENCY_INJECTION.md#lazy-proxy-factories) now use Rust for ghosts, direct proxies and wrappers with ordinary interface tags. PHP retains autoloading, custom dumpers and class bodies.
[Service headers](DEPENDENCY_INJECTION.md#service-headers) now use Rust for named class services, including split factories, lazy parameters and hot tags. PHP still resolves placeholders and reserves new names.
[Constructor tables](DEPENDENCY_INJECTION.md#constructor-tables) share one definition scan for synthetic IDs, method factories and file factories. Rust reserves names for deprecated aliases between methods and files. PHP handles custom lookups and late mutations.
[Preload classes](DEPENDENCY_INJECTION.md#preload-classes) now collect tagged names, declared classes and nested factory classes in Rust. PHP retains autoloading, errors and custom getters.
[Service includes](DEPENDENCY_INJECTION.md#service-includes) now generate the service, proxy and shared loader blocks in Rust. PHP resolves the file expressions and calls explicit getters.
[Proxy candidates](DEPENDENCY_INJECTION.md#proxy-candidates) now use Rust for per-service checks and for skipping the initial group of eager services. PHP keeps the callback order and by-reference ghost flag.
[Instance sharing](DEPENDENCY_INJECTION.md#instance-sharing) now selects the assignment and generates the reentry guard in Rust. PHP rechecks cycles after argument resolution. The first isolated dump still needs work on small containers.
[Instance statements](DEPENDENCY_INJECTION.md#instance-statements) assemble cached constructors and static factories in Rust. PHP still resolves directory-dependent paths, first exports, callbacks and ghosts.
[Relative paths](DEPENDENCY_INJECTION.md#relative-paths) use the active dump directory and cached PHP fragments. First exports, custom functions and Windows path replacement stay in PHP.
[Simple root services](DEPENDENCY_INJECTION.md#simple-root-services) use one Rust traversal to decide whether the service needs setup. References that need assignments, lazy services and custom getters keep the existing traversal.
[Function calls](DEPENDENCY_INJECTION.md#function-calls) reuse the statement writer for cached function factories. String configurators keep their original spelling. PHP handles expression factories and first exports.
[Special factories](DEPENDENCY_INJECTION.md#special-factories) generate single-element projections, ordinary current calls on lists and cached first-class callables. PHP retains parameter substitutions, nonstandard keys, expression factories and lazy proxy generation.
[Dynamic factories](DEPENDENCY_INJECTION.md#dynamic-factories) generate calls on variables, known services and mapped definitions. The same writer supports first-class methods and invokable services. PHP handles custom receivers, missing services and lazy closures.
[References in root services](DEPENDENCY_INJECTION.md#references-in-root-services) reuse the inline variable decision to avoid a second traversal of constructor and factory arguments. Setup and lazy closures preserve PHP ordering.
[Parameter interpolation](DEPENDENCY_INJECTION.md#parameter-interpolation-in-generated-php) scans whole names and exported text in Rust. PHP resolves parameters in source order and preserves environment expansion and custom callbacks.
[Constructor and factory checks](DEPENDENCY_INJECTION.md#reusing-the-first-constructor-and-factory-checks) can be reused after PHP reaches the original call sites. The argument writer borrows the resolved definition for one call.
[Eager service classes](DEPENDENCY_INJECTION.md#eager-service-classes) use Rust for literal class validation and export. The first dump of small containers can still take longer than PHP.
[Circular references during compilation](DEPENDENCY_INJECTION.md#circular-references-during-compilation) use an iterative Rust traversal of the live service graph. PHP keeps the exception, deferred state and custom getters.
[Service reference analysis](DEPENDENCY_INJECTION.md#service-reference-analysis) plans one root in Rust and [connects its original references](DEPENDENCY_INJECTION.md#building-service-reference-graphs) to the live PHP graph. Custom arguments, expressions and changed snapshots keep the PHP traversal.
[Unused service removal](DEPENDENCY_INJECTION.md#unused-service-removal) follows public roots and private dependencies in Rust. PHP handles callbacks, removal, environment accounting and logs.
[Alias replacement](DEPENDENCY_INJECTION.md#alias-replacement) orders aliases and locates reference changes in Rust. PHP updates the container and logs each replacement before the next lookup.
[Required service references](DEPENDENCY_INJECTION.md#required-service-references) are checked against live definitions and aliases in Rust. PHP keeps parent container lookups, locator attribution and exceptions.
[Service inlining](DEPENDENCY_INJECTION.md#service-inlining) uses Rust to evaluate incoming edges and identify unchanged rounds. PHP keeps the graph updates and callbacks.
[Service subscriber resolution](DEPENDENCY_INJECTION.md#service-subscriber-resolution) uses Rust to locate ordinary container references. PHP owns the scope of each locator and the writes to the definition.
[Subscriber registration](DEPENDENCY_INJECTION.md#subscriber-registration) checks subscriber types and candidate names in Rust. PHP runs the subscriber callback and builds the locator.
[Hot path propagation](DEPENDENCY_INJECTION.md#hot-path-propagation) uses an iterative Rust traversal to select tags to add or remove. PHP applies them and keeps the observable callback order.
[Preload exclusions](DEPENDENCY_INJECTION.md#preload-exclusions) use a Rust walk from public services and direct public alias targets. PHP preserves repeated tags and observable callbacks.
[Tagged iterator resolution](DEPENDENCY_INJECTION.md#tagged-iterator-resolution) now uses a resumable Rust walk. PHP handles live tags, custom callbacks and their effects on later services.
[Tagged class map resolution](DEPENDENCY_INJECTION.md#tagged-class-map-resolution) shares the Rust walk with tagged iterators. Rust ranks unconstrained resources and Zend inserts the first class for each PHP key.
[Compiler parameter resolution](DEPENDENCY_INJECTION.md#compiler-parameter-resolution) uses a resumable Rust walk and preserves PHP scalar types. Dynamic keys, environment values and user callbacks stay in PHP.
[Required methods and properties](DEPENDENCY_INJECTION.md#required-methods-and-properties) use native selection for autowired services and inherited attributes. PHP applies priorities and checks visibility.
[Lazy proxy resolution](DEPENDENCY_INJECTION.md#lazy-proxy-resolution) checks live targets in Rust. PHP validates types and defines the proxy. The [measurements](DEPENDENCY_INJECTION.md#lazy-proxy-measurements) include complete compilations with 4, 64 and 256 consumers.
[Removal passes](DEPENDENCY_INJECTION.md#abstract-definitions-and-private-aliases) select abstract definitions and private aliases in Rust. PHP retains observable environment accounting and logging. The [measurements](DEPENDENCY_INJECTION.md#removal-measurements) include a small remaining cost relative to the previous pass on four private aliases.
[Conditional service removal](DEPENDENCY_INJECTION.md#missing-dependencies) validates tags and follows live dependencies in Rust. PHP handles autoloading, diagnostic messages and recursive removal. See the [measurements](DEPENDENCY_INJECTION.md#missing-dependency-measurements) for forward and reverse dependency chains.
[Processor type registration](DEPENDENCY_INJECTION.md#processor-type-registration) keeps PHP callbacks and parses type lists in Rust. The [measurements](DEPENDENCY_INJECTION.md#processor-type-measurements) separate first compilation, repeated builds and compiler preload. First compilation and invalid unions still need work.
[Configuration placeholder validation](DEPENDENCY_INJECTION.md#configuration-placeholder-values) uses Rust for ordinary parameter snapshots, processor fixtures and nested default chains. PHP retains extension callbacks, registration and cleanup. All 15 [pass measurements](DEPENDENCY_INJECTION.md#configuration-placeholder-measurements) improved with and without compiler preload.
[Decorator stack resolution](DEPENDENCY_INJECTION.md#decorator-stack-resolution) uses Rust for discovery, nested parent IDs and cycle paths. PHP retains cloning, tag decorators and service mutations. All 18 [pass measurements](DEPENDENCY_INJECTION.md#decorator-stack-measurements) improved with and without compiler preload.
[Inline service attributes](DEPENDENCY_INJECTION.md#inline-service-attributes) use Rust for definition traversal and argument selection. PHP instantiates attributes and registers nested services. All 24 [pass measurements](DEPENDENCY_INJECTION.md#inline-service-measurements) improved with and without compiler preload.
[Decorator attributes](DEPENDENCY_INJECTION.md#decorator-attributes-and-composer-discovery) use Rust to select definitions, group attributes and normalize constraints. [Composer resource discovery](DEPENDENCY_INJECTION.md#composer-resource-discovery) filters the current class list in Rust. All 24 [pass measurements](DEPENDENCY_INJECTION.md#decorator-attribute-measurements) improved with and without compiler preload.
[Tag decorators](DEPENDENCY_INJECTION.md#tag-decorators) use Rust for missing target behavior and snapshot reuse. The [measurements](DEPENDENCY_INJECTION.md#tag-decorator-measurements) compare 24 full passes with and without preload and 14 service and resource lookups.
[Callable services](DEPENDENCY_INJECTION.md#callable-services) use Rust for discovery, rule precedence and scalar tag checks. PHP retains callbacks, alias registration and lazy closures. All 36 [measurements](DEPENDENCY_INJECTION.md#callable-service-measurements) improved against pinned PHP with and without compiler preload.
[Factory builder cycles](DEPENDENCY_INJECTION.md#factory-builder-cycles) use Rust to follow named and inlined services, including aliases and deferred references. All 30 [measurements](DEPENDENCY_INJECTION.md#factory-builder-measurements) improved against pinned PHP with and without compiler preload.
[Automatic aliases](DEPENDENCY_INJECTION.md#automatic-aliases) select targets in Rust while PHP applies changes in tag order. All 30 [measurements](DEPENDENCY_INJECTION.md#automatic-alias-measurements) improved against pinned PHP with and without compiler preload.
[References to private services](DEPENDENCY_INJECTION.md#references-to-private-services) keep deprecation notices on direct lookups and redirect injected references. All 30 [measurements](DEPENDENCY_INJECTION.md#private-reference-measurements) improved against pinned PHP with and without compiler preload.
[Definition errors](DEPENDENCY_INJECTION.md#definition-errors) preserve the order of blocking errors and defer failures until service lookup when allowed. All 30 [measurements](DEPENDENCY_INJECTION.md#definition-error-measurements) improved against pinned PHP with and without compiler preload.
[Extensions that implement compiler passes](DEPENDENCY_INJECTION.md#extensions-that-implement-compiler-passes) keep explicit priorities and preserve callback lifetimes. All 25 [measurements](DEPENDENCY_INJECTION.md#extension-pass-measurements) improved against pinned PHP with and without compiler preload.
[Restoring services after loading extensions](DEPENDENCY_INJECTION.md#restoring-services-after-loading-extensions) preserves bundle callbacks and the precedence of application services. The 16 [merge measurements](DEPENDENCY_INJECTION.md#extension-merge-measurements) improved with and without compiler preload.
[Environment variables in overwritten services](DEPENDENCY_INJECTION.md#environment-variables-in-overwritten-services) preserve PHP object lifetimes and environment counts. All 16 [measurements](DEPENDENCY_INJECTION.md#override-scan-measurements) improved against pinned PHP with and without compiler preload.
[Resolving service arguments](DEPENDENCY_INJECTION.md#resolving-service-arguments) preserves callback order when a factory or deprecation changes a later value. The 24 [warm workloads](DEPENDENCY_INJECTION.md#service-argument-measurements) improved against pinned PHP with and without compiler preload.
[Service publication](DEPENDENCY_INJECTION.md#service-publication-after-method-calls) now uses the same Rust scan for runtime creation and the dumper's sharing decision. All 24 [construction workloads](DEPENDENCY_INJECTION.md#service-publication-measurements) improved against pinned PHP with and without compiler preload.
[Constructor argument keys](DEPENDENCY_INJECTION.md#constructor-argument-keys) now preserve argument order and duplicate handling for constructors and factories. All 24 [workloads](DEPENDENCY_INJECTION.md#constructor-key-measurements) improved against pinned PHP with and without compiler preload.
[Factories and configurators](DEPENDENCY_INJECTION.md#factory-and-configurator-targets) now use Rust for ordinary callable pairs, declared targets and literal argument checks. The 24 [creation workloads](DEPENDENCY_INJECTION.md#factory-and-configurator-measurements) improved against pinned PHP with and without compiler preload.
[Runtime service locators](DEPENDENCY_INJECTION.md#runtime-service-locators) build deferred argument pairs and type maps with [shared Rust code](DEPENDENCY_INJECTION.md#building-locator-maps-in-rust). Both sets of 24 [paired comparisons](PERFORMANCE.md#container-runtime-locators) improved against PHP. A separate three-way comparison measured a small loss on a preloaded sparse map.
[Expression factory arguments](DEPENDENCY_INJECTION.md#expression-factory-arguments) use the shared reference reader for ordinary and frozen bags. The 24 [factory cases](PERFORMANCE.md#container-expression-factories) improved in both modes against PHP. PHP handles parsing, evaluation and custom providers.
[Service locator dumps](DEPENDENCY_INJECTION.md#service-locator-dumps) read the same checked reference slots when rendering service and type maps. The 36 [map cases and six complete dumps](PERFORMANCE.md#container-locator-dumps) improved in both modes against PHP.
[Rewindable service iterators](DEPENDENCY_INJECTION.md#rewindable-service-iterators) now generate ordered yields and conditional counts in Rust. All 36 [iterator cases and six complete container dumps](DEPENDENCY_INJECTION.md#iterator-dump-measurements) improved against PHP with and without compiler preload.
[Service closure dumps](DEPENDENCY_INJECTION.md#service-closure-dumps) emit closure attributes, return types and deferred expressions in Rust. All 36 [closure cases and six complete container dumps](DEPENDENCY_INJECTION.md#service-closure-dump-measurements) improved against PHP with and without compiler preload.
[Environment closure dumps](DEPENDENCY_INJECTION.md#environment-closure-dumps) preserve deferred lookups, default values and placeholder counters. All 36 [expression cases and six complete container dumps](DEPENDENCY_INJECTION.md#environment-closure-dump-measurements) improved against PHP with and without compiler preload.
[Tagged class map and array dumps](DEPENDENCY_INJECTION.md#tagged-class-map-and-array-dumps) preserve key order, parameter selection, service references and escaping. All 44 [array cases and six complete dumps](DEPENDENCY_INJECTION.md#class-map-dump-measurements) improved against PHP with and without compiler preload.
[Parameter expressions](DEPENDENCY_INJECTION.md#parameter-expressions) preserve dynamic lookups and ordered exports for frozen values. All 40 [parameter cases and six complete dumps](DEPENDENCY_INJECTION.md#parameter-expression-measurements) improved against PHP with and without compiler preload.
[Default parameter exports](DEPENDENCY_INJECTION.md#default-parameter-exports) generate nested arrays, enum cases and the initial dynamic flags. All 44 [export cases and six complete dumps](DEPENDENCY_INJECTION.md#default-parameter-export-measurements) improved against PHP in both preload modes.
[Static and dynamic defaults](DEPENDENCY_INJECTION.md#static-and-dynamic-parameter-defaults) now share environment handling with the closure writer. All 36 [method cases and six complete dumps](DEPENDENCY_INJECTION.md#parameter-defaults-measurements) improved against PHP in both preload modes.
[Parameter metadata](DEPENDENCY_INJECTION.md#parameter-metadata) sorts and writes deprecation tuples and required messages in Rust. All 36 [repeated method cases and six complete dumps](DEPENDENCY_INJECTION.md#parameter-metadata-measurements) improved against PHP in both preload modes.
[Container headers](DEPENDENCY_INJECTION.md#container-headers) now combine parameter metadata and the constructor opening in Rust. All 36 [header cases and 12 complete dumps](DEPENDENCY_INJECTION.md#container-header-measurements) improved against PHP for repeated calls in both preload modes.
[Expression factory dumps](DEPENDENCY_INJECTION.md#expression-factory-dumps) now render locators and skip unused scalar output in Rust. PHP still compiles provider expressions. The [first dump](DEPENDENCY_INJECTION.md#expression-factory-measurements) of a single factory remains slower than PHP even with the optional preload.
[Inline factory receivers](DEPENDENCY_INJECTION.md#inline-factory-receivers) now render nested calls, reset methods and frozen scalar arguments in Rust. All 20 [receiver cases and nine complete dumps](DEPENDENCY_INJECTION.md#inline-receiver-measurements) improved on repeated calls in both preload modes. First dumps of small containers remain slower than PHP.
Custom receiver callbacks stay in PHP. [Graph construction](DEPENDENCY_INJECTION.md#graph-construction-measurements) now preserves ordinary node and edge identity in Rust. [Alias insertion](DEPENDENCY_INJECTION.md#linking-service-aliases) resolves ordinary chains in linear time. All 24 repeated [alias cases](DEPENDENCY_INJECTION.md#alias-graph-measurements) improved in both preload modes. Cold starts for one and four aliases still trail PHP. [Graph cleanup](DEPENDENCY_INJECTION.md#clearing-service-graphs) preserves iteration order across recursive calls and exceptions. All 24 [cleanup cases](DEPENDENCY_INJECTION.md#graph-cleanup-measurements) improved in both compiler preload modes. Code generation, other compiler passes and the application performance gate remain open.

- Preserve configuration formats and resource freshness tracking.
- Port autowiring, autoconfiguration, validation and optimization passes.
- Execute application and bundle compiler passes as PHP callbacks.
- Keep mutations made by those passes visible to later native passes.
- Generate deterministic cache artifacts and test rebuilding in another directory.
- Preserve DoctrineBundle and TwigBundle extensions unchanged.

A compiler implemented in Rust may still generate PHP factory code when required for compatibility.
Do not freeze the native graph before user compiler passes finish modifying it.

Exit: original Config and DependencyInjection suites pass, one component suite at a time; cold compilation and warm-cache execution work on the pilot applications.

## Autoload compatibility and performance

Treat Composer loading as a core compatibility contract throughout the component port.
Keep PSR-4 lookup, optimized and authoritative class maps, autoload misses, callback order, exception propagation, class identity and cached-container loading compatible with existing applications.
Use the actual Composer packages from the checkout in integration tests; do not replace loader metadata or define substitute Symfony classes to make tests pass.
Exercise cold and warm loading with OPcache and repeated FPM requests.
The EventDispatcher integration gate now covers normal and authoritative Composer loading without ambiguous classes.

A future native loading path must preserve Composer's extension points and cache invalidation, including applications that generate PHP classes at runtime.
Do not introduce it before the current component gate completes.
Measure startup and autoload costs against optimized Composer with OPcache before claiming a gain; a native autoloader is not implemented yet.

## Stage 7: FrameworkBundle and application integration

Estimated effort: 3 to 5 weeks.
Dependency: the container migration complete.

- Port bundle boot, environment configuration and framework wiring.
- Preserve dev/test/prod behavior, cache commands, diagnostic commands and test-container access.
- Validate Doctrine metadata, repositories, relations, lazy loading, transactions and migrations.
- Validate Twig inheritance, filters, functions, escaping, extensions and template caching.
- Exercise unchanged Form, Security, Validator, Serializer and Messenger components where the pilot applications use them.
- Prepare versioned Composer packages without duplicate class definitions or manual vendor edits.
- Validate installation, autoload optimization, Flex recipes and extension absence behavior.

Exit: applications install from scratch and pass their original tests without changes to business code, templates or entities.

### First FrameworkBundle installation

The [production kernel](bundle-runtime/src/Kernel.php) boots FrameworkBundle, DoctrineBundle 3.4.2 and TwigBundle from a clean Composer install. Its controller uses a required property for the entity manager and a required method for Twig. Doctrine ORM 3.8.0 and DBAL 4.6.0 run on in-memory SQLite. Twig 3.32.1 renders a lazily loaded category through template inheritance, an include, an uppercase filter and HTML escaping.

The [storefront check](bundle-runtime/check.php) passed 80 requests without preload and 80 with the DI passes preloaded. The scenarios cover CRUD, a redirect, invalid input, missing resources and unsupported methods. Each process also verifies a transaction rollback. The generated production container and its factories retained their hashes and timestamps after either backend took over.

The [service reset benchmark](README.md#frameworkbundle-boot-and-service-reset) runs the same production controller with the Doctrine registry active. Across 31 paired rounds with and without preload on PHP 8.5.6, the pinned PHP checkout and native build produced identical transcripts and retained the generated container. The CLI and persistent PHP-FPM workers reloaded entities after each request. Repeated batches were faster with Rust. The first batch and boot with a compiled container were slower.

This is local integration evidence for the ongoing DI work. Native bundle wiring, the other environments, Flex recipes, migrations, versioned packages, full application suites and end-to-end performance remain open.

## Stage 8: stabilization and release

Estimated effort: 4 to 8 weeks, with findings handled throughout earlier stages.

- Run each affected component's entire original suite separately.
- Run the pilot applications' original functional tests.
- Test repeated FPM requests, object destruction, memory growth, nested callbacks and fatal-error paths.
- Extend the platform matrix deliberately; do not infer FPM or ZTS support from CLI success.
- Measure CPU time, resident memory, p50/p95 latency, throughput and cache compilation against optimized Symfony PHP.
- Include PHP OPCache and normal production cache settings in the reference.
- Document compatibility by version and publish only gains observed on reproducible workloads.
- Rehearse restoring the PHP packages and disabling the extension.

Exit: supported platforms and components have recorded passing evidence, test integrity is preserved, and installation and rollback are reproducible.

## Optional Rust library for Cargo

The local DI package has a separate Rust consumer that depends on the extracted crate by path. On macOS arm64 the example executable linked only to the system library. Running both programs with an empty environment reproduced the original output, including all 4,096 inlining cases. The prototype covers individual decisions. PHP still executes application code and manages service objects.

For a first public library, keep the decisions on service IDs, flags and ordered edges in one Rust crate with no dependency on Zend. Build the PHP extension against that same crate. Run the Rust consumer against the packaged sources in CI and compare its output with the pinned Symfony reference before each release.

The [extension manifest](Cargo.toml) currently builds a private PHP shared library. After the MVC milestone, a Cargo workspace could expose the reusable algorithms as a separate Rust library and keep the extension as a consumer of that library. The [prefix scan](src/routing/conflict.rs) illustrates the split. It accepts borrowed bytes and returns an index. The [extension](src/routing.rs) reads the PHP route data and the [matcher dumper](../src/Symfony/Component/Routing/Matcher/Dumper/CompiledUrlMatcherDumper.php) applies the regex and host constraints.

The private Cargo 0.0.48 example exercises 53 modules from the port and one additional adapter for cache literals, all without PHP. Fifty modules use the extension sources verbatim, including [factory class resolution](src/dependency_injection/factory_class.rs), [class resolution](src/dependency_injection/class_resolution.rs), [build parameters](src/dependency_injection/build_parameters.rs), [compiler pass order](src/dependency_injection/ordering.rs), [argument ordering](src/dependency_injection/argument_validity.rs), [reference validation](src/dependency_injection/reference_validity.rs), [definition validation](src/dependency_injection/validity.rs), [attribute targets](src/dependency_injection/attribute_targets.rs), [autoconfiguration](src/dependency_injection/autoconfiguration.rs), [autowiring](src/dependency_injection/autowiring.rs), [resource tracking](src/config/tracking.rs), [value normalization](src/config/normalization.rs), [child defaults](src/config/defaults.rs), [Config array decisions](src/config/arrays.rs), [Config key rules](src/config/keys.rs), [optional reference decisions](src/dependency_injection/invalid.rs), [service alias traversal](src/dependency_injection/aliases.rs), [child argument selection](src/dependency_injection/inheritance.rs), [container field selection](src/dependency_injection/export.rs), [method call selection](src/dependency_injection/calls.rs), [parameter escaping](src/dependency_injection/quoting.rs), [placeholder scanning](src/dependency_injection/placeholders.rs), [service selection](src/dependency_injection/selection.rs), [service availability](src/dependency_injection/availability.rs), [method and scheme comparisons](src/routing/acceptance.rs), [kernel event selection](src/http_kernel/events.rs), [argument conversions](src/http_kernel/coercion.rs), [default selection](src/http_kernel/defaults.rs) and [named argument binding](src/http_kernel/binding.rs). The controller cache example also uses the exact `callable_key` function and its two tests from the [metadata adapter](src/http_kernel/metadata.rs). Rust callers supply resolved names and a buffer. The extracted workspace passed 346 tests and all 49 examples. The factory example borrows the service class and method to resolve a missing receiver. The class resolution example selects only the service that needs a name check. The build parameter example borrows entries whose names begin with a dot. The compiler example keeps the merge pass first and compares priorities within each phase. The argument example accepts a constructor with a named option and flags a method with a positional argument after a name. The reference example detects a repository that became abstract between two checks. The validity example checks a public controller and leaves its name for the container to resolve. The attribute example resolves an alias and lists the missing cache keys in insertion order. The autoconfiguration example restores registration order and prioritizes tags by type depth. The autowiring example orders a pair of interface names and parses a dashed target. The consumer also checks the result after an alias is removed. The resource example builds a reflection cache key from the class and timestamp and interprets a cached decision. The normalization example chains two replacements and recognizes a keyed row with a single remaining value. The configuration defaults example distinguishes an explicit null from a missing key. The array example selects a list conversion and distinguishes direct assignments from recursive child merges. The configuration example renames a dashed key and preserves a conflicting name. The percent helpers borrow unchanged input and return an owned byte buffer for replacements. A consumer can distinguish an explicit null, a missing position and a default that needs PHP reflection. A separate application used the unpacked Cargo package offline. The prototype has no registry release or stable public API.

A separate private Cargo example now reuses 56 DI modules byte for byte, including [tagged iterators](src/dependency_injection/tagged_iterators.rs), [preload exclusions](src/dependency_injection/no_preload.rs), [hot path propagation](src/dependency_injection/hot_path.rs), [subscriber registration](src/dependency_injection/subscriber_registration.rs), [autowiring](src/dependency_injection/autowiring.rs), [service subscriber resolution](src/dependency_injection/service_subscribers.rs), [service inlining](src/dependency_injection/inline_services.rs), [required service references](src/dependency_injection/required_references.rs), [alias replacement](src/dependency_injection/alias_replacement.rs), [unused service removal](src/dependency_injection/unused_definitions.rs), [service reference analysis](src/dependency_injection/reference_analysis.rs), [reference graph traversal](src/dependency_injection/reference_cycles.rs), [eager service classes](src/dependency_injection/service_classes.rs), [parameter interpolation](src/dependency_injection/dumper_text.rs), [dynamic factories](src/dependency_injection/dynamic_factories.rs), [special factories](src/dependency_injection/special_factories.rs), [function calls](src/dependency_injection/function_calls.rs), [simple root services](src/dependency_injection/simple_roots.rs), [definition validation](src/dependency_injection/validity.rs), [relative paths](src/dependency_injection/relative_paths.rs), [instance statements](src/dependency_injection/instance_statements.rs), [instance sharing](src/dependency_injection/instance_sharing.rs), [proxy selection](src/dependency_injection/proxy_candidates.rs), [service includes](src/dependency_injection/service_includes.rs), [preload classes](src/dependency_injection/preload_classes.rs), [constructor tables](src/dependency_injection/factory_tables.rs), [service headers](src/dependency_injection/service_headers.rs), [proxy factories](src/dependency_injection/proxy_factories.rs), [compiler pass resources](src/dependency_injection/pass_resources.rs), [private constructor selection](src/dependency_injection/trivial_instance.rs), [class literals](src/dependency_injection/literal_class.rs), [inline definitions](src/dependency_injection/inline_graph.rs), [temporary variables](src/dependency_injection/inline_variables.rs), [service calls](src/dependency_injection/service_calls.rs), [constructor arguments](src/dependency_injection/constructor_arguments.rs), [instance expressions](src/dependency_injection/instance_expressions.rs), [service setup](src/dependency_injection/service_setup.rs), [optional service conditions](src/dependency_injection/service_conditionals.rs), [object factories](src/dependency_injection/object_factories.rs), [circular services](src/dependency_injection/circular_services.rs), [service blocks](src/dependency_injection/service_blocks.rs), [function checks](src/dependency_injection/dumper_builtins.rs), [service accessors](src/dependency_injection/service_accessors.rs) and [unshared factories](src/dependency_injection/unshared_factories.rs). The Rust caller supplies a closure to resolve function names, so the checks can run without a PHP installation. A separate consumer of the package produced the same assignments and reentry guards as the extension for 1,024 inputs with both release and debug PHP. An independent Rust project using the packaged library generated 1,024 constructor and factory statements with path arguments. The bytes matched pinned PHP and the extension on release and debug PHP. A second consumer generated 1,024 function factory bodies. Half used a configurator. Both PHP implementations matched these bytes on release and debug PHP, including the minimum and maximum 64-bit integers. The special factory consumer generated 1,280 statements for a single value, a list, a function and two forms of a static method. Both PHP paths matched and the generated code ran on release and debug PHP without the extension. The dynamic factory consumer generated 1,280 statements for local variables, service references and invokable services. They matched both PHP paths byte for byte and each ran without the extension on release and debug PHP. A second consumer compared 1,024 root decisions with release and debug PHP. All matched, with 257 direct returns, 257 services with setup and 510 requests for full traversal. A third consumer read 49,175 strings and their PHP exports. The complete parameter names and the sequence of literals and embedded names matched both release and debug PHP. A standalone Rust consumer compared 1,024 constructor and factory binding decisions against both PHP builds, including invalid prefixes and method names. All decisions matched. The standalone consumer also matched both PHP builds on 1,350 service class inputs. It produced 980 literal exports and delegated 370 inputs to PHP. A program linked against the extracted Cargo package reproduced the checked services, deferred membership, path and cycle start for 12,288 graphs with no PHP runtime. A Rust consumer of the extracted library reproduced the ordered edge flags of 4,096 PHP inputs with resolved service IDs. A separate program using the extracted library retained the same services as both PHP builds in 4,096 graphs. An independent Rust consumer matched the chosen alias, reference targets and replacement count in 4,096 PHP inputs. A standalone Rust program reproduced reference checks and suggestions for 4,096 inputs compared with both PHP builds. A separate Cargo consumer matched PHP on 4,096 service inlining configurations, including shared identity and definition removal. The same package matched both PHP builds on 4,096 subscriber argument and locator combinations. A separate consumer matched 4,096 type and alias combinations against PHP subscriber registration. The Rust consumer also matched PHP on 4,096 hot path graphs and 4,096 preload graphs. A separate consumer matched PHP on 4,096 iterator graphs. The library, binary and 273 tests ran offline with `memchr` and `itoa` cached locally. A Rust application using the extracted Cargo package generated 640 service, proxy and shared loader blocks and their additional file keys. The output matched the original PHP loops and the extension on release and debug builds. A separate Rust application used the packaged library to collect preload names from tags, a service class and a string factory. All 512 lists matched pinned PHP and the extension on release and debug builds, including duplicate tags and non-UTF-8 identifiers. The consumer checked the compiler pass plan across an application pass and generated 512 additional constructor calls with signed integer limits. They matched pinned PHP and the extension on release and debug PHP. A separate Cargo consumer used the extracted package without PHP or Zend. It generated 512 unshared factories matching both PHP implementations on release and debug builds. Each build ran those factories without the extension and created 1,024 distinct instances across public and private entries. The consumer also produced 512 indented assignments to public and private services. The output matched pinned PHP and the extension byte for byte on release and debug builds. A consumer of the extracted package produced 512 constructor and static factory expressions. All matched both pinned PHP and the extension byte for byte, including quoted titles, named arguments and 64-bit integer limits. Executing that output in a PHP fixture produced 256 pages through the constructor and 256 through the static factory with one shared catalog. The fixture ran on both release and debug PHP without the extension. The same consumer generated 512 setup blocks that matched pinned PHP and the extension. Each ran twice on release and debug PHP, with the tenant initialized and absent. All 1,024 runs per build called the configurator and exactly 512 called the conditional setter. For object factories the package produced 512 calls matching both PHP paths. Each ran with six services already present and again with them supplied on first use, on release and debug PHP. The caller provides service names, definition identities and traversal order. The example remains local and has no registry release.

- Keep one implementation of each portable algorithm and test it from a Rust application without PHP installed.
- Keep PHP objects, autoloading, callbacks and exception handling in the extension and the PHP adapters. Existing applications still install Symfony through Composer and load the extension. Doctrine and Twig stay in PHP.
- Verify the packaged library with a separate Cargo consumer and repeat the unchanged Symfony tests and benchmarks against the extension. Decide on a public API, supported Rust versions and a release policy before publishing to a registry.

## Optional development diagnostics

Explore an opt-in CLI or profiler report that suggests more precise types, suitable immutable data and narrower mutable service state while keeping PHP and Symfony behavior unchanged.
Recommendations must have a concrete explanation or measurement, be suppressible per rule, and distinguish static findings from runtime observations.
Do not inject notices into HTTP responses, change exception behavior, enforce Rust ownership rules on PHP values or require application changes.
Keep diagnostics disabled by default and separate from compatibility and performance validation.
This is a future extension after the current EventDispatcher work, not an implemented feature or a requirement of the MVC milestone.

## v0 planning update on December 22, 2026

For planning purposes, v0 means an installable preview of the [MVC milestone with native DI](#first-milestone-mvc-with-a-native-dependency-injection-container) on the pinned 8.3 branch. The estimate assumes sustained work at the recent pace, the current PHP and Linux test matrix, and PHP implementations of Doctrine and Twig. Compatibility with complete API Platform or Sylius applications requires separate evidence.

The branch reached 354 commits after the reference at [fbadada88d](https://github.com/taciclei/symfony/commit/fbadada88d80cf659b6f32a222a84fa7fcdd4ae6). Of the 142 changes since the December 20 estimate, 85 concerned DI, 36 Routing, 10 HttpKernel and seven Config. The [shop pilot](mvc-runtime/shop.php) now exercises CRUD, validation, redirects and persistence with a generated container. The [cache comparison](tools/test-cached-controller.py) also checks both directions of cache reuse across PHP and the extension. The earlier projection allowed several weeks just to reach the HTTP pilot.

At that revision 23 of the 50 distinct pass classes instantiated by [PassConfig](../src/Symfony/Component/DependencyInjection/Compiler/PassConfig.php) had changes relative to the baseline. This file count identifies areas still to inspect. Each pass has its own scope and integration cost. That pilot wired its own services. The subsequent [FrameworkBundle installation](#first-frameworkbundle-installation) now exercises the real bundle extensions.

On December 23, [db3b884b3d](https://github.com/taciclei/symfony/commit/db3b884b3d4e3d373fb90649039949f4ff9a2f50) reached 418 commits after the reference. Changes now touch 49 of those 50 pass classes. The remaining [iterator pass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveTaggedIteratorArgumentPass.php) already delegates to [shared ordering logic](../src/Symfony/Component/DependencyInjection/Compiler/PriorityTaggedServiceTrait.php) with native helpers. This count measures files touched. It cannot establish feature coverage or predict the remaining effort. The [first storefront measurements](README.md#first-storefront-measurements) still show lower serial throughput and higher worker RSS, so the planning range remains unchanged.

| Work still required | Planning allowance |
| --- | ---: |
| Finish the native container paths needed by the pilot, including configuration, dynamic factories, callbacks, code generation and small cold dumps | 3–5 weeks |
| Complete the FrameworkBundle integration beyond the production pilot, validate installation in existing applications and pass the component performance and Linux lifecycle gates | 3–5 weeks |
| **Installable MVC preview** | **6–10 weeks, February 2 to March 2, 2027** |
| Stabilize the platform matrix, investigate remaining regressions and rehearse rollback | 4–8 additional weeks |
| **First validated core release** | **10–18 weeks, March 2 to April 27, 2027** |

These are working estimates from the earlier revision. Reassess them after validating cold container performance and the remaining application scenarios. Any remaining correctness or performance failures keep the relevant gate open.

## Routes answered in Rust

This optional track belongs to the [application server](server/README.md#routes-in-rust). It lets an application answer a few busy public routes without PHP, while Symfony keeps every other route. It does not count as component coverage.

1. First local trial: path parameters, request bodies, a fallback to PHP and a comparison with Laravel Rust. Done.
2. Shared database connections and a guide for blocking work. Done with `Connections`.
3. An optional check of a token before a route answers. Done with `Server::check()`. Requests that need a session go to PHP.
4. A command that reports Rust routes hiding a Symfony route. Done with `--check-routes`.

## Initial schedule

The initial estimate was roughly 7 to 12 months of sustained work for a first validated core. Integration work and broader compatibility can extend it.
Re-estimate again after the first real application passes.
The original broader 7.4 estimates are not measurements of this 8.3 fork.

The first HTTP pilot may retain the PHP container while DI is being ported; it does not satisfy the first MVC and DI milestone.
Keep source audits, implementation coverage and runtime validation as separate progress measures.

### Remaining effort after the HTTP component checks

As of December 20, 2026, the branch has 212 commits through `56490b7270` since December 8. They include 138 HttpFoundation changes, 42 CI changes, 17 EventDispatcher changes, 12 Routing changes and three tooling and planning changes. Eight dates show activity. Several commits optimize the same operation. Routing still needs imports, candidate selection, URL generation and compilation. Keep the current estimate until the first application check gives us a basis to revise it. DI runtime and compilation with Config account for 9 to 15 weeks of the total.

| Remaining work | Estimated weeks |
| --- | ---: |
| Routing and HttpKernel, including the first HTTP pilot with PHP DI | 4–8 |
| DI runtime | 3–5 |
| DI compilation and Config | 6–10 |
| FrameworkBundle, packaging and acceptance with Doctrine and Twig | 3–5 |
| **First MVC milestone with native DI** | **16–28 total** |
| Stabilization and release checks | 4–8 more |
| **First validated core release** | **20–36 total** |

These planning ranges assume sustained work on the pinned version, the same compatibility and performance requirements and unchanged PHP applications. They put the first HTTP pilot in January or February 2027, the MVC and DI milestone in April through early July and a first validated release in May through August. The [JSON controller comparison](HTTP_FOUNDATION.md#compact-json-measurements) still uses PHP routing, kernel and DI. Revisit the range when the HTTP pilot passes with native routing and kernel, then again after the first cold container build and cache reload. Application compiler passes, lazy services and cache portability carry the most uncertainty. Broader API Platform and Sylius certification is a separate target.

## API Platform demo and FrankenPHP (2026-12-25)

Measured on macOS arm64 with other programs running, API Platform 5.1.0, SQLite
instead of PostgreSQL and a local Redis. The demo's own suite gives the same 204
passes and 3 failures out of 207 tests with and without the extension.

- Responses: 37 requests (reads, writes, errors) are identical with and without
  the extension. The GraphQL request only covers a query error.
- The extension changes nothing under PHP-FPM and 0 to 5% of the latency under
  the application server: API Platform replaces the Symfony normalizers.
- Own time of the components not ported yet (Security, Validator,
  PropertyAccess, PropertyInfo, TypeInfo, Cache, HttpClient, Console,
  ExpressionLanguage, ObjectMapper), added together: 2 to 7% on seven pages out
  of eight, 15% on a rejected authenticated POST. This is the most that porting
  all of them could save. The sampling profiler crashed on some runs; those
  runs are not counted.
- FrankenPHP 1.14.3 in worker mode against this server, same PHP 8.6.1 build,
  no extension: same latency with one worker (0 to 8% in our favor), but with 8
  workers and 16 clients FrankenPHP serves about 7,170 item requests per second
  against 5,220, and 775 list requests against 590.
- Cause: every worker process has its own OPcache. Without any server, 8 forked
  processes sharing one OPcache handle 924 lists per second against 693 for 8
  separate processes (PHP 8.5.6).

The server now forks its workers from one PHP process, so that they
[share OPcache](server/README.md#shared-opcache). On the same PHP build it is
within 4% of FrankenPHP. FrankenPHP still uses half the memory.

This work also found that an idle worker stopped after `default_socket_timeout`
(60 seconds), which answered the next request with a 502. Workers now wait
without that limit.

### PropertyAccess, Cache, Security and Validator

`PropertyAccessor::getValue()` reads arrays, resolved public properties,
`stdClass` properties, missing keys, wildcards on arrays and getters that only
return a property in one [Rust call](src/property_access.rs) without a frame.
When only the last name of a path needs PHP, such as a getter that computes its
value, a second call gives PHP the object and the name. Optional segments, other
hooks and accessors in the middle of a path, and errors stay in PHP. Nothing has
run when Rust hands a read over, except the `__toString()` of a path class that
overrides it, whose text PHP then reuses. CPU instructions per call on macOS
arm64 with PHP 8.5.6:

`PropertyAccessor::setValue()` and `new PropertyPath()` also use
[Rust](src/property_access/write.rs). Rust writes public properties whose type
accepts the value as it is, including behind other objects. For a setter or an
array with one or two keys, it only returns the name or the keys and PHP makes
the write, so that errors keep their trace. Adders and removers, arrays as
values of an object, dates, conversions, hooks, lazy objects and the first write
of each name stay in PHP. So do paths with a backslash or a line break.
`isReadable()` uses the native read once the accessor knows the path. A negative
answer takes about 5% longer. A local comparison of 480,000 random writes found
the same values, errors and destructor order. Only the line number in messages
of PHP that quote `PropertyAccessor.php` differs. The
[tests](tests/PropertyPathWriteTest.php) run on both backends.

| Read | Original Symfony | Extension before | Extension now | Without extension |
| --- | ---: | ---: | ---: | ---: |
| Public property | 3,402 | 3,410 | 1,634 | 3,397 |
| Getter that returns a property | 3,254 | 3,262 | 1,669 | 3,249 |
| Getter that computes its value | 3,277 | 3,285 | 3,196 | 3,272 |
| Hooked property | 4,209 | 4,217 | 4,128 | 4,204 |
| `stdClass` property | 3,451 | 3,459 | 1,470 | 3,339 |
| Public property of a public property | 13,489 | 4,288 | 2,208 | 13,115 |
| Computed getter of a public property | 13,364 | 15,702 | 4,997 | 12,990 |
| Path that leads back to its first object | 13,535 | 4,424 | 3,942 | 13,161 |
| `[a][b]` with a missing key | 9,609 | 10,529 | 1,561 | 9,274 |
| `[*]` on an array | 21,739 | 22,263 | 2,803 | 21,404 |
| New accessor for each read | 23,805 | 23,804 | 23,730 | 23,670 |

No measured read that returns a value costs more than the original, with or
without the extension. With the extension, a few errors do: 3.6% more for a
missing key when the accessor must report it, and 0.6% for a name read from an
array.
Rust remembers the last names that it can never read, so it examines them once.
This profile comes before the
[steps that inherited normalizers now share](SERIALIZER.md#normalizers-that-extend-abstractobjectnormalizer).

The same demo in one process that stays in memory, with PHP 8.5.6 and all
components of this branch. Medians of five runs, in ms:

| Page | Original Symfony | Extension | Handwritten PHP normalizer |
| --- | ---: | ---: | ---: |
| 30 reviews | 5.21 | 4.92 | 1.82 |
| 30 books for an administrator | 3.76 | 3.65 | 1.99 |

The handwritten normalizer replaced only the item normalizer of API Platform for
two classes, and gave the same responses. It takes 6 to 20 µs per page, so a port
to Rust could save at most about 1% more. The time goes into metadata that API
Platform reads again for each object. Generated PHP code in API Platform would
remove it. A port is not planned.

### Short-lived objects

A form with 20 fields took 8% longer with the extension, because it creates one
dispatcher per field. `addListener()`, `addSubscriber()` and the immutable
dispatcher now use the original PHP code, and the form takes the same time with
and without the extension. Its read-only dispatch went from 298 to 134 ns,
against 204 ns in PHP.

A scan of 37 operations on new objects of the ported components then compared
the extension with the pinned Symfony source. Three are slower: the first
serialization and deserialization of a new serializer (1.1 and 0.7 µs more) and
the parsing of an `Accept` header (0.4 µs more). The others take the same time
or up to 95% less.
